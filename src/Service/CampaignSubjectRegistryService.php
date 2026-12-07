<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Manages campaign-scoped subject-registry records for collective actors.
 */
class CampaignSubjectRegistryService {
  public function __construct(
    protected Connection $database,
    protected InstitutionNormalizationService $institutionNormalization,
    protected RelationshipManagerService $relationshipManager,
    protected ?InstitutionLibraryService $institutionLibrary = NULL,
  ) {
    $this->institutionLibrary ??= new InstitutionLibraryService($database);
  }

  /**
   * Returns whether campaign subject-registry storage is installed.
   */
  public function isSubjectRegistryReady(): bool {
    return $this->database->schema()->tableExists('dc_campaign_subject_registry');
  }

  /**
   * Resolve or create a campaign institution subject.
   *
   * Additive storyline updates also add a stated parent when none exists.
   *
   * @return array<string, mixed>
   *   Canonical registry row fields plus normalized helper fields.
   */
  public function resolveOrCreateInstitutionSubject(int $campaign_id, array $input, bool $preserve_existing = FALSE, bool $additive_metadata = FALSE): array {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('Campaign id must be greater than zero.');
    }
    if (!$this->isSubjectRegistryReady()) {
      throw new \RuntimeException('Campaign subject registry storage is not installed.');
    }
    if ($additive_metadata && (!$preserve_existing || !$this->database->inTransaction())) {
      throw new \LogicException('Additive institution metadata requires preservation and an active transaction.');
    }

    $normalized = $this->institutionNormalization->normalizeInstitutionInput($input);
    $now = time();
    $source_asset_type = trim((string) ($input['source_asset_type'] ?? ''));
    $source_asset_id = trim((string) ($input['source_asset_id'] ?? ''));
    $existing = NULL;
    if ($preserve_existing && $source_asset_id !== ''
      && in_array($source_asset_type, [InstitutionLibraryService::CAMPAIGN_SOURCE_ASSET_TYPE, 'storyline_institution'], TRUE)) {
      $existing = $this->findInstitutionByReference($campaign_id, $source_asset_id, $additive_metadata, FALSE);
    }
    if ($existing === NULL) {
      $existing = $this->loadExistingInstitutionRegistryRow(
        $campaign_id,
        (string) $normalized['domain'],
        (string) $normalized['normalized_label'],
        $additive_metadata
      );
    }

    if ($existing && $preserve_existing) {
      if ($additive_metadata) {
        if (array_key_exists('metadata', $input) && !is_array($input['metadata'])) {
          throw new \InvalidArgumentException('Invalid storyline institution metadata: ' . $existing['subject_id']);
        }
        $incoming = array_filter(
          $input['metadata'] ?? [],
          static fn(mixed $value): bool => $value !== NULL && $value !== ''
        );
        if (is_array($incoming['leader'] ?? NULL)) {
          try {
            $encoded_metadata = $existing['metadata_json'] ?? '';
            $metadata = $encoded_metadata === ''
              ? (object) []
              : json_decode($encoded_metadata, FALSE, 512, JSON_THROW_ON_ERROR);
          }
          catch (\JsonException $exception) {
            throw new \UnexpectedValueException('Invalid campaign institution metadata: ' . $existing['subject_id'], 0, $exception);
          }
          $leader = $metadata instanceof \stdClass ? ($metadata->leader ?? NULL) : NULL;
          if ($leader instanceof \stdClass
            && (property_exists($leader, 'entity_id') || property_exists($leader, 'runtime_entity_id'))) {
            $matching_identity = FALSE;
            $conflicting_identity = FALSE;
            foreach (['entity_id', 'runtime_entity_id'] as $identity_key) {
              if (!property_exists($leader, $identity_key)) {
                continue;
              }
              $current = $leader->{$identity_key};
              if (!is_string($current) || $current === '') {
                $conflicting_identity = TRUE;
              }
              elseif (array_key_exists($identity_key, $incoming['leader'])) {
                if ($current === $incoming['leader'][$identity_key]) {
                  $matching_identity = TRUE;
                }
                else {
                  $conflicting_identity = TRUE;
                }
              }
            }
            if (!$matching_identity || $conflicting_identity) {
              unset($incoming['leader']);
            }
          }
        }
        $overlay = new StorylineAdditiveOverlayService();
        $updated = $overlay->addToJsonObject(
          $existing['metadata_json'] ?? NULL,
          $incoming,
          'campaign institution metadata: ' . $existing['subject_id']
        );
        if ($updated !== NULL) {
          $existing['metadata_json'] = $updated;
          $existing['changed'] = $now;
          $this->database->update('dc_campaign_subject_registry')
            ->fields(['metadata_json' => $existing['metadata_json'], 'changed' => $now])
            ->condition('id', (int) $existing['id'])
            ->execute();
        }
        $parent_id = (string) $normalized['parent_subject_id'];
        if ($parent_id !== '') {
          if (!$this->relationshipManager->isRelationshipStorageReady()) {
            throw new \RuntimeException('Campaign relationship storage is not installed.');
          }
          $this->syncInstitutionParentRelationship($campaign_id, (string) $existing['subject_id'], $parent_id, TRUE);
        }
      }
      $ancestors = $this->loadInstitutionAncestorIds($campaign_id, (string) $existing['subject_id']);
      return $existing + ['parent_subject_id' => $ancestors[0] ?? ''];
    }

