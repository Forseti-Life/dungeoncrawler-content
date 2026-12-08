<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Actor;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\ActorDocumentConverter;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\FollowerSubsystemService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\StorylineAdditiveOverlayService;

/**
 * Executes typed actor commands (DC-ACTOR-AUTHORITY-20261114 C1-C9).
 *
 * Internal collaborator of the CharacterManager facade; callers use
 * CharacterManager::executeActorCommand() and previewActorCommand().
 *
 * One command changes one actor in one transaction. Campaign instances are
 * locked and updated in place without authoring revisions or stored receipts.
 * Library editing retains its existing authoring and publication machinery.
 *
 * Commands address canonical document paths. Until actor rows store the
 * canonical document directly, PATHS maps each supported path to the stored
 * key it currently lives under.
 */
class ActorCommandProcessor {

  public const CONTRACT = 'actor-command-v1';
  public const RECEIPT_CONTRACT = 'actor-command-receipt-v1';

  /**
   * Patchable canonical paths per command type => stored key.
   */
  public const PATHS = [
    'actor.identity.patch' => [
      '/identity/name' => 'name',
      '/identity/alignment' => 'alignment',
      '/identity/personal/age' => 'age',
      '/identity/personal/gender' => 'gender',
      '/identity/personal/deity' => 'deity',
      '/identity/personal/concept' => 'concept',
    ],
    'actor.narrative.patch' => [
      '/narrative/description' => 'description',
      '/narrative/appearance' => 'appearance',
      '/narrative/personality' => 'personality',
      '/narrative/biography' => 'backstory',
      '/narrative/fears' => 'fears',
      '/narrative/bonds' => 'bonds',
    ],
  ];

  /**
   * Row writes a domain rule owner may prepare for the authority to commit.
   *
   * The owner (for example the character creation rules) computes the stored
   * values; the authority locks and writes the row. Library writes additionally
   * use authoring revision and validation machinery.
   */
  public const PREPARED_WRITES = [
    'actor.creation.save' => [
      'campaign_id', 'name', 'level', 'ancestry', 'class', 'hp_current', 'hp_max', 'armor_class',
      'experience_points', 'position_q', 'position_r', 'last_room_id', 'character_data', 'status',
      'lifecycle_state',
    ],
    'actor.template.import' => [
      'instance_id', 'type', 'role', 'name', 'level', 'ancestry', 'class', 'hp_current', 'hp_max', 'armor_class',
      'experience_points', 'portrait', 'character_data', 'status', 'lifecycle_state',
    ],
    'actor.portrait.update' => ['portrait'],
  ];

  /**
   * Columns a domain rule owner may supply when creating a new actor row.
   *
   * UUID, owner and character ID are allocated by the authority.
   * Selected domain rules may supply a stable instance ID and runtime fields.
   */
  public const PREPARED_CREATES = [
    'actor.draft.create' => [
      'campaign_id', 'source_character_id', 'type', 'role', 'name', 'level', 'ancestry', 'class', 'hp_current',
      'hp_max', 'armor_class', 'experience_points', 'position_q', 'position_r', 'last_room_id',
      'character_data', 'default_locations', 'portrait', 'status', 'lifecycle_state',
    ],
    // A library template keeps its definition slug as instance_id.
    'actor.template.import' => [
      'instance_id', 'campaign_id', 'type', 'role', 'name', 'level', 'ancestry', 'class', 'hp_current', 'hp_max',
      'armor_class', 'experience_points', 'character_data', 'status', 'lifecycle_state',
    ],
    'actor.campaign.instantiate' => [
      'instance_id', 'campaign_id', 'source_character_id', 'type', 'role', 'name', 'level', 'ancestry', 'class',
      'hp_current', 'hp_max', 'armor_class', 'experience_points', 'position_q', 'position_r', 'position_h3',
      'position_world_id', 'position_level_id',
      'last_room_id', 'character_data', 'default_character_data', 'default_locations', 'state_data',
      'portrait', 'status', 'lifecycle_state', 'location_type', 'location_ref', 'is_active', 'joined', 'updated',
    ],
    'actor.campaign.create' => [
      'instance_id', 'campaign_id', 'type', 'role', 'name', 'level', 'ancestry', 'class',
      'hp_current', 'hp_max', 'armor_class', 'experience_points', 'position_q', 'position_r', 'position_h3',
      'position_world_id', 'position_level_id',
      'last_room_id', 'character_data', 'state_data', 'status', 'lifecycle_state',
      'location_type', 'location_ref', 'is_active', 'joined', 'updated',
    ],
    'actor.library.gallery.create' => [
      'instance_id', 'campaign_id', 'type', 'role', 'name', 'level', 'ancestry', 'class',
      'hp_current', 'hp_max', 'armor_class', 'experience_points', 'position_q', 'position_r', 'position_h3',
      'position_world_id', 'position_level_id',
      'last_room_id', 'character_data', 'state_data', 'status', 'lifecycle_state',
      'location_type', 'location_ref', 'is_active', 'joined', 'updated',
    ],
    'actor.campaign.follower.create' => [
      'instance_id', 'campaign_id', 'source_character_id', 'type', 'role', 'name', 'level', 'ancestry', 'class',
      'hp_current', 'hp_max', 'armor_class', 'experience_points', 'position_q', 'position_r', 'position_h3',
      'position_world_id', 'position_level_id',
      'last_room_id', 'character_data', 'default_character_data', 'default_locations', 'portrait', 'state_data', 'status', 'lifecycle_state',
      'location_type', 'location_ref', 'is_active', 'joined', 'updated',
    ],
    'actor.library.follower.create' => [
      'instance_id', 'campaign_id', 'source_character_id', 'type', 'role', 'name', 'level', 'ancestry', 'class',
      'hp_current', 'hp_max', 'armor_class', 'experience_points', 'position_q', 'position_r', 'position_h3',
      'position_world_id', 'position_level_id',
      'last_room_id', 'character_data', 'default_character_data', 'default_locations', 'portrait', 'state_data', 'status', 'lifecycle_state',
      'location_type', 'location_ref', 'is_active', 'joined', 'updated',
    ],
  ];

  public const LIFECYCLE_COMMANDS = ['actor.archive', 'actor.restore', 'actor.delete'];

  private const STATUS_ARCHIVED = 2;

  /**
   * Stored containers that may hold a duplicate of a stored key.
   */
  private const DUPLICATE_CONTAINERS = ['basicInfo', 'wizard'];

  public const STORYLINE_DETAILS = [
    'alignment', 'title', 'age', 'gender', 'deity', 'concept', 'description',
    'appearance', 'personality', 'backstory', 'fears', 'bonds', 'motivations',
  ];

  private ?array $schema = NULL;

  /**
   * The typed command currently delegating to a domain rule owner, if any.
   */
  private ?array $activeCommand = NULL;

  private ?array $lastPreparedReceipt = NULL;

  public function __construct(
    protected Connection $database,
    protected DefinitionSchemaValidator $schemaValidator,
    protected ActorDocumentConverter $converter,
    protected StateValidationService $validation,
    protected TimeInterface $time,
    protected UuidInterface $uuid,
    protected ?CampaignAuthorizationService $campaignAuthorization = NULL,
  ) {}

  /**
   * Read-only inspection of one actor's canonical document and history.
   *
   * Never creates, repairs or converts stored data.
   *
   * @return array<string, mixed>
   *   The actor reference, revision, canonical document, campaign-instance
   *   state, conversion issues, validation report and recent history.
   *
   * @throws \InvalidArgumentException
   *   `actor_not_found` (404) when no actor matches for this principal.
   */
  public function inspect(string $actor_uuid, AccountInterface $principal, int $history_limit = 5): array {
    $row = $this->database->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('uuid', $actor_uuid)->execute()->fetchAssoc();
    if (!$row || !self::mayEdit($row, $principal)) {
      throw new \InvalidArgumentException('actor_not_found', 404);
    }
    $converted = $this->converter->convertRow($row, self::decode($row['character_data']) ?? [], self::decode($row['state_data']) ?? []);
    $scope = (int) $row['campaign_id'] > 0 ? 'campaign_instance' : ($row['lifecycle_state'] === 'draft_library' ? 'draft' : 'template');
    $result = [
      'contract' => 'actor-inspection-v1',
      'target' => ['scope' => $scope, 'actor_uuid' => $actor_uuid] + ($scope === 'campaign_instance' ? ['campaign_id' => (int) $row['campaign_id']] : []),
      'archived' => (int) $row['status'] === self::STATUS_ARCHIVED,
      'document' => $converted['document'],
      'instance_state' => $converted['instance_state'],
      'conversion_issues' => $converted['issues'],
      'commands' => array_map('array_keys', self::PATHS) + array_fill_keys(self::LIFECYCLE_COMMANDS, []) + ['actor.build.apply_choices' => ['wizard choice fields; see get_character_creation_reference']],
    ];
    if ($scope === 'campaign_instance') {
      return $result;
    }
    $history = $this->database->select('dc_actor_revisions', 'h')
      ->fields('h', ['revision', 'parent_revision', 'command_type', 'principal_uid', 'changed_paths', 'created'])
      ->condition('actor_uuid', $actor_uuid)
      ->orderBy('revision', 'DESC')
      ->range(0, max(1, min(25, $history_limit)))
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $result['revision'] = (int) $row['version'];
    $result['validation'] = $converted['issues'] === [] ? $this->validation->validateActor($converted['document'], 'actor_authoring') : NULL;
    $result['history'] = array_map(static fn(array $entry): array => [
        'revision' => (int) $entry['revision'],
        'parent_revision' => (int) $entry['parent_revision'],
        'command_type' => $entry['command_type'],
        'principal_uid' => (int) $entry['principal_uid'],
        'changed_paths' => json_decode($entry['changed_paths'], TRUE),
        'created' => (int) $entry['created'],
      ], $history);
    return $result;
  }

