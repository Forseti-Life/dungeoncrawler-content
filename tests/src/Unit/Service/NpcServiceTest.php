<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\CampaignMembershipService;
use Drupal\dungeoncrawler_content\Service\FactionGenerationService;
use Drupal\dungeoncrawler_content\Service\InstitutionMembershipService;
use Drupal\dungeoncrawler_content\Service\NameGeneratorService;
use Drupal\dungeoncrawler_content\Service\NpcService;
use Drupal\dungeoncrawler_content\Service\NpcSheetGenerationService;
use Drupal\dungeoncrawler_content\Service\StorylineActorSourceBindingStorage;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use PHPUnit\Framework\TestCase;

/**
 * Covers NPC-side faction-generation request resolution.
 *
 * @group dungeoncrawler_content
 * @group social
 */
class NpcServiceTest extends TestCase {

  public function testResolveNpcFactionCreateRequestsPromotesFactionRefs(): void {
    $faction_generation = $this->createMock(FactionGenerationService::class);
    $faction_generation->expects($this->once())
      ->method('createOrReuseFactionForNeed')
      ->with(88, $this->callback(function (array $request): bool {
        return ($request['label'] ?? '') === 'Keepers of the Third Bell'
          && ($request['requestSource'] ?? '') === 'npc_authoring_support';
      }))
      ->willReturn([
        'campaignSubjectId' => 'institution_allegiance_keepers-of-the-third-bell',
      ]);

    $service = new NpcService(
      $this->createMock(Connection::class),
      $this->createMock(AccountInterface::class),
      $this->createMock(NpcSheetGenerationService::class),
      $this->createMock(InstitutionMembershipService::class),
      $faction_generation,
      $this->createMock(NameGeneratorService::class),
    );

    $payload = [
      'faction_create_requests' => [[
        'label' => 'Keepers of the Third Bell',
        'whyExistingFactionIsInsufficient' => 'Need a bell-watch mutual aid order for this district.',
        'publicFace' => 'Neighborhood watch',
      ]],
    ];

    $method = new \ReflectionMethod(NpcService::class, 'resolveNpcFactionCreateRequests');
    $method->setAccessible(TRUE);
    $method->invokeArgs($service, [88, &$payload]);

    $this->assertSame([[
      'subject_id' => 'institution_allegiance_keepers-of-the-third-bell',
      'metadata' => [
        'created_via' => 'npc_service',
        'request_source' => 'npc_authoring_support',
      ],
    ]], $payload['faction_refs']);
    $this->assertArrayNotHasKey('faction_create_requests', $payload);
  }

