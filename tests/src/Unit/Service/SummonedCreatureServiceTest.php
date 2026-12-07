<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\ActorDocumentConverter;
use Drupal\dungeoncrawler_content\Service\ActorCatalogService;
use Drupal\dungeoncrawler_content\Service\ActorRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\CampaignMembershipService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\Validation\ActorDocumentValidator;
use Drupal\dungeoncrawler_content\Service\SummonedCreatureService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 */
final class SummonedCreatureServiceTest extends TestCase {

  #[\PHPUnit\Framework\Attributes\DataProvider('unauthorizedPrincipals')]
  public function testUnauthorizedSummonCannotBypassActorAuthority(int $uid): void {
    $database = $this->database();
    $this->schema($database);
    $this->seedSourceEncounter($database);
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('definitionPayload')->willReturn([
      'actor_id' => 'spell_animated_rope',
      'version' => '1.0.0',
      'actor_type' => 'npc',
      'display_name' => 'Animated Rope',
      'state_data' => ['class' => 'creature'],
    ]);
    $principal = $this->createMock(AccountInterface::class);
    $principal->method('id')->willReturn($uid);
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->expects($this->never())->method('upsertRuntimeRelationship');
    $service = new SummonedCreatureService(
      $database, $definitions, new CombatEncounterStore($database),
      new ActorRuntimeStateStore($database), $relationships,
      $this->actorCommands($database, FALSE), $principal, new \Drupal\Component\Uuid\Php(),
    );
    try {
      $service->spawnFromMutation(
        ['kind' => 'summon_creature_spawn', 'definition_id' => 'spell_animated_rope'],
        'caster',
        ['scope' => 'participant', 'id' => 'caster', 'entity_ref' => 'caster', 'participant_id' => 1],
        ['campaign_id' => 7, 'encounter_id' => 11, 'room_id' => 'room-a', 'action_id' => 'spell:animate_rope'],
      );
      $this->fail('A principal without campaign membership must be rejected by actor authority.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('actor_not_found', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 7)->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $database->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(1, (int) $database->select('combat_participants', 'p')->countQuery()->execute()->fetchField());
  }

  public static function unauthorizedPrincipals(): array {
    return ['anonymous' => [0], 'non-member' => [9]];
  }

  public function testSpawnRefreshAndDismissUseStandardCreatureActorLifecycle(): void {
    $database = $this->database();
    $this->schema($database);
    $this->seedSourceEncounter($database);
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->expects($this->once())
      ->method('definitionPayload')
      ->with('actor', 'spell_animated_rope')
      ->willReturn([
        'actor_id' => 'spell_animated_rope',
        'version' => '1.0.0',
        'actor_type' => 'npc',
        'display_name' => 'Animated Rope',
        'state_data' => [
          'name' => 'Animated Rope',
          'class' => 'creature',
          'species' => 'construct',
          'level' => -1,
          'hp_current' => 8,
          'max_hp' => 8,
          'ac' => 10,
          'hardness' => 2,
          'speed' => 10,
          'conditions' => [],
          'special_abilities' => [
            [
              'name' => 'Bind',
              'action_cost' => '1',
              'description' => 'Bind a creature.',
            ],
          ],
        ],
      ]);
    $service = new SummonedCreatureService(
      $database,
      $definitions,
      new CombatEncounterStore($database),
      new ActorRuntimeStateStore($database),
      $relationships = $this->createMock(
        RelationshipManagerService::class
      ),
      $processor = $this->actorCommands($database),
      $principal = $this->principal(),
      new \Drupal\Component\Uuid\Php(),
    );
    $mutation = [
      'kind' => 'summon_creature_spawn',
      'definition_id' => 'spell_animated_rope',
      'value_payload' => [
        'source_definition' => 'spell:animate_rope',
        'cast_command_count' => 2,
        'sustain_command_count' => 1,
        'commands' => ['bind', 'coil', 'crawl', 'knot', 'loop', 'tie', 'undo'],
      ],
    ];
    $relationships->expects($this->exactly(2))
      ->method('upsertRuntimeRelationship')
      ->with(7, $this->callback(
        static fn(array $edge): bool =>
          $edge['source_type'] === 'campaign_actor'
          && $edge['source_id'] === 'caster'
          && $edge['target_type'] === 'campaign_actor'
          && $edge['relationship_type'] === 'follower'
          && $edge['attitude'] === 'friendly'
          && !empty($edge['relationship_state']['temporary'])
      ))
      ->willReturn(1);
    $relationships->expects($this->once())
      ->method('removeRuntimeRelationship')
      ->with(
        7,
        $this->callback(
          static fn(string $id): bool => str_starts_with($id, 'summon-')
        )
      )
      ->willReturn(1);
    $target = [
      'scope' => 'participant',
      'id' => 'caster',
      'entity_ref' => 'caster',
      'participant_id' => 1,
    ];
    $context = [
      'campaign_id' => 7,
      'encounter_id' => 11,
      'room_id' => 'room-a',
      'source' => [
        'id' => 'caster',
        'entity_ref' => 'caster',
      ],
      'runtime_context' => [
        'spell_dc' => 19,
        'spell_attack_modifier' => 9,
        'target_hex' => ['q' => 4, 'r' => -2],
      ],
      'action_id' => 'spell:animate_rope',
      'now' => 1234,
    ];

    $spawned = $service->spawnFromMutation(
      $mutation,
      'caster',
      $target,
      $context
    );
    $initial = $database->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', $spawned['actor_row_id'])->execute()->fetchAssoc();
    $forged_state = json_decode($initial['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $forged_state['content_id'] = 'another-creature';
    $transaction = $database->startTransaction();
    try {
      $processor->refreshSummonedActor($initial['uuid'], 0, 7, [
        'character_data' => $initial['character_data'],
        'state_data' => json_encode($forged_state, JSON_THROW_ON_ERROR),
      ], $principal);
      $this->fail('A summon refresh cannot change source identity.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('campaign_actor_identity_change_forbidden:content_id', $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $database->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $context['is_sustain_spell'] = TRUE;
    $database->update('dc_campaign_characters')->fields([
      'name' => 'Campaign Rope',
    ])->condition('id', $spawned['actor_row_id'])->execute();
    $sustained = $service->spawnFromMutation(
      $mutation,
      'caster',
      $target,
      $context
    );

    $this->assertSame(
      $spawned['actor_instance_id'],
      $sustained['actor_instance_id']
    );
    $this->assertSame(1, $sustained['commands_remaining']);
    $actor = $database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('instance_id', $spawned['actor_instance_id'])
      ->execute()
      ->fetchAssoc();
    $this->assertSame('creature', $actor['class']);
    $this->assertSame('Campaign Rope', $actor['name']);
    $this->assertSame(200, (int) $actor['source_character_id']);
    $this->assertSame(0, (int) $actor['version']);
    $this->assertSame(4, (int) $actor['position_q']);
    $state = json_decode((string) $actor['state_data'], TRUE);
    $this->assertTrue($state['_campaign_identity']['explicit_clone']);
    $this->assertSame(0, (int) $database->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(
      'caster',
      $state['summon_contract']['source_actor_id']
    );
    $this->assertSame(1, $state['summon_contract']['commands_remaining']);
    $this->assertSame(
      'friendly',
      $state['summon_contract']['relationship']['attitude']
    );
    $runtime = $database->select(
      'dc_campaign_actor_runtime_state',
      'a'
    )
      ->fields('a', ['entity_payload'])
      ->condition(
        'actor_instance_id',
        $spawned['actor_instance_id']
      )
      ->execute()
      ->fetchField();
    $runtime_entity = json_decode((string) $runtime, TRUE);
    $this->assertSame(
      'follower',
      $runtime_entity['state']['metadata']['summon_contract']
        ['relationship']['relationship_type']
    );
    $this->assertSame(2, (int) $database->query(
      'SELECT COUNT(*) FROM {combat_participants} WHERE encounter_id = 11'
    )->fetchField());

    $dismissed = $service->dismissForCast(
      7,
      11,
      'caster',
      'spell:animate_rope'
    );
    $this->assertSame(1, $dismissed['participants_removed']);
    $this->assertSame(1, $dismissed['actors_removed']);
    $this->assertSame(1, $dismissed['relationships_removed']);
    $this->assertSame(
      [$spawned['actor_instance_id']],
      $dismissed['actor_instance_ids']
    );
    $this->assertSame(0, (int) $database->select(
      'dc_campaign_characters',
      'c'
    )->condition('campaign_id', 7)->countQuery()->execute()->fetchField());
    $this->assertSame(1, (int) $database->query(
      'SELECT COUNT(*) FROM {combat_participants} WHERE encounter_id = 11'
    )->fetchField());
  }

  private function database(): SqliteConnection {
    $options = ['database' => ':memory:'];
    return new SqliteConnection(
      SqliteConnection::open($options),
      $options
    );
  }

  private function schema(Connection $database): void {
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $database->query(
      'CREATE TABLE {dc_campaign_characters} ('
      . 'id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, campaign_id INTEGER, '
      . 'character_id INTEGER, source_character_id INTEGER NULL, '
      . 'name TEXT, level INTEGER, ancestry TEXT, class TEXT, '
      . 'hp_current INTEGER, hp_max INTEGER, armor_class INTEGER, '
      . 'experience_points INTEGER, position_q INTEGER, '
      . 'position_r INTEGER, position_h3 TEXT, last_room_id TEXT, '
      . 'instance_id TEXT, type TEXT, character_data TEXT, '
      . 'default_character_data TEXT NULL, default_locations TEXT NULL, '
      . 'portrait TEXT NULL, status INTEGER, uid INTEGER, role TEXT, '
      . 'lifecycle_state TEXT, state_data TEXT, location_type TEXT, '
      . 'location_ref TEXT, is_active INTEGER, joined INTEGER, '
      . 'created INTEGER, updated INTEGER, changed INTEGER, version INTEGER)'
    );
    $database->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $database->query('CREATE TABLE {dc_campaign_members} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, uid INTEGER)');
    $database->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY)');
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $database->schema()->createTable($name, $schema);
    }
    $database->query(
      'CREATE TABLE {combat_encounters} ('
      . 'id INTEGER PRIMARY KEY, campaign_id INTEGER, room_id TEXT, '
      . 'map_id TEXT NULL, status TEXT, current_round INTEGER, '
      . 'turn_index INTEGER, created INTEGER, updated INTEGER)'
    );
    $database->query(
      'CREATE TABLE {combat_participants} ('
      . 'id INTEGER PRIMARY KEY AUTOINCREMENT, encounter_id INTEGER, '
      . 'entity_id TEXT, entity_ref TEXT, name TEXT, team TEXT, '
      . 'status TEXT, initiative INTEGER, initiative_roll INTEGER NULL, '
      . 'ac INTEGER, hp INTEGER, max_hp INTEGER, actions_remaining INTEGER, '
      . 'attacks_this_turn INTEGER, reaction_available INTEGER, '
      . 'position_q INTEGER, position_r INTEGER, is_defeated INTEGER, '
      . 'created INTEGER, updated INTEGER)'
    );
    $database->query(
      'CREATE TABLE {combat_conditions} ('
      . 'id INTEGER PRIMARY KEY AUTOINCREMENT, participant_id INTEGER, '
      . 'encounter_id INTEGER, condition_type TEXT, removed_at_round INTEGER NULL)'
    );
    $database->query(
      'CREATE TABLE {dc_campaign_actor_runtime_state} ('
      . 'campaign_id INTEGER, actor_instance_id TEXT, '
      . 'entity_type TEXT, character_id INTEGER NULL, room_id TEXT NULL, '
      . 'entity_payload TEXT, created INTEGER, updated INTEGER, '
      . 'PRIMARY KEY (campaign_id, actor_instance_id))'
    );
  }

  private function seedSourceEncounter(Connection $database): void {
    $database->insert('dc_campaigns')->fields(['id' => 7])->execute();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 200, 'uuid' => 'canonical-creature', 'campaign_id' => 0,
      'instance_id' => 'spell_animated_rope', 'type' => 'npc', 'name' => 'Animated Rope',
      'status' => 1, 'lifecycle_state' => 'canonical_template', 'uid' => 9,
      'character_data' => '{"canonical_actor_version":"1.0.0"}', 'state_data' => '{}',
    ])->execute();
    $database->insert('combat_encounters')->fields([
      'id' => 11,
      'campaign_id' => 7,
      'room_id' => 'room-a',
      'map_id' => NULL,
      'status' => 'active',
      'current_round' => 1,
      'turn_index' => 0,
      'created' => 1234,
      'updated' => 1234,
    ])->execute();
    $database->insert('combat_participants')->fields([
      'id' => 1,
      'encounter_id' => 11,
      'entity_id' => 'caster',
      'entity_ref' => json_encode([
        'instance_id' => 'caster',
        'spell_dc' => 19,
        'spell_attack_modifier' => 9,
      ], JSON_THROW_ON_ERROR),
      'name' => 'Caster',
      'team' => 'player',
      'status' => 'active',
      'initiative' => 12,
      'initiative_roll' => 12,
      'ac' => 18,
      'hp' => 30,
      'max_hp' => 30,
      'actions_remaining' => 3,
      'attacks_this_turn' => 0,
      'reaction_available' => 1,
      'position_q' => 1,
      'position_r' => 1,
      'is_defeated' => 0,
      'created' => 1234,
      'updated' => 1234,
    ])->execute();
  }

  private function principal(): AccountInterface {
    $principal = $this->createMock(AccountInterface::class);
    $principal->method('id')->willReturn(9);
    return $principal;
  }

  private function actorCommands(Connection $database, bool $authorized = TRUE): ActorCommandProcessor {
    $catalog = $this->createMock(ActorCatalogService::class);
    $converter = new ActorDocumentConverter($catalog);
    $validation = $this->createMock(StateValidationService::class);
    $validator = new ActorDocumentValidator(new DefinitionSchemaValidator(), $catalog);
    $validation->method('validateActor')->willReturnCallback($validator->validate(...));
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1234);
    $uuid = $this->createMock(UuidInterface::class);
    $counter = 0;
    $uuid->method('generate')->willReturnCallback(static function () use (&$counter): string {
      return sprintf('00000000-0000-4000-8000-%012d', ++$counter);
    });
    if ($authorized) {
      $database->insert('dc_campaign_members')->fields(['campaign_id' => 7, 'uid' => 9])->execute();
    }
    $authorization = new CampaignAuthorizationService($database, new CampaignMembershipService($database, $time));
    return new ActorCommandProcessor(
      $database, new DefinitionSchemaValidator(), $converter, $validation, $time, $uuid, $authorization
    );
  }

}
