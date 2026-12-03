<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ActorNarrativeContextService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

class ActorNarrativeInformationTest extends UnitTestCase {

  public function testReportsAreActorPrivateDurableAndIdempotent(): void {
    [$service, $database] = $this->createService();
    $storyline = $this->storyline();

    $this->assertSame(2, $service->deliverStorylineInformation(4, $storyline, ['datetime' => '2050-02-01T10:00:00Z']));
    $this->assertSame(0, $service->deliverStorylineInformation(4, $storyline, ['datetime' => '2050-02-01T10:00:00Z']));
    $guide = $service->reports(4, 1);
    $scout = $service->reports(4, 2);
    $this->assertSame(['A bridge may be unsafe.'], array_column($guide, 'content'));
    $this->assertSame(['The key might be hidden.'], array_column($scout, 'content'));
    $this->assertSame([], $service->reports(5, 1));
    $this->assertSame('unattributed_report', $guide[0]['delivery_type']);
    $this->assertSame('template-1', $guide[0]['template_id']);
    $this->assertSame('1.2.0', $guide[0]['template_version']);
    $this->assertSame(['datetime' => '2050-02-01T10:00:00Z'], json_decode($guide[0]['world_time'], TRUE));
    $prompt = $service->prompt($guide);
    $this->assertStringContainsString('claims, not verified facts or personal memories', $prompt);
    $this->assertStringContainsString('A bridge may be unsafe.', $prompt);
    $this->assertStringNotContainsString('The key might be hidden.', $prompt);
    $this->assertSame(2, (int) $database->select('dc_actor_received_information', 'i')->countQuery()->execute()->fetchField());

    $storyline['storyline_data']['contacts'][0]['relationship_state']['authored_details']['knowledge'] = 'Contradictory replacement';
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('identity conflicts');
    $service->deliverStorylineInformation(4, $storyline, []);
  }

  private function createService(): array {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $database->schema()->createTable('dc_actor_received_information', _dungeoncrawler_content_actor_received_information_schema());
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, type TEXT)');
    $database->query("INSERT INTO {dc_campaign_characters} VALUES (1, 4, 'npc_guide', 'npc'), (2, 4, 'npc_scout', 'npc')");
    $service = new class($database) extends ActorNarrativeContextService {
      public function reports(int $campaign_id, int $actor_id): array {
        return $this->loadReceivedInformation($campaign_id, $actor_id);
      }
      public function prompt(array $reports): string {
        return $this->buildScopedPromptContext('Guide', [], [], [], [], $reports);
      }
    };
    return [$service, $database];
  }

  private function storyline(): array {
    $contact = static fn(string $id, string $report): array => [
      'contact_id' => $id,
      'entity_id' => $id,
      'runtime_entity_id' => 'npc_' . $id,
      'relationship_state' => ['authored_details' => ['knowledge' => $report]],
    ];
    return [
      'storyline_id' => 'story-1',
      'template_id' => 'template-1',
      'template_version' => '1.2.0',
      'storyline_data' => [
        'metadata' => ['campaign_attachment' => ['template_contract_hash' => str_repeat('a', 64)]],
        'contacts' => [
          $contact('guide', 'A bridge may be unsafe.'),
          $contact('scout', 'The key might be hidden.'),
        ],
      ],
    ];
  }

}
