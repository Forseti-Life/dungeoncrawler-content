<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\Actor\CampaignActorIdentityResolver;

/**
 * Normalizes campaign character runtime resolution onto one authoritative contract.
 *
 * This service owns the shared rules for:
 * - resolving the canonical source row for a selected character
 * - loading the active campaign runtime row
 * - materializing or updating the campaign runtime row
 * - resolving the authoritative starter/active room for campaign launch
 *
 * The goal is to keep character creation, campaign selection, and launch
 * bootstrap flows aligned to the same runtime record shape.
 */
class CampaignCharacterRuntimeResolverService {

  private const FOLLOWER_RUNTIME_ROLES = [
    'familiar',
    'animal_companion',
    'construct_companion',
    'eidolon',
  ];

  public function __construct(
    protected readonly Connection $database,
    protected readonly CharacterRepository $characterRepository,
    protected readonly InstitutionMembershipService $institutionMembership,
    protected readonly FollowerSubsystemService $followerSubsystem,
    protected readonly TimeInterface $time,
    protected readonly CampaignMembershipService $campaignMembership,
    protected readonly ?ActorCommandProcessor $actorCommands = NULL,
    protected readonly ?AccountInterface $principal = NULL,
    protected readonly ?\Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue $forestCaveDistrictQueue = NULL,
  ) {}

