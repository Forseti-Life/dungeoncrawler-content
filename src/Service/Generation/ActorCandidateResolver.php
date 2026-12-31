<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CanonicalActorPortraitService;

/**
 * Pure DG-027 canonical actor candidate reuse/generation resolver.
 *
 * Resolves published canonical creature definitions eligible for a district
 * profile from canonical profile, rarity, tag, and level criteria. When no
 * published actor satisfies the criteria it returns an explicit
 * fallback-generation request for the caller; this service never invokes the
 * model, instantiates an actor, places an actor, or mutates storage.
 *
 * Request contract:
 * - profile_id (or profile/theme, optional): canonical district profile ID or
 *   alias. The canonical profile ID is treated as a required actor tag.
 * - class (optional): must be `creature`; district actor candidates are
 *   single-cell creatures. Defaults to `creature`.
 * - rarity (optional): one of GenerationVocabulary::CREATURE_RARITIES.
 * - tags (optional): string or list of required actor trait/theme strings.
 * - level (optional): target actor level; without an explicit level range this
 *   searches the inclusive band level-1 .. level+1, clamped to actor levels.
 * - level_min/level_max (optional): explicit inclusive level bounds.
 * - limit (optional): canonical candidate page limit, defaults to 100.
 * - prompt/species/seed (optional): fallback generation inputs.
 */
final class ActorCandidateResolver {

  public const SCHEMA_VERSION = 'actor-candidate-resolution-v1';
  public const BASIS = 'actor_candidate_resolver_v1';

  public const STATUS_CANONICAL = 'canonical';
  public const STATUS_FALLBACK_GENERATION = 'fallback_generation';

  public const FALLBACK_REASON_NO_MATCH = 'no_canonical_actor_match';

  public const DEFAULT_LIMIT = 100;
  public const MAX_LIMIT = 250;
  public const MIN_ACTOR_LEVEL = -1;
  public const MAX_ACTOR_LEVEL = 30;
  public const DEFAULT_RARITY = 'common';

  public const REJECTION_DESCRIPTION_OR_FOOTPRINT = 'description_or_single_cell_footprint_missing';
  public const REJECTION_PORTRAIT_MISSING = 'canonical_portrait_missing';
  public const REJECTION_INVALID_PAYLOAD = 'actor_definition_payload_invalid';
  public const REJECTION_DUPLICATE = 'duplicate_canonical_actor';

  protected CanonicalDefinitionService $definitions;

  public function __construct(
    CanonicalDefinitionService $definitions,
    protected ?CanonicalActorPortraitService $portraits = NULL,
  ) {
    $this->definitions = $definitions;
  }

