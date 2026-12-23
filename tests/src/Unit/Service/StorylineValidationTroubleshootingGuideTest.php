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
        'objectives' => [[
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
    $message = 'The way has an invalid replacement reward.';
    $approach = ['approach_id' => 'negotiate', 'visibility' => 'known', 'outcome_label' => 'Resolved', 'rewards' => ['gold' => 3, 'items' => []]];
    $finding = [
      'severity' => 'error',
      'code' => 'approach_rewards_invalid',
      'entity_type' => 'task_approach',
      'task_id' => 'task',
      'approach_id' => 'negotiate',
      'field' => 'rewards',
      'message' => $message,
    ];
    $packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => ['tasks' => [
        ['task_id' => 'task', 'approaches' => [
          $approach,
          ['approach_id' => 'other', 'visibility' => 'secret'],
        ]],
        ['task_id' => 'other', 'approaches' => [['approach_id' => 'other-task']]],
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
    $this->assertSame(['fields' => ['task_id' => 'task']], $packet['editable']['match']);
    $this->assertSame($approach, $packet['object']['current_approach']);
    $this->assertSame(['approach_rewards_invalid'], $packet['verification_codes']);
    $this->assertStringContainsString('Preserve the rest of the approach', $packet['user_action']);
  }

  /**
   * Ambiguous choice identities must not select a repair target.
   */
  public function testInvalidChoiceRewardRejectsAmbiguousIdentity(): void {
    $task = ['task_id' => 'task', 'approaches' => [['approach_id' => 'choice'], ['approach_id' => 'choice']]];
    $finding = [
      'code' => 'approach_rewards_invalid',
      'task_id' => 'task',
      'approach_id' => 'choice',
      'message' => 'Invalid reward.',
    ];
    $this->expectExceptionMessage('storyline_choice_reward_finding_identity_invalid');
    StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => ['tasks' => [$task]],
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
        'objectives' => [[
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

  public function testQuestMetadataFindingReturnsRecommendedTaskPacket(): void {
    $payload = [
      'process_flow' => [
        'tasks' => [[
          'task_id' => 'task-available',
          'goal' => ['text' => 'Talk to Samantha'],
          'quest_metadata' => [],
        ]],
      ],
    ];
    $finding = [
      'severity' => 'error',
      'code' => 'quest_metadata_default_used',
      'task_id' => 'task-available',
      'message' => "Task 'task-available' needs quest metadata.",
    ];
    $packet = StorylineValidationTroubleshootingGuide::packet($payload, [
      'stages' => [[
        'stage' => 'task_contracts',
        'route' => 'draft_operation',
        'errors' => ["Task 'task-available' needs quest metadata."],
        'findings' => [$finding],
      ]],
    ], []);
    $this->assertSame('storyline_quest_metadata', $packet['resolver']);
    $this->assertSame('task-available', $packet['object']['id']);
    $this->assertSame('module_story', $packet['object']['recommended_metadata']['quest_type']);
    $this->assertSame(1, $packet['object']['recommended_metadata']['level_min']);
    $this->assertSame(25, $packet['object']['recommended_metadata']['rewards']['xp']);
    $this->assertSame('/process_flow/tasks', $packet['editable']['path']);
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


  public function testObjectivePlacementMirrorsStoredEscortLocationDeterministically(): void {
    $message = "Objective 'objective-escort-middle-leg' has no location target.";
    $packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => [
        'tasks' => [[
          'task_id' => 'escort-task',
          'chapter_id' => 'chapter-one',
          'scene_id' => 'the-road-north',
          'goal_text' => 'Escort the clan north.',
        ]],
        'objectives' => [[
          'objective_id' => 'objective-escort-middle-leg',
          'task_id' => 'escort-task',
          'type' => 'escort',
          'location' => '',
          'location_id' => 'escort-staging-northern-road',
          'destination' => '',
        ]],
      ],
      'objects' => [
        'rooms' => ['generation_specs' => [[
          'room_id' => 'escort-staging-northern-road',
          'dungeon_id' => 'blackroot-clan-town',
          'scene_id' => 'the-road-north',
          'name' => 'Northern Road Staging',
        ]]],
        'dungeons' => ['generation_specs' => [[
          'dungeon_id' => 'blackroot-clan-town',
          'name' => 'Blackroot Clan Town',
        ]]],
      ],
    ], [
      'stages' => [[
        'stage' => 'district_room_validation',
        'errors' => [$message],
        'findings' => [[
          'severity' => 'error',
          'code' => 'storyline_objective_placement_invalid',
          'entity_type' => 'objective',
          'entity_id' => 'objective-escort-middle-leg',
          'task_id' => 'escort-task',
          'message' => $message,
        ]],
      ]],
    ], ['first_open_error' => $message]);

    $this->assertSame('storyline_objective_placement', $packet['resolver']);
    $this->assertSame('objective-escort-middle-leg', $packet['object']['id']);
    $this->assertSame(0, $packet['object']['objective_index']);
    $this->assertSame([
      'destination' => 'escort-staging-northern-road',
      'location' => 'escort-staging-northern-road',
    ], $packet['suggested_values']);
    $this->assertSame([
      ['type' => 'set', 'path' => '/process_flow/objectives/0/destination', 'value' => 'escort-staging-northern-road'],
      ['type' => 'set', 'path' => '/process_flow/objectives/0/location', 'value' => 'escort-staging-northern-road'],
    ], $packet['suggested_operations']);
    $this->assertArrayNotHasKey('destination_id', $packet['suggested_values']);
    $this->assertNull($packet['user_question']);
    $this->assertStringContainsString('Deterministic repair', $packet['user_action']);
    $this->assertSame('escort-staging-northern-road', $packet['evidence']['available_rooms'][0]['room_id']);
    $this->assertFalse($packet['code_change_required']);
  }

  public function testObjectivePlacementPromptsWhenNoLocationCandidatesAreStored(): void {
    $message = "Objective 'objective-enter-blackroot-camp' has no location target.";
    $packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => [
        'tasks' => [[
          'task_id' => 'camp-task',
          'chapter_id' => 'chapter-two',
          'scene_id' => 'the-camp',
        ]],
        'objectives' => [[
          'objective_id' => 'objective-enter-blackroot-camp',
          'task_id' => 'camp-task',
          'type' => 'explore',
          'location' => '',
        ]],
      ],
      'objects' => [
        'rooms' => ['generation_specs' => [[
          'room_id' => 'blackroot-gathering-ground',
          'dungeon_id' => 'blackroot-clan-town',
          'name' => 'Gathering Ground',
        ]]],
        'dungeons' => ['generation_specs' => [[
          'dungeon_id' => 'blackroot-clan-town',
          'name' => 'Blackroot Clan Town',
        ]]],
      ],
    ], [
      'stages' => [[
        'stage' => 'district_room_validation',
        'errors' => [$message],
        'findings' => [[
          'severity' => 'error',
          'code' => 'storyline_objective_placement_invalid',
          'entity_type' => 'objective',
          'entity_id' => 'objective-enter-blackroot-camp',
          'task_id' => 'camp-task',
          'message' => $message,
        ]],
      ]],
    ], []);

    $this->assertSame('storyline_objective_placement', $packet['resolver']);
    $this->assertSame([], $packet['suggested_values']);
    $this->assertSame([], $packet['suggested_operations']);
    $this->assertStringContainsString('Which existing room or district', $packet['user_question']);
    $this->assertStringContainsString('create a new district or room', $packet['user_question']);
    $this->assertSame('blackroot-gathering-ground', $packet['evidence']['available_rooms'][0]['room_id']);
    $this->assertSame('blackroot-clan-town', $packet['evidence']['available_districts'][0]['dungeon_id']);
    $this->assertFalse($packet['code_change_required']);
  }

  public function testObjectivePlacementPromptsForMissingActorAndItemTargets(): void {
    $actor_message = "Objective 'objective-meet-party' has no actor target.";
    $actor_packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => [
        'tasks' => [['task_id' => 'party-task']],
        'objectives' => [[
          'objective_id' => 'objective-meet-party',
          'task_id' => 'party-task',
          'type' => 'interact',
          'target' => '',
        ]],
      ],
      'objects' => [
        'actors' => ['generation_specs' => [[
          'actor_id' => 'blackroot-scout',
          'display_name' => 'Blackroot Scout',
          'location_id' => 'blackroot-gathering-ground',
        ]]],
      ],
    ], [
      'stages' => [[
        'stage' => 'district_room_validation',
        'errors' => [$actor_message],
        'findings' => [[
          'severity' => 'error',
          'code' => 'storyline_objective_placement_invalid',
          'entity_type' => 'objective',
          'entity_id' => 'objective-meet-party',
          'task_id' => 'party-task',
          'message' => $actor_message,
        ]],
      ]],
    ], []);
    $this->assertSame(['target'], $actor_packet['editable']['fields']);
    $this->assertStringContainsString('Which actor', $actor_packet['user_question']);
    $this->assertStringContainsString('create a new actor', $actor_packet['user_action']);
    $this->assertSame('blackroot-scout', $actor_packet['evidence']['available_actors'][0]['actor_id']);

    $item_message = "Objective 'objective-gather-reeds' has no item target.";
    $item_packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => [
        'tasks' => [['task_id' => 'reeds-task']],
        'objectives' => [[
          'objective_id' => 'objective-gather-reeds',
          'task_id' => 'reeds-task',
          'type' => 'collect',
          'item' => '',
        ]],
      ],
      'objects' => [
        'items' => ['generation_specs' => [[
          'item_id' => 'river-reed',
          'name' => 'River Reed',
          'storyline_location_h3' => 'blackroot-clan-town',
        ]]],
      ],
    ], [
      'stages' => [[
        'stage' => 'district_room_validation',
        'errors' => [$item_message],
        'findings' => [[
          'severity' => 'error',
          'code' => 'storyline_objective_placement_invalid',
          'entity_type' => 'objective',
          'entity_id' => 'objective-gather-reeds',
          'task_id' => 'reeds-task',
          'message' => $item_message,
        ]],
      ]],
    ], []);
    $this->assertSame(['item'], $item_packet['editable']['fields']);
    $this->assertStringContainsString('Which item', $item_packet['user_question']);
    $this->assertStringContainsString('create a new item', $item_packet['user_action']);
    $this->assertSame('river-reed', $item_packet['evidence']['available_items'][0]['item_id']);
  }

  public function testLinkedQuestPinUnavailableExplainsOwnedTaskRepair(): void {
    $message = "Linked quest 'task-captain-brief' is missing a pinned canonical quest version.";
    $packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => [
        'tasks' => [['task_id' => 'task-captain-brief']],
      ],
    ], [
      'stages' => [[
        'stage' => 'storyline_quests',
        'errors' => [$message],
        'findings' => [[
          'severity' => 'error',
          'code' => 'linked_quest_pin_unavailable',
          'quest_id' => 'task-captain-brief',
          'message' => $message,
        ]],
      ]],
    ], []);
    $this->assertSame('storyline_linked_quest', $packet['resolver']);
    $this->assertSame('quest_template_publication', $packet['route']);
    $this->assertSame('publish_storyline_quest_templates', $packet['tool']);
    $this->assertTrue($packet['object']['current_draft_task']);
    $this->assertNull($packet['object']['pinned_version']);
    $this->assertStringContainsString('Save and revalidate the draft', $packet['user_action']);
    $this->assertStringContainsString('Do not invent a quest or version', $packet['user_action']);
    $this->assertContains('linked_quest_pin_unavailable', $packet['verification_codes']);
  }

  public function testObjectivePlacementRejectsAmbiguousObjectiveIdentity(): void {
    $message = "Objective 'objective-escort-middle-leg' has no location target.";
    $packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => [
        'tasks' => [['task_id' => 'task-one'], ['task_id' => 'task-two']],
        'objectives' => [[
          'objective_id' => 'objective-escort-middle-leg',
          'task_id' => 'task-one',
          'type' => 'escort',
          'location_id' => 'escort-staging-northern-road',
        ], [
          'objective_id' => 'objective-escort-middle-leg',
          'task_id' => 'task-two',
          'type' => 'escort',
          'location_id' => 'escort-staging-northern-road',
        ]],
      ],
    ], [
      'stages' => [[
        'stage' => 'district_room_validation',
        'errors' => [$message],
        'findings' => [[
          'severity' => 'error',
          'code' => 'storyline_objective_placement_invalid',
          'entity_type' => 'objective',
          'entity_id' => 'objective-escort-middle-leg',
          'message' => $message,
        ]],
      ]],
    ], []);
    $this->assertSame(-1, $packet['object']['objective_index']);
    $this->assertSame([], $packet['suggested_operations']);
    $this->assertStringContainsString('More than one objective uses the ID', $packet['user_question']);
    $this->assertStringContainsString('ambiguous objective identity', $packet['user_action']);
  }

  public function testValidationGuidancePacketsNameNeededValuesAndRecommendations(): void {
    $seat_message = 'Institution institution_kin_blackblack-clan has no seat reference.';
    $seat_packet = StorylineValidationTroubleshootingGuide::packet([
      'objects' => [
        'institutions' => [[
          'institution_id' => 'institution_kin_blackblack-clan',
          'name' => 'Blackblack Clan',
          'seat_id' => '',
        ]],
        'dungeons' => ['generation_specs' => [[
          'dungeon_id' => 'blackroot-gathering-ground',
          'name' => 'Blackroot Gathering Ground',
        ]]],
      ],
    ], [
      'stages' => [[
        'stage' => 'entity_linkage',
        'warnings' => [$seat_message],
        'findings' => [[
          'severity' => 'warning',
          'code' => 'institution_seat_missing',
          'institution_id' => 'institution_kin_blackblack-clan',
          'display_name' => 'Blackblack Clan',
          'message' => $seat_message,
        ]],
      ]],
    ], ['first_open_warning' => $seat_message]);
    $this->assertStringContainsString('Needed:', $seat_packet['user_action']);
    $this->assertStringContainsString('Recommendation:', $seat_packet['user_action']);
    $this->assertSame('blackroot-gathering-ground', $seat_packet['object']['suggested_seat_id']);
    $this->assertSame(['seat_id'], $seat_packet['editable']['fields']);

    $leader_message = 'Institution institution_place_absalom-watch-barracks has no leader reference.';
    $leader_packet = StorylineValidationTroubleshootingGuide::packet([
      'objects' => [
        'institutions' => [[
          'institution_id' => 'institution_place_absalom-watch-barracks',
          'name' => 'Absalom Watch Barracks',
          'leader_actor_id' => '',
        ]],
        'actors' => ['generation_specs' => [[
          'actor_id' => 'actor_captain',
          'display_name' => 'Captain Vell',
        ]]],
      ],
    ], [
      'stages' => [[
        'stage' => 'entity_linkage',
        'warnings' => [$leader_message],
        'findings' => [[
          'severity' => 'warning',
          'code' => 'institution_leader_missing',
          'institution_id' => 'institution_place_absalom-watch-barracks',
          'display_name' => 'Absalom Watch Barracks',
          'message' => $leader_message,
        ]],
      ]],
    ], ['first_open_warning' => $leader_message]);
    $this->assertSame('actor_captain', $leader_packet['object']['suggested_leader_actor_id']);
    $this->assertStringContainsString('Recommendation:', $leader_packet['user_action']);

    $unlock_message = "Task 'confront-blight-wolf' references unknown unlocks_after task 'confront-kobold-clan-caves, negotiate-blackblack-shelter'.";
    $unlock_packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => ['tasks' => [
        ['task_id' => 'confront-blight-wolf'],
        ['task_id' => 'confront-kobold-clan-caves'],
        ['task_id' => 'negotiate-blackblack-shelter'],
      ]],
    ], [
      'stages' => [[
        'stage' => 'cross_references',
        'errors' => [$unlock_message],
        'findings' => [[
          'severity' => 'error',
          'code' => 'task_unlock_target_unknown',
          'entity_type' => 'task',
          'entity_id' => 'confront-blight-wolf',
          'path' => 'process_flow.tasks[0].unlocks_after',
          'message' => $unlock_message,
        ]],
      ]],
    ], ['first_open_error' => $unlock_message]);
    $this->assertSame('unlocks_after', $unlock_packet['object']['field']);
    $this->assertSame(['confront-kobold-clan-caves', 'negotiate-blackblack-shelter'], $unlock_packet['object']['unknown_target_ids']);
    $this->assertStringContainsString('Recommendation:', $unlock_packet['user_action']);

    $escort_message = "Task 'escort-northern-road-ambush' is an escort, which fails when the one escorted is lost, and a failed task opens nothing after it.";
    $escort_packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => ['tasks' => [
        ['task_id' => 'escort-northern-road-ambush'],
        ['task_id' => 'lead-escorted-clan-north'],
      ]],
    ], [
      'stages' => [[
        'stage' => 'questline_progression',
        'warnings' => [$escort_message],
        'findings' => [[
          'severity' => 'warning',
          'code' => 'task_failure_strands_story',
          'task_id' => 'escort-northern-road-ambush',
          'message' => $escort_message,
        ]],
      ]],
    ], ['first_open_warning' => $escort_message]);
    $this->assertSame('escort-northern-road-ambush', $escort_packet['object']['missing_choice']['trigger']['when']['subject_id']);
    $this->assertSame('failed', $escort_packet['object']['missing_choice']['trigger']['when']['measure']);
    $this->assertSame('lead-escorted-clan-north', $escort_packet['object']['missing_choice']['suggested_follow_up_task_id']);
    $this->assertStringContainsString('Recommendation:', $escort_packet['user_action']);

    $orphan_message = 'Reference to task "the-clans-blight-escort-northern-approach-5d6e4d20" at /process_flow/branch_choices/4/effects/storyline/0/target_id does not match any task in this draft.';
    $orphan_packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => ['tasks' => [['task_id' => 'escort-northern-approach']]],
    ], [
      'stages' => [[
        'stage' => 'cross_references',
        'warnings' => [$orphan_message],
        'findings' => [[
          'severity' => 'warning',
          'code' => 'orphan_reference',
          'entity_type' => 'task',
          'entity_id' => 'the-clans-blight-escort-northern-approach-5d6e4d20',
          'path' => '/process_flow/branch_choices/4/effects/storyline/0/target_id',
          'message' => $orphan_message,
        ]],
      ]],
    ], ['first_open_warning' => $orphan_message]);
    $this->assertSame(['escort-northern-approach'], $orphan_packet['object']['available_ids']);
    $this->assertStringContainsString('Recommendation:', $orphan_packet['user_action']);

    $flow_message = 'Institution "institution_kin_blackroot-clan": How does this institution affect the story?';
    $flow_packet = StorylineValidationTroubleshootingGuide::packet([
      'process_flow' => [
        'scenes' => [['scene_id' => 'scene-one']],
        'tasks' => [['task_id' => 'task-one']],
      ],
      'objects' => ['institutions' => [[
        'institution_id' => 'institution_kin_blackroot-clan',
        'name' => 'Blackroot Clan',
      ]]],
    ], [
      'stages' => [[
        'stage' => 'narrative_analysis',
        'warnings' => [$flow_message],
        'findings' => [[
          'severity' => 'warning',
          'code' => 'storyline_institution_flow_unlinked',
          'institution_id' => 'institution_kin_blackroot-clan',
          'display_name' => 'Blackroot Clan',
          'message' => $flow_message,
        ]],
      ]],
    ], ['first_open_warning' => $flow_message]);
    $this->assertSame(['scene-one'], $flow_packet['object']['available_scene_ids']);
    $this->assertStringContainsString('Recommendation:', $flow_packet['user_action']);
  }

}
