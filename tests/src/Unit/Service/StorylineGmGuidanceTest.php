<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\ai_conversation\Service\AIApiService;
use Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmHarnessService;
use Drupal\dungeoncrawler_content\Service\EditorGm\CanonicalSiteTopologyContract;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmSurfaceInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineGmWorkService;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmContextAssembler;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineRemediationTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineDraftOperationsTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PublishStorylineQuestTemplatesTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\StorylineWorkTool;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests compact initial routing and single-action author guidance.
 *
 * @group dungeoncrawler_content
 */
class StorylineGmGuidanceTest extends UnitTestCase {

  public function testActorOptOutRemovesOnlyBlankUnreferencedPlaceholders(): void {
    $this->assertTrue(EditorGmIntentParser::isNoActorRequiredDirective('None, no actor is required for this storyline.'));
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(EditorGmIntentParser::class, 'storylineNoActorIntent');
    $snapshot = [
      'draft' => ['revision' => 25],
      'storyline' => [
        'process_flow' => [
          'narrative_architecture' => ['deferred_checks' => ['content_conflicts']],
        ],
        'objects' => [
          'actors' => ['generation_specs' => [[
            'actor_id' => 'actor-1',
            'contact_id' => 'contact-actor-1',
            'attitude' => 'indifferent',
            'chapter_id' => 'storyline-chapter',
          ]]],
        ],
      ],
    ];

    $intent = $method->invoke($parser, 'No actor required.', $snapshot);
    $this->assertSame('plan_storyline_draft_operations', $intent['tool_name']);
    $this->assertSame('remove', $intent['arguments']['operations'][0]['type']);
    $this->assertContains('content_actors', $intent['arguments']['operations'][1]['value']);

    $snapshot['storyline']['objects']['actors']['generation_specs'][0]['role'] = 'quest giver';
    $this->assertNull($method->invoke($parser, 'No actor required.', $snapshot));
  }

  public function testInstitutionBackgroundDirectiveRoutesToolCall(): void {
    foreach ([
      'None of these institutions affect the story.',
      'The institutions do not affect the storyline.',
      'The clans don’t affect the plot.',
      'These factions are only background worldbuilding.',
      'Mark these institutions as background worldbuilding.',
      'Treat the guilds as background lore only.',
    ] as $directive) {
      $this->assertTrue(EditorGmIntentParser::isInstitutionBackgroundDirective($directive), $directive);
    }
    foreach ([
      'Do these institutions affect the story?',
      'These institutions affect the story.',
      'Institutions are central to the plot.',
      'Preview marking these institutions as background.',
      'Do not change the institutions.',
    ] as $not_directive) {
      $this->assertFalse(EditorGmIntentParser::isInstitutionBackgroundDirective($not_directive), $not_directive);
    }

    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(EditorGmIntentParser::class, 'storylineInstitutionBackgroundIntent');
    $snapshot = [
      'draft' => ['revision' => 12],
      'storyline' => ['objects' => ['institutions' => [
        ['institution_id' => 'institution-watch'],
        ['institution_id' => 'institution-guild'],
      ]]],
    ];
    $intent = $method->invoke($parser, 'None of these institutions affect the story.', $snapshot);
    $this->assertSame('mark_storyline_institutions_background', $intent['tool_name']);
    $this->assertSame(12, $intent['arguments']['expected_revision']);
    $this->assertTrue($intent['arguments']['background']);
    $this->assertArrayNotHasKey('institution_ids', $intent['arguments']);

    $scoped = $method->invoke($parser, 'Mark institution_id: institution-watch as background.', $snapshot);
    $this->assertSame(['institution-watch'], $scoped['arguments']['institution_ids']);
    $this->assertNull($method->invoke($parser, 'None of these institutions affect the story.', ['draft' => ['revision' => 12], 'storyline' => ['objects' => ['institutions' => []]]]));
  }

  public function testDistrictTopologyGuidanceDoesNotRequireWalkingGateways(): void {
    $contract = CanonicalSiteTopologyContract::describe();
    $this->assertStringContainsString('does not by itself require a separate district', $contract['boundary_rule']);
    $guidance = implode(' ', $contract['separate_district_process']);
    $this->assertStringContainsString('Do not require a hub, gateway, or waypoint', $guidance);
    $this->assertStringContainsString('walks across their shared border', $guidance);
    $this->assertStringContainsString('quick-travel', $guidance);
    $this->assertStringContainsString('extend across district borders', implode(' ', $contract['cross_border_rule']));
  }