  /**
   * Resolve the starter/active room id for a campaign dungeon payload.
   */
  public function resolveStarterRoomIdForCampaign(int $campaign_id): string {
    if ($campaign_id <= 0) {
      return '';
    }

    $row = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['dungeon_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('level_id', 0)
      ->orderBy('updated', 'DESC')
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return '';
    }

    $decoded = json_decode((string) ($row['dungeon_data'] ?? '{}'), TRUE);
    if (!is_array($decoded)) {
      return '';
    }

    $active_room_id = trim((string) ($decoded['active_room_id'] ?? ''));
    if ($active_room_id !== '') {
      return $active_room_id;
    }

    $game_state_room_id = trim((string) ($decoded['game_state']['active_room_id'] ?? ''));
    if ($game_state_room_id !== '') {
      return $game_state_room_id;
    }

    foreach (($decoded['rooms'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      $room_id = trim((string) ($room['room_id'] ?? ''));
      if ($room_id !== '') {
        return $room_id;
      }
    }

    foreach ((array) ($decoded['room_ids'] ?? []) as $room_id) {
      $room_id = trim((string) $room_id);
      if ($room_id !== '') {
        return $room_id;
      }
    }

    return '';
  }

  /**
   * Load the current campaign runtime row matching a requested character identity.
   *
   * The requested character may be the campaign row id, canonical source id, or
   * the inferred instance id suffix.
   *
   * @param array<int,string> $extra_fields
   *   Additional dc_campaign_characters columns to select.
   */
  public function loadRuntimeRecord(int $campaign_id, int $requested_character_id, ?int $canonical_character_id = NULL, array $extra_fields = []): ?array {
    if ($campaign_id <= 0 || $requested_character_id <= 0) {
      return NULL;
    }

    $base_fields = [
      'id',
      'campaign_id',
      'character_id',
      'source_character_id',
      'instance_id',
      'uid',
      'name',
      'level',
      'ancestry',
      'class',
      'hp_current',
      'hp_max',
      'armor_class',
      'experience_points',
      'position_h3',
      'position_world_id',
      'position_level_id',
      'state_data',
      'character_data',
      'default_character_data',
      'default_locations',
      'portrait',
      'status',
      'is_active',
      'updated',
    ];
    $fields = array_values(array_unique(array_merge($base_fields, $extra_fields)));

    $query = $this->database->select('dc_campaign_characters', 'cc')
      ->fields('cc', $fields)
      ->condition('campaign_id', $campaign_id)
      ->condition('type', 'pc');

    $match = $query->orConditionGroup()
      ->condition('id', $requested_character_id)
      ->condition('source_character_id', $requested_character_id)
      ->condition('instance_id', sprintf('pc-%d-%d', $campaign_id, $requested_character_id));
    if ($canonical_character_id !== NULL && $canonical_character_id > 0 && $canonical_character_id !== $requested_character_id) {
      $match
        ->condition('source_character_id', $canonical_character_id)
        ->condition('instance_id', sprintf('pc-%d-%d', $campaign_id, $canonical_character_id));
    }

    $query->addExpression('CASE WHEN cc.id = :requested_character_id THEN 0 ELSE 1 END', 'requested_identity_rank', [':requested_character_id' => $requested_character_id]);
    $record = $query
      ->condition($match)
      ->orderBy('requested_identity_rank')
      ->orderBy('updated', 'DESC')
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    return $record ?: NULL;
  }

  /**
   * Initializes a campaign-created character without creating a library copy.
   */
  public function initializeCampaignCharacter(int $campaign_id, int $character_id, AccountInterface $principal, array $launch_context = []): array {
    if ($campaign_id <= 0 || $character_id <= 0) {
      throw new \InvalidArgumentException('Campaign and character are required.');
    }
    $transaction = $this->database->startTransaction();
    try {
      (new CampaignActorIdentityResolver($this->database))->lockCampaign($campaign_id);
      $row = $this->database->select('dc_campaign_characters', 'c')->fields('c')
        ->condition('id', $character_id)->condition('campaign_id', $campaign_id)
        ->condition('type', 'pc')->forUpdate()->execute()->fetchAssoc();
      if (!$row) {
        throw new \InvalidArgumentException('Campaign character not found.');
      }
      $instance_id = trim((string) ($row['instance_id'] ?? ''));
      $actor_uuid = trim((string) ($row['uuid'] ?? ''));
      if ($instance_id === '' || $actor_uuid === '') {
        throw new \UnexpectedValueException('campaign_actor_identity_invalid:' . $character_id);
      }
      $state = json_decode((string) ($row['state_data'] ?: '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
      $character = json_decode((string) ($row['character_data'] ?: '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($state) || !is_array($character)) {
        throw new \UnexpectedValueException('campaign_actor_identity_data_invalid:' . $instance_id);
      }
      if ($state === []) {
        $state = $character;
      }
      foreach (['campaignId' => (string) $campaign_id, 'instanceId' => $instance_id] as $key => $value) {
        if (isset($state[$key]) && (string) $state[$key] !== $value) {
          throw new \UnexpectedValueException('campaign_actor_pc_identity_conflict:' . $instance_id . ':' . $key);
        }
        $state[$key] = $value;
      }
      $location = $this->resolveRuntimeLocationFields($campaign_id, $row, (object) $row, $launch_context);
      $now = $this->time->getRequestTime();
      $authority = $this->actorCommands ?? \Drupal::service('dungeoncrawler_content.actor_command_processor');
      if (!$authority instanceof ActorCommandProcessor) {
        throw new \LogicException('campaign_actor_authority_unavailable');
      }
      $stored_location = array_intersect_key($location, array_flip([
        'position_h3',
        'position_world_id',
        'position_level_id',
      ]));
      $authority->initializeCampaignPc($campaign_id, $actor_uuid, $stored_location + [
        'state_data' => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'is_active' => 1,
        'joined' => (int) ($row['joined'] ?? 0) ?: $now,
        'updated' => $now,
      ], $principal);
      $this->campaignMembership->setCharacter($campaign_id, (int) $row['uid'], $character_id);
      $this->database->update('dc_campaigns')->fields(['status' => 'ready', 'changed' => $now])
        ->condition('id', $campaign_id)->execute();
      $this->institutionMembership->syncCampaignCharacterMemberships($campaign_id, $instance_id, $character);
      $result = $this->loadRuntimeRecord($campaign_id, $character_id);
      if ($result === NULL) {
        throw new \RuntimeException('campaign_actor_reload_failed:' . $character_id);
      }
      $this->assertRuntimePcIdentityContract($result, $campaign_id);
      $this->recordConfirmedPlayerEntry($campaign_id, $result);
      return $result;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Materialize or update the authoritative campaign runtime row.
   *
   * @param array<string,mixed> $launch_context
   *   Optional launch overrides. Recognized keys:
   *   - room_id
   *   - start_q
   *   - start_r
   *   - room_explicit
   *   - start_q_explicit
   *   - start_r_explicit
   *
   * @return array<string,mixed>|null
   *   The persisted runtime row, or NULL when the records are invalid.
   */
  public function upsertRuntimeRecord(int $campaign_id, object $selected_character, object $canonical_character, array $launch_context = [], ?AccountInterface $principal = NULL): ?array {
    $selected_campaign_id = (int) ($selected_character->campaign_id ?? 0);
    if ($selected_campaign_id > 0 && $selected_campaign_id !== $campaign_id) {
      throw new \DomainException('campaign_actor_cross_campaign_copy_forbidden');
    }
    if ($selected_campaign_id === $campaign_id && $campaign_id > 0) {
      $principal ??= $this->principal ?? \Drupal::currentUser();
      return $this->initializeCampaignCharacter($campaign_id, (int) ($selected_character->id ?? 0), $principal, $launch_context);
    }
    $transaction = $this->database->startTransaction();
    try {
      return $this->writeRuntimeRecord($campaign_id, $selected_character, $canonical_character, $launch_context, $principal ?? $this->principal ?? \Drupal::currentUser());
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  private function writeRuntimeRecord(int $campaign_id, object $selected_character, object $canonical_character, array $launch_context, AccountInterface $principal): ?array {
    if ($campaign_id <= 0) {
      return NULL;
    }

    $canonical_character_id = (int) ($canonical_character->id ?? 0);
    $selected_character_id = (int) ($selected_character->id ?? 0);
    if ($canonical_character_id <= 0 || $selected_character_id <= 0) {
      return NULL;
    }

    (new CampaignActorIdentityResolver($this->database))->lockCampaign($campaign_id);
    $existing_row = $this->loadRuntimeRecord($campaign_id, $selected_character_id, $canonical_character_id);
    if ($existing_row !== NULL) {
      return $this->initializeCampaignCharacter($campaign_id, (int) $existing_row['id'], $principal, $launch_context);
    }
    if ($selected_character_id !== $canonical_character_id || (int) ($selected_character->campaign_id ?? 0) !== 0) {
      throw new \DomainException('campaign_actor_source_identity_invalid');
    }

    $sources = [];
    foreach (array_unique([$canonical_character_id, $selected_character_id]) as $source_id) {
      $source = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c')->condition('id', $source_id)
        ->forUpdate()->execute()->fetchAssoc();
      if (!is_array($source)) {
        throw new \UnexpectedValueException('storyline_runtime_actor_source_missing:' . $source_id);
      }
      $sources[$source_id] = $source;
    }

    if ((int) $sources[$selected_character_id]['campaign_id'] === 0
      && ((int) $sources[$selected_character_id]['status'] !== 1
        || $sources[$selected_character_id]['lifecycle_state'] === 'draft_library')) {
      throw new \DomainException('campaign_actor_draft_source_forbidden:' . $selected_character_id);
    }

    $canonical_character = (object) $sources[$canonical_character_id];
    $character_data = json_decode((string) ($canonical_character->character_data ?: '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
    $default_character_data = json_decode((string) ($canonical_character->default_character_data ?: '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($character_data) || !is_array($default_character_data)) {
      throw new \UnexpectedValueException('campaign_actor_source_data_invalid:' . $canonical_character_id);
    }
    $character_data = $this->normalizeFollowerActorRecords($character_data, (string) $canonical_character_id);
    $default_character_data = $this->normalizeFollowerActorRecords($default_character_data, (string) $canonical_character_id);

    $hot = $this->characterRepository->resolveHotColumnsForRecord($canonical_character, $character_data);
    $location_fields = $this->resolveRuntimeLocationFields($campaign_id, NULL, $canonical_character, $launch_context);
    $instance_id = sprintf('pc-%d-%d', $campaign_id, $canonical_character_id);
    $runtime_state_data = $this->normalizePcRuntimeStateData($character_data, $campaign_id, $instance_id);
    $now = $this->time->getRequestTime();
    $portrait = trim((string) ($canonical_character->portrait ?? '')) ?: NULL;
    $default_locations = trim((string) ($canonical_character->default_locations ?? '')) ?: NULL;
    $fields = [
      'source_character_id' => $canonical_character_id,
      'instance_id' => $instance_id,
      'name' => (string) ($canonical_character->name ?? ('Character ' . $canonical_character_id)),
      'level' => (int) ($canonical_character->level ?? ($character_data['level'] ?? 1)),
      'ancestry' => (string) ($canonical_character->ancestry ?? ''),
      'class' => (string) ($canonical_character->class ?? ''),
      'hp_current' => $hot['hp_current'],
      'hp_max' => $hot['hp_max'],
      'armor_class' => $hot['armor_class'],
      'experience_points' => $hot['experience_points'],
      'position_h3' => $location_fields['position_h3'],
      'position_world_id' => $location_fields['position_world_id'],
      'position_level_id' => $location_fields['position_level_id'],
      'role' => 'player',
      'type' => 'pc',
      'lifecycle_state' => 'campaign_runtime',
      'state_data' => json_encode($runtime_state_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'character_data' => json_encode($character_data, JSON_UNESCAPED_UNICODE),
      'default_character_data' => json_encode($default_character_data, JSON_UNESCAPED_UNICODE),
      'default_locations' => $default_locations,
      'portrait' => $portrait,
      'is_active' => 1,
      // Joining makes this campaign's row active; the library row's archive
      // state is its own.
      'status' => 1,
      'joined' => $now,
      'updated' => $now,
    ];

    $authority = $this->actorCommands ?? \Drupal::service('dungeoncrawler_content.actor_command_processor');
    if (!$authority instanceof ActorCommandProcessor) {
      throw new \LogicException('campaign_actor_authority_unavailable');
    }
    $receipt = $authority->createPrepared('actor.campaign.instantiate', $fields + ['campaign_id' => $campaign_id], $principal);
    $selected_row_id = (int) ($receipt['actor_row_id'] ?? 0);
    if ($selected_row_id <= 0) {
      throw new \RuntimeException('campaign_actor_create_receipt_invalid');
    }

    $this->campaignMembership->setCharacter($campaign_id, (int) $canonical_character->uid, $selected_row_id);
    $this->database->update('dc_campaigns')
      ->fields([
        'status' => 'ready',
        'changed' => $now,
      ])
      ->condition('id', $campaign_id)
      ->execute();

    if ($instance_id !== '' && is_array($character_data)) {
      $this->institutionMembership->syncCampaignCharacterMemberships(
        $campaign_id,
        $instance_id,
        $character_data
      );
    }

    $runtime_record = $this->loadRuntimeRecord($campaign_id, $selected_row_id, $canonical_character_id);
    if (!$runtime_record) {
      throw new \RuntimeException(sprintf(
        'Runtime contract violation: failed to reload runtime row for campaign %d and character %d after upsert.',
        $campaign_id,
        $canonical_character_id
      ));
    }
    $this->assertRuntimePcIdentityContract($runtime_record, $campaign_id);
    $this->recordConfirmedPlayerEntry($campaign_id, $runtime_record);

    return $runtime_record;
  }

  /**
   * Queue neighbors only after the actor authority confirms player placement.
   */
  private function recordConfirmedPlayerEntry(int $campaign_id, array $record): void {
    $cell = strtolower(trim((string) ($record['position_h3'] ?? '')));
    $world = (string) ($record['position_world_id'] ?? '');
    if ($cell === '' || $world === '') {
      return;
    }
    $instance = (string) ($record['instance_id'] ?? '');
    $native = (new NativeRoomPositionResolver($this->database))->findTuple(
      $campaign_id, $world, (int) ($record['position_level_id'] ?? 0), $cell,
    );
    if ($native === NULL || $instance === '') {
      throw new \RuntimeException('campaign_pc_runtime_position_invalid');
    }
    if ($this->forestCaveDistrictQueue === NULL) {
      return;
    }
    $this->forestCaveDistrictQueue->confirmedPlayerMovement(
      $campaign_id,
      $world,
      (int) ($record['position_level_id'] ?? 0),
      [$cell],
    );
  }

  /**
   * Normalize embedded runtime state identity to campaign-instance truth.
   *
   * @param array<string,mixed> $state_data
   *   Character state payload selected for runtime persistence.
   *
   * @return array<string,mixed>
   *   State payload with enforced campaign/instance identity fields.
   */
  protected function normalizePcRuntimeStateData(array $state_data, int $campaign_id, string $instance_id): array {
    $state_data['campaignId'] = (string) $campaign_id;
    $state_data['instanceId'] = $instance_id;
    return $state_data;
  }

  /**
   * Rebuild persisted follower identities against the canonical owner row.
   *
   * Runtime rows retain mutable player state, but follower actor ownership is
   * stable canonical character identity rather than campaign-row identity.
   *
   * @param array<string,mixed> $character_data
   *   Character payload selected for persistence.
   *
   * @return array<string,mixed>
   *   Payload with canonical follower actor records.
   */
  private function normalizeFollowerActorRecords(array $character_data, string $canonical_character_id): array {
    if ($character_data === []) {
      return [];
    }
    return $this->followerSubsystem->backfillPersistedActorRecordsOnCharacterData(
      $character_data,
      $canonical_character_id
    )['character_data'];
  }

  /**
   * Enforce campaign-runtime PC identity contract for persisted state_data.
   *
   * @param array<string,mixed> $record
   *   Persisted runtime row from dc_campaign_characters.
   *
   * @throws \RuntimeException
   *   Thrown when embedded state identity drifts from authoritative row identity.
   */
  public function assertRuntimePcIdentityContract(array $record, int $campaign_id): void {
    $record_id = (int) ($record['id'] ?? 0);
    $record_campaign_id = (int) ($record['campaign_id'] ?? 0);
    $record_instance_id = trim((string) ($record['instance_id'] ?? ''));
    if ($record_id <= 0 || $record_campaign_id <= 0 || $record_instance_id === '') {
      throw new \RuntimeException(sprintf(
        'Runtime contract violation: incomplete runtime identity fields (row=%d campaign=%d instance_id="%s").',
        $record_id,
        $record_campaign_id,
        $record_instance_id
      ));
    }

    if ($record_campaign_id !== $campaign_id) {
      throw new \RuntimeException(sprintf(
        'Runtime contract violation: campaign mismatch on runtime row %d (expected=%d actual=%d).',
        $record_id,
        $campaign_id,
        $record_campaign_id
      ));
    }

    $state_data_raw = (string) ($record['state_data'] ?? '');
    $state_data = json_decode($state_data_raw, TRUE);
    if (!is_array($state_data)) {
      throw new \RuntimeException(sprintf(
        'Runtime contract violation: state_data must decode to object for runtime row %d.',
        $record_id
      ));
    }

    $state_campaign_id = trim((string) ($state_data['campaignId'] ?? ''));
    $state_instance_id = trim((string) ($state_data['instanceId'] ?? ''));
    if ($state_campaign_id !== (string) $campaign_id) {
      throw new \RuntimeException(sprintf(
        'Runtime contract violation: state_data.campaignId mismatch on runtime row %d (expected=%d actual="%s").',
        $record_id,
        $campaign_id,
        $state_campaign_id
      ));
    }
    if ($state_instance_id !== $record_instance_id) {
      throw new \RuntimeException(sprintf(
        'Runtime contract violation: state_data.instanceId mismatch on runtime row %d (expected="%s" actual="%s").',
        $record_id,
        $record_instance_id,
        $state_instance_id
      ));
    }
  }

  /**
   * Clone campaign-scoped follower NPC rows + portraits for a runtime selection.
   */
  protected function cloneCampaignScopedFollowerDataset(
    int $source_campaign_id,
    int $source_owner_row_id,
    int $target_campaign_id,
    int $target_owner_row_id,
    int $owner_character_id
  ): void {
    if ($source_campaign_id <= 0 || $target_campaign_id <= 0 || $source_owner_row_id <= 0 || $target_owner_row_id <= 0) {
      return;
    }

    $source_owner_row = $this->database->select('dc_campaign_characters', 'cc')
      ->fields('cc', ['id', 'character_data'])
      ->condition('campaign_id', $source_campaign_id)
      ->condition('id', $source_owner_row_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!$source_owner_row) {
      return;
    }

    $source_owner_data = json_decode((string) ($source_owner_row['character_data'] ?? '{}'), TRUE);
    if (!is_array($source_owner_data)) {
      $source_owner_data = [];
    }

    $follower_signals = $this->extractFollowerCloneSignals($source_owner_data);
    if ($follower_signals === []) {
      return;
    }

    $source_follower_rows = $this->loadSourceFollowerRowsForClone($source_campaign_id, $follower_signals, $owner_character_id);
    if ($source_follower_rows === []) {
      return;
    }
    $source_follower_rows = $this->selectBestFollowerRowsForClone($source_campaign_id, $source_follower_rows);
    if ($source_follower_rows === []) {
      return;
    }

    $now = $this->time->getRequestTime();
    foreach ($source_follower_rows as $source_row) {
      $source_row_id = (int) ($source_row['id'] ?? 0);
      if ($source_row_id <= 0) {
        continue;
      }

      $target_row_id = $this->upsertFollowerCloneRow(
        $target_campaign_id,
        $source_row,
        $owner_character_id,
        $now
      );
      if ($target_row_id <= 0) {
        continue;
      }
      $this->cloneCampaignCharacterPortraitLinks($source_campaign_id, $source_row_id, $target_campaign_id, $target_row_id);
    }
  }

  /**
   * Extract follower runtime identity signals from owner character data.
   *
   * @return array{instance_ids: array<int,string>, content_ids: array<int,string>, display_names: array<int,string>, roles: array<int,string>}
   */
  protected function extractFollowerCloneSignals(array $owner_character_data): array {
    $instance_ids = [];
    $content_ids = [];
    $display_names = [];
    $roles = [];

    $records = is_array($owner_character_data['follower_actor_records'] ?? NULL) ? $owner_character_data['follower_actor_records'] : [];
    if (is_array($owner_character_data['familiar']['actor_record'] ?? NULL)) {
      $records['familiar'] = $owner_character_data['familiar']['actor_record'];
    }
    if (is_array($owner_character_data['animal_companion']['actor_record'] ?? NULL)) {
      $records['animal_companion'] = $owner_character_data['animal_companion']['actor_record'];
    }
    if (is_array($owner_character_data['construct_companion']['actor_record'] ?? NULL)) {
      $records['construct_companion'] = $owner_character_data['construct_companion']['actor_record'];
    }
    if (is_array($owner_character_data['som_state']['eidolon']['actor_record'] ?? NULL)) {
      $records['eidolon'] = $owner_character_data['som_state']['eidolon']['actor_record'];
    }
    if ($records === []) {
      return [];
    }

    foreach ($records as $record) {
      if (!is_array($record)) {
        continue;
      }
      $instance_id = trim((string) ($record['instance_id'] ?? $record['entity_instance_id'] ?? ''));
      if ($instance_id !== '') {
        $instance_ids[] = $instance_id;
      }
      $content_id = trim((string) ($record['entity_ref']['content_id'] ?? ''));
      if ($content_id !== '') {
        $content_ids[] = $content_id;
      }
      $metadata = is_array($record['state']['metadata'] ?? NULL) ? $record['state']['metadata'] : [];
      $display_name = trim((string) ($metadata['display_name'] ?? $metadata['name'] ?? ''));
      if ($display_name !== '') {
        $display_names[] = $display_name;
      }
      $role = strtolower(trim((string) ($metadata['role'] ?? '')));
      if ($role !== '') {
        $roles[] = $role;
      }
    }

    return [
      'instance_ids' => array_values(array_unique($instance_ids)),
      'content_ids' => array_values(array_unique($content_ids)),
      'display_names' => array_values(array_unique($display_names)),
      'roles' => array_values(array_unique(array_filter($roles))),
    ];
  }

  /**
   * Load follower NPC rows from source campaign using extracted identity signals.
   *
   * @param array{instance_ids: array<int,string>, content_ids: array<int,string>, display_names: array<int,string>, roles: array<int,string>} $signals
   *
   * @return array<int,array<string,mixed>>
   */
  protected function loadSourceFollowerRowsForClone(int $source_campaign_id, array $signals, int $owner_character_id): array {
    $instance_candidates = array_values(array_unique(array_filter(array_map('strval', $signals['instance_ids']))));
    if ($instance_candidates === [] || $owner_character_id <= 0) {
      throw new \UnexpectedValueException('campaign_follower_instance_required:' . $owner_character_id);
    }

    $query = $this->database->select('dc_campaign_characters', 'cc')
      ->fields('cc')
      ->condition('campaign_id', $source_campaign_id)
      ->condition('type', 'npc');

    $query->condition('instance_id', $instance_candidates, 'IN');
    $query->condition('role', self::FOLLOWER_RUNTIME_ROLES, 'IN');
    // Only the owner's own followers: another player's may share a name.
    $query->condition('source_character_id', $owner_character_id);
    $query->orderBy('updated', 'DESC');
    $query->orderBy('id', 'DESC');

    return $this->requireExactFollowerInstances($query->execute()->fetchAll(\PDO::FETCH_ASSOC) ?: [], $instance_candidates);
  }

  /**
   * Upsert one follower runtime row into the target campaign as a full dataset.
   */
  protected function upsertFollowerCloneRow(int $target_campaign_id, array $source_row, int $owner_character_id, int $now): int {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('storyline_follower_clone_transaction_required');
    }
    if ($target_campaign_id > 0) {
      (new CampaignActorIdentityResolver($this->database))->lockCampaign($target_campaign_id);
    }
    $source_id = (int) ($source_row['id'] ?? 0);
    $matches = $this->database->select('dc_campaign_characters', 'cc')
      ->fields('cc')
      ->condition('campaign_id', $target_campaign_id)
      // Two players may each bring a follower with the same name and role;
      // the instance id is what tells them apart.
      ->condition('instance_id', (string) $source_row['instance_id'])
      ->range(0, 2)
      ->forUpdate()
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($matches) > 1) {
      throw new \UnexpectedValueException('storyline_follower_clone_target_ambiguous:' . $source_row['instance_id']);
    }
    $existing = $matches[0] ?? NULL;
    if (is_array($existing)) {
      if ($existing['instance_id'] !== $source_row['instance_id']) {
        throw new \UnexpectedValueException('storyline_follower_clone_target_identity_mismatch:' . $source_row['instance_id']);
      }
      $this->assertFollowerCloneUnbound($existing);
    }

    if ($target_campaign_id > 0 && is_array($existing)) {
      if ($owner_character_id <= 0 || (int) ($source_row['source_character_id'] ?? 0) !== $owner_character_id
        || (int) ($existing['source_character_id'] ?? 0) !== $owner_character_id
        || ($existing['type'] ?? NULL) !== 'npc') {
        throw new \DomainException('campaign_follower_identity_conflict:' . (string) $source_row['instance_id']);
      }
      return (int) $existing['id'];
    }

    $current_source = $this->database->select('dc_campaign_characters', 'cc')
      ->fields('cc')
      ->condition('id', $source_id)
      ->forUpdate()
      ->execute()->fetchAssoc();
    if (!is_array($current_source) || $current_source !== $source_row) {
      throw new \UnexpectedValueException('storyline_follower_clone_source_changed:' . $source_id);
    }
    $this->assertFollowerCloneUnbound($current_source);

    if ($owner_character_id <= 0 || (int) ($source_row['source_character_id'] ?? 0) !== $owner_character_id) {
      throw new \DomainException('campaign_follower_source_owner_conflict:' . (string) $source_row['instance_id']);
    }
    if (is_array($existing) && (int) $existing['id'] === $source_id) {
      return $source_id;
    }
    if (is_array($existing) && ((int) ($existing['source_character_id'] ?? 0) !== $owner_character_id
      || ($existing['type'] ?? NULL) !== 'npc' || ($existing['role'] ?? NULL) !== ($source_row['role'] ?? NULL))) {
      throw new \DomainException('campaign_follower_identity_conflict:' . (string) $source_row['instance_id']);
    }
    $state = json_decode((string) ($source_row['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
    $character = json_decode((string) ($source_row['character_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($state) || !is_array($character) || isset($state['_spawn'])
      || isset($state['source_canonical_actor_id']) || isset($character['source_canonical_actor_id'])) {
      throw new \DomainException('campaign_follower_source_identity_unsupported:' . (string) $source_row['instance_id']);
    }
    $marker = ['explicit_clone' => TRUE, 'source_character_id_role' => 'owner'];
    if (isset($state['_campaign_identity']) && $state['_campaign_identity'] !== $marker) {
      throw new \DomainException('campaign_follower_source_identity_conflict:' . (string) $source_row['instance_id']);
    }
    $state['_campaign_identity'] = $marker;
    if ((int) ($source_row['campaign_id'] ?? 0) !== $target_campaign_id) {
      unset($state['_campaign_owner_actor_id'], $character['_campaign_owner_actor_id']);
    }
    $fields = array_intersect_key($source_row, array_flip(ActorCommandProcessor::PREPARED_CREATES['actor.campaign.follower.create']));
    $fields['state_data'] = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $fields['character_data'] = json_encode($character, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    // Followers cloned into another campaign must not carry over stale room/hex
    // placement from the source campaign. They will be placed adjacent to owner.
    if ($target_campaign_id > 0) {
      $fields['position_h3'] = '';
      $fields['position_world_id'] = '';
      $fields['position_level_id'] = 0;
    }
    $fields['source_character_id'] = $owner_character_id;
    $fields['campaign_id'] = $target_campaign_id;
    $fields['updated'] = $now;
    $authority = $this->actorCommands ?? \Drupal::service('dungeoncrawler_content.actor_command_processor');
    $principal = $this->principal ?? \Drupal::currentUser();
    if (!$authority instanceof ActorCommandProcessor) {
      throw new \LogicException('campaign_actor_authority_unavailable');
    }
    if (is_array($existing)) {
      $refresh = $fields;
      unset($refresh['campaign_id'], $refresh['instance_id'], $refresh['source_character_id'], $refresh['type']);
      $authority->refreshFollowerActor((string) $existing['uuid'], (int) $existing['version'], $target_campaign_id, $refresh, $principal);
      return (int) $existing['id'];
    }
    $command = $target_campaign_id === 0 ? 'actor.library.follower.create' : 'actor.campaign.follower.create';
    $receipt = $authority->createPrepared($command, $fields, $principal);
    $id = (int) ($receipt['actor_row_id'] ?? 0);
    if ($id <= 0) {
      throw new \UnexpectedValueException('campaign_follower_identity_invalid:' . (string) $source_row['instance_id']);
    }
    return $id;
  }

  private function assertFollowerCloneUnbound(array $row): void {
    // Campaign follower rows are editable instances.
  }

  /**
   * Clone portrait image links for one campaign character row.
   */
  protected function cloneCampaignCharacterPortraitLinks(int $source_campaign_id, int $source_character_id, int $target_campaign_id, int $target_character_id): void {
    if ($source_campaign_id <= 0 || $target_campaign_id < 0 || $source_character_id <= 0 || $target_character_id <= 0) {
      return;
    }

    $source_links = $this->database->select('dc_generated_image_links', 'l')
      ->fields('l')
      ->condition('campaign_id', $source_campaign_id)
      ->condition('table_name', 'dc_campaign_characters')
      ->condition('object_id', (string) $source_character_id)
      ->condition('slot', 'portrait')
      ->orderBy('is_primary', 'DESC')
      ->orderBy('created', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    if ($source_links === []) {
      $source_links = $this->database->select('dc_generated_image_links', 'l')
        ->fields('l')
        ->isNull('campaign_id')
        ->condition('table_name', 'dc_campaign_characters')
        ->condition('object_id', (string) $source_character_id)
        ->condition('slot', 'portrait')
        ->orderBy('is_primary', 'DESC')
        ->orderBy('created', 'DESC')
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }
    if ($source_links === []) {
      return;
    }

    $existing = $this->database->select('dc_generated_image_links', 'l')
      ->fields('l', ['image_id', 'slot', 'variant'])
      ->condition('campaign_id', $target_campaign_id)
      ->condition('table_name', 'dc_campaign_characters')
      ->condition('object_id', (string) $target_character_id)
      ->condition('slot', 'portrait')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    $existing_keys = [];
    foreach ($existing as $row) {
      $existing_keys[(int) ($row['image_id'] ?? 0) . '|' . (string) ($row['slot'] ?? '') . '|' . (string) ($row['variant'] ?? '')] = TRUE;
    }

    $now = $this->time->getRequestTime();
    foreach ($source_links as $link) {
      $image_id = (int) ($link['image_id'] ?? 0);
      $slot = (string) ($link['slot'] ?? 'portrait');
      $variant = (string) ($link['variant'] ?? 'original');
      $key = $image_id . '|' . $slot . '|' . $variant;
      if ($image_id <= 0 || isset($existing_keys[$key])) {
        continue;
      }
      $this->database->insert('dc_generated_image_links')
        ->fields([
          'image_id' => $image_id,
          'scope_type' => (string) ($link['scope_type'] ?? 'campaign'),
          'campaign_id' => $target_campaign_id,
          'table_name' => 'dc_campaign_characters',
          'object_id' => (string) $target_character_id,
          'slot' => $slot,
          'variant' => $variant,
          'is_primary' => (int) ($link['is_primary'] ?? 1),
          'sort_weight' => (int) ($link['sort_weight'] ?? 0),
          'visibility' => (string) ($link['visibility'] ?? 'owner'),
          'created' => $now,
          'updated' => $now,
        ])
        ->execute();
      $existing_keys[$key] = TRUE;
    }
  }

  /**
   * Keep one source follower row per exact runtime instance.
   *
   * @param array<int,array<string,mixed>> $rows
   *   Candidate source follower rows.
   *
   * @return array<int,array<string,mixed>>
   *   Reduced best-row set for cloning.
   */
  protected function selectBestFollowerRowsForClone(int $source_campaign_id, array $rows): array {
    $best = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $key = (string) ($row['instance_id'] ?? '');
      if ($key === '' || trim($key) !== $key) {
        throw new \UnexpectedValueException('campaign_follower_instance_invalid');
      }
      if (isset($best[$key])) {
        throw new \UnexpectedValueException('campaign_follower_instance_ambiguous:' . $key);
      }
      $best[$key] = $row;
    }

    return array_values($best);
  }

  /**
   * Score a follower clone source row by portrait completeness/authority.
   */
  protected function scoreFollowerCloneSourceRow(int $source_campaign_id, array $row): int {
    $score = 0;
    if (trim((string) ($row['portrait'] ?? '')) !== '') {
      $score += 16;
    }
    if ((int) ($row['source_character_id'] ?? 0) > 0) {
      $score += 1;
    }

    $row_id = (int) ($row['id'] ?? 0);
    if ($row_id > 0) {
      $link_exists = (bool) $this->database->select('dc_generated_image_links', 'l')
        ->fields('l', ['id'])
        ->condition('l.table_name', 'dc_campaign_characters')
        ->condition('l.object_id', (string) $row_id)
        ->condition('l.slot', 'portrait')
        ->condition('l.campaign_id', $source_campaign_id)
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if (!$link_exists) {
        $link_exists = (bool) $this->database->select('dc_generated_image_links', 'l')
          ->fields('l', ['id'])
          ->condition('l.table_name', 'dc_campaign_characters')
          ->condition('l.object_id', (string) $row_id)
          ->condition('l.slot', 'portrait')
          ->range(0, 1)
          ->isNull('campaign_id')
          ->execute()
          ->fetchField();
      }
      if ($link_exists) {
        $score += 8;
      }
    }

    return $score;
  }

  /**
   * Resolve authoritative location fields for a runtime row.
   *
   * @param array<string,mixed>|null $existing_row
   *   Existing runtime row if present.
   * @param array<string,mixed> $launch_context
   *   Optional launch overrides.
   *
   * @return array{position_h3:string,position_world_id:string,position_level_id:int}
   *   Normalized location fields.
   */
  protected function resolveRuntimeLocationFields(int $campaign_id, ?array $existing_row, object $selected_character, array $launch_context = []): array {
    $campaign_json = $this->database->select('dc_campaigns', 'c')->fields('c', ['campaign_data'])
      ->condition('id', $campaign_id)->range(0, 1)->execute()->fetchField();
    $campaign = is_string($campaign_json) ? json_decode($campaign_json, TRUE, 512, JSON_THROW_ON_ERROR) : NULL;
    if (($campaign['profile']['content_profile_id'] ?? NULL) === 'forest-cave-generated-v1') {
      return $this->generatedCampaignArrival($campaign_id, $campaign, $existing_row);
    }
    $resolver = new NativeRoomPositionResolver($this->database);
    if (is_array($existing_row)) {
      $resolved = $this->resolveStartTupleLocation(
        $campaign_id,
        $resolver,
        (string) ($existing_row['position_world_id'] ?? ''),
        $existing_row['position_level_id'] ?? NULL,
        (string) ($existing_row['position_h3'] ?? ''),
      );
      if ($resolved !== NULL) {
        return $resolved;
      }
    }
    $start_location = is_array($campaign['profile']['launch_policy']['start_location'] ?? NULL)
      ? $campaign['profile']['launch_policy']['start_location']
      : [];
    $resolved = $this->resolveStartTupleLocation(
      $campaign_id,
      $resolver,
      (string) ($start_location['world_id'] ?? ''),
      $start_location['level_id'] ?? NULL,
      (string) ($start_location['tactical_hex_id'] ?? ''),
    );
    if ($resolved !== NULL) {
      return $resolved;
    }
    $position_h3 = '';
    if ($position_h3 === '') {
      $maps = $this->database->select('dc_campaign_maps', 'm')
        ->fields('m', ['dungeon_id', 'world_id', 'level_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('world_id', 'Forseti')
        ->condition('level_id', 0)
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      if (count($maps) === 1) {
        $anchors = $this->database->select('dungeoncrawler_content_h3_room_anchors', 'a')
          ->fields('a', ['h3_index'])
          ->condition('dungeon_id', (string) $maps[0]['dungeon_id'])
          ->condition('h3_resolution', 14)
          ->range(0, 2)
          ->execute()
          ->fetchCol();
        if (count($anchors) === 1) {
          $position_h3 = strtolower(trim((string) $anchors[0]));
        }
      }
    }
    if ($position_h3 === '') {
      throw new \RuntimeException(sprintf('Unable to resolve canonical H3 placement for campaign %d.', $campaign_id));
    }
    $native = $resolver->findTuple(
      $campaign_id,
      'Forseti',
      0,
      $position_h3,
    );
    if (!is_array($native)) {
      throw new \RuntimeException(sprintf('Unable to resolve canonical H3 %s in campaign %d.', $position_h3, $campaign_id));
    }
    $map = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['world_id', 'level_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', (string) $native['dungeon_id'])
      ->range(0, 1)
      ->execute()->fetchAssoc();
    if (!is_array($map) || trim((string) ($map['world_id'] ?? '')) === '') {
      throw new \RuntimeException(sprintf('H3 %s in campaign %d has no world/level.', $position_h3, $campaign_id));
    }
    return [
      'position_h3' => $position_h3,
      'position_world_id' => (string) $map['world_id'],
      'position_level_id' => (int) $map['level_id'],
    ];
  }

  /**
   * Resolve a world/level/tactical-hex tuple through the native position resolver.
   *
   * @return array{position_h3:string,position_world_id:string,position_level_id:int}|null
   *   Normalized location fields, or NULL when the tuple is not resolvable.
   */
  private function resolveStartTupleLocation(int $campaign_id, NativeRoomPositionResolver $resolver, string $world_id, mixed $level_id, string $h3): ?array {
    $world_id = trim($world_id);
    $h3 = strtolower(trim($h3));
    if ($world_id === '' || (!is_int($level_id) && !(is_string($level_id) && preg_match('/^-?\d+$/D', $level_id)))) {
      return NULL;
    }
    if (!preg_match('/^[0-9a-f]{15}$/D', $h3)) {
      return NULL;
    }
    $level = (int) $level_id;
    $tuple = $resolver->findTuple($campaign_id, $world_id, $level, $h3);
    if (!is_array($tuple)) {
      return NULL;
    }
    if (!$this->tupleIsValidWalkableLocation($campaign_id, $world_id, $level, $h3, (string) ($tuple['room_id'] ?? ''))) {
      return NULL;
    }
    return [
      'position_h3' => $h3,
      'position_world_id' => $world_id,
      'position_level_id' => $level,
    ];
  }

  /**
   * Validate a resolved start tuple against district layer metadata and terrain.
   */
  private function tupleIsValidWalkableLocation(int $campaign_id, string $world_id, int $level, string $h3, string $room_id): bool {
    if ($campaign_id <= 0 || $room_id === '') {
      return FALSE;
    }
    $row = $this->database->select('dc_campaign_districts', 'd')
      ->fields('d', ['layout_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      return FALSE;
    }
    $layout = json_decode((string) ($row['layout_data'] ?? '{}'), TRUE);
    if (!is_array($layout)) {
      return FALSE;
    }
    if (array_key_exists('world_id', $layout) && trim((string) $layout['world_id']) !== $world_id) {
      return FALSE;
    }
    if (array_key_exists('level_id', $layout) && (int) $layout['level_id'] !== $level) {
      return FALSE;
    }
    $impassable = ['void', 'wall', 'solid_rock', 'chasm', 'pit', 'noplatform', 'open_air'];
    foreach ((is_array($layout['hexes'] ?? NULL) ? $layout['hexes'] : []) as $hex) {
      if (!is_array($hex)) {
        continue;
      }
      $hex_h3 = strtolower(trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? '')));
      if ($hex_h3 !== $h3) {
        continue;
      }
      $terrain = strtolower(trim((string) ($hex['terrain_type'] ?? '')));
      return $terrain === '' || !in_array($terrain, $impassable, TRUE);
    }
    return FALSE;
  }

  /**
   * Resolve only the ready campaign-private canonical entrance or saved tuple.
   */
  private function generatedCampaignArrival(int $campaign_id, array $campaign, ?array $existing): array {
    if (is_string($existing['position_h3'] ?? NULL) && $existing['position_h3'] !== '') {
      $world = (string) ($existing['position_world_id'] ?? '');
      $level = (int) ($existing['position_level_id'] ?? 0);
      $cell = (string) $existing['position_h3'];
      $native = (new NativeRoomPositionResolver($this->database))->findTuple($campaign_id, $world, $level, $cell);
      if ($native === NULL) {
        throw new \RuntimeException('forest_cave_pc_saved_position_invalid');
      }
      $runtime_id = $native['dungeon_id'];
    }
    else {
      $runtime_id = $campaign['profile']['launch_policy']['default_active_dungeon_id'] ?? NULL;
      if (!is_string($runtime_id) || $runtime_id === '') {
        throw new \RuntimeException('forest_cave_pc_launch_identity_missing');
      }
      $maps = $this->database->select('dc_campaign_maps', 'm')->fields('m', ['source_dungeon_id', 'world_id', 'level_id'])
        ->condition('campaign_id', $campaign_id)->condition('dungeon_id', $runtime_id)
        ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if (count($maps) !== 1) {
        throw new \RuntimeException('forest_cave_pc_launch_map_invalid');
      }
      $rows = $this->database->select('dc_forest_cave_district_sources', 's')->fields('s')
        ->condition('campaign_id', $campaign_id)->condition('source_id', $maps[0]['source_dungeon_id'])
        ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if (count($rows) !== 1 || !hash_equals((string) $rows[0]['payload_hash'], hash('sha256', (string) $rows[0]['source_payload']))) {
        throw new \RuntimeException('forest_cave_pc_launch_source_invalid');
      }
      $snapshot = json_decode((string) $rows[0]['source_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      $world = (string) $maps[0]['world_id'];
      $level = (int) $maps[0]['level_id'];
      $cell = $snapshot['proposal']['entrance_cell'] ?? NULL;
      if (!is_string($cell) || ($snapshot['request']['campaign_id'] ?? NULL) !== $campaign_id
        || ($snapshot['request']['world_id'] ?? NULL) !== $world || ($snapshot['request']['level_id'] ?? NULL) !== $level) {
        throw new \RuntimeException('forest_cave_pc_launch_source_scope_invalid');
      }
      $native = (new NativeRoomPositionResolver($this->database))->findTuple($campaign_id, $world, $level, $cell);
      if ($native === NULL || $native['dungeon_id'] !== $runtime_id) {
        throw new \RuntimeException('forest_cave_pc_launch_position_unmapped');
      }
    }
    $ready = $this->database->select('dungeoncrawler_content_district_jobs', 'j')
      ->condition('campaign_id', $campaign_id)->condition('receipt_ref', $runtime_id)
      ->condition('world_id', $world)->condition('level_id', $level)
      ->condition('status', 'ready')->condition('readiness_status', 'ready')
      ->countQuery()->execute()->fetchField();
    if ((int) $ready !== 1) {
      throw new \RuntimeException('forest_cave_pc_launch_district_not_ready');
    }
    return ['position_h3' => $cell, 'position_world_id' => $world, 'position_level_id' => $level];
  }

  /**
   * Read the authored primary waypoint in the selected campaign entry room.
   */
  private function primaryCampaignArrival(int $campaign_id, string $room_id): ?array {
    $contents = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['contents_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->range(0, 2)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($contents) !== 1) {
      throw new \RuntimeException(sprintf('Campaign %d room %s contents are missing or ambiguous.', $campaign_id, $room_id));
    }
    $decoded = json_decode((string) $contents[0]['contents_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded) || !is_array($decoded['entities'] ?? NULL) || !array_is_list($decoded['entities'])) {
      throw new \RuntimeException(sprintf('Campaign %d room %s contents are invalid.', $campaign_id, $room_id));
    }
    return NavigationService::primaryCampaignArrival($decoded['entities'], $room_id);
  }

  /**
   * Resolve campaign profile/default active room without content hard-codes.
   */
  protected function resolveCampaignProfileDefaultRoomId(int $campaign_id): string {
    if ($campaign_id <= 0) {
      return '';
    }

    $campaign = $this->database->select('dc_campaigns', 'c')
      ->fields('c', ['campaign_data'])
      ->condition('id', $campaign_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($campaign)) {
      return '';
    }

    $campaign_data = json_decode((string) ($campaign['campaign_data'] ?? '{}'), TRUE);
    if (!is_array($campaign_data)) {
      return '';
    }

    foreach ([
      trim((string) ($campaign_data['state']['active']['room_id'] ?? '')),
      trim((string) ($campaign_data['profile']['launch_policy']['default_active_room_id'] ?? '')),
      trim((string) ($campaign_data['profile']['narrative_hub_policy']['primary_room_id'] ?? '')),
    ] as $candidate) {
      if ($candidate !== '') {
        return $candidate;
      }
    }

    return '';
  }

  /**
   * Ensure canonical library owner/follower linkage with full follower rows.
   *
   * @return array<int,array{source_row_id:int,target_row_id:int}>
   *   Source-to-target clone mapping for follower rows.
   */
  public function ensureCanonicalLibraryFollowerDataset(int $library_character_id, ?int $source_campaign_id = NULL): array {
    if ($source_campaign_id !== NULL) {
      throw new \InvalidArgumentException('campaign_followers_cannot_be_published');
    }
    $transaction = $this->database->startTransaction();
    try {
      return $this->writeCanonicalLibraryFollowerDataset($library_character_id, $source_campaign_id);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  private function writeCanonicalLibraryFollowerDataset(int $library_character_id, ?int $source_campaign_id): array {
    if ($library_character_id <= 0) {
      return [];
    }

    $owner_row = $this->database->select('dc_campaign_characters', 'cc')
      ->fields('cc', ['id', 'campaign_id', 'character_data'])
      ->condition('id', $library_character_id)
      ->condition('campaign_id', 0)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!$owner_row) {
      return [];
    }

    $owner_data = json_decode((string) ($owner_row['character_data'] ?? '{}'), TRUE);
    if (!is_array($owner_data)) {
      $owner_data = [];
    }

    $backfill = $this->followerSubsystem->backfillPersistedActorRecordsOnCharacterData($owner_data, (string) $library_character_id);
    if (!empty($backfill['updated'])) {
      $owner_data = is_array($backfill['character_data'] ?? NULL) ? $backfill['character_data'] : $owner_data;
      $owner_json = json_encode($owner_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
      $now = $this->time->getRequestTime();
      $this->database->update('dc_campaign_characters')
        ->fields([
          'character_data' => $owner_json,
          'default_character_data' => $owner_json,
          'changed' => $now,
          'updated' => $now,
        ])
        ->condition('id', $library_character_id)
        ->condition('campaign_id', 0)
        ->execute();
    }

    $follower_signals = $this->extractFollowerCloneSignals($owner_data);
    if ($follower_signals === []) {
      return [];
    }

    $source_follower_rows = $this->loadSourceFollowerRowsForCanonicalLibraryClone($follower_signals, $library_character_id);
    if ($source_follower_rows === []) {
      return [];
    }

    $source_follower_rows = $this->selectBestFollowerRowsAcrossCampaigns($source_follower_rows, $source_campaign_id);
    if ($source_follower_rows === []) {
      return [];
    }

    $now = $this->time->getRequestTime();
    $cloned = [];
    foreach ($source_follower_rows as $source_row) {
      $source_row_id = (int) ($source_row['id'] ?? 0);
      if ($source_row_id <= 0) {
        continue;
      }

      $target_row_id = $this->upsertFollowerCloneRow(0, $source_row, $library_character_id, $now);
      if ($target_row_id <= 0) {
        continue;
      }

      $source_campaign_id = (int) ($source_row['campaign_id'] ?? 0);
      if ($source_campaign_id > 0 && $target_row_id !== $source_row_id) {
        $this->cloneCampaignCharacterPortraitLinks($source_campaign_id, $source_row_id, 0, $target_row_id);
      }

      $cloned[] = [
        'source_row_id' => $source_row_id,
        'target_row_id' => $target_row_id,
      ];
    }

    return $cloned;
  }

  /**
   * Load candidate follower rows for canonical-library synchronization.
   *
   * @param array{instance_ids: array<int,string>, content_ids: array<int,string>, display_names: array<int,string>, roles: array<int,string>} $signals
   *   Extracted follower identity signals from owner character_data.
   *
   * @return array<int,array<string,mixed>>
   *   Candidate follower rows from the library.
   */
  protected function loadSourceFollowerRowsForCanonicalLibraryClone(array $signals, int $owner_character_id): array {
    $instance_candidates = array_values(array_unique(array_filter(array_map('strval', $signals['instance_ids']))));
    if ($owner_character_id <= 0 || $instance_candidates === []) {
      throw new \UnexpectedValueException('campaign_follower_instance_required:' . $owner_character_id);
    }

    $query = $this->database->select('dc_campaign_characters', 'cc')
      ->fields('cc')
      ->condition('campaign_id', 0)
      ->condition('type', 'npc')
      ->condition('role', self::FOLLOWER_RUNTIME_ROLES, 'IN')
      ->condition('source_character_id', $owner_character_id)
      ->condition('instance_id', $instance_candidates, 'IN')
      ->orderBy('updated', 'DESC')
      ->orderBy('id', 'DESC');

    return $this->requireExactFollowerInstances($query->execute()->fetchAll(\PDO::FETCH_ASSOC) ?: [], $instance_candidates);
  }

  private function requireExactFollowerInstances(array $rows, array $instance_ids): array {
    foreach ($rows as $row) {
      if (!in_array($row['instance_id'] ?? NULL, $instance_ids, TRUE)) {
        throw new \UnexpectedValueException('campaign_follower_instance_identity_mismatch:' . (string) ($row['instance_id'] ?? ''));
      }
    }
    return $rows;
  }

  /**
   * Select the explicitly scoped follower, or the library row if present.
   *
   * @param array<int,array<string,mixed>> $rows
   *   Candidate follower rows.
   *
   * @return array<int,array<string,mixed>>
   *   Reduced best-row set for cloning.
   */
  protected function selectBestFollowerRowsAcrossCampaigns(array $rows, ?int $source_campaign_id = NULL): array {
    $candidates = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        throw new \UnexpectedValueException('campaign_follower_source_invalid');
      }
      $key = (string) ($row['instance_id'] ?? '');
      if ($key === '' || trim($key) !== $key) {
        throw new \UnexpectedValueException('campaign_follower_instance_invalid');
      }
      $scope = (int) ($row['campaign_id'] ?? -1);
      if ($scope < 0 || isset($candidates[$key][$scope])) {
        throw new \UnexpectedValueException('campaign_follower_source_ambiguous:' . $key);
      }
      $candidates[$key][$scope] = $row;
    }
    $selected = [];
    foreach ($candidates as $key => $scopes) {
      if ($source_campaign_id !== NULL && isset($scopes[$source_campaign_id])) {
        $selected[] = $scopes[$source_campaign_id];
      }
      elseif (isset($scopes[0])) {
        $selected[] = $scopes[0];
      }
      elseif ($source_campaign_id === NULL && count($scopes) === 1) {
        $selected[] = reset($scopes);
      }
      else {
        throw new \UnexpectedValueException('campaign_follower_source_ambiguous:' . $key);
      }
    }
    return $selected;
  }

  /**
   * Resolve room-owned endpoint H3 index from canonical sparse room-cell rows.
   */
  protected function lookupRoomHexH3IndexRes14(string $room_id, int $q, int $r): string {
    $room_id = trim($room_id);
    if ($room_id === '') {
      return '';
    }
    $row = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['h3_index'])
      ->condition('room_id', $room_id)
      ->condition('source_q', $q)
      ->condition('source_r', $r)
      ->condition('cell_role', ['room_hex', 'entry_gateway', 'exit_gateway'], 'IN')
      ->orderBy('h3_resolution', 'DESC')
      ->orderBy('id', 'ASC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    return is_array($row)
      ? strtolower(trim((string) ($row['h3_index'] ?? '')))
      : '';
  }

  /**
   * Resolve a deterministic default room placement from sparse canonical cells.
   *
   * @return array{q:int,r:int,h3_index_res14:string}|null
   *   Canonical placement or NULL when unresolved.
   */
  protected function resolveDefaultRoomPlacementFromSparseStorage(string $room_id, int $preferred_q, int $preferred_r): ?array {
    $room_id = trim($room_id);
    if ($room_id === '') {
      return NULL;
    }

    $rows = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['source_q', 'source_r', 'h3_index', 'cell_role'])
      ->condition('room_id', $room_id)
      ->condition('h3_resolution', 14)
      ->condition('cell_role', ['entry_gateway', 'room_hex', 'exit_gateway'], 'IN')
      ->orderBy('id', 'ASC')
      ->execute()
      ->fetchAll();
    if ($rows === []) {
      return NULL;
    }

    foreach ($rows as $row) {
      $q = (int) ($row->source_q ?? 0);
      $r = (int) ($row->source_r ?? 0);
      if ($q !== $preferred_q || $r !== $preferred_r) {
        continue;
      }
      $h3_index = strtolower(trim((string) ($row->h3_index ?? '')));
      if ($this->isCanonicalH3IndexValue($h3_index)) {
        return ['q' => $q, 'r' => $r, 'h3_index_res14' => $h3_index];
      }
    }

    foreach ($rows as $row) {
      if (strtolower(trim((string) ($row->cell_role ?? ''))) !== 'entry_gateway') {
        continue;
      }
      $h3_index = strtolower(trim((string) ($row->h3_index ?? '')));
      if (!$this->isCanonicalH3IndexValue($h3_index)) {
        continue;
      }
      return [
        'q' => (int) ($row->source_q ?? 0),
        'r' => (int) ($row->source_r ?? 0),
        'h3_index_res14' => $h3_index,
      ];
    }

    foreach ($rows as $row) {
      $h3_index = strtolower(trim((string) ($row->h3_index ?? '')));
      if (!$this->isCanonicalH3IndexValue($h3_index)) {
        continue;
      }
      return [
        'q' => (int) ($row->source_q ?? 0),
        'r' => (int) ($row->source_r ?? 0),
        'h3_index_res14' => $h3_index,
      ];
    }

    return NULL;
  }

  /**
   * Resolve room entry placement using canonical room-anchor or entry gateway rows.
   *
   * @return array{q:int,r:int,h3_index_res14:string}|null
   *   Canonical entry placement, or NULL when unresolved.
   */
  protected function resolveRoomEntryPlacementFromSparseStorage(string $room_id): ?array {
    $room_id = trim($room_id);
    if ($room_id === '') {
      return NULL;
    }

    $anchor_row = $this->database->select('dungeoncrawler_content_h3_room_anchors', 'a')
      ->fields('a', ['reference_q', 'reference_r', 'h3_index'])
      ->condition('room_id', $room_id)
      ->condition('h3_resolution', 14)
      ->orderBy('id', 'ASC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (is_array($anchor_row)) {
      $anchor_h3 = strtolower(trim((string) ($anchor_row['h3_index'] ?? '')));
      if ($this->isCanonicalH3IndexValue($anchor_h3)) {
        return [
          'q' => (int) ($anchor_row['reference_q'] ?? 0),
          'r' => (int) ($anchor_row['reference_r'] ?? 0),
          'h3_index_res14' => $anchor_h3,
        ];
      }
    }

    $entry_row = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['source_q', 'source_r', 'h3_index'])
      ->condition('room_id', $room_id)
      ->condition('h3_resolution', 14)
      ->condition('cell_role', 'entry_gateway')
      ->orderBy('id', 'ASC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (is_array($entry_row)) {
      $entry_h3 = strtolower(trim((string) ($entry_row['h3_index'] ?? '')));
      if ($this->isCanonicalH3IndexValue($entry_h3)) {
        return [
          'q' => (int) ($entry_row['source_q'] ?? 0),
          'r' => (int) ($entry_row['source_r'] ?? 0),
          'h3_index_res14' => $entry_h3,
        ];
      }
    }

    return NULL;
  }

  /**
   * Canonical H3 index guard used by runtime placement normalization.
   */
  protected function isCanonicalH3IndexValue(string $h3_index): bool {
    if ($h3_index === '') {
      return FALSE;
    }
    return (bool) preg_match('/^[0-9a-f]{15,16}$/', strtolower(trim($h3_index)));
  }

}
