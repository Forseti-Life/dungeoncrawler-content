<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;

/**
 * Shares character creation wizard hardening flows across save surfaces.
 */
class CharacterWizardHardeningService {

  public function __construct(
    private CharacterManager $characterManager,
    private Connection $database,
    private CampaignCharacterRuntimeResolverService $runtimeResolver,
    private TimeInterface $time,
    private UuidInterface $uuid,
    private AccountProxyInterface $currentUser,
  ) {}

  /**
   * Preserve unlocked steps; reaching the review page is not final submission.
   */
  public function advanceProgress(array $character_data, int $submitted_step, bool $has_pending_selections): array {
    if ($submitted_step < 1 || $submitted_step > 8) {
      throw new \InvalidArgumentException('Character wizard submission step must be between 1 and 8.');
    }
    $was_complete = !empty($character_data['wizard_complete']);
    $character_data['step'] = min(8, max((int) ($character_data['step'] ?? 1), $submitted_step + 1));
    $character_data['wizard_complete'] = ($submitted_step === 8 || $was_complete) && !$has_pending_selections;
    return $character_data;
  }

  /**
   * Keep row readiness aligned with explicit wizard completion.
   *
   * @return array{status: int, lifecycle_state: string}
   *   Persistence fields shared by the wizard save surfaces.
   */
  public function getCompletionFields(array $character_data, int $campaign_id): array {
    if ($campaign_id === 0 && isset($character_data['actor_id'], $character_data['canonical_actor_version'], $character_data['canonical_definition'])) {
      return ['status' => 1, 'lifecycle_state' => 'canonical_template'];
    }
    $complete = !empty($character_data['wizard_complete']);
    return [
      'status' => $complete ? 1 : 0,
      'lifecycle_state' => $campaign_id > 0
        ? ($complete ? 'campaign_runtime' : 'campaign_draft')
        : ($complete ? 'ready_library' : 'draft_library'),
    ];
  }

  /**
   * Keep the nested wizard draft aligned with the latest top-level character data.
   */
  public function syncWizardDraftFromCharacterData(array $character_data): array {
    if (is_array($character_data['basicInfo'] ?? NULL)) {
      foreach (['name', 'concept', 'ancestry', 'heritage', 'background', 'class', 'alignment', 'deity', 'age', 'appearance', 'personality', 'backstory'] as $field) {
        if (array_key_exists($field, $character_data)) {
          $character_data['basicInfo'][$field] = $character_data[$field];
        }
      }
    }
    $wizard = [];
    foreach ($character_data as $key => $value) {
      if ($key === 'wizard') {
        continue;
      }
      $wizard[$key] = $value;
    }
    $character_data['wizard'] = $wizard;
    return $character_data;
  }

  /**
   * Ensure a campaign-created character points back to a canonical library row.
   */
  public function ensureCampaignCharacterHasCanonicalSource(int $character_id, int $campaign_id): void {
    $transaction = $this->database->startTransaction();
    try {
      $this->writeCampaignCharacterCanonicalSource($character_id, $campaign_id);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  private function writeCampaignCharacterCanonicalSource(int $character_id, int $campaign_id): void {
    if ($character_id <= 0 || $campaign_id <= 0) {
      return;
    }

    $record = $this->characterManager->loadCharacter($character_id);
    if (!$record || (int) ($record->campaign_id ?? 0) !== $campaign_id) {
      return;
    }

    $linked_character_id = (int) ($record->source_character_id ?? $record->character_id ?? 0);
    if ($linked_character_id > 0 && $linked_character_id !== (int) $record->id) {
      return;
    }

    $character_data = json_decode((string) ($record->character_data ?? '{}'), TRUE);
    if (!is_array($character_data)) {
      $character_data = [];
    }
    $schema_data = $this->characterManager->canonicalizeCharacterData($character_data);
    $hot = $this->characterManager->extractHotColumnsFromData($schema_data);
    $now = $this->time->getRequestTime();
    $library_instance_id = $this->uuid->generate();
    $portrait = NULL;
    $record_portrait = trim((string) ($record->portrait ?? ''));
    if ($record_portrait !== '') {
      $portrait = $record_portrait;
    }
    $default_locations = NULL;
    $record_default_locations = trim((string) ($record->default_locations ?? ''));
    if ($record_default_locations !== '') {
      $default_locations = $record_default_locations;
    }

    $library_row_id = (int) $this->database->insert('dc_campaign_characters')
      ->fields([
        'uuid' => $library_instance_id,
        'campaign_id' => 0,
        'character_id' => 0,
        'source_character_id' => NULL,
        'instance_id' => $library_instance_id,
        'uid' => (int) ($record->uid ?? $this->currentUser->id()),
        'name' => $schema_data['name'] ?: 'Unnamed Character',
        'level' => $schema_data['level'],
        'ancestry' => $schema_data['ancestry'] ?? '',
        'class' => $schema_data['class'] ?? '',
        'hp_current' => $hot['hp_current'],
        'hp_max' => $hot['hp_max'],
        'armor_class' => $hot['armor_class'],
        'experience_points' => (int) ($schema_data['experience_points'] ?? 0),
        'position_q' => 0,
        'position_r' => 0,
        'position_h3' => '',
        'last_room_id' => '',
        'character_data' => json_encode($schema_data, JSON_PRETTY_PRINT),
        'default_character_data' => json_encode($schema_data, JSON_PRETTY_PRINT),
        'default_locations' => $default_locations,
        'portrait' => $portrait,
        'location_type' => 'roster',
        'location_ref' => '',
        'role' => (string) ($record->role ?? 'player'),
        'type' => (string) ($record->type ?? 'pc'),
        'lifecycle_state' => 'ready_library',
        'status' => max(1, (int) ($record->status ?? 1)),
        'is_active' => 0,
        'created' => $now,
        'changed' => $now,
        'updated' => $now,
      ])
      ->execute();

    $library_record = $this->characterManager->loadCharacter($library_row_id);
    if (!$library_record) {
      throw new \RuntimeException('Canonical library character failed to reload after creation: ' . $library_row_id);
    }
    $runtime = $this->runtimeResolver->upsertRuntimeRecord($campaign_id, $record, $library_record);
    if (!is_array($runtime) || (int) ($runtime['id'] ?? 0) !== $character_id) {
      throw new \RuntimeException('Campaign runtime character failed to materialize after canonical creation: ' . $character_id);
    }

    $this->runtimeResolver->ensureCanonicalLibraryFollowerDataset($library_row_id);
  }

}