    $metadata = is_array($input['metadata'] ?? NULL) ? $input['metadata'] : [];
    $metadata += [
      'domain' => $normalized['domain'],
      'normalized_label' => $normalized['normalized_label'],
    ];

    $fields = [
      'campaign_id' => $campaign_id,
      'subject_id' => $normalized['subject_id'],
      'subject_kind' => 'institution',
      'subject_domain' => $normalized['domain'],
      'subject_key' => $normalized['domain'] . ':' . $normalized['normalized_label'],
      'display_name' => $normalized['display_name'],
      'normalized_label' => $normalized['normalized_label'],
      'entity_ref' => array_key_exists('entity_ref', $input) ? (trim((string) $input['entity_ref']) ?: NULL) : NULL,
      'source_asset_type' => $source_asset_type ?: NULL,
      'source_asset_id' => $source_asset_id ?: NULL,
      'status' => array_key_exists('status', $input) ? (trim((string) $input['status']) ?: 'active') : 'active',
      'metadata_json' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'changed' => $now,
    ];

    if ($existing) {
      $existing_subject_id = trim((string) ($existing['subject_id'] ?? ''));
      if ($existing_subject_id !== '') {
        $fields['subject_id'] = $existing_subject_id;
      }
      $existing_source_asset_type = trim((string) ($existing['source_asset_type'] ?? ''));
      $existing_source_asset_id = trim((string) ($existing['source_asset_id'] ?? ''));
      if ($existing_source_asset_type !== '' && $existing_source_asset_id !== '') {
        $fields['source_asset_type'] = $existing_source_asset_type;
        $fields['source_asset_id'] = $existing_source_asset_id;
      }
      if (!array_key_exists('entity_ref', $input)) {
        $fields['entity_ref'] = trim((string) ($existing['entity_ref'] ?? '')) ?: NULL;
      }
      if (!array_key_exists('status', $input)) {
        $fields['status'] = trim((string) ($existing['status'] ?? '')) ?: 'active';
      }
      $fields['metadata_json'] = json_encode(
        array_replace($this->decodeJsonColumn($existing['metadata_json'] ?? NULL), $metadata),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
      );
      $this->database->update('dc_campaign_subject_registry')
        ->fields($fields)
        ->condition('id', (int) $existing['id'])
        ->execute();
      $fields['id'] = (int) $existing['id'];
      $fields['created'] = (int) ($existing['created'] ?? $now);
    }
    else {
      $fields['created'] = $now;
      $fields['id'] = (int) $this->database->insert('dc_campaign_subject_registry')
        ->fields($fields)
        ->execute();
    }

