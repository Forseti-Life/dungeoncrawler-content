<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\dungeoncrawler_content\Service\Generation\ReadinessMetricsService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

final class ReadinessMetricsServiceTest extends UnitTestCase {

  public function testSummaryAggregatesExistingAuthoritativeStores(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT, h3_r10 TEXT, level_id INTEGER, status TEXT, created INTEGER, started_at INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dc_forest_cave_population} (population_payload TEXT, created INTEGER)');
    $database->query('CREATE TABLE {dc_generated_images} (status TEXT, created INTEGER)');
    $database->query('CREATE TABLE {ai_conversation_api_usage} (module TEXT, operation TEXT, timestamp INTEGER, context_data TEXT, input_tokens INTEGER, output_tokens INTEGER, duration_ms INTEGER, estimated_cost INTEGER)');

    $database->insert('dungeoncrawler_content_district_jobs')->fields([
      'job_key' => 'ready',
      'h3_r10' => '8a2a1072b59ffff',
      'level_id' => 0,
      'status' => 'ready',
      'created' => 9000,
      'started_at' => 9005,
      'updated' => 9015,
    ])->execute();
    $database->insert('dungeoncrawler_content_district_jobs')->fields([
      'job_key' => 'failed',
      'h3_r10' => '8a2a1072b59bfff',
      'level_id' => 0,
      'status' => 'failed',
      'created' => 9100,
      'started_at' => 9110,
      'updated' => 9140,
    ])->execute();
    $database->insert('dc_forest_cave_population')->fields([
      'population_payload' => json_encode([
        'metrics' => [
          'canonical_reused_count' => 9,
          'canonical_generated_count' => 1,
          'runtime_only_count' => 0,
          'model_calls' => 0,
          'image_calls' => 0,
        ],
      ], JSON_THROW_ON_ERROR),
      'created' => 9200,
    ])->execute();
    $database->insert('dc_generated_images')->fields([
      'status' => 'ready',
      'created' => 9300,
    ])->execute();
    $database->insert('ai_conversation_api_usage')->fields([
      'module' => 'dungeoncrawler_content',
      'operation' => 'encounter_npc_recommendation',
      'timestamp' => 9400,
      'context_data' => json_encode([
        'request_id' => 'request-1',
        'campaign_id' => 1,
        'encounter_id' => 2,
        'current_round' => 1,
        'current_actor_entity_ref' => 'npc-1',
      ], JSON_THROW_ON_ERROR),
      'input_tokens' => 1000,
      'output_tokens' => 200,
      'duration_ms' => 900,
      'estimated_cost' => 0,
    ])->execute();
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(10000);

    $result = (new ReadinessMetricsService($database, $time))->summary(8000, 3600);

    $this->assertSame(2, $result['districts']['jobs']);
    $this->assertSame(['failed' => 1, 'ready' => 1], $result['districts']['statuses']);
    $this->assertSame(2, $result['districts']['queue_wait_ms']['count']);
    $this->assertSame(5000, $result['districts']['queue_wait_ms']['p50']);
    $this->assertSame(0.9, $result['canonical']['reuse_rate']);
    $this->assertSame(0, $result['canonical']['model_calls']);
    $this->assertSame(1, $result['images']['completed_images']);
    $this->assertFalse($result['images']['jobs_available']);
    $this->assertSame(1.0, $result['encounters']['calls_per_turn']);
    $this->assertSame(1200, $result['encounters']['tokens']['input'] + $result['encounters']['tokens']['output']);
    $this->assertNull($result['encounters']['estimated_cost']);
  }

}