  /**
   * Validates and plans a command without writing anything.
   *
   * @return array<string, mixed>
   *   A plan, or a typed failure with committed FALSE.
   */
  public function preview(array $command, AccountInterface $principal): array {
    if (($command['type'] ?? NULL) === 'actor.build.apply_choices') {
      if (($envelope = $this->checkEnvelope($command)) !== NULL) {
        return $envelope;
      }
      $located = $this->locate($command, $principal);
      if (isset($located['failure'])) {
        return $located['failure'];
      }
      $planned = $this->creationRules()->planUpdates((int) $located['row']['id'], $command['payload']['choices']);
      if ($planned['blocking_errors'] !== []) {
        return $this->failure($command, 'actor_choice_ineligible', 'These choices are not valid for this character.', FALSE, ['Review the listed choices and pick valid options.'], $planned['blocking_errors']);
      }
      $preview = [
        'contract' => self::RECEIPT_CONTRACT,
        'intent' => 'preview',
        'committed' => FALSE,
        'command_id' => $command['command_id'],
        'target' => $command['target'],
        'applied_fields' => $planned['applied_fields'],
        'next_steps' => $this->creationRules()->validationNextSteps($planned['validation']),
        'executable_command' => $command,
      ];
      if ($located['scope'] !== 'campaign_instance') {
        $preview['applied_from_revision'] = (int) $located['row']['version'];
      }
      return $preview;
    }
    $plan = $this->plan($command, $principal, FALSE);
    if (isset($plan['failure'])) {
      return $plan['failure'];
    }

    $preview = [
      'contract' => self::RECEIPT_CONTRACT,
      'intent' => 'preview',
      'committed' => FALSE,
      'command_id' => $command['command_id'],
      'target' => $command['target'],
      'changed' => $plan['changed'],
      'next_steps' => $plan['next_steps'],
      'executable_command' => $command,
    ];
    if ($command['target']['scope'] !== 'campaign_instance') {
      $preview['applied_from_revision'] = $plan['revision'];
      $preview['validation'] = $plan['validation'];
    }
    return $preview;
  }

