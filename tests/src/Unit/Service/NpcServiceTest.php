<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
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
      public function execute() { return $this; }
      public function fetchField() { return 7; }
    };
    $actor_instance_result = new class {
      public function fields($table, $fields) { return $this; }
      public function condition($field, $value, $operator = NULL) { return $this; }
      public function range($start = 0, $length = NULL) { return $this; }
      public function execute() { return $this; }
      public function fetchField() { return FALSE; }
    };
    $insert_query = new class {
      public function fields(array $fields): self { return $this; }
      public function execute(): int { return 123; }
    };

    $database = $this->createMock(Connection::class);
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
    $database->method('insert')->with('dc_campaign_characters')->willReturn($insert_query);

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
  }

  /**
   * Both source bindings and orphan markers block destructive NPC rewrites.
   */
  public function testBoundOrMarkedNpcCannotBeRewritten(): void {
    foreach (['binding', 'marker'] as $kind) {
      [$service, $db] = $this->npcMutationFixture();
      if ($kind === 'binding') {
        $db->insert('dc_storyline_actor_source_bindings')->fields([
          'campaign_character_id' => 123,
          'actor_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
          'campaign_id' => 88,
          'instance_id' => 'npc-bell',
          'actor_id' => 'bell',
          'source_character_id' => 42,
          'source_hash' => str_repeat('a', 64),
        ])->execute();
      }
      else {
        $db->update('dc_campaign_characters')
          ->fields(['state_data' => '{"storyline_actor_source_hash":"unverified"}'])
          ->condition('id', 123)->execute();
      }
      $before = $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 123')->fetchField();
      foreach (['social', 'elite'] as $operation) {
        try {
          if ($operation === 'social') {
            $service->applySocialCheck(88, 123, 'diplomacy', 10, 15);
          }
          else {
            $service->setEliteWeakTemplate(88, 123, 'elite');
          }
          $this->fail('A bound or marked actor must not be rewritten.');
        }
        catch (\DomainException $exception) {
          $this->assertSame('storyline_actor_npc_replacement_forbidden:123', $exception->getMessage());
        }
        $this->assertSame($before, $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 123')->fetchField());
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_history}')->fetchField());
      }
      $this->assertFalse($service->applySocialCheck(88, 123, 'diplomacy', 10, 1)['attitude_changed']);
    }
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
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, uuid TEXT, campaign_id INTEGER, source_character_id INTEGER, instance_id TEXT, type TEXT, name TEXT, role TEXT, level INTEGER, armor_class INTEGER, hp_current INTEGER, hp_max INTEGER, character_data TEXT, state_data TEXT, lifecycle_state TEXT, changed INTEGER, updated INTEGER, status INTEGER, version INTEGER)');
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
    return [new NpcService(
      $db,
      $account,
      $this->createMock(NpcSheetGenerationService::class),
      $this->createMock(InstitutionMembershipService::class),
      $this->createMock(FactionGenerationService::class),
      NULL,
      $membership,
    ), $db];
  }

}
