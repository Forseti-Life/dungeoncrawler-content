<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\KeyValueStore\KeyValueMemoryFactory;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorWarningReview;
use Drupal\dungeoncrawler_content\Service\QuestStructureValidatorService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\dungeoncrawler_content\Support\MultiSetCanonicalCatalog;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\Tests\UnitTestCase;

/**
 * Tests validation scope refresh, failure surfacing, and playable completeness.
 *
 * @group dungeoncrawler_content
 */
final class StorylineValidationScopeRefreshTest extends UnitTestCase {

  public function testUnchangedScopeUsesStoredStatusWithoutRefresh(): void {
    [$database, $catalog, $versions] = $this->fixture();
    $this->seedDraft($database, $this->rocksPayload());
    $service = $this->service($database, $catalog, $versions);
    $validation = $this->storeValidation($service);

    $this->assertTrue($validation['task_playability']['task-available']['playable']);
    $status = $service->persistedDraftStatus('draft-1');
    $this->assertSame(0, $service->validations);
    $this->assertSame(4, $status['revision']);
    $this->assertTrue($status['canonical_valid']);
    $this->assertSame(0, $status['error_count']);

    $catalog->mutateSet(CanonicalCatalogService::SET_OBJECTIVE_TYPES, ['set_version' => '2.5.0']);
    $refreshed = $service->persistedDraftStatus('draft-1');
    $this->assertSame(1, $service->validations);
    $this->assertSame(4, $refreshed['revision']);
    $run = $this->storedRun($database);
    $this->assertSame(
      '2.5.0',
      $run['validation']['validation_bindings']['catalog'][CanonicalCatalogService::SET_OBJECTIVE_TYPES]['set_version'],
    );

    $service->persistedDraftStatus('draft-1');
    $this->assertSame(1, $service->validations);
  }

  public function testLegacyBindingsRefreshAtUnchangedRevision(): void {
    [$database, $catalog, $versions] = $this->fixture();
    $this->seedDraft($database, $this->rocksPayload());
    $service = $this->service($database, $catalog, $versions);
    $this->storeValidation($service);

    $run = $this->storedRun($database);
    unset($run['validation']['validation_bindings']);
    $this->writeRun($database, $run);
    $service->validations = 0;

    $status = $service->persistedDraftStatus('draft-1');
    $this->assertSame(1, $service->validations);
    $this->assertTrue($status['canonical_valid']);
    $refreshed = $this->storedRun($database);
    $this->assertArrayHasKey('validation_bindings', $refreshed['validation']);
    $this->assertSame(
      '2.4.0',
      $refreshed['validation']['validation_bindings']['catalog'][CanonicalCatalogService::SET_OBJECTIVE_TYPES]['set_version'],
    );
  }

  public function testLinkedSourceVersionChangeRefreshesBinding(): void {
    [$database, $catalog, $versions] = $this->fixture();
    $item_id = 'draft-11111111-1111-4111-8111-111111111111-item-a-collectible-rock';
    $versions['item'][$item_id] = '1.0.0';
    $this->seedDraft($database, $this->rocksPayload());
    $service = $this->service($database, $catalog, $versions);
    $this->storeValidation($service);
    $this->assertSame(0, $service->validations);

    $versions['item'][$item_id] = '2.0.0';
    $service->validations = 0;
    $service->persistedDraftStatus('draft-1');
    $this->assertSame(1, $service->validations);
    $run = $this->storedRun($database);
    $this->assertSame(
      '2.0.0',
      $run['validation']['validation_bindings']['linked_sources']['items'][$item_id]['current_version'],
    );
  }

  public function testRefreshFailureSurfacesVisibleErrorWithoutStaleFindings(): void {
    [$database, $catalog, $versions] = $this->fixture();
    $this->seedDraft($database, $this->rocksPayload());
    $service = $this->service($database, $catalog, $versions);
    $this->storeValidation($service);

    $catalog->mutateSet(CanonicalCatalogService::SET_RESERVED_IDS, ['set_version' => '3.2.0']);
    $service->validations = 0;
    $service->fail_refresh = TRUE;
    $status = $service->persistedDraftStatus('draft-1');

    $this->assertSame(1, $service->validations);
    $this->assertFalse($status['canonical_valid']);
    $this->assertSame(1, $status['error_count']);
    $this->assertCount(1, $status['findings']);
    $this->assertSame('validation_refresh_failed', $status['findings'][0]['code']);
    $this->assertSame('error', $status['findings'][0]['severity']);
    $this->assertStringContainsString('scope refresh probe failed', $status['findings'][0]['message']);
    $stages = array_column($status['validation_stages'], 'stage');
    $this->assertContains('status_refresh', $stages);
    $this->assertNotContains('questline_progression', $stages);
  }