    // Only an input that states the parent (an empty one clears it) owns the
    // hierarchy; a membership sync resolving the subject must not erase it.
    if (array_key_exists('parent_subject_id', $input)) {
      $this->syncInstitutionParentRelationship($campaign_id, (string) $fields['subject_id'], $normalized['parent_subject_id']);
    }
    elseif (!$existing && $source_asset_type === InstitutionLibraryService::CAMPAIGN_SOURCE_ASSET_TYPE && $source_asset_id !== '') {
      $chain = $this->institutionLibrary->chain($source_asset_id);
      if (isset($chain[1])) {
        $parent = $this->resolveOrCreateInstitutionSubject($campaign_id, [
          'domain' => (string) $chain[1]['domain'],
          'display_name' => (string) $chain[1]['canonicalLabel'],
          'source_asset_type' => InstitutionLibraryService::CAMPAIGN_SOURCE_ASSET_TYPE,
          'source_asset_id' => (string) $chain[1]['canonicalSlug'],
        ], TRUE);
        $this->syncInstitutionParentRelationship($campaign_id, (string) $fields['subject_id'], (string) $parent['subject_id']);
        $normalized['parent_subject_id'] = (string) $parent['subject_id'];
      }
    }

    return $fields + [
      'parent_subject_id' => $normalized['parent_subject_id'],
    ];
  }

  /**
   * The institutions a campaign institution sits inside, nearest first.
   *
   * @return string[]
   *   Subject IDs, following institution_parent edges to the top.
   */
  public function loadInstitutionAncestorIds(int $campaign_id, string $subject_id): array {
    $ancestors = [];
    $current = trim($subject_id);
    while ($current !== '' && $this->relationshipManager->isRelationshipStorageReady()) {
      $parent = (string) $this->database->select('dc_campaign_relationships', 'r')
        ->fields('r', ['target_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('source_type', 'institution')
        ->condition('source_id', $current)
        ->condition('target_type', 'institution')
        ->condition('relationship_type', 'institution_parent')
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($parent === '' || $parent === $subject_id || in_array($parent, $ancestors, TRUE)) {
        break;
      }
      $ancestors[] = $parent;
      $current = $parent;
    }
    return $ancestors;
  }

  /**
   * Loads an existing campaign institution subject by stable subject id.
   *
   * @return array<string, mixed>
   *   Registry row fields.
   */
  public function loadInstitutionSubject(int $campaign_id, string $subject_id): array {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('Campaign id must be greater than zero.');
    }
    $subject_id = trim($subject_id);
    if ($subject_id === '') {
      throw new \InvalidArgumentException('Institution subject id is required.');
    }
    if (!$this->isSubjectRegistryReady()) {
      throw new \RuntimeException('Campaign subject registry storage is not installed.');
    }

    $existing = $this->database->select('dc_campaign_subject_registry', 'r')
      ->fields('r')
      ->condition('campaign_id', $campaign_id)
      ->condition('subject_kind', 'institution')
      ->condition('subject_id', $subject_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    if (!is_array($existing) || $existing === []) {
      throw new \InvalidArgumentException(sprintf('Campaign institution subject "%s" was not found.', $subject_id));
    }

    return $existing;
  }

  /**
   * Finds a campaign institution by its subject ID or source reference.
   */
  public function findInstitutionByReference(int $campaign_id, string $reference, bool $for_update = FALSE, bool $include_label = TRUE): ?array {
    if ($campaign_id <= 0 || $reference === '' || trim($reference) !== $reference) {
      throw new \InvalidArgumentException('campaign_institution_reference_invalid');
    }
    $query = $this->database->select('dc_campaign_subject_registry', 'r')
      ->fields('r')
      ->condition('r.campaign_id', $campaign_id)
      ->condition('r.subject_kind', 'institution');
    $source_reference = $query->andConditionGroup()
      ->condition('r.source_asset_type', [InstitutionLibraryService::CAMPAIGN_SOURCE_ASSET_TYPE, 'storyline_institution'], 'IN')
      ->condition('r.source_asset_id', $reference);
    $matches = $query->orConditionGroup()
      ->condition('r.subject_id', $reference)
      ->condition($source_reference);
    if ($include_label) {
      $matches->condition('r.normalized_label', $reference);
    }
    $query->condition($matches);
    $query->addExpression('CASE WHEN r.subject_id = :institution_reference THEN 0 ELSE 1 END', 'reference_rank', [':institution_reference' => $reference]);
    $query->orderBy('reference_rank')->range(0, 2);
    if ($for_update) {
      $query->forUpdate();
    }
    $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      return NULL;
    }
    if ($rows[0]['subject_id'] !== $reference && count($rows) > 1) {
      throw new \UnexpectedValueException('campaign_institution_reference_ambiguous:' . $reference);
    }
    unset($rows[0]['reference_rank']);
    return $rows[0];
  }

  /**
   * Reconciles the single active parent edge for a campaign institution subject.
   */
  protected function syncInstitutionParentRelationship(int $campaign_id, string $subject_id, string $parent_subject_id, bool $preserve_existing = FALSE): void {
    $subject_id = trim($subject_id);
    $parent_subject_id = trim($parent_subject_id);
    if ($subject_id === '' || !$this->relationshipManager->isRelationshipStorageReady()) {
      return;
    }

    if ($preserve_existing) {
      $existing = $this->database->select('dc_campaign_relationships', 'r')
        ->fields('r', ['id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('source_type', 'institution')
        ->condition('source_id', $subject_id)
        ->condition('target_type', 'institution')
        ->condition('relationship_type', 'institution_parent')
        ->range(0, 1)
        ->forUpdate()
        ->execute()
        ->fetchField();
      if ($existing !== FALSE) {
        return;
      }
      if ($parent_subject_id === $subject_id || in_array($subject_id, $this->loadInstitutionAncestorIds($campaign_id, $parent_subject_id), TRUE)) {
        throw new \DomainException('storyline_institution_parent_cycle:' . $subject_id . ':' . $parent_subject_id);
      }
    }
    else {
      $this->database->delete('dc_campaign_relationships')
        ->condition('campaign_id', $campaign_id)
        ->condition('source_type', 'institution')
        ->condition('source_id', $subject_id)
        ->condition('target_type', 'institution')
        ->condition('relationship_type', 'institution_parent')
        ->execute();
    }

    if ($parent_subject_id === '') {
      return;
    }

    $this->relationshipManager->upsertRuntimeRelationship($campaign_id, [
      'source_type' => 'institution',
      'source_id' => $subject_id,
      'target_type' => 'institution',
      'target_id' => $parent_subject_id,
      'relationship_type' => 'institution_parent',
      'status' => 'active',
      'relationship_state' => [
        'edge_kind' => 'institution_hierarchy',
        'source_scope' => 'subject_registry',
      ],
    ]);
  }

  /**
   * Loads one existing institution registry row by canonical subject identity.
   *
   * Provenance is tracked on the row, but it is not the row's identity. Matching
   * only on source assets can collapse distinct affiliations that share the same
   * upstream authoring asset or fail to reuse a pre-existing canonical row that
   * was created before provenance metadata was attached.
   *
   * @return array<string, mixed>|null
   *   Matching registry row or NULL when none exists.
   */
  protected function loadExistingInstitutionRegistryRow(int $campaign_id, string $subject_domain, string $normalized_label, bool $for_update = FALSE): ?array {
    $query = $this->database->select('dc_campaign_subject_registry', 'r')
      ->fields('r')
      ->condition('campaign_id', $campaign_id)
      ->condition('subject_kind', 'institution')
      ->condition('subject_domain', $subject_domain)
      ->condition('normalized_label', $normalized_label)
      ->range(0, 1);
    if ($for_update) {
      $query->forUpdate();
    }
    $existing = $query->execute()->fetchAssoc();

    return is_array($existing) && $existing !== [] ? $existing : NULL;
  }

  /**
   * Decodes a JSON payload into an array.
   *
   * @return array<string, mixed>
   *   Decoded associative array.
   */
  protected function decodeJsonColumn(mixed $value): array {
    if (is_array($value)) {
      return $value;
    }
    if (!is_string($value) || trim($value) === '') {
      return [];
    }

    $decoded = json_decode($value, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

}
