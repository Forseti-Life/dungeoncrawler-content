<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\Tests\UnitTestCase;

class RelationshipManagerServiceTest extends UnitTestCase {

  public function testSeedPreservesEquivalentEdgeWithDifferentRelationshipId(): void {
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn(new class {
      public function fields(string $alias, array $fields = []): static { return $this; }
      public function condition(string $field, mixed $value, ?string $operator = NULL): static { return $this; }
      public function range(int $start, int $length): static { return $this; }
      public function execute(): static { return $this; }
      public function fetchField(): int { return 7; }
    });
    $database->expects($this->never())->method('insert');
    $database->expects($this->never())->method('update');
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $service = new class($database, $logger, $this->createMock(CampaignStateService::class)) extends RelationshipManagerService {
      public function seedEdge(array $edge): int {
        return $this->upsertCampaignRelationship(1, $edge, TRUE);
      }
    };

    $this->assertSame(0, $service->seedEdge([
      'relationship_id' => 'incoming-id',
      'source_type' => 'campaign_npc',
      'source_id' => 'npc_guide',
      'target_type' => 'campaign_npc',
      'target_id' => 'npc_scout',
      'relationship_type' => 'knows',
      'attitude' => 'hostile',
    ]));
  }

}
