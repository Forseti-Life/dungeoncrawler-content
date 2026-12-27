<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Controller\EditorGmController;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmHarnessService;
use Drupal\Tests\UnitTestCase;
use Psr\Log\NullLogger;

/**
 * @group dungeoncrawler_content
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmHarnessService
 */
class EditorGmHarnessServiceTest extends UnitTestCase {

  public function testEditorConversationRestoreDropsLargeExecutionSnapshots(): void {
    $controller = (new \ReflectionClass(EditorGmController::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(EditorGmController::class, 'compactEditorConversation');
    $compact = $method->invoke($controller, [[
      'id' => 1,
      'speaker' => 'Game Master Agent',
      'speaker_type' => 'gm',
      'message' => 'Saved.',
      'message_type' => 'dialogue',
      'created' => 1,
      'metadata' => [
        'editor_gm_role' => 'assistant',
        'editor_gm_response' => [
          'tool_calls' => [['tool' => 'apply_storyline_draft_operations']],
          'tool_result' => [
            'assistant_response' => 'Saved.',
            'next_steps' => ['Continue.'],
            'context_snapshot' => ['storyline' => str_repeat('x', 10000)],
            'validation' => ['findings' => str_repeat('y', 10000)],
          ],
        ],
      ],
    ]]);

    $this->assertSame('Saved.', $compact[0]['metadata']['editor_gm_response']['tool_result']['assistant_response']);
    $this->assertArrayNotHasKey('context_snapshot', $compact[0]['metadata']['editor_gm_response']['tool_result']);
    $this->assertArrayNotHasKey('validation', $compact[0]['metadata']['editor_gm_response']['tool_result']);
    $this->assertLessThan(2000, strlen(json_encode($compact, JSON_THROW_ON_ERROR)));
  }

  /**
   * @dataProvider roomRenameDraftProvider
   */
  public function testRoomRenameThroughHarnessCreatesDraftAndSaves(bool $published, bool $dry_run, bool $blocked): void {
    $room = ['room_id' => 'crypt-room', 'name' => 'Entrance', 'room_type' => 'chamber'];
    $draft = ['draft_id' => 'draft-crypt', 'revision' => 3, 'room' => $room];
    $editor = $this->createMock(\Drupal\dungeoncrawler_content\Service\RoomEditorService::class);
    $editor->expects($published && !$dry_run ? $this->once() : $this->never())
      ->method('createDraft')->with('crypt-room')->willReturn($draft);
    $editor->method('getDraft')->willReturnCallback(static function () use (&$draft): array {
      return $draft;
    });
    $editor->method('openRoom')->with('crypt-room')->willReturn([
      'room' => $room, 'read_only' => TRUE, 'validation' => ['valid' => TRUE],
    ]);
    $editor->method('validateDraft')->willReturn(['valid' => TRUE]);
    $editor->expects($dry_run ? $this->never() : $this->once())->method('simulateCommands')
      ->with('draft-crypt', [[
        'type' => 'set_room_metadata', 'payload' => ['changes' => ['name' => 'Absalom Crypt']],
      ]], 'editing')
      ->willReturn([
        'applies_cleanly' => !$blocked,
        'steps' => $blocked ? [['applies' => FALSE, 'error' => 'rename_rejected']] : [],
      ]);
    $editor->expects($this->never())->method('publish');
    $editor->expects(!$dry_run && !$blocked ? $this->once() : $this->never())->method('applyCommand')
      ->with('draft-crypt', $this->callback(static fn(array $command): bool =>
        $command['expected_revision'] === 3
        && $command['type'] === 'set_room_metadata'
        && $command['payload'] === ['changes' => ['name' => 'Absalom Crypt']]
      ))
      ->willReturnCallback(static function () use (&$draft): array {
        $draft['room']['name'] = 'Absalom Crypt';
        $draft['revision'] = 4;
        return ['draft' => $draft];
      });
    $definitions = $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class);
    $uuid = $this->createMock(\Drupal\Component\Uuid\UuidInterface::class);
    $uuid->method('generate')->willReturn('rename-command');
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\PlanRoomCommandsTool(),
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\ApplyRoomCommandsTool($uuid),
    ], [], NULL);
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturnCallback(static function ($context): array {
      return ['draft' => $context->draftId === NULL ? NULL : $context->draft(), 'room' => $context->room()];
    });
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('room_editor');
    $surface->method('label')->willReturn('Room Editor');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('supportedCommandTypes')->willReturn(['set_room_metadata']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturnCallback(
      static fn($id, $profile, $scope = []) =>
        new \Drupal\dungeoncrawler_content\Service\EditorGm\RoomEditorGmToolContext(
          $id, $profile, $editor, $definitions, $scope['room_id'] ?? NULL,
        ),
    );
    $parser = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser::class);
    $parser->method('parse')->willReturn([
      'type' => 'tool_call', 'tool_name' => 'plan_room_commands',
      'arguments' => ['goal' => 'set_metadata', 'parameters' => ['name' => 'Absalom Crypt']],
      'reasoning' => 'Rename the current room.',
    ]);
    $manager = $this->createMock(\Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService::class);
    $manager->method('synthesizeDeterministicMutationResponse')->willReturn([
      'answer' => 'Renamed the room.', 'next_steps' => [],
    ]);
    $harness = new EditorGmHarnessService([$surface], $parser, NULL, NULL, $manager);
    $draft_id = $published ? NULL : 'draft-crypt';
    $result = $harness->handle('room_editor', $draft_id, [
      'schema_version' => 'editor-gm-request-v1',
      'tool_context' => [
        'tool_id' => 'room_editor', 'draft_id' => $draft_id,
        'scope' => ['room_id' => 'crypt-room'],
      ],
      'intent' => ['type' => 'natural_language', 'utterance' => 'Rename this to "Absalom Crypt"'],
      'options' => ['dry_run' => $dry_run],
    ]);
    if ($dry_run) {
      $this->assertSame('Entrance', $draft['room']['name']);
      $this->assertCount(1, $result['command_plan']);
      return;
    }
    if ($blocked) {
      $this->assertSame('Entrance', $draft['room']['name']);
      $this->assertSame('editor_validation_blocked', $result['route_family']);
      $this->assertFalse($result['tool_result']['changed']);
      return;
    }
    $this->assertSame('Absalom Crypt', $result['tool_result']['draft']['room']['name']);
    $this->assertSame('crypt-room', $result['tool_result']['draft']['room']['room_id']);
    $this->assertSame(4, $result['tool_result']['draft']['revision']);
    $this->assertSame([], $result['command_plan']);
  }

  public static function roomRenameDraftProvider(): array {
    return [
      'published room' => [TRUE, FALSE, FALSE],
      'active draft' => [FALSE, FALSE, FALSE],
      'preview leaves active draft unchanged' => [FALSE, TRUE, FALSE],
      'preflight rejection prevents save' => [TRUE, FALSE, TRUE],
    ];
  }

  public function testRoomRenameAuthorizationExcludesQuestionsAndNegations(): void {
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($harness, 'isDirectEditorMutationDirective');
    foreach (['Rename this to "Absalom Crypt"', 'lets rename this room to crypt', 'Please rename the room'] as $request) {
      $this->assertTrue($method->invoke($harness, $request), $request);
    }
    foreach (['Do not rename this room', 'How do I rename this room?', 'Could we rename this room?', 'Preview renaming this room'] as $request) {
      $this->assertFalse($method->invoke($harness, $request), $request);
    }
  }

  public function testDirectEditorMutationRecognizesFieldAssignmentsWithoutNegations(): void {
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($harness, 'isDirectEditorMutationDirective');

    foreach ([
      'Description = A rain-soaked chamber',
      'Room name: Flooded Gallery',
      'Damage: 12d6',
    ] as $request) {
      $this->assertTrue($method->invoke($harness, $request), $request);
    }
    foreach ([
      'Preview: Description = A rain-soaked chamber',
      'Do not change the description.',
      'Without applying it: Damage = 12d6',
    ] as $request) {
      $this->assertFalse($method->invoke($harness, $request), $request);
    }
  }

  public function testStorylineWriteIntentTreatsGenerateAsMutation(): void {
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($harness, 'storylineDraftWriteIntent');

    $this->assertTrue($method->invoke($harness, 'Generate the Elf Prostitute named Samantha'));
    $this->assertTrue($method->invoke($harness, 'Build Samantha as a tavern contact for this storyline.'));
    $this->assertFalse($method->invoke($harness, 'Preview generate the Elf Prostitute named Samantha'));
  }

  public function testStorylineWriteIntentTreatsInstitutionBackgroundFeedbackAsMutation(): void {
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($harness, 'storylineDraftWriteIntent');

    $this->assertTrue($method->invoke($harness, 'None of these institutions affect the story.'));
    $this->assertTrue($method->invoke($harness, 'Mark these institutions as background worldbuilding.'));
    $this->assertNull($method->invoke($harness, 'Do these institutions affect the story?'));
    $this->assertFalse($method->invoke($harness, 'Preview marking these institutions as background.'));
    $this->assertNull($method->invoke($harness, 'Do not mark these institutions as background.'));
    $this->assertFalse($method->invoke($harness, 'Do not change the institutions.'));
  }

  public function testStorylineWriteIntentTreatsRenameAsMutation(): void {
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($harness, 'storylineDraftWriteIntent');

    foreach (['Rename this to "Forest Frontier"', 'Rename this to Forest Frontier', 'Rename the storyline to Forest Frontier.'] as $request) {
      $this->assertTrue($method->invoke($harness, $request), $request);
    }
    foreach (['Do not rename this', 'How do I rename this storyline?', 'Preview rename this to Forest Frontier'] as $request) {
      $this->assertNotTrue($method->invoke($harness, $request), $request);
    }
  }

  public function testStorylineWriteIntentTreatsIdentityAssignmentsAsMutation(): void {
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($harness, 'storylineDraftWriteIntent');

    foreach ([
      'Premise = Explore the forest',
      'Description: A wilderness exploration',
      'Player hook = Find the missing map',
      'The intended ending is the party returns safely.',
      'Lets name this Storyline "Forest Frontier"',
      'Institution purpose = Protect the northern road.',
    ] as $request) {
      $this->assertTrue($method->invoke($harness, $request), $request);
    }
    foreach ([
      'What is the premise?',
      'Preview: Premise = Explore the forest',
      'Do not change the description.',
    ] as $request) {
      $this->assertNotTrue($method->invoke($harness, $request), $request);
    }
  }

  public function testStorylineCompositeIdentityAnswerUsesFullPlanner(): void {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser(
      $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class),
      $logger_factory,
    );
    $method = new \ReflectionMethod(
      \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser::class,
      'storylineCurrentQuestionAnswerIntent',
    );
    $snapshot = [
      'draft' => ['revision' => 16],
      'current_state' => ['missing_content' => ['Premise']],
    ];

    $single = $method->invoke(
      $parser,
      'Premise = Exploration of the forests and caves of the wilderness',
      $snapshot,
    );
    $this->assertSame('/premise', $single['arguments']['operations'][0]['path']);
    $this->assertSame(
      'Exploration of the forests and caves of the wilderness',
      $single['arguments']['operations'][0]['value'],
    );

    $composite = <<<TEXT