  public function testOwnerConflictAppearsInGmContextWithoutOfferingARepair(): void {
    $payload = ['storyline_id' => 'dependent', 'process_flow' => ['tasks' => [['task_id' => 'quest']]]];
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(['revision' => 1, 'payload' => $payload]);
    $drafts->method('latestDraftValidation')->willReturn([
      'valid' => FALSE,
      'errors' => ["Linked quest 'quest' has canonical storyline_template_id owned elsewhere."],
      'warnings' => [],
    ]);
    $drafts->method('latestDraftStatus')->willReturn([]);
    $quests = $this->createMock(CanonicalQuestTemplateService::class);
    $blocker = ['template_id' => 'quest', 'current_owner' => 'owner', 'requested_storyline' => 'dependent'];
    $quests->expects($this->exactly(2))->method('assessStorylineReferenceRepairs')
      ->with(['quest'], 'dependent')->willReturn(['repairs' => [], 'blocked' => [$blocker]]);
    $context = new StorylineBuilderGmToolContext('draft', 'default', $drafts, $this->createMock(CanonicalDefinitionService::class));
    $planner = new PlanStorylineRemediationTool($quests);
    $assembler = new StorylineBuilderGmContextAssembler(
      new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL),
      $this->createMock(EditorGmIntentParser::class),
      $planner,
      $this->createMock(StorylineGmWorkService::class),
    );
    $result = $assembler->assemble($context);
    $this->assertSame([], $result['authoring_workflow']['linked_quest_reference_repairs']);
    $this->assertSame([$blocker], $result['authoring_workflow']['linked_quest_reference_blockers']);
    $finalization = $result['authoring_workflow']['finalization']['instructions'];
    $this->assertStringContainsString('not an attested complete set of frozen linked objects', $finalization);
    $this->assertStringContainsString('completion percentage measures authoring', $finalization);
    $this->assertSame(1, $result['authoring_workflow']['next_step_contract']['maximum_active_questions']);
    $this->assertSame(
      StorylineGmWorkService::MAX_OPERATIONS,
      $result['authoring_workflow']['next_step_contract']['maximum_operations_per_checkpoint'],
    );
    $this->assertSame(
      StorylineGmWorkService::MAX_STEPS,
      $result['authoring_workflow']['next_step_contract']['maximum_checkpoints_per_plan'],
    );
    $plan = $planner->execute(['expected_revision' => 1, 'scope' => 'quest_storyline_references'], $context);
    $this->assertTrue($plan['blocked']);
    $this->assertFalse($plan['has_changes']);
    $this->assertStringContainsString('cannot claim or transfer ownership', $plan['message']);
  }

  public function testGmToolContextUsesRequestedValidationProfile(): void {
    $editing = ['profile' => 'editing', 'valid' => FALSE, 'errors' => ['editing error'], 'warnings' => []];
    $publication = ['profile' => 'publication', 'valid' => TRUE, 'errors' => [], 'warnings' => []];
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(['revision' => 5]);
    $drafts->expects($this->exactly(2))->method('latestDraftValidation')
      ->willReturnCallback(function (string $draft_id, int $revision, string $profile) use ($editing, $publication): ?array {
        $this->assertSame('draft', $draft_id);
        $this->assertSame(5, $revision);
        return $profile === 'editing' ? $editing : ($profile === 'publication' ? $publication : NULL);
      });
    $drafts->expects($this->once())->method('latestDraftStatus')
      ->with('draft', 5, 'editing')
      ->willReturn(['validation_stages' => [['stage' => 'schema', 'findings' => []]]]);
    $drafts->expects($this->never())->method('validateDraft');
    $drafts->expects($this->never())->method('rememberDraftValidation');
    $context = new StorylineBuilderGmToolContext('draft', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));

    $this->assertSame($editing, $context->validation());
    $this->assertSame($editing, $context->validation());
    $this->assertSame($publication, $context->validation('publication'));
    $this->assertSame(
      ['validation_stages' => [['stage' => 'schema', 'findings' => []]]],
      $context->status(),
    );
  }

  public function testPlacementGuidanceRequiresAnalysisAndGroundedPrompts(): void {
    $payload = ['storyline_id' => 'placement-test', 'process_flow' => ['tasks' => []]];
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(['revision' => 1, 'payload' => $payload]);
    $drafts->method('latestDraftValidation')->willReturn([
      'valid' => FALSE,
      'errors' => ["Objective 'objective-enter-blackroot-camp' has no location target."],
      'warnings' => [],
    ]);
    $drafts->method('latestDraftStatus')->willReturn([]);
    $quests = $this->createMock(CanonicalQuestTemplateService::class);
    $quests->method('assessStorylineReferenceRepairs')->willReturn(['repairs' => [], 'blocked' => []]);
    $context = new StorylineBuilderGmToolContext('draft', 'default', $drafts, $this->createMock(CanonicalDefinitionService::class));
    $planner = new PlanStorylineRemediationTool($quests);
    $assembler = new StorylineBuilderGmContextAssembler(
      new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL),
      $this->createMock(EditorGmIntentParser::class),
      $planner,
      $this->createMock(StorylineGmWorkService::class),
    );
    $result = $assembler->assemble($context);
    $warning_instructions = $result['authoring_workflow']['warning_resolution']['instructions'];
    $this->assertStringContainsString('analyze what is missing', $warning_instructions);
    $this->assertStringContainsString('available_districts, available_rooms, available_actors, available_items', $warning_instructions);
    $this->assertStringContainsString('deterministic repair in troubleshooting.suggested_operations', $warning_instructions);
    $this->assertStringContainsString('creating a new district, room, actor or item', $warning_instructions);
    $this->assertStringContainsString('marking the task non-spatial', $warning_instructions);
    $this->assertStringContainsString('Never guess an ID', $warning_instructions);
    $bounded_instructions = $result['authoring_workflow']['bounded_work']['instructions'];
    $this->assertStringContainsString('placement findings such as storyline_objective_placement_invalid and scene_location_missing have route draft_operation', $bounded_instructions);
    $this->assertStringContainsString('preferring a deterministic suggested_operations repair', $bounded_instructions);
    $this->assertStringContainsString('When the missing location, district, room, actor or item must be created or chosen, ask the author one question', $bounded_instructions);
  }

  public function testQuestRepairShortcutDoesNotIgnoreOwnershipBlockers(): void {
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $shortcut = new \ReflectionMethod(EditorGmIntentParser::class, 'groundedQuestReferenceRepairIntent');
    $snapshot = [
      'draft' => ['revision' => 1],
      'authoring_workflow' => [
        'linked_quest_reference_repairs' => [['template_id' => 'safe']],
        'linked_quest_reference_blockers' => [['template_id' => 'owned-elsewhere']],
      ],
    ];
    $this->assertNull($shortcut->invoke($parser, 'fix the quest references', $snapshot));
    $snapshot['authoring_workflow']['linked_quest_reference_blockers'] = [];
    $this->assertSame('plan_storyline_remediation', $shortcut->invoke($parser, 'fix the quest references', $snapshot)['tool_name']);
  }

  public function testQuestOwnerConflictExplanationIsPlainLanguage(): void {
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $format = new \ReflectionMethod(EditorGmHarnessService::class, 'describeQuestOwnershipBlockers');
    $this->assertSame(
      'No changes were planned. Quest "one" belongs to storyline "owner". Quest "two" has no established owner. Quest "three" has conflicting ownership records that need investigation. Reference repair cannot claim or transfer ownership.',
      $format->invoke($harness, [
        ['template_id' => 'one', 'current_owner' => 'owner'],
        ['template_id' => 'two', 'current_owner' => ''],
        ['template_id' => 'three', 'current_owner' => 'owner', 'reason' => 'owner_record_mismatch'],
      ]),
    );
  }

  public function testBlockedRemediationIsReportedInsteadOfNoChangesFound(): void {
    $definition = \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::class;
    $tool = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class);
    $tool->method('definition')->willReturn(new $definition('plan_storyline_remediation', $definition::FAMILY_PLANNING, 'Plan repairs.', FALSE, 'test'));
    $tool->method('execute')->willReturn([
      'has_changes' => FALSE,
      'blocked' => TRUE,
      'ownership_conflicts' => [['template_id' => 'quest', 'current_owner' => 'owner']],
    ]);
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(['revision' => 1]);
    $drafts->method('validateDraft')->willReturn(['valid' => FALSE, 'errors' => [], 'warnings' => []]);
    $context = new StorylineBuilderGmToolContext('draft', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));
    $assembler = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmContextAssemblerInterface::class);
    $assembler->method('assemble')->willReturn(['draft' => ['revision' => 1]]);
    $surface = $this->createMock(EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('validationProfiles')->willReturn(['editing']);
    $surface->method('registry')->willReturn(new EditorGmToolRegistry([$tool], [], NULL));
    $surface->method('assembler')->willReturn($assembler);
    $surface->method('createContext')->willReturn($context);
    $harness = new EditorGmHarnessService([$surface], $this->createMock(EditorGmIntentParser::class));
    $result = $harness->handle('storyline_builder', 'draft', [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'storyline_builder', 'draft_id' => 'draft'],
      'intent' => ['type' => 'tool_call', 'tool_name' => 'plan_storyline_remediation', 'arguments' => ['expected_revision' => 1]],
    ]);
    $this->assertStringContainsString('Quest "quest" belongs to storyline "owner"', $result['tool_result']['assistant_response']);
    $this->assertStringNotContainsString('found no missing assets', $result['tool_result']['assistant_response']);
  }

  /**
   * Broad edits expose the compact planner before any full patch is generated.
   */
  public function testBroadRequestExposesOnlyWorkPlanner(): void {
    $intent = [
      'type' => 'tool_call',
      'tool_name' => 'plan_storyline_work',
      'arguments' => [
        'expected_revision' => 3,
        'steps' => [
        ['label' => 'Arrival fork', 'instruction' => 'Add one arrival alternative.'],
        ['label' => 'Shared destination', 'instruction' => 'Link scene outcomes to a shared destination.'],
        ],
      ],
      'reasoning' => 'Plan the forks as short units.',
    ];
    $parser = $this->parser($intent, function (string $prompt) {
      $tools = explode('## Supported command types', explode('## Registered toolset', $prompt)[1])[0];
      $this->assertStringContainsString('plan_storyline_work', $tools);
      $this->assertStringNotContainsString('plan_storyline_draft_operations', $tools);
    });
    $registry = new EditorGmToolRegistry([
      new PlanStorylineDraftOperationsTool(),
      new StorylineWorkTool($this->createMock(StorylineGmWorkService::class), FALSE),
    ], [], NULL);
    $result = $parser->parse('Add a fork at every scene and route each to one shared destination ending.', ['draft' => ['revision' => 3]], $registry, 'Storyline Builder');
    $this->assertSame('plan_storyline_work', $result['tool_name']);
  }

  /**
   * @dataProvider closingBeatPlans
   */
  public function testClosingBeatWorkPlanEnforcesTheNativeInstructionLimit(bool $oversized): void {
    $steps = [
      ['label' => 'Earn the signature', 'instruction' => 'Write the closing beat when the party meets the unwritten standard.'],
      ['label' => 'Publish the standard', 'instruction' => 'Write the closing beat when the party persuades Celia to state the standard.'],
      ['label' => 'Carry the disagreement forward', 'instruction' => 'Write the closing beat that earns the signature but leaves a deliberate open thread.'],
    ];
    if ($oversized) {
      $steps[1]['instruction'] = str_repeat('x', 571);
    }
    $parser = $this->parser([
      'type' => 'tool_call',
      'tool_name' => 'plan_storyline_work',
      'arguments' => ['expected_revision' => 35, 'steps' => $steps],
      'reasoning' => 'Keep each selected outcome in its own closing beat.',
    ], function (string $prompt, array $options): void {
      $tools = array_column(array_column($options['tools'], 'function'), NULL, 'name');
      $items = $tools['plan_storyline_work']['parameters']['properties']['steps']['items'];
      $this->assertSame(StorylineGmWorkService::MAX_INSTRUCTION_LENGTH, $items['properties']['instruction']['maxLength']);
      $this->assertStringContainsString('selects all of them', $options['system_prompt']);
    });
    if ($oversized) {
      $this->expectException(\DomainException::class);
      $this->expectExceptionMessage('editor_gm_intent_schema_invalid:plan_storyline_work:/steps/1/instruction');
    }
    $result = $parser->parse('Write all three as separate closing beats.', ['draft' => ['revision' => 35]], new EditorGmToolRegistry([
      new PlanStorylineDraftOperationsTool(),
      new StorylineWorkTool($this->createMock(StorylineGmWorkService::class), FALSE),
    ], [], NULL), 'Storyline Builder');
    $this->assertSame($steps, $result['arguments']['steps']);
  }

  public static function closingBeatPlans(): array {
    return ['three bounded beats' => [FALSE], '571-character work unit' => [TRUE]];
  }

  /**
   * @dataProvider denouementPaths
   */
  public function testBoundedDenouementPatchRequiresTheDraftPath(string $path, bool $valid): void {
    $operation = ['type' => 'set', 'path' => $path, 'value' => 'Each outcome has a separate close.'];
    $parser = $this->parser([
      'type' => 'tool_call',
      'tool_name' => 'plan_storyline_draft_operations',
      'arguments' => ['expected_revision' => 42, 'operations' => [$operation]],
      'reasoning' => 'Align the shared denouement.',
    ], function (string $prompt, array $options): void {
      $this->assertStringContainsString('/process_flow/narrative_architecture/beats/denouement/', $options['system_prompt']);
    });
    if (!$valid) {
      $this->expectException(\DomainException::class);
      $this->expectExceptionMessage('editor_gm_intent_schema_invalid:plan_storyline_draft_operations:/operations/0/path');
    }
    $intent = $parser->parse('Align the denouement beat.', [
      'draft' => ['revision' => 42],
      'bounded_work_step' => ['current' => 8, 'total' => 8],
    ], new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL), 'Storyline Builder');
    $this->assertSame([$operation], $intent['arguments']['operations']);
  }

  public static function denouementPaths(): array {
    return [
      'saved draft path' => ['/process_flow/narrative_architecture/beats/denouement/new_equilibrium', TRUE],
      'rejected root from the paused job' => ['/narrative_architecture/beats/denouement/new_equilibrium', FALSE],
    ];
  }

  /**
   * Inner work cannot be hijacked by outer deterministic review routing.
   */
  public function testInnerUnitKeepsItsBoundedModeAndGrounding(): void {
    // The reply shape the model produced on 2026-11-17: the tool's own
    // arguments with the reasoning beside them, and no wrapper object.
    $intent = [
      'type' => 'tool_call',
      'tool_name' => 'plan_storyline_draft_operations',
      'arguments' => [
        'expected_revision' => 4,
        'operations' => [
          ['type' => 'set', 'path' => '/ending', 'value' => 'The lantern returns home.'],
        ],
      ],
      'reasoning' => 'Set the ending.',
    ];
    $parser = $this->parser($intent, function (string $prompt, array $options) {
      $this->assertStringContainsString('"bounded_work_step"', $prompt);
      $this->assertStringContainsString('ONE CHECKPOINTED STORYLINE WORK UNIT', $options['system_prompt']);
      $this->assertStringContainsString('Use operation type "patch" only for rows inside a schema-declared collection.', $options['system_prompt']);
      // A work unit may only produce one reply shape, for one tool.
      $this->assertSame(['plan_storyline_draft_operations'], array_column(array_column($options['tools'], 'function'), 'name'));
      $this->assertSame(['type' => 'function', 'function' => ['name' => 'plan_storyline_draft_operations']], $options['tool_choice']);
      $parameters = $options['tools'][0]['function']['parameters'];
      $this->assertSame(['reasoning', 'expected_revision', 'operations'], array_keys($parameters['properties']));
      $this->assertSame(['reasoning', 'expected_revision', 'operations'], $parameters['required']);
      $this->assertFalse($parameters['additionalProperties']);
    });
    $result = $parser->parse('review', [
      'draft' => ['revision' => 4],
      'bounded_work_step' => ['current' => 2, 'total' => 3],
    ], new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL), 'Storyline Builder');
    $this->assertSame('plan_storyline_draft_operations', $result['tool_name']);
    $this->assertSame(['expected_revision', 'operations'], array_keys($result['arguments']));
    $this->assertSame('Set the ending.', $result['reasoning']);
  }

  /**
   * Author-facing checkpoints resume without another model interpretation.
   */
  public function testResumeUsesGroundedCursor(): void {
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $result = $parser->parse('Resume saved work', [
      'authoring_workflow' => [
        'bounded_work' => [
          'active_work' => [
            'job_id' => 'verified-job',
            'expected_revision' => 9,
            'step' => 2,
          ],
        ],
      ],
    ], new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL), 'Storyline Builder');
    $this->assertSame('apply_storyline_work', $result['tool_name']);
    $this->assertSame(2, $result['arguments']['step']);
    $this->assertSame(9, $result['arguments']['expected_revision']);
    $this->assertSame('advance', $result['arguments']['action']);
    $apply_as_you_go = $parser->parse('Apply as you go', [
      'authoring_workflow' => [
        'bounded_work' => [
          'active_work' => [
            'job_id' => 'verified-job',
            'expected_revision' => 9,
            'step' => 2,
          ],
        ],
      ],
    ], new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL), 'Storyline Builder');
    $this->assertSame('advance', $apply_as_you_go['arguments']['action']);
    $this->assertSame('verified-job', $apply_as_you_go['arguments']['job_id']);
    $skip = $parser->parse('Skip this step of the saved work', [
      'authoring_workflow' => ['bounded_work' => ['active_work' => ['job_id' => 'verified-job', 'expected_revision' => 9, 'step' => 2]]],
    ], new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL), 'Storyline Builder');
    $this->assertSame('skip', $skip['arguments']['action']);
    $this->assertSame(2, $skip['arguments']['step']);
  }

  /**
   * Paused checkpoints are not auto-advanced by a generic "continue".
   */
  public function testPausedWorkRequiresExplicitResumeBeforeAdvance(): void {
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $parser = new EditorGmIntentParser(NULL, $logger);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('editor_gm_intent_parser_unavailable');
    $parser->parse('continue', [
      'draft' => ['revision' => 9],
      'validation_summary' => ['error_count' => 1, 'warning_count' => 0],
      'authoring_workflow' => ['bounded_work' => ['active_work' => [
        'job_id' => 'verified-job',
        'expected_revision' => 9,
        'step' => 2,
        'status' => 'paused',
      ]]],
    ], new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL), 'Storyline Builder');
  }

  /**
   * An intent carries no next step: the next step follows the work.
   */
  public function testIntentContractHasNoNextStep(): void {
    $parser = $this->parser([
      'type' => 'tool_call',
      'tool_name' => 'plan_storyline_draft_operations',
      'arguments' => ['expected_revision' => 4, 'operations' => [['type' => 'set', 'path' => '/ending', 'value' => 'Resolved.']]],
      'reasoning' => 'Set the ending.',
      'next_steps' => ['Write scenes.'],
    ], function (string $prompt, array $options): void {
      foreach (array_column($options['tools'], 'function') as $function) {
        $this->assertArrayNotHasKey('next_steps', $function['parameters']['properties'], $function['name']);
        $this->assertContains('reasoning', $function['parameters']['required'], $function['name']);
      }
    });
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('editor_gm_intent_schema_invalid:plan_storyline_draft_operations:/next_steps:');
    $parser->parse('Set ending', ['draft' => ['revision' => 4]], new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL), 'Storyline Builder');
  }

  /**
   * A clarification option is a name, a direction and a trade-off.
   */
  public function testClarificationOptionsCarryLabelDescriptionAndTradeoff(): void {
    $option = static fn(string $label): array => ['label' => $label, 'description' => 'Fold it into the road task.', 'tradeoff' => 'Fewer rows, more rewiring.'];
    $parser = $this->parser([
      'type' => 'clarification',
      'question' => 'Which task should be folded?',
      'options' => [$option('Ambush'), $option('Staging'), $option('Approach')],
      'reasoning' => 'Three tasks could be meant.',
    ], function (string $prompt, array $options): void {
      $functions = array_column(array_column($options['tools'], 'function'), NULL, 'name');
      $this->assertSame(['plan_storyline_draft_operations', 'submit_backlog_suggestion', 'task_queue', 'direct_response', 'clarification'], array_keys($functions));
      $this->assertSame('required', $options['tool_choice']);
      $this->assertTrue($functions['clarification']['strict']);
      $this->assertSame(
        ['label', 'description', 'tradeoff'],
        $functions['clarification']['parameters']['properties']['options']['items']['required'],
      );
      $this->assertStringNotContainsString('Response shapes', $options['system_prompt']);
    });
    $result = $parser->parse('Fold that task into the larger one', ['draft' => ['revision' => 4]], new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL), 'Storyline Builder');
    $this->assertSame('clarification', $result['type']);
    $this->assertSame(['label', 'description', 'tradeoff'], array_keys($result['options'][0]));
  }

  /**
   * An option with no trade-off is rejected, not repaired.
   */
  public function testClarificationOptionWithoutTradeoffIsRejected(): void {
    $parser = $this->parser([
      'type' => 'clarification',
      'question' => 'Which task should be folded?',
      'options' => [['label' => 'Ambush', 'description' => 'Fold it.']],
      'reasoning' => 'Three tasks could be meant.',
    ], static function (): void {});
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage("editor_gm_intent_schema_invalid:clarification:/options/0/tradeoff");
    $parser->parse('Fold that task into the larger one', ['draft' => ['revision' => 4]], new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL), 'Storyline Builder');
  }

  /**
   * A call to a function that was not offered is rejected, not mapped.
   */
  public function testRejectsFunctionOutsideTheContract(): void {
    $parser = $this->parser([
      'type' => 'tool_object',
      'tool_name' => 'plan_storyline_draft_operations',
      'arguments' => ['expected_revision' => 4, 'operations' => [['type' => 'set', 'path' => '/ending', 'value' => 'Resolved.']]],
      'reasoning' => 'Set the ending.',
    ], static function (): void {});
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('editor_gm_intent_function_not_offered:tool_object');
    $parser->parse('Set ending', ['draft' => ['revision' => 4]], new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL), 'Storyline Builder');
  }

  /**
   * A reply is checked against the schema it was generated from.
   *
   * @dataProvider repliesOutsideTheirSchema
   */
  public function testRejectsReplyOutsideItsSchema(array $intent, string $message): void {
    $parser = $this->parser($intent, static function (): void {});
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage($message);
    $parser->parse('Set ending', ['draft' => ['revision' => 4]], new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL), 'Storyline Builder');
  }

  /**
   * Each violation names the function, the place and the reason.
   */
  public static function repliesOutsideTheirSchema(): array {
    return [
      'focus outside the enum' => [
        ['type' => 'direct_response', 'focus' => 'direct_answer', 'reasoning' => 'x'],
        'editor_gm_intent_schema_invalid:direct_response:/focus:',
      ],
      'missing required field' => [
        ['type' => 'direct_response', 'focus' => 'status'],
        'editor_gm_intent_schema_invalid:direct_response:/reasoning:',
      ],
      'undeclared field' => [
        ['type' => 'direct_response', 'focus' => 'status', 'reasoning' => 'x', 'answer' => 'Here you go.'],
        'editor_gm_intent_schema_invalid:direct_response:/answer:',
      ],
      'tool not offered' => [
        ['type' => 'tool_call', 'tool_name' => 'publish_everything', 'arguments' => ['a' => 1], 'reasoning' => 'x'],
        'editor_gm_intent_function_not_offered:publish_everything',
      ],
      'tool argument of the wrong type' => [
        ['type' => 'tool_call', 'tool_name' => 'plan_storyline_draft_operations', 'arguments' => ['expected_revision' => '4', 'operations' => []], 'reasoning' => 'x'],
        'editor_gm_intent_schema_invalid:plan_storyline_draft_operations:/expected_revision:',
      ],
      'tool argument not declared' => [
        ['type' => 'tool_call', 'tool_name' => 'plan_storyline_draft_operations', 'arguments' => ['expected_revision' => 4, 'operations' => [], 'publish' => TRUE], 'reasoning' => 'x'],
        'editor_gm_intent_schema_invalid:plan_storyline_draft_operations:/publish:',
      ],
      'queued tool with an undeclared argument' => [
        ['type' => 'task_queue', 'reasoning' => 'x', 'tasks' => [[
          'tool_name' => 'plan_storyline_draft_operations', 'reasoning' => 'x',
          'arguments' => ['expected_revision' => 4, 'operations' => [], 'reasoning' => 'misplaced'],
        ]]],
        'editor_gm_intent_schema_invalid:task_queue:/tasks/0',
      ],
    ];
  }

  /**
   * A reply that is not a function call never becomes an intent.
   */
  public function testRejectsReplyThatIsNotAFunctionCall(): void {
    $ai = $this->createMock(AIApiService::class);
    $ai->method('invokeModelDirect')->willReturn(['success' => TRUE, 'response' => '{"type":"direct_response","focus":"status","reasoning":"x"}']);
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('editor_gm_intent_function_call_missing');
    (new EditorGmIntentParser($ai, $logger))->parse('Set ending', ['draft' => ['revision' => 4]], new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL), 'Storyline Builder');
  }

  /**
   * The final envelope enforces the same guidance contract for native tools.
   */
  public function testRejectsMultipleNextStepsAtFinalBoundary(): void {
    $harness = (new \ReflectionClass(EditorGmHarnessService::class))->newInstanceWithoutConstructor();
    $surface = $this->createMock(EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $envelope = new \ReflectionMethod($harness, 'envelope');
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('storyline_gm_next_step_must_be_single');
    $result = ['next_steps' => ['Write scenes.', 'Build actors.']];
    $envelope->invoke($harness, $surface, 'editor_management_response', [], $result, []);
  }

  /**
   * Saved-state guidance supersedes stale pre-save suggestions.
   */
  public function testSavedStateOwnsTheSingleNextAction(): void {
    $management = new AgentHarnessManagementService();
    $result = $management->synthesizeDeterministicMutationResponse('apply_storyline_draft_operations', [
      'next_steps' => ['Create the scene just saved.', 'Create six actors.'],
    ], [
      'current_state' => ['missing_content' => ['An ending', 'A cast']],
    ], 'Storyline Builder');
    $this->assertSame(['What should be added for "An ending"?'], $result['next_steps']);
    $running = $management->synthesizeDeterministicMutationResponse('apply_storyline_work', [
      'work_progress' => ['step' => 2, 'total_steps' => 5, 'status' => 'running'],
    ], [], 'Storyline Builder');
    $this->assertStringContainsString('2 of 5', $running['answer']);
    $this->assertSame(['Continue the saved authoring work.'], $running['next_steps']);
    $validation = $management->synthesizeDeterministicMutationResponse('apply_storyline_draft_operations', [], [
      'current_state' => ['error_count' => 2, 'warning_count' => 1],
      'validation_summary' => [
        'errors' => ['storyline_branch_target_scene_required'],
        'warnings' => ['storyline_optional_field_missing'],
        'stages' => [[
          'stage' => 'questline_progression',
          'route' => 'draft_operation',
          'errors' => ['storyline_branch_target_scene_required'],
          'warnings' => [],
        ]],
      ],
    ], 'Storyline Builder');
    $this->assertStringStartsWith('Validation finding: storyline_branch_target_scene_required', $validation['next_steps'][0]);
    $this->assertStringContainsString('Options: ask the GM to fix this finding now, skip to the next finding, or switch focus to warnings.', $validation['next_steps'][0]);
  }

  /**
   * Canonical-remediation findings are framed as publish actions, not draft edits.
   */
  public function testNextStepUsesRemediationWordingWhenOnlyRemediationErrorsExist(): void {
    $management = new AgentHarnessManagementService();
    $response = $management->synthesizeDeterministicMutationResponse('apply_storyline_draft_operations', [], [
      'current_state' => ['error_count' => 1, 'warning_count' => 0],
      'validation_summary' => [
        'errors' => ['objects.rooms.generation_specs[0]: declared district missing canonical contract'],
        'warnings' => [],
        'stages' => [[
          'stage' => 'authored_room_district_bindings',
          'route' => 'dungeon_editor',
          'errors' => ['objects.rooms.generation_specs[0]: declared district missing canonical contract'],
          'warnings' => [],
        ]],
      ],
    ], 'Storyline Builder');
    $this->assertStringContainsString('This needs a change in the District Editor, not a Storyline draft edit.', $response['next_steps'][0]);
  }

  public function testNextConflictWarningProposesAnAuthoredResolution(): void {
    $warning = "Conflict 'celia-test' remains unresolved at the end of the authored timeline.";
    $step = (new AgentHarnessManagementService())->storylineNextStepFromSavedState([
      'current_state' => ['accepted_warning_count' => 1, 'open_warning_count' => 1, 'first_open_warning' => $warning],
      'storyline' => ['process_flow' => ['conflicts' => [
        ['conflict_id' => 'celia-test', 'title' => "Celia's standards"],
      ]]],
      'validation_summary' => ['warnings' => ['Earlier accepted warning.', $warning], 'stages' => [[
        'warnings' => ['Earlier accepted warning.', $warning],
        'findings' => [[
          'severity' => 'warning',
          'code' => 'DCV_NARRATIVE_CONFLICT_UNRESOLVED',
          'message' => $warning,
          'entity_id' => 'celia-test',
        ]],
      ]]],
    ]);
    $this->assertCount(1, $step);
    $this->assertStringContainsString("Celia's standards", $step[0]);
    $this->assertStringContainsString('after the final escalation', $step[0]);
    $this->assertStringContainsString('intentional open thread', $step[0]);
    $this->assertStringNotContainsString('ask the GM', $step[0]);
  }

  public function testProposalOnlyRequestNeverEntersToolSelection(): void {
    $ai = $this->createMock(AIApiService::class);
    $ai->expects($this->never())->method('invokeModelDirect');
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $parser = new EditorGmIntentParser($ai, $logger_factory);
    $intent = $parser->parse(
      "How do we resolve Celia's warning? Do we need completion criteria? Don't fix it, but propose answers.",
      ['validation_summary' => ['warning_count' => 1]],
      new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL),
      'Storyline Builder',
    );
    $this->assertSame('direct_response', $intent['type']);
    $this->assertSame('validation_review', $intent['focus']);
  }

  public function testInstitutionLibraryResearchUsesLookupWithoutMutationMetadata(): void {
    $tool = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class);
    $tool->method('definition')->willReturn(new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition(
      'find_existing_institutions',
      'context',
      'Find institutions.',
      FALSE,
      'InstitutionLibraryService',
      [
        \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::argument('search', 'string', FALSE, 'Search text.'),
        \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::argument('domain', 'string', FALSE, 'Institution domain.'),
        \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::argument('limit', 'integer', FALSE, 'Result limit.'),
      ],
    ));
    $ai = $this->createMock(AIApiService::class);
    $ai->expects($this->never())->method('invokeModelDirect');
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $parser = new EditorGmIntentParser($ai, $logger);
    $result = $parser->parse(
      'Venture-Captain Celia Arvanxi is part of the town guard in the Absalom town district. Look through the institutional library to see what attachment makes sense.',
      [],
      new EditorGmToolRegistry([$tool], [], NULL),
      'Storyline Builder',
    );
    $this->assertSame('task_queue', $result['type']);
    $this->assertFalse($result['authorizes_changes']);
    $this->assertSame([
      ['search' => 'guard', 'domain' => 'organization', 'limit' => 25],
      ['search' => 'Absalom', 'domain' => 'place', 'limit' => 25],
    ], array_column($result['tasks'], 'arguments'));
  }

  public function testDirectResponseToleratesProviderAuthorizationCarryoverButIgnoresIt(): void {
    $parser = $this->parser([
      'type' => 'direct_response',
      'focus' => 'discussion',
      'reasoning' => 'Answer from evidence.',
      'authorizes_changes' => TRUE,
    ], static function (string $prompt, array $options): void {});
    $registry_tool = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class);
    $registry_tool->method('definition')->willReturn(new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition(
      'noop', 'context', 'No-op registry anchor.', FALSE, 'test',
    ));
    $result = $parser->parse(
      'What do you recommend?',
      ['draft' => ['revision' => 57]],
      new EditorGmToolRegistry([$registry_tool], [], NULL),
      'Storyline Builder',
    );
    $this->assertSame('direct_response', $result['type']);
    $this->assertFalse($result['authorizes_changes']);
  }

  public function testAcceptedQuestCreationOfferUsesOnlyMissingSavedTasks(): void {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $parser = new EditorGmIntentParser(NULL, $logger_factory);
    $registry = new EditorGmToolRegistry([new PublishStorylineQuestTemplatesTool()], [], NULL);
    $snapshot = [
      'draft' => ['revision' => 45],
      'storyline_offered_next_step' => 'Create the two canonical quest templates for the closing tasks.',
      'storyline' => ['process_flow' => ['tasks' => [
        ['task_id' => 'already-saved'],
        ['task_id' => 'earn-signature'],
        ['task_id' => 'write-standard'],
      ]]],
      'validation_summary' => ['warnings' => [
        "Linked quest 'earn-signature' is missing from canonical quest templates.",
        "Linked quest 'write-standard' is missing from canonical quest templates.",
        "Linked quest 'not-a-task' is missing from canonical quest templates.",
      ]],
    ];

    foreach (['Create two quest templates', 'Create the two canonical quest templates one at a time'] as $request) {
      $intent = $parser->parse($request, $snapshot, $registry, 'Storyline Builder');
      $this->assertSame('publish_storyline_quest_templates', $intent['tool_name']);
      $this->assertSame([
        'expected_revision' => 45,
        'task_ids' => ['earn-signature', 'write-standard'],
      ], $intent['arguments']);
    }

    $intent = $parser->parse("Propose quest templates, but don't save them.", $snapshot, $registry, 'Storyline Builder');
    $this->assertSame('direct_response', $intent['type']);

    $snapshot['validation_summary']['warnings'] = ["Linked quest 'write-standard' is missing from canonical quest templates."];
    $this->expectExceptionMessage('editor_gm_intent_parser_unavailable');
    $parser->parse('Create them', $snapshot, $registry, 'Storyline Builder');
  }

  /**
   * An actor without a character sheet is a deferable warning.
   */
  public function testActorWithoutSheetNamesTheSheetBuild(): void {
    $payload = ['objects' => ['actors' => ['generation_specs' => [
      ['actor_id' => 'scout', 'display_name' => 'Pikk Nettlefoot', 'role' => 'scout'],
    ]]]];
    $findings = \Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::actorSheetFindings($payload);
    $this->assertSame(['actor_sheet_missing'], array_column($findings, 'code'));

    $step = (new AgentHarnessManagementService())->storylineNextStepFromSavedState([
      'current_state' => ['error_count' => 1, 'warning_count' => 0],
      'validation_summary' => ['error_count' => 1, 'warning_count' => 0, 'stages' => [[
        'stage' => 'actor_character_sheets',
        'route' => 'actor_sheet_build',
        'errors' => array_column($findings, 'message'),
        'findings' => array_map(static fn(array $finding): array => $finding + [
          'route' => 'actor_sheet_build',
          'character_id' => 9663,
        ], $findings),
      ]]],
    ])[0];
    $this->assertStringContainsString('Pikk Nettlefoot', $step);
    $this->assertStringContainsString('character sheet', $step);
  }

  /**
   * A duplicate of a library actor is resolved before sheets are built.
   */
  public function testLibraryActorDuplicateComesBeforeTheSheetBuild(): void {
    $step = (new AgentHarnessManagementService())->storylineNextStepFromSavedState([
      'current_state' => ['missing_content' => ['Every actor has a current character sheet'], 'error_count' => 2],
      'validation_summary' => ['error_count' => 2, 'warning_count' => 0, 'stages' => [[
        'stage' => 'actor_character_sheets',
        'route' => 'actor_sheet_build',
        'findings' => [
          ['severity' => 'error', 'code' => 'actor_duplicates_library_actor', 'route' => 'draft_operation', 'message' => "Actor 'Celia' already exists in the library as 'tal-mission-handler'."],
          ['severity' => 'warning', 'code' => 'actor_sheet_missing', 'route' => 'actor_sheet_build', 'message' => "Actor 'Celia' has no character sheet."],
        ],
      ]]],
    ])[0];
    $this->assertStringContainsString("already exists in the library as 'tal-mission-handler'", $step);
    $this->assertStringContainsString('use the existing library actor', $step);
  }

  /**
   * A sheet is current only while the authored actor is unchanged.
   */
  public function testEditedActorMakesItsSheetOutdated(): void {
    $service = \Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::class;
    $spec = ['actor_id' => 'scout', 'display_name' => 'Pikk Nettlefoot', 'role' => 'scout', 'character_id' => 7, 'character_sheet_revision' => 2];
    $spec['character_sheet_spec_hash'] = $service::actorSpecHash($spec);
    $payload = static fn(array $actor): array => ['objects' => ['actors' => ['generation_specs' => [$actor]]]];

    $this->assertSame([], $service::actorSheetFindings($payload($spec)));
    $this->assertSame(
      ['actor_sheet_outdated'],
      array_column($service::actorSheetFindings($payload(['class' => 'shaman'] + $spec)), 'code'),
    );
  }

  /**
   * A task without an objective is a draft gap, stated in the author's terms.
   */
  public function testTaskWithoutObjectiveIsADraftFinding(): void {
    $management = new AgentHarnessManagementService();
    $step = $management->storylineNextStepFromSavedState([
      'current_state' => ['error_count' => 1, 'warning_count' => 0],
      'storyline' => ['process_flow' => ['tasks' => [
        ['task_id' => 'draft-12345678-1234-1234-1234-1234567890ab-task-cross-the-ford', 'goal_text' => 'Cross the flooded ford.'],
      ]]],
      'validation_summary' => ['error_count' => 1, 'stages' => [[
        'stage' => 'objective_control_chain',
        'route' => 'draft_operation',
        'errors' => ['raw one'],
        'findings' => [[
          'severity' => 'error', 'code' => 'quest_objective_missing', 'route' => 'draft_operation',
          'quest_id' => 'draft-12345678-1234-1234-1234-1234567890ab-task-cross-the-ford', 'message' => 'raw one',
        ]],
      ]]],
    ])[0];
    $this->assertSame('Validation finding: The task "Cross the flooded ford" has no objective, so the game cannot tell when it is done. Options: ask the GM to fix this finding now, skip to the next finding, or switch focus to warnings.', $step);
    AgentHarnessManagementService::assertStorylineNextSteps([$step]);
    StorylineAuthoringDraftService::assertNoIdAssignmentRequest($step);
  }

  /**
   * A finding's own route overrides its stage's, and draft fixes come first.
   */
  public function testActorAndTaskMetadataFindingsNameTheEditableWork(): void {
    $management = new AgentHarnessManagementService();
    $snapshot = [
      'current_state' => ['error_count' => 2, 'warning_count' => 0],
      'validation_summary' => [
        'error_count' => 2,
        'warning_count' => 0,
        'stages' => [[
          'stage' => 'actor_character_sheets',
          'route' => 'actor_sheet_build',
          'findings' => [[
            'severity' => 'error',
            'code' => 'storyline_actor_invalid',
            'route' => 'actor_sheet_build',
            'actor_id' => 'actor-1',
            'display_name' => 'Samantha',
            'character_id' => 9663,
            'message' => 'Actor sheet is incomplete.',
          ]],
        ], [
          'stage' => 'task_contracts',
          'route' => 'draft_operation',
          'findings' => [[
            'severity' => 'error',
            'code' => 'quest_metadata_default_used',
            'route' => 'draft_operation',
            'task_id' => 'task-available',
            'message' => 'Task task-available has no quest metadata.',
          ]],
        ]],
      ],
      'storyline' => ['process_flow' => ['tasks' => [[
        'task_id' => 'task-available',
        'goal' => ['text' => 'Talk to Samantha'],
      ]]]],
    ];
    $this->assertStringContainsString(
      'Samantha',
      $management->storylineNextStepFromSavedState($snapshot)[0],
    );
    $snapshot['validation_summary']['stages'][0]['findings'] = [];
    $snapshot['validation_summary']['stages'][0]['errors'] = [];
    $snapshot['validation_summary']['stages'][1]['route'] = 'draft_operation';
    $metadata_step = $management->storylineNextStepFromSavedState($snapshot)[0];
    $this->assertStringContainsString('Talk to Samantha', $metadata_step);
    $this->assertStringContainsString('quest type', $metadata_step);
    $this->assertStringContainsString('level range', $metadata_step);
    $this->assertStringContainsString('quest_defaults', $metadata_step);
  }

  public function testUnboundSceneFindingOffersDistrictAttachmentActions(): void {
    $management = new AgentHarnessManagementService();
    $snapshot = [
      'current_state' => [
        'error_count' => 1,
        'warning_count' => 0,
        'hierarchy' => [
          'dungeons' => [[
            'dungeon_id' => 'new-dungeon-9cbd13bb',
            'name' => 'Absalom Cartwright Row',
          ]],
        ],
      ],
      'validation_summary' => [
        'error_count' => 1,
        'warning_count' => 0,
        'stages' => [[
          'stage' => 'objective_control_chain',
          'route' => 'draft_operation',
          'errors' => ["Attach unbound scene 'opening-scene' to a district or room."],
          'findings' => [[
            'severity' => 'error',
            'code' => 'storyline_objective_placement_invalid',
            'route' => 'draft_operation',
            'scene_id' => 'opening-scene',
            'message' => "Attach unbound scene 'opening-scene' to a district or room.",
          ]],
        ]],
      ],
      'storyline' => ['process_flow' => ['scenes' => [
        ['scene_id' => 'opening-scene', 'title' => 'Opening Scene'],
      ]]],
    ];
    $this->assertSame(
      'Validation finding: Scene "Opening Scene" needs a district. Suggested existing districts: Absalom Cartwright Row. Next action: ask the GM to link the scene to the existing district, or open the World Editor to create a new one.',
      $management->storylineNextStepFromSavedState($snapshot)[0],
    );
  }

  public function testTriggerSourceFindingUsesChoiceAndObjectiveNames(): void {
    $management = new AgentHarnessManagementService();
    $snapshot = [
      'current_state' => ['error_count' => 1, 'warning_count' => 0],
      'validation_summary' => [
        'error_count' => 1,
        'stages' => [[
          'stage' => 'questline',
          'route' => 'draft_operation',
          'errors' => ["Branch choice 'internal-decision:internal-choice' on quest 'internal-task' is missing its trigger source_id."],
          'findings' => [[
            'severity' => 'error',
            'message' => "Branch choice 'internal-decision:internal-choice' on quest 'internal-task' is missing its trigger source_id.",
          ]],
        ]],
      ],
      'storyline' => [
        'process_flow' => [
          'branch_choices' => [[
            'decision_id' => 'internal-decision',
            'choice_id' => 'internal-choice',
            'source_task_id' => 'task-explore',
            'approach_id' => 'approach-push',
            'label' => 'Push into the wilderness',
          ]],
          'tasks' => [[
            'task_id' => 'task-explore',
            'goal' => ['text' => 'Explore the frontier.'],
            'approaches' => [[
              'approach_id' => 'approach-push',
              'objective_ids' => ['objective-arrive'],
            ]],
          ]],
          'objectives' => [[
            'objective_id' => 'objective-arrive',
            'description' => 'Visit District D9FFFF.',
          ]],
        ],
      ],
    ];

    $this->assertSame(
      'Validation finding: Choice "Push into the wilderness" is missing the objective that completes it. Next action: set its trigger source to objective "Visit District D9FFFF". Options: ask the GM to fix this finding now, skip to the next finding, or switch focus to warnings.',
      $management->storylineNextStepFromSavedState($snapshot)[0],
    );
  }

  public function testPlainLanguageTriggerSourceFindingResolvesChoiceAndObjectiveNames(): void {
    $management = new AgentHarnessManagementService();
    $snapshot = [
      'current_state' => ['error_count' => 1, 'warning_count' => 0],
      'validation_summary' => [
        'error_count' => 1,
        'stages' => [[
          'stage' => 'questline',
          'route' => 'draft_operation',
          'errors' => ['The choice "Push into the wilderness" waits on an objective result but has no objective set as its trigger. Choose the objective that completes it.'],
          'findings' => [[
            'severity' => 'error',
            'message' => 'The choice "Push into the wilderness" waits on an objective result but has no objective set as its trigger. Choose the objective that completes it.',
          ]],
        ]],
      ],
      'storyline' => [
        'process_flow' => [
          'branch_choices' => [[
            'decision_id' => 'internal-decision',
            'choice_id' => 'internal-choice',
            'source_task_id' => 'task-explore',
            'approach_id' => 'approach-push',
            'label' => 'Push into the wilderness',
          ]],
          'tasks' => [[
            'task_id' => 'task-explore',
            'goal' => ['text' => 'Explore the frontier.'],
            'approaches' => [[
              'approach_id' => 'approach-push',
              'objective_ids' => ['objective-arrive'],
            ]],
          ]],
          'objectives' => [[
            'objective_id' => 'objective-arrive',
            'description' => 'Visit District D9FFFF.',
          ]],
        ],
      ],
    ];

    $step = $management->storylineNextStepFromSavedState($snapshot)[0];
    $this->assertSame(
      'Validation finding: Choice "Push into the wilderness" is missing the objective that completes it. Next action: set its trigger source to objective "Visit District D9FFFF". Options: ask the GM to fix this finding now, skip to the next finding, or switch focus to warnings.',
      $step,
    );
    $this->assertStringNotContainsString('internal-decision', $step);
    $this->assertStringNotContainsString('internal-choice', $step);
  }

  public function testTriggerSourceFindingHasReadableFallbackWithoutIdentifiers(): void {
    $management = new AgentHarnessManagementService();
    $raw = "Branch choice 'draft-storyline-internal-decision:internal-choice' on quest 'internal-quest' is missing its trigger source_id.";
    $step = $management->storylineNextStepFromSavedState([
      'current_state' => ['error_count' => 1, 'warning_count' => 0],
      'validation_summary' => [
        'error_count' => 1,
        'stages' => [[
          'stage' => 'questline',
          'route' => 'draft_operation',
          'errors' => [$raw],
          'findings' => [[
            'severity' => 'error',
            'message' => $raw,
          ]],
        ]],
      ],
    ])[0];

    $this->assertSame(
      'Validation finding: A branching choice is missing the objective that should trigger it. Next action: ask the GM to set the choice trigger to the objective for that choice. Options: ask the GM to fix this finding now, skip to the next finding, or switch focus to warnings.',
      $step,
    );
    $this->assertStringNotContainsString('draft-storyline', $step);
    $this->assertStringNotContainsString('source_id', $step);
  }

  public function testObjectivePlacementFindingOffersDeterministicCopyWhenLocationIdExists(): void {
    $management = new AgentHarnessManagementService();
    $step = $management->storylineNextStepFromSavedState([
      'current_state' => ['error_count' => 1, 'warning_count' => 0],
      'validation_summary' => [
        'error_count' => 1,
        'stages' => [[
          'stage' => 'district_room_validation',
          'route' => 'draft_operation',
          'errors' => ["Objective 'objective-rock' has no location target."],
          'findings' => [[
            'severity' => 'error',
            'code' => 'storyline_objective_placement_invalid',
            'route' => 'draft_operation',
            'entity_id' => 'objective-rock',
            'task_id' => 'task-rock',
            'message' => "Objective 'objective-rock' has no location target.",
          ]],
        ]],
      ],
      'storyline' => [
        'process_flow' => [
          'objectives' => [[
            'objective_id' => 'objective-rock',
            'task_id' => 'task-rock',
            'type' => 'escort',
            'location_id' => 'room-one',
          ]],
        ],
      ],
    ]);
    $this->assertSame(
      'Validation finding: Objective "rock" has no location target, but it already names "room one" in another placement field. Copy "room one" into the missing location field and revalidate. Options: apply this deterministic placement fix, choose a different location, or skip this finding.',
      $step[0],
    );
  }

  public function testObjectivePlacementFindingPromptsForMissingLocationCandidates(): void {
    $management = new AgentHarnessManagementService();
    $snapshot = [
      'current_state' => ['error_count' => 1, 'warning_count' => 0],
      'validation_summary' => [
        'error_count' => 1,
        'stages' => [[
          'stage' => 'district_room_validation',
          'route' => 'draft_operation',
          'errors' => ["Objective 'objective-rock' has no location target."],
          'findings' => [[
            'severity' => 'error',
            'code' => 'storyline_objective_placement_invalid',
            'route' => 'draft_operation',
            'entity_id' => 'objective-rock',
            'task_id' => 'task-rock',
            'message' => "Objective 'objective-rock' has no location target.",
          ]],
        ]],
      ],
      'storyline' => [
        'process_flow' => [
          'objectives' => [[
            'objective_id' => 'objective-rock',
            'task_id' => 'task-rock',
            'type' => 'explore',
            'location' => '',
            'location_id' => '',
          ]],
        ],
        'objects' => [
          'rooms' => ['generation_specs' => [['room_id' => 'room-one', 'name' => 'Room One']]],
        ],
      ],
    ];
    $snapshot['current_state']['hierarchy'] = [
      'dungeons' => [['dungeon_id' => 'district-one', 'name' => 'District One']],
    ];
    $step = $management->storylineNextStepFromSavedState($snapshot);
    $this->assertStringContainsString('Objective "rock" has no location target.', $step[0]);
    $this->assertStringContainsString('Existing districts: District One.', $step[0]);
    $this->assertStringContainsString('Existing rooms: Room One.', $step[0]);
    $this->assertStringContainsString('Options: pick an existing room or district, create a new room or district, or skip this finding.', $step[0]);
  }

  public function testObjectivePlacementFindingPromptsForMissingActorAndItemTargets(): void {
    $management = new AgentHarnessManagementService();
    $snapshot = [
      'current_state' => ['error_count' => 1, 'warning_count' => 0],
      'validation_summary' => [
        'error_count' => 1,
        'stages' => [[
          'stage' => 'district_room_validation',
          'route' => 'draft_operation',
          'errors' => ["Objective 'objective-rock' has no actor target."],
          'findings' => [[
            'severity' => 'error',
            'code' => 'storyline_objective_placement_invalid',
            'route' => 'draft_operation',
            'entity_id' => 'objective-rock',
            'task_id' => 'task-rock',
            'message' => "Objective 'objective-rock' has no actor target.",
          ]],
        ]],
      ],
      'storyline' => [
        'process_flow' => ['objectives' => [[
          'objective_id' => 'objective-rock',
          'task_id' => 'task-rock',
          'type' => 'interact',
        ]]],
        'objects' => [
          'actors' => ['generation_specs' => [['actor_id' => 'actor-scout', 'display_name' => 'Blackroot Scout']]],
          'items' => ['generation_specs' => [['item_id' => 'item-rock', 'name' => 'Moon Rock']]],
        ],
      ],
    ];
    $actor = $management->storylineNextStepFromSavedState($snapshot)[0];
    $this->assertStringContainsString('Objective "rock" has no actor target.', $actor);
    $this->assertStringContainsString('Existing actors: Blackroot Scout.', $actor);
    $this->assertStringContainsString('Options: pick an existing actor, create a new actor, or skip this finding.', $actor);

    $snapshot['validation_summary']['stages'][0]['errors'] = ["Objective 'objective-rock' has no item target."];
    $snapshot['validation_summary']['stages'][0]['findings'][0]['message'] = "Objective 'objective-rock' has no item target.";
    $item = $management->storylineNextStepFromSavedState($snapshot)[0];
    $this->assertStringContainsString('Objective "rock" has no item target.', $item);
    $this->assertStringContainsString('Existing items: Moon Rock.', $item);
    $this->assertStringContainsString('Options: pick an existing item, create a new item, or skip this finding.', $item);
  }

  public function testFindingRouteOverridesStageRoute(): void {
    $management = new AgentHarnessManagementService();
    $publish = ['severity' => 'error', 'code' => 'needs_publication', 'route' => 'dungeon_editor', 'message' => 'A site is not published.'];
    $edit = ['severity' => 'error', 'code' => 'objective_unlinked', 'route' => 'draft_operation', 'objective_id' => 'objective-light-the-beacon', 'message' => 'raw two'];
    $snapshot = [
      'current_state' => ['error_count' => 2, 'warning_count' => 0],
      'validation_summary' => ['error_count' => 2, 'stages' => [[
        'stage' => 'objective_control_chain',
        'route' => 'draft_operation',
        'errors' => ['A site is not published.', 'raw two'],
        'findings' => [$publish, $edit],
      ]]],
    ];
    $this->assertSame(
      'Validation finding: The objective "light the beacon" is not attached to any task. Options: ask the GM to fix this finding now, skip to the next finding, or switch focus to warnings.',
      $management->storylineNextStepFromSavedState($snapshot)[0],
    );

    $snapshot['validation_summary']['stages'][0]['errors'] = ['A site is not published.'];
    $snapshot['validation_summary']['stages'][0]['findings'] = [$publish];
    $this->assertSame(
      'Validation finding: A site is not published. This needs a change in the District Editor, not a Storyline draft edit. Options: ask the GM to open the referenced site in the District Editor and address its validation, or continue story changes.',
      $management->storylineNextStepFromSavedState($snapshot)[0],
    );

    $snapshot['validation_summary']['stages'][0]['errors'] = ['District &quot;new-dungeon-9cbd13bb&quot; has changes.'];
    $snapshot['validation_summary']['stages'][0]['findings'] = [[
      'severity' => 'error',
      'code' => 'district_surface_not_published',
      'route' => 'dungeon_editor',
      'message' => 'District &quot;new-dungeon-9cbd13bb&quot; has changes.',
      'storyline_district_id' => 'new-dungeon-9cbd13bb',
    ]];
    $snapshot['validation_summary']['hierarchy'] = [
      'dungeons' => [[
        'dungeon_id' => 'new-dungeon-9cbd13bb',
        'name' => 'Absalom Cartwright Row',
      ]],
    ];
    $this->assertSame(
      'Validation finding: District "Absalom Cartwright Row" has unpublished or uncompiled campaign changes. Publish this draft to update its campaign surface. This needs a change in the District Editor, not a Storyline draft edit. Options: ask the GM to open the referenced site in the District Editor and address its validation, or continue story changes.',
      $management->storylineNextStepFromSavedState($snapshot)[0],
    );
  }

  /**
   * Paused work does not hide the next concrete validation finding.
   */
  public function testPausedWorkDoesNotOverrideValidationGuidance(): void {
    $management = new AgentHarnessManagementService();
    $step = $management->storylineNextStepFromSavedState([
      'authoring_workflow' => ['bounded_work' => ['active_work' => ['status' => 'paused']]],
      'current_state' => ['error_count' => 1],
      'validation_summary' => ['error_count' => 1, 'stages' => [[
        'stage' => 'objective_control_chain',
        'route' => 'draft_operation',
        'errors' => ['raw one'],
        'findings' => [[
          'severity' => 'error',
          'code' => 'objective_unlinked',
          'route' => 'draft_operation',
          'objective_id' => 'objective-light-the-beacon',
          'message' => 'raw one',
        ]],
      ]]],
    ])[0];
    $this->assertSame('The GM is auto-fixing quest objective linkage and revalidating now.', $step);
    $this->assertStringNotContainsString('Resume the saved authoring work', $step);
  }

  /**
   * Auto-remediable objective linkage errors are hidden from user worklists.
   */
  public function testObjectiveLinkageErrorsAreAutoRemediationNextStep(): void {
    $step = StorylineAuthoringDraftService::recommendNextAuthoringAction([
      'error_count' => 1,
      'validation_stages' => [[
        'stage' => 'objective_control_chain',
        'findings' => [[
          'severity' => 'error',
          'code' => 'objective_orphan_task',
          'message' => 'Objective "Pick up the first rock." is not referenced by any approach of quest "Pick up the first rock.".',
        ]],
      ]],
    ]);
    $this->assertSame(
      ['The GM is auto-fixing quest objective linkage and revalidating now.'],
      $step,
    );
  }

  /**
   * The cause of unreachable tasks is named before the tasks it strands.
   */
  public function testDroppedContinuationIsNamedBeforeItsSymptoms(): void {
    $management = new AgentHarnessManagementService();
    $step = $management->storylineNextStepFromSavedState([
      'current_state' => ['error_count' => 2],
      'storyline' => ['process_flow' => ['tasks' => [
        ['task_id' => 'answer-summons', 'goal_text' => 'Answer the summons.'],
        ['task_id' => 'meet-hunters', 'goal_text' => 'Meet the hunting party.'],
      ]]],
      'validation_summary' => ['error_count' => 2, 'stages' => [[
        'stage' => 'questline_progression',
        'route' => 'draft_operation',
        'errors' => ['raw cause', "Questline node 'meet-hunters' is unreachable from primary quest 'x'."],
        'findings' => [[
          'severity' => 'error', 'code' => 'continuation_replaced_by_choices', 'route' => 'draft_operation',
          'task_id' => 'answer-summons', 'dropped_task_ids' => ['meet-hunters'], 'message' => 'raw cause',
        ]],
      ]]],
    ])[0];
    $this->assertStringStartsWith('Validation finding: The task "Answer the summons" is meant to continue to "Meet the hunting party", but it has choices and none of them leads there', $step);
    StorylineAuthoringDraftService::assertNoIdAssignmentRequest($step);
  }

  /**
   * The model is sent each validation finding once, under its stage.
   */
  public function testIntentContextDoesNotRepeatValidationFindings(): void {
    $management = new AgentHarnessManagementService();
    $compact = $management->compactContextForIntent([
      'draft' => ['draft_id' => 'd'],
      'validation_summary' => [
        'error_count' => 1, 'warning_count' => 1,
        'errors' => ['An error.'], 'warnings' => ['A warning.'],
        'stages' => [['stage' => 'schema', 'route' => 'draft_operation', 'errors' => ['An error.'], 'warnings' => ['A warning.']]],
      ],
    ], 'Storyline Builder');
    $this->assertSame(['error_count', 'warning_count', 'stages'], array_keys($compact['validation_summary']));
    $this->assertSame(['An error.'], $compact['validation_summary']['stages'][0]['errors']);
  }

  /**
   * Findings are stated whole and without draft-internal ID prefixes.
   */
  public function testFindingTextIsNotTruncatedAndDropsDraftPrefixes(): void {
    $management = new AgentHarnessManagementService();
    $message = 'Questline progression cycle detected (draft-12345678-1234-1234-1234-1234567890ab-task-first -> draft-12345678-1234-1234-1234-1234567890ab-task-second -> draft-12345678-1234-1234-1234-1234567890ab-task-first). ' . str_repeat('Detail. ', 30) . 'End of finding.';
    $step = $management->storylineNextStepFromSavedState([
      'current_state' => ['error_count' => 1],
      'validation_summary' => ['error_count' => 1, 'stages' => [[
        'stage' => 'questline_progression', 'route' => 'draft_operation', 'errors' => [$message],
      ]]],
    ])[0];
    $this->assertStringContainsString('(first -> second -> first)', $step);
    $this->assertStringContainsString('End of finding. Options:', $step);
  }

  /**
   * Exhausted paused work now offers skip-or-stop guidance.
   */
  public function testPausedExhaustedWorkGuidanceOffersSkip(): void {
    $management = new AgentHarnessManagementService();
    $response = $management->synthesizeDeterministicMutationResponse('apply_storyline_work', [
      'work_progress' => [
        'step' => 1,
        'total_steps' => 3,
        'status' => 'paused',
        'failed_attempts' => 3,
        'max_failed_attempts' => 3,
        'failure' => ['label' => 'Fix links', 'error' => 'storyline_draft_schema_invalid'],
      ],
    ], [], 'Storyline Builder');
    $this->assertStringContainsString('Attempts are exhausted; skip this unit or stop saved work.', $response['answer']);
    $this->assertSame(['Skip this unit or stop the saved work.'], $response['next_steps']);
  }

  /**
   * Native status recommends one story action, not technical binding chores.
   */
  public function testNativeStatusOwnsHumanScaleGuidance(): void {
    $this->assertSame(['Who is the first story character?'], StorylineAuthoringDraftService::recommendNextAuthoringAction([
      'missing_content' => ['At least one actor binding', 'At least one district binding', 'At least one room placed in a district'],
    ]));
    foreach ([
      'At least one institution' => 'Which institution shapes this story?',
      'Every institution has a cast member' => 'Which cast member belongs to the next institution?',
      'Every new cast member is tied to an institution' => 'Which institution should this cast member belong to?',
    ] as $missing => $step) {
      $this->assertSame([$step], StorylineAuthoringDraftService::recommendNextAuthoringAction([
        'missing_content' => [$missing, 'Every actor has a current character sheet'],
        'error_count' => 3,
      ]));
    }
    $this->assertSame(['How should I address the next validation error shown in the worklist?'], StorylineAuthoringDraftService::recommendNextAuthoringAction([
      'error_count' => 28,
      'warning_count' => 10,
    ]));
    $this->assertSame([
      'Validation finding: The objective "pick up all seven rocks" is not attached to any task. Options: ask the GM to fix this finding now, skip to the next finding, or switch focus to warnings.',
    ], StorylineAuthoringDraftService::recommendNextAuthoringAction([
      'error_count' => 1,
      'findings' => [[
        'severity' => 'error',
        'message' => 'The objective "pick up all seven rocks" is not attached to any task.',
      ]],
    ]));
    $this->assertSame([
      'Validation warning: A cast member has no affiliation. Options: ask the GM to fix this warning, accept it under Review warnings, or continue story changes.',
    ], StorylineAuthoringDraftService::recommendNextAuthoringAction([
      'warning_count' => 1,
      'findings' => [[
        'severity' => 'warning',
        'message' => 'A cast member has no affiliation.',
      ]],
    ]));
  }

  public function testQuestionWorkflowUsesExistingMinimumContentList(): void {
    $this->assertSame(
      ['What is the central problem the heroes must solve?'],
      StorylineAuthoringDraftService::recommendNextAuthoringAction([
        'missing_content' => ['Description', 'Premise', 'Player hook'],
      ]),
    );
    $this->assertSame(
      ['What happens in this adventure? Answer in one short paragraph.'],
      StorylineAuthoringDraftService::recommendNextAuthoringAction([
        'missing_content' => ['Description', 'Player hook'],
      ]),
    );
  }

  public function testGenericGenerationCommandsAskTheSavedNextQuestion(): void {
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $snapshot = [
      'current_state' => ['missing_content' => ['Premise', 'Description']],
      'validation_summary' => ['error_count' => 2, 'warning_count' => 4],
      'authoring_workflow' => ['bounded_work' => ['active_work' => NULL]],
    ];
    $registry = new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL);
    foreach (['generate', 'start', 'continue', 'next question', 'next validation item'] as $utterance) {
      $intent = $parser->parse($utterance, $snapshot, $registry, 'Storyline Builder');
      $this->assertSame('direct_response', $intent['type']);
      $this->assertSame('status', $intent['focus']);
    }
  }

  public function testWorkThroughErrorsPhraseRoutesToValidationReview(): void {
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $intent = $parser->parse(
      "Let's work through the errors",
      [
        'validation_summary' => ['error_count' => 3, 'warning_count' => 2],
        'authoring_workflow' => ['bounded_work' => ['active_work' => NULL]],
      ],
      new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL),
      'Storyline Builder',
    );
    $this->assertSame('direct_response', $intent['type']);
    $this->assertSame('validation_review', $intent['focus']);
  }

  public function testFixDraftErrorsAndWarningsRoutesToRemediationPlan(): void {
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $tool = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class);
    $tool->method('definition')->willReturn(new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition(
      'plan_storyline_remediation',
      'planning',
      'Plan remediation.',
      FALSE,
      'test',
      [\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::argument('expected_revision', 'integer', TRUE, 'Expected revision.')],
    ));
    $intent = $parser->parse(
      "Lets get this draft errors and warnings fixed.",
      [
        'draft' => ['revision' => 42],
        'validation_summary' => ['error_count' => 3, 'warning_count' => 2],
        'authoring_workflow' => ['bounded_work' => ['active_work' => NULL]],
      ],
      new EditorGmToolRegistry([$tool], [], NULL),
      'Storyline Builder',
    );
    $this->assertSame('tool_call', $intent['type']);
    $this->assertSame('plan_storyline_remediation', $intent['tool_name']);
    $this->assertSame(['expected_revision' => 42], $intent['arguments']);
    $this->assertTrue($intent['authorizes_changes']);
  }

  public function testFocusOnFixingDraftRoutesToBoundedDraftWork(): void {
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $tool = $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface::class);
    $tool->method('definition')->willReturn(new \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition(
      'plan_storyline_work',
      'planning',
      'Plan bounded storyline work.',
      FALSE,
      'test',
      [
        \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::argument('expected_revision', 'integer', TRUE, 'Expected revision.'),
        \Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition::argument('steps', 'array', TRUE, 'Work steps.'),
      ],
    ));
    $intent = $parser->parse(
      'just focus on fixing the draft',
      [
        'draft' => ['revision' => 11],
        'validation_summary' => [
          'error_count' => 1,
          'warning_count' => 0,
          'stages' => [[
            'findings' => [[
              'severity' => 'error',
              'code' => 'objective_orphan_task',
            ]],
          ]],
        ],
        'authoring_workflow' => ['bounded_work' => ['active_work' => NULL]],
      ],
      new EditorGmToolRegistry([$tool], [], NULL),
      'Storyline Builder',
    );
    $this->assertSame('tool_call', $intent['type']);
    $this->assertSame('plan_storyline_work', $intent['tool_name']);
    $this->assertSame(11, $intent['arguments']['expected_revision']);
    $this->assertCount(3, $intent['arguments']['steps']);
    $this->assertTrue($intent['authorizes_changes']);
  }

  public function testDistrictQuestionRoutesToWorldEditorSelection(): void {
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $intent = $parser->parse(
      'Open the world map and select a district.',
      [
        'current_state' => ['missing_content' => ['At least one district binding']],
        'authoring_workflow' => ['bounded_work' => ['active_work' => NULL]],
      ],
      new EditorGmToolRegistry([new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Suite\RouteToEditorTool(
        $this->createMock(\Drupal\dungeoncrawler_content\Service\EditorSuite\EditorSuiteService::class),
      )], [], NULL),
      'Storyline Builder',
    );
    $this->assertSame('route_to_editor', $intent['tool_name']);
    $this->assertSame(['kind' => 'world', 'id' => ''], $intent['arguments']);
  }

  public function testCurrentDescriptionQuestionAppliesNaturalAnswer(): void {
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $snapshot = [
      'draft' => ['revision' => 3],
      'current_state' => ['missing_content' => ['Description', 'Player hook']],
      'authoring_workflow' => ['bounded_work' => ['active_work' => NULL]],
    ];
    $intent = $parser->parse(
      'Nothing happens in the adventure except the user gathering stones.',
      $snapshot,
      new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL),
      'Storyline Builder',
    );
    $this->assertSame('plan_storyline_draft_operations', $intent['tool_name']);
    $this->assertTrue($intent['answers_current_question']);
    $this->assertSame([
      [
        'type' => 'set',
        'path' => '/description',
        'value' => 'Nothing happens in the adventure except the user gathering stones.',
      ],
    ], $intent['arguments']['operations']);
    $this->assertSame(3, $intent['arguments']['expected_revision']);
  }

  public function testCurrentSceneQuestionCreatesAndLinksOpeningScene(): void {
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $snapshot = [
      'draft' => ['revision' => 7],
      'current_state' => ['missing_content' => ['At least one scene', 'At least one objective']],
      'storyline' => ['process_flow' => ['tasks' => [[
        'task_id' => 'available',
        'chapter_id' => 'storyline-chapter',
      ]]]],
      'authoring_workflow' => ['bounded_work' => ['active_work' => NULL]],
    ];
    $intent = $parser->parse(
      'They wander through the district and collect stones.',
      $snapshot,
      new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL),
      'Storyline Builder',
    );
    $this->assertSame('plan_storyline_draft_operations', $intent['tool_name']);
    $this->assertTrue($intent['answers_current_question']);
    $this->assertSame('append', $intent['arguments']['operations'][0]['type']);
    $this->assertSame(
      'They wander through the district and collect stones.',
      $intent['arguments']['operations'][0]['value']['summary'],
    );
    $this->assertSame(
      ['$draft_ref' => 'opening-scene.scene_id'],
      $intent['arguments']['operations'][1]['value']['scene_id'],
    );
  }

  public function testOptionalQuestionNamesTheElementAndDefersItDirectly(): void {
    $state = [
      'missing_content' => ['At least one branching decision', 'At least one district binding'],
      'checklist' => [[
        'id' => 'content_decisions',
        'label' => 'At least one branching decision',
        'complete' => FALSE,
        'deferred' => FALSE,
      ]],
    ];
    $this->assertSame(
      ['Would you like to add a branching decision, or defer that check because it does not fit this story?'],
      StorylineAuthoringDraftService::recommendNextAuthoringAction($state),
    );
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $intent = $parser->parse(
      'Defer it',
      [
        'draft' => ['revision' => 13],
        'current_state' => $state,
        'storyline' => ['process_flow' => ['narrative_architecture' => [
          'deferred_checks' => ['content_conflicts'],
        ]]],
        'authoring_workflow' => ['bounded_work' => ['active_work' => NULL]],
      ],
      new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL),
      'Storyline Builder',
    );
    $this->assertTrue($intent['answers_current_question']);
    $this->assertSame(
      ['content_conflicts', 'content_decisions'],
      $intent['arguments']['operations'][0]['value'],
    );
  }

  public function testInstitutionReferenceQuestionsCanBeDeferredDirectly(): void {
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    foreach ([
      [
        'id' => 'content_institution_seats',
        'label' => 'Every institution has a seat reference',
        'question' => 'Would you like to add a seat reference for the next institution, or defer that check because it does not fit this story?',
      ],
      [
        'id' => 'content_institution_leaders',
        'label' => 'Every institution has a leader reference',
        'question' => 'Would you like to add a leader reference for the next institution, or defer that check because it does not fit this story?',
      ],
    ] as $case) {
      $state = [
        'missing_content' => [$case['label'], 'At least one district binding'],
        'checklist' => [[
          'id' => $case['id'],
          'label' => $case['label'],
          'complete' => FALSE,
          'deferred' => FALSE,
        ]],
      ];
      $this->assertSame(
        [$case['question']],
        StorylineAuthoringDraftService::recommendNextAuthoringAction($state),
      );
      $intent = $parser->parse(
        'Defer it',
        [
          'draft' => ['revision' => 13],
          'current_state' => $state,
          'storyline' => ['process_flow' => ['narrative_architecture' => [
            'deferred_checks' => ['content_conflicts'],
          ]]],
          'authoring_workflow' => ['bounded_work' => ['active_work' => NULL]],
        ],
        new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL),
        'Storyline Builder',
      );
      $this->assertTrue($intent['answers_current_question']);
      $this->assertSame(
        ['content_conflicts', $case['id']],
        $intent['arguments']['operations'][0]['value'],
      );
    }
  }

  public function testCollectionObjectiveQuestionCreatesItemAndCountedObjective(): void {
    $parser = (new \ReflectionClass(EditorGmIntentParser::class))->newInstanceWithoutConstructor();
    $intent = $parser->parse(
      'All 7 rocks must be collected and held in inventory.',
      [
        'draft' => ['revision' => 8],
        'current_state' => ['missing_content' => ['At least one objective']],
        'storyline' => ['process_flow' => ['tasks' => [[
          'task_id' => 'available',
          'chapter_id' => 'storyline-chapter',
          'scene_id' => 'opening-scene',
        ]]]],
        'authoring_workflow' => ['bounded_work' => ['active_work' => NULL]],
      ],
      new EditorGmToolRegistry([new PlanStorylineDraftOperationsTool()], [], NULL),
      'Storyline Builder',
    );
    $this->assertTrue($intent['answers_current_question']);
    $this->assertSame('/objects/items/generation_specs', $intent['arguments']['operations'][0]['path']);
    $this->assertSame('collect', $intent['arguments']['operations'][1]['value']['type']);
    $this->assertSame('7', $intent['arguments']['operations'][1]['value']['required']);
    $this->assertSame(
      ['$draft_ref' => 'quest-collectible.item_id'],
      $intent['arguments']['operations'][1]['value']['item'],
    );
  }

  public function testGenericGenerationStatusResponseIsQuestionFocused(): void {
    $surface = $this->createMock(EditorGmSurfaceInterface::class);
    $surface->method('id')->willReturn('storyline_builder');
    $surface->method('label')->willReturn('Storyline Builder');
    $harness = new EditorGmHarnessService(
      [$surface],
      $this->createMock(EditorGmIntentParser::class),
    );
    $respond = new \ReflectionMethod(EditorGmHarnessService::class, 'respondFromManagementContext');
    $snapshot = [
      'draft' => ['revision' => 3],
      'current_state' => [
        'revision' => 3,
        'missing_content' => ['Premise', 'Description'],
        'next_steps' => ['What is the central problem the heroes must solve?'],
      ],
      'validation_summary' => ['error_count' => 2, 'warning_count' => 4, 'errors' => [], 'warnings' => []],
      'storyline' => [],
    ];

    $response = $respond->invoke(
      $harness,
      $surface,
      $snapshot,
      $snapshot['validation_summary'],
      'generate',
      'status',
      'Question workflow.',
    );
    $this->assertSame(
      ['What is the central problem the heroes must solve?'],
      $response['tool_result']['next_steps'],
    );
    $this->assertStringContainsString(
      "Current question\nWhat is the central problem the heroes must solve?",
      $response['tool_result']['assistant_response'],
    );
    $this->assertStringContainsString('2 error(s), and 4 warning(s)', $response['tool_result']['assistant_response']);
  }

  public function testDungeonOwnedStorylineFindingRoutesToDungeonEditor(): void {
    $management = new AgentHarnessManagementService();
    $message = 'Dungeon room placements overlap.';
    $step = $management->storylineNextStepFromSavedState([
      'current_state' => ['error_count' => 2],
      'validation_summary' => [
        'error_count' => 2,
        'stages' => [[
          'stage' => 'district_room_validation',
          'route' => 'dungeon_editor',
          'errors' => [$message, 'District "district-central" is not validation-clean.'],
          'findings' => [
            [
              'severity' => 'error',
              'code' => 'placement_overlap',
              'message' => $message,
              'route' => 'draft_command',
              'guidance_route' => 'dungeon_editor',
              'source_owner' => 'DungeonEditorService',
              'storyline_district_id' => 'district-central',
              'entity_type' => 'district',
              'entity_id' => 'district-central',
            ],
            [
              'severity' => 'error',
              'code' => 'storyline_district_invalid',
              'message' => 'District "district-central" is not validation-clean.',
              'route' => 'dungeon_editor',
              'entity_type' => 'district',
              'entity_id' => 'district-central',
            ],
          ],
        ]],
      ],
    ])[0];

    $this->assertStringContainsString('overlap on the map', $step);
    $this->assertStringContainsString('District Editor', $step);
    $this->assertStringContainsString('not a Storyline draft edit', $step);
  }

  /**
   * Invokes the real parser with a controlled model boundary.
   */
  private function parser(array $intent, callable $inspect): EditorGmIntentParser {
    $ai = $this->createMock(AIApiService::class);
    $ai->expects($this->once())->method('invokeModelDirect')->willReturnCallback(static function ($prompt, $module, $operation, $metadata, $options) use ($intent, $inspect) {
      $inspect($prompt, $options);
      // The model replies with one function call: its name is the reply
      // type and its arguments are the rest.
      // A tool is called as its own function, with its arguments beside
      // the reasoning.
      $name = $intent['type'] === 'tool_call' ? $intent['tool_name'] : $intent['type'];
      $arguments = json_encode((object) ($intent['type'] === 'tool_call'
        ? array_diff_key($intent, ['type' => TRUE, 'tool_name' => TRUE, 'arguments' => TRUE]) + $intent['arguments']
        : array_diff_key($intent, ['type' => TRUE])));
      return ['success' => TRUE, 'response' => $arguments, 'tool_call' => ['name' => $name, 'arguments' => $arguments]];
    });
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    return new EditorGmIntentParser($ai, $logger);
  }

}