  public function testAcceptedWarningsStayVisibleAndAffectFlowCheck(): void {
    [$database, $catalog, $versions] = $this->fixture();
    $review = new EditorWarningReview(new KeyValueMemoryFactory());
    $this->seedDraft($database, $this->rocksPayload(), 'draft-1', 'published');
    $service = $this->service($database, $catalog, $versions, $review);
    $this->storeValidation($service);
    $this->assertSame(0, $service->validations);

    $status = $service->persistedDraftStatus('draft-1');
    $this->assertSame(0, $service->validations);
    $this->assertSame(2, $status['open_warning_count']);
    $this->assertSame(0, $status['accepted_warning_count']);
    $this->assertNull($status['warning_review_url']);
    $this->assertCount(2, $status['reviewable_warnings']);
    $flow = $this->checklistCheck($status, 'flow_validation');
    $this->assertFalse($flow['complete']);
    $this->assertStringContainsString('0 error(s), 2 open warning(s), 0 accepted', $flow['detail']);

    $ids = array_keys($status['reviewable_warnings']);
    $review->save('storyline', 'draft-1', [$ids[0] => TRUE, $ids[1] => TRUE], 7);
    $accepted = $service->persistedDraftStatus('draft-1');
    $this->assertSame(0, $service->validations);
    $this->assertSame(0, $accepted['open_warning_count']);
    $this->assertSame(2, $accepted['accepted_warning_count']);
    $this->assertSame([TRUE, TRUE], array_column($accepted['reviewable_warnings'], 'accepted'));
    $flow = $this->checklistCheck($accepted, 'flow_validation');
    $this->assertTrue($flow['complete']);
    $this->assertStringContainsString('0 error(s), 0 open warning(s), 2 accepted', $flow['detail']);

    $review->save('storyline', 'draft-1', [$ids[0] => FALSE], 7);
    $reopened = $service->persistedDraftStatus('draft-1');
    $this->assertSame(1, $reopened['open_warning_count']);
    $this->assertSame(1, $reopened['accepted_warning_count']);
    $this->assertFalse($reopened['reviewable_warnings'][$ids[0]]['accepted']);
    $this->assertTrue($reopened['reviewable_warnings'][$ids[1]]['accepted']);
    $flow = $this->checklistCheck($reopened, 'flow_validation');
    $this->assertFalse($flow['complete']);
    $this->assertStringContainsString('0 error(s), 1 open warning(s), 1 accepted', $flow['detail']);
  }

  public function testRocksShapedPlayableTaskCompleteness(): void {
    [$database, $catalog, $versions] = $this->fixture();
    $this->seedDraft($database, $this->rocksPayload());
    $service = $this->service($database, $catalog, $versions);
    $validation = $this->storeValidation($service);

    $this->assertTrue($validation['task_playability']['task-available']['playable']);
    $this->assertSame(['task-available'], $validation['playable_tasks']);
    $this->assertSame(100, $validation['completeness_percent']);
    $status = $service->persistedDraftStatus('draft-1');
    $this->assertSame(0, $service->validations);
    $task = $status['hierarchy']['tasks'][0];
    $this->assertSame('task-available', $task['task_id']);
    $this->assertSame(100, $task['completion_percent']);
    $this->assertTrue($task['valid']);
  }

  public function testIncompleteTaskDropsPlayableCompleteness(): void {
    [$database, $catalog, $versions] = $this->fixture();
    $payload = $this->rocksPayload();
    $payload['process_flow']['tasks'][0]['goal_text'] = '';
    $this->seedDraft($database, $payload);
    $service = $this->service($database, $catalog, $versions);
    $validation = $this->storeValidation($service);

    $this->assertFalse($validation['task_playability']['task-available']['playable']);
    $this->assertSame([], $validation['playable_tasks']);
    $this->assertLessThan(100, $validation['completeness_percent']);
    $status = $service->persistedDraftStatus('draft-1');
    $this->assertSame(0, $service->validations);
    $task = $status['hierarchy']['tasks'][0];
    $this->assertSame('task-available', $task['task_id']);
    $this->assertLessThan(100, $task['completion_percent']);
    $this->assertFalse($task['valid']);
  }

