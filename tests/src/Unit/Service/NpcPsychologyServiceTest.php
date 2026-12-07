<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\NpcPsychologyService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests role-pool normalization behavior in NpcPsychologyService.
 *
 * @group dungeoncrawler_content
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\NpcPsychologyService
 */
class NpcPsychologyServiceTest extends UnitTestCase {

  public function testPsychologyUsesExactCampaignActorRatherThanNameOrPrefix(): void {
    [$service, $db] = $this->actorFixture();
    $first = $service->getOrCreateProfile(4, 'npc_guide', ['display_name' => 'Guide']);
    $second = $service->getOrCreateProfile(4, 'guide', ['display_name' => 'Guide']);
    $this->assertSame(40, (int) $first['campaign_character_id']);
    $this->assertSame(41, (int) $second['campaign_character_id']);
    $this->assertTrue($service->updateProfile(4, 'npc_guide', ['motivations' => 'First actor only']));
    $this->assertNotSame('First actor only', $service->loadProfile(4, 'guide')['motivations']);
    $this->assertSame(2, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
  }

  public function testPsychologyDoesNotCreateAnActorByName(): void {
    [$service, $db] = $this->actorFixture();
    try {
      $service->getOrCreateProfile(4, 'missing-actor', ['display_name' => 'Guide']);
      $this->fail('Psychology must not create or infer an actor.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('requires an existing campaign actor', $exception->getMessage());
    }
    $this->assertSame(2, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
  }

  private function actorFixture(): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $db->schema()->createTable('dc_campaign_characters', dungeoncrawler_content_schema()['dc_campaign_characters']);
    $db->query('CREATE TABLE {dc_psychology} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, campaign_character_id INTEGER, actor_instance_id TEXT, actor_type TEXT, entity_ref TEXT, display_name TEXT, character_sheet TEXT, attitude TEXT, personality_axes TEXT, personality_traits TEXT, motivations TEXT, fears TEXT, bonds TEXT, inner_monologue TEXT, attitude_history TEXT, created INTEGER, updated INTEGER)');
    foreach ([40 => 'npc_guide', 41 => 'guide'] as $id => $instance) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'uuid' => 'actor-' . $id, 'campaign_id' => 4,
        'instance_id' => $instance, 'name' => 'Guide', 'type' => 'npc',
        'character_data' => '{"name":"Guide"}', 'state_data' => '{}',
      ])->execute();
    }
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerInterface::class));
    return [new NpcPsychologyService($db, $logger), $db];
  }

  /**
   * @covers ::resolveRolePsychologyPool
   */
  public function testResolveRolePsychologyPoolNormalizesRoleAndFallsBackToNeutral(): void {
    $service = $this->buildService();

    $pools = [
      'merchant' => ['Turn a profit', 'Acquire rare goods'],
      'neutral' => ['Mind own business', 'Avoid conflict'],
    ];

    $this->assertSame(
      ['Turn a profit', 'Acquire rare goods'],
      $service->exposeResolveRolePsychologyPool($pools, '  MERCHANT ')
    );
    $this->assertSame(
      ['Mind own business', 'Avoid conflict'],
      $service->exposeResolveRolePsychologyPool($pools, 'unknown_role')
    );
  }

  /**
   * @covers ::generateMotivations
   */
  public function testGenerateMotivationsUsesNeutralFallbackPoolForUnknownRole(): void {
    $service = $this->buildService();

    $result = $service->exposeGenerateMotivations('humanoid', 'unknown_role');
    $parts = array_values(array_filter(array_map('trim', explode(';', $result))));

    $this->assertCount(2, $parts);
    foreach ($parts as $part) {
      $this->assertContains($part, [
        'Mind own business',
        'Survive and prosper',
        'Gather information',
        'Avoid conflict',
      ]);
    }
  }

  /**
   * @covers ::generateFears
   */
  public function testGenerateFearsUsesNeutralFallbackPoolForUnknownRole(): void {
    $service = $this->buildService();

    $fear = $service->exposeGenerateFears('humanoid', 'unknown_role');

    $this->assertContains($fear, [
      'Getting caught in conflict',
      'Starvation',
      'The unknown',
    ]);
  }

  /**
   * Build a testable NpcPsychologyService instance.
   */
  private function buildService(): NpcPsychologyServiceTestDouble {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')
      ->with('dungeoncrawler_npc_psychology')
      ->willReturn($this->createMock(LoggerInterface::class));

    return new NpcPsychologyServiceTestDouble(
      $this->createMock(Connection::class),
      $logger_factory
    );
  }

}

/**
 * Test double exposing protected psychology helpers.
 */
class NpcPsychologyServiceTestDouble extends NpcPsychologyService {

  /**
   * Exposes resolveRolePsychologyPool for unit coverage.
   *
   * @param array<string, array<int, string>> $role_pools
   *
   * @return array<int, string>
   */
  public function exposeResolveRolePsychologyPool(array $role_pools, string $role): array {
    return $this->resolveRolePsychologyPool($role_pools, $role);
  }

  /**
   * Exposes generateMotivations for unit coverage.
   */
  public function exposeGenerateMotivations(string $creature_type, string $role): string {
    return $this->generateMotivations($creature_type, $role);
  }

  /**
   * Exposes generateFears for unit coverage.
   */
  public function exposeGenerateFears(string $creature_type, string $role): string {
    return $this->generateFears($creature_type, $role);
  }

}
