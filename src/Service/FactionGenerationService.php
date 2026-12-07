<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationException;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;

/**
 * Creates campaign-owned factions from narrative-generation requests.
 *
 * Request normalization is enforced before generation.
 */
class FactionGenerationService {

  public const MANIFEST_SOURCE_TABLE = InstitutionLibraryService::SOURCE_TABLE;
  public const MANIFEST_SOURCE_FILE = InstitutionLibraryService::SOURCE_FILE;
  public const MANIFEST_STATUS = InstitutionLibraryService::STATUS_NORMALIZED;
  public const MANIFEST_PENDING_STATUS = 'pending_review';
  public const NEAR_MATCH_REVIEW_REASON = 'near_match_detected';

  public function __construct(
    protected Connection $database,
    protected InstitutionNormalizationService $institutionNormalization,
    protected CampaignSubjectRegistryService $campaignSubjectRegistry,
    protected ?CanonicalGenerationService $canonicalGeneration = NULL,
  ) {}

  /**
   * Returns whether faction-generation storage is ready.
   */
  public function isGenerationStorageReady(): bool {
    return $this->campaignSubjectRegistry->isSubjectRegistryReady();
  }

  /**
   * Validates and normalizes one faction-generation request.
   *
   * @return array<string, mixed>
   */
  public function normalizeNarrativeNeedRequest(int $campaign_id, array $request): array {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('Faction generation requires a valid campaign id.');
    }

    $canonical_label = trim((string) ($request['canonicalLabel'] ?? $request['canonical_label'] ?? $request['label'] ?? ''));
    if ($canonical_label === '') {
      throw new \InvalidArgumentException('Faction generation requires a canonical label.');
    }

    $why_existing_is_insufficient = trim((string) ($request['whyExistingFactionIsInsufficient'] ?? $request['why_existing_faction_is_insufficient'] ?? ''));
    if ($why_existing_is_insufficient === '') {
      throw new \InvalidArgumentException('Explain why an existing faction cannot satisfy this narrative need.');
    }

    $public_face = trim((string) ($request['publicFace'] ?? $request['public_face'] ?? ''));
    $hidden_face = trim((string) ($request['hiddenFace'] ?? $request['hidden_face'] ?? ''));
    $ideology_tags = $this->parseTagList($request['ideologyTags'] ?? $request['ideology_tags'] ?? []);
    $method_tags = $this->parseTagList($request['methodTags'] ?? $request['method_tags'] ?? []);
    $role_in_story = trim((string) ($request['roleInStory'] ?? $request['role_in_story'] ?? ''));
    if ($public_face === '' && $hidden_face === '' && $ideology_tags === [] && $method_tags === [] && $role_in_story === '') {
      throw new \InvalidArgumentException('Describe at least one faction characteristic before creating a new campaign faction.');
    }

    $normalized = $this->institutionNormalization->normalizeInstitutionInput([
      'domain' => (string) ($request['domain'] ?? 'faction'),
      'display_name' => $canonical_label,
    ]);