  public function testCreateNpcValidatesBasePayloadBeforeFactionGeneration(): void {
    $faction_generation = $this->createMock(FactionGenerationService::class);
    $faction_generation->expects($this->never())
      ->method('createOrReuseFactionForNeed');

    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(7);
    $account->method('hasPermission')->with('administer dungeoncrawler content')->willReturn(FALSE);

    $result = new class {
      public function fields($table, $fields) { return $this; }
      public function condition($field, $value, $operator = NULL) { return $this; }
      public function execute() { return $this; }
      public function fetchField() { return 7; }
    };

    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn($result);
    $membership = $this->createMock(CampaignMembershipService::class);
    $membership->method('isMember')->willReturn(TRUE);

    $service = new NpcService(
      $database,
      $account,
      $this->createMock(NpcSheetGenerationService::class),
      $this->createMock(InstitutionMembershipService::class),
      $faction_generation,
      NULL,
      $membership,
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('name is required');
    $service->createNpc(88, [
      'role' => 'neutral',
      'attitude' => 'indifferent',
      'faction_create_requests' => [[
        'label' => 'Keepers of the Third Bell',
        'whyExistingFactionIsInsufficient' => 'Need a bell-watch mutual aid order for this district.',
        'publicFace' => 'Neighborhood watch',
      ]],
    ]);
  }

  public function testCreateNpcStartsTransactionBeforeFactionGeneration(): void {
    $order = [];
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(7);
    $account->method('hasPermission')->with('administer dungeoncrawler content')->willReturn(FALSE);

    $campaign_owner_result = new class {
      public function fields($table, $fields) { return $this; }
      public function condition($field, $value, $operator = NULL) { return $this; }
      public function range($start = 0, $length = NULL) { return $this; }
      public function forUpdate() { return $this; }
      public function execute() { return $this; }
      public function fetchField() { return 7; }
    };
    $actor_instance_result = new class {
      public function fields($table, $fields) { return $this; }
      public function condition($field, $value, $operator = NULL) { return $this; }
      public function range($start = 0, $length = NULL) { return $this; }
      public function forUpdate() { return $this; }
      public function execute() { return $this; }
      public function fetchField() { return FALSE; }
    };
    $database = $this->createMock(Connection::class);
    $database->method('inTransaction')->willReturn(TRUE);
    $database->method('select')->willReturnCallback(static function (string $table, ...$unused) use ($campaign_owner_result, $actor_instance_result) {
      return $table === 'dc_campaign_characters' ? $actor_instance_result : $campaign_owner_result;
    });
    $database->expects($this->once())
      ->method('startTransaction')
      ->willReturnCallback(static function () use (&$order) {
        $order[] = 'transaction';
        return new class() {
          public function rollBack(): void {}
        };
      });
    $actor_commands = $this->createMock(ActorCommandProcessor::class);
    $actor_commands->expects($this->once())->method('createPrepared')
      ->with('actor.campaign.create', $this->callback(static fn(array $fields): bool =>
        $fields['instance_id'] === 'campaign_88_npc_bellkeeper_ruan'
        && !array_key_exists('uid', $fields)
      ), $account)
      ->willReturn(['actor_row_id' => 123]);

    $faction_generation = $this->createMock(FactionGenerationService::class);
    $faction_generation->expects($this->once())
      ->method('createOrReuseFactionForNeed')
      ->willReturnCallback(static function (int $campaign_id, array $request) use (&$order): array {
        $order[] = 'generation';
        return ['campaignSubjectId' => 'institution_allegiance_keepers-of-the-third-bell'];
      });

    $membership = $this->createMock(InstitutionMembershipService::class);
    $membership->expects($this->once())
      ->method('syncCampaignNpcMemberships');

    $sheet_generation = $this->createMock(NpcSheetGenerationService::class);
    $sheet_generation->expects($this->once())
      ->method('enqueueNpcSheetGeneration');
    $campaign_membership = $this->createMock(CampaignMembershipService::class);
    $campaign_membership->method('isMember')->willReturn(TRUE);

    $service = new NpcService(
      $database,
      $account,
      $sheet_generation,
      $membership,
      $faction_generation,
      $this->createMock(NameGeneratorService::class),
      $campaign_membership,
      $actor_commands,
    );

    $service->createNpc(88, [
      'name' => 'Bellkeeper Ruan',
      'role' => 'neutral',
      'attitude' => 'indifferent',
      'faction_create_requests' => [[
        'label' => 'Keepers of the Third Bell',
        'whyExistingFactionIsInsufficient' => 'Need a bell-watch mutual aid order for this district.',
        'publicFace' => 'Neighborhood watch',
      ]],
    ]);

    $this->assertSame(['transaction', 'generation'], array_slice($order, 0, 2));
  }

  public function testExplicitNpcIdentityCannotBeSilentlyDuplicated(): void {
    [$service, $db] = $this->npcMutationFixture();
    try {
      $service->createNpc(88, ['name' => 'Bell', 'entity_ref' => 'npc-bell']);
      $this->fail('An explicit instance identity must not be silently renamed.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('NPC instance already exists: npc-bell', $exception->getMessage());
      $this->assertSame(409, $exception->getCode());
    }
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 88)->countQuery()->execute()->fetchField());
  }

