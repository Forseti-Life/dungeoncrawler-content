<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineValidationTroubleshootingGuide;
use Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the one-finding packet built from native validation.
 *
 * @group dungeoncrawler_content
 */
class StorylineValidationTroubleshootingGuideTest extends UnitTestCase {

  public function testScopesTargetLabelFindingToOneObjective(): void {
    $warning = '[DCV_OBJ_PLAYABILITY_MISSING_TARGET_LABEL] quest.follow_the_whispers.phase[0].objective[0]: target_label is required for meet/travel guidance objectives with canonical target refs.';
    $finding = [
      'severity' => 'warning',
      'code' => 'DCV_OBJ_PLAYABILITY_MISSING_TARGET_LABEL',
      'message' => $warning,
      'entity_id' => 'follow_the_whispers',
      'entity_type' => 'storyline_quest_objective',
      'phase_index' => 0,
      'objective_index' => 0,
      'field' => 'target_label',
    ];
    $packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => [
        'tasks' => [[
          'task_id' => 'follow_the_whispers',
          'chapter_id' => 'intro',
          'scene_id' => 'tavern',
          'goal_text' => 'Find a whisper lead.',
        ]],
        'objective_completion_criteria' => [[
          'objective_id' => 'gather-whisper-network',
          'task_id' => 'follow_the_whispers',
          'type' => 'interact',
          'target' => 'gribbles_rindsworth',
          'description' => 'Question Gribbles.',
        ], [
          'objective_id' => 'unrelated-objective',
          'task_id' => 'another-task',
        ]],
      ],
      'objects' => ['actors' => ['generation_specs' => [[
        'actor_id' => 'gribbles_rindsworth',
        'display_name' => 'Gribbles Rindsworth',
        'role' => 'fence',
      ]]]],
    ], [
      'stages' => [[
        'stage' => 'objective_playability',
        'route' => 'draft_operation',
        'warnings' => [$warning, 'Unrelated warning.'],
        'findings' => [$finding],
      ]],
    ], ['first_open_warning' => $warning]);

    $this->assertSame($warning, $packet['finding']['message']);
    $this->assertSame('gather-whisper-network', $packet['object']['id']);
    $this->assertSame(['field' => 'objective_id', 'value' => 'gather-whisper-network'], $packet['editable']['match']);
    $this->assertSame('Gribbles Rindsworth', $packet['suggested_values']['target_label']);
    $this->assertArrayNotHasKey('unrelated-objective', $packet);
    $this->assertNull($packet['user_question']);
    $this->assertSame('StorylineAuthoringDraftService', $packet['owner']);
    $this->assertFalse($packet['code_change_required']);
  }

  public function testUnregisteredFindingBecomesACodingHandoff(): void {
    $warning = '[DCV_NEW_RULE] object.example: the stored field cannot be represented.';
    $packet = StorylineValidationTroubleshootingGuide::packet([], [
      'stages' => [[
        'stage' => 'schema',
        'route' => 'draft_operation',
        'warnings' => [$warning],
        'findings' => [],
      ]],
    ], ['first_open_warning' => $warning]);

    $this->assertTrue($packet['code_change_required']);
    $this->assertSame('submit_backlog_suggestion', $packet['coding_handoff']['defect_tool']);
    $this->assertStringContainsString('Do not alter storyline data', $packet['coding_handoff']['scope']);
  }

  /**
   * Invalid reward guidance targets only the authored choice.
   */
  public function testInvalidChoiceRewardUsesNativeDraftTool(): void {
    $message = 'The choice has an invalid replacement reward.';
    $approach = ['visibility' => 'known', 'outcome_label' => 'Resolved', 'rewards' => ['gold' => 3, 'items' => []]];
    $finding = [
      'severity' => 'error',
      'code' => 'choice_approach_rewards_invalid',
      'entity_type' => 'storyline_choice',
      'choice_id' => 'negotiate',
      'decision_id' => 'decision',
      'task_id' => 'task',
      'message' => $message,
    ];
    $packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => ['branch_choices' => [
        ['decision_id' => 'decision', 'choice_id' => 'negotiate', 'approach' => $approach],
        ['decision_id' => 'other', 'choice_id' => 'other', 'approach' => ['visibility' => 'secret']],
      ]],
    ], [
      'stages' => [[
        'stage' => 'questline_progression',
        'errors' => [$message],
        'findings' => [$finding],
      ]],
    ], []);
    $this->assertFalse($packet['code_change_required']);
    $this->assertSame('plan_storyline_draft_operations', $packet['editable']['tool']);
    $this->assertSame(['fields' => ['decision_id' => 'decision', 'choice_id' => 'negotiate']], $packet['editable']['match']);
    $this->assertSame($approach, $packet['object']['current_approach']);
    $this->assertSame(['choice_approach_rewards_invalid'], $packet['verification_codes']);
    $this->assertStringContainsString('Preserve the rest of the approach', $packet['user_action']);
  }

  /**
   * Ambiguous choice identities must not select a repair target.
   */
  public function testInvalidChoiceRewardRejectsAmbiguousIdentity(): void {
    $choice = ['decision_id' => 'decision', 'choice_id' => 'choice', 'approach' => []];
    $finding = [
      'code' => 'choice_approach_rewards_invalid',
      'decision_id' => 'decision',
      'choice_id' => 'choice',
      'message' => 'Invalid reward.',
    ];
    $this->expectExceptionMessage('storyline_choice_reward_finding_identity_invalid');
    StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => ['branch_choices' => [$choice, $choice]],
    ], [
      'stages' => [['stage' => 'questline_progression', 'errors' => ['Invalid reward.'], 'findings' => [$finding]]],
    ], []);
  }

  /**
   * An unavailable dependency is a development blocker, not an author repair.
   */
  public function testDependencyCompositionBlockerDoesNotSuggestBypass(): void {
    $message = 'Pinned object composition is not available.';
    $packet = StorylineValidationTroubleshootingGuide::packet([], [
      'stages' => [[
        'stage' => 'storyline_dependencies',
        'errors' => [$message],
        'findings' => [[
          'code' => 'storyline_dependency_composition_unavailable',
          'message' => $message,
        ]],
      ]],
    ], []);
    $this->assertTrue($packet['code_change_required']);
    $this->assertSame('submit_backlog_suggestion', $packet['coding_handoff']['defect_tool']);
    $this->assertStringContainsString('do not remove or rewrite the dependency', $packet['coding_handoff']['scope']);
    $this->assertStringContainsString('cannot yet be published or used', $packet['user_action']);
    $this->assertArrayNotHasKey('editable', $packet);
  }

  public function testRuntimeMaterializationUsesActorProjectionWithoutPatchingDerivedFields(): void {
    $warning = "quest.whispers: DCV_ACTOR_RUNTIME_MATERIALIZATION_REQUIRED_FLAG contact 'gribbles' must set required_before_activation=true.";
    $packet = StorylineValidationTroubleshootingGuide::packet([
      'objects' => ['actors' => ['generation_specs' => [[
        'actor_id' => 'gribbles',
        'contact_id' => 'gribbles',
        'display_name' => 'Gribbles',
        'location_id' => 'tavern',
      ]]]],
    ], [
      'stages' => [[
        'stage' => 'entity_linkage',
        'route' => 'draft_operation',
        'warnings' => [$warning],
        'findings' => [[
          'severity' => 'warning',
          'code' => 'DCV_ACTOR_RUNTIME_MATERIALIZATION_REQUIRED_FLAG',
          'message' => $warning,
          'entity_type' => 'storyline_actor_materialization',
          'entity_id' => 'gribbles',
          'contact_id' => 'gribbles',
        ]],
      ]],
    ], ['first_open_warning' => $warning]);
    $this->assertTrue($packet['system_resolves']);
    $this->assertSame([], $packet['editable']);
    $this->assertSame('npc_template', $packet['derived_contract']['entity_type']);
    $this->assertSame('gribbles', $packet['derived_contract']['canonical_actor_id']);
    $this->assertFalse($packet['code_change_required']);
  }

  public function testActorHomeWarningUsesDraftAffiliationResolver(): void {
    $warning = '3 of 6 cast members lack a home: a kin group or a place: Celia.';
    $packet = StorylineValidationTroubleshootingGuide::packet([
      'objects' => [
        'actors' => ['generation_specs' => [[
          'actor_id' => 'celia',
          'display_name' => 'Celia',
          'location_id' => 'absalom',
        ]]],
        'institutions' => [[
          'institution_id' => 'absalom',
          'domain' => 'place',
          'name' => 'Absalom',
        ]],
      ],
    ], [
      'stages' => [[
        'stage' => 'actor_character_sheets',
        'route' => 'draft_operation',
        'warnings' => [$warning],
        'findings' => [[
          'severity' => 'warning',
          'code' => 'actor_home_missing',
          'message' => $warning,
          'entity_type' => 'storyline_actor_home',
          'entity_ids' => ['celia'],
          'actors' => [['actor_id' => 'celia', 'display_name' => 'Celia']],
        ]],
      ]],
    ], ['first_open_warning' => $warning]);
    $this->assertSame('storyline_actor_home', $packet['resolver']);
    $this->assertSame(['affiliations'], $packet['editable']['fields']);
    $this->assertFalse($packet['code_change_required']);
    $this->assertSame('Absalom', $packet['evidence']['available_institutions'][0]['name']);
  }

  public function testBlockingObjectiveErrorPrecedesWarningsAndProvidesAReplacement(): void {
    $error = "Objective 'collect_resonance_samples' has type 'interact' but sets 'item', which that type does not use. Use 'target'.";
    $warning = '[DCV_OBJ_PLAYABILITY_MISSING_TARGET_LABEL] quest.other.phase[0].objective[0]: missing label.';
    $packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => [
        'tasks' => [['task_id' => 'stabilize_arcane_resonance']],
        'objective_completion_criteria' => [[
          'objective_id' => 'collect_resonance_samples',
          'task_id' => 'stabilize_arcane_resonance',
          'type' => 'interact',
          'target' => 'scholar_npc',
          'item' => 'resonance_sample',
          'required' => '',
        ]],
      ],
    ], [
      'stages' => [[
        'stage' => 'objective_control_chain',
        'route' => 'draft_operation',
        'errors' => [$error],
        'warnings' => [],
        'findings' => [[
          'severity' => 'error',
          'code' => 'DCV_OBJECTIVE_TYPE_FIELD_CONFLICT',
          'message' => $error,
          'entity_type' => 'storyline_quest_objective',
          'entity_id' => 'stabilize_arcane_resonance',
          'objective_id' => 'collect_resonance_samples',
          'phase_index' => 0,
          'objective_index' => 0,
          'field' => 'item',
        ]],
      ], [
        'stage' => 'objective_playability',
        'route' => 'draft_operation',
        'errors' => [],
        'warnings' => [$warning],
        'findings' => [],
      ]],
    ], ['first_open_warning' => $warning]);

    $this->assertSame($error, $packet['finding']['message']);
    $this->assertSame('interact', $packet['replacement_value']['type']);
    $this->assertArrayNotHasKey('item', $packet['replacement_value']);
    $this->assertFalse($packet['code_change_required']);
  }

  public function testChapterMismatchPlansAllGroundedReferenceRepairs(): void {
    $error = "Questline primary quest 'follow_the_whispers' is anchored to chapter 'intro-mechanics', which does not match entry_point.primary_chapter_id 'introduction-to-game-mechanics-chapter'.";
    $packet = StorylineValidationTroubleshootingGuide::packet([
      'objects' => [
        'actors' => ['generation_specs' => [[
          'actor_id' => 'tavern_keeper',
          'chapter_id' => 'introduction-to-game-mechanics-chapter',
        ]]],
        'rooms' => ['generation_specs' => [[
          'room_id' => 'tavern_entrance',
          'chapter_id' => 'introduction-to-game-mechanics-chapter',
        ]]],
      ],
      'process_flow' => [
        'tasks' => [[
          'task_id' => 'follow_the_whispers',
          'chapter_id' => 'intro-mechanics',
        ]],
      ],
    ], [
      'stages' => [[
        'stage' => 'cross_references',
        'route' => 'canonical_definition',
        'warnings' => [
          "Contact 'tavern_keeper' references unknown chapter 'introduction-to-game-mechanics-chapter'.",
        ],
        'findings' => [[
          'severity' => 'warning',
          'code' => 'DCV_STORYLINE_CONTACT_CHAPTER_UNKNOWN',
          'message' => "Contact 'tavern_keeper' references unknown chapter 'introduction-to-game-mechanics-chapter'.",
          'entity_type' => 'storyline_contact',
          'entity_id' => 'tavern_keeper',
          'field' => 'chapter_id',
          'chapter_id' => 'introduction-to-game-mechanics-chapter',
        ]],
      ], [
        'stage' => 'questline_progression',
        'route' => 'draft_operation',
        'errors' => [$error],
        'findings' => [[
          'severity' => 'error',
          'code' => 'DCV_STORYLINE_PRIMARY_CHAPTER_MISMATCH',
          'message' => $error,
          'entity_type' => 'storyline_chapter_reference',
          'entity_id' => 'follow_the_whispers',
          'canonical_chapter_id' => 'intro-mechanics',
          'chapter_id' => 'introduction-to-game-mechanics-chapter',
        ]],
      ]],
    ], ['first_open_warning' => '']);

    $this->assertSame('storyline_chapter_reference', $packet['resolver']);
    $this->assertFalse($packet['code_change_required']);
    $this->assertSame('intro-mechanics', $packet['suggested_values']['chapter_id']);
    $this->assertSame([
      [
        'type' => 'set',
        'path' => '/objects/actors/generation_specs/0/chapter_id',
        'value' => 'intro-mechanics',
      ],
      [
        'type' => 'set',
        'path' => '/objects/rooms/generation_specs/0/chapter_id',
        'value' => 'intro-mechanics',
      ],
    ], $packet['suggested_operations']);
  }

  public function testMissingActorSheetUsesNativeBuildAuthority(): void {
    $warning = "Actor 'Eldric' has no character sheet linked to the storyline.";
    $finding = [
      'severity' => 'error',
      'code' => 'actor_sheet_missing',
      'message' => $warning,
      'actor_id' => 'tavern_keeper',
      'display_name' => 'Eldric',
    ];
    $packet = StorylineValidationTroubleshootingGuide::packet([], [
      'stages' => [[
        'stage' => 'actor_character_sheets',
        'route' => 'actor_sheet_build',
        'errors' => [$warning],
        'findings' => [$finding],
      ]],
    ], ['first_open_warning' => '']);

    $this->assertSame('storyline_actor_sheet', $packet['resolver']);
    $this->assertSame('build_storyline_actor_sheets', $packet['editable']['tool']);
    $this->assertSame(['tavern_keeper'], $packet['editable']['actor_ids']);
    $this->assertFalse($packet['code_change_required']);
    $this->assertSame([], $packet['coding_handoff']);
  }

  public function testSelfBrokerWarningSwitchesToDirectIntroduction(): void {
    $warning = 'Storyline entry_point.broker_id is required when introduction_path is brokered.';
    $packet = StorylineValidationTroubleshootingGuide::packet([
      'entry_actor_id' => 'npc_tavern_keeper',
      'objects' => [
        'actors' => [
          'generation_specs' => [[
            'actor_id' => 'npc_tavern_keeper',
            'role' => 'quest_giver',
            'display_name' => 'Eldric',
          ]],
        ],
      ],
    ], [
      'stages' => [[
        'stage' => 'cross_references',
        'route' => 'canonical_definition',
        'warnings' => [$warning],
        'findings' => [[
          'severity' => 'warning',
          'code' => 'DCV_STORYLINE_ENTRY_BROKER_REQUIRED',
          'message' => $warning,
          'entity_type' => 'storyline_entry_point',
          'entity_id' => 'entry_point',
          'field' => 'broker_id',
          'primary_quest_giver_id' => 'npc_tavern_keeper',
          'introduction_path' => 'brokered',
        ]],
      ]],
    ], ['first_open_warning' => $warning]);

    $this->assertSame('storyline_entry_broker', $packet['resolver']);
    $this->assertSame('direct', $packet['suggested_values']['entry_introduction_path']);
    $this->assertSame([
      ['type' => 'set', 'path' => '/entry_broker_id', 'value' => ''],
      ['type' => 'set', 'path' => '/entry_introduction_path', 'value' => 'direct'],
    ], $packet['suggested_operations']);
    $this->assertFalse($packet['code_change_required']);
  }

  public function testMissingCanonicalRoomRoutesToRoomEditor(): void {
    $warning = "[entity_type_contracts:room] asset_references[8] (cellar): referenced room is missing from canonical room templates.";
    $packet = StorylineValidationTroubleshootingGuide::packet([], [
      'stages' => [[
        'stage' => 'entity_type_contracts',
        'route' => 'canonical_definition',
        'warnings' => [$warning],
        'findings' => [[
          'severity' => 'warning',
          'code' => 'DCV_CANONICAL_ROOM_MISSING',
          'message' => $warning,
          'entity_type' => 'room',
          'entity_id' => 'cellar',
        ]],
      ]],
    ], ['first_open_warning' => $warning]);
    $this->assertSame('room_editor', $packet['route']);
    $this->assertSame(['kind' => 'room', 'id' => 'cellar'], $packet['editor_route']['arguments']);
    $this->assertFalse($packet['code_change_required']);
  }

  public function testEditorRouteResponseKeepsRoomCreationAndDungeonPlacementSeparate(): void {
    $harness = new AgentHarnessManagementService();
    $room = $harness->synthesizeDeterministicMutationResponse('route_to_editor', [
      'kind' => 'room',
      'id' => 'cellar',
      'route' => '/dungeoncrawler/room-editor/cellar',
    ], [], 'Storyline Builder');
    $this->assertStringContainsString('Create and save the canonical room', $room['answer']);
    $this->assertStringNotContainsString('Dungeon', $room['answer']);

    $dungeon = $harness->synthesizeDeterministicMutationResponse('route_to_editor', [
      'kind' => 'dungeon',
      'id' => 'city',
      'route' => '/dungeoncrawler/dungeon-editor/city',
    ], ['troubleshooting' => ['finding' => ['room_id' => 'cellar']]], 'Storyline Builder');
    $this->assertStringContainsString("Place room 'cellar' in dungeon 'city'", $dungeon['answer']);
    $this->assertStringNotContainsString('Create and save', $dungeon['answer']);
  }

}