    return [
      'campaign_id' => $campaign_id,
      'domain' => (string) $normalized['domain'],
      'canonical_label' => (string) $normalized['display_name'],
      'normalized_label' => (string) $normalized['normalized_label'],
      'canonical_slug' => (string) $normalized['normalized_label'],
      'library_subject_id' => (string) $normalized['subject_id'],
      'parent_subject_id' => trim((string) ($request['parentSubjectId'] ?? $request['parent_subject_id'] ?? '')),
      'provenance_note' => trim((string) ($request['provenanceNote'] ?? $request['provenance_note'] ?? '')),
      'request_source' => trim((string) ($request['requestSource'] ?? $request['request_source'] ?? 'narrative_need')),
      'role_in_story' => $role_in_story,
      'why_existing_faction_is_insufficient' => $why_existing_is_insufficient,
      'public_face' => $public_face,
      'hidden_face' => $hidden_face,
      'ideology_tags' => $ideology_tags,
      'method_tags' => $method_tags,
      'membership_style' => trim((string) ($request['membershipStyle'] ?? $request['membership_style'] ?? 'invite_only')),
      'initial_known_factions' => $this->parseTagList($request['initialKnownFactions'] ?? $request['initial_known_factions'] ?? []),
      'initial_unknown_factions' => $this->parseTagList($request['initialUnknownFactions'] ?? $request['initial_unknown_factions'] ?? []),
    ];
  }

  /**
   * Generates a canonical faction draft through the single generation core.
   *
   * @param array<string, mixed> $normalized_request
   *   Validated faction-generation request.
   *
   * @return array<string, mixed>
   *   Canonical faction draft payload.
   */
  public function generateFactionDraft(array $normalized_request): array {
    if ($this->canonicalGeneration === NULL) {
      throw new RuntimeGenerationException('runtime_generation_failed', [[
        'code' => 'runtime_generation_failed',
        'pointer' => '/canonical_generation',
        'message' => 'Canonical generation service is required for faction generation; no fallback is available.',
        'severity' => 'error',
      ]], 503);
    }
    return $this->generateCanonicalFactionDraft($normalized_request);
  }

  /**
   * Generate faction draft content through the canonical JSON generation core.
   */
  protected function generateCanonicalFactionDraft(array $normalized_request): array {
    $seed = abs(crc32(json_encode($normalized_request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'faction')) % 2147483647;
    try {
      return $this->canonicalGeneration->completeJson(
        'generate_faction_definition',
        'runtime_faction_definition_generation',
        $seed,
        2500,
        fn(array $prior_findings): string => json_encode([
          'tool' => 'generate_faction_definition',
          'originality_rule_ad_14' => $this->canonicalGeneration->originalityInstruction(),
          'normalized_request' => $normalized_request,
          'requirements' => [
            'Return one JSON object only. No prose.',
            'Create an original project-authored faction draft using the exact required keys.',
            'Do not create campaign rows; the server saves the generated faction in the campaign.',
          ],
          'required_keys' => ['canonicalLabel', 'summary', 'proxyRoles', 'membershipModel', 'seedProfile', 'requestedCharacteristics'],
          'prior_findings' => $prior_findings,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        function (array $decoded, array $provenance) use ($normalized_request): array {
          $summary = trim((string) ($decoded['summary'] ?? ''));
          $proxy_roles = array_values(array_filter(array_map('strval', (array) ($decoded['proxyRoles'] ?? []))));
          if ($summary === '' || $proxy_roles === []) {
            throw new CanonicalGenerationException('generation_nonconforming', [[
              'code' => 'generation_nonconforming',
              'pointer' => $summary === '' ? '/summary' : '/proxyRoles',
              'message' => 'Faction generation must return summary and at least one proxy role.',
              'severity' => 'error',
            ]]);
          }
          $draft = $this->normalizeCanonicalFactionDraft($decoded, $normalized_request, $provenance);
          if (trim((string) ($draft['canonicalSlug'] ?? '')) === '') {
            throw new CanonicalGenerationException('generation_nonconforming', [[
              'code' => 'generation_nonconforming',
              'pointer' => '/canonicalSlug',
              'message' => 'Faction draft canonicalSlug is required.',
              'severity' => 'error',
            ]]);
          }
          return $draft;
        }
      );
    }
    catch (CanonicalGenerationException $e) {
      throw new RuntimeGenerationException('runtime_generation_failed', $e->getFindings(), $e->httpStatus(), $e);
    }
  }

  protected function normalizeCanonicalFactionDraft(array $decoded, array $normalized_request, array $provenance): array {
    $base = [
      'draftKey' => 'faction-draft-' . (string) ($normalized_request['canonical_slug'] ?? ''),
      'canonicalLabel' => (string) ($normalized_request['canonical_label'] ?? ''),
      'canonicalSlug' => (string) ($normalized_request['canonical_slug'] ?? ''),
      'domain' => (string) ($normalized_request['domain'] ?? 'allegiance'),
      'librarySubjectId' => (string) ($normalized_request['library_subject_id'] ?? ''),
      'parentSubjectId' => (string) ($normalized_request['parent_subject_id'] ?? ''),
      'summary' => trim((string) ($decoded['summary'] ?? '')) ?: 'Runtime-generated faction draft.',
      'proxyRoles' => array_values(array_filter(array_map('strval', (array) ($decoded['proxyRoles'] ?? ['representative'])))),
      'membershipModel' => is_array($decoded['membershipModel'] ?? NULL) ? $decoded['membershipModel'] : [
        'membership_domain' => (string) ($normalized_request['domain'] ?? 'allegiance'),
        'default_mutability' => 'mutable',
        'membership_style' => (string) ($normalized_request['membership_style'] ?? 'invite_only'),
      ],
      'seedProfile' => is_array($decoded['seedProfile'] ?? NULL) ? $decoded['seedProfile'] : [
        'profile_key' => 'generated-' . (string) ($normalized_request['canonical_slug'] ?? 'faction') . '-seed',
        'initial_known_factions' => array_values($normalized_request['initial_known_factions'] ?? []),
        'initial_unknown_factions' => array_values($normalized_request['initial_unknown_factions'] ?? []),
      ],
      'requestedCharacteristics' => is_array($decoded['requestedCharacteristics'] ?? NULL) ? $decoded['requestedCharacteristics'] : [
        'role_in_story' => (string) ($normalized_request['role_in_story'] ?? ''),
        'public_face' => (string) ($normalized_request['public_face'] ?? ''),
        'hidden_face' => (string) ($normalized_request['hidden_face'] ?? ''),
        'ideology_tags' => array_values($normalized_request['ideology_tags'] ?? []),
        'method_tags' => array_values($normalized_request['method_tags'] ?? []),
      ],
      'requestContext' => [
        'campaign_id' => (int) ($normalized_request['campaign_id'] ?? 0),
        'request_source' => (string) ($normalized_request['request_source'] ?? 'narrative_need'),
        'provenance_note' => (string) ($normalized_request['provenance_note'] ?? ''),
        'why_existing_faction_is_insufficient' => (string) ($normalized_request['why_existing_faction_is_insufficient'] ?? ''),
        'runtime_generated' => TRUE,
        'generated_by' => [
          'source' => 'runtime_generated',
          'service' => 'canonical_generation',
          'tool' => (string) ($provenance['tool'] ?? 'generate_faction_definition'),
          'model' => (string) ($provenance['model'] ?? ''),
          'provider' => (string) ($provenance['provider'] ?? ''),
          'seed' => (int) ($provenance['seed'] ?? 0),
          'generated_at' => (string) ($provenance['generated_at'] ?? ''),
        ],
      ],
    ];
    return $base;
  }

  /**
   * Creates or reuses a faction owned by the campaign.
   *
   * @return array<string, mixed>
   *   Generation result and campaign subject identifier.
   */
  public function createOrReuseFactionForNeed(int $campaign_id, array $request): array {
    if (!$this->isGenerationStorageReady()) {
      throw new \RuntimeException('Faction generation storage is not installed.');
    }

    $normalized_request = $this->normalizeNarrativeNeedRequest($campaign_id, $request);
    $existing = $this->campaignSubjectRegistry->findInstitutionByReference($campaign_id, (string) $normalized_request['library_subject_id']);
    if ($existing !== NULL) {
      return [
        'status' => 'reused',
        'created' => FALSE,
        'campaignSubjectId' => (string) $existing['subject_id'],
      ];
    }

    $draft = $this->generateFactionDraft($normalized_request);
    $campaign_subject = $this->instantiateCampaignFactionSubject($campaign_id, $draft);
    return [
      'status' => 'created',
      'created' => TRUE,
      'campaignSubjectId' => (string) ($campaign_subject['subject_id'] ?? ''),
    ];
  }

  /**
   * Saves the generated faction in the campaign registry.
   *
   * @return array<string, mixed>
   *   Resolved campaign subject row details.
   */
  protected function instantiateCampaignFactionSubject(int $campaign_id, array $draft): array {
    return $this->campaignSubjectRegistry->resolveOrCreateInstitutionSubject($campaign_id, [
      'domain' => (string) ($draft['domain'] ?? 'allegiance'),
      'display_name' => (string) ($draft['canonicalLabel'] ?? ''),
      'parent_subject_id' => (string) ($draft['parentSubjectId'] ?? ''),
      'metadata' => [
        'created_via' => 'faction_generation_service',
        'summary' => (string) ($draft['summary'] ?? ''),
        'proxy_roles' => $draft['proxyRoles'] ?? [],
        'membership_model' => $draft['membershipModel'] ?? [],
        'seed_profile' => $draft['seedProfile'] ?? [],
        'seed_profile_key' => (string) (($draft['seedProfile']['profile_key'] ?? '')),
        'request_context' => $draft['requestContext'] ?? [],
        'requested_characteristics' => $draft['requestedCharacteristics'] ?? [],
      ],
    ], TRUE);
  }

  /**
   * @return array<int, string>
   *   Normalized tags.
   */
  protected function parseTagList(mixed $value): array {
    $parts = is_array($value)
      ? $value
      : (preg_split('/[\r\n,]+/', (string) $value) ?: []);
    $normalized = [];
    foreach ($parts as $part) {
      $tag = trim((string) $part);
      if ($tag === '') {
        continue;
      }
      $normalized[] = $tag;
    }
    return array_values(array_unique($normalized));
  }

}
