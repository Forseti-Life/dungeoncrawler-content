<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\Actor\CampaignActorIdentityResolver;

/**
 * Materializes and removes spell-owned standard creature actors.
 */
final class SummonedCreatureService {

  public function __construct(
    private readonly Connection $database,
    private readonly CanonicalDefinitionService $definitions,
    private readonly CombatEncounterStore $encounters,
    private readonly ActorRuntimeStateStore $actorRuntime,
    private readonly RelationshipManagerService $relationships,
    private readonly ActorCommandProcessor $actorCommands,
    private readonly AccountInterface $principal,
    private readonly UuidInterface $uuid,
  ) {}

  /**
   * Summon or refresh one canonical creature actor for a spell source.
   *
   * @return array<string, mixed>
   */
  public function spawnFromMutation(
    array $mutation,
    string $source_actor_id,
    array $target,
    array $context,
  ): array {
    $campaign_id = (int) ($context['campaign_id'] ?? 0);
    $encounter_id = (int) ($context['encounter_id'] ?? 0);
    $source_actor_id = trim($source_actor_id);
    $definition_id = strtolower(trim((string) (
      $mutation['definition_id']
      ?? $mutation['effect_name']
      ?? ''
    )));
    if ($campaign_id <= 0 || $encounter_id <= 0
      || $source_actor_id === '' || $definition_id === '') {
      throw new \InvalidArgumentException(
        'Creature summon requires campaign, encounter, source actor, and canonical actor definition ids.'
      );
    }

    $encounter = $this->encounters->loadEncounter($encounter_id);
    if (!is_array($encounter)
      || (int) ($encounter['campaign_id'] ?? 0) !== $campaign_id) {
      throw new \RuntimeException(
        'summon_encounter_not_found:' . $encounter_id
      );
    }
    $source = $this->participantByRefOrId(
      $encounter,
      $source_actor_id,
      (int) ($target['participant_id'] ?? $target['id'] ?? 0)
    );
    if (!is_array($source)) {
      throw new \RuntimeException(
        'summon_source_participant_not_found:' . $source_actor_id
      );
    }
    $existing_instance_id = $this->existingSummonInstance($encounter, $source_actor_id, $definition_id);
    $existing_row = NULL;
    if ($existing_instance_id !== NULL) {
      $existing_rows = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c')
        ->condition('campaign_id', $campaign_id)
        ->condition('instance_id', $existing_instance_id)
        ->range(0, 2)
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      if (count($existing_rows) > 1) {
        throw new \UnexpectedValueException('campaign_actor_instance_ambiguous:' . $existing_instance_id);
      }
      $existing_row = $existing_rows[0] ?? NULL;
      if (!is_array($existing_row)) {
        throw new \UnexpectedValueException('summon_campaign_actor_missing:' . $existing_instance_id);
      }
    }
    if (is_array($existing_row)) {
      $state = json_decode((string) ($existing_row['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($state)) {
        throw new \UnexpectedValueException('summon_campaign_actor_state_invalid:' . $existing_instance_id);
      }
      $definition = [
        'actor_type' => 'npc',
        'display_name' => (string) $existing_row['name'],
        'state_data' => $state,
      ];
    }
    else {
      $definition = $this->definitions->definitionPayload('actor', $definition_id);
      $state = is_array($definition['state_data'] ?? NULL) ? $definition['state_data'] : [];
      if (($definition['actor_type'] ?? NULL) !== 'npc'
        || strtolower(trim((string) ($state['class'] ?? ''))) !== CanonicalDefinitionService::CREATURE_CLASS) {
        throw new \UnexpectedValueException('summon_definition_not_creature:' . $definition_id);
      }
    }
    unset($state['canonical_actor_version'], $state['source_canonical_actor_version']);

    $room_id = trim((string) (
      $context['room_id']
      ?? $encounter['room_id']
      ?? ''
    ));
    if ($room_id === '') {
      throw new \RuntimeException(
        'summon_room_not_found:' . $encounter_id
      );
    }
    $instance_id = '';
    $now = (int) ($context['now'] ?? time());
    $payload = is_array($mutation['value_payload'] ?? NULL)
      ? $mutation['value_payload']
      : [];
    $is_sustain = !empty($context['is_sustain_spell']);
    $commands_remaining = max(0, (int) (
      $payload[$is_sustain
        ? 'sustain_command_count'
        : 'cast_command_count']
      ?? ($is_sustain ? 1 : 2)
    ));
    $source_entity = json_decode(
      (string) ($source['entity_ref'] ?? '{}'),
      TRUE
    );
    $source_entity = is_array($source_entity) ? $source_entity : [];
    $runtime = is_array($context['runtime_context'] ?? NULL)
      ? $context['runtime_context']
      : [];
    $spawn_hex = is_array($runtime['target_hex'] ?? NULL)
      ? $runtime['target_hex']
      : (is_array($runtime['destination_hex'] ?? NULL)
        ? $runtime['destination_hex']
        : []);
    $spell_dc = (int) (
      $context['runtime_context']['spell_dc']
      ?? $source_entity['spell_dc']
      ?? $context['spell_dc']
      ?? 10
    );
    $spell_attack_modifier = (int) (
      $context['runtime_context']['spell_attack_modifier']
      ?? $source_entity['spell_attack_modifier']
      ?? $context['spell_attack_modifier']
      ?? 0
    );
    $summon_contract = [
      'schema_version' => 'summoned-creature-v1',
      'source_actor_id' => $source_actor_id,
      'source_definition' => strtolower(trim((string) (
        $payload['source_definition']
        ?? $context['action_id']
        ?? ''
      ))),
      'canonical_actor_definition_id' => $definition_id,
      'created_at' => $now,
      'spell_dc' => $spell_dc,
      'spell_attack_modifier' => $spell_attack_modifier,
      'commands_remaining' => $commands_remaining,
      'cast_command_count' => max(0, (int) (
        $payload['cast_command_count'] ?? 2
      )),
      'sustain_command_count' => max(0, (int) (
        $payload['sustain_command_count'] ?? 1
      )),
      'command_catalog' => array_values(array_map(
        static fn(mixed $command): string => strtolower(trim(
          (string) $command
        )),
        (array) ($payload['commands'] ?? [])
      )),
      'duration' => is_array($mutation['duration'] ?? NULL)
        ? $mutation['duration']
        : (string) ($mutation['duration'] ?? ''),
    ];
    $relationship = is_array($payload['relationship'] ?? NULL)
      ? $payload['relationship']
      : [];
    $summon_contract['relationship'] = [
      'relationship_type' => strtolower(trim((string) (
        $relationship['relationship_type'] ?? 'follower'
      ))),
      'attitude' => strtolower(trim((string) (
        $relationship['attitude'] ?? 'friendly'
      ))),
      'status' => strtolower(trim((string) (
        $relationship['status'] ?? 'active'
      ))),
    ];

    $character_data = is_array($existing_row)
      ? json_decode((string) ($existing_row['character_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR)
      : $state;
    if (!is_array($character_data)) {
      throw new \UnexpectedValueException('summon_campaign_actor_character_invalid:' . $definition_id);
    }
    $character_data['name'] = (string) (
      $definition['display_name'] ?? $state['name'] ?? $definition_id
    );
    $character_data['type'] = 'npc';
    $character_data['step'] = 8;
    $character_data['source_canonical_actor_id'] = $definition_id;
    $character_data['summon_contract'] = $summon_contract;

    $state_data = $state;
    $state_data['content_id'] = $definition_id;
    $state_data['source_canonical_actor_id'] = $definition_id;
    $state_data['_campaign_identity'] = ['explicit_clone' => TRUE];
    $state_data['runtime_entity_id'] = $instance_id;
    $state_data['owner_character_id'] = $source_actor_id;
    $state_data['team'] = (string) (
      $source['team'] ?? $source_entity['team'] ?? 'neutral'
    );
    $state_data['summon_contract'] = $summon_contract;
    $stats = is_array($state_data['stats'] ?? NULL)
      ? $state_data['stats']
      : [];
    $stats += [
      'ac' => (int) ($state['ac'] ?? 10),
      'currentHp' => (int) ($state['hp_current'] ?? $state['max_hp'] ?? 0),
      'maxHp' => (int) ($state['max_hp'] ?? $state['hp_current'] ?? 0),
      'perception' => (int) ($state['perception'] ?? 0),
    ];
    $stats['ac'] = (int) ($state['ac'] ?? $stats['ac']);
    $stats['currentHp'] = (int) (
      $state['hp_current'] ?? $stats['currentHp']
    );
    $stats['maxHp'] = (int) (
      $state['max_hp'] ?? $stats['maxHp']
    );
    $state_data['stats'] = $stats;

    $row = [
      'campaign_id' => $campaign_id,
      'character_id' => 0,
      'source_character_id' => NULL,
      'name' => $character_data['name'],
      'level' => (int) ($state['level'] ?? 0),
      'ancestry' => (string) (
        $state['species'] ?? $state['ancestry'] ?? 'creature'
      ),
      'class' => CanonicalDefinitionService::CREATURE_CLASS,
      'hp_current' => (int) (
        $state['hp_current'] ?? $state['max_hp'] ?? 0
      ),
      'hp_max' => (int) (
        $state['max_hp'] ?? $state['hp_current'] ?? 0
      ),
      'armor_class' => (int) ($state['ac'] ?? 10),
      'experience_points' => 0,
      'position_q' => (int) (
        $spawn_hex['q'] ?? $source['position_q'] ?? 0
      ),
      'position_r' => (int) (
        $spawn_hex['r'] ?? $source['position_r'] ?? 0
      ),
      'position_h3' => strtolower(trim((string) (
        $source_entity['position_h3']
        ?? $source_entity['placement']['h3_index_res14']
        ?? ''
      ))),
      'last_room_id' => $room_id,
      'instance_id' => $instance_id,
      'type' => 'npc',
      'character_data' => json_encode(
        $character_data,
        JSON_UNESCAPED_UNICODE
          | JSON_UNESCAPED_SLASHES
          | JSON_THROW_ON_ERROR
      ),
      'default_character_data' => NULL,
      'default_locations' => NULL,
      'portrait' => NULL,
      'status' => 1,
      'uid' => 0,
      'role' => 'summoned_creature',
      'lifecycle_state' => 'campaign_npc',
      'state_data' => json_encode(
        $state_data,
        JSON_UNESCAPED_UNICODE
          | JSON_UNESCAPED_SLASHES
          | JSON_THROW_ON_ERROR
      ),
      'location_type' => 'room',
      'location_ref' => $room_id,
      'is_active' => 1,
      'joined' => $now,
      'updated' => $now,
      'changed' => $now,
    ];

    $transaction = $this->database->startTransaction();
    try {
      $identity = new CampaignActorIdentityResolver($this->database);
      $identity->lockCampaign($campaign_id);
      $locked_encounter = $this->encounters->loadEncounter($encounter_id);
      if (!is_array($locked_encounter) || (int) ($locked_encounter['campaign_id'] ?? 0) !== $campaign_id) {
        throw new \RuntimeException('summon_encounter_not_found:' . $encounter_id);
      }
      $canonical = !is_array($existing_row)
        ? $identity->loadSource($definition_id, TRUE, TRUE)
        : NULL;
      if (!is_array($existing_row) && $canonical === []) {
        throw new \OutOfBoundsException('summon_actor_source_missing:' . $definition_id);
      }
      $instance_id = $existing_instance_id
        ?? 'summon-' . $this->uuid->generate();
      $state_data['runtime_entity_id'] = $instance_id;
      $row['instance_id'] = $instance_id;
      $row['state_data'] = json_encode($state_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      $existing_rows = $this->database->select(
        'dc_campaign_characters',
        'c'
      )
        ->fields('c', ['id', 'uuid', 'version', 'source_character_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('instance_id', $instance_id)
        ->forUpdate()
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      if (count($existing_rows) > 1) {
        throw new \UnexpectedValueException('campaign_actor_instance_ambiguous:' . $instance_id);
      }
      $existing = $existing_rows[0] ?? NULL;
      if ($existing !== NULL) {
        $actor_row_id = (int) $existing['id'];
        $refresh = $row;
        unset($refresh['campaign_id'], $refresh['instance_id'], $refresh['character_id'], $refresh['source_character_id'], $refresh['uid'], $refresh['type'], $refresh['default_character_data'], $refresh['default_locations'], $refresh['portrait'], $refresh['changed']);
        $this->actorCommands->refreshSummonedActor((string) $existing['uuid'], (int) $existing['version'], $campaign_id, $refresh, $this->principal);
      }
      else {
        $row['source_character_id'] = (int) ($canonical['id'] ?? 0);
        $fields = $row;
        unset($fields['character_id'], $fields['uid'], $fields['changed']);
        $receipt = $this->actorCommands->createPrepared('actor.campaign.instantiate', $fields, $this->principal);
        $actor_row_id = (int) ($receipt['actor_row_id'] ?? 0);
        if ($actor_row_id <= 0) {
          throw new \UnexpectedValueException('summon_actor_identity_invalid:' . $instance_id);
        }
      }

      $runtime_entity = [
        'entity_type' => 'npc',
        'instance_id' => $instance_id,
        'entity_instance_id' => $instance_id,
        'entity_id' => $instance_id,
        'character_id' => $actor_row_id,
        'owner_character_id' => $source_actor_id,
        'entity_ref' => ['content_id' => $definition_id],
        'placement' => [
          'room_id' => $room_id,
          'hex' => [
            'q' => (int) $row['position_q'],
            'r' => (int) $row['position_r'],
          ],
          'h3_index_res14' => (string) $row['position_h3'],
        ],
        'traits' => array_map(
          'strval',
          (array) ($state['traits'] ?? [])
        ),
        'state' => [
          'character_data' => $character_data,
          'abilities' => (array) ($state['abilities'] ?? []),
          'saves' => (array) ($state['saves'] ?? []),
          'skills' => (array) ($state['skills'] ?? []),
          'attacks' => (array) ($state['attacks'] ?? []),
          'special_abilities' => (array) (
            $state['special_abilities'] ?? []
          ),
          'conditions' => (array) ($state['conditions'] ?? []),
          'metadata' => [
            'display_name' => $character_data['name'],
            'name' => $character_data['name'],
            'runtime_entity_id' => $instance_id,
            'campaign_character_id' => $actor_row_id,
            'owner_character_id' => $source_actor_id,
            'owner_id' => $source_actor_id,
            'source_definition' => $summon_contract['source_definition'],
            'team' => $state_data['team'],
            'level' => (int) $row['level'],
            'class' => CanonicalDefinitionService::CREATURE_CLASS,
            'ancestry' => $state['species'] ?? 'creature',
            'stats' => $stats,
            'spell_dc' => $spell_dc,
            'spell_attack_modifier' => $spell_attack_modifier,
            'actions_per_turn' => max(
              1,
              $commands_remaining
            ),
            'summon_contract' => $summon_contract,
            'bond_contract' => [
              'owner_character_id' => $source_actor_id,
              'owner_id' => $source_actor_id,
            ],
          ],
        ],
      ];
      $this->actorRuntime->syncFromEntities(
        $campaign_id,
        [$runtime_entity]
      );
      $participant_id = $this->encounters->upsertParticipant(
        $encounter_id,
        [
          'entity_id' => $instance_id,
          'entity_ref' => $runtime_entity,
          'name' => $character_data['name'],
          'team' => $state_data['team'],
          'status' => 'active',
          'initiative' => (int) ($source['initiative'] ?? 0),
          'initiative_roll' => $source['initiative_roll'] ?? NULL,
          'ac' => (int) $row['armor_class'],
          'hp' => (int) $row['hp_current'],
          'max_hp' => (int) $row['hp_max'],
          'actions_remaining' => $commands_remaining,
          'position_q' => (int) $row['position_q'],
          'position_r' => (int) $row['position_r'],
          'is_defeated' => 0,
        ]
      );
      $relationship_id = $this->relationshipId($instance_id);
      $this->relationships->upsertRuntimeRelationship(
        $campaign_id,
        [
          'relationship_id' => $relationship_id,
          'source_type' => 'campaign_actor',
          'source_id' => $source_actor_id,
          'target_type' => 'campaign_actor',
          'target_id' => $instance_id,
          'relationship_type' => (string) $summon_contract['relationship']['relationship_type'],
          'attitude' => (string) $summon_contract['relationship']['attitude'],
          'status' => (string) $summon_contract['relationship']['status'],
          'relationship_state' => [
            'schema_version' => 'temporary-summon-relationship-v1',
            'temporary' => TRUE,
            'source_definition' => $summon_contract['source_definition'],
            'source_actor_id' => $source_actor_id,
            'target_actor_id' => $instance_id,
            'created_at' => $now,
            'canonical_actor_definition_id' => $definition_id,
          ],
        ]
      );
      unset($transaction);
    }
    catch (\Throwable $exception) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      throw $exception;
    }

    return [
      'kind' => 'summon_creature_spawn',
      'definition_id' => $definition_id,
      'actor_row_id' => $actor_row_id,
      'participant_id' => $participant_id,
      'actor_instance_id' => $instance_id,
      'name' => $character_data['name'],
      'source_actor_id' => $source_actor_id,
      'commands_remaining' => $commands_remaining,
      'relationship_id' => $relationship_id,
    ];
  }

  /**
   * Remove every summon belonging to one sustained spell cast.
   *
   * @return array<string, int>
   */
  public function dismissForCast(
    int $campaign_id,
    int $encounter_id,
    string $source_actor_id,
    string $source_definition
  ): array {
    if ($campaign_id <= 0 || $encounter_id <= 0
      || trim($source_actor_id) === ''
      || trim($source_definition) === '') {
      throw new \InvalidArgumentException(
        'Summon dismissal requires campaign, encounter, source actor, and source definition ids.'
      );
    }
    $source_actor_id = trim($source_actor_id);
    $source_definition = strtolower(trim($source_definition));
    $participant_ids = [];
    $instance_ids = [];
    $relationship_ids = [];
    foreach ((array) ($this->encounters->loadEncounter($encounter_id)
      ['participants'] ?? []) as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      $entity = json_decode(
        (string) ($participant['entity_ref'] ?? '{}'),
        TRUE
      );
      $metadata = is_array($entity['state']['metadata'] ?? NULL)
        ? $entity['state']['metadata']
        : [];
      $contract = is_array($metadata['summon_contract'] ?? NULL)
        ? $metadata['summon_contract']
        : [];
      if (strtolower(trim((string) (
        $contract['source_definition'] ?? ''
      ))) !== $source_definition
        || trim((string) (
          $contract['source_actor_id'] ?? ''
        )) !== $source_actor_id) {
        continue;
      }
      $participant_ids[] = (int) ($participant['id'] ?? 0);
      $instance_id = trim((string) (
        $entity['instance_id']
        ?? $participant['entity_id']
        ?? ''
      ));
      $instance_ids[] = $instance_id;
      $relationship_ids[] = $this->relationshipId($instance_id);
    }
    $participant_ids = array_values(array_filter($participant_ids));
    $instance_ids = array_values(array_unique(array_filter($instance_ids)));
    $relationship_ids = array_values(array_unique(array_filter(
      $relationship_ids
    )));
    $transaction = $this->database->startTransaction();
    try {
      if ($participant_ids !== []) {
        $this->database->delete('combat_participants')
          ->condition('id', $participant_ids, 'IN')
          ->execute();
      }
      if ($instance_ids !== []
        && $this->database->schema()->tableExists(
          'dc_campaign_actor_runtime_state'
        )) {
        $this->database->delete('dc_campaign_actor_runtime_state')
          ->condition('campaign_id', $campaign_id)
          ->condition('actor_instance_id', $instance_ids, 'IN')
          ->execute();
      }
      if ($instance_ids !== []) {
        $this->database->delete('dc_campaign_characters')
          ->condition('campaign_id', $campaign_id)
          ->condition('instance_id', $instance_ids, 'IN')
          ->execute();
      }
      $relationships_removed = 0;
      foreach ($relationship_ids as $relationship_id) {
        $relationships_removed += $this->relationships
          ->removeRuntimeRelationship(
            $campaign_id,
            $relationship_id
          );
      }
      unset($transaction);
    }
    catch (\Throwable $exception) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      throw $exception;
    }

    return [
      'participants_removed' => count($participant_ids),
      'actors_removed' => count($instance_ids),
      'participant_ids' => $participant_ids,
      'actor_instance_ids' => $instance_ids,
      'relationships_removed' => $relationships_removed,
    ];
  }

  private function participantByRefOrId(
    array $encounter,
    string $source_actor_id,
    int $participant_id
  ): ?array {
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      if ($participant_id > 0
        && (int) ($participant['id'] ?? 0) === $participant_id) {
        return $participant;
      }
      if (strtolower((string) (
        $participant['entity_id'] ?? ''
      )) === strtolower($source_actor_id)) {
        return $participant;
      }
      $entity = json_decode(
        (string) ($participant['entity_ref'] ?? '{}'),
        TRUE
      );
      foreach (['instance_id', 'entity_id', 'actor_id'] as $key) {
        if (is_array($entity)
          && strtolower((string) ($entity[$key] ?? ''))
            === strtolower($source_actor_id)) {
          return $participant;
        }
      }
    }
    return NULL;
  }

  private function existingSummonInstance(array $encounter, string $source_actor_id, string $definition_id): ?string {
    $matches = [];
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      $entity = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
      if (!is_array($entity)) {
        continue;
      }
      $contract = $entity['state']['metadata']['summon_contract'] ?? NULL;
      if (!is_array($contract)
        || strtolower((string) ($contract['source_actor_id'] ?? '')) !== strtolower($source_actor_id)
        || ($contract['canonical_actor_definition_id'] ?? NULL) !== $definition_id) {
        continue;
      }
      $instance_id = (string) ($entity['instance_id'] ?? $participant['entity_id'] ?? '');
      if ($instance_id === '') {
        throw new \UnexpectedValueException('summon_actor_identity_invalid:' . $definition_id);
      }
      $matches[] = $instance_id;
    }
    if (count($matches) > 1) {
      throw new \UnexpectedValueException('summon_actor_identity_ambiguous:' . $definition_id);
    }
    return $matches[0] ?? NULL;
  }

  private function relationshipId(string $instance_id): string {
    return 'summon-rel-' . $instance_id;
  }

}