  private function fixture(): array {
    $catalog = new MultiSetCanonicalCatalog([
      CanonicalCatalogService::SET_OBJECTIVE_TYPES => [
        'set_version' => '2.4.0',
        'source_hash' => str_repeat('a', 64),
        'entries' => [],
      ],
      CanonicalCatalogService::SET_RESERVED_IDS => [
        'set_version' => '3.1.0',
        'source_hash' => str_repeat('b', 64),
        'entries' => [],
      ],
    ]);
    $versions = new \ArrayObject(['actor' => [], 'item' => []]);
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_authoring_drafts} (draft_id TEXT, owner_uid INTEGER, source_draft_id TEXT, source_revision INTEGER, source_template_id TEXT, revision INTEGER, status TEXT, active_storyline_key TEXT, draft_payload TEXT, payload_hash TEXT, last_validation_run TEXT, created_at INTEGER, updated_at INTEGER, published_template_id TEXT, published_at INTEGER, publication_receipt TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_draft_revisions} (draft_id TEXT, revision INTEGER, owner_uid INTEGER)');
    $database->query('CREATE TABLE {users_field_data} (uid INTEGER, default_langcode INTEGER, name TEXT)');
    return [$database, $catalog, $versions];
  }

  private function service(
    SqliteConnection $database,
    MultiSetCanonicalCatalog $catalog,
    \ArrayObject $versions,
    ?EditorWarningReview $review = NULL,
  ): StorylineAuthoringDraftService {
    $definitions = $this->getMockBuilder(CanonicalDefinitionService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['currentVersion'])
      ->getMock();
    $definitions->method('currentVersion')->willReturnCallback(
      static fn(string $family, string $definition_id): ?string => $versions[$family][$definition_id] ?? NULL,
    );
    $validator = new QuestStructureValidatorService(
      $catalog,
      ObjectiveTypeTestFactory::service(),
      $definitions,
      NULL,
      NULL,
    );
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    return new class($database, $this->createMock(StorylineManagerService::class), $account, $this->createMock(UuidInterface::class), $this->createMock(TimeInterface::class), NULL, NULL, ObjectiveTypeTestFactory::service(), $definitions, NULL, NULL, $review, NULL, NULL, NULL, NULL, NULL, $validator) extends StorylineAuthoringDraftService {

      public int $validations = 0;

      public bool $fail_refresh = FALSE;

      public function getDraft(string $draft_id): array {
        return $this->loadDraftForTest($draft_id);
      }

      public function loadDraftForTest(string $draft_id): array {
        $row = (new \ReflectionMethod(parent::class, 'loadDraftRow'))->invoke($this, $draft_id);
        if (!is_array($row)) {
          throw new \OutOfBoundsException('storyline_draft_not_found');
        }
        return $row;
      }

      public function validateDraft(string $draft_id, string $profile = 'publication'): array {
        $this->validations++;
        if ($this->fail_refresh) {
          throw new \RuntimeException('scope refresh probe failed');
        }
        $draft = $this->loadDraftForTest($draft_id);
        $validator = $this->structureValidator;
        if ($validator === NULL) {
          throw new \LogicException('structure_validator_missing');
        }
        $validatorDraft = (new \ReflectionMethod(StorylineAuthoringDraftService::class, 'draftForStructureValidator'))
          ->invoke($this, $draft);
        $structure = $validator->validateDraft($validatorDraft, $profile);
        $hierarchy = (new \ReflectionMethod(StorylineAuthoringDraftService::class, 'draftHierarchyStatus'))
          ->invoke($this, $draft);
        return [
          'valid' => $structure['valid'],
          'profile' => $profile,
          'errors' => $structure['errors'],
          'warnings' => $structure['warnings'],
          'findings' => $structure['findings'],
          'error_count' => $structure['error_count'],
          'warning_count' => $structure['warning_count'],
          'pending_publication' => [],
          'stages' => [],
          'analysis' => [],
          'hierarchy' => $hierarchy,
          'world' => [],
          'definition' => [],
          'validation_bindings' => $structure['bindings'],
          'playable_tasks' => $structure['playable_tasks'],
          'task_playability' => $structure['task_playability'],
          'completeness_percent' => $structure['completeness_percent'],
        ];
      }

    };
  }

  private function seedDraft(
    SqliteConnection $database,
    array $payload,
    string $draft_id = 'draft-1',
    string $status = 'editing',
  ): void {
    $database->insert('dungeoncrawler_content_storyline_authoring_drafts')->fields([
      'draft_id' => $draft_id,
      'owner_uid' => 1,
      'revision' => 4,
      'status' => $status,
      'draft_payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
      'payload_hash' => 'hash-4',
      'last_validation_run' => '',
      'created_at' => 1,
      'updated_at' => 1,
    ])->execute();
  }

  private function storeValidation(StorylineAuthoringDraftService $service, string $draft_id = 'draft-1'): array {
    $draft = $service->getDraft($draft_id);
    $validation = $service->validateDraft($draft_id, 'editing');
    $service->rememberDraftValidation($draft, $validation);
    $service->validations = 0;
    return $validation;
  }

  private function storedRun(SqliteConnection $database, string $draft_id = 'draft-1'): array {
    $raw = $database->select('dungeoncrawler_content_storyline_authoring_drafts', 'd')
      ->fields('d', ['last_validation_run'])
      ->condition('d.draft_id', $draft_id)
      ->execute()
      ->fetchField();
    return json_decode((string) $raw, TRUE, 512, JSON_THROW_ON_ERROR);
  }

  private function writeRun(SqliteConnection $database, array $run, string $draft_id = 'draft-1'): void {
    $database->update('dungeoncrawler_content_storyline_authoring_drafts')
      ->fields(['last_validation_run' => json_encode($run, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)])
      ->condition('draft_id', $draft_id)
      ->execute();
  }

  private function checklistCheck(array $status, string $id): array {
    foreach ($status['checklist'] as $row) {
      if (($row['id'] ?? '') === $id) {
        return $row;
      }
    }
    $this->fail('Missing checklist row: ' . $id);
  }

  private function rocksPayload(): array {
    $fixture = json_decode(
      (string) file_get_contents(dirname(__DIR__, 4) . '/tests/fixtures/quest_subsystem/rocks-shaped.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );
    return $fixture['payload'];
  }

}