  /**
   * Executes a command atomically and returns its receipt.
   *
   * @return array<string, mixed>
   *   A committed receipt, or a typed failure with committed FALSE.
   */
  public function execute(array $command, AccountInterface $principal): array {
    $envelope = $this->checkEnvelope($command);
    if ($envelope !== NULL) {
      return $envelope;
    }
    $uid = (int) $principal->id();
    $transaction = $this->database->startTransaction();
    try {
      // Lock the actor first so concurrent retries of one command serialize.
      $this->database->select('dc_campaign_characters', 'c')->fields('c', ['id'])
        ->condition('uuid', $command['target']['actor_uuid'])->forUpdate()->execute()->fetchField();

      if ($command['target']['scope'] === 'campaign_instance') {
        if ($command['type'] === 'actor.build.apply_choices') {
          return $this->executeChoices($command, $principal);
        }
        $plan = $this->plan($command, $principal, TRUE);
        if (isset($plan['failure'])) {
          return $plan['failure'];
        }
        if ($plan['changed'] !== []) {
          $now = $this->time->getRequestTime();
          $fields = ['changed' => $now, 'updated' => $now];
          foreach (['character_data', 'state_data'] as $column) {
            if ($plan['stored'][$column] !== NULL) {
              $fields[$column] = json_encode($plan['stored'][$column] === [] ? (object) [] : $plan['stored'][$column], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            }
          }
          $updated = $this->database->update('dc_campaign_characters')
            ->fields(array_replace($fields, $plan['columns']))
            ->condition('id', (int) $plan['row']['id'])->execute();
          if ($updated !== 1) {
            throw new \RuntimeException('actor_write_failed:' . $command['target']['actor_uuid']);
          }
        }
        return [
          'contract' => self::RECEIPT_CONTRACT,
          'committed' => TRUE,
          'command_id' => $command['command_id'],
          'command_type' => $command['type'],
          'target' => $command['target'],
          'changed' => $plan['changed'],
          'next_steps' => $plan['next_steps'],
        ];
      }
      $request_hash = 'sha256:' . hash('sha256', json_encode(self::canonicalize($command), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
      $stored = $this->database->select('dc_actor_command_receipts', 'r')
        ->fields('r', ['request_hash', 'receipt'])
        ->condition('principal_uid', $uid)
        ->condition('command_id', $command['command_id'])
        ->execute()->fetchAssoc();
      if ($stored) {
        return $stored['request_hash'] === $request_hash
          ? json_decode($stored['receipt'], TRUE, 512, JSON_THROW_ON_ERROR)
          : $this->failure($command, 'actor_command_id_reused', 'This command id was already used for a different request.', FALSE, ['Send the new request with a new command id.']);
      }

      if ($command['type'] === 'actor.build.apply_choices') {
        $receipt = $this->executeChoices($command, $principal);
        if (!empty($receipt['committed'])) {
          $this->storeReceipt($uid, $command['command_id'], $request_hash, $command['type'], $command['target']['actor_uuid'], $receipt, $this->time->getRequestTime());
        }
        return $receipt;
      }
      $plan = $this->plan($command, $principal, TRUE);
      if (isset($plan['failure'])) {
        return $plan['failure'];
      }
      $row = $plan['row'];
      if ($row['lifecycle_state'] === 'canonical_template' && (int) $row['campaign_id'] === 0) {
        // The row is a canonical definition; its versioning and room impact
        // are owned by CanonicalDefinitionService::saveDefinition().
        return $this->failure($command, 'actor_definition_owned', 'This actor is a canonical definition and is changed through the definition tools.', FALSE, ['Use the actor tools on the Definition Editor or Storyline Builder.']);
      }
      $revision = $plan['revision'];
      $new_revision = $revision;
      $now = $this->time->getRequestTime();

      if ($command['type'] === 'actor.delete') {
        $new_revision = $revision + 1;
        $deleted = $this->database->delete('dc_campaign_characters')
          ->condition('id', (int) $row['id'])
          ->condition('version', $revision)
          ->execute();
        if ($deleted !== 1) {
          throw new \RuntimeException('actor_projection_invariant_failed: delete affected ' . $deleted . ' rows.');
        }
        $this->appendRevision($row['uuid'], $new_revision, $revision, $command, $uid, $plan, $now);
      }
      elseif ($plan['changed'] !== []) {
        $new_revision = $revision + 1;
        $fields = ['version' => $new_revision, 'changed' => $now, 'updated' => $now];
        foreach (['character_data', 'state_data'] as $column) {
          if ($plan['stored'][$column] !== NULL) {
            $fields[$column] = json_encode($plan['stored'][$column], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
          }
        }
        foreach ($plan['columns'] as $column => $value) {
          $fields[$column] = $value;
        }
        $updated = $this->database->update('dc_campaign_characters')
          ->fields($fields)
          ->condition('id', (int) $row['id'])
          ->condition('version', $revision)
          ->execute();
        if ($updated !== 1) {
          throw new \RuntimeException('actor_projection_invariant_failed: revision compare-and-swap affected ' . $updated . ' rows.');
        }
        // The stored row must read back as exactly the validated candidate.
        $reloaded = $this->database->select('dc_campaign_characters', 'c')->fields('c')
          ->condition('id', (int) $row['id'])->execute()->fetchAssoc();
        $persisted = $this->converter->convertRow($reloaded, self::decode($reloaded['character_data']) ?? [], self::decode($reloaded['state_data']) ?? []);
        if ($persisted['issues'] !== [] || $persisted['document'] != $plan['candidate']) {
          throw new \RuntimeException('actor_projection_invariant_failed: the stored actor does not read back as the validated candidate.');
        }
        $this->appendRevision($row['uuid'], $new_revision, $revision, $command, $uid, $plan, $now);
      }

      $receipt = [
        'contract' => self::RECEIPT_CONTRACT,
        'committed' => TRUE,
        'command_id' => $command['command_id'],
        'command_type' => $command['type'],
        'target' => $command['target'],
        'inspected_revision' => $command['base_revision'],
        'applied_from_revision' => $revision,
        'new_revision' => $new_revision,
        'changed' => $plan['changed'],
        'validation' => $plan['validation'],
        'next_steps' => $plan['next_steps'],
      ];
      $this->database->insert('dc_actor_command_receipts')->fields([
        'principal_uid' => $uid,
        'command_id' => $command['command_id'],
        'request_hash' => $request_hash,
        'command_type' => $command['type'],
        'actor_uuid' => $row['uuid'],
        'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'created' => $now,
      ])->execute();

      return $receipt;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Commits a write prepared by a domain rule owner.
   *
   * @param string $actor_uuid
   *   Actor to change.
   * @param int $expected_revision
   *   Library authoring revision; campaign instances do not use revisions.
   * @param string $type
   *   One of the PREPARED_WRITES keys.
   * @param array $fields
   *   Stored column values, limited to the columns that type may write.
   * @param \Drupal\Core\Session\AccountInterface $principal
   *   Authenticated principal.
   *
   * @return array<string, mixed>
   *   A committed receipt.
   *
   * @throws \RuntimeException
   *   `revision_conflict` (409) when a library actor changed since preparation.
   * @throws \InvalidArgumentException
   *   `actor_contract_invalid` (422) when a library actor violates its contract.
   */
  public function commitPrepared(string $actor_uuid, int $expected_revision, string $type, array $fields, AccountInterface $principal): array {
    return $this->commitPreparedWrite($actor_uuid, $expected_revision, $type, $fields, $principal);
  }

  /**
   * Adds absent authored details to a campaign actor under its write authority.
   */
  public function addStorylineDetails(int $campaign_id, string $actor_uuid, array $details, AccountInterface $principal, array $attributes = []): array {
    return $this->commitPreparedWrite($actor_uuid, NULL, 'actor.storyline.add', $details, $principal, $campaign_id, $attributes);
  }

  /**
   * Completes a generated campaign actor sheet through the actor authority.
   */
  public function completeGeneratedCampaignSheet(int $campaign_id, string $actor_uuid, array $fields, AccountInterface $principal): array {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('campaign_actor_sheet_campaign_invalid');
    }
    return $this->commitPreparedWrite($actor_uuid, NULL, 'actor.campaign.sheet.complete', $fields, $principal, $campaign_id);
  }

  /**
   * Initializes a campaign-created player character for gameplay.
   */
  public function initializeCampaignPc(int $campaign_id, string $actor_uuid, array $fields, AccountInterface $principal): array {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('campaign_actor_pc_campaign_invalid');
    }
    return $this->commitPreparedWrite($actor_uuid, NULL, 'actor.campaign.pc.initialize', $fields, $principal, $campaign_id);
  }

  /**
   * Applies an NPC domain update to the campaign actor.
   */
  public function updateCampaignNpc(int $campaign_id, string $actor_uuid, array $fields, AccountInterface $principal): array {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('campaign_actor_npc_campaign_invalid');
    }
    return $this->commitPreparedWrite($actor_uuid, NULL, 'actor.campaign.npc.update', $fields, $principal, $campaign_id);
  }

  /**
   * Removes a campaign NPC through the actor authority.
   */
  public function deleteCampaignNpc(int $campaign_id, string $actor_uuid, AccountInterface $principal): void {
    $transaction = $this->database->startTransaction();
    try {
      $row = $this->database->select('dc_campaign_characters', 'c')->fields('c')
        ->condition('uuid', $actor_uuid)->forUpdate()->execute()->fetchAssoc();
      $authorization = $this->campaignAuthorization ?? \Drupal::service('dungeoncrawler_content.campaign_authorization');
      if ($campaign_id <= 0 || (int) $principal->id() <= 0
        || !$authorization instanceof CampaignAuthorizationService
        || (!$authorization->canManageCampaign($campaign_id, (int) $principal->id())
          && !$principal->hasPermission('administer dungeoncrawler content'))
        || !$row || (int) $row['campaign_id'] !== $campaign_id || ($row['type'] ?? NULL) !== 'npc') {
        throw new \InvalidArgumentException('actor_not_found', 404);
      }
      $deleted = $this->database->delete('dc_campaign_characters')
        ->condition('id', (int) $row['id'])->condition('campaign_id', $campaign_id)->execute();
      if ($deleted !== 1) {
        throw new \RuntimeException('actor_delete_failed:' . $actor_uuid);
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Checks the actor document's scalar and scalar-list attribute contract.
   */
  public static function storylineAttributesAreValid(array|\stdClass $attributes): bool {
    foreach ($attributes as $value) {
      $values = is_array($value) ? $value : [$value];
      if ($values === [] || (is_array($value) && !array_is_list($value))) {
        return FALSE;
      }
      foreach ($values as $entry) {
        if (!is_scalar($entry) && $entry !== NULL) {
          return FALSE;
        }
      }
    }
    return TRUE;
  }

  private static function fillMissingActorFields(array $generated, array $current): array {
    foreach ($current as $key => $value) {
      if (is_array($value) && $value !== [] && !array_is_list($value)
        && isset($generated[$key]) && is_array($generated[$key])
        && $generated[$key] !== [] && !array_is_list($generated[$key])) {
        $generated[$key] = self::fillMissingActorFields($generated[$key], $value);
      }
      else {
        $generated[$key] = $value;
      }
    }
    return $generated;
  }

  /**
   * Commits a prepared write, including strictly additive storyline details.
   */
  private function commitPreparedWrite(string $actor_uuid, ?int $expected_revision, string $type, array $fields, AccountInterface $principal, ?int $campaign_id = NULL, array $attributes = []): array {
    $storyline_add = $type === 'actor.storyline.add';
    $sheet_complete = $type === 'actor.campaign.sheet.complete';
    $npc_update = $type === 'actor.campaign.npc.update';
    $pc_initialize = $type === 'actor.campaign.pc.initialize';
    $placement_bind = $type === 'actor.campaign.bind_placement';
    $summon_refresh = $type === 'actor.campaign.summon.refresh';
    $follower_refresh = in_array($type, ['actor.campaign.follower.refresh', 'actor.library.follower.refresh'], TRUE);
    if ($storyline_add) {
      if ($campaign_id === NULL || $campaign_id <= 0
        || array_diff(array_keys($fields), self::STORYLINE_DETAILS) !== []) {
        throw new \InvalidArgumentException('storyline_actor_details_invalid');
      }
      foreach ($fields as $value) {
        if (!is_string($value) || trim($value) === '') {
          throw new \InvalidArgumentException('storyline_actor_details_invalid');
        }
      }
      if (!self::storylineAttributesAreValid($attributes)) {
        throw new \InvalidArgumentException('storyline_actor_attributes_invalid');
      }
    }
    $allowed = $storyline_add ? self::STORYLINE_DETAILS : (    $pc_initialize
    ? ['position_q', 'position_r', 'position_h3', 'position_world_id', 'position_level_id', 'last_room_id', 'location_type', 'location_ref', 'state_data', 'is_active', 'joined', 'updated']
      : ($npc_update
      ? ['name', 'role', 'level', 'armor_class', 'hp_current', 'hp_max', 'character_data', 'state_data', 'lifecycle_state', 'updated', 'status']
      : ($sheet_complete
      ? ['name', 'level', 'ancestry', 'class', 'role', 'character_data', 'state_data', 'hp_current', 'hp_max', 'armor_class', 'updated']
      : (($summon_refresh || $follower_refresh)
      ? ['name', 'level', 'ancestry', 'class', 'hp_current', 'hp_max', 'armor_class', 'experience_points', 'position_q', 'position_r', 'position_h3', 'position_world_id', 'position_level_id', 'last_room_id', 'character_data', 'default_character_data', 'default_locations', 'portrait', 'state_data', 'status', 'role', 'lifecycle_state', 'location_type', 'location_ref', 'is_active', 'joined', 'updated']
      : ($placement_bind
      ? ['position_q', 'position_r', 'position_h3', 'position_world_id', 'position_level_id', 'last_room_id', 'location_type', 'location_ref', 'state_data']
      : (self::PREPARED_WRITES[$type] ?? NULL))))));
    if ($allowed === NULL || ($unknown = array_diff(array_keys($fields), $allowed)) !== []) {
      throw new \LogicException('actor_prepared_write_invalid:' . $type . ':' . implode(',', $unknown ?? []));
    }
    $transaction = $this->database->startTransaction();
    try {
      $row = $this->database->select('dc_campaign_characters', 'c')->fields('c')
        ->condition('uuid', $actor_uuid)->forUpdate()->execute()->fetchAssoc();
      if ($storyline_add || $sheet_complete || $npc_update || $pc_initialize || $placement_bind || $summon_refresh || ($follower_refresh && $campaign_id > 0)) {
        $authorization = $this->campaignAuthorization ?? \Drupal::service('dungeoncrawler_content.campaign_authorization');
        if (!$authorization instanceof CampaignAuthorizationService
          || (($npc_update || $pc_initialize) && (int) $principal->id() <= 0)
          || (!$authorization->canManageCampaign($campaign_id, (int) $principal->id())
            && !(($npc_update || $pc_initialize) && (int) $principal->id() > 0 && $principal->hasPermission('administer dungeoncrawler content')))
          || !$row || (int) $row['campaign_id'] !== $campaign_id) {
          throw new \InvalidArgumentException('actor_not_found', 404);
        }
        if (($npc_update || $sheet_complete) && ($row['type'] ?? NULL) !== 'npc') {
          throw new \InvalidArgumentException('actor_not_found', 404);
        }
        if ($pc_initialize && (($row['type'] ?? NULL) !== 'pc' || !self::mayEdit($row, $principal))) {
          throw new \InvalidArgumentException('actor_not_found', 404);
        }
        if ($storyline_add) {
          $expected_revision = (int) $row['version'];
        }
      }
      elseif (!$row || !self::mayEdit($row, $principal)) {
        throw new \InvalidArgumentException('actor_not_found', 404);
      }
      if ($type === 'actor.creation.save') {
        $row_campaign_id = (int) $row['campaign_id'];
        if (isset($fields['campaign_id']) && (int) $fields['campaign_id'] !== $row_campaign_id) {
          throw new \DomainException('actor_creation_scope_change_forbidden');
        }
        if ($row_campaign_id > 0) {
          $authorization = $this->campaignAuthorization ?? \Drupal::service('dungeoncrawler_content.campaign_authorization');
          if (!$authorization instanceof CampaignAuthorizationService || (int) $principal->id() <= 0
            || (!$authorization->canManageCampaign($row_campaign_id, (int) $principal->id())
              && !$principal->hasPermission('administer dungeoncrawler content'))) {
            throw new \InvalidArgumentException('actor_not_found', 404);
          }
        }
      }
      $campaign_instance = (int) $row['campaign_id'] > 0 || (int) ($fields['campaign_id'] ?? 0) > 0;
      if ($pc_initialize) {
        $state = json_decode((string) ($fields['state_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
        if (!is_array($state) || ($state['campaignId'] ?? NULL) !== (string) $campaign_id
          || ($state['instanceId'] ?? NULL) !== (string) $row['instance_id']) {
          throw new \UnexpectedValueException('campaign_actor_pc_identity_invalid:' . $actor_uuid);
        }
      }
      if ($npc_update) {
        foreach (['state_data', 'character_data'] as $column) {
          $current = json_decode((string) ($row[$column] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
          $incoming = json_decode((string) ($fields[$column] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
          if (!is_array($current) || !is_array($incoming)) {
            throw new \UnexpectedValueException('campaign_actor_identity_data_invalid:' . $row['instance_id']);
          }
          $fields[$column] = json_encode(CampaignActorIdentityResolver::preserveRuntimeIdentity($current, $incoming), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
      }
      if ($sheet_complete) {
        $state = json_decode((string) ($row['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
        $character = json_decode((string) ($row['character_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
        $new_state = json_decode((string) ($fields['state_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
        $new_character = json_decode((string) ($fields['character_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
        $instance_id = (string) ($row['instance_id'] ?? '');
        if (!is_array($state) || !is_array($character) || !is_array($new_state) || !is_array($new_character)) {
          throw new \UnexpectedValueException('campaign_actor_identity_data_invalid:' . $instance_id);
        }
        $new_state = CampaignActorIdentityResolver::preserveRuntimeIdentity($state, $new_state);
        $new_character = CampaignActorIdentityResolver::preserveRuntimeIdentity($character, $new_character);
        $fields['state_data'] = json_encode(self::fillMissingActorFields($new_state, $state), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $fields['character_data'] = json_encode(self::fillMissingActorFields($new_character, $character), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['name', 'level', 'ancestry', 'class', 'role', 'hp_current', 'hp_max', 'armor_class'] as $column) {
          if (isset($row[$column])) {
            unset($fields[$column]);
          }
        }
      }

      if (!$campaign_instance && (int) $row['version'] !== $expected_revision) {
        throw new \RuntimeException('revision_conflict', 409);
      }
      if ($type === 'actor.portrait.update') {
        if (!isset($fields['portrait']) || !is_string($fields['portrait']) || trim($fields['portrait']) === '') {
          throw new \InvalidArgumentException('actor_portrait_invalid:' . $actor_uuid);
        }
        if (!$campaign_instance && $row['lifecycle_state'] === 'canonical_template'
          && (string) ($row['portrait'] ?? '') !== $fields['portrait']) {
          $data = json_decode((string) $row['character_data'], FALSE, 512, JSON_THROW_ON_ERROR);
          if (!$data instanceof \stdClass || !isset($data->canonical_actor_version) || !is_string($data->canonical_actor_version)) {
            throw new \UnexpectedValueException('canonical_actor_version_source_invalid:' . $row['instance_id']);
          }
          $next = \Drupal::service('dungeoncrawler_content.canonical_definitions')->incrementPatch($data->canonical_actor_version);
          $collision = $this->database->select('dc_canonical_actor_publications', 'p')
            ->fields('p', ['version'])->condition('actor_id', $row['instance_id'])
            ->condition('version', $next)->execute()->fetchField();
          if ($collision !== FALSE) {
            throw new \DomainException('canonical_actor_version_conflict:' . $row['instance_id'] . ':' . $next);
          }
          $data->canonical_actor_version = $next;
          $fields['character_data'] = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
      }
      if ($summon_refresh) {
        $current_state = json_decode((string) ($row['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
        $new_state = json_decode((string) ($fields['state_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
        $current_character = json_decode((string) ($row['character_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
        $new_character = json_decode((string) ($fields['character_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
        if (!is_array($current_state) || !is_array($new_state) || !is_array($current_character) || !is_array($new_character)
          || ($current_state['_campaign_identity']['explicit_clone'] ?? FALSE) !== TRUE
          || (int) ($row['source_character_id'] ?? 0) <= 0
          || ($row['role'] ?? '') !== 'summoned_creature') {
          throw new \DomainException('summoned_actor_identity_invalid:' . $actor_uuid);
        }
        $new_state = CampaignActorIdentityResolver::preserveRuntimeIdentity($current_state, $new_state);
        $new_character = CampaignActorIdentityResolver::preserveRuntimeIdentity($current_character, $new_character);
        foreach (['source_actor_id', 'source_definition', 'canonical_actor_definition_id'] as $key) {
          if (!isset($current_state['summon_contract'][$key])
            || ($current_state['summon_contract'][$key] !== ($new_state['summon_contract'][$key] ?? NULL))) {
            throw new \DomainException('summoned_actor_identity_conflict:' . $actor_uuid . ':' . $key);
          }
        }
        $fields['state_data'] = json_encode($new_state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $fields['character_data'] = json_encode($new_character, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      }
      if ($follower_refresh) {
        $current_state = json_decode((string) ($row['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
        $new_state = json_decode((string) ($fields['state_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
        $current_character = json_decode((string) ($row['character_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
        $new_character = json_decode((string) ($fields['character_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
        if (!is_array($current_state) || !is_array($new_state) || !is_array($current_character) || !is_array($new_character)
          || ($current_state['_campaign_identity']['explicit_clone'] ?? NULL) !== TRUE
          || ($current_state['_campaign_identity']['source_character_id_role'] ?? NULL) !== 'owner'
          || (int) ($row['source_character_id'] ?? 0) <= 0
          || ($row['type'] ?? NULL) !== 'npc' || ($fields['role'] ?? NULL) !== ($row['role'] ?? NULL)
          || ($type === 'actor.library.follower.refresh' && (int) $row['campaign_id'] !== 0)) {
          throw new \DomainException('campaign_follower_identity_invalid:' . $actor_uuid);
        }
        $fields['state_data'] = json_encode(CampaignActorIdentityResolver::preserveRuntimeIdentity($current_state, $new_state), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $fields['character_data'] = json_encode(CampaignActorIdentityResolver::preserveRuntimeIdentity($current_character, $new_character), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      }
      if ($storyline_add) {
        $character_data = $this->decodeStorylineDetailsContainer($row['character_data'] ?? NULL);
        $state_data = $this->decodeStorylineDetailsContainer($row['state_data'] ?? NULL);
        $effective_defaults = $this->decodeStorylineDetailsContainer($row['default_character_data'] ?? NULL);
        $changed = FALSE;
        foreach ($fields as $key => $value) {
          $present = FALSE;
          foreach ([$character_data, $state_data, $effective_defaults] as $container) {
            if (property_exists($container, $key)) {
              $present = TRUE;
            }
            foreach (self::DUPLICATE_CONTAINERS as $nested) {
              if (($container->{$nested} ?? NULL) instanceof \stdClass && property_exists($container->{$nested}, $key)) {
                $present = TRUE;
              }
            }
          }
          if (!$present) {
            $character_data->{$key} = $value;
            $changed = TRUE;
          }
        }
        $state_attributes_present = property_exists($state_data, 'additional_attributes');
        $current_attributes = [];
        foreach ([$effective_defaults, $character_data, $state_data] as $container) {
          if (property_exists($container, 'additional_attributes')) {
            if (!$container->additional_attributes instanceof \stdClass
              || !self::storylineAttributesAreValid($container->additional_attributes)) {
              throw new \UnexpectedValueException('storyline_actor_attributes_storage_invalid');
            }
            $current_attributes = array_replace($current_attributes, (array) $container->additional_attributes);
          }
        }
        $additions = [];
        foreach ($attributes as $key => $value) {
          $present = array_key_exists($key, $current_attributes);
          foreach ([$character_data, $state_data, $effective_defaults] as $container) {
            if (property_exists($container, (string) $key)) {
              $present = TRUE;
            }
            foreach (self::DUPLICATE_CONTAINERS as $nested) {
              if (($container->{$nested} ?? NULL) instanceof \stdClass && property_exists($container->{$nested}, (string) $key)) {
                $present = TRUE;
              }
            }
          }
          if (!$present) {
            $additions[$key] = $value;
          }
        }
        $overlay = new StorylineAdditiveOverlayService();
        $operations = $overlay->additiveDiff((object) $current_attributes, (object) $additions);
        if ($operations !== []) {
          $character_attributes = array_replace(
            $current_attributes,
            (array) ($character_data->additional_attributes ?? new \stdClass())
          );
          $character_data->additional_attributes = (object) $overlay->apply(
            (object) $character_attributes,
            $overlay->additiveDiff((object) $character_attributes, (object) $additions)
          );
          if ($state_attributes_present) {
            $state_attributes = array_replace($current_attributes, (array) $state_data->additional_attributes);
            $state_data->additional_attributes = (object) $overlay->apply(
              (object) $state_attributes,
              $overlay->additiveDiff((object) $state_attributes, (object) $additions)
            );
          }
          $changed = TRUE;
        }
        if (!$changed) {
          return ['committed' => TRUE, 'changed' => []];
        }
        if ((int) $row['status'] === self::STATUS_ARCHIVED) {
          throw new \DomainException('storyline_actor_archived:' . $row['id']);
        }
        $fields = ['character_data' => json_encode($character_data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)];
        if ($operations !== [] && $state_attributes_present) {
          $fields['state_data'] = json_encode($state_data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }
      }
      if ($campaign_instance) {
        $fields = $this->withoutCampaignActorVersions($fields);
        $now = $this->time->getRequestTime();
        if ($storyline_add) {
          $fields['updated'] = $now;
        }
        $changed = [];
        foreach ($fields as $column => $value) {
          if (($row[$column] ?? NULL) != $value) {
            $changed[] = ['path' => '/' . $column, 'before' => $row[$column] ?? NULL, 'after' => $value];
          }
        }
        if ($changed !== []) {
          $updated = $this->database->update('dc_campaign_characters')
            ->fields($fields + ['changed' => $now])
            ->condition('id', (int) $row['id'])
            ->execute();
          if ($updated !== 1) {
            throw new \RuntimeException('actor_write_failed:' . $actor_uuid);
          }
        }
        $command = $this->activeCommand ?? ['command_id' => $this->uuid->generate(), 'type' => $type];
        $receipt = [
          'contract' => self::RECEIPT_CONTRACT,
          'committed' => TRUE,
          'command_id' => $command['command_id'],
          'command_type' => $command['type'],
          'target' => ['scope' => 'campaign_instance', 'actor_uuid' => $actor_uuid, 'campaign_id' => (int) ($fields['campaign_id'] ?? $row['campaign_id'])],
          'changed' => $changed,
          'next_steps' => [],
        ];
        $this->lastPreparedReceipt = $receipt;
        return $receipt;
      }
      $this->recordCanonicalVersion($row);
      $before = $this->converter->convertRow($row, self::decode($row['character_data']) ?? [], self::decode($row['state_data']) ?? []);
      $now = $this->time->getRequestTime();
      $new_revision = $expected_revision + 1;
      if ($storyline_add) {
        $fields['updated'] = $now;
      }
      $updated = $this->database->update('dc_campaign_characters')
        ->fields($fields + ['version' => $new_revision, 'changed' => $now])
        ->condition('id', (int) $row['id'])
        ->condition('version', $expected_revision)
        ->execute();
      if ($updated !== 1) {
        throw new \RuntimeException('revision_conflict', 409);
      }
      $reloaded = $this->database->select('dc_campaign_characters', 'c')->fields('c')
        ->condition('id', (int) $row['id'])->execute()->fetchAssoc();
      $after = $this->converter->convertRow($reloaded, self::decode($reloaded['character_data']) ?? [], self::decode($reloaded['state_data']) ?? []);
      if ($after['issues'] !== []) {
        throw new \InvalidArgumentException('actor_contract_invalid: ' . implode('; ', array_map(static fn(array $issue): string => $issue['path'] . ' ' . $issue['code'] . ' ' . $issue['detail'], $after['issues'])), 422);
      }
      $report = $this->validation->validateActor($after['document'], 'actor_authoring');
      if (!$report['valid_for_save']) {
        $blocking = array_filter($report['findings'], static fn(array $finding): bool => $finding['blocking']);
        throw new \InvalidArgumentException('actor_contract_invalid: ' . implode('; ', array_map(static fn(array $finding): string => $finding['path'] . ' ' . $finding['message'], $blocking)), 422);
      }
      $this->recordCanonicalVersion($reloaded);
      $changed = [];
      foreach (self::changedPaths($before['document'], $after['document']) as $path) {
        $changed[] = ['path' => $path, 'before' => self::get($before['document'], $path), 'after' => self::get($after['document'], $path)];
      }
      // Inside a typed command, the write belongs to that command.
      $command = $this->activeCommand ?? ['command_id' => $this->uuid->generate(), 'type' => $type];
      $type = $command['type'];
      $this->appendRevision($actor_uuid, $new_revision, $expected_revision, $command, (int) $principal->id(), ['candidate' => $after['document'], 'changed' => $changed], $now);
      $receipt = [
        'contract' => self::RECEIPT_CONTRACT,
        'committed' => TRUE,
        'command_id' => $command['command_id'],
        'command_type' => $type,
        'target' => ['actor_uuid' => $actor_uuid],
        'inspected_revision' => $expected_revision,
        'applied_from_revision' => $expected_revision,
        'new_revision' => $new_revision,
        'changed' => $changed,
        'validation' => [
          'profile' => $report['profile'],
          'rules_version' => $report['rules_version'],
          'valid_for_save' => TRUE,
          'ready_for_publication' => $report['ready_for_publication'],
          'checks' => $report['checks'],
        ],
        'next_steps' => $report['next_steps'],
      ];
      $this->lastPreparedReceipt = $receipt;
      if ($this->activeCommand === NULL) {
        $this->storeReceipt((int) $principal->id(), $command['command_id'], 'sha256:' . hash('sha256', $type . ':' . $actor_uuid . ':' . $new_revision), $type, $actor_uuid, $receipt, $now);
      }

      return $receipt;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Reads actor data without changing JSON object and array shapes.
   */
  private function decodeStorylineDetailsContainer(?string $json): \stdClass {
    if ($json === NULL || $json === '') {
      return new \stdClass();
    }
    $object = json_decode($json, FALSE, 512, JSON_THROW_ON_ERROR);
    if (!$object instanceof \stdClass) {
      throw new \UnexpectedValueException('storyline_actor_details_storage_invalid');
    }
    return $object;
  }

  public function refreshSummonedActor(string $actor_uuid, int $revision, int $campaign_id, array $fields, AccountInterface $principal): array {
    if ($campaign_id <= 0 || !$this->database->inTransaction()) {
      throw new \LogicException('summoned_actor_transaction_required');
    }
    return $this->commitPreparedWrite($actor_uuid, $revision, 'actor.campaign.summon.refresh', $fields, $principal, $campaign_id);
  }

  public function refreshFollowerActor(string $actor_uuid, int $revision, int $campaign_id, array $fields, AccountInterface $principal): array {
    if ($campaign_id < 0 || !$this->database->inTransaction()) {
      throw new \LogicException('campaign_follower_transaction_required');
    }
    $type = $campaign_id === 0 ? 'actor.library.follower.refresh' : 'actor.campaign.follower.refresh';
    return $this->commitPreparedWrite($actor_uuid, $revision, $type, $fields, $principal, $campaign_id);
  }

  /**
   * Creates a new actor row from values prepared by a domain rule owner.
   *
   * The authority allocates the identity, owner and revision; the caller
   * supplies only the stored values its type may write.
   *
   * @return array<string, mixed>
   *   A committed receipt with actor_row_id and target.actor_uuid.
   *
   * @throws \InvalidArgumentException
   *   `actor_contract_invalid` (422) when the new actor violates the contract.
   */
  public function createPrepared(string $type, array $fields, AccountInterface $principal, bool $placement = FALSE): array {
    if ($placement && $type !== 'actor.campaign.instantiate') {
      throw new \LogicException('actor_campaign_placement_type_invalid');
    }
    $allowed = self::PREPARED_CREATES[$type] ?? NULL;
    if ($allowed === NULL || ($unknown = array_diff(array_keys($fields), $allowed)) !== []) {
      throw new \LogicException('actor_prepared_create_invalid:' . $type . ':' . implode(',', $unknown ?? []));
    }
    if (in_array($type, ['actor.campaign.instantiate', 'actor.campaign.create', 'actor.campaign.follower.create', 'actor.library.follower.create', 'actor.library.gallery.create'], TRUE) && !$this->database->inTransaction()) {
      throw new \LogicException('actor_campaign_instantiate_transaction_required');
    }
    $transaction = $this->database->startTransaction();
    try {
      if ($type === 'actor.library.gallery.create') {
        $instance_id = $fields['instance_id'] ?? NULL;
        $state = json_decode((string) ($fields['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
        if (($fields['campaign_id'] ?? NULL) !== 0 || !is_string($instance_id) || $instance_id === ''
          || trim($instance_id) !== $instance_id || ($fields['type'] ?? NULL) !== 'npc'
          || ($fields['lifecycle_state'] ?? NULL) !== 'npc_gallery_template'
          || !is_array($state) || ($state['content_id'] ?? NULL) !== $instance_id
          || ($state['npc_profile']['is_gallery_entry'] ?? NULL) !== 1
          || array_key_exists('_spawn', $state) || array_key_exists('_campaign_identity', $state)
          || array_key_exists('source_canonical_actor_id', $state) || array_key_exists('source_canonical_actor_version', $state)
          || array_key_exists('storyline_actor_source_hash', $state)) {
          throw new \InvalidArgumentException('actor_library_gallery_identity_invalid');
        }
        $existing = $this->database->select('dc_campaign_characters', 'c')->fields('c', ['id'])
          ->condition('campaign_id', 0)->condition('instance_id', $instance_id)->forUpdate()->execute()->fetchField();
        if ($existing !== FALSE) {
          throw new \DomainException('actor_library_gallery_instance_exists:' . $instance_id);
        }
      }
      elseif ($type === 'actor.library.follower.create') {
        $instance_id = $fields['instance_id'] ?? NULL;
        $source_id = $fields['source_character_id'] ?? NULL;
        if (($fields['campaign_id'] ?? NULL) !== 0 || !is_string($instance_id) || $instance_id === ''
          || trim($instance_id) !== $instance_id || !is_int($source_id) || $source_id <= 0) {
          throw new \InvalidArgumentException('actor_library_follower_identity_invalid');
        }
        $source = $this->database->select('dc_campaign_characters', 'c')->fields('c')
          ->condition('id', $source_id)->condition('campaign_id', 0)->forUpdate()->execute()->fetchAssoc();
        if (!$source || !self::mayEdit($source, $principal)) {
          throw new \InvalidArgumentException('actor_not_found', 404);
        }
        $this->assertFollowerCreateIdentity($fields, $source);
        $existing = $this->database->select('dc_campaign_characters', 'c')->fields('c', ['id'])
          ->condition('campaign_id', 0)->condition('instance_id', $instance_id)->forUpdate()->execute()->fetchField();
        if ($existing !== FALSE) {
          throw new \DomainException('actor_library_follower_instance_exists:' . $instance_id);
        }
        $fields['uid'] = (int) $principal->id();
        $fields['character_id'] = 0;
      }
      elseif ($type === 'actor.draft.create' && (int) ($fields['campaign_id'] ?? 0) > 0) {
        $campaign_id = (int) $fields['campaign_id'];
        $authorization = $this->campaignAuthorization ?? \Drupal::service('dungeoncrawler_content.campaign_authorization');
        if (!$authorization instanceof CampaignAuthorizationService || (int) $principal->id() <= 0
          || (!$authorization->canManageCampaign($campaign_id, (int) $principal->id())
            && !$principal->hasPermission('administer dungeoncrawler content'))) {
          throw new \InvalidArgumentException('actor_not_found', 404);
        }
        (new CampaignActorIdentityResolver($this->database))->lockCampaign($campaign_id);
        if (($fields['source_character_id'] ?? NULL) !== NULL
          || ($fields['lifecycle_state'] ?? NULL) !== 'campaign_runtime') {
          throw new \InvalidArgumentException('campaign_actor_creation_identity_invalid');
        }
      }
      elseif (in_array($type, ['actor.campaign.instantiate', 'actor.campaign.create', 'actor.campaign.follower.create'], TRUE)) {
        $campaign_id = (int) ($fields['campaign_id'] ?? 0);
        if ($placement && !isset($fields['instance_id'])) {
          $fields['instance_id'] = 'placed-' . $this->uuid->generate();
        }
        $instance_id = $fields['instance_id'] ?? NULL;
        $authorization = $this->campaignAuthorization ?? \Drupal::service('dungeoncrawler_content.campaign_authorization');
        if ($campaign_id <= 0 || !$authorization instanceof CampaignAuthorizationService
          || (!$authorization->canManageCampaign($campaign_id, (int) $principal->id())
            && !($type === 'actor.campaign.create' && $principal->hasPermission('administer dungeoncrawler content')))) {
          throw new \InvalidArgumentException('actor_not_found', 404);
        }
        if (!is_string($instance_id) || trim($instance_id) === '' || trim($instance_id) !== $instance_id
          || !in_array($fields['type'] ?? NULL, ['npc', 'pc'], TRUE)) {
          throw new \InvalidArgumentException('actor_campaign_instantiate_invalid');
        }
        $campaign = $this->database->select('dc_campaigns', 'c')->fields('c', ['id'])
          ->condition('id', $campaign_id)->forUpdate()->execute()->fetchField();
        if ($campaign === FALSE) {
          throw new \InvalidArgumentException('actor_not_found', 404);
        }
        $existing = $this->database->select('dc_campaign_characters', 'c')->fields('c', ['id'])
          ->condition('campaign_id', $campaign_id)->condition('instance_id', $instance_id)
          ->forUpdate()->execute()->fetchField();
        if ($existing !== FALSE && !$placement) {
          throw new \DomainException('actor_campaign_instance_exists:' . $instance_id);
        }
        if ($type === 'actor.campaign.create') {
          $state = json_decode((string) ($fields['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
          if (!is_array($state)
            || (isset($state['content_id']) && $state['content_id'] !== $instance_id)
            || array_key_exists('_spawn', $state)
            || array_key_exists('source_canonical_actor_id', $state)
            || array_key_exists('source_canonical_actor_version', $state)
            || array_key_exists('storyline_actor_source_hash', $state)
            || (array_key_exists('_campaign_identity', $state) && $state['_campaign_identity'] !== ['explicit_clone' => TRUE])
            || str_starts_with($instance_id, 'placed-')) {
            throw new \InvalidArgumentException('actor_campaign_create_identity_invalid');
          }
          if ((new CampaignActorIdentityResolver($this->database))->loadSource($instance_id, TRUE) !== []) {
            throw new \DomainException('actor_campaign_create_canonical_identity:' . $instance_id);
          }
        }
        if ($placement) {
          $bound = $this->bindExistingPlacement($campaign_id, $fields, $principal);
          if ($bound !== NULL) {
            return $bound;
          }
          $state = json_decode((string) $fields['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
          $existing_actor = (new CampaignActorIdentityResolver($this->database))
            ->findBySource($campaign_id, (string) $state['content_id'], TRUE);
          if ($existing_actor !== NULL) {
            return [
              'committed' => TRUE,
              'actor_row_id' => (int) $existing_actor['id'],
              'target' => ['scope' => 'campaign_instance', 'actor_uuid' => $existing_actor['uuid'], 'campaign_id' => $campaign_id],
            ];
          }
          if ($existing !== FALSE) {
            throw new \DomainException('actor_campaign_instance_exists:' . $instance_id);
          }
          $source = (new CampaignActorIdentityResolver($this->database))->loadSource((string) $state['content_id'], TRUE, TRUE);
          if ($source === []) {
            throw new \OutOfBoundsException('campaign_actor_source_missing:' . $state['content_id']);
          }
          $fields['source_character_id'] = (int) $source['id'];
        }
        $source_ref = $fields['source_character_id'] ?? NULL;
        if ($type === 'actor.campaign.follower.create') {
          if ($source_ref !== NULL && (int) $source_ref !== 0) {
            throw new \UnexpectedValueException('actor_campaign_follower_source_forbidden:' . $instance_id);
          }
          $state = json_decode((string) ($fields['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
          $owner_actor_id = (int) ($state['_campaign_owner_actor_id'] ?? 0);
          $owner = $this->database->select('dc_campaign_characters', 'c')
            ->fields('c', ['id', 'uid', 'type', 'campaign_id'])
            ->condition('id', $owner_actor_id)
            ->condition('campaign_id', $campaign_id)
            ->condition('type', 'pc')
            ->forUpdate()
            ->execute()
            ->fetchAssoc();
          if (!is_array($owner)) {
            throw new \UnexpectedValueException('actor_campaign_follower_owner_missing:' . $instance_id);
          }
          $this->assertFollowerCreateIdentity($fields, $owner);
          unset($fields['source_character_id']);
          $fields['uid'] = (int) ($owner['uid'] ?? $principal->id());
          $fields['character_id'] = 0;
          $source_id = 0;
          $owner_id = (int) $fields['uid'];
        }
        else {
        if ($source_ref !== NULL && (!is_int($source_ref) || $source_ref <= 0)) {
          throw new \InvalidArgumentException('actor_campaign_source_invalid');
        }
        $source_id = $source_ref ?? 0;
        $owner_id = in_array($type, ['actor.campaign.create', 'actor.campaign.follower.create'], TRUE) ? (int) $principal->id() : 0;
        if ($source_id > 0) {
          $source_query = $this->database->select('dc_campaign_characters', 'c')->fields('c', ['id', 'uid', 'instance_id', 'type', 'campaign_id', 'lifecycle_state', 'status'])
            ->condition('id', $source_id);
          if ($type === 'actor.campaign.follower.create') {
            $source_query->condition('campaign_id', [0, $campaign_id], 'IN');
          }
          else {
            $source_query->condition('campaign_id', 0);
          }
          $source = $source_query->forUpdate()->execute()->fetchAssoc();
          if (!$source) {
            throw new \UnexpectedValueException('actor_campaign_source_invalid:' . $source_id);
          }
            if (($fields['type'] ?? NULL) === 'pc'
              && (($source['type'] ?? NULL) !== 'pc' || (int) ($source['status'] ?? 0) !== 1
                || ($source['lifecycle_state'] ?? NULL) === 'draft_library'
                || (int) $principal->id() <= 0 || !self::mayEdit($source, $principal))) {
              throw new \InvalidArgumentException('actor_not_found', 404);
            }
            $owner_id = (int) $source['uid'];
          if ($type !== 'actor.campaign.follower.create') {
            $state = json_decode((string) ($fields['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
            if (!is_array($state)
              || (isset($state['content_id']) && $state['content_id'] !== $source['instance_id'])
              || (isset($state['source_canonical_actor_id']) && $state['source_canonical_actor_id'] !== $source['instance_id'])) {
              throw new \UnexpectedValueException('actor_campaign_source_identity_conflict:' . $instance_id);
            }
            if (!$placement && ($state['_campaign_identity']['explicit_clone'] ?? FALSE) !== TRUE
              && (new CampaignActorIdentityResolver($this->database))->findBySource($campaign_id, $source['instance_id'], TRUE) !== NULL) {
              throw new \DomainException('actor_campaign_source_instance_exists:' . $source['instance_id']);
            }
            $state['source_canonical_actor_id'] = $source['instance_id'];
            $fields['state_data'] = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
          }
        }
        $fields['uid'] = $owner_id;
        $fields['character_id'] = $type === 'actor.campaign.follower.create' ? 0 : $source_id;
        }
      }
      $now = $this->time->getRequestTime();
      $actor_uuid = $this->uuid->generate();
      if ((int) ($fields['campaign_id'] ?? 0) > 0) {
        $fields = $this->withoutCampaignActorVersions($fields);
      }
      $id = (int) $this->database->insert('dc_campaign_characters')->fields($fields + [
        'instance_id' => $actor_uuid,
      ] + [
        'uuid' => $actor_uuid,
        'uid' => (int) $principal->id(),
        'character_id' => 0,
        'created' => $now,
        'changed' => $now,
      ])->execute();
      $row = $this->database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', $id)->execute()->fetchAssoc();
      if ((int) $row['campaign_id'] > 0) {
        if ($type === 'actor.campaign.follower.create') {
          $created = $this->converter->convertRow(
            $row,
            self::decode($row['character_data']) ?? [],
            self::decode($row['state_data']) ?? []
          );
          if ($created['issues'] !== []) {
            throw new \InvalidArgumentException('actor_contract_invalid: ' . implode('; ', array_map(
              static fn(array $issue): string => $issue['path'] . ' ' . $issue['code'] . ' ' . $issue['detail'],
              $created['issues']
            )), 422);
          }
          $report = $this->validation->validateActor($created['document'], 'actor_authoring');
          if (!$report['valid_for_save']) {
            $blocking = array_filter($report['findings'], static fn(array $finding): bool => $finding['blocking']);
            throw new \InvalidArgumentException('actor_contract_invalid: ' . implode('; ', array_map(
              static fn(array $finding): string => $finding['path'] . ' ' . $finding['message'],
              $blocking
            )), 422);
          }
        }
        return [
          'committed' => TRUE,
          'command_type' => $type,
          'target' => ['scope' => 'campaign_instance', 'actor_uuid' => $actor_uuid, 'campaign_id' => (int) $row['campaign_id']],
          'actor_row_id' => $id,
          'changed' => [['path' => '/lifecycle/created', 'before' => FALSE, 'after' => TRUE]],
        ];
      }
      $created = $this->converter->convertRow($row, self::decode($row['character_data']) ?? [], self::decode($row['state_data']) ?? []);
      if ($created['issues'] !== []) {
        throw new \InvalidArgumentException('actor_contract_invalid: ' . implode('; ', array_map(static fn(array $issue): string => $issue['path'] . ' ' . $issue['code'] . ' ' . $issue['detail'], $created['issues'])), 422);
      }
      $report = $this->validation->validateActor($created['document'], 'actor_authoring');
      if (!$report['valid_for_save']) {
        $blocking = array_filter($report['findings'], static fn(array $finding): bool => $finding['blocking']);
        throw new \InvalidArgumentException('actor_contract_invalid: ' . implode('; ', array_map(static fn(array $finding): string => $finding['path'] . ' ' . $finding['message'], $blocking)), 422);
      }
      $this->recordCanonicalVersion($row);
      $command = ['command_id' => $this->uuid->generate(), 'type' => $type];
      $changed = [['path' => '/lifecycle/created', 'before' => FALSE, 'after' => TRUE]];
      $this->appendRevision($actor_uuid, 0, 0, $command, (int) $principal->id(), ['candidate' => $created['document'], 'changed' => $changed], $now);
      $scope = (int) $row['campaign_id'] > 0 ? 'campaign_instance' : ($row['lifecycle_state'] === 'draft_library' ? 'draft' : 'template');
      $receipt = [
        'contract' => self::RECEIPT_CONTRACT,
        'committed' => TRUE,
        'command_id' => $command['command_id'],
        'command_type' => $type,
        'target' => ['scope' => $scope, 'actor_uuid' => $actor_uuid] + ($scope === 'campaign_instance' ? ['campaign_id' => (int) $row['campaign_id']] : []),
        'actor_row_id' => $id,
        'new_revision' => 0,
        'changed' => $changed,
        'validation' => [
          'profile' => $report['profile'],
          'rules_version' => $report['rules_version'],
          'valid_for_save' => TRUE,
          'ready_for_publication' => $report['ready_for_publication'],
          'checks' => $report['checks'],
        ],
        'next_steps' => $report['next_steps'],
      ];
      $this->storeReceipt((int) $principal->id(), $command['command_id'], 'sha256:' . hash('sha256', $type . ':' . $actor_uuid . ':0'), $type, $actor_uuid, $receipt, $now);

      return $receipt;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  private function assertFollowerCreateIdentity(array $fields, array $owner): void {
    $state = json_decode((string) ($fields['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
    if (($owner['type'] ?? NULL) !== 'pc' || ($fields['type'] ?? NULL) !== 'npc'
      || !in_array($fields['role'] ?? NULL, FollowerSubsystemService::FOLLOWER_ROLES, TRUE)
      || !is_array($state) || ($state['_campaign_identity']['explicit_clone'] ?? NULL) !== TRUE
      || (int) ($state['_campaign_owner_actor_id'] ?? 0) !== (int) ($owner['id'] ?? 0)
      || array_key_exists('_spawn', $state) || array_key_exists('source_canonical_actor_id', $state)) {
      throw new \UnexpectedValueException('actor_campaign_follower_identity_invalid:' . (string) ($fields['instance_id'] ?? ''));
    }
  }

  /**
   * Bind an unplaced campaign actor to a unique published placement.
   */
  private function bindExistingPlacement(int $campaign_id, array $fields, AccountInterface $principal): ?array {
    $placement_state = json_decode((string) ($fields['state_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
    $spawn = $placement_state['_spawn'] ?? NULL;
    $actor_id = $placement_state['content_id'] ?? NULL;
    $room_id = $fields['location_ref'] ?? NULL;
    if (!is_array($placement_state) || !is_array($spawn)
      || !is_string($actor_id) || $actor_id === ''
      || !is_string($room_id) || $room_id === ''
      || ($fields['location_type'] ?? NULL) !== 'room'
      || ($fields['last_room_id'] ?? NULL) !== $room_id
      || !is_int($fields['position_q'] ?? NULL) || !is_int($fields['position_r'] ?? NULL)
      || !is_string($fields['position_h3'] ?? NULL) || $fields['position_h3'] === ''
      || ($spawn['room_id'] ?? NULL) !== $room_id
      || !is_string($spawn['placement_instance_id'] ?? NULL) || $spawn['placement_instance_id'] === ''
      || !is_array($spawn['state_defaults'] ?? []) || !is_array($spawn['overrides'] ?? [])
      || !is_array($placement_state['quests'] ?? [])) {
      throw new \UnexpectedValueException('campaign_actor_placement_identity_invalid');
    }
    $resolver = new CampaignActorIdentityResolver($this->database);
    $actor = $resolver->findUnplacedForPlacement($campaign_id, $room_id, $actor_id);
    if ($actor === NULL) {
      return NULL;
    }
    $state = json_decode((string) ($actor['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
    if (isset($state['quests']) && $state['quests'] !== [] && $state['quests'] !== ($placement_state['quests'] ?? [])) {
      throw new \DomainException('campaign_actor_placement_quests_conflict:' . $actor_id);
    }
    $state += (array) ($spawn['state_defaults'] ?? []);
    if (array_key_exists('hidden', (array) ($spawn['overrides'] ?? []))) {
      $state['hidden'] = $placement_state['hidden'];
    }
    $state['quests'] = $placement_state['quests'] ?? [];
    $state['_spawn'] = $spawn;
    $updates = array_intersect_key($fields, array_flip([
      'position_q', 'position_r', 'position_h3', 'last_room_id', 'location_type', 'location_ref',
    ]));
    $updates['state_data'] = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $receipt = $this->commitPreparedWrite((string) $actor['uuid'], (int) $actor['version'], 'actor.campaign.bind_placement', $updates, $principal, $campaign_id);
    $receipt['actor_row_id'] = (int) $actor['id'];
    return $receipt;
  }

  /**
   * Whether the principal may read and change this actor.
   *
   * Owners and character administrators may; definition editors may edit
   * library templates that mirror canonical actor definitions.
   */
  private static function mayEdit(array $row, AccountInterface $principal): bool {
    return (int) $row['uid'] === (int) $principal->id()
      || $principal->hasPermission('administer dungeoncrawler content')
      || $principal->hasPermission('edit any dungeoncrawler characters')
      || ($row['lifecycle_state'] === 'canonical_template' && (int) $row['campaign_id'] === 0
        && $principal->hasPermission('edit canonical dungeoncrawler definitions'));
  }

  private function withoutCampaignActorVersions(array $fields): array {
    foreach (['character_data', 'default_character_data', 'state_data'] as $column) {
      if (!isset($fields[$column]) || $fields[$column] === '') {
        continue;
      }
      $payload = json_decode((string) $fields[$column], FALSE, 512, JSON_THROW_ON_ERROR);
      if ($payload instanceof \stdClass && (property_exists($payload, 'canonical_actor_version') || property_exists($payload, 'source_canonical_actor_version'))) {
        unset($payload->canonical_actor_version, $payload->source_canonical_actor_version);
        $fields[$column] = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
      }
    }
    return $fields;
  }

  /**
   * Stores one idempotent command receipt.
   */
  private function storeReceipt(int $uid, string $command_id, string $request_hash, string $type, string $actor_uuid, array $receipt, int $now): void {
    $this->database->insert('dc_actor_command_receipts')->fields([
      'principal_uid' => $uid,
      'command_id' => $command_id,
      'request_hash' => $request_hash,
      'command_type' => $type,
      'actor_uuid' => $actor_uuid,
      'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      'created' => $now,
    ])->execute();
  }

  /**
   * Leaf pointers whose value differs between two documents.
   *
   * @return array<int, string>
   *   Sorted RFC 6901 pointers. A list is compared as one value.
   */
  private static function changedPaths(array $before, array $after, string $prefix = ''): array {
    $paths = [];
    foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
      $left = $before[$key] ?? NULL;
      $right = $after[$key] ?? NULL;
      if ($left === $right) {
        continue;
      }
      if ($left instanceof \stdClass && $right instanceof \stdClass
        && json_encode($left, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)
          === json_encode($right, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)) {
        continue;
      }
      $both_maps = is_array($left) && is_array($right) && !array_is_list($left) && !array_is_list($right);
      $paths = array_merge($paths, $both_maps ? self::changedPaths($left, $right, $prefix . '/' . $key) : [$prefix . '/' . $key]);
    }
    sort($paths);

    return $paths;
  }

  /**
   * Resolves and authorizes the command target.
   *
   * @return array<string, mixed>
   *   Either ['failure' => typed failure] or ['row' => array, 'scope' => string].
   */
  private function locate(array $command, AccountInterface $principal): array {
    $target = $command['target'];
    $row = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('uuid', $target['actor_uuid'])
      ->execute()->fetchAssoc();
    // An unauthorized caller learns nothing about whether the actor exists.
    if (!$row || !self::mayEdit($row, $principal)) {
      return ['failure' => $this->failure($command, 'actor_not_found', 'No actor matches this reference for the current user.', FALSE, ['Inspect the actor again and use its exact reference.'])];
    }
    $scope = (int) $row['campaign_id'] > 0 ? 'campaign_instance' : ($row['lifecycle_state'] === 'draft_library' ? 'draft' : 'template');
    if ($scope !== $target['scope'] || ($scope === 'campaign_instance' && (int) $row['campaign_id'] !== (int) $target['campaign_id'])) {
      return ['failure' => $this->failure($command, 'actor_scope_mismatch', "This actor is a {$scope}; the command addressed a {$target['scope']}.", FALSE, ['Inspect the actor again and address its actual scope.'])];
    }
    $is_lifecycle = in_array($command['type'], self::LIFECYCLE_COMMANDS, TRUE);
    if ((int) $row['status'] === self::STATUS_ARCHIVED && !$is_lifecycle) {
      return ['failure' => $this->failure($command, 'actor_precondition_failed', 'Archived actors cannot be edited. Restore the actor first.', FALSE, ['Restore the actor, then repeat the edit.'])];
    }

    return ['row' => $row, 'scope' => $scope];

  }

  /**
   * Executes wizard choices through the character creation rules owner.
   *
   * The rules owner validates eligibility and computes the stored values; its
   * write is committed by commitPrepared() under this command's identity.
   */
  private function executeChoices(array $command, AccountInterface $principal): array {
    $located = $this->locate($command, $principal);
    if (isset($located['failure'])) {
      return $located['failure'];
    }
    $this->activeCommand = ['command_id' => $command['command_id'], 'type' => $command['type']];
    $this->lastPreparedReceipt = NULL;
    try {
      $result = $this->creationRules()->applyValidatedChoices((int) $located['row']['id'], (int) ($command['base_revision'] ?? 0), $command['payload']['choices']);
    }
    catch (\InvalidArgumentException $exception) {
      if ($exception->getCode() !== 422) {
        throw $exception;
      }
      return $this->failure($command, 'actor_choice_ineligible', $exception->getMessage(), FALSE, ['Review the listed choices and pick valid options.']);
    }
    finally {
      $this->activeCommand = NULL;
    }
    if ($this->lastPreparedReceipt === NULL) {
      throw new \RuntimeException('actor_projection_invariant_failed: creation rules reported success without committing through the actor authority.');
    }

    $receipt = [
      'command_id' => $command['command_id'],
      'command_type' => $command['type'],
      'target' => $command['target'],
      'applied_fields' => $result['applied_fields'],
      'next_steps' => $result['next_steps'],
      'assistant_response' => $result['assistant_response'],
    ] + $this->lastPreparedReceipt;
    if ($located['scope'] !== 'campaign_instance') {
      $receipt['inspected_revision'] = $command['base_revision'];
    }
    return $receipt;
  }

  /**
   * The character creation rules owner, resolved on use to avoid a cycle.
   */
  private function creationRules(): \Drupal\dungeoncrawler_content\Service\CharacterCreationGmService {
    return \Drupal::service('dungeoncrawler_content.character_creation_gm');
  }

  /**
   * Appends the immutable history record for one changed revision.
   */
  private function appendRevision(string $actor_uuid, int $revision, int $parent, array $command, int $uid, array $plan, int $now): void {
    $document_json = json_encode($plan['candidate'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $this->database->insert('dc_actor_revisions')->fields([
      'actor_uuid' => $actor_uuid,
      'revision' => $revision,
      'parent_revision' => $parent,
      'command_id' => $command['command_id'],
      'command_type' => $command['type'],
      'principal_uid' => $uid,
      'changed_paths' => json_encode(array_column($plan['changed'], 'path'), JSON_THROW_ON_ERROR),
      'document' => $document_json,
      'content_hash' => 'sha256:' . hash('sha256', $document_json),
      'created' => $now,
    ])->execute();
  }

  private function recordCanonicalVersion(array $row): void {
    if ((int) ($row['campaign_id'] ?? -1) !== 0 || ($row['lifecycle_state'] ?? NULL) !== 'canonical_template') {
      return;
    }
    $character = json_decode((string) ($row['character_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($character) || !isset($character['canonical_actor_version'])) {
      return;
    }
    (new CanonicalActorVersionStorage($this->database))->record($row);
  }

  /**
   * Resolves, authorizes, applies and validates a command in memory.
   *
   * @return array<string, mixed>
   *   Either ['failure' => typed failure] or the planned change set.
   */
  private function plan(array $command, AccountInterface $principal, bool $envelope_checked): array {
    if (!$envelope_checked && ($envelope = $this->checkEnvelope($command)) !== NULL) {
      return ['failure' => $envelope];
    }
    $located = $this->locate($command, $principal);
    if (isset($located['failure'])) {
      return $located;
    }
    $row = $located['row'];
    $scope = $located['scope'];
    $is_lifecycle = in_array($command['type'], self::LIFECYCLE_COMMANDS, TRUE);

    $stored = ['character_data' => self::decode($row['character_data']), 'state_data' => self::decode($row['state_data'])];
    $before = $this->converter->convertRow($row, $stored['character_data'] ?? [], $stored['state_data'] ?? []);
    // Deleting needs no valid document; every other command does.
    if ($before['issues'] !== [] && $command['type'] !== 'actor.delete') {
      return ['failure' => $this->failure($command, 'actor_migration_blocked', 'This actor has stored values that do not map to the actor contract and must be repaired first.', FALSE, ['Repair the listed stored values, then repeat the edit.'], $before['issues'])];
    }

    $paths = self::PATHS[$command['type']] ?? [];
    $candidate = $before['document'];
    $changed = [];
    $columns = [];
    $seen = [];
    if ($command['type'] === 'actor.delete') {
      if ($scope === 'campaign_instance') {
        return ['failure' => $this->failure($command, 'actor_precondition_failed', 'A campaign actor cannot be deleted; its campaign state would be orphaned.', FALSE, ['Archive the actor instead.'])];
      }
      $instances = (int) $this->database->select('dc_campaign_characters', 'i')
        ->condition('source_character_id', (int) $row['id'])
        ->condition('id', (int) $row['id'], '<>')
        ->countQuery()->execute()->fetchField();
      if ($instances > 0) {
        return ['failure' => $this->failure($command, 'actor_precondition_failed', "This actor is the source of {$instances} campaign actor(s) and cannot be deleted.", FALSE, ['Archive the actor instead.'])];
      }
      $changed[] = ['path' => '/lifecycle/deleted', 'before' => FALSE, 'after' => TRUE];
    }
    elseif ($is_lifecycle && ($problem = $this->planLifecycle($command['type'], $row, $stored, $columns, $changed)) !== NULL) {
      return ['failure' => $this->failure($command, 'actor_precondition_failed', $problem, FALSE, ['An operator must set the status this actor returns to before it can be restored.'])];
    }
    foreach ($command['payload']['operations'] ?? [] as $index => $operation) {
      $path = $operation['path'];
      if (!isset($paths[$path]) || isset($seen[$path])) {
        $reason = isset($seen[$path]) ? 'is addressed more than once' : 'cannot be changed by ' . $command['type'];
        return ['failure' => $this->failure($command, 'actor_contract_invalid', "Operation {$index}: path {$path} {$reason}.", FALSE, ['Use only the paths this command type supports: ' . implode(', ', array_keys($paths)) . '.'])];
      }
      $seen[$path] = TRUE;
      if ($operation['op'] === 'unset' && $path === '/identity/name') {
        return ['failure' => $this->failure($command, 'actor_contract_invalid', 'An actor must keep a name.', FALSE, ['Set a new name instead of removing it.'])];
      }
      $old = self::get($candidate, $path);
      $new = $operation['op'] === 'set' ? $operation['value'] : NULL;
      if ($old === $new) {
        continue;
      }
      self::put($candidate, $path, $new);
      $changed[] = ['path' => $path, 'before' => $old, 'after' => $new];
      $this->writeStored($stored, $paths[$path], $new);
      if ($path === '/identity/name') {
        $columns['name'] = $new;
      }
    }

    if ($scope === 'campaign_instance') {
      return [
        'row' => $row,
        'revision' => (int) $row['version'],
        'candidate' => $candidate,
        'stored' => $stored,
        'columns' => $columns,
        'changed' => $changed,
        'validation' => NULL,
        'next_steps' => $changed === [] ? ['Nothing changed: the actor already has these values.'] : [],
      ];
    }
    $report = $this->validation->validateActor($candidate, 'actor_authoring');
    if ($command['type'] === 'actor.delete') {
      $report['next_steps'] = ['The actor was deleted. Its final state is kept in the revision history.'];
    }
    elseif (!$report['valid_for_save']) {
      $blocking = array_values(array_filter($report['findings'], static fn(array $finding): bool => $finding['blocking']));
      return ['failure' => $this->failure($command, 'actor_contract_invalid', 'The requested change does not satisfy the actor contract.', FALSE, $report['next_steps'], $blocking)];
    }

    return [
      'row' => $row,
      'revision' => (int) $row['version'],
      'candidate' => $candidate,
      'stored' => $stored,
      'columns' => $columns,
      'changed' => $changed,
      'validation' => [
        'profile' => $report['profile'],
        'rules_version' => $report['rules_version'],
        'valid_for_save' => $report['valid_for_save'],
        'ready_for_publication' => $report['ready_for_publication'],
        'checks' => $report['checks'],
      ],
      'next_steps' => $changed === []
        ? array_merge(['Nothing changed: the actor already has these values.'], $report['next_steps'])
        : $report['next_steps'],
    ];
  }

  /**
   * Plans archive or restore; archiving remembers the status to return to.
   *
   * @return string|null
   *   A precondition problem, or NULL when the plan is valid.
   */
  private function planLifecycle(string $type, array $row, array &$stored, array &$columns, array &$changed): ?string {
    $status = (int) $row['status'];
    $meta = is_array($stored['character_data']['_archive_meta'] ?? NULL) ? $stored['character_data']['_archive_meta'] : NULL;
    if ($type === 'actor.archive' && $status !== self::STATUS_ARCHIVED) {
      $stored['character_data'] ??= [];
      $stored['character_data']['_archive_meta'] = ['previous_status' => $status, 'archived_at' => $this->time->getRequestTime()];
      $columns['status'] = self::STATUS_ARCHIVED;
      $changed[] = ['path' => '/lifecycle/archived', 'before' => FALSE, 'after' => TRUE];
    }
    elseif ($type === 'actor.restore' && $status === self::STATUS_ARCHIVED) {
      if (!is_int($meta['previous_status'] ?? NULL) || $meta['previous_status'] === self::STATUS_ARCHIVED) {
        return 'This archived actor does not record the status it should return to.';
      }
      unset($stored['character_data']['_archive_meta']);
      $columns['status'] = $meta['previous_status'];
      $changed[] = ['path' => '/lifecycle/archived', 'before' => TRUE, 'after' => FALSE];
    }

    return NULL;
  }

  /**
   * Writes one stored key wherever it already lives, keeping copies equal.
   */
  private function writeStored(array &$stored, string $key, mixed $value): void {
    $written = FALSE;
    foreach (['character_data', 'state_data'] as $column) {
      if (!is_array($stored[$column])) {
        continue;
      }
      if (array_key_exists($key, $stored[$column])) {
        self::assign($stored[$column], $key, $value);
        $written = TRUE;
      }
      foreach (self::DUPLICATE_CONTAINERS as $container) {
        if (is_array($stored[$column][$container] ?? NULL) && array_key_exists($key, $stored[$column][$container])) {
          self::assign($stored[$column][$container], $key, $value);
        }
      }
    }
    if (!$written && $value !== NULL) {
      $stored['character_data'] ??= [];
      $stored['character_data'][$key] = $value;
    }
    if ($key === 'name' && is_array($stored['character_data']) && array_key_exists('display_name', $stored['character_data'])) {
      $stored['character_data']['display_name'] = $value;
    }
  }

  private static function assign(array &$container, string $key, mixed $value): void {
    if ($value === NULL) {
      unset($container[$key]);
      return;
    }
    $container[$key] = $value;
  }

  /**
   * @return array<string, mixed>|null
   *   A typed failure when the envelope violates the command schema.
   */
  private function checkEnvelope(array $command): ?array {
    $findings = $this->schemaValidator->validate($this->schema(), $command);
    if ($findings === []) {
      return NULL;
    }

    return $this->failure($command, 'actor_contract_invalid', 'The command envelope does not match actor-command-v1.', FALSE, ['Correct the listed fields and send the command again.'], $findings);
  }

  /**
   * @return array<string, mixed>
   *   The C8 failure shape.
   */
  private function failure(array $command, string $code, string $message, bool $retryable, array $next_steps, array $findings = []): array {
    return [
      'contract' => self::RECEIPT_CONTRACT,
      'committed' => FALSE,
      'code' => $code,
      'message' => $message,
      'boundary' => 'CharacterManager::executeActorCommand',
      'command_id' => is_string($command['command_id'] ?? NULL) ? $command['command_id'] : NULL,
      'retryable' => $retryable,
      'findings' => $findings,
      'next_steps' => $next_steps,
    ];
  }

  private static function decode(?string $json): ?array {
    if ($json === NULL || trim($json) === '') {
      return NULL;
    }
    $decoded = json_decode($json, TRUE);

    return is_array($decoded) ? $decoded : NULL;
  }

  private static function get(array $document, string $path): mixed {
    $node = $document;
    foreach (explode('/', substr($path, 1)) as $segment) {
      if (!is_array($node) || !array_key_exists($segment, $node)) {
        return NULL;
      }
      $node = $node[$segment];
    }

    return $node;
  }

  private static function put(array &$document, string $path, mixed $value): void {
    $segments = explode('/', substr($path, 1));
    $leaf = array_pop($segments);
    $node = &$document;
    foreach ($segments as $segment) {
      if (!isset($node[$segment]) || !is_array($node[$segment])) {
        if ($value === NULL) {
          return;
        }
        $node[$segment] = [];
      }
      $node = &$node[$segment];
    }
    if ($value === NULL) {
      unset($node[$leaf]);
      return;
    }
    $node[$leaf] = $value;
  }

  /**
   * Key-sorted copy so equal requests hash equally.
   */
  private static function canonicalize(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }
    if (!array_is_list($value)) {
      ksort($value);
    }

    return array_map([self::class, 'canonicalize'], $value);
  }

  private function schema(): array {
    if ($this->schema === NULL) {
      $path = dirname(__DIR__, 3) . '/config/schemas/actor_command.schema.json';
      $decoded = is_file($path) ? json_decode((string) file_get_contents($path), TRUE) : NULL;
      if (!is_array($decoded)) {
        throw new \RuntimeException('actor_schema_missing:actor_command.schema.json');
      }
      $this->schema = $decoded;
    }

    return $this->schema;
  }

}
