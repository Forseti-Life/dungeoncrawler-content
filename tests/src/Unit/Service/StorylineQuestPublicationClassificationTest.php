<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Covers draft-owned quest publication classification and ownership checks.
 */
class StorylineQuestPublicationClassificationTest extends TestCase {

  public function testPendingPublicationClassifiesAuthoredQuest(): void {
    $payload = [
      'process_flow' => [
        'tasks' => [
          ['task_id' => 'find-rock', 'goal_text' => 'Find the collectible rock'],
        ],
      ],
    ];
    $stages = [
      'cross_references' => [
        'errors' => [
          "Linked quest 'find-rock' is missing from canonical quest templates.",
          "Linked quest 'external-quest' is missing from canonical quest templates.",
        ],
      ],
    ];
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'draftPendingPublication');
    $result = $method->invoke(NULL, $payload, $stages, 'story');
    $this->assertSame([[
      'entity_type' => 'quest',
      'entity_id' => StorylineQuestRecordBuilder::scopedQuestId('story', 'find-rock'),
      'message' => 'Find the collectible rock (quest) is authored and pending canonical publication.',
    ]], $result[0]);
    $this->assertArrayHasKey(
      "Linked quest 'find-rock' is missing from canonical quest templates.",
      $result[1],
    );
    $this->assertSame([
      "Linked quest 'find-rock' is missing from canonical quest templates." => 'cross_references',
    ], $result[2]);
    $this->assertArrayNotHasKey(
      "Linked quest 'external-quest' is missing from canonical quest templates.",
      $result[1],
    );
  }

  public function testOwnershipValidationAllowsDraftOwnedQuestWithoutCanonicalRow(): void {
    [$manager] = $this->managerWithQuestRows([]);
    $findings = [];
    $errors = $this->invokeOwnership($manager, 'story', ['find-rock' => ['quest_id' => 'find-rock']], '', $findings, ['find-rock']);
    $this->assertSame([], $errors);
    $this->assertSame([], $findings);
  }

  public function testOwnershipValidationStillRejectsMissingExternalQuest(): void {
    [$manager] = $this->managerWithQuestRows([]);
    $findings = [];
    $errors = $this->invokeOwnership($manager, 'story', ['external-quest' => ['quest_id' => 'external-quest']], '', $findings);
    $this->assertSame([
      "Linked quest 'external-quest' is missing from canonical quest templates.",
    ], $errors);
    $this->assertSame('linked_quest_template_missing', $findings[0]['code']);
  }

  public function testOwnershipValidationRejectsWrongOwnerEvenForDraftOwnedQuestId(): void {
    [$manager] = $this->managerWithQuestRows([
      ['template_id' => 'find-rock', 'storyline_template_id' => 'other-story', 'story_impact' => NULL],
    ]);
    $findings = [];
    $errors = $this->invokeOwnership($manager, 'story', ['find-rock' => ['quest_id' => 'find-rock']], '', $findings, ['find-rock']);
    $this->assertSame([
      "Linked quest 'find-rock' has canonical storyline_template_id 'other-story' but storyline template is 'story'.",
    ], $errors);
  }

  public function testOwnershipValidationAcceptsQuestOwnedByStoryline(): void {
    [$manager] = $this->managerWithQuestRows([
      ['template_id' => 'find-rock', 'storyline_template_id' => 'story', 'story_impact' => '{"storyline_id":"story"}'],
    ]);
    $findings = [];
    $errors = $this->invokeOwnership($manager, 'story', ['find-rock' => ['quest_id' => 'find-rock']], '', $findings, ['find-rock']);
    $this->assertSame([], $errors);
  }

  public function testOwnershipValidationRejectsExternalQuestWithoutPin(): void {
    [$manager] = $this->managerWithQuestRows([
      ['template_id' => 'external-quest', 'storyline_template_id' => 'story', 'story_impact' => NULL],
    ]);
    $findings = [];
    $errors = $this->invokeOwnership($manager, 'story', ['external-quest' => ['quest_id' => 'external-quest']], '', $findings);
    $this->assertSame([
      "Linked quest 'external-quest' is missing a pinned canonical quest version.",
    ], $errors);
    $this->assertSame('linked_quest_pin_unavailable', $findings[0]['code']);
  }

  public function testOwnershipValidationRejectsUnavailablePinnedVersion(): void {
    [$manager] = $this->managerWithQuestRows([
      ['template_id' => 'external-quest', 'storyline_template_id' => 'story', 'story_impact' => NULL],
    ]);
    $findings = [];
    $errors = $this->invokeOwnership(
      $manager,
      'story',
      ['external-quest' => ['quest_id' => 'external-quest']],
      '',
      $findings,
      [],
      ['external-quest' => '2.0.0'],
    );
    $this->assertSame([
      "Linked quest 'external-quest' pinned version '2.0.0' is unavailable in canonical quest publications.",
    ], $errors);
    $this->assertSame('linked_quest_pin_unavailable', $findings[0]['code']);
  }

  public function testOwnershipValidationAcceptsPinnedPublishedQuest(): void {
    [$manager, $database] = $this->managerWithQuestRows([
      ['template_id' => 'external-quest', 'storyline_template_id' => 'story', 'story_impact' => NULL],
    ]);
    $database->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY(template_id, version))');
    $database->insert('dc_canonical_quest_publications')->fields([
      'template_id' => 'external-quest', 'version' => '2.0.0', 'source_hash' => str_repeat('b', 64),
    ])->execute();
    $findings = [];
    $errors = $this->invokeOwnership(
      $manager,
      'story',
      ['external-quest' => ['quest_id' => 'external-quest']],
      '',
      $findings,
      [],
      ['external-quest' => '2.0.0'],
    );
    $this->assertSame([], $errors);
    $this->assertSame([], $findings);
  }

  public function testLinkedQuestSyncPreservesExternalLinks(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'synchronizeLinkedQuestsWithTasks');
    $service = (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
    $scoped_id = StorylineQuestRecordBuilder::scopedQuestId('story', 'find-rock');
    $result = $method->invoke($service, 'story', [
      'external-quest' => ['quest_id' => 'external-quest', 'chapter_id' => 'chapter-a', 'scene_id' => 'scene-a', 'status' => 'active'],
      'find-rock' => ['quest_id' => 'find-rock', 'chapter_id' => 'old-chapter', 'scene_id' => '', 'status' => 'available'],
    ], [
      ['task_id' => 'find-rock', 'chapter_id' => 'chapter-b', 'scene_id' => 'scene-b', 'status' => 'available'],
    ]);
    $this->assertEquals([
      'external-quest' => ['quest_id' => 'external-quest', 'chapter_id' => 'chapter-a', 'scene_id' => 'scene-a', 'status' => 'active'],
      $scoped_id => ['quest_id' => $scoped_id, 'chapter_id' => 'chapter-b', 'scene_id' => 'scene-b', 'status' => 'available'],
    ], $result);
  }

  public function testLinkedQuestSyncDropsPreviouslyOwnedLegacyLinks(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'synchronizeLinkedQuestsWithTasks');
    $service = (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
    $scoped_id = StorylineQuestRecordBuilder::scopedQuestId('story', 'find-rock');
    $result = $method->invoke($service, 'story', [
      'external-quest' => ['quest_id' => 'external-quest', 'chapter_id' => 'chapter-a', 'scene_id' => 'scene-a', 'status' => 'active'],
      'draft-old-task-find-the-rock' => ['quest_id' => 'draft-old-task-find-the-rock', 'chapter_id' => 'old-chapter', 'scene_id' => 'old-scene', 'status' => 'available'],
    ], [
      ['task_id' => 'find-rock', 'chapter_id' => 'chapter-b', 'scene_id' => 'scene-b', 'status' => 'available'],
    ], [
      'draft-old-task-find-the-rock' => TRUE,
    ]);
    $this->assertEquals([
      'external-quest' => ['quest_id' => 'external-quest', 'chapter_id' => 'chapter-a', 'scene_id' => 'scene-a', 'status' => 'active'],
      $scoped_id => ['quest_id' => $scoped_id, 'chapter_id' => 'chapter-b', 'scene_id' => 'scene-b', 'status' => 'available'],
    ], $result);
  }

  public function testDefinitionValidationExceptionCarriesLinkedQuestPinFindings(): void {
    $manager = (new \ReflectionClass(StorylineManagerService::class))->newInstanceWithoutConstructor();
    $validation = [
      'stages' => [
        'cross_references' => [
          'findings' => [[
            'severity' => 'error',
            'code' => 'linked_quest_pin_unavailable',
            'message' => "Linked quest 'external-quest' is missing a pinned canonical quest version.",
            'quest_id' => 'external-quest',
          ]],
        ],
      ],
    ];
    $method = new \ReflectionMethod(StorylineManagerService::class, 'definitionValidationFindings');
    $findings = $method->invoke($manager, $validation, [
      "Linked quest 'external-quest' is missing a pinned canonical quest version.",
      'Another uncovered validation problem.',
    ]);
    $this->assertCount(2, $findings);
    $this->assertSame('linked_quest_pin_unavailable', $findings[0]['code']);
    $this->assertSame('external-quest', $findings[0]['quest_id']);
    $this->assertSame('cross_references', $findings[0]['stage']);
    $this->assertSame('storyline_definition_validation', $findings[1]['code']);
    $this->assertSame('Another uncovered validation problem.', $findings[1]['message']);

    $exception = new \Drupal\dungeoncrawler_content\Exception\StorylineDefinitionValidationException(
      'Storyline definition failed validation.',
      $findings,
    );
    $this->assertInstanceOf(
      \Drupal\dungeoncrawler_content\Service\DungeonEditorFindingsInterface::class,
      $exception,
    );
    $this->assertSame($findings, $exception->getFindings());
  }

  public function testEditorGmControllerReturnsStructuredDefinitionValidationFindings(): void {
    $findings = [[
      'severity' => 'error',
      'code' => 'linked_quest_pin_unavailable',
      'quest_id' => 'task-captain-brief',
      'message' => "Linked quest 'task-captain-brief' is missing a pinned canonical quest version.",
    ]];
    $controller = new \Drupal\dungeoncrawler_content\Controller\EditorGmController(
      $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmHarnessService::class),
      $this->createMock(\Drupal\Core\Access\CsrfTokenGenerator::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\ChatSessionManager::class),
      $this->createMock(\Drupal\Core\Session\AccountProxyInterface::class),
    );
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(\Psr\Log\LoggerInterface::class));
    $controller->setLoggerFactory($logger_factory);
    $method = new \ReflectionMethod($controller, 'errorResponse');
    $exception = new \Drupal\dungeoncrawler_content\Exception\StorylineDefinitionValidationException(
      "Storyline definition failed validation: Linked quest 'task-captain-brief' is missing a pinned canonical quest version.",
      $findings,
    );
    $response = $method->invoke($controller, $exception);
    $this->assertSame(422, $response->getStatusCode());
    $payload = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('storyline_definition_validation_failed', $payload['error']['code']);
    $this->assertStringContainsString('missing a pinned canonical quest version', $payload['error']['message']);
    $this->assertSame($findings, $payload['error']['findings']);
  }

  public function testEditingProfilePromotesLinkedQuestPinFindingsAndNormalizesSeverity(): void {
    $pin_message = "Linked quest 'external-quest' is missing a pinned canonical quest version.";
    $other_message = "Linked quest 'external-quest' has canonical storyline_template_id 'other-story' but storyline template is 'story'.";
    $stages = [
      'cross_references' => [
        'valid' => FALSE,
        'errors' => [$pin_message, $other_message],
        'warnings' => [],
        'findings' => [
          [
            'severity' => 'error',
            'code' => 'linked_quest_pin_unavailable',
            'message' => $pin_message,
          ],
          [
            'severity' => 'error',
            'code' => 'linked_quest_ownership_mismatch',
            'message' => $other_message,
          ],
        ],
      ],
    ];
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'normalizeStageSummaries');
    [$summaries, $blocking_errors, $warnings] = $method->invoke(
      NULL,
      $stages,
      'editing',
      [],
      [],
      [],
      [],
      [],
    );
    $this->assertSame([$pin_message], $blocking_errors);
    $this->assertSame([$other_message], $warnings);
    $summary = $summaries[0];
    $this->assertFalse($summary['valid']);
    $this->assertSame(1, $summary['error_count']);
    $this->assertSame(1, $summary['warning_count']);
    $this->assertSame([$pin_message], $summary['errors']);
    $this->assertSame([$other_message], $summary['warnings']);
    $this->assertSame('error', $summary['findings'][0]['severity']);
    $this->assertSame('warning', $summary['findings'][1]['severity']);

    $legacy_method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'legacyScopedFindings');
    $legacy = $legacy_method->invoke(NULL, $summaries);
    $severity_by_message = array_column($legacy, 'severity', 'message');
    $this->assertSame('error', $severity_by_message[$pin_message] ?? NULL);
    $this->assertSame('warning', $severity_by_message[$other_message] ?? NULL);

    [$publication_summaries, $publication_errors, $publication_warnings] = $method->invoke(
      NULL,
      $stages,
      'publication',
      ['cross_references' => TRUE],
      [],
      [],
      [],
      [],
    );
    $this->assertSame([$pin_message, $other_message], $publication_errors);
    $this->assertSame([], $publication_warnings);
    $this->assertFalse($publication_summaries[0]['valid']);
    $this->assertSame(2, $publication_summaries[0]['error_count']);
    $this->assertSame(0, $publication_summaries[0]['warning_count']);
    $this->assertSame('error', $publication_summaries[0]['findings'][1]['severity']);
  }

  private function invokeOwnership(
    StorylineManagerService $manager,
    string $storyline_id,
    array $linked_quests,
    string $source_storyline_id,
    array &$findings,
    array $draft_owned_quest_ids = [],
    array $quest_version_pins = [],
  ): array {
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateCanonicalLinkedQuestStorylineOwnership');
    return $method->invokeArgs($manager, [
      $storyline_id,
      $linked_quests,
      $source_storyline_id,
      &$findings,
      $draft_owned_quest_ids,
      $quest_version_pins,
    ]);
  }

  private function managerWithQuestRows(array $rows): array {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_canonical_quests} (template_id TEXT PRIMARY KEY, storyline_template_id TEXT, story_impact TEXT, gm_notes TEXT)');
    foreach ($rows as $row) {
      $database->insert('dc_canonical_quests')->fields($row)->execute();
    }
    $reflection = new \ReflectionClass(StorylineManagerService::class);
    $manager = $reflection->newInstanceWithoutConstructor();
    $property = $reflection->getProperty('database');
    $property->setValue($manager, $database);
    return [$manager, $database];
  }

}
