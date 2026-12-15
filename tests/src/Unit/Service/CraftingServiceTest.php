<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\dungeoncrawler_content\Service\CraftingService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Tests crafting currency mutations.
 *
 * @group dungeoncrawler_content
 */
class CraftingServiceTest extends UnitTestCase {

  public function testCraftingRulesAreOwnedByCraftingService(): void {
    $this->assertNotEmpty(CraftingService::FORMULA_PRICE_TABLE);
    $this->assertNotEmpty(CraftingService::CRAFTING_DAILY_INCOME_TABLE);
    $this->assertSame(1300, CraftingService::formulaPrice(5));
    $this->assertSame(20, CraftingService::craftingDC(3, 'uncommon'));
    $this->assertSame('master', CraftingService::craftingMinRank('rare'));
  }

  public function testCraftingCurrencyUsesCampaignActorForBoundAndMarkedRows(): void {
    foreach (['bound', 'marked'] as $kind) {
      [$service, $db] = $this->craftingFixture($kind);
      $this->assertTrue($service->beginCrafting('42', $this->item(), 1)['success']);
      $data = json_decode($db->query('SELECT character_data FROM {dc_campaign_characters} WHERE id = 42')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame(9, $data['currency']['gp']);
    }
  }

  /**
   * Unbound actors can pay crafting costs.
   */
  public function testCraftingCurrencyUpdatesUnboundActor(): void {
    [$service, $db] = $this->craftingFixture('unbound');
    $result = $service->beginCrafting('42', $this->item(), 1);
    $this->assertTrue($result['success']);
    $data = json_decode($db->query('SELECT character_data FROM {dc_campaign_characters} WHERE id = 42')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(9, $data['currency']['gp']);
  }

  /**
   * State write failures roll back the charge.
   */
  public function testCraftingCurrencyRollsBackWhenStateWriteFails(): void {
    [$service, $db] = $this->craftingFixture('unbound', TRUE);
    try {
      $service->beginCrafting('42', $this->item(), 1);
      $this->fail('State write failure must propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('state write failed', $exception->getMessage());
    }
    $this->assertSame('{"currency":{"gp":10}}', $db->query('SELECT character_data FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
  }

  /**
   * Returns a craftable item.
   */
  private function item(): array {
    return ['id' => 'project-item', 'name' => 'Project item', 'level' => 1, 'rarity' => 'common', 'price_gp' => 2];
  }

  /**
   * Builds isolated actor storage and crafting dependencies.
   */
  private function craftingFixture(string $kind, bool $fail_state_write = FALSE): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, uuid TEXT, campaign_id INTEGER, instance_id TEXT, source_character_id INTEGER, state_data TEXT, character_data TEXT)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY, actor_uuid TEXT, campaign_id INTEGER, instance_id TEXT, actor_id TEXT, source_character_id INTEGER, source_hash TEXT)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 42,
      'uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
      'campaign_id' => 1,
      'instance_id' => 'actor',
      'source_character_id' => 10,
      'state_data' => $kind === 'marked' ? '{"storyline_actor_source_hash":"unverified"}' : '{}',
      'character_data' => '{"currency":{"gp":10}}',
    ])->execute();
    if ($kind === 'bound') {
      $db->insert('dc_storyline_actor_source_bindings')->fields([
        'campaign_character_id' => 42,
        'actor_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        'campaign_id' => 1,
        'instance_id' => 'actor',
        'actor_id' => 'source-actor',
        'source_character_id' => 10,
        'source_hash' => str_repeat('a', 64),
      ])->execute();
    }
    $state = $this->createMock(CharacterStateService::class);
    $state->method('getState')->willReturn([
      'basicInfo' => ['level' => 1],
      'formula_book' => ['project-item'],
      'crafting' => ['has_tools' => TRUE],
      'skills' => ['crafting' => 'trained'],
    ]);
    $state->expects($this->once())
      ->method('setState')
      ->willReturnCallback(static function () use ($fail_state_write): array {
        if ($fail_state_write) {
          throw new \RuntimeException('state write failed');
        }
        return [];
      });
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    return [
      new CraftingService($db, $logger_factory, $state, $this->createMock(InventoryManagementService::class)),
      $db,
    ];
  }

}
