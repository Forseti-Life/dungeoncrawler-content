<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Update;
use Drupal\dungeoncrawler_content\Service\CampaignInstitutionBackfillService;
use Drupal\dungeoncrawler_content\Service\FactionGenerationService;
use Drupal\dungeoncrawler_content\Service\InstitutionReviewApplicationService;
use Drupal\dungeoncrawler_content\Service\InstitutionReviewDecisionService;
use Drupal\dungeoncrawler_content\Service\LibraryInstitutionBackfillService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Covers campaign subject cleanup paths in applyGeneratedFactionDecision.
 *
 * @group dungeoncrawler_content
 * @group social
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\InstitutionReviewApplicationService
 */
class InstitutionReviewApplicationServiceTest extends UnitTestCase {

  /**
   * Resolved reviews cannot rewrite marked actors or refresh memberships.
   */
  public function testCampaignReviewRejectsMarkedActorBeforeRefresh(): void {
    [$service, $db] = $this->campaignReviewFixture('{"storyline_actor_source_hash":"unverified"}', FALSE);
    try {
      $service->applyDecision('campaign', 1);
      $this->fail('A marked actor must not be rewritten.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_institution_review_unavailable:123', $exception->getMessage());
    }
    $this->assertSame('{"storyline_actor_source_hash":"unverified"}', $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 123')->fetchField());
  }

  /**
   * A durable binding also blocks rewrites when the state has no marker.
   */
  public function testCampaignReviewRejectsBoundActorBeforeRefresh(): void {
    [$service, $db] = $this->campaignReviewFixture('{}', FALSE);
    $db->insert('dc_storyline_actor_source_bindings')->fields([
      'campaign_character_id' => 123,
      'actor_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
      'campaign_id' => 88,
      'instance_id' => 'npc-bell',
      'actor_id' => 'bell',
      'source_character_id' => 42,
      'source_hash' => str_repeat('a', 64),
    ])->execute();
    try {
      $service->applyDecision('campaign', 1);
      $this->fail('A bound actor must not be rewritten.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_institution_review_unavailable:123', $exception->getMessage());
    }
    $this->assertSame('{}', $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 123')->fetchField());
  }

  /**
   * Unbound review state and its refresh succeed in one transaction.
   */
  public function testCampaignReviewUpdatesUnboundActor(): void {
    [$service, $db] = $this->campaignReviewFixture('{}', TRUE);
    $this->assertTrue($service->applyDecision('campaign', 1)['applied']);
    $state = json_decode($db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 123')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('institution_profession_guide', $state['institution_review_overrides']['ambiguous_profession_label']['subject_id']);
  }

  /**
   * An unsuccessful refresh cannot leave a partially applied actor override.
   */
  public function testCampaignReviewRollsBackWhenRefreshFails(): void {
    [$service, $db] = $this->campaignReviewFixture('{}', TRUE, TRUE);
    try {
      $service->applyDecision('campaign', 1);
      $this->fail('A refresh failure must propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('refresh failed', $exception->getMessage());
    }
    $this->assertSame('{}', $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 123')->fetchField());
  }

  /**
   * Creates isolated actor storage and review dependencies.
   */
  private function campaignReviewFixture(string $state, bool $refresh, bool $fail = FALSE): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, uuid TEXT, campaign_id INTEGER, source_character_id INTEGER, instance_id TEXT, state_data TEXT, updated INTEGER)');
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $db->schema()->createTable('dc_storyline_actor_source_bindings', dungeoncrawler_content_schema()['dc_storyline_actor_source_bindings']);
    $db->insert('dc_campaign_characters')->fields([
      'id' => 123,
      'uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
      'campaign_id' => 88,
      'source_character_id' => 42,
      'instance_id' => 'npc-bell',
      'state_data' => $state,
      'updated' => 1,
    ])->execute();
    $decisions = $this->createMock(InstitutionReviewDecisionService::class);
    $decisions->method('loadReviewRow')->willReturn([
      'status' => InstitutionReviewDecisionService::STATUS_RESOLVED,
      'actor_row_id' => 123,
      'review_reason' => 'ambiguous_profession_label',
      'resolution_action' => 'map_existing',
      'resolution_payload_json' => '{"target_identifier":"institution_profession_guide","canonical_label":"Guide"}',
    ]);
    $backfill = $this->createMock(CampaignInstitutionBackfillService::class);
    if ($refresh) {
      $expectation = $backfill->expects($this->once())->method('refreshRuntimeActor')->with(123);
      if ($fail) {
        $expectation->willThrowException(new \RuntimeException('refresh failed'));
      }
      else {
        $expectation->willReturn(['status' => 'refreshed']);
      }
    }
    else {
      $backfill->expects($this->never())->method('refreshRuntimeActor');
    }
    return [
      new InstitutionReviewApplicationService(
        $db,
        $decisions,
        $backfill,
        $this->createMock(LibraryInstitutionBackfillService::class),
        $this->createMock(TimeInterface::class),
      ),
      $db,
    ];
  }

  /**
   * Builds a partial test double for the application service.
   *
   * Overrides DB-touching helpers with in-memory captures; the real
   * applyGeneratedFactionDecision() logic runs unchanged.
   */
  protected function buildService(): InstitutionReviewApplicationService {
    $update = $this->createMock(Update::class);
    $update->method('fields')->willReturnSelf();
    $update->method('condition')->willReturnSelf();
    $update->method('execute')->willReturn(0);

    $db = $this->createMock(Connection::class);
    $db->method('update')->willReturn($update);

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(999999);

    $service = new class(
      $db,
      $this->createMock(InstitutionReviewDecisionService::class),
      $this->createMock(CampaignInstitutionBackfillService::class),
      $this->createMock(LibraryInstitutionBackfillService::class),
      $time,
    ) extends InstitutionReviewApplicationService {
      public array $orphanedSlugs = [];
      public array $reboundSlugs = [];
      public array $updatedManifestStatus = [];

      protected function orphanGeneratedFactionSubjects(string $canonical_slug, int $now): void {
        $this->orphanedSlugs[] = $canonical_slug;
      }

      protected function rebindGeneratedFactionSubjects(string $canonical_slug, string $target_slug, int $now): void {
        $this->reboundSlugs[] = ['from' => $canonical_slug, 'to' => $target_slug];
      }

      protected function applyGeneratedFactionDecision(array $review_row): array {
        // Run the real method but intercept the DB manifest update.
        return parent::applyGeneratedFactionDecision($review_row);
      }
    };

    return $service;
  }

  /**
   * @covers ::applyGeneratedFactionDecision
   */
  public function testRejectFactionOrphansActiveCampaignSubjects(): void {
    $service = $this->buildService();

    // Expose the protected method for direct unit testing.
    $method = new \ReflectionMethod($service, 'applyGeneratedFactionDecision');

    $result = $method->invoke($service, [
      'source_asset_id' => 'iron-circle',
      'manifest_id' => 0,
      'resolution_action' => 'reject_faction',
      'resolution_payload_json' => '{}',
      'source_table' => FactionGenerationService::MANIFEST_SOURCE_TABLE,
      'source_file' => FactionGenerationService::MANIFEST_SOURCE_FILE,
    ]);

    $this->assertSame('rejected', $result['manifest_status']);
    $this->assertContains('iron-circle', $service->orphanedSlugs);
    $this->assertSame([], $service->reboundSlugs);
  }

  /**
   * @covers ::applyGeneratedFactionDecision
   */
  public function testMergeWithExistingRebindsActiveCampaignSubjects(): void {
    $service = $this->buildService();

    $method = new \ReflectionMethod($service, 'applyGeneratedFactionDecision');

    $result = $method->invoke($service, [
      'source_asset_id' => 'iron-circle',
      'manifest_id' => 0,
      'resolution_action' => 'merge_with_existing',
      'resolution_payload_json' => json_encode([
        'target_identifier' => 'iron-brotherhood',
        'decision_summary' => 'Operator merged duplicate.',
      ]),
      'source_table' => FactionGenerationService::MANIFEST_SOURCE_TABLE,
      'source_file' => FactionGenerationService::MANIFEST_SOURCE_FILE,
    ]);

    $this->assertSame('merged', $result['manifest_status']);
    $this->assertSame([], $service->orphanedSlugs);
    $this->assertCount(1, $service->reboundSlugs);
    $this->assertSame('iron-circle', $service->reboundSlugs[0]['from']);
    $this->assertSame('iron-brotherhood', $service->reboundSlugs[0]['to']);
  }

  /**
   * @covers ::applyGeneratedFactionDecision
   */
  public function testApproveFactionDoesNotTouchCampaignSubjects(): void {
    $service = $this->buildService();

    $method = new \ReflectionMethod($service, 'applyGeneratedFactionDecision');

    $result = $method->invoke($service, [
      'source_asset_id' => 'iron-circle',
      'manifest_id' => 0,
      'resolution_action' => 'approve_faction',
      'resolution_payload_json' => '{}',
      'source_table' => FactionGenerationService::MANIFEST_SOURCE_TABLE,
      'source_file' => FactionGenerationService::MANIFEST_SOURCE_FILE,
    ]);

    $this->assertSame('normalized', $result['manifest_status']);
    $this->assertSame([], $service->orphanedSlugs);
    $this->assertSame([], $service->reboundSlugs);
  }

  /**
   * @covers ::applyGeneratedFactionDecision
   */
  public function testMergeWithExistingWithoutTargetIdentifierSkipsRebind(): void {
    $service = $this->buildService();

    $method = new \ReflectionMethod($service, 'applyGeneratedFactionDecision');

    $result = $method->invoke($service, [
      'source_asset_id' => 'iron-circle',
      'manifest_id' => 0,
      'resolution_action' => 'merge_with_existing',
      'resolution_payload_json' => '{}',
      'source_table' => FactionGenerationService::MANIFEST_SOURCE_TABLE,
      'source_file' => FactionGenerationService::MANIFEST_SOURCE_FILE,
    ]);

    $this->assertSame('merged', $result['manifest_status']);
    $this->assertSame([], $service->reboundSlugs);
  }

  /**
   * @covers ::applyGeneratedFactionDecision
   */
  public function testUnsupportedActionThrows(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod($service, 'applyGeneratedFactionDecision');

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Unsupported generated faction review action');

    $method->invoke($service, [
      'source_asset_id' => 'iron-circle',
      'manifest_id' => 0,
      'resolution_action' => 'invalid_action',
      'resolution_payload_json' => '{}',
      'source_table' => FactionGenerationService::MANIFEST_SOURCE_TABLE,
      'source_file' => FactionGenerationService::MANIFEST_SOURCE_FILE,
    ]);
  }

}