  public function testCanonicalNpcCannotBeCreatedThroughLegacyNpcWriter(): void {
    [$service, $db] = $this->npcMutationFixture();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 42, 'campaign_id' => 0, 'instance_id' => 'bell', 'name' => 'Bell',
      'type' => 'npc', 'status' => 1,
    ])->execute();
    try {
      $service->createNpc(88, ['name' => 'Bell', 'entity_ref' => 'bell']);
      $this->fail('Canonical actors must use canonical actor materialization.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('Canonical NPCs must be instantiated through the actor authority: bell', $exception->getMessage());
      $this->assertSame(409, $exception->getCode());
    }
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 88)->countQuery()->execute()->fetchField());
  }

  public function testGeneratedNpcNamesAllocateDistinctInstanceIds(): void {
    [$service, $db] = $this->npcMutationFixture();
    $first = $service->createNpc(88, ['name' => 'New Bell']);
    $second = $service->createNpc(88, ['name' => 'New Bell']);
    $this->assertSame('campaign_88_npc_new_bell', $first['entity_ref']);
    $this->assertSame('campaign_88_npc_new_bell_2', $second['entity_ref']);
    $this->assertSame(3, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 88)->countQuery()->execute()->fetchField());
  }

  public function testNpcUpdateCannotChangeRuntimeIdentity(): void {
    [$service, $db] = $this->npcMutationFixture();
    try {
      $service->updateNpc(88, 123, ['entity_ref' => 'different']);
      $this->fail('A runtime actor identity must be immutable.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('NPC instance identity cannot be changed', $exception->getMessage());
      $this->assertSame(409, $exception->getCode());
    }
    $this->assertSame('npc-bell', $db->select('dc_campaign_characters', 'c')->fields('c', ['instance_id'])
      ->condition('id', 123)->execute()->fetchField());
  }

  public function testNpcUpdatePreservesCanonicalContentIdentity(): void {
    [$service, $db] = $this->npcMutationFixture();
    $db->update('dc_campaign_characters')->fields([
      'state_data' => '{"content_id":"bell","_spawn":{"room_id":"room"}}',
    ])->condition('id', 123)->execute();
    $service->updateNpc(88, 123, ['name' => 'Updated Bell']);
    $state = json_decode($db->select('dc_campaign_characters', 'c')->fields('c', ['state_data'])
      ->condition('id', 123)->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('bell', $state['content_id']);
    $this->assertSame(['room_id' => 'room'], $state['_spawn']);
  }

  /**
   * Legacy unbound social and template changes keep their existing behavior.
   */
  public function testUnboundNpcSocialAndTemplateChanges(): void {
    [$service, $db] = $this->npcMutationFixture();
    $result = $service->applySocialCheck(88, 123, 'diplomacy', 10, 15);
    $this->assertTrue($result['attitude_changed']);
    $this->assertSame('friendly', $result['new_attitude']);
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_history}')->fetchField());
    $service->setEliteWeakTemplate(88, 123, 'elite');
    $state = json_decode($db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 123')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('friendly', $state['npc_profile']['attitude']);
    $this->assertSame('elite', $state['npc_profile']['elite_weak_template']);
    $this->assertSame(1, (int) $db->query('SELECT version FROM {dc_campaign_characters} WHERE id = 123')->fetchField());
  }

  public function testNpcMutationUsesRealCampaignActorAuthority(): void {
    [, $db] = $this->npcMutationFixture();
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(7);
    $membership = $this->createMock(CampaignMembershipService::class);
    $membership->method('isMember')->willReturn(TRUE);
    $authorization = new \Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService($db, $membership);
    $time = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $uuid = $this->createMock(\Drupal\Component\Uuid\UuidInterface::class);
    $uuid->method('generate')->willReturn('command');
    $authority = new ActorCommandProcessor(
      $db,
      new \Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator(),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\ActorDocumentConverter::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\StateValidationService::class),
      $time, $uuid, $authorization,
    );
    $service = new NpcService(
      $db, $account, $this->createMock(NpcSheetGenerationService::class),
      $this->createMock(InstitutionMembershipService::class),
      $this->createMock(FactionGenerationService::class), NULL, $membership, $authority,
    );
    $service->updateNpc(88, 123, ['name' => 'Updated']);
    $service->applySocialCheck(88, 123, 'diplomacy', 10, 15);
    $service->setEliteWeakTemplate(88, 123, 'elite');
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 123)->execute()->fetchAssoc();
    $this->assertSame('Updated', $row['name']);
    $this->assertSame(1, (int) $row['version']);
    $state = json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('friendly', $state['npc_profile']['attitude']);
    $this->assertSame('elite', $state['npc_profile']['elite_weak_template']);
    $this->assertArrayNotHasKey('content_id', $state);
    $service->deleteNpc(88, 123);
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('id', 123)->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_history', 'h')
      ->condition('campaign_character_id', 123)->countQuery()->execute()->fetchField());
  }

  /**
   * NPC state changes roll back if their corresponding history write fails.
   */
  public function testSocialCheckRollsBackWhenHistoryWriteFails(): void {
    [$service, $db] = $this->npcMutationFixture();
    $before = $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 123')->fetchField();
    $db->getClientConnection()->exec("CREATE TRIGGER reject_npc_history BEFORE INSERT ON dc_actor_history BEGIN SELECT RAISE(ABORT, 'history rejected'); END");
    try {
      $service->applySocialCheck(88, 123, 'diplomacy', 10, 15);
      $this->fail('Failed history writes must not commit an NPC change.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('history rejected', $exception->getMessage());
    }
    $this->assertSame($before, $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 123')->fetchField());
  }

  /**
   * Locking binding reads require the caller's transaction.
   */
  public function testLockingActorBindingReadRequiresTransaction(): void {
    [, $db] = $this->npcMutationFixture();
    $bindings = new StorylineActorSourceBindingStorage($db);
    try {
      $bindings->isBoundOrMarked(123, '{}', TRUE);
      $this->fail('A locking read outside a transaction must fail.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_binding_transaction_required', $exception->getMessage());
    }
    $transaction = $db->startTransaction();
    $this->assertFalse($bindings->isBoundOrMarked(123, '{}', TRUE));
    $bindings->record(123, 88, 'npc-bell', 'bell', 42, str_repeat('a', 64));
    $this->assertTrue($bindings->isBoundOrMarked(123, '{}', TRUE));
    unset($transaction);
  }

  /**
   * Creates isolated actor and binding storage for mutation tests.
   */
  private function npcMutationFixture(): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $db->query('INSERT INTO {dc_campaigns} (id) VALUES (88)');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, uuid TEXT, campaign_id INTEGER, character_id INTEGER, source_character_id INTEGER, instance_id TEXT, type TEXT, name TEXT, role TEXT, level INTEGER, armor_class INTEGER, hp_current INTEGER, hp_max INTEGER, character_data TEXT, state_data TEXT, lifecycle_state TEXT, changed INTEGER, updated INTEGER, status INTEGER, version INTEGER, uid INTEGER, is_active INTEGER, joined INTEGER, created INTEGER, location_type TEXT, location_ref TEXT, ancestry TEXT, class TEXT, experience_points INTEGER, position_q INTEGER, position_r INTEGER, position_h3 TEXT, last_room_id TEXT)');
    $db->query('CREATE TABLE {dc_actor_history} (campaign_character_id INTEGER, campaign_id INTEGER, session_id INTEGER, actor_type TEXT, actor_instance_id TEXT, change_type TEXT, old_value TEXT, new_value TEXT, trigger TEXT, created INTEGER)');
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $db->schema()->createTable('dc_storyline_actor_source_bindings', dungeoncrawler_content_schema()['dc_storyline_actor_source_bindings']);
    $db->insert('dc_campaign_characters')->fields([
      'id' => 123,
      'uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
      'campaign_id' => 88,
      'source_character_id' => 42,
      'instance_id' => 'npc-bell',
      'type' => 'npc',
      'name' => 'Bell',
      'role' => 'neutral',
      'level' => 1,
      'armor_class' => 10,
      'hp_current' => 10,
      'hp_max' => 10,
      'character_data' => '{}',
      'state_data' => '{}',
      'status' => 1,
      'version' => 1,
    ])->execute();
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(7);
    $membership = $this->createMock(CampaignMembershipService::class);
    $membership->method('isMember')->willReturn(TRUE);
    $actor_commands = $this->createMock(ActorCommandProcessor::class);
    $actor_commands->method('createPrepared')->willReturnCallback(
      static function (string $command, array $fields) use ($db): array {
        if ($command !== 'actor.campaign.create') {
          throw new \LogicException('Unexpected actor command.');
        }
        return ['actor_row_id' => (int) $db->insert('dc_campaign_characters')->fields($fields)->execute()];
      }
    );
    $actor_commands->method('updateCampaignNpc')->willReturnCallback(
      static function (int $campaign, string $uuid, array $fields) use ($db): array {
        if (isset($fields['version']) || isset($fields['instance_id']) || isset($fields['type'])) {
          throw new \LogicException('Campaign NPC identity and version are not mutable.');
        }
        $db->update('dc_campaign_characters')->fields($fields)
          ->condition('campaign_id', $campaign)->condition('uuid', $uuid)->execute();
        return ['committed' => TRUE];
      }
    );
    return [new NpcService(
      $db,
      $account,
      $this->createMock(NpcSheetGenerationService::class),
      $this->createMock(InstitutionMembershipService::class),
      $this->createMock(FactionGenerationService::class),
      NULL,
      $membership,
      $actor_commands,
    ), $db];
  }

}