  /**
   * Resolve canonical actor candidates or return a generation request.
   *
   * @param array<string, mixed> $request
   *   Request inputs documented on the class.
   *
   * @return array<string, mixed>
   *   Resolution receipt with status canonical or fallback_generation.
   */
  public function resolve(array $request): array {
    $profile_id = $this->resolveProfileId($request);
    $class = $this->resolveClass($request);
    $rarity = $this->resolveRarity($request);
    $tags = $this->normalizeTags($request['tags'] ?? []);
    $required_tags = array_values(array_unique(array_filter(
      $tags,
      static fn(string $tag): bool => $tag !== ''
    )));
    $target_level = $this->optionalInt($request, 'level');
    $level_min = $this->optionalInt($request, 'level_min');
    $level_max = $this->optionalInt($request, 'level_max');
    if ($level_min === NULL && $level_max === NULL && $target_level !== NULL) {
      $level_min = max(self::MIN_ACTOR_LEVEL, $target_level - 1);
      $level_max = min(self::MAX_ACTOR_LEVEL, $target_level + 1);
    }
    if ($level_min !== NULL && $level_max !== NULL && $level_min > $level_max) {
      throw new \InvalidArgumentException('actor_candidate_invalid_level_band');
    }
    $limit = $this->resolveLimit($request);

    $criteria_query = [
      'class' => $class,
      'limit' => $limit,
    ];
    if ($level_min !== NULL) {
      $criteria_query['level_min'] = $level_min;
    }
    if ($level_max !== NULL) {
      $criteria_query['level_max'] = $level_max;
    }
    if ($rarity !== NULL) {
      $criteria_query['rarity'] = $rarity;
    }
    $query_tags = array_values(array_unique(array_filter([
      $profile_id,
      $profile_id === NULL ? NULL : 'humanoid',
      ...$required_tags,
    ])));
    if ($query_tags !== []) {
      $criteria_query['tags_any'] = $query_tags;
    }

    $published = $this->definitions->publishedDefinitions('actor', $criteria_query);
    $matches = [];
    $rejected = [];
    $seen = [];
    foreach ($published as $candidate) {
      if (!is_array($candidate)) {
        $rejected[] = ['actor_id' => '', 'reason' => self::REJECTION_INVALID_PAYLOAD];
        continue;
      }
      $payload = is_array($candidate['payload'] ?? NULL) ? $candidate['payload'] : [];
      $state = is_array($payload['state_data'] ?? NULL) ? $payload['state_data'] : [];
      $actor_id = trim((string) ($candidate['definition_id'] ?? $payload['actor_id'] ?? ''));
      if (($state['hex_footprint'] ?? NULL) !== 1 || trim((string) ($state['description'] ?? '')) === '') {
        $rejected[] = ['actor_id' => $actor_id, 'reason' => self::REJECTION_DESCRIPTION_OR_FOOTPRINT];
        continue;
      }
      $normalized = $this->normalizeCandidate($candidate);
      if ($normalized === NULL) {
        $rejected[] = ['actor_id' => $actor_id, 'reason' => self::REJECTION_INVALID_PAYLOAD];
        continue;
      }
      if (trim((string) ($state['portrait'] ?? $state['portrait_url'] ?? '')) === ''
        && ($this->portraits === NULL || $this->portraits->resolve($actor_id) === NULL)) {
        $rejected[] = ['actor_id' => $actor_id, 'reason' => self::REJECTION_PORTRAIT_MISSING];
        continue;
      }
      $key = $normalized['actor_id'] . ':' . $normalized['version'];
      if (isset($seen[$key])) {
        $rejected[] = ['actor_id' => $normalized['actor_id'], 'reason' => self::REJECTION_DUPLICATE];
        continue;
      }
      $seen[$key] = TRUE;
      if ($level_min !== NULL && $normalized['level'] < $level_min) {
        continue;
      }
      if ($level_max !== NULL && $normalized['level'] > $level_max) {
        continue;
      }
      if ($rarity !== NULL && $normalized['rarity'] !== $rarity) {
        continue;
      }
      $missing = array_diff($required_tags, $normalized['tags']);
      if ($missing !== []) {
        continue;
      }
      $hasUniversalHumanoid = in_array('humanoid', $normalized['tags'], TRUE);
      $profileMatches = $profile_id === NULL
        || in_array($profile_id, $normalized['tags'], TRUE)
        || $hasUniversalHumanoid;
      if (!$profileMatches) {
        continue;
      }
      $matched_tags = array_values(array_filter([
        ...array_intersect($required_tags, $normalized['tags']),
        in_array($profile_id, $normalized['tags'], TRUE)
          ? $profile_id
          : ($hasUniversalHumanoid ? 'humanoid' : NULL),
      ]));
      $level_distance = $target_level === NULL ? 0 : abs($normalized['level'] - $target_level);
      $matches[] = [
        'candidate' => $normalized,
        'matched_tags' => $matched_tags,
        'level_distance' => $level_distance,
      ];
    }

    usort($matches, static function (array $a, array $b): int {
      return [
        $a['level_distance'],
        $a['candidate']['level'],
        $a['candidate']['actor_id'],
        $a['candidate']['version'],
      ] <=> [
        $b['level_distance'],
        $b['candidate']['level'],
        $b['candidate']['actor_id'],
        $b['candidate']['version'],
      ];
    });

    $criteria_receipt = [
      'profile_id' => $profile_id,
      'class' => $class,
      'rarity' => $rarity,
      'tags' => $tags,
      'required_tags' => $required_tags,
      'profile_tag_any_of' => $profile_id === NULL
        ? []
        : [$profile_id, 'humanoid'],
      'level' => $target_level,
      'level_min' => $level_min,
      'level_max' => $level_max,
      'limit' => $limit,
    ];

    $evidence = [
      'canonical_candidates_considered' => count($published),
      'canonical_matches' => count($matches),
      'canonical_rejected' => count($rejected),
      'canonical_source' => 'publishedDefinitions:actor',
      'model_prompt_used' => FALSE,
      'mutation_performed' => FALSE,
      'placement_performed' => FALSE,
      'actor_instantiated' => FALSE,
    ];

    if ($matches !== []) {
      return [
        'schema_version' => self::SCHEMA_VERSION,
        'basis' => self::BASIS,
        'status' => self::STATUS_CANONICAL,
        'profile_id' => $profile_id,
        'criteria' => $criteria_receipt,
        'candidates' => array_map(
          static fn(array $match): array => $match['candidate'] + [
            'matched_tags' => $match['matched_tags'],
            'level_distance' => $match['level_distance'],
          ],
          $matches
        ),
        'fallback_generation' => NULL,
        'rejected_candidates' => $rejected,
        'evidence' => $evidence,
      ];
    }

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'status' => self::STATUS_FALLBACK_GENERATION,
      'profile_id' => $profile_id,
      'criteria' => $criteria_receipt,
      'candidates' => [],
      'fallback_generation' => $this->buildFallbackGeneration($request, $criteria_receipt),
      'rejected_candidates' => $rejected,
      'evidence' => $evidence,
    ];
  }

  /**
   * Build the explicit fallback-generation request for canonical generation.
   *
   * @param array<string, mixed> $request
   *   Original resolver request.
   * @param array<string, mixed> $criteria
   *   Normalized search criteria.
   *
   * @return array<string, mixed>
   *   Request for CanonicalDefinitionGenerationService actor generation.
   */
  private function buildFallbackGeneration(array $request, array $criteria): array {
    $rarity = $criteria['rarity'] ?? self::DEFAULT_RARITY;

    if ($criteria['level'] !== NULL) {
      $level = (int) $criteria['level'];
    }
    elseif ($criteria['level_min'] !== NULL && $criteria['level_max'] !== NULL) {
      $level = (int) floor(($criteria['level_min'] + $criteria['level_max']) / 2);
    }
    elseif ($criteria['level_min'] !== NULL) {
      $level = (int) $criteria['level_min'];
    }
    elseif ($criteria['level_max'] !== NULL) {
      $level = (int) $criteria['level_max'];
    }
    else {
      $level = 1;
    }
    $level = max(self::MIN_ACTOR_LEVEL, min(self::MAX_ACTOR_LEVEL, $level));

    $profile = $criteria['profile_id'];
    $extra_tags = array_values(array_diff($criteria['required_tags'], $profile === NULL ? [] : [$profile]));
    $prompt = trim((string) ($request['prompt'] ?? ''));
    if ($prompt === '') {
      if ($profile !== NULL) {
        $prompt = sprintf(
          'Create an original level %d creature for a %s district. Include a complete executable stat block, a nonempty description, hex_footprint exactly 1, and spawn.encounter_themes containing "%s".',
          $level,
          $profile,
          $profile
        );
      }
      else {
        $prompt = sprintf(
          'Create an original level %d creature for a district. Include a complete executable stat block, a nonempty description, hex_footprint exactly 1, and full spawn metadata.',
          $level
        );
      }
      if ($extra_tags !== []) {
        $prompt .= sprintf(' Include required traits: %s.', implode(', ', $extra_tags));
      }
      $prompt .= ' Do not reference third-party setting characters.';
    }
    $prompt = substr($prompt, 0, 2000);

    $arguments = [
      'prompt' => $prompt,
      'level' => $level,
      'class' => $criteria['class'],
      'rarity' => $rarity,
    ];

    if (array_key_exists('species', $request) && $request['species'] !== NULL && $request['species'] !== '') {
      if (!is_string($request['species'])) {
        throw new \InvalidArgumentException('actor_candidate_invalid_species');
      }
      $species = strtolower(trim($request['species']));
      if (!in_array($species, GenerationVocabulary::CREATURE_TYPES, TRUE)) {
        throw new \InvalidArgumentException('actor_candidate_unsupported_species:' . $species);
      }
      $arguments['species'] = $species;
    }

    if (array_key_exists('seed', $request) && $request['seed'] !== NULL && $request['seed'] !== '') {
      if (is_int($request['seed'])) {
        if ($request['seed'] < 0 || $request['seed'] > 2147483647) {
          throw new \InvalidArgumentException('actor_candidate_invalid_seed');
        }
        $arguments['seed'] = $request['seed'];
      }
      elseif (is_string($request['seed']) && trim($request['seed']) !== '') {
        $arguments['seed'] = (int) hexdec(substr(hash('sha256', $request['seed']), 0, 7));
      }
      else {
        throw new \InvalidArgumentException('actor_candidate_invalid_seed');
      }
    }

    return [
      'required' => TRUE,
      'family' => 'actor',
      'reason' => self::FALLBACK_REASON_NO_MATCH,
      'arguments' => $arguments,
      'criteria' => $criteria,
    ];
  }

  /**
   * Normalize a published canonical actor row.
   *
   * @param array<string, mixed> $candidate
   *   Row from CanonicalDefinitionService::publishedDefinitions().
   *
   * @return array<string, mixed>|null
   *   Normalized canonical actor row or NULL when unusable.
   */
  private function normalizeCandidate(array $candidate): ?array {
    $payload = is_array($candidate['payload'] ?? NULL) ? $candidate['payload'] : [];
    $state = is_array($payload['state_data'] ?? NULL) ? $payload['state_data'] : [];

    $actor_id = trim((string) ($candidate['definition_id'] ?? $payload['actor_id'] ?? ''));
    if ($actor_id === '') {
      return NULL;
    }
    $version = trim((string) ($candidate['version'] ?? $payload['version'] ?? ''));
    if ($version === '') {
      return NULL;
    }
    $level_raw = $candidate['level'] ?? $state['level'] ?? NULL;
    if (!is_int($level_raw)
      && !(is_numeric($level_raw) && (string) (int) $level_raw === trim((string) $level_raw))) {
      return NULL;
    }
    $level = (int) $level_raw;
    if ($level < self::MIN_ACTOR_LEVEL || $level > self::MAX_ACTOR_LEVEL) {
      return NULL;
    }
    $name = trim((string) ($candidate['label'] ?? $payload['display_name'] ?? $state['name'] ?? ''));
    if ($name === '') {
      return NULL;
    }
    $description = trim((string) ($state['description'] ?? ''));
    if ($description === '' || ($state['hex_footprint'] ?? NULL) !== 1) {
      return NULL;
    }

    $tag_sources = [
      is_array($candidate['tags'] ?? NULL) ? $candidate['tags'] : ($candidate['tags'] ?? []),
      $state['traits'] ?? [],
      $state['spawn']['encounter_themes'] ?? [],
    ];
    $tags = [];
    foreach ($tag_sources as $tag_source) {
      $tags = array_merge($tags, $this->normalizeTags($tag_source));
    }
    $tags = array_values(array_unique($tags));

    $rarity = strtolower(trim((string) ($candidate['rarity'] ?? $state['rarity'] ?? '')));
    if ($rarity === '') {
      $rarity = self::DEFAULT_RARITY;
    }

    return [
      'family' => 'actor',
      'definition_id' => $actor_id,
      'actor_id' => $actor_id,
      'version' => $version,
      'name' => $name,
      'level' => $level,
      'description' => $description,
      'hex_footprint' => 1,
      'rarity' => $rarity,
      'tags' => $tags,
      'payload' => $payload,
    ];
  }

  /**
   * Resolve and canonicalize an optional district profile identifier.
   */
  private function resolveProfileId(array $request): ?string {
    $identifier = $request['profile_id'] ?? $request['profile'] ?? $request['theme'] ?? NULL;
    if ($identifier === NULL) {
      return NULL;
    }
    if (!is_string($identifier)) {
      throw new \InvalidArgumentException('actor_candidate_invalid_profile');
    }
    $identifier = trim($identifier);
    if ($identifier === '') {
      return NULL;
    }
    return DistrictProfileRegistry::canonicalize($identifier);
  }

  /**
   * Resolve the supported district actor class.
   */
  private function resolveClass(array $request): string {
    if (!array_key_exists('class', $request) || $request['class'] === NULL || $request['class'] === '') {
      return CanonicalDefinitionService::CREATURE_CLASS;
    }
    if (!is_string($request['class'])) {
      throw new \InvalidArgumentException('actor_candidate_invalid_class');
    }
    $class = strtolower(trim($request['class']));
    if ($class !== CanonicalDefinitionService::CREATURE_CLASS) {
      throw new \InvalidArgumentException('actor_candidate_unsupported_class:' . $class);
    }
    return $class;
  }

  /**
   * Resolve and validate an optional actor rarity.
   */
  private function resolveRarity(array $request): ?string {
    $rarity = $request['rarity'] ?? NULL;
    if ($rarity === NULL || $rarity === '') {
      return NULL;
    }
    if (!is_string($rarity)) {
      throw new \InvalidArgumentException('actor_candidate_invalid_rarity');
    }
    $rarity = strtolower(trim($rarity));
    if (!in_array($rarity, GenerationVocabulary::CREATURE_RARITIES, TRUE)) {
      throw new \InvalidArgumentException('actor_candidate_unsupported_rarity:' . $rarity);
    }
    return $rarity;
  }

  /**
   * Normalize a string or list of tag/trait strings.
   *
   * @return array<int, string>
   *   Lowercased, trimmed, unique, non-empty tags.
   */
  private function normalizeTags(mixed $tags): array {
    if (is_string($tags)) {
      $tags = [$tags];
    }
    if (!is_array($tags)) {
      return [];
    }
    return array_values(array_unique(array_filter(array_map(
      static fn(mixed $tag): string => is_scalar($tag) ? strtolower(trim((string) $tag)) : '',
      $tags
    ), static fn(string $tag): bool => $tag !== '')));
  }

  private function resolveLimit(array $request): int {
    $limit = $this->optionalInt($request, 'limit') ?? self::DEFAULT_LIMIT;
    return max(1, min(self::MAX_LIMIT, $limit));
  }

  private function optionalInt(array $request, string $key): ?int {
    if (!array_key_exists($key, $request) || $request[$key] === NULL || $request[$key] === '') {
      return NULL;
    }
    if (is_int($request[$key])) {
      return $request[$key];
    }
    if (is_numeric($request[$key]) && (string) (int) $request[$key] === trim((string) $request[$key])) {
      return (int) $request[$key];
    }
    throw new \InvalidArgumentException('actor_candidate_invalid_' . $key);
  }

}