Premise = Exploration of the forests and caves of the wilderness
Description = Exploration adventure, start
Just a literal call to adventure
no intended ending
Random encounters scene
explore 10 districts 1 task each Objective is 10 districts explored.
TEXT;
    $this->assertNull($method->invoke($parser, $composite, $snapshot));
  }

  public function testStorylineArrivalObjectiveUsesGroundedDistrictAndTask(): void {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser(
      $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class),
      $logger_factory,
    );
    $method = new \ReflectionMethod(
      \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser::class,
      'storylineCurrentQuestionAnswerIntent',
    );
    $snapshot = [
      'draft' => ['revision' => 19],
      'current_state' => ['missing_content' => ['At least one objective']],
      'storyline' => [
        'process_flow' => [
          'tasks' => [[
            'task_id' => 'explore-task',
            'approaches' => [[
              'approach_id' => 'explore-approach',
              'objective_ids' => [],
            ]],
          ]],
        ],
        'objects' => [
          'dungeons' => ['generation_specs' => [[
            'dungeon_id' => 'frontier-district',
          ]]],
        ],
      ],
    ];

    $intent = $method->invoke(
      $parser,
      'Objective is to visit a specific hex location.',
      $snapshot,
    );
    $operations = $intent['arguments']['operations'];
    $this->assertSame('append', $operations[0]['type']);
    $this->assertSame('/process_flow/objectives', $operations[0]['path']);
    $this->assertSame('explore', $operations[0]['value']['type']);
    $this->assertSame('explore-task', $operations[0]['value']['task_id']);
    $this->assertSame('frontier-district', $operations[0]['value']['location_id']);
    $this->assertSame(
      [['$draft_ref' => 'arrival-objective.objective_id']],
      $operations[1]['value']['approaches'][0]['objective_ids'],
    );
    $this->assertSame(
      ['field' => 'task_id', 'value' => 'explore-task'],
      $operations[1]['match'],
    );
  }

  public function testStorylineArrivalObjectiveAnswerAppliesDirectly(): void {
    $operations = [
      [
        'type' => 'append',
        'path' => '/process_flow/objectives',
        'key' => 'arrival-objective',
        'value' => [
          'task_id' => 'explore-task',
          'type' => 'explore',
          'description' => 'Visit the frontier district.',
          'next_step' => 'Enter the frontier district.',
          'location_id' => 'frontier-district',
        ],
      ],
      [
        'type' => 'patch',
        'path' => '/process_flow/tasks',
        'match' => ['field' => 'task_id', 'value' => 'explore-task'],
        'value' => [
          'approaches' => [[
            'approach_id' => 'explore-approach',
            'objective_ids' => [['$draft_ref' => 'arrival-objective.objective_id']],
          ]],
        ],
      ],
    ];
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn([
      'draft_id' => 'draft-1',
      'revision' => 19,
      'status' => 'editing',
      'payload' => [],
    ]);
    $drafts->method('validateDraft')->willReturn(['valid' => TRUE, 'errors' => [], 'warnings' => []]);
    $drafts->expects($this->once())
      ->method('planDraftOperations')
      ->with('draft-1', 19, $operations)
      ->willReturn(['has_changes' => TRUE]);
    $drafts->expects($this->once())
      ->method('applyDraftOperations')
      ->with('draft-1', 19, $this->stringStartsWith('storyline-op-'), $operations)
      ->willReturn(['saved' => TRUE]);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1',
      'editing',
      $drafts,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineDraftOperationsTool(),
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\ApplyStorylineDraftOperationsTool(),
    ], [], NULL);
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn([
      'draft' => ['draft_id' => 'draft-1', 'revision' => 19],
      'current_state' => ['missing_content' => ['At least one objective']],
      'storyline' => [
        'process_flow' => [
          'tasks' => [[
            'task_id' => 'explore-task',
            'approaches' => [[
              'approach_id' => 'explore-approach',
              'objective_ids' => [],
            ]],
          ]],
        ],
        'objects' => [
          'dungeons' => ['generation_specs' => [['dungeon_id' => 'frontier-district']]],
        ],
      ],
    ]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->expects($this->never())->method('invokeModelDirect');
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);
    $harness = new EditorGmHarnessService([$surface], $parser, $ai);

    $result = $harness->handle('storyline_builder', 'draft-1', [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'storyline_builder', 'draft_id' => 'draft-1'],
      'intent' => ['type' => 'natural_language', 'utterance' =>
        'Objective is to visit a specific hex location.',
      ],
      'options' => ['dry_run' => FALSE],
    ]);

    $this->assertSame(
      ['plan_storyline_draft_operations', 'apply_storyline_draft_operations'],
      array_column($result['tool_calls'], 'tool'),
    );
    $this->assertTrue($result['tool_result']['saved']);
  }

  public function testStorylineCompositeIdentityAnswerAppliesDirectly(): void {
    $operations = [
      ['type' => 'set', 'path' => '/premise', 'value' => 'Explore the wilderness.'],
      ['type' => 'set', 'path' => '/description', 'value' => 'A forest and cave exploration adventure.'],
    ];
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn([
      'draft_id' => 'draft-1',
      'revision' => 16,
      'status' => 'editing',
      'payload' => ['premise' => '', 'description' => ''],
    ]);
    $drafts->method('validateDraft')->willReturn(['valid' => TRUE, 'errors' => [], 'warnings' => []]);
    $drafts->expects($this->once())
      ->method('planDraftOperations')
      ->with('draft-1', 16, $operations)
      ->willReturn(['has_changes' => TRUE]);
    $drafts->expects($this->once())
      ->method('applyDraftOperations')
      ->with('draft-1', 16, $this->stringStartsWith('storyline-op-'), $operations)
      ->willReturn(['saved' => TRUE]);

    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1',
      'editing',
      $drafts,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineDraftOperationsTool(),
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\ApplyStorylineDraftOperationsTool(),
    ], [], NULL);
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn([
      'draft' => ['draft_id' => 'draft-1', 'revision' => 16],
      'current_state' => ['missing_content' => ['Premise', 'Description']],
      'storyline' => ['process_flow' => [], 'objects' => []],
    ]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);

    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->expects($this->once())->method('invokeModelDirect')->willReturn([
      'success' => TRUE,
      'tool_call' => [
        'name' => 'plan_storyline_draft_operations',
        'arguments' => json_encode([
          'reasoning' => 'Apply the explicitly supplied identity fields.',
          'expected_revision' => 16,
          'operations' => $operations,
        ], JSON_THROW_ON_ERROR),
      ],
    ]);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser(
      $ai,
      $logger_factory,
    );
    $harness = new EditorGmHarnessService([$surface], $parser, $ai);

    $result = $harness->handle('storyline_builder', 'draft-1', [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'storyline_builder', 'draft_id' => 'draft-1'],
      'intent' => ['type' => 'natural_language', 'utterance' =>
        "Premise = Explore the wilderness.\nDescription = A forest and cave exploration adventure.",
      ],
      'options' => ['dry_run' => FALSE],
    ]);

    $this->assertSame(
      ['plan_storyline_draft_operations', 'apply_storyline_draft_operations'],
      array_column($result['tool_calls'], 'tool'),
    );
    $this->assertTrue($result['tool_result']['saved']);
    $this->assertNotTrue($result['tool_result']['requires_approval'] ?? FALSE);
  }

  public function testStorylineRenamePlanUsesTitleDirective(): void {
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($harness, 'storylineRenamePlan');
    $snapshot = ['draft' => ['revision' => 25]];

    foreach ([
      'Rename the storyline to "Talk to Samantha"' => 'Talk to Samantha',
      'Rename this to the "Forest Frontier"' => 'Forest Frontier',
      'Rename this to Forest Frontier' => 'Forest Frontier',
    ] as $request => $expected_title) {
      $plan = $method->invoke($harness, $request, $snapshot);
      $this->assertSame(25, $plan['expected_revision'], $request);
      $this->assertSame('/title', $plan['operations'][0]['path'], $request);
      $this->assertSame($expected_title, $plan['operations'][0]['value'], $request);
    }
  }

  public function testStorylineRenameCommandAppliesDirectly(): void {
    $operations = [['type' => 'set', 'path' => '/title', 'value' => 'Forest Frontier']];
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn([
      'draft_id' => 'draft-1', 'revision' => 25, 'status' => 'editing',
      'payload' => ['title' => ''],
    ]);
    $drafts->method('validateDraft')->willReturn(['valid' => TRUE, 'errors' => [], 'warnings' => []]);
    $drafts->expects($this->once())->method('planDraftOperations')->with('draft-1', 25, $operations)
      ->willReturn(['has_changes' => TRUE]);
    $drafts->expects($this->once())->method('applyDraftOperations')
      ->with('draft-1', 25, $this->stringStartsWith('storyline-op-'), $operations)
      ->willReturn(['saved' => TRUE]);

    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1', 'editing', $drafts, $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineDraftOperationsTool(),
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\ApplyStorylineDraftOperationsTool(),
    ], [], NULL);
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn(['draft' => ['draft_id' => 'draft-1', 'revision' => 25]]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->expects($this->never())->method('invokeModelDirect');
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);
    $harness = new EditorGmHarnessService([$surface], $parser, $ai);

    $result = $harness->handle('storyline_builder', 'draft-1', [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'storyline_builder', 'draft_id' => 'draft-1'],
      'intent' => ['type' => 'natural_language', 'utterance' => 'Rename this to the "Forest Frontier"'],
      'options' => ['dry_run' => FALSE],
    ]);

    $this->assertSame(['plan_storyline_draft_operations', 'apply_storyline_draft_operations'], array_column($result['tool_calls'], 'tool'));
    $this->assertTrue($result['tool_result']['saved']);
    $this->assertNotTrue($result['tool_result']['requires_approval'] ?? FALSE);
  }

  public function testStorylineNamedActorRepairPlanUsesNamedDirective(): void {
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($harness, 'storylineNamedActorRepairPlan');
    $snapshot = [
      'draft' => ['revision' => 21],
      'storyline' => [
        'objects' => [
          'actors' => [
            'generation_specs' => [[
              'actor_id' => 'actor-1',
              'display_name' => '',
              'role' => '',
            ]],
          ],
        ],
      ],
    ];

    $plan = $method->invoke($harness, 'Generate the Elf Prostitute named Samantha', $snapshot);
    $this->assertSame(21, $plan['expected_revision']);
    $this->assertSame('actor-1', $plan['actor_id']);
    $this->assertSame('/objects/actors/generation_specs/0/display_name', $plan['operations'][0]['path']);
    $this->assertSame('Samantha', $plan['operations'][0]['value']);
    $this->assertSame('/objects/actors/generation_specs/0/role', $plan['operations'][1]['path']);
    $this->assertSame('Elf Prostitute', $plan['operations'][1]['value']);

    $snapshot['storyline']['objects']['actors']['generation_specs'][0]['display_name'] = 'Already Named';
    $this->assertNull($method->invoke($harness, 'Generate the Elf Prostitute named Samantha', $snapshot));
  }

  /**
   * @dataProvider roomSearchIntentProvider
   */
  public function testRoomRenameUsesKeyedMetadataAndNativeExecution(bool $continuation): void {
    $planner = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\PlanRoomCommandsTool();
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$planner], [], NULL);
    $arguments = [
      'reasoning' => 'Rename the current room without changing its identity.',
      'goal' => 'set_metadata',
      'parameters' => ['name' => 'Crypt'],
    ];
    if ($continuation) {
      $arguments['authorizes_changes'] = TRUE;
    }
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->expects($this->once())->method('invokeModelDirect')->willReturnCallback(
      function ($prompt, $module, $operation, $metadata, $options) use ($arguments): array {
        $tools = array_column(array_column($options['tools'], 'function'), NULL, 'name');
        $this->assertSame('object', $tools['plan_room_commands']['parameters']['properties']['parameters']['type']);
        return ['success' => TRUE, 'tool_call' => [
          'name' => 'plan_room_commands',
          'arguments' => json_encode($arguments, JSON_THROW_ON_ERROR),
        ]];
      },
    );
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);
    $snapshot = ['draft' => ['draft_id' => 'draft-1', 'revision' => 7]];
    if ($continuation) {
      $snapshot['lookup_evidence'] = [['tool' => 'describe_room_draft', 'result' => []]];
    }
    $intent = $parser->parse('lets rename this room to crypt', $snapshot, $registry, 'Room Editor');
    $editor = $this->createMock(\Drupal\dungeoncrawler_content\Service\RoomEditorService::class);
    $editor->method('getDraft')->willReturn([
      'draft_id' => 'draft-1', 'revision' => 7,
      'room' => ['room_id' => 'original-room', 'name' => 'Entrance'],
    ]);
    $editor->expects($this->once())->method('applyCommand')
      ->with('draft-1', $this->callback(static fn(array $command): bool =>
        $command['expected_revision'] === 7
        && $command['type'] === 'set_room_metadata'
        && $command['payload'] === ['changes' => ['name' => 'Crypt']]
      ))
      ->willReturn(['draft' => [
        'draft_id' => 'draft-1', 'revision' => 8,
        'room' => ['room_id' => 'original-room', 'name' => 'Crypt'],
      ]]);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\RoomEditorGmToolContext(
      'draft-1', 'editing', $editor,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $plan = $planner->execute($intent['arguments'], $context);
    $step = $plan['command_plan']['steps'][0];
    $uuid = $this->createMock(\Drupal\Component\Uuid\UuidInterface::class);
    $uuid->method('generate')->willReturn('rename-command');
    $executor = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\ApplyRoomCommandTool(
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\ApplyRoomCommandsTool($uuid),
    );
    $result = $executor->execute([
      'expected_revision' => $plan['command_plan']['base_revision'],
      'type' => $step['command_type'],
      'payload' => $step['payload'],
    ], $context);
    $this->assertSame('Crypt', $result['draft']['room']['name']);
    $this->assertSame('original-room', $result['draft']['room']['room_id']);
    $this->assertSame(8, $result['final_revision']);
  }

  public function testRoomPlannerRejectsListShapedMetadataBeforeExecution(): void {
    $planner = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\PlanRoomCommandsTool();
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$planner], [], NULL);
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->method('invokeModelDirect')->willReturn(['success' => TRUE, 'tool_call' => [
      'name' => 'plan_room_commands',
      'arguments' => json_encode([
        'reasoning' => 'Rename the room.',
        'goal' => 'set_metadata',
        'parameters' => [['name' => 'Crypt']],
      ], JSON_THROW_ON_ERROR),
    ]]);
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('editor_gm_intent_schema_invalid:plan_room_commands:/parameters');
    $parser->parse('Rename this room to Crypt', [], $registry, 'Room Editor');
  }

  public function testStorylineGmDescribeUsesPersistedValidationSnapshot(): void {
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn([
      'draft_id' => 'draft-1',
      'revision' => 7,
      'payload' => [],
    ]);
    $drafts->expects($this->once())
      ->method('latestDraftValidation')
      ->with('draft-1', 7, 'editing')
      ->willReturn([
        'valid' => FALSE,
        'profile' => 'editing',
        'errors' => ['room_invalid'],
        'warnings' => [],
      ]);
    $drafts->expects($this->once())
      ->method('latestDraftStatus')
      ->with('draft-1', 7, 'editing')
      ->willReturn(['completion_percent' => 62]);
    $drafts->expects($this->never())->method('validateDraft');
    $drafts->expects($this->never())->method('summarizeDraftState');
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1',
      'editing',
      $drafts,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );

    $this->assertSame(['room_invalid'], $context->validation()['errors']);
    $this->assertSame(62, $context->status()['completion_percent']);
  }

  public function testPublishThisIsADirectEditorPublicationDirective(): void {
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($harness, 'isExplicitPublicationDirective');

    $this->assertTrue($method->invoke($harness, 'Publish this.'));
    $this->assertTrue($method->invoke($harness, 'publish it'));
    $this->assertFalse($method->invoke($harness, 'What happens when a room is published?'));
  }

  public function testRoomObjectCreationIsDeterministic(): void {
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('room_editor');
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($harness, 'roomCanonicalDefinitionRequest');

    $intent = $method->invoke($harness, $surface, 'create the storm glass nest');
    $this->assertSame('generate_canonical_definition', $intent['tool_name']);
    $this->assertSame('obstacle', $intent['arguments']['family']);
    $this->assertSame('storm_glass_nest', $intent['arguments']['definition_id']);
    $this->assertTrue($intent['authorizes_changes']);

    $hazard = $method->invoke($harness, $surface, 'create charged glass as a hazard');
    $this->assertSame('hazard', $hazard['arguments']['family']);
    $this->assertNull($method->invoke($harness, $surface, 'create a new room'));
  }

  public function testRoomFurnishingDirectiveBuildsCatalogLookups(): void {
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('room_editor');
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($harness, 'roomFurnishingLookupTasks');

    $tasks = $method->invoke(
      $harness,
      $surface,
      'Put workman tools, wheels, metal strips, and a fallen pillar in this room.',
    );

    $this->assertSame(
      ['pillar', 'wheel', 'tool', 'metal strip'],
      array_column(array_column($tasks, 'arguments'), 'search'),
    );
    $this->assertSame(
      ['list_catalog_definitions'],
      array_values(array_unique(array_column($tasks, 'tool_name'))),
    );
    $this->assertSame([], $method->invoke($harness, $surface, 'Describe the workshop furnishings.'));

    $column_tasks = $method->invoke($harness, $surface, 'Add 6 unbroken columns around the room.');
    $this->assertSame(['pillar'], array_column(array_column($column_tasks, 'arguments'), 'search'));
    $quantity = new \ReflectionMethod($harness, 'requestedFurnishingQuantity');
    $this->assertSame(6, $quantity->invoke(
      $harness,
      'Add 6 columns unbroken spread around the room.',
      'unbroken column',
      ['stone pillar'],
    ));
    $this->assertSame(6, $quantity->invoke(
      $harness,
      'Add six more.',
      'unbroken column',
      ['stone pillar'],
    ));
  }

  /**
   * Searches the real room tool, preserving its unfiltered listing behavior.
   *
   * @dataProvider roomSearchProvider
   */
  public function testRoomLookupSearch(array $arguments, array $expected): void {
    $rooms = [
      ['room_id' => 'tpl_room_west_tower_watch_hall', 'name' => 'West Tower & Watch Hall_foyer', 'published_version_id' => 'v1'],
      ['room_id' => 'tpl_room_east_watch_hall', 'name' => 'East Watch Hall', 'published_version_id' => NULL],
      ['room_id' => 'tpl_room_old_mill', 'name' => 'Old Mill', 'published_version_id' => 'v2'],
    ];
    $suite = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorSuite\EditorSuiteService::class);
    $suite->method('rooms')->willReturn($rooms);
    $tool = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Suite\ListRoomsTool($suite);
    $context = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext::class);
    $result = $tool->execute($arguments, $context);
    $this->assertSame($expected, array_column($result['rooms'], 'room_id'));
    $this->assertSame(count($expected), $result['count']);
  }

  public static function roomSearchProvider(): array {
    return [
      'unfiltered' => [[], ['tpl_room_west_tower_watch_hall', 'tpl_room_east_watch_hall', 'tpl_room_old_mill']],
      'empty search lists all' => [['search' => '  '], ['tpl_room_west_tower_watch_hall', 'tpl_room_east_watch_hall', 'tpl_room_old_mill']],
      'case and punctuation' => [['search' => 'WEST & WATCH hall'], ['tpl_room_west_tower_watch_hall']],
      'searches id too' => [['search' => 'tpl_room old'], ['tpl_room_old_mill']],
      'published filter combined' => [['search' => 'watch hall', 'published_only' => TRUE], ['tpl_room_west_tower_watch_hall']],
      'no invented match' => [['search' => 'missing watch hall'], []],
    ];
  }

  /**
   * A model-produced search argument passes the real tool contract.
   *
   * @dataProvider roomSearchIntentProvider
   */
  public function testRoomSearchIntentUsesRealToolSchema(bool $continuation): void {
    $suite = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorSuite\EditorSuiteService::class);
    $suite->method('rooms')->willReturn([
      ['room_id' => 'west-watch', 'name' => 'West & Watch Hall', 'published_version_id' => 'v1'],
      ['room_id' => 'east-hall', 'name' => 'East Hall', 'published_version_id' => 'v2'],
    ]);
    $tool = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Suite\ListRoomsTool($suite);
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$tool], [], NULL);
    $arguments = ['reasoning' => 'Find the selected room.', 'search' => 'West Watch Hall'];
    if ($continuation) {
      $arguments['authorizes_changes'] = TRUE;
    }
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->method('invokeModelDirect')->willReturn(['success' => TRUE, 'tool_call' => [
      'name' => 'list_rooms', 'arguments' => json_encode($arguments, JSON_THROW_ON_ERROR),
    ]]);
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);
    $snapshot = ['draft' => ['draft_id' => 'draft-1', 'revision' => 7]];
    if ($continuation) {
      $snapshot['lookup_evidence'] = [['tool' => 'list_dungeons', 'result' => []]];
    }
    $intent = $parser->parse('Use West Watch Hall', $snapshot, $registry, 'Storyline Builder');
    $this->assertSame(['search' => 'West Watch Hall'], $intent['arguments']);
    $result = $tool->execute($intent['arguments'], $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext::class));
    $this->assertSame(['west-watch'], array_column($result['rooms'], 'room_id'));
  }

  public static function roomSearchIntentProvider(): array {
    return ['initial' => [FALSE], 'continuation' => [TRUE]];
  }

  /**
   * A room lookup preserves the author's original edit or preview direction.
   *
   * @dataProvider roomSearchDraftEditProvider
   */
  public function testRoomSearchContinuesToDraftPlan(string $utterance, bool $dry_run, bool $saved): void {
    $rooms = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorSuite\EditorSuiteService::class);
    $rooms->method('rooms')->willReturn([
      ['room_id' => 'west-watch', 'name' => 'West & Watch Hall', 'published_version_id' => 'v1'],
      ['room_id' => 'east-hall', 'name' => 'East Hall', 'published_version_id' => 'v2'],
    ]);
    $operations = [['type' => 'patch', 'path' => '/process_flow/scenes', 'match' => ['field' => 'scene_id', 'value' => 'briefing'], 'value' => ['room_ids' => ['west-watch']]]];
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $drafts->method('validateDraft')->willReturn(['valid' => TRUE, 'errors' => [], 'warnings' => []]);
    $drafts->expects($this->once())->method('planDraftOperations')->with('draft-1', 7, $operations)->willReturn(['has_changes' => TRUE]);
    $drafts->expects($saved ? $this->once() : $this->never())->method('applyDraftOperations')
      ->with('draft-1', 7, $this->stringStartsWith('storyline-op-'), $operations)
      ->willReturn(['saved' => TRUE]);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1', 'editing', $drafts, $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Suite\ListRoomsTool($rooms),
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineDraftOperationsTool(),
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\ApplyStorylineDraftOperationsTool(),
    ], [], NULL);
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn(['draft' => ['draft_id' => 'draft-1', 'revision' => 7]]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $call = 0;
    $ai->expects($this->exactly(2))->method('invokeModelDirect')->willReturnCallback(function (string $prompt) use (&$call, $operations): array {
      if ($call++ === 0) {
        return ['success' => TRUE, 'tool_call' => ['name' => 'list_rooms', 'arguments' => '{"reasoning":"Find the room.","search":"West Watch Hall"}']];
      }
      $this->assertStringContainsString('"room_id":"west-watch"', $prompt);
      $this->assertStringNotContainsString('"room_id":"east-hall"', $prompt);
      return ['success' => TRUE, 'tool_call' => [
        'name' => 'plan_storyline_draft_operations',
        'arguments' => json_encode([
          'reasoning' => 'Bind the selected room.',
          'authorizes_changes' => FALSE,
          'preview_only' => TRUE,
          'expected_revision' => 7,
          'operations' => $operations,
        ], JSON_THROW_ON_ERROR),
      ]];
    });
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);
    $harness = new EditorGmHarnessService([$surface], $parser, $ai);
    $result = $harness->handle('storyline_builder', 'draft-1', [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'storyline_builder', 'draft_id' => 'draft-1'],
      'intent' => ['type' => 'natural_language', 'utterance' => $utterance],
      'options' => ['dry_run' => $dry_run],
    ]);
    $this->assertSame($saved, $result['tool_result']['saved'] ?? FALSE);
    $calls = ['list_rooms', 'plan_storyline_draft_operations'];
    if ($saved || $dry_run) {
      $calls[] = 'apply_storyline_draft_operations';
    }
    $this->assertSame($calls, array_column($result['tool_calls'], 'tool'));
    if ($dry_run) {
      $this->assertTrue($result['tool_result']['would_mutate']);
    }
    elseif (!$saved) {
      $this->assertTrue($result['tool_result']['requires_approval']);
    }
  }

  public static function roomSearchDraftEditProvider(): array {
    return [
      'authorized fix' => ['Please fix the briefing location by binding it to West Watch Hall.', FALSE, TRUE],
      'explicit dry run' => ['Set the briefing in West Watch Hall.', TRUE, FALSE],
      'preview without saving' => ['Preview setting the briefing in West Watch Hall without saving.', FALSE, FALSE],
    ];
  }

  /**
   * Scene-scoped plans reach the draft authority and respect dry runs.
   *
   * @dataProvider sceneRemovalExecutionProvider
   */
  public function testSceneRemovalUsesRevisionSafeExecution(bool $dry_run): void {
    $draft = [
      'draft_id' => 'draft-1', 'revision' => 7, 'status' => 'editing',
      'payload' => [
        'process_flow' => ['scenes' => [
          ['scene_id' => 'briefing', 'room_ids' => ['hall', 'camp']],
        ]],
        'objects' => ['rooms' => ['generation_specs' => [
          ['room_id' => 'hall', 'scene_id' => 'briefing'],
          ['room_id' => 'camp', 'scene_id' => 'briefing'],
        ]]],
      ],
    ];
    $operations = [
      ['type' => 'patch', 'path' => '/process_flow/scenes', 'match' => ['field' => 'scene_id', 'value' => 'briefing'], 'value' => ['room_ids' => ['hall']]],
      ['type' => 'set', 'path' => '/objects/rooms/generation_specs/1/scene_id', 'value' => ''],
    ];
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn($draft);
    $drafts->method('validateDraft')->willReturn(['valid' => TRUE, 'errors' => [], 'warnings' => []]);
    $drafts->expects($this->once())->method('planDraftOperations')->with('draft-1', 7, $operations)->willReturn(['has_changes' => TRUE]);
    $drafts->expects($dry_run ? $this->never() : $this->once())->method('applyDraftOperations')
      ->with('draft-1', 7, $this->stringStartsWith('storyline-op-'), $operations)
      ->willReturn(['saved' => TRUE]);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1', 'editing', $drafts, $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineSceneRoomRemovalTool(),
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\ApplyStorylineDraftOperationsTool(),
    ], [], NULL);
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn(['draft' => ['draft_id' => 'draft-1', 'revision' => 7]]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->method('invokeModelDirect')->willReturnOnConsecutiveCalls(
      ['success' => TRUE, 'tool_call' => ['name' => 'plan_storyline_scene_room_removal', 'arguments' => json_encode([
        'reasoning' => 'Remove the camp from this scene.', 'expected_revision' => 7, 'scene_id' => 'briefing', 'remove_room_ids' => ['camp'],
      ], JSON_THROW_ON_ERROR)]],
      ['success' => TRUE, 'tool_call' => ['name' => 'answer', 'arguments' => json_encode([
        'sections' => [['heading' => 'Result', 'body' => 'The scene was updated.']], 'next_steps' => [],
      ], JSON_THROW_ON_ERROR)]],
    );
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);
    $harness = new EditorGmHarnessService([$surface], $parser, $ai);
    $result = $harness->handle('storyline_builder', 'draft-1', [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'storyline_builder', 'draft_id' => 'draft-1'],
      'intent' => ['type' => 'natural_language', 'utterance' => 'Remove the camp from the briefing scene.'],
      'options' => ['dry_run' => $dry_run],
    ]);
    $this->assertSame(['plan_storyline_scene_room_removal', 'apply_storyline_draft_operations'], array_column($result['tool_calls'], 'tool'));
    $this->assertTrue($dry_run ? $result['tool_result']['would_mutate'] : $result['tool_result']['saved']);
  }

  public static function sceneRemovalExecutionProvider(): array {
    return ['apply' => [FALSE], 'preview' => [TRUE]];
  }

  /**
   * @dataProvider offeredNavigationWarningProvider
   */
  public function testFixOfferedNavigationWarningUsesOnlyGroundedDraftFields(string $case): void {
    $warning = "Storyline entry_point primary location 'tavern_entrance' is not linked to canonical dungeon 'trial-temple'.";
    $operations = [[
      'type' => 'set', 'path' => '/objects/rooms/generation_specs/0/dungeon_id', 'value' => 'city-site',
    ]];
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn([
      'draft_id' => 'draft-1', 'revision' => 35, 'status' => 'editing',
      'payload' => ['entry_location_id' => 'tavern_entrance'],
    ]);
    $drafts->method('validateDraft')->willReturn([
      'valid' => TRUE, 'errors' => [], 'warnings' => $case === 'stale' ? ['Another warning.'] : [$warning],
    ]);
    $drafts->method('summarizeDraftState')->willReturn(['first_open_warning' => $warning]);
    $drafts->expects($case === 'stale' ? $this->never() : $this->once())
      ->method('planRoomDungeonBindings')->with('draft-1', 'tavern_entrance')
      ->willReturn(['expected_revision' => 35, 'operations' => in_array($case, ['repair', 'preview'], TRUE) ? $operations : []]);
    $drafts->expects(in_array($case, ['repair', 'preview'], TRUE) ? $this->once() : $this->never())
      ->method('planDraftOperations')->with('draft-1', 35, $operations)
      ->willReturn(['has_changes' => TRUE]);
    $drafts->expects($case === 'repair' ? $this->once() : $this->never())
      ->method('applyDraftOperations')->with('draft-1', 35, $this->stringStartsWith('storyline-op-'), $operations)
      ->willReturn(['saved' => TRUE]);

    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1', 'editing', $drafts, $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineDraftOperationsTool(),
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\ApplyStorylineDraftOperationsTool(),
    ], [], NULL);
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn(['draft' => ['draft_id' => 'draft-1', 'revision' => 35]]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->expects($this->never())->method('invokeModelDirect');
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);
    $harness = new EditorGmHarnessService([$surface], $parser, $ai);
    $result = $harness->handle('storyline_builder', 'draft-1', [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'storyline_builder', 'draft_id' => 'draft-1'],
      'intent' => ['type' => 'natural_language', 'utterance' => 'Fix this warning.'],
      'options' => ['dry_run' => $case === 'preview'],
    ]);
    if (in_array($case, ['repair', 'preview'], TRUE)) {
      $this->assertTrue($result['tool_result'][$case === 'preview' ? 'would_mutate' : 'saved']);
      $this->assertSame(['plan_storyline_draft_operations', 'apply_storyline_draft_operations'], array_column($result['tool_calls'], 'tool'));
    }
    else {
      $this->assertStringContainsString($case === 'stale' ? 'no longer present' : 'did not establish a safe edit', $result['tool_result']['assistant_response']);
      $this->assertSame([], $result['tool_calls']);
    }
  }

  public static function offeredNavigationWarningProvider(): array {
    return ['active with evidence' => ['repair'], 'preview' => ['preview'], 'active without evidence' => ['unresolved'], 'stale' => ['stale']];
  }

  /**
   * @dataProvider itemRepairRequestProvider
   */
  public function testCanonicalItemFixRoutesToTheOwningTool(string $request, bool $dry_run, array $ids, string $mode = 'repair'): void {
    $definition = \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::class;
    $tool = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class);
    $tool->method('definition')->willReturn(new $definition('repair_storyline_item_definitions', $definition::FAMILY_DEFINITION, 'Repair canonical items.', TRUE, 'test'));
    $tool->expects($dry_run || $ids === [] ? $this->never() : $this->once())->method('execute')
      ->with(['expected_revision' => 48, 'item_ids' => $ids], $this->anything())
      ->willReturn(['items' => $ids, 'definitions' => []]);
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$tool], [], NULL);
    $draft = ['draft_id' => 'draft-1', 'revision' => 48, 'status' => 'editing'];
    $findings = [];
    foreach (['sample' => 'Resonance Sample', 'ledger' => 'Blackmail Ledger', 'unrelated' => 'Unrelated Item'] as $id => $name) {
      $findings[] = [
        'code' => 'canonical_item_definition_invalid', 'schema_error_code' => 'additional_property',
        'definition_pointer' => '/content_id', 'entity_id' => $id, 'entity_label' => $name,
      ];
    }
    $validation = ['errors' => [], 'warnings' => [], 'stages' => [['findings' => $ids === [] ? [] : $findings]]];
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn($draft);
    $drafts->method('validateDraft')->willReturn($validation);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1', 'editing', $drafts, $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn(['draft' => $draft, 'validation_summary' => $validation]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('registry')->willReturn($registry);
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);
    $parser = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser::class);
    if ($mode === 'repair') {
      $parser->expects($this->never())->method('parse');
    }
    else {
      $parser->expects($this->once())->method('parse')
        ->willReturnCallback(function (string $utterance) use ($mode): array {
          if ($mode === 'transcript_recheck') {
            $this->assertSame('Check again', $utterance);
            return ['type' => 'direct_response', 'focus' => 'status', 'reasoning' => 'Recheck.'];
          }
          return [
            'type' => 'tool_call',
            'tool_name' => 'repair_storyline_item_definitions',
            'arguments' => ['expected_revision' => 48, 'item_ids' => ['sample', 'ledger']],
            'reasoning' => 'Do not trust stale assistant prose as authority.',
          ];
        });
    }
    $ai = NULL;
    if ($mode === 'transcript_recheck') {
      $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
      $ai->expects($this->atLeastOnce())->method('invokeModelDirect')->willReturn([
        'success' => TRUE,
        'tool_call' => [
          'name' => 'answer',
          'arguments' => '{"sections":[{"heading":"Recheck","body":"No duplicate item fields remain."}],"next_steps":["Review the next current warning."]}',
        ],
      ]);
    }
    $result = (new EditorGmHarnessService([$surface], $parser, $ai))->handle('storyline_builder', 'draft-1', [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'storyline_builder', 'draft_id' => 'draft-1'],
      'intent' => ['type' => 'natural_language', 'utterance' => $request],
      'options' => ['dry_run' => $dry_run],
    ]);
    if ($mode === 'blocked') {
      $this->assertSame('direct_response', $result['tool_result']['intent']);
      $this->assertStringContainsString('No changes were made', $result['tool_result']['assistant_response']);
      $this->assertSame([], $result['tool_calls']);
    }
    elseif ($mode === 'transcript_recheck') {
      $this->assertSame('direct_response', $result['tool_result']['intent']);
    }
    else {
      $this->assertSame('repair_storyline_item_definitions', $result['tool_result']['tool']);
      $this->assertSame($dry_run, $result['tool_result']['dry_run']);
    }
  }

  public static function itemRepairRequestProvider(): array {
    return [
      ['Repair the canonical item definition for Blackmail Ledger.', FALSE, ['ledger']],
      ['Apply it', FALSE, [], 'blocked'],
      ['Continue', TRUE, [], 'blocked'],
      ["Next step\nResume the saved work: strip the undefined property from the Resonance Sample and Blackmail Ledger asset references.\nAssistant connected to storyline builder GM tools (42).\nCheck again", FALSE, [], 'transcript_recheck'],
    ];
  }

  /**
   * @dataProvider questSourceHarnessProvider
   */
  public function testQuestSourceRecordingThroughHarness(string $utterance, bool $queue, bool $executes, bool $stale = FALSE, bool $lookup = FALSE): void {
    $hash = str_repeat('a', 64);
    $arguments = [
      'expected_revision' => $stale ? 6 : 7,
      'quest_id' => 'quest-1',
      'version' => '1.0.0',
      'observed_source_hash' => $hash,
    ];
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(['draft_id' => 'draft-1', 'revision' => 7]);
    $drafts->method('validateDraft')->willReturn(['valid' => TRUE, 'errors' => [], 'warnings' => []]);
    $drafts->expects($executes ? $this->once() : $this->never())
      ->method('recordDraftQuestSource')
      ->with('draft-1', $arguments['expected_revision'], 'quest-1', '1.0.0', $hash)
      ->willReturn(['quest_id' => 'quest-1', 'version' => '1.0.0', 'source_hash' => $hash]);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1', 'editing', $drafts, $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $tools = [
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\RecordStorylineQuestSourceTool(),
    ];
    if ($lookup) {
      $lookup_tool = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class);
      $lookup_tool->method('definition')->willReturn(new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition(
        'inspect_storyline_quest_references',
        \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::FAMILY_CONTEXT,
        'Inspect quest references.', FALSE, 'test',
      ));
      $lookup_tool->expects($this->once())->method('execute')->willReturn(['source_hash' => $hash]);
      $tools[] = $lookup_tool;
    }
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry($tools, [], NULL);
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn(['draft' => ['draft_id' => 'draft-1', 'revision' => 7]]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);
    $parser = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser::class);
    $task = ['tool_name' => 'record_storyline_quest_source', 'arguments' => $arguments, 'reasoning' => 'Record the observed source.'];
    $selected = $queue
      ? ['type' => 'task_queue', 'tasks' => [$task], 'reasoning' => 'Record the source.']
      : ['type' => 'tool_call'] + $task;
    if ($lookup) {
      $selected['authorizes_changes'] = TRUE;
      $parser->method('parse')->willReturnOnConsecutiveCalls(
        ['type' => 'tool_call', 'tool_name' => 'inspect_storyline_quest_references', 'arguments' => [], 'reasoning' => 'Inspect.'],
        $selected,
      );
    }
    else {
      $parser->method('parse')->willReturn($selected);
    }
    $harness = new EditorGmHarnessService([$surface], $parser);
    $result = $harness->handle('storyline_builder', 'draft-1', [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'storyline_builder', 'draft_id' => 'draft-1'],
      'intent' => ['type' => 'natural_language', 'utterance' => $utterance],
      'options' => ['dry_run' => FALSE],
    ]);
    if ($executes) {
      $this->assertSame($hash, $result['tool_result']['quest_source_capture']['source_hash']);
    }
    elseif ($queue || $lookup) {
      $this->assertTrue($result['tool_result']['dry_run']);
    }
    else {
      $this->assertStringContainsString('No changes were made', $result['tool_result']['assistant_response']);
    }
  }

  public static function questSourceHarnessProvider(): array {
    return [
      'explicit request' => ['Record the inspected quest source.', FALSE, TRUE],
      'explicit queued request' => ['Record the inspected quest source.', TRUE, TRUE],
      'stale queued revision' => ['Record the inspected quest source.', TRUE, TRUE, TRUE],
      'read-only request' => ['Show me the quest source.', FALSE, FALSE],
      'orphan approval queue' => ['Apply it', TRUE, FALSE],
      'negated queue' => ['Do not record the quest source.', TRUE, FALSE],
      'explicit after lookup' => ['Record the inspected quest source.', FALSE, TRUE, FALSE, TRUE],
      'discussion after lookup cannot authorize' => ['What is the quest source?', FALSE, FALSE, FALSE, TRUE],
    ];
  }

  /**
   * @dataProvider invalidRoomSearchProvider
   */
  public function testRoomSearchRejectsInvalidInput(mixed $search): void {
    $suite = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorSuite\EditorSuiteService::class);
    $suite->expects($this->never())->method('rooms');
    $tool = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Suite\ListRoomsTool($suite);
    $this->expectExceptionMessage('argument_invalid:search');
    $tool->execute(['search' => $search], $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext::class));
  }

  public static function invalidRoomSearchProvider(): array {
    return ['wrong type' => [['invalid']], 'punctuation only' => ['@ &']];
  }

  /**
   * A lookup result informs the next action without touching real draft data.
   *
   * @dataProvider lookupContinuationProvider
   */
  public function testStorylineLookupContinuation(string $case): void {
    $definition = \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::class;
    $tool_interface = \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class;
    $lookup = $this->createMock($tool_interface);
    $lookup->method('definition')->willReturn((new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Suite\ListRoomsTool(
      $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorSuite\EditorSuiteService::class),
    ))->definition());
    $lookup->expects($case === 'cap' ? $this->exactly(5) : $this->once())->method('execute')->willReturn(['rooms' => [['id' => 'east-hall', 'name' => 'East Hall']]]);

    $operations = [['type' => 'set', 'path' => '/scene/room_id', 'value' => 'east-hall']];
    $plan = $this->createMock($tool_interface);
    $plan->method('definition')->willReturn(new $definition('plan_storyline_draft_operations', $definition::FAMILY_PLANNING, 'Plan a change.', FALSE, 'test'));
    $plan->expects(in_array($case, ['write', 'queue', 'dry-run', 'unauthorized', 'unauthorized-queue'], TRUE) ? $this->once() : $this->never())
      ->method('execute')->willReturn([
        'proposed_execution' => [
          'tool_name' => 'apply_storyline_draft_operations',
          'arguments' => ['expected_revision' => 7, 'operations' => $operations],
        ],
      ]);
    $apply = $this->createMock($tool_interface);
    $apply->method('definition')->willReturn(new $definition('apply_storyline_draft_operations', $definition::FAMILY_EXECUTION, 'Apply a change.', TRUE, 'test'));
    $apply->expects(in_array($case, ['write', 'queue'], TRUE) ? $this->once() : $this->never())
      ->method('execute')->with(['expected_revision' => 7, 'operations' => $operations], $this->anything())
      ->willReturn(['saved' => TRUE]);

    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$lookup, $plan, $apply], [], NULL);
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(['draft_id' => 'test-draft', 'revision' => 7]);
    $drafts->method('validateDraft')->willReturn(['valid' => TRUE, 'errors' => [], 'warnings' => []]);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'test-draft', 'editing', $drafts,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn(['draft' => ['draft_id' => 'test-draft', 'revision' => 7]]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);

    $parser = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser::class);
    $lookup_intent = ['type' => 'tool_call', 'tool_name' => 'list_rooms', 'arguments' => ['search' => 'East Hall'], 'reasoning' => 'Find the room.'];
    $calls = 0;
    $parser->method('parse')->willReturnCallback(function ($utterance, $snapshot) use (&$calls, $case, $lookup_intent, $operations) {
      if ($calls++ === 0 && $case === 'queue') {
        return ['type' => 'task_queue', 'tasks' => [$lookup_intent, [
          'tool_name' => 'plan_storyline_draft_operations',
          'arguments' => ['expected_revision' => 7, 'operations' => [['type' => 'set', 'path' => '/scene/room_id', 'value' => 'guessed-id']]],
          'reasoning' => 'A premature guess.',
        ]], 'reasoning' => 'Look up then assign.'];
      }
      if ($calls === 1) {
        return $lookup_intent;
      }
      $this->assertSame('east-hall', $snapshot['lookup_evidence'][0]['result']['rooms'][0]['id']);
      $this->assertStringContainsString('Which hall?', $snapshot['conversation_context']);
      return match ($case) {
        'write', 'queue', 'dry-run', 'unauthorized' => ['type' => 'tool_call', 'tool_name' => 'plan_storyline_draft_operations', 'arguments' => ['expected_revision' => 7, 'operations' => $operations], 'reasoning' => 'Assign the chosen room.', 'authorizes_changes' => $case !== 'unauthorized'],
        'unauthorized-queue' => ['type' => 'task_queue', 'tasks' => [['tool_name' => 'plan_storyline_draft_operations', 'arguments' => ['expected_revision' => 7, 'operations' => $operations], 'reasoning' => 'Preview.']], 'reasoning' => 'Preview.', 'authorizes_changes' => FALSE],
        'forbidden-queue' => ['type' => 'task_queue', 'tasks' => [['tool_name' => 'apply_storyline_draft_operations', 'arguments' => ['expected_revision' => 7, 'operations' => $operations], 'reasoning' => 'Bypass planning.']], 'reasoning' => 'Bypass planning.', 'authorizes_changes' => TRUE],
        'read' => ['type' => 'direct_response', 'focus' => 'discussion', 'reasoning' => 'Answer the lookup.'],
        'clarify' => ['type' => 'clarification', 'question' => 'Which room should be used?', 'options' => [], 'reasoning' => 'The choice is unresolved.'],
        'repeat' => $lookup_intent,
        'repeat-queue' => ['type' => 'task_queue', 'tasks' => [$lookup_intent, [
          'tool_name' => 'plan_storyline_draft_operations', 'arguments' => [], 'reasoning' => 'Premature.',
        ]], 'reasoning' => 'Repeat lookup.'],
        'cap' => ['type' => 'tool_call', 'tool_name' => 'list_rooms', 'arguments' => ['search' => 'alternative-' . $calls], 'reasoning' => 'Look again.'],
      };
    });
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->method('invokeModelDirect')->willReturn([
      'success' => TRUE,
      'tool_call' => ['name' => 'answer', 'arguments' => json_encode([
        'sections' => [['heading' => 'Result', 'body' => 'The lookup completed.']],
        'next_steps' => ['Continue authoring.'],
      ], JSON_THROW_ON_ERROR)],
    ]);
    $harness = new EditorGmHarnessService([$surface], $parser, $ai);
    $request = [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'storyline_builder', 'draft_id' => 'test-draft'],
      'intent' => ['type' => 'natural_language', 'utterance' => $case === 'read' ? 'Where is East Hall?' : 'East Hall'],
      'options' => ['dry_run' => $case === 'dry-run'],
    ];
    if (in_array($case, ['repeat', 'repeat-queue', 'cap'], TRUE)) {
      $this->expectExceptionMessage('storyline_gm_lookup_continuation_limit:list_rooms');
    }
    if ($case === 'forbidden-queue') {
      $this->expectExceptionMessage('storyline_gm_direct_mutation_tool_forbidden');
    }
    $result = $harness->handle('storyline_builder', 'test-draft', $request, ['conversation_context' => 'Which hall?']);
    $this->assertSame('list_rooms', $result['tool_calls'][0]['tool']);
    if (in_array($case, ['write', 'queue'], TRUE)) {
      $this->assertTrue($result['tool_result']['saved']);
      $this->assertSame('apply_storyline_draft_operations', end($result['tool_calls'])['tool']);
    }
    if (in_array($case, ['dry-run', 'unauthorized', 'unauthorized-queue'], TRUE)) {
      $this->assertTrue($result['tool_result']['would_mutate']);
    }
    if ($case === 'clarify') {
      $this->assertSame('Which room should be used?', $result['tool_result']['question']);
    }
  }

  public function testStorylinePlanMatchFailureReturnsValidationEnvelope(): void {
    $definition = \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::class;
    $tool_interface = \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class;
    $plan = $this->createMock($tool_interface);
    $plan->method('definition')->willReturn(new $definition(
      'plan_storyline_draft_operations',
      $definition::FAMILY_PLANNING,
      'Plan a change.',
      FALSE,
      'test',
    ));
    $plan->method('execute')->willThrowException(new \InvalidArgumentException('storyline_draft_operation_match_count_invalid:0:0'));

    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$plan], [], NULL);
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(['draft_id' => 'test-draft', 'revision' => 7]);
    $drafts->method('validateDraft')->willReturn(['valid' => TRUE, 'errors' => [], 'warnings' => []]);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'test-draft',
      'editing',
      $drafts,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn(['draft' => ['draft_id' => 'test-draft', 'revision' => 7]]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);

    $parser = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser::class);
    $parser->method('parse')->willReturn([
      'type' => 'tool_call',
      'tool_name' => 'plan_storyline_draft_operations',
      'arguments' => [
        'expected_revision' => 7,
        'operations' => [[
          'type' => 'patch',
          'path' => '/process_flow/objectives',
          'match' => ['field' => 'objective_id', 'value' => 'missing'],
          'value' => ['required' => '7'],
        ]],
      ],
      'reasoning' => 'Bind the objective to a task.',
      'authorizes_changes' => TRUE,
    ]);

    $harness = new EditorGmHarnessService([$surface], $parser);
    $result = $harness->handle('storyline_builder', 'test-draft', [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => [
        'tool_id' => 'storyline_builder',
        'draft_id' => 'test-draft',
        'scope' => ['storyline_request_mode' => 'mutation'],
      ],
      'intent' => ['type' => 'natural_language', 'utterance' => 'Bind this objective now.'],
      'options' => ['dry_run' => FALSE],
    ]);

    $this->assertSame('editor_validation_blocked', $result['route_family']);
    $this->assertSame('validation_blocked', $result['tool_result']['intent']);
    $this->assertSame('operation_match_not_unique', $result['tool_result']['findings'][0]['code'] ?? '');
    $this->assertStringContainsString('matched 0 rows', $result['tool_result']['findings'][0]['message'] ?? '');
  }

  public function testStorylinePublishValidationFailureReturnsStructuredEnvelope(): void {
    $definition = \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::class;
    $tool_interface = \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class;
    $findings = [[
      'severity' => 'error',
      'code' => 'linked_quest_pin_unavailable',
      'message' => "Linked quest 'task-captain-brief' is missing a pinned canonical quest version.",
      'entity_type' => 'quest',
      'entity_id' => 'task-captain-brief',
      'owner' => 'storyline_definition',
    ]];
    $publish = $this->createMock($tool_interface);
    $publish->method('definition')->willReturn(new $definition(
      'publish_storyline_draft',
      $definition::FAMILY_EXECUTION,
      'Publish the storyline.',
      TRUE,
      'test',
    ));
    $publish->method('execute')->willThrowException(
      new \Drupal\dungeoncrawler_content\Exception\StorylineDefinitionValidationException(
        "Storyline definition failed validation: Linked quest 'task-captain-brief' is missing a pinned canonical quest version.",
        $findings,
      ),
    );

    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$publish], [], NULL);
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(['draft_id' => 'test-draft', 'revision' => 7, 'status' => 'draft']);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'test-draft',
      'editing',
      $drafts,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn(['draft' => ['draft_id' => 'test-draft', 'revision' => 7]]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);

    $parser = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser::class);
    $parser->method('parse')->willReturn([
      'type' => 'tool_call',
      'tool_name' => 'publish_storyline_draft',
      'arguments' => ['expected_revision' => 7],
      'reasoning' => 'Publish the reviewed draft.',
      'authorizes_changes' => TRUE,
    ]);

    $harness = new EditorGmHarnessService([$surface], $parser);
    $result = $harness->handle('storyline_builder', 'test-draft', [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => [
        'tool_id' => 'storyline_builder',
        'draft_id' => 'test-draft',
        'scope' => ['storyline_request_mode' => 'mutation'],
      ],
      'intent' => ['type' => 'natural_language', 'utterance' => 'Publish the storyline now.'],
      'options' => ['dry_run' => FALSE],
    ]);

    $this->assertSame('editor_validation_blocked', $result['route_family']);
    $this->assertSame('validation_blocked', $result['tool_result']['intent']);
    $this->assertSame('publish_storyline_draft', $result['tool_result']['tool']);
    $this->assertSame($findings, $result['tool_result']['findings']);
    $this->assertCount(1, $result['tool_result']['next_steps']);
    $this->assertIsString($result['tool_result']['next_steps'][0]);
    $this->assertStringContainsString('No storyline or quest templates were published', $result['tool_result']['assistant_response']);
    $this->assertStringContainsString('linked quest templates', $result['tool_result']['next_steps'][0]);
  }

  public static function lookupContinuationProvider(): array {
    return [
      'choice applied' => ['write'],
      'queued guessed action is replanned' => ['queue'],
      'preview does not apply' => ['dry-run'],
      'unapproved action is only a preview' => ['unauthorized'],
      'unapproved queue is only a preview' => ['unauthorized-queue'],
      'queued direct mutation cannot bypass planning' => ['forbidden-queue'],
      'lookup only' => ['read'],
      'unresolved choice' => ['clarify'],
      'repeated lookup is stopped' => ['repeat'],
      'repeat in mixed queue is stopped' => ['repeat-queue'],
      'distinct lookups are bounded' => ['cap'],
    ];
  }

  /**
   * Lookup evidence and the author's choice reach the real intent parser.
   */
  public function testLookupEvidenceReachesIntentModel(): void {
    $lookup = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class);
    $lookup->method('definition')->willReturn(new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition(
      'list_rooms', 'context', 'Look up rooms.', FALSE, 'test',
    ));
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$lookup], [], NULL);
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->expects($this->once())->method('invokeModelDirect')->willReturnCallback(function ($prompt, $module, $operation, $metadata, $options) {
      $this->assertStringContainsString('"lookup_evidence"', $prompt);
      $this->assertStringContainsString('"room_id":"east-hall"', $prompt);
      $this->assertStringContainsString('Which hall?', $prompt);
      $this->assertStringContainsString('East Hall', $prompt);
      $this->assertStringContainsString('For a read-only request, answer without changing data.', $options['system_prompt']);
      return ['success' => TRUE, 'tool_call' => [
        'name' => 'direct_response',
        'arguments' => '{"focus":"discussion","reasoning":"Answer from the lookup."}',
      ]];
    });
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);
    $intent = $parser->parse('East Hall', [
      'draft' => ['draft_id' => 'test-draft', 'revision' => 7],
      'conversation_context' => 'Which hall?',
      'lookup_evidence' => [['tool' => 'list_rooms', 'result' => ['rooms' => [['room_id' => 'east-hall']]]]],
    ], $registry, 'Storyline Builder');
    $this->assertSame('direct_response', $intent['type']);
  }

  public function testFixedSearchClueUsesTheNativeObjectivePatchContract(): void {
    $planner = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineDraftOperationsTool();
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$planner], [], NULL);
    $patch = [
      'type' => 'patch',
      'path' => '/process_flow/objectives',
      'match' => ['field' => 'objective_id', 'value' => 'trace-route'],
      'value' => ['location' => 'street', 'search_narration' => 'Rats slip into the sewer.'],
    ];
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->expects($this->once())->method('invokeModelDirect')->willReturnCallback(function ($prompt, $module, $operation, $metadata, $options) use ($patch) {
      $this->assertStringContainsString('Quest content changes are draft operations, not remediation.', $options['system_prompt']);
      $this->assertStringContainsString('search_narration', $options['system_prompt']);
      return ['success' => TRUE, 'tool_call' => [
        'name' => 'plan_storyline_draft_operations',
        'arguments' => json_encode(['reasoning' => 'Patch the fixed clue.', 'expected_revision' => 7, 'operations' => [$patch]], JSON_THROW_ON_ERROR),
      ]];
    });
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);
    $intent = $parser->parse('Update the route objective: Search the street to reveal rats slipping into the sewer.', [
      'draft' => ['draft_id' => 'test-draft', 'revision' => 7],
    ], $registry, 'Storyline Builder');
    $this->assertSame('plan_storyline_draft_operations', $intent['tool_name']);
    $this->assertSame([$patch], $intent['arguments']['operations']);
  }

  /**
   * @dataProvider relationshipEndpointProvider
   */
  public function testOnlySavedIdsOrBatchReferencesCanLinkActorRelationships(bool $queued, bool $valid, string $kind = 'new'): void {
    $planner = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineDraftOperationsTool();
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$planner], [], NULL);
    $operations = [
      ['type' => 'append', 'path' => '/objects/actors/generation_specs', 'key' => 'recruit', 'value' => ['display_name' => 'Dorn Halvask', 'role' => 'npc']],
      ['type' => 'append', 'path' => '/objects/actors/relationships', 'value' => [
        'source_actor_id' => $kind !== 'new' ? 'dorn' : ($valid ? ['$draft_ref' => 'recruit.actor_id'] : 'dorn-halvask'),
        'target_actor_id' => 'eldric',
        'attitude' => 'indifferent',
        'bond' => 'acquaintance',
      ]],
    ];
    if ($kind === 'existing' && $valid) {
      $operations[1] = [
        'type' => 'patch',
        'path' => '/objects/actors/relationships',
        'match' => ['fields' => ['source_actor_id' => 'dorn', 'target_actor_id' => 'eldric']],
        'value' => ['notes' => 'Dorn trusts Eldric to keep the conversation private.'],
      ];
    }
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->expects($this->once())->method('invokeModelDirect')->willReturnCallback(static function () use ($queued, $operations): array {
      $name = 'plan_storyline_draft_operations';
      $arguments = ['expected_revision' => 7, 'operations' => $operations];
      return ['success' => TRUE, 'tool_call' => [
        'name' => $queued ? 'task_queue' : $name,
        'arguments' => json_encode(
          ['reasoning' => 'Add the recruit and link Eldric.'] + ($queued ? ['tasks' => [
            ['tool_name' => $name, 'reasoning' => 'Add a linked recruit.', 'arguments' => $arguments],
          ]] : $arguments),
          JSON_THROW_ON_ERROR,
        ),
      ]];
    });
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);
    if (!$valid) {
      $this->expectExceptionMessage('Value must be one of: "eldric", "dorn".');
    }
    $intent = $parser->parse('Add Dorn Halvask as a tavern acquaintance of Eldric.', [
      'draft' => ['draft_id' => 'test-draft', 'revision' => 7],
      'storyline' => ['objects' => ['actors' => [
        'generation_specs' => [['actor_id' => 'eldric'], ['actor_id' => 'dorn']],
        'relationships' => [['source_actor_id' => 'dorn', 'target_actor_id' => 'eldric']],
      ]]],
    ], $registry, 'Storyline Builder');
    $task = $queued ? $intent['tasks'][0] : $intent;
    $this->assertSame($operations, $task['arguments']['operations']);
  }

  public static function relationshipEndpointProvider(): array {
    return [
      [FALSE, TRUE], [FALSE, FALSE], [TRUE, TRUE], [TRUE, FALSE],
      [FALSE, TRUE, 'existing'], [TRUE, TRUE, 'existing'],
      [FALSE, TRUE, 'merge'], [TRUE, TRUE, 'merge'],
    ];
  }

  /**
   * @dataProvider remediationBatchApprovalProvider
   */
  public function testRemediationBatchApprovalUsesTheSavedPlan(string $case): void {
    $args = [
      'expected_revision' => $case === 'stale' ? 6 : 7,
      'operation_id' => 'preview-receipt',
      'definitions' => [['family' => 'item', 'definition_id' => 'field-notes']],
      'quests' => [['template_id' => 'route-report', 'action' => 'repair_storyline_references']],
      'operations' => [],
    ];
    $proposal = ['tool_name' => 'apply_storyline_remediation', 'arguments' => $args];
    $definition = \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::class;
    $tool_interface = \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class;
    $plan = $this->createMock($tool_interface);
    $plan->method('definition')->willReturn(new $definition('plan_storyline_remediation', $definition::FAMILY_PLANNING, 'Plan a change.', FALSE, 'test'));
    $plan->expects($case === 'approve' ? $this->once() : $this->never())->method('execute')->willReturn([
      'proposed_execution' => $proposal,
      'draft_changes' => [],
    ]);
    $apply = $this->createMock($tool_interface);
    $apply->method('definition')->willReturn(new $definition('apply_storyline_remediation', $definition::FAMILY_EXECUTION, 'Apply a change.', TRUE, 'test'));
    $apply->expects(in_array($case, ['approve', 'stale'], TRUE) ? $this->once() : $this->never())->method('execute')
      ->with($args, $this->anything())->willReturn(['definitions' => [], 'quests' => []]);
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$plan, $apply], [], NULL);
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $draft = ['draft_id' => 'test-draft', 'revision' => 7];
    $drafts->method('getDraft')->willReturn($draft);
    $drafts->method('validateDraft')->willReturn(['valid' => TRUE, 'errors' => [], 'warnings' => []]);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'test-draft', 'editing', $drafts,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn(['draft' => $draft, 'current_state' => []]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);
    $parser = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser::class);
    $parser->expects($case === 'approve' ? $this->once() : $this->never())->method('parse')->willReturn([
      'type' => 'tool_call', 'tool_name' => 'plan_storyline_remediation', 'reasoning' => 'Preview the batch.', 'arguments' => ['expected_revision' => 7],
    ]);
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->expects($case === 'approve' ? $this->once() : $this->never())->method('invokeModelDirect')->willReturnCallback(function ($prompt) {
      $this->assertStringContainsString('linked_quest_ids_to_realign', $prompt);
      $this->assertStringContainsString('route-report', $prompt);
      $this->assertStringNotContainsString('"quests"', $prompt);
      $this->assertStringNotContainsString('preview-receipt', $prompt);
      return ['success' => TRUE, 'tool_call' => ['name' => 'answer', 'arguments' => '{"sections":[{"heading":"Batch","body":"A new item and a quest reference correction."}]}']];
    });
    $harness = new EditorGmHarnessService([$surface], $parser, $ai);
    $request = [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'storyline_builder', 'draft_id' => 'test-draft'],
      'intent' => ['type' => 'natural_language', 'utterance' => 'What is in this batch?'],
    ];
    if ($case === 'approve') {
      $result = $harness->handle('storyline_builder', 'test-draft', $request);
      $this->assertTrue($result['tool_result']['requires_approval']);
      $this->assertSame(['Apply this remediation batch.'], $result['tool_result']['next_steps']);
      $proposal = $result['tool_result']['proposed_execution'];
    }
    elseif ($case === 'missing') {
      $this->expectExceptionMessage('No pending remediation batch.');
    }
    $request['intent']['utterance'] = 'Apply this remediation batch.';
    $request['options']['dry_run'] = $case === 'dry-run';
    $result = $harness->handle('storyline_builder', 'test-draft', $request, ['pending_storyline_remediation' => $case === 'missing' ? NULL : $proposal]);
    $this->assertSame('apply_storyline_remediation', $result['tool_calls'][0]['tool']);
    $this->assertSame($case === 'dry-run', !empty($result['tool_result']['dry_run']));
  }

  public static function remediationBatchApprovalProvider(): array {
    return [['approve'], ['stale'], ['missing'], ['dry-run']];
  }

  /**
   * @dataProvider draftEditApprovalProvider
   */
  public function testDraftEditApprovalReplaysTheExactPreview(string $reply, bool $approves, bool $stale = FALSE): void {
    $operations = [[
      'type' => 'patch',
      'path' => '/process_flow/conflicts',
      'match' => ['field' => 'conflict_id', 'value' => 'review'],
      'value' => ['status' => 'branching', 'resolved_scene_ids' => ['resolved'], 'open_thread_scene_ids' => ['deferred']],
    ]];
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $draft = ['draft_id' => 'draft-1', 'revision' => 7, 'status' => 'editing'];
    $drafts->method('getDraft')->willReturn($draft);
    $drafts->method('validateDraft')->willReturn(['valid' => TRUE, 'errors' => [], 'warnings' => []]);
    $drafts->expects($this->once())->method('planDraftOperations')->with('draft-1', 7, $operations)->willReturn(['has_changes' => TRUE, 'expected_revision' => 7]);
    $drafts->expects($approves ? $this->once() : $this->never())->method('applyDraftOperations')->with(
      'draft-1', $stale ? 6 : 7, $this->stringStartsWith('storyline-op-'), $operations,
    )->willReturn(['saved' => TRUE]);
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineDraftOperationsTool(),
      new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\ApplyStorylineDraftOperationsTool(),
    ], [], NULL);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1', 'editing', $drafts, $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn(['draft' => $draft]);
    $surface = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $surface->method('scope')->willReturn('draft');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn($registry);
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);
    $parser = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser::class);
    $parser->expects($approves ? $this->never() : $this->once())->method('parse')->willReturn([
      'type' => 'clarification', 'question' => 'What should I explain?', 'reasoning' => 'No approval.',
    ]);
    $harness = new EditorGmHarnessService([$surface], $parser);
    $request = [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'storyline_builder', 'draft_id' => 'draft-1'],
    ];
    $preview = $harness->handle('storyline_builder', 'draft-1', $request + ['intent' => [
      'type' => 'tool_call', 'tool_name' => 'plan_storyline_draft_operations',
      'arguments' => ['expected_revision' => 7, 'operations' => $operations, 'preview_only' => TRUE],
    ]]);
    $this->assertTrue($preview['tool_result']['requires_approval']);
    $this->assertSame(['plan_storyline_draft_operations'], array_column($preview['tool_calls'], 'tool'));
    $proposal = $preview['tool_result']['proposed_execution'];
    if ($stale) {
      $proposal['arguments']['expected_revision'] = 6;
    }
    $result = $harness->handle('storyline_builder', 'draft-1', $request + ['intent' => [
      'type' => 'natural_language', 'utterance' => $reply,
    ]], ['pending_storyline_draft_operations' => $proposal]);
    $this->assertSame($approves, $result['tool_result']['saved'] ?? FALSE);
    $this->assertSame($approves ? ['apply_storyline_draft_operations'] : ['clarification'], array_column($result['tool_calls'], 'tool'));
  }

  public static function draftEditApprovalProvider(): array {
    return [
      ['Apply it', TRUE],
      ['Continue.', TRUE],
      ['Yes, go ahead!', TRUE],
      ['Go ahead and apply it', TRUE],
      ['Please proceed with the proposed edit.', TRUE],
      ['Let’s carry on', TRUE],
      ['Save this change, please', TRUE],
      ['Continue?', FALSE],
      ['Do not continue', FALSE],
      ['Continue explaining the warning', FALSE],
      ['Continue', TRUE, TRUE],
    ];
  }

  /**
   * Continuations require an explicit authorization classification.
   *
   * @dataProvider lookupAuthorizationProvider
   */
  public function testLookupAuthorizationContract(array $arguments, bool $valid): void {
    $lookup = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class);
    $lookup->method('definition')->willReturn(new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition(
      'list_rooms', 'context', 'Look up rooms.', FALSE, 'test',
    ));
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$lookup], [], NULL);
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->method('invokeModelDirect')->willReturn(['success' => TRUE, 'tool_call' => [
      'name' => 'list_rooms',
      'arguments' => json_encode($arguments, JSON_THROW_ON_ERROR),
    ]]);
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);
    if (!$valid) {
      $this->expectExceptionMessage('editor_gm_intent_schema_invalid:list_rooms:');
    }
    $intent = $parser->parse('Where is East Hall?', [
      'draft' => ['draft_id' => 'test-draft', 'revision' => 7],
      'lookup_evidence' => [['tool' => 'list_rooms', 'result' => []]],
    ], $registry, 'Storyline Builder');
    $this->assertFalse($intent['authorizes_changes']);
    $this->assertSame([], $intent['arguments']);
  }

  /**
   * @dataProvider completedLookupProvider
   */
  public function testCompletedLookupIsNotOfferedAgain(string $lookup, array $result): void {
    $tools = [];
    foreach ([$lookup => 'context', 'list_rooms' => 'context', 'plan_storyline_draft_operations' => 'planning'] as $name => $family) {
      $tool = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class);
      $tool->method('definition')->willReturn(new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition(
        $name, $family, 'Test tool.', FALSE, 'test',
      ));
      $tools[] = $tool;
    }
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry($tools, [], NULL);
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->expects($this->exactly(2))->method('invokeModelDirect')->willReturnCallback(function ($prompt, $module, $operation, $metadata, $options) use ($lookup, $result) {
      $functions = array_column(array_column($options['tools'], 'function'), NULL, 'name');
      $continuation = str_contains($prompt, '"lookup_evidence"');
      $this->assertArrayHasKey('list_rooms', $functions);
      if (!$continuation) {
        $this->assertArrayHasKey($lookup, $functions);
        return ['success' => TRUE, 'tool_call' => ['name' => $lookup, 'arguments' => '{"reasoning":"Check the saved record."}']];
      }
      $this->assertStringContainsString(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $prompt);
      $this->assertStringNotContainsString("$lookup (context)", $prompt);
      $this->assertArrayNotHasKey($lookup, $functions);
      $this->assertStringNotContainsString($lookup, json_encode($functions['task_queue'], JSON_THROW_ON_ERROR));
      return ['success' => TRUE, 'tool_call' => ['name' => 'direct_response', 'arguments' => '{"focus":"discussion","reasoning":"Answer from the saved evidence."}']];
    });
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);
    $snapshot = ['draft' => ['draft_id' => 'test-draft', 'revision' => 7]];
    $request = 'Look up whether this record already exists.';

    $this->assertSame($lookup, $parser->parse($request, $snapshot, $registry, 'Storyline Builder')['tool_name']);
    $snapshot['lookup_evidence'] = [['tool' => $lookup, 'result' => $result]];
    $intent = $parser->parse($request, $snapshot, $registry, 'Storyline Builder');
    $this->assertSame('direct_response', $intent['type']);
  }

  public static function completedLookupProvider(): array {
    return [
      'institution' => ['find_existing_institutions', ['total' => 0, 'institutions' => []]],
      'character library' => ['find_library_characters', ['total' => 1, 'characters' => [['name' => 'Gribbles Rindsworth']]]],
      'existing incomplete sheet' => ['inspect_storyline_actor_sheets', ['actors' => [['character_id' => 5841, 'sheet_url' => '/characters/5841', 'ready' => FALSE]]]],
      'room draft snapshot' => ['load_draft_snapshot', ['draft_id' => 'room-draft', 'revision' => 4]],
    ];
  }

  public function testDistrictActorRequestDelegatesThroughCharacterEditor(): void {
    $tool = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\DelegateCharacterEditorTaskTool();
    $registry = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry([$tool], [], NULL);
    $ai = $this->createMock(\Drupal\ai_conversation\Service\AIApiService::class);
    $ai->expects($this->never())->method('invokeModelDirect');
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $parser = new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser($ai, $logger_factory);

    $intent = $parser->parse(
      'put a kobold in this district in the mud area. alone and crying',
      [
        'draft' => ['draft_id' => 'district-draft', 'revision' => 0],
        'dungeon' => ['placements' => [[
          'room_id' => 'district-ground',
          'room_name' => 'District Ground',
          'is_level_entrance' => TRUE,
        ]]],
      ],
      $registry,
      'District Editor',
    );

    $this->assertSame('delegate_character_editor_task', $intent['tool_name']);
    $this->assertSame('kobold', $intent['arguments']['ancestry']);
    $this->assertSame('district-ground', $intent['arguments']['room_id']);
    $this->assertTrue($intent['authorizes_changes']);
  }

  public static function lookupAuthorizationProvider(): array {
    return [
      'read only' => [['reasoning' => 'Read.', 'authorizes_changes' => FALSE], TRUE],
      'missing decision rejected' => [['reasoning' => 'Read.'], FALSE],
      'invalid decision rejected' => [['reasoning' => 'Read.', 'authorizes_changes' => 'yes'], FALSE],
    ];
  }

  public function testLookupLimitProducesAnActionableError(): void {
    $controller = (new \ReflectionClass(\Drupal\dungeoncrawler_content\Controller\EditorGmController::class))->newInstanceWithoutConstructor();
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $controller->setLoggerFactory($logger_factory);
    $response = (new \ReflectionMethod($controller, 'errorResponse'))->invoke(
      $controller, new \DomainException('storyline_gm_lookup_continuation_limit:list_rooms'),
    );
    $error = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['error'];
    $this->assertSame(422, $response->getStatusCode());
    $this->assertStringContainsString('No requested draft changes were saved.', $error['message']);
  }

  public function testQuestSourceErrorsRemainExplicitAndPlainLanguage(): void {
    $controller = (new \ReflectionClass(\Drupal\dungeoncrawler_content\Controller\EditorGmController::class))->newInstanceWithoutConstructor();
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $controller->setLoggerFactory($logger_factory);
    $error_response = new \ReflectionMethod($controller, 'errorResponse');
    foreach ([
      [new \DomainException('storyline_quest_source_revision_conflict:quest:1.0'), 422, 'changed since inspection'],
      [new \InvalidArgumentException('storyline_draft_quest_template_task_unknown:quest'), 400, 'not a task'],
      [new \DomainException('storyline_quest_record_owned_elsewhere:quest:owner'), 422, 'ownership does not match'],
      [new \OutOfBoundsException('quest_template_quarantined:quest'), 404, 'quarantined'],
      [new \LogicException('quest_quarantine_storage_unavailable:quest'), 500, 'administrator'],
      [new \OutOfBoundsException('storyline_quest_source_history_missing:quest:hash'), 404, 'exact quest source is unavailable'],
    ] as [$exception, $status, $message]) {
      $response = $error_response->invoke($controller, $exception);
      $error = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['error'];
      $this->assertSame($status, $response->getStatusCode());
      $this->assertStringContainsString($message, $error['message']);
      $this->assertStringNotContainsString('storyline_', $error['message']);
    }
  }

  /**
   * Object snapshot failures remain explicit without exposing internal codes.
   */
  public function testDefinitionSnapshotErrorsRemainExplicitAndPlainLanguage(): void {
    $controller = (new \ReflectionClass(EditorGmController::class))->newInstanceWithoutConstructor();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $controller->setLoggerFactory($logger_factory);
    $error_response = new \ReflectionMethod($controller, 'errorResponse');
    foreach ([
      [new \OutOfBoundsException('definition_quarantined:item:key'), 404, 'quarantined'],
      [new \LogicException('definition_quarantine_storage_unavailable:item:key'), 500, 'administrator'],
      [new \UnexpectedValueException('definition_snapshot_source_invalid:item:key'), 500, 'invalid stored data'],
      [new \RuntimeException('published_room_draft_payload_integrity_invalid:draft'), 500, 'saved room publication is inconsistent'],
      [new \RuntimeException('published_room_draft_identity_mismatch:draft'), 500, 'saved room publication is inconsistent'],
      [new \RuntimeException('published_room_payload_integrity_invalid:version'), 500, 'saved room publication is inconsistent'],
    ] as [$exception, $status, $message]) {
      $response = $error_response->invoke($controller, $exception);
      $error = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['error'];
      $this->assertSame($status, $response->getStatusCode());
      $this->assertStringContainsString($message, $error['message']);
      $this->assertStringNotContainsString('definition_', $error['message']);
    }
  }

  /**
   * @covers ::authorizesStorylineRemediation
   *
   * @dataProvider remediationAuthorizationProvider
   */
  public function testAuthorizesStorylineRemediation(string $utterance, bool $expected): void {
    $service = (new \ReflectionClass(EditorGmHarnessService::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'authorizesStorylineRemediation');
    $method->setAccessible(TRUE);

    $this->assertSame($expected, $method->invoke($service, $utterance));
  }

  /**
   * Approval phrasing that should or should not execute remediation.
   *
   * @return array<string, array{0:string,1:bool}>
   */
  public static function remediationAuthorizationProvider(): array {
    return [
      'explicit execute' => ['execute it', TRUE],
      'numbered do it' => ['1. do it.', TRUE],
      'run it now' => ['run it now', TRUE],
      'fix warnings phrase' => ['fix the warnings', TRUE],
      'requesting execution with conditional review' => [
        "I'm requesting execution. if you can't do it this time and this still isn't remediated, lets review what tool you think you are missing.",
        TRUE,
      ],
      'try again to get canonical item published' => [
        'Lets try again to get that canonical item published',
        TRUE,
      ],
      'persist staged journal definition' => [
        'Persist the staged field journal definition at revision 4 with its existing bindings and no unrelated writes, then revalidate',
        TRUE,
      ],
      'save to library confirmation' => [
        'Definately want it saved into the library. Save it to the library.',
        TRUE,
      ],
      'create canonical items request' => [
        'create canonical items for the storyline and save them to the canonical library',
        TRUE,
      ],
      'negated command' => ['do not execute it', FALSE],
      'review request only' => ['lets review what tool is missing', FALSE],
    ];
  }

  /**
   * Verifies PlanStorylineRemediationTool derives missing items from operations and explicit specs.
   */
  public function testPlanStorylineRemediationDerivesCanonicalItems(): void {
    $drafts = $this->createMock(\Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class);
    $definitions = $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class);

    $base_draft = [
      'draft_id' => 'draft-1',
      'revision' => 5,
      'status' => 'editing',
      'payload' => [
        'premise' => 'A relic is stolen from the Grand Lodge.',
        'player_hook' => 'Recover the relic before the ritual.',
        'objects' => [
          'items' => [
            'generation_specs' => [],
          ],
        ],
      ],
    ];
    $planned_payload = $base_draft['payload'];
    $planned_payload['objects']['items']['generation_specs'][] = [
      'item_id' => 'wayfinder_resonance_key',
      'purpose' => 'Unlocks the sealed vault beneath the lodge.',
      'acquisition' => 'Recovered from the courier.',
      'reward' => 'Grants access to the vault.',
    ];

    $drafts->method('getDraft')->willReturn($base_draft);
    $drafts->method('validateDraft')->willReturn([
      'valid' => TRUE,
      'errors' => [],
      'warnings' => [],
    ]);
    $drafts->expects($this->once())
      ->method('planDraftOperations')
      ->willReturn([
        'has_changes' => TRUE,
        'payload' => $planned_payload,
        'changes' => [['type' => 'append', 'path' => '/objects/items/generation_specs/0', 'after' => $planned_payload['objects']['items']['generation_specs'][0]]],
      ]);

    $definitions->method('catalogEntry')
      ->willReturnCallback(static fn(string $family, string $id): ?array => NULL);

    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1',
      'editing',
      $drafts,
      $definitions,
    );

    $tool = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineRemediationTool(
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService::class),
    );
    $result = $tool->execute([
      'expected_revision' => 5,
      'operations' => [
        [
          'op' => 'append',
          'path' => '/objects/items/generation_specs',
          'value' => $planned_payload['objects']['items']['generation_specs'][0],
        ],
      ],
      'definitions' => [
        [
          'family' => 'item',
          'definition_id' => 'ritual_ledger',
          'prompt' => 'Encrypted ledger detailing the smuggling routes.',
        ],
      ],
    ], $context);

    $this->assertTrue($result['has_changes']);
    $this->assertSame(2, $result['definition_count']);
    $this->assertSame('apply_storyline_remediation', $result['proposed_execution']['tool_name']);
    $planned_defs = $result['proposed_execution']['arguments']['definitions'];
    $this->assertSame('item', $planned_defs[0]['family']);
    $this->assertSame('wayfinder_resonance_key', $planned_defs[0]['definition_id']);
    $this->assertSame('item', $planned_defs[1]['family']);
    $this->assertSame('ritual_ledger', $planned_defs[1]['definition_id']);
  }

  /**
   * Routes only grounded approval, never questions or unrelated proposals.
   *
   * @dataProvider questReferenceRoutingProvider
   */
  public function testGroundedQuestReferenceRouting(string $utterance, string $conversation, bool $has_repairs, bool $executes): void {
    $parser = (new \ReflectionClass(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($parser, 'groundedQuestReferenceRepairIntent');
    $snapshot = [
      'draft' => ['revision' => 14],
      'authoring_workflow' => ['linked_quest_reference_repairs' => $has_repairs ? [['template_id' => 'original-watch-task']] : []],
      'conversation_context' => $conversation,
    ];
    $intent = $method->invoke($parser, $utterance, $snapshot);
    if (!$executes) {
      $this->assertNull($intent);
      return;
    }
    $this->assertSame('plan_storyline_remediation', $intent['tool_name']);
    $this->assertSame(['expected_revision' => 14, 'scope' => 'quest_storyline_references'], $intent['arguments']);
  }

  /**
   * Grounded authoring continuation and read-only boundaries.
   */
  public static function questReferenceRoutingProvider(): array {
    $proposal = "NEXT STEPS:\n1. Align the linked quest's storyline references with this draft.";
    return [
      'apply proposed correction' => ['Apply it', $proposal, TRUE, TRUE],
      'explicit correction' => ['Fix the quest references', '', TRUE, TRUE],
      'read only question' => ['What are my options?', $proposal, TRUE, FALSE],
      'negated correction' => ['Do not apply it', $proposal, TRUE, FALSE],
      'no available correction' => ['Apply it', $proposal, FALSE, FALSE],
      'no grounded target' => ['Apply it', '', TRUE, FALSE],
      'different latest proposal' => ['Apply it', $proposal . "\nNEXT STEPS:\n1. Rename the guide.", TRUE, FALSE],
      'warning discussion is not a proposal' => ['Apply it', "NEXT STEPS:\n1. Rename the guide.\nRESPONSE: The linked quest has stale storyline references.", TRUE, FALSE],
    ];
  }

  /**
   * Verifies describeToolCall emits human-readable tool call messages across surfaces.
   */
  public function testDescribeToolCallEmitsReadableActionDescriptions(): void {
    $service = (new \ReflectionClass(EditorGmHarnessService::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'describeToolCallMessage');
    $method->setAccessible(TRUE);

    $this->assertSame(
      'Now looking up canonical catalog (item)…',
      $method->invoke($service, 'list_canonical_catalog', ['family' => 'item']),
    );
    $this->assertSame(
      "Now generating canonical item definition 'ritual_ledger'…",
      $method->invoke($service, 'generate_canonical_definition', ['family' => 'item', 'definition_id' => 'ritual_ledger']),
    );
    $this->assertSame(
      'Now validating storyline draft…',
      $method->invoke($service, 'validate_storyline_draft', []),
    );
    $this->assertSame(
      'Now publishing storyline draft…',
      $method->invoke($service, 'publish_storyline_draft', []),
    );
  }

  /**
   * Verifies AgentHarnessManagementService execution profiles, compaction, and task queues.
   */
  public function testAgentHarnessManagementProfilesCompactionAndOrdering(): void {
    $manager = new \Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService();

    // 1. Execution profiles bound or disable thinking appropriately.
    $routing = $manager->resolveExecutionOptions(\Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService::PROFILE_INTENT_ROUTING);
    $this->assertSame('disabled', $routing['thinking']);
    $this->assertTrue($routing['json_object']);

    $creative = $manager->resolveExecutionOptions(\Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService::PROFILE_CREATIVE_REASONING);
    $this->assertSame('enabled', $creative['thinking']);
    $this->assertSame(1024, $creative['thinking_budget_tokens']);

    // 2. Context compaction strips duplicate canonical_template and heavy narrative_analysis graphs.
    $bloated = [
      'draft' => ['draft_id' => 'draft-1', 'revision' => 4],
      'storyline' => [
        'title' => 'Test',
        'canonical_template' => ['huge_duplicate' => str_repeat('x', 5000)],
      ],
      'narrative_analysis' => [
        'metrics' => ['scene_count' => 3],
        'timeline_svg' => str_repeat('svg', 1000),
      ],
      'validation_summary' => ['valid' => TRUE, 'error_count' => 0, 'warning_count' => 0],
    ];
    $compacted = $manager->compactContextForIntent($bloated, 'Storyline Builder');
    $this->assertArrayNotHasKey('canonical_template', $compacted['storyline']);
    $this->assertArrayNotHasKey('narrative_analysis', $compacted);
    $this->assertSame(['scene_count' => 3], $compacted['narrative_metrics']);

    // 3. Storyline draft operations are ordered by dependency tier (chapters/scenes before conflicts/branches).
    $unordered_ops = [
      ['op' => 'append', 'path' => '/process_flow/branch_choices', 'value' => ['branch_id' => 'b1']],
      ['op' => 'replace', 'path' => '/process_flow/conflicts/0/resolution_scene_id', 'value' => 'scene-2'],
      ['op' => 'append', 'path' => '/process_flow/chapters/0/scenes', 'value' => ['scene_id' => 'scene-2']],
    ];
    $ordered_ops = $manager->orderStorylineDraftOperations($unordered_ops);
    $this->assertSame('/process_flow/chapters/0/scenes', $ordered_ops[0]['path']);
    $this->assertSame('/process_flow/conflicts/0/resolution_scene_id', $ordered_ops[1]['path']);
    $this->assertSame('/process_flow/branch_choices', $ordered_ops[2]['path']);

    // 4. Multi-step task queue orders draft patches before canonical generation and publication.
    $unordered_tasks = [
      ['tool_name' => 'publish_storyline_draft', 'arguments' => ['expected_revision' => 4]],
      ['tool_name' => 'generate_canonical_definition', 'arguments' => ['family' => 'item', 'definition_id' => 'ledger']],
      ['tool_name' => 'apply_storyline_draft_operations', 'arguments' => ['expected_revision' => 4, 'operations' => $unordered_ops]],
    ];
    $ordered_tasks = $manager->orderTaskQueue($unordered_tasks);
    $this->assertSame('apply_storyline_draft_operations', $ordered_tasks[0]['tool_name']);
    $this->assertSame('generate_canonical_definition', $ordered_tasks[1]['tool_name']);
    $this->assertSame('publish_storyline_draft', $ordered_tasks[2]['tool_name']);

    // 5. Deterministic mutation synthesis produces an immediate summary without a second LLM call.
    $summary = $manager->synthesizeDeterministicMutationResponse(
      'apply_storyline_draft_operations',
      [
        'result_revision' => 5,
        'reasoning' => 'Added scene-2 and resolved conflict ordering.',
        'changes' => [
          ['type' => 'added', 'path' => '/process_flow/chapters/0/scenes/1', 'after' => ['scene_id' => 'scene-2', 'title' => 'Aftermath']],
        ],
      ],
      [
        'draft' => ['revision' => 5],
        'validation_summary' => [
          'valid' => TRUE,
          'error_count' => 0,
          'warning_count' => 0,
        ],
      ],
      'Storyline Builder',
    );
    $this->assertNotNull($summary);
    $this->assertStringContainsString('Applied Draft Updates', $summary['answer']);
    $this->assertStringContainsString("Updated process_flow → chapters → 0 → scenes → 1 'Aftermath'", $summary['answer']);
    $this->assertStringContainsString('The active draft is at 0% completion with 0 validation error(s) and 0 warning(s).', $summary['answer']);
    $this->assertStringNotContainsString('Revision 5', $summary['answer']);

    $definition_summary = $manager->synthesizeDeterministicMutationResponse(
      'create_canonical_definition',
      [
        'family' => 'obstacle',
        'definition_id' => 'storm_glass_nest',
        'version' => '1.0.0',
        'created' => TRUE,
        'payload' => ['name' => 'Storm-Glass Nest'],
      ],
      [],
      'Room Editor',
    );
    $this->assertStringContainsString('Storm-Glass Nest created', $definition_summary['answer']);
    $this->assertStringContainsString('canonical obstacle catalog', $definition_summary['answer']);
    $publication_summary = $manager->synthesizeDeterministicMutationResponse(
      'publish_room_version',
      [
        'publication' => [
          'room_id' => 'wheelwright',
          'version' => '1.0.2',
          'rebased_from_version_id' => 'old-base',
        ],
      ],
      [],
      'Room Editor',
    );
    $this->assertStringContainsString('Room version 1.0.2 published', $publication_summary['answer']);
    $this->assertStringContainsString('safely fast-forwarded', $publication_summary['answer']);
    $restore_summary = $manager->synthesizeDeterministicMutationResponse(
      'apply_room_commands',
      ['receipts' => [[
        'command_type' => 'restore_published_base',
        'result_revision' => 3,
      ]]],
      [],
      'Room Editor',
    );
    $this->assertStringContainsString('Published room version restored', $restore_summary['answer']);

    // 6. Operation-to-profile mapping covers runtime, psychology, validation, and generation operations.
    $this->assertSame(
      \Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService::PROFILE_CLASSIFICATION_GATE,
      $manager->resolveProfileForOperation('npc_interjection_eval_single'),
    );
    $this->assertSame(
      \Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService::PROFILE_NPC_PSYCHOLOGY,
      $manager->resolveProfileForOperation('npc_inner_monologue'),
    );
    $this->assertSame(
      \Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService::PROFILE_SCHEMA_VALIDATION,
      $manager->resolveProfileForOperation('room_description_metadata_alignment'),
    );
    $this->assertSame(
      \Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService::PROFILE_NARRATION_BEAT,
      $manager->resolveProfileForOperation('ai_gm_room_entry'),
    );

    // 7. Unified describeToolCall formats runtime GM and Character Creation GM tools alongside Editor GM tools.
    $this->assertSame(
      'Now updating room state…',
      $manager->describeToolCallMessage('modify_room_state'),
    );
    $this->assertSame(
      'Now looking up campaign database records…',
      $manager->describeToolCallMessage('query_campaign_database'),
    );
    $this->assertSame(
      'Now resolving storyline branch decision…',
      $manager->describeToolCallMessage('resolve_storyline_branch'),
    );
  }

  /**
   * Verifies AgentHarnessRegistry registers and describes AgentHarnessInterface implementations.
   */
  public function testAgentHarnessRegistryDescribesRegisteredHarnesses(): void {
    $runtime = $this->createMock(\Drupal\dungeoncrawler_content\Service\GmActorRuntimeService::class);
    $tool_exec = $this->createMock(\Drupal\dungeoncrawler_content\Service\GmToolExecutionService::class);
    $tool_exec->method('listTools')->willReturn(['modify_room_state' => 'Modify room state.']);

    $gm_actor_harness = new \Drupal\dungeoncrawler_content\Service\GmActorHarnessService($runtime, $tool_exec);
    $registry = new \Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessRegistry([$gm_actor_harness]);

    $this->assertSame(['runtime_gm_actor'], $registry->agentIds());
    $this->assertSame($gm_actor_harness, $registry->get('runtime_gm_actor'));

    $all = $registry->describeAll();
    $this->assertSame('Runtime GM Actor Harness', $all['runtime_gm_actor']['label']);
    $this->assertSame('campaign_room', $all['runtime_gm_actor']['scope']);
    $this->assertSame('runtime_dialogue', $all['runtime_gm_actor']['default_execution_profile']);
  }

}


