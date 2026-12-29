<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Service\EditorGm\DependencyCheckProjection;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorDraftStatusProjection;
use Drupal\dungeoncrawler_content\Service\EditorGm\ImageCheckProjection;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylinePublicationCheckProjection;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorWarningReview;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorDefinitionMirror;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\State\StateInterface;
use Drupal\dungeoncrawler_content\Exception\StorylineDraftValidationException;
use Drupal\dungeoncrawler_content\Exception\StorylineQuestModelMigrationException;
use Drupal\dungeoncrawler_content\Form\SchemaDrivenDefinitionForm;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\Generation\QuestTaskObjectiveBindingValidator;
use Drupal\dungeoncrawler_content\Service\Generation\ReceiptObjectBindingIndex;

/**
 * Lightweight draft authority for GM storyline builder authoring.
 */
class StorylineAuthoringDraftService {

  /**
   * Only malformed contracts block Storyline publication.
   */
  private const BLOCKING_VALIDATION_STAGES = [
    'schema',
    'questline_progression',
    'objective_control_chain',
    'task_contracts',
    'authored_room_district_bindings',
    'actor_character_sheets',
    'district_room_validation',
    'world_placement',
    'storyline_dependencies',
  ];
  /**
   * Findings that block editing until resolved, even in non-blocking stages.
   */
  private const EDITING_BLOCKING_FINDING_CODES = [
    'linked_quest_pin_unavailable',
  ];
  public const ACTOR_SHEET_LINK_FIELDS = ['character_id'];
  private const STAGE_FIX_ROUTES = [
    'schema' => 'draft_operation',
    'definition_completeness' => 'draft_operation',
    'cross_references' => 'canonical_definition',
    'questline_progression' => 'draft_operation',
    'objective_playability' => 'draft_operation',
    'objective_control_chain' => 'draft_operation',
    'task_contracts' => 'draft_operation',
    'narrative_analysis' => 'draft_operation',
    'navigation_progression' => 'draft_operation',
    'entity_type_contracts' => 'canonical_definition',
    'entity_linkage' => 'draft_operation',
    'district_contracts' => 'dungeon_editor',
    'authored_room_district_bindings' => 'dungeon_editor',
    'authored_questline_edges' => 'draft_operation',
    'actor_character_sheets' => 'actor_sheet_build',
    'district_room_validation' => 'dungeon_editor',
    'storyline_image' => 'image_editor',
    'storyline_dependencies' => 'draft_operation',
    'world_placement' => 'world_editor',
    'id_integrity' => 'draft_operation',
  ];
  /**
   * Findings whose fix differs from the rest of their stage.
   */
  private const FINDING_FIX_ROUTES = [
    'storyline_district_invalid' => 'dungeon_editor',
    'storyline_room_invalid' => 'room_editor',
    'generated_image_missing' => 'image_editor',
    'quest_metadata_default_used' => 'draft_operation',
    'storyline_task_canonical_invalid' => 'draft_operation',
    'actor_sheet_missing' => 'actor_sheet_build',
    'actor_placement_missing' => 'draft_operation',
    'actor_placement_unknown' => 'draft_operation',
    'storyline_item_flow_invalid' => 'draft_operation',
    'storyline_item_validation_invalid' => 'draft_operation',
    'storyline_actor_flow_invalid' => 'draft_operation',
    'storyline_actor_role_unset' => 'draft_operation',
    'storyline_item_placement_unknown' => 'draft_operation',
    'storyline_institution_flow_invalid' => 'draft_operation',
    'storyline_institution_flow_unlinked' => 'draft_operation',
    'storyline_actor_dependency_invalid' => 'draft_operation',
    'storyline_institution_dependency_invalid' => 'draft_operation',
    'storyline_task_placement_invalid' => 'draft_operation',
    'storyline_objective_placement_invalid' => 'draft_operation',
    'graph_dangling_reference' => 'draft_operation',
    'graph_parent_cycle' => 'draft_operation',
    'graph_self_stance' => 'draft_operation',
    'storyline_draft_institution_domain_unsupported' => 'draft_operation',
    'storyline_draft_institution_parent_type' => 'draft_operation',
    'item_placement_missing' => 'draft_operation',
    'item_placement_unknown' => 'draft_operation',
    'room_scene_unknown' => 'draft_operation',
    'scene_location_missing' => 'draft_operation',
    'institution_leader_unknown' => 'draft_operation',
    'institution_leader_not_member' => 'draft_operation',
    'institution_leader_missing' => 'draft_operation',
    'institution_seat_unknown' => 'draft_operation',
    'institution_seat_missing' => 'draft_operation',
    'storyline_institution_canonical_invalid' => 'draft_operation',
    'storyline_institution_published_invalid' => 'draft_operation',
    'pub_institution_invalid' => 'draft_operation',
    'pub_institution_canonical_invalid' => 'draft_operation',
    'pub_institution_dependency_invalid' => 'draft_operation',
    'actor_home_missing' => 'draft_operation',
    'DCV_STORYLINE_PRIMARY_CHAPTER_MISMATCH' => 'draft_operation',
    'DCV_STORYLINE_CONTACT_CHAPTER_UNKNOWN' => 'draft_operation',
    'DCV_STORYLINE_ASSET_CHAPTER_UNKNOWN' => 'draft_operation',
    'DCV_STORYLINE_ENTRY_CHAPTER_UNKNOWN' => 'draft_operation',
    'DCV_STORYLINE_ENTRY_SCENE_CHAPTER_MISMATCH' => 'draft_operation',
    'DCV_STORYLINE_ENTRY_LOCATION_CHAPTER_MISMATCH' => 'draft_operation',
    'storyline_entry_location_missing' => 'draft_operation',
    'storyline_entry_location_invalid' => 'draft_operation',
    'district_campaign_start_location_missing' => 'dungeon_editor',
    'draft_id_malformed' => 'draft_operation',
    'draft_id_reserved_word' => 'draft_operation',
    'draft_id_tombstoned' => 'draft_operation',
    'draft_id_duplicate' => 'draft_operation',
    'orphan_reference' => 'draft_operation',
  ];
  /**
   * Library roles whose characters hand out work to the party.
   */
  public const QUEST_GIVER_ROLES = ['landmark_contact', 'contact', 'quest_giver', 'mentor_guide', 'merchant'];

  private const TABLE = 'dungeoncrawler_content_storyline_authoring_drafts';
  private const REVISION_TABLE = 'dungeoncrawler_content_storyline_draft_revisions';
  private const REDIRECT_TABLE = 'dungeoncrawler_content_storyline_draft_redirects';
  private const OPERATION_TABLE = 'dungeoncrawler_content_storyline_draft_operations';
  private const RESERVED_NEW_STORYLINE_IDS = ['storyline'];

  /**
   * Builds the database uniqueness key for one editable storyline.
   */
  public static function activeStorylineKey(array $payload): string {
    $identity = $payload['storyline_id'] ?? NULL;
    if (!is_string($identity) || $identity === '' || $identity !== trim($identity)) {
      throw new \InvalidArgumentException('storyline_draft_identity_required');
    }
    return hash('sha256', $identity);
  }

  /**
   * Ensures brand-new storyline drafts never use a shared generic identity.
   */
  private function normalizeNewStorylineIdentity(array $draft, array $payload): array {
    if (!$this->isStandaloneNewStorylineDraft($draft)) {
      return $payload;
    }
    $identity = trim((string) ($payload['storyline_id'] ?? ''));
    if (!$this->shouldAllocateNewStorylineIdentity('', $identity)) {
      return $payload;
    }
    $payload['storyline_id'] = 'storyline-' . (string) ($draft['draft_id'] ?? '');
    return $payload;
  }

  /**
   * Determines whether this draft represents a newly created standalone story.
   */
  private function isStandaloneNewStorylineDraft(array $draft): bool {
    $source_template_id = trim((string) ($draft['source_template_id'] ?? ''));
    if ($source_template_id !== '') {
      return FALSE;
    }
    return !is_array($draft['payload']['canonical_template'] ?? NULL);
  }

  /**
   * Determines whether identity allocation is required for a new storyline.
   */
  private function shouldAllocateNewStorylineIdentity(string $template_id, string $storyline_id): bool {
    if (trim($template_id) !== '') {
      return FALSE;
    }
    $normalized = strtolower(trim($storyline_id));
    return $normalized === '' || in_array($normalized, self::RESERVED_NEW_STORYLINE_IDS, TRUE);
  }
  private const ACTOR_ID_ALIASES = [];
  public const OPERATION_CONTRACT = [
    'set' => ['required' => ['type', 'path', 'value']],
    'append' => ['required' => ['type', 'path', 'value'], 'optional' => ['key']],
    'replace' => ['required' => ['type', 'path', 'match', 'value'], 'match' => ['field + value or fields']],
    'patch' => ['required' => ['type', 'path', 'match', 'value'], 'match' => ['field + value or fields']],
    'remove' => ['required' => ['type', 'path', 'match'], 'match' => ['field + value or fields']],
    'move' => ['required' => ['type', 'path', 'match', 'to_index'], 'match' => ['field + value or fields']],
  ];
  private const GENERATED_ID_FIELDS = [
    '/process_flow/chapters' => ['chapter_id' => 'chapter'],
    '/process_flow/scenes' => ['scene_id' => 'scene'],
    '/process_flow/tasks' => ['task_id' => 'task'],
    '/process_flow/branch_choices' => ['choice_id' => 'choice', 'decision_id' => 'decision'],
    '/process_flow/objectives' => ['objective_id' => 'objective'],
    '/process_flow/conflicts' => ['conflict_id' => 'conflict'],
    '/objects/actors/generation_specs' => ['actor_id' => 'actor', 'contact_id' => 'contact'],
    '/objects/dungeons/generation_specs' => ['dungeon_id' => 'dungeon'],
    '/objects/rooms/generation_specs' => ['room_id' => 'room'],
    '/objects/items/generation_specs' => ['item_id' => 'item'],
    '/objects/institutions' => ['institution_id' => 'institution'],
  ];
  private const NARRATIVE_BEATS = [
    'inciting_incident' => ['label' => 'Inciting incident', 'fields' => ['disruption', 'stakes']],
    'threshold_of_no_return' => ['label' => 'Threshold of no return', 'fields' => ['crossing', 'point_of_no_return']],
    'progressive_complications' => ['label' => 'Progressive complications', 'fields' => ['road_of_trials', 'midpoint_shift']],
    'crisis' => ['label' => 'All hope is lost crisis', 'fields' => ['dark_night', 'psychological_pivot']],
    'climax' => ['label' => 'Climax', 'fields' => ['central_confrontation', 'premise_resolution']],
    'denouement' => ['label' => 'Denouement', 'fields' => ['new_equilibrium', 'internal_shift']],
  ];
  private const ADVENTURE_REQUIREMENTS = [
    'physical_quest' => 'Defined physical quest',
    'antagonistic_force' => 'Antagonistic force',
    'mentor_guide' => 'Mentor or guide',
    'boon_macguffin' => 'Boon or MacGuffin',
  ];

  /** @var array<int, array<string, mixed>> */
  private array $migrationWarnings = [];

  /**
   * Warnings emitted by the most recent read-time migration pass.
   */
  public function getMigrationWarnings(): array {
    return $this->migrationWarnings;
  }

  public static function deferrableProgressChecks(): array {
    return self::loadAuthoringSchema()['$defs']['narrative_architecture']['properties']['deferred_checks']['items']['enum'];
  }

  /**
   * Plain-language direction for checklist rows shown in the GM worklist.
   *
   * @return array<string, string>
   */
  private static function checklistRecommendations(): array {
    return [
      'content_institution_seats' => 'Needed: a seat reference for each institution. Recommendation: choose the district or placed room where the institution is based, create that location first if it does not exist, or defer the check if the seat is not relevant to this story.',
      'content_institution_leaders' => 'Needed: a leader reference for each institution. Recommendation: choose a cast member to lead it (and give them a leader affiliation if needed), add the leader to the cast first, or defer the check if no leader matters in play.',
      'content_institution_members' => 'Needed: at least one cast member affiliated with each institution. Recommendation: assign an existing cast member to the institution, or create the missing character, then revalidate.',
      'content_actor_institutions' => 'Needed: an institution tie for every new cast member. Recommendation: choose the institution each character belongs to, or create a fitting institution first.',
      'content_room_bindings' => 'Needed: both a district and a scene binding for every placed room. Recommendation: pick the containing district and the scene where the room is used, or defer if the rooms are still being designed.',
      'content_actor_sheets' => 'Needed: a current character sheet for every actor. Recommendation: build the missing sheets from the actor roster, then revalidate.',
      'content_dungeons' => 'Needed: at least one district/location where the adventure takes place. Recommendation: add or bind the district that contains the story scenes, or defer if this storyline intentionally uses only abstract scenes.',
      'content_items_canonical' => 'Needed: each item created canonically and attached to the storyline. Recommendation: publish or create the pending canonical items, or defer if the story needs no items.',
      'content_institutions' => 'Needed: at least one institution. Recommendation: add the organization the story revolves around, or defer if this story has no institutions.',
      'content_scenes' => 'Needed: at least one scene. Recommendation: add the place where the story happens, or defer if this draft intentionally has no scenes.',
      'content_tasks' => 'Needed: at least one task. Recommendation: add the objective the players pursue, or defer if this draft is not ready to define tasks.',
      'content_objectives' => 'Needed: at least one task objective. Recommendation: describe what completing the task requires, or defer if objectives are not part of this story yet.',
      'world_district_placement' => 'Needed: a world-map position for every district. Recommendation: place each district on the world map, or defer if the districts will be placed later.',
      'canonical_validation' => 'Needed: canonical validation with no errors or warnings. Recommendation: resolve the remaining validation findings, or defer if this draft is being prepared without full canonical checks.',
      'content_scene_district_links' => 'Needed: every scene linked to a district. Recommendation: choose the district where each scene happens, or defer if the scene is not tied to a district yet.',
      'flow_branch_triggers' => 'Needed: every branch choice has a trigger source. Recommendation: point each choice at the objective or event that triggers it, or defer if branching is not part of this story.',
      'flow_scene_rows' => 'Needed: every scene has a chapter, title, and summary. Recommendation: fill in the missing scene details, or defer if scenes are not being authored yet.',
      'flow_task_rows' => 'Needed: every task has a chapter and scene. Recommendation: choose the chapter and scene for each task, or defer if tasks are not being authored yet.',
      'flow_task_scene_links' => 'Needed: every task points at an authored scene. Recommendation: link each task to an existing scene, or defer if scenes are not being authored yet.',
      'flow_task_unlocks' => 'Needed: every task unlock points at an authored task. Recommendation: fix the unmatched task references, or defer if unlocks are not part of this draft.',
      'flow_tasks_have_objectives' => 'Needed: at least one objective for every task. Recommendation: add an objective to each task, or defer if objectives are optional for this draft.',
      'flow_objective_links' => 'Needed: every objective belongs to a task. Recommendation: attach each objective to its task, or defer if objectives are not being authored yet.',
      'flow_objective_contracts' => 'Needed: every objective has a valid type and completion contract. Recommendation: fill in the objective details, or defer if objectives are optional for this draft.',
      'flow_objective_actions' => 'Needed: every objective names a player action and target location or item. Recommendation: describe the action and anchor it, or defer if objectives are optional for this draft.',
      'flow_choice_contracts' => 'Needed: every branch choice has a source task, valid trigger, and outcome. Recommendation: complete the choice details, or defer if branching is not part of this story.',
      'flow_validation' => 'Needed: progression validation reports no errors or warnings. Recommendation: resolve the progression findings, or defer if you are publishing the storyline without task progression.',
      'definition_synopsis' => 'Needed: a storyline synopsis. Recommendation: write a short summary, or defer if the synopsis will be added later.',
      'definition_level_range' => 'Needed: a level range for the storyline. Recommendation: set the starting and ending levels, or defer if levels are not relevant.',
      'definition_goal' => 'Needed: a storyline goal. Recommendation: describe what the players are trying to achieve, or defer if the goal will be added later.',
      'definition_chapter' => 'Needed: at least one storyline chapter. Recommendation: add a chapter to organize the story, or defer if chapters are not needed yet.',
      'definition_scene' => 'Needed: at least one storyline scene. Recommendation: add a scene for the story, or defer if scenes will be added later.',
      'content_actors' => 'Needed: at least one cast member. Recommendation: add the characters who appear in the story, or defer if the cast is not part of this draft yet.',
      'content_items' => 'Needed: at least one item. Recommendation: add the items the story uses, or defer if the story needs no items.',
      'content_conflicts' => 'Needed: at least one story conflict. Recommendation: describe the tension the players must resolve, or defer if conflict is not part of this draft yet.',
      'content_decisions' => 'Needed: at least one branching decision. Recommendation: add a choice the players can make, or defer if this story is not branching yet.',
      'narrative_beat_inciting_incident' => 'Needed: the inciting incident beat. Recommendation: describe the disruption and stakes that start the story, or defer if this beat is not planned yet.',
      'narrative_beat_threshold_of_no_return' => 'Needed: the threshold of no return beat. Recommendation: describe the crossing and point of no return, or defer if this beat is not planned yet.',
      'narrative_beat_progressive_complications' => 'Needed: the progressive complications beat. Recommendation: describe the road of trials and midpoint shift, or defer if this beat is not planned yet.',
      'narrative_beat_crisis' => 'Needed: the all-hope-is-lost crisis beat. Recommendation: describe the darkest moment and pivot, or defer if this beat is not planned yet.',
      'narrative_beat_climax' => 'Needed: the climax beat. Recommendation: describe the central confrontation and resolution, or defer if this beat is not planned yet.',
      'narrative_beat_denouement' => 'Needed: the denouement beat. Recommendation: describe the new equilibrium and internal shift, or defer if this beat is not planned yet.',
      'adventure_requirement_physical_quest' => 'Needed: a defined physical quest. Recommendation: describe the concrete journey the players undertake, or defer if this requirement is not relevant.',
      'adventure_requirement_antagonistic_force' => 'Needed: an antagonistic force. Recommendation: name the person or force opposing the players, or defer if this story has no antagonist.',
      'adventure_requirement_mentor_guide' => 'Needed: a mentor or guide. Recommendation: add the character who helps the players, or defer if no mentor appears.',
      'adventure_requirement_boon_macguffin' => 'Needed: a boon or MacGuffin. Recommendation: describe the object or reward the players seek, or defer if this story has none.',
    ];
  }

  /**
   * Short human labels for optional progress checks shown in deferral controls.
   *
   * @return array<string, string>
   */
  public static function deferrableCheckLabels(): array {
    return [
      'content_scenes' => 'Scene presence',
      'content_tasks' => 'Task presence',
      'content_objectives' => 'Objective presence',
      'content_conflicts' => 'Story conflict',
      'content_decisions' => 'Branching decision',
      'content_institutions' => 'Institution presence',
      'content_institution_members' => 'Institution cast members',
      'content_institution_seats' => 'Institution seat references',
      'content_institution_leaders' => 'Institution leader references',
      'content_actor_institutions' => 'Cast member institution ties',
      'content_actors' => 'Cast member presence',
      'content_dungeons' => 'District bindings',
      'content_room_bindings' => 'Placed room bindings',
      'content_actor_sheets' => 'Actor character sheets',
      'content_items' => 'Item presence',
      'content_items_canonical' => 'Canonical items',
      'content_scene_district_links' => 'Scene district links',
      'world_district_placement' => 'World-map district placement',
      'canonical_validation' => 'Canonical validation',
      'flow_branch_triggers' => 'Branch trigger sources',
      'flow_scene_rows' => 'Scene completeness',
      'flow_task_rows' => 'Task completeness',
      'flow_task_scene_links' => 'Task scene links',
      'flow_task_unlocks' => 'Task unlocks',
      'flow_tasks_have_objectives' => 'Tasks have objectives',
      'flow_objective_links' => 'Objective task links',
      'flow_objective_contracts' => 'Objective contracts',
      'flow_objective_actions' => 'Objective actions',
      'flow_choice_contracts' => 'Branch choice contracts',
      'flow_validation' => 'Progression validation',
      'definition_synopsis' => 'Storyline synopsis',
      'definition_level_range' => 'Level range',
      'definition_goal' => 'Storyline goal',
      'definition_chapter' => 'Storyline chapter',
      'definition_scene' => 'Storyline scene',
      'narrative_beat_inciting_incident' => 'Inciting incident beat',
      'narrative_beat_threshold_of_no_return' => 'Threshold of no return beat',
      'narrative_beat_progressive_complications' => 'Progressive complications beat',
      'narrative_beat_crisis' => 'All-hope-is-lost crisis beat',
      'narrative_beat_climax' => 'Climax beat',
      'narrative_beat_denouement' => 'Denouement beat',
      'adventure_requirement_physical_quest' => 'Physical quest requirement',
      'adventure_requirement_antagonistic_force' => 'Antagonistic force requirement',
      'adventure_requirement_mentor_guide' => 'Mentor or guide requirement',
      'adventure_requirement_boon_macguffin' => 'Boon or MacGuffin requirement',
    ];
  }

  /**
   * Maps deferrable warning codes to their deferred check IDs.
   *
   * @return array<string, array<int, string>>
   */
  public static function deferrableWarningCodeChecks(): array {
    return [
      'institution_seat_missing' => ['content_institution_seats'],
      'institution_seat_unknown' => ['content_institution_seats'],
      'institution_leader_missing' => ['content_institution_leaders'],
      'institution_leader_unknown' => ['content_institution_leaders'],
      'institution_leader_not_member' => ['content_institution_leaders'],
      'institution_member_missing' => ['content_institution_members'],
      'storyline_optional_items_missing' => ['content_items', 'content_items_canonical'],
      'storyline_item_placement_unknown' => ['content_items'],
      'storyline_item_flow_invalid' => ['content_items'],
      'storyline_item_validation_invalid' => ['content_items'],
      'storyline_item_published_invalid' => ['content_items', 'content_items_canonical'],
      'choice_trigger_source_missing' => ['flow_branch_triggers'],
      'scene_location_missing' => ['content_scene_district_links'],
      'storyline_task_placement_invalid' => ['content_scene_district_links'],
      'storyline_objective_placement_invalid' => ['content_scene_district_links'],
      'storyline_entry_location_missing' => ['content_scene_district_links', 'content_dungeons'],
      'storyline_entry_location_invalid' => ['content_scene_district_links', 'content_dungeons'],
      'district_campaign_start_location_missing' => ['content_scene_district_links', 'flow_scene_rows'],
      'storyline_entry_quest_giver_missing' => ['content_actors'],
      'storyline_entry_quest_giver_role' => ['content_actors'],
      'storyline_entry_quest_giver_unknown' => ['content_actors'],
      'storyline_entry_quest_giver_location' => ['content_actors'],
      'storyline_entry_quest_giver_scene' => ['content_actors'],
      'storyline_entry_broker_required' => ['content_actors'],
      'storyline_entry_broker_unknown' => ['content_actors'],
      'storyline_entry_broker_role' => ['content_actors'],
      'actor_sheet_missing' => ['content_actor_sheets'],
      'storyline_actor_canonical_sheet_duplicate' => ['content_actors', 'content_actor_sheets'],
      'storyline_actor_duplicate_across_districts' => ['content_actors'],
      'actor_placement_missing' => ['content_actors'],
      'actor_placement_unknown' => ['content_actors'],
      'storyline_actor_flow_invalid' => ['content_actors'],
      'storyline_actor_dependency_invalid' => ['content_actors'],
      'storyline_actor_role_unset' => ['content_actors'],
      'storyline_actor_invalid' => ['content_actors'],
      'actor_home_missing' => ['content_actors'],
      'storyline_institution_flow_invalid' => ['content_institutions'],
      'storyline_institution_flow_unlinked' => ['content_institutions'],
      'storyline_institution_canonical_invalid' => ['content_institutions', 'canonical_validation'],
      'storyline_institution_published_invalid' => ['content_institutions', 'canonical_validation'],
      'storyline_institution_dependency_invalid' => ['content_institutions'],
      'storyline_draft_institution_domain_unsupported' => ['content_institutions'],
      'storyline_draft_institution_parent_type' => ['content_institutions'],
      'graph_parent_cycle' => ['content_institutions'],
      'graph_self_stance' => ['content_institutions'],
      'storyline_district_invalid' => ['content_dungeons'],
      'storyline_room_invalid' => ['content_room_bindings'],
      'world_district_not_placed' => ['world_district_placement'],
      'world_district_mapping_conflict' => ['world_district_placement'],
      'storyline_objective_canonical_invalid' => ['flow_objective_contracts', 'canonical_validation'],
      'storyline_objective_published_invalid' => ['flow_objective_contracts', 'canonical_validation'],
      'storyline_task_canonical_invalid' => ['flow_task_rows', 'canonical_validation'],
      'storyline_task_published_invalid' => ['flow_task_rows', 'canonical_validation'],
      'room_scene_unknown' => ['content_room_bindings'],
      'scene_trigger_condition_mismatch' => ['flow_branch_triggers', 'flow_scene_rows'],
      'task_scene_binding_ambiguous' => ['flow_task_scene_links', 'flow_task_rows'],
      'task_scene_binding_unknown' => ['flow_task_scene_links', 'flow_task_rows'],
      'task_unlock_scene_order_conflict' => ['flow_task_unlocks'],
      'scene_unreachable' => ['flow_scene_rows', 'flow_validation', 'definition_scene'],
      'scene_dead_end' => ['flow_choice_contracts'],
      'hidden_route_unreachable' => ['flow_scene_rows', 'flow_choice_contracts'],
      'scene_foreshadow_cycle' => ['flow_scene_rows', 'flow_validation', 'definition_scene'],
      'scene_trigger_invalid' => ['flow_scene_rows', 'flow_validation', 'definition_scene'],
      'scene_trigger_ref_unknown' => ['flow_scene_rows', 'flow_validation', 'definition_scene'],
      'scene_chapter_unknown' => ['flow_scene_rows', 'definition_scene'],
      'scene_duplicate_id' => ['flow_scene_rows', 'definition_scene'],
      'scene_name_missing' => ['flow_scene_rows', 'definition_scene'],
      'scene_order_invalid' => ['flow_scene_rows', 'definition_scene'],
      'scene_branch_target_unknown' => ['flow_scene_rows', 'definition_scene'],
      'scene_entry_trigger_invalid' => ['flow_branch_triggers', 'flow_scene_rows'],
      'chapter_duplicate_id' => ['definition_chapter'],
      'chapter_order_invalid' => ['definition_chapter'],
      'chapter_without_scenes' => ['definition_chapter'],
      'branch_choice_duplicate_id' => ['flow_choice_contracts'],
      'choice_effect_target_unknown' => ['flow_choice_contracts'],
      'choice_trigger_unparsed' => ['flow_branch_triggers', 'flow_choice_contracts'],
      'choice_state_subject_unknown' => ['flow_choice_contracts'],
      'choice_source_task_unknown' => ['flow_choice_contracts'],
      'choice_outcome_repeated' => ['flow_choice_contracts'],
      'continuation_replaced_by_choices' => ['flow_choice_contracts'],
      'choice_cloned_across_tasks' => ['flow_choice_contracts'],
      'choice_clone_signature_risk' => ['flow_choice_contracts'],
      'approach_decision_choice_conflict' => ['flow_task_rows', 'flow_validation', 'flow_choice_contracts'],
      'approach_rewards_invalid' => ['flow_task_rows', 'flow_validation'],
      'approach_reveal_target_unknown' => ['flow_task_rows', 'flow_validation'],
      'approach_visibility_invalid' => ['flow_task_rows', 'flow_validation'],
      'approach_without_objectives' => ['flow_tasks_have_objectives', 'flow_objective_links'],
      'approach_objective_task_mismatch' => ['flow_tasks_have_objectives', 'flow_objective_links'],
      'approach_objective_outside_task' => ['flow_objective_links', 'flow_objective_contracts', 'flow_objective_actions'],
      'task_goal_missing' => ['flow_task_rows', 'flow_tasks_have_objectives'],
      'task_goal_without_approach' => ['flow_task_rows', 'flow_tasks_have_objectives'],
      'task_id_duplicate' => ['flow_task_rows'],
      'task_id_invalid' => ['flow_task_rows'],
      'task_id_reserved' => ['flow_task_rows'],
      'task_scene_unknown' => ['flow_task_scene_links', 'flow_task_rows'],
      'task_unlock_target_unknown' => ['flow_task_unlocks'],
      'task_failure_strands_story' => ['flow_choice_contracts'],
      'objective_contract_missing_field' => ['flow_objective_contracts'],
      'objective_count_invalid' => ['flow_objective_contracts'],
      'objective_duplicate_id' => ['flow_objective_contracts'],
      'objective_item_quantity_insufficient' => ['flow_objective_contracts'],
      'objective_item_quantity_unspecified' => ['flow_objective_contracts'],
      'objective_type_invalid' => ['flow_objective_contracts'],
      'composite_children_invalid' => ['flow_objective_contracts'],
      'objective_metric_shared_across_tasks' => ['flow_objective_contracts'],
      'objective_unlinked' => ['flow_objective_links', 'flow_objective_contracts', 'flow_objective_actions'],
      'objective_actor_spec_missing' => ['flow_objective_contracts', 'flow_objective_actions'],
      'objective_collect_series_incomplete' => ['flow_objective_contracts'],
      'objective_item_spec_missing' => ['flow_objective_contracts', 'content_items'],
      'objective_location_spec_missing' => ['flow_objective_contracts', 'flow_objective_actions'],
      'objective_orphan_task' => ['flow_objective_links'],
      'storyline_objective_contract_invalid' => ['flow_objective_contracts'],
      'quest_objective_missing' => ['flow_tasks_have_objectives'],
      'request_target_unknown' => ['flow_choice_contracts', 'flow_validation'],
      'quest_metadata_invalid' => ['flow_validation'],
      'quest_metadata_default_used' => ['flow_validation'],
      'reward_item_spec_missing' => ['flow_task_rows', 'flow_validation'],
      'story_impact_target_unknown' => ['flow_validation'],
      'prerequisite_item_unknown' => ['flow_validation'],
      'canonical_item_definition_invalid' => ['content_items', 'content_items_canonical', 'canonical_validation'],
      'item_flow_acquisition_missing' => ['content_items', 'flow_validation'],
      'item_flow_use_missing' => ['content_items', 'flow_validation'],
      'quest_dependency_demand_invalid' => ['flow_validation'],
      'quest_dependency_non_countable_quantity' => ['flow_validation'],
      'quest_dependency_reward_quantity_invalid' => ['flow_validation'],
      'quest_dependency_distinct_identity_missing' => ['flow_validation'],
      'quest_dependency_actor_count_metric_missing' => ['flow_validation'],
      'structure_validator_failed' => ['flow_validation'],
      'draft_materialization' => ['flow_validation'],
      'validation_refresh_failed' => ['flow_validation'],
      'validation_failed' => ['flow_validation'],
      'storyline_dependency_composition_unavailable' => ['canonical_validation', 'flow_validation'],
      'storyline_questline_node_id_required' => ['flow_task_rows', 'flow_validation'],
      'storyline_quest_goal_invalid' => ['flow_task_rows', 'flow_tasks_have_objectives', 'flow_validation'],
      'storyline_quest_captures_invalid' => ['flow_task_rows', 'flow_validation'],
      'storyline_quest_capture_contract_invalid' => ['flow_task_rows', 'flow_validation'],
      'storyline_definition_validation' => ['flow_validation'],
      'linked_quest_pin_unavailable' => ['flow_validation'],
      'linked_quest_template_missing' => ['flow_task_rows', 'flow_validation'],
      'storyline_template_not_found' => ['flow_validation'],
      'DCV_AUTHORED_ROOM_NOT_IN_DISTRICT' => ['content_room_bindings'],
      'dcv_authored_room_not_in_district' => ['content_room_bindings'],
      'DCV_CANONICAL_ROOM_MISSING' => ['content_room_bindings'],
      'DCV_OBJECTIVE_NONCOUNT_REQUIRED' => ['flow_objective_contracts'],
      'DCV_OBJECTIVE_TYPE_FIELD_CONFLICT' => ['flow_objective_contracts'],
      'DCV_OBJ_PLAYABILITY_LOCATION_ANCHOR_NEXT_STEP_MISMATCH' => ['flow_objective_actions'],
      'DCV_OBJ_PLAYABILITY_MISSING_ACTION_ANCHOR' => ['flow_objective_actions'],
      'DCV_OBJ_PLAYABILITY_MISSING_NEXT_STEP' => ['flow_objective_actions'],
      'DCV_OBJ_PLAYABILITY_MISSING_TARGET_ALIASES' => ['flow_objective_actions'],
      'DCV_OBJ_PLAYABILITY_MISSING_TARGET_LABEL' => ['flow_objective_actions'],
      'DCV_OBJ_PLAYABILITY_MISSING_WAYFINDING_HINT' => ['flow_objective_actions'],
      'DCV_OBJ_PLAYABILITY_NONSTANDARD_LOCATION_FIELD' => ['flow_objective_actions'],
      'DCV_OBJ_PLAYABILITY_NONSTANDARD_TARGET_FIELD' => ['flow_objective_actions'],
      'DCV_OBJ_PLAYABILITY_TARGET_FIELD_CONFLICT' => ['flow_objective_actions'],
      'DCV_NAV_INDEX_LOAD_ERROR' => ['flow_validation', 'world_district_placement'],
      'DCV_NAV_ENTRY_DISTRICT_MISSING' => ['flow_validation', 'world_district_placement', 'content_dungeons'],
      'DCV_NAV_CONNECTOR_SOURCE_INVALID' => ['flow_validation', 'world_district_placement'],
      'DCV_NAV_CONNECTOR_TARGET_DISTRICT_MISSING' => ['flow_validation', 'world_district_placement', 'content_dungeons'],
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_MISSING_ACTOR' => ['content_actors'],
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_MISSING_CONTACT' => ['content_actors'],
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_MISSING_REGISTRY_TYPE' => ['content_actors'],
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_ACTOR_MISMATCH' => ['content_actors'],
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_ENTITY_TYPE_INVALID' => ['content_actors'],
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_REQUIRED_FLAG' => ['content_actors'],
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_MISSING_LOCATION' => ['content_scene_district_links', 'content_dungeons'],
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_LOCATION_MISMATCH' => ['content_scene_district_links', 'content_dungeons'],
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_LOCATION_UNANCHORED' => ['content_scene_district_links', 'content_dungeons'],
      'DCV_STORYLINE_ASSET_CHAPTER_UNKNOWN' => ['definition_chapter', 'flow_scene_rows'],
      'DCV_STORYLINE_CONTACT_CHAPTER_UNKNOWN' => ['definition_chapter', 'content_actors'],
      'DCV_STORYLINE_ENTRY_BROKER_REQUIRED' => ['content_actors'],
      'DCV_STORYLINE_ENTRY_BROKER_ROLE' => ['content_actors'],
      'DCV_STORYLINE_ENTRY_BROKER_UNKNOWN' => ['content_actors'],
      'DCV_STORYLINE_ENTRY_CHAPTER_UNKNOWN' => ['definition_chapter'],
      'DCV_STORYLINE_ENTRY_LOCATION_CHAPTER_MISMATCH' => ['content_scene_district_links', 'definition_chapter'],
      'DCV_STORYLINE_ENTRY_SCENE_CHAPTER_MISMATCH' => ['flow_scene_rows', 'definition_chapter'],
      'DCV_STORYLINE_PRIMARY_CHAPTER_MISMATCH' => ['definition_chapter'],
      'DCV_NARRATIVE_ANNOTATION_UNKNOWN_SCENE' => ['flow_scene_rows', 'definition_scene'],
      'DCV_NARRATIVE_CONFLICT' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_ACTORS_MISSING' => ['content_conflicts', 'content_actors'],
      'DCV_NARRATIVE_CONFLICT_ARC_MISSING' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_ESCALATION_OUT_OF_ORDER' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_ESCALATION_UNKNOWN' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_ID_INVALID' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_INTRODUCTION_MISSING' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_INTRODUCTION_UNKNOWN' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_OUTCOMES_INVALID' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_RESOLUTION_OUT_OF_ORDER' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_RESOLUTION_REQUIRED' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_RESOLUTION_UNKNOWN' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_RESOLVED_BEFORE_INTRODUCTION' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_STATUS_INVALID' => ['content_conflicts'],
      'DCV_NARRATIVE_CONFLICT_UNKNOWN_ACTOR' => ['content_conflicts', 'content_actors'],
      'DCV_NARRATIVE_CONFLICT_UNRESOLVED' => ['content_conflicts'],
      'DCV_NARRATIVE_DUPLICATE_CHAPTER_ORDER' => ['definition_chapter'],
      'DCV_NARRATIVE_DUPLICATE_SCENE_ORDER' => ['flow_scene_rows', 'definition_scene'],
      'DCV_NARRATIVE_EMPTY_CHAPTER' => ['definition_chapter', 'flow_scene_rows'],
      'DCV_NARRATIVE_FORESHADOW_TARGET_NOT_LATER' => ['flow_scene_rows'],
      'DCV_NARRATIVE_FORESHADOW_TARGET_UNKNOWN' => ['flow_scene_rows', 'definition_scene'],
      'DCV_NARRATIVE_RELATIONSHIP_DISCONTINUITY' => ['content_actors'],
      'DCV_NARRATIVE_RELATIONSHIP_SCORE_INVALID' => ['content_actors'],
      'DCV_NARRATIVE_RELATIONSHIP_UNKNOWN_ACTOR' => ['content_actors'],
      'DCV_NARRATIVE_UNKNOWN_ACTOR' => ['content_actors'],
      'DCV_NARRATIVE_WARNING' => ['flow_validation'],
    ];
  }

  /**
   * Returns deferred check IDs for one warning code.
   *
   * @return array<int, string>
   */
  public static function deferredChecksForWarningCode(string $code): array {
    return self::deferrableWarningCodeChecks()[$code] ?? [];
  }

  /**
   * Extracts validation codes from a finding code and message prefixes.
   *
   * @return array<int, string>
   */
  private static function extractFindingCodes(string $message, string $code = ''): array {
    $codes = [];
    $code = trim($code);
    if ($code !== '') {
      $codes[$code] = TRUE;
    }
    if (preg_match('/^\[([A-Z0-9_]+)\]/', $message, $matches) === 1) {
      $codes[$matches[1]] = TRUE;
    }
    if (preg_match('/^([A-Z][A-Z0-9_]{2,})\s*:\s*/', $message, $matches) === 1) {
      $codes[$matches[1]] = TRUE;
    }
    if (preg_match_all('/DCV_[A-Z0-9_]+/', $message, $matches) > 0) {
      foreach ($matches[0] as $match) {
        $codes[$match] = TRUE;
      }
    }
    return array_keys($codes);
  }

  /**
   * Deferred check IDs that cover one warning finding.
   *
   * @return array<int, string>
   */
  public static function deferredChecksForWarningFinding(string $stage_key, string $message, string $code = ''): array {
    return self::deferrableCheckIdsForFinding($stage_key, $message, $code);
  }

  /**
   * Deferred checklist IDs stored on one draft payload.
   *
   * @return array<string, array<int, string>>
   */
  public static function deferredChecksForDraft(array $draft): array {
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $architecture = is_array($flow['narrative_architecture'] ?? NULL) ? $flow['narrative_architecture'] : [];
    $deferred = [];
    foreach ((array) ($architecture['deferred_checks'] ?? []) as $id) {
      if (is_string($id) && trim($id) !== '') {
        $deferred[trim($id)] = TRUE;
      }
    }
    return $deferred;
  }

  /**
   * Deferrable check IDs that own one validation finding.
   *
   * @return array<int, string>
   */
  private static function deferrableCheckIdsForFinding(string $stage_key, string $message, string $code = ''): array {
    $mapped = [];
    foreach (self::extractFindingCodes($message, $code) as $candidate) {
      foreach (self::deferrableWarningCodeChecks()[$candidate] ?? [] as $check_id) {
        $mapped[$check_id] = TRUE;
      }
    }
    if ($mapped !== []) {
      return array_keys($mapped);
    }
    $text = strtolower($message . ' ' . $code);
    if ($stage_key === 'structure') {
      if ($code !== '') {
        if (str_starts_with($code, 'chapter_')) {
          return ['definition_chapter'];
        }
        if (str_starts_with($code, 'scene_')) {
          if (in_array($code, ['scene_foreshadow_cycle', 'scene_unreachable', 'scene_trigger_invalid', 'scene_trigger_ref_unknown'], TRUE)) {
            return ['flow_scene_rows', 'flow_validation', 'definition_scene'];
          }
          return ['flow_scene_rows', 'definition_scene'];
        }
        if (str_starts_with($code, 'branch_choice_') || str_starts_with($code, 'choice_')) {
          if (str_contains($code, 'trigger')) {
            return ['flow_branch_triggers', 'flow_choice_contracts'];
          }
          return ['flow_choice_contracts'];
        }
        if (str_starts_with($code, 'task_')) {
          if (str_contains($code, 'unlock')) {
            return ['flow_task_unlocks'];
          }
          if (str_contains($code, 'scene')) {
            return ['flow_task_scene_links', 'flow_task_rows'];
          }
          if (str_contains($code, 'goal')) {
            return ['flow_task_rows', 'flow_tasks_have_objectives'];
          }
          return ['flow_task_rows'];
        }
        if (str_starts_with($code, 'objective_') || str_starts_with($code, 'composite_')) {
          if (str_contains($code, 'type') || str_contains($code, 'contract') || str_contains($code, 'quantity') || str_contains($code, 'children')) {
            return ['flow_objective_contracts'];
          }
          return ['flow_objective_links', 'flow_objective_contracts', 'flow_objective_actions'];
        }
        if (str_starts_with($code, 'approach_')) {
          if (str_contains($code, 'without_objectives') || str_contains($code, 'objective')) {
            return ['flow_tasks_have_objectives', 'flow_objective_links'];
          }
          return ['flow_task_rows', 'flow_validation'];
        }
        if (in_array($code, ['orphan_reference'], TRUE) && str_contains($text, 'scene')) {
          return ['flow_scene_rows', 'definition_scene'];
        }
        if (in_array($code, ['quest_metadata_invalid', 'story_impact_target_unknown', 'prerequisite_item_unknown'], TRUE)) {
          return ['flow_validation'];
        }
      }
      return ['flow_validation'];
    }
    if ($stage_key === 'definition_completeness') {
      if (str_contains($text, 'synopsis')) {
        return ['definition_synopsis'];
      }
      if (str_contains($text, 'level range')) {
        return ['definition_level_range'];
      }
      if (str_contains($text, 'storyline goal')) {
        return ['definition_goal'];
      }
      if (str_contains($text, 'at least one storyline chapter')) {
        return ['definition_chapter'];
      }
      if (str_contains($text, 'at least one storyline scene')) {
        return ['definition_scene'];
      }
      return [];
    }
    if ($stage_key === 'world_placement') {
      return ['world_district_placement'];
    }
    if ($stage_key === 'authored_questline_edges') {
      return ['flow_task_unlocks', 'flow_validation'];
    }
    if ($stage_key === 'schema') {
      return ['flow_validation'];
    }
    if ($stage_key === 'storyline_dependencies') {
      return ['canonical_validation', 'flow_validation'];
    }
    if ($stage_key === 'cross_references') {
      if (str_contains($text, 'contact') || str_contains($text, 'quest giver') || str_contains($text, 'broker')) {
        return ['content_actors'];
      }
      if (str_contains($text, 'asset') || str_contains($text, 'scene')) {
        return ['flow_scene_rows', 'definition_scene', 'flow_validation'];
      }
      if (str_contains($text, 'district') || str_contains($text, 'location')) {
        return ['content_scene_district_links', 'content_dungeons'];
      }
      if (str_contains($text, 'item')) {
        return ['content_items'];
      }
      if (str_contains($text, 'chapter')) {
        return ['definition_chapter'];
      }
      if (str_contains($text, 'quest')) {
        return ['flow_task_rows', 'flow_validation'];
      }
      return ['flow_validation'];
    }
    if ($stage_key === 'navigation_progression') {
      if (str_contains($text, 'district') || str_contains($text, 'entry_dungeon')) {
        return ['world_district_placement', 'content_dungeons', 'flow_validation'];
      }
      if (str_contains($text, 'connector') || str_contains($text, 'source_type') || str_contains($text, 'source_id')) {
        return ['world_district_placement', 'flow_validation'];
      }
      if (str_contains($text, 'room') || str_contains($text, 'dungeon') || str_contains($text, 'topology')) {
        return ['world_district_placement', 'flow_validation'];
      }
    }
    if ($stage_key === 'district_contracts') {
      if (str_contains($text, 'room')) {
        return ['content_room_bindings', 'content_dungeons'];
      }
      if (str_contains($text, 'scene')) {
        return ['content_scene_district_links', 'definition_scene'];
      }
      return ['content_dungeons', 'world_district_placement'];
    }
    if ($stage_key === 'entity_linkage') {
      if (str_contains($text, 'actor') || str_contains($text, 'contact')) {
        return ['content_actors'];
      }
      if (str_contains($text, 'institution')) {
        return ['content_institutions'];
      }
      if (str_contains($text, 'item')) {
        return ['content_items'];
      }
      if (str_contains($text, 'location') || str_contains($text, 'district') || str_contains($text, 'scene')) {
        return ['content_scene_district_links', 'content_dungeons'];
      }
      return ['content_actors', 'flow_validation'];
    }
    if ($stage_key === 'entity_type_contracts') {
      if (str_contains($text, 'actor') || str_contains($text, 'contact')) {
        return ['content_actors'];
      }
      if (str_contains($text, 'institution')) {
        return ['content_institutions'];
      }
      if (str_contains($text, 'item')) {
        return ['content_items'];
      }
      if (str_contains($text, 'objective')) {
        return ['flow_objective_contracts'];
      }
      if (str_contains($text, 'task') || str_contains($text, 'quest')) {
        return ['flow_task_rows'];
      }
      if (str_contains($text, 'district') || str_contains($text, 'location')) {
        return ['content_dungeons', 'content_scene_district_links'];
      }
      return ['flow_validation'];
    }
    if (in_array($stage_key, ['questline_progression', 'narrative_analysis', 'navigation_progression', 'objective_control_chain', 'task_contracts', 'objective_playability'], TRUE)) {
      if (str_contains($text, 'trigger') || str_contains($text, 'source_id') || str_contains($text, 'names no objective')) {
        return ['flow_branch_triggers', 'flow_choice_contracts'];
      }
      if (str_contains($text, 'choice') || str_contains($text, 'branch')) {
        return ['flow_choice_contracts'];
      }
      if (str_contains($text, 'objective')) {
        if (str_contains($text, 'at least one objective') || str_contains($text, 'no objective')) {
          return ['flow_tasks_have_objectives'];
        }
        if (str_contains($text, 'action') || str_contains($text, 'anchor') || str_contains($text, 'next_step')) {
          return ['flow_objective_actions'];
        }
        if (str_contains($text, 'contract') || str_contains($text, 'type') || str_contains($text, 'description')) {
          return ['flow_objective_contracts'];
        }
        return ['flow_objective_links', 'flow_objective_contracts', 'flow_objective_actions'];
      }
      if (str_contains($text, 'unlock')) {
        return ['flow_task_unlocks'];
      }
      if (str_contains($text, 'scene')) {
        return ['flow_scene_rows', 'flow_task_scene_links'];
      }
      if (str_contains($text, 'task')) {
        return ['flow_task_rows', 'flow_task_scene_links', 'flow_tasks_have_objectives'];
      }
      return ['flow_validation'];
    }
    if ($stage_key === 'authored_room_district_bindings') {
      if (str_contains($text, 'not placed in district') || str_contains($text, 'dcv_authored_room_not_in_district')) {
        return ['content_room_bindings'];
      }
      if (str_contains($text, 'scene') || str_contains($text, 'district')) {
        return ['content_scene_district_links'];
      }
      return [];
    }
    if ($stage_key === 'actor_character_sheets') {
      if (str_contains($text, 'character sheet') || str_contains($text, 'sheet')) {
        return ['content_actor_sheets'];
      }
      if (str_contains($text, 'institution')) {
        return ['content_institutions', 'content_institution_members', 'content_actor_institutions'];
      }
      return ['content_actors'];
    }
    if ($stage_key === 'district_room_validation') {
      if (str_contains($text, 'room')) {
        return ['content_room_bindings'];
      }
      if (str_contains($text, 'scene')) {
        return ['content_scene_district_links', 'definition_scene'];
      }
      if (str_contains($text, 'district')) {
        return ['content_dungeons'];
      }
      return ['content_dungeons', 'content_room_bindings'];
    }
    return [];
  }

  /**
   * Whether a finding is covered by an explicitly deferred check.
   */
  private static function findingCoveredByDeferredCheck(string $stage_key, string $message, string $code, array $deferred): bool {
    foreach (self::deferrableCheckIdsForFinding($stage_key, $message, $code) as $check_id) {
      if (isset($deferred[$check_id])) {
        return TRUE;
      }
    }
    $text = strtolower($message . ' ' . $code);
    $generic = [
      'content_scene_district_links' => ['not linked to a district', 'scene_location_missing', 'unbound scene'],
      'flow_branch_triggers' => ['missing its trigger source_id', 'names no objective', 'choice_trigger_source_missing'],
      'definition_synopsis' => ['storyline synopsis is required', 'synopsis is required'],
      'definition_level_range' => ['storyline level range is required', 'level range is required'],
      'definition_goal' => ['storyline goal is required', 'goal is required'],
      'definition_chapter' => ['at least one storyline chapter is required'],
      'definition_scene' => ['at least one storyline scene is required'],
      'content_actors' => ['storyline has no primary quest giver', 'storyline_entry_quest_giver_missing'],
      'content_items' => ['storyline has no items', 'storyline_optional_items_missing'],
      'content_items_canonical' => [
        'storyline_optional_items_missing',
        'is unpublished; canonical item validation is not evaluated yet',
        'is draft-local; canonical item validation is unavailable',
        'is quarantined in the canonical item library',
      ],
      'canonical_validation' => [
        'is unpublished; canonical item validation is not evaluated yet',
        'is draft-local; canonical item validation is unavailable',
        'is quarantined in the canonical item library',
        'is draft-local and not yet canonicalized',
        'is quarantined',
        'is retired and cannot be published',
      ],
      'content_actor_sheets' => ['does not have a current character sheet', 'character sheet is missing'],
    ];
    foreach ($generic as $check_id => $needles) {
      if (!isset($deferred[$check_id])) {
        continue;
      }
      foreach ($needles as $needle) {
        if (str_contains($text, $needle)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Removes validation findings and messages covered by deferred checks.
   *
   * @param array<string, array<string, mixed>> $stages
   * @param array<string, bool> $deferred
   *
   * @return array<string, array<string, mixed>>
   */
  private static function filterDeferredFindings(array $stages, array $deferred): array {
    if ($deferred === []) {
      return $stages;
    }
    foreach ($stages as $stage_key => &$stage) {
      if (!is_array($stage)) {
        continue;
      }
      $dropped = [];
      $dropped_messages = [];
      if (isset($stage['findings'])) {
        $kept_findings = [];
        foreach ((array) $stage['findings'] as $finding) {
          if (!is_array($finding)) {
            continue;
          }
          $message = trim((string) ($finding['message'] ?? ''));
          $code = (string) ($finding['code'] ?? '');
          if ($message !== '' && self::findingCoveredByDeferredCheck((string) $stage_key, $message, $code, $deferred)) {
            $dropped[$message] = TRUE;
            $dropped_messages[$message] = TRUE;
            continue;
          }
          $kept_findings[] = $finding;
        }
        $stage['findings'] = $kept_findings;
      }
      foreach (['errors', 'warnings'] as $field) {
        $kept = [];
        foreach ((array) ($stage[$field] ?? []) as $message) {
          if (!is_string($message) || trim($message) === '') {
            continue;
          }
          $trimmed = trim($message);
          if (isset($dropped_messages[$trimmed])
            || self::findingCoveredByDeferredCheck((string) $stage_key, $message, '', $deferred)) {
            $dropped[$trimmed] = TRUE;
            continue;
          }
          $kept[] = $message;
        }
        $stage[$field] = $kept;
      }
      if ($dropped !== []) {
        $stage['warning_count'] = count((array) ($stage['warnings'] ?? []));
        $stage['error_count'] = count((array) ($stage['errors'] ?? []));
        $stage['valid'] = $stage['error_count'] === 0;
      }
    }
    unset($stage);
    return $stages;
  }

  /**
   * Deferrable checklist rows backed by institution reference warnings.
   *
   * @return array<string, array{label: string, codes: string[]}>
   */
  private static function institutionReferenceWarningGroups(): array {
    return [
      'content_institution_seats' => [
        'label' => 'Every institution has a seat reference',
        'codes' => ['institution_seat_missing', 'institution_seat_unknown'],
      ],
      'content_institution_leaders' => [
        'label' => 'Every institution has a leader reference',
        'codes' => ['institution_leader_missing', 'institution_leader_unknown', 'institution_leader_not_member'],
      ],
    ];
  }

  public function __construct(
    protected Connection $database,
    protected StorylineManagerService $storylineManager,
    protected AccountProxyInterface $currentUser,
    protected UuidInterface $uuid,
    protected TimeInterface $time,
    protected ?DefinitionSchemaValidator $draftValidator = NULL,
    protected ?CanonicalQuestTemplateService $questTemplates = NULL,
    protected ?ObjectiveTypeService $objectiveTypes = NULL,
    protected ?CanonicalDefinitionService $definitions = NULL,
    protected ?InstitutionLibraryService $institutionLibrary = NULL,
    protected ?CharacterCreationGmService $characters = NULL,
    protected ?EditorWarningReview $warningReview = NULL,
    protected ?ActorDefinitionMirror $actorMirror = NULL,
    protected ?StateInterface $state = NULL,
    protected ?ObjectImageValidationService $imageValidation = NULL,
    protected ?StorylineDraftIdIntegrityService $idIntegrity = NULL,
    protected ?QuestDependencyProjectionService $questDependencies = NULL,
    protected ?QuestStructureValidatorService $structureValidator = NULL,
    protected ?GeneratedImageRepository $generatedImages = NULL,
  ) {}

  /**
   * Mirror explicit scenes into the validator's legacy journal_entries read path.
   */
  private function draftForStructureValidator(array $draft): array {
    if (is_array($draft['payload'] ?? NULL)) {
      $draft['payload'] = $this->payloadForStructureValidator($draft['payload']);
    }
    return $draft;
  }

  /**
   * Project explicit scenes as legacy journal_entries for validator compatibility.
   */
  private function payloadForStructureValidator(array $payload): array {
    $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : NULL;
    if ($flow === NULL || !isset($flow['scenes']) || !is_array($flow['scenes'])) {
      return $payload;
    }
    $payload['process_flow']['journal_entries'] = array_values(array_filter($flow['scenes'], 'is_array'));
    return $payload;
  }

  /**
   * Lazy structural validator so legacy fixtures without the service still build.
   */
  private function structureValidator(): QuestStructureValidatorService {
    if (!isset($this->structureValidator)) {
      $dependencies = isset($this->questDependencies)
        ? $this->questDependencies
        : (isset($this->definitions) ? new QuestDependencyProjectionService($this->definitions) : NULL);
      $this->structureValidator = new QuestStructureValidatorService(
        NULL,
        isset($this->objectiveTypes) ? $this->objectiveTypes : NULL,
        isset($this->definitions) ? $this->definitions : NULL,
        isset($this->idIntegrity) ? $this->idIntegrity : NULL,
        $dependencies,
      );
    }
    return $this->structureValidator;
  }

  /**
   * Scoped structural findings and task playability for one draft payload.
   */
  private function structureValidation(array $draft, string $profile = 'editing'): array {
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    try {
      $result = $this->structureValidator()->validateDraft($this->draftForStructureValidator($draft), $profile);
    }
    catch (\Throwable $exception) {
      return [
        'findings' => [[
          'code' => 'structure_validator_failed',
          'severity' => 'error',
          'path' => '',
          'message' => 'Structural validation failed: ' . $exception->getMessage(),
        ]],
        'bindings' => [],
        'playable_tasks' => [],
        'task_playability' => [],
        'completeness_percent' => 0,
      ];
    }
    return [
      'findings' => array_values(array_filter((array) ($result['findings'] ?? []), 'is_array')),
      'bindings' => is_array($result['bindings'] ?? NULL) ? $result['bindings'] : [],
      'playable_tasks' => array_values(array_filter((array) ($result['playable_tasks'] ?? []), 'is_string')),
      'task_playability' => is_array($result['task_playability'] ?? NULL) ? $result['task_playability'] : [],
      'completeness_percent' => (int) ($result['completeness_percent'] ?? 0),
    ];
  }

  /**
   * Whether the stored validation bindings match the current catalog state.
   */
  private function bindingsMatchStored(array $draft, array $stored): bool {
    try {
      $current = $this->structureValidator()->bindings($this->draftForStructureValidator($draft));
    }
    catch (\Throwable $exception) {
      return FALSE;
    }
    return $current == $stored;
  }


  /**
   * Applies validation profile blocking rules and normalizes stage findings.
   *
   * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>, 2: array<int, string>}
   */
  private static function normalizeStageSummaries(
    array $stages,
    string $profile,
    array $validated_stages,
    array $pending_publication,
    array $pending_messages,
    array $pending_stage,
    array $warnings,
  ): array {
    $stage_summaries = [];
    $blocking_errors = [];
    foreach ($stages as $stage_key => $stage_result) {
      $errors = array_values(array_filter((array) ($stage_result['errors'] ?? []), static fn($error): bool => is_string($error) && trim($error) !== ''));
      $stage_warnings = array_values(array_filter((array) ($stage_result['warnings'] ?? []), static fn($warning): bool => is_string($warning) && trim($warning) !== ''));
      $stage_pending = [];
      if ($pending_messages !== []) {
        $errors = array_values(array_filter(
          $errors,
          static fn(string $message): bool => !isset($pending_messages[$message]),
        ));
        $stage_pending = array_values(array_filter(
          $pending_publication,
          static fn(array $entry): bool => ($pending_stage[$entry['message'] ?? ''] ?? '') === (string) $stage_key,
        ));
      }
      $downgraded_messages = [];
      if (!self::stageIsBlocking((string) $stage_key, $profile, $validated_stages)) {
        $edit_blocking_messages = [];
        if ($profile === 'editing') {
          foreach ((array) ($stage_result['findings'] ?? []) as $finding) {
            if (!is_array($finding) || !in_array((string) ($finding['code'] ?? ''), self::EDITING_BLOCKING_FINDING_CODES, TRUE)) {
              continue;
            }
            $message = trim((string) ($finding['message'] ?? ''));
            if ($message !== '') {
              $edit_blocking_messages[$message] = TRUE;
            }
          }
        }
        $promoted_errors = [];
        $remaining_errors = [];
        foreach ($errors as $error) {
          if (isset($edit_blocking_messages[trim($error)])) {
            $promoted_errors[] = $error;
          }
          else {
            $remaining_errors[] = $error;
          }
        }
        $blocking_errors = array_merge($blocking_errors, $promoted_errors);
        $errors = array_values(array_unique($promoted_errors));
        foreach ($remaining_errors as $error) {
          $downgraded_messages[trim($error)] = TRUE;
        }
        $stage_warnings = array_values(array_unique(array_merge($stage_warnings, $remaining_errors)));
      }
      else {
        $blocking_errors = array_merge($blocking_errors, $errors);
      }
      $warnings = array_merge($warnings, $stage_warnings);
      $error_messages = array_fill_keys(array_map('trim', $errors), TRUE);
      $stage_findings = array_map(
        static function (array $finding) use ($downgraded_messages, $error_messages, $stage_key): array {
          $message = trim((string) ($finding['message'] ?? ''));
          if (($finding['severity'] ?? 'error') !== 'warning'
            && isset($downgraded_messages[$message])
            && !isset($error_messages[$message])) {
            $finding['severity'] = 'warning';
          }
          return $finding + [
            'route' => self::FINDING_FIX_ROUTES[(string) ($finding['code'] ?? '')]
              ?? self::STAGE_FIX_ROUTES[(string) $stage_key]
              ?? 'unclassified',
          ];
        },
        array_values(array_filter((array) ($stage_result['findings'] ?? []), 'is_array')),
      );
      $stage_summaries[] = [
        'stage' => (string) $stage_key,
        'route' => self::STAGE_FIX_ROUTES[(string) $stage_key] ?? 'unclassified',
        'valid' => $errors === [],
        'error_count' => count($errors),
        'warning_count' => count($stage_warnings),
        'errors' => $errors,
        'warnings' => $stage_warnings,
        'pending_publication' => $stage_pending,
        'findings' => $stage_findings,
      ];
    }
    return [$stage_summaries, $blocking_errors, $warnings];
  }

  /**
   * Legacy stage findings normalized into the scoped finding shape.
   *
   * @param array<int, array<string, mixed>> $stage_summaries
   *
   * @return array<int, array<string, mixed>>
   */
  private static function legacyScopedFindings(array $stage_summaries): array {
    $findings = [];
    $seen = [];
    foreach ($stage_summaries as $stage) {
      $stage_key = (string) ($stage['stage'] ?? '');
      foreach ((array) ($stage['findings'] ?? []) as $finding) {
        if (!is_array($finding)) {
          continue;
        }
        $message = (string) ($finding['message'] ?? '');
        $severity = ($finding['severity'] ?? 'error') === 'warning' ? 'warning' : 'error';
        $normalized = $finding + [
          'code' => '',
          'severity' => $severity,
          'path' => '',
          'message' => $message,
        ];
        $normalized['severity'] = $severity;
        $normalized['path'] = (string) ($finding['path'] ?? '');
        $normalized['stage'] = $stage_key;
        $findings[] = $normalized;
        $seen[$severity . ':' . $message] = TRUE;
      }
      foreach ((array) ($stage['warnings'] ?? []) as $warning) {
        $message = (string) $warning;
        if ($message === '' || isset($seen['warning:' . $message])) {
          continue;
        }
        $seen['warning:' . $message] = TRUE;
        $findings[] = [
          'code' => '',
          'severity' => 'warning',
          'path' => '',
          'stage' => $stage_key,
          'message' => $message,
        ];
      }
      foreach ((array) ($stage['errors'] ?? []) as $error) {
        $message = (string) $error;
        if ($message === '' || isset($seen['error:' . $message])) {
          continue;
        }
        $seen['error:' . $message] = TRUE;
        $findings[] = [
          'code' => '',
          'severity' => 'error',
          'path' => '',
          'stage' => $stage_key,
          'message' => $message,
        ];
      }
    }
    return $findings;
  }

  private function dependencyProjection(): QuestDependencyProjectionService {
    return $this->questDependencies ??= new QuestDependencyProjectionService(
      $this->definitions,
    );
  }

  /**
   * Library characters whose definition is retired: not offered, not bound.
   *
   * @return array<string, true>
   */
  private function retiredLibraryCharacters(): array {
    if ($this->definitions === NULL) {
      throw new \LogicException('storyline_library_definitions_unavailable');
    }
    return $this->definitions->retiredDefinitionIds('actor');
  }

  /**
   * Describe the exact operation objects accepted by the draft authority.
   */
  public static function operationContractDescription(): string {
    return 'Each item must use one exact shape: '
      . '{"type":"set","path":"/json/pointer","value":...}; '
      . '{"type":"append","path":"/collection","value":...}; '
      . '{"type":"replace","path":"/collection","match":{"field":"id_field","value":"id"},"value":...}; '
      . '{"type":"patch","path":"/collection","match":{"field":"id_field","value":"id"},"value":{"changed_field":"new value"}}; '
      . '{"type":"remove","path":"/collection","match":{"fields":{"id_field":"id","second_field":"value"}}}; '
      . '{"type":"move","path":"/collection","match":{"field":"id_field","value":"id"},"to_index":0}. '
      . 'The key is type, never operation or op. Paths are RFC 6901 JSON pointers. '
      . 'Use only paths present in the grounded storyline payload. A set path points to a property whose parent already exists. '
      . 'Append paths may point to a schema-declared collection omitted from the payload because it has no rows yet. '
      . 'New append rows may omit their generated identity fields: the authority allocates them before validation. '
      . 'An append may include an internal key, for example {"type":"append","path":"/objects/actors/generation_specs","key":"guide","value":{"role":"guide","display_name":"Ena"}}. '
      . 'Link new rows in the same batch with {"$draft_ref":"guide.actor_id"} as a field value; forward references are supported. Keys and references are internal, never author decisions. '
      . 'Appending an actor relationship for a pair already saved in the draft merges the supplied fields into that row, preserving omitted fields. '
      . 'Replace, patch, remove, and move paths point to an existing collection. '
      . 'Patch merges a nonempty object of changed fields into the matched row, preserving every other field. Prefer patch for renaming or editing a few row fields; never resend whole rows for those edits. '
      . 'A match must identify exactly one row; when one field is not unique, use match.fields with enough exact field/value pairs to make it unique. '
      . 'Collection operation paths never add /- or an array index; set may address an existing row field by its grounded index.';
  }

  /**
   * Constrains model-authored paths and relationship endpoints before planning.
   */
  public static function draftOperationSchema(array $saved_actor_ids): array {
    $endpoints = [[
      'type' => 'object',
      'required' => ['$draft_ref'],
      'additionalProperties' => FALSE,
      'properties' => ['$draft_ref' => ['type' => 'string', 'pattern' => '^[a-zA-Z][a-zA-Z0-9_-]{0,63}\.actor_id$']],
    ]];
    if ($saved_actor_ids !== []) {
      $endpoints[] = ['type' => 'string', 'enum' => array_values(array_unique($saved_actor_ids))];
    }
    $relationship = self::loadAuthoringSchema()['$defs']['actor_relationship'];
    $relationship['properties']['source_actor_id'] = ['anyOf' => $endpoints];
    $relationship['properties']['target_actor_id'] = ['anyOf' => $endpoints];
    $patch = array_diff_key($relationship, ['required' => TRUE]);
    $patch['properties'] = array_diff_key($patch['properties'], ['source_actor_id' => TRUE, 'target_actor_id' => TRUE]);
    return [
      'type' => 'object',
      'required' => ['type', 'path'],
      'properties' => [
        'type' => ['enum' => array_keys(self::OPERATION_CONTRACT)],
        'path' => [
          'type' => 'string',
          'pattern' => '^/(?:' . implode('|', array_map(
            static fn(string $key): string => preg_quote($key, '/'),
            array_diff(array_keys(self::loadAuthoringSchema()['properties']), ['canonical_template']),
          )) . ')(?:/|$)',
          'description' => 'Use an exact path from the saved draft. Narrative beats are under /process_flow/narrative_architecture/beats.',
        ],
      ],
      'if' => [
        'required' => ['path', 'type'],
        'properties' => [
          'path' => ['const' => '/objects/actors/relationships'],
          'type' => ['enum' => ['append', 'patch', 'replace']],
        ],
      ],
      'then' => [
        'allOf' => [
          [
            'if' => ['properties' => ['type' => ['const' => 'append']]],
            'then' => ['required' => ['value'], 'properties' => ['value' => $relationship]],
          ],
          [
            'if' => ['properties' => ['type' => ['const' => 'patch']]],
            'then' => [
              'required' => ['match', 'value'],
              'properties' => [
                'match' => [
                  'type' => 'object',
                  'required' => ['fields'],
                  'additionalProperties' => FALSE,
                  'properties' => ['fields' => [
                    'type' => 'object',
                    'required' => ['source_actor_id', 'target_actor_id'],
                    'additionalProperties' => FALSE,
                    'properties' => [
                      'source_actor_id' => ['type' => 'string'],
                      'target_actor_id' => ['type' => 'string'],
                    ],
                  ]],
                ],
                'value' => $patch,
              ],
            ],
          ],
          [
            'if' => ['properties' => ['type' => ['const' => 'replace']]],
            'then' => ['required' => ['value'], 'properties' => ['value' => $relationship]],
          ],
        ],
      ],
    ];
  }

  /**
   * Warn when an authored unlocks_after is not what the engine derives.
   *
   * @return array<int, string>
   *   Non-blocking warnings.
   */
  private function validateAuthoredQuestlineEdgeProjection(array $payload, array $definition): array {
    $warnings = [];
    $quest_id_map = is_array($definition['metadata']['quest_id_map'] ?? NULL)
      ? $definition['metadata']['quest_id_map']
      : [];
    $scoped_to_raw = array_flip(array_filter($quest_id_map, 'is_string'));
    $projected_nodes = [];
    foreach (array_values(array_filter((array) ($definition['questline']['quest_nodes'] ?? []), 'is_array')) as $node) {
      $quest_id = trim((string) ($node['quest_id'] ?? ''));
      if ($quest_id !== '') {
        $projected_nodes[$quest_id] = $node;
      }
    }
    foreach (array_values(array_filter((array) ($payload['process_flow']['tasks'] ?? []), 'is_array')) as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      $scoped_id = $quest_id_map[$task_id] ?? $task_id;
      if ($task_id === '' || !isset($projected_nodes[$scoped_id])) {
        continue;
      }
      $authored = $this->normalizeCsvReferences($task['unlocks_after'] ?? []);
      $projected = array_values(array_map(
        fn(string $reference): string => $scoped_to_raw[$reference] ?? $reference,
        $this->normalizeCsvReferences($projected_nodes[$scoped_id]['unlocks_after'] ?? []),
      ));
      sort($authored);
      sort($projected);
      if ($authored !== [] && $authored !== $projected) {
        $warnings[] = "Task '{$task_id}' unlocks_after is not used; prerequisites are derived from the tasks and choices that lead to it. Clear it, or point an upstream task or choice at '{$task_id}'.";
      }
    }

    return array_values(array_unique($warnings));
  }

  /**
   * Findings about choices that the questline projection cannot express.
   *
   * These are causes: a choice that cannot be placed, and a continuation a
   * task's choices replaced. Both leave later tasks unreachable, so they are
   * reported ahead of the unreachable tasks they cause.
   *
   * @return array<int, array<string, mixed>>
   */
  private function authoredChoiceFindings(array $payload): array {
    $tasks = array_values(array_filter((array) ($payload['process_flow']['tasks'] ?? []), 'is_array'));
    $branch_rows = array_values(array_filter((array) ($payload['process_flow']['branch_choices'] ?? []), 'is_array'));
    $links = $this->linkTaskApproachesToBranchChoices($tasks, $branch_rows);
    $task_ids = array_fill_keys(array_map(static fn(array $task): string => trim((string) ($task['task_id'] ?? '')), $tasks), TRUE);
    $findings = [];
    $choice_targets = [];
    // What a measurable story state may name.
    $subjects = [
      'institution' => array_fill_keys(array_column(array_filter((array) ($payload['objects']['institutions'] ?? []), 'is_array'), 'institution_id'), TRUE),
      'actor' => array_fill_keys(array_column(array_filter((array) ($payload['objects']['actors']['generation_specs'] ?? []), 'is_array'), 'actor_id'), TRUE),
      'task' => $task_ids,
    ];
    $same_outcome = [];
    $approaches_by_id = [];
    foreach ($tasks as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      foreach (array_values(array_filter((array) ($task['approaches'] ?? []), 'is_array')) as $approach) {
        $approach_id = trim((string) ($approach['approach_id'] ?? ''));
        if ($approach_id !== '') {
          $approaches_by_id[$approach_id] = [
            'task_id' => $task_id,
            'decision_choice_id' => trim((string) ($approach['decision_choice_id'] ?? '')),
          ];
        }
      }
    }
    $choices_by_id = [];
    foreach (array_values(array_filter((array) ($payload['process_flow']['branch_choices'] ?? []), 'is_array')) as $choice) {
      $choice_id = trim((string) ($choice['choice_id'] ?? ''));
      if ($choice_id !== '') {
        $choices_by_id[$choice_id] = $choice;
      }
    }
    foreach ($approaches_by_id as $approach_id => $approach) {
      $linked = $approach['decision_choice_id'];
      if ($linked === '') {
        continue;
      }
      $choice = $choices_by_id[$linked] ?? NULL;
      $choice_approach = trim((string) ($choice['approach_id'] ?? ''));
      if ($choice === NULL || $choice_approach !== $approach_id) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'approach_decision_choice_conflict',
          'entity_type' => 'task_approach',
          'task_id' => $approach['task_id'],
          'approach_id' => $approach_id,
          'message' => sprintf("The way '%s' points at decision choice '%s', but that choice does not point back at the way.", $approach_id, $linked),
        ];
      }
    }
    foreach ($choices_by_id as $choice_id => $choice) {
      $choice_approach = trim((string) ($choice['approach_id'] ?? ''));
      if ($choice_approach === '') {
        continue;
      }
      $approach = $approaches_by_id[$choice_approach] ?? NULL;
      if ($approach === NULL || $approach['decision_choice_id'] !== '' && $approach['decision_choice_id'] !== $choice_id) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'approach_decision_choice_conflict',
          'entity_type' => 'branch_choice',
          'choice_id' => $choice_id,
          'approach_id' => $choice_approach,
          'message' => sprintf("The decision choice '%s' points at way '%s', but that way does not point back at the choice.", $choice_id, $choice_approach),
        ];
      }
    }
    foreach ($tasks as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      foreach (array_values(array_filter((array) ($task['approaches'] ?? []), 'is_array')) as $approach) {
        if (!isset($approach['rewards'])) {
          continue;
        }
        $approach_label = trim((string) ($approach['label'] ?? ''));
        try {
          QuestRewardContract::validate($approach['rewards'], $approach_label);
        }
        catch (\RuntimeException $exception) {
          $findings[] = [
            'severity' => 'error',
            'code' => 'approach_rewards_invalid',
            'entity_type' => 'task_approach',
            'task_id' => $task_id,
            'approach_id' => trim((string) ($approach['approach_id'] ?? '')),
            'message' => "The way '{$approach_label}' of task '{$task_id}' has an invalid replacement reward: " . $exception->getMessage(),
          ];
        }
      }
    }
    foreach ($branch_rows as $branch_index => $choice) {
      $source = trim((string) ($choice['source_task_id'] ?? ''));
      $label = trim((string) ($choice['label'] ?? ''));
      $when = $choice['trigger']['when'] ?? NULL;
      if (is_array($when) && isset($subjects[(string) ($when['subject_type'] ?? '')])
        && !isset($subjects[(string) $when['subject_type']][(string) ($when['subject_id'] ?? '')])) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'choice_state_subject_unknown',
          'choice_id' => trim((string) ($choice['choice_id'] ?? '')),
          'label' => $label,
          'message' => sprintf("The choice '%s' waits on %s '%s', which this storyline does not have. Name one of its %ss.", $label, (string) $when['subject_type'], (string) ($when['subject_id'] ?? ''), (string) $when['subject_type']),
        ];
      }
      // The same outcome written on several tasks is one storyline state.
      $terminal = $this->normalizeBranchTerminal($choice['terminal'] ?? FALSE);
      $target = trim((string) ($choice['target_task_id'] ?? ''));
      $linked = $links['branch_to_approach'][$branch_index] ?? NULL;
      if ($linked !== NULL && $target === '' && !$terminal) {
        $target = trim((string) ($linked['approach']['target_task_id'] ?? ''));
      }
      if ($source !== '' && $target !== '' && !$terminal) {
        $same_outcome[$target][$source] = $label;
      }
      if ($source === '') {
        continue;
      }
      if (!isset($task_ids[$source])) {
        $label = trim((string) ($choice['label'] ?? ''));
        $findings[] = [
          'severity' => 'error',
          'code' => 'choice_source_task_unknown',
          'choice_id' => trim((string) ($choice['choice_id'] ?? '')),
          'label' => $label,
          'message' => "The choice '{$label}' names a source task that does not exist ('{$source}'). Point it at an existing task, or leave its source empty to make it a storyline-wide choice.",
        ];
        continue;
      }
      $choice_targets[$source] ??= [];
      if (!$terminal) {
        $choice_targets[$source][$target] = TRUE;
      }
    }
    foreach ($tasks as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      $linked_branches = $links['by_task'][$task_id] ?? [];
      foreach (array_values(array_filter((array) ($task['approaches'] ?? []), 'is_array')) as $approach) {
        $approach_id = trim((string) ($approach['approach_id'] ?? ''));
        if ($approach_id === '' || isset($linked_branches[$approach_id]) || $task_id === '') {
          continue;
        }
        $terminal = $this->normalizeBranchTerminal($approach['terminal'] ?? FALSE);
        $target = trim((string) ($approach['target_task_id'] ?? ''));
        if ($terminal || $target === '' || $target === $task_id) {
          continue;
        }
        $label = trim((string) ($approach['label'] ?? ''));
        $same_outcome[$target][$task_id] = $label !== '' ? $label : $approach_id;
        $choice_targets[$task_id][$target] = TRUE;
      }
    }
    // An escort is lost when the one escorted is. A failed task opens
    // nothing, so the story needs to say where it goes from there.
    $failure_handled = [];
    foreach (array_filter((array) ($payload['process_flow']['branch_choices'] ?? []), 'is_array') as $choice) {
      $when = $choice['trigger']['when'] ?? NULL;
      if (is_array($when) && ($when['subject_type'] ?? '') === 'task' && ($when['measure'] ?? '') === 'failed') {
        $failure_handled[(string) ($when['subject_id'] ?? '')] = TRUE;
      }
    }
    $can_fail = [];
    foreach (array_filter((array) ($payload['process_flow']['objectives'] ?? []), 'is_array') as $objective) {
      if (($objective['type'] ?? '') === 'escort') {
        $can_fail[trim((string) ($objective['task_id'] ?? ''))] = TRUE;
      }
    }
    $last_task_id = $tasks === [] ? '' : trim((string) ($tasks[count($tasks) - 1]['task_id'] ?? ''));
    foreach ($tasks as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if (isset($can_fail[$task_id]) && !isset($failure_handled[$task_id]) && $task_id !== $last_task_id) {
        $findings[] = [
          'severity' => 'warning',
          'code' => 'task_failure_strands_story',
          'task_id' => $task_id,
          'message' => "Task '{$task_id}' is an escort, which fails when the one escorted is lost, and a failed task opens nothing after it. Say where the story goes then: add a storyline-wide choice (no source task) whose trigger has when {subject_type: task, subject_id: {$task_id}, measure: failed}, leading to the follow-up task.",
        ];
      }
    }
    foreach ($same_outcome as $target => $sources) {
      if (count($sources) >= 3) {
        $findings[] = [
          'severity' => 'warning',
          'code' => 'choice_outcome_repeated',
          'target_task_id' => (string) $target,
          'message' => sprintf(
            "%d tasks each carry their own choice leading to '%s' (%s). An outcome that can happen at any point is one storyline-wide choice: a single choice with no source task, with a story-state condition (trigger.when) when it can be measured. Replace the copies with it.",
            count($sources), (string) $target, implode('; ', array_slice(array_unique(array_values($sources)), 0, 3)),
          ),
        ];
      }
    }
    foreach ($tasks as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if (!isset($choice_targets[$task_id])) {
        continue;
      }
      $dropped = array_values(array_filter(
        $this->normalizeCsvReferences($task['unlocks_to'] ?? []),
        static fn(string $continuation): bool => !isset($choice_targets[$task_id][$continuation]),
      ));
      if ($dropped === []) {
        continue;
      }
      $findings[] = [
        'severity' => 'error',
        'code' => 'continuation_replaced_by_choices',
        'task_id' => $task_id,
        'dropped_task_ids' => $dropped,
        'message' => sprintf(
          "Task '%s' lists '%s' as what comes next, but a task with choices continues only where its choices lead, and none leads there. Add a choice that continues there, or make the conditional choice storyline-wide so the task keeps its normal continuation.",
          $task_id,
          implode("', '", $dropped),
        ),
      ];
    }
    // Writes are trusted, so projection hazards stay visible as warnings.
    $runtime_signatures = [];
    $record_signature = static function (array &$signatures, string $task_id, string $label, string $type, string $condition, string $interaction, bool $terminal, string $target, string $ref): void {
      if ($task_id === '') {
        return;
      }
      $signature = implode('|', [
        mb_strtolower($label),
        $type,
        mb_strtolower($condition),
        $interaction,
        $terminal ? 'terminal' : $target,
      ]);
      $signatures[$signature]['label'] = $label;
      $signatures[$signature]['tasks'][$task_id][$ref] = TRUE;
    };
    foreach ($tasks as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      $linked_branches = $links['by_task'][$task_id] ?? [];
      foreach (array_values(array_filter((array) ($task['approaches'] ?? []), 'is_array')) as $approach) {
        $approach_id = trim((string) ($approach['approach_id'] ?? ''));
        if ($approach_id === '' || isset($linked_branches[$approach_id]) || $task_id === '') {
          continue;
        }
        $terminal = $this->normalizeBranchTerminal($approach['terminal'] ?? FALSE);
        $target = trim((string) ($approach['target_task_id'] ?? ''));
        if ($terminal || $target === $task_id) {
          $target = '';
        }
        $label = trim((string) ($approach['label'] ?? ''));
        if ($label === '') {
          $label = trim((string) ($approach['outcome_label'] ?? ''));
        }
        $objective_ids = $this->normalizeCsvReferences($approach['objective_ids'] ?? []);
        if ($objective_ids === []) {
          $findings[] = [
            'severity' => 'warning',
            'code' => 'choice_trigger_source_missing',
            'entity_type' => 'task_approach',
            'task_id' => $task_id,
            'approach_id' => $approach_id,
            'message' => sprintf("The way \"%s\" has no objectives linked, so the choice it becomes has nothing to trigger it. Link at least one objective to the way.", $label !== '' ? $label : $approach_id),
          ];
        }
        $record_signature($runtime_signatures, $task_id, $label, 'objective_result', 'completed', 'complete', $terminal, $target, 'approach:' . $approach_id);
      }
    }
    foreach ($branch_rows as $branch_index => $choice) {
      $source = trim((string) ($choice['source_task_id'] ?? ''));
      if ($source === '' || !isset($task_ids[$source])) {
        continue;
      }
      $label = trim((string) ($choice['label'] ?? ''));
      $choice_id = trim((string) ($choice['choice_id'] ?? ''));
      $trigger = $this->normalizeBranchTrigger($choice['trigger'] ?? []);
      if ($trigger['type'] === 'objective_result' && $trigger['source_id'] === '') {
        $findings[] = [
          'severity' => 'warning',
          'code' => 'choice_trigger_source_missing',
          'entity_type' => 'branch_choice',
          'task_id' => $source,
          'choice_id' => $choice_id,
          'message' => sprintf("The choice \"%s\" waits on an objective result but has no objective set as its trigger. Choose the objective that completes it.", $label !== '' ? $label : StorylineManagerService::humanizeIdentifier($choice_id)),
        ];
      }
      $terminal = $this->normalizeBranchTerminal($choice['terminal'] ?? FALSE);
      $target = trim((string) ($choice['target_task_id'] ?? ''));
      $linked = $links['branch_to_approach'][$branch_index] ?? NULL;
      if ($linked !== NULL && $target === '' && !$terminal) {
        $target = trim((string) ($linked['approach']['target_task_id'] ?? ''));
      }
      if ($terminal || $target === $source) {
        $target = '';
      }
      if ($label !== '' || $trigger['condition'] !== '') {
        $record_signature($runtime_signatures, $source, $label, $trigger['type'], $trigger['condition'], $trigger['interaction'], $terminal, $target, 'choice:' . $choice_id);
      }
    }
    foreach ($runtime_signatures as $signature => $group) {
      if (count($group['tasks']) < 2) {
        continue;
      }
      $findings[] = [
        'severity' => 'warning',
        'code' => 'choice_clone_signature_risk',
        'label' => $group['label'],
        'task_ids' => array_map('strval', array_keys($group['tasks'])),
        'message' => sprintf(
          "The choice '%s' appears on %d tasks with the same trigger and outcome. A condition that applies across the story is one storyline-wide choice (a branch choice with no source task); the published runtime rejects copies that share a label and outcome across tasks.",
          $group['label'] !== '' ? $group['label'] : '(unlabeled)',
          count($group['tasks']),
        ),
      ];
    }
    return $findings;
  }

  /**
   * Shared identity workflow for planning, grounding, and response synthesis.
   */
  public static function identityAuthoringContract(): array {
    return [
      'owner' => 'StorylineAuthoringDraftService::planDraftOperations',
      'user_supplies_internal_ids' => FALSE,
      'generated_fields_by_collection' => self::GENERATED_ID_FIELDS,
      'storyline_id' => 'Allocated once from the native draft UUID; changing the title never changes this identity.',
      'process' => [
        'Read the current draft and revision; distinguish inspection from an authorized edit.',
        'Reuse grounded IDs for existing objects; look up named canonical objects before rebinding.',
        'To add a character the author names, use bind_library_characters; it looks the character up and saves the cast row. Before inventing a character, search the character library with find_library_characters. When a library character fits, bind it by its actor_id instead of inventing one, and offer the matches to the author when the choice is theirs. A quest giver or hook is a library character whenever one fits.',
        'Use additional_attributes on a cast row for scalar facts or nonempty lists of scalar facts this storyline adds to an actor. Existing actor values are preserved.',
        'A character new to the story is placed: its location_id names a district or a reusable room placed in that district.',
        'Optional paths have three forms; pick by what differs. Different ways to reach the same goal are approaches of one task: give the task a goal {goal_id, text, completion: any_approach} and one row in its approaches list per way, each naming the objectives it uses; finishing any one finishes the task. Different directions for the story are choices that lead to different tasks; routes may rejoin, and a task several routes lead to opens when any one of them succeeds. Something that can happen at any time is one storyline-wide choice. There is no optional objective: every objective row is a required step of its task, so never mark one required false; make it an approach or its own task. A task without choices leads to the next task in the list, so list order is story order. Only success opens what follows: a failed or superseded task opens nothing, so a story that must continue after a failure needs a choice that says where it goes (a storyline-wide choice with when {subject_type: task, measure: failed}).',
        'An outcome that can happen at any point in the story (the clan is destroyed or scattered, a patron dies, the escort fails) is one storyline-wide choice: a branch choice with no source_task_id, authored once, never a copy on each task. When the state can be measured, give its trigger a when: {subject_type: institution, subject_id: <institution_id>, measure: members_lost, at_least: <share from above 0 to 1; 1 is all, 0.5 is half>} for a group whose members are dead or have fled the room; {subject_type: actor, subject_id: <actor_id>, measure: dead, fled or lost}; {subject_type: task, subject_id: <task_id>, measure: completed, failed or superseded}. The engine then resolves the choice on its own when the state comes true; without when the narrator decides from the condition text. Its target_task_id and target_scene_id name the follow-up (report back to the quest giver); the quests of that scene are offered when it fires. To close the quests the story has moved past, give the choice a storyline effect with target_type storyline, target_id storyline and operation redirect (every other open quest closes as superseded: no reward, no penalty), or lock or resolve on single tasks.',
        'Institutions come before the cast. A group the story is about is a row in /objects/institutions with its domain, name, description, purpose in this story, seat (a room or site of this storyline), leader (a cast member), parent and stances toward the other institutions. There are five domains: state (a nation or realm, with its law and military), place (a settlement, district or region), kin (a culture, tribe, clan, house or family), organization (a faction, guild, order, school, company or covert group) and faith. Finer grain is nesting, not more domains: give an institution the parent_institution_id of the one it is part of, to any depth (household in clan in tribe in culture; team in department in company; squad in company in army in nation). The order is fixed: a state may sit only inside a state; a place inside a place or state; kin inside kin, a place or a state; an organization or faith inside anything. Institutions with the same parent are peers. Before defining one, look for it with find_existing_institutions and reuse its exact domain and name when it exists: the same domain and name is the same institution everywhere. Its institution_id is derived from the domain and name; never write one by hand, reference a new row with $draft_ref.',
        'Tie cast members to institutions they belong to, by institution_id, with standing leader, exile or ally where it is not a plain member (define the institution in /objects/institutions first when the story has none that fits). Tie a cast member to its innermost institution only: membership is inherited upward. Record actual personal ties in /objects/actors/relationships with an attitude and bond such as spouse, parent, child, sibling, rival, mentor or serves. A creature tied to a place need not have an invented personal relationship. Give applicable actors their alignment (LG, NG, CG, LN, N, CN, LE, NE or CE); it makes the actor a member of the alignment institutions Lawful or Chaotic, Good or Evil, and Neutral, which are never added to /objects/institutions. Ancestry and class are not affiliations; they come from the sheet. Do not invent personal ties.',
        'For new append rows, omit generated identity fields and let the authority allocate collision-free, draft-scoped IDs. Composite objectives carry their child objectives inline in children; omit child objective_id values too, since the authority allocates each child within its composite. When binding an existing canonical item, supply its verified canonical item_id instead.',
        'Give related new rows internal batch keys and link them with $draft_ref values; never ask the author to supply keys or IDs.',
        'Keep existing IDs when renaming or editing content; only rebind references when the author requests that change.',
        'Use the grounded room-site binding plan; never infer physical sites from narrative chapter order.',
        'Validate the fully resolved batch and save through revision-checked, idempotent native operations.',
        'Ask only genuine creative questions using named people, places, or story choices. Reject technical ID-assignment prompts.',
      ],
      'reference_format' => ['$draft_ref' => 'batch-key.identity_field'],
      'allocation_is_not_canonical_publication' => TRUE,
      'placement_and_instance_ids_remain_owned_by_their_native_editors' => TRUE,
      'invalid_references_fail_explicitly' => TRUE,
    ];
  }

  /**
   * Rejects requests that improperly hand identifier mechanics to the author.
   */
  public static function assertNoIdAssignmentRequest(string $text): void {
    $verbs = '(?:assign|provide|supply|choose|select|pick|enter|specify|invent|create|generate|give|set|confirm)';
    $ids = '(?:ids?|uuids?|identifiers?|slugs?|(?:[a-z][a-z0-9]*_)+ids?|(?:batch|internal|technical)\\s+keys?)';
    $request = '(?:^|[.!?:\\n]\\s*)(?:\\d+[.)]\\s*)?(?:please\\s+)?' . $verbs
      . '|\\b(?:can|could|would|will)\\s+you\\s+' . $verbs
      . '|\\byou\\s+(?:must|need\\s+to|should)\\s+' . $verbs;
    if (preg_match('/(?:' . $request . ')\\b[^.!?\\n]{0,100}\\b' . $ids . '\\b/iu', trim($text))
      || preg_match('/\\b(?:which|what)\\s+(?:[\\w-]+\\s+){0,3}' . $ids . '\\b[^.!?\\n]{0,80}\\b(?:use|assign|want|prefer|choose)\\b/iu', $text)
      || preg_match('/\\bwhat\\s+should\\s+(?:[\\w-]+\\s+){0,4}' . $ids . '\\s+be\\b/iu', $text)) {
      throw new \DomainException('storyline_gm_user_id_assignment_forbidden');
    }
  }

  /**
   * Project exact collection fields from the authoring schema for GM grounding.
   */
  public static function collectionAuthoringContract(): array {
    $schema = self::loadAuthoringSchema();
    $definitions = is_array($schema['$defs'] ?? NULL) ? $schema['$defs'] : [];
    $collections = [
      '/dependencies' => 'storyline_dependency',
      '/process_flow/chapters' => 'chapter',
      '/process_flow/scenes' => 'scene',
      '/process_flow/tasks' => 'task',
      '/process_flow/branch_choices' => 'branch_choice',
      '/process_flow/objectives' => 'objective',
      '/process_flow/tasks/*/approaches' => 'approach',
      '/process_flow/conflicts' => 'conflict',
      '/objects/actors/generation_specs' => 'actor',
      '/objects/actors/relationships' => 'actor_relationship',
      '/objects/dungeons/generation_specs' => 'dungeon',
      '/objects/rooms/generation_specs' => 'room',
      '/objects/items/generation_specs' => 'item',
      '/objects/institutions' => 'institution',
    ];
    $contract = [];
    foreach ($collections as $path => $definition_name) {
      $definition = is_array($definitions[$definition_name] ?? NULL) ? $definitions[$definition_name] : [];
      if ($definition === [] || !is_array($definition['properties'] ?? NULL)) {
        throw new \RuntimeException('storyline_authoring_collection_schema_missing:' . $definition_name);
      }
      $contract[$path] = [
        'required_fields' => array_values(array_filter((array) ($definition['required'] ?? []), 'is_string')),
        'allowed_fields' => array_keys($definition['properties']),
        'server_generated_fields' => array_keys(self::GENERATED_ID_FIELDS[$path] ?? []),
        'field_constraints' => self::projectFieldConstraints($definition['properties']),
      ];
    }
    return $contract;
  }

  /**
   * Project model-relevant scalar constraints without duplicating the schema.
   */
  private static function projectFieldConstraints(array $properties): array {
    $constraints = [];
    foreach ($properties as $field => $property) {
      if (!is_array($property)) {
        continue;
      }
      $constraint = [];
      if (is_string($property['type'] ?? NULL)) {
        $constraint['type'] = $property['type'];
      }
      if (is_array($property['enum'] ?? NULL)) {
        $constraint['enum'] = array_values($property['enum']);
      }
      if (is_string($property['description'] ?? NULL)) {
        $constraint['description'] = $property['description'];
      }
      if (is_string($property['$ref'] ?? NULL)) {
        $constraint['schema_ref'] = (string) basename($property['$ref']);
      }
      $one_of_types = [];
      foreach ((array) ($property['oneOf'] ?? []) as $option) {
        if (is_array($option) && is_string($option['type'] ?? NULL)) {
          $one_of_types[] = $option['type'];
        }
      }
      if ($one_of_types !== []) {
        $constraint['allowed_types'] = array_values(array_unique($one_of_types));
      }
      if (is_array($property['items'] ?? NULL)) {
        $items = $property['items'];
        if (is_string($items['type'] ?? NULL)) {
          $constraint['items_type'] = $items['type'];
        }
        if (is_string($items['$ref'] ?? NULL)) {
          $constraint['items_schema_ref'] = (string) basename($items['$ref']);
        }
      }
      if (is_int($property['minItems'] ?? NULL)) {
        $constraint['min_items'] = $property['minItems'];
      }
      if ($constraint !== []) {
        $constraints[(string) $field] = $constraint;
      }
    }
    return $constraints;
  }

  /**
   * Describe the canonical choice trigger/effect structure for GM tools.
   */
  public static function branchAuthoringContract(): array {
    return [
      'draft_path' => '/process_flow/branch_choices',
      'collection_identity_field' => 'choice_id',
      'canonical_projection' => 'questline.quest_nodes[].choices',
      'required_fields' => [
        'decision_id',
        'source_task_id',
        'choice_id',
        'label',
        'trigger',
        'effects',
        'target_task_id',
        'target_scene_id',
        'terminal',
      ],
      'trigger' => [
        'required_fields' => ['type', 'condition', 'source_id'],
        'field_types' => [
          'type' => 'enum',
          'condition' => 'string',
          'interaction' => 'enum',
          'source_id' => 'string',
        ],
        'action_interaction_field' => 'interaction',
        'action_interactions' => StorylineManagerService::STORYLINE_BRANCH_INTERACTIONS,
        'types' => StorylineManagerService::STORYLINE_BRANCH_TRIGGER_TYPES,
      ],
      'approach' => [
        'description' => 'Authored on the task at /process_flow/tasks/*/approaches, not on branch choices. Each row is a way to achieve the task goal; a branch choice that enacts it sets approach_id to the approach and the approach sets decision_choice_id to the choice. Both sides must agree when both are present.',
        'draft_path' => '/process_flow/tasks/*/approaches',
        'required_fields' => ['approach_id', 'label', 'visibility', 'outcome_label'],
        'linked_decision_fields' => [
          'decision_choice_id' => 'choice_id of the branch choice in the same task that enacts this approach; empty when the approach has no separate decision.',
          'target_task_id' => 'Task this approach leads to when chosen; empty when terminal.',
          'target_scene_id' => 'Scene of the target task; empty when terminal.',
          'terminal' => 'True when this approach ends the storyline.',
        ],
        'visibility' => [
          'known' => 'Visible to players from the start.',
          'discoverable' => 'Hidden until reveal_when occurs.',
          'secret' => 'Not shown before use.',
        ],
        'reveal_when' => 'Required only for discoverable: either {objective_id} or {touchpoint: {objective_type, ref}}.',
        'objective_ids' => 'IDs of objectives belonging to this task; an empty list means the GM judges completion.',
        'outcome_label' => 'Nonempty player-facing result when this approach achieves the goal.',
        'rewards' => 'Optional replacement quest reward: {xp, gold, items: [{item_id, quantity}]}, optionally reputation. When editing a reward, omitted fields retain previously authored values; otherwise XP defaults to 100 (the moderate quest base), gold to 0 and items to []. State the resulting reward to the author. Explicit values, including zero, are preserved.',
      ],
      'effects' => [
        'required_fields' => ['summary', 'actors', 'environment', 'storyline'],
        'actor_fields' => ['actor_id', 'interaction', 'reaction', 'effect', 'state_changes'],
        'actor_field_types' => [
          'actor_id' => 'string',
          'interaction' => 'enum',
          'reaction' => 'string',
          'effect' => 'string',
          'state_changes' => 'array',
        ],
        'actor_interactions' => StorylineManagerService::STORYLINE_BRANCH_INTERACTIONS,
        'environment_fields' => ['target_type', 'target_id', 'effect', 'state_changes'],
        'environment_field_types' => [
          'target_type' => 'enum',
          'target_id' => 'string',
          'effect' => 'string',
          'state_changes' => 'array',
        ],
        'environment_target_types' => StorylineManagerService::STORYLINE_BRANCH_ENVIRONMENT_TARGET_TYPES,
        'storyline_fields' => [
          'target_type',
          'target_id',
          'source_actor_id',
          'operation',
          'effect',
          'follow_up_required',
          'state_changes',
        ],
        'storyline_field_types' => [
          'target_type' => 'enum',
          'target_id' => 'string',
          'source_actor_id' => 'string',
          'operation' => 'enum',
          'effect' => 'string',
          'follow_up_required' => 'boolean',
          'state_changes' => 'array',
        ],
        'storyline_target_types' => StorylineManagerService::STORYLINE_BRANCH_TARGET_TYPES,
        'storyline_operations' => StorylineManagerService::STORYLINE_BRANCH_OPERATIONS,
        'state_change_fields' => ['key', 'operation', 'value'],
        'state_change_field_types' => [
          'key' => 'string',
          'operation' => 'enum',
          'value' => 'scalar_or_structured_value',
        ],
        'state_change_operations' => StorylineManagerService::STORYLINE_BRANCH_STATE_CHANGE_OPERATIONS,
      ],
      'invariants' => [
        'A decision has one or more choices on one source task. One choice is a fixed outcome with its trigger and effects; never invent a second choice to pad it.',
        'A choice with an empty source_task_id is storyline-wide: a condition that can fire from any task, authored once. The same choice repeated on several tasks is rejected.',
        'A task with choices continues only where its choices lead; its unlocks_to is not used. A condition that should not replace the normal continuation is a storyline-wide choice.',
        'Every task that states a goal carries its ways in task.approaches; task.goal.completion is any_approach. A goal needs a known approach or explicitly enabled open_resolution. Every approach must include approach_id, label, visibility and outcome_label; only discoverable approaches use reveal_when. Do not assign one objective to multiple approaches. Objectives list their owning task in task_id; membership is carried by the approach objective_ids list.',
        'A task that is done only when an actor is persuaded (agrees to help, agrees to join the party) has an interact objective on that actor with requires_check set to request. It completes when a player\'s Request, a Diplomacy check made harder or easier by the actor\'s attitude, succeeds; talking alone does not complete it. Do not model persuasion as a choice.',
        'An explore objective with search_narration completes on an explicit Search in its location, not on arrival. Write the fixed reveal in search_narration and put only the player instruction in next_step.',
        'Actors who travel with the party are added by the players in the camp and marching-order setup once they agree; a storyline does not add them.',
        'choice_id is unique across the storyline draft.',
        'A non-terminal choice names a target task and that task\'s scene.',
        'A terminal choice sets terminal to true and sets target_task_id and target_scene_id to empty strings.',
        'Actor or environment effects require at least one called-out storyline implication.',
        'Action triggers identify the affected actor in source_id and classify the interaction.',
        'Attacked or killed actors have an explicit reaction.',
        'Killing an actor has a storyline implication linked by source_actor_id.',
        'Choice destinations are authoritative. A task without choices continues to its unlocks_to, or to the next task row when unlocks_to is empty. unlocks_after is derived and never authored.',
      ],
      'runtime_selection' => 'variables.branch_choices[decision_id] = choice_id',
    ];
  }

  /**
   * Create or resume the shared authoring draft for a storyline.
   */
  public function createDraft(?string $template_id = NULL, bool $from_published_version = FALSE): array {
    $this->assertCanEdit();
    $uid = (int) $this->currentUser->id();
    if ($uid <= 0) {
      throw new \UnexpectedValueException('storyline_draft_auth_required');
    }
    $template_id = trim((string) $template_id);
    $payload = [
      'schema_version' => 'journal-model-v1',
      'storyline_id' => '',
      'title' => '',
      'description' => '',
      'premise' => '',
      'level_range' => '',
      'tags' => [],
      'player_hook' => '',
      'entry_actor_id' => '',
      'entry_broker_id' => '',
      'entry_introduction_path' => 'direct',
      'entry_location_id' => '',
      'ending' => '',
      'process_flow' => [
        'chapters' => [],
        'scenes' => [],
        'tasks' => [],
        'branch_choices' => [],
        'objectives' => [],
        'conflicts' => [],
        'narrative_architecture' => $this->emptyNarrativeArchitecture(),
      ],
      'objects' => [
        'actors' => ['generation_specs' => [], 'validation_criteria' => []],
        'dungeons' => ['generation_specs' => []],
        'rooms' => ['generation_specs' => [], 'validation_criteria' => []],
        'items' => ['generation_specs' => [], 'validation_criteria' => []],
      ],
      'orchestration' => [
        'generation' => [],
        'validation' => [],
      ],
    ];

    if ($template_id !== '') {
      $template = $this->storylineManager->getTemplate($template_id);
      if ($template === NULL) {
        throw new \OutOfBoundsException('storyline_template_not_found');
      }
      $resolved_template_id = $template_id;
      $seen = [$template_id => TRUE];
      while (TRUE) {
        $consolidation = $template['template_data']['metadata']['storyline_consolidation'] ?? [];
        if (!is_array($consolidation)) {
          throw new \DomainException('storyline_template_consolidation_redirect_invalid');
        }
        if (!array_key_exists('merged_into_template_id', $consolidation)) {
          break;
        }
        $replacement = $consolidation['merged_into_template_id'];
        if (!is_string($replacement) || trim($replacement) === '' || $replacement !== trim($replacement) || isset($seen[$replacement])) {
          throw new \DomainException('storyline_template_consolidation_redirect_invalid');
        }
        $seen[$replacement] = TRUE;
        $resolved_template_id = $replacement;
        $template = $this->storylineManager->getTemplate($resolved_template_id);
        if ($template === NULL) {
          throw new \OutOfBoundsException('storyline_template_consolidation_target_not_found');
        }
      }
      if ($resolved_template_id !== $template_id) {
        return $this->createDraft($resolved_template_id, $from_published_version);
      }
      $template_data = is_array($template['template_data'] ?? NULL) ? $template['template_data'] : [];
      $payload['storyline_id'] = (string) ($template_data['template_id'] ?? $template_id);
      $existing_draft_id = $this->findLatestDraftIdForTemplate($payload['storyline_id'], TRUE);
      if ($existing_draft_id !== NULL) {
        $draft = $this->getDraftForViewing($existing_draft_id);
        $draft['resumed_existing'] = TRUE;
        return $draft;
      }
      $payload['title'] = (string) ($template_data['name'] ?? $template['name'] ?? $template_id);
      $payload['description'] = (string) ($template_data['synopsis'] ?? $template['synopsis'] ?? '');
      $payload['premise'] = (string) ($template_data['metadata']['goal'] ?? '');
      $identity = is_array($template_data['metadata']['storyline_builder']['identity'] ?? NULL)
        ? $template_data['metadata']['storyline_builder']['identity']
        : [];
      $entry_point = is_array($template_data['metadata']['generated_outline']['entry_point'] ?? NULL)
        ? $template_data['metadata']['generated_outline']['entry_point']
        : [];
      $payload['level_range'] = (string) ($template_data['level_range'] ?? '');
      $payload['tags'] = array_values(array_filter((array) ($template_data['tags'] ?? []), 'is_string'));
      $payload['player_hook'] = (string) ($identity['player_hook'] ?? '');
      $payload['entry_actor_id'] = (string) ($entry_point['primary_quest_giver_id'] ?? '');
      $payload['entry_broker_id'] = (string) ($entry_point['broker_id'] ?? '');
      $payload['entry_introduction_path'] = (string) ($entry_point['introduction_path'] ?? 'direct');
      $payload['entry_location_id'] = (string) ($entry_point['primary_location_id'] ?? '');
      $payload['ending'] = (string) ($identity['ending'] ?? '');
      if (is_array($template_data['metadata']['launch_source'] ?? NULL)) {
        $payload['launch_source'] = $template_data['metadata']['launch_source'];
        if (($payload['launch_source']['kind'] ?? NULL) === 'forest_cave'
          && !array_key_exists('vertical_rule', $payload['launch_source'])) {
          $payload['launch_source']['vertical_rule'] = 'paired_below';
        }
      }
      if (array_key_exists('storyline_dependencies', (array) ($template_data['metadata'] ?? []))) {
        $payload['dependencies'] = $template_data['metadata']['storyline_dependencies'];
      }
      $payload['canonical_template'] = $template_data;
      $payload = $this->hydrateDraftRowsFromCanonicalTemplate($payload, $template_data);
      $payload = self::normalizeStorylineItemPlacement($payload);
      $payload = self::normalizeSceneOrderPerChapter($payload);
    }

    return $this->insertDraft($uid, $payload, $template_id, NULL, NULL, $template_id !== '');
  }

  /**
   * Lists drafts every storyline editor may load, with ownership metadata.
   */
  public function listDrafts(bool $include_archived = FALSE, bool $editing_only = FALSE): array {
    $this->assertCanEdit();
    $uid = (int) $this->currentUser->id();
    $query = $this->database->select(self::TABLE, 'd');
    $query->leftJoin('users_field_data', 'u', 'u.uid = d.owner_uid AND u.default_langcode = 1');
    $query->leftJoin(self::REVISION_TABLE, 'r', 'r.draft_id = d.draft_id AND r.revision = d.revision');
    $query->leftJoin('users_field_data', 'editor', 'editor.uid = r.owner_uid AND editor.default_langcode = 1');
    $query->fields('d', ['draft_id', 'owner_uid', 'source_draft_id', 'source_revision', 'source_template_id', 'published_template_id', 'revision', 'status', 'draft_payload', 'payload_hash', 'last_validation_run', 'created_at', 'updated_at']);
    $query->addField('u', 'name', 'owner_name');
    $query->addField('r', 'owner_uid', 'updated_by_uid');
    $query->addField('editor', 'name', 'updated_by_name');
    if (!$include_archived) {
      $query->condition('d.status', 'archived', '<>');
    }
    if ($editing_only) {
      $query->condition('d.status', 'editing');
    }
    $rows = $query
      ->orderBy('d.updated_at', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $revision_counts = [];
    $count_query = $this->database->select(self::REVISION_TABLE, 'r');
    $count_query->addField('r', 'draft_id');
    $count_query->addExpression('COUNT(*)', 'revision_count');
    $count_query->groupBy('r.draft_id');
    foreach ($count_query->execute()->fetchAll(\PDO::FETCH_ASSOC) as $count_row) {
      $revision_counts[(string) $count_row['draft_id']] = (int) $count_row['revision_count'];
    }
    return array_map(function (array $row) use ($uid, $revision_counts): array {
      $payload = $this->decodePayload((string) $row['draft_payload']);
      $archive_meta = is_array($payload['_archive_meta'] ?? NULL) ? $payload['_archive_meta'] : [];
      return [
        'draft_id' => (string) $row['draft_id'],
        'owner_uid' => (int) $row['owner_uid'],
        'owner_name' => (string) ($row['owner_name'] ?? ('User ' . $row['owner_uid'])),
        'is_owner' => (int) $row['owner_uid'] === $uid,
        'can_edit' => (string) $row['status'] === 'editing',
        'can_copy' => (string) $row['status'] !== 'editing',
        'updated_by_uid' => (int) $row['updated_by_uid'],
        'updated_by_name' => (string) $row['updated_by_name'],
        'source_draft_id' => (string) ($row['source_draft_id'] ?? ''),
        'source_revision' => isset($row['source_revision']) ? (int) $row['source_revision'] : NULL,
        'source_template_id' => (string) ($row['source_template_id'] ?? ''),
        'published_template_id' => (string) ($row['published_template_id'] ?? ''),
        'revision' => (int) $row['revision'],
        'revision_count' => $revision_counts[(string) $row['draft_id']] ?? 0,
        'status' => (string) $row['status'],
        'current_state' => $this->validationStatusFromRow($row),
        'title' => (string) ($payload['title'] ?? $payload['storyline_id'] ?? 'Untitled storyline'),
        'storyline_id' => (string) ($payload['storyline_id'] ?? ''),
        'district_ids' => array_values(array_unique(array_filter(array_map(
          static fn(array $site): string => (string) ($site['dungeon_id'] ?? ''),
          (array) ($payload['objects']['dungeons']['generation_specs'] ?? []),
        )))),
        'created_at' => (int) $row['created_at'],
        'updated_at' => (int) $row['updated_at'],
        'archived_at' => isset($archive_meta['archived_at']) ? (int) $archive_meta['archived_at'] : NULL,
      ];
    }, $rows);
  }

  /**
   * Lists archived drafts.
   *
   * Non-administrators only see their own archived drafts. Administrators may
   * request every archived draft so they can review and permanently delete it.
   */
  public function listArchivedDrafts(bool $all_owners = FALSE): array {
    $this->assertCanEdit();
    if ($all_owners && !$this->currentUser->hasPermission('administer dungeoncrawler content')) {
      throw new \UnexpectedValueException('storyline_draft_access_denied');
    }
    return array_values(array_filter(
      $this->listDrafts(TRUE),
      static fn(array $draft): bool => ($all_owners || !empty($draft['is_owner']))
        && (string) ($draft['status'] ?? '') === 'archived',
    ));
  }

  /**
   * Archives an owner-bound storyline draft.
   */
  public function archiveDraft(string $draft_id): array {
    $draft = $this->getDraft($draft_id);
    $this->assertCanManageDraft($draft);
    if ((string) ($draft['status'] ?? '') === 'archived') {
      return ['status' => 'already_archived', 'draft' => $draft];
    }
    $now = $this->time->getRequestTime();
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $payload['_archive_meta'] = [
      'previous_status' => (string) ($draft['status'] ?? 'editing'),
      'archived_at' => $now,
    ];
    $payload_json = $this->encodePayload($payload);
    $affected = $this->database->update(self::TABLE)
      ->fields([
        'status' => 'archived',
        'active_storyline_key' => NULL,
        'draft_payload' => $payload_json,
        'updated_at' => $now,
      ])
      ->condition('draft_id', $draft_id)
      ->condition('owner_uid', (int) $draft['owner_uid'])
      ->condition('status', (string) $draft['status'])
      ->execute();
    if ($affected !== 1) {
      throw new \RuntimeException('storyline_draft_archive_failed');
    }

    return [
      'status' => 'archived',
      'draft' => $this->getDraft($draft_id),
    ];
  }

  /**
   * Unarchives an owner-bound storyline draft.
   */
  public function unarchiveDraft(string $draft_id): array {
    $draft = $this->getDraft($draft_id);
    $this->assertCanManageDraft($draft);
    if ((string) ($draft['status'] ?? '') !== 'archived') {
      return ['status' => 'not_archived', 'draft' => $draft];
    }
    $now = $this->time->getRequestTime();
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $previous_status = (string) ($payload['_archive_meta']['previous_status'] ?? 'editing');
    if (!in_array($previous_status, ['editing', 'published'], TRUE)) {
      $previous_status = 'editing';
    }
    unset($payload['_archive_meta']);
    $payload_json = $this->encodePayload($payload);
    try {
      $affected = $this->database->update(self::TABLE)
        ->fields([
          'status' => $previous_status,
          'active_storyline_key' => $previous_status === 'editing' ? self::activeStorylineKey($payload) : NULL,
          'draft_payload' => $payload_json,
          'updated_at' => $now,
        ])
        ->condition('draft_id', $draft_id)
        ->condition('owner_uid', (int) $draft['owner_uid'])
        ->condition('status', 'archived')
        ->execute();
    }
    catch (\Drupal\Core\Database\IntegrityConstraintViolationException $exception) {
      $existing_draft_id = $previous_status === 'editing'
        ? $this->findLatestDraftIdForTemplate((string) $payload['storyline_id'], TRUE)
        : NULL;
      if ($existing_draft_id === NULL) {
        throw $exception;
      }
      $existing = $this->getDraftForViewing($existing_draft_id);
      $existing['current_state'] = $this->persistedDraftStatus((string) $existing['draft_id']);
      return [
        'status' => 'existing_draft',
        'draft' => $existing,
      ];
    }
    if ($affected !== 1) {
      throw new \RuntimeException('storyline_draft_unarchive_failed');
    }

    return [
      'status' => 'unarchived',
      'draft' => $this->getDraft($draft_id),
    ];
  }

  /**
   * Lists one selector entry per canonical storyline plus unbound drafts.
   */
  public function listStorylineOptions(): array {
    $options = [];
    foreach ($this->storylineManager->listTemplates() as $template) {
      $template_id = trim((string) ($template['template_id'] ?? ''));
      if ($template_id === '') {
        continue;
      }
      $options[] = [
        'selector_type' => 'template',
        'template_id' => $template_id,
        'draft_id' => '',
        'title' => (string) ($template['name'] ?? $template_id),
        'district_ids' => $this->storylineManager->extractReferencedDungeonIds($template['template_data']),
        'primary_district_id' => StorylineRealizationService::primaryEntryDungeonId($template['template_data']),
        'owner_name' => 'Canonical',
        'is_owner' => FALSE,
        'can_edit' => FALSE,
        'can_copy' => FALSE,
        'revision' => 0,
        'revision_count' => 0,
        'status' => 'canonical',
        'updated_at' => (int) ($template['updated_at'] ?? 0),
      ];
    }
    foreach ($this->listDrafts() as $draft) {
      if ($draft['status'] !== 'editing') {
        continue;
      }
      $draft['selector_type'] = 'draft';
      $draft['template_id'] = '';
      $options[] = $draft;
    }
    return $options;
  }

  /**
   * Loads any shared draft for viewing without granting mutation authority.
   */
  public function getDraftForViewing(string $draft_id): array {
    $this->assertCanEdit();
    $requested_draft_id = $draft_id;
    $draft = $this->loadDraftRow($draft_id);
    if ($draft === NULL) {
      $draft_id = (string) ($this->database->select(self::REDIRECT_TABLE, 'r')
        ->fields('r', ['replacement_draft_id'])
        ->condition('old_draft_id', $requested_draft_id)
        ->range(0, 1)
        ->execute()
        ->fetchField() ?: '');
      $draft = $draft_id !== '' ? $this->loadDraftRow($draft_id) : NULL;
    }
    if ($draft === NULL) {
      throw new \OutOfBoundsException('storyline_draft_not_found');
    }
    if ($requested_draft_id !== $draft_id) {
      $draft['redirected_from_draft_id'] = $requested_draft_id;
    }
    $draft = $this->projectOwnership($draft);
    return $this->hydrateStorylineActorPortraits($draft);
  }

  private function hydrateStorylineActorPortraits(array $draft): array {
    if (is_array($draft['payload']['objects']['actors']['generation_specs'] ?? NULL)) {
      foreach ($draft['payload']['objects']['actors']['generation_specs'] as &$actor) {
        if (!is_array($actor) || trim((string) ($actor['portrait_url'] ?? '')) !== '') {
          continue;
        }
        $portrait_url = $this->resolveStorylineActorPortraitUrl($actor);
        if ($portrait_url !== NULL) {
          $actor['portrait_url'] = $portrait_url;
        }
      }
      unset($actor);
    }
    return $draft;
  }

  /**
   * Lists the actors attached to one storyline draft and their placement state.
   */
  public function storylineActorPlacementCatalog(string $draft_id): array {
    $draft = $this->getDraftForViewing($draft_id);
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $actors = [];
    foreach ((array) ($payload['objects']['actors']['generation_specs'] ?? []) as $row) {
      if (!is_array($row)) {
        continue;
      }
      $actor_id = trim((string) ($row['actor_id'] ?? ''));
      if ($actor_id === '') {
        continue;
      }
      $h3 = trim((string) ($row['storyline_location_h3'] ?? ''));
      $location_id = trim((string) ($row['location_id'] ?? ''));
      $placement_label = $h3 !== ''
        ? 'Hex — ' . $h3
        : ($location_id !== '' ? 'Hex — ' . $location_id : '(Unplaced)');
      $name = trim((string) ($row['display_name'] ?? $row['name'] ?? $actor_id));
      $portrait_url = $this->resolveStorylineActorPortraitUrl($row);
      $actors[] = [
        'actor_id' => $actor_id,
        'name' => $name !== '' ? $name : $actor_id,
        'portrait_url' => $portrait_url !== '' ? $portrait_url : NULL,
        'storyline_location_h3' => $h3 !== '' ? $h3 : NULL,
        'location_id' => $location_id !== '' ? $location_id : NULL,
        'placement_label' => $placement_label,
      ];
    }
    usort($actors, static function(array $a, array $b): int {
      $a_unplaced = $a['placement_label'] === '(Unplaced)';
      $b_unplaced = $b['placement_label'] === '(Unplaced)';
      if ($a_unplaced !== $b_unplaced) {
        return $a_unplaced ? -1 : 1;
      }
      return strcasecmp($a['name'], $b['name']);
    });
    return [
      'draft_id' => (string) ($draft['draft_id'] ?? $draft_id),
      'revision' => (int) ($draft['revision'] ?? 0),
      'actors' => $actors,
    ];
  }

  /**
   * Resolves a storyline actor portrait from draft, sheet, or canonical data.
   */
  private function resolveStorylineActorPortraitUrl(array $row): ?string {
    $portrait_url = trim((string) ($row['portrait_url'] ?? ''));
    if ($portrait_url !== '') {
      return $portrait_url;
    }
    $actor_id = trim((string) ($row['actor_id'] ?? ''));
    $character_id = (int) ($row['character_id'] ?? 0);
    $mirror_row = $actor_id !== '' && $this->actorMirror !== NULL
      ? $this->actorMirror->libraryRow($actor_id)
      : NULL;
    if ($mirror_row !== NULL) {
      $portrait_url = trim((string) ($mirror_row['portrait'] ?? ''));
      $character_id = $character_id > 0 ? $character_id : (int) ($mirror_row['id'] ?? 0);
    }
    if ($portrait_url !== '') {
      return $portrait_url;
    }
    if ($character_id <= 0 && $actor_id !== '') {
      $template = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c', ['id', 'portrait'])
        ->condition('campaign_id', 0)
        ->condition('instance_id', $actor_id)
        ->condition('lifecycle_state', 'canonical_template')
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if ($template) {
        $character_id = (int) ($template['id'] ?? 0);
        $portrait_url = trim((string) ($template['portrait'] ?? ''));
      }
    }
    elseif ($character_id > 0) {
      $portrait_url = trim((string) $this->database->select('dc_campaign_characters', 'c')
        ->fields('c', ['portrait'])
        ->condition('id', $character_id)
        ->range(0, 1)
        ->execute()
        ->fetchField());
    }
    if ($portrait_url === '' && $character_id > 0 && $this->generatedImages !== NULL) {
      $rows = $this->generatedImages->loadImagesForObject(
        'dc_campaign_characters',
        (string) $character_id,
        NULL,
        'portrait',
        'original',
      );
      if (!empty($rows)) {
        $portrait_url = trim((string) ($this->generatedImages->resolveClientUrl($rows[0]) ?? ''));
      }
    }
    return $portrait_url !== '' ? $portrait_url : NULL;
  }

  /**
   * Sets or clears an actor's tactical hex placement in the active draft.
   */
  public function setStorylineActorLocation(
    string $draft_id,
    int $expected_revision,
    string $actor_id,
    ?string $h3_index,
  ): array {
    $draft = $this->getDraft($draft_id);
    if (($draft['status'] ?? '') !== 'editing') {
      throw new \DomainException('storyline_draft_not_editable');
    }
    $expected_revision = (int) ($draft['revision'] ?? 0);
    $actor_id = trim($actor_id);
    $h3_index = $h3_index === NULL ? NULL : strtolower(trim($h3_index));
    if ($actor_id === '' || ($h3_index !== NULL && $h3_index === '')) {
      throw new \InvalidArgumentException('storyline_actor_location_payload_invalid');
    }
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $found = FALSE;
    $rows = &$payload['objects']['actors']['generation_specs'];
    if (!is_array($rows)) {
      throw new \OutOfBoundsException('storyline_actor_not_found:' . $actor_id);
    }
    foreach ($rows as &$row) {
      if (!is_array($row) || trim((string) ($row['actor_id'] ?? '')) !== $actor_id) {
        continue;
      }
      $found = TRUE;
      if ($h3_index === NULL) {
        unset($row['location_id']);
        unset($row['storyline_location_h3']);
      }
      else {
        unset($row['location_id']);
        $row['storyline_location_h3'] = $h3_index;
      }
    }
    unset($row);
    if (!$found) {
      throw new \OutOfBoundsException('storyline_actor_not_found:' . $actor_id);
    }
    $saved = $this->saveDraft($draft_id, $expected_revision, $payload);
    return [
      'draft' => $saved,
      'actor_id' => $actor_id,
      'storyline_location_h3' => $h3_index,
    ];
  }

  /**
   * Persists a generated portrait URL onto one linked storyline actor.
   */
  public function setStorylineActorPortrait(
    string $draft_id,
    int $expected_revision,
    string $actor_id,
    string $portrait_url,
  ): array {
    $draft = $this->getDraft($draft_id);
    if (($draft['status'] ?? '') !== 'editing') {
      throw new \DomainException('storyline_draft_not_editable');
    }
    $expected_revision = (int) ($draft['revision'] ?? 0);
    $actor_id = trim($actor_id);
    $portrait_url = trim($portrait_url);
    if ($actor_id === '' || $portrait_url === '') {
      throw new \InvalidArgumentException('storyline_actor_portrait_payload_invalid');
    }
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $found = FALSE;
    $rows = &$payload['objects']['actors']['generation_specs'];
    if (!is_array($rows)) {
      throw new \OutOfBoundsException('storyline_actor_not_found:' . $actor_id);
    }
    foreach ($rows as &$row) {
      if (!is_array($row) || trim((string) ($row['actor_id'] ?? '')) !== $actor_id) {
        continue;
      }
      $found = TRUE;
      $row['portrait_url'] = $portrait_url;
    }
    unset($row);
    if (!$found) {
      throw new \OutOfBoundsException('storyline_actor_not_found:' . $actor_id);
    }
    $saved = $this->saveDraft($draft_id, $expected_revision, $payload);
    return [
      'draft' => $saved,
      'actor_id' => $actor_id,
      'portrait_url' => $portrait_url,
    ];
  }

  /**
   * Lists the items attached to one storyline draft and their placement state.
   */
  public function storylineItemPlacementCatalog(string $draft_id): array {
    $draft = $this->getDraftForViewing($draft_id);
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $items = [];
    foreach ((array) ($payload['objects']['items']['generation_specs'] ?? []) as $row) {
      if (!is_array($row)) {
        continue;
      }
      $item_id = trim((string) ($row['item_id'] ?? ''));
      if ($item_id === '') {
        continue;
      }
      $h3 = trim((string) ($row['storyline_location_h3'] ?? ''));
      $actor_id = trim((string) ($row['inventory_actor_id'] ?? ''));
      $container_id = trim((string) ($row['storage_object_id'] ?? ''));
      $legacy_actor_id = trim((string) ($row['actor_id'] ?? ''));
      if ($h3 === '' && $container_id === '' && $actor_id !== ''
        && $actor_id === $legacy_actor_id) {
        $actor_id = '';
      }
      $location_count = (int) ($h3 !== '') + (int) ($actor_id !== '') + (int) ($container_id !== '');
      if ($location_count > 1) {
        throw new \DomainException('storyline_item_location_ambiguous:' . $item_id);
      }
      $name = trim((string) ($row['name'] ?? $row['display_name'] ?? $row['title'] ?? ''));
      $placement_label = '(Unplaced)';
      if ($h3 !== '') {
        $placement_label = 'Hex — ' . $h3;
      }
      elseif ($actor_id !== '') {
        $placement_label = 'Actor — ' . $actor_id;
      }
      elseif ($container_id !== '') {
        $placement_label = 'Container — ' . $container_id;
      }
      $items[] = [
        'item_id' => $item_id,
        'name' => $name !== '' ? $name : $item_id,
        'storyline_location_h3' => $h3 !== '' ? $h3 : NULL,
        'inventory_actor_id' => $actor_id !== '' ? $actor_id : NULL,
        'storage_object_id' => $container_id !== '' ? $container_id : NULL,
        'placement_label' => $placement_label,
      ];
    }
    usort($items, static function(array $a, array $b): int {
      $a_unplaced = $a['placement_label'] === '(Unplaced)';
      $b_unplaced = $b['placement_label'] === '(Unplaced)';
      if ($a_unplaced !== $b_unplaced) {
        return $a_unplaced ? -1 : 1;
      }
      return strcasecmp($a['name'], $b['name']);
    });
    return [
      'draft_id' => (string) ($draft['draft_id'] ?? $draft_id),
      'revision' => (int) ($draft['revision'] ?? 0),
      'items' => $items,
    ];
  }

  /**
   * Sets or clears an item's hex/actor/container placement in the active draft.
   */
  public function setStorylineItemLocation(
    string $draft_id,
    int $expected_revision,
    string $item_id,
    ?string $h3_index,
  ): array {
    $draft = $this->getDraft($draft_id);
    if (($draft['status'] ?? '') !== 'editing') {
      throw new \DomainException('storyline_draft_not_editable');
    }
    $expected_revision = (int) ($draft['revision'] ?? 0);
    $item_id = trim($item_id);
    $h3_index = $h3_index === NULL ? NULL : strtolower(trim($h3_index));
    if ($item_id === '' || ($h3_index !== NULL && $h3_index === '')) {
      throw new \InvalidArgumentException('storyline_item_location_payload_invalid');
    }
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $found = FALSE;
    $rows = &$payload['objects']['items']['generation_specs'];
    if (!is_array($rows)) {
      throw new \OutOfBoundsException('storyline_item_not_found:' . $item_id);
    }
    foreach ($rows as &$row) {
      if (!is_array($row) || trim((string) ($row['item_id'] ?? '')) !== $item_id) {
        continue;
      }
      $found = TRUE;
      unset($row['inventory_actor_id'], $row['storage_object_id']);
      if ($h3_index === NULL) {
        unset($row['storyline_location_h3']);
      }
      else {
        $row['storyline_location_h3'] = $h3_index;
      }
    }
    unset($row);
    if (!$found) {
      throw new \OutOfBoundsException('storyline_item_not_found:' . $item_id);
    }

    $saved = $this->saveDraft($draft_id, $expected_revision, $payload);
    return [
      'draft' => $saved,
      'item_id' => $item_id,
      'storyline_location_h3' => $h3_index,
    ];
  }

  /**
   * Finds the most recently edited draft derived from one canonical template.
   */
  public function findLatestDraftForTemplate(string $template_id, bool $editable_only = FALSE, bool $include_current_state = TRUE): ?array {
    $this->assertCanEdit();
    $template_id = trim($template_id);
    if ($template_id === '') {
      throw new \InvalidArgumentException('storyline_template_id_required');
    }
    $draft_id = $this->findLatestDraftIdForTemplate($template_id, $editable_only);
    if ($draft_id === NULL) {
      return NULL;
    }
    if (!$include_current_state) {
      return $this->getDraft($draft_id);
    }
    $draft = $this->getDraftForViewing($draft_id);
    $draft['current_state'] = $this->persistedDraftStatus((string) $draft['draft_id']);
    return $draft;
  }

  private function findLatestDraftIdForTemplate(string $template_id, bool $editable_only): ?string {
    $query = $this->database->select(self::TABLE, 'd');
    $query->leftJoin(self::REVISION_TABLE, 'r', 'r.draft_id = d.draft_id AND r.revision = d.revision');
    if ($editable_only) {
      $query->condition('d.status', 'editing');
      $query->condition('d.active_storyline_key', hash('sha256', $template_id));
    }
    $rows = $query
      ->fields('d', [
        'draft_id',
        'draft_payload',
        'source_template_id',
        'published_template_id',
      ])
      ->orderBy('d.updated_at', 'DESC')
      ->orderBy('r.id', 'DESC')
      ->orderBy('d.id', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
      $payload = $this->decodePayload((string) $row['draft_payload']);
      if (($payload['storyline_id'] ?? NULL) !== $template_id) {
        continue;
      }
      $canonical_template = is_array($payload['canonical_template'] ?? NULL)
        ? $payload['canonical_template']
        : [];
      $belongs_to_template =
        trim((string) ($row['source_template_id'] ?? '')) === $template_id
        || trim((string) ($row['published_template_id'] ?? '')) === $template_id
        || trim((string) ($canonical_template['template_id'] ?? '')) === $template_id;
      if (!$belongs_to_template) {
        continue;
      }
      return (string) $row['draft_id'];
    }
    return NULL;
  }

  /**
   * Lists the current saved snapshot for one active draft.
   */
  public function listDraftRevisions(string $draft_id): array {
    $draft = $this->getDraft($draft_id);
    $query = $this->database->select(self::REVISION_TABLE, 'r');
    $query->leftJoin('users_field_data', 'editor', 'editor.uid = r.owner_uid AND editor.default_langcode = 1');
    $query->addField('editor', 'name', 'updated_by_name');
    $rows = $query
      ->fields('r', ['revision', 'payload_hash', 'created_at', 'owner_uid'])
      ->condition('draft_id', $draft_id)
      ->orderBy('revision', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    return array_map(static fn(array $row): array => [
      'revision' => (int) $row['revision'],
      'payload_hash' => (string) $row['payload_hash'],
      'created_at' => (int) $row['created_at'],
      'is_current' => (int) $row['revision'] === (int) $draft['revision'],
      'updated_by_uid' => (int) $row['owner_uid'],
      'updated_by_name' => (string) $row['updated_by_name'],
    ], $rows);
  }

  /**
   * Loads the current shared draft snapshot without mutation authority.
   */
  public function getDraftRevisionForViewing(string $draft_id, int $revision): array {
    $draft = $this->getDraft($draft_id);
    if ($revision !== (int) $draft['revision']) {
      throw new \OutOfBoundsException('storyline_draft_revision_not_found');
    }
    $query = $this->database->select(self::REVISION_TABLE, 'r');
    $query->leftJoin('users_field_data', 'editor', 'editor.uid = r.owner_uid AND editor.default_langcode = 1');
    $query->addField('editor', 'name', 'updated_by_name');
    $row = $query
      ->fields('r', ['revision', 'draft_payload', 'payload_hash', 'created_at', 'owner_uid'])
      ->condition('draft_id', $draft_id)
      ->condition('revision', $revision)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      throw new \OutOfBoundsException('storyline_draft_revision_not_found');
    }
    $draft['current_revision'] = (int) $draft['revision'];
    $draft['revision'] = (int) $row['revision'];
    $draft['payload'] = $this->migrateQuestModelPayload(
      $this->decodePayload((string) $row['draft_payload'])
    );
    $draft['payload_hash'] = (string) $row['payload_hash'];
    $draft['updated_at'] = (int) $row['created_at'];
    $draft['updated_by_uid'] = (int) $row['owner_uid'];
    $draft['updated_by_name'] = (string) $row['updated_by_name'];
    $draft['is_historical'] = FALSE;
    $draft['can_edit'] = FALSE;
    $draft['can_copy'] = TRUE;
    return $draft;
  }

  /**
   * Returns caller-relative draft metrics without exposing shared history.
   */
  public function summarizeDraftLibrary(): array {
    $uid = (int) $this->currentUser->id();
    if ($uid <= 0) {
      throw new \UnexpectedValueException('storyline_draft_auth_required');
    }
    $total = (int) $this->database->select(self::TABLE, 'd')
      ->condition('status', 'archived', '<>')
      ->countQuery()
      ->execute()
      ->fetchField();
    $mine = (int) $this->database->select(self::TABLE, 'd')
      ->condition('owner_uid', $uid)
      ->condition('status', 'archived', '<>')
      ->countQuery()
      ->execute()
      ->fetchField();
    $editing = (int) $this->database->select(self::TABLE, 'd')
      ->condition('owner_uid', $uid)
      ->condition('status', 'editing')
      ->countQuery()
      ->execute()
      ->fetchField();
    $archived = (int) $this->database->select(self::TABLE, 'd')
      ->condition('owner_uid', $uid)
      ->condition('status', 'archived')
      ->countQuery()
      ->execute()
      ->fetchField();
    $versions = (int) $this->database->select(self::REVISION_TABLE, 'r')
      ->condition('owner_uid', $uid)
      ->countQuery()
      ->execute()
      ->fetchField();
    return [
      'total_drafts' => $total,
      'my_drafts' => $mine,
      'shared_drafts' => max(0, $total - $mine),
      'my_editing_drafts' => $editing,
      'my_archived_drafts' => $archived,
      'my_saved_versions' => $versions,
    ];
  }

  /**
   * Permanently deletes one active owner draft or one admin-deleted archive.
   */
  public function deleteDraft(string $draft_id): array {
    $draft = $this->getDraft($draft_id);
    if ((string) ($draft['status'] ?? '') === 'archived') {
      $this->assertCanDeleteArchivedDraft();
    }
    else {
      $this->assertCanManageDraft($draft);
    }
    $transaction = $this->database->startTransaction();
    $this->database->delete(self::OPERATION_TABLE)
      ->condition('draft_id', $draft_id)
      ->execute();
    $this->database->delete(self::REDIRECT_TABLE)
      ->condition('replacement_draft_id', $draft_id)
      ->execute();
    $revision_count = $this->database->delete(self::REVISION_TABLE)
      ->condition('draft_id', $draft_id)
      ->execute();
    $deleted = $this->database->delete(self::TABLE)
      ->condition('draft_id', $draft_id)
      ->condition('owner_uid', (int) $draft['owner_uid'])
      ->execute();
    if ($deleted !== 1) {
      throw new \DomainException('storyline_draft_delete_conflict');
    }
    $this->syncInstitutionLibrary($draft_id, [], $draft['payload'] ?? []);
    return [
      'draft_id' => $draft_id,
      'title' => (string) ($draft['payload']['title'] ?? $draft_id),
      'deleted' => TRUE,
      'deleted_revisions' => (int) $revision_count,
    ];
  }

  /**
   * Creates an owner-isolated derivative from a shared draft.
   */
  public function copyDraft(string $source_draft_id, ?int $source_revision = NULL): array {
    $source = $source_revision === NULL
      ? $this->getDraftForViewing($source_draft_id)
      : $this->getDraftRevisionForViewing($source_draft_id, $source_revision);
    $uid = (int) $this->currentUser->id();
    $published_template_id = trim((string) ($source['published_template_id'] ?? ''));
    $payload = (string) ($source['status'] ?? '') === 'published'
      && $published_template_id !== ''
      ? (array) $source['payload']
      : $this->deriveOwnedDraftIdentity((array) $source['payload'], $uid);
    return $this->insertDraft(
      $uid,
      $payload,
      (string) ($source['published_template_id'] ?: $source['source_template_id']),
      $source_draft_id,
      (int) $source['revision'],
    );
  }

  /**
   * Inserts one new owner-bound draft.
   */
  private function insertDraft(
    int $uid,
    array $payload,
    string $template_id,
    ?string $source_draft_id,
    ?int $source_revision = NULL,
    bool $resume_existing = FALSE,
  ): array {
    $draft_id = $this->uuid->generate();
    if ($this->shouldAllocateNewStorylineIdentity($template_id, (string) ($payload['storyline_id'] ?? ''))) {
      $payload['storyline_id'] = 'storyline-' . $draft_id;
    }
    $now = $this->time->getRequestTime();
    $payload_json = $this->encodePayload($payload);
    $payload_hash = hash('sha256', $payload_json);
    $transaction = $this->database->startTransaction();
    try {
      $this->database->insert(self::TABLE)
        ->fields([
          'draft_id' => $draft_id,
          'owner_uid' => $uid,
          'source_draft_id' => $source_draft_id,
          'source_revision' => $source_revision,
          'source_template_id' => $template_id !== '' ? $template_id : NULL,
          'revision' => 1,
          'status' => 'editing',
          'active_storyline_key' => self::activeStorylineKey($payload),
          'draft_payload' => $payload_json,
          'payload_hash' => $payload_hash,
          'created_at' => $now,
          'updated_at' => $now,
          'published_template_id' => NULL,
          'published_at' => NULL,
          'publication_receipt' => NULL,
        ])
        ->execute();
    }
    catch (\Drupal\Core\Database\IntegrityConstraintViolationException $exception) {
      $transaction->rollBack();
      $existing_draft_id = $this->findLatestDraftIdForTemplate((string) $payload['storyline_id'], TRUE);
      if ($existing_draft_id === NULL) {
        throw $exception;
      }
      if (!$resume_existing) {
        throw new \DomainException('storyline_editable_draft_already_exists', 0, $exception);
      }
      $draft = $this->getDraftForViewing($existing_draft_id);
      $draft['current_state'] = $this->persistedDraftStatus((string) $draft['draft_id']);
      $draft['resumed_existing'] = TRUE;
      return $draft;
    }
    $this->insertRevisionSnapshot($draft_id, 1, $uid, $payload_json, $payload_hash, $now);
    unset($transaction);
    $draft = $this->getDraft($draft_id);
    $draft['current_state'] = $this->persistedDraftStatus($draft_id);
    return $this->hydrateStorylineActorPortraits($draft);
  }

  /**
   * Loads a shared draft for an authorized storyline editor.
   */
  public function getDraft(string $draft_id): array {
    $this->assertCanEdit();
    $draft = $this->loadDraftRow($draft_id);
    if ($draft === NULL) {
      throw new \OutOfBoundsException('storyline_draft_not_found');
    }
    $uid = (int) $this->currentUser->id();
    if ($uid <= 0) {
      throw new \UnexpectedValueException('storyline_draft_auth_required');
    }
    return $this->projectOwnership($draft);
  }

  /**
   * Build a publishable canonical storyline definition from one draft.
   */
  public function previewTemplateDefinition(string $draft_id): array {
    $draft = $this->getDraft($draft_id);
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    return $this->storylineManager->prepareStorylineDefinition(
      $this->buildTemplateDefinitionFromDraftPayload($payload)
    );
  }

  /**
   * Builds a campaign source from a particular draft revision.
   */
  public function buildCampaignDraftSource(array $draft): array {
    $draft_id = (string) $draft['draft_id'];
    $revision = (int) $draft['revision'];
    $uuid = str_replace('-', '', $draft_id);
    if (strlen($uuid) !== 32 || !ctype_xdigit($uuid) || $revision < 1) {
      throw new \InvalidArgumentException('storyline_draft_revision_invalid');
    }
    if ($this->objectiveTypes === NULL) {
      throw new \LogicException('storyline_objective_types_unavailable');
    }
    $version = 'd:' . rtrim(strtr(base64_encode(hex2bin($uuid)), '+/', '-_'), '=') . ':' . base_convert((string) $revision, 10, 36);
    $payload = $draft['payload'];
    $definition = $this->storylineManager->prepareStorylineDefinition(
      $this->buildTemplateDefinitionFromDraftPayload($payload)
    );
    $builder = new StorylineQuestRecordBuilder($this->objectiveTypes, $this->dependencyProjection());
    $rows = StorylineQuestRecordBuilder::rowsByTask((array) ($payload['process_flow']['objectives'] ?? []));
    $sources = [];
    $captures = [];
    foreach ((array) ($payload['process_flow']['tasks'] ?? []) as $task) {
      $quest_id = (string) $task['task_id'];
      $record = $builder->questRecord($task, $rows[$quest_id] ?? [], $payload, (string) $definition['template_id']);
      $record['version'] = $version;
      foreach (['tags', 'prerequisites', 'objectives_schema', 'rewards_schema', 'story_impact'] as $field) {
        $record[$field] = json_encode($record[$field], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      }
      $projected_quest_id = (string) $record['template_id'];
      $sources[$projected_quest_id] = $record;
      $captures[] = ['quest_id' => $projected_quest_id, 'version' => $version];
    }
    $definition['metadata']['quest_capture_contract'] = 'draft-v1';
    $definition['metadata']['quest_source_captures'] = $captures;
    $definition['metadata']['quest_draft_sources'] = $sources;
    $definition['metadata']['actor_capture_contract'] = 'published-v1';
    $definition['metadata']['actor_source_captures'] = (new StorylineRealizationService($this->database))
      ->describeStorylineActorVersions($definition);
    $definition['metadata']['item_capture_contract'] = 'published-v1';
    $definition['metadata']['item_source_captures'] = (new StorylineRealizationService($this->database))
      ->describeStorylineItemVersions($definition);
    return [
      'version' => $version,
      'draft_id' => $draft_id,
      'revision' => $revision,
      'template_data' => $definition,
    ];
  }

  /**
   * Validate one draft against canonical storyline contracts.
   */
  public function validateDraft(string $draft_id, string $profile = 'publication'): array {
    if (!in_array($profile, ['editing', 'publication'], TRUE)) {
      throw new \InvalidArgumentException('storyline_draft_validation_profile_invalid');
    }
    try {
      $definition = $this->previewTemplateDefinition($draft_id);
    }
    catch (\InvalidArgumentException | \DomainException $exception) {
      $code = trim($exception->getMessage());
      if (!str_starts_with($code, 'storyline_draft_')) {
        throw $exception;
      }
      $validation = [
        'valid' => FALSE,
        'profile' => $profile,
        'payload_type' => 'definition',
        'errors' => [$code],
        'warnings' => [],
        'error_count' => 1,
        'warning_count' => 0,
        'stage_count' => 1,
        'stages' => [[
          'stage' => 'draft_materialization',
          'valid' => FALSE,
          'error_count' => 1,
          'warning_count' => 0,
          'errors' => [$code],
          'warnings' => [],
          'findings' => [[
            'severity' => 'error',
            'code' => $code,
            'message' => str_replace('_', ' ', ucfirst($code)),
          ]],
        ]],
        'analysis' => [],
        'definition' => [],
      ];
      return $validation;
    }
    $validation = $this->storylineManager->validateStorylineEndToEndContract($definition, 'definition');
    $draft = $this->getDraft($draft_id);
    $room_bindings = (array) ($draft['payload']['objects']['rooms']['generation_specs'] ?? []);
    $binding_errors = $this->storylineManager->validateAuthoredRoomDungeonBindings($room_bindings);
    $scene_findings = self::roomSceneFindings($draft['payload'] ?? [], $definition);
    $binding_findings = [];
    foreach ($binding_errors as $binding_error) {
      if (preg_match("/room '([^']+)' is not placed in district '([^']+)'/", $binding_error, $match) !== 1) {
        continue;
      }
      $binding_findings[] = [
        'severity' => 'error',
        'code' => 'DCV_AUTHORED_ROOM_NOT_IN_DISTRICT',
        'message' => $binding_error,
        'entity_type' => 'district',
        'entity_id' => $match[2],
        'room_id' => $match[1],
        'owner' => 'dungeon_editor',
      ];
    }
    $validation['stages']['authored_room_district_bindings'] = [
      'valid' => $binding_errors === [] && $scene_findings === [],
      'errors' => array_merge(array_column($scene_findings, 'message'), $binding_errors),
      'findings' => array_merge($scene_findings, $binding_findings),
    ];
    $stages = is_array($validation['stages'] ?? NULL) ? $validation['stages'] : [];
    $dependency_stage = $this->dependencyValidationStage($definition);
    if ($dependency_stage !== NULL) {
      $stages['storyline_dependencies'] = $dependency_stage;
    }
    $choice_findings = $this->authoredChoiceFindings($draft['payload'] ?? []);
    if ($choice_findings !== []) {
      $progression = is_array($stages['questline_progression'] ?? NULL) ? $stages['questline_progression'] : [];
      $by_severity = static fn(string $severity): array => array_column(array_filter($choice_findings, static fn(array $finding): bool => $finding['severity'] === $severity), 'message');
      $progression_errors = array_merge($by_severity('error'), (array) ($progression['errors'] ?? []));
      $stages['questline_progression'] = [
        'valid' => $progression_errors === [],
        'errors' => $progression_errors,
        'warnings' => array_merge($by_severity('warning'), (array) ($progression['warnings'] ?? [])),
        'findings' => array_merge($choice_findings, (array) ($progression['findings'] ?? [])),
      ] + $progression;
    }
    $sheet_findings = array_merge(
      $this->actorPlacementFindings($draft),
      self::institutionFindings($draft['payload'] ?? []),
      self::actorSheetFindings($draft['payload'] ?? []),
    );
    $home_findings = $this->actorHomeFindings($draft['payload'] ?? []);
    $sheet_errors = array_values(array_filter($sheet_findings, static fn(array $finding): bool => ($finding['severity'] ?? '') === 'error'));
    $sheet_warnings = array_values(array_filter($sheet_findings, static fn(array $finding): bool => ($finding['severity'] ?? '') === 'warning'));
    $stages['actor_character_sheets'] = [
      'valid' => $sheet_errors === [],
      'errors' => array_column($sheet_errors, 'message'),
      'warnings' => array_values(array_unique(array_merge(
        $this->questGiverWarnings($draft),
        $this->actorTieWarnings($draft['payload'] ?? []),
        array_column($sheet_warnings, 'message'),
      ))),
      'findings' => array_merge($sheet_findings, $home_findings),
    ];
    $item_specs = (array) ($draft['payload']['objects']['items']['generation_specs'] ?? []);
    if ($item_specs === []) {
      $finding = [
        'severity' => 'warning',
        'code' => 'storyline_optional_items_missing',
        'message' => 'This storyline has no items. Items are optional; add an item or defer this check under Review warnings.',
        'entity_type' => 'storyline',
        'entity_id' => (string) ($draft['payload']['storyline_id'] ?? ''),
        'route' => 'draft_operation',
        'path' => '/objects/items/generation_specs',
      ];
      $validation['warnings'][] = $finding['message'];
      $validation['warning_count'] = count((array) ($validation['warnings'] ?? []));
      $entity_stage = is_array($stages['entity_type_contracts'] ?? NULL)
        ? $stages['entity_type_contracts']
        : [];
      $entity_stage['warnings'][] = $finding['message'];
      $entity_stage['findings'][] = $finding;
      $entity_stage['warning_count'] = count((array) ($entity_stage['warnings'] ?? []));
      $stages['entity_type_contracts'] = $entity_stage;
    }
    $hierarchy = $this->draftHierarchyStatus($draft);
    $world = $this->worldPlacementStatus($draft);
    $entry = $this->entryLocationStatus($draft);
    $hierarchy_findings = array_values(array_filter(
      (array) ($hierarchy['findings'] ?? []),
      static fn(array $finding): bool => ($finding['code'] ?? '') !== 'district_campaign_start_location_missing',
    ));
    $hierarchy_findings = array_merge(
      $hierarchy_findings,
      $entry['findings'],
      $this->districtStartLocationStatus($entry['district_id']),
    );
    $hierarchy_errors = array_values(array_filter($hierarchy_findings, static fn(array $finding): bool => ($finding['severity'] ?? '') === 'error'));
    $hierarchy_warnings = array_values(array_filter($hierarchy_findings, static fn(array $finding): bool => ($finding['severity'] ?? '') === 'warning'));
    $stages['district_room_validation'] = [
      'valid' => $hierarchy_errors === [],
      'errors' => array_column($hierarchy_errors, 'message'),
      'warnings' => array_values(array_unique(array_column($hierarchy_warnings, 'message'))),
      'findings' => $hierarchy_findings,
    ];
    $stages['world_placement'] = [
      'valid' => $world['valid'],
      'errors' => array_column(array_filter(
        $world['findings'],
        static fn(array $finding): bool => ($finding['severity'] ?? '') === 'error',
      ), 'message'),
      'warnings' => array_column(array_filter(
        $world['findings'],
        static fn(array $finding): bool => ($finding['severity'] ?? '') === 'warning',
      ), 'message'),
      'findings' => $world['findings'],
    ];
    $stages['authored_questline_edges'] = [
      'valid' => TRUE,
      'errors' => [],
      'warnings' => $this->validateAuthoredQuestlineEdgeProjection($draft['payload'] ?? [], $definition),
    ];
    $image_findings = $this->imageValidation?->warnings('storyline', $draft_id) ?? [];
    $stages['storyline_image'] = [
      'valid' => TRUE,
      'errors' => [],
      'warnings' => array_column($image_findings, 'message'),
      'findings' => $image_findings,
    ];
    $stages['id_integrity'] = $this->idIntegrityStage($draft['payload'] ?? []);
    $deferred_checks = self::deferredChecksForDraft($draft);
    if ($deferred_checks !== []) {
      $stages = self::filterDeferredFindings($stages, $deferred_checks);
      $validation['stages'] = self::filterDeferredFindings((array) ($validation['stages'] ?? []), $deferred_checks);
      $validation['warnings'] = array_values(array_filter(
        (array) ($validation['warnings'] ?? []),
        static fn(mixed $warning): bool => !is_string($warning)
          || !self::findingCoveredByDeferredCheck('', $warning, '', $deferred_checks),
      ));
    }
    $stage_summaries = [];
    $blocking_errors = [];
    $warnings = array_values(array_filter((array) ($validation['warnings'] ?? []), static fn($warning): bool => is_string($warning) && trim($warning) !== ''));
    $pending_publication = [];
    $pending_messages = [];
    $pending_stage = [];
    if (is_array($stages['entity_type_contracts'] ?? NULL)) {
      [$pending_publication, $pending_messages, $pending_stage] = self::draftPendingPublication(
        $draft['payload'] ?? [],
        $stages,
        (string) ($definition['template_id'] ?? ''),
      );
    }
    [$stage_summaries, $blocking_errors, $warnings] = self::normalizeStageSummaries(
      $stages,
      $profile,
      (array) ($validation['stages'] ?? []),
      $pending_publication,
      $pending_messages,
      $pending_stage,
      $warnings,
    );
    $blocking_errors = array_values(array_unique($blocking_errors));
    $warnings = array_values(array_unique($warnings));
    $hierarchy = $this->draftHierarchyStatus(
      $draft,
      self::pendingPublicationItemIds(
        $draft['payload'] ?? [],
        ['pending_publication' => $pending_publication, 'stages' => $stage_summaries],
        (string) ($definition['template_id'] ?? ''),
      ),
    );
    $validation = [
      'valid' => $blocking_errors === [],
      'profile' => $profile,
      'payload_type' => 'definition',
      'errors' => $blocking_errors,
      'warnings' => $warnings,
      'error_count' => count($blocking_errors),
      'warning_count' => count($warnings),
      'pending_publication' => $pending_publication,
      'stage_count' => count($stage_summaries),
      'stages' => $stage_summaries,
      'analysis' => is_array($validation['analysis'] ?? NULL) ? $validation['analysis'] : [],
      'hierarchy' => $hierarchy,
      'world' => $world,
      'definition' => $definition,
    ];
    $structure = $this->structureValidation($draft, $profile);
    $structure_findings = $structure['findings'];
    if ($deferred_checks !== []) {
      $structure_findings = array_values(array_filter(
        $structure_findings,
        static fn(array $finding): bool => !self::findingCoveredByDeferredCheck(
          'structure',
          (string) ($finding['message'] ?? ''),
          (string) ($finding['code'] ?? ''),
          $deferred_checks,
        ),
      ));
    }
    $validation['findings'] = array_merge(
      $structure_findings,
      self::legacyScopedFindings(array_values(array_filter($stage_summaries, 'is_array'))),
    );
    $validation['validation_bindings'] = $structure['bindings'];
    $validation['playable_tasks'] = $structure['playable_tasks'];
    $validation['task_playability'] = $structure['task_playability'];
    $validation['completeness_percent'] = $structure['completeness_percent'];
    return $validation;
  }

  /**
   * Builds the identifier-integrity validation stage for one draft payload.
   */
  protected function idIntegrityStage(array $payload): array {
    $findings = $this->idIntegrity?->findings($payload) ?? [];
    return [
      'valid' => $findings === [],
      'errors' => array_column($findings, 'message'),
      'warnings' => [],
      'findings' => $findings,
    ];
  }

  /**
   * Determines whether errors in one validation stage block the current profile.
   */
  protected static function stageIsBlocking(string $stage_key, string $profile, array $validated_stages): bool {
    if (in_array($stage_key, self::BLOCKING_VALIDATION_STAGES, TRUE)) {
      return TRUE;
    }
    $publication_blocking = $profile === 'publication'
      && (array_key_exists($stage_key, $validated_stages) || $stage_key === 'id_integrity');
    return $publication_blocking;
  }

  /**
   * Resolve the storyline template ID used to scope task-owned references.
   */
  private function pendingPublicationStorylineId(array $payload, array $validation): string {
    $template_id = $validation['definition']['template_id'] ?? NULL;
    if (is_string($template_id) && trim($template_id) !== '') {
      return trim($template_id);
    }
    return $this->sanitizeIdentifier((string) ($payload['storyline_id'] ?? $payload['title'] ?? ''));
  }

  /**
   * Separates clean draft-owned references from real canonical failures.
   *
   * @return array{
   *   0: array<int, array{entity_type: string, entity_id: string, message: string}>,
   *   1: array<string, true>,
   *   2: array<string, string>
   * }
   *   Pending publication messages, their lookup map, and message-to-stage map.
   */
  private static function draftPendingPublication(array $payload, array $stages, string $storyline_id): array {
    $owned = ['npc' => [], 'district' => [], 'item' => [], 'room' => [], 'quest' => []];
    foreach ((array) ($payload['objects']['actors']['generation_specs'] ?? []) as $row) {
      $id = trim((string) ($row['actor_id'] ?? ''));
      if ($id !== '') {
        $owned['npc'][$id] = trim((string) ($row['display_name'] ?? $row['role'] ?? 'New actor')) ?: 'New actor';
      }
    }
    foreach ((array) ($payload['objects']['dungeons']['generation_specs'] ?? []) as $row) {
      $id = trim((string) ($row['dungeon_id'] ?? ''));
      if ($id !== '') {
        $owned['district'][$id] = trim((string) ($row['purpose'] ?? 'New district')) ?: 'New district';
      }
    }
    foreach ((array) ($payload['objects']['items']['generation_specs'] ?? []) as $row) {
      $id = trim((string) ($row['item_id'] ?? ''));
      if ($id !== '') {
        $owned['item'][$id] = trim((string) ($row['purpose'] ?? 'New item')) ?: 'New item';
      }
    }
    foreach ((array) ($payload['objects']['rooms']['generation_specs'] ?? []) as $row) {
      $id = trim((string) ($row['room_id'] ?? ''));
      if ($id !== '') {
        $owned['room'][$id] = trim((string) ($row['narrative'] ?? 'New room grouping')) ?: 'New room grouping';
      }
    }
    $task_rows = array_values(array_filter((array) ($payload['process_flow']['tasks'] ?? []), 'is_array'));
    $task_ids = array_values(array_filter(
      array_map(static fn(array $row): string => trim((string) ($row['task_id'] ?? '')), $task_rows),
      static fn(string $id): bool => $id !== '',
    ));
    if ($task_ids !== [] && trim($storyline_id) === '') {
      throw new \LogicException('storyline_draft_pending_publication_storyline_id_missing');
    }
    $quest_id_map = $task_ids !== [] ? self::questIdMapForTemplate($storyline_id, $task_rows) : [];
    $quest_scoped_to_raw = [];
    foreach ($task_rows as $row) {
      $id = trim((string) ($row['task_id'] ?? ''));
      if ($id !== '') {
        $scoped_id = $quest_id_map[$id] ?? $id;
        $quest_scoped_to_raw[$scoped_id] = $id;
        $label = trim((string) ($row['goal']['text'] ?? $row['goal_text'] ?? $row['title'] ?? ''));
        $owned['quest'][$scoped_id] = $label !== '' ? $label : ucwords(str_replace(['-', '_'], ' ', $id));
      }
    }
    $resolve_owned_quest = static function (string $quest_id) use ($owned, $quest_id_map): ?string {
      if (isset($owned['quest'][$quest_id])) {
        return $quest_id;
      }
      $mapped = $quest_id_map[$quest_id] ?? NULL;
      if ($mapped !== NULL && isset($owned['quest'][$mapped])) {
        return $mapped;
      }
      return NULL;
    };
    $other_messages = [];
    foreach ($stages as $stage_key => $stage) {
      if ((string) $stage_key === 'entity_type_contracts') {
        continue;
      }
      foreach (['errors', 'warnings'] as $field) {
        foreach ((array) ($stage[$field] ?? []) as $message) {
          if (is_string($message) && trim($message) !== '') {
            $other_messages[] = trim($message);
          }
        }
      }
      foreach ((array) ($stage['findings'] ?? []) as $finding) {
        if (is_array($finding) && is_string($finding['message'] ?? NULL)) {
          $other_messages[] = trim($finding['message']);
        }
      }
    }
    $pending = [];
    $messages = [];
    $message_stage = [];
    $seen = [];
    foreach ((array) ($stages['entity_type_contracts']['errors'] ?? []) as $message) {
      if (!is_string($message)
        || preg_match('/^\[entity_type_contracts:([^\]]+)\][^(]*\(([^)]+)\):.*(?:not found|missing from canonical)/iu', $message, $match) !== 1) {
        continue;
      }
      $entity_type = strtolower(trim($match[1]));
      $entity_id = trim($match[2]);
      if ($entity_type === 'quest') {
        $resolved = $resolve_owned_quest($entity_id);
        if ($resolved === NULL) {
          continue;
        }
        $raw_id = $quest_scoped_to_raw[$resolved] ?? $entity_id;
        $entity_id = $resolved;
        $needs_work = array_filter(
          $other_messages,
          static fn(string $other): bool => str_contains($other, $entity_id) || str_contains($other, $raw_id),
        );
      }
      else {
        if (!isset($owned[$entity_type][$entity_id])) {
          continue;
        }
        $needs_work = array_filter(
          $other_messages,
          static fn(string $other): bool => str_contains($other, $entity_id),
        );
      }
      if ($needs_work !== []) {
        continue;
      }
      $key = $entity_type . ':' . $entity_id;
      if (isset($seen[$key])) {
        $messages[$message] = TRUE;
        continue;
      }
      $seen[$key] = TRUE;
      $messages[$message] = TRUE;
      $message_stage[$message] = 'entity_type_contracts';
      $pending[] = [
        'entity_type' => $entity_type,
        'entity_id' => $entity_id,
        'message' => sprintf(
          '%s (%s) is authored and pending canonical publication.',
          rtrim((string) $owned[$entity_type][$entity_id], '.'),
          $entity_type,
        ),
      ];
    }
    foreach ((array) ($stages['cross_references']['errors'] ?? []) as $message) {
      if (!is_string($message)
        || preg_match("/^Linked quest '([^']+)' is missing from canonical quest templates\.$/u", $message, $match) !== 1) {
        continue;
      }
      $quest_id = trim($match[1]);
      $scoped_id = $resolve_owned_quest($quest_id);
      if ($scoped_id === NULL) {
        continue;
      }
      $needs_work = array_filter(
        $other_messages,
        static fn(string $other): bool => $other !== $message
          && (str_contains($other, $quest_id) || str_contains($other, $scoped_id)),
      );
      if ($needs_work !== []) {
        continue;
      }
      $key = 'quest:' . $scoped_id;
      if (isset($seen[$key])) {
        $messages[$message] = TRUE;
        continue;
      }
      $seen[$key] = TRUE;
      $messages[$message] = TRUE;
      $message_stage[$message] = 'cross_references';
      $pending[] = [
        'entity_type' => 'quest',
        'entity_id' => $scoped_id,
        'message' => sprintf(
          '%s (quest) is authored and pending canonical publication.',
          rtrim((string) $owned['quest'][$scoped_id], '.'),
        ),
      ];
    }
    return [$pending, $messages, $message_stage];
  }

  /**
   * Drafted item ids that still await canonical creation and attachment.
   *
   * @return array<string, true>
   */
  private static function pendingPublicationItemIds(array $payload, array $validation, string $storyline_id): array {
    if (($validation['profile'] ?? '') === 'not_run') {
      return [];
    }
    $entries = is_array($validation['pending_publication'] ?? NULL)
      ? $validation['pending_publication']
      : [];
    $stage_map = [];
    if (is_array($validation['stages'] ?? NULL)) {
      foreach ($validation['stages'] as $stage) {
        if (!is_array($stage)) {
          continue;
        }
        $key = (string) ($stage['stage'] ?? '');
        if ($key !== '') {
          $stage_map[$key] = $stage;
        }
        $entries = array_merge($entries, is_array($stage['pending_publication'] ?? NULL) ? $stage['pending_publication'] : []);
      }
    }
    $has_quest_entry = FALSE;
    foreach ($entries as $entry) {
      if (is_array($entry)
        && ($entry['entity_type'] ?? '') === 'quest'
        && trim((string) ($entry['entity_id'] ?? '')) !== '') {
        $has_quest_entry = TRUE;
        break;
      }
    }
    $has_quest_task = FALSE;
    foreach ((array) ($payload['process_flow']['tasks'] ?? []) as $row) {
      if (is_array($row) && trim((string) ($row['task_id'] ?? '')) !== '') {
        $has_quest_task = TRUE;
        break;
      }
    }
    if (($has_quest_entry || $has_quest_task) && trim($storyline_id) === '') {
      throw new \LogicException('storyline_draft_pending_publication_storyline_id_missing');
    }
    if ($entries === [] && $stage_map !== []) {
      [$derived] = self::draftPendingPublication($payload, $stage_map, $storyline_id);
      $entries = $derived;
    }
    $ids = [];
    foreach ($entries as $entry) {
      if (is_array($entry) && ($entry['entity_type'] ?? '') === 'item') {
        $id = trim((string) ($entry['entity_id'] ?? ''));
        if ($id !== '') {
          $ids[$id] = TRUE;
        }
      }
    }
    return $ids;
  }

  public function validateAndStoreDraft(string $draft_id, string $profile = 'publication'): array {
    $draft = $this->getDraft($draft_id);
    $validation = $this->validateDraft($draft_id, $profile);
    $this->rememberDraftValidation($draft, $validation);
    return $validation;
  }

  /**
   * Stores an already-computed validation result with its matching draft.
   *
   * This is also used after a validation-invariant progress deferral so the
   * next editor request can use saved state without rerunning child validation.
   */
  public function rememberDraftValidation(array $draft, array $validation): void {
    $profile = trim((string) ($validation['profile'] ?? 'editing')) ?: 'editing';
    $status = $this->summarizeDraftState($draft, $validation);
    $this->storeValidationRun($draft, $profile, $validation, $status);
    $this->storeLatestDraftStatus(
      (string) $draft['draft_id'],
      (int) $draft['revision'],
      $status,
      $validation,
      $profile,
    );
  }

  private function dependencyValidationStage(array $definition): ?array {
    if (!is_array($definition['metadata'] ?? NULL)
      || !array_key_exists('storyline_dependencies', $definition['metadata'])
      || $definition['metadata']['storyline_dependencies'] === []) {
      return NULL;
    }
    try {
      $this->storylineManager->resolveTemplateDependencies((string) $definition['template_id'], $definition);
      $warning = 'Storyline dependencies can be published, but campaign attachment is not available until dependency composition is implemented.';
      return [
        'valid' => TRUE,
        'errors' => [],
        'warnings' => [$warning],
        'findings' => [[
          'severity' => 'warning',
          'code' => 'storyline_dependency_composition_unavailable',
          'message' => $warning,
        ]],
      ];
    }
    catch (\InvalidArgumentException | \UnexpectedValueException | \OutOfBoundsException $exception) {
      $error = 'Storyline dependency could not be resolved: ' . $exception->getMessage();
    }
    return ['valid' => FALSE, 'errors' => [$error]];
  }

  /**
   * Returns the human-authoring completion state for one draft.
   */
  public function summarizeDraftStatus(string $draft_id, string $profile = 'editing'): array {
    $draft = $this->getDraft($draft_id);
    $validation = $this->validateDraft($draft_id, $profile);
    $this->rememberDraftValidation($draft, $validation);
    return $this->summarizeDraftState($draft, $validation);
  }

  public function persistedDraftStatus(string $draft_id, ?string $profile = NULL): array {
    $draft = $this->loadDraftRow($draft_id);
    if ($draft === NULL) {
      throw new \OutOfBoundsException('storyline_draft_not_found');
    }
    $run = json_decode((string) ($draft['last_validation_run'] ?? ''), TRUE);
    $projected = $this->projectOwnership($draft);
    $run_profile = is_array($run) && in_array(($run['profile'] ?? ''), ['editing', 'publication'], TRUE)
      ? (string) $run['profile']
      : 'editing';
    $profile_matches = $profile === NULL || $profile === $run_profile;
    if (is_array($run)
      && (int) ($run['revision'] ?? -1) === (int) $draft['revision']
      && (string) ($run['payload_hash'] ?? '') === (string) $draft['payload_hash']
      && is_array($run['validation'] ?? NULL)
      && $profile_matches) {
      $validation = $run['validation'];
      $live_hierarchy = $this->draftHierarchyStatus(
        $projected,
        self::pendingPublicationItemIds(
          $projected['payload'] ?? [],
          $validation,
          $this->pendingPublicationStorylineId($projected['payload'] ?? [], $validation),
        ),
      );
      $stored_bindings = is_array($validation['validation_bindings'] ?? NULL)
        ? $validation['validation_bindings']
        : NULL;
      $bindings_stale = $stored_bindings === NULL
        || !$this->bindingsMatchStored($projected, $stored_bindings);
      if ($bindings_stale
        || !$this->hierarchySnapshotMatches($validation['hierarchy'] ?? NULL, $live_hierarchy)) {
        $target_profile = $profile ?? $run_profile;
        try {
          $validation = $this->validateDraft($draft_id, $target_profile);
          $this->rememberDraftValidation($projected, $validation);
          return $this->summarizeDraftState($projected, $validation);
        }
        catch (\Throwable $exception) {
          // Refresh failures surface as a visible error instead of stale findings.
          $message = 'Draft validation refresh failed: ' . $exception->getMessage();
          $failure_finding = [
            'code' => 'validation_refresh_failed',
            'severity' => 'error',
            'path' => '',
            'message' => $message,
          ];
          return $this->summarizeDraftState($projected, [
            'valid' => FALSE,
            'profile' => $target_profile,
            'error_count' => 1,
            'warning_count' => 0,
            'errors' => [$message],
            'warnings' => [],
            'findings' => [$failure_finding],
            'pending_publication' => [],
            'stages' => [[
              'stage' => 'status_refresh',
              'valid' => FALSE,
              'errors' => [$message],
              'warnings' => [],
              'findings' => [$failure_finding],
            ]],
            'analysis' => [],
            'hierarchy' => $live_hierarchy,
            'world' => [],
            'definition' => [],
          ]);
        }
      }
      $validation['hierarchy'] = $live_hierarchy;
      return $this->summarizeDraftState($projected, $validation);
    }
    $target_profile = $profile ?? $run_profile;
    try {
      $validation = $this->validateDraft($draft_id, $target_profile);
      $this->rememberDraftValidation($projected, $validation);
      return $this->summarizeDraftState($projected, $validation);
    }
    catch (\Throwable $exception) {
      $message = 'Draft validation failed: ' . $exception->getMessage();
      return $this->summarizeDraftState($projected, [
        'valid' => FALSE,
        'profile' => $target_profile,
        'error_count' => 1,
        'warning_count' => 0,
        'errors' => [$message],
        'warnings' => [],
        'findings' => [[
          'code' => 'validation_failed',
          'severity' => 'error',
          'path' => '',
          'message' => $message,
        ]],
        'pending_publication' => [],
        'stages' => [[
          'stage' => 'validation',
          'valid' => FALSE,
          'errors' => [$message],
          'warnings' => [],
          'findings' => [],
        ]],
        'analysis' => [],
        'hierarchy' => $this->draftHierarchyStatus($projected),
        'world' => [],
        'definition' => [],
      ]);
    }
  }

  /**
   * Returns the status view for one institution in the storyline item shape.
   */
  public function institutionStatus(string $draft_id, string $institution_id): array {
    $status = $this->persistedDraftStatus($draft_id);
    $entry = NULL;
    foreach ((array) ($status['hierarchy']['institutions'] ?? []) as $candidate) {
      if (is_array($candidate) && (string) ($candidate['institution_id'] ?? '') === $institution_id) {
        $entry = $candidate;
        break;
      }
    }
    if ($entry === NULL) {
      throw new \OutOfBoundsException('storyline_institution_status_missing:' . $institution_id);
    }
    $draft = $this->getDraft($draft_id);
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $findings = array_values(array_filter(
      self::institutionFindings($payload),
      static fn(array $finding): bool => (string) ($finding['institution_id'] ?? '') === $institution_id,
    ));

    $target_map = [
      'identity' => 'institution-identity',
      'canon' => 'institution-identity',
      'pub' => 'institution-identity',
      'dependency' => 'institution-role',
      'flow' => 'institution-role',
      'image' => 'institution-image',
    ];
    $checks = [];
    foreach ((array) ($entry['validation_checks'] ?? []) as $check) {
      if (!is_array($check)) {
        throw new \UnexpectedValueException('storyline_institution_validation_check_invalid:' . $institution_id);
      }
      $type = (string) ($check['check_type'] ?? '');
      $state = (string) ($check['state'] ?? '');
      if (!isset($target_map[$type])) {
        throw new \UnexpectedValueException('storyline_institution_check_type_unknown:' . $type);
      }
      if (!in_array($state, EditorDraftStatusProjection::CHECK_STATES, TRUE)) {
        throw new \UnexpectedValueException('storyline_institution_check_state_unknown:' . $state);
      }
      $checks[] = [
        'label' => (string) ($check['label'] ?? ''),
        'status' => strtoupper($state === 'na' ? 'N/A' : $state),
        'detail' => (string) ($check['detail'] ?? ''),
        'target' => $target_map[$type],
      ];
    }

    $pass_checks = 0;
    $fail_checks = 0;
    $warn_checks = 0;
    $needed = [];
    $needed_items = [];
    foreach ($checks as $check) {
      if ($check['status'] === 'PASS') {
        $pass_checks++;
        continue;
      }
      if ($check['status'] === 'FAIL') {
        $fail_checks++;
      }
      elseif ($check['status'] === 'WARN') {
        $warn_checks++;
      }
      else {
        continue;
      }
      $text = $check['label'] . ($check['detail'] !== '' ? ': ' . $check['detail'] : '');
      $needed[] = $text;
      $needed_items[] = ['text' => $text, 'target' => $check['target']];
    }
    $warning_findings = [];
    $error_findings = [];
    foreach ($findings as $finding) {
      $message = (string) ($finding['message'] ?? '');
      if (($finding['severity'] ?? '') === 'error') {
        $error_findings[] = $finding;
        $needed[] = $message;
        $needed_items[] = ['text' => $message, 'target' => 'institution-role'];
        continue;
      }
      $warning_findings[] = $finding;
      $needed[] = $message;
      $needed_items[] = ['text' => $message, 'target' => 'institution-role'];
    }

    $error_count = $fail_checks + count($error_findings);
    $warning_count = $warn_checks + count($warning_findings);
    if ($error_count > 0) {
      $pass_fail = 'FAIL';
      $status_label = 'Error';
    }
    elseif ($warning_count > 0) {
      $pass_fail = 'WARN';
      $status_label = 'Warning';
    }
    else {
      $pass_fail = 'PASS';
      $status_label = 'Success';
    }
    $total_checks = count($checks) + count($findings);
    $percent_complete = $total_checks > 0 ? (int) round(($pass_checks / $total_checks) * 100) : 100;
    return [
      'checks' => $checks,
      'pass_checks' => $pass_checks,
      'warning_findings' => $warning_findings,
      'error_findings' => $error_findings,
      'error_count' => $error_count,
      'warning_count' => $warning_count,
      'total_checks' => $total_checks,
      'passed_total' => $pass_checks,
      'percent_complete' => $percent_complete,
      'pass_fail' => $pass_fail,
      'status_label' => $status_label,
      'needed' => $needed,
      'needed_items' => $needed_items,
    ];
  }

  /**
   * Reads the persisted validation status for list views.
   *
   * Every draft mutation stores its validation run; list views never run live
   * validation or child-object checks.
   */
  public function lastPersistedDraftStatus(string $draft_id): ?array {
    $draft = $this->loadDraftRow($draft_id);
    if ($draft === NULL) {
      return NULL;
    }
    return $this->validationStatusFromRow($draft);
  }

  /**
   * Rewrites a stored draft payload into the canonical current model.
   *
   * Migration happens on every load; this persists the migrated payload so
   * stored data and payload hashes stop depending on read-time repair.
   */
  public function canonicalizeStoredDraftPayload(string $draft_id): bool {
    $row = $this->database->select(self::TABLE, 'd')
      ->fields('d', ['draft_id', 'revision', 'draft_payload', 'payload_hash'])
      ->condition('d.draft_id', $draft_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      throw new \OutOfBoundsException('storyline_draft_not_found');
    }
    $payload = $this->decodePayload((string) $row['draft_payload']);
    if (!is_array($payload['process_flow'] ?? NULL)) {
      $payload['process_flow'] = [];
    }
    $payload = $this->migrateQuestModelPayload($payload);
    $payload = self::normalizeStorylineItemPlacement($payload);
    $payload = self::normalizeSceneOrderPerChapter($payload);
    $payload['process_flow']['narrative_architecture'] = $this->normalizeNarrativeArchitecture(
      $payload['process_flow']['narrative_architecture'] ?? []
    );
    $payload = $this->dedupeDistrictAndRoomBindings($payload);
    $encoded = $this->encodePayload($payload);
    $hash = hash('sha256', $encoded);
    if ($encoded === (string) $row['draft_payload']
      && $hash === (string) $row['payload_hash']) {
      return FALSE;
    }
    $transaction = $this->database->startTransaction();
    try {
      $this->database->update(self::TABLE)
        ->fields([
          'draft_payload' => $encoded,
          'payload_hash' => $hash,
          'last_validation_run' => NULL,
        ])
        ->condition('draft_id', $draft_id)
        ->condition('revision', (int) $row['revision'])
        ->execute();
      $this->database->update(self::REVISION_TABLE)
        ->fields([
          'draft_payload' => $encoded,
          'payload_hash' => $hash,
        ])
        ->condition('draft_id', $draft_id)
        ->condition('revision', (int) $row['revision'])
        ->execute();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    return TRUE;
  }

  /**
   * Compares stored and live hierarchy projections while ignoring run stamps.
   */
  private function hierarchySnapshotMatches(mixed $stored, array $live): bool {
    if (!is_array($stored)) {
      return FALSE;
    }
    return $this->comparableHierarchySnapshot($stored) == $this->comparableHierarchySnapshot($live);
  }

  private function comparableHierarchySnapshot(array $value): array {
    foreach ($value as $key => $item) {
      if (in_array((string) $key, ['validated_at', 'validation_revision', 'refreshed_at'], TRUE)) {
        unset($value[$key]);
        continue;
      }
      if (is_array($item)) {
        $value[$key] = $this->comparableHierarchySnapshot($item);
      }
    }
    return $value;
  }

  public function persistCurrentStatus(string $draft_id, array $status): void {
    $draft = $this->loadDraftRow($draft_id);
    if ($draft === NULL) {
      throw new \OutOfBoundsException('storyline_draft_not_found');
    }
    $run = json_decode((string) ($draft['last_validation_run'] ?? ''), TRUE);
    if (!is_array($run)
      || (int) ($run['revision'] ?? -1) !== (int) $draft['revision']
      || (string) ($run['payload_hash'] ?? '') !== (string) $draft['payload_hash']
      || !is_array($run['validation'] ?? NULL)) {
      throw new \DomainException('storyline_validation_run_missing_or_stale');
    }
    $run['status'] = $status;
    $run['status_updated_at'] = time();
    $this->database->update(self::TABLE)
      ->fields(['last_validation_run' => json_encode($run, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)])
      ->condition('draft_id', $draft_id)
      ->condition('revision', (int) $draft['revision'])
      ->condition('payload_hash', (string) $draft['payload_hash'])
      ->execute();
  }

  private function validationStatusFromRow(array $row): ?array {
    $run = json_decode((string) ($row['last_validation_run'] ?? ''), TRUE);
    if (!is_array($run)
      || (int) ($run['revision'] ?? -1) !== (int) ($row['revision'] ?? -2)
      || (string) ($run['payload_hash'] ?? '') !== (string) ($row['payload_hash'] ?? '')
      || !is_array($run['status'] ?? NULL)) {
      return NULL;
    }
    return $run['status'];
  }

  /**
   * Reads the last explicit status run without revalidating child objects.
   */
  public function latestDraftStatus(string $draft_id, ?int $revision = NULL, ?string $profile = NULL): ?array {
    if ($this->state === NULL) {
      return NULL;
    }
    $snapshot = $this->state->get($this->statusStateKey($draft_id));
    if (!is_array($snapshot) || !is_array($snapshot['status'] ?? NULL)) {
      return NULL;
    }
    if ($revision !== NULL && (int) ($snapshot['revision'] ?? -1) !== $revision) {
      return NULL;
    }
    if ($profile !== NULL && (string) ($snapshot['profile'] ?? '') !== $profile) {
      return NULL;
    }
    $status = $snapshot['status'];
    $status['missing_content'] = self::orderedMissingContent((array) ($status['missing_content'] ?? []));
    $status['next_steps'] = self::recommendNextAuthoringAction($status);
    return $status;
  }

  public function latestDraftValidation(string $draft_id, ?int $revision = NULL, ?string $profile = NULL): ?array {
    if ($this->state === NULL) {
      return NULL;
    }
    $snapshot = $this->state->get($this->statusStateKey($draft_id));
    if (!is_array($snapshot) || !is_array($snapshot['validation'] ?? NULL)) {
      return NULL;
    }
    if ($revision !== NULL && (int) ($snapshot['revision'] ?? -1) !== $revision) {
      return NULL;
    }
    if ($profile !== NULL && (string) ($snapshot['profile'] ?? '') !== $profile) {
      return NULL;
    }
    return $snapshot['validation'];
  }

  /**
   * Precomputes current status for every visible draft.
   *
   * @return array{completed: int, failed: int, elapsed: float, failures: array}
   */
  public function warmAllDraftStatuses(): array {
    $start = microtime(TRUE);
    $completed = 0;
    $failures = [];
    foreach ($this->listDrafts() as $draft) {
      $draft_id = (string) ($draft['draft_id'] ?? '');
      try {
        $this->summarizeDraftStatus($draft_id);
        $completed++;
      }
      catch (\Throwable $exception) {
        $failures[] = [
          'draft_id' => $draft_id,
          'error' => $exception->getMessage(),
        ];
      }
    }
    return [
      'completed' => $completed,
      'failed' => count($failures),
      'elapsed' => round(microtime(TRUE) - $start, 3),
      'failures' => $failures,
    ];
  }

  private function storeLatestDraftStatus(string $draft_id, int $revision, array $status, array $validation, ?string $profile = NULL): void {
    if ($this->state === NULL) {
      return;
    }
    $profile = $profile ?? trim((string) ($validation['profile'] ?? 'editing')) ?: 'editing';
    $this->state->set($this->statusStateKey($draft_id), [
      'revision' => $revision,
      'profile' => $profile,
      'refreshed_at' => $this->time->getRequestTime(),
      'status' => $status,
      'validation' => $validation,
    ]);
  }

  private function storeValidationRun(array $draft, string $profile, array $validation, array $status): void {
    $this->database->update(self::TABLE)
      ->fields(['last_validation_run' => json_encode([
        'revision' => (int) $draft['revision'],
        'profile' => $profile,
        'payload_hash' => (string) $draft['payload_hash'],
        'validated_at' => time(),
        'validation' => $validation,
        'status' => $status,
      ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)])
      ->condition('draft_id', $draft['draft_id'])
      ->condition('revision', (int) $draft['revision'])
      ->condition('payload_hash', $draft['payload_hash'])
      ->execute();
  }

  private function statusStateKey(string $draft_id): string {
    return 'dungeoncrawler.storyline_draft_status.' . $draft_id;
  }

  /**
   * Returns a brief synopsis and whether the draft has complete story shape.
   */
  public function summarizeDraftSynopsis(string $draft_id): array {
    $definition = $this->previewTemplateDefinition($draft_id);
    $status = $this->summarizeDraftStatus($draft_id);
    $metadata = is_array($definition['metadata'] ?? NULL) ? $definition['metadata'] : [];
    $outline = is_array($metadata['generated_outline'] ?? NULL) ? $metadata['generated_outline'] : [];
    $chapters = array_values(array_filter((array) ($definition['chapters'] ?? []), 'is_array'));
    $scene_count = 0;
    foreach ($chapters as $chapter) {
      $scene_count += count(array_filter((array) ($chapter['scenes'] ?? []), 'is_array'));
    }

    $synopsis = trim((string) ($definition['synopsis'] ?? ''));
    $objective = trim((string) ($metadata['goal'] ?? $outline['goal'] ?? ''));
    $gaps = array_values(array_filter((array) ($status['missing_content'] ?? []), 'is_string'));
    if ($synopsis === '') {
      $gaps[] = 'Story synopsis';
    }
    if ($objective === '') {
      $gaps[] = 'Overall objective';
    }
    if ($scene_count === 0) {
      $gaps[] = 'At least one scene';
    }
    $gaps = array_values(array_unique($gaps));
    $narrative = $this->narrativeArchitectureStatus($definition['metadata']['storyline_builder']['narrative_architecture'] ?? []);

    return [
      'schema_version' => 'storyline-synopsis-v1',
      'qualifies_as_story' => $gaps === [],
      'title' => (string) ($definition['name'] ?? ''),
      'synopsis' => $synopsis,
      'objective' => $objective,
      'act_structure_defined' => $narrative['beats_complete'] === $narrative['beats_total'],
      'chapter_count' => count($chapters),
      'scene_count' => $scene_count,
      'conflict_count' => (int) ($status['counts']['conflicts'] ?? 0),
      'narrative_architecture' => $narrative,
      'gaps' => $gaps,
    ];
  }

  /**
   * Return authored decisions, choices, triggers, and effect implications.
   */
  public function summarizeDraftBranching(string $draft_id): array {
    $definition = $this->previewTemplateDefinition($draft_id);
    $quest_id_map = is_array($definition['metadata']['quest_id_map'] ?? NULL)
      ? $definition['metadata']['quest_id_map']
      : [];
    $raw_by_scoped = array_flip(array_filter($quest_id_map, 'is_string'));
    $raw_quest_id = static fn(string $id): string => $id !== '' && isset($raw_by_scoped[$id])
      ? (string) $raw_by_scoped[$id]
      : $id;
    $decisions = [];
    $choice_count = 0;
    $terminal_count = 0;
    $follow_up_count = 0;
    foreach (array_values(array_filter((array) ($definition['questline']['quest_nodes'] ?? []), 'is_array')) as $node) {
      $source_task_id = $raw_quest_id(trim((string) ($node['quest_id'] ?? '')));
      foreach (array_values(array_filter((array) ($node['choices'] ?? []), 'is_array')) as $choice) {
        if (is_string($choice['target_quest_id'] ?? NULL)) {
          $choice['target_quest_id'] = $raw_quest_id(trim($choice['target_quest_id']));
        }
        if (is_string($choice['target_task_id'] ?? NULL)) {
          $choice['target_task_id'] = $raw_quest_id(trim($choice['target_task_id']));
        }
        $decision_id = trim((string) ($choice['decision_id'] ?? ''));
        if ($decision_id === '') {
          continue;
        }
        $choice_count++;
        if (($choice['terminal'] ?? FALSE) === TRUE) {
          $terminal_count++;
        }
        foreach (array_values(array_filter((array) ($choice['effects']['storyline'] ?? []), 'is_array')) as $effect) {
          if (($effect['follow_up_required'] ?? FALSE) === TRUE) {
            $follow_up_count++;
          }
        }
        $decisions[$decision_id] ??= [
          'decision_id' => $decision_id,
          'source_task_id' => $source_task_id,
          'choices' => [],
        ];
        $decisions[$decision_id]['choices'][] = $choice;
      }
    }
    foreach (array_values(array_filter((array) ($definition['questline']['storyline_choices'] ?? []), 'is_array')) as $choice) {
      if (is_string($choice['target_quest_id'] ?? NULL)) {
        $choice['target_quest_id'] = $raw_quest_id(trim($choice['target_quest_id']));
      }
      if (is_string($choice['target_task_id'] ?? NULL)) {
        $choice['target_task_id'] = $raw_quest_id(trim($choice['target_task_id']));
      }
      $decision_id = trim((string) ($choice['decision_id'] ?? ''));
      if ($decision_id === '') {
        continue;
      }
      $choice_count++;
      if (($choice['terminal'] ?? FALSE) === TRUE) {
        $terminal_count++;
      }
      foreach (array_values(array_filter((array) ($choice['effects']['storyline'] ?? []), 'is_array')) as $effect) {
        if (($effect['follow_up_required'] ?? FALSE) === TRUE) {
          $follow_up_count++;
        }
      }
      $decisions[$decision_id] ??= [
        'decision_id' => $decision_id,
        'source_task_id' => '',
        'storyline_wide' => TRUE,
        'choices' => [],
      ];
      $decisions[$decision_id]['choices'][] = $choice;
    }
    return [
      'schema_version' => 'storyline-branching-summary-v1',
      'decision_count' => count($decisions),
      'choice_count' => $choice_count,
      'terminal_choice_count' => $terminal_count,
      'follow_up_implication_count' => $follow_up_count,
      'has_branching' => $decisions !== [],
      'decisions' => array_values($decisions),
      'contract' => self::branchAuthoringContract(),
    ];
  }

  /**
   * One blocking finding per roster actor without a current character sheet.
   *
   * @return array<int, array<string, mixed>>
   */
  public static function actorSheetFindings(array $payload): array {
    $findings = [];
    foreach ((array) ($payload['objects']['actors']['generation_specs'] ?? []) as $spec) {
      if (!is_array($spec) || trim((string) ($spec['actor_id'] ?? '')) === '') {
        continue;
      }
      $name = trim((string) ($spec['display_name'] ?? '')) ?: (string) $spec['actor_id'];
      if (empty($spec['character_id'])) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'actor_sheet_missing',
          'actor_id' => (string) $spec['actor_id'],
          'display_name' => $name,
          'character_id' => 0,
          'message' => sprintf("Actor '%s' has no character sheet linked to this storyline. Build or relink the roster's character sheets.", $name),
        ];
      }
    }
    return $findings;
  }

  /**
   * Dependency graphs whose nodes, edges, or findings touch one subject.
   *
   * Permission-free for the editor status projections.
   *
   * @return array<int, array{draft_id: string, graph: array}>
   *   Current storyline dependency graphs that reference the subject.
   */
  public function dependencyGraphsForSubject(string $kind, string $id, ?string $draft_id = NULL): array {
    if (!in_array($kind, ['actor', 'institution', 'room', 'district'], TRUE) || trim($id) === '') {
      throw new \InvalidArgumentException('dependency_graph_subject_invalid:' . $kind . ':' . $id);
    }
    if ($draft_id !== NULL && trim($draft_id) === '') {
      throw new \InvalidArgumentException('dependency_graph_subject_invalid:' . $kind . ':' . $id);
    }
    $resolver = new StorylineDependencyResolver(new StorylinePublicationStorage($this->database));
    $graphs = [];
    foreach ($this->currentStorylineVersions(TRUE) as ['row' => $row, 'payload' => $payload]) {
      if ($draft_id !== NULL && (string) $row['draft_id'] !== $draft_id) {
        continue;
      }
      $graph = $resolver->dependencyGraph($payload);
      if (!$this->graphReferencesSubject($graph, $kind, $id)) {
        continue;
      }
      $graphs[] = [
        'draft_id' => (string) $row['draft_id'],
        'graph' => $graph,
      ];
    }
    return $graphs;
  }

  /**
   * Whether any graph node, edge, or finding names one exact subject.
   */
  private function graphReferencesSubject(array $graph, string $kind, string $id): bool {
    $matches = static fn(mixed $type, mixed $object_id): bool => $type === $kind && $object_id === $id;
    foreach ((array) ($graph['nodes'] ?? []) as $node) {
      if (is_array($node) && $matches($node['type'] ?? NULL, $node['id'] ?? NULL)) {
        return TRUE;
      }
    }
    foreach ((array) ($graph['edges'] ?? []) as $edge) {
      if (is_array($edge)
        && ($matches($edge['from_type'] ?? NULL, $edge['from_id'] ?? NULL)
          || $matches($edge['to_type'] ?? NULL, $edge['to_id'] ?? NULL))) {
        return TRUE;
      }
    }
    foreach ((array) ($graph['findings'] ?? []) as $finding) {
      if (is_array($finding)
        && ($matches($finding['object_type'] ?? NULL, $finding['object_id'] ?? NULL)
          || $matches($finding['target_type'] ?? NULL, $finding['target_id'] ?? NULL))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * What each storyline needs from one dungeon or room.
   *
   * Read by the Dungeon and Room editors so a site is built from the story
   * that uses it. Nothing is copied: every call reads the storyline drafts.
   * One entry per draft that names the site; a site may serve several.
   *
   * @return array{kind: string, id: string, storylines: array<int, array<string, mixed>>}
   */
  public function storyBriefs(string $kind, string $id): array {
    $this->assertCanEdit();
    return $this->readStoryBriefs($kind, $id);
  }

  /**
   * Which current storyline drafts and publications name each place.
   *
   * @return array{dungeons: array<string, array<int, array{draft_id: string, title: string, status: string}>>, rooms: array<string, array<int, array{draft_id: string, title: string, status: string}>>}
   *   Place IDs mapped to the current story versions that use them.
   */
  public function placeUsageIndex(): array {
    $index = ['dungeons' => [], 'rooms' => []];
    foreach ($this->currentStorylineVersions() as ['row' => $row, 'payload' => $payload]) {
      $story = [
        'draft_id' => (string) $row['draft_id'],
        'title' => trim((string) ($payload['title'] ?? '')),
        'status' => (string) $row['status'],
      ];
      $rooms = array_filter((array) ($payload['objects']['rooms']['generation_specs'] ?? []), 'is_array');
      $dungeons = array_filter((array) ($payload['objects']['dungeons']['generation_specs'] ?? []), 'is_array');
      $named = [
        'dungeons' => array_merge(array_column($dungeons, 'dungeon_id'), array_column($rooms, 'dungeon_id')),
        'rooms' => array_column($rooms, 'room_id'),
      ];
      foreach ($named as $kind => $ids) {
        foreach (array_unique(array_filter(array_map(static fn(mixed $id): string => trim((string) $id), $ids))) as $id) {
          $index[$kind][$id][] = $story;
        }
      }
    }
    return $index;
  }

  /**
   * Lightweight district usage index for storyline editor sharing labels.
   *
   * Unlike placeUsageIndex(), this reads only canonical payloads and active
   * draft payloads needed to map district IDs to storyline names.
   */
  public function districtUsageIndex(): array {
    $index = [];

    if ($this->database->schema()->tableExists('dc_canonical_storylines')) {
      $rows = $this->database->select('dc_canonical_storylines', 's')
        ->fields('s', ['template_id', 'name', 'template_data'])
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($rows as $row) {
        $payload = json_decode((string) ($row['template_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
        $title = trim((string) ($row['name'] ?? $payload['title'] ?? $payload['name'] ?? $row['template_id']));
        foreach ($this->districtIdsFromPayload(is_array($payload) ? $payload : []) as $district_id) {
          $index[$district_id][] = [
            'draft_id' => (string) ($row['template_id'] ?? ''),
            'title' => $title !== '' ? $title : (string) ($row['template_id'] ?? ''),
            'status' => 'published',
          ];
        }
      }
    }

    $rows = $this->database->select(self::TABLE, 'd')
      ->fields('d', ['draft_id', 'status', 'draft_payload'])
      ->condition('status', ['editing', 'published'], 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
      $payload = json_decode((string) ($row['draft_payload'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
      $title = trim((string) ($payload['title'] ?? $payload['name'] ?? $row['draft_id']));
      foreach ($this->districtIdsFromPayload(is_array($payload) ? $payload : []) as $district_id) {
        $entry = [
          'draft_id' => (string) ($row['draft_id'] ?? ''),
          'title' => $title !== '' ? $title : (string) ($row['draft_id'] ?? ''),
          'status' => (string) ($row['status'] ?? ''),
        ];
        $already = array_filter(
          $index[$district_id] ?? [],
          static fn(array $story): bool => (
            (string) ($story['draft_id'] ?? '') === (string) ($row['draft_id'] ?? '')
            || (string) ($story['title'] ?? '') === $entry['title']
          ),
        );
        if ($already === []) {
          $index[$district_id][] = $entry;
        }
      }
    }
    return $index;
  }

  /**
   * Extract unique district IDs from one storyline payload.
   */
  private function districtIdsFromPayload(array $payload): array {
    $ids = [];
    $dungeons = is_array($payload['objects']['dungeons']['generation_specs'] ?? NULL)
      ? $payload['objects']['dungeons']['generation_specs']
      : [];
    foreach ($dungeons as $row) {
      if (!is_array($row)) {
        continue;
      }
      $id = trim((string) ($row['dungeon_id'] ?? $row['district_id'] ?? ''));
      if ($id !== '') {
        $ids[$id] = TRUE;
      }
    }
    $rooms = is_array($payload['objects']['rooms']['generation_specs'] ?? NULL)
      ? $payload['objects']['rooms']['generation_specs']
      : [];
    foreach ($rooms as $row) {
      if (!is_array($row)) {
        continue;
      }
      $id = trim((string) ($row['dungeon_id'] ?? $row['district_id'] ?? ''));
      if ($id !== '') {
        $ids[$id] = TRUE;
      }
    }
    $walk = function (mixed $node) use (&$walk, &$ids): void {
      if (!is_array($node)) {
        return;
      }
      $asset_type = strtolower(trim((string) ($node['asset_type'] ?? '')));
      $asset_id = trim((string) ($node['asset_id'] ?? ''));
      if ($asset_id !== '' && in_array($asset_type, ['dungeon', 'district'], TRUE)) {
        $ids[$asset_id] = TRUE;
      }
      foreach ($node as $child) {
        $walk($child);
      }
    };
    $walk($payload['asset_references'] ?? []);
    return array_keys($ids);
  }

  /**
   * Selects current story versions, optionally preferring editing versions.
   */
  private function currentStorylineVersions(bool $prefer_editing = FALSE): array {
    $rows = $this->database->select(self::TABLE, 'd')
      ->fields('d', ['id', 'draft_id', 'status', 'revision', 'published_template_id', 'draft_payload'])
      ->condition('status', ['editing', 'published'], 'IN')
      ->orderBy('updated_at', 'DESC')
      ->orderBy('id', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $selected = [];
    $publication_drafts = [];
    foreach ($rows as $row) {
      $payload = json_decode((string) $row['draft_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      $status = (string) $row['status'];
      $storyline_id = $this->sanitizeIdentifier((string) ($payload['storyline_id'] ?? ''));
      if ($storyline_id === '') {
        throw new \UnexpectedValueException('storyline_place_usage_identity_missing:' . $row['draft_id']);
      }
      if ($status === 'published') {
        $template_id = trim((string) ($row['published_template_id'] ?? ''));
        if ($template_id === '' || $template_id !== $storyline_id) {
          throw new \UnexpectedValueException('storyline_place_usage_publication_identity_invalid:' . $row['draft_id']);
        }
        if (!array_key_exists($template_id, $publication_drafts)) {
          $template = $this->storylineManager->getTemplate($template_id);
          if ($template === NULL) {
            // A deleted storyline's retained draft is not a current publication.
            $publication_drafts[$template_id] = NULL;
            continue;
          }
          $current_draft = trim((string) ($template['template_data']['metadata']['authorship']['draft_id'] ?? ''));
          if ($current_draft === '') {
            throw new \UnexpectedValueException('storyline_place_usage_current_publication_missing:' . $template_id);
          }
          $publication_drafts[$template_id] = $current_draft;
        }
        if ($publication_drafts[$template_id] !== (string) $row['draft_id']) {
          continue;
        }
      }
      if (!isset($selected[$storyline_id][$status])) {
        $selected[$storyline_id][$status] = ['row' => $row, 'payload' => $payload];
      }
    }

    $current = [];
    foreach ($selected as $versions) {
      if ($prefer_editing) {
        $current[] = $versions['editing'] ?? $versions['published'];
        continue;
      }
      foreach ($versions as $version) {
        $current[] = $version;
      }
    }
    return $current;
  }

  /**
   * The story brief without a permission check.
   *
   * For the Dungeon and Room editors, which derive status and findings from
   * it. Callers show a storyline's title and room IDs only.
   */
  public function readStoryBriefs(string $kind, string $id): array {
    if (!in_array($kind, ['dungeon', 'room'], TRUE) || trim($id) === '') {
      throw new \InvalidArgumentException('storyline_story_brief_subject_invalid:' . $kind . ':' . $id);
    }
    $storylines = [];
    foreach ($this->currentStorylineVersions(TRUE) as ['row' => $row, 'payload' => $payload]) {
      $list = static fn(mixed $value): array => array_values(array_filter((array) $value, 'is_array'));
      $rooms = $list($payload['objects']['rooms']['generation_specs'] ?? []);
      $subject_rooms = array_values(array_filter(
        $rooms,
        static fn(array $room): bool => trim((string) ($room[$kind === 'dungeon' ? 'dungeon_id' : 'room_id'] ?? '')) === $id,
      ));
      $site = NULL;
      foreach ($list($payload['objects']['dungeons']['generation_specs'] ?? []) as $dungeon) {
        if ($kind === 'dungeon' && trim((string) ($dungeon['dungeon_id'] ?? '')) === $id) {
          $site = $dungeon;
        }
      }
      if ($subject_rooms === [] && $site === NULL) {
        continue;
      }
      $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
      $scenes = array_column($this->sceneRowsFromFlow($flow), NULL, 'scene_id');
      $tasks_by_scene = [];
      foreach ($list($flow['tasks'] ?? []) as $task) {
        $goal = trim((string) ($task['goal']['text'] ?? $task['goal_text'] ?? ''));
        if ($goal !== '') {
          $tasks_by_scene[(string) ($task['scene_id'] ?? '')][] = $goal;
        }
      }
      $cast_by_place = [];
      foreach ($list($payload['objects']['actors']['generation_specs'] ?? []) as $actor) {
        $place = trim((string) ($actor['location_id'] ?? ''));
        if ($place !== '') {
          $cast_by_place[$place][] = [
            'name' => trim((string) ($actor['display_name'] ?? '')) ?: (string) ($actor['actor_id'] ?? ''),
            'role' => str_replace('_', ' ', (string) ($actor['role'] ?? '')),
            'attitude' => (string) ($actor['attitude'] ?? ''),
          ];
        }
      }
      $objectives_by_place = [];
      foreach ($list($flow['objectives'] ?? []) as $objective) {
        foreach (['location', 'destination', 'target'] as $field) {
          $place = trim((string) ($objective[$field] ?? ''));
          if ($place !== '' && trim((string) ($objective['description'] ?? '')) !== '') {
            $objectives_by_place[$place][] = trim((string) $objective['description']);
          }
        }
      }
      $room_briefs = [];
      foreach ($subject_rooms as $room) {
        $room_id = trim((string) ($room['room_id'] ?? ''));
        $scene = $scenes[(string) ($room['scene_id'] ?? '')] ?? [];
        $room_briefs[] = [
          'room_id' => $room_id,
          'dungeon_id' => trim((string) ($room['dungeon_id'] ?? '')),
          'narrative' => trim((string) ($room['narrative'] ?? '')),
          'scene' => trim((string) ($scene['title'] ?? '')),
          'scene_summary' => trim((string) ($scene['summary'] ?? '')),
          'tasks' => $tasks_by_scene[(string) ($room['scene_id'] ?? '')] ?? [],
          'objectives' => $objectives_by_place[$room_id] ?? [],
          'starting_cast' => $cast_by_place[$room_id] ?? [],
        ];
      }
      $storylines[] = [
        'draft_id' => (string) $row['draft_id'],
        'title' => trim((string) ($payload['title'] ?? '')),
        'status' => (string) $row['status'],
        'revision' => (int) $row['revision'],
        'premise' => trim((string) ($payload['premise'] ?? '')),
      ] + ($kind === 'dungeon' ? [
        'purpose' => trim((string) ($site['purpose'] ?? '')),
        'entrance_room' => trim((string) ($site['entrance_room'] ?? '')),
        'starting_cast_at_site' => $cast_by_place[$id] ?? [],
      ] : []) + ['rooms' => $room_briefs];
    }
    return ['kind' => $kind, 'id' => $id, 'storylines' => $storylines];
  }

  /**
   * Searches the character library: full characters and placed contacts.
   *
   * @return array{total: int, characters: array<int, array<string, mixed>>}
   */
  public function findLibraryCharacters(string $search = '', bool $quest_givers_only = FALSE, int $limit = 25): array {
    if ($limit < 1 || $limit > 50) {
      throw new \InvalidArgumentException('storyline_library_character_limit_invalid');
    }
    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['instance_id', 'name', 'role', 'level', 'character_data'])
      ->condition('campaign_id', 0)
      ->condition('type', 'npc')
      ->condition('status', 2, '<>')
      ->condition('lifecycle_state', ['canonical_template', 'canonical_seed'], 'IN')
      ->orderBy('name');
    if ($quest_givers_only) {
      $query->condition('role', self::QUEST_GIVER_ROLES, 'IN');
    }
    $terms = array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim($search))) ?: []));
    $matches = [];
    $retired = $this->retiredLibraryCharacters();
    foreach ($query->execute()->fetchAll(\PDO::FETCH_ASSOC) as $row) {
      if (isset($retired[(string) $row['instance_id']])) {
        continue;
      }
      $data = json_decode((string) $row['character_data'], TRUE);
      $description = is_array($data) ? trim((string) ($data['description'] ?? '')) : '';
      $home_location = is_array($data) ? trim((string) (
        $data['home_location'] ?? $data['location_id'] ?? ''
      )) : '';
      $haystack = mb_strtolower(implode(' ', [$row['name'], $row['instance_id'], $row['role'], $home_location, $description]));
      foreach ($terms as $term) {
        if (!str_contains($haystack, $term)) {
          continue 2;
        }
      }
      $matches[] = [
        'actor_id' => (string) $row['instance_id'],
        'name' => (string) $row['name'],
        'role' => (string) $row['role'],
        'level' => (int) $row['level'],
        'home_location' => $home_location,
        'description' => mb_substr($description, 0, 200),
        'gives_quests' => in_array((string) $row['role'], self::QUEST_GIVER_ROLES, TRUE),
      ];
    }
    return ['total' => count($matches), 'characters' => array_slice($matches, 0, $limit)];
  }

  /**
   * Roster actors that were in the library before this draft was started.
   *
   * A character whose library record is older than the draft was not made
   * for it; one created later was built by this storyline's sheet build.
   *
   * @return array<string, true>
   */
  private function libraryCharactersOlderThanDraft(array $draft): array {
    $actor_ids = array_values(array_filter(array_map(
      static fn(mixed $spec): string => is_array($spec) ? trim((string) ($spec['actor_id'] ?? '')) : '',
      (array) ($draft['payload']['objects']['actors']['generation_specs'] ?? []),
    )));
    if ($actor_ids === []) {
      return [];
    }
    $existing = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['instance_id'])
      ->condition('campaign_id', 0)
      ->condition('instance_id', $actor_ids, 'IN')
      ->condition('created', (int) ($draft['created_at'] ?? 0), '<')
      ->execute()
      ->fetchCol();
    return array_fill_keys(array_map('strval', $existing), TRUE);
  }

  private static function normalizeStorylineActorPlacementFields(array $payload): array {
    if (!is_array($payload['objects']['actors']['generation_specs'] ?? NULL)) {
      return $payload;
    }
    foreach ($payload['objects']['actors']['generation_specs'] as &$actor) {
      if (!is_array($actor)) {
        continue;
      }
      $h3 = strtolower(trim((string) ($actor['storyline_location_h3'] ?? '')));
      $legacy = strtolower(trim((string) ($actor['location_id'] ?? '')));
      if ($h3 === '' && preg_match('/^[0-9a-f]{15}$/', $legacy) === 1) {
        $h3 = $legacy;
      }
      if ($h3 !== '') {
        $actor['storyline_location_h3'] = $h3;
        unset($actor['location_id']);
      }
    }
    unset($actor);
    return $payload;
  }

  /**
   * A character new to this story must be placed in one of its rooms or sites.
   *
   * @return array<int, array<string, mixed>>
   */
  private function storylineAttachedTacticalH3Indexes(array $payload): array {
    $indexes = [];
    $dungeon_ids = array_values(array_unique(array_filter(array_map(
      static fn(mixed $row): string => is_array($row) ? trim((string) ($row['dungeon_id'] ?? '')) : '',
      (array) ($payload['objects']['dungeons']['generation_specs'] ?? []),
    ))));
    if ($dungeon_ids === [] || !isset($this->database)) {
      return [];
    }

    $payloads = [];
    $schema = $this->database->schema();
    if ($schema !== NULL && $schema->tableExists('dungeoncrawler_content_dungeon_editor_drafts')) {
      $draft_rows = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
        ->fields('d', ['dungeon_payload'])
        ->condition('dungeon_id', $dungeon_ids, 'IN')
        ->condition('status', 'active')
        ->execute()
        ->fetchCol();
      foreach ($draft_rows as $json) {
        $payloads[] = json_decode((string) $json, TRUE) ?: [];
      }
    }
    if ($schema === NULL) {
      return [];
    }
    $canonical_rows = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'dungeon_data', 'published_version_id'])
      ->condition('dungeon_id', $dungeon_ids, 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($canonical_rows as $row) {
      $payloads[] = json_decode((string) ($row['dungeon_data'] ?? ''), TRUE) ?: [];
      $version_id = trim((string) ($row['published_version_id'] ?? ''));
      if ($version_id !== '' && $this->database->schema()->tableExists('dungeoncrawler_content_dungeon_versions')) {
        $version_payload = $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
          ->fields('v', ['dungeon_payload'])
          ->condition('version_id', $version_id)
          ->range(0, 1)
          ->execute()
          ->fetchField();
        if (is_string($version_payload)) {
          $payloads[] = json_decode($version_payload, TRUE) ?: [];
        }
      }
    }

    foreach ($payloads as $district_payload) {
      if (!is_array($district_payload)) {
        continue;
      }
      $surface = is_array($district_payload['metadata']['compiled_surface'] ?? NULL)
        ? $district_payload['metadata']['compiled_surface']
        : [];
      foreach ((array) ($surface['hexes'] ?? []) as $hex) {
        if (!is_array($hex)) {
          continue;
        }
        $h3 = strtolower(trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? '')));
        if ($h3 !== '') {
          $indexes[$h3] = TRUE;
        }
      }
    }
    return array_keys($indexes);
  }

  /**
   * A character new to this story must be placed in one of its rooms or sites.
   *
   * @return array<int, array<string, mixed>>
   */
  private function actorPlacementFindings(array $draft): array {
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $places = [];
    foreach ((array) ($payload['objects']['rooms']['generation_specs'] ?? []) as $room) {
      $places[trim((string) ($room['room_id'] ?? ''))] = TRUE;
    }
    foreach ((array) ($payload['objects']['dungeons']['generation_specs'] ?? []) as $dungeon) {
      $places[trim((string) ($dungeon['dungeon_id'] ?? ''))] = TRUE;
    }
    foreach ($this->storylineAttachedTacticalH3Indexes($payload) as $h3) {
      $places[$h3] = TRUE;
    }
    $from_library = $this->libraryCharactersOlderThanDraft($draft);
    $findings = [];
    $actor_specs = (array) ($payload['objects']['actors']['generation_specs'] ?? []);
    $actor_occurrences = [];
    $sheet_occurrences = [];
    foreach ($actor_specs as $spec) {
      if (!is_array($spec)) {
        continue;
      }
      $actor_id = trim((string) ($spec['actor_id'] ?? ''));
      $canonical_actor_id = trim((string) ($spec['canonical_actor_id'] ?? ''));
      $character_id = (int) ($spec['character_id'] ?? 0);
      $identity = $canonical_actor_id !== '' ? $canonical_actor_id : $actor_id;
      if ($identity !== '') {
        $actor_occurrences[$identity][] = $spec;
      }
      if ($character_id > 0) {
        $sheet_occurrences[(string) $character_id][] = $spec;
      }
    }
    foreach ($actor_occurrences as $actor_id => $occurrences) {
      if (count($occurrences) < 2) {
        continue;
      }
      $locations = array_values(array_unique(array_filter(array_map(
        static fn(array $spec): string => trim((string) ($spec['location_id'] ?? '')),
        $occurrences,
      ))));
      $name = trim((string) ($occurrences[0]['display_name'] ?? '')) ?: $actor_id;
      $findings[] = [
        'severity' => 'error',
        'code' => 'storyline_actor_duplicate_across_districts',
        'actor_id' => $actor_id,
        'display_name' => $name,
        'location_ids' => $locations,
        'message' => sprintf(
          "Actor '%s' appears more than once in this storyline. An actor ID may have only one copy across all districts; use separate actor IDs or an explicit campaign clone for a distinct copy.",
          $name,
        ),
      ];
    }
    foreach ($sheet_occurrences as $character_id => $occurrences) {
      if (count($occurrences) < 2) {
        continue;
      }
      $actor_ids = array_values(array_unique(array_filter(array_map(
        static fn(array $spec): string => trim((string) ($spec['actor_id'] ?? '')),
        $occurrences,
      ))));
      if (count($actor_ids) < 2) {
        continue;
      }
      $name = trim((string) ($occurrences[0]['display_name'] ?? '')) ?: implode(', ', $actor_ids);
      $findings[] = [
        'severity' => 'error',
        'code' => 'storyline_actor_canonical_sheet_duplicate',
        'actor_ids' => $actor_ids,
        'character_id' => (int) $character_id,
        'display_name' => $name,
        'message' => sprintf(
          "Canonical character sheet '%d' is bound to multiple actor IDs (%s) in this storyline. One canonical actor copy may not be duplicated across districts.",
          (int) $character_id,
          implode(', ', $actor_ids),
        ),
      ];
    }
    foreach ((array) ($payload['objects']['actors']['generation_specs'] ?? []) as $spec) {
      $actor_id = is_array($spec) ? trim((string) ($spec['actor_id'] ?? '')) : '';
      if ($actor_id === '' || isset($from_library[$actor_id])) {
        continue;
      }
      $name = trim((string) ($spec['display_name'] ?? '')) ?: $actor_id;
      $location = trim((string) ($spec['storyline_location_h3'] ?? $spec['location_id'] ?? ''));
      if ($location === '') {
        $findings[] = [
          'severity' => 'error',
          'code' => 'actor_placement_missing',
          'actor_id' => $actor_id,
          'display_name' => $name,
          'message' => sprintf("Actor '%s' is new to this story and is not placed anywhere. Set its location to one of this storyline's rooms or sites.", $name),
        ];
      }
      elseif (!isset($places[$location])) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'actor_placement_unknown',
          'actor_id' => $actor_id,
          'display_name' => $name,
          'location_id' => $location,
          'message' => sprintf("Actor '%s' is placed at '%s', which is not a district or placed room of this storyline. Set its location to one that is.", $name, $location),
        ];
      }
    }
    return $findings;
  }

  /**
   * Required items with authored spatial bindings must resolve to reachable places.
   *
   * @return array<int, array<string, mixed>>
   */
  private function itemPlacementFindings(array $draft, ?array $flow_facts = NULL): array {
    if ($flow_facts === NULL) {
      $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
      $flow_facts = $this->dependencyProjection()->itemFlowFacts($payload);
    }
    $findings = [];
    foreach ((array) ($flow_facts['items'] ?? []) as $item_id => $facts) {
      foreach ((array) ($facts['issues'] ?? []) as $issue) {
        $code = (string) ($issue['code'] ?? '');
        if ($code !== 'item_placement_missing' && $code !== 'item_placement_unknown') {
          continue;
        }
        $spatial = is_array($facts['spatial'] ?? NULL) ? $facts['spatial'] : [];
        $location_id = trim((string) ($spatial['room_id'] ?? '')) ?: trim((string) ($spatial['location_id'] ?? ''));
        $findings[] = [
          'severity' => 'error',
          'code' => $code,
          'item_id' => (string) $item_id,
          'purpose' => (string) ($facts['purpose'] ?? ''),
          'scene_id' => (string) ($spatial['scene_id'] ?? ''),
          'location_id' => $location_id,
          'message' => (string) ($issue['message'] ?? ''),
        ];
      }
    }
    return $findings;
  }

  /**
   * Canonical process-flow check for one authored item.
   *
   * @param array<string, mixed> $facts
   *   Item flow facts from QuestDependencyProjectionService::itemFlowFacts().
   *
   * @return array<string, mixed>
   */
  private function itemFlowCheck(string $item_id, array $facts): array {
    $state = (string) ($facts['state'] ?? 'na');
    if (!in_array($state, EditorDraftStatusProjection::CHECK_STATES, TRUE)) {
      $state = 'na';
    }
    $facts['item_id'] = $item_id;
    $facts['state'] = $state;
    $options = [
      'object_type' => 'item',
      'object_id' => $item_id,
      'source' => 'item_flow_facts',
      'evidence' => $facts,
    ];
    if ($state === 'na') {
      $options['counts_toward_completion'] = FALSE;
      $detail = 'No storyline process flow uses this item yet.';
      $options['resolution'] = NULL;
    }
    elseif ($state === 'fail') {
      $options['blocks_publish'] = TRUE;
      $options['finding_code'] = 'storyline_item_flow_invalid';
      $options['route'] = 'draft_operation';
      $options['resolution'] = in_array($facts['resolution'] ?? NULL, ['creative', 'automated', 'editorial'], TRUE)
        ? $facts['resolution']
        : 'creative';
      $issues = array_values(array_filter((array) ($facts['issues'] ?? []), 'is_array'));
      $detail = trim((string) ($facts['detail'] ?? ''));
      if ($detail === '' && $issues !== []) {
        $detail = (string) ($issues[0]['message'] ?? 'Item flow does not resolve.');
      }
      if ($detail === '') {
        $detail = sprintf("Item '%s' does not resolve to an acquisition path and process-flow use node.", $item_id);
      }
    }
    else {
      $detail = 'Item resolves to an acquisition or supply path and a process-flow use node.';
      $options['resolution'] = NULL;
    }
    $options['detail'] = $detail;
    return EditorDraftStatusProjection::check(
      'flow:item:' . $item_id,
      'flow',
      'Item flow resolves',
      $state,
      $options,
    );
  }

  /**
   * Non-blocking item validation check when canonical validation is unavailable.
   *
   * @return array{check: array<string, mixed>, percent: int|null, detail: string}
   */
  private function unavailableItemValidationCheck(string $item_id, string $reason): array {
    $detail = $reason === 'pending_publication'
      ? sprintf('Item "%s" is unpublished; canonical item validation is not evaluated yet.', $item_id)
      : sprintf('Item "%s" is draft-local; canonical item validation is unavailable.', $item_id);
    $check = EditorDraftStatusProjection::check(
      'validation:item:' . $item_id,
      'validation',
      'Item validation checks',
      'warn',
      [
        'object_type' => 'item',
        'object_id' => $item_id,
        'detail' => $detail,
        'counts_toward_completion' => FALSE,
        'source' => 'item_validation',
        'evidence' => [
          'canonical_source' => 'draft_local',
          'family' => 'item',
          'definition_id' => $item_id,
          'reason' => $reason,
        ],
        'resolution' => 'automated',
      ],
    );
    return ['check' => $check, 'percent' => NULL, 'detail' => $detail];
  }

  /**
   * Evaluates canonical item validation checks in storyline context.
   *
   * @return array{check: array<string, mixed>, percent: int|null, detail: string}
   */
  private function itemValidationCheck(string $item_id, array $payload, string $quest_id): array {
    if ($this->definitions === NULL) {
      return $this->unavailableItemValidationCheck($item_id, 'definitions_unavailable');
    }
    try {
      if ($this->definitions->isQuarantined('item', $item_id)) {
        $detail = sprintf('Item "%s" is quarantined in the canonical item library.', $item_id);
        $check = EditorDraftStatusProjection::check(
          'validation:item:' . $item_id,
          'validation',
          'Item validation checks',
          'fail',
          [
            'object_type' => 'item',
            'object_id' => $item_id,
            'detail' => $detail,
            'blocks_publish' => TRUE,
            'finding_code' => 'storyline_item_validation_invalid',
            'route' => 'draft_operation',
            'resolution' => 'creative',
            'source' => 'item_validation',
            'evidence' => [
              'canonical_source' => 'library_backed',
              'family' => 'item',
              'definition_id' => $item_id,
              'reason' => 'quarantined',
              'percent_complete' => 0,
            ],
          ],
        );
        return ['check' => $check, 'percent' => 0, 'detail' => $detail];
      }
      $version = trim((string) $this->definitions->currentVersion('item', $item_id));
      if ($version === '') {
        return $this->unavailableItemValidationCheck($item_id, 'definition_missing');
      }
      $item_payload = $this->definitions->definitionPayload('item', $item_id);
      if (!is_array($item_payload)
        || $item_payload === []
        || trim((string) ($item_payload['item_id'] ?? '')) !== $item_id) {
        return $this->unavailableItemValidationCheck($item_id, 'definition_payload_unavailable');
      }
      $stored_findings = $this->definitions->validateDefinition('item', $item_payload);
      $context = [
        'storyline_id' => trim((string) ($payload['storyline_id'] ?? '')),
        'quest_association' => $quest_id,
      ];
      $overlay = SchemaDrivenDefinitionForm::applyStorylineItemContextToPayload($item_payload, $context);
      foreach ((array) ($payload['objects']['items']['generation_specs'] ?? []) as $draft_item) {
        if (!is_array($draft_item)
          || trim((string) ($draft_item['item_id'] ?? '')) !== $item_id) {
          continue;
        }
        foreach ([
          'storyline_location_h3',
          'inventory_actor_id',
          'storage_object_id',
        ] as $location_field) {
          $location = trim((string) ($draft_item[$location_field] ?? ''));
          if ($location !== '') {
            $overlay[$location_field] = $location;
          }
        }
        break;
      }
      $status = SchemaDrivenDefinitionForm::storylineContextStatus(
        $overlay,
        is_array($stored_findings) ? $stored_findings : [],
        $context,
      );
    }
    catch (\Throwable $exception) {
      return $this->unavailableItemValidationCheck($item_id, 'validation_unavailable');
    }
    $checks = array_values(array_filter((array) ($status['checks'] ?? []), 'is_array'));
    $failing_labels = [];
    foreach ($checks as $row) {
      if (strtoupper((string) ($row['status'] ?? '')) !== 'PASS') {
        $failing_labels[] = trim((string) ($row['label'] ?? 'Check'));
      }
    }
    $needed = array_values(array_map('strval', (array) ($status['needed'] ?? [])));
    $passed = (int) ($status['pass_checks'] ?? 0);
    $total = (int) ($status['total_checks'] ?? 0);
    $percent = max(0, min(100, (int) ($status['percent_complete'] ?? 0)));
    $evidence = [
      'canonical_source' => 'library_backed',
      'family' => 'item',
      'definition_id' => $item_id,
      'definition_version' => $version,
      'checks_passed' => $passed,
      'total_checks' => $total,
      'percent_complete' => $percent,
      'failing_checks' => $failing_labels,
      'needed' => $needed,
    ];
    if ((string) ($status['pass_fail'] ?? '') === 'PASS' && $needed === [] && $failing_labels === []) {
      $detail = sprintf('Item validation checks pass (%d/%d).', $passed, $total);
      $check = EditorDraftStatusProjection::check(
        'validation:item:' . $item_id,
        'validation',
        'Item validation checks',
        'pass',
        [
          'object_type' => 'item',
          'object_id' => $item_id,
          'detail' => $detail,
          'source' => 'item_validation',
          'evidence' => $evidence,
          'resolution' => NULL,
        ],
      );
      return ['check' => $check, 'percent' => $percent, 'detail' => $detail];
    }
    $detail = sprintf(
      'Item "%s" failed validation (%d/%d checks passing).%s',
      $item_id,
      $passed,
      $total,
      $needed === [] ? '' : ' ' . implode(' ', $needed),
    );
    $check = EditorDraftStatusProjection::check(
      'validation:item:' . $item_id,
      'validation',
      'Item validation checks',
      'fail',
      [
        'object_type' => 'item',
        'object_id' => $item_id,
        'detail' => $detail,
        'blocks_publish' => TRUE,
        'finding_code' => 'storyline_item_validation_invalid',
        'route' => 'draft_operation',
        'resolution' => 'creative',
        'source' => 'item_validation',
        'evidence' => $evidence,
      ],
    );
    return ['check' => $check, 'percent' => $percent, 'detail' => $detail];
  }

  /**
   * Flow facts for a cast member: every flow reference resolves and the actor
   * occurs somewhere in the authored flow.
   */
  private function actorFlowFacts(array $payload): array {
    $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $objects = is_array($payload['objects'] ?? NULL) ? $payload['objects'] : [];
    $cast = [];
    foreach (array_filter((array) ($objects['actors']['generation_specs'] ?? []), 'is_array') as $spec) {
      $id = trim((string) ($spec['actor_id'] ?? $spec['id'] ?? ''));
      if ($id !== '') {
        $cast[$id] = $spec;
      }
    }
    $places = array_fill_keys(array_filter(array_merge(
      array_column(array_filter((array) ($objects['rooms']['generation_specs'] ?? []), 'is_array'), 'room_id'),
      array_column(array_filter((array) ($objects['dungeons']['generation_specs'] ?? []), 'is_array'), 'dungeon_id'),
      $this->storylineAttachedTacticalH3Indexes($payload),
    ), static fn($value): bool => is_string($value) && trim($value) !== ''), TRUE);
    $chapters = array_fill_keys(array_filter(array_map(static fn($row): string => is_array($row) ? trim((string) ($row['chapter_id'] ?? $row['id'] ?? '')) : '', array_filter((array) ($flow['chapters'] ?? []), 'is_array')), static fn(string $value): bool => $value !== ''), TRUE);
    $scenes = array_fill_keys(array_filter(array_map(static fn($row): string => is_array($row) ? trim((string) ($row['scene_id'] ?? '')) : '', array_filter($this->sceneRowsFromFlow($flow), 'is_array')), static fn(string $value): bool => $value !== ''), TRUE);
    $institution_ids = array_fill_keys(array_filter(array_map(static fn($row): string => is_array($row) ? trim((string) ($row['institution_id'] ?? '')) : '', array_filter((array) ($objects['institutions'] ?? []), 'is_array')), static fn(string $value): bool => $value !== ''), TRUE);
    $scene_refs = [];
    $relationship_refs = [];
    foreach (array_filter($this->sceneRowsFromFlow($flow), 'is_array') as $scene) {
      $scene_id = trim((string) ($scene['scene_id'] ?? ''));
      foreach ($this->flowIdList($scene['character_ids'] ?? []) as $actor_id) {
        $scene_refs[$actor_id][] = ['kind' => 'scene_character', 'scene_id' => $scene_id];
      }
      foreach (array_filter((array) ($scene['relationship_changes'] ?? []), 'is_array') as $change) {
        foreach (['source_actor_id', 'target_actor_id'] as $key) {
          $actor_id = trim((string) ($change[$key] ?? ''));
          if ($actor_id !== '') {
            $relationship_refs[$actor_id][] = ['kind' => 'relationship_change', 'scene_id' => $scene_id];
          }
        }
      }
    }
    $conflict_refs = [];
    foreach (array_filter((array) ($flow['conflicts'] ?? []), 'is_array') as $conflict) {
      $conflict_id = trim((string) ($conflict['conflict_id'] ?? ''));
      foreach ($this->flowIdList($conflict['actor_ids'] ?? []) as $actor_id) {
        $conflict_refs[$actor_id][] = ['kind' => 'conflict', 'conflict_id' => $conflict_id];
      }
    }
    $objective_rows = is_array($flow['objectives'] ?? NULL) && $flow['objectives'] !== []
      ? $flow['objectives']
      : ($flow['objective_completion_criteria'] ?? []);
    $objective_refs = [];
    foreach (array_filter((array) $objective_rows, 'is_array') as $objective) {
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      $ids = [];
      $typed = trim((string) ($objective['target_actor_id'] ?? ''));
      if ($typed !== '') {
        $ids[] = $typed;
      }
      foreach ([$objective['target'] ?? NULL, $objective['target_id'] ?? NULL] as $target) {
        if (is_string($target) && isset($cast[trim($target)])) {
          $ids[] = trim($target);
        }
      }
      foreach (array_unique($ids) as $actor_id) {
        $objective_refs[$actor_id][] = ['kind' => 'objective_target', 'objective_id' => $objective_id];
      }
    }
    $choice_refs = [];
    $branch_effect_refs = [];
    foreach (array_filter((array) ($flow['branch_choices'] ?? []), 'is_array') as $choice) {
      $choice_id = trim((string) ($choice['choice_id'] ?? $choice['decision_id'] ?? ''));
      $trigger = is_array($choice['trigger'] ?? NULL) ? $choice['trigger'] : [];
      $when = is_array($trigger['when'] ?? NULL) ? $trigger['when'] : [];
      if (trim((string) ($when['subject_type'] ?? '')) === 'actor') {
        $actor_id = trim((string) ($when['subject_id'] ?? ''));
        if ($actor_id !== '') {
          $choice_refs[$actor_id][] = ['kind' => 'branch_condition', 'choice_id' => $choice_id];
        }
      }
      $effects = is_array($choice['effects'] ?? NULL) ? $choice['effects'] : [];
      foreach (array_filter((array) ($effects['actors'] ?? []), 'is_array') as $effect) {
        $actor_id = trim((string) ($effect['actor_id'] ?? ''));
        if ($actor_id !== '') {
          $branch_effect_refs[$actor_id][] = ['kind' => 'branch_effect', 'choice_id' => $choice_id];
        }
      }
      foreach (array_filter((array) ($effects['storyline'] ?? []), 'is_array') as $effect) {
        foreach (['source_actor_id', 'target_id'] as $key) {
          if ($key === 'target_id' && trim((string) ($effect['target_type'] ?? '')) !== 'actor') {
            continue;
          }
          $actor_id = trim((string) ($effect[$key] ?? ''));
          if ($actor_id !== '') {
            $branch_effect_refs[$actor_id][] = ['kind' => 'branch_effect', 'choice_id' => $choice_id];
          }
        }
      }
    }
    $relationship_cast_refs = [];
    foreach (array_filter((array) ($objects['actors']['relationships'] ?? []), 'is_array') as $relationship) {
      foreach (['source_actor_id', 'target_actor_id'] as $key) {
        $actor_id = trim((string) ($relationship[$key] ?? ''));
        if ($actor_id !== '') {
          $relationship_cast_refs[$actor_id][] = ['kind' => 'cast_relationship', 'with' => $key === 'source_actor_id' ? trim((string) ($relationship['target_actor_id'] ?? '')) : trim((string) ($relationship['source_actor_id'] ?? ''))];
        }
      }
    }
    $facts = [];
    foreach ($cast as $actor_id => $spec) {
      $name = trim((string) ($spec['display_name'] ?? '')) ?: $actor_id;
      $references = [];
      $occurrences = [];
      $issues = [];
      $active = FALSE;
      $path_prefix = 'objects.actors.generation_specs.' . $actor_id . '.';
      foreach (['location_id' => 'location', 'scene_id' => 'scene', 'chapter_id' => 'chapter'] as $field => $kind) {
        $value = trim((string) ($spec[$field] ?? ''));
        if ($kind === 'location') {
          $value = trim((string) ($spec['storyline_location_h3'] ?? $spec['location_id'] ?? ''));
        }
        if ($value === '') {
          continue;
        }
        $active = TRUE;
        $resolved = match ($kind) {
          'location' => isset($places[$value]),
          'scene' => isset($scenes[$value]),
          default => isset($chapters[$value]),
        };
        $field_name = $kind === 'location' && trim((string) ($spec['storyline_location_h3'] ?? '')) !== ''
          ? 'storyline_location_h3'
          : $field;
        $references[] = ['kind' => $kind, 'path' => $path_prefix . $field_name, 'target_id' => $value, 'resolved' => $resolved];
        if ($resolved) {
          $occurrences[] = ['kind' => $kind, 'target_id' => $value];
        }
        else {
          $code = $kind === 'location' ? 'actor_placement_unknown' : 'storyline_actor_flow_invalid';
          $message = match ($kind) {
            'location' => sprintf("Actor '%s' is placed at '%s', which is not a district or placed room of this storyline.", $name, $value),
            'scene' => sprintf("Actor '%s' is bound to scene '%s', which is not an authored scene of this storyline.", $name, $value),
            default => sprintf("Actor '%s' is bound to chapter '%s', which is not an authored chapter of this storyline.", $name, $value),
          };
          $issues[] = ['code' => $code, 'path' => $path_prefix . $field, 'target_id' => $value, 'message' => $message, 'resolution' => 'automated'];
        }
      }
      $affiliations = array_values(array_filter((array) ($spec['affiliations'] ?? []), 'is_array'));
      if ($affiliations !== []) {
        $active = TRUE;
        foreach ($affiliations as $affiliation) {
          $institution_id = trim((string) ($affiliation['institution_id'] ?? ''));
          if ($institution_id !== '' && !isset($institution_ids[$institution_id])) {
            $issues[] = [
              'code' => 'storyline_actor_flow_invalid',
              'path' => $path_prefix . 'affiliations',
              'target_id' => $institution_id,
              'message' => sprintf("Actor '%s' is affiliated with '%s', which is not an institution of this storyline.", $name, $institution_id),
              'resolution' => 'automated',
            ];
          }
        }
      }
      foreach ([
        'scene_character' => $scene_refs[$actor_id] ?? [],
        'relationship_change' => $relationship_refs[$actor_id] ?? [],
        'conflict' => $conflict_refs[$actor_id] ?? [],
        'objective_target' => $objective_refs[$actor_id] ?? [],
        'branch_condition' => $choice_refs[$actor_id] ?? [],
        'branch_effect' => $branch_effect_refs[$actor_id] ?? [],
      ] as $kind => $rows) {
        foreach ($rows as $row) {
          $active = TRUE;
          $occurrences[] = $row;
        }
      }
      if (($relationship_cast_refs[$actor_id] ?? []) !== []) {
        $active = TRUE;
      }
      $prompt = NULL;
      if ($issues !== []) {
        $state = 'warn';
        $resolution = 'automated';
        $detail = (string) ($issues[0]['message'] ?? '');
      }
      elseif ($occurrences !== []) {
        $state = 'pass';
        $resolution = NULL;
        $detail = sprintf("Actor '%s' occurs in the authored flow.", $name);
      }
      elseif ($active) {
        $state = 'warn';
        $resolution = 'creative';
        $prompt = "What is this actor's role in the story?";
        $detail = $prompt;
      }
      else {
        $state = 'na';
        $resolution = NULL;
        $detail = sprintf("Actor '%s' has no authored flow references and is background cast for this storyline.", $name);
      }
      $facts[(string) $actor_id] = [
        'actor_id' => (string) $actor_id,
        'display_name' => $name,
        'state' => $state,
        'resolution' => $resolution,
        'detail' => $detail,
        'issues' => $issues,
        'references' => $references,
        'occurrences' => $occurrences,
        'active' => $active,
        'creative_prompt' => $prompt,
        'finding_code' => $prompt !== NULL ? 'storyline_actor_role_unset' : 'storyline_actor_flow_invalid',
      ];
    }
    return ['actors' => $facts];
  }

  /**
   * Flow facts for an institution: every flow reference resolves and the
   * referenced members, leader or site can occur in the authored flow.
   */
  private function institutionFlowFacts(array $payload): array {
    $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $objects = is_array($payload['objects'] ?? NULL) ? $payload['objects'] : [];
    $actor_facts = $this->actorFlowFacts($payload)['actors'] ?? [];
    $cast = [];
    foreach (array_filter((array) ($objects['actors']['generation_specs'] ?? []), 'is_array') as $spec) {
      $id = trim((string) ($spec['actor_id'] ?? $spec['id'] ?? ''));
      if ($id !== '') {
        $cast[$id] = $spec;
      }
    }
    $places = array_fill_keys(array_filter(array_merge(
      array_column(array_filter((array) ($objects['rooms']['generation_specs'] ?? []), 'is_array'), 'room_id'),
      array_column(array_filter((array) ($objects['dungeons']['generation_specs'] ?? []), 'is_array'), 'dungeon_id'),
    ), static fn($value): bool => is_string($value) && trim($value) !== ''), TRUE);
    $institutions = [];
    foreach (array_filter((array) ($objects['institutions'] ?? []), 'is_array') as $institution) {
      $id = trim((string) ($institution['institution_id'] ?? ''));
      if ($id !== '') {
        $institutions[$id] = $institution;
      }
    }
    $actor_occurs = static function (string $actor_id) use ($actor_facts, $cast): bool {
      if (!isset($cast[$actor_id])) {
        return FALSE;
      }
      return ($actor_facts[$actor_id]['occurrences'] ?? []) !== [];
    };
    $members_by_institution = [];
    foreach ($cast as $actor_id => $spec) {
      foreach (array_filter((array) ($spec['affiliations'] ?? []), 'is_array') as $affiliation) {
        $institution_id = trim((string) ($affiliation['institution_id'] ?? ''));
        if ($institution_id !== '') {
          $members_by_institution[$institution_id][$actor_id] = $affiliation;
        }
      }
    }
    $participation = [];
    $add_participation = static function (string $institution_id, array $row) use (&$participation): void {
      if ($institution_id !== '') {
        $participation[$institution_id][] = $row;
      }
    };
    foreach (array_filter((array) ($flow['branch_choices'] ?? []), 'is_array') as $choice) {
      $choice_id = trim((string) ($choice['choice_id'] ?? $choice['decision_id'] ?? ''));
      $trigger = is_array($choice['trigger'] ?? NULL) ? $choice['trigger'] : [];
      $when = is_array($trigger['when'] ?? NULL) ? $trigger['when'] : [];
      if (trim((string) ($when['subject_type'] ?? '')) === 'institution') {
        $institution_id = trim((string) ($when['subject_id'] ?? ''));
        if ($institution_id !== '') {
          $add_participation($institution_id, ['kind' => 'branch_condition', 'choice_id' => $choice_id, 'condition' => trim((string) ($trigger['condition'] ?? ''))]);
        }
      }
      if (trim((string) ($trigger['source_id'] ?? '')) !== '' && isset($institutions[trim((string) $trigger['source_id'])])) {
        $add_participation(trim((string) $trigger['source_id']), ['kind' => 'branch_condition_source', 'choice_id' => $choice_id]);
      }
      $effects = is_array($choice['effects'] ?? NULL) ? $choice['effects'] : [];
      foreach (array_filter((array) ($effects['storyline'] ?? []), 'is_array') as $effect) {
        if (trim((string) ($effect['target_type'] ?? '')) === 'institution') {
          $add_participation(trim((string) ($effect['target_id'] ?? '')), ['kind' => 'branch_effect', 'choice_id' => $choice_id]);
        }
      }
      foreach (['approach', 'rewards'] as $container) {
        $reward_rows = $container === 'approach'
          ? (array) ($choice['approach']['rewards']['reputation'] ?? [])
          : (array) ($choice['rewards']['reputation'] ?? []);
        foreach (array_filter($reward_rows, 'is_array') as $reward) {
          $institution_id = trim((string) ($reward['institution'] ?? ''));
          if ($institution_id !== '') {
            $add_participation($institution_id, ['kind' => 'choice_reputation', 'choice_id' => $choice_id]);
          }
        }
      }
    }
    $collect_reputation = static function (array $rows, string $kind, string $source) use ($add_participation): void {
      foreach (array_filter($rows, 'is_array') as $row) {
        $institution_id = trim((string) ($row['institution'] ?? $row['institution_id'] ?? ''));
        if ($institution_id !== '') {
          $add_participation($institution_id, ['kind' => $kind, 'source' => $source]);
        }
      }
    };
    $collect_story_impact = static function ($impact, string $source) use ($add_participation): void {
      if (!is_array($impact)) {
        return;
      }
      foreach (['world_state_changes', 'faction_standing_changes', 'reputation_changes'] as $key) {
        foreach (array_filter((array) ($impact[$key] ?? []), 'is_array') as $row) {
          $institution_id = '';
          foreach (['institution_id', 'institution', 'institution_ref', 'target_institution', 'target_institution_id'] as $field) {
            $candidate = trim((string) ($row[$field] ?? ''));
            if ($candidate !== '') {
              $institution_id = $candidate;
              break;
            }
          }
          if ($institution_id === '' && trim((string) ($row['target_type'] ?? '')) === 'institution') {
            $institution_id = trim((string) ($row['target_id'] ?? ''));
          }
          if ($institution_id !== '') {
            $add_participation($institution_id, ['kind' => 'story_impact', 'source' => $source]);
          }
        }
      }
    };
    foreach (array_filter((array) ($flow['tasks'] ?? []), 'is_array') as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      $metadata = is_array($task['quest_metadata'] ?? NULL) ? $task['quest_metadata'] : [];
      $collect_reputation((array) ($metadata['rewards']['reputation'] ?? []), 'task_reward_reputation', $task_id);
      $collect_reputation((array) ($metadata['prerequisites']['reputation'] ?? []), 'task_prerequisite_reputation', $task_id);
      $collect_story_impact($metadata['story_impact'] ?? [], $task_id);
      foreach (array_filter((array) ($task['approaches'] ?? []), 'is_array') as $approach) {
        $approach_id = trim((string) ($approach['approach_id'] ?? ''));
        $collect_reputation((array) ($approach['rewards']['reputation'] ?? []), 'approach_reward_reputation', $task_id . ':' . $approach_id);
      }
    }
    $objective_rows = is_array($flow['objectives'] ?? NULL) && $flow['objectives'] !== []
      ? $flow['objectives']
      : ($flow['objective_completion_criteria'] ?? []);
    foreach (array_filter((array) $objective_rows, 'is_array') as $objective) {
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      $ids = [];
      $typed = trim((string) ($objective['target_institution_id'] ?? ''));
      if ($typed !== '') {
        $ids[] = $typed;
      }
      foreach ([$objective['target'] ?? NULL, $objective['target_id'] ?? NULL] as $target) {
        if (is_string($target) && isset($institutions[trim($target)])) {
          $ids[] = trim($target);
        }
      }
      foreach (array_unique($ids) as $institution_id) {
        $add_participation($institution_id, ['kind' => 'objective_target', 'objective_id' => $objective_id]);
      }
    }
    $facts = [];
    foreach ($institutions as $institution_id => $institution) {
      $name = trim((string) ($institution['name'] ?? '')) ?: $institution_id;
      $purpose = trim((string) ($institution['purpose'] ?? ''));
      $leader = trim((string) ($institution['leader_actor_id'] ?? ''));
      $seat = trim((string) ($institution['seat_id'] ?? ''));
      $members = $members_by_institution[$institution_id] ?? [];
      $stances = array_values(array_filter((array) ($institution['stances'] ?? []), 'is_array'));
      $parent = trim((string) ($institution['parent_institution_id'] ?? ''));
      $refs = array_values(array_filter((array) ($participation[$institution_id] ?? []), 'is_array'));
      $conditions = array_values(array_filter($refs, static fn(array $row): bool => in_array($row['kind'] ?? '', ['branch_condition', 'branch_condition_source'], TRUE)));
      $occurs = $actor_occurs($leader);
      $placed_members = [];
      foreach ($members as $actor_id => $_affiliation) {
        if ($actor_occurs((string) $actor_id)) {
          $placed_members[] = (string) $actor_id;
        }
      }
      $issues = [];
      if ($refs !== []) {
        if ($leader !== '') {
          if (!isset($cast[$leader])) {
            $issues[] = ['code' => 'institution_leader_unknown', 'path' => 'objects.institutions.' . $institution_id . '.leader_actor_id', 'target_id' => $leader, 'message' => sprintf("Institution '%s' is led by '%s', who is not in this storyline's cast. Name a cast member or clear the leader.", $name, $leader), 'resolution' => 'automated'];
          }
          else {
            $standing = $members[$leader] ?? NULL;
            if (!is_array($standing) || !self::belongs($standing)) {
              $issues[] = ['code' => 'institution_leader_not_member', 'path' => 'objects.institutions.' . $institution_id . '.leader_actor_id', 'target_id' => $leader, 'message' => sprintf("Institution '%s' is led by '%s', who does not belong to it. Give that cast member an affiliation to it with standing leader.", $name, trim((string) ($cast[$leader]['display_name'] ?? '')) ?: $leader), 'resolution' => 'automated'];
            }
            elseif (($actor_facts[$leader]['occurrences'] ?? []) === []) {
              $issues[] = ['code' => 'storyline_institution_flow_invalid', 'path' => 'objects.institutions.' . $institution_id . '.leader_actor_id', 'target_id' => $leader, 'message' => sprintf("Institution '%s' is referenced in the authored flow, but its leader '%s' cannot occur in the flow.", $name, trim((string) ($cast[$leader]['display_name'] ?? '')) ?: $leader), 'resolution' => 'automated'];
              $occurs = FALSE;
            }
          }
        }
        if ($seat !== '' && !isset($places[$seat])) {
          $issues[] = ['code' => 'institution_seat_unknown', 'path' => 'objects.institutions.' . $institution_id . '.seat_id', 'target_id' => $seat, 'message' => sprintf("Institution '%s' is based at '%s', which is not a district or placed room of this storyline. Set its seat to one that is, or clear it.", $name, $seat), 'resolution' => 'automated'];
        }
        if ($members !== [] && $placed_members === [] && !$occurs) {
          $issues[] = ['code' => 'storyline_institution_flow_invalid', 'path' => 'objects.institutions.' . $institution_id, 'target_id' => $institution_id, 'message' => sprintf("Institution '%s' is referenced in the authored flow, but none of its members can occur in the flow.", $name), 'resolution' => 'automated'];
        }
        if ($conditions !== [] && $members === [] && $leader === '') {
          $issues[] = ['code' => 'storyline_institution_flow_invalid', 'path' => 'objects.institutions.' . $institution_id, 'target_id' => $institution_id, 'message' => sprintf("Institution '%s' is named by a flow condition, but it has no cast members who can occur in the authored flow.", $name), 'resolution' => 'automated'];
        }
      }
      $active = $purpose !== '' || $leader !== '' || $seat !== '' || $members !== [] || $stances !== [] || $parent !== '';
      $background = ($institution['background'] ?? FALSE) === TRUE;
      $occurrences = $refs;
      if ($refs !== []) {
        if ($leader !== '' && ($actor_facts[$leader]['occurrences'] ?? []) !== []) {
          $occurrences[] = ['kind' => 'leader', 'actor_id' => $leader];
        }
        foreach ($placed_members as $member_id) {
          $occurrences[] = ['kind' => 'member', 'actor_id' => $member_id];
        }
        if ($seat !== '' && isset($places[$seat])) {
          $occurrences[] = ['kind' => 'seat', 'target_id' => $seat];
        }
      }
      $prompt = NULL;
      $finding_code = 'storyline_institution_flow_invalid';
      if ($issues !== []) {
        $state = 'warn';
        $resolution = 'automated';
        $detail = (string) ($issues[0]['message'] ?? '');
      }
      elseif ($refs !== []) {
        $state = 'pass';
        $resolution = NULL;
        $detail = sprintf("Institution '%s' resolves to authored flow references and its members or site can occur in the storyline.", $name);
      }
      elseif ($background) {
        $state = 'na';
        $resolution = NULL;
        $detail = sprintf("Institution '%s' is marked as background worldbuilding and is not part of this storyline's flow.", $name);
        $finding_code = '';
      }
      elseif ($active) {
        $state = 'warn';
        $resolution = 'creative';
        $prompt = "How does this institution affect the story?";
        $detail = $prompt;
        $finding_code = 'storyline_institution_flow_unlinked';
      }
      else {
        $state = 'na';
        $resolution = NULL;
        $detail = sprintf("Institution '%s' has no authored flow references and is background worldbuilding for this storyline.", $name);
      }
      $facts[$institution_id] = [
        'institution_id' => $institution_id,
        'display_name' => $name,
        'state' => $state,
        'resolution' => $resolution,
        'detail' => $detail,
        'issues' => $issues,
        'references' => $refs,
        'occurrences' => $occurrences,
        'active' => $active,
        'creative_prompt' => $prompt,
        'finding_code' => $finding_code,
      ];
    }
    return ['institutions' => $facts];
  }

  private function flowIdList(mixed $value): array {
    $items = is_array($value) ? $value : [$value];
    $ids = [];
    foreach ($items as $item) {
      if (is_string($item) && trim($item) !== '') {
        $ids[] = trim($item);
      }
    }
    return array_values(array_unique($ids));
  }

  private function actorFlowCheck(string $actor_id, array $facts): array {
    return $this->entityFlowCheck('actor', $actor_id, $facts, 'Actor flow resolves', 'storyline_actor_flow_invalid', sprintf("Actor '%s' cannot occur in the authored flow.", $actor_id), "Actor '%s' occurs in the authored flow.");
  }

  private function institutionFlowCheck(string $institution_id, array $facts): array {
    return $this->entityFlowCheck('institution', $institution_id, $facts, 'Institution flow resolves', 'storyline_institution_flow_invalid', sprintf("Institution '%s' does not resolve through the authored flow.", $institution_id), "Institution '%s' resolves through the authored flow.");
  }

  private function entityFlowCheck(string $object_type, string $object_id, array $facts, string $label, string $default_code, string $default_fail, string $default_pass): array {
    $state = (string) ($facts['state'] ?? 'na');
    if (!in_array($state, EditorDraftStatusProjection::CHECK_STATES, TRUE)) {
      $state = 'na';
    }
    $facts[$object_type . '_id'] = $object_id;
    $facts['state'] = $state;
    $options = [
      'object_type' => $object_type,
      'object_id' => $object_id,
      'source' => $object_type . '_flow_facts',
      'evidence' => $facts,
    ];
    if ($state === 'na') {
      $options['counts_toward_completion'] = FALSE;
      $detail = trim((string) ($facts['detail'] ?? ''));
      if ($detail === '') {
        $detail = sprintf('%s has no authored flow references and is not applicable.', ucfirst($object_type));
      }
      $options['resolution'] = NULL;
      if (($facts['finding_code'] ?? '') !== '') {
        $options['finding_code'] = (string) $facts['finding_code'];
        $options['route'] = 'draft_operation';
      }
    }
    elseif ($state === 'fail') {
      $issues = array_values(array_filter((array) ($facts['issues'] ?? []), 'is_array'));
      $options['blocks_publish'] = TRUE;
      $options['finding_code'] = (string) ($issues[0]['code'] ?? $default_code);
      $options['route'] = 'draft_operation';
      $options['resolution'] = in_array($facts['resolution'] ?? NULL, ['creative', 'automated', 'editorial'], TRUE)
        ? $facts['resolution']
        : 'automated';
      $detail = trim((string) ($facts['detail'] ?? ''));
      if ($detail === '' && $issues !== []) {
        $detail = (string) ($issues[0]['message'] ?? $default_fail);
      }
      if ($detail === '') {
        $detail = $default_fail;
      }
    }
    elseif ($state === 'warn') {
      $options['counts_toward_completion'] = FALSE;
      $options['finding_code'] = (string) ($facts['finding_code'] ?? $default_code);
      $options['route'] = 'draft_operation';
      $options['resolution'] = in_array($facts['resolution'] ?? NULL, ['creative', 'automated', 'editorial'], TRUE)
        ? $facts['resolution']
        : 'creative';
      $detail = trim((string) ($facts['detail'] ?? ''));
      if ($detail === '') {
        $detail = trim((string) ($facts['creative_prompt'] ?? ''));
      }
    }
    else {
      $detail = trim((string) ($facts['detail'] ?? ''));
      if ($detail === '') {
        $detail = sprintf($default_pass, $object_id);
      }
      $options['resolution'] = NULL;
    }
    $options['detail'] = $detail;
    return EditorDraftStatusProjection::check(
      'flow:' . $object_type . ':' . $object_id,
      'flow',
      $label,
      $state,
      $options,
    );
  }

  /**
   * Explicit non-spatial marker for a task, scene, chapter, or objective row.
   *
   * Missing placement is never silently treated as non-spatial: only an
   * explicit authored marker makes the row not applicable.
   */
  private function placementNonSpatialReason(array $row, string $kind): ?string {
    if (($row['spatial'] ?? NULL) === FALSE) {
      return sprintf('%s is explicitly marked non-spatial (spatial: false).', ucfirst($kind));
    }
    if (($row['non_spatial'] ?? NULL) === TRUE) {
      return sprintf('%s is explicitly marked non-spatial (non_spatial: true).', ucfirst($kind));
    }
    if (($row['is_global'] ?? NULL) === TRUE) {
      return sprintf('%s is explicitly marked global (is_global: true).', ucfirst($kind));
    }
    $scope = strtolower(trim((string) ($row['scope'] ?? '')));
    if (in_array($scope, ['global', 'non_spatial', 'abstract'], TRUE)) {
      return sprintf('%s is explicitly marked %s (scope: %s).', ucfirst($kind), $scope, $scope);
    }
    return NULL;
  }

  private function placementCount(mixed $value): ?int {
    if (is_int($value)) {
      return $value;
    }
    if (is_float($value) && floor($value) === $value) {
      return (int) $value;
    }
    if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
      return (int) trim($value);
    }
    return NULL;
  }

  private function placementReferenceIsLocation(array $reference): bool {
    if (trim((string) ($reference['asset_id'] ?? '')) === '') {
      return FALSE;
    }
    return in_array(strtolower(trim((string) ($reference['asset_type'] ?? ''))), ['room', 'district'], TRUE);
  }

  /**
   * Collect the authored scene, room, and target placement world once.
   *
   * Placement checks consume this snapshot instead of re-reading draft rows,
   * so task and objective findings agree on the same authored bindings.
   *
   * @return array<string, mixed>
   */
  private function placementContext(array $payload, array $objects, array $process_flow, array $tasks, array $item_flow_items, array $institution_entries_by_id, array $dungeon_ids): array {
    $chapters_source = [];
    if (isset($payload['chapters']) && is_array($payload['chapters'])) {
      $chapters_source = $payload['chapters'];
    }
    elseif (isset($process_flow['chapters']) && is_array($process_flow['chapters'])) {
      $chapters_source = $process_flow['chapters'];
    }
    $chapters = [];
    foreach ($chapters_source as $chapter) {
      if (!is_array($chapter)) {
        continue;
      }
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? $chapter['id'] ?? ''));
      if ($chapter_id === '' || isset($chapters[$chapter_id])) {
        continue;
      }
      $chapter['chapter_id'] = $chapter_id;
      $chapters[$chapter_id] = $chapter;
    }
    $flat_references = [];
    foreach ([$payload['asset_references'] ?? NULL, $process_flow['asset_references'] ?? NULL] as $source) {
      if (!is_array($source)) {
        continue;
      }
      foreach ($source as $reference) {
        if (is_array($reference)) {
          $flat_references[] = $reference;
        }
      }
    }
    $scenes = [];
    foreach ($this->sceneRowsFromFlow($process_flow) as $scene) {
      $scene_id = trim((string) ($scene['scene_id'] ?? ''));
      if ($scene_id === '' || isset($scenes[$scene_id])) {
        continue;
      }
      $scene['scene_id'] = $scene_id;
      $scene['chapter_id'] = trim((string) ($scene['chapter_id'] ?? ''));
      $scene['room_ids'] = $this->normalizeCsvReferences($scene['room_ids'] ?? []);
      $scene['asset_references'] = array_values(array_filter((array) ($scene['asset_references'] ?? []), 'is_array'));
      $scenes[$scene_id] = $scene;
    }
    $room_specs = array_values(array_filter((array) ($objects['rooms']['generation_specs'] ?? []), 'is_array'));
    $dungeon_specs = array_values(array_filter((array) ($objects['dungeons']['generation_specs'] ?? []), 'is_array'));
    $known_dungeon_ids = $dungeon_ids;
    foreach ($dungeon_specs as $dungeon) {
      $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
      if ($dungeon_id !== '') {
        $known_dungeon_ids[$dungeon_id] = TRUE;
      }
    }
    $rooms = [];
    foreach ($room_specs as $room) {
      $room_id = trim((string) ($room['room_id'] ?? $room['id'] ?? ''));
      if ($room_id === '' || isset($rooms[$room_id])) {
        continue;
      }
      $dungeon_id = trim((string) ($room['dungeon_id'] ?? ''));
      $rooms[$room_id] = [
        'room_id' => $room_id,
        'dungeon_id' => $dungeon_id,
        'chapter_id' => trim((string) ($room['chapter_id'] ?? '')),
        'scene_id' => trim((string) ($room['scene_id'] ?? '')),
        'reachable' => $dungeon_id === '' || isset($known_dungeon_ids[$dungeon_id]),
      ];
    }
    $actors = [];
    foreach (array_values(array_filter((array) ($objects['actors']['generation_specs'] ?? []), 'is_array')) as $actor) {
      $actor_id = trim((string) ($actor['actor_id'] ?? $actor['contact_id'] ?? $actor['id'] ?? ''));
      if ($actor_id !== '' && !isset($actors[$actor_id])) {
        $actors[$actor_id] = $actor;
      }
    }
    $item_specs = array_values(array_filter((array) ($objects['items']['generation_specs'] ?? []), 'is_array'));
    if (!isset($objects['items']['generation_specs']) && is_array($objects['items'] ?? NULL) && !array_is_list($objects['items'])) {
      foreach ($objects['items'] as $item_key => $spec) {
        if (is_array($spec)) {
          $item_specs[] = $spec + ['item_id' => (string) $item_key];
        }
      }
    }
    $items = [];
    foreach ($item_specs as $spec) {
      $item_id = trim((string) ($spec['item_id'] ?? $spec['id'] ?? ''));
      if ($item_id === '') {
        continue;
      }
      $supply = NULL;
      foreach (['quantity', 'supply', 'available_quantity', 'count'] as $count_key) {
        if (array_key_exists($count_key, $spec)) {
          $supply = $this->placementCount($spec[$count_key]);
          break;
        }
      }
      if (!isset($items[$item_id])) {
        $items[$item_id] = ['item_id' => $item_id, 'exists' => TRUE, 'supply' => $supply, 'spec' => $spec, 'flow' => NULL];
        continue;
      }
      if ($supply !== NULL || $items[$item_id]['supply'] !== NULL) {
        $items[$item_id]['supply'] = (int) ($items[$item_id]['supply'] ?? 0) + (int) ($supply ?? 0);
      }
    }
    foreach ($item_flow_items as $item_id => $facts) {
      if (!is_array($facts)) {
        continue;
      }
      $item_id = (string) $item_id;
      if (!isset($items[$item_id])) {
        $items[$item_id] = ['item_id' => $item_id, 'exists' => FALSE, 'supply' => NULL, 'spec' => [], 'flow' => NULL];
      }
      $items[$item_id]['flow'] = $facts;
    }
    $modeled_reasons = [];
    if ($room_specs !== []) {
      $modeled_reasons[] = 'rooms are authored';
    }
    if ($dungeon_specs !== []) {
      $modeled_reasons[] = 'dungeons are authored';
    }
    foreach ($scenes as $scene) {
      if ($scene['room_ids'] !== []) {
        $modeled_reasons[] = 'scene room bindings are authored';
      }
      foreach ($scene['asset_references'] as $reference) {
        if ($this->placementReferenceIsLocation($reference)) {
          $modeled_reasons[] = 'scene location references are authored';
        }
      }
    }
    foreach ($chapters as $chapter) {
      foreach (array_filter((array) ($chapter['asset_references'] ?? []), 'is_array') as $reference) {
        if ($this->placementReferenceIsLocation($reference)) {
          $modeled_reasons[] = 'chapter location references are authored';
        }
      }
    }
    foreach ($flat_references as $reference) {
      if ($this->placementReferenceIsLocation($reference)) {
        $modeled_reasons[] = 'location references are authored';
      }
    }
    $modeled = $modeled_reasons !== [];
    $scene_has_location = [];
    foreach ($scenes as $scene_id => $scene) {
      $chapter = $chapters[$scene['chapter_id']] ?? [];
      $chapter_references = array_merge(
        array_values(array_filter((array) ($chapter['asset_references'] ?? []), 'is_array')),
        array_values(array_filter(
          $flat_references,
          static fn(array $reference): bool => trim((string) ($reference['chapter_id'] ?? '')) === $scene['chapter_id']
            && trim((string) ($reference['scene_id'] ?? '')) === '',
        )),
      );
      $has_location = FALSE;
      foreach ($chapter_references as $reference) {
        if (strtolower(trim((string) ($reference['asset_type'] ?? ''))) === 'district'
          && trim((string) ($reference['asset_id'] ?? '')) !== '') {
          $has_location = TRUE;
          break;
        }
      }
      if (!$has_location) {
        $scene_references = array_merge(
          $scene['asset_references'],
          array_values(array_filter(
            $flat_references,
            static fn(array $reference): bool => trim((string) ($reference['scene_id'] ?? '')) === $scene_id,
          )),
        );
        foreach ($scene_references as $reference) {
          if ($this->placementReferenceIsLocation($reference)) {
            $has_location = TRUE;
            break;
          }
        }
      }
      if (!$has_location && $scene['room_ids'] !== []) {
        $has_location = TRUE;
      }
      if (!$has_location) {
        foreach ($rooms as $room) {
          if ($room['scene_id'] === $scene_id && $room['reachable']) {
            $has_location = TRUE;
            break;
          }
        }
      }
      if (!$has_location) {
        foreach ($actors as $actor) {
          if (!is_array($actor)) {
            continue;
          }
          $actor_scene_id = trim((string) ($actor['scene_id'] ?? ''));
          $actor_h3 = trim((string) ($actor['storyline_location_h3'] ?? $actor['location_id'] ?? ''));
          if ($actor_scene_id === $scene_id && $actor_h3 !== '') {
            $has_location = TRUE;
            break;
          }
        }
      }
      if (!$has_location) {
        foreach ($item_specs as $item) {
          if (!is_array($item)) {
            continue;
          }
          $item_scene_id = trim((string) ($item['scene_id'] ?? ''));
          $item_h3 = trim((string) ($item['storyline_location_h3'] ?? ''));
          if (($item_scene_id === $scene_id && $item_h3 !== '')
            || ($item_h3 !== '' && trim((string) ($item['location_id'] ?? '')) === $scene_id)) {
            $has_location = TRUE;
            break;
          }
        }
      }
      $scene_has_location[$scene_id] = $has_location;
    }
    $chapter_ranks = [];
    foreach ($chapters as $chapter_id => $chapter) {
      if (array_key_exists('order', $chapter)) {
        $order = $this->placementCount($chapter['order']);
        if ($order !== NULL && $order > 0) {
          $chapter_ranks[$chapter_id] = $order;
        }
      }
    }
    $position = 0;
    $chapter_order = [];
    foreach ($scenes as $scene) {
      $chapter_id = $scene['chapter_id'];
      if ($chapter_id !== '' && !isset($chapter_ranks[$chapter_id])) {
        $chapter_ranks[$chapter_id] = max($chapter_ranks !== [] ? max($chapter_ranks) + 1 : 1, ++$position);
      }
    }
    foreach ($tasks as $task) {
      $chapter_id = trim((string) ($task['chapter_id'] ?? ''));
      if ($chapter_id !== '' && !isset($chapter_ranks[$chapter_id])) {
        $chapter_ranks[$chapter_id] = max($chapter_ranks !== [] ? max($chapter_ranks) + 1 : 1, ++$position);
      }
    }
    $scene_entries_by_chapter = [];
    foreach ($scenes as $scene) {
      $scene_entries_by_chapter[$scene['chapter_id']][] = [
        'scene_id' => $scene['scene_id'],
        'order' => $scene['order'] ?? NULL,
      ];
    }
    foreach (array_keys($scene_entries_by_chapter) as $chapter_order_key) {
      $chapter_order[] = (string) $chapter_order_key;
    }
    $scene_ranks = [];
    $processed_chapters = [];
    foreach ($scene_entries_by_chapter as $chapter_id => $entries) {
      $processed_chapters[] = (string) $chapter_id;
      $seen_orders = [];
      foreach ($entries as $entry) {
        $order = $entry['order'] !== NULL && $entry['order'] !== '' ? $this->placementCount($entry['order']) : NULL;
        if ($order === NULL || $order < 1 || isset($seen_orders[$order])) {
          continue;
        }
        if (($seen_orders[$order] ?? NULL) !== $entry['scene_id']) {
          $seen_orders[$order] = $entry['scene_id'];
        }
      }
      ksort($seen_orders);
      $position = 0;
      $chapter_index = array_search((string) $chapter_id, $processed_chapters, TRUE);
      foreach ($entries as $entry) {
        $order = $entry['order'] !== NULL && $entry['order'] !== '' ? $this->placementCount($entry['order']) : NULL;
        $order_valid = $order !== NULL && $order > 0 && ($seen_orders[$order] ?? NULL) === $entry['scene_id'];
        $rank = $order_valid ? $order : (++$position);
        if ($entry['scene_id'] === '') {
          continue;
        }
        $scene_ranks[$entry['scene_id']] = [
          'chapter_rank' => $chapter_ranks[$chapter_id] ?? (int) ($chapter_index === FALSE ? 1 : $chapter_index + 1),
          'order_rank' => $rank,
          'order_valid' => $order_valid,
        ];
      }
    }
    $scene_reachable = array_fill_keys(array_keys($scenes), TRUE);
    if (count($scenes) > 1) {
      $scene_reachable = array_fill_keys(array_keys($scenes), FALSE);
      $rank_less = static function (array $left, array $right): bool {
        if (($left['chapter_rank'] ?? 0) !== ($right['chapter_rank'] ?? 0)) {
          return ($left['chapter_rank'] ?? 0) < ($right['chapter_rank'] ?? 0);
        }
        return ($left['order_rank'] ?? 0) < ($right['order_rank'] ?? 0);
      };
      $entry_scene = NULL;
      $entry_rank = NULL;
      foreach ($scenes as $scene_id => $scene) {
        $rank = $scene_ranks[$scene_id] ?? ['chapter_rank' => PHP_INT_MAX, 'order_rank' => PHP_INT_MAX];
        if ($entry_rank === NULL || $rank_less($rank, $entry_rank)) {
          $entry_rank = $rank;
          $entry_scene = $scene_id;
        }
      }
      if ($entry_scene !== NULL) {
        $scene_reachable[$entry_scene] = TRUE;
        $by_chapter = [];
        foreach ($scenes as $scene_id => $scene) {
          $by_chapter[$scene['chapter_id']][$scene_id] = $scene_ranks[$scene_id] ?? ['chapter_rank' => 0, 'order_rank' => PHP_INT_MAX];
        }
        foreach ($by_chapter as $chapter_id => $entries) {
          uasort($entries, static fn(array $left, array $right): int => $left['order_rank'] <=> $right['order_rank']);
          $previous = NULL;
          foreach (array_keys($entries) as $scene_id) {
            if ($previous !== NULL && ($entries[$scene_id]['order_valid'] ?? TRUE)) {
              $scene_reachable[$scene_id] = TRUE;
            }
            $previous = $scene_id;
          }
        }
        $chapter_list = array_keys($by_chapter);
        usort($chapter_list, static function (string $left, string $right) use ($by_chapter): int {
          $left_rank = reset($by_chapter[$left]);
          $right_rank = reset($by_chapter[$right]);
          return ($left_rank['chapter_rank'] ?? 0) <=> ($right_rank['chapter_rank'] ?? 0) ?: strcmp($left, $right);
        });
        for ($i = 1, $chapter_count = count($chapter_list); $i < $chapter_count; $i++) {
          foreach ($by_chapter[$chapter_list[$i]] as $scene_id => $rank) {
            if ($rank['order_valid'] ?? TRUE) {
              $scene_reachable[$scene_id] = TRUE;
              break;
            }
          }
        }
        $task_by_id = [];
        foreach ($tasks as $task) {
          $task_id = trim((string) ($task['task_id'] ?? ''));
          if ($task_id !== '' && !isset($task_by_id[$task_id])) {
            $task_by_id[$task_id] = $task;
          }
        }
        $changed = TRUE;
        $guard = 0;
        while ($changed && $guard++ < 50) {
          $changed = FALSE;
          foreach ($tasks as $task) {
            $task_scene = trim((string) ($task['scene_id'] ?? ''));
            if ($task_scene === '' || !isset($scene_reachable[$task_scene])) {
              continue;
            }
            foreach ((array) ($task['unlocks_to'] ?? []) as $target_task_id) {
              if (!is_string($target_task_id)) {
                continue;
              }
              $target_task = $task_by_id[trim($target_task_id)] ?? NULL;
              if (!is_array($target_task)) {
                continue;
              }
              $target_scene = trim((string) ($target_task['scene_id'] ?? ''));
              if ($target_scene !== '' && isset($scenes[$target_scene]) && !isset($scene_reachable[$target_scene])) {
                $scene_reachable[$target_scene] = TRUE;
                $changed = TRUE;
              }
            }
          }
        }
      }
    }
    return [
      'modeled' => $modeled,
      'modeled_reasons' => array_values(array_unique($modeled_reasons)),
      'chapters' => $chapters,
      'explicit_chapters' => $chapters,
      'scenes' => $scenes,
      'scene_has_location' => $scene_has_location,
      'scene_reachable' => $scene_reachable,
      'rooms' => $rooms,
      'dungeons' => array_fill_keys(array_keys($known_dungeon_ids), TRUE),
      'dungeon_ids' => $known_dungeon_ids,
      'actors' => $actors,
      'items' => $items,
      'institutions' => $institution_entries_by_id,
    ];
  }

  private function placementCheck(string $entity_type, string $entity_id, array $facts): array {
    $state = (string) ($facts['state'] ?? 'na');
    if (!in_array($state, EditorDraftStatusProjection::CHECK_STATES, TRUE)) {
      $state = 'na';
    }
    $facts[$entity_type . '_id'] = $entity_id;
    $facts['state'] = $state;
    $default_code = $entity_type === 'task' ? 'storyline_task_placement_invalid' : 'storyline_objective_placement_invalid';
    $options = [
      'object_type' => $entity_type,
      'object_id' => $entity_id,
      'source' => $entity_type . '_placement_facts',
      'evidence' => $facts,
    ];
    if ($state === 'na') {
      $options['counts_toward_completion'] = FALSE;
      $options['resolution'] = NULL;
      $detail = trim((string) ($facts['detail'] ?? ''));
      if ($detail === '') {
        $detail = sprintf('%s placement is not applicable.', ucfirst($entity_type));
      }
    }
    elseif ($state === 'fail') {
      $options['blocks_publish'] = TRUE;
      $options['finding_code'] = (string) ($facts['finding_code'] ?? $default_code);
      $options['route'] = 'draft_operation';
      $options['resolution'] = in_array($facts['resolution'] ?? NULL, ['creative', 'automated', 'editorial'], TRUE)
        ? $facts['resolution']
        : 'automated';
      $detail = trim((string) ($facts['detail'] ?? ''));
      if ($detail === '') {
        $detail = sprintf('%s placement does not resolve to an authored location.', ucfirst($entity_type));
      }
    }
    elseif ($state === 'warn') {
      $options['counts_toward_completion'] = FALSE;
      $options['finding_code'] = (string) ($facts['finding_code'] ?? $default_code);
      $options['route'] = 'draft_operation';
      $options['resolution'] = in_array($facts['resolution'] ?? NULL, ['creative', 'automated', 'editorial'], TRUE)
        ? $facts['resolution']
        : 'creative';
      $detail = trim((string) ($facts['detail'] ?? ''));
      if ($detail === '') {
        $detail = trim((string) ($facts['creative_prompt'] ?? ''));
      }
    }
    else {
      $options['resolution'] = NULL;
      $detail = trim((string) ($facts['detail'] ?? ''));
      if ($detail === '') {
        $detail = sprintf('%s placement resolves to authored locations.', ucfirst($entity_type));
      }
    }
    $options['detail'] = $detail;
    return EditorDraftStatusProjection::check(
      'placement:' . $entity_type . ':' . $entity_id,
      'placement',
      sprintf('%s "%s" placement resolves', ucfirst($entity_type), $entity_id),
      $state,
      $options,
    );
  }

  /**
   * Placement facts for one task against the authored spatial world.
   */
  private function taskPlacementFacts(array $task, array $context, bool $canonical_unavailable): array {
    $task_id = trim((string) ($task['task_id'] ?? ''));
    $scene_id = trim((string) ($task['scene_id'] ?? ''));
    $chapter_id = trim((string) ($task['chapter_id'] ?? ''));
    $facts = [
      'task_id' => $task_id,
      'scene_id' => $scene_id,
      'chapter_id' => $chapter_id,
      'modeled' => $context['modeled'],
      'modeled_reasons' => $context['modeled_reasons'],
      'finding_code' => 'storyline_task_placement_invalid',
      'issues' => [],
    ];
    $marker = $this->placementNonSpatialReason($task, 'task');
    if ($marker === NULL && isset($context['scenes'][$scene_id])) {
      $marker = $this->placementNonSpatialReason($context['scenes'][$scene_id], 'scene');
    }
    if ($marker === NULL && isset($context['chapters'][$chapter_id])) {
      $marker = $this->placementNonSpatialReason($context['chapters'][$chapter_id], 'chapter');
    }
    if ($marker !== NULL) {
      $facts['state'] = 'na';
      $facts['detail'] = $marker . ' Excluded from placement completion.';
      $facts['resolution'] = NULL;
      return $facts;
    }
    if ($canonical_unavailable) {
      $facts['state'] = 'na';
      $facts['detail'] = sprintf('Task "%s" placement waits for its canonical contract to resolve.', $task_id);
      $facts['resolution'] = NULL;
      return $facts;
    }
    if (!$context['modeled']) {
      $prompt = sprintf(
        "Task '%s' has no authored rooms, districts, or target placement in this storyline. Mark it non-spatial with \"spatial\": false, or author the scene's room and target placement.",
        $task_id,
      );
      $facts['state'] = 'warn';
      $facts['creative_prompt'] = $prompt;
      $facts['detail'] = $prompt;
      return $facts;
    }
    $issue = NULL;
    if ($scene_id === '' || !isset($context['scenes'][$scene_id])) {
      $issue = sprintf("Task '%s' references scene '%s', which is not an authored scene of this storyline.", $task_id, $scene_id);
    }
    elseif ($context['explicit_chapters'] !== [] && ($chapter_id === '' || !isset($context['explicit_chapters'][$chapter_id]))) {
      $issue = sprintf("Task '%s' references chapter '%s', which is not an authored chapter of this storyline.", $task_id, $chapter_id);
    }
    elseif (!($context['scene_has_location'][$scene_id] ?? FALSE)) {
      $scene_label = self::sceneDisplayName($context['scenes'][$scene_id]['title'] ?? '', $scene_id);
      $issue = sprintf('Scene "%s" is not linked to a district. Link it to an existing district, or create a new district for it.', $scene_label);
    }
    elseif (!($context['scene_reachable'][$scene_id] ?? FALSE)) {
      $issue = sprintf("Scene '%s' for task '%s' has no progression path from the storyline entry.", $scene_id, $task_id);
    }
    if ($issue !== NULL) {
      $facts['state'] = 'fail';
      $facts['resolution'] = 'automated';
      $facts['detail'] = $issue;
      $facts['issues'][] = ['code' => 'storyline_task_placement_invalid', 'message' => $issue];
      return $facts;
    }
    $facts['state'] = 'pass';
    $facts['detail'] = sprintf("Task '%s' resolves to scene '%s' at an authored, reachable location.", $task_id, $scene_id);
    $facts['resolution'] = NULL;
    return $facts;
  }

  /**
   * First populated objective location field, ignoring blank placeholders.
   */
  private function firstObjectiveLocationTarget(array $objective): string {
    foreach (['location', 'destination', 'location_id', 'destination_id'] as $field) {
      $value = trim((string) ($objective[$field] ?? ''));
      if ($value !== '') {
        return $value;
      }
    }
    return '';
  }

  /**
   * Placement facts for one objective, including its spatial targets.
   */
  private function objectivePlacementFacts(array $objective, array $context, array $objective_by_id, array $tasks_by_id, bool $canonical_unavailable, int $depth = 0, array $visited = []): array {
    $objective_id = trim((string) ($objective['objective_id'] ?? ''));
    $objective_type = strtolower(trim((string) ($objective['type'] ?? '')));
    $task_id = trim((string) ($objective['task_id'] ?? ''));
    $task = is_array($tasks_by_id[$task_id] ?? NULL) ? $tasks_by_id[$task_id] : [];
    $facts = [
      'objective_id' => $objective_id,
      'task_id' => $task_id,
      'type' => $objective_type,
      'modeled' => $context['modeled'],
      'modeled_reasons' => $context['modeled_reasons'],
      'finding_code' => 'storyline_objective_placement_invalid',
      'issues' => [],
      'targets' => [],
    ];
    if ($depth > 8) {
      $facts['state'] = 'fail';
      $facts['resolution'] = 'automated';
      $facts['detail'] = sprintf("Objective '%s' nests composite children too deeply to resolve placement.", $objective_id);
      $facts['issues'][] = ['code' => 'storyline_objective_placement_invalid', 'message' => $facts['detail']];
      return $facts;
    }
    $marker = $this->placementNonSpatialReason($objective, 'objective');
    if ($marker === NULL && $task !== []) {
      $marker = $this->placementNonSpatialReason($task, 'task');
    }
    if ($marker === NULL && $task !== []) {
      $task_scene = trim((string) ($task['scene_id'] ?? ''));
      if (isset($context['scenes'][$task_scene])) {
        $marker = $this->placementNonSpatialReason($context['scenes'][$task_scene], 'scene');
      }
      $task_chapter = trim((string) ($task['chapter_id'] ?? ''));
      if ($marker === NULL && isset($context['chapters'][$task_chapter])) {
        $marker = $this->placementNonSpatialReason($context['chapters'][$task_chapter], 'chapter');
      }
    }
    if ($marker !== NULL) {
      $facts['state'] = 'na';
      $facts['detail'] = $marker . ' Excluded from placement completion.';
      $facts['resolution'] = NULL;
      return $facts;
    }
    if ($canonical_unavailable) {
      $facts['state'] = 'na';
      $facts['detail'] = sprintf('Objective "%s" placement waits for its canonical contract to resolve.', $objective_id);
      $facts['resolution'] = NULL;
      return $facts;
    }
    if (!$context['modeled']) {
      $prompt = sprintf(
        "Objective '%s' cannot resolve placement because this storyline authors no rooms, districts, or target placement. Mark its task non-spatial with \"spatial\": false, or author the scene and target placement.",
        $objective_id,
      );
      $facts['state'] = 'warn';
      $facts['creative_prompt'] = $prompt;
      $facts['detail'] = $prompt;
      return $facts;
    }
    if ($objective_id !== '' && isset($visited[$objective_id])) {
      $facts['state'] = 'fail';
      $facts['resolution'] = 'automated';
      $facts['detail'] = sprintf("Objective '%s' is part of a composite placement cycle.", $objective_id);
      $facts['issues'][] = ['code' => 'storyline_objective_placement_invalid', 'message' => $facts['detail']];
      return $facts;
    }
    if ($objective_id !== '') {
      $visited[$objective_id] = TRUE;
    }
    $canonical = $objective_type;
    $required_fields = [];
    if (isset($this->objectiveTypes) && $this->objectiveTypes !== NULL) {
      try {
        $definition = $this->objectiveTypes->getObjectiveTypeDefinition($objective_type);
        if (is_array($definition)) {
          $canonical = strtolower(trim((string) ($definition['type'] ?? $objective_type)));
          $contract = is_array($definition['object_contract'] ?? NULL) ? $definition['object_contract'] : [];
          $required_fields = is_array($contract['required_fields'] ?? NULL)
            ? $contract['required_fields']
            : (is_array($definition['required_fields'] ?? NULL) ? $definition['required_fields'] : []);
        }
      }
      catch (\Throwable) {
      }
    }
    $issues = [];
    if ($task_id === '' || $task === []) {
      $issues[] = sprintf("Objective '%s' has no authored task binding.", $objective_id);
      $facts['state'] = 'fail';
      $facts['resolution'] = 'automated';
      $facts['detail'] = $issues[0];
      $facts['issues'][] = ['code' => 'storyline_objective_placement_invalid', 'message' => $issues[0]];
      return $facts;
    }
    $task_scene = trim((string) ($task['scene_id'] ?? ''));
    $task_chapter = trim((string) ($task['chapter_id'] ?? ''));
    if ($task_scene === '' || !isset($context['scenes'][$task_scene])) {
      $issues[] = sprintf("Objective '%s' is owned by task '%s', whose scene '%s' is not authored.", $objective_id, $task_id, $task_scene);
    }
    elseif ($context['explicit_chapters'] !== [] && ($task_chapter === '' || !isset($context['explicit_chapters'][$task_chapter]))) {
      $issues[] = sprintf("Objective '%s' is owned by task '%s', whose chapter '%s' is not authored.", $objective_id, $task_id, $task_chapter);
    }
    elseif (!($context['scene_has_location'][$task_scene] ?? FALSE)) {
      $scene_label = self::sceneDisplayName($context['scenes'][$task_scene]['title'] ?? '', $task_scene);
      $issues[] = sprintf('Scene "%s" is not linked to a district. Link it to an existing district, or create a new district for it.', $scene_label);
    }
    elseif (!($context['scene_reachable'][$task_scene] ?? FALSE)) {
      $issues[] = sprintf("Objective '%s' is owned by task '%s', whose scene '%s' is unreachable from the storyline entry.", $objective_id, $task_id, $task_scene);
    }
    if ($issues !== []) {
      $facts['state'] = 'fail';
      $facts['resolution'] = 'automated';
      $facts['detail'] = $issues[0];
      foreach ($issues as $issue) {
        $facts['issues'][] = ['code' => 'storyline_objective_placement_invalid', 'message' => $issue];
      }
      return $facts;
    }
    $evaluated = FALSE;
    $children = $objective['children'] ?? NULL;
    if ($canonical === 'composite' || $objective_type === 'composite' || is_array($children)) {
      $evaluated = TRUE;
      $child_rows = is_array($children) ? $children : [];
      if ($child_rows === []) {
        $issues[] = sprintf("Objective '%s' is composite but authors no child objectives.", $objective_id);
      }
      $child_count = 0;
      foreach ($child_rows as $child) {
        if (is_string($child)) {
          $child_objective = $objective_by_id[trim($child)] ?? NULL;
          $child_label = trim($child);
          if (!is_array($child_objective)) {
            $issues[] = sprintf("Objective '%s' references child objective '%s', which is not authored.", $objective_id, $child_label);
            continue;
          }
        }
        elseif (is_array($child)) {
          $child_objective = $child;
          $child_label = trim((string) ($child['objective_id'] ?? ('#' . $child_count)));
          if (!array_key_exists('task_id', $child_objective)) {
            $child_objective['task_id'] = $task_id;
          }
        }
        else {
          $issues[] = sprintf("Objective '%s' has a malformed composite child objective.", $objective_id);
          continue;
        }
        $child_count++;
        $child_facts = $this->objectivePlacementFacts($child_objective, $context, $objective_by_id, $tasks_by_id, FALSE, $depth + 1, $visited);
        $facts['targets'][] = [
          'family' => 'composite_child',
          'id' => $child_label,
          'state' => $child_facts['state'] ?? 'na',
          'detail' => $child_facts['detail'] ?? '',
        ];
        if (($child_facts['state'] ?? '') === 'fail') {
          $issues[] = sprintf("Composite child '%s' placement failed: %s", $child_label, (string) ($child_facts['detail'] ?? 'unresolved placement'));
        }
      }
      if ($child_count === 0 && $issues === []) {
        $issues[] = sprintf("Objective '%s' authors no evaluable composite children.", $objective_id);
      }
    }
    $item_family = $canonical === 'collect'
      || in_array($objective_type, ['collect', 'gather', 'acquire', 'retrieve', 'deliver', 'item'], TRUE)
      || in_array('item', $required_fields, TRUE)
      || trim((string) ($objective['item'] ?? '')) !== '';
    if ($item_family) {
      $evaluated = TRUE;
      $item_id = trim((string) ($objective['item'] ?? ''));
      if ($item_id === '') {
        $issues[] = sprintf("Objective '%s' has no item target.", $objective_id);
      }
      else {
        $item = $context['items'][$item_id] ?? NULL;
        $required_count = $this->placementCount($objective['required'] ?? 1);
        $required_count = $required_count === NULL || $required_count < 1 ? 1 : $required_count;
        if (!is_array($item) || !($item['exists'] ?? FALSE)) {
          $issues[] = sprintf("Objective '%s' targets item '%s', which is not instantiated in the storyline objects.", $objective_id, $item_id);
          $facts['targets'][] = ['family' => 'item', 'id' => $item_id, 'placed' => FALSE, 'required_count' => $required_count, 'placed_count' => 0];
        }
        else {
          $spatial = is_array($item['flow']['spatial'] ?? NULL) ? $item['flow']['spatial'] : [];
          $authored = (bool) ($spatial['authored'] ?? FALSE);
          $resolved = (bool) ($spatial['resolved'] ?? FALSE);
          $placed_count = ($authored && $resolved) ? ($item['supply'] ?? 1) : 0;
          $target_issue = NULL;
          if (!$authored) {
            $target_issue = sprintf("Item '%s' targeted by objective '%s' has no authored placement in a scene, room, or location.", $item_id, $objective_id);
          }
          elseif (!$resolved) {
            $target_issue = sprintf("Item '%s' targeted by objective '%s' is not placed in a reachable room or location.", $item_id, $objective_id);
          }
          if ($target_issue === NULL && $placed_count < $required_count) {
            $target_issue = sprintf(
              "Objective '%s' requires %d of item '%s' but only %d are placed.",
              $objective_id,
              $required_count,
              $item_id,
              $placed_count,
            );
          }
          if ($target_issue !== NULL) {
            $issues[] = $target_issue;
          }
          $facts['targets'][] = [
            'family' => 'item',
            'id' => $item_id,
            'authored' => $authored,
            'resolved' => $resolved,
            'placed' => $target_issue === NULL,
            'required_count' => $required_count,
            'placed_count' => $placed_count ?? 0,
          ];
        }
      }
    }
    $actor_target = trim((string) ($objective['target'] ?? ''));
    $actor_is_institution = $actor_target !== '' && isset($context['institutions'][$actor_target]);
    $actor_family = !$actor_is_institution && (
      ($actor_target !== '' && isset($context['actors'][$actor_target]))
      || in_array($canonical, ['kill', 'interact', 'investigate'], TRUE)
      || in_array($objective_type, ['kill', 'interact', 'investigate'], TRUE)
    );
    if ($actor_family) {
      $evaluated = TRUE;
      if ($actor_target === '') {
        $issues[] = sprintf("Objective '%s' has no actor target.", $objective_id);
        $facts['targets'][] = ['family' => 'actor', 'id' => '', 'placed' => FALSE];
      }
      elseif (!isset($context['actors'][$actor_target])) {
        $issues[] = sprintf("Objective '%s' targets actor '%s', which is not instantiated in the storyline objects.", $objective_id, $actor_target);
        $facts['targets'][] = ['family' => 'actor', 'id' => $actor_target, 'placed' => FALSE];
      }
      else {
        $actor = $context['actors'][$actor_target];
        $actor_location = trim((string) ($actor['location_id'] ?? ''));
        $actor_scene = trim((string) ($actor['scene_id'] ?? ''));
        $placed = FALSE;
        $reason = '';
        if ($actor_location !== '') {
          if (isset($context['rooms'][$actor_location])) {
            $placed = (bool) $context['rooms'][$actor_location]['reachable'];
            $reason = $placed ? '' : sprintf("room '%s' is not reachable", $actor_location);
          }
          elseif (isset($context['dungeon_ids'][$actor_location])) {
            $placed = TRUE;
          }
          else {
            $reason = sprintf("location '%s' is not an authored room or district", $actor_location);
          }
        }
        elseif ($actor_scene !== '') {
          $placed = isset($context['scenes'][$actor_scene])
            && ($context['scene_reachable'][$actor_scene] ?? FALSE)
            && ($context['scene_has_location'][$actor_scene] ?? FALSE);
          $reason = $placed ? '' : sprintf("scene '%s' is not a reachable, located scene", $actor_scene);
        }
        else {
          $reason = 'no location or scene is authored';
        }
        if (!$placed) {
          $issues[] = sprintf("Actor '%s' targeted by objective '%s' is not placed where the task can reach it (%s).", $actor_target, $objective_id, $reason);
        }
        $facts['targets'][] = [
          'family' => 'actor',
          'id' => $actor_target,
          'location_id' => $actor_location,
          'scene_id' => $actor_scene,
          'placed' => $placed,
        ];
      }
    }
    $location_target = $this->firstObjectiveLocationTarget($objective);
    $location_family = in_array($canonical, ['explore', 'escort'], TRUE)
      || in_array($objective_type, ['explore', 'escort'], TRUE)
      || $location_target !== '';
    if ($location_family) {
      $evaluated = TRUE;
      if ($location_target === '') {
        $issues[] = sprintf("Objective '%s' has no location target.", $objective_id);
        $facts['targets'][] = ['family' => 'location', 'id' => '', 'placed' => FALSE];
      }
      else {
        $placed = FALSE;
        $reason = '';
        if (isset($context['rooms'][$location_target])) {
          $placed = (bool) $context['rooms'][$location_target]['reachable'];
          $reason = $placed ? '' : sprintf("room '%s' is not reachable", $location_target);
        }
        elseif (isset($context['dungeon_ids'][$location_target])) {
          $placed = TRUE;
        }
        elseif (isset($context['scenes'][$location_target])) {
          $placed = ($context['scene_reachable'][$location_target] ?? FALSE)
            && ($context['scene_has_location'][$location_target] ?? FALSE);
          $reason = $placed ? '' : sprintf("scene '%s' is not a reachable, located scene", $location_target);
        }
        else {
          $reason = 'no authored room, district, or scene matches';
        }
        if (!$placed) {
          $issues[] = sprintf("Location '%s' targeted by objective '%s' is not placed where the task can reach it (%s).", $location_target, $objective_id, $reason);
        }
        $facts['targets'][] = ['family' => 'location', 'id' => $location_target, 'placed' => $placed];
      }
    }
    $institution_issues = [];
    foreach ($this->objectiveInstitutionReferences($objective, $context['institutions']) as $institution_id) {
      $evaluated = TRUE;
      $entry = $context['institutions'][$institution_id] ?? NULL;
      $seat_id = is_array($entry) ? trim((string) ($entry['seat_id'] ?? '')) : '';
      $placed = FALSE;
      $reason = '';
      if (!is_array($entry)) {
        $reason = 'institution is not authored';
      }
      elseif ($seat_id === '') {
        $reason = 'institution authors no seat placement';
      }
      else {
        $placed = isset($context['rooms'][$seat_id]) && $context['rooms'][$seat_id]['reachable'];
        if (!$placed && isset($context['dungeon_ids'][$seat_id])) {
          $placed = TRUE;
        }
        if (!$placed) {
          $reason = sprintf("seat '%s' is not a reachable room or district", $seat_id);
        }
      }
      if (!$placed) {
        $institution_issues[] = sprintf("Institution '%s' targeted by objective '%s' has no placed seat (%s).", $institution_id, $objective_id, $reason);
      }
      $facts['targets'][] = [
        'family' => 'institution',
        'id' => $institution_id,
        'seat_id' => $seat_id,
        'placed' => $placed,
      ];
    }
    if (!$evaluated) {
      $issues[] = sprintf("Objective '%s' has no resolvable spatial target placement.", $objective_id);
    }
    if ($issues !== []) {
      $facts['state'] = 'fail';
      $facts['resolution'] = 'automated';
      $facts['detail'] = $issues[0];
      foreach ($issues as $issue) {
        $facts['issues'][] = ['code' => 'storyline_objective_placement_invalid', 'message' => $issue];
      }
      return $facts;
    }
    if ($institution_issues !== []) {
      $facts['state'] = 'warn';
      $facts['resolution'] = 'automated';
      $facts['detail'] = $institution_issues[0];
      foreach ($institution_issues as $issue) {
        $facts['issues'][] = ['code' => 'storyline_objective_placement_invalid', 'message' => $issue, 'resolution' => 'automated'];
      }
      return $facts;
    }
    $facts['state'] = 'pass';
    $facts['resolution'] = NULL;
    $facts['detail'] = sprintf("Objective '%s' targets are instantiated and placed where task '%s' can reach them.", $objective_id, $task_id);
    return $facts;
  }

  /**
   * What ties one cast member to the rest of the cast in a storyline draft.
   *
   * Groups come from the actor's sheet (ancestry, class) and its authored
   * affiliations; each lists the other cast members who share it. Personal
   * ties are the authored actor relationships, in both directions.
   *
   * @return array{storyline: string, groups: array<int, array{kind: string, name: string, through: string, shared_with: string[]}>, ties: array<int, array<string, string>>, missing: string[]}|null
   *   NULL when the draft has no such cast member.
   */
  public function actorStoryTies(string $draft_id, string $actor_id): ?array {
    $payload = $this->getDraftForViewing($draft_id)['payload'];
    $cast = array_values(array_filter((array) ($payload['objects']['actors']['generation_specs'] ?? []), 'is_array'));
    $names = [];
    foreach ($cast as $member) {
      $names[(string) ($member['actor_id'] ?? '')] = trim((string) ($member['display_name'] ?? '')) ?: (string) ($member['actor_id'] ?? '');
    }
    if (!isset($names[$actor_id])) {
      return NULL;
    }
    $institutions = array_column(array_filter((array) ($payload['objects']['institutions'] ?? []), 'is_array'), NULL, 'institution_id');
    $groups_of = static function (array $member) use ($institutions): array {
      $groups = [];
      foreach (['ancestry' => 'Ancestry', 'class' => 'Class'] as $field => $kind) {
        $value = trim((string) ($member[$field] ?? ''));
        if ($value !== '') {
          $groups[$kind . ':' . mb_strtolower($value)] = ['kind' => $kind, 'name' => ucwords(str_replace(['_', '-'], ' ', $value))];
        }
      }
      if (trim((string) ($member['alignment'] ?? '')) !== '') {
        foreach (InstitutionNormalizationService::alignmentInstitutionNames((string) $member['alignment']) as $name) {
          $groups['Alignment:' . $name] = ['kind' => 'Alignment', 'name' => $name];
        }
      }
      foreach (array_filter((array) ($member['affiliations'] ?? []), 'is_array') as $affiliation) {
        $direct = (string) ($affiliation['institution_id'] ?? '');
        if (!isset($institutions[$direct])) {
          continue;
        }
        // The tie itself, then, for one who belongs, every institution above.
        $chain = [$direct];
        while (self::belongs($affiliation) && ($parent = trim((string) ($institutions[end($chain)]['parent_institution_id'] ?? ''))) !== '' && isset($institutions[$parent]) && !in_array($parent, $chain, TRUE)) {
          $chain[] = $parent;
        }
        foreach ($chain as $position => $institution_id) {
          $institution = $institutions[$institution_id];
          $groups['institution:' . $institution_id] ??= [
            'kind' => InstitutionNormalizationService::AUTHORABLE_DOMAINS[(string) $institution['domain']],
            'name' => trim((string) $institution['name']),
            'through' => $position === 0 ? '' : trim((string) $institutions[$direct]['name']),
          ];
          if ($position === 0) {
            $groups['institution:' . $institution_id]['through'] = '';
          }
        }
      }
      return $groups;
    };
    $groups = [];
    foreach ($cast as $member) {
      $member_id = (string) ($member['actor_id'] ?? '');
      foreach ($groups_of($member) as $key => $group) {
        $groups[$key] ??= $group + ['members' => []];
        $groups[$key]['members'][$member_id] = $names[$member_id];
      }
    }
    $mine = [];
    $mine_groups = [];
    foreach ($cast as $member) {
      if ((string) ($member['actor_id'] ?? '') === $actor_id) {
        $mine_groups = $groups_of($member);
      }
    }
    foreach ($groups as $key => $group) {
      if (isset($group['members'][$actor_id])) {
        $mine[] = [
          'kind' => $group['kind'],
          'name' => $group['name'],
          // Set when the actor belongs by inheritance from a part.
          'through' => (string) ($mine_groups[$key]['through'] ?? ''),
          'shared_with' => array_values(array_diff_key($group['members'], [$actor_id => TRUE])),
        ];
      }
    }
    $ties = [];
    foreach ((array) ($payload['objects']['actors']['relationships'] ?? []) as $relationship) {
      $source = (string) ($relationship['source_actor_id'] ?? '');
      $target = (string) ($relationship['target_actor_id'] ?? '');
      if ($source !== $actor_id && $target !== $actor_id) {
        continue;
      }
      $outgoing = $source === $actor_id;
      $other = $outgoing ? $target : $source;
      $ties[] = [
        'direction' => $outgoing ? 'toward' : 'from',
        'other_actor_id' => $other,
        'other_name' => $names[$other] ?? $other,
        'attitude' => (string) ($relationship['attitude'] ?? ''),
        'bond' => trim((string) ($relationship['bond'] ?? '')),
        'notes' => trim((string) ($relationship['notes'] ?? '')),
      ];
    }
    // The actor's own standing in each institution it is tied to.
    foreach ($cast as $member) {
      if ((string) ($member['actor_id'] ?? '') !== $actor_id) {
        continue;
      }
      foreach (array_filter((array) ($member['affiliations'] ?? []), 'is_array') as $affiliation) {
        $institution = $institutions[(string) ($affiliation['institution_id'] ?? '')] ?? NULL;
        $standing = (string) ($affiliation['standing'] ?? 'member');
        foreach ($mine as $position => $group) {
          if ($institution !== NULL && $group['name'] === trim((string) $institution['name']) && $standing !== 'member') {
            $mine[$position]['name'] .= ' (' . $standing . ')';
          }
        }
      }
    }
    // Memberships held on the actor's library character, and what is missing.
    $missing = [];
    foreach ($cast as $member) {
      if ((string) ($member['actor_id'] ?? '') !== $actor_id) {
        continue;
      }
      $memberships = $this->castMemberships($member, $institutions);
      $shown = array_column($mine, 'name');
      foreach ($memberships as $membership) {
        if ($membership['source'] === 'library' && !in_array($membership['name'], $shown, TRUE)
          && !in_array($membership['name'] . ' (leader)', $shown, TRUE)) {
          $mine[] = [
            'kind' => InstitutionNormalizationService::AUTHORABLE_DOMAINS[$membership['domain']],
            'name' => $membership['name'],
            'through' => $membership['through'],
            'shared_with' => [],
          ];
        }
      }
      if (InstitutionLibraryService::isSocialActor($member)) {
        foreach (InstitutionLibraryService::criticalTieGaps($member, array_column($memberships, 'domain')) as $gap) {
          $missing[] = InstitutionLibraryService::CRITICAL_TIES[$gap];
        }
      }
    }
    return ['storyline' => trim((string) ($payload['title'] ?? '')), 'groups' => $mine, 'ties' => $ties, 'missing' => $missing];
  }

  /**
   * Institutions whose leader or seat does not hold in this storyline.
   */
  private static function institutionFindings(array $payload): array {
    $cast = array_column(array_filter((array) ($payload['objects']['actors']['generation_specs'] ?? []), 'is_array'), NULL, 'actor_id');
    $places = array_fill_keys(array_merge(
      array_column(array_filter((array) ($payload['objects']['rooms']['generation_specs'] ?? []), 'is_array'), 'room_id'),
      array_column(array_filter((array) ($payload['objects']['dungeons']['generation_specs'] ?? []), 'is_array'), 'dungeon_id'),
    ), TRUE);
    $findings = [];
    foreach (array_filter((array) ($payload['objects']['institutions'] ?? []), 'is_array') as $institution) {
      $id = (string) $institution['institution_id'];
      $name = trim((string) $institution['name']);
      $finding = static fn(string $code, string $message): array => ['severity' => 'warning', 'code' => $code, 'institution_id' => $id, 'display_name' => $name, 'message' => $message];
      $leader = trim((string) ($institution['leader_actor_id'] ?? ''));
      if ($leader === '') {
        $findings[] = $finding('institution_leader_missing', sprintf('Institution %s has no leader reference.', $name));
      }
      elseif (!isset($cast[$leader])) {
        $findings[] = $finding('institution_leader_unknown', sprintf("Institution '%s' is led by '%s', who is not in this storyline's cast. Name a cast member or clear the leader.", $name, $leader));
      }
      else {
        $ties = array_column(array_filter((array) ($cast[$leader]['affiliations'] ?? []), 'is_array'), NULL, 'institution_id');
        if (!isset($ties[$id]) || !self::belongs($ties[$id])) {
          $findings[] = $finding('institution_leader_not_member', sprintf("Institution '%s' is led by '%s', who does not belong to it. Give that cast member an affiliation to it with standing leader.", $name, trim((string) ($cast[$leader]['display_name'] ?? '')) ?: $leader));
        }
      }
      $seat = trim((string) ($institution['seat_id'] ?? ''));
      if ($seat === '') {
        $findings[] = $finding('institution_seat_missing', sprintf('Institution %s has no seat reference.', $name));
      }
      elseif (!isset($places[$seat])) {
        $findings[] = $finding('institution_seat_unknown', sprintf("Institution '%s' is based at '%s', which is not a district or placed room of this storyline. Set its seat to one that is, or clear it.", $name, $seat));
      }
    }
    return $findings;
  }

  /**
   * Warns when cast members have nothing that ties them to anyone.
   *
   * Ancestry and class come from the sheet. Clan, family, settlement and
   * the like are authored as affiliations, and how one cast member regards
   * another as a relationship; without them nothing is recorded when the
   * story is played.
   *
   * @return string[]
   */
  private function actorTieWarnings(array $payload): array {
    $cast = array_values(array_filter((array) ($payload['objects']['actors']['generation_specs'] ?? []), 'is_array'));
    if (count($cast) < 2) {
      return [];
    }

    $related = [];
    foreach ((array) ($payload['objects']['actors']['relationships'] ?? []) as $relationship) {
      $related[(string) ($relationship['source_actor_id'] ?? '')] = TRUE;
      $related[(string) ($relationship['target_actor_id'] ?? '')] = TRUE;
    }
    $no_affiliation = [];
    $no_relationship = [];
    $lacking = [];
    $draft_institutions = array_column(array_filter((array) ($payload['objects']['institutions'] ?? []), 'is_array'), NULL, 'institution_id');
    foreach ($cast as $member) {
      $name = trim((string) ($member['display_name'] ?? '')) ?: (string) ($member['actor_id'] ?? '');
      $memberships = $this->castMemberships($member, $draft_institutions);
      // The critical ties of a person; a creature stat block has none.
      if (InstitutionLibraryService::isSocialActor($member)) {
        foreach (InstitutionLibraryService::criticalTieGaps($member, array_column($memberships, 'domain')) as $gap) {
          $lacking[$gap][] = $name;
        }
      }
      if ($memberships === [] && array_filter((array) ($member['affiliations'] ?? []), 'is_array') === []) {
        $no_affiliation[] = $name;
      }
      $creature_with_place = strtolower(trim((string) ($member['role'] ?? ''))) === 'creature'
        && in_array('place', array_column($memberships, 'domain'), TRUE);
      if (!$creature_with_place && !isset($related[(string) ($member['actor_id'] ?? '')])) {
        $no_relationship[] = $name;
      }
    }
    $list = static fn(array $names): string => implode(', ', array_slice($names, 0, 8)) . (count($names) > 8 ? sprintf(' and %d more', count($names) - 8) : '');
    $warnings = [];
    $fixes = [
      'ancestry' => 'It comes from the character sheet; rebuild the sheet.',
      'class' => 'It comes from the character sheet; rebuild the sheet.',
      'alignment' => 'Give each one its alignment (LG, NG, CG, LN, N, CN, LE, NE or CE); without one the actor counts as Neutral.',
      'home' => 'Tie each one to its kin (clan, house, family) or to the place it lives; a state then follows from the place.',
    ];
    foreach (InstitutionLibraryService::CRITICAL_TIES as $gap => $label) {
      if (!empty($lacking[$gap])) {
        $warnings[] = sprintf('%d of %d cast members lack %s: %s. %s', count($lacking[$gap]), count($cast), $label, $list($lacking[$gap]), $fixes[$gap]);
      }
    }
    if ($no_affiliation !== []) {
      $warnings[] = sprintf(
        '%d of %d cast members are tied to no institution: %s. Define the story\'s institutions (clan, family, settlement, faction and the like) and give each cast member its affiliations.',
        count($no_affiliation), count($cast), $list($no_affiliation),
      );
    }
    $by_id = array_column(array_filter((array) ($payload['objects']['institutions'] ?? []), 'is_array'), NULL, 'institution_id');
    $with_members = [];
    foreach ($cast as $member) {
      foreach (array_filter((array) ($member['affiliations'] ?? []), 'is_array') as $affiliation) {
        $with_members[(string) ($affiliation['institution_id'] ?? '')] = TRUE;
      }
      // A member of a part is a member of the whole.
      foreach (self::institutionsBelongedTo($member, $by_id) as $institution_id) {
        $with_members[$institution_id] = TRUE;
      }
    }
    $empty = [];
    foreach (array_filter((array) ($payload['objects']['institutions'] ?? []), 'is_array') as $institution) {
      if (!isset($with_members[(string) $institution['institution_id']])) {
        $empty[] = trim((string) $institution['name']);
      }
    }
    if ($empty !== []) {
      $warnings[] = sprintf('%d institution(s) have no cast member tied to them: %s. An institution without members is not created in play.', count($empty), $list($empty));
    }
    if ($no_relationship !== []) {
      $warnings[] = sprintf(
        '%d of %d cast members have no relationship with any other cast member: %s. Record how each regards the cast members it is tied to (spouse, parent, rival, serves).',
        count($no_relationship), count($cast), $list($no_relationship),
      );
    }
    return $warnings;
  }

  /**
   * Structured home-tie finding for the Storyline GM resolver.
   */
  private function actorHomeFindings(array $payload): array {
    $cast = array_values(array_filter((array) ($payload['objects']['actors']['generation_specs'] ?? []), 'is_array'));
    $institutions = array_column(
      array_filter((array) ($payload['objects']['institutions'] ?? []), 'is_array'),
      NULL,
      'institution_id',
    );
    $lacking = [];
    foreach ($cast as $member) {
      if (!InstitutionLibraryService::isSocialActor($member)) {
        continue;
      }
      $placed_home = trim((string) (
        $member['storyline_location_h3']
        ?? $member['location_id']
        ?? ''
      )) !== '';
      if ($placed_home) {
        continue;
      }
      $domains = array_column($this->castMemberships($member, $institutions), 'domain');
      if (!in_array('home', InstitutionLibraryService::criticalTieGaps($member, $domains), TRUE)) {
        continue;
      }
      $actor_id = trim((string) ($member['actor_id'] ?? ''));
      if ($actor_id !== '') {
        $lacking[] = [
          'actor_id' => $actor_id,
          'display_name' => trim((string) ($member['display_name'] ?? $actor_id)),
        ];
      }
    }
    if ($lacking === []) {
      return [];
    }
    return [[
      'severity' => 'warning',
      'code' => 'actor_home_missing',
      'message' => sprintf(
        '%d of %d cast members lack a home: a kin group or a place: %s. Tie each one to its kin (clan, house, family) or to the place it lives; a state then follows from the place.',
        count($lacking),
        count($cast),
        implode(', ', array_column($lacking, 'display_name')),
      ),
      'entity_type' => 'storyline_actor_home',
      'entity_ids' => array_column($lacking, 'actor_id'),
      'actors' => $lacking,
      'route' => 'draft_operation',
    ]];
  }

  /**
   * Warns when the story's quest giver was invented for it.
   *
   * @return string[]
   */
  private function questGiverWarnings(array $draft): array {
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $entry = trim((string) ($payload['entry_actor_id'] ?? ''));
    if ($entry === '' || isset($this->libraryCharactersOlderThanDraft($draft)[$entry])) {
      return [];
    }
    foreach ((array) ($payload['objects']['actors']['generation_specs'] ?? []) as $spec) {
      if (is_array($spec) && trim((string) ($spec['actor_id'] ?? '')) === $entry) {
        return [sprintf(
          "The story's quest giver, '%s', is a character new to this story. The library has %d characters who give quests; search it before keeping a new one.",
          trim((string) ($spec['display_name'] ?? '')) ?: $entry,
          $this->findLibraryCharacters('', TRUE, 1)['total'],
        )];
      }
    }
    return [];
  }

  /**
   * How far the cast is tied to the storyline's institutions.
   *
   * A cast member is tied by any affiliation, whatever its standing. One that
   * was in the library before the draft is not new to the story and need not
   * be tied.
   *
   * @return array{stances: int, cast_tied: int, new_cast: int, new_cast_untied: int, institutions_without_members: int}
   */
  private function institutionTieStatus(array $draft): array {
    $objects = (array) ($draft['payload']['objects'] ?? []);
    $from_library = $this->libraryCharactersOlderThanDraft($draft);
    $status = ['stances' => 0, 'cast_tied' => 0, 'new_cast' => 0, 'new_cast_untied' => 0, 'institutions_without_members' => 0];
    $with_members = [];
    foreach (array_filter((array) ($objects['actors']['generation_specs'] ?? []), 'is_array') as $member) {
      $affiliations = array_filter((array) ($member['affiliations'] ?? []), 'is_array');
      foreach ($affiliations as $affiliation) {
        $with_members[(string) ($affiliation['institution_id'] ?? '')] = TRUE;
      }
      $new = !isset($from_library[trim((string) ($member['actor_id'] ?? ''))]);
      $status['cast_tied'] += $affiliations === [] ? 0 : 1;
      $status['new_cast'] += $new ? 1 : 0;
      $status['new_cast_untied'] += $new && $affiliations === [] ? 1 : 0;
    }
    foreach (array_filter((array) ($objects['institutions'] ?? []), 'is_array') as $institution) {
      $status['stances'] += count(array_filter((array) ($institution['stances'] ?? []), 'is_array'));
      $status['institutions_without_members'] += isset($with_members[(string) ($institution['institution_id'] ?? '')]) ? 0 : 1;
    }
    return $status;
  }

  /**
   * Projects canonical identity evidence for one authored institution.
   *
   * @param array<string, mixed> $entry
   * @param array<string, true> $draft_institution_ids
   *
   * @return array<string, mixed>
   */
  private function institutionCanonicalCheck(array $entry, array $draft_institution_ids): array {
    $institution_id = trim((string) ($entry['institution_id'] ?? ''));
    $normalizer = new InstitutionNormalizationService();
    $fail = function (string $detail, array $evidence = []) use ($institution_id): array {
      return EditorDraftStatusProjection::check(
        'canon:institution:' . $institution_id,
        'canon',
        'Institution canonical identity valid',
        'warn',
        [
          'object_type' => 'institution',
          'object_id' => $institution_id,
          'detail' => $detail,
          'source' => 'institution_canonical_identity',
          'evidence' => $evidence,
          'resolution' => 'automated',
          'blocks_publish' => FALSE,
          'counts_toward_completion' => FALSE,
        ],
      );
    };
    try {
      $normalized = $normalizer->normalizeInstitutionInput([
        'domain' => (string) ($entry['domain'] ?? ''),
        'display_name' => (string) ($entry['name'] ?? ''),
      ]);
    }
    catch (\InvalidArgumentException $exception) {
      return $fail(
        'Institution domain and name do not normalize to a canonical identity.',
        ['error' => $exception->getMessage()],
      );
    }
    $expected_id = (string) $normalized['subject_id'];
    if ($institution_id === '' || $institution_id !== $expected_id) {
      return $fail(
        sprintf('Institution ID "%s" does not match canonical identity "%s".', $institution_id, $expected_id),
        ['institution_id' => $institution_id, 'expected_institution_id' => $expected_id],
      );
    }
    $normalized_domain = (string) $normalized['domain'];
    $normalized_label = (string) $normalized['normalized_label'];
    $evidence = [
      'canonical_source' => 'storyline_derived',
      'normalized_domain' => $normalized_domain,
      'normalized_label' => $normalized_label,
    ];
    $references = [];
    $parent = trim((string) ($entry['parent_institution_id'] ?? ''));
    if ($parent !== '') {
      $references[] = $parent;
    }
    foreach ((array) ($entry['stances'] ?? []) as $stance) {
      if (is_array($stance)) {
        $target = trim((string) ($stance['toward_institution_id'] ?? ''));
        if ($target !== '') {
          $references[] = $target;
        }
      }
    }
    $references = array_values(array_unique($references));
    if ($this->institutionLibrary !== NULL) {
      try {
        $row = $this->institutionLibrary->loadRow($normalized_label);
        if ($row !== NULL) {
          if (($row['status'] ?? NULL) !== InstitutionLibraryService::STATUS_NORMALIZED) {
            return $fail(
              'Institution library row is quarantined or not normalized.',
              ['canonical_source' => 'library_backed', 'library_status' => (string) ($row['status'] ?? '')],
            );
          }
          $described = $this->institutionLibrary->describeStorylineInstitutionSources([$institution_id]);
          $payload = $described['sources'][$institution_id]['snapshot']['source'] ?? NULL;
          if (!is_array($payload)
            || ($payload['librarySubjectId'] ?? NULL) !== $institution_id
            || ($payload['canonicalSlug'] ?? NULL) !== $normalized_label
            || ($payload['domain'] ?? NULL) !== $normalized_domain
            || $normalizer->normalizeToken((string) ($payload['canonicalLabel'] ?? '')) !== $normalized_label) {
            return $fail(
              'Institution library row identity is inconsistent with the authored institution.',
              ['canonical_source' => 'library_backed'],
            );
          }
          $request_source = (string) ($payload['requestContext']['request_source'] ?? '');
          $evidence['canonical_source'] = $request_source === 'storyline_authoring'
            ? 'storyline_derived'
            : 'library_backed';
          $evidence['library_status'] = (string) ($row['status'] ?? '');
        }
      }
      catch (\Throwable $exception) {
        return $fail(
          'Institution library row is unavailable, quarantined, or inconsistent.',
          ['canonical_source' => 'library_backed', 'error' => $exception->getMessage()],
        );
      }
      foreach ($references as $reference) {
        if ($reference === $institution_id || isset($draft_institution_ids[$reference])) {
          continue;
        }
        try {
          $payload = $this->institutionLibrary->loadByReference($reference);
          if ($payload === NULL) {
            return $fail(
              sprintf('Referenced library institution "%s" was not found.', $reference),
              ['reference' => $reference],
            );
          }
          $described = $this->institutionLibrary->describeStorylineInstitutionSources([$reference]);
          $source_payload = $described['sources'][$reference]['snapshot']['source'] ?? $payload;
          $ref_normalized = $normalizer->normalizeInstitutionInput([
            'domain' => (string) ($source_payload['domain'] ?? ''),
            'display_name' => (string) ($source_payload['canonicalLabel'] ?? ''),
          ]);
          if (($source_payload['librarySubjectId'] ?? NULL) !== $reference
            || ($source_payload['canonicalSlug'] ?? NULL) !== $ref_normalized['normalized_label']
            || $ref_normalized['subject_id'] !== $reference
            || ($source_payload['domain'] ?? NULL) !== $ref_normalized['domain']) {
            return $fail(
              sprintf('Referenced library institution "%s" has inconsistent canonical identity.', $reference),
              ['reference' => $reference],
            );
          }
        }
        catch (\Throwable $exception) {
          return $fail(
            sprintf('Referenced library institution "%s" is unavailable or quarantined.', $reference),
            ['reference' => $reference, 'error' => $exception->getMessage()],
          );
        }
      }
    }
    else {
      foreach ($references as $reference) {
        if ($reference === $institution_id || isset($draft_institution_ids[$reference])) {
          continue;
        }
        return $fail(
          sprintf('Referenced library institution "%s" cannot be resolved without the institution library.', $reference),
          ['reference' => $reference],
        );
      }
    }
    return EditorDraftStatusProjection::check(
      'canon:institution:' . $institution_id,
      'canon',
      'Institution canonical identity valid',
      'pass',
      [
        'object_type' => 'institution',
        'object_id' => $institution_id,
        'detail' => $evidence['canonical_source'] === 'library_backed'
          ? sprintf('Canonical identity matches library-backed institution "%s".', $institution_id)
          : sprintf('Canonical identity is storyline-derived as "%s".', $institution_id),
        'source' => 'institution_canonical_identity',
        'evidence' => $evidence,
        'resolution' => 'automated',
      ],
    );
  }

  /**
   * Projects canonical definition, recorded source, and sheet provenance for an actor.
   *
   * @param array<string, mixed> $spec
   *
   * @return array<string, mixed>
   */
  private function actorCanonicalCheck(array $spec): array {
    $actor_id = trim((string) ($spec['actor_id'] ?? ''));
    $character_id = (int) ($spec['character_id'] ?? 0);
    $fail = function (string $detail, array $evidence = []) use ($actor_id): array {
      return EditorDraftStatusProjection::check(
        'canon:actor:' . $actor_id,
        'canon',
        'Actor canonical definition valid',
        'fail',
        [
          'object_type' => 'actor',
          'object_id' => $actor_id,
          'detail' => $detail,
          'source' => 'actor_canonical_definition',
          'evidence' => $evidence,
          'resolution' => 'automated',
          'blocks_publish' => TRUE,
        ],
      );
    };
    $pending = function (string $detail, array $evidence = []) use ($actor_id): array {
      return EditorDraftStatusProjection::check(
        'canon:actor:' . $actor_id,
        'canon',
        'Actor canonical definition valid',
        'warn',
        [
          'object_type' => 'actor',
          'object_id' => $actor_id,
          'detail' => $detail,
          'source' => 'actor_canonical_definition',
          'evidence' => $evidence,
          'resolution' => 'automated',
        ],
      );
    };
    if ($actor_id === '') {
      return $fail('Actor has no canonical actor ID.', ['canonical_source' => 'draft_local']);
    }
    if ($this->definitions === NULL) {
      return $pending(
        sprintf('Actor "%s" is draft-local and not yet canonicalized.', $actor_id),
        ['canonical_source' => 'draft_local'],
      );
    }
    try {
      if ($this->definitions->isQuarantined('actor', $actor_id)) {
        return $fail(
          sprintf('Canonical actor "%s" is quarantined.', $actor_id),
          ['canonical_source' => 'library_backed', 'quarantined' => TRUE],
        );
      }
      if ($this->actorMirror === NULL) {
        return $pending(
          sprintf('Actor "%s" is draft-local and not yet canonicalized.', $actor_id),
          ['canonical_source' => 'draft_local'],
        );
      }
      $row = $this->actorMirror->libraryRow($actor_id);
      if ($row === NULL) {
        return $pending(
          sprintf('Actor "%s" is draft-local and not yet canonicalized.', $actor_id),
          ['canonical_source' => 'draft_local'],
        );
      }
      $library_character_id = (int) ($row['id'] ?? 0);
      if ($character_id > 0 && $library_character_id !== $character_id) {
        return $fail(
          sprintf(
            'Canonical actor "%s" sheet attachment provenance links character %d but the library row is %d.',
            $actor_id,
            $character_id,
            $library_character_id,
          ),
          [
            'canonical_source' => 'library_backed',
            'character_id' => $character_id,
            'library_character_id' => $library_character_id,
          ],
        );
      }
      $record = NULL;
      foreach ($this->actorMirror->definitionRecords($actor_id) as $candidate) {
        if (is_array($candidate) && (string) ($candidate['actor_id'] ?? '') === $actor_id) {
          $record = $candidate;
          break;
        }
      }
      if ($record === NULL) {
        return $fail(
          sprintf('Canonical actor "%s" has no library definition record.', $actor_id),
          ['canonical_source' => 'library_backed', 'error' => 'actor_definition_record_missing'],
        );
      }
      $current_version = $this->definitions->currentVersion('actor', $actor_id);
      if ($current_version === NULL) {
        return $fail(
          sprintf('Canonical actor "%s" has no current canonical definition version.', $actor_id),
          ['canonical_source' => 'library_backed', 'error' => 'definition_not_found'],
        );
      }
      $record_version = (string) ($record['version'] ?? '');
      if ($record_version !== (string) $current_version) {
        return $fail(
          sprintf(
            'Canonical actor "%s" library definition version "%s" does not match current version "%s".',
            $actor_id,
            $record_version,
            (string) $current_version,
          ),
          [
            'canonical_source' => 'library_backed',
            'library_version' => $record_version,
            'current_version' => (string) $current_version,
          ],
        );
      }
      $lifecycle = $this->definitions->definitionLifecycle('actor', $actor_id);
      if (($lifecycle['status'] ?? '') === 'retired') {
        return $fail(
          sprintf('Canonical actor "%s" is retired and cannot be published.', $actor_id),
          [
            'canonical_source' => 'library_backed',
            'lifecycle_status' => 'retired',
            'canonical_version' => (string) $current_version,
          ],
        );
      }
      $candidate = $this->definitions->describeStorylineActorDefinition($actor_id);
      $snapshot_hash = (string) ($candidate['snapshot_hash'] ?? '');
      if ($snapshot_hash === '') {
        return $fail(
          sprintf('Canonical actor "%s" has no current source snapshot hash.', $actor_id),
          ['canonical_source' => 'library_backed', 'error' => 'storyline_actor_definition_source_invalid:' . $actor_id],
        );
      }
      try {
        $recorded = $this->definitions->describeRecordedStorylineActorDefinition($actor_id, $snapshot_hash);
      }
      catch (\Throwable $exception) {
        if (!str_contains($exception->getMessage(), 'history_missing')) {
          throw $exception;
        }
        $this->definitions->recordCurrentStorylineActorDefinition($actor_id, $snapshot_hash);
        $recorded = $this->definitions->describeRecordedStorylineActorDefinition($actor_id, $snapshot_hash);
      }
      if ((string) ($recorded['snapshot_hash'] ?? '') !== $snapshot_hash
        || ($recorded['snapshot'] ?? NULL) !== ($candidate['snapshot'] ?? NULL)) {
        return $fail(
          sprintf('Canonical actor "%s" recorded source hash does not match its current definition.', $actor_id),
          [
            'canonical_source' => 'library_backed',
            'current_snapshot_hash' => $snapshot_hash,
            'recorded_snapshot_hash' => (string) ($recorded['snapshot_hash'] ?? ''),
          ],
        );
      }
      $evidence = [
        'canonical_source' => 'library_backed',
        'canonical_version' => (string) $current_version,
        'lifecycle_status' => (string) ($lifecycle['status'] ?? 'active'),
        'snapshot_hash' => $snapshot_hash,
        'library_character_id' => $library_character_id,
        'character_id' => $character_id,
        'library_revision' => (int) ($row['version'] ?? 0),
      ];
      return EditorDraftStatusProjection::check(
        'canon:actor:' . $actor_id,
        'canon',
        'Actor canonical definition valid',
        'pass',
        [
          'object_type' => 'actor',
          'object_id' => $actor_id,
          'detail' => sprintf(
            'Canonical actor "%s" definition, recorded source, and sheet provenance resolve.',
            $actor_id,
          ),
          'source' => 'actor_canonical_definition',
          'evidence' => $evidence,
          'resolution' => 'automated',
        ],
      );
    }
    catch (\Throwable $exception) {
      $message = $exception->getMessage();
      if (str_contains($message, 'definition_quarantined')) {
        return $fail(
          sprintf('Canonical actor "%s" is quarantined.', $actor_id),
          ['canonical_source' => 'library_backed', 'error' => $message],
        );
      }
      if (str_contains($message, 'definition_retired')) {
        return $fail(
          sprintf('Canonical actor "%s" is retired and cannot be published.', $actor_id),
          ['canonical_source' => 'library_backed', 'error' => $message],
        );
      }
      if (str_contains($message, 'history_missing')
        || str_contains($message, 'history_invalid')
        || str_contains($message, 'revision_conflict')
        || str_contains($message, 'source_invalid')) {
        return $fail(
          sprintf('Canonical actor "%s" recorded source does not match its current definition hash.', $actor_id),
          ['canonical_source' => 'library_backed', 'error' => $message],
        );
      }
      if (str_contains($message, 'actor_definition_row_invalid')
        || str_contains($message, 'sheet_identity_conflict')
        || str_contains($message, 'sheet_not_owned_library')) {
        return $fail(
          sprintf('Canonical actor "%s" has invalid sheet attachment provenance.', $actor_id),
          ['canonical_source' => 'library_backed', 'error' => $message],
        );
      }
      return $fail(
        sprintf('Canonical actor "%s" definition is unavailable or invalid.', $actor_id),
        ['canonical_source' => 'library_backed', 'error' => $message],
      );
    }
  }

  /**
   * Projects QuestStructureValidator findings into one canonical check.
   */
  private function structureCanonicalCheck(
    string $check_id,
    string $object_type,
    string $object_id,
    string $label,
    array $findings,
    string $pass_detail,
    string $source = 'quest_structure_validator',
  ): array {
    $entries = [];
    foreach ($findings as $finding) {
      if (!is_array($finding)) {
        continue;
      }
      $entries[] = [
        'code' => (string) ($finding['code'] ?? ''),
        'severity' => strtolower((string) ($finding['severity'] ?? 'error')) === 'warning' ? 'warning' : 'error',
        'path' => (string) ($finding['path'] ?? ''),
        'message' => (string) ($finding['message'] ?? ''),
      ];
    }
    $errors = array_values(array_filter($entries, static fn(array $entry): bool => $entry['severity'] === 'error'));
    $warnings = array_values(array_filter($entries, static fn(array $entry): bool => $entry['severity'] !== 'error'));
    $evidence = [
      'findings' => $entries,
      'finding_codes' => array_values(array_unique(array_filter(array_map(static fn(array $entry): string => $entry['code'], $entries)))),
    ];
    if ($errors !== []) {
      $primary = $errors[0];
      return EditorDraftStatusProjection::check($check_id, 'canon', $label, 'fail', [
        'object_type' => $object_type,
        'object_id' => $object_id,
        'detail' => $primary['message'] !== '' ? $primary['message'] : sprintf('Canonical %s contract is invalid.', $object_type),
        'source' => $source,
        'evidence' => $evidence,
        'finding_code' => $primary['code'] !== '' ? $primary['code'] : NULL,
        'resolution' => 'automated',
        'blocks_publish' => TRUE,
      ]);
    }
    if ($warnings !== []) {
      $primary = $warnings[0];
      return EditorDraftStatusProjection::check($check_id, 'canon', $label, 'warn', [
        'object_type' => $object_type,
        'object_id' => $object_id,
        'detail' => $primary['message'] !== '' ? $primary['message'] : sprintf('Canonical %s contract has unresolved warnings.', $object_type),
        'source' => $source,
        'evidence' => $evidence,
        'finding_code' => $primary['code'] !== '' ? $primary['code'] : NULL,
        'resolution' => 'automated',
      ]);
    }
    return EditorDraftStatusProjection::check($check_id, 'canon', $label, 'pass', [
      'object_type' => $object_type,
      'object_id' => $object_id,
      'detail' => $pass_detail,
      'source' => $source,
      'evidence' => ['findings' => [], 'finding_codes' => []],
      'resolution' => 'automated',
    ]);
  }

  /**
   * Canonical lifecycle check for one referenced canonical target.
   */
  private function canonicalTargetCheck(
    string $check_id,
    string $object_type,
    string $object_id,
    string $family,
    string $target_id,
    string $source,
  ): array {
    $label = sprintf('%s target "%s" canonical definition valid', ucfirst($object_type), $target_id);
    $draftLocal = static fn(string $detail, string $reason): array => EditorDraftStatusProjection::check($check_id, 'canon', $label, 'warn', [
      'object_type' => $object_type,
      'object_id' => $object_id,
      'detail' => $detail,
      'source' => $source,
      'evidence' => [
        'canonical_source' => 'draft_local',
        'family' => $family,
        'definition_id' => $target_id,
        'reason' => $reason,
      ],
      'resolution' => 'automated',
    ]);
    $fail = static fn(string $detail, string $code, array $evidence = []): array => EditorDraftStatusProjection::check($check_id, 'canon', $label, 'fail', [
      'object_type' => $object_type,
      'object_id' => $object_id,
      'detail' => $detail,
      'source' => $source,
      'evidence' => $evidence + [
        'canonical_source' => 'library_backed',
        'family' => $family,
        'definition_id' => $target_id,
      ],
      'finding_code' => $code,
      'resolution' => 'automated',
      'blocks_publish' => TRUE,
    ]);
    $pass = static fn(string $version, string $lifecycle): array => EditorDraftStatusProjection::check($check_id, 'canon', $label, 'pass', [
      'object_type' => $object_type,
      'object_id' => $object_id,
      'detail' => sprintf('%s target "%s" resolves to canonical %s definition.', ucfirst($object_type), $target_id, $family),
      'source' => $source,
      'evidence' => [
        'canonical_source' => 'library_backed',
        'family' => $family,
        'definition_id' => $target_id,
        'canonical_version' => $version,
        'lifecycle_status' => $lifecycle,
      ],
      'resolution' => 'automated',
    ]);
    if (!isset($this->definitions) || $this->definitions === NULL) {
      return $draftLocal(
        sprintf('%s target "%s" is draft-local and pending canonical publication.', ucfirst($object_type), $target_id),
        'canonical_definitions_unavailable',
      );
    }
    try {
      if ($this->definitions->isQuarantined($family, $target_id)) {
        return $fail(
          sprintf('%s target "%s" canonical %s definition is quarantined.', ucfirst($object_type), $target_id, $family),
          'definition_quarantined',
          ['error' => 'definition_quarantined:' . $family . ':' . $target_id, 'quarantined' => TRUE],
        );
      }
      $version = $this->definitions->currentVersion($family, $target_id);
      if ($version === NULL || trim((string) $version) === '') {
        return $draftLocal(
          sprintf('%s target "%s" is draft-local and pending canonical %s publication.', ucfirst($object_type), $target_id, $family),
          'definition_missing',
        );
      }
      $lifecycle = $this->definitions->definitionLifecycle($family, $target_id);
      $status = (string) ($lifecycle['status'] ?? '');
      if ($status === 'retired') {
        return $fail(
          sprintf('%s target "%s" canonical %s definition is retired.', ucfirst($object_type), $target_id, $family),
          'definition_retired',
          ['error' => 'definition_retired:' . $family . ':' . $target_id, 'lifecycle_status' => $status],
        );
      }
      if ($status !== 'active') {
        return $fail(
          sprintf('%s target "%s" canonical %s definition has invalid lifecycle status.', ucfirst($object_type), $target_id, $family),
          'definition_lifecycle_invalid',
          ['error' => 'definition_lifecycle_status_invalid:' . $family . ':' . $target_id, 'lifecycle_status' => $status],
        );
      }
      return $pass((string) $version, $status);
    }
    catch (\Throwable $exception) {
      $message = $exception->getMessage();
      if (str_starts_with($message, 'definition_quarantined')) {
        return $fail(
          sprintf('%s target "%s" canonical %s definition is quarantined.', ucfirst($object_type), $target_id, $family),
          'definition_quarantined',
          ['error' => $message, 'quarantined' => TRUE],
        );
      }
      if (str_starts_with($message, 'definition_retired')) {
        return $fail(
          sprintf('%s target "%s" canonical %s definition is retired.', ucfirst($object_type), $target_id, $family),
          'definition_retired',
          ['error' => $message],
        );
      }
      if (str_starts_with($message, 'definition_missing') || $message === 'definition_not_found') {
        return $draftLocal(
          sprintf('%s target "%s" is draft-local and pending canonical %s publication.', ucfirst($object_type), $target_id, $family),
          'definition_missing',
        );
      }
      return $fail(
        sprintf('%s target "%s" canonical %s definition is unavailable or invalid.', ucfirst($object_type), $target_id, $family),
        'definition_unavailable',
        ['error' => $message],
      );
    }
  }

  /**
   * Canonical source projected from its target checks.
   */
  private function canonicalSourceForChecks(array $checks, string $default = 'storyline_derived'): string {
    $sources = [];
    foreach ($checks as $check) {
      $source = is_array($check) ? ($check['evidence']['canonical_source'] ?? NULL) : NULL;
      if (is_string($source) && $source !== '') {
        $sources[$source] = TRUE;
      }
    }
    if (isset($sources['draft_local'])) {
      return 'draft_local';
    }
    if (isset($sources['library_backed'])) {
      return 'library_backed';
    }
    return $default;
  }

  /**
   * Whether any canonical check failed publication gating.
   */
  private function canonicalChecksContainFail(array $checks): bool {
    foreach ($checks as $check) {
      if (is_array($check) && ($check['state'] ?? '') === 'fail') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * First failed canonical check for finding details.
   */
  private function firstFailedCanonicalCheck(array $checks): ?array {
    foreach ($checks as $check) {
      if (is_array($check) && ($check['state'] ?? '') === 'fail') {
        return $check;
      }
    }
    return NULL;
  }

  /**
   * Canonical targets referenced by one objective.
   *
   * @return array<int, array{family: string, id: string}>
   */
  private function objectiveCanonicalTargets(array $objective): array {
    $type = strtolower(trim((string) ($objective['type'] ?? '')));
    $definition = [];
    if ($type !== '' && isset($this->objectiveTypes) && $this->objectiveTypes !== NULL) {
      try {
        $definition = $this->objectiveTypes->getObjectiveTypeDefinition($type);
      }
      catch (\Throwable) {
        $definition = [];
      }
    }
    $canonical = strtolower(trim((string) ($definition['type'] ?? $type)));
    $required = [];
    if (is_array($definition['object_contract']['required_fields'] ?? NULL)) {
      $required = $definition['object_contract']['required_fields'];
    }
    elseif (is_array($definition['required_fields'] ?? NULL)) {
      $required = $definition['required_fields'];
    }
    $targets = [];
    if ($canonical === 'collect' || in_array('item', $required, TRUE)) {
      $item_id = trim((string) ($objective['item'] ?? ''));
      if ($item_id !== '') {
        $targets['item:' . $item_id] = ['family' => 'item', 'id' => $item_id];
      }
    }
    if (in_array($canonical, ['kill', 'interact', 'investigate'], TRUE)) {
      $target_id = trim((string) ($objective['target'] ?? ''));
      if ($target_id !== '') {
        $targets['actor:' . $target_id] = ['family' => 'actor', 'id' => $target_id];
      }
    }
    return array_values($targets);
  }

  /**
   * Canonical targets referenced by one task's metadata.
   *
   * @return array<int, array{family: string, id: string}>
   */
  private function taskCanonicalTargets(array $task, array $process_flow): array {
    $targets = [];
    $add = static function (string $family, string $id) use (&$targets): void {
      $id = trim($id);
      if ($id !== '') {
        $targets[$family . ':' . $id] = ['family' => $family, 'id' => $id];
      }
    };
    $metadata = is_array($task['quest_metadata'] ?? NULL) ? $task['quest_metadata'] : [];
    $prerequisites = is_array($metadata['prerequisites'] ?? NULL) ? $metadata['prerequisites'] : [];
    foreach (is_array($prerequisites['items'] ?? NULL) ? $prerequisites['items'] : [] as $row) {
      if (is_array($row) && is_string($row['item_id'] ?? NULL)) {
        $add('item', $row['item_id']);
      }
    }
    $sources = [];
    if (is_array($process_flow['quest_defaults'] ?? NULL)) {
      $sources[] = $process_flow['quest_defaults'];
    }
    if ($metadata !== []) {
      $sources[] = $metadata;
    }
    $actor_refs = ['actor_id', 'actor', 'actor_ref', 'target_actor', 'target_actor_id'];
    foreach ($sources as $source) {
      $rewards = is_array($source['rewards'] ?? NULL) ? $source['rewards'] : [];
      foreach (is_array($rewards['items'] ?? NULL) ? $rewards['items'] : [] as $row) {
        if (is_array($row) && is_string($row['item_id'] ?? NULL)) {
          $add('item', $row['item_id']);
        }
      }
      $story_impact = is_array($source['story_impact'] ?? NULL) ? $source['story_impact'] : [];
      foreach ($story_impact as $rows) {
        foreach (is_array($rows) ? $rows : [] as $row) {
          if (!is_array($row)) {
            continue;
          }
          foreach ($actor_refs as $ref_key) {
            if (!array_key_exists($ref_key, $row)) {
              continue;
            }
            $values = is_array($row[$ref_key]) ? $row[$ref_key] : [$row[$ref_key]];
            foreach ($values as $value) {
              if (is_string($value)) {
                $add('actor', $value);
              }
            }
          }
          if (strtolower(trim((string) ($row['target_type'] ?? ''))) === 'actor' && is_string($row['target_id'] ?? NULL)) {
            $add('actor', $row['target_id']);
          }
        }
      }
    }
    return array_values($targets);
  }

  /**
   * Appends a deduplicated visual target for task and objective image checks.
   *
   * @param array<string, array{type: string, id: string, role: string}> $targets
   */
  private function appendImageTarget(array &$targets, string $type, string $id, string $role): void {
    $type = strtolower(trim($type));
    $id = trim($id);
    if ($type === '' || $id === '' || in_array($type, ['task', 'objective'], TRUE)) {
      return;
    }
    $key = $type . ':' . $id;
    if (!isset($targets[$key])) {
      $targets[$key] = ['type' => $type, 'id' => $id, 'role' => $role];
    }
  }

  /**
   * Resolves scene rooms and the district that owns them.
   *
   * @return array<string, array{type: string, id: string, role: string}>
   */
  private function sceneImageTargets(array $scene_ids, string $chapter_id, array $process_flow, array $room_bindings, string $primary_district_id): array {
    $targets = [];
    $scene_map = [];
    foreach ($this->sceneRowsFromFlow($process_flow) as $row) {
      if (!is_array($row)) {
        continue;
      }
      $scene_id = trim((string) ($row['scene_id'] ?? ''));
      if ($scene_id !== '' && !isset($scene_map[$scene_id])) {
        $scene_map[$scene_id] = $row;
      }
    }
    $normalized_scene_ids = [];
    foreach ($scene_ids as $scene_id) {
      $scene_id = trim((string) $scene_id);
      if ($scene_id !== '') {
        $normalized_scene_ids[$scene_id] = TRUE;
      }
    }
    $normalized_scene_ids = array_keys($normalized_scene_ids);
    $bindings_by_room = [];
    $bindings_by_scene = [];
    $bindings_by_chapter = [];
    foreach ($room_bindings as $binding) {
      if (!is_array($binding)) {
        continue;
      }
      $room_id = trim((string) ($binding['room_id'] ?? ''));
      if ($room_id !== '' && !isset($bindings_by_room[$room_id])) {
        $bindings_by_room[$room_id] = $binding;
      }
      $binding_scene_id = trim((string) ($binding['binding_scene_id'] ?? ''));
      if ($binding_scene_id !== '') {
        $bindings_by_scene[$binding_scene_id][] = $binding;
      }
      $binding_chapter_id = trim((string) ($binding['binding_chapter_id'] ?? ''));
      if ($binding_chapter_id !== '') {
        $bindings_by_chapter[$binding_chapter_id][] = $binding;
      }
    }
    $dungeon_ids = [];
    $add_scene_binding = static function (array $binding) use (&$dungeon_ids): string {
      $dungeon_id = trim((string) ($binding['binding_dungeon_id'] ?? ''));
      if ($dungeon_id !== '') {
        $dungeon_ids[$dungeon_id] = TRUE;
      }
      return $dungeon_id;
    };
    foreach ($normalized_scene_ids as $scene_id) {
      $scene = $scene_map[$scene_id] ?? NULL;
      $rooms = is_array($scene) ? $this->normalizeCsvReferences($scene['room_ids'] ?? []) : [];
      foreach ($rooms as $room_id) {
        $this->appendImageTarget($targets, 'room', $room_id, 'scene_room');
        if (isset($bindings_by_room[$room_id])) {
          $add_scene_binding($bindings_by_room[$room_id]);
        }
      }
      foreach ($bindings_by_scene[$scene_id] ?? [] as $binding) {
        $room_id = trim((string) ($binding['room_id'] ?? ''));
        if ($room_id !== '') {
          $this->appendImageTarget($targets, 'room', $room_id, 'scene_room');
        }
        $add_scene_binding($binding);
      }
    }
    $has_room_target = FALSE;
    foreach ($targets as $target) {
      if ($target['type'] === 'room') {
        $has_room_target = TRUE;
        break;
      }
    }
    $trimmed_chapter_id = trim($chapter_id);
    if (!$has_room_target && $trimmed_chapter_id !== '') {
      foreach ($bindings_by_chapter[$trimmed_chapter_id] ?? [] as $binding) {
        $binding_scene_id = trim((string) ($binding['binding_scene_id'] ?? ''));
        if ($normalized_scene_ids !== [] && $binding_scene_id !== '' && !in_array($binding_scene_id, $normalized_scene_ids, TRUE)) {
          continue;
        }
        $room_id = trim((string) ($binding['room_id'] ?? ''));
        if ($room_id !== '') {
          $this->appendImageTarget($targets, 'room', $room_id, 'scene_room');
        }
        $add_scene_binding($binding);
      }
    }
    if ($normalized_scene_ids !== [] || $trimmed_chapter_id !== '') {
      if ($dungeon_ids === [] && $primary_district_id !== '') {
        $dungeon_ids[$primary_district_id] = TRUE;
      }
      foreach (array_keys($dungeon_ids) as $dungeon_id) {
        $this->appendImageTarget($targets, 'dungeon', $dungeon_id, 'district');
      }
    }
    return $targets;
  }

  /**
   * Resolves explicit location, room, or district anchors as visual targets.
   *
   * @param array<string, array{type: string, id: string, role: string}> $targets
   */
  private function appendPlacementImageTargets(array &$targets, array $source, array $room_bindings, array $dungeon_ids, string $role): bool {
    $bindings_by_room = [];
    foreach ($room_bindings as $binding) {
      if (!is_array($binding)) {
        continue;
      }
      $room_id = trim((string) ($binding['room_id'] ?? ''));
      if ($room_id !== '' && !isset($bindings_by_room[$room_id])) {
        $bindings_by_room[$room_id] = $binding;
      }
    }
    $references = [];
    foreach (['location_id', 'location', 'destination_id', 'destination', 'room_id', 'district_id', 'dungeon_id'] as $key) {
      $value = is_string($source[$key] ?? NULL) ? trim($source[$key]) : '';
      if ($value !== '') {
        $references[$value] = TRUE;
      }
    }
    foreach (array_keys($references) as $reference) {
      if (isset($bindings_by_room[$reference])) {
        $this->appendImageTarget($targets, 'room', $reference, $role);
        $dungeon_id = trim((string) ($bindings_by_room[$reference]['binding_dungeon_id'] ?? ''));
        if ($dungeon_id !== '') {
          $this->appendImageTarget($targets, 'dungeon', $dungeon_id, 'district');
        }
        continue;
      }
      if (isset($dungeon_ids[$reference])) {
        $this->appendImageTarget($targets, 'dungeon', $reference, $role === 'location' ? 'district' : $role);
      }
    }
    return $references !== [];
  }

  /**
   * @return array<string, array{type: string, id: string, role: string}>
   */
  private function taskImageTargets(array $task, array $process_flow, array $room_bindings, array $institution_entries_by_id, array $dungeon_ids, string $primary_district_id): array {
    $targets = [];
    foreach ($this->taskCanonicalTargets($task, $process_flow) as $target) {
      $this->appendImageTarget($targets, $target['family'], $target['id'], 'target');
    }
    foreach ($this->taskInstitutionReferences($task, $process_flow) as $institution_id) {
      $this->appendInstitutionSeatImageTarget($targets, $institution_id, $institution_entries_by_id, $room_bindings, $dungeon_ids);
    }
    return $targets;
  }

  /**
   * @return array<string, array{type: string, id: string, role: string}>
   */
  private function objectiveImageTargets(array $objective, array $process_flow, array $tasks_by_id, array $room_bindings, array $institution_entries_by_id, array $dungeon_ids, string $primary_district_id): array {
    $targets = [];
    foreach ($this->objectiveCanonicalTargets($objective) as $target) {
      $this->appendImageTarget($targets, $target['family'], $target['id'], 'target');
    }
    foreach ($this->objectiveInstitutionReferences($objective, $institution_entries_by_id) as $institution_id) {
      $this->appendInstitutionSeatImageTarget($targets, $institution_id, $institution_entries_by_id, $room_bindings, $dungeon_ids);
    }
    return $targets;
  }

  /**
   * @param array<string, bool> $ids
   */
  private function appendReputationInstitutionReferences(array $rows, array &$ids): void {
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      foreach (['institution_id', 'institution', 'institution_ref', 'target_institution', 'target_institution_id'] as $key) {
        $value = is_string($row[$key] ?? NULL) ? trim($row[$key]) : '';
        if ($value !== '') {
          $ids[$value] = TRUE;
        }
      }
    }
  }

  /**
   * @param array<string, bool> $ids
   */
  private function collectInstitutionReferencesFromSource(array $source, array &$ids): void {
    foreach (['rewards', 'prerequisites'] as $section) {
      $block = is_array($source[$section] ?? NULL) ? $source[$section] : [];
      if (is_array($block['reputation'] ?? NULL)) {
        $this->appendReputationInstitutionReferences($block['reputation'], $ids);
      }
    }
    $story_impact = is_array($source['story_impact'] ?? NULL) ? $source['story_impact'] : [];
    foreach (['world_state_changes', 'faction_standing_changes', 'reputation_changes'] as $key) {
      $rows = is_array($story_impact[$key] ?? NULL) ? $story_impact[$key] : [];
      foreach ($rows as $row) {
        if (!is_array($row)) {
          continue;
        }
        $this->appendReputationInstitutionReferences([$row], $ids);
        if (strtolower(trim((string) ($row['target_type'] ?? ''))) === 'institution' && is_string($row['target_id'] ?? NULL)) {
          $target_id = trim($row['target_id']);
          if ($target_id !== '') {
            $ids[$target_id] = TRUE;
          }
        }
      }
    }
  }

  /**
   * @return list<string>
   */
  private function taskInstitutionReferences(array $task, array $process_flow): array {
    $ids = [];
    $sources = [];
    if (is_array($process_flow['quest_defaults'] ?? NULL)) {
      $sources[] = $process_flow['quest_defaults'];
    }
    if (is_array($task['quest_metadata'] ?? NULL)) {
      $sources[] = $task['quest_metadata'];
    }
    foreach (is_array($task['approaches'] ?? NULL) ? $task['approaches'] : [] as $approach) {
      if (is_array($approach)) {
        $sources[] = $approach;
      }
    }
    foreach ($sources as $source) {
      $this->collectInstitutionReferencesFromSource($source, $ids);
    }
    return array_keys($ids);
  }

  /**
   * @return list<string>
   */
  private function objectiveInstitutionReferences(array $objective, array $institution_entries_by_id): array {
    $ids = [];
    $typed = trim((string) ($objective['target_institution_id'] ?? ''));
    if ($typed !== '') {
      $ids[$typed] = TRUE;
    }
    foreach (['target', 'target_id'] as $key) {
      $value = is_string($objective[$key] ?? NULL) ? trim($objective[$key]) : '';
      if ($value !== '' && isset($institution_entries_by_id[$value])) {
        $ids[$value] = TRUE;
      }
    }
    return array_keys($ids);
  }

  /**
   * @param array<string, array{type: string, id: string, role: string}> $targets
   */
  private function appendInstitutionSeatImageTarget(array &$targets, string $institution_id, array $institution_entries_by_id, array $room_bindings, array $dungeon_ids): void {
    $entry = $institution_entries_by_id[$institution_id] ?? NULL;
    if (!is_array($entry)) {
      return;
    }
    $seat_id = trim((string) ($entry['seat_id'] ?? ''));
    if ($seat_id === '') {
      return;
    }
    foreach ($room_bindings as $binding) {
      if (!is_array($binding) || trim((string) ($binding['room_id'] ?? '')) !== $seat_id) {
        continue;
      }
      $this->appendImageTarget($targets, 'room', $seat_id, 'institution_seat');
      $dungeon_id = trim((string) ($binding['binding_dungeon_id'] ?? ''));
      if ($dungeon_id !== '') {
        $this->appendImageTarget($targets, 'dungeon', $dungeon_id, 'district');
      }
      return;
    }
    if (isset($dungeon_ids[$seat_id])) {
      $this->appendImageTarget($targets, 'dungeon', $seat_id, 'institution_seat');
    }
  }

  /**
   * Child-object validation and completion used as the Storyline ceiling.
   *
   * @return array<string, mixed>
   */
  private function draftHierarchyStatus(array $draft, array $pending_item_ids = []): array {
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $draft_id = trim((string) ($draft['draft_id'] ?? ''));
    $objects = is_array($payload['objects'] ?? NULL) ? $payload['objects'] : [];
    $findings = [];
    $groups = [];
    $item_statuses = [];
    $institution_statuses = [];
    $dungeons = [];
    $pinned_room_statuses = [];
    $primary_district_id = self::primaryDistrictId($payload);
    $dungeon_ids = [];
    $publication = [
      'status' => 'unpublished',
      'snapshot' => NULL,
      'template_id' => '',
      'publication_id' => NULL,
      'version' => NULL,
      'error' => NULL,
    ];
    $publication_context = [];
    if (isset($this->database)) {
      $publication = StorylinePublicationCheckProjection::loadSnapshot(
        $this->database,
        (string) ($draft['published_template_id'] ?? ''),
      );
      $publication_context['database'] = $this->database;
    }
    foreach (array_filter((array) ($objects['dungeons']['generation_specs'] ?? []), 'is_array') as $dungeon_spec) {
      $dungeon_id = trim((string) ($dungeon_spec['dungeon_id'] ?? ''));
      if ($dungeon_id !== '') {
        $dungeon_ids[$dungeon_id] = TRUE;
      }
    }
    if ($primary_district_id !== '') {
      $dungeon_ids[$primary_district_id] = TRUE;
    }
    foreach (array_filter((array) ($objects['dungeons']['generation_specs'] ?? []), 'is_array') as $spec) {
      if (!empty($spec['optional'])) {
        continue;
      }
      $id = trim((string) ($spec['dungeon_id'] ?? ''));
      if ($id === '') {
        continue;
      }
      $status = $this->dungeonHierarchyStatus($id);
      $required = $id === $primary_district_id;
      $status['primary'] = $required;
      $status['required'] = $required;
      $status['optional'] = !$required;
      $dungeons[] = $status;
      foreach (array_filter((array) ($status['rooms'] ?? []), 'is_array') as $pinned_room) {
        $pinned_room_id = trim((string) ($pinned_room['room_id'] ?? ''));
        if ($pinned_room_id === '') {
          continue;
        }
        $pinned_room['canonical_valid'] ??= (bool) ($pinned_room['valid'] ?? FALSE);
        if (!isset($pinned_room_statuses[$pinned_room_id]) || $required) {
          $pinned_room_statuses[$pinned_room_id] = $pinned_room;
        }
      }
      if ($required) {
        $groups['dungeons'][] = (int) $status['completion_percent'];
      }
      if ($required && ($status['valid'] ?? FALSE) !== TRUE) {
        $this->appendDistrictOwnerFindings($findings, $status, $id);
        $district_name = trim((string) ($status['name'] ?? '')) ?: $id;
        $completion_percent = (int) $status['completion_percent'];
        $findings[] = [
          'severity' => 'error',
          'code' => 'storyline_district_invalid',
          'entity_type' => 'district',
          'entity_id' => $id,
          'completion_percent' => $completion_percent,
          'message' => $completion_percent >= 100
            ? sprintf(
              'Primary district "%s" is the required storyline site. It is %d%% complete but not validation-clean; open it in the District Editor and resolve its validation errors. Adjacent districts are optional links.',
              $district_name,
              $completion_percent,
            )
            : sprintf(
              'Primary district "%s" is the required storyline site, but it is only %d%% complete. Open it in the District Editor and finish its required authoring. Adjacent districts are optional links.',
              $district_name,
              $completion_percent,
            ),
        ];
      }
    }
    $rooms = [];
    $room_bindings = [];
    foreach (array_filter((array) ($objects['rooms']['generation_specs'] ?? []), 'is_array') as $spec) {
      $id = trim((string) ($spec['room_id'] ?? ''));
      if ($id === '') {
        continue;
      }
      $is_new_room = !isset($rooms[$id]);
      if ($is_new_room) {
        $rooms[$id] = $pinned_room_statuses[$id] ?? $this->roomHierarchyStatus($id);
      }
      $status = $rooms[$id];
      $room_bindings[] = $status + [
        'binding_dungeon_id' => trim((string) ($spec['dungeon_id'] ?? '')),
        'binding_chapter_id' => trim((string) ($spec['chapter_id'] ?? '')),
        'binding_scene_id' => trim((string) ($spec['scene_id'] ?? '')),
        'binding_key' => implode(':', [
          $id,
          trim((string) ($spec['dungeon_id'] ?? '')),
          trim((string) ($spec['chapter_id'] ?? '')),
          trim((string) ($spec['scene_id'] ?? '')),
        ]),
      ];
      if ($is_new_room) {
        $groups['rooms'][] = (int) $status['completion_percent'];
      }
      if (($status['valid'] ?? FALSE) !== TRUE) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'storyline_room_invalid',
          'entity_type' => 'room',
          'entity_id' => $id,
          'completion_percent' => (int) $status['completion_percent'],
          'message' => sprintf(
            'Room "%s" is not validation-clean and is %d%% complete.',
            $id,
            (int) $status['completion_percent'],
          ),
        ];
      }
    }
    $actors = [];
    $creative_findings = [];
    $actor_flow_facts = $this->actorFlowFacts($payload)['actors'] ?? [];
    $actor_placement_by_id = [];
    $actor_placement_loaded = FALSE;
    foreach (array_filter((array) ($objects['actors']['generation_specs'] ?? []), 'is_array') as $spec) {
      $status = $this->actorHierarchyStatus($spec);
      $actor_id = trim((string) ($spec['actor_id'] ?? ''));
      $canonical_check = $this->actorCanonicalCheck($spec);
      $sheet_percent = max(0, min(100, (int) ($status['completion_percent'] ?? 0)));
      $existing_checks = is_array($status['validation_checks'] ?? NULL) ? array_values($status['validation_checks']) : [];
      $status['validation_checks'] = [...$existing_checks, $canonical_check];
      $status['canonical_source'] = $canonical_check['evidence']['canonical_source'] ?? NULL;
      // Canonical checks gate sheet completion: pass yields full credit, warn/fail zero.
      $canonical_percent = EditorDraftStatusProjection::checkPercent([$canonical_check]);
      $status['completion_percent'] = (int) round($sheet_percent * $canonical_percent / 100);
      if (($canonical_check['state'] ?? '') === 'fail') {
        $status['valid'] = FALSE;
        $status['code'] = 'storyline_actor_canonical_invalid';
        $status['message'] = (string) ($canonical_check['detail'] ?? 'Actor canonical definition is invalid.');
      }
      if ($actor_id !== '') {
        if (!$actor_placement_loaded) {
          $actor_placement_loaded = TRUE;
          if (isset($this->database)) {
            foreach ($this->actorPlacementFindings($draft) as $placement_finding) {
              $actor_placement_by_id[(string) ($placement_finding['actor_id'] ?? '')][] = $placement_finding;
            }
          }
        }
        $actor_context = [];
        foreach ($actor_placement_by_id[$actor_id] ?? [] as $placement_finding) {
          $location_id = trim((string) ($placement_finding['location_id'] ?? ''));
          $actor_context[] = [
            'object_type' => 'actor',
            'object_id' => $actor_id,
            'code' => (string) ($placement_finding['code'] ?? 'actor_placement_unknown'),
            'path' => 'objects.actors.generation_specs.' . $actor_id . '.location_id',
            'relation' => 'location',
            'target_id' => $location_id === '' ? NULL : $location_id,
            'severity' => 'error',
            'detail' => (string) ($placement_finding['message'] ?? ''),
          ];
        }
        $actor_dependency = DependencyCheckProjection::evaluate(
          'actor',
          $actor_id,
          $this->dependencyGraphsForSubject('actor', $actor_id, $draft_id === '' ? NULL : $draft_id),
          $actor_context,
          [
            'route' => 'draft_operation',
            'na_detail' => 'No actor dependency references authored.',
          ],
        );
        $dependency_check = $actor_dependency['check'];
        $status['validation_checks'][] = $dependency_check;
        $status['dependency'] = [
          'state' => $actor_dependency['state'],
          'counts' => $actor_dependency['counts'],
        ];
        if ($actor_dependency['state'] === 'fail') {
          $dependency_percent = EditorDraftStatusProjection::checkPercent([$dependency_check]);
          $status['completion_percent'] = (int) round((int) $status['completion_percent'] * $dependency_percent / 100);
          if (($status['valid'] ?? FALSE) === TRUE) {
            $placement_finding = $actor_placement_by_id[$actor_id][0] ?? NULL;
            $status['valid'] = FALSE;
            if (is_array($placement_finding)) {
              $status['code'] = (string) ($placement_finding['code'] ?? 'storyline_actor_dependency_invalid');
              $status['message'] = (string) ($placement_finding['message'] ?? 'Actor placement is invalid.');
            }
            else {
              $dependency_findings = is_array($dependency_check['evidence']['findings'] ?? NULL) ? $dependency_check['evidence']['findings'] : [];
              $first_dependency_finding = is_array($dependency_findings[0] ?? NULL) ? $dependency_findings[0] : [];
              $actor_name = trim((string) ($spec['display_name'] ?? '')) ?: $actor_id;
              $status['code'] = 'storyline_actor_dependency_invalid';
              $status['message'] = !empty($first_dependency_finding['path'])
                ? sprintf(
                  'Actor "%s" has a dependency error in the storyline dependency graph: %s at %s%s.',
                  $actor_name,
                  (string) ($first_dependency_finding['code'] ?? 'dependency_invalid'),
                  (string) $first_dependency_finding['path'],
                  !empty($first_dependency_finding['target_id']) ? ' -> ' . (string) $first_dependency_finding['target_id'] : '',
                )
                : (string) ($dependency_check['detail'] ?? 'Actor dependencies do not resolve.');
            }
          }
        }
        $flow_facts = is_array($actor_flow_facts[$actor_id] ?? NULL) ? $actor_flow_facts[$actor_id] : [
          'actor_id' => $actor_id,
          'state' => 'na',
          'resolution' => NULL,
          'detail' => 'Actor has no authored flow references and is treated as background cast.',
          'issues' => [],
          'references' => [],
          'occurrences' => [],
          'active' => FALSE,
          'creative_prompt' => NULL,
          'finding_code' => 'storyline_actor_flow_invalid',
        ];
        $flow_check = $this->actorFlowCheck($actor_id, $flow_facts);
        $status['validation_checks'][] = $flow_check;
        $status['actor_flow'] = $flow_facts;
        if (($flow_check['state'] ?? '') === 'fail') {
          $flow_percent = EditorDraftStatusProjection::checkPercent([$flow_check]);
          $status['completion_percent'] = (int) round((int) $status['completion_percent'] * $flow_percent / 100);
          if (($status['valid'] ?? FALSE) === TRUE) {
            $issues = array_values(array_filter((array) ($flow_facts['issues'] ?? []), 'is_array'));
            $status['valid'] = FALSE;
            $status['code'] = (string) ($issues[0]['code'] ?? 'storyline_actor_flow_invalid');
            $status['message'] = (string) ($issues[0]['message'] ?? ($flow_check['detail'] ?? 'Actor cannot occur in the authored flow.'));
          }
        }
        if (($flow_facts['state'] ?? '') === 'warn' && trim((string) ($flow_facts['creative_prompt'] ?? '')) !== '') {
          $prompt = trim((string) $flow_facts['creative_prompt']);
          $creative_findings[] = [
            'severity' => 'warning',
            'code' => (string) ($flow_facts['finding_code'] ?? 'storyline_actor_role_unset'),
            'finding_code' => (string) ($flow_facts['finding_code'] ?? 'storyline_actor_role_unset'),
            'resolution' => 'creative',
            'entity_type' => 'actor',
            'entity_id' => $actor_id,
            'message' => $prompt,
            'prompt' => $prompt,
            'blocks_publish' => FALSE,
          ];
        }
        $image_check = ImageCheckProjection::evaluateTarget(
          'actor',
          $actor_id,
          'actor',
          $actor_id,
          $this->imageValidation,
          ['na_detail' => 'Actor has no resolvable portrait target.'],
        );
        if ($image_check !== NULL) {
          $status['validation_checks'][] = $image_check;
          if (($image_check['state'] ?? '') === 'fail') {
            $image_percent = EditorDraftStatusProjection::checkPercent([$image_check]);
            $status['completion_percent'] = (int) round((int) $status['completion_percent'] * $image_percent / 100);
          }
        }
        $publication_result = StorylinePublicationCheckProjection::actor($publication, $actor_id, $publication_context);
        $status['validation_checks'][] = $publication_result['check'];
        if (($publication_result['state'] ?? '') === 'fail') {
          $status['completion_percent'] = (int) round(
            (int) $status['completion_percent']
            * EditorDraftStatusProjection::checkPercent([$publication_result['check']])
            / 100,
          );
          $status['valid'] = FALSE;
          $status['code'] = 'storyline_actor_published_invalid';
          $status['message'] = (string) ($publication_result['check']['detail'] ?? 'Published actor is no longer intact.');
        }
      }
      $status['completion_percent'] = EditorDraftStatusProjection::checkPercent(
        is_array($status['validation_checks'] ?? NULL)
          ? array_values($status['validation_checks'])
          : [],
      );
      $actors[] = $status;
      $groups['actors'][] = (int) $status['completion_percent'];
      if (($status['valid'] ?? FALSE) !== TRUE) {
        $findings[] = [
          'severity' => 'error',
          'code' => (string) ($status['code'] ?? 'storyline_actor_invalid'),
          'entity_type' => 'actor',
          'entity_id' => (string) ($spec['actor_id'] ?? ''),
          'actor_id' => (string) ($spec['actor_id'] ?? ''),
          'display_name' => trim((string) ($spec['display_name'] ?? '')),
          'character_id' => (int) ($spec['character_id'] ?? 0),
          'completion_percent' => (int) $status['completion_percent'],
          'message' => (string) ($status['message'] ?? 'Actor sheet is incomplete.'),
        ];
      }
    }
    $item_dependencies = $this->dependencyProjection()->itemDependencies($payload);
    $item_flow = $this->dependencyProjection()->itemFlowFacts($payload);
    $item_flow_items = is_array($item_flow['items'] ?? NULL) ? $item_flow['items'] : [];
    $placement_by_item = [];
    foreach ($this->itemPlacementFindings($draft, $item_flow) as $placement_finding) {
      $placement_by_item[(string) ($placement_finding['item_id'] ?? '')][] = $placement_finding;
    }
    $seen_item_flow_findings = [];
    $seen_item_validation_findings = [];
    $seen_item_publication_findings = [];
    $seen_institution_dependency_findings = [];
    $seen_institution_publication_findings = [];
    $seen_objective_publication_findings = [];
    $seen_task_publication_findings = [];
    $seen_objective_placement_findings = [];
    $seen_task_placement_findings = [];
    $draft_institution_ids = array_fill_keys(array_values(array_filter(array_map(
      static fn(array $row): string => trim((string) ($row['institution_id'] ?? '')),
      array_values(array_filter((array) ($objects['institutions'] ?? []), 'is_array')),
    ))), TRUE);
    $institution_entries_by_id = [];
    foreach (array_filter((array) ($objects['institutions'] ?? []), 'is_array') as $institution_row) {
      $row_id = trim((string) ($institution_row['institution_id'] ?? ''));
      if ($row_id !== '' && !isset($institution_entries_by_id[$row_id])) {
        $institution_entries_by_id[$row_id] = $institution_row;
      }
    }
    $institution_context_by_id = [];
    $institution_finding_codes_by_id = [];
    $institution_flow_facts = $this->institutionFlowFacts($payload)['institutions'] ?? [];
    $normalizer = new InstitutionNormalizationService();
    foreach (self::institutionFindings($payload) as $institution_finding) {
      $finding_institution_id = trim((string) ($institution_finding['institution_id'] ?? ''));
      if ($finding_institution_id === '') {
        continue;
      }
      $finding_entry = $institution_entries_by_id[$finding_institution_id] ?? [];
      $finding_code = (string) ($institution_finding['code'] ?? '');
      $institution_finding_codes_by_id[$finding_institution_id][] = $finding_code;
      // Missing references are presence warnings, not dependency edges.
      if (in_array($finding_code, ['institution_leader_missing', 'institution_seat_missing'], TRUE)) {
        continue;
      }
      $is_leader = str_starts_with($finding_code, 'institution_leader_');
      $is_seat = str_starts_with($finding_code, 'institution_seat_');
      $target_id = $is_leader
        ? trim((string) ($finding_entry['leader_actor_id'] ?? ''))
        : ($is_seat ? trim((string) ($finding_entry['seat_id'] ?? '')) : '');
      $institution_context_by_id[$finding_institution_id][] = [
        'object_type' => 'institution',
        'object_id' => $finding_institution_id,
        'code' => $finding_code,
        'path' => $is_leader
          ? 'objects.institutions.' . $finding_institution_id . '.leader_actor_id'
          : ($is_seat ? 'objects.institutions.' . $finding_institution_id . '.seat_id' : ''),
        'relation' => $is_leader ? 'leader' : ($is_seat ? 'seat' : ''),
        'target_id' => $target_id === '' ? NULL : $target_id,
        'severity' => 'error',
        'detail' => (string) ($institution_finding['message'] ?? ''),
      ];
    }
    foreach ($institution_entries_by_id as $finding_institution_id => $finding_entry) {
      $finding_name = trim((string) ($finding_entry['name'] ?? '')) ?: $finding_institution_id;
      $finding_domain = trim((string) ($finding_entry['domain'] ?? ''));
      if (!isset(InstitutionNormalizationService::AUTHORABLE_DOMAINS[$finding_domain])
        || $normalizer->normalizeDomain($finding_domain) !== $finding_domain) {
        $institution_context_by_id[$finding_institution_id][] = [
          'object_type' => 'institution',
          'object_id' => $finding_institution_id,
          'code' => 'storyline_draft_institution_domain_unsupported',
          'path' => 'objects.institutions.' . $finding_institution_id . '.domain',
          'relation' => '',
          'target_id' => NULL,
          'severity' => 'error',
          'detail' => sprintf("Institution '%s' uses unsupported domain '%s'.", $finding_name, $finding_domain),
        ];
        continue;
      }
      $parent_id = trim((string) ($finding_entry['parent_institution_id'] ?? ''));
      if ($parent_id === '' || !isset($institution_entries_by_id[$parent_id])) {
        continue;
      }
      $parent_domain = trim((string) ($institution_entries_by_id[$parent_id]['domain'] ?? ''));
      if (!isset(InstitutionNormalizationService::AUTHORABLE_DOMAINS[$parent_domain])
        || $normalizer->normalizeDomain($parent_domain) !== $parent_domain) {
        continue;
      }
      if (!InstitutionNormalizationService::nestingAllowed($finding_domain, $parent_domain)) {
        $parent_name = trim((string) ($institution_entries_by_id[$parent_id]['name'] ?? '')) ?: $parent_id;
        $institution_context_by_id[$finding_institution_id][] = [
          'object_type' => 'institution',
          'object_id' => $finding_institution_id,
          'code' => 'storyline_draft_institution_parent_type',
          'path' => 'objects.institutions.' . $finding_institution_id . '.parent_institution_id',
          'relation' => 'parent_institution',
          'target_id' => $parent_id,
          'severity' => 'error',
          'detail' => sprintf(
            'A %s institution cannot sit inside a %s institution ("%s" inside "%s"). It may sit inside: %s.',
            $finding_domain,
            $parent_domain,
            $finding_name,
            $parent_name,
            implode(', ', InstitutionNormalizationService::PARENT_DOMAINS[$finding_domain]),
          ),
        ];
      }
    }
    foreach (['items' => (array) ($objects['items']['generation_specs'] ?? []),
      'institutions' => (array) ($objects['institutions'] ?? [])] as $type => $entries) {
      foreach (array_filter($entries, 'is_array') as $entry) {
        $fields = $type === 'items' ? ['item_id', 'purpose'] : ['institution_id', 'domain', 'name', 'description'];
        $complete = count(array_filter(
          $fields,
          static fn(string $field): bool => trim((string) ($entry[$field] ?? '')) !== '',
        )) === count($fields);
        $percent = $complete ? 100 : 0;
        $pending = FALSE;
        $dependency = [];
        $item_validation = [];
        $flow_facts = [];
        $flow_failed = FALSE;
        $validation_failed = FALSE;
        $validation_result = NULL;
        $institution_flow_failed = FALSE;
        $publication_result = NULL;
        if ($type === 'items') {
          $item_id = trim((string) ($entry['item_id'] ?? ''));
          $quest_id = trim((string) ($entry['quest_id'] ?? ''));
          $dependency = $item_dependencies[$item_id] ?? [];
          $pending = $item_id !== '' && isset($pending_item_ids[$item_id]);
          $item_h3 = strtolower(trim((string) ($entry['storyline_location_h3'] ?? '')));
          if ($item_h3 !== '' && !isset(array_fill_keys($this->storylineAttachedTacticalH3Indexes($payload), TRUE)[$item_h3])) {
            $complete = FALSE;
            $percent = 0;
            $item_validation[] = [
              'code' => 'storyline_item_placement_unknown',
              'severity' => 'error',
              'message' => sprintf("Item '%s' is placed at tactical hex '%s', which is outside the districts attached to this storyline.", $item_id, $item_h3),
              'route' => 'draft_operation',
              'resolution' => 'automated',
            ];
          }
          if ($pending) {
            $percent = $complete ? 50 : 0;
            $complete = FALSE;
          }
          $flow_facts = $item_flow_items[$item_id] ?? [
            'item_id' => $item_id,
            'purpose' => trim((string) ($entry['purpose'] ?? '')),
            'required' => FALSE,
            'state' => 'na',
            'detail' => 'No storyline process flow uses this item yet.',
            'resolution' => NULL,
            'acquisition_paths' => [],
            'use_nodes' => [],
            'issues' => [],
            'supply' => [],
            'required_by' => [],
            'required_count' => 0,
            'known_supply' => NULL,
            'demand' => 0,
          ];
          if (!empty($placement_by_item[$item_id])) {
            $flow_facts['placement_findings'] = $placement_by_item[$item_id];
          }
          $flow_check = $this->itemFlowCheck($item_id, $flow_facts);
          $item_validation = [$flow_check, ...$item_validation];
          $flow_percent = EditorDraftStatusProjection::checkPercent($item_validation);
          $percent = (int) round($percent * $flow_percent / 100);
          $flow_failed = ($flow_check['state'] ?? '') === 'fail';
          if ($flow_failed) {
            $complete = FALSE;
          }
          if ($item_id !== '') {
            $validation_result = $pending
              ? $this->unavailableItemValidationCheck($item_id, 'pending_publication')
              : $this->itemValidationCheck($item_id, $payload, $quest_id);
            $validation_check = $validation_result['check'];
            $item_validation[] = $validation_check;
            $validation_failed = ($validation_check['state'] ?? '') === 'fail';
            if ($validation_result['percent'] !== NULL) {
              $percent = (int) round($percent * max(0, min(100, (int) $validation_result['percent'])) / 100);
            }
            if ($validation_failed) {
              $complete = FALSE;
            }
          }
          if ($item_id !== '') {
            $publication_result = StorylinePublicationCheckProjection::item($publication, $item_id, $publication_context);
            $item_validation[] = $publication_result['check'];
            if (($publication_result['state'] ?? '') === 'fail') {
              $percent = (int) round(
                $percent * EditorDraftStatusProjection::checkPercent([$publication_result['check']]) / 100,
              );
              $complete = FALSE;
            }
          }
        }
        $groups[$type][] = $percent;
        if ($type === 'items') {
          $required_by = array_values($dependency['required_by'] ?? []);
          $item_statuses[] = [
            'item_id' => (string) ($entry['item_id'] ?? ''),
            'purpose' => (string) ($entry['purpose'] ?? ''),
            'quest_id' => trim((string) ($entry['quest_id'] ?? '')),
            'dependent' => $required_by !== [],
            'required_count' => (int) ($dependency['required_count'] ?? 0),
            'demand' => (int) ($dependency['demand'] ?? 0),
            'identity' => (string) ($dependency['identity'] ?? 'interchangeable'),
            'runtime_spawn' => (bool) ($dependency['runtime_spawn'] ?? FALSE),
            'shared' => (bool) ($dependency['shared'] ?? FALSE),
            'supply_status' => $dependency['supply_status'] ?? NULL,
            'supply_sources' => array_values((array) ($dependency['supply_sources'] ?? [])),
            'known_supply' => $dependency['known_supply'] ?? NULL,
            'required_by' => $required_by,
            'referring_paths' => array_values((array) ($dependency['referring_paths'] ?? [])),
            'create_action' => $dependency['create_action'] ?? NULL,
            'completion_percent' => $percent,
            'valid' => $complete,
            'pending_publication' => $pending,
            'canonical_source' => $this->canonicalSourceForChecks($item_validation, 'storyline_derived'),
            'validation_checks' => $item_validation,
            'item_flow' => $flow_facts,
          ];
          if ($item_h3 !== '' && !isset(array_fill_keys($this->storylineAttachedTacticalH3Indexes($payload), TRUE)[$item_h3])) {
            $findings[] = [
              'severity' => 'error',
              'code' => 'storyline_item_placement_unknown',
              'entity_type' => 'item',
              'entity_id' => $item_id,
              'completion_percent' => $percent,
              'resolution' => 'automated',
              'message' => sprintf("Item '%s' is placed at tactical hex '%s', which is outside the districts attached to this storyline.", $item_id, $item_h3),
            ];
          }
          if ($flow_failed && !isset($seen_item_flow_findings[$item_id])) {
            $seen_item_flow_findings[$item_id] = TRUE;
            $placement_finding = $placement_by_item[$item_id][0] ?? NULL;
            $findings[] = [
              'severity' => 'error',
              'code' => is_array($placement_finding) ? (string) $placement_finding['code'] : 'storyline_item_flow_invalid',
              'entity_type' => 'item',
              'entity_id' => $item_id,
              'completion_percent' => $percent,
              'resolution' => $flow_facts['resolution'] ?? 'creative',
              'message' => is_array($placement_finding)
                ? (string) $placement_finding['message']
                : (string) ($item_validation[0]['detail'] ?? 'Item flow does not resolve.'),
            ];
          }
          if ($validation_failed
            && $validation_result !== NULL
            && !isset($seen_item_validation_findings[$item_id])) {
            $seen_item_validation_findings[$item_id] = TRUE;
            $findings[] = [
              'severity' => 'error',
              'code' => 'storyline_item_validation_invalid',
              'entity_type' => 'item',
              'entity_id' => $item_id,
              'completion_percent' => $percent,
              'resolution' => 'creative',
              'message' => (string) ($validation_result['detail'] ?? 'Item validation checks failed.'),
            ];
          }
          if ($publication_result !== NULL
            && ($publication_result['state'] ?? '') === 'fail'
            && !isset($seen_item_publication_findings[$item_id])) {
            $seen_item_publication_findings[$item_id] = TRUE;
            $findings[] = [
              'severity' => 'error',
              'code' => 'storyline_item_published_invalid',
              'entity_type' => 'item',
              'entity_id' => $item_id,
              'completion_percent' => $percent,
              'resolution' => 'automated',
              'message' => (string) ($publication_result['check']['detail'] ?? 'Published item is no longer intact.'),
            ];
          }
        }
        else {
          $institution_id = trim((string) ($entry['institution_id'] ?? ''));
          $identifier_check = EditorDraftStatusProjection::check(
            'identity:institution:' . $institution_id,
            'identity',
            'Institution details complete',
            $complete ? 'pass' : 'fail',
            [
              'object_type' => 'institution',
              'object_id' => $institution_id,
              'detail' => $complete
                ? 'Identity, domain, name, and description are authored.'
                : 'Institution needs identity, domain, name, and description.',
              'source' => 'institution_record',
              'resolution' => 'creative',
            ],
          );
          $institution_validation = [$identifier_check];
          $canonical_check = $this->institutionCanonicalCheck($entry, $draft_institution_ids);
          $institution_validation[] = $canonical_check;
          $institution_dependency = NULL;
          $institution_dependency_context = [];
          if ($institution_id !== '') {
            $institution_graphs = $this->dependencyGraphsForSubject('institution', $institution_id, $draft_id === '' ? NULL : $draft_id);
            $institution_dependency_context = $institution_context_by_id[$institution_id] ?? [];
            $relay_cycles = [];
            foreach ($institution_graphs as $graph_entry) {
              $graph = is_array($graph_entry['graph'] ?? NULL) ? $graph_entry['graph'] : $graph_entry;
              foreach ((array) ($graph['cycles'] ?? []) as $cycle) {
                if (!is_array($cycle)) {
                  continue;
                }
                $cycle_ids = [];
                foreach ($cycle as $cycle_node) {
                  if (!is_array($cycle_node) || (($cycle_node['type'] ?? '') !== 'institution')) {
                    continue;
                  }
                  $cycle_id = trim((string) ($cycle_node['institution_id'] ?? ''));
                  if ($cycle_id !== '') {
                    $cycle_ids[] = $cycle_id;
                  }
                }
                if (count($cycle_ids) < 2 || $cycle_ids[0] === $institution_id) {
                  continue;
                }
                $position = array_search($institution_id, $cycle_ids, TRUE);
                if ($position === FALSE) {
                  continue;
                }
                $relay_key = implode('|', $cycle_ids);
                if (isset($relay_cycles[$relay_key])) {
                  continue;
                }
                $relay_cycles[$relay_key] = TRUE;
                $institution_dependency_context[] = [
                  'object_type' => 'institution',
                  'object_id' => $institution_id,
                  'code' => 'graph_parent_cycle',
                  'path' => 'objects.institutions.' . $institution_id . '.parent_institution_id',
                  'relation' => 'parent_institution',
                  'target_id' => $cycle_ids[($position + 1) % count($cycle_ids)],
                  'severity' => 'error',
                  'detail' => 'Institution parent hierarchy contains a cycle.',
                ];
              }
            }
            $institution_dependency = DependencyCheckProjection::evaluate(
              'institution',
              $institution_id,
              $institution_graphs,
              $institution_dependency_context,
              [
                'route' => 'draft_operation',
                'na_detail' => 'No institutional dependencies authored.',
                'non_blocking' => TRUE,
              ],
            );
            $institution_validation[] = $institution_dependency['check'];
          }
          $flow_facts = is_array($institution_flow_facts[$institution_id] ?? NULL)
            ? $institution_flow_facts[$institution_id]
            : [
              'institution_id' => $institution_id,
              'state' => 'na',
              'resolution' => NULL,
              'detail' => 'Institution has no authored flow references and is treated as background worldbuilding.',
              'issues' => [],
              'references' => [],
              'occurrences' => [],
              'active' => FALSE,
              'creative_prompt' => NULL,
              'finding_code' => 'storyline_institution_flow_invalid',
            ];
          $flow_check = $this->institutionFlowCheck($institution_id, $flow_facts);
          $institution_validation[] = $flow_check;
          $institution_flow_failed = in_array($flow_check['state'] ?? '', ['warn', 'fail'], TRUE)
            && ($flow_facts['resolution'] ?? '') === 'automated';
          if (($flow_facts['state'] ?? '') === 'warn' && trim((string) ($flow_facts['creative_prompt'] ?? '')) !== '') {
            $prompt = trim((string) $flow_facts['creative_prompt']);
            $creative_findings[] = [
              'severity' => 'warning',
              'code' => (string) ($flow_facts['finding_code'] ?? 'storyline_institution_flow_unlinked'),
              'finding_code' => (string) ($flow_facts['finding_code'] ?? 'storyline_institution_flow_unlinked'),
              'resolution' => 'creative',
              'entity_type' => 'institution',
              'entity_id' => $institution_id,
              'message' => $prompt,
              'prompt' => $prompt,
              'blocks_publish' => FALSE,
            ];
          }
          if (in_array($canonical_check['state'] ?? '', ['warn', 'fail'], TRUE)) {
            $findings[] = [
              'severity' => 'warning',
              'code' => 'storyline_institution_canonical_invalid',
              'entity_type' => 'institution',
              'entity_id' => $institution_id,
              'resolution' => 'automated',
              'blocks_publish' => FALSE,
              'message' => (string) ($canonical_check['detail'] ?? 'Institution canonical identity is invalid.'),
            ];
          }
          $image_check = ImageCheckProjection::evaluateTarget(
            'institution',
            $institution_id,
            'institution',
            $institution_id,
            $this->imageValidation,
            ['na_detail' => 'Institution has no resolvable emblem target.'],
          );
          if ($image_check !== NULL) {
            $institution_validation[] = $image_check;
          }
          if ($institution_id !== '') {
            $publication_result = StorylinePublicationCheckProjection::institution($publication, $institution_id, $publication_context);
            $institution_validation[] = $publication_result['check'];
          }
          $percent = EditorDraftStatusProjection::checkPercent($institution_validation);
          $complete = $percent === 100;
          $groups[$type][count($groups[$type]) - 1] = $percent;
          $institution_status = [
            'institution_id' => $institution_id,
            'completion_percent' => $percent,
            'valid' => $complete,
            'canonical_source' => $canonical_check['evidence']['canonical_source'] ?? NULL,
            'validation_checks' => $institution_validation,
            'institution_flow' => $flow_facts,
          ];
          if ($institution_dependency !== NULL) {
            $institution_status['dependency'] = [
              'state' => $institution_dependency['state'],
              'counts' => $institution_dependency['counts'],
            ];
          }
          $institution_statuses[] = $institution_status;
          if ($publication_result !== NULL
            && in_array($publication_result['state'] ?? '', ['warn', 'fail'], TRUE)
            && !isset($seen_institution_publication_findings[$institution_id])) {
            $publication_violations = array_values(array_filter(
              is_array($publication_result['violations'] ?? NULL) ? $publication_result['violations'] : [],
              'is_array',
            ));
            $direct_codes = $institution_finding_codes_by_id[$institution_id] ?? [];
            $violation_covered = static function (array $violation) use ($direct_codes): bool {
              $code = (string) ($violation['code'] ?? '');
              $evidence = is_array($violation['evidence'] ?? NULL) ? $violation['evidence'] : [];
              return match ($code) {
                'pub_institution_leader_missing' => (bool) array_intersect($direct_codes, ['institution_leader_missing', 'institution_leader_unknown']),
                'pub_institution_seat_missing' => (bool) array_intersect($direct_codes, ['institution_seat_missing', 'institution_seat_unknown']),
                'pub_institution_member_missing' => trim((string) ($evidence['leader_actor_id'] ?? '')) !== ''
                  ? in_array('institution_leader_not_member', $direct_codes, TRUE)
                  : in_array('institution_leader_missing', $direct_codes, TRUE),
                default => FALSE,
              };
            };
            $publication_covered = $publication_violations !== []
              && array_filter($publication_violations, static fn(array $violation): bool => !$violation_covered($violation)) === [];
            if (!$publication_covered) {
              $seen_institution_publication_findings[$institution_id] = TRUE;
              $findings[] = [
                'severity' => 'warning',
                'code' => 'storyline_institution_published_invalid',
                'entity_type' => 'institution',
                'entity_id' => $institution_id,
                'completion_percent' => $percent,
                'resolution' => 'automated',
                'blocks_publish' => FALSE,
                'message' => (string) ($publication_result['check']['detail'] ?? 'Published institution is no longer intact.'),
              ];
            }
          }
          if ($institution_dependency !== NULL
            && in_array($institution_dependency['state'], ['warn', 'fail'], TRUE)
            && !isset($seen_institution_dependency_findings[$institution_id])) {
            $context_by_key = [];
            $context_by_reference = [];
            foreach ($institution_dependency_context as $context_finding) {
              $context_key = implode('|', [
                (string) ($context_finding['code'] ?? ''),
                (string) ($context_finding['path'] ?? ''),
                (string) ($context_finding['relation'] ?? ''),
                (string) ($context_finding['target_id'] ?? ''),
              ]);
              $context_by_key[$context_key] = $context_finding;
              $reference_key = implode('|', [
                (string) ($context_finding['path'] ?? ''),
                (string) ($context_finding['relation'] ?? ''),
                (string) ($context_finding['target_id'] ?? ''),
              ]);
              if ($reference_key !== '||') {
                $context_by_reference[$reference_key] = $context_finding;
              }
            }
            $dependency_evidence = is_array($institution_dependency['check']['evidence']['findings'] ?? NULL)
              ? $institution_dependency['check']['evidence']['findings']
              : [];
            $fallback_finding = NULL;
            $selected_finding = NULL;
            $covered_finding = NULL;
            $covered_dependency = static function (array $finding): bool {
              $code = (string) ($finding['code'] ?? '');
              return str_starts_with($code, 'institution_leader_') || str_starts_with($code, 'institution_seat_');
            };
            foreach ($dependency_evidence as $candidate) {
              if (!is_array($candidate)) {
                continue;
              }
              $candidate_key = implode('|', [
                (string) ($candidate['code'] ?? ''),
                (string) ($candidate['path'] ?? ''),
                (string) ($candidate['relation'] ?? ''),
                (string) ($candidate['target_id'] ?? ''),
              ]);
              $candidate_reference = implode('|', [
                (string) ($candidate['path'] ?? ''),
                (string) ($candidate['relation'] ?? ''),
                (string) ($candidate['target_id'] ?? ''),
              ]);
              $matched_context = $context_by_key[$candidate_key]
                ?? (($candidate_reference !== '||' ? ($context_by_reference[$candidate_reference] ?? NULL) : NULL));
              $candidate_finding = is_array($matched_context) ? $matched_context : $candidate;
              if ($covered_dependency($candidate_finding)) {
                $covered_finding = $covered_finding ?? $candidate_finding;
                continue;
              }
              if (is_array($matched_context)) {
                $selected_finding = $matched_context;
                break;
              }
              if ($fallback_finding === NULL) {
                $fallback_finding = $candidate;
              }
            }
            if ($selected_finding === NULL && $fallback_finding === NULL && $covered_finding !== NULL) {
              $selected_finding = NULL;
              $fallback_finding = NULL;
            }
            $dependency_finding = $selected_finding ?? $fallback_finding;
            if ($dependency_finding === NULL) {
              $dependency_finding = $covered_finding;
            }
            $dependency_covered = $selected_finding === NULL && $fallback_finding === NULL && $covered_finding !== NULL;
            $dependency_code = is_array($dependency_finding) && !empty($dependency_finding['code'])
              ? (string) $dependency_finding['code']
              : 'storyline_institution_dependency_invalid';
            $dependency_message = is_array($selected_finding) ? trim((string) ($selected_finding['detail'] ?? '')) : '';
            if ($dependency_message === '') {
              $institution_name = trim((string) ($entry['name'] ?? '')) ?: $institution_id;
              if ($dependency_code === 'graph_parent_cycle') {
                $dependency_message = sprintf(
                  'Institution "%s" participates in a parent hierarchy cycle in the storyline dependency graph.',
                  $institution_name,
                );
              }
              elseif ($dependency_code === 'graph_self_stance') {
                $dependency_message = sprintf('Institution "%s" cannot hold a stance toward itself.', $institution_name);
              }
              elseif (is_array($dependency_finding) && !empty($dependency_finding['path'])) {
                $dependency_message = sprintf(
                  'Institution "%s" has a dependency error in the storyline dependency graph: %s at %s%s.',
                  $institution_name,
                  $dependency_code,
                  (string) $dependency_finding['path'],
                  !empty($dependency_finding['target_id']) ? ' -> ' . (string) $dependency_finding['target_id'] : '',
                );
              }
              else {
                $dependency_message = (string) ($institution_dependency['check']['detail'] ?? 'Institution dependencies do not resolve.');
              }
            }
            if (!$dependency_covered) {
              $seen_institution_dependency_findings[$institution_id] = TRUE;
              $findings[] = [
                'severity' => 'warning',
                'code' => $dependency_code,
                'entity_type' => 'institution',
                'entity_id' => $institution_id,
                'resolution' => 'automated',
                'blocks_publish' => FALSE,
                'message' => $dependency_message,
              ];
            }
          }
          if ($institution_flow_failed
            && !isset($seen_institution_dependency_findings[$institution_id])
            && !in_array($canonical_check['state'] ?? '', ['warn', 'fail'], TRUE)) {
            $seen_institution_dependency_findings[$institution_id] = TRUE;
            $issues = array_values(array_filter((array) ($flow_facts['issues'] ?? []), 'is_array'));
            $findings[] = [
              'severity' => 'warning',
              'code' => (string) ($issues[0]['code'] ?? ($flow_facts['finding_code'] ?? 'storyline_institution_flow_invalid')),
              'entity_type' => 'institution',
              'entity_id' => $institution_id,
              'resolution' => $flow_facts['resolution'] ?? 'automated',
              'blocks_publish' => FALSE,
              'message' => (string) ($issues[0]['message'] ?? ($flow_check['detail'] ?? 'Institution cannot occur in the authored flow.')),
            ];
          }
        }
      }
    }
    $process_flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $tasks = array_values(array_filter(is_array($process_flow['tasks'] ?? NULL) ? $process_flow['tasks'] : [], 'is_array'));
    $objectives_key = (!empty($process_flow['objectives']) && is_array($process_flow['objectives']))
      ? 'objectives'
      : 'objective_completion_criteria';
    $objective_rows = array_values(array_filter(is_array($process_flow[$objectives_key] ?? NULL) ? $process_flow[$objectives_key] : [], 'is_array'));
    $structure = [];
    if ($tasks !== [] || $objective_rows !== []) {
      $structure = $this->structureValidation($draft, 'editing');
    }
    $task_playability = is_array($structure['task_playability'] ?? NULL) ? $structure['task_playability'] : [];
    $structure_findings = is_array($structure['findings'] ?? NULL) ? $structure['findings'] : [];
    $task_index_by_id = [];
    $tasks_by_id = [];
    $approach_owner_index = [];
    foreach ($tasks as $idx => $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id !== '' && !isset($task_index_by_id[$task_id])) {
        $task_index_by_id[$task_id] = $idx;
        $tasks_by_id[$task_id] = $task;
      }
      foreach (is_array($task['approaches'] ?? NULL) ? $task['approaches'] : [] as $approach) {
        if (!is_array($approach)) {
          continue;
        }
        $approach_id = trim((string) ($approach['approach_id'] ?? ''));
        if ($approach_id !== '') {
          $approach_owner_index[$approach_id] = $idx;
        }
      }
    }
    $objective_index_by_id = [];
    foreach ($objective_rows as $idx => $objective) {
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      if ($objective_id !== '' && !isset($objective_index_by_id[$objective_id])) {
        $objective_index_by_id[$objective_id] = $idx;
      }
    }
    $objective_findings = [];
    $task_findings = [];
    $global_findings = [];
    foreach ($structure_findings as $finding) {
      if (!is_array($finding)) {
        continue;
      }
      $path = (string) ($finding['path'] ?? '');
      if (preg_match('/^process_flow\.(?:objectives|objective_completion_criteria)\[(\d+)\]/', $path, $matches)) {
        $objective_findings[(int) $matches[1]][] = $finding;
        continue;
      }
      if (preg_match('/^process_flow\.tasks\[(\d+)\]/', $path, $matches)) {
        $task_findings[(int) $matches[1]][] = $finding;
        continue;
      }
      $ref = is_array($finding['object_ref'] ?? NULL) ? $finding['object_ref'] : [];
      $ref_type = (string) ($ref['type'] ?? '');
      $ref_id = trim((string) ($ref['id'] ?? ''));
      if ($ref_type === 'objective' && isset($objective_index_by_id[$ref_id])) {
        $objective_findings[$objective_index_by_id[$ref_id]][] = $finding;
        continue;
      }
      if ($ref_type === 'task' && isset($task_index_by_id[$ref_id])) {
        $task_findings[$task_index_by_id[$ref_id]][] = $finding;
        continue;
      }
      if ($ref_type === 'approach' && isset($approach_owner_index[$ref_id])) {
        $task_findings[$approach_owner_index[$ref_id]][] = $finding;
        continue;
      }
      if ((string) ($finding['code'] ?? '') === 'structure_validator_failed') {
        $global_findings[] = $finding;
      }
    }
    $objective_by_id = [];
    foreach ($objective_rows as $objective_row) {
      $row_id = trim((string) ($objective_row['objective_id'] ?? ''));
      if ($row_id !== '' && !isset($objective_by_id[$row_id])) {
        $objective_by_id[$row_id] = $objective_row;
      }
    }
    $placement_context = $this->placementContext(
      $payload,
      $objects,
      $process_flow,
      $tasks,
      $item_flow_items,
      $institution_entries_by_id,
      $dungeon_ids,
    );
    $task_placement = [];
    $objective_placement = [];
    $objective_statuses = [];
    foreach ($objective_rows as $idx => $objective) {
      $objective_id = (string) ($objective['objective_id'] ?? '');
      $objective_type = strtolower(trim((string) ($objective['type'] ?? '')));
      $checks = [];
      $checks[] = $this->structureCanonicalCheck(
        'canon:objective:' . $objective_id,
        'objective',
        $objective_id,
        sprintf('Objective "%s" canonical contract valid', $objective_id),
        array_merge($objective_findings[$idx] ?? [], $global_findings),
        sprintf('Objective "%s" satisfies its canonical %s contract.', $objective_id, $objective_type !== '' ? $objective_type : 'objective'),
      );
      foreach ($this->objectiveCanonicalTargets($objective) as $target) {
        $checks[] = $this->canonicalTargetCheck(
          'canon:objective:' . $objective_id . ':' . $target['family'] . ':' . $target['id'],
          'objective',
          $objective_id,
          $target['family'],
          $target['id'],
          'storyline_objective_target',
        );
      }
      $failed = $this->firstFailedCanonicalCheck($checks);
      $placement_facts = $this->objectivePlacementFacts(
        $objective,
        $placement_context,
        $objective_by_id,
        $tasks_by_id,
        $failed !== NULL || $global_findings !== [] || $this->definitions === NULL,
      );
      $placement_check = $this->placementCheck('objective', $objective_id, $placement_facts);
      $checks[] = $placement_check;
      $placement_failed = ($placement_check['state'] ?? '') === 'fail';
      if (!isset($objective_placement[$objective_id])) {
        $objective_placement[$objective_id] = $placement_facts;
      }
      $publication_result = NULL;
      if ($objective_id !== '') {
        $publication_result = StorylinePublicationCheckProjection::objective(
          $publication,
          $objective_id,
          $publication_context + ['objective' => $objective],
        );
        $checks[] = $publication_result['check'];
      }
      $publication_failed = $publication_result !== NULL && ($publication_result['state'] ?? '') === 'fail';
      $percent = EditorDraftStatusProjection::checkPercent($checks);
      $status = [
        'objective_id' => $objective_id,
        'task_id' => (string) ($objective['task_id'] ?? ''),
        'type' => $objective_type,
        'completion_percent' => $percent,
        'valid' => $failed === NULL && !$publication_failed && !$placement_failed,
        'canonical_source' => $this->canonicalSourceForChecks($checks, 'storyline_derived'),
        'validation_checks' => $checks,
      ];
      if ($failed !== NULL) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'storyline_objective_canonical_invalid',
          'entity_type' => 'objective',
          'entity_id' => $objective_id,
          'completion_percent' => $percent,
          'message' => (string) ($failed['detail'] ?? 'Objective canonical contract is invalid.'),
        ];
      }
      if ($publication_failed && !isset($seen_objective_publication_findings[$objective_id])) {
        $seen_objective_publication_findings[$objective_id] = TRUE;
        $findings[] = [
          'severity' => 'error',
          'code' => 'storyline_objective_published_invalid',
          'entity_type' => 'objective',
          'entity_id' => $objective_id,
          'completion_percent' => $percent,
          'resolution' => 'automated',
          'message' => (string) ($publication_result['check']['detail'] ?? 'Published objective is no longer intact.'),
        ];
      }
      if ($placement_failed && !isset($seen_objective_placement_findings[$objective_id])) {
        $seen_objective_placement_findings[$objective_id] = TRUE;
        $findings[] = [
          'severity' => 'error',
          'code' => 'storyline_objective_placement_invalid',
          'entity_type' => 'objective',
          'entity_id' => $objective_id,
          'task_id' => trim((string) ($objective['task_id'] ?? '')),
          'scene_id' => trim((string) ($placement_facts['scene_id'] ?? $tasks_by_id[trim((string) ($objective['task_id'] ?? ''))]['scene_id'] ?? '')),
          'completion_percent' => $percent,
          'resolution' => 'automated',
          'message' => (string) ($placement_check['detail'] ?? 'Objective placement does not resolve.'),
        ];
      }
      elseif (($placement_check['state'] ?? '') === 'warn' && !isset($seen_objective_placement_findings['warn:' . $objective_id])) {
        $seen_objective_placement_findings['warn:' . $objective_id] = TRUE;
        $placement_resolution = (string) ($placement_facts['resolution'] ?? 'creative');
        if (in_array($placement_resolution, ['automated', 'editorial'], TRUE)) {
          $findings[] = [
            'severity' => 'warning',
            'code' => 'storyline_objective_placement_invalid',
            'entity_type' => 'objective',
            'entity_id' => $objective_id,
            'task_id' => trim((string) ($objective['task_id'] ?? '')),
            'scene_id' => trim((string) ($placement_facts['scene_id'] ?? $tasks_by_id[trim((string) ($objective['task_id'] ?? ''))]['scene_id'] ?? '')),
            'completion_percent' => $percent,
            'resolution' => $placement_resolution,
            'blocks_publish' => FALSE,
            'message' => (string) ($placement_facts['detail'] ?? $placement_check['detail'] ?? 'Objective placement does not resolve.'),
          ];
        }
        else {
          $prompt = (string) ($placement_facts['creative_prompt'] ?? $placement_check['detail'] ?? 'Objective placement needs authored locations.');
          $creative_findings[] = [
            'severity' => 'warning',
            'code' => 'storyline_objective_placement_invalid',
            'finding_code' => 'storyline_objective_placement_invalid',
            'resolution' => 'creative',
            'entity_type' => 'objective',
            'entity_id' => $objective_id,
            'message' => $prompt,
            'prompt' => $prompt,
            'blocks_publish' => FALSE,
          ];
        }
      }
      $objective_statuses[] = $status;
    }
    $task_statuses = [];
    foreach ($tasks as $idx => $task) {
      $task_id = (string) ($task['task_id'] ?? '');
      $playability = $task_id !== '' && is_array($task_playability[$task_id] ?? NULL)
        ? $task_playability[$task_id]
        : NULL;
      if ($playability !== NULL) {
        $base_percent = max(0, min(100, (int) ($playability['completion_percent'] ?? 0)));
        $base_valid = (bool) ($playability['playable'] ?? FALSE);
      }
      else {
        $fields = ['task_id', 'status'];
        $base_percent = (int) round(100 * count(array_filter(
          $fields,
          static fn(string $field): bool => trim((string) ($task[$field] ?? '')) !== '',
        )) / count($fields));
        $base_valid = $base_percent === 100;
      }
      $checks = [];
      $checks[] = $this->structureCanonicalCheck(
        'canon:task:' . $task_id,
        'task',
        $task_id,
        sprintf('Task "%s" canonical contract valid', $task_id),
        array_merge($task_findings[$idx] ?? [], $global_findings),
        sprintf('Task "%s" satisfies its canonical contract.', $task_id),
      );
      foreach ($this->taskCanonicalTargets($task, $process_flow) as $target) {
        $checks[] = $this->canonicalTargetCheck(
          'canon:task:' . $task_id . ':' . $target['family'] . ':' . $target['id'],
          'task',
          $task_id,
          $target['family'],
          $target['id'],
          'storyline_task_target',
        );
      }
      $failed = $this->firstFailedCanonicalCheck($checks);
      $placement_facts = $this->taskPlacementFacts(
        $task,
        $placement_context,
        $failed !== NULL || $global_findings !== [] || $this->definitions === NULL,
      );
      $placement_check = $this->placementCheck('task', $task_id, $placement_facts);
      $checks[] = $placement_check;
      $placement_failed = ($placement_check['state'] ?? '') === 'fail';
      if (!isset($task_placement[$task_id])) {
        $task_placement[$task_id] = $placement_facts;
      }
      $publication_result = NULL;
      if ($task_id !== '') {
        $publication_result = StorylinePublicationCheckProjection::task(
          $publication,
          $task_id,
          $publication_context + ['task' => $task, 'process_flow' => $process_flow],
        );
        $checks[] = $publication_result['check'];
      }
      $publication_failed = $publication_result !== NULL && ($publication_result['state'] ?? '') === 'fail';
      $canonical_percent = EditorDraftStatusProjection::checkPercent($checks);
      $percent = (int) round($base_percent * $canonical_percent / 100);
      $status = [
        'task_id' => $task_id,
        'completion_percent' => $percent,
        'valid' => $base_valid && $failed === NULL && !$publication_failed && !$placement_failed,
        'canonical_source' => $this->canonicalSourceForChecks($checks, 'storyline_derived'),
        'validation_checks' => $checks,
      ];
      if ($failed !== NULL) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'storyline_task_canonical_invalid',
          'entity_type' => 'task',
          'entity_id' => $task_id,
          'completion_percent' => $percent,
          'message' => (string) ($failed['detail'] ?? 'Task canonical contract is invalid.'),
        ];
      }
      if ($publication_failed && !isset($seen_task_publication_findings[$task_id])) {
        $seen_task_publication_findings[$task_id] = TRUE;
        $findings[] = [
          'severity' => 'error',
          'code' => 'storyline_task_published_invalid',
          'entity_type' => 'task',
          'entity_id' => $task_id,
          'completion_percent' => $percent,
          'resolution' => 'automated',
          'message' => (string) ($publication_result['check']['detail'] ?? 'Published task is no longer intact.'),
        ];
      }
      if ($placement_failed && !isset($seen_task_placement_findings[$task_id])) {
        $seen_task_placement_findings[$task_id] = TRUE;
        $findings[] = [
          'severity' => 'error',
          'code' => 'storyline_task_placement_invalid',
          'entity_type' => 'task',
          'entity_id' => $task_id,
          'completion_percent' => $percent,
          'resolution' => 'automated',
          'message' => (string) ($placement_check['detail'] ?? 'Task placement does not resolve.'),
        ];
      }
      elseif (($placement_check['state'] ?? '') === 'warn' && !isset($seen_task_placement_findings['warn:' . $task_id])) {
        $seen_task_placement_findings['warn:' . $task_id] = TRUE;
        $placement_resolution = (string) ($placement_facts['resolution'] ?? 'creative');
        if (in_array($placement_resolution, ['automated', 'editorial'], TRUE)) {
          $findings[] = [
            'severity' => 'warning',
            'code' => 'storyline_task_placement_invalid',
            'entity_type' => 'task',
            'entity_id' => $task_id,
            'completion_percent' => $percent,
            'resolution' => $placement_resolution,
            'blocks_publish' => FALSE,
            'message' => (string) ($placement_facts['detail'] ?? $placement_check['detail'] ?? 'Task placement does not resolve.'),
          ];
        }
        else {
          $prompt = (string) ($placement_facts['creative_prompt'] ?? $placement_check['detail'] ?? 'Task placement needs authored locations.');
          $creative_findings[] = [
            'severity' => 'warning',
            'code' => 'storyline_task_placement_invalid',
            'finding_code' => 'storyline_task_placement_invalid',
            'resolution' => 'creative',
            'entity_type' => 'task',
            'entity_id' => $task_id,
            'message' => $prompt,
            'prompt' => $prompt,
            'blocks_publish' => FALSE,
          ];
        }
      }
      $task_statuses[] = $status;
    }
    $group_percentages = [];
    foreach ($groups as $group => $percentages) {
      $group_percentages[$group] = $percentages === []
        ? 0
        : EditorDraftStatusProjection::averageCompletionPercent($percentages);
    }
    return [
      'completion_percent' => $group_percentages === []
        ? 0
        : EditorDraftStatusProjection::averageCompletionPercent(array_values($group_percentages)),
      'group_completion_percent' => $group_percentages,
      'valid' => array_filter($findings, static fn ($finding): bool => ((string) ($finding['severity'] ?? 'error')) === 'error') === [],
      'dungeons' => $dungeons,
      'rooms' => $room_bindings,
      'unique_rooms' => array_values($rooms),
      'actors' => $actors,
      'items' => $item_statuses ?? [],
      'institutions' => $institution_statuses ?? [],
      'actor_flow' => array_values($actor_flow_facts),
      'institution_flow' => array_values($institution_flow_facts),
      'task_placement' => $task_placement,
      'objective_placement' => $objective_placement,
      'creative_findings' => $creative_findings,
      'objectives' => $objective_statuses,
      'tasks' => $task_statuses,
      'findings' => $findings,
    ];
  }

  private function appendDistrictOwnerFindings(array &$findings, array $status, string $district_id): void {
    if (!is_array($status['findings'] ?? NULL)) {
      throw new \UnexpectedValueException('storyline_dungeon_validation_findings_missing');
    }
    foreach ($status['findings'] as $finding) {
      if (!is_array($finding) || !is_string($finding['severity'] ?? NULL)) {
        throw new \UnexpectedValueException('storyline_dungeon_validation_finding_invalid');
      }
      if ($finding['severity'] !== 'error') {
        continue;
      }
      if (!is_string($finding['code'] ?? NULL) || !is_string($finding['message'] ?? NULL)) {
        throw new \UnexpectedValueException('storyline_dungeon_validation_finding_invalid');
      }
      $findings[] = $finding + [
        'source_owner' => 'DungeonEditorService',
        'storyline_district_id' => $district_id,
        'guidance_route' => 'dungeon_editor',
      ];
    }
  }

  protected function roomHierarchyStatus(string $room_id): array {
    $room_editor = new RoomEditorService(
      $this->database,
      $this->currentUser,
      $this->uuid,
      $this->definitions ?? throw new \LogicException('storyline_room_validation_definitions_unavailable'),
      NULL,
      NULL,
      isset($this->warningReview) ? $this->warningReview : NULL,
      $this->imageValidation,
    );
    return $room_editor->lastValidationStatus($room_id, 'publication');
  }

  protected function dungeonHierarchyStatus(string $dungeon_id): array {
    if ($this->draftValidator === NULL || $this->definitions === NULL) {
      throw new \LogicException('storyline_dungeon_validation_dependencies_unavailable');
    }
    $dungeon_editor = new DungeonEditorService(
      $this->database,
      $this->currentUser,
      $this->uuid,
      $this->draftValidator,
      $this->definitions,
      NULL,
      NULL,
      $this,
      isset($this->warningReview) ? $this->warningReview : NULL,
      $this->imageValidation,
    );
    return $dungeon_editor->lastValidationStatus($dungeon_id, 'publication');
  }

  protected function dungeonEditorForValidation(): DungeonEditorService {
    if ($this->draftValidator === NULL || $this->definitions === NULL) {
      throw new \LogicException('storyline_world_validation_dependencies_unavailable');
    }
    return new DungeonEditorService(
      $this->database,
      $this->currentUser,
      $this->uuid,
      $this->draftValidator,
      $this->definitions,
      NULL,
      NULL,
      $this,
      isset($this->warningReview) ? $this->warningReview : NULL,
      $this->imageValidation,
    );
  }

  /**
   * Requires an explicit entry location attached to this storyline's districts.
   *
   * @return array{findings: array<int, array<string, mixed>>, district_id: string}
   */
  private function entryLocationStatus(array $draft): array {
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $storyline_id = (string) ($payload['storyline_id'] ?? '');
    $entry = trim((string) ($payload['entry_location_id'] ?? ''));
    if ($entry === '') {
      $authored_spatial_content = array_filter([
        ...array_filter((array) ($payload['process_flow']['chapters'] ?? []), 'is_array'),
        ...array_filter((array) ($payload['process_flow']['scenes'] ?? []), 'is_array'),
        ...array_filter((array) ($payload['process_flow']['tasks'] ?? []), 'is_array'),
        ...array_filter((array) ($payload['process_flow']['objectives'] ?? []), 'is_array'),
        ...array_filter((array) ($payload['objects']['dungeons']['generation_specs'] ?? []), 'is_array'),
        ...array_filter((array) ($payload['objects']['rooms']['generation_specs'] ?? []), 'is_array'),
      ]) !== [];
      if (!$authored_spatial_content) {
        return ['findings' => [], 'district_id' => ''];
      }
      return [
        'findings' => [[
          'severity' => 'error',
          'code' => 'storyline_entry_location_missing',
          'message' => 'Needed: an Entry location for this storyline. Recommendation: attach a district in Step 5 (Districts), choose its district or one of its rooms as the Entry location, then open that district in the District Editor, right-click the tactical hex where the party starts, and check "Campaign start location".',
          'entity_type' => 'storyline',
          'entity_id' => $storyline_id,
          'path' => '/entry_location_id',
        ]],
        'district_id' => '',
      ];
    }
    $districts = [];
    foreach ((array) ($payload['objects']['dungeons']['generation_specs'] ?? []) as $spec) {
      if (!is_array($spec)) {
        continue;
      }
      $id = trim((string) ($spec['dungeon_id'] ?? ''));
      if ($id !== '') {
        $districts[$id] = empty($spec['optional']);
      }
    }
    foreach ((array) ($payload['objects']['rooms']['generation_specs'] ?? []) as $spec) {
      if (!is_array($spec) || trim((string) ($spec['room_id'] ?? '')) !== $entry) {
        continue;
      }
      $district_id = trim((string) ($spec['dungeon_id'] ?? ''));
      if ($district_id !== '' && ($districts[$district_id] ?? FALSE)) {
        return ['findings' => [], 'district_id' => $district_id];
      }
    }
    if (!empty($districts[$entry])) {
      return ['findings' => [], 'district_id' => $entry];
    }
    return [
      'findings' => [[
        'severity' => 'error',
        'code' => 'storyline_entry_location_invalid',
        'message' => sprintf(
          'Needed: the Entry location "%s" must be an attached required district or one of its rooms. Recommendation: attach the district that contains the party starting point in Step 5 (Districts), then choose that district or one of its rooms as the Entry location.',
          $entry,
        ),
        'entity_type' => 'storyline',
        'entity_id' => $storyline_id,
        'path' => '/entry_location_id',
      ]],
      'district_id' => '',
    ];
  }

  /**
   * Requires a Campaign start location on the entry district draft or publication.
   *
   * @return array<int, array<string, mixed>>
   */
  private function districtStartLocationStatus(string $district_id): array {
    if ($district_id === '') {
      return [];
    }
    $status = $this->dungeonEditorForValidation()->districtStartLocation($district_id);
    $start = is_array($status['start_location'] ?? NULL) ? $status['start_location'] : [];
    $hex = trim((string) ($start['tactical_hex_id'] ?? ''));
    if ($hex !== '') {
      return [];
    }
    return [[
      'severity' => 'error',
      'code' => 'district_campaign_start_location_missing',
      'message' => sprintf(
        'Needed: a Campaign start location on district "%s" so this storyline can start the party there. Recommendation: open district "%s" in the District Editor, right-click the tactical hex where the party starts, and check "Campaign start location".',
        $district_id,
        $district_id,
      ),
      'entity_type' => 'district',
      'entity_id' => $district_id,
      'path' => '/objects/dungeons/generation_specs',
    ]];
  }

  private function worldPlacementStatus(array $draft): array {
    $dungeon_editor = $this->dungeonEditorForValidation();
    $rows = [];
    $findings = [];
    $district_ids = [];
    $primary_district_id = self::primaryDistrictId((array) ($draft['payload'] ?? []));
    foreach ($dungeon_editor->listDungeons() as $dungeon) {
      if (($dungeon['kind'] ?? NULL) === 'district') {
        $district_ids[(string) ($dungeon['dungeon_id'] ?? '')] = TRUE;
      }
    }
    foreach ($dungeon_editor->listDrafts(NULL) as $dungeon) {
      if (($dungeon['kind'] ?? NULL) === 'district') {
        $district_ids[(string) ($dungeon['dungeon_id'] ?? '')] = TRUE;
      }
    }
    foreach ((array) ($draft['payload']['objects']['dungeons']['generation_specs'] ?? []) as $spec) {
      if (!is_array($spec)) {
        continue;
      }
      $id = trim((string) ($spec['dungeon_id'] ?? ''));
      if ($id === '') {
        continue;
      }
      if (!isset($district_ids[$id])) {
        continue;
      }
      $placement = $dungeon_editor->districtWorldPlacement($id);
      $placed = (bool) $placement['placed'];
      $canonical = (bool) $placement['canonical_mapping'];
      $required = $id === $primary_district_id;
      if ($required && !$placed) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'world_district_not_placed',
          'message' => sprintf('District "%s" has no canonical world/layer placement.', $id),
          'dungeon_id' => $id,
        ];
      }
      elseif ($required && !$canonical) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'world_district_mapping_conflict',
          'message' => sprintf(
            'District "%s" conflicts with %s at the same world, level, and map cell.',
            $id,
            implode(', ', $placement['conflicts']),
          ),
          'dungeon_id' => $id,
        ];
      }
      $rows[] = [
        'dungeon_id' => $id,
        'primary' => $required,
        'required' => $required,
        'placed' => $placed,
        'canonical_mapping' => $canonical,
        'completion_percent' => ($placed ? 50 : 0) + ($canonical ? 50 : 0),
        'world_id' => $placement['world_id'],
        'level_id' => $placement['level_id'],
        'map_context_id' => $placement['map_context_id'],
        'h3_cell' => $placement['h3_cell'],
        'conflicts' => $placement['conflicts'],
      ];
    }
    $required_rows = array_values(array_filter($rows, static fn(array $row): bool => $row['required']));
    $placed = $required_rows !== [] && count(array_filter($required_rows, static fn(array $row): bool => $row['placed'])) === count($required_rows);
    $canonical = $required_rows !== [] && count(array_filter($required_rows, static fn(array $row): bool => $row['canonical_mapping'])) === count($required_rows);
    return [
      'completion_percent' => $required_rows === []
        ? 0
        : EditorDraftStatusProjection::averageCompletionPercent(array_column($required_rows, 'completion_percent')),
      'placed' => $placed,
      'canonical_mapping' => $canonical,
      'valid' => $placed && $canonical,
      'districts' => $rows,
      'findings' => $findings,
    ];
  }

  private static function primaryDistrictId(array $payload): string {
    $specs = array_values(array_filter(
      (array) ($payload['objects']['dungeons']['generation_specs'] ?? []),
      static fn(mixed $spec): bool => is_array($spec) && empty($spec['optional']),
    ));
    $ids = array_values(array_filter(array_map(
      static fn(array $spec): string => trim((string) ($spec['dungeon_id'] ?? '')),
      $specs,
    )));
    $entry = trim((string) ($payload['entry_location_id'] ?? ''));
    return $entry !== '' && in_array($entry, $ids, TRUE) ? $entry : ($ids[0] ?? '');
  }

  private function actorHierarchyStatus(array $spec): array {
    $actor_id = trim((string) ($spec['actor_id'] ?? ''));
    $character_id = (int) ($spec['character_id'] ?? 0);
    if ($character_id < 1 || $this->characters === NULL) {
      return [
        'actor_id' => $actor_id,
        'valid' => FALSE,
        'completion_percent' => 0,
        'code' => 'actor_sheet_missing',
        'message' => sprintf('Actor "%s" has no linked character sheet.', $actor_id),
      ];
    }
    try {
      $validation = $this->characters->lastValidationStatus($character_id);
    }
    catch (\OutOfBoundsException | \UnexpectedValueException) {
      return [
        'actor_id' => $actor_id,
        'valid' => FALSE,
        'completion_percent' => 0,
        'code' => 'actor_sheet_missing',
        'message' => sprintf('Actor "%s" links to a missing or inaccessible character sheet.', $actor_id),
      ];
    }
    return [
      'actor_id' => $actor_id,
      'character_id' => $character_id,
      'valid' => $validation['valid'] === TRUE,
      'completion_percent' => (int) ($validation['completion_percent'] ?? 0),
      'error_count' => (int) ($validation['error_count'] ?? 0),
      'warning_count' => (int) ($validation['warning_count'] ?? 0),
      'validated_at' => $validation['validated_at'],
      'validation_revision' => $validation['validation_revision'],
    ];
  }

  /**
   * Structural and validation checks for journal, task, and objective flow.
   *
   * Presence alone is not completion: task objective links, objective action
   * contracts, unlock references, and progression validation findings count.
   *
   * @return array{checks: array<string, array{label: string, complete: bool, detail: string}>, metrics: array<string, int>}
   *   Checks keyed by checklist id, plus stage metrics.
   */
  private function stageTwoFlowChecks(array $draft, array $validation): array {
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $rows = static fn(mixed $value): array => array_values(array_filter((array) $value, 'is_array'));
    $scenes = $this->sceneRowsFromFlow($flow);
    $tasks = $rows($flow['tasks'] ?? []);
    $objectives = $rows($flow['objectives'] ?? []);
    $choices = $rows($flow['branch_choices'] ?? []);
    $deferred = self::deferredChecksForDraft($draft);
    $checks = [];
    $metrics = [
      'tasks_with_objectives' => 0,
      'invalid_objectives' => 0,
      'unlinked_objectives' => 0,
      'flow_validation_errors' => 0,
      'flow_validation_warnings' => 0,
    ];
    if ($scenes === [] && $tasks === [] && $objectives === [] && $choices === []) {
      return ['checks' => $checks, 'metrics' => $metrics];
    }

    $scene_ids = [];
    $valid_scenes = 0;
    foreach ($scenes as $scene) {
      $scene_id = trim((string) ($scene['scene_id'] ?? ''));
      if ($scene_id !== '') {
        $scene_ids[$scene_id] = TRUE;
      }
      $complete = $scene_id !== '';
      foreach (['chapter_id', 'title', 'summary'] as $field) {
        $complete = $complete && trim((string) ($scene[$field] ?? '')) !== '';
      }
      if ($complete) {
        $valid_scenes++;
      }
    }
    if ($scenes !== []) {
      $checks['flow_scene_rows'] = [
        'label' => 'Every scene has an ID, chapter, title, and summary',
        'complete' => $valid_scenes === count($scenes),
        'detail' => sprintf('%d/%d complete', $valid_scenes, count($scenes)),
      ];
    }

    $task_ids = [];
    $valid_tasks = 0;
    foreach ($tasks as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id === '') {
        continue;
      }
      $duplicate = isset($task_ids[$task_id]);
      $task_ids[$task_id] = TRUE;
      if (!$duplicate
        && trim((string) ($task['chapter_id'] ?? '')) !== ''
        && trim((string) ($task['scene_id'] ?? '')) !== '') {
        $valid_tasks++;
      }
    }
    $task_scene_links = 0;
    foreach ($tasks as $task) {
      if (isset($scene_ids[trim((string) ($task['scene_id'] ?? ''))])) {
        $task_scene_links++;
      }
    }
    if ($tasks !== []) {
      $checks['flow_task_rows'] = [
        'label' => 'Every task has a unique ID, chapter, and scene',
        'complete' => $valid_tasks === count($tasks) && count($task_ids) > 0,
        'detail' => sprintf('%d/%d complete', $valid_tasks, count($tasks)),
      ];
      $checks['flow_task_scene_links'] = [
        'label' => 'Every task points at an authored journal scene',
        'complete' => $task_scene_links === count($tasks),
        'detail' => sprintf('%d/%d linked', $task_scene_links, count($tasks)),
      ];
    }

    $unlock_refs = 0;
    $dangling_refs = 0;
    foreach ($tasks as $task) {
      foreach (['unlocks_after', 'unlocks_to'] as $field) {
        $value = $task[$field] ?? NULL;
        $refs = is_array($value) ? $value : (is_string($value) ? explode(',', $value) : []);
        foreach ($refs as $ref) {
          $ref = trim((string) $ref);
          if ($ref === '') {
            continue;
          }
          $unlock_refs++;
          if (!isset($task_ids[$ref])) {
            $dangling_refs++;
          }
        }
      }
    }
    if ($unlock_refs > 0) {
      $checks['flow_task_unlocks'] = [
        'label' => 'Every task unlock points at an authored task',
        'complete' => $dangling_refs === 0,
        'detail' => sprintf('%d/%d resolved', $unlock_refs - $dangling_refs, $unlock_refs),
      ];
    }

    $objective_ids = [];
    $objectives_by_task = [];
    $unlinked_objectives = 0;
    $valid_objective_links = 0;
    foreach ($objectives as $objective) {
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      $objective_id_ok = $objective_id !== '' && !isset($objective_ids[$objective_id]);
      if ($objective_id !== '') {
        $objective_ids[$objective_id] = TRUE;
      }
      $task_id = trim((string) ($objective['task_id'] ?? ''));
      $task_ok = $task_id !== '' && isset($task_ids[$task_id]);
      if ($task_ok) {
        $objectives_by_task[$task_id] = ($objectives_by_task[$task_id] ?? 0) + 1;
      }
      else {
        $unlinked_objectives++;
      }
      if ($objective_id_ok && $task_ok) {
        $valid_objective_links++;
      }
    }
    if ($tasks !== []) {
      $tasks_with_objectives = count(array_filter(
        array_keys($task_ids),
        static fn(int|string $task_id): bool => ($objectives_by_task[$task_id] ?? 0) > 0,
      ));
      $metrics['tasks_with_objectives'] = $tasks_with_objectives;
      $checks['flow_tasks_have_objectives'] = [
        'label' => 'Every task has at least one objective',
        'complete' => $task_ids !== [] && $tasks_with_objectives === count($task_ids),
        'detail' => sprintf('%d/%d', $tasks_with_objectives, count($task_ids)),
      ];
    }
    if ($objectives !== []) {
      $metrics['unlinked_objectives'] = $unlinked_objectives;
      $checks['flow_objective_links'] = [
        'label' => 'Every objective belongs to one task with a unique ID',
        'complete' => $valid_objective_links === count($objectives),
        'detail' => sprintf('%d/%d linked', $valid_objective_links, count($objectives)),
      ];

      if ($this->objectiveTypes === NULL) {
        throw new \LogicException('storyline_objective_type_service_missing');
      }
      $types = $this->objectiveTypes;
      $builder = new StorylineQuestRecordBuilder($types, $this->dependencyProjection());
      $valid_contracts = 0;
      $valid_actions = 0;
      foreach ($objectives as $objective) {
        $contract_ok = trim((string) ($objective['description'] ?? '')) !== '';
        try {
          if ($builder->rowErrors($objective) !== []) {
            $contract_ok = FALSE;
          }
        }
        catch (\LogicException) {
          $contract_ok = FALSE;
        }
        if ($contract_ok) {
          $valid_contracts++;
        }
        $type = strtolower(trim((string) ($objective['type'] ?? '')));
        if ($type === 'composite') {
          $children = $objective['children'] ?? NULL;
          if ($contract_ok && is_array($children) && $children !== []) {
            $valid_actions++;
          }
          continue;
        }
        $anchor_fields = match ($type) {
          'collect' => ['item', 'target', 'location_id', 'location'],
          'escort' => ['destination', 'destination_id', 'location_id', 'location'],
          'explore' => ['location_id', 'location'],
          'kill', 'investigate', 'interact' => ['target', 'location_id', 'location'],
          default => [],
        };
        $has_anchor = FALSE;
        foreach ($anchor_fields as $field) {
          if (trim((string) ($objective[$field] ?? '')) !== '') {
            $has_anchor = TRUE;
            break;
          }
        }
        if ($has_anchor && trim((string) ($objective['next_step'] ?? '')) !== '') {
          $valid_actions++;
        }
      }
      $metrics['invalid_objectives'] = count($objectives) - $valid_contracts;
      $checks['flow_objective_contracts'] = [
        'label' => 'Every objective has a valid type, description, and completion contract',
        'complete' => $valid_contracts === count($objectives),
        'detail' => sprintf('%d/%d valid', $valid_contracts, count($objectives)),
      ];
      $checks['flow_objective_actions'] = [
        'label' => 'Every objective names a player action and an anchor',
        'complete' => $valid_actions === count($objectives),
        'detail' => sprintf('%d/%d actionable', $valid_actions, count($objectives)),
      ];
    }

    if ($choices !== []) {
      $trigger_types = ['player_choice', 'action', 'objective_result', 'skill_result', 'actor_state', 'environment_state', 'item_state', 'timer', 'gm_decision'];
      $when_subjects = ['institution', 'actor', 'task'];
      $when_measures = ['members_lost', 'dead', 'fled', 'lost', 'completed', 'failed', 'superseded'];
      $valid_choices = 0;
      foreach ($choices as $choice) {
        $source_task_id = trim((string) ($choice['source_task_id'] ?? ''));
        $target_task_id = trim((string) ($choice['target_task_id'] ?? ''));
        $target_scene_id = trim((string) ($choice['target_scene_id'] ?? ''));
        $trigger = is_array($choice['trigger'] ?? NULL) ? $choice['trigger'] : [];
        $effects = is_array($choice['effects'] ?? NULL) ? $choice['effects'] : [];
        $terminal = $choice['terminal'] ?? FALSE;
        $trigger_ok = in_array($trigger['type'] ?? '', $trigger_types, TRUE)
          && trim((string) ($trigger['condition'] ?? '')) !== ''
          && trim((string) ($trigger['source_id'] ?? '')) !== '';
        if ($trigger_ok && array_key_exists('when', $trigger)) {
          $when = is_array($trigger['when']) ? $trigger['when'] : [];
          $trigger_ok = in_array($when['subject_type'] ?? '', $when_subjects, TRUE)
            && trim((string) ($when['subject_id'] ?? '')) !== ''
            && in_array($when['measure'] ?? '', $when_measures, TRUE)
            && (($when['subject_type'] ?? '') !== 'institution' || ($when['measure'] ?? '') === 'members_lost')
            && (($when['subject_type'] ?? '') !== 'actor' || in_array($when['measure'] ?? '', ['dead', 'fled', 'lost'], TRUE))
            && (($when['subject_type'] ?? '') !== 'task' || in_array($when['measure'] ?? '', ['completed', 'failed', 'superseded'], TRUE));
          if ($trigger_ok && array_key_exists('at_least', $when)) {
            $at_least = $when['at_least'];
            $trigger_ok = ($when['measure'] ?? '') === 'members_lost'
              && is_numeric($at_least)
              && (float) $at_least >= 0
              && (float) $at_least <= 1;
          }
        }
        $effects_ok = trim((string) ($effects['summary'] ?? '')) !== ''
          && is_array($effects['actors'] ?? NULL)
          && is_array($effects['environment'] ?? NULL)
          && is_array($effects['storyline'] ?? NULL);
        $row_ok = array_key_exists('source_task_id', $choice)
          && trim((string) ($choice['decision_id'] ?? '')) !== ''
          && trim((string) ($choice['choice_id'] ?? '')) !== ''
          && trim((string) ($choice['label'] ?? '')) !== ''
          && $trigger_ok
          && $effects_ok
          && ($source_task_id === '' || isset($task_ids[$source_task_id]))
          && ($target_task_id === '' || $target_task_id === $source_task_id || isset($task_ids[$target_task_id]) || $terminal === TRUE || $terminal === 'true' || $terminal === '1')
          && ($target_scene_id === '' || isset($scene_ids[$target_scene_id]));
        if ($row_ok) {
          $valid_choices++;
        }
      }
      $checks['flow_choice_contracts'] = [
        'label' => 'Every branch choice has a source task, schema-valid trigger, and effects',
        'complete' => $valid_choices === count($choices),
        'detail' => sprintf('%d/%d complete', $valid_choices, count($choices)),
      ];
    }

    $progression_stage_keys = [
      'questline_progression',
      'narrative_analysis',
      'navigation_progression',
      'objective_control_chain',
      'task_contracts',
      'objective_playability',
      'authored_questline_edges',
    ];
    $normalize = static function (string $message): string {
      $normalized = trim($message);
      $normalized = preg_replace('/^\[[A-Z0-9_]+\]\s*/', '', $normalized) ?? $normalized;
      $normalized = preg_replace('/^[A-Z][A-Z0-9_]{2,}\s*:\s*/', '', $normalized) ?? $normalized;
      return strtolower(trim($normalized));
    };
    $error_messages = [];
    $warning_messages = [];
    $fallback_errors = 0;
    $fallback_warnings = 0;
    $has_progression_stages = FALSE;
    if (array_key_exists('validation_bindings', $validation)) {
      $has_progression_stages = TRUE;
      try {
        $profile = ($validation['profile'] ?? 'editing') === 'publication' ? 'publication' : 'editing';
        $structural = $this->structureValidator()->validateDraft($this->draftForStructureValidator($draft), $profile);
        foreach ((array) ($structural['findings'] ?? []) as $finding) {
          if (!is_array($finding)) {
            continue;
          }
          $message = trim((string) ($finding['message'] ?? ''));
          if ($message === '') {
            continue;
          }
          if (isset($deferred['flow_validation'])
            || self::findingCoveredByDeferredCheck('structure', $message, (string) ($finding['code'] ?? ''), $deferred)) {
            continue;
          }
          $severity = strtolower(trim((string) ($finding['severity'] ?? 'error')));
          if ($severity === 'error') {
            $error_messages[$normalize($message)] ??= $message;
          }
          elseif ($severity === 'warning') {
            $warning_messages[$normalize($message)] ??= $message;
          }
        }
      }
      catch (\Throwable $exception) {
        $error_messages[$normalize($exception->getMessage())] = 'Draft validation refresh failed: ' . $exception->getMessage();
      }
    }
    foreach ((array) ($validation['stages'] ?? []) as $key => $stage) {
      if (!is_array($stage)) {
        continue;
      }
      $stage_key = (string) ($stage['stage'] ?? (is_string($key) ? $key : ''));
      if (!in_array($stage_key, $progression_stage_keys, TRUE)) {
        continue;
      }
      $has_progression_stages = TRUE;
      $stage_errors = [];
      $stage_warnings = [];
      foreach ((array) ($stage['errors'] ?? []) as $message) {
        if (is_string($message) && trim($message) !== ''
          && !self::findingCoveredByDeferredCheck($stage_key, $message, '', $deferred)) {
          $stage_errors[$normalize($message)] ??= trim($message);
        }
      }
      foreach ((array) ($stage['warnings'] ?? []) as $message) {
        if (is_string($message) && trim($message) !== ''
          && !self::findingCoveredByDeferredCheck($stage_key, $message, '', $deferred)) {
          $stage_warnings[$normalize($message)] ??= trim($message);
        }
      }
      foreach ((array) ($stage['findings'] ?? []) as $finding) {
        if (!is_array($finding)) {
          continue;
        }
        $message = trim((string) ($finding['message'] ?? ''));
        if ($message === ''
          || self::findingCoveredByDeferredCheck($stage_key, $message, (string) ($finding['code'] ?? ''), $deferred)) {
          continue;
        }
        $severity = strtolower(trim((string) ($finding['severity'] ?? '')));
        if ($severity === 'error') {
          $stage_errors[$normalize($message)] ??= $message;
        }
        elseif ($severity === 'warning') {
          $stage_warnings[$normalize($message)] ??= $message;
        }
      }
      if ($stage_errors === [] && (int) ($stage['error_count'] ?? 0) > 0) {
        $fallback_errors++;
      }
      if ($stage_warnings === [] && (int) ($stage['warning_count'] ?? 0) > 0) {
        $fallback_warnings++;
      }
      $error_messages += $stage_errors;
      $warning_messages += $stage_warnings;
    }
    if ($has_progression_stages) {
      $warning_messages = array_diff_key($warning_messages, $error_messages);
      $accepted_messages = [];
      if (isset($this->warningReview) && $this->warningReview !== NULL) {
        foreach ($this->warningReview->warnings('storyline', (string) ($draft['draft_id'] ?? ''), $validation) as $warning) {
          if (!empty($warning['accepted'])) {
            $accepted_messages[$normalize((string) ($warning['message'] ?? ''))] = TRUE;
          }
        }
      }
      $open_warnings = array_diff_key($warning_messages, $accepted_messages);
      $error_count = count($error_messages) + $fallback_errors;
      $open_warning_count = count($open_warnings) + $fallback_warnings;
      $accepted_count = count(array_intersect_key($accepted_messages, $warning_messages));
      $metrics['flow_validation_errors'] = $error_count;
      $metrics['flow_validation_warnings'] = $open_warning_count;
      $checks['flow_validation'] = [
        'label' => 'Progression validation reports no open errors or warnings',
        'complete' => $error_count === 0 && $open_warning_count === 0,
        'detail' => sprintf('%d error(s), %d open warning(s), %d accepted', $error_count, $open_warning_count, $accepted_count),
      ];
    }

    foreach ($checks as $check_id => &$check) {
      if (isset($deferred[$check_id])) {
        $check['complete'] = TRUE;
        $check['deferred'] = TRUE;
        $check['detail'] = 'warning deferred';
      }
    }
    unset($check);

    return ['checks' => $checks, 'metrics' => $metrics];
  }

  /**
   * Builds one status projection shared by the GM and Storyline Builder UI.
   */
  public function summarizeDraftState(array $draft, array $validation): array {
    $review = isset($this->warningReview)
      ? $this->warningReview?->summary('storyline', $draft, $validation) ?? []
      : [];
      $reviewable_warnings = isset($this->warningReview)
        ? $this->warningReview->warnings('storyline', (string) ($draft['draft_id'] ?? ''), $validation)
        : [];
      $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
      $process_flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
      $objects = is_array($payload['objects'] ?? NULL) ? $payload['objects'] : [];
      $narrative = $this->narrativeArchitectureStatus($process_flow['narrative_architecture'] ?? []);
      $deferred = array_fill_keys($narrative['deferred_checks'], TRUE);
      $institution_reference_groups = self::institutionReferenceWarningGroups();
      $deferred_warning_codes = [];
      foreach (self::deferrableWarningCodeChecks() as $code => $check_ids) {
        foreach ($check_ids as $check_id) {
          if (isset($deferred[$check_id])) {
            $deferred_warning_codes[] = $code;
            break;
          }
        }
      }
      $deferred_warning_codes = array_values(array_unique($deferred_warning_codes));
      $completion_review_rows = array_map(
        static function (array $row) use ($deferred, $deferred_warning_codes): array {
          $code = (string) ($row['code'] ?? '');
          if (in_array($code, $deferred_warning_codes, TRUE)) {
            $row['deferred'] = TRUE;
            return $row;
          }
          foreach (self::deferredChecksForWarningFinding(
            (string) ($row['stage'] ?? ''),
            (string) ($row['message'] ?? ''),
            $code,
          ) as $check_id) {
            if (isset($deferred[$check_id])) {
              $row['deferred'] = TRUE;
              break;
            }
          }
          return $row;
        },
        $reviewable_warnings,
      );
      $completion_review_fraction = $completion_review_rows === []
        ? NULL
        : (float) count(array_filter(
          $completion_review_rows,
          static fn(array $row): bool => !empty($row['accepted']) || !empty($row['deferred']),
        )) / count($completion_review_rows);
      $deferred_unaccepted_warning_count = count(array_filter(
        $completion_review_rows,
        static fn(array $row): bool => !empty($row['deferred']) && empty($row['accepted']),
      ));
      $rows = static fn(mixed $value): array => array_values(array_filter((array) $value, 'is_array'));
      $decision_choice_counts = [];
      foreach ($rows($process_flow['branch_choices'] ?? []) as $choice) {
        $decision_id = trim((string) ($choice['decision_id'] ?? ''));
        if ($decision_id !== '') {
          $decision_choice_counts[$decision_id] = ($decision_choice_counts[$decision_id] ?? 0) + 1;
        }
      }
      $counts = [
        'scenes' => count($this->sceneRowsFromFlow($process_flow)),
        'tasks' => count($rows($process_flow['tasks'] ?? [])),
        'choices' => count($rows($process_flow['branch_choices'] ?? [])),
        'decisions' => count($decision_choice_counts),
        'objectives' => count($rows($process_flow['objectives'] ?? [])),
        'conflicts' => count($rows($process_flow['conflicts'] ?? [])),
        'actors' => count($rows($objects['actors']['generation_specs'] ?? [])),
        'dungeons' => count($rows($objects['dungeons']['generation_specs'] ?? [])),
        'rooms' => count($rows($objects['rooms']['generation_specs'] ?? [])),
        'items' => count($rows($objects['items']['generation_specs'] ?? [])),
        'institutions' => count($rows($objects['institutions'] ?? [])),
        'narrative_beats_complete' => $narrative['beats_complete'],
        'adventure_requirements_complete' => $narrative['requirements_complete'],
        'progression_checks_deferred' => count($deferred),
      ];
      $pending_item_ids = self::pendingPublicationItemIds(
        $payload,
        $validation,
        $this->pendingPublicationStorylineId($payload, $validation),
      );
      $pending_items_count = count(array_filter(
        $rows($objects['items']['generation_specs'] ?? []),
        static function (array $row) use ($pending_item_ids): bool {
          $item_id = trim((string) ($row['item_id'] ?? ''));
          return $item_id !== '' && isset($pending_item_ids[$item_id]);
        },
      ));
      $all_have = static function (array $records, array $fields): bool {
        if ($records === []) {
          return FALSE;
        }
        foreach ($records as $record) {
          foreach ($fields as $field) {
            if (trim((string) ($record[$field] ?? '')) === '') {
              return FALSE;
            }
          }
        }
        return TRUE;
      };
      $checklist = [];
      $recommendations = self::checklistRecommendations();
      $deferrable_progress = array_fill_keys(self::deferrableProgressChecks(), TRUE);
      $add = static function (string $id, string $label, bool $complete, string $group, string $detail = '') use (&$checklist, $deferred, $deferrable_progress, $recommendations): void {
        $is_deferred = isset($deferred[$id]);
        $complete = $complete || $is_deferred;
        $checklist[] = compact('id', 'label', 'complete', 'group', 'detail') + [
          'deferred' => $is_deferred,
          'deferrable' => isset($deferrable_progress[$id]),
          'recommendation' => $recommendations[$id] ?? '',
        ];
      };
      foreach ([
        'storyline_id' => 'Storyline ID',
        'title' => 'Title',
        'premise' => 'Premise',
        'description' => 'Description',
        'player_hook' => 'Player hook',
        'ending' => 'Intended ending',
      ] as $field => $label) {
        $add("identity_{$field}", $label, trim((string) ($payload[$field] ?? '')) !== '', 'minimum_content');
      }
      $content = static function (array $labels) use ($add, $counts): void {
        foreach ($labels as $key => $label) {
          $add("content_{$key}", $label, $counts[$key] > 0, 'minimum_content', (string) $counts[$key]);
        }
      };
      $content([
        'scenes' => 'At least one scene',
        'tasks' => 'At least one task',
        'objectives' => 'At least one objective',
        'conflicts' => 'At least one conflict',
        'decisions' => 'At least one branching decision',
      ]);
      // Institutions come before the cast; the cast's ties follow it. A lone
      // cast member has nobody to share an institution with.
      $ties = $this->institutionTieStatus($draft);
      $needs_institutions = $counts['actors'] >= 2;
      $institutions_defined = !$needs_institutions || $counts['institutions'] > 0;
      $institutions_have_members = $ties['institutions_without_members'] === 0;
      $institution_members_check_deferred = isset($deferred['content_institution_members']);
      $institution_members_accepted = !$institution_members_check_deferred
        && isset($this->warningReview)
        && (bool) array_filter(
          $reviewable_warnings,
          static function (array $warning) use ($deferred): bool {
            if (empty($warning['accepted'])) {
              return FALSE;
            }
            $code = (string) ($warning['code'] ?? '');
            $message = (string) ($warning['message'] ?? '');
            if ($code === 'institution_member_missing'
              || str_contains($message, 'institution(s) have no cast member')) {
              return TRUE;
            }
            $check_ids = self::deferredChecksForWarningFinding(
              (string) ($warning['stage'] ?? ''),
              $message,
              $code,
            );
            return in_array('content_institution_members', $check_ids, TRUE);
          },
        );
      $institution_members_deferred = $institution_members_check_deferred || $institution_members_accepted;
      $institutions_have_members = $institutions_have_members || $institution_members_deferred;
      $new_cast_tied = !$needs_institutions || $ties['new_cast_untied'] === 0;
      $add('content_institutions', 'At least one institution', $institutions_defined, 'minimum_content', (string) $counts['institutions']);
      $content(['actors' => 'At least one actor binding']);
      $add(
        'content_institution_members',
        'Every institution has a cast member',
        $institutions_have_members,
        'minimum_content',
        $institution_members_check_deferred
          ? 'warning deferred'
          : ($institution_members_accepted
            ? 'warning accepted'
            : sprintf('%d/%d', $counts['institutions'] - $ties['institutions_without_members'], $counts['institutions'])),
      );
      $add(
        'content_actor_institutions',
        'Every new cast member is tied to an institution',
        $new_cast_tied,
        'minimum_content',
        sprintf('%d/%d', $ties['new_cast'] - $ties['new_cast_untied'], $ties['new_cast']),
      );
      foreach ($institution_reference_groups as $check_id => $group) {
        $matching_warnings = array_values(array_filter(
          $reviewable_warnings,
          static function (array $warning) use ($check_id, $group): bool {
            $code = (string) ($warning['code'] ?? '');
            if (in_array($code, $group['codes'], TRUE)) {
              return TRUE;
            }
            $message = (string) ($warning['message'] ?? '');
            $codes = self::extractFindingCodes($message, $code);
            if (array_intersect($codes, $group['codes']) !== []) {
              return TRUE;
            }
            return in_array(
              $check_id,
              self::deferredChecksForWarningFinding((string) ($warning['stage'] ?? ''), $message, $code),
              TRUE,
            );
          },
        ));
        $open_warnings = count(array_filter(
          $matching_warnings,
          static fn(array $warning): bool => empty($warning['accepted']),
        ));
        $check_deferred = isset($deferred[$check_id]);
        $check_complete = $matching_warnings === [] || $check_deferred || $open_warnings === 0;
        $add(
          $check_id,
          $group['label'],
          $check_complete,
          'minimum_content',
          $check_deferred
            ? 'warning deferred'
            : ($matching_warnings !== [] && $open_warnings === 0
              ? 'warning accepted'
              : sprintf('%d/%d', count($matching_warnings) - $open_warnings, count($matching_warnings))),
        );
      }
      $content([
        'dungeons' => 'At least one district binding',
      ]);
      foreach ($narrative['beat_checks'] as $key => $complete) {
        $add("narrative_beat_{$key}", self::NARRATIVE_BEATS[$key]['label'], $complete, 'minimum_content');
      }
      foreach ($narrative['requirement_checks'] as $key => $complete) {
        $add("adventure_requirement_{$key}", self::ADVENTURE_REQUIREMENTS[$key], $complete, 'minimum_content');
      }
      $room_rows = $rows($objects['rooms']['generation_specs'] ?? []);
      $room_bindings_complete = $room_rows === [] || $all_have(
        $room_rows,
        ['room_id', 'dungeon_id', 'scene_id'],
      );
      $add(
        'content_room_bindings',
        'Every placed room has district and scene bindings',
        $room_bindings_complete,
        'minimum_content',
      );
      $actor_rows = $rows($objects['actors']['generation_specs'] ?? []);
      $actors_without_sheet = count(self::actorSheetFindings($payload));
      $actors_deferred = $actor_rows === [] && isset($deferred['content_actors']);
      $sheets_complete = isset($deferred['content_actor_sheets'])
        || ($actor_rows === []
          ? $actors_deferred
          : $actors_without_sheet === 0);
      $add(
        'content_actor_sheets',
        'Every actor has a current character sheet',
        $sheets_complete,
        'minimum_content',
        sprintf('%d/%d', count($actor_rows) - $actors_without_sheet, count($actor_rows)),
      );
      $items_canonical_complete = isset($deferred['content_items_canonical'])
        || $pending_items_count === 0
        || (isset($deferred['content_items']) && $counts['items'] === 0);
      $add(
        'content_items_canonical',
        'Every item is created canonically and attached',
        $items_canonical_complete,
        'minimum_content',
        isset($deferred['content_items_canonical'])
          ? 'warning deferred'
          : sprintf('%d/%d', max(0, $counts['items'] - $pending_items_count), $counts['items']),
      );
      $flow = $this->stageTwoFlowChecks($draft, $validation);
      foreach ($flow['checks'] as $id => $check) {
        $add($id, $check['label'], $check['complete'], 'validation', $check['detail']);
      }
      $canonical_validation_complete = isset($deferred['canonical_validation'])
        || ($validation['valid'] ?? FALSE) === TRUE;
      $add(
        'canonical_validation',
        'Canonical validation passes',
        $canonical_validation_complete,
        'validation',
        isset($deferred['canonical_validation'])
          ? 'warning deferred'
          : sprintf('%d errors, %d warnings', (int) ($validation['error_count'] ?? 0), (int) ($validation['warning_count'] ?? 0)),
      );
      $hierarchy = is_array($validation['hierarchy'] ?? NULL)
        ? $validation['hierarchy']
        : $this->draftHierarchyStatus($draft, $pending_item_ids);
      $required_district_rows = array_values(array_filter(
        array_filter((array) ($hierarchy['dungeons'] ?? []), 'is_array'),
        static fn(array $row): bool => !empty($row['required']),
      ));
      $room_statuses = is_array($hierarchy['unique_rooms'] ?? NULL)
        ? $hierarchy['unique_rooms']
        : (array) ($hierarchy['rooms'] ?? []);
      $district_completion_sources = array_map(
        static fn(array $row): int => (int) ($row['completion_percent'] ?? 0),
        $required_district_rows,
      );
      foreach ($room_statuses as $room_status) {
        if (is_array($room_status)) {
          $district_completion_sources[] = (int) ($room_status['completion_percent'] ?? 0);
        }
      }
      $district_completion_percent = $district_completion_sources === []
        ? 0
        : EditorDraftStatusProjection::averageCompletionPercent($district_completion_sources);
      $district_publication_complete = $required_district_rows === []
        || count(array_filter(
          $required_district_rows,
          static fn(array $row): bool =>
            ($row['valid'] ?? FALSE) === TRUE
            && ($row['canonical_valid'] ?? FALSE) === TRUE
            && (string) ($row['source'] ?? '') === 'published',
        )) === count($required_district_rows);
      $room_publication_complete = $room_statuses === []
        || count(array_filter(
          $room_statuses,
          static fn(mixed $row): bool => is_array($row)
            && ($row['valid'] ?? FALSE) === TRUE
            && in_array((string) ($row['source'] ?? ''), ['pinned_version', 'published'], TRUE),
        )) === count($room_statuses);
      $world = is_array($validation['world'] ?? NULL)
        ? $validation['world']
        : $this->worldPlacementStatus($draft);
      $world_placement_complete = isset($deferred['world_district_placement'])
        || (bool) ($world['valid'] ?? FALSE);
      $add(
        'world_district_placement',
        'Every district is canonically placed on the world map',
        $world_placement_complete,
        'minimum_content',
        isset($deferred['world_district_placement'])
          ? 'warning deferred'
          : sprintf('%d/%d', count(array_filter((array) ($world['districts'] ?? []), static fn(array $row): bool => $row['canonical_mapping'])), count((array) ($world['districts'] ?? []))),
      );
      $add(
        'district_publication_status',
        'Every required district is published',
        $district_publication_complete,
        'validation',
        $district_publication_complete ? '100% published' : '0% published',
      );
      $storyline_published = (string) ($draft['status'] ?? '') === 'published'
        && trim((string) ($draft['published_template_id'] ?? '')) !== '';
      $item_publication_complete = $pending_items_count === 0;
      $object_publication_attestation = $storyline_published
        && $district_publication_complete
        && $room_publication_complete
        && $item_publication_complete
        ? 'published'
        : 'draft_changes_pending';
      $progression_checks = [
        'content_scenes' => $counts['scenes'] > 0,
        'content_tasks' => $counts['tasks'] > 0,
        'content_objectives' => $counts['objectives'] > 0,
        'content_conflicts' => $counts['conflicts'] > 0,
        'content_decisions' => $counts['decisions'] > 0,
      ];
      foreach ($flow['checks'] as $id => $check) {
        $progression_checks[$id] = $check['complete'];
      }
      foreach ($narrative['beat_checks'] as $key => $complete) {
        $progression_checks["narrative_beat_{$key}"] = $complete;
      }
      foreach ($narrative['requirement_checks'] as $key => $complete) {
        $progression_checks["adventure_requirement_{$key}"] = $complete;
      }
      $hierarchy_items = is_array($hierarchy['items'] ?? NULL) ? $hierarchy['items'] : [];
      $items_validated = count(array_filter(
        $hierarchy_items,
        static fn(mixed $row): bool => is_array($row) && ($row['valid'] ?? FALSE) === TRUE,
      ));
      $items_completion_fraction = ((int) ($hierarchy['group_completion_percent']['items'] ?? 0)) / 100;
      $items_deferred = $counts['items'] === 0 && isset($deferred['content_items']);
      $stage_rows = [
        1 => [
          trim((string) ($payload['storyline_id'] ?? '')) !== '',
          trim((string) ($payload['title'] ?? '')) !== '',
          trim((string) ($payload['description'] ?? '')) !== '',
          trim((string) ($payload['premise'] ?? '')) !== '',
          trim((string) ($payload['player_hook'] ?? '')) !== '',
          trim((string) ($payload['ending'] ?? '')) !== '',
        ],
        2 => array_values(array_diff_key($progression_checks, $deferred)),
        3 => [
          $institutions_defined || isset($deferred['content_institutions']),
          $institutions_have_members || isset($deferred['content_institution_members']),
          $new_cast_tied || isset($deferred['content_actor_institutions']),
        ],
        4 => [
          $counts['actors'] > 0 || $actors_deferred,
          $actor_rows === []
            ? $actors_deferred
            : $all_have($actor_rows, ['contact_id', 'actor_id', 'role', 'display_name']),
          $sheets_complete,
          $actors_deferred
            ? 1
            : ((int) ($hierarchy['group_completion_percent']['actors'] ?? 0)) / 100,
        ],
        5 => [
          $counts['dungeons'] > 0 || isset($deferred['content_dungeons']),
          $room_bindings_complete || isset($deferred['content_room_bindings']),
          isset($deferred['content_scene_district_links']) ? 1 : $district_completion_percent / 100,
          $district_publication_complete,
          $room_publication_complete,
          ($world['placed'] ?? FALSE) || isset($deferred['world_district_placement']),
          ($world['canonical_mapping'] ?? FALSE) || isset($deferred['world_district_placement']),
        ],
        6 => [
          $items_deferred || $counts['items'] > 0,
          $items_deferred || $all_have($rows($objects['items']['generation_specs'] ?? []), ['item_id', 'purpose']),
          $items_deferred || isset($deferred['content_items_canonical']) || ($counts['items'] > 0 && $pending_items_count === 0),
          $items_deferred ? 1 : $items_completion_fraction,
        ],
        7 => EditorDraftStatusProjection::validationChecks(
          $canonical_validation_complete,
          $completion_review_fraction === NULL ? [] : ['warning_review_fraction' => $completion_review_fraction],
        ),
        // Publication is reported via object_publication_attestation and does not reduce authoring completion.
        8 => [
          $canonical_validation_complete,
        ],
      ];
      $stage_labels = [
        1 => 'Identity and premise',
        2 => 'Progression and conflict',
        3 => 'Institutions',
        4 => 'Actors and relationships',
        5 => 'Districts, rooms, and world placement',
        6 => 'Items and prerequisites',
        7 => 'Composition and validation',
        8 => 'Canonical review and creation',
      ];
      $stage_metrics = [
        1 => ['fields_complete' => count(array_filter(array_slice($stage_rows[1], 0, 6))), 'fields_total' => 6],
        2 => array_merge(
          array_intersect_key($counts, array_flip(['scenes', 'tasks', 'objectives', 'conflicts', 'decisions', 'choices'])),
          $flow['metrics'],
          [
            'narrative_beats' => sprintf('%d/%d', $narrative['beats_complete'], $narrative['beats_total']),
            'adventure_requirements' => sprintf('%d/%d', $narrative['requirements_complete'], $narrative['requirements_total']),
            'deferred_checks' => count($deferred),
          ],
        ),
        3 => [
          'institutions' => $counts['institutions'],
          'cast_tied' => sprintf('%d/%d', $ties['cast_tied'], $counts['actors']),
          'stances' => $ties['stances'],
        ],
        4 => [
          'actors' => $counts['actors'],
          'character_sheets' => sprintf('%d/%d', count($actor_rows) - $actors_without_sheet, count($actor_rows)),
        ],
        5 => [
          'dungeons' => $counts['dungeons'],
          'rooms' => $counts['rooms'],
          'districts' => count((array) ($world['districts'] ?? [])),
          'placed' => count(array_filter((array) ($world['districts'] ?? []), static fn(array $row): bool => $row['placed'])),
          'canonical_mappings' => count(array_filter((array) ($world['districts'] ?? []), static fn(array $row): bool => $row['canonical_mapping'])),
          'districts_published' => $district_publication_complete ? '100%' : '0%',
          'rooms_published' => $room_publication_complete ? '100%' : '0%',
        ],
        6 => [
          'items' => $counts['items'],
          'canonical_items' => max(0, $counts['items'] - $pending_items_count),
          'pending_items' => $pending_items_count,
          'items_validated' => sprintf('%d/%d', $items_validated, $counts['items']),
        ],
        7 => ['errors' => (int) ($validation['error_count'] ?? 0), 'warnings' => (int) ($validation['warning_count'] ?? 0)],
        8 => [
          'canonical_valid' => ($validation['valid'] ?? FALSE) === TRUE,
          'storyline_published' => $storyline_published,
          'object_publication_attestation' => $object_publication_attestation,
        ],
      ];
      $stages = [];
      foreach ($stage_rows as $stage => $checks) {
        $done = EditorDraftStatusProjection::completeChecks($checks);
        $stages[] = [
          'stage' => $stage,
          'label' => $stage_labels[$stage],
          'completion_percent' => EditorDraftStatusProjection::stagePercent($checks),
          'complete' => $done === count($checks),
          'complete_checks' => $done,
          'total_checks' => count($checks),
          'metrics' => $stage_metrics[$stage],
        ];
      }
      $applicable_checklist = array_filter($checklist, static fn(array $item): bool => !$item['deferred']);
      $completed = count(array_filter($applicable_checklist, static fn(array $item): bool => $item['complete']));
      $completion_percent = EditorDraftStatusProjection::eightStageCompletionPercent($stages);
      $missing_content = self::orderedMissingContent(array_values(array_map(
        static fn(array $item): string => $item['label'],
        array_filter($checklist, static fn(array $item): bool => $item['group'] === 'minimum_content' && !$item['complete'] && !$item['deferred']),
      )));
      $current_stage = 8;
      foreach ($stage_rows as $stage => $checks) {
        if ($stage <= 7 && EditorDraftStatusProjection::completeChecks($checks) !== count($checks)) {
          $current_stage = $stage;
          break;
        }
      }
      $warning_count = (int) ($validation['warning_count'] ?? 0);

    $result = [
        'schema_version' => 'storyline-draft-status-v1',
        'draft_id' => (string) ($draft['draft_id'] ?? ''),
        'revision' => (int) ($draft['revision'] ?? 0),
        'status' => (string) ($draft['status'] ?? ''),
        'completion_percent' => $completion_percent,
        'completion_scope' => 'authoring',
        'object_publication_attestation' => $object_publication_attestation,
        'completed_checks' => $completed,
        'total_checks' => count($applicable_checklist),
        'deferred_checks' => count($deferred),
        'canonical_valid' => ($validation['valid'] ?? FALSE) === TRUE,
        'error_count' => (int) ($validation['error_count'] ?? 0),
        'warning_count' => (int) ($validation['warning_count'] ?? 0),
        'pending_publication' => array_values((array) ($validation['pending_publication'] ?? [])),
        'primary_district_id' => self::primaryDistrictId($draft['payload'] ?? []),
        'current_stage' => $current_stage,
        'counts' => $counts,
        'stages' => $stages,
        'missing_content' => $missing_content,
        'checklist' => $checklist,
        'hierarchy' => $hierarchy,
        'world' => $world,
        'validation_stages' => array_values(array_filter(
          (array) ($validation['stages'] ?? []),
          'is_array',
        )),
    ];
    $result['findings'] = array_values(array_filter((array) ($validation['findings'] ?? []), 'is_array'));
    $result += $review;
    if ($deferred_unaccepted_warning_count > 0) {
      $result['open_warning_count'] = max(
        0,
        (int) ($result['open_warning_count'] ?? $result['warning_count'] ?? 0) - $deferred_unaccepted_warning_count,
      );
      $result['accepted_warning_count'] = (int) ($result['accepted_warning_count'] ?? 0) + $deferred_unaccepted_warning_count;
    }
    if ($completion_review_fraction !== NULL) {
      $result['warning_review_fraction'] = $completion_review_fraction;
    }
    $result['reviewable_warnings'] = $reviewable_warnings;
    $result['next_steps'] = self::recommendNextAuthoringAction($result);
    return $result;
  }

  /**
   * Keeps the existing minimum-content list in its authoring question order.
   *
   * @param array<int, mixed> $missing
   *
   * @return string[]
   */
  private static function orderedMissingContent(array $missing): array {
    $labels = array_values(array_filter($missing, 'is_string'));
    foreach (['Storyline ID', 'Title', 'Premise', 'Description'] as $priority) {
      if (in_array($priority, $labels, TRUE)) {
        return array_values(array_unique(array_merge([$priority], $labels)));
      }
    }
    return $labels;
  }

  /**
   * Owns the single next author action shared by status and GM summaries.
   */
  public static function recommendNextAuthoringAction(array $state): array {
    if (($state['status'] ?? '') === 'published') {
      return ['Open the published storyline.'];
    }
    $missing = self::orderedMissingContent((array) ($state['missing_content'] ?? []));
    if ($missing !== []) {
      foreach ((array) ($state['checklist'] ?? []) as $check) {
        if (is_array($check) && ($check['label'] ?? NULL) === $missing[0]
          && in_array($check['id'] ?? '', self::deferrableProgressChecks(), TRUE)) {
          $question_label = match ($missing[0]) {
            'At least one scene' => 'a scene',
            'At least one task' => 'a task',
            'At least one objective' => 'an objective',
            'At least one conflict' => 'a conflict',
            'At least one branching decision' => 'a branching decision',
            'At least one institution' => 'an institution',
            'At least one actor binding' => 'a cast member',
            'Every institution has a cast member' => 'a cast member for the next institution',
            'Every new cast member is tied to an institution' => 'an institution tie for the next cast member',
            'Every institution has a seat reference' => 'a seat reference for the next institution',
            'Every institution has a leader reference' => 'a leader reference for the next institution',
            'Every placed room has district and scene bindings' => 'a district and scene binding for the next room',
            'Every actor has a current character sheet' => 'a character sheet for the next actor',
            'Every item is created canonically and attached' => 'a canonical item',
            'At least one district binding' => 'a district where the adventure takes place',
            'Every district is canonically placed on the world map' => 'a world-map placement for the next district',
            'Canonical validation passes' => 'a clean canonical validation pass',
            default => strtolower((string) $missing[0]),
          };
          return [sprintf(
            'Would you like to add %s, or defer that check because it does not fit this story?',
            $question_label,
          )];
        }
      }
      return [match ($missing[0]) {
        'Storyline ID' => 'How should the draft be prepared for review?',
        'Title' => 'What is the title of this storyline?',
        'Premise' => 'What is the central problem the heroes must solve?',
        'Description' => 'What happens in this adventure? Answer in one short paragraph.',
        'Player hook' => 'How do the heroes first become involved?',
        'Intended ending' => 'What is one possible ending for this storyline?',
        'At least one scene' => 'What should happen in the first scene?',
        'At least one task' => 'What quest or task should belong to that scene?',
        'At least one objective' => 'What goal must be achieved to complete the current quest?',
        'At least one conflict' => 'What central opposition challenges the heroes?',
        'At least one branching decision' => 'What meaningful choice should the heroes face?',
        'At least one institution' => 'Which institution shapes this story?',
        'At least one actor binding' => 'Who is the first story character?',
        'Every institution has a cast member' => 'Which cast member belongs to the next institution?',
        'Every new cast member is tied to an institution' => 'Which institution should this cast member belong to?',
        'Every institution has a seat reference' => 'Which district or placed room is the seat of the next institution?',
        'Every institution has a leader reference' => 'Which cast member leads the next institution?',
        'Every actor has a current character sheet' => 'Which missing actor character sheet should I build next?',
        'Every item is created canonically and attached' => 'Which pending item should be created canonically next?',
        'At least one district binding' => 'Which district contains this adventure?',
        'Every placed room has district and scene bindings' => 'Which district and scene should the next unbound room placement use?',
        default => 'What should be added for "' . trim($missing[0]) . '"?',
      }];
    }
    if (($state['error_count'] ?? 0) > 0) {
      return ['How should I address the next validation error shown in the worklist?'];
    }
    if (($state['open_warning_count'] ?? $state['warning_count'] ?? 0) > 0) {
      return ['How should I handle the next validation warning shown in the worklist?'];
    }
    return ['Is the updated storyline ready for canonical review?'];
  }

  /**
   * Persist the single active draft, accepting the latest write.
   */
  public function saveDraft(string $draft_id, int $expected_revision, array $payload): array {
    $transaction = $this->database->startTransaction();
    try {
      $locked = $this->database->select(self::TABLE, 'd')
        ->fields('d', ['draft_id'])
        ->condition('draft_id', $draft_id)
        ->forUpdate()
        ->execute()
        ->fetchField();
      if ($locked === FALSE) {
        throw new \OutOfBoundsException('storyline_draft_not_found');
      }
      $draft = $this->getDraft($draft_id);
      if (($draft['status'] ?? '') !== 'editing') {
        throw new \DomainException('storyline_draft_not_editable');
      }
      $current_revision = (int) ($draft['revision'] ?? 0);
      if (array_key_exists('canonical_template', $payload) && $payload['canonical_template'] !== ($draft['payload']['canonical_template'] ?? NULL)) {
        throw new \InvalidArgumentException('storyline_draft_canonical_source_immutable');
      }
      if (is_array($draft['payload']['canonical_template'] ?? NULL)) {
        $payload['canonical_template'] = $draft['payload']['canonical_template'];
      }
      $payload = $this->normalizeStorylineActorAliases($payload);
      $payload = self::withoutEmptyActorAttributes($payload);
      $payload = self::normalizeStorylineItemPlacement($payload);
      $payload = self::normalizeLegacySceneDistrictRoomReferences($payload);
      // Every save goes through here, the builder form included.
      $payload = self::rebindChangedIdentities($draft['payload'] ?? [], self::withInstitutionSubjectIds($payload));
      $payload = $this->migrateQuestModelPayload($payload);
      $payload = self::normalizeStorylineActorPlacementFields($payload);
      $payload = self::normalizeSceneOrderPerChapter($payload);
      $payload = $this->normalizeNewStorylineIdentity($draft, $payload);
      self::assertRemovedPlacesAreUnreferenced($draft['payload'] ?? [], $payload);
      $this->assertDraftPayloadValid($payload);
      $updated_at = $this->time->getRequestTime();
      $next_revision = $current_revision + 1;
      $payload_json = $this->encodePayload($payload);
      $payload_hash = hash('sha256', $payload_json);
      $affected = $this->database->update(self::TABLE)
        ->fields([
          'revision' => $next_revision,
          'updated_at' => $updated_at,
          'draft_payload' => $payload_json,
          'active_storyline_key' => self::activeStorylineKey($payload),
          'payload_hash' => $payload_hash,
          'last_validation_run' => NULL,
        ])
        ->condition('draft_id', $draft_id)
        ->condition('owner_uid', (int) $draft['owner_uid'])
        ->condition('status', 'editing')
        ->execute();
      if ($affected !== 1) {
        throw new \RuntimeException('storyline_draft_save_failed');
      }
      $this->syncInstitutionLibrary($draft_id, $payload, $draft['payload'] ?? []);
      $this->replaceActiveRevisionSnapshot(
        $draft_id,
        $next_revision,
        (int) $this->currentUser->id(),
        $payload_json,
        $payload_hash,
        $updated_at,
      );
    }
    catch (\Drupal\Core\Database\IntegrityConstraintViolationException $exception) {
      $transaction->rollBack();
      throw new \DomainException('storyline_editable_draft_already_exists', 0, $exception);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);
    $saved = $this->getDraft($draft_id);
    $saved['current_state'] = $this->persistedDraftStatus($draft_id, 'editing');
    return $saved;
  }

  /**
   * Keep scene order unique and contiguous inside each chapter on every save.
   *
   * This prevents duplicate order values from being persisted and then surfaced
   * as validation blockers the GM cannot reliably repair from natural editing.
   */
  private static function normalizeSceneOrderPerChapter(array $payload): array {
    if (!is_array($payload['process_flow'] ?? NULL)) {
      return $payload;
    }
    foreach (['scenes', 'journal_entries'] as $key) {
      if (!is_array($payload['process_flow'][$key] ?? NULL)) {
        continue;
      }
      $rows = $payload['process_flow'][$key];
      $grouped = [];
      foreach ($rows as $index => $row) {
        if (!is_array($row)) {
          continue;
        }
        $chapter_id = trim((string) ($row['chapter_id'] ?? ''));
        $order = $row['order'] ?? NULL;
        $numeric_order = is_int($order)
          ? $order
          : (is_numeric($order) ? (int) $order : PHP_INT_MAX);
        $grouped[$chapter_id][] = ['index' => $index, 'order' => $numeric_order];
      }
      foreach ($grouped as $entries) {
        usort($entries, static fn(array $a, array $b): int => ($a['order'] <=> $b['order']) ?: ($a['index'] <=> $b['index']));
        $next = 1;
        foreach ($entries as $entry) {
          $rows[$entry['index']]['order'] = $next++;
        }
      }
      $payload['process_flow'][$key] = array_values($rows);
    }
    return $payload;
  }

  /**
   * Removes legacy actor-only placement defaults.
   *
   * `actor_id` is a storyline role/association, not an item placement. It must
   * never implicitly populate inventory_actor_id.
   */
  private static function normalizeLegacySceneDistrictRoomReferences(array $payload): array {
    $dungeon_ids = array_fill_keys(array_filter(array_map(
      static fn(mixed $row): string => is_array($row) ? trim((string) ($row['dungeon_id'] ?? '')) : '',
      (array) ($payload['objects']['dungeons']['generation_specs'] ?? []),
    ), static fn(string $id): bool => $id !== ''), TRUE);
    $scenes = $payload['process_flow']['scenes'] ?? NULL;
    if (!is_array($scenes) || $dungeon_ids === []) {
      return $payload;
    }
    foreach ($scenes as &$scene) {
      if (!is_array($scene) || !array_key_exists('room_ids', $scene)) {
        continue;
      }
      $room_ids = array_values(array_filter(
        is_array($scene['room_ids']) ? $scene['room_ids'] : explode(',', (string) $scene['room_ids']),
        static fn(mixed $id): bool => is_string($id) && trim($id) !== '',
      ));
      $clean_room_ids = [];
      foreach ($room_ids as $room_id) {
        $room_id = trim((string) $room_id);
        if ($room_id === '' || isset($dungeon_ids[$room_id])) {
          continue;
        }
        $clean_room_ids[] = $room_id;
      }
      $room_ids = $clean_room_ids;
      if ($room_ids === []) {
        unset($scene['room_ids']);
      }
      else {
        $scene['room_ids'] = $room_ids;
      }
    }
    unset($scene);
    return $payload;
  }

  private static function normalizeStorylineItemPlacement(array $payload): array {
    if (!is_array($payload['objects'] ?? NULL)
      || !is_array($payload['objects']['items'] ?? NULL)
      || !is_array($payload['objects']['items']['generation_specs'] ?? NULL)) {
      return $payload;
    }
    $rows = $payload['objects']['items']['generation_specs'];
    foreach ($rows as $index => $row) {
      if (!is_array($row)) {
        continue;
      }
      $has_h3 = trim((string) ($row['storyline_location_h3'] ?? '')) !== '';
      $has_actor = trim((string) ($row['inventory_actor_id'] ?? '')) !== '';
      $has_storage = trim((string) ($row['storage_object_id'] ?? '')) !== '';
      $actor_id = trim((string) ($row['actor_id'] ?? ''));
      if (!$has_h3 && !$has_storage && $has_actor && $actor_id !== ''
        && trim((string) $row['inventory_actor_id']) === $actor_id) {
        unset($row['inventory_actor_id']);
        $rows[$index] = $row;
      }
    }
    $payload['objects']['items']['generation_specs'] = array_values($rows);
    return $payload;
  }

  /**
   * Atomically renames one draft identity and rewrites its referrers.
   */
  public function renameDraftIdentifier(
    string $draft_id,
    int $expected_revision,
    string $kind,
    string $old_id,
    string $new_id,
  ): array {
    $integrity = $this->requireIdIntegrity();
    $draft = $this->getDraft($draft_id);
    $this->assertEditableRevision($draft, $expected_revision);
    $kind = trim($kind);
    $old_id = trim($old_id);
    $new_id = trim($new_id);
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    if (!$integrity->identityExists($payload, $kind, $old_id)) {
      throw new \OutOfBoundsException('storyline_draft_identifier_missing');
    }
    $new_findings = $integrity->identifierFindings($kind, $new_id, $payload);
    if ($new_findings !== []) {
      throw new StorylineDraftValidationException(
        'storyline_draft_identifier_invalid',
        $new_findings,
      );
    }
    try {
      $renamed = $integrity->renameReferences($payload, $kind, $old_id, $new_id);
    }
    catch (\InvalidArgumentException $exception) {
      throw new \InvalidArgumentException($exception->getMessage());
    }
    $trial = $renamed['payload'];
    $conflicts = array_values(array_filter(
      $integrity->findings($trial),
      static fn(array $finding): bool => ($finding['code'] ?? '') === 'draft_id_duplicate'
        && ($finding['entity_type'] ?? '') === $kind
        && ($finding['entity_id'] ?? '') === $new_id,
    ));
    if ($conflicts !== []) {
      throw new StorylineDraftValidationException(
        'storyline_draft_identifier_duplicate',
        $conflicts,
      );
    }
    if ($integrity->referrers($trial, $kind, $old_id) !== []
      || !$integrity->identityExists($trial, $kind, $new_id)) {
      throw new \DomainException('storyline_draft_rename_unreconciled_referrers');
    }
    $saved = $this->saveDraft($draft_id, $expected_revision, $trial);
    return [
      'draft' => $saved,
      'renamed' => ['kind' => $kind, 'old_id' => $old_id, 'new_id' => $new_id],
      'referrers' => (int) $renamed['referrers'],
      'references_rewritten' => (int) $renamed['references_rewritten'],
    ];
  }

  /**
   * Deletes one draft identity, or unlinks its referrers explicitly.
   */
  public function resolveDraftIdentityRemoval(
    string $draft_id,
    int $expected_revision,
    string $kind,
    string $id_value,
    string $mode = '',
  ): array {
    $integrity = $this->requireIdIntegrity();
    $draft = $this->getDraft($draft_id);
    $this->assertEditableRevision($draft, $expected_revision);
    $kind = trim($kind);
    $id_value = trim($id_value);
    $mode = trim($mode);
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    if (!$integrity->identityExists($payload, $kind, $id_value)) {
      throw new \OutOfBoundsException('storyline_draft_identifier_missing');
    }
    $referrers = $integrity->referrers($payload, $kind, $id_value);
    $allowed = ['', 'unlink_and_delete', 'unlink_and_keep'];
    if (!in_array($mode, $allowed, TRUE)) {
      throw new \InvalidArgumentException('storyline_draft_removal_mode_invalid');
    }
    if ($referrers !== [] && $mode === '') {
      throw new \DomainException('storyline_draft_delete_requires_unlink_resolution');
    }
    if ($mode === 'unlink_and_keep') {
      $payload = $integrity->removeReferences($payload, $kind, $id_value);
    }
    else {
      $nested = $integrity->nestedIdentities($payload, $kind, $id_value);
      $payload = $integrity->removeIdentity($payload, $kind, $id_value);
      $payload = $integrity->addTombstone($payload, $kind, $id_value);
      foreach ($nested as $child) {
        $payload = $integrity->addTombstone($payload, $child['kind'], $child['id']);
      }
    }
    $saved = $this->saveDraft($draft_id, $expected_revision, $payload);
    return [
      'draft' => $saved,
      'removed' => [
        'kind' => $kind,
        'id' => $id_value,
        'mode' => $mode !== '' ? $mode : 'delete',
      ],
      'referrers_unlinked' => count($referrers),
      'tombstones' => $integrity->tombstones($saved['payload'] ?? []),
      'findings' => $integrity->findings($saved['payload'] ?? []),
    ];
  }

  /**
   * Rejects mutations on drafts that are no longer editable.
   */
  private function assertEditableRevision(array $draft, int $expected_revision): void {
    if (($draft['status'] ?? '') !== 'editing') {
      throw new \DomainException('storyline_draft_not_editable');
    }
  }

  /**
   * Returns the required identifier integrity service or fails loudly.
   */
  private function requireIdIntegrity(): StorylineDraftIdIntegrityService {
    if ($this->idIntegrity === NULL) {
      throw new \LogicException('storyline_draft_id_integrity_unavailable');
    }
    return $this->idIntegrity;
  }

  /**
   * Keeps one mutable draft snapshot while publication owns permanent history.
   */
  private function replaceActiveRevisionSnapshot(
    string $draft_id,
    int $revision,
    int $editor_uid,
    string $payload_json,
    string $payload_hash,
    int $created_at,
  ): void {
    $this->database->delete(self::REVISION_TABLE)
      ->condition('draft_id', $draft_id)
      ->execute();
    $this->insertRevisionSnapshot(
      $draft_id,
      $revision,
      $editor_uid,
      $payload_json,
      $payload_hash,
      $created_at,
    );
  }

  /**
   * Keeps the canonical institution library in step with a draft.
   *
   * An institution a storyline defines is a library record from the moment
   * it is saved; one the defining draft drops, and no other storyline uses,
   * leaves the library with it.
   */
  private function syncInstitutionLibrary(string $draft_id, array $payload, array $previous_payload): void {
    $institutions = array_values(array_filter((array) ($payload['objects']['institutions'] ?? []), 'is_array'));
    $previous = array_values(array_filter((array) ($previous_payload['objects']['institutions'] ?? []), 'is_array'));
    if ($institutions === [] && $previous === []) {
      return;
    }
    if ($this->institutionLibrary === NULL) {
      throw new \LogicException('storyline_draft_institution_library_unavailable: a draft with institutions cannot be saved or deleted without the institution library service.');
    }
    $this->institutionLibrary->registerStorylineInstitutions($draft_id, trim((string) ($payload['title'] ?? '')), $institutions, $previous);
  }

  /**
   * The institutions a cast member belongs to, with each one's type.
   *
   * Its library character's memberships and the ones this storyline
   * authors, inherited ones included.
   *
   * @return array<string, array{domain: string, name: string, through: string, source: string}>
   *   By institution ID; source is "library" or "storyline".
   */
  private function castMemberships(array $actor, array $institutions): array {
    $memberships = [];
    $character_id = (int) ($actor['character_id'] ?? 0);
    if ($character_id > 0 && $this->institutionLibrary !== NULL) {
      $data = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c', ['character_data'])
        ->condition('id', $character_id)
        ->condition('campaign_id', 0)
        ->execute()
        ->fetchField();
      if (is_string($data) && $data !== '') {
        foreach ($this->institutionLibrary->characterMemberships(json_decode($data, TRUE, 512, JSON_THROW_ON_ERROR)) as $id => $membership) {
          $memberships[$id] = ['domain' => $membership['domain'], 'name' => $membership['name'], 'through' => $membership['through'], 'source' => 'library'];
        }
      }
    }
    foreach (self::institutionsBelongedTo($actor, $institutions) as $id) {
      $memberships[$id] ??= ['domain' => (string) $institutions[$id]['domain'], 'name' => trim((string) $institutions[$id]['name']), 'through' => '', 'source' => 'storyline'];
    }
    return $memberships;
  }

  /**
   * Plans evidence-backed site links without changing the saved draft.
   */
  public function planRoomDungeonBindings(string $draft_id, ?string $repair_room_id = NULL): array {
    $draft = $this->getDraft($draft_id);
    $resolution = $this->storylineManager->resolveAuthoredRoomDungeonBindings(
      $draft['payload']['objects']['rooms']['generation_specs'] ?? [],
      $draft['payload']['objects']['dungeons']['generation_specs'] ?? [],
      $repair_room_id,
    );
    $operations = [];
    foreach ($resolution['resolved'] as $binding) {
      $operations[] = [
        'type' => 'set',
        'path' => '/objects/rooms/generation_specs/' . $binding['index'] . '/dungeon_id',
        'value' => $binding['dungeon_id'],
      ];
    }
    return [
      'expected_revision' => (int) $draft['revision'],
      'resolved' => $resolution['resolved'],
      'unresolved' => $resolution['unresolved'],
      'operations' => $operations,
    ];
  }

  /**
   * Plans a revision-bound operation batch without changing stored state.
   */
  public function planDraftOperations(string $draft_id, int $expected_revision, array $operations): array {
    $draft = $this->getDraft($draft_id);
    if (($draft['status'] ?? '') !== 'editing') {
      throw new \DomainException('storyline_draft_not_editable');
    }
    $current_revision = (int) ($draft['revision'] ?? 0);
    if ($operations === [] || count($operations) > 100) {
      throw new \InvalidArgumentException('storyline_draft_operations_count_invalid');
    }
    $operations = self::normalizeProgressDeferralOperations($operations);

    $before = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $before = $this->migrateQuestModelPayload($before);
    [$operations, $allocated_ids] = $this->prepareOperationIdentities($draft_id, $before, array_values($operations));
    $after = $before;
    $changes = [];
    $already_present_institutions = [];
    $saved_institutions = array_column($before['objects']['institutions'] ?? [], NULL, 'institution_id');
    $saved_relationships = [];
    foreach ($before['objects']['actors']['relationships'] ?? [] as $relationship) {
      $saved_relationships[$relationship['source_actor_id']][$relationship['target_actor_id']] = TRUE;
    }
    foreach (array_values($operations) as $index => $operation) {
      if (!is_array($operation)) {
        throw new \InvalidArgumentException(sprintf('storyline_draft_operation_invalid:%d', $index));
      }
      if (($operation['type'] ?? NULL) === 'append' && ($operation['path'] ?? NULL) === '/objects/institutions') {
        $candidate = $operation['value'] ?? NULL;
        $id = is_array($candidate) ? ($candidate['institution_id'] ?? '') : '';
        $saved = is_string($id) ? ($saved_institutions[$id] ?? NULL) : NULL;
        if ($saved !== NULL && ($candidate['domain'] ?? NULL) === $saved['domain'] && is_string($candidate['name'] ?? NULL)
          && mb_strtolower(trim($candidate['name'])) === mb_strtolower(trim($saved['name']))) {
          $current = array_column($after['objects']['institutions'] ?? [], NULL, 'institution_id');
          if (isset($current[$id])) {
            $this->draftValidator ??= new DefinitionSchemaValidator();
            $findings = $this->draftValidator->validate([
              '$ref' => '#/$defs/institution',
              '$defs' => self::loadAuthoringSchema()['$defs'],
            ], $candidate);
            if ($findings !== []) {
              throw new StorylineDraftValidationException('storyline_draft_schema_invalid', $findings);
            }
            $already_present_institutions[$id] = $current[$id]['name'];
            continue;
          }
        }
      }
      if (($operation['type'] ?? NULL) === 'append'
        && ($operation['path'] ?? NULL) === '/objects/rooms/generation_specs'
        && $this->isExistingRoomBinding($after, $operation['value'] ?? NULL)) {
        continue;
      }
      if (($operation['type'] ?? NULL) === 'append'
        && ($operation['path'] ?? NULL) === '/objects/dungeons/generation_specs'
        && $this->isExistingDungeonBinding($after, $operation['value'] ?? NULL)) {
        continue;
      }
      if (($operation['type'] ?? NULL) === 'append' && ($operation['path'] ?? NULL) === '/objects/actors/relationships') {
        $row = $operation['value'] ?? NULL;
        $source = $row['source_actor_id'] ?? NULL;
        $target = $row['target_actor_id'] ?? NULL;
        if (is_string($source) && is_string($target) && isset($saved_relationships[$source][$target])) {
          $operation['type'] = 'patch';
          $operation['match'] = ['fields' => ['source_actor_id' => $source, 'target_actor_id' => $target]];
        }
      }
      $change = $this->applyDraftOperation($after, $operation, $index);
      if ($change !== NULL) {
        $changes[] = $change;
      }
    }
    $previous_rewards = [];
    foreach ($before['process_flow']['tasks'] ?? [] as $task) {
      if (!is_array($task)) {
        continue;
      }
      foreach ($task['approaches'] ?? [] as $approach) {
        if (is_array($approach) && isset($task['task_id'], $approach['approach_id'])) {
          $key = json_encode([$task['task_id'], $approach['approach_id']], JSON_THROW_ON_ERROR);
          $previous_rewards[$key] = $approach['rewards'] ?? NULL;
        }
      }
    }
    foreach ($after['process_flow']['tasks'] ?? [] as $task_index => $task) {
      if (!is_array($task) || !isset($task['task_id'])) {
        continue;
      }
      foreach ($task['approaches'] ?? [] as $approach_index => $approach) {
        if (!is_array($approach) || !isset($approach['approach_id'])
          || !is_array($approach['rewards'] ?? NULL)) {
          continue;
        }
        $reward = $approach['rewards'];
        if ($reward !== [] && array_is_list($reward)) {
          continue;
        }
        $key = json_encode([$task['task_id'], $approach['approach_id']], JSON_THROW_ON_ERROR);
        $previous = $previous_rewards[$key] ?? NULL;
        if ($reward === $previous) {
          continue;
        }
        $prior_fields = is_array($previous) && ($previous === [] || !array_is_list($previous)) ? $previous : [];
        $completed = QuestRewardContract::completeAuthoredReward($reward, $prior_fields);
        if ($completed !== $reward) {
          $after['process_flow']['tasks'][$task_index]['approaches'][$approach_index]['rewards'] = $completed;
          $changes[] = [
            'type' => 'set',
            'path' => '/process_flow/tasks/' . $task_index . '/approaches/' . $approach_index . '/rewards',
            'before' => $reward,
            'after' => $completed,
          ];
        }
      }
    }
    if (($after['storyline_id'] ?? '') === '') {
      $change = $this->applyDraftOperation($after, [
        'type' => 'set',
        'path' => '/storyline_id',
        'value' => 'storyline-' . $draft_id,
      ], count($operations));
      $changes[] = $change;
      $allocated_ids[] = ['operation_index' => count($operations), 'field' => 'storyline_id', 'id' => $after['storyline_id']];
    }
    $normalized_storyline_id = $this->normalizeNewStorylineIdentity($draft, $after);
    if (($normalized_storyline_id['storyline_id'] ?? NULL) !== ($after['storyline_id'] ?? NULL)) {
      $changes[] = [
        'type' => 'set',
        'path' => '/storyline_id',
        'before' => $after['storyline_id'] ?? NULL,
        'after' => $normalized_storyline_id['storyline_id'],
      ];
      $allocated_ids[] = [
        'operation_index' => count($operations),
        'field' => 'storyline_id',
        'id' => (string) $normalized_storyline_id['storyline_id'],
      ];
      $after = $normalized_storyline_id;
    }
    if (($after['canonical_template'] ?? NULL) !== ($before['canonical_template'] ?? NULL)) {
      throw new \InvalidArgumentException('storyline_draft_canonical_source_immutable');
    }
    $after = self::withoutEmptyActorAttributes($after);
    $after = self::rebindChangedIdentities($before, self::withInstitutionSubjectIds($after));
    $after = $this->migrateQuestModelPayload($after);
    self::assertRemovedPlacesAreUnreferenced($before, $after);
    $this->assertDraftPayloadValid($after);
    if ($after === $before) {
      $changes = [];
    }

    return [
      'draft_id' => $draft_id,
      'expected_revision' => $current_revision,
      'result_revision' => $current_revision + ($changes === [] ? 0 : 1),
      'has_changes' => $changes !== [],
      'changes' => $changes,
      'already_present_institutions' => array_values($already_present_institutions),
      'allocated_ids' => $allocated_ids,
      'payload' => $after,
    ];
  }

  /**
   * Attaches an existing placement only once; use a patch to change its details.
   */
  private function isExistingRoomBinding(array $payload, mixed $candidate): bool {
    if (!is_array($candidate) || !is_string($candidate['room_id'] ?? NULL) || $candidate['room_id'] === '') {
      return FALSE;
    }
    foreach ($payload['objects']['rooms']['generation_specs'] ?? [] as $room) {
      if ($candidate['room_id'] !== ($room['room_id'] ?? NULL)
        || ($candidate['dungeon_id'] ?? NULL) !== ($room['dungeon_id'] ?? NULL)
        || ($candidate['scene_id'] ?? NULL) !== ($room['scene_id'] ?? NULL)
        || ($candidate['chapter_id'] ?? '') !== ($room['chapter_id'] ?? '')) {
        continue;
      }
      $this->draftValidator ??= new DefinitionSchemaValidator();
      $findings = $this->draftValidator->validate([
        '$ref' => '#/$defs/room',
        '$defs' => self::loadAuthoringSchema()['$defs'],
      ], $candidate);
      if ($findings !== []) {
        throw new StorylineDraftValidationException('storyline_draft_schema_invalid', $findings);
      }
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Attaches an existing district only once to a storyline.
   */
  private function isExistingDungeonBinding(array $payload, mixed $candidate): bool {
    if (!is_array($candidate) || !is_string($candidate['dungeon_id'] ?? NULL) || $candidate['dungeon_id'] === '') {
      return FALSE;
    }
    foreach ($payload['objects']['dungeons']['generation_specs'] ?? [] as $district) {
      if (!is_array($district) || $candidate['dungeon_id'] !== ($district['dungeon_id'] ?? NULL)) {
        continue;
      }
      $this->draftValidator ??= new DefinitionSchemaValidator();
      $findings = $this->draftValidator->validate([
        '$ref' => '#/$defs/dungeon',
        '$defs' => self::loadAuthoringSchema()['$defs'],
      ], $candidate);
      if ($findings !== []) {
        throw new StorylineDraftValidationException('storyline_draft_schema_invalid', $findings);
      }
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Check room bindings and that each materialized scene has a district or room.
   *
   * @return array<int, array<string, mixed>>
   */
  private static function roomSceneFindings(array $payload, array $definition): array {
    $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $scene_rows = array_key_exists('scenes', $flow) && is_array($flow['scenes'])
      ? $flow['scenes']
      : ($flow['journal_entries'] ?? []);
    $scenes = array_column(array_filter((array) $scene_rows, 'is_array'), 'title', 'scene_id');
    if ($scene_rows === []
      && (array) ($payload['objects']['rooms']['generation_specs'] ?? []) === []) {
      return [];
    }
    $findings = [];
    foreach ((array) ($payload['objects']['rooms']['generation_specs'] ?? []) as $room) {
      $room_id = is_array($room) ? trim((string) ($room['room_id'] ?? '')) : '';
      $scene_id = is_array($room) ? trim((string) ($room['scene_id'] ?? '')) : '';
      if ($room_id !== '' && $scene_id !== '' && !isset($scenes[$scene_id])) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'room_scene_unknown',
          'room_id' => $room_id,
          'scene_id' => $scene_id,
          'message' => sprintf("Room placement '%s' is bound to a scene that is not in this storyline. Bind it to the scene it appears in.", $room_id),
        ];
      }
    }
    foreach ((array) ($definition['chapters'] ?? []) as $chapter) {
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
      $chapter_has_district = FALSE;
      $chapter_references = array_merge(
        array_values(array_filter((array) ($chapter['asset_references'] ?? []), 'is_array')),
        array_values(array_filter(
          (array) ($definition['asset_references'] ?? []),
          static fn(mixed $reference): bool => is_array($reference)
            && trim((string) ($reference['chapter_id'] ?? '')) === $chapter_id
            && trim((string) ($reference['scene_id'] ?? '')) === '',
        )),
      );
      foreach ($chapter_references as $reference) {
        if (is_array($reference)
          && strtolower(trim((string) ($reference['asset_type'] ?? ''))) === 'district'
          && trim((string) ($reference['asset_id'] ?? '')) !== '') {
          $chapter_has_district = TRUE;
          break;
        }
      }
      foreach ((array) ($chapter['scenes'] ?? []) as $scene) {
        $scene_id = trim((string) ($scene['scene_id'] ?? ''));
        if ($scene_id === '') {
          continue;
        }
        $has_location = $chapter_has_district;
        $scene_references = array_merge(
          array_values(array_filter((array) ($scene['asset_references'] ?? []), 'is_array')),
          array_values(array_filter(
            (array) ($definition['asset_references'] ?? []),
            static fn(mixed $reference): bool => is_array($reference)
              && trim((string) ($reference['scene_id'] ?? '')) === $scene_id,
          )),
        );
        foreach ($scene_references as $reference) {
          if (!is_array($reference) || trim((string) ($reference['asset_id'] ?? '')) === '') {
            continue;
          }
          if (in_array(strtolower(trim((string) ($reference['asset_type'] ?? ''))), ['room', 'district'], TRUE)) {
            $has_location = TRUE;
            break;
          }
        }
        if ($has_location) {
          continue;
        }
        $findings[] = [
          'severity' => 'error',
          'code' => 'scene_location_missing',
          'scene_id' => $scene_id,
          'message' => sprintf('Scene "%s" is not linked to a district. Link it to an existing district, or create a new district for it.', self::sceneDisplayName($scenes[$scene_id] ?? '', $scene_id)),
        ];
      }
    }
    return $findings;
  }

  /**
   * Row identities whose change is carried to every reference.
   *
   * A room row is one appearance of a room in a scene, so several rows may
   * share a room_id; the room is renamed only when no row keeps the old ID.
   */
  private const CASCADING_IDENTITIES = [
    '/objects/actors/generation_specs' => ['actor_id', 'contact_id'],
    '/objects/rooms/generation_specs' => ['room_id'],
    '/objects/dungeons/generation_specs' => ['dungeon_id'],
    '/objects/institutions' => ['institution_id'],
  ];

  /**
   * Carries a changed actor, room, dungeon or institution identity to every
   * reference.
   *
   * When a save changes the ID of a row, the row is the same thing under a
   * new identity: every scene, choice, objective, placement and binding that
   * named the old ID must name the new one in the same save. An identity is
   * never left half changed.
   */
  /**
   * The institution engine's subject ID for a draft institution row.
   *
   * The same domain and name is the same institution in every storyline and
   * every campaign, so a draft uses the ID play will use.
   */
  private static function institutionSubjectId(array $institution): string {
    $normalizer = new InstitutionNormalizationService();
    $normalized = $normalizer->normalizeInstitutionInput([
      'domain' => (string) ($institution['domain'] ?? ''),
      'display_name' => (string) ($institution['name'] ?? ''),
    ]);
    return $normalizer->buildInstitutionSubjectId($normalized['domain'], $normalized['normalized_label']);
  }

  /**
   * Omit empty attribute maps, which PHP otherwise serializes as arrays.
   */
  private static function withoutEmptyActorAttributes(array $payload): array {
    if (!is_array($payload['objects']['actors']['generation_specs'] ?? NULL)) {
      return $payload;
    }
    foreach ($payload['objects']['actors']['generation_specs'] as &$actor) {
      if (is_array($actor) && ($actor['additional_attributes'] ?? NULL) === []) {
        unset($actor['additional_attributes']);
      }
    }
    unset($actor);
    return $payload;
  }

  /**
   * Keeps every institution's ID equal to its domain and name.
   *
   * Renaming an institution therefore changes its ID; the identity cascade
   * carries the new ID to every affiliation, stance and parent.
   */
  private static function withInstitutionSubjectIds(array $payload): array {
    if (!is_array($payload['objects']['institutions'] ?? NULL)) {
      return $payload;
    }
    foreach ($payload['objects']['institutions'] as $index => $institution) {
      if (is_array($institution) && trim((string) ($institution['domain'] ?? '')) !== '' && trim((string) ($institution['name'] ?? '')) !== '') {
        $payload['objects']['institutions'][$index]['institution_id'] = self::institutionSubjectId($institution);
      }
    }
    return $payload;
  }

  private static function rebindChangedIdentities(array $before, array $after): array {
    $renamed = [];
    foreach (self::CASCADING_IDENTITIES as $path => $fields) {
      $rows_at = static function (array $payload) use ($path): array {
        $value = $payload;
        foreach (array_slice(explode('/', $path), 1) as $segment) {
          $value = is_array($value) ? ($value[$segment] ?? []) : [];
        }
        return array_values(array_filter((array) $value, 'is_array'));
      };
      $old_rows = $rows_at($before);
      $new_rows = $rows_at($after);
      if (count($old_rows) !== count($new_rows)) {
        // Rows were added or removed; positions no longer pair up.
        continue;
      }
      $still_used = [];
      foreach ($new_rows as $row) {
        foreach ($fields as $field) {
          $still_used[trim((string) ($row[$field] ?? ''))] = TRUE;
        }
      }
      foreach ($old_rows as $index => $old_row) {
        foreach ($fields as $field) {
          $old = trim((string) ($old_row[$field] ?? ''));
          $new = trim((string) ($new_rows[$index][$field] ?? ''));
          if ($old !== '' && $new !== '' && $old !== $new && !isset($still_used[$old])) {
            if (isset($renamed[$old]) && $renamed[$old] !== $new) {
              throw new \DomainException('storyline_draft_identity_change_ambiguous:' . $old);
            }
            $renamed[$old] = $new;
          }
        }
      }
    }
    if ($renamed === []) {
      return $after;
    }
    $rebind = static function (mixed $value) use (&$rebind, $renamed): mixed {
      if (is_array($value)) {
        return array_map($rebind, $value);
      }
      if (!is_string($value)) {
        return $value;
      }
      if (isset($renamed[$value])) {
        return $renamed[$value];
      }
      // Comma-separated ID lists, such as a scene's characters.
      if (str_contains($value, ',') && preg_match('/^[A-Za-z0-9:_,\s-]+$/', $value) === 1) {
        $parts = explode(',', $value);
        foreach ($parts as $position => $part) {
          $parts[$position] = isset($renamed[trim($part)]) ? str_replace(trim($part), $renamed[trim($part)], $part) : $part;
        }
        return implode(',', $parts);
      }
      return $value;
    };
    foreach ($after as $key => $value) {
      if ($key !== 'canonical_template') {
        $after[$key] = $rebind($value);
      }
    }
    return $after;
  }

  /**
   * A save may not remove a room or site that something still stands on.
   *
   * Only what this save removes is checked: a reference that was already
   * stale before it is reported by validation, not here.
   */
  private static function assertRemovedPlacesAreUnreferenced(array $before, array $after): void {
    $places = static function (array $payload): array {
      $ids = [];
      foreach ((array) ($payload['objects']['rooms']['generation_specs'] ?? []) as $room) {
        $ids[trim((string) ($room['room_id'] ?? ''))] = 'room';
      }
      foreach ((array) ($payload['objects']['dungeons']['generation_specs'] ?? []) as $dungeon) {
        $ids[trim((string) ($dungeon['dungeon_id'] ?? ''))] = 'site';
      }
      unset($ids['']);
      return $ids;
    };
    $removed = array_diff_key($places($before), $places($after));
    if ($removed === []) {
      return;
    }
    $users = [];
    foreach ((array) ($after['objects']['actors']['generation_specs'] ?? []) as $actor) {
      $place = trim((string) ($actor['location_id'] ?? ''));
      if (isset($removed[$place])) {
        $users[$place][] = 'actor ' . (trim((string) ($actor['display_name'] ?? '')) ?: (string) ($actor['actor_id'] ?? ''));
      }
    }
    foreach ((array) ($after['objects']['rooms']['generation_specs'] ?? []) as $room) {
      $place = trim((string) ($room['dungeon_id'] ?? ''));
      if (isset($removed[$place])) {
        $users[$place][] = 'room ' . trim((string) ($room['room_id'] ?? ''));
      }
    }
    foreach ((array) ($after['objects']['dungeons']['generation_specs'] ?? []) as $dungeon) {
      $place = trim((string) ($dungeon['entrance_room'] ?? ''));
      if (isset($removed[$place])) {
        $users[$place][] = 'entrance of site ' . trim((string) ($dungeon['dungeon_id'] ?? ''));
      }
    }
    foreach ((array) ($after['process_flow']['objectives'] ?? []) as $objective) {
      foreach (['location', 'destination'] as $field) {
        $place = trim((string) ($objective[$field] ?? ''));
        if (isset($removed[$place])) {
          $users[$place][] = 'objective ' . trim((string) ($objective['objective_id'] ?? ''));
        }
      }
    }
    if ($users !== []) {
      $place = (string) array_key_first($users);
      throw new \DomainException(sprintf(
        "storyline_draft_place_still_in_use: %s '%s' is removed by this change but is still used by %s. Move or remove those in the same change.",
        $removed[$place],
        $place,
        implode(', ', array_slice(array_unique($users[$place]), 0, 6)),
      ));
    }
  }

  /**
   * Allocates new row identities and resolves batch links before validation.
   */
  private function prepareOperationIdentities(string $draft_id, array $payload, array $operations): array {
    $used = [];
    $collect = static function (array $value) use (&$collect, &$used): void {
      foreach ($value as $field => $item) {
        if (is_array($item)) {
          $collect($item);
        }
        elseif (is_string($field) && str_ends_with($field, '_id') && is_string($item) && $item !== '') {
          $used[$item] = TRUE;
        }
      }
    };
    $collect($payload);
    $collect($operations);
    $allocate = function (string $kind, string $seed) use ($draft_id, &$used): string {
      return $this->allocateScopedIdentifier(
        'draft-' . $draft_id . '-' . $kind . '-',
        $seed,
        $used,
      );
    };
    $decisions = [];
    $batch_decisions = [];
    foreach ($payload['process_flow']['branch_choices'] ?? [] as $choice) {
      if (is_string($choice['source_task_id'] ?? NULL) && is_string($choice['decision_id'] ?? NULL) && $choice['decision_id'] !== '') {
        $decisions[json_encode($choice['source_task_id'], JSON_THROW_ON_ERROR)][$choice['decision_id']] = TRUE;
      }
    }
    foreach ($operations as $operation) {
      if (is_array($operation) && ($operation['type'] ?? '') === 'append'
        && ($operation['path'] ?? '') === '/process_flow/branch_choices'
        && is_string($operation['value']['decision_id'] ?? NULL) && $operation['value']['decision_id'] !== '') {
        $source = json_encode($operation['value']['source_task_id'] ?? '', JSON_THROW_ON_ERROR);
        $decisions[$source][$operation['value']['decision_id']] = TRUE;
      }
    }
    $symbols = [];
    $allocated = [];
    foreach ($operations as $index => &$operation) {
      if (!is_array($operation) || ($operation['type'] ?? '') !== 'append') {
        continue;
      }
      $path = $operation['path'] ?? '';
      if (!is_string($path) || !isset(self::GENERATED_ID_FIELDS[$path])
        || !is_array($operation['value'] ?? NULL) || array_is_list($operation['value'])) {
        continue;
      }
      $key = $operation['key'] ?? NULL;
      if ($key !== NULL) {
        if (!is_string($key) || preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/D', $key) !== 1 || isset($symbols[$key])) {
          throw new \InvalidArgumentException('storyline_draft_batch_key_invalid_or_duplicate:' . $index);
        }
        $symbols[$key] = $index;
      }
      $row =& $operation['value'];
      foreach (self::GENERATED_ID_FIELDS[$path] as $field => $kind) {
        if ($path === '/objects/institutions') {
          // An institution's identity is its domain and name, as in play.
          $row[$field] = self::institutionSubjectId($row);
          continue;
        }
        if (array_key_exists($field, $row) && $row[$field] !== '') {
          continue;
        }
        $seed = $row['display_name'] ?? $row['title'] ?? $row['label'] ?? $row['goal']['text'] ?? $row['goal_text'] ?? $row['purpose'] ?? $row['description'] ?? $key ?? $kind;
        if (!is_string($seed)) {
          throw new \InvalidArgumentException('storyline_draft_identity_seed_invalid:' . $index);
        }
        if ($field === 'decision_id' && trim((string) ($row['source_task_id'] ?? '')) === '') {
          // Storyline-wide choices are independent conditions: resolving one
          // must not close the others, so each is its own decision.
          $row[$field] = $allocate($kind, $seed);
        }
        elseif ($field === 'decision_id') {
          $source = json_encode($row['source_task_id'] ?? '', JSON_THROW_ON_ERROR);
          if (isset($batch_decisions[$source])) {
            $row[$field] = $batch_decisions[$source];
          }
          elseif (count($decisions[$source] ?? []) === 1) {
            $row[$field] = (string) array_key_first($decisions[$source]);
          }
          else {
            $row[$field] = $allocate($kind, substr(hash('sha256', $source), 0, 16));
          }
          $batch_decisions[$source] = $row[$field];
        }
        else {
          $row[$field] = $allocate($kind, $seed);
        }
        $allocated[] = ['operation_index' => $index, 'field' => $field, 'id' => $row[$field]];
      }
      if ($path === '/process_flow/objectives' && is_array($row['children'] ?? NULL)) {
        $allocate_children = static function (array &$children, string $trail) use (&$allocate_children, $allocate, $index, &$allocated): void {
          foreach ($children as $child_index => &$child) {
            if (!is_array($child)) {
              continue;
            }
            if (!array_key_exists('objective_id', $child) || $child['objective_id'] === '' || $child['objective_id'] === NULL) {
              $seed = $child['description'] ?? $child['type'] ?? $child['target'] ?? $child['item']
                ?? $child['location'] ?? $child['destination'] ?? ('child-' . ($child_index + 1));
              if (!is_string($seed)) {
                throw new \InvalidArgumentException('storyline_draft_identity_seed_invalid:' . $index);
              }
              $child['objective_id'] = $allocate('objective', $seed);
              $allocated[] = [
                'operation_index' => $index,
                'field' => $trail . "[$child_index].objective_id",
                'id' => $child['objective_id'],
              ];
            }
            if (is_array($child['children'] ?? NULL)) {
              $allocate_children($child['children'], $trail . "[$child_index].children");
            }
          }
          unset($child);
        };
        $allocate_children($row['children'], 'children');
      }
      unset($row);
    }
    unset($operation);

    $resolve = static function (mixed $value, array $trail = []) use (&$resolve, &$operations, $symbols): mixed {
      if (!is_array($value)) {
        return $value;
      }
      if (array_key_exists('$draft_ref', $value)) {
        $ref = $value['$draft_ref'];
        if (count($value) !== 1 || !is_string($ref)
          || preg_match('/^([a-zA-Z][a-zA-Z0-9_-]{0,63})\\.([a-z_]+_id)$/D', $ref, $match) !== 1
          || !isset($symbols[$match[1]]) || isset($trail[$ref])) {
          throw new \InvalidArgumentException('storyline_draft_batch_reference_invalid');
        }
        $trail[$ref] = TRUE;
        $target = $operations[$symbols[$match[1]]]['value'][$match[2]] ?? NULL;
        $resolved = $resolve($target, $trail);
        if (!is_string($resolved) || trim($resolved) === '') {
          throw new \InvalidArgumentException('storyline_draft_batch_reference_target_invalid:' . $ref);
        }
        return $resolved;
      }
      foreach ($value as &$item) {
        $item = $resolve($item, $trail);
      }
      unset($item);
      return $value;
    };
    foreach ($operations as $index => $operation) {
      if (is_array($operation) && array_key_exists('value', $operation)) {
        $operations[$index]['value'] = $resolve($operation['value']);
      }
    }
    return [$operations, $allocated];
  }

  /**
   * Hard-fail before an invalid authoring payload can reach draft storage.
   */
  private function assertDraftPayloadValid(array $payload): void {
    $this->draftValidator ??= new DefinitionSchemaValidator();
    $findings = $this->draftValidator->validate(self::loadAuthoringSchema(), $payload);
    if ($findings !== []) {
      throw new StorylineDraftValidationException('storyline_draft_schema_invalid', $findings);
    }
    $this->assertInstitutionsValid($payload);
    $this->assertActorRelationshipsValid($payload);
  }

  /**
   * The storyline's institutions and the cast's ties to them hold together.
   *
   * @throws \InvalidArgumentException
   *   `storyline_draft_institution_duplicate:<id>`,
   *   `storyline_draft_institution_name_duplicate:<domain>:<name>`,
   *   `storyline_draft_institution_domain_unsupported:<id>:<domain>`,
   *   `storyline_draft_institution_parent_unknown:<id>:<parent>`,
   *   `storyline_draft_institution_parent_cycle:<id>`,
   *   `storyline_draft_institution_stance_unknown:<id>:<toward>`,
   *   `storyline_draft_institution_stance_self:<id>`,
   *   `storyline_draft_actor_affiliation_institution_unknown:<actor>:<id>`,
   *   `storyline_draft_institution_parent_type:<id>: ...` or
   *   `storyline_draft_actor_affiliation_duplicate:<actor>:<id>`.
   */
  private function assertInstitutionsValid(array $payload): void {
    $normalizer = new InstitutionNormalizationService();
    $institutions = [];
    $names = [];
    foreach ((array) ($payload['objects']['institutions'] ?? []) as $institution) {
      $id = (string) $institution['institution_id'];
      $domain = (string) $institution['domain'];
      if (isset($institutions[$id])) {
        throw new \InvalidArgumentException('storyline_draft_institution_duplicate:' . $id);
      }
      // The schema's list must stay the engine's list.
      if (!isset(InstitutionNormalizationService::AUTHORABLE_DOMAINS[$domain]) || $normalizer->normalizeDomain($domain) !== $domain) {
        throw new \InvalidArgumentException('storyline_draft_institution_domain_unsupported:' . $id . ':' . $domain);
      }
      $name_key = $domain . ':' . mb_strtolower(trim((string) $institution['name']));
      if (isset($names[$name_key])) {
        throw new \InvalidArgumentException('storyline_draft_institution_name_duplicate:' . $name_key);
      }
      $names[$name_key] = TRUE;
      $institutions[$id] = $institution;
    }
    foreach ($institutions as $id => $institution) {
      // A part belongs to one whole, and no institution contains itself.
      $ancestor = trim((string) ($institution['parent_institution_id'] ?? ''));
      $visited = [$id => TRUE];
      while ($ancestor !== '') {
        if (!isset($institutions[$ancestor])) {
          throw new \InvalidArgumentException('storyline_draft_institution_parent_unknown:' . $id . ':' . $ancestor);
        }
        if (isset($visited[$ancestor])) {
          throw new \InvalidArgumentException('storyline_draft_institution_parent_cycle:' . $id);
        }
        $visited[$ancestor] = TRUE;
        if (count($visited) === 2) {
          // The nesting order: a state holds places, a place holds kin;
          // organisations and faiths may sit anywhere.
          $parent_domain = (string) $institutions[$ancestor]['domain'];
          if (!in_array($parent_domain, InstitutionNormalizationService::PARENT_DOMAINS[(string) $institution['domain']], TRUE)) {
            throw new \InvalidArgumentException(sprintf(
              'storyline_draft_institution_parent_type:%s: a %s institution cannot sit inside a %s institution ("%s" inside "%s"). It may sit inside: %s.',
              $id, (string) $institution['domain'], $parent_domain, trim((string) $institution['name']), trim((string) $institutions[$ancestor]['name']),
              implode(', ', InstitutionNormalizationService::PARENT_DOMAINS[(string) $institution['domain']]),
            ));
          }
        }
        $ancestor = trim((string) ($institutions[$ancestor]['parent_institution_id'] ?? ''));
      }
      foreach ((array) ($institution['stances'] ?? []) as $stance) {
        $toward = (string) $stance['toward_institution_id'];
        if ($toward === $id) {
          throw new \InvalidArgumentException('storyline_draft_institution_stance_self:' . $id);
        }
        if (!isset($institutions[$toward])) {
          throw new \InvalidArgumentException('storyline_draft_institution_stance_unknown:' . $id . ':' . $toward);
        }
      }
    }
    foreach ((array) ($payload['objects']['actors']['generation_specs'] ?? []) as $actor) {
      $seen = [];
      foreach ((array) ($actor['affiliations'] ?? []) as $affiliation) {
        $id = (string) $affiliation['institution_id'];
        if (!isset($institutions[$id])) {
          throw new \InvalidArgumentException('storyline_draft_actor_affiliation_institution_unknown:' . $actor['actor_id'] . ':' . $id);
        }
        if (isset($seen[$id])) {
          throw new \InvalidArgumentException('storyline_draft_actor_affiliation_duplicate:' . $actor['actor_id'] . ':' . $id);
        }
        $seen[$id] = TRUE;
      }
    }
  }

  /**
   * The institutions a cast member belongs to, inherited ones included.
   *
   * Membership is inherited up the hierarchy: a member or leader of a
   * household belongs to its clan and to whatever the clan is part of. An
   * exile or ally belongs to nothing through that tie.
   *
   * @param array<string, array<string, mixed>> $institutions
   *   The draft's institutions by institution_id.
   *
   * @return string[]
   *   Institution IDs, each once.
   */
  public static function institutionsBelongedTo(array $actor, array $institutions): array {
    $belongs = [];
    foreach (array_filter((array) ($actor['affiliations'] ?? []), 'is_array') as $affiliation) {
      $id = (string) ($affiliation['institution_id'] ?? '');
      if (!self::belongs($affiliation)) {
        continue;
      }
      while ($id !== '' && isset($institutions[$id]) && !isset($belongs[$id])) {
        $belongs[$id] = TRUE;
        $id = trim((string) ($institutions[$id]['parent_institution_id'] ?? ''));
      }
    }
    return array_map('strval', array_keys($belongs));
  }

  /**
   * Whether an affiliation makes the actor a member of the institution.
   */
  private static function belongs(array $affiliation): bool {
    return in_array((string) ($affiliation['standing'] ?? 'member'), ['member', 'leader'], TRUE);
  }

  /**
   * An actor's memberships as the institution engine's structured
   * selections: one institution per storyline, domain and name. Exiles and
   * allies are tied to an institution without belonging to it.
   */
  private function contactAffiliations(array $actor, array $payload): array {
    $storyline_id = (string) ($payload['storyline_id'] ?? '');
    $institutions = array_column((array) ($payload['objects']['institutions'] ?? []), NULL, 'institution_id');
    $normalizer = new InstitutionNormalizationService();
    $selections = [];
    foreach ((array) ($actor['affiliations'] ?? []) as $affiliation) {
      $institution = $institutions[(string) $affiliation['institution_id']];
      if (!self::belongs($affiliation)) {
        continue;
      }
      $normalized = $normalizer->normalizeInstitutionInput(['domain' => $institution['domain'], 'display_name' => trim((string) $institution['name'])]);
      $selections[] = [
        'domain' => $normalized['domain'],
        'display_name' => $normalized['display_name'],
        'source_asset_type' => InstitutionLibraryService::CAMPAIGN_SOURCE_ASSET_TYPE,
        'source_asset_id' => $normalized['normalized_label'],
      ];
    }

    return $selections;
  }

  /**
   * Every actor relationship joins two different actors of this draft, once.
   *
   * @throws \InvalidArgumentException
   *   `storyline_draft_actor_relationship_actor_unknown:<id>`,
   *   `storyline_draft_actor_relationship_self:<id>` or
   *   `storyline_draft_actor_relationship_duplicate:<source>:<target>`.
   */
  private function assertActorRelationshipsValid(array $payload): void {
    $actor_ids = array_column((array) ($payload['objects']['actors']['generation_specs'] ?? []), 'actor_id');
    $seen = [];
    foreach ((array) ($payload['objects']['actors']['relationships'] ?? []) as $relationship) {
      foreach (['source_actor_id', 'target_actor_id'] as $end) {
        if (!in_array($relationship[$end], $actor_ids, TRUE)) {
          throw new \InvalidArgumentException('storyline_draft_actor_relationship_actor_unknown:' . $relationship[$end]);
        }
      }
      if ($relationship['source_actor_id'] === $relationship['target_actor_id']) {
        throw new \InvalidArgumentException('storyline_draft_actor_relationship_self:' . $relationship['source_actor_id']);
      }
      // One actor holds one attitude toward another.
      $key = $relationship['source_actor_id'] . ':' . $relationship['target_actor_id'];
      if (isset($seen[$key])) {
        throw new \InvalidArgumentException('storyline_draft_actor_relationship_duplicate:' . $key);
      }
      $seen[$key] = TRUE;
    }
  }

  /**
   * A contact's outgoing relationships in the published definition shape.
   */
  private function contactRelationships(string $actor_id, array $payload): array {
    $names = array_column((array) ($payload['objects']['actors']['generation_specs'] ?? []), 'display_name', 'actor_id');
    $links = [];
    foreach ((array) ($payload['objects']['actors']['relationships'] ?? []) as $relationship) {
      if ($relationship['source_actor_id'] === $actor_id) {
        $links[] = [
          'entity_type' => 'campaign_npc',
          'entity_id' => $relationship['target_actor_id'],
          // The relationship engine's actor-to-actor edge.
          'relationship_type' => 'knows',
          'attitude' => $relationship['attitude'],
          'display_name' => (string) ($names[$relationship['target_actor_id']] ?? $relationship['target_actor_id']),
          'notes' => (string) ($relationship['notes'] ?? ''),
          'relationship_state' => [
            'authored_in' => 'storyline_actor_relationships',
            'bond' => trim((string) ($relationship['bond'] ?? '')),
          ],
        ];
      }
    }

    return $links;
  }

  /**
   * Load the single authoring schema used by UI, GM grounding, and storage.
   */
  private static function loadAuthoringSchema(): array {
    $path = dirname(__DIR__, 2) . '/config/schemas/storyline_authoring_draft.schema.json';
    $schema = is_file($path) ? json_decode((string) file_get_contents($path), TRUE) : NULL;
    if (!is_array($schema)) {
      throw new \RuntimeException('storyline_authoring_schema_missing');
    }
    return $schema;
  }

  /**
   * Applies one revision-bound operation batch exactly once.
   */
  public function applyDraftOperations(
    string $draft_id,
    int $expected_revision,
    string $operation_id,
    array $operations,
  ): array {
    $this->assertCanEdit();
    $operations = self::normalizeProgressDeferralOperations($operations);
    $operation_id = trim($operation_id);
    if (
      $operation_id === ''
      || strlen($operation_id) > 64
      || preg_match('/^[A-Za-z0-9._:-]+$/', $operation_id) !== 1
    ) {
      throw new \InvalidArgumentException('storyline_draft_operation_id_invalid');
    }
    $request_hash = hash('sha256', $this->encodePayload([
      'operations' => array_values($operations),
    ]));
    $legacy_request_hash = hash('sha256', $this->encodePayload([
      'expected_revision' => $expected_revision,
      'operations' => array_values($operations),
    ]));
    $request_hashes = [$request_hash, $legacy_request_hash];
    $receipt = $this->loadOperationReceipt($draft_id, $operation_id);
    if ($receipt !== NULL) {
      return $this->replayOperationReceipt($receipt, $request_hashes);
    }

    $transaction = $this->database->startTransaction();
    try {
      $plan = $this->planDraftOperations($draft_id, $expected_revision, $operations);
      $base_revision = (int) ($plan['expected_revision'] ?? $expected_revision);
      $carried_validation = NULL;
      if ($plan['has_changes'] && self::isProgressDeferralOnly($operations)) {
        $before = $this->getDraft($draft_id);
        $run = json_decode((string) ($before['last_validation_run'] ?? ''), TRUE);
        if (is_array($run)
          && (int) ($run['revision'] ?? -1) === (int) $before['revision']
          && (string) ($run['payload_hash'] ?? '') === (string) $before['payload_hash']
          && is_array($run['validation'] ?? NULL)) {
          $carried_validation = $run['validation'];
        }
      }
      if ($plan['has_changes']) {
        $saved = $this->saveDraft($draft_id, $base_revision, $plan['payload']);
        $result_revision = (int) $saved['revision'];
        if ($carried_validation !== NULL) {
          $this->rememberDraftValidation($saved, $carried_validation);
          $saved['current_state'] = $this->persistedDraftStatus($draft_id);
        }
      }
      else {
        $saved = $this->getDraft($draft_id);
        $result_revision = (int) $saved['revision'];
      }
      $result = [
        'draft_id' => $draft_id,
        'operation_id' => $operation_id,
        'base_revision' => $base_revision,
        'result_revision' => $result_revision,
        'changed' => (bool) $plan['has_changes'],
        'idempotent_replay' => FALSE,
        'changes' => $plan['changes'],
        'already_present_institutions' => $plan['already_present_institutions'],
        'allocated_ids' => $plan['allocated_ids'],
        'saved' => $saved,
      ];
      $this->database->insert(self::OPERATION_TABLE)
        ->fields([
          'operation_id' => $operation_id,
          'draft_id' => $draft_id,
          'owner_uid' => (int) $this->currentUser->id(),
          'base_revision' => $base_revision,
          'result_revision' => $result_revision,
          'request_hash' => $request_hash,
          'response_payload' => $this->encodePayload($result),
          'created_at' => $this->time->getRequestTime(),
        ])
        ->execute();
      return $result;
    }
    catch (\Drupal\Core\Database\IntegrityConstraintViolationException $exception) {
      $transaction->rollBack();
      $receipt = $this->loadOperationReceipt($draft_id, $operation_id);
      if ($receipt === NULL) {
        throw $exception;
      }
      return $this->replayOperationReceipt($receipt, $request_hashes);
    }
  }

  /**
   * Defer optional progress checks without serializing the full form payload.
   */
  public function deferProgressChecks(string $draft_id, int $expected_revision, array $check_ids): array {
    if ($check_ids === [] || !array_is_list($check_ids)) {
      throw new \InvalidArgumentException('storyline_draft_deferred_checks_invalid');
    }
    $allowed = array_fill_keys(self::deferrableProgressChecks(), TRUE);
    $normalized = [];
    foreach ($check_ids as $check_id) {
      if (!is_string($check_id) || !isset($allowed[$check_id])) {
        throw new \InvalidArgumentException('storyline_draft_deferred_check_invalid');
      }
      $normalized[$check_id] = TRUE;
    }
    $draft = $this->getDraft($draft_id);
    if (($draft['status'] ?? '') !== 'editing') {
      throw new \DomainException('storyline_draft_not_editable');
    }
    if ((int) ($draft['revision'] ?? 0) !== $expected_revision) {
      throw new \DomainException('storyline_draft_revision_conflict');
    }
    $current = array_values(array_filter((array) (
      $draft['payload']['process_flow']['narrative_architecture']['deferred_checks'] ?? []
    ), 'is_string'));
    $deferred = array_values(array_unique(array_merge($current, array_keys($normalized))));
    if ($deferred === $current) {
      return $draft;
    }
    $payload = $draft['payload'];
    $payload['process_flow']['narrative_architecture']['deferred_checks'] = $deferred;
    $payload_json = $this->encodePayload($payload);
    $affected = $this->database->update(self::TABLE)
      ->fields([
        'revision' => $expected_revision + 1,
        'updated_at' => $this->time->getRequestTime(),
        'draft_payload' => $payload_json,
        'payload_hash' => hash('sha256', $payload_json),
        'last_validation_run' => NULL,
      ])
      ->condition('draft_id', $draft_id)
      ->condition('owner_uid', (int) $draft['owner_uid'])
      ->condition('revision', $expected_revision)
      ->condition('status', 'editing')
      ->execute();
    if ($affected !== 1) {
      throw new \RuntimeException('storyline_draft_defer_save_failed');
    }
    return $this->getDraft($draft_id);
  }

  private static function isProgressDeferralOnly(array $operations): bool {
    if ($operations === []) {
      return FALSE;
    }
    $allowed = self::deferrableProgressChecks();
    foreach ($operations as $operation) {
      if (!is_array($operation)
        || ($operation['type'] ?? NULL) !== 'set'
        || ($operation['path'] ?? NULL) !== '/process_flow/narrative_architecture/deferred_checks'
        || !is_array($operation['value'] ?? NULL)
        || !array_is_list($operation['value'])) {
        return FALSE;
      }
      foreach ($operation['value'] as $check) {
        if (!is_string($check) || !in_array($check, $allowed, TRUE)) {
          return FALSE;
        }
      }
    }
    return TRUE;
  }

  /**
   * Normalize GM worklist labels to their canonical progress-check IDs.
   */
  private static function normalizeProgressDeferralOperations(array $operations): array {
    $aliases = [
      'at least one actor binding' => 'content_actors',
      'actors' => 'content_actors',
      'no items' => 'content_items',
      'items' => 'content_items',
      'at least one conflict' => 'content_conflicts',
      'conflicts' => 'content_conflicts',
      'at least one branching decision' => 'content_decisions',
      'branching decision' => 'content_decisions',
      'branching decisions' => 'content_decisions',
      'inciting incident' => 'narrative_beat_inciting_incident',
      'threshold of no return' => 'narrative_beat_threshold_of_no_return',
      'progressive complications' => 'narrative_beat_progressive_complications',
      'all hope is lost crisis' => 'narrative_beat_crisis',
      'crisis' => 'narrative_beat_crisis',
      'climax' => 'narrative_beat_climax',
      'denouement' => 'narrative_beat_denouement',
      'defined physical quest' => 'adventure_requirement_physical_quest',
      'physical quest' => 'adventure_requirement_physical_quest',
      'antagonistic force' => 'adventure_requirement_antagonistic_force',
      'mentor or guide' => 'adventure_requirement_mentor_guide',
      'boon or macguffin' => 'adventure_requirement_boon_macguffin',
      'every institution has a seat reference' => 'content_institution_seats',
      'institution seat references' => 'content_institution_seats',
      'every institution has a leader reference' => 'content_institution_leaders',
      'institution leader references' => 'content_institution_leaders',
      'at least one scene' => 'content_scenes',
      'scenes' => 'content_scenes',
      'at least one task' => 'content_tasks',
      'tasks' => 'content_tasks',
      'at least one objective' => 'content_objectives',
      'objectives' => 'content_objectives',
      'at least one institution' => 'content_institutions',
      'institutions' => 'content_institutions',
      'every institution has a cast member' => 'content_institution_members',
      'institution cast members' => 'content_institution_members',
      'every new cast member is tied to an institution' => 'content_actor_institutions',
      'cast member institution ties' => 'content_actor_institutions',
      'at least one district binding' => 'content_dungeons',
      'district bindings' => 'content_dungeons',
      'districts' => 'content_dungeons',
      'every placed room has district and scene bindings' => 'content_room_bindings',
      'room bindings' => 'content_room_bindings',
      'every actor has a current character sheet' => 'content_actor_sheets',
      'actor character sheets' => 'content_actor_sheets',
      'every item is created canonically and attached' => 'content_items_canonical',
      'canonical items' => 'content_items_canonical',
      'canonical validation passes' => 'canonical_validation',
      'canonical validation' => 'canonical_validation',
      'every district is canonically placed on the world map' => 'world_district_placement',
      'world district placement' => 'world_district_placement',
      'every scene linked to a district' => 'content_scene_district_links',
      'scene district links' => 'content_scene_district_links',
      'every branch choice has a trigger source' => 'flow_branch_triggers',
      'branch triggers' => 'flow_branch_triggers',
      'every scene has an id, chapter, title, and summary' => 'flow_scene_rows',
      'scene rows' => 'flow_scene_rows',
      'every task has a unique id, chapter, and scene' => 'flow_task_rows',
      'task rows' => 'flow_task_rows',
      'every task points at an authored journal scene' => 'flow_task_scene_links',
      'task scene links' => 'flow_task_scene_links',
      'every task unlock points at an authored task' => 'flow_task_unlocks',
      'task unlocks' => 'flow_task_unlocks',
      'every task has at least one objective' => 'flow_tasks_have_objectives',
      'tasks have objectives' => 'flow_tasks_have_objectives',
      'every objective belongs to one task with a unique id' => 'flow_objective_links',
      'objective links' => 'flow_objective_links',
      'every objective has a valid type, description, and completion contract' => 'flow_objective_contracts',
      'objective contracts' => 'flow_objective_contracts',
      'every objective names a player action and an anchor' => 'flow_objective_actions',
      'objective actions' => 'flow_objective_actions',
      'every branch choice has a source task, schema-valid trigger, and effects' => 'flow_choice_contracts',
      'branch choice contracts' => 'flow_choice_contracts',
      'progression validation reports no open errors or warnings' => 'flow_validation',
      'progression validation' => 'flow_validation',
      'storyline synopsis' => 'definition_synopsis',
      'synopsis' => 'definition_synopsis',
      'storyline level range' => 'definition_level_range',
      'level range' => 'definition_level_range',
      'storyline goal' => 'definition_goal',
      'goal' => 'definition_goal',
      'at least one storyline chapter' => 'definition_chapter',
      'storyline chapters' => 'definition_chapter',
      'at least one storyline scene' => 'definition_scene',
      'storyline scenes' => 'definition_scene',
    ];
    foreach ($operations as &$operation) {
      if (
        !is_array($operation)
        || ($operation['type'] ?? NULL) !== 'set'
        || ($operation['path'] ?? NULL) !== '/process_flow/narrative_architecture/deferred_checks'
        || !is_array($operation['value'] ?? NULL)
        || !array_is_list($operation['value'])
      ) {
        continue;
      }
      $normalized = [];
      foreach ($operation['value'] as $check) {
        if (!is_string($check)) {
          $normalized[] = $check;
          continue;
        }
        $label = mb_strtolower(trim($check));
        $normalized[] = $aliases[$label] ?? $check;
      }
      $operation['value'] = array_values(array_unique($normalized));
    }
    unset($operation);
    return $operations;
  }

  /**
   * Applies one validated operation to an in-memory payload.
   */
  private function applyDraftOperation(array &$payload, array $operation, int $index): ?array {
    $type = trim((string) ($operation['type'] ?? ''));
    $path = trim((string) ($operation['path'] ?? ''));
    if (!array_key_exists($type, self::OPERATION_CONTRACT)) {
      throw new \InvalidArgumentException(sprintf('storyline_draft_operation_type_invalid:%d', $index));
    }
    if ($path === '' || $path[0] !== '/' || str_starts_with($path, '/canonical_template')) {
      throw new \InvalidArgumentException(sprintf('storyline_draft_operation_path_invalid:%d', $index));
    }

    if ($type === 'set') {
      if (!array_key_exists('value', $operation)) {
        throw new \InvalidArgumentException(sprintf('storyline_draft_operation_value_required:%d', $index));
      }
      $before = $this->pointerValue($payload, $path, FALSE);
      $this->setPointerValue($payload, $path, $operation['value'], TRUE);
      return $before === $operation['value'] ? NULL : [
        'type' => $type,
        'path' => $path,
        'before' => $before,
        'after' => $operation['value'],
      ];
    }

    if ($type === 'append') {
      $this->initializeOptionalCollectionForAppend($payload, $path);
    }
    $collection =& $this->pointerReference($payload, $path);
    if (!array_is_list($collection)) {
      throw new \InvalidArgumentException(sprintf('storyline_draft_operation_collection_required:%d', $index));
    }
    if ($type === 'append') {
      if (!array_key_exists('value', $operation)) {
        throw new \InvalidArgumentException(sprintf('storyline_draft_operation_value_required:%d', $index));
      }
      $collection[] = $operation['value'];
      return [
        'type' => $type,
        'path' => $path . '/' . (count($collection) - 1),
        'before' => NULL,
        'after' => $operation['value'],
      ];
    }

    $match = is_array($operation['match'] ?? NULL) ? $operation['match'] : [];
    $match_fields = $this->normalizeCollectionMatch($match);
    if ($match_fields === []) {
      throw new \InvalidArgumentException(sprintf('storyline_draft_operation_match_required:%d', $index));
    }
    $row_index = $this->findCollectionRow($collection, $match_fields, $index);
    $before = $collection[$row_index];
    if ($type === 'patch') {
      $fields = $operation['value'] ?? NULL;
      if (!is_array($fields) || array_is_list($fields) || !is_array($before) || array_is_list($before)) {
        throw new \InvalidArgumentException(sprintf('storyline_draft_operation_patch_object_required:%d', $index));
      }
      $after = array_replace($before, $fields);
      if ($path === '/objects/actors/generation_specs'
        && ($after['additional_attributes'] ?? NULL) === []) {
        unset($after['additional_attributes']);
      }
      $collection[$row_index] = $after;
      return $before === $after ? NULL : [
        'type' => $type,
        'path' => $path . '/' . $row_index,
        'before' => $before,
        'after' => $after,
      ];
    }
    if ($type === 'replace') {
      if (!array_key_exists('value', $operation)) {
        throw new \InvalidArgumentException(sprintf('storyline_draft_operation_value_required:%d', $index));
      }
      $collection[$row_index] = $operation['value'];
      return $before === $operation['value'] ? NULL : [
        'type' => $type,
        'path' => $path . '/' . $row_index,
        'before' => $before,
        'after' => $operation['value'],
      ];
    }
    if ($type === 'remove') {
      array_splice($collection, $row_index, 1);
      return [
        'type' => $type,
        'path' => $path . '/' . $row_index,
        'before' => $before,
        'after' => NULL,
      ];
    }

    $to_index = $operation['to_index'] ?? NULL;
    if (!is_int($to_index) || $to_index < 0 || $to_index >= count($collection)) {
      throw new \InvalidArgumentException(sprintf('storyline_draft_operation_destination_invalid:%d', $index));
    }
    if ($to_index === $row_index) {
      return NULL;
    }
    array_splice($collection, $row_index, 1);
    array_splice($collection, $to_index, 0, [$before]);
    return [
      'type' => $type,
      'path' => $path,
      'identity' => $match_fields,
      'before_index' => $row_index,
      'after_index' => $to_index,
    ];
  }

  /**
   * Returns a JSON-pointer value or NULL when a set target is absent.
   */
  private function pointerValue(array $payload, string $path, bool $required = TRUE): mixed {
    $segments = $this->pointerSegments($path);
    $value = $payload;
    foreach ($segments as $segment) {
      if (!is_array($value) || !array_key_exists($segment, $value)) {
        if (!$required) {
          return NULL;
        }
        throw new \InvalidArgumentException('storyline_draft_operation_path_not_found');
      }
      $value = $value[$segment];
    }
    return $value;
  }

  /**
   * Returns a writable JSON-pointer reference.
   */
  private function &pointerReference(array &$payload, string $path): mixed {
    $segments = $this->pointerSegments($path);
    $value =& $payload;
    foreach ($segments as $segment) {
      if (!is_array($value) || !array_key_exists($segment, $value)) {
        throw new \InvalidArgumentException('storyline_draft_operation_path_not_found');
      }
      $value =& $value[$segment];
    }
    return $value;
  }

  /**
   * Initializes an omitted schema-defined collection before its first append.
   */
  private function initializeOptionalCollectionForAppend(array &$payload, string $path): void {
    if (!array_key_exists($path, self::collectionAuthoringContract())) {
      return;
    }
    $segments = $this->pointerSegments($path);
    $key = array_pop($segments);
    $parent =& $payload;
    foreach ($segments as $segment) {
      if (!is_array($parent) || !array_key_exists($segment, $parent)) {
        throw new \InvalidArgumentException('storyline_draft_operation_path_not_found');
      }
      $parent =& $parent[$segment];
    }
    if (!is_array($parent)) {
      throw new \InvalidArgumentException('storyline_draft_operation_path_not_found');
    }
    if (!array_key_exists($key, $parent)) {
      $parent[$key] = [];
    }
  }

  /**
   * Sets a JSON-pointer value while requiring its parent to exist.
   */
  private function setPointerValue(array &$payload, string $path, mixed $new_value, bool $allow_new): void {
    $segments = $this->pointerSegments($path);
    $key = array_pop($segments);
    $parent =& $payload;
    foreach ($segments as $segment) {
      if (!is_array($parent) || !array_key_exists($segment, $parent)) {
        throw new \InvalidArgumentException('storyline_draft_operation_path_not_found');
      }
      $parent =& $parent[$segment];
    }
    if (!is_array($parent) || (!$allow_new && !array_key_exists($key, $parent))) {
      throw new \InvalidArgumentException('storyline_draft_operation_path_not_found');
    }
    $parent[$key] = $new_value;
  }

  /**
   * Decodes one RFC 6901 JSON pointer.
   */
  private function pointerSegments(string $path): array {
    return array_map(
      static fn(string $segment): string => str_replace(['~1', '~0'], ['/', '~'], $segment),
      explode('/', substr($path, 1))
    );
  }

  /**
   * Finds exactly one stable collection row.
   */
  private function normalizeCollectionMatch(array $match): array {
    $fields = $match['fields'] ?? NULL;
    if (is_array($fields) && $fields !== [] && !array_is_list($fields)) {
      $normalized = [];
      foreach ($fields as $field => $value) {
        $field = trim((string) $field);
        if ($field === '' || is_array($value) || is_object($value)) {
          return [];
        }
        $normalized[$field] = $value;
      }
      return $normalized;
    }

    $field = trim((string) ($match['field'] ?? ''));
    if ($field === '' || !array_key_exists('value', $match)) {
      return [];
    }
    return [$field => $match['value']];
  }

  /**
   * Finds exactly one stable collection row.
   *
   * @param array<string, mixed> $match_fields
   *   Exact field/value pairs that together identify one row.
   */
  private function findCollectionRow(array $collection, array $match_fields, int $operation_index): int {
    $matches = [];
    foreach ($collection as $index => $row) {
      if (!is_array($row)) {
        continue;
      }
      $matches_all_fields = TRUE;
      foreach ($match_fields as $field => $value) {
        if (!array_key_exists($field, $row) || $row[$field] !== $value) {
          $matches_all_fields = FALSE;
          break;
        }
      }
      if ($matches_all_fields) {
        $matches[] = $index;
      }
    }
    if (count($matches) !== 1) {
      throw new \InvalidArgumentException(sprintf(
        'storyline_draft_operation_match_count_invalid:%d:%d',
        $operation_index,
        count($matches)
      ));
    }
    return $matches[0];
  }

  /**
   * Loads one durable operation receipt.
   */
  private function loadOperationReceipt(string $draft_id, string $operation_id): ?array {
    $row = $this->database->select(self::OPERATION_TABLE, 'o')
      ->fields('o')
      ->condition('draft_id', $draft_id)
      ->condition('operation_id', $operation_id)
      ->execute()
      ->fetchAssoc();
    return is_array($row) ? $row : NULL;
  }

  /**
   * Replays an operation receipt only for the identical request.
   */
  private function replayOperationReceipt(array $receipt, string|array $request_hashes): array {
    $matched = FALSE;
    foreach ((array) $request_hashes as $request_hash) {
      if (hash_equals((string) $receipt['request_hash'], (string) $request_hash)) {
        $matched = TRUE;
        break;
      }
    }
    if (!$matched) {
      throw new \DomainException('storyline_draft_operation_id_reused');
    }
    $result = json_decode((string) $receipt['response_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($result)) {
      throw new \UnexpectedValueException('storyline_draft_operation_receipt_invalid');
    }
    $result['idempotent_replay'] = TRUE;
    $result['saved'] = $this->projectOwnership($result['saved']);
    return $result;
  }

  /**
   * Publish a saved draft as a canonical storyline template.
   */
  public function publishDraft(string $draft_id, int $expected_revision): array {
    if (!$this->currentUser->hasPermission('publish canonical dungeoncrawler storylines')) {
      throw new \UnexpectedValueException('storyline_draft_publish_access_denied');
    }
    $transaction = $this->database->startTransaction();
    try {
      $this->database->select(self::TABLE, 'd')->fields('d', ['draft_id'])
        ->condition('draft_id', $draft_id)->forUpdate()->execute()->fetchField();
      return $this->publishLockedDraft($draft_id, $expected_revision);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Publishes selected missing quest records without publishing the storyline.
   */
  public function publishDraftQuestTemplates(string $draft_id, int $expected_revision, array $task_ids): array {
    if (!$this->currentUser->hasPermission('publish canonical dungeoncrawler storylines')) {
      throw new \UnexpectedValueException('storyline_draft_publish_access_denied');
    }
    if (!array_is_list($task_ids) || $task_ids === [] || count($task_ids) > 100
      || count(array_filter($task_ids, static fn(mixed $id): bool => is_string($id) && $id !== '')) !== count($task_ids)
      || count(array_unique($task_ids)) !== count($task_ids)) {
      throw new \InvalidArgumentException('storyline_draft_quest_template_task_ids_invalid');
    }
    $transaction = $this->database->startTransaction();
    try {
      $this->database->select(self::TABLE, 'd')->fields('d', ['draft_id'])
        ->condition('draft_id', $draft_id)->forUpdate()->execute()->fetchField();
      $draft = $this->getDraft($draft_id);
      $this->assertCanManageDraft($draft);
      if ($draft['status'] !== 'editing') {
        throw new \DomainException('storyline_draft_not_editable');
      }
      $payload = $draft['payload'];
      $tasks = array_column($payload['process_flow']['tasks'] ?? [], NULL, 'task_id');
      $storyline_id = (string) ($this->previewTemplateDefinition($draft_id)['template_id'] ?? '');
      if ($storyline_id === '') {
        throw new \LogicException('storyline_draft_quest_template_storyline_id_missing');
      }
      foreach ($task_ids as $task_id) {
        if (!isset($tasks[$task_id])) {
          throw new \InvalidArgumentException('storyline_draft_quest_template_task_unknown:' . $task_id);
        }
      }
      $this->validateDraftQuestTemplateContracts($payload, $storyline_id, $task_ids);
      $records = $this->publishTaskQuestRecords($payload, $storyline_id, $task_ids);
      $this->state?->delete($this->statusStateKey($draft_id));
      return $records;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Validates every selected quest contract before any quest record is written.
   *
   * @param array<int, string> $task_ids
   *   Selected draft task identifiers.
   */
  private function validateDraftQuestTemplateContracts(array $payload, string $storyline_id, array $task_ids): void {
    if ($this->objectiveTypes === NULL) {
      throw new \LogicException('storyline_publication_quest_record_writer_unavailable');
    }

    $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $tasks = array_values(array_filter((array) ($flow['tasks'] ?? []), static fn(mixed $row): bool =>
      is_array($row) && in_array((string) ($row['task_id'] ?? ''), $task_ids, TRUE)
    ));
    $objectives = array_values(array_filter((array) ($flow['objectives'] ?? []), static fn(mixed $row): bool =>
      is_array($row) && in_array((string) ($row['task_id'] ?? ''), $task_ids, TRUE)
    ));
    $selected_payload = $payload;
    $selected_payload['process_flow']['tasks'] = $tasks;
    $selected_payload['process_flow']['objectives'] = $objectives;

    $rows_by_task = StorylineQuestRecordBuilder::rowsByTask($objectives);
    $this->assertSelectedTaskDependencies($payload, $tasks);
    $builder = new StorylineQuestRecordBuilder($this->objectiveTypes, $this->dependencyProjection());
    foreach ($tasks as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      $rows = $rows_by_task[$task_id] ?? [];
      $row_errors = $builder->taskRowErrors($rows);
      if ($row_errors !== []) {
        throw new \InvalidArgumentException(
          'storyline_publication_quest_objective_invalid:' . $task_id . ':' . implode(' | ', $row_errors)
        );
      }
      // Resolve metadata, dependencies, and rewards before writing any selected task.
      $builder->questRecord($task, $rows, $selected_payload, $storyline_id);
    }

    $index = $this->draftQuestTaskBindingIndex($payload);
    $validation = (new QuestTaskObjectiveBindingValidator())->validate([
      'objects' => is_array($payload['objects'] ?? NULL) ? $payload['objects'] : [],
      'process_flow' => [
        'tasks' => $tasks,
        'quest_defaults' => $flow['quest_defaults'] ?? [],
      ],
      'objectives' => $objectives,
    ], $index);
    if (($validation['status'] ?? NULL) !== QuestTaskObjectiveBindingValidator::STATUS_READY) {
      throw new \DomainException(
        'storyline_draft_quest_template_contract_invalid:' . $this->encodePayload([
          'issues' => $validation['issues'] ?? [],
          'unresolved' => $validation['unresolved'] ?? [],
        ])
      );
    }

    $giver = $payload['entry_actor_id'] ?? NULL;
    if ($giver !== NULL && $giver !== '') {
      if (!is_string($giver) || trim($giver) === '') {
        throw new \InvalidArgumentException('storyline_draft_quest_template_giver_invalid');
      }
      $giver_id = trim($giver);
      if (count($index['bindings'][ReceiptObjectBindingIndex::TYPE_ACTOR][$giver_id] ?? []) !== 1) {
        throw new \DomainException('storyline_draft_quest_template_giver_unresolved:' . $giver_id);
      }
    }

    $entry_location = $payload['entry_location_id'] ?? NULL;
    if ($entry_location !== NULL && $entry_location !== '') {
      if (!is_string($entry_location) || trim($entry_location) === '') {
        throw new \InvalidArgumentException('storyline_draft_quest_template_destination_invalid');
      }
      $location_id = trim($entry_location);
      $matches = 0;
      foreach ([
        ReceiptObjectBindingIndex::TYPE_DISTRICT,
        ReceiptObjectBindingIndex::TYPE_DUNGEON,
        ReceiptObjectBindingIndex::TYPE_ROOM,
      ] as $type) {
        $matches += count($index['bindings'][$type][$location_id] ?? []);
      }
      if ($matches !== 1) {
        throw new \DomainException('storyline_draft_quest_template_destination_unresolved:' . $location_id);
      }
    }
  }

  /**
   * Ensures authored task edges point to tasks in the same draft.
   *
   * @param array<int, array<string, mixed>> $selected_tasks
   *   Tasks selected for publication.
   */
  private function assertSelectedTaskDependencies(array $payload, array $selected_tasks): void {
    $all_tasks = array_values(array_filter((array) ($payload['process_flow']['tasks'] ?? []), 'is_array'));
    $known = array_fill_keys(array_filter(array_map(
      static fn(array $task): string => trim((string) ($task['task_id'] ?? '')),
      $all_tasks,
    )), TRUE);
    foreach ($selected_tasks as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      foreach (['unlocks_after', 'unlocks_to'] as $field) {
        $raw = $task[$field] ?? [];
        if ($raw === NULL || $raw === '') {
          continue;
        }
        $references = is_string($raw) ? [$raw] : $raw;
        if (!is_array($references) || !array_is_list($references)) {
          throw new \InvalidArgumentException('storyline_draft_quest_template_dependency_invalid:' . $task_id . ':' . $field);
        }
        foreach ($references as $reference) {
          if (!is_string($reference) || trim($reference) === '' || trim($reference) === $task_id) {
            throw new \InvalidArgumentException('storyline_draft_quest_template_dependency_invalid:' . $task_id . ':' . $field);
          }
          $reference = trim($reference);
          if (!isset($known[$reference])) {
            throw new \DomainException('storyline_draft_quest_template_dependency_unresolved:' . $task_id . ':' . $reference);
          }
        }
      }
      foreach (array_values(array_filter((array) ($task['approaches'] ?? []), 'is_array')) as $approach) {
        $target = trim((string) ($approach['target_task_id'] ?? ''));
        if ($target !== '' && ($target === $task_id || !isset($known[$target]))) {
          throw new \DomainException('storyline_draft_quest_template_dependency_unresolved:' . $task_id . ':' . $target);
        }
      }
    }
  }

  /**
   * Builds quest target bindings from the draft's explicitly authored objects.
   *
   * The binding validator's index contract is reused, but draft publication
   * validates author-owned object rows rather than requiring a generated
   * district receipt that does not exist yet.
   *
   * @return array<string, mixed>
   *   A receipt-object binding index over the draft's authored objects.
   */
  private function draftQuestTaskBindingIndex(array $payload): array {
    $objects = is_array($payload['objects'] ?? NULL) ? $payload['objects'] : [];
    $dungeons = array_values(array_filter((array) ($objects['dungeons']['generation_specs'] ?? []), 'is_array'));
    $rooms = array_values(array_filter((array) ($objects['rooms']['generation_specs'] ?? []), 'is_array'));
    $actors = array_values(array_filter((array) ($objects['actors']['generation_specs'] ?? []), 'is_array'));
    $items = array_values(array_filter((array) ($objects['items']['generation_specs'] ?? []), 'is_array'));

    $district_ids = [];
    $dungeon_sources = [];
    foreach ($dungeons as $row) {
      $district_id = trim((string) ($row['district_id'] ?? ''));
      if ($district_id !== '') {
        $district_ids[$district_id] = TRUE;
      }
      $dungeon_id = trim((string) ($row['dungeon_id'] ?? ''));
      if ($dungeon_id !== '') {
        $dungeon_sources[] = ['dungeon_id' => $dungeon_id];
      }
    }
    $has_district_binding = $district_ids !== [];
    $district_id = (string) (array_key_first($district_ids) ?? '__draft_binding_anchor__');
    $room_sources = array_values(array_filter($rooms, static fn(array $row): bool =>
      is_string($row['room_id'] ?? NULL) && trim($row['room_id']) !== ''
    ));
    $actor_sources = [];
    foreach ($actors as $row) {
      $actor_id = trim((string) ($row['actor_id'] ?? ''));
      if ($actor_id !== '') {
        $actor_sources[] = ['instance_key' => $actor_id, 'actor_id' => $actor_id];
      }
    }
    $item_sources = [];
    foreach ($items as $row) {
      $item_id = trim((string) ($row['item_id'] ?? $row['id'] ?? ''));
      if ($item_id !== '') {
        $item_sources[] = ['instance_id' => $item_id];
      }
    }

    $index = (new ReceiptObjectBindingIndex())->build([
      'district_id' => $district_id,
      'child_artifacts' => [],
    ], [
      'dungeon' => $dungeon_sources,
      'rooms' => $room_sources,
      'actors' => $actor_sources,
      'items' => $item_sources,
    ]);
    if (!$has_district_binding) {
      unset($index['bindings'][ReceiptObjectBindingIndex::TYPE_DISTRICT][$district_id]);
    }
    foreach (array_keys($district_ids) as $district_id) {
      if ($district_id === $index['district_id']) {
        continue;
      }
      $index['bindings'][ReceiptObjectBindingIndex::TYPE_DISTRICT][$district_id][] = [
        'type' => ReceiptObjectBindingIndex::TYPE_DISTRICT,
        'id' => $district_id,
        'kind' => 'authored_district',
        'source' => 'storyline_draft',
        'details' => [],
      ];
    }
    foreach (ReceiptObjectBindingIndex::TYPES as $type) {
      $count = 0;
      foreach ($index['bindings'][$type] as $entries) {
        $count += count($entries);
      }
      $index['counts'][$type] = $count;
    }
    return $index;
  }

  /**
   * Records an unchanged owned task source without publishing the storyline.
   */
  public function recordDraftQuestSource(string $draft_id, int $expected_revision, string $quest_id, string $version, string $expected_hash): array {
    if (!$this->currentUser->hasPermission('publish canonical dungeoncrawler storylines')) {
      throw new \UnexpectedValueException('storyline_draft_publish_access_denied');
    }
    if ($this->questTemplates === NULL) {
      throw new \LogicException('storyline_publication_quest_record_writer_unavailable');
    }
    if ($quest_id === '' || trim($quest_id) !== $quest_id) {
      throw new \InvalidArgumentException('storyline_draft_quest_template_task_unknown:' . $quest_id);
    }
    $transaction = $this->database->startTransaction();
    try {
      $this->database->select(self::TABLE, 'd')->fields('d', ['draft_id'])
        ->condition('draft_id', $draft_id)->forUpdate()->execute()->fetchField();
      $draft = $this->getDraft($draft_id);
      $this->assertCanManageDraft($draft);
      if ($draft['status'] !== 'editing') {
        throw new \DomainException('storyline_draft_not_editable');
      }
      $tasks = $draft['payload']['process_flow']['tasks'] ?? [];
      if (!is_array($tasks) || !in_array($quest_id, array_column($tasks, 'task_id'), TRUE)) {
        throw new \InvalidArgumentException('storyline_draft_quest_template_task_unknown:' . $quest_id);
      }
      $definition = $this->previewTemplateDefinition($draft_id);
      $storyline_id = $definition['template_id'] ?? NULL;
      if (!is_string($storyline_id) || $storyline_id === '' || trim($storyline_id) !== $storyline_id) {
        throw new \LogicException('storyline_draft_quest_template_storyline_id_missing');
      }
      $projected_quest_id = StorylineQuestRecordBuilder::scopedQuestId($storyline_id, $quest_id);
      $pin = $this->questTemplates->recordCurrentStorylineQuestSource($projected_quest_id, $version, $storyline_id, $expected_hash);
      return ['quest_id' => $projected_quest_id, 'version' => $version, 'source_hash' => $pin['snapshot_hash']];
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Publishes the locked revision, or replays its existing native signoff.
   */
  private function publishLockedDraft(string $draft_id, int $expected_revision): array {
    $draft = $this->getDraft($draft_id);
    $current_revision = (int) ($draft['revision'] ?? 0);
    if (($draft['status'] ?? '') === 'published') {
      $receipt = $draft['publication_receipt'] ?? NULL;
      if (!is_array($receipt)
        || ($receipt['draft_id'] ?? '') !== $draft_id
        || ($receipt['draft_revision'] ?? NULL) !== $current_revision
        || ($receipt['draft_payload_hash'] ?? '') !== $draft['payload_hash']
        || ($receipt['template_id'] ?? '') !== $draft['published_template_id']) {
        throw new \DomainException('storyline_publication_receipt_invalid:' . $draft_id);
      }
      return [
        'draft_id' => $draft_id,
        'revision' => $current_revision,
        'template_id' => $receipt['template_id'],
        'publication_receipt' => $receipt,
        'idempotent_replay' => TRUE,
      ];
    }
    if (($draft['status'] ?? '') !== 'editing') {
      throw new \DomainException('storyline_draft_not_publishable');
    }
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $definition = $this->storylineManager->prepareStorylineDefinition(
      $this->buildTemplateDefinitionFromDraftPayload($payload)
    );
    $draft_validation = $this->validateDraft($draft_id);
    if (($draft_validation['valid'] ?? FALSE) !== TRUE) {
      throw new StorylineDraftValidationException('storyline_draft_validation_failed', $this->validationFindings($draft_validation));
    }
    if (!is_array($definition['metadata'] ?? NULL)) {
      $definition['metadata'] = [];
    }
    $definition['metadata']['authorship'] = [
      'author_uid' => (int) $this->currentUser->id(),
      'authored_at' => $this->time->getRequestTime(),
      'source' => 'storyline_builder',
      'draft_id' => $draft_id,
      'draft_revision' => $current_revision,
    ];
    $quest_records = $this->publishTaskQuestRecords($payload, (string) $definition['template_id']);
    $quest_captures = $this->questSourceCaptures($quest_records, $payload, (string) $definition['template_id']);
    $definition['metadata']['quest_source_captures'] = $quest_captures;
    $definition['metadata']['quest_capture_contract'] = 'published-v1';
    $actor_captures = (new StorylineRealizationService($this->database))->captureStorylineActorVersions($definition);
    $definition['metadata']['actor_source_captures'] = $actor_captures;
    $definition['metadata']['actor_capture_contract'] = 'published-v1';
    $definition['metadata']['item_source_captures'] = (new StorylineRealizationService($this->database))
      ->captureStorylineItemVersions($definition);
    $definition['metadata']['item_capture_contract'] = 'published-v1';
    $template = $this->storylineManager->saveTemplate($definition);

    $updated_at = $this->time->getRequestTime();
    $published_template_id = (string) ($template['template_id'] ?? '');
    $publication_receipt = [
      'published_at' => $updated_at,
      'author_uid' => (int) $this->currentUser->id(),
      'draft_id' => $draft_id,
      'draft_revision' => $current_revision,
      'template_id' => $published_template_id,
      'publication_id' => (string) $template['publication_id'],
      'draft_payload_hash' => (string) ($draft['payload_hash'] ?? ''),
      'canonical_template_hash' => hash('sha256', $this->encodePayload(
        is_array($template['template_data'] ?? NULL) ? $template['template_data'] : $definition
      )),
      'quest_source_captures' => $quest_captures,
    ];
    $affected = $this->database->update(self::TABLE)
      ->fields([
        'status' => 'published',
        'active_storyline_key' => NULL,
        'updated_at' => $updated_at,
        'published_template_id' => $published_template_id !== '' ? $published_template_id : NULL,
        'published_at' => $updated_at,
        'publication_receipt' => $this->encodePayload($publication_receipt),
      ])
      ->condition('draft_id', $draft_id)
      ->condition('owner_uid', (int) $draft['owner_uid'])
      ->condition('revision', $current_revision)
      ->condition('status', 'editing')
      ->execute();
    if ($affected !== 1) {
      throw new \RuntimeException('storyline_publication_update_failed');
    }
    $draft['status'] = 'published';
    $draft['updated_at'] = $updated_at;
    $draft['published_template_id'] = $published_template_id;

    return [
      'draft_id' => $draft_id,
      'revision' => $current_revision,
      'template_id' => (string) ($template['template_id'] ?? ''),
      'template' => $template,
      'quest_records' => $quest_records,
      'publication_receipt' => $publication_receipt,
    ];
  }

  /**
   * Projects task-write receipts without claiming full object publication.
   */
  private function questSourceCaptures(array $quest_records, array $payload, string $storyline_id): array {
    $captures = [];
    foreach ($quest_records as $record) {
      $id = $record['template_id'] ?? NULL;
      $version = $record['version'] ?? NULL;
      if (!is_string($id) || $id === '' || trim($id) !== $id
        || !is_string($version) || $version === '' || trim($version) !== $version
        || isset($captures[$id])) {
        throw new \UnexpectedValueException('storyline_publication_quest_source_receipt_invalid');
      }
      $captures[$id] = ['quest_id' => $id, 'version' => $version];
    }
    $captures = array_values($captures);
    $tasks = array_values(array_filter((array) ($payload['process_flow']['tasks'] ?? []), 'is_array'));
    $quest_id_map = self::questIdMapForTemplate($storyline_id, $tasks);
    $expected = array_map(
      fn(array $task): string => $this->scopedQuestReference($quest_id_map, trim((string) ($task['task_id'] ?? ''))),
      $tasks
    );
    if (array_column($captures, 'quest_id') !== $expected) {
      throw new \UnexpectedValueException('storyline_publication_quest_source_receipt_invalid');
    }
    return $captures;
  }

  /**
   * Writes the quest record each task is played as, from the task's own rows.
   *
   * Runs inside the publication transaction: a task whose record cannot be
   * written fails the whole publication.
   */
  private function publishTaskQuestRecords(array $payload, string $storyline_id, ?array $create_task_ids = NULL): array {
    if ($this->questTemplates === NULL || $this->objectiveTypes === NULL) {
      throw new \LogicException('storyline_publication_quest_record_writer_unavailable');
    }
    $builder = new StorylineQuestRecordBuilder($this->objectiveTypes, $this->dependencyProjection());
    $rows_by_task = StorylineQuestRecordBuilder::rowsByTask((array) ($payload['process_flow']['objectives'] ?? []));
    $receipts = [];
    foreach (array_values(array_filter((array) ($payload['process_flow']['tasks'] ?? []), 'is_array')) as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($create_task_ids !== NULL && !in_array($task_id, $create_task_ids, TRUE)) {
        continue;
      }
      $task_rows = $rows_by_task[$task_id] ?? [];
      $row_errors = $builder->taskRowErrors($task_rows);
      if ($row_errors !== []) {
        throw new \InvalidArgumentException(
          'storyline_publication_quest_objective_invalid:' . $task_id . ':' . implode(' | ', $row_errors)
        );
      }
      $record = $builder->questRecord($task, $task_rows, $payload, $storyline_id);
      $receipt = $this->questTemplates->saveStorylineQuestRecord($record, $create_task_ids !== NULL);
      $receipt_version = $receipt['version'] ?? NULL;
      $receipt_hash = $receipt['source_hash'] ?? NULL;
      if (($receipt['template_id'] ?? NULL) !== $record['template_id']
        || !is_string($receipt_version) || $receipt_version === ''
        || ($create_task_ids === NULL && $receipt_version !== $record['version'])
        || !is_string($receipt_hash) || preg_match('/^[a-f0-9]{64}$/D', $receipt_hash) !== 1) {
        throw new \UnexpectedValueException('storyline_publication_quest_source_receipt_invalid');
      }
      if ($create_task_ids === NULL) {
        $published = $this->questTemplates->publishStorylineQuestVersion(
          $record['template_id'],
          $receipt['version'],
          $storyline_id,
        );
        $receipt = array_replace($receipt, $published);
      }
      $receipts[] = $receipt;
    }
    return $receipts;
  }

  /**
   * Convert draft payload into storyline definition accepted by saveTemplate().
   */
  private function buildTemplateDefinitionFromDraftPayload(array $payload): array {
    if (is_array($payload['canonical_template'] ?? NULL)) {
      $template = $this->applyDraftEditsToCanonicalTemplate($payload, $payload['canonical_template']);
      return $this->synchronizeControlledActorOutline($payload, $template);
    }

    $title = trim((string) ($payload['title'] ?? 'Untitled Storyline'));
    $template_id = $this->sanitizeIdentifier((string) ($payload['storyline_id'] ?? $title));
    if ($template_id === '') {
      $template_id = 'storyline-' . substr(str_replace('-', '', $this->uuid->generate()), 0, 8);
    }

    $process_flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $objects = is_array($payload['objects'] ?? NULL) ? $payload['objects'] : [];
    $tasks = array_values(array_filter((array) ($process_flow['tasks'] ?? []), 'is_array'));
    $quest_id_map = self::questIdMapForTemplate($template_id, $tasks);
    $draft_owned_quest_ids = array_values(array_unique(array_values($quest_id_map)));
    $actors = array_values(array_filter((array) (($objects['actors']['generation_specs'] ?? [])), 'is_array'));
    $dungeons = array_values(array_filter((array) (($objects['dungeons']['generation_specs'] ?? [])), 'is_array'));
    $rooms = array_values(array_filter((array) (($objects['rooms']['generation_specs'] ?? [])), 'is_array'));
    $items = array_values(array_filter((array) (($objects['items']['generation_specs'] ?? [])), 'is_array'));

    $chapters = $this->buildChaptersFromDraft($payload, $quest_id_map);
    $chapter_rows = [];
    foreach ($chapters as $chapter) {
      $chapter_rows[$chapter['chapter_id']] = $chapter;
    }
    $all_scene_rows = [];
    foreach ($chapters as $chapter) {
      foreach ((array) ($chapter['scenes'] ?? []) as $scene) {
        $all_scene_rows[] = $scene;
      }
    }

    // Future enhancement seam: project authored $actor['level_scaling'] and
    // $actor['retinue_scaling'] into runtime_materialization here.
    // @see docs/dungeoncrawler/STORYLINE_ACTOR_LEVEL_AND_RETINUE_SCALING_DESIGN.md
    $contacts = [];
    foreach ($actors as $index => $actor) {
      $entity_id = trim((string) ($actor['actor_id'] ?? ''));
      if ($entity_id === '') {
        continue;
      }
      $contact_id = $this->sanitizeIdentifier((string) ($actor['contact_id'] ?? ('contact-' . $entity_id)));
      if ($contact_id === '') {
        $contact_id = 'contact-' . ($index + 1);
      }
      $contact = [
        'contact_id' => $contact_id,
        'entity_type' => 'campaign_npc',
        'entity_id' => $entity_id,
        'role' => trim((string) ($actor['role'] ?? 'contact')) ?: 'contact',
        'display_name' => trim((string) ($actor['display_name'] ?? $entity_id)) ?: $entity_id,
        'attitude' => trim((string) ($actor['attitude'] ?? 'indifferent')) ?: 'indifferent',
        'availability' => trim((string) ($actor['availability'] ?? 'available')) ?: 'available',
        'notes' => trim((string) ($actor['motivation'] ?? '')),
        'relationship_state' => [
          'affiliations' => $this->contactAffiliations($actor, $payload),
          'authored_affiliations' => array_values(array_filter((array) ($actor['affiliations'] ?? []), 'is_array')),
          'chapter_id' => trim((string) ($actor['chapter_id'] ?? '')),
          'scene_id' => trim((string) ($actor['scene_id'] ?? '')),
          'location_id' => trim((string) ($actor['location_id'] ?? '')),
          'runtime_materialization' => [
            'canonical_actor_id' => $entity_id,
            'canonical_location_id' => trim((string) ($actor['location_id'] ?? '')),
          ],
          'authored_details' => [
            'dialogue' => trim((string) ($actor['dialogue'] ?? '')),
            'knowledge' => trim((string) ($actor['knowledge'] ?? '')),
          ],
        ],
        'introduces_to' => $this->contactRelationships($entity_id, $payload),
      ];
      if (array_key_exists('additional_attributes', $actor)) {
        $contact['relationship_state']['storyline_attributes'] = $actor['additional_attributes'];
      }
      $this->completeActorRuntimeMaterializationContract($contact, $actor);
      $contacts[] = $contact;
    }

    $asset_references = [];
    foreach ($actors as $actor) {
      $actor_id = trim((string) ($actor['actor_id'] ?? ''));
      if ($actor_id !== '') {
        $asset_references[] = [
          'asset_type' => 'npc',
          'asset_id' => $actor_id,
          'asset_role' => trim((string) ($actor['role'] ?? 'supporting-actor')) ?: 'supporting-actor',
          'chapter_id' => trim((string) ($actor['chapter_id'] ?? '')),
          'scene_id' => trim((string) ($actor['scene_id'] ?? '')),
          'link_data' => [
            'location_id' => trim((string) ($actor['location_id'] ?? '')),
          ],
          'source_scope' => 'asset_reference',
        ];
      }
    }
    foreach ($rooms as $room) {
      $room_id = trim((string) ($room['room_id'] ?? ''));
      if ($room_id !== '') {
        $narrative = trim((string) ($room['narrative'] ?? ''));
        $asset_references[] = [
          'asset_type' => 'room',
          'asset_id' => $room_id,
          'asset_role' => $narrative === 'connector-room'
            ? 'road-connector'
            : $this->normalizeAssetRole($narrative, 'story-room'),
          'chapter_id' => trim((string) ($room['chapter_id'] ?? '')),
          'scene_id' => trim((string) ($room['scene_id'] ?? '')),
          'link_data' => [
            'district_id' => trim((string) ($room['dungeon_id'] ?? '')),
            'narrative' => $narrative,
          ],
          'source_scope' => 'asset_reference',
        ];
      }
    }
    foreach ($dungeons as $dungeon) {
      $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
      if ($dungeon_id !== '') {
        $purpose = trim((string) ($dungeon['purpose'] ?? ''));
        $asset_references[] = [
          'asset_type' => 'district',
          'asset_id' => $dungeon_id,
          'asset_role' => $this->normalizeAssetRole($purpose, 'story-district'),
          'chapter_id' => trim((string) ($dungeon['chapter_id'] ?? '')),
          'source_scope' => 'asset_reference',
          'link_data' => [
            'entrance_room_id' => trim((string) ($dungeon['entrance_room'] ?? '')),
            'purpose' => $purpose,
          ],
        ];
      }
    }
    foreach ($items as $item) {
      $item_id = trim((string) ($item['item_id'] ?? ''));
      if ($item_id !== '') {
        $purpose = trim((string) ($item['purpose'] ?? ''));
        $asset_references[] = [
          'asset_type' => 'item',
          'asset_id' => $item_id,
          'asset_role' => $this->normalizeAssetRole($purpose, 'story-item'),
          'notes' => trim((string) ($item['acquisition'] ?? '')),
          'chapter_id' => trim((string) ($item['chapter_id'] ?? '')),
          'scene_id' => trim((string) ($item['scene_id'] ?? '')),
          'link_data' => array_filter([
            'quest_id' => $this->scopedQuestReference($quest_id_map, (string) ($item['quest_id'] ?? '')),
            'actor_id' => trim((string) ($item['actor_id'] ?? '')),
            'prerequisite_ids' => $this->normalizeCsvReferences($item['prerequisite_ids'] ?? []),
            'reward' => trim((string) ($item['reward'] ?? '')),
            'purpose' => $purpose,
            'quantity' => $this->placementCount($item['quantity'] ?? NULL),
            'storyline_location_h3' => trim((string) ($item['storyline_location_h3'] ?? '')) !== '' ? trim((string) ($item['storyline_location_h3'] ?? '')) : NULL,
            'inventory_actor_id' => trim((string) ($item['inventory_actor_id'] ?? '')) !== '' ? trim((string) ($item['inventory_actor_id'] ?? '')) : NULL,
            'storage_object_id' => trim((string) ($item['storage_object_id'] ?? '')) !== '' ? trim((string) ($item['storage_object_id'] ?? '')) : NULL,
          ], static fn($value): bool => $value !== NULL),
          'source_scope' => 'asset_reference',
        ];
      }
    }

    $entry_context = $this->resolveDraftEntryContext($payload);
    $entry_location_id = $entry_context['location_id'];
    $entry_district_id = $entry_context['district_id'];

    $template = [
      'template_id' => $template_id,
      'name' => $title,
      'synopsis' => trim((string) ($payload['description'] ?? '')),
      'level_range' => trim((string) ($payload['level_range'] ?? '')),
      'source' => 'user_authored',
      'tags' => array_values(array_unique(array_merge(
        ['storyline-builder'],
        array_values(array_filter(array_map('strval', (array) ($payload['tags'] ?? []))))
      ))),
      'goal' => trim((string) ($payload['premise'] ?? $payload['description'] ?? $title)),
      'metadata' => [
        ...(array_key_exists('dependencies', $payload) ? ['storyline_dependencies' => $payload['dependencies']] : []),
        ...(is_array($payload['launch_source'] ?? NULL) ? ['launch_source' => $payload['launch_source']] : []),
        'goal' => trim((string) ($payload['premise'] ?? $payload['description'] ?? $title)),
        'generated_outline' => [
          'entry_point' => array_filter([
            'primary_quest_giver_id' => $entry_context['actor_id'],
            'primary_quest_giver_name' => $entry_context['actor_name'],
            'primary_district_id' => $entry_district_id,
            'primary_location_id' => $entry_location_id,
            'primary_chapter_id' => $entry_context['chapter_id'],
            'primary_scene_id' => $entry_context['scene_id'],
          ], static fn(string $value): bool => $value !== ''),
        ],
        'storyline_builder' => [
          'identity' => [
            'player_hook' => trim((string) ($payload['player_hook'] ?? '')),
            'ending' => trim((string) ($payload['ending'] ?? '')),
          ],
          'narrative_architecture' => $this->normalizeNarrativeArchitecture($process_flow['narrative_architecture'] ?? []),
          'tasks' => array_values(array_filter((array) ($process_flow['tasks'] ?? []), 'is_array')),
          'objectives' => array_values(array_filter((array) ($process_flow['objectives'] ?? []), 'is_array')),
          'institutions' => array_values(array_filter((array) ($objects['institutions'] ?? []), 'is_array')),
          'items' => array_values(array_filter((array) ($objects['items']['generation_specs'] ?? []), 'is_array')),
          'actor_validation_criteria' => array_values(array_filter((array) (($objects['actors']['validation_criteria'] ?? [])), static fn ($value): bool => is_scalar($value) || is_array($value))),
          'room_validation_criteria' => array_values(array_filter((array) (($objects['rooms']['validation_criteria'] ?? [])), static fn ($value): bool => is_scalar($value) || is_array($value))),
          'item_validation_criteria' => array_values(array_filter((array) (($objects['items']['validation_criteria'] ?? [])), static fn ($value): bool => is_scalar($value) || is_array($value))),
          'generation_orchestration' => array_values(array_filter((array) ($payload['orchestration']['generation'] ?? []), static fn ($value): bool => is_scalar($value) || is_array($value))),
          'validation_orchestration' => array_values(array_filter((array) ($payload['orchestration']['validation'] ?? []), static fn ($value): bool => is_scalar($value) || is_array($value))),
        ],
        'storyline_analysis' => $this->buildStorylineAnalysisMetadata($payload, $all_scene_rows),
        'draft_owned_quest_ids' => $draft_owned_quest_ids,
        'quest_id_map' => $quest_id_map,
      ],
      'chapters' => array_values($chapter_rows),
      'questline' => $this->buildQuestlineFromTaskRows(
        $template_id,
        $tasks,
        array_values(array_filter((array) ($process_flow['branch_choices'] ?? []), 'is_array')),
        array_values(array_filter((array) ($process_flow['objectives'] ?? []), 'is_array')),
      ),
      'linked_quests' => $this->synchronizeLinkedQuestsWithTasks($template_id, [], $tasks),
      'contacts' => $contacts,
      'asset_references' => $asset_references,
    ];
    return $this->synchronizeControlledActorOutline($payload, $template);
  }

  /**
   * Project chapter control changes into the canonical campaign-entry outline.
   */
  private function synchronizeControlledActorOutline(array $payload, array $template): array {
    $chapters = array_values(array_filter((array) ($template['chapters'] ?? []), 'is_array'));
    usort($chapters, static fn(array $a, array $b): int =>
      ((int) ($a['order'] ?? 0)) <=> ((int) ($b['order'] ?? 0))
    );
    $chapters = array_values(array_filter(
      $chapters,
      static fn(array $chapter): bool => trim((string) ($chapter['controlled_actor_id'] ?? '')) !== '',
    ));
    if ($chapters === []) {
      return $template;
    }

    $outline = is_array($template['metadata']['generated_outline'] ?? NULL)
      ? $template['metadata']['generated_outline']
      : [];
    $actors = [];
    foreach ((array) ($payload['objects']['actors']['generation_specs'] ?? []) as $actor) {
      if (!is_array($actor)) {
        continue;
      }
      $actor_id = trim((string) ($actor['actor_id'] ?? ''));
      if ($actor_id !== '') {
        $actors[$actor_id] = $actor;
      }
    }
    $rooms = array_values(array_filter(
      (array) ($payload['objects']['rooms']['generation_specs'] ?? []),
      'is_array',
    ));
    $scenes = array_values(array_filter(
      (array) ($payload['process_flow']['scenes'] ?? []),
      'is_array',
    ));
    $perspectives_by_actor = [];
    foreach ((array) ($outline['player_perspectives'] ?? []) as $perspective) {
      if (is_array($perspective)) {
        $actor_id = trim((string) ($perspective['controlled_actor_id'] ?? ''));
        if ($actor_id !== '') {
          $perspectives_by_actor[$actor_id] = $perspective;
        }
      }
    }

    $groups = [];
    foreach ($chapters as $chapter) {
      $actor_id = trim((string) $chapter['controlled_actor_id']);
      $last = count($groups) - 1;
      if ($last >= 0 && $groups[$last]['controlled_actor_id'] === $actor_id) {
        $groups[$last]['chapters'][] = $chapter;
        continue;
      }
      $groups[] = [
        'controlled_actor_id' => $actor_id,
        'chapters' => [$chapter],
      ];
    }

    $perspectives = [];
    foreach ($groups as $index => $group) {
      $actor_id = $group['controlled_actor_id'];
      $group_chapters = $group['chapters'];
      $first_chapter = $group_chapters[0];
      $last_chapter = $group_chapters[count($group_chapters) - 1];
      $chapter_id = trim((string) ($first_chapter['chapter_id'] ?? ''));
      $actor = $actors[$actor_id] ?? [];
      $entry_scene_id = trim((string) ($actor['scene_id'] ?? ''));
      if ($entry_scene_id === '') {
        foreach ($scenes as $scene) {
          if (trim((string) ($scene['chapter_id'] ?? '')) === $chapter_id) {
            $entry_scene_id = trim((string) ($scene['scene_id'] ?? ''));
            break;
          }
        }
      }
      $entry_location_id = trim((string) ($actor['location_id'] ?? ''));
      if ($entry_location_id === '') {
        foreach ($rooms as $room) {
          if (trim((string) ($room['chapter_id'] ?? '')) === $chapter_id) {
            $entry_location_id = trim((string) ($room['room_id'] ?? ''));
            break;
          }
        }
      }
      $existing = $perspectives_by_actor[$actor_id] ?? [];
      $perspective = $existing + [
        'perspective_id' => $this->sanitizeIdentifier($actor_id . '-perspective'),
        'controlled_actor_id' => $actor_id,
      ];
      $perspective['controlled_actor_id'] = $actor_id;
      $perspective['start_chapter_id'] = $chapter_id;
      $end_chapter_id = trim((string) ($last_chapter['chapter_id'] ?? ''));
      if ($end_chapter_id !== $chapter_id) {
        $perspective['end_chapter_id'] = $end_chapter_id;
      }
      else {
        unset($perspective['end_chapter_id']);
      }
      $perspective['entry_location_id'] = $entry_location_id;
      $perspective['canonical_tasks'] = (bool) array_sum(array_map(
        static fn(array $chapter): int => count(array_filter((array) ($chapter['quest_ids'] ?? []))),
        $group_chapters,
      ));
      $perspectives[] = $perspective;
    }

    $first = $perspectives[0];
    $campaign_entry = is_array($outline['campaign_entry'] ?? NULL)
      ? $outline['campaign_entry']
      : [];
    $campaign_entry['controlled_actor_id'] = $first['controlled_actor_id'];
    $campaign_entry['chapter_id'] = $first['start_chapter_id'];
    $campaign_entry['scene_id'] = trim((string) (
      $actors[$first['controlled_actor_id']]['scene_id'] ?? ''
    ));
    if ($campaign_entry['scene_id'] === '') {
      foreach ($scenes as $scene) {
        if (trim((string) ($scene['chapter_id'] ?? '')) === $campaign_entry['chapter_id']) {
          $campaign_entry['scene_id'] = trim((string) ($scene['scene_id'] ?? ''));
          break;
        }
      }
    }
    $campaign_entry['location_id'] = $first['entry_location_id'];
    $outline['campaign_entry'] = $campaign_entry;
    $outline['player_perspectives'] = $perspectives;

    if (count($perspectives) > 1) {
      $handoff_from = $perspectives[0];
      $handoff_to = $perspectives[1];
      $handoff = is_array($outline['perspective_handoff'] ?? NULL)
        ? $outline['perspective_handoff']
        : [];
      $handoff['from_actor_id'] = $handoff_from['controlled_actor_id'];
      $handoff['to_actor_id'] = $handoff_to['controlled_actor_id'];
      $handoff['to_chapter_id'] = $handoff_to['start_chapter_id'];
      $handoff['to_location_id'] = $handoff_to['entry_location_id'];
      if (trim((string) ($handoff['trigger'] ?? '')) === '') {
        $handoff['trigger'] = sprintf(
          'Controlled perspective changes at chapter %s.',
          $handoff_to['start_chapter_id'],
        );
      }
      $handoff['canonical'] = TRUE;
      $outline['perspective_handoff'] = $handoff;
    }
    else {
      unset($outline['perspective_handoff']);
    }

    $template['metadata']['generated_outline'] = $outline;
    return $template;
  }

  /**
   * Return the active scene rows from explicit scenes or legacy journal rows.
   */
  private function sceneRowsFromFlow(array $flow): array {
    if (array_key_exists('scenes', $flow) && is_array($flow['scenes'])) {
      return array_values(array_filter($flow['scenes'], 'is_array'));
    }
    return array_values(array_filter((array) ($flow['journal_entries'] ?? []), 'is_array'));
  }

  /**
   * Project explicit draft chapters and scenes into publication chapter rows.
   *
   * Both publish paths call this single builder so scene ownership, ordering,
   * derived task bindings, and typed gate text cannot diverge.
   *
   * @throws \InvalidArgumentException
   */
  private function buildChaptersFromDraft(
    array $payload,
    ?array $quest_id_map = NULL,
    array $existing_chapters = [],
    array $existing_scenes = [],
  ): array {
    $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $tasks = array_values(array_filter((array) ($flow['tasks'] ?? []), 'is_array'));
    $items = array_values(array_filter((array) (($payload['objects']['items']['generation_specs'] ?? [])), 'is_array'));
    if ($quest_id_map === NULL) {
      $template_id = $this->sanitizeIdentifier((string) ($payload['storyline_id'] ?? ($payload['title'] ?? '')));
      if ($template_id === '') {
        $template_id = 'storyline';
      }
      $quest_id_map = self::questIdMapForTemplate($template_id, $tasks);
    }

    $existing_chapter_map = [];
    foreach ($existing_chapters as $chapter) {
      if (!is_array($chapter)) {
        continue;
      }
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
      if ($chapter_id !== '') {
        $existing_chapter_map[$chapter_id] = $chapter;
      }
    }
    $existing_scene_map = [];
    foreach ($existing_scenes as $scene) {
      if (!is_array($scene)) {
        continue;
      }
      $scene_id = trim((string) ($scene['scene_id'] ?? ''));
      if ($scene_id !== '') {
        $existing_scene_map[$scene_id] = $scene;
      }
    }

    $authored_chapters = array_values(array_filter((array) ($flow['chapters'] ?? []), 'is_array'));
    $authored_scenes = array_values(array_filter((array) ($flow['scenes'] ?? []), 'is_array'));
    $has_explicit = $authored_chapters !== [] || $authored_scenes !== [];
    if (!$has_explicit) {
      $legacy_rows = array_values(array_filter((array) ($flow['journal_entries'] ?? []), 'is_array'));
      if ($legacy_rows === []) {
        return $this->legacyFallbackChapters($payload, $quest_id_map);
      }
      $template_id = $this->sanitizeIdentifier((string) ($payload['storyline_id'] ?? ($payload['title'] ?? '')));
      if ($template_id === '') {
        $template_id = 'storyline';
      }
      $default_chapter_id = $this->sanitizeIdentifier((string) ($legacy_rows[0]['chapter_id'] ?? ''));
      if ($default_chapter_id === '') {
        $default_chapter_id = $template_id . '-chapter';
      }
      $chapter_order = [];
      foreach ($legacy_rows as $row) {
        $chapter_id = $this->sanitizeIdentifier((string) ($row['chapter_id'] ?? ''));
        if ($chapter_id === '') {
          $chapter_id = $default_chapter_id;
        }
        if (!isset($chapter_order[$chapter_id])) {
          $chapter_order[$chapter_id] = count($chapter_order);
        }
      }
      foreach (array_keys($chapter_order) as $chapter_id) {
        $existing = $existing_chapter_map[$chapter_id] ?? [];
        $authored_chapters[] = [
          'chapter_id' => $chapter_id,
          'order' => $chapter_order[$chapter_id] + 1,
          'title' => trim((string) ($existing['name'] ?? '')) ?: ucwords(str_replace(['-', '_'], ' ', $chapter_id)),
          'summary' => trim((string) ($existing['summary'] ?? ($payload['description'] ?? ''))),
        ];
      }
      foreach ($legacy_rows as $index => $row) {
        $chapter_id = $this->sanitizeIdentifier((string) ($row['chapter_id'] ?? ''));
        if ($chapter_id === '') {
          $chapter_id = $default_chapter_id;
        }
        $trigger_text = trim((string) ($row['trigger'] ?? ''));
        $scene = [
          'chapter_id' => $chapter_id,
          'scene_id' => trim((string) ($row['scene_id'] ?? '')),
          'order' => $this->positiveSceneOrder($row['order'] ?? NULL) ?? ($index + 1),
          'title' => trim((string) ($row['title'] ?? '')) ?: ('Scene ' . ($index + 1)),
          'summary' => trim((string) ($row['summary'] ?? $trigger_text)),
          'room_ids' => $row['room_ids'] ?? [],
        ];
        if ($trigger_text !== '') {
          $scene['legacy_trigger_text'] = $trigger_text;
        }
        $authored_scenes[] = $scene;
      }
    }
    elseif ($authored_chapters === []) {
      throw new \InvalidArgumentException('storyline_draft_chapter_required');
    }

    $chapters_by_id = [];
    $chapter_orders = [];
    foreach ($authored_chapters as $row) {
      $chapter_id = trim((string) ($row['chapter_id'] ?? ''));
      if ($chapter_id === '') {
        throw new \InvalidArgumentException('storyline_draft_chapter_id_required');
      }
      if (isset($chapters_by_id[$chapter_id])) {
        throw new \InvalidArgumentException("storyline_draft_chapter_id_duplicate:{$chapter_id}");
      }
      $order = $row['order'] ?? NULL;
      if (!is_int($order) || $order < 1) {
        throw new \InvalidArgumentException("storyline_draft_chapter_order_invalid:{$chapter_id}");
      }
      if (isset($chapter_orders[$order])) {
        throw new \InvalidArgumentException("storyline_draft_chapter_order_duplicate:{$order}");
      }
      $chapter_orders[$order] = TRUE;
      $title = trim((string) ($row['title'] ?? ''));
      if ($title === '') {
        throw new \InvalidArgumentException("storyline_draft_chapter_title_required:{$chapter_id}");
      }
      $existing = $existing_chapter_map[$chapter_id] ?? [];
      $chapter = $existing;
      $chapter['chapter_id'] = $chapter_id;
      $chapter['name'] = $title;
      $chapter['summary'] = trim((string) ($row['summary'] ?? ($existing['summary'] ?? '')));
      $chapter['order'] = $order;
      if (array_key_exists('controlled_actor_id', $row)) {
        $chapter['controlled_actor_id'] = trim((string) $row['controlled_actor_id']);
      }
      if (array_key_exists('themes', $row)) {
        $chapter['themes'] = $this->normalizeCsvReferences($row['themes']);
      }
      $chapter['quest_ids'] = [];
      $chapter['asset_references'] = array_values(array_filter((array) ($existing['asset_references'] ?? []), 'is_array'));
      $chapter['gates'] = array_values(array_filter((array) ($existing['gates'] ?? []), 'is_array'));
      $chapter['scenes'] = [];
      $chapters_by_id[$chapter_id] = $chapter;
    }
    uasort($chapters_by_id, static fn(array $a, array $b): int => $a['order'] <=> $b['order']
      ?: strcmp((string) $a['chapter_id'], (string) $b['chapter_id']));

    $dungeons_by_id = [];
    foreach ((array) ($payload['objects']['dungeons']['generation_specs'] ?? []) as $dungeon) {
      $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
      if ($dungeon_id !== '') {
        $dungeons_by_id[$dungeon_id] = is_array($dungeon) ? $dungeon : ['dungeon_id' => $dungeon_id];
      }
    }
    $room_specs_by_id = [];
    foreach ((array) ($payload['objects']['rooms']['generation_specs'] ?? []) as $room_spec) {
      if (!is_array($room_spec)) {
        continue;
      }
      $room_spec_id = trim((string) ($room_spec['room_id'] ?? ''));
      if ($room_spec_id !== '') {
        $room_specs_by_id[$room_spec_id] = $room_spec;
      }
    }

    $scene_ids = [];
    foreach ($authored_scenes as $row) {
      $scene_id = trim((string) ($row['scene_id'] ?? ''));
      if ($scene_id === '') {
        throw new \InvalidArgumentException('storyline_draft_scene_id_required');
      }
      if (isset($scene_ids[$scene_id])) {
        throw new \InvalidArgumentException("storyline_draft_scene_id_duplicate:{$scene_id}");
      }
      $scene_ids[$scene_id] = TRUE;
    }
    $tasks_by_scene = [];
    foreach ($tasks as $task_index => $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      $scene_id = trim((string) ($task['scene_id'] ?? ''));
      if ($task_id === '' || $scene_id === '') {
        throw new \InvalidArgumentException('storyline_draft_task_scene_required');
      }
      if (!isset($scene_ids[$scene_id])) {
        throw new \InvalidArgumentException("storyline_draft_task_scene_unknown:{$scene_id}");
      }
      $tasks_by_scene[$scene_id][] = $this->scopedQuestReference($quest_id_map, $task_id);
    }
    foreach ($items as $item) {
      $task_id = trim((string) ($item['quest_id'] ?? ''));
      $scene_id = trim((string) ($item['scene_id'] ?? ''));
      if ($task_id !== '' && $scene_id !== '' && isset($scene_ids[$scene_id])) {
        $tasks_by_scene[$scene_id][] = $this->scopedQuestReference($quest_id_map, $task_id);
      }
    }

    $scene_orders = [];
    $built_scenes = [];
    $min_scene_orders = [];
    foreach ($authored_scenes as $authored_row) {
      $authored_chapter = trim((string) ($authored_row['chapter_id'] ?? ''));
      $authored_order = $authored_row['order'] ?? NULL;
      if ($authored_chapter !== '' && is_int($authored_order) && $authored_order >= 1) {
        $min_scene_orders[$authored_chapter] = isset($min_scene_orders[$authored_chapter])
          ? min($min_scene_orders[$authored_chapter], $authored_order)
          : $authored_order;
      }
    }
    $first_chapter_id = (string) array_key_first($chapters_by_id);
    foreach ($authored_scenes as $index => $row) {
      $scene_id = trim((string) ($row['scene_id'] ?? ''));
      $chapter_id = trim((string) ($row['chapter_id'] ?? ''));
      if ($chapter_id === '') {
        throw new \InvalidArgumentException("storyline_draft_scene_chapter_required:{$scene_id}");
      }
      if (!isset($chapters_by_id[$chapter_id])) {
        throw new \InvalidArgumentException("storyline_draft_unknown_chapter:{$chapter_id}");
      }
      $order = $row['order'] ?? NULL;
      if (!is_int($order) || $order < 1) {
        throw new \InvalidArgumentException("storyline_draft_scene_order_invalid:{$scene_id}");
      }
      if (isset($scene_orders[$chapter_id][$order])) {
        throw new \InvalidArgumentException("storyline_draft_scene_order_duplicate:{$chapter_id}:{$order}");
      }
      $scene_orders[$chapter_id][$order] = TRUE;
      $title = trim((string) ($row['title'] ?? ''));
      if ($title === '') {
        throw new \InvalidArgumentException("storyline_draft_scene_title_required:{$scene_id}");
      }
      $existing = $existing_scene_map[$scene_id] ?? [];
      $scene = $existing;
      $scene['scene_id'] = $scene_id;
      $scene['name'] = $title;
      $scene['summary'] = trim((string) ($row['summary'] ?? ''));
      $scene['order'] = $order;
      $quest_ids = array_values(array_unique($tasks_by_scene[$scene_id] ?? []));
      if (array_key_exists('task_ids', $row)) {
        $authored_task_ids = array_values(array_unique(array_map(
          fn(mixed $task_id): string => $this->scopedQuestReference($quest_id_map, trim((string) $task_id)),
          array_filter((array) $row['task_ids'], 'is_scalar')
        )));
        $expected = $quest_ids;
        sort($authored_task_ids);
        sort($expected);
        if ($authored_task_ids !== $expected) {
          throw new \InvalidArgumentException("storyline_draft_scene_task_ids_mismatch:{$scene_id}");
        }
      }
      $scene['quest_ids'] = $quest_ids;

      $legacy_trigger_text = trim((string) ($row['legacy_trigger_text'] ?? ''));
      if ($legacy_trigger_text !== '') {
        $gates = array_values(array_filter((array) ($existing['gates'] ?? []), 'is_array'));
        $gates[0] = is_array($gates[0] ?? NULL) ? $gates[0] : [];
        $gates[0]['trigger'] = $legacy_trigger_text;
        $gates[0]['progression_gate'] = $legacy_trigger_text;
        unset($gates[0]['trigger_type'], $gates[0]['trigger_ref']);
        $scene['gates'] = $gates;
      }
      else {
        $first_in_chapter = ($min_scene_orders[$chapter_id] ?? $order) === $order;
        $first_in_storyline = $first_in_chapter && $chapter_id === $first_chapter_id;
        $trigger = $this->normalizeSceneTrigger(
          $row['trigger'] ?? NULL, $first_in_storyline, $first_in_chapter);
        $gate_text = $this->sceneGateText($trigger);
        $gates = array_values(array_filter((array) ($existing['gates'] ?? []), 'is_array'));
        $gate = is_array($gates[0] ?? NULL) ? $gates[0] : [];
        $gate['trigger'] = $gate_text;
        $gate['progression_gate'] = $gate_text;
        $gate['trigger_type'] = $trigger['type'];
        if (($trigger['ref_id'] ?? '') !== '') {
          $gate['trigger_ref'] = $trigger['ref_id'];
        }
        else {
          unset($gate['trigger_ref']);
        }
        if (($trigger['condition'] ?? '') !== '') {
          $gate['trigger_condition'] = $trigger['condition'];
        }
        else {
          unset($gate['trigger_condition']);
        }
        $gates[0] = $gate;
        $scene['gates'] = array_values($gates);
      }

      if (array_key_exists('entry_text', $row)) {
        if (is_string($row['entry_text']) && $row['entry_text'] !== '') {
          $scene['entry_text'] = $row['entry_text'];
        }
        else {
          unset($scene['entry_text']);
        }
      }
      foreach (['character_ids', 'themes'] as $list_field) {
        if (array_key_exists($list_field, $row)) {
          $scene[$list_field] = $this->normalizeCsvReferences($row[$list_field]);
        }
      }
      foreach (['central_conflict', 'dramatic_function', 'foreshadows_scene_id'] as $string_field) {
        if (array_key_exists($string_field, $row)) {
          $scene[$string_field] = trim((string) $row[$string_field]);
        }
      }
      if (array_key_exists('relationship_changes', $row)) {
        $scene['relationship_changes'] = array_values(array_filter((array) $row['relationship_changes'], 'is_array'));
      }
      if (array_key_exists('room_ids', $row)) {
        $scene['asset_references'] = array_values(array_filter(
          (array) ($scene['asset_references'] ?? []),
          static fn(mixed $reference): bool => !is_array($reference)
            || strtolower(trim((string) ($reference['asset_type'] ?? ''))) !== 'room'
        ));
        $scene_room_ids = $this->normalizeCsvReferences($row['room_ids']);
        $room_binding_rows = [];
        foreach ($scene_room_ids as $room_id) {
          if (!isset($dungeons_by_id[$room_id])) {
            $room_binding_rows[] = $room_specs_by_id[$room_id] ?? ['room_id' => $room_id];
          }
        }
        $room_district_bindings = [];
        $unresolved_scene_rooms = [];
        if ($room_binding_rows !== []) {
          $resolution = $this->storylineManager->resolveAuthoredRoomDungeonBindings(
            $room_binding_rows,
            array_values($dungeons_by_id)
          );
          foreach ($resolution['rooms'] as $resolved_room) {
            $resolved_room_id = trim((string) ($resolved_room['room_id'] ?? ''));
            $resolved_district_id = trim((string) ($resolved_room['dungeon_id'] ?? ''));
            if ($resolved_room_id !== '' && $resolved_district_id !== '') {
              $room_district_bindings[$resolved_room_id] = $resolved_district_id;
            }
          }
          foreach ($resolution['unresolved'] as $unresolved_room) {
            $unresolved_room_id = trim((string) ($unresolved_room['room_id'] ?? ''));
            if ($unresolved_room_id !== '') {
              $unresolved_scene_rooms[$unresolved_room_id] = $unresolved_room;
            }
          }
        }
        $seen_scene_districts = [];
        foreach ((array) ($scene['asset_references'] ?? []) as $existing_reference) {
          if (is_array($existing_reference)
            && strtolower(trim((string) ($existing_reference['asset_type'] ?? ''))) === 'district') {
            $existing_id = trim((string) ($existing_reference['asset_id'] ?? ''));
            if ($existing_id !== '') {
              $seen_scene_districts[$existing_id] = TRUE;
            }
          }
        }
        foreach ($scene_room_ids as $room_id) {
          if (isset($dungeons_by_id[$room_id])) {
            if (!isset($seen_scene_districts[$room_id])) {
              $seen_scene_districts[$room_id] = TRUE;
              $scene['asset_references'][] = [
                'asset_type' => 'district',
                'asset_id' => $room_id,
                'asset_role' => 'scene-district',
                'source_scope' => 'scene',
              ];
            }
            continue;
          }
          $district_id = $room_district_bindings[$room_id] ?? '';
          if ($district_id === '') {
            $reason = (string) ($unresolved_scene_rooms[$room_id]['reason'] ?? 'no_canonical_placement');
            $candidates = array_values(array_map('strval', (array) ($unresolved_scene_rooms[$room_id]['candidate_dungeon_ids'] ?? [])));
            $suffix = $candidates === [] ? '' : ':' . implode(',', $candidates);
            throw new \InvalidArgumentException(
              "storyline_draft_scene_room_district_unresolved:{$scene_id}:{$room_id}:{$reason}{$suffix}"
            );
          }
          if (!isset($dungeons_by_id[$district_id])) {
            throw new \InvalidArgumentException(
              "storyline_draft_scene_room_district_undeclared:{$scene_id}:{$room_id}:{$district_id}"
            );
          }
          $scene['asset_references'][] = [
            'asset_type' => 'room',
            'asset_id' => $room_id,
            'asset_role' => 'scene-room',
            'source_scope' => 'scene',
            'link_data' => [
              'district_id' => $district_id,
            ],
          ];
        }
      }
      if (!array_filter(
        (array) ($scene['asset_references'] ?? []),
        static fn(mixed $reference): bool => is_array($reference)
          && strtolower(trim((string) ($reference['asset_type'] ?? ''))) === 'district',
      )) {
        $primary_dungeon_id = '';
        foreach (array_keys($dungeons_by_id) as $dungeon_id) {
          $primary_dungeon_id = $dungeon_id;
          break;
        }
        if ($primary_dungeon_id !== '') {
          $scene['asset_references'][] = [
            'asset_type' => 'district',
            'asset_id' => $primary_dungeon_id,
            'asset_role' => 'scene-district',
            'source_scope' => 'scene',
          ];
        }
      }
      if (!isset($scene['asset_references'])) {
        $scene['asset_references'] = [];
      }
      $built_scenes[] = ['chapter_id' => $chapter_id] + $scene;
    }

    foreach ($built_scenes as $scene) {
      $chapter_id = $scene['chapter_id'];
      unset($scene['chapter_id']);
      $chapters_by_id[$chapter_id]['scenes'][] = $scene;
      $chapters_by_id[$chapter_id]['quest_ids'] = array_values(array_unique(array_merge(
        (array) $chapters_by_id[$chapter_id]['quest_ids'],
        (array) $scene['quest_ids']
      )));
    }
    foreach ($chapters_by_id as &$chapter) {
      usort($chapter['scenes'], static fn(array $a, array $b): int => $a['order'] <=> $b['order']
        ?: strcmp((string) $a['scene_id'], (string) $b['scene_id']));
    }
    unset($chapter);
    return array_values($chapters_by_id);
  }

  private function legacyFallbackChapters(array $payload, array $quest_id_map): array {
    $template_id = $this->sanitizeIdentifier((string) ($payload['storyline_id'] ?? ($payload['title'] ?? '')));
    if ($template_id === '') {
      $template_id = 'storyline';
    }
    $default_chapter_id = $template_id . '-chapter';
    $tasks = array_values(array_filter((array) ($payload['process_flow']['tasks'] ?? []), 'is_array'));
    $tasks_by_scene = [];
    foreach ($tasks as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      $scene_id = trim((string) ($task['scene_id'] ?? ''));
      if ($task_id !== '' && $scene_id !== '') {
        $tasks_by_scene[$scene_id][] = $this->scopedQuestReference($quest_id_map, $task_id);
      }
    }
    $scene = [
      'scene_id' => $default_chapter_id . '-scene-1',
      'name' => 'Opening Scene',
      'summary' => trim((string) ($payload['description'] ?? '')),
      'order' => 0,
      'quest_ids' => array_values(array_unique($tasks_by_scene[$default_chapter_id . '-scene-1'] ?? [])),
      'asset_references' => [],
      'gates' => [],
    ];
    return [[
      'chapter_id' => $default_chapter_id,
      'name' => 'Primary chapter',
      'summary' => trim((string) ($payload['description'] ?? '')),
      'order' => 0,
      'quest_ids' => $scene['quest_ids'],
      'asset_references' => [],
      'gates' => [],
      'scenes' => [$scene],
    ]];
  }

  private function normalizeSceneTrigger(
    mixed $trigger,
    bool $first_in_storyline,
    bool $first_in_chapter,
  ): array {
    if (is_array($trigger)) {
      $trigger_type = trim((string) ($trigger['type'] ?? ''));
      if ($trigger_type === '') {
        throw new \InvalidArgumentException('storyline_draft_scene_trigger_required');
      }
    }
    else {
      $trigger = NULL;
      $trigger_type = '';
    }
    if ($trigger === NULL || $trigger_type === '') {
      if ($first_in_chapter) {
        $trigger_type = $first_in_storyline ? 'storyline_entry' : 'previous_scene_complete';
      }
      else {
        $trigger_type = 'previous_scene_complete';
      }
      $trigger = ['type' => $trigger_type];
    }
    if (!in_array($trigger_type, ['storyline_entry', 'previous_scene_complete'], TRUE)) {
      throw new \InvalidArgumentException("storyline_draft_scene_trigger_invalid:{$trigger_type}");
    }
    $normalized = ['type' => $trigger_type];
    if (isset($trigger['ref_id']) && trim((string) $trigger['ref_id']) !== '') {
      $normalized['ref_id'] = trim((string) $trigger['ref_id']);
    }
    if (isset($trigger['condition']) && trim((string) $trigger['condition']) !== '') {
      $normalized['condition'] = trim((string) $trigger['condition']);
    }
    return $normalized;
  }

  private function sceneGateText(array $trigger): string {
    $type = trim((string) ($trigger['type'] ?? ''));
    return match ($type) {
      'storyline_entry' => 'Begin the storyline',
      'previous_scene_complete' => 'Complete the previous scene',
      default => throw new \InvalidArgumentException("storyline_draft_scene_trigger_invalid:{$type}"),
    };
  }

  /**
   * Normalize identifiers to the storyline schema pattern.
   */
  private function sanitizeIdentifier(string $value): string {
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9_-]+/', '-', $value) ?? '';
    $value = trim($value, '-_');
    if ($value === '') {
      return '';
    }
    return preg_replace('/-+/', '-', $value) ?? '';
  }

  /**
   * Allocates a draft-scoped identifier that satisfies the schema constraints.
   *
   * @param array<string, true> $used
   */
  private function allocateScopedIdentifier(string $prefix, string $seed, array &$used, int $max_length = StorylineDraftIdIntegrityService::ID_MAX_LENGTH): string {
    $base = $this->sanitizeIdentifier(str_replace('_', '-', $prefix . $seed));
    if ($base === '') {
      $base = $this->sanitizeIdentifier(str_replace('_', '-', $prefix));
    }
    if ($base === '') {
      $base = 'draft';
    }
    $id = self::truncateIdentifier($base, $max_length);
    for ($suffix = 2; isset($used[$id]); $suffix++) {
      $suffix_text = '-' . $suffix;
      $id = self::truncateIdentifier($base, $max_length - strlen($suffix_text)) . $suffix_text;
    }
    $used[$id] = TRUE;
    return $id;
  }

  private static function truncateIdentifier(string $id, int $max_length): string {
    if (strlen($id) > $max_length) {
      $id = substr($id, 0, $max_length);
    }
    $id = rtrim($id, '-');
    if ($id === '') {
      return 'draft';
    }
    if (strlen($id) < StorylineDraftIdIntegrityService::ID_MIN_LENGTH) {
      return str_pad($id, StorylineDraftIdIntegrityService::ID_MIN_LENGTH, '0');
    }
    return $id;
  }

  /**
   * Build the raw task ID to scoped canonical quest ID map for a template.
   */
  private static function questIdMapForTemplate(string $template_id, array $tasks): array {
    if (trim($template_id) === '') {
      throw new \InvalidArgumentException('storyline_draft_quest_identity_template_id_required');
    }
    $map = [];
    $scoped_owners = [];
    foreach ($tasks as $task) {
      if (!is_array($task)) {
        continue;
      }
      $raw = trim((string) ($task['task_id'] ?? ''));
      if ($raw === '') {
        continue;
      }
      if (isset($map[$raw])) {
        continue;
      }
      $scoped = StorylineQuestRecordBuilder::scopedQuestId($template_id, $raw);
      if (isset($scoped_owners[$scoped]) && $scoped_owners[$scoped] !== $raw) {
        throw new \InvalidArgumentException(
          'storyline_draft_quest_identity_collision:' . $template_id . ':' . $scoped_owners[$scoped] . ':' . $raw
        );
      }
      $scoped_owners[$scoped] = $raw;
      $map[$raw] = $scoped;
    }
    return $map;
  }

  /**
   * Resolve one projected canonical quest ID back to its raw authored task ID.
   *
   * @param array $scoped_to_raw
   *   Scoped quest ID to raw authored task ID map.
   * @param array $known_quest_ids
   *   Keyed set of raw IDs accepted verbatim (legacy raw tasks and external linked quests).
   */
  private function rawQuestIdFromTemplate(array $scoped_to_raw, string $value, array $known_quest_ids = []): string {
    $value = trim($value);
    if ($value === '') {
      return '';
    }
    if (isset($scoped_to_raw[$value])) {
      return $scoped_to_raw[$value];
    }
    if (in_array($value, $scoped_to_raw, TRUE)) {
      return $value;
    }
    if ($scoped_to_raw === [] || isset($known_quest_ids[$value])) {
      return $value;
    }
    throw new \UnexpectedValueException('storyline_template_quest_identity_unmapped:' . $value);
  }

  /**
   * Resolve a projected canonical quest reference to its scoped ID when owned.
   */
  private function scopedQuestReference(array $quest_id_map, string $value): string {
    $value = trim($value);
    if ($value !== '' && isset($quest_id_map[$value])) {
      return $quest_id_map[$value];
    }
    return $value;
  }

  /**
   * Read the stored raw-to-scoped quest map from canonical template metadata.
   */
  private function templateQuestIdMap(array $template): array {
    $stored = $template['metadata']['quest_id_map'] ?? [];
    if (!is_array($stored)) {
      return [];
    }
    $map = [];
    foreach ($stored as $raw => $scoped) {
      if (!is_scalar($raw) || !is_string($scoped)) {
        continue;
      }
      $raw = trim((string) $raw);
      $scoped = trim($scoped);
      if ($raw === '' || $scoped === '') {
        continue;
      }
      $map[$raw] = $scoped;
    }
    return $map;
  }

  /**
   * Project canonical storyline fields into draft row-oriented authoring sections.
   */
  private function hydrateDraftRowsFromCanonicalTemplate(array $payload, array $template_data): array {
    $chapters = array_values(array_filter((array) ($template_data['chapters'] ?? []), 'is_array'));
    $scoped_to_raw = array_flip($this->templateQuestIdMap($template_data));
    $known_quest_ids = [];
    $builder_tasks = $template_data['metadata']['storyline_builder']['tasks'] ?? [];
    $builder_tasks_by_id = [];
    foreach (is_array($builder_tasks) ? $builder_tasks : [] as $builder_task) {
      if (!is_array($builder_task)) {
        continue;
      }
      $raw_id = trim((string) ($builder_task['task_id'] ?? ''));
      if ($raw_id !== '') {
        $known_quest_ids[$raw_id] = TRUE;
        $builder_tasks_by_id[$raw_id] = $builder_task;
      }
    }
    foreach ((array) ($template_data['linked_quests'] ?? []) as $linked_key => $linked) {
      $linked_key = trim((string) $linked_key);
      if ($linked_key !== '' && !isset($scoped_to_raw[$linked_key])) {
        $known_quest_ids[$linked_key] = TRUE;
      }
    }
    $journal_rows = [];
    $template_scene_rows = [];
    $chapter_rows = [];
    $task_rows = [];
    $raw_chapter_orders = [];
    foreach ($chapters as $chapter_index => $chapter) {
      $raw_chapter_orders[$chapter_index] = (int) ($chapter['order'] ?? $chapter_index);
    }
    $canonical_chapters_zero_based = in_array(0, $raw_chapter_orders, TRUE);
    foreach ($chapters as $chapter_index => $chapter) {
      $chapter_id = (string) ($chapter['chapter_id'] ?? '');
      $chapter_rows[] = [
        'chapter_id' => $chapter_id,
        ...(isset($chapter['controlled_actor_id']) && is_string($chapter['controlled_actor_id'])
          ? ['controlled_actor_id' => $chapter['controlled_actor_id']]
          : []),
        'order' => max(1, $raw_chapter_orders[$chapter_index] + ($canonical_chapters_zero_based ? 1 : 0)),
        'title' => (string) ($chapter['name'] ?? $chapter['title'] ?? ''),
        'summary' => (string) ($chapter['summary'] ?? ''),
      ] + (isset($chapter['themes']) && is_array($chapter['themes']) ? ['themes' => array_values($chapter['themes'])] : []);
      $scenes = array_values(array_filter((array) ($chapter['scenes'] ?? []), 'is_array'));
      foreach ($scenes as $scene) {
        $gates = is_array($scene['gates'][0] ?? NULL) ? $scene['gates'][0] : [];
        $scene_id = (string) ($scene['scene_id'] ?? '');
        $scene_row = [
          'chapter_id' => $chapter_id,
          'scene_id' => $scene_id,
          'order' => max(1, (int) ($scene['order'] ?? 0)),
          'title' => (string) ($scene['name'] ?? $scene['title'] ?? ''),
          'summary' => (string) ($scene['summary'] ?? ''),
          'trigger' => (string) ($gates['trigger'] ?? ''),
          'room_ids' => implode(', ', array_values(array_filter(array_map(
            static fn(array $reference): string => strtolower(trim((string) ($reference['asset_type'] ?? ''))) === 'room'
              ? trim((string) ($reference['asset_id'] ?? ''))
              : '',
            array_values(array_filter((array) ($scene['asset_references'] ?? []), 'is_array'))
          )))),
        ];
        $template_scene_rows[] = [
          'template_scene' => $scene,
          'gates' => $gates,
        ];
        $journal_rows[] = $scene_row;
        foreach (array_values(array_filter((array) ($scene['quest_ids'] ?? []), 'is_string')) as $quest_id) {
          $task_rows[] = [
            'task_id' => $this->rawQuestIdFromTemplate($scoped_to_raw, $quest_id, $known_quest_ids),
            'scene_id' => (string) ($scene['scene_id'] ?? ''),
            'owner' => 'party',
            'requirement' => '',
          ];
        }
      }
    }
    $questline = is_array($template_data['questline'] ?? NULL) ? $template_data['questline'] : [];
    $quest_nodes = array_values(array_filter((array) ($questline['quest_nodes'] ?? []), 'is_array'));
    $branch_rows = [];
    if ($quest_nodes !== []) {
      $task_rows = [];
      foreach ($quest_nodes as $node) {
        $node_quest_id = $this->rawQuestIdFromTemplate($scoped_to_raw, (string) ($node['quest_id'] ?? ''), $known_quest_ids);
        $map_references = fn($references): array => array_map(
          fn(string $reference): string => $this->rawQuestIdFromTemplate($scoped_to_raw, $reference, $known_quest_ids),
          array_values(array_filter((array) $references, 'is_string'))
        );
        $builder_node_task = is_array($builder_tasks_by_id[$node_quest_id] ?? NULL)
          ? $builder_tasks_by_id[$node_quest_id]
          : NULL;
        $builder_node_approaches = array_values(array_filter(
          (array) ($builder_node_task['approaches'] ?? []),
          'is_array'
        ));
        $approaches = [];
        $decision_rows = [];
        $choice_index = 0;
        foreach (array_values(array_filter((array) ($node['choices'] ?? []), 'is_array')) as $choice) {
          $choice_id = (string) ($choice['choice_id'] ?? '');
          $decision_id = (string) ($choice['decision_id'] ?? '');
          $projected_approach = is_array($choice['approach'] ?? NULL) ? $choice['approach'] : NULL;
          $linked_approach_id = '';
          if ($projected_approach !== NULL) {
            $projection_suffix = '';
            if (str_starts_with($decision_id, 'decision-') && str_starts_with($choice_id, 'choice-')) {
              $decision_suffix = substr($decision_id, strlen('decision-'));
              if ($decision_suffix !== '' && $decision_suffix === substr($choice_id, strlen('choice-'))) {
                $projection_suffix = $decision_suffix;
              }
            }
            $is_projection_choice = $projection_suffix !== '';
            $approach_id = 'approach-' . $node_quest_id . '-' . (count($approaches) + 1);
            if ($is_projection_choice) {
              $approach_prefix = 'approach-' . $node_quest_id . '-';
              if (str_starts_with($projection_suffix, $approach_prefix)) {
                $projected_reference = substr($projection_suffix, strlen($approach_prefix));
                if ($projected_reference !== '') {
                  $approach_id = $projected_reference;
                }
              }
              elseif ($projection_suffix === 'complete-' . $node_quest_id) {
                $approach_id = 'complete';
              }
            }
            else {
              $matched_builder_approach = $this->matchBuilderApproachForChoice(
                $builder_node_approaches,
                $choice_id,
                (string) ($choice['label'] ?? ''),
                $choice_index,
              );
              $builder_approach_id = trim((string) ($matched_builder_approach['approach_id'] ?? ''));
              if ($builder_approach_id !== '') {
                $approach_id = $builder_approach_id;
              }
              $linked_approach_id = $approach_id;
            }
            $approaches[] = [
              'approach_id' => $approach_id,
              'label' => (string) ($choice['label'] ?? ''),
              'visibility' => (string) ($projected_approach['visibility'] ?? 'known'),
              'outcome_label' => (string) ($projected_approach['outcome_label'] ?? ''),
              'objective_ids' => array_values(array_filter((array) ($projected_approach['objective_ids'] ?? []), 'is_string')),
              'target_task_id' => $this->rawQuestIdFromTemplate($scoped_to_raw, (string) ($projected_approach['target_quest_id'] ?? $choice['target_quest_id'] ?? ''), $known_quest_ids),
              'target_scene_id' => (string) ($projected_approach['target_scene_id'] ?? $choice['target_scene_id'] ?? ''),
              'terminal' => !empty($projected_approach['terminal']) || !empty($choice['terminal']),
              'decision_choice_id' => $is_projection_choice ? NULL : $choice_id,
            ] + (isset($projected_approach['reveal_when']) && is_array($projected_approach['reveal_when'])
              ? ['reveal_when' => $projected_approach['reveal_when']]
              : []) + (isset($projected_approach['rewards']) && is_array($projected_approach['rewards'])
              ? ['rewards' => $projected_approach['rewards']]
              : []);
            if ($is_projection_choice) {
              continue;
            }
          }
          $choice_index++;
          $decision_rows[] = [
            'decision_id' => $decision_id,
            'source_task_id' => $node_quest_id,
            'choice_id' => $choice_id,
            'label' => (string) ($choice['label'] ?? ''),
            'trigger' => is_array($choice['trigger'] ?? NULL) ? $choice['trigger'] : [],
            'effects' => is_array($choice['effects'] ?? NULL) ? $choice['effects'] : [],
            'target_task_id' => $this->rawQuestIdFromTemplate($scoped_to_raw, (string) ($choice['target_quest_id'] ?? ''), $known_quest_ids),
            'target_scene_id' => (string) ($choice['target_scene_id'] ?? ''),
            'terminal' => !empty($choice['terminal']),
          ] + ($linked_approach_id !== '' ? ['approach_id' => $linked_approach_id] : []);
        }
        foreach ($decision_rows as $decision_index => $decision_row) {
          if (($decision_row['approach_id'] ?? '') !== '') {
            continue;
          }
          foreach ($approaches as $approach_row) {
            if (($approach_row['decision_choice_id'] ?? NULL) === $decision_row['choice_id']) {
              $decision_rows[$decision_index]['approach_id'] = (string) $approach_row['approach_id'];
              break;
            }
          }
        }
        $task_row = [
          'task_id' => $node_quest_id,
          'chapter_id' => (string) ($node['chapter_id'] ?? ''),
          'scene_id' => (string) ($node['scene_id'] ?? ''),
          'status' => (string) ($node['status'] ?? 'available'),
          'unlocks_after' => implode(', ', $map_references($node['unlocks_after'] ?? [])),
          'unlocks_to' => implode(', ', $map_references($node['unlocks_to'] ?? [])),
          'unlock_condition' => (string) ($node['unlock_condition'] ?? ''),
          'goal' => [
            'goal_id' => 'goal-' . $node_quest_id,
            'text' => (string) ($node['goal']['goal_text'] ?? ''),
            'completion' => 'any_approach',
          ],
          'approaches' => $approaches,
        ] + (is_array($node['goal'] ?? NULL) ? array_filter([
          'gm_notes' => (string) ($node['goal']['gm_notes'] ?? ''),
          'open_resolution' => isset($node['goal']['open_resolution']) ? (bool) $node['goal']['open_resolution'] : NULL,
        ], static fn($value): bool => $value !== NULL && $value !== '') : []);
        if (isset($builder_tasks_by_id[$node_quest_id])) {
          $task_row = array_replace(
            $task_row,
            $builder_tasks_by_id[$node_quest_id],
            ['task_id' => $node_quest_id]
          );
        }
        $task_rows[] = $task_row;
        foreach ($decision_rows as $decision_row) {
          $branch_rows[] = $decision_row;
        }
      }
    }
    $actors = [];
    $actor_relationships = [];
    foreach (array_values(array_filter((array) ($template_data['contacts'] ?? []), 'is_array')) as $contact) {
      foreach ((array) ($contact['introduces_to'] ?? []) as $link) {
        if (is_array($link) && ($link['relationship_state']['authored_in'] ?? '') === 'storyline_actor_relationships') {
          $actor_relationships[] = [
            'source_actor_id' => (string) ($contact['entity_id'] ?? ''),
            'target_actor_id' => (string) $link['entity_id'],
            'attitude' => (string) $link['attitude'],
            'bond' => (string) ($link['relationship_state']['bond'] ?? ''),
            'notes' => (string) $link['notes'],
          ];
        }
      }
      $actors[] = [
        'affiliations' => array_values(array_filter((array) ($contact['relationship_state']['authored_affiliations'] ?? []), 'is_array')),
        'contact_id' => (string) ($contact['contact_id'] ?? ''),
        'actor_id' => (string) ($contact['entity_id'] ?? ''),
        'role' => (string) ($contact['role'] ?? 'contact'),
        'display_name' => (string) ($contact['display_name'] ?? ''),
        'motivation' => (string) ($contact['notes'] ?? ''),
        'dialogue' => (string) ($contact['relationship_state']['authored_details']['dialogue'] ?? ''),
        'knowledge' => (string) ($contact['relationship_state']['authored_details']['knowledge'] ?? ''),
        ...(array_key_exists('storyline_attributes', (array) ($contact['relationship_state'] ?? []))
          ? ['additional_attributes' => $contact['relationship_state']['storyline_attributes']]
          : []),
        'attitude' => (string) ($contact['attitude'] ?? 'indifferent'),
        'availability' => (string) ($contact['availability'] ?? 'available'),
        'chapter_id' => (string) ($contact['relationship_state']['chapter_id'] ?? ''),
        'scene_id' => (string) ($contact['relationship_state']['scene_id'] ?? ''),
        'location_id' => (string) ($contact['relationship_state']['runtime_materialization']['canonical_location_id'] ?? ''),
      ];
    }
    $dungeons = [];
    $rooms = [];
    foreach (array_values(array_filter((array) ($template_data['asset_references'] ?? []), 'is_array')) as $reference) {
      $asset_type = strtolower(trim((string) ($reference['asset_type'] ?? '')));
      if ($asset_type === 'district') {
        $dungeons[] = [
          'dungeon_id' => (string) ($reference['asset_id'] ?? ''),
          'chapter_id' => (string) ($reference['chapter_id'] ?? ''),
          'purpose' => (string) ($reference['link_data']['purpose'] ?? $reference['asset_role'] ?? ''),
          'entrance_room' => (string) ($reference['link_data']['entrance_room_id'] ?? ''),
        ];
      }
      elseif ($asset_type === 'room') {
        $rooms[] = [
          'dungeon_id' => (string) ($reference['link_data']['district_id'] ?? ''),
          'chapter_id' => (string) ($reference['chapter_id'] ?? ''),
          'scene_id' => (string) ($reference['scene_id'] ?? ''),
          'room_id' => (string) ($reference['asset_id'] ?? ''),
          'narrative' => (string) ($reference['link_data']['narrative'] ?? $reference['asset_role'] ?? ''),
        ];
      }
    }
    $items = [];
    foreach (array_values(array_filter((array) ($template_data['asset_references'] ?? []), 'is_array')) as $reference) {
      if (strtolower(trim((string) ($reference['asset_type'] ?? ''))) !== 'item') {
        continue;
      }
      $items[] = [
        'item_id' => (string) ($reference['asset_id'] ?? ''),
        'purpose' => (string) ($reference['link_data']['purpose'] ?? $reference['asset_role'] ?? ''),
        'acquisition' => (string) ($reference['notes'] ?? ''),
        'chapter_id' => (string) ($reference['chapter_id'] ?? ''),
        'scene_id' => (string) ($reference['scene_id'] ?? ''),
        'quest_id' => $this->rawQuestIdFromTemplate($scoped_to_raw, (string) ($reference['link_data']['quest_id'] ?? ''), $known_quest_ids),
        'actor_id' => (string) ($reference['link_data']['actor_id'] ?? ''),
        'prerequisite_ids' => implode(', ', array_values(array_filter((array) ($reference['link_data']['prerequisite_ids'] ?? []), 'is_string'))),
        'reward' => (string) ($reference['link_data']['reward'] ?? ''),
      ];
      $quantity = $this->placementCount($reference['link_data']['quantity'] ?? NULL);
      if ($quantity !== NULL && $quantity > 0) {
        $items[array_key_last($items)]['quantity'] = $quantity;
      }
      $storyline_location_h3 = trim((string) ($reference['link_data']['storyline_location_h3'] ?? ''));
      if ($storyline_location_h3 !== '') {
        $items[array_key_last($items)]['storyline_location_h3'] = $storyline_location_h3;
      }
      $inventory_actor_id = trim((string) ($reference['link_data']['inventory_actor_id'] ?? ''));
      if ($inventory_actor_id !== '') {
        $items[array_key_last($items)]['inventory_actor_id'] = $inventory_actor_id;
      }
      $storage_object_id = trim((string) ($reference['link_data']['storage_object_id'] ?? ''));
      if ($storage_object_id !== '') {
        $items[array_key_last($items)]['storage_object_id'] = $storage_object_id;
      }
    }
    $builder_items = $template_data['metadata']['storyline_builder']['items'] ?? [];
    if (is_array($builder_items) && $builder_items !== []) {
      $items = array_values(array_filter($builder_items, 'is_array'));
    }

    $metadata = is_array($template_data['metadata'] ?? NULL) ? $template_data['metadata'] : [];
    $builder = is_array($metadata['storyline_builder'] ?? NULL) ? $metadata['storyline_builder'] : [];
    $analysis = is_array($metadata['storyline_analysis'] ?? NULL) ? $metadata['storyline_analysis'] : [];
    $scene_annotations = is_array($analysis['scene_annotations'] ?? NULL) ? $analysis['scene_annotations'] : [];
    foreach ($journal_rows as &$journal_row) {
      $scene_id = trim((string) ($journal_row['scene_id'] ?? ''));
      $annotation = is_array($scene_annotations[$scene_id] ?? NULL) ? $scene_annotations[$scene_id] : [];
      $journal_row['summary'] = (string) ($annotation['summary'] ?? $journal_row['summary'] ?? '');
      $journal_row['central_conflict'] = (string) ($annotation['central_conflict'] ?? '');
      $journal_row['dramatic_function'] = (string) ($annotation['dramatic_function'] ?? '');
      $journal_row['themes'] = implode(', ', array_values(array_filter((array) ($annotation['themes'] ?? []), 'is_string')));
      $journal_row['character_ids'] = implode(', ', array_values(array_filter((array) ($annotation['character_ids'] ?? []), 'is_string')));
      $foreshadowing = array_values(array_filter((array) ($annotation['foreshadowing'] ?? []), 'is_array'));
      $journal_row['foreshadows_scene_id'] = (string) ($foreshadowing[0]['target_scene_id'] ?? '');
    }
    unset($journal_row);
    $scene_rows = [];
    foreach ($journal_rows as $index => $journal_row) {
      $template_scene = (array) ($template_scene_rows[$index]['template_scene'] ?? []);
      $gates = (array) ($template_scene_rows[$index]['gates'] ?? []);
      $trigger_type = trim((string) ($gates['trigger_type'] ?? ''));
      if (!in_array($trigger_type, ['storyline_entry', 'previous_scene_complete'], TRUE)) {
        $trigger_type = $index === 0 ? 'storyline_entry' : 'previous_scene_complete';
      }
      $trigger = ['type' => $trigger_type];
      if (trim((string) ($gates['trigger_ref'] ?? '')) !== '') {
        $trigger['ref_id'] = trim((string) $gates['trigger_ref']);
      }
      if (trim((string) ($gates['trigger_condition'] ?? '')) !== '') {
        $trigger['condition'] = trim((string) $gates['trigger_condition']);
      }
      $scene_row = [
        'chapter_id' => (string) $journal_row['chapter_id'],
        'scene_id' => (string) $journal_row['scene_id'],
        'order' => max(1, (int) ($journal_row['order'] ?? 0)),
        'title' => (string) $journal_row['title'],
        'summary' => (string) $journal_row['summary'],
        'trigger' => $trigger,
      ];
      if (trim((string) ($journal_row['room_ids'] ?? '')) !== '') {
        $scene_row['room_ids'] = $journal_row['room_ids'];
      }
      if (is_string($template_scene['entry_text'] ?? NULL) && $template_scene['entry_text'] !== '') {
        $scene_row['entry_text'] = $template_scene['entry_text'];
      }
      foreach (['character_ids', 'themes'] as $list_field) {
        if (trim((string) ($journal_row[$list_field] ?? '')) !== '') {
          $scene_row[$list_field] = $journal_row[$list_field];
        }
      }
      foreach (['central_conflict', 'dramatic_function', 'foreshadows_scene_id'] as $string_field) {
        if (trim((string) ($journal_row[$string_field] ?? '')) !== '') {
          $scene_row[$string_field] = (string) $journal_row[$string_field];
        }
      }
      if (is_array($template_scene['relationship_changes'] ?? NULL) && $template_scene['relationship_changes'] !== []) {
        $scene_row['relationship_changes'] = array_values($template_scene['relationship_changes']);
      }
      $scene_rows[] = $scene_row;
    }
    $payload['process_flow']['chapters'] = $chapter_rows;
    $payload['process_flow']['scenes'] = $scene_rows;
    unset($payload['process_flow']['journal_entries']);
    $payload['process_flow']['tasks'] = $task_rows;
    $payload['process_flow']['branch_choices'] = $branch_rows;
    if (is_array($builder['quest_defaults'] ?? NULL)) {
      $payload['process_flow']['quest_defaults'] = $builder['quest_defaults'];
    }
    $payload['process_flow']['objectives'] = array_map(
      function (array $objective) use ($scoped_to_raw, $known_quest_ids): array {
        $objective['task_id'] = $this->rawQuestIdFromTemplate($scoped_to_raw, (string) ($objective['task_id'] ?? ''), $known_quest_ids);
        return $objective;
      },
      array_values(array_filter((array) ($builder['objectives'] ?? []), 'is_array'))
    );
    $payload['process_flow']['conflicts'] = array_values(array_filter((array) ($analysis['conflicts'] ?? []), 'is_array'));
    $payload['process_flow']['narrative_architecture'] = $this->normalizeNarrativeArchitecture($builder['narrative_architecture'] ?? []);
    $payload['objects']['actors']['generation_specs'] = $actors;
    foreach ($payload['objects']['actors']['generation_specs'] as &$actor) {
      if (is_array($actor)) {
        $this->projectLinkedActorSheet($actor);
        if (trim((string) ($actor['portrait_url'] ?? '')) === '') {
          $portrait_url = $this->resolveStorylineActorPortraitUrl($actor);
          if ($portrait_url !== NULL) {
            $actor['portrait_url'] = $portrait_url;
          }
        }
      }
    }
    unset($actor);
    $payload['objects']['actors']['relationships'] = $actor_relationships;
    $payload['objects']['institutions'] = array_values(array_filter((array) ($builder['institutions'] ?? []), 'is_array'));
    $payload['objects']['actors']['validation_criteria'] = array_values((array) ($builder['actor_validation_criteria'] ?? []));
    $payload['objects']['dungeons']['generation_specs'] = $dungeons;
    $payload['objects']['rooms']['generation_specs'] = $this->storylineManager
      ->resolveAuthoredRoomDungeonBindings($rooms, $dungeons)['rooms'];
    $payload['objects']['rooms']['validation_criteria'] = array_values((array) ($builder['room_validation_criteria'] ?? []));
    $payload['objects']['items']['generation_specs'] = $items;
    $payload['objects']['items']['validation_criteria'] = array_values((array) ($builder['item_validation_criteria'] ?? []));
    $payload['orchestration']['generation'] = array_values((array) ($builder['generation_orchestration'] ?? []));
    $payload['orchestration']['validation'] = array_values((array) ($builder['validation_orchestration'] ?? []));
    return $this->normalizeStorylineActorAliases($payload);
  }

  /**
   * Resolve the authored approach ID for a decision choice from builder task rows.
   */
  private function matchBuilderApproachForChoice(array $approaches, string $choice_id, string $label, int $choice_index): array {
    foreach ($approaches as $approach) {
      if (trim((string) ($approach['decision_choice_id'] ?? '')) === $choice_id) {
        return $approach;
      }
    }
    foreach ($approaches as $approach) {
      if (trim((string) ($approach['label'] ?? '')) === trim($label)) {
        return $approach;
      }
    }
    return $approaches[$choice_index] ?? [];
  }

  private function normalizeStorylineActorAliases(array $payload): array {
    $canonical_template = $payload['canonical_template'] ?? NULL;
    $has_canonical_template = array_key_exists('canonical_template', $payload);
    unset($payload['canonical_template']);
    $aliases = $this->storylineActorAliases();
    $payload = $this->replaceStorylineActorAliases($payload, $aliases);
    if (!isset($payload['entry_broker_id']) || !isset($payload['entry_introduction_path'])) {
      $entry = is_array($canonical_template['metadata']['generated_outline']['entry_point'] ?? NULL)
        ? $canonical_template['metadata']['generated_outline']['entry_point']
        : [];
      $broker_id = (string) ($payload['entry_broker_id'] ?? $entry['broker_id'] ?? '');
      $payload['entry_broker_id'] = $aliases[$broker_id] ?? $broker_id;
      $payload['entry_introduction_path'] = (string) (
        $payload['entry_introduction_path']
        ?? $entry['introduction_path']
        ?? 'direct'
      );
    }
    $entry_actor_id = trim((string) ($payload['entry_actor_id'] ?? ''));
    $entry_broker_id = trim((string) ($payload['entry_broker_id'] ?? ''));
    if ($entry_broker_id === $entry_actor_id || $entry_broker_id === '') {
      $payload['entry_broker_id'] = '';
      $payload['entry_introduction_path'] = 'direct';
    }
    $actors = array_values(array_filter(
      (array) ($payload['objects']['actors']['generation_specs'] ?? []),
      'is_array',
    ));
    $merged = [];
    foreach ($actors as $actor) {
      $actor_id = trim((string) ($actor['actor_id'] ?? ''));
      if ($actor_id === '') {
        $merged[] = $actor;
        continue;
      }
      if (!isset($merged[$actor_id])) {
        $merged[$actor_id] = $actor;
        continue;
      }
      $current = $merged[$actor_id];
      $role_rank = static fn(string $role): int => match ($role) {
        'quest_giver' => 3,
        'broker' => 2,
        'npc', 'contact' => 1,
        default => 0,
      };
      if ($role_rank((string) ($actor['role'] ?? '')) > $role_rank((string) ($current['role'] ?? ''))) {
        $current['role'] = (string) $actor['role'];
      }
      foreach ($actor as $field => $value) {
        if (in_array($field, ['actor_id', 'affiliations', 'role'], TRUE)) {
          continue;
        }
        $current_value = $current[$field] ?? NULL;
        if ($current_value === NULL || $current_value === '' || $current_value === 'indifferent') {
          $current[$field] = $value;
        }
      }
      $affiliations = [];
      foreach (array_merge(
        (array) ($current['affiliations'] ?? []),
        (array) ($actor['affiliations'] ?? []),
      ) as $affiliation) {
        if (!is_array($affiliation) || trim((string) ($affiliation['institution_id'] ?? '')) === '') {
          continue;
        }
        $affiliations[(string) $affiliation['institution_id']] = $affiliation;
      }
      $current['affiliations'] = array_values($affiliations);
      $merged[$actor_id] = $current;
    }
    $payload['objects']['actors']['generation_specs'] = array_values($merged);
    $relationships = [];
    foreach ((array) ($payload['objects']['actors']['relationships'] ?? []) as $relationship) {
      if (!is_array($relationship)) {
        continue;
      }
      $key = implode('|', [
        (string) ($relationship['source_actor_id'] ?? ''),
        (string) ($relationship['target_actor_id'] ?? ''),
        (string) ($relationship['bond'] ?? ''),
        (string) ($relationship['notes'] ?? ''),
      ]);
      $relationships[$key] = $relationship;
    }
    $payload['objects']['actors']['relationships'] = array_values($relationships);
    if ($has_canonical_template) {
      $payload['canonical_template'] = $canonical_template;
    }
    return $payload;
  }

  private function replaceStorylineActorAliases(mixed $value, array $aliases): mixed {
    if (is_array($value)) {
      foreach ($value as $key => $child) {
        $value[$key] = $this->replaceStorylineActorAliases($child, $aliases);
      }
      return $value;
    }
    if (!is_string($value)) {
      return $value;
    }
    foreach ($aliases as $source => $target) {
      $value = (string) preg_replace(
        '/(?<![a-z0-9_-])' . preg_quote($source, '/') . '(?![a-z0-9_-])/i',
        $target,
        $value,
      );
    }
    return $value;
  }

  /**
   * Never alias away a distinct actor that exists in the actor library.
   */
  private function storylineActorAliases(): array {
    if (!isset($this->actorMirror)) {
      throw new \LogicException('storyline_actor_alias_library_unavailable: Actor identity normalization requires the actor library.');
    }
    $aliases = self::ACTOR_ID_ALIASES;
    foreach ($aliases as $source => $_) {
      if ($this->actorMirror->libraryRow($source) !== NULL) {
        unset($aliases[$source]);
      }
    }
    return $aliases;
  }

  /**
   * Apply editable draft fields back onto an existing canonical template.
   */
  private function applyDraftEditsToCanonicalTemplate(array $payload, array $template): array {
    $template = $this->replaceStorylineActorAliases($template, $this->storylineActorAliases());
    $original_template_id = $this->sanitizeIdentifier((string) ($template['template_id'] ?? ''));
    $template['template_id'] = $this->sanitizeIdentifier((string) ($payload['storyline_id'] ?? $template['template_id'] ?? ''));
    if ($template['template_id'] === '') {
      $template['template_id'] = $this->sanitizeIdentifier((string) ($template['name'] ?? 'storyline')) ?: 'storyline';
    }
    $template['name'] = trim((string) ($payload['title'] ?? $template['name'] ?? 'Untitled Storyline'));
    $template['synopsis'] = trim((string) ($payload['description'] ?? $template['synopsis'] ?? ''));
    $template['level_range'] = trim((string) ($payload['level_range'] ?? $template['level_range'] ?? ''));
    $template['tags'] = array_values(array_unique(array_filter(array_map(
      static fn(mixed $value): string => trim((string) $value),
      (array) ($payload['tags'] ?? $template['tags'] ?? [])
    ))));
    $template['source'] = trim((string) ($template['source'] ?? 'user_authored')) ?: 'user_authored';
    if (!is_array($template['metadata'] ?? NULL)) {
      $template['metadata'] = [];
    }
    if (array_key_exists('dependencies', $payload)) {
      $template['metadata']['storyline_dependencies'] = $payload['dependencies'];
    }
    if (is_array($payload['launch_source'] ?? NULL)) {
      $template['metadata']['launch_source'] = $payload['launch_source'];
    }
    else {
      unset($template['metadata']['launch_source']);
    }
    if ($original_template_id !== '' && $original_template_id !== $template['template_id']) {
      $template['metadata']['source_template_id'] = trim((string) ($template['metadata']['source_template_id'] ?? '')) ?: $original_template_id;
    }
    $template['metadata']['goal'] = trim((string) ($payload['premise'] ?? $template['metadata']['goal'] ?? ''));
    if (!is_array($template['metadata']['storyline_builder'] ?? NULL)) {
      $template['metadata']['storyline_builder'] = [];
    }
    $existing_identity = is_array($template['metadata']['storyline_builder']['identity'] ?? NULL)
      ? $template['metadata']['storyline_builder']['identity']
      : [];
    $template['metadata']['storyline_builder']['identity'] = [
      'player_hook' => trim((string) ($payload['player_hook'] ?? $existing_identity['player_hook'] ?? '')),
      'ending' => trim((string) ($payload['ending'] ?? $existing_identity['ending'] ?? '')),
    ];
    if (!is_array($template['metadata']['generated_outline'] ?? NULL)) {
      $template['metadata']['generated_outline'] = [];
    }
    if (!is_array($template['metadata']['generated_outline']['entry_point'] ?? NULL)) {
      $template['metadata']['generated_outline']['entry_point'] = [];
    }
    $previous_entry_actor_id = (string) ($template['metadata']['generated_outline']['entry_point']['primary_quest_giver_id'] ?? '');
    $template['metadata']['generated_outline']['entry_point']['primary_quest_giver_id'] = trim((string) (
      $payload['entry_actor_id']
      ?? $template['metadata']['generated_outline']['entry_point']['primary_quest_giver_id']
      ?? ''
    ));
    $template['metadata']['generated_outline']['entry_point']['primary_location_id'] = trim((string) (
      $payload['entry_location_id']
      ?? $template['metadata']['generated_outline']['entry_point']['primary_location_id']
      ?? ''
    ));
    $entry_actor_id = trim((string) $template['metadata']['generated_outline']['entry_point']['primary_quest_giver_id']);
    if ($previous_entry_actor_id !== '' && $entry_actor_id !== '' && $previous_entry_actor_id !== $entry_actor_id) {
      if (($template['metadata']['generated_outline']['bootstrap_handoff']['speaker_npc_id'] ?? NULL) === $previous_entry_actor_id) {
        $template['metadata']['generated_outline']['bootstrap_handoff']['speaker_npc_id'] = $entry_actor_id;
      }
      foreach ($template['metadata']['generated_outline']['progression_connectors'] ?? [] as $index => $connector) {
        if (is_array($connector) && ($connector['source_type'] ?? NULL) === 'npc'
          && ($connector['source_id'] ?? NULL) === $previous_entry_actor_id) {
          $template['metadata']['generated_outline']['progression_connectors'][$index]['source_id'] = $entry_actor_id;
        }
      }
    }
    $entry_broker_id = trim((string) ($payload['entry_broker_id'] ?? ''));
    $introduction_path = (string) ($payload['entry_introduction_path'] ?? 'direct');
    if ($entry_broker_id === $entry_actor_id || $entry_broker_id === '') {
      $entry_broker_id = '';
      $introduction_path = 'direct';
    }
    $template['metadata']['generated_outline']['entry_point']['broker_id'] = $entry_broker_id;
    $template['metadata']['generated_outline']['entry_point']['broker_name'] = '';
    if ($entry_broker_id !== '') {
      foreach ((array) ($payload['objects']['actors']['generation_specs'] ?? []) as $actor) {
        if (is_array($actor) && (string) ($actor['actor_id'] ?? '') === $entry_broker_id) {
          $template['metadata']['generated_outline']['entry_point']['broker_name'] = trim((string) (
            $actor['display_name'] ?? ''
          ));
          break;
        }
      }
    }
    $template['metadata']['generated_outline']['entry_point']['introduction_path'] = $introduction_path;
    $template = $this->synchronizeCanonicalTemplateEntryOutline($payload, $template);
    $template['metadata']['storyline_builder']['institutions'] = array_values(array_filter((array) ($payload['objects']['institutions'] ?? []), 'is_array'));
    $template['metadata']['storyline_builder']['tasks'] = array_values(array_filter((array) ($payload['process_flow']['tasks'] ?? []), 'is_array'));
    $template['metadata']['storyline_builder']['objectives'] = array_values(array_filter((array) ($payload['process_flow']['objectives'] ?? []), 'is_array'));
    $template['metadata']['storyline_builder']['items'] = array_values(array_filter((array) ($payload['objects']['items']['generation_specs'] ?? []), 'is_array'));
    if (is_array($payload['process_flow']['quest_defaults'] ?? NULL)) {
      $template['metadata']['storyline_builder']['quest_defaults'] = $payload['process_flow']['quest_defaults'];
    }
    elseif (array_key_exists('quest_defaults', (array) $template['metadata']['storyline_builder'])) {
      unset($template['metadata']['storyline_builder']['quest_defaults']);
    }
    $template['metadata']['storyline_builder']['narrative_architecture'] = $this->normalizeNarrativeArchitecture(
      $payload['process_flow']['narrative_architecture'] ?? []
    );
    $template['metadata']['storyline_builder']['actor_validation_criteria'] = array_values((array) ($payload['objects']['actors']['validation_criteria'] ?? []));
    $template['metadata']['storyline_builder']['room_validation_criteria'] = array_values((array) ($payload['objects']['rooms']['validation_criteria'] ?? []));
    $template['metadata']['storyline_builder']['item_validation_criteria'] = array_values((array) ($payload['objects']['items']['validation_criteria'] ?? []));
    $template['metadata']['storyline_builder']['generation_orchestration'] = array_values((array) ($payload['orchestration']['generation'] ?? []));
    $template['metadata']['storyline_builder']['validation_orchestration'] = array_values((array) ($payload['orchestration']['validation'] ?? []));
    $task_rows = array_values(array_filter((array) ($payload['process_flow']['tasks'] ?? []), 'is_array'));
    $storyline_id = (string) $template['template_id'];
    $previously_owned_quest_ids = $this->ownedQuestIdsFromTemplateMetadata($template);
    $quest_id_map = self::questIdMapForTemplate($storyline_id, $task_rows);
    $template['metadata']['quest_id_map'] = $quest_id_map;
    $template = $this->applyCanonicalTemplateProcessFlowEdits($payload, $template);
    $template['questline'] = $this->buildQuestlineFromTaskRows(
      $storyline_id,
      $task_rows,
      array_values(array_filter((array) ($payload['process_flow']['branch_choices'] ?? []), 'is_array')),
      array_values(array_filter((array) ($payload['process_flow']['objectives'] ?? []), 'is_array')),
    );
    $template['metadata']['draft_owned_quest_ids'] = array_values(array_unique(array_values($quest_id_map)));
    $template['linked_quests'] = $this->synchronizeLinkedQuestsWithTasks(
      $storyline_id,
      is_array($template['linked_quests'] ?? NULL) ? $template['linked_quests'] : [],
      $task_rows,
      $previously_owned_quest_ids,
    );
    $template = $this->applyCanonicalTemplateObjectEdits($payload, $template);
    $template['metadata']['storyline_analysis'] = $this->buildStorylineAnalysisMetadata(
      $payload,
      $this->collectCanonicalScenes($template)
    );

    $template['asset_references'] = array_values(array_filter(
      (array) ($template['asset_references'] ?? []),
      'is_array'
    ));
    return $template;
  }

  /**
   * Resolve the canonical entry anchor from draft objects.
   *
   * @return array{actor_id: string, actor_name: string, location_id: string, district_id: string, chapter_id: string, scene_id: string}
   */
  private function resolveDraftEntryContext(array $payload, array $preferred = []): array {
    $actors = [];
    foreach ((array) ($payload['objects']['actors']['generation_specs'] ?? []) as $actor) {
      if (is_array($actor)) {
        $actor_id = trim((string) ($actor['actor_id'] ?? ''));
        if ($actor_id !== '') {
          $actors[$actor_id] = $actor;
        }
      }
    }
    $rooms = [];
    foreach ((array) ($payload['objects']['rooms']['generation_specs'] ?? []) as $room) {
      if (is_array($room)) {
        $room_id = trim((string) ($room['room_id'] ?? ''));
        if ($room_id !== '') {
          $rooms[$room_id] = $room;
        }
      }
    }
    $dungeons = [];
    foreach ((array) ($payload['objects']['dungeons']['generation_specs'] ?? []) as $dungeon) {
      if (is_array($dungeon)) {
        $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
        if ($dungeon_id !== '') {
          $dungeons[$dungeon_id] = $dungeon;
        }
      }
    }

    $actor_id = '';
    $actor_id_candidates = [
      trim((string) ($payload['entry_actor_id'] ?? '')),
      trim((string) ($preferred['primary_quest_giver_id'] ?? '')),
    ];
    foreach ($actor_id_candidates as $candidate) {
      if ($candidate !== '' && isset($actors[$candidate])) {
        $actor_id = $candidate;
        break;
      }
    }
    if ($actor_id === '') {
      foreach ($actors as $id => $actor) {
        if (trim((string) ($actor['role'] ?? '')) === 'quest_giver') {
          $actor_id = $id;
          break;
        }
      }
    }
    if ($actor_id === '') {
      $actor_id = (string) (array_key_first($actors) ?? '');
    }
    $actor = $actors[$actor_id] ?? [];
    $actor_location = trim((string) ($actor['location_id'] ?? $actor['room_id'] ?? ''));
    $actor_scene_id = trim((string) ($actor['scene_id'] ?? ''));
    $payload_location = trim((string) ($payload['entry_location_id'] ?? ''));
    $preferred_location = trim((string) ($preferred['primary_location_id'] ?? ''));
    $location_id = '';
    foreach ([$payload_location, $actor_location, $preferred_location] as $candidate) {
      if ($candidate !== '' && ($rooms === [] || isset($rooms[$candidate]))) {
        $location_id = $candidate;
        break;
      }
    }
    if ($location_id === '' && $actor_scene_id !== '') {
      foreach ($rooms as $room) {
        if (trim((string) ($room['scene_id'] ?? '')) === $actor_scene_id) {
          $location_id = trim((string) ($room['room_id'] ?? ''));
          break;
        }
      }
    }
    if ($location_id === '') {
      foreach ([$payload_location, $actor_location, $preferred_location] as $candidate) {
        if ($candidate !== '') {
          $location_id = $candidate;
          break;
        }
      }
    }

    $chapter_id = trim((string) ($actor['chapter_id'] ?? ''));
    if ($chapter_id === '') {
      $chapter_id = trim((string) ($preferred['primary_chapter_id'] ?? ''));
    }
    $room = $rooms[$location_id] ?? [];
    if ($chapter_id === '') {
      $chapter_id = trim((string) ($room['chapter_id'] ?? ''));
    }
    if ($chapter_id === '') {
      foreach ((array) ($payload['process_flow']['chapters'] ?? []) as $chapter) {
        if (is_array($chapter) && trim((string) ($chapter['chapter_id'] ?? '')) !== '') {
          $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
          break;
        }
      }
    }
    $scene_id = $actor_scene_id;
    if ($scene_id === '') {
      $scene_id = trim((string) ($preferred['primary_scene_id'] ?? ''));
    }
    if ($scene_id === '') {
      $scene_id = trim((string) ($room['scene_id'] ?? ''));
    }
    if ($scene_id === '') {
      foreach ($this->sceneRowsFromFlow((array) ($payload['process_flow'] ?? [])) as $scene) {
        if ($chapter_id !== '' && trim((string) ($scene['chapter_id'] ?? '')) !== $chapter_id) {
          continue;
        }
        $scene_id = trim((string) ($scene['scene_id'] ?? ''));
        if ($scene_id !== '') {
          break;
        }
      }
    }

    $district_id = '';
    $preferred_dungeon = is_array($preferred['entry_dungeon'] ?? NULL) ? $preferred['entry_dungeon'] : [];
    $district_candidates = [
      trim((string) ($room['dungeon_id'] ?? '')),
      trim((string) ($preferred['primary_district_id'] ?? '')),
      trim((string) ($preferred['primary_dungeon_id'] ?? '')),
      trim((string) ($preferred_dungeon['district_id'] ?? '')),
      trim((string) ($preferred_dungeon['dungeon_id'] ?? '')),
    ];
    foreach ($district_candidates as $candidate) {
      if ($candidate !== '' && ($dungeons === [] || isset($dungeons[$candidate]))) {
        $district_id = $candidate;
        break;
      }
    }
    if ($district_id === '' && $scene_id !== '') {
      foreach ($rooms as $scene_room) {
        if (trim((string) ($scene_room['scene_id'] ?? '')) === $scene_id) {
          $candidate = trim((string) ($scene_room['dungeon_id'] ?? ''));
          if ($candidate !== '' && ($dungeons === [] || isset($dungeons[$candidate]))) {
            $district_id = $candidate;
            break;
          }
        }
      }
    }
    if ($district_id === '' && count($dungeons) === 1) {
      $district_id = (string) array_key_first($dungeons);
    }
    if ($district_id === '' && $chapter_id !== '') {
      foreach ($dungeons as $id => $dungeon) {
        if (trim((string) ($dungeon['chapter_id'] ?? '')) === $chapter_id) {
          $district_id = (string) $id;
          break;
        }
      }
    }
    if ($district_id === '' && $dungeons !== []) {
      $district_id = (string) array_key_first($dungeons);
    }

    $actor_name = trim((string) ($actor['display_name'] ?? $actor['name'] ?? ''));
    if ($actor_name === '') {
      $actor_name = trim((string) ($preferred['primary_quest_giver_name'] ?? ''));
    }

    return [
      'actor_id' => $actor_id,
      'actor_name' => $actor_name,
      'location_id' => $location_id,
      'district_id' => $district_id,
      'chapter_id' => $chapter_id,
      'scene_id' => $scene_id,
    ];
  }

  /**
   * Migrate legacy canonical-template outline topology onto district contracts.
   */
  private function synchronizeCanonicalTemplateEntryOutline(array $payload, array $template): array {
    if (!is_array($template['metadata']['generated_outline'] ?? NULL)) {
      $template['metadata']['generated_outline'] = [];
    }
    $outline = $template['metadata']['generated_outline'];
    if (!is_array($outline['entry_point'] ?? NULL)) {
      $outline['entry_point'] = [];
    }
    $entry_point = $outline['entry_point'];
    $entry_dungeon = is_array($outline['entry_dungeon'] ?? NULL) ? $outline['entry_dungeon'] : [];
    $context = $this->resolveDraftEntryContext($payload, [
      'primary_quest_giver_id' => $entry_point['primary_quest_giver_id'] ?? '',
      'primary_quest_giver_name' => $entry_point['primary_quest_giver_name'] ?? '',
      'primary_location_id' => $entry_point['primary_location_id'] ?? '',
      'primary_district_id' => $entry_point['primary_district_id'] ?? '',
      'primary_dungeon_id' => $entry_point['primary_dungeon_id'] ?? '',
      'primary_chapter_id' => $entry_point['primary_chapter_id'] ?? '',
      'primary_scene_id' => $entry_point['primary_scene_id'] ?? '',
      'entry_dungeon' => $entry_dungeon,
    ]);

    $entry_point_fields = [
      'primary_quest_giver_id' => $context['actor_id'],
      'primary_quest_giver_name' => $context['actor_name'],
      'primary_location_id' => $context['location_id'],
      'primary_district_id' => $context['district_id'],
      'primary_chapter_id' => $context['chapter_id'],
      'primary_scene_id' => $context['scene_id'],
    ];
    foreach ($entry_point_fields as $key => $value) {
      if ($value !== '') {
        $entry_point[$key] = $value;
      }
      elseif (!array_key_exists($key, $entry_point)) {
        $entry_point[$key] = '';
      }
    }
    unset($entry_point['primary_dungeon_id']);
    if (trim((string) ($entry_point['detail_summary'] ?? '')) === '') {
      $entry_point['detail_summary'] = $context['actor_name'] !== ''
        ? sprintf('%s briefs the party on the storyline details.', $context['actor_name'])
        : 'The party receives the storyline introduction.';
    }
    $entry_point['broker_id'] = trim((string) ($entry_point['broker_id'] ?? ''));
    $entry_point['broker_name'] = trim((string) ($entry_point['broker_name'] ?? ''));
    $entry_point['introduction_path'] = trim((string) ($entry_point['introduction_path'] ?? '')) ?: 'direct';
    $outline['entry_point'] = $entry_point;

    if ($entry_dungeon !== []) {
      $district_id = $context['district_id'];
      if ($district_id === '') {
        $district_id = trim((string) ($entry_dungeon['district_id'] ?? ''));
      }
      if ($district_id !== '') {
        $entry_dungeon['district_id'] = $district_id;
        if (trim((string) ($entry_dungeon['name'] ?? '')) === '') {
          $entry_dungeon['name'] = $this->draftChapterName($payload, $context['chapter_id']) ?: 'Chapter 1';
        }
        if (trim((string) ($entry_dungeon['style'] ?? '')) === '') {
          $entry_dungeon['style'] = 'storyline-builder';
        }
        $entry_dungeon['location_targets'] = array_values(array_filter(
          (array) ($entry_dungeon['location_targets'] ?? []),
          static fn(mixed $target): bool => is_scalar($target) || is_array($target)
        ));
        unset($entry_dungeon['dungeon_id'], $entry_dungeon['entrance_room_id'], $entry_dungeon['rooms']);
        $outline['entry_dungeon'] = $entry_dungeon;
      }
      else {
        unset($outline['entry_dungeon']);
      }
    }

    $known_districts = [];
    foreach ((array) ($payload['objects']['dungeons']['generation_specs'] ?? []) as $dungeon) {
      if (is_array($dungeon)) {
        $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
        if ($dungeon_id !== '') {
          $known_districts[$dungeon_id] = TRUE;
        }
      }
    }
    if ($context['district_id'] !== '') {
      $known_districts[$context['district_id']] = TRUE;
    }
    if (isset($outline['dungeons']) && is_array($outline['dungeons'])) {
      $entry_name = trim((string) ($entry_dungeon['name'] ?? ''));
      $entry_style = trim((string) ($entry_dungeon['style'] ?? ''));
      $chapter_fallback = $this->draftChapterName($payload, $context['chapter_id']);
      $dungeons = [];
      foreach ($outline['dungeons'] as $dungeon) {
        if (!is_array($dungeon)) {
          continue;
        }
        $district_id = trim((string) ($dungeon['district_id'] ?? ''));
        $legacy_dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
        if ($district_id === '') {
          if ($legacy_dungeon_id !== '' && isset($known_districts[$legacy_dungeon_id])) {
            $district_id = $legacy_dungeon_id;
          }
          elseif ($context['district_id'] !== '') {
            $district_id = $context['district_id'];
          }
          else {
            $district_id = $legacy_dungeon_id;
          }
        }
        if ($district_id === '') {
          continue;
        }
        $dungeon['district_id'] = $district_id;
        if (trim((string) ($dungeon['name'] ?? '')) === '') {
          $dungeon['name'] = $entry_name !== '' ? $entry_name : ($chapter_fallback !== '' ? $chapter_fallback : 'Generated Entry Dungeon');
        }
        if (trim((string) ($dungeon['style'] ?? '')) === '') {
          $dungeon['style'] = $entry_style !== '' ? $entry_style : 'storyline-builder';
        }
        if (trim((string) ($dungeon['boss_id'] ?? '')) === '') {
          $dungeon['boss_id'] = $context['actor_id'];
        }
        $location_targets = array_values(array_filter(
          (array) ($dungeon['location_targets'] ?? []),
          static fn(mixed $target): bool => is_scalar($target) || is_array($target)
        ));
        foreach ((array) ($dungeon['rooms'] ?? []) as $room) {
          if (!is_array($room)) {
            continue;
          }
          $target = [
            'location_id' => trim((string) ($room['room_id'] ?? '')),
            'npc_ids' => array_values(array_filter(array_map('strval', (array) ($room['npc_ids'] ?? [])), static fn(string $id): bool => trim($id) !== '')),
            'item_ids' => array_values(array_filter(array_map('strval', (array) ($room['item_ids'] ?? [])), static fn(string $id): bool => trim($id) !== '')),
          ];
          if ($target['location_id'] === '' && $target['npc_ids'] === [] && $target['item_ids'] === []) {
            continue;
          }
          $location_targets[] = $target;
        }
        $dungeon['location_targets'] = $location_targets;
        unset($dungeon['dungeon_id'], $dungeon['entrance_room_id'], $dungeon['room_count'], $dungeon['rooms']);
        $dungeons[] = $dungeon;
      }
      $outline['dungeons'] = $dungeons;
    }
    $connectors = [];
    foreach ((array) ($outline['progression_connectors'] ?? []) as $connector) {
      if (!is_array($connector)) {
        continue;
      }
      $target = trim((string) ($connector['target_district_id'] ?? ''));
      if ($target === '' || ($known_districts !== [] && !isset($known_districts[$target]))) {
        $legacy_target = trim((string) ($connector['target_dungeon_id'] ?? ''));
        if ($legacy_target !== '' && ($known_districts === [] || isset($known_districts[$legacy_target]))) {
          $target = $legacy_target;
        }
        elseif ($context['district_id'] !== '') {
          $target = $context['district_id'];
        }
      }
      if ($target !== '') {
        $connector['target_district_id'] = $target;
      }
      unset($connector['target_dungeon_id'], $connector['target_room_id']);
      $connectors[] = $connector;
    }
    if (array_key_exists('progression_connectors', $outline)) {
      $outline['progression_connectors'] = $connectors;
    }
    $template['metadata']['generated_outline'] = $outline;
    return $template;
  }

  private function draftChapterName(array $payload, string $chapter_id): string {
    foreach ((array) ($payload['process_flow']['chapters'] ?? []) as $chapter) {
      if (!is_array($chapter)) {
        continue;
      }
      if ($chapter_id !== '' && trim((string) ($chapter['chapter_id'] ?? '')) !== $chapter_id) {
        continue;
      }
      $name = trim((string) ($chapter['title'] ?? $chapter['name'] ?? ''));
      if ($name !== '') {
        return $name;
      }
    }
    return '';
  }

  /**
   * Build the explicit authored quest graph represented by task rows.
   */
  private function buildQuestlineFromTaskRows(string $storyline_id, array $tasks, array $branch_choices = [], array $objectives = []): array {
    $task_rows = array_values(array_filter($tasks, 'is_array'));
    $branch_rows = array_values(array_filter($branch_choices, 'is_array'));
    $links = $this->linkTaskApproachesToBranchChoices($task_rows, $branch_rows);
    $quest_id_map = self::questIdMapForTemplate($storyline_id, $task_rows);
    $nodes = [];
    $ordered_ids = [];
    $raw_task_ids = [];
    foreach ($task_rows as $task) {
      $raw_task_id = trim((string) ($task['task_id'] ?? ''));
      if ($raw_task_id === '') {
        continue;
      }
      $quest_id = $this->scopedQuestReference($quest_id_map, $raw_task_id);
      $ordered_ids[] = $quest_id;
      $raw_task_ids[] = $raw_task_id;
      $nodes[] = [
        'quest_id' => $quest_id,
        'name' => $this->questDisplayName($task, (string) $quest_id),
        'assignment' => is_array($task['assignment'] ?? NULL)
          ? $task['assignment']
          : ['mode' => 'available'],
        'chapter_id' => trim((string) ($task['chapter_id'] ?? '')),
        'scene_id' => trim((string) ($task['scene_id'] ?? '')),
        'status' => trim((string) ($task['status'] ?? 'available')) ?: 'available',
        'unlocks_after' => [],
        'unlocks_to' => array_values(array_map(
          fn(string $reference): string => $this->scopedQuestReference($quest_id_map, $reference),
          $this->normalizeCsvReferences($task['unlocks_to'] ?? []),
        )),
        'unlock_condition' => trim((string) ($task['unlock_condition'] ?? '')),
        // Several routes in: any one opens it unless the author asks for all.
        'prerequisite_mode' => ($task['prerequisite_mode'] ?? '') === 'all' ? 'all' : 'any',
        'goal' => $this->normalizeTaskGoal($task),
        'choices' => [],
      ];
      $linked_branches = $links['by_task'][$raw_task_id] ?? [];
      foreach (array_values(array_filter((array) ($task['approaches'] ?? []), 'is_array')) as $approach) {
        $approach_id = trim((string) ($approach['approach_id'] ?? ''));
        if ($approach_id === '' || isset($linked_branches[$approach_id])) {
          continue;
        }
        $objective_ids = $this->normalizeCsvReferences($approach['objective_ids'] ?? []);
        $projected_approach = $this->normalizeChoiceApproach($approach);
        $projected_id = 'approach-' . $raw_task_id . '-' . $approach_id;
        $label = trim((string) ($approach['label'] ?? ''));
        if ($label === '') {
          $label = $projected_approach['outcome_label'];
        }
        $nodes[array_key_last($nodes)]['choices'][] = [
          'decision_id' => 'decision-' . $projected_id,
          'choice_id' => 'choice-' . $projected_id,
          'label' => $label,
          'trigger' => [
            'type' => 'objective_result',
            'condition' => 'completed',
            'interaction' => 'complete',
            'source_id' => $objective_ids[0] ?? '',
          ],
          'effects' => $this->normalizeProjectedBranchEffects([
            'summary' => trim((string) ($approach['outcome_label'] ?? $approach['label'] ?? '')),
          ], $quest_id_map),
          'target_quest_id' => $this->scopedQuestReference($quest_id_map, (string) ($approach['target_task_id'] ?? '')),
          'target_scene_id' => trim((string) ($approach['target_scene_id'] ?? '')),
          'terminal' => $this->normalizeBranchTerminal($approach['terminal'] ?? FALSE),
          'approach' => $projected_approach,
        ];
      }
    }
    $node_indexes = [];
    foreach ($nodes as $index => $node) {
      $node_indexes[$node['quest_id']] = $index;
    }
    $storyline_choices = [];
    foreach ($branch_rows as $branch_index => $choice) {
      $source_quest_id = $this->scopedQuestReference($quest_id_map, (string) ($choice['source_task_id'] ?? ''));
      // A source that names no existing task cannot be placed; validateDraft
      // reports it as choice_source_task_unknown.
      if ($source_quest_id !== '' && !isset($node_indexes[$source_quest_id])) {
        continue;
      }
      $target_quest_id = $this->scopedQuestReference($quest_id_map, (string) ($choice['target_task_id'] ?? ''));
      $target_scene_id = trim((string) ($choice['target_scene_id'] ?? ''));
      $terminal = $this->normalizeBranchTerminal($choice['terminal'] ?? FALSE);
      $linked = $links['branch_to_approach'][$branch_index] ?? NULL;
      if ($linked !== NULL && $target_quest_id === '' && !$terminal) {
        $approach = $linked['approach'];
        $target_quest_id = $this->scopedQuestReference($quest_id_map, (string) ($approach['target_task_id'] ?? ''));
        if ($target_quest_id !== '' && $target_scene_id === '') {
          $target_scene_id = trim((string) ($approach['target_scene_id'] ?? ''));
        }
      }
      $projected_choice = [
        'decision_id' => trim((string) ($choice['decision_id'] ?? '')),
        'choice_id' => trim((string) ($choice['choice_id'] ?? '')),
        'label' => trim((string) ($choice['label'] ?? '')),
        'trigger' => $this->normalizeBranchTrigger($choice['trigger'] ?? []),
        'effects' => $this->normalizeProjectedBranchEffects($choice['effects'] ?? [], $quest_id_map),
        'target_quest_id' => $target_quest_id,
        'target_scene_id' => $target_scene_id,
        'terminal' => $terminal,
      ];
      if ($linked !== NULL) {
        $projected_choice['approach'] = $this->normalizeChoiceApproach($linked['approach']);
      }
      if ($source_quest_id === '') {
        $storyline_choices[] = $projected_choice;
      }
      else {
        $nodes[$node_indexes[$source_quest_id]]['choices'][] = $projected_choice;
      }
    }
    $objectives_by_task = [];
    foreach (array_values(array_filter($objectives, 'is_array')) as $objective) {
      $task_id = trim((string) ($objective['task_id'] ?? ''));
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      if ($task_id !== '' && $objective_id !== '') {
        $objectives_by_task[$task_id][] = $objective_id;
      }
    }
    foreach ($nodes as $index => &$node) {
      if ($node['choices'] !== [] || !is_array($node['goal'])) {
        continue;
      }
      $quest_id = (string) $node['quest_id'];
      $raw_task_id = (string) ($raw_task_ids[$index] ?? '');
      $objective_ids = array_values(array_unique($objectives_by_task[$raw_task_id] ?? []));
      if ($objective_ids === []) {
        continue;
      }
      $goal_text = trim((string) $node['goal']['goal_text']);
      $next_id = (string) ($nodes[$index + 1]['quest_id'] ?? '');
      $projected_id = 'complete-' . $raw_task_id;
      $node['choices'][] = [
        'decision_id' => 'decision-' . $projected_id,
        'choice_id' => 'choice-' . $projected_id,
        'label' => $goal_text,
        'trigger' => [
          'type' => 'objective_result',
          'condition' => 'completed',
          'interaction' => 'complete',
          'source_id' => $objective_ids[0],
        ],
        'effects' => $this->normalizeBranchEffects(['summary' => $goal_text]),
        'target_quest_id' => $next_id,
        'target_scene_id' => $next_id === '' ? '' : (string) ($nodes[$index + 1]['scene_id'] ?? ''),
        'terminal' => $next_id === '',
        'approach' => [
          'visibility' => 'known',
          'outcome_label' => $goal_text,
          'objective_ids' => $objective_ids,
        ],
      ];
    }
    unset($node);
    foreach ($nodes as &$node) {
      if ($node['choices'] === []) {
        continue;
      }
      // Runtime requires unlocks_to to equal a node's non-terminal choice
      // targets exactly. Authored destinations that match are preserved.
      $node['unlocks_to'] = $this->choiceTargetsForNode($node);
      if ($node['unlock_condition'] === '') {
        $node['unlock_condition'] = 'player_choice';
      }
    }
    unset($node);
    foreach ($nodes as $index => &$node) {
      $next_id = $nodes[$index + 1]['quest_id'] ?? '';
      if ($node['choices'] === [] && $node['unlocks_to'] === [] && $next_id !== '') {
        $node['unlocks_to'] = $next_id !== '' ? [$next_id] : [];
      }
    }
    unset($node);
    $predecessors = [];
    foreach ($nodes as $source) {
      foreach (array_values(array_unique((array) ($source['unlocks_to'] ?? []))) as $target_quest_id) {
        if (isset($node_indexes[$target_quest_id])) {
          $predecessors[$target_quest_id][] = $source['quest_id'];
        }
      }
    }
    foreach ($nodes as &$node) {
      $quest_id = $node['quest_id'];
      $unlocks_after = array_values(array_unique((array) ($predecessors[$quest_id] ?? [])));
      $node['unlocks_after'] = $unlocks_after;
      if ($node['unlock_condition'] === '') {
        $node['unlock_condition'] = $unlocks_after !== [] ? 'complete_previous_quest' : 'initially_available';
      }
    }
    unset($node);

    return [
      'primary_quest_id' => $ordered_ids[0] ?? '',
      'ordered_quest_ids' => array_values(array_unique($ordered_ids)),
      'quest_nodes' => $nodes,
    ] + ($storyline_choices !== [] ? ['storyline_choices' => $storyline_choices] : []);
  }

  /**
   * Links a task's approaches to decision choices that point at them.
   *
   * @return array{by_task: array<string, array<string, int>>, branch_to_approach: array<int, array{task_id: string, approach_id: string, approach: array}>}
   */
  private function linkTaskApproachesToBranchChoices(array $tasks, array $branch_choices): array {
    $by_task = [];
    $branch_to_approach = [];
    $used = [];
    foreach ($tasks as $task) {
      if (!is_array($task)) {
        continue;
      }
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id === '') {
        continue;
      }
      foreach (array_values(array_filter((array) ($task['approaches'] ?? []), 'is_array')) as $approach) {
        $approach_id = trim((string) ($approach['approach_id'] ?? ''));
        if ($approach_id === '') {
          continue;
        }
        $decision_choice_id = trim((string) ($approach['decision_choice_id'] ?? ''));
        foreach ($branch_choices as $branch_index => $choice) {
          if (!is_array($choice) || isset($used[$branch_index])) {
            continue;
          }
          if (trim((string) ($choice['source_task_id'] ?? '')) !== $task_id) {
            continue;
          }
          $branch_approach_id = trim((string) ($choice['approach_id'] ?? ''));
          $linked = $branch_approach_id !== ''
            ? $branch_approach_id === $approach_id
            : ($decision_choice_id !== '' && trim((string) ($choice['choice_id'] ?? '')) === $decision_choice_id);
          if (!$linked) {
            continue;
          }
          $used[$branch_index] = TRUE;
          $by_task[$task_id][$approach_id] = $branch_index;
          $branch_to_approach[$branch_index] = [
            'task_id' => $task_id,
            'approach_id' => $approach_id,
            'approach' => $approach,
          ];
          break;
        }
      }
    }

    return ['by_task' => $by_task, 'branch_to_approach' => $branch_to_approach];
  }

  /**
   * The unique non-terminal destinations a node's choices lead to.
   *
   * @return string[]
   */
  private function choiceTargetsForNode(array $node): array {
    $current_quest_id = (string) ($node['quest_id'] ?? '');
    $targets = [];
    foreach ((array) ($node['choices'] ?? []) as $choice) {
      if (!is_array($choice) || $this->normalizeBranchTerminal($choice['terminal'] ?? FALSE)) {
        continue;
      }
      $target = trim((string) ($choice['target_quest_id'] ?? ''));
      if ($target === '' || $target === $current_quest_id) {
        continue;
      }
      $targets[] = $target;
    }

    return array_values(array_unique($targets));
  }

  /**
   * Human-readable quest name used by flow graphs and review views.
   */
  private static function sceneDisplayName(?string $title, string $scene_id): string {
    $title = trim((string) $title);
    if ($title !== '' && $title !== $scene_id) {
      return $title;
    }
    return StorylineManagerService::humanizeIdentifier($scene_id);
  }

  private function questDisplayName(array $task, string $quest_id): string {
    $name = trim((string) ($task['name'] ?? $task['title'] ?? ''));
    if ($name !== '' && $name !== $quest_id) {
      return $name;
    }
    $goal = $this->normalizeTaskGoal($task);
    if ($goal !== NULL && trim($goal['goal_text']) !== '') {
      return trim($goal['goal_text']);
    }
    foreach (array_values(array_filter((array) ($task['approaches'] ?? []), 'is_array')) as $approach) {
      $label = trim((string) ($approach['label'] ?? ''));
      if ($label === '') {
        $label = trim((string) ($approach['outcome_label'] ?? ''));
      }
      if ($label !== '') {
        return $label;
      }
    }
    return StorylineManagerService::humanizeIdentifier($quest_id);
  }

  /**
   * The goal a task states, or NULL when it states none.
   *
   * Published goal blocks carry only these three fields; draft-only goal_id
   * and completion stay in the draft model.
   *
   * @return array{goal_text:string, gm_notes:string, open_resolution:bool}|null
   */
  private function normalizeTaskGoal(array $task): ?array {
    $goal = is_array($task['goal'] ?? NULL) ? $task['goal'] : [];
    $goal_text = trim((string) ($goal['text'] ?? $task['goal_text'] ?? ''));
    if ($goal_text === '') {
      return NULL;
    }

    return [
      'goal_text' => $goal_text,
      'gm_notes' => trim((string) ($task['gm_notes'] ?? '')),
      'open_resolution' => $this->normalizeBranchTerminal($task['open_resolution'] ?? FALSE),
    ];
  }

  /**
   * A choice's approach fields in the published approach shape.
   */
  private function normalizeChoiceApproach(array $approach): array {
    $visibility = strtolower(trim((string) ($approach['visibility'] ?? '')));
    if (!in_array($visibility, ['known', 'discoverable', 'secret'], TRUE)) {
      $visibility = 'known';
    }
    $label = trim((string) ($approach['label'] ?? ''));
    $outcome_label = trim((string) ($approach['outcome_label'] ?? ''));
    $normalized = [
      'visibility' => $visibility,
      'outcome_label' => $outcome_label !== '' ? $outcome_label : $label,
      'objective_ids' => $this->normalizeCsvReferences($approach['objective_ids'] ?? []),
    ];
    if ($visibility === 'discoverable' && is_array($approach['reveal_when'] ?? NULL)) {
      $normalized['reveal_when'] = $approach['reveal_when'];
    }
    $rewards = $approach['rewards'] ?? NULL;
    if (is_array($rewards) && ($rewards === [] || !array_is_list($rewards))) {
      $normalized['rewards'] = QuestRewardContract::completeAuthoredReward($rewards);
    }

    return $normalized;
  }

  /**
   * Normalize author-entered terminal flags without truthy-string ambiguity.
   */
  private function normalizeBranchTerminal(mixed $value): bool {
    if (is_bool($value)) {
      return $value;
    }
    return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'terminal'], TRUE);
  }

  /**
   * Normalize one deterministic choice trigger.
   */
  private function normalizeBranchTrigger(mixed $trigger): array {
    $trigger = is_array($trigger) ? $trigger : [];
    return [
      'type' => trim((string) ($trigger['type'] ?? 'player_choice')) ?: 'player_choice',
      'condition' => trim((string) ($trigger['condition'] ?? '')),
      'interaction' => trim((string) ($trigger['interaction'] ?? 'other')) ?: 'other',
      'source_id' => trim((string) ($trigger['source_id'] ?? '')),
      // A measurable story state the engine resolves on its own.
    ] + (is_array($trigger['when'] ?? NULL) ? ['when' => $trigger['when']] : []);
  }

  /**
   * Normalize actor, environment, and storyline effects for one choice.
   */
  private function normalizeBranchEffects(mixed $effects): array {
    $effects = is_array($effects) ? $effects : [];
    $normalize_state_changes = static function (mixed $changes): array {
      $normalized = [];
      foreach (array_values(array_filter((array) $changes, 'is_array')) as $change) {
        $normalized[] = [
          'key' => trim((string) ($change['key'] ?? '')),
          'operation' => trim((string) ($change['operation'] ?? 'set')) ?: 'set',
          'value' => $change['value'] ?? NULL,
        ];
      }
      return $normalized;
    };
    $actors = [];
    foreach (array_values(array_filter((array) ($effects['actors'] ?? []), 'is_array')) as $effect) {
      $normalized = [
        'actor_id' => trim((string) ($effect['actor_id'] ?? '')),
        'interaction' => trim((string) ($effect['interaction'] ?? 'other')) ?: 'other',
        'reaction' => trim((string) ($effect['reaction'] ?? '')),
        'effect' => trim((string) ($effect['effect'] ?? '')),
        'state_changes' => $normalize_state_changes($effect['state_changes'] ?? []),
      ];
      if ($normalized['actor_id'] !== '' || $normalized['effect'] !== '' || $normalized['reaction'] !== '' || $normalized['state_changes'] !== []) {
        $actors[] = $normalized;
      }
    }
    $environment = [];
    foreach (array_values(array_filter((array) ($effects['environment'] ?? []), 'is_array')) as $effect) {
      $normalized = [
        'target_type' => trim((string) ($effect['target_type'] ?? 'location')) ?: 'location',
        'target_id' => trim((string) ($effect['target_id'] ?? '')),
        'effect' => trim((string) ($effect['effect'] ?? '')),
        'state_changes' => $normalize_state_changes($effect['state_changes'] ?? []),
      ];
      if ($normalized['target_id'] !== '' || $normalized['effect'] !== '' || $normalized['state_changes'] !== []) {
        $environment[] = $normalized;
      }
    }
    $storyline = [];
    foreach (array_values(array_filter((array) ($effects['storyline'] ?? []), 'is_array')) as $effect) {
      $normalized = [
        'target_type' => trim((string) ($effect['target_type'] ?? 'storyline')) ?: 'storyline',
        'target_id' => trim((string) ($effect['target_id'] ?? '')),
        'source_actor_id' => trim((string) ($effect['source_actor_id'] ?? '')),
        'operation' => trim((string) ($effect['operation'] ?? 'set')) ?: 'set',
        'effect' => trim((string) ($effect['effect'] ?? '')),
        'follow_up_required' => $this->normalizeBranchTerminal($effect['follow_up_required'] ?? FALSE),
        'state_changes' => $normalize_state_changes($effect['state_changes'] ?? []),
      ];
      if ($normalized['target_id'] !== '' || $normalized['effect'] !== '' || $normalized['source_actor_id'] !== '' || $normalized['state_changes'] !== []) {
        $storyline[] = $normalized;
      }
    }
    return [
      'summary' => trim((string) ($effects['summary'] ?? '')),
      'actors' => $actors,
      'environment' => $environment,
      'storyline' => $storyline,
    ];
  }

  /**
   * Normalize branch effects and scope owned task target references.
   */
  private function normalizeProjectedBranchEffects(mixed $effects, array $quest_id_map): array {
    $normalized = $this->normalizeBranchEffects($effects);
    foreach ($normalized['storyline'] as &$effect) {
      if ($effect['target_type'] === 'task') {
        $effect['target_id'] = $this->scopedQuestReference($quest_id_map, $effect['target_id']);
      }
    }
    unset($effect);
    return $normalized;
  }

  /**
   * Normalize a comma-delimited or array reference list.
   */
  private function normalizeCsvReferences(mixed $value): array {
    $values = is_array($value) ? $value : explode(',', (string) $value);
    return array_values(array_unique(array_filter(array_map(
      static fn(mixed $item): string => trim((string) $item),
      $values
    ))));
  }

  /**
   * Apply canonical process-flow row edits for existing templates.
   */
  private function applyCanonicalTemplateProcessFlowEdits(array $payload, array $template): array {
    $task_rows = array_values(array_filter((array) ($payload['process_flow']['tasks'] ?? []), 'is_array'));
    $existing_chapters = array_values(array_filter((array) ($template['chapters'] ?? []), 'is_array'));
    $quest_id_map = $this->templateQuestIdMap($template);
    if ($quest_id_map === [] && $task_rows !== []) {
      throw new \LogicException('storyline_draft_quest_id_map_missing');
    }
    $template['chapters'] = $this->buildChaptersFromDraft(
      $payload,
      $quest_id_map,
      $existing_chapters,
      $this->collectCanonicalScenes($template),
    );
    return $template;
  }

  /**
   * Build canonical narrative-analysis metadata from structured draft rows.
   */
  private function buildStorylineAnalysisMetadata(array $payload, array $scenes): array {
    $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $rows = $this->sceneRowsFromFlow($flow);
    $canonical_by_id = [];
    foreach ($scenes as $scene) {
      if (is_array($scene) && trim((string) ($scene['scene_id'] ?? '')) !== '') {
        $canonical_by_id[trim((string) $scene['scene_id'])] = $scene;
      }
    }
    $scene_annotations = [];
    foreach ($rows as $row) {
      $scene_id = trim((string) ($row['scene_id'] ?? ''));
      if ($scene_id === '') {
        continue;
      }
      $canonical_scene = $canonical_by_id[$scene_id] ?? [];
      $themes = $this->normalizeCsvReferences($row['themes'] ?? []);
      $character_ids = $this->normalizeCsvReferences($row['character_ids'] ?? []);
      $foreshadows_scene_id = trim((string) ($row['foreshadows_scene_id'] ?? ''));
      $scene_annotations[$scene_id] = [
        'summary' => trim((string) ($row['summary'] ?? $canonical_scene['summary'] ?? '')),
        'central_conflict' => trim((string) ($row['central_conflict'] ?? '')),
        'dramatic_function' => trim((string) ($row['dramatic_function'] ?? '')),
        'themes' => $themes,
        'character_ids' => $character_ids,
        'foreshadowing' => $foreshadows_scene_id !== '' ? [[
          'target_scene_id' => $foreshadows_scene_id,
          'description' => trim((string) ($row['foreshadowing_note'] ?? '')),
        ]] : [],
        'relationship_changes' => array_values(array_filter((array) ($row['relationship_changes'] ?? []), 'is_array')),
      ] + $this->sceneTriggerAnalysisFields($canonical_scene);
    }
    return [
      'schema_version' => 'storyline-narrative-authoring-v1',
      'scene_annotations' => $scene_annotations,
      'conflicts' => array_values(array_filter((array) ($flow['conflicts'] ?? []), 'is_array')),
      'branch_choices' => array_values(array_filter((array) ($flow['branch_choices'] ?? []), 'is_array')),
    ];
  }

  /**
   * Deterministic display projection of a scene's qualified trigger.
   */
  private function sceneTriggerAnalysisFields(array $scene): array {
    $gate = is_array($scene['gates'][0] ?? NULL) ? $scene['gates'][0] : [];
    $trigger = is_array($scene['trigger'] ?? NULL) ? $scene['trigger'] : [];
    $trigger_type = strtolower(trim((string) ($gate['trigger_type'] ?? $trigger['type'] ?? '')));
    if (!in_array($trigger_type, ['storyline_entry', 'previous_scene_complete'], TRUE)) {
      return [];
    }
    $fields = [
      'trigger_type' => $trigger_type,
      'progression_gate' => trim((string) ($gate['progression_gate'] ?? $gate['trigger'] ?? '')) ?: $this->sceneGateText(['type' => $trigger_type]),
    ];
    $trigger_ref = trim((string) ($gate['trigger_ref'] ?? $trigger['ref_id'] ?? ''));
    if ($trigger_ref !== '') {
      $fields['trigger_ref'] = $trigger_ref;
    }
    $trigger_condition = trim((string) ($gate['trigger_condition'] ?? $trigger['condition'] ?? ''));
    if ($trigger_condition !== '') {
      $fields['trigger_condition'] = $trigger_condition;
    }
    return $fields;
  }

  /**
   * Flatten canonical chapter scenes in authoring order.
   */
  private function collectCanonicalScenes(array $template): array {
    $scenes = [];
    foreach (array_values(array_filter((array) ($template['chapters'] ?? []), 'is_array')) as $chapter) {
      foreach (array_values(array_filter((array) ($chapter['scenes'] ?? []), 'is_array')) as $scene) {
        $scenes[] = $scene;
      }
    }
    return $scenes;
  }

  /**
   * Apply canonical object row edits for contacts and asset references.
   */
  private function applyCanonicalTemplateObjectEdits(array $payload, array $template): array {
    $actor_rows = array_values(array_filter((array) ($payload['objects']['actors']['generation_specs'] ?? []), 'is_array'));
    $dungeon_rows = array_values(array_filter((array) ($payload['objects']['dungeons']['generation_specs'] ?? []), 'is_array'));
    $room_rows = array_values(array_filter((array) ($payload['objects']['rooms']['generation_specs'] ?? []), 'is_array'));
    $item_rows = array_values(array_filter((array) ($payload['objects']['items']['generation_specs'] ?? []), 'is_array'));

    $existing_contacts = [];
    foreach (array_values(array_filter((array) ($template['contacts'] ?? []), 'is_array')) as $contact) {
      $contact_id = trim((string) ($contact['contact_id'] ?? ''));
      if ($contact_id === '') {
        throw new \InvalidArgumentException('storyline_template_contact_id_required');
      }
      if (isset($existing_contacts[$contact_id])) {
        throw new \InvalidArgumentException("storyline_template_contact_id_duplicate:{$contact_id}");
      }
      $existing_contacts[$contact_id] = $contact;
    }
    $contacts = [];
    foreach ($actor_rows as $row) {
      $actor_id = trim((string) ($row['actor_id'] ?? ''));
      if ($actor_id === '') {
        throw new \InvalidArgumentException('storyline_draft_actor_id_required');
      }
      $contact_id = $this->sanitizeIdentifier((string) ($row['contact_id'] ?? ('contact-' . $actor_id)));
      if ($contact_id === '') {
        throw new \InvalidArgumentException('storyline_draft_contact_id_required');
      }
      if (isset($contacts[$contact_id])) {
        throw new \InvalidArgumentException("storyline_draft_contact_id_duplicate:{$contact_id}");
      }
      $contact = is_array($existing_contacts[$contact_id] ?? NULL) ? $existing_contacts[$contact_id] : [
        'contact_id' => $contact_id,
        'entity_type' => 'campaign_npc',
        'entity_id' => $actor_id,
        'display_name' => $actor_id,
        'attitude' => 'indifferent',
        'availability' => 'available',
        'relationship_state' => [],
        'introduces_to' => [],
      ];
      $contact['entity_id'] = $actor_id;
      $contact['contact_id'] = $contact_id;
      $contact['role'] = trim((string) ($row['role'] ?? '')) ?: 'contact';
      $contact['display_name'] = trim((string) ($row['display_name'] ?? $contact['display_name'] ?? $actor_id)) ?: $actor_id;
      $contact['attitude'] = trim((string) ($row['attitude'] ?? $contact['attitude'] ?? 'indifferent')) ?: 'indifferent';
      $contact['availability'] = trim((string) ($row['availability'] ?? $contact['availability'] ?? 'available')) ?: 'available';
      $contact['notes'] = trim((string) ($row['motivation'] ?? ''));
      if (!is_array($contact['relationship_state'] ?? NULL)) {
        $contact['relationship_state'] = [];
      }
      $contact['relationship_state']['affiliations'] = $this->contactAffiliations($row, $payload);
      $contact['relationship_state']['authored_affiliations'] = array_values(array_filter((array) ($row['affiliations'] ?? []), 'is_array'));
      // Authored actor relationships replace the ones this draft authored
      // before; introductions from any other source are kept.
      $contact['introduces_to'] = array_values(array_merge(
        array_filter((array) ($contact['introduces_to'] ?? []), static fn($link): bool => is_array($link) && ($link['relationship_state']['authored_in'] ?? '') !== 'storyline_actor_relationships'),
        $this->contactRelationships($actor_id, $payload),
      ));
      $contact['relationship_state']['chapter_id'] = trim((string) ($row['chapter_id'] ?? ''));
      $contact['relationship_state']['scene_id'] = trim((string) ($row['scene_id'] ?? ''));
      $contact['relationship_state']['location_id'] = trim((string) ($row['location_id'] ?? ''));
      $contact['relationship_state']['runtime_materialization'] = is_array($contact['relationship_state']['runtime_materialization'] ?? NULL)
        ? $contact['relationship_state']['runtime_materialization']
        : [];
      $contact['relationship_state']['runtime_materialization']['canonical_actor_id'] = $actor_id;
      $contact['relationship_state']['runtime_materialization']['canonical_location_id'] = trim((string) ($row['location_id'] ?? ''));
      $this->completeActorRuntimeMaterializationContract($contact, $row);
      $contact['relationship_state']['authored_details'] = [
        'dialogue' => trim((string) ($row['dialogue'] ?? '')),
        'knowledge' => trim((string) ($row['knowledge'] ?? '')),
      ];
      if (array_key_exists('additional_attributes', $row)) {
        $contact['relationship_state']['storyline_attributes'] = $row['additional_attributes'];
      }
      else {
        unset($contact['relationship_state']['storyline_attributes']);
      }
      $contacts[$contact_id] = $contact;
    }
    $template['contacts'] = array_values($contacts);

    $managed_types = ['npc', 'district', 'room', 'item'];
    $asset_refs = [];
    $existing_refs = [];
    $npc_references = [];
    foreach (array_values(array_filter((array) ($template['asset_references'] ?? []), 'is_array')) as $reference) {
      $asset_type = strtolower(trim((string) ($reference['asset_type'] ?? '')));
      $asset_id = trim((string) ($reference['asset_id'] ?? ''));
      if (in_array($asset_type, $managed_types, TRUE)) {
        $existing_refs[$asset_type][$asset_id] = $reference;
        if ($asset_type === 'npc') {
          $npc_references[$asset_id][] = $reference;
        }
      }
      else {
        $asset_refs[] = $reference;
      }
    }
    $previous_actor_counts = array_count_values(array_filter(array_map(
      static fn(array $contact): string => trim((string) ($contact['entity_id'] ?? '')),
      $existing_contacts
    )));
    $current_actor_counts = array_count_values(array_filter(array_map(
      static fn(array $row): string => trim((string) ($row['actor_id'] ?? '')),
      $actor_rows
    )));
    foreach ($actor_rows as $row) {
      $actor_id = trim((string) ($row['actor_id'] ?? ''));
      $contact_id = $this->sanitizeIdentifier((string) ($row['contact_id'] ?? ('contact-' . $actor_id)));
      $previous_actor_id = trim((string) ($existing_contacts[$contact_id]['entity_id'] ?? ''));
      $existing_reference = $existing_refs['npc'][$actor_id] ?? NULL;
      if ($existing_reference === NULL && $previous_actor_id !== '' && $previous_actor_id !== $actor_id
        && ($previous_actor_counts[$previous_actor_id] ?? 0) === 1
        && ($current_actor_counts[$actor_id] ?? 0) === 1
        && !isset($current_actor_counts[$previous_actor_id])) {
        $candidates = [];
        foreach ($npc_references[$previous_actor_id] ?? [] as $candidate) {
          $candidate = $this->buildAuthoredAssetReference($candidate, 'npc', $actor_id, trim((string) ($row['role'] ?? '')) ?: 'supporting-actor');
          $candidate['chapter_id'] = trim((string) ($row['chapter_id'] ?? ''));
          $candidate['scene_id'] = trim((string) ($row['scene_id'] ?? ''));
          $candidate['link_data']['location_id'] = trim((string) ($row['location_id'] ?? ''));
          $candidates[] = $candidate;
        }
        if ($candidates !== [] && count(array_filter($candidates, static fn(array $candidate): bool => $candidate != $candidates[0])) > 0) {
          throw new \InvalidArgumentException("storyline_draft_actor_reference_ambiguous:{$previous_actor_id}");
        }
        if ($candidates !== []) {
          $existing_reference = $candidates[0];
        }
      }
      $reference = $this->buildAuthoredAssetReference(
        is_array($existing_reference) ? $existing_reference : [],
        'npc',
        $actor_id,
        trim((string) ($row['role'] ?? '')) ?: 'supporting-actor'
      );
      $reference['chapter_id'] = trim((string) ($row['chapter_id'] ?? ''));
      $reference['scene_id'] = trim((string) ($row['scene_id'] ?? ''));
      $reference['link_data']['location_id'] = trim((string) ($row['location_id'] ?? ''));
      $asset_refs[] = $reference;
    }
    foreach ($dungeon_rows as $row) {
      $dungeon_id = trim((string) ($row['dungeon_id'] ?? ''));
      if ($dungeon_id === '') {
        throw new \InvalidArgumentException('storyline_draft_district_id_required');
      }
      $purpose = trim((string) ($row['purpose'] ?? ''));
      $asset_refs[] = $this->buildAuthoredAssetReference(
        is_array($existing_refs['district'][$dungeon_id] ?? NULL) ? $existing_refs['district'][$dungeon_id] : [],
        'district',
        $dungeon_id,
        $this->normalizeAssetRole($purpose, 'story-district')
      );
      $last_index = array_key_last($asset_refs);
      $asset_refs[$last_index]['chapter_id'] = trim((string) ($row['chapter_id'] ?? ''));
      $asset_refs[$last_index]['link_data']['entrance_room_id'] = trim((string) ($row['entrance_room'] ?? ''));
      $asset_refs[$last_index]['link_data']['purpose'] = $purpose;
    }
    foreach ($room_rows as $row) {
      $room_id = trim((string) ($row['room_id'] ?? ''));
      if ($room_id === '') {
        throw new \InvalidArgumentException('storyline_draft_room_id_required');
      }
      $chapter_id = trim((string) ($row['chapter_id'] ?? ''));
      $scene_id = trim((string) ($row['scene_id'] ?? ''));
      $dungeon_id = trim((string) ($row['dungeon_id'] ?? ''));
      $narrative = trim((string) ($row['narrative'] ?? ''));
      $reference = $this->buildAuthoredAssetReference(
        is_array($existing_refs['room'][$room_id] ?? NULL) ? $existing_refs['room'][$room_id] : [],
        'room',
        $room_id,
        $narrative === 'connector-room'
          ? 'road-connector'
          : $this->normalizeAssetRole($narrative, 'story-room')
      );
      $reference['chapter_id'] = $chapter_id;
      $reference['scene_id'] = $scene_id;
      $reference['link_data']['district_id'] = $dungeon_id;
      $reference['link_data']['narrative'] = $narrative;
      $asset_refs[] = $reference;
    }
    $quest_id_map = $this->templateQuestIdMap($template);
    foreach ($item_rows as $row) {
      $item_id = trim((string) ($row['item_id'] ?? ''));
      if ($item_id === '') {
        throw new \InvalidArgumentException('storyline_draft_item_id_required');
      }
      $purpose = trim((string) ($row['purpose'] ?? ''));
      $acquisition = trim((string) ($row['acquisition'] ?? ''));
      $reference = $this->buildAuthoredAssetReference(
        is_array($existing_refs['item'][$item_id] ?? NULL) ? $existing_refs['item'][$item_id] : [],
        'item',
        $item_id,
        $this->normalizeAssetRole($purpose, 'story-item')
      );
      unset($reference['content_id']);
      $reference['notes'] = $acquisition;
      $reference['chapter_id'] = trim((string) ($row['chapter_id'] ?? ''));
      $reference['scene_id'] = trim((string) ($row['scene_id'] ?? ''));
      $reference['link_data']['quest_id'] = $this->scopedQuestReference($quest_id_map, (string) ($row['quest_id'] ?? ''));
      $reference['link_data']['actor_id'] = trim((string) ($row['actor_id'] ?? ''));
      $reference['link_data']['prerequisite_ids'] = $this->normalizeCsvReferences($row['prerequisite_ids'] ?? []);
      $reference['link_data']['reward'] = trim((string) ($row['reward'] ?? ''));
      $reference['link_data']['purpose'] = $purpose;
      $quantity = $this->placementCount($row['quantity'] ?? NULL);
      if ($quantity !== NULL && $quantity > 0) {
        $reference['link_data']['quantity'] = $quantity;
      }
      else {
        unset($reference['link_data']['quantity']);
      }
      $storyline_location_h3 = trim((string) ($row['storyline_location_h3'] ?? ''));
      $inventory_actor_id = trim((string) ($row['inventory_actor_id'] ?? ''));
      $storage_object_id = trim((string) ($row['storage_object_id'] ?? ''));
      if ($storyline_location_h3 !== '') {
        $reference['link_data']['storyline_location_h3'] = $storyline_location_h3;
      }
      else {
        unset($reference['link_data']['storyline_location_h3']);
      }
      if ($inventory_actor_id !== '') {
        $reference['link_data']['inventory_actor_id'] = $inventory_actor_id;
      }
      else {
        unset($reference['link_data']['inventory_actor_id']);
      }
      if ($storage_object_id !== '') {
        $reference['link_data']['storage_object_id'] = $storage_object_id;
      }
      else {
        unset($reference['link_data']['storage_object_id']);
      }
      $asset_refs[] = $reference;
    }
    $template['asset_references'] = $asset_refs;
    return $template;
  }

  /**
   * Completes the derived runtime contract for one authored actor contact.
   */
  private function completeActorRuntimeMaterializationContract(array &$contact, array $actor): void {
    $actor_id = trim((string) ($actor['actor_id'] ?? $contact['entity_id'] ?? ''));
    $location_id = trim((string) ($actor['location_id'] ?? ''));
    if (!is_array($contact['relationship_state'] ?? NULL)) {
      $contact['relationship_state'] = [];
    }
    if (!is_array($contact['relationship_state']['runtime_materialization'] ?? NULL)) {
      $contact['relationship_state']['runtime_materialization'] = [];
    }
    $contract = &$contact['relationship_state']['runtime_materialization'];
    $contact['entity_id'] = $actor_id;
    $contact['entity_type'] = 'npc_template';
    $contact['relationship_state']['location_id'] = $location_id;
    $contract['required_before_activation'] = TRUE;
    $contract['registry_entity_type'] = 'campaign_npc';
    $contract['canonical_actor_id'] = $actor_id;
    $contract['canonical_location_id'] = $location_id;
  }

  /**
   * Returns quest ids previously owned by this storyline's template.
   */
  private function ownedQuestIdsFromTemplateMetadata(array $template): array {
    $metadata = is_array($template['metadata'] ?? NULL) ? $template['metadata'] : [];
    $owned = [];
    foreach ((array) ($metadata['quest_source_captures'] ?? []) as $capture) {
      if (is_array($capture)) {
        $quest_id = trim((string) ($capture['quest_id'] ?? ''));
        if ($quest_id !== '') {
          $owned[$quest_id] = TRUE;
        }
      }
    }
    foreach ((array) ($metadata['draft_owned_quest_ids'] ?? []) as $quest_id) {
      $quest_id = trim((string) $quest_id);
      if ($quest_id !== '') {
        $owned[$quest_id] = TRUE;
      }
    }
    foreach ((array) ($metadata['quest_id_map'] ?? []) as $raw_task_id => $scoped_quest_id) {
      foreach ([$raw_task_id, $scoped_quest_id] as $quest_id) {
        $quest_id = trim((string) $quest_id);
        if ($quest_id !== '') {
          $owned[$quest_id] = TRUE;
        }
      }
    }
    return $owned;
  }

  /**
   * Synchronize linked_quests map with authored task rows.
   */
  private function synchronizeLinkedQuestsWithTasks(string $storyline_id, array $existing_linked_quests, array $task_rows, array $previously_owned_quest_ids = []): array {
    $task_rows = array_values(array_filter($task_rows, 'is_array'));
    $quest_id_map = self::questIdMapForTemplate($storyline_id, $task_rows);
    $owned_raw = array_fill_keys(array_keys($quest_id_map), TRUE);
    $owned_scoped = array_fill_keys(array_values($quest_id_map), TRUE);
    $previously_owned = array_fill_keys(array_map('strval', array_keys(array_filter($previously_owned_quest_ids))), TRUE);
    $linked_quests = [];
    foreach ($existing_linked_quests as $source_key => $link) {
      if (!is_array($link)) {
        continue;
      }
      $source_key = trim((string) $source_key);
      $quest_id = trim((string) ($link['quest_id'] ?? $source_key));
      if ($quest_id === '') {
        continue;
      }
      // Owned quest links are rebuilt below from the authored task rows.
      if (isset($owned_raw[$quest_id]) || isset($owned_scoped[$quest_id])
        || isset($owned_raw[$source_key]) || isset($owned_scoped[$source_key])
        || isset($previously_owned[$quest_id]) || isset($previously_owned[$source_key])) {
        continue;
      }
      $linked_quests[$quest_id] = array_replace([
        'chapter_id' => '',
        'scene_id' => '',
        'status' => 'available',
      ], $link, [
        'quest_id' => $quest_id,
        'chapter_id' => trim((string) ($link['chapter_id'] ?? '')),
        'scene_id' => trim((string) ($link['scene_id'] ?? '')),
        'status' => trim((string) ($link['status'] ?? '')) ?: 'available',
      ]);
    }
    foreach ($task_rows as $row) {
      $raw_task_id = trim((string) ($row['task_id'] ?? ''));
      if ($raw_task_id === '') {
        continue;
      }
      $quest_id = $this->scopedQuestReference($quest_id_map, $raw_task_id);
      $existing = [];
      if (is_array($existing_linked_quests[$quest_id] ?? NULL)) {
        $existing = $existing_linked_quests[$quest_id];
      }
      elseif (is_array($existing_linked_quests[$raw_task_id] ?? NULL)) {
        $existing = $existing_linked_quests[$raw_task_id];
      }
      $linked_quests[$quest_id] = array_replace($existing, [
        'quest_id' => $quest_id,
        'chapter_id' => trim((string) ($row['chapter_id'] ?? $existing['chapter_id'] ?? '')),
        'scene_id' => trim((string) ($row['scene_id'] ?? $existing['scene_id'] ?? '')),
        'status' => trim((string) ($row['status'] ?? $existing['status'] ?? 'available')) ?: 'available',
      ]);
    }
    return $linked_quests;
  }

  /**
   * Normalize an authored role/narrative/purpose string to the <=128 char asset_role contract.
   */
  private function normalizeAssetRole(string $raw, string $default): string {
    $raw = trim($raw);
    if ($raw === '') {
      return $default;
    }
    if (preg_match('/^([a-z0-9][a-z0-9_-]{0,63}):/i', $raw, $matches) === 1) {
      return strtolower($matches[1]);
    }
    if (mb_strlen($raw) <= 128) {
      return $raw;
    }
    return rtrim(mb_substr($raw, 0, 128));
  }

  /**
   * Complete one canonical asset reference from an authored object row.
   */
  private function buildAuthoredAssetReference(
    array $existing,
    string $asset_type,
    string $asset_id,
    string $asset_role
  ): array {
    return array_replace([
      'chapter_id' => '',
      'scene_id' => '',
      'source_scope' => 'asset_reference',
      'notes' => '',
      'link_data' => [],
    ], $existing, [
      'asset_type' => $asset_type,
      'asset_id' => $asset_id,
      'asset_role' => $asset_role,
    ]);
  }

  /**
   * Idempotently migrates legacy journal_entries into explicit chapters/scenes.
   *
   * Pure read-time normalization: legacy payloads are rewritten in memory
   * only, and the next save writes the explicit shape. Repeat calls return
   * byte-identical payloads. Ambiguous or conflicting mixed shapes raise
   * migration findings instead of guessing.
   *
   * @throws \Drupal\dungeoncrawler_content\Exception\StorylineQuestModelMigrationException
   */
  private function migrateChapterScenePayload(array $payload): array {
    $this->migrationWarnings = [];
    $flow = $payload['process_flow'] ?? NULL;
    if (!is_array($flow)) {
      return $payload;
    }
    $has_explicit = array_key_exists('chapters', $flow)
      || array_key_exists('scenes', $flow);
    $journal_rows = array_values(array_filter(
      (array) ($flow['journal_entries'] ?? []), 'is_array'));
    $explicit_chapters = array_values(array_filter(
      (array) ($flow['chapters'] ?? []), 'is_array'));
    $explicit_scenes = array_values(array_filter(
      (array) ($flow['scenes'] ?? []), 'is_array'));
    if ($has_explicit) {
      if ($journal_rows !== []) {
        $findings = $this->chapterSceneMigrationConflicts(
          $explicit_chapters, $explicit_scenes, $journal_rows);
        if ($findings !== []) {
          $this->failQuestModelMigration($findings);
        }
        unset($flow['journal_entries']);
        $payload['process_flow'] = $flow;
      }
      $payload['schema_version'] = 'journal-model-v1';
      return $payload;
    }

    $template_chapters = [];
    foreach ([
      $payload['chapters'] ?? [],
      $payload['template']['chapters'] ?? [],
      $payload['canonical_template']['chapters'] ?? [],
      $flow['chapters'] ?? [],
    ] as $candidates) {
      foreach ((array) $candidates as $candidate) {
        if (!is_array($candidate)) {
          continue;
        }
        $chapter_id = trim((string) ($candidate['chapter_id'] ?? ''));
        if ($chapter_id === '') {
          continue;
        }
        $name = trim((string) ($candidate['name'] ?? ($candidate['title'] ?? '')));
        if ($name !== '' && !isset($template_chapters[$chapter_id])) {
          $template_chapters[$chapter_id] = $name;
        }
      }
    }

    $chapter_order = [];
    $scene_order = [];
    $default_chapter_id = $this->sanitizeIdentifier(
      (string) ($payload['storyline_id'] ?? ($payload['title'] ?? '')));
    $default_chapter_id = $default_chapter_id !== ''
      ? $default_chapter_id . '-chapter'
      : 'primary-chapter';
    $chapter_entries = [];
    foreach ($journal_rows as $index => $entry) {
      $chapter_id = trim((string) ($entry['chapter_id'] ?? ''));
      if ($chapter_id === '') {
        $chapter_id = $default_chapter_id;
      }
      $chapter_id = $this->sanitizeIdentifier($chapter_id);
      if ($chapter_id === '') {
        $chapter_id = $default_chapter_id;
      }
      if (!isset($chapter_order[$chapter_id])) {
        $chapter_order[$chapter_id] = count($chapter_order) + 1;
      }
      $chapter_entries[$chapter_id][] = [
        'index' => $index,
        'entry' => $entry,
        'chapter_id' => $chapter_id,
      ];
    }
    if ($chapter_order === []) {
      $chapter_order[$default_chapter_id] = 1;
    }

    $chapters = [];
    foreach ($chapter_order as $chapter_id => $order) {
      $title = trim((string) ($template_chapters[$chapter_id] ?? ''));
      if ($title === '') {
        $title = 'Chapter ' . $order;
      }
      $chapters[] = [
        'chapter_id' => $chapter_id,
        'order' => $order,
        'title' => $title,
      ];
    }

    $scenes = [];
    $legacy_triggers = [];
    foreach ($chapter_entries as $chapter_id => $entries) {
      $used_orders = [];
      foreach ($entries as $position => $row) {
        $index = (int) $row['index'];
        $entry = $row['entry'];
        $scene_id = trim((string) ($entry['scene_id'] ?? ''));
        if ($scene_id === '') {
          $scene_id = 'scene-' . ($index + 1);
        }
        $scene_id = $this->sanitizeIdentifier($scene_id);
        if ($scene_id === '') {
          $scene_id = 'scene-' . ($index + 1);
        }
        $order = $this->positiveSceneOrder($entry['order'] ?? NULL);
        if ($order === NULL || isset($used_orders[$order])) {
          $order = $position + 1;
          while (isset($used_orders[$order])) {
            $order++;
          }
        }
        $used_orders[$order] = TRUE;
        $scene_order[$scene_id] = [
          'chapter_order' => $chapter_order[$chapter_id],
          'chapter_id' => $chapter_id,
          'order' => $order,
        ];
        $legacy_triggers[$scene_id] = $entry['trigger'] ?? NULL;
        $scene = [
          'chapter_id' => $chapter_id,
          'scene_id' => $scene_id,
          'order' => $order,
          'title' => trim((string) ($entry['title'] ?? ('Scene ' . ($index + 1)))),
          'summary' => trim((string) ($entry['summary'] ?? '')),
        ];
        if (!array_key_exists('summary', $entry)) {
          $scene['summary'] = trim((string) ($entry['trigger'] ?? ''));
        }
        if (!empty($entry['entry_text']) && is_string($entry['entry_text'])) {
          $scene['entry_text'] = $entry['entry_text'];
        }
        foreach ([
          'room_ids',
          'character_ids',
          'central_conflict',
          'dramatic_function',
          'themes',
          'foreshadows_scene_id',
          'relationship_changes',
        ] as $legacy_field) {
          if (array_key_exists($legacy_field, $entry)) {
            $scene[$legacy_field] = $entry[$legacy_field];
          }
        }
        $scenes[] = $scene;
      }
    }
    usort($scenes, static function (array $a, array $b) use ($scene_order): int {
      $left = $scene_order[$a['scene_id']] ?? ['chapter_order' => 0, 'order' => 0];
      $right = $scene_order[$b['scene_id']] ?? ['chapter_order' => 0, 'order' => 0];
      return [$left['chapter_order'], $left['order']]
        <=> [$right['chapter_order'], $right['order']];
    });
    foreach ($scenes as $position => &$scene) {
      $scene['trigger'] = $this->migrateSceneTrigger(
        $legacy_triggers[$scene['scene_id']] ?? NULL,
        $position === 0);
    }
    unset($scene);

    $this->warnChapterSceneMigration($scenes, $flow);
    $flow['chapters'] = $chapters;
    $flow['scenes'] = $scenes;
    unset($flow['journal_entries']);
    $payload['process_flow'] = $flow;
    $payload['schema_version'] = 'journal-model-v1';
    return $payload;
  }

  private function positiveSceneOrder(mixed $value): ?int {
    if (is_int($value)) {
      return $value >= 1 ? $value : NULL;
    }
    if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
      $number = (int) trim($value);
      return $number >= 1 ? $number : NULL;
    }
    return NULL;
  }

  private function migrateSceneTrigger(mixed $trigger, bool $first_scene): ?array {
    $type = $first_scene ? 'storyline_entry' : 'previous_scene_complete';
    if (is_array($trigger)) {
      $candidate_type = trim((string) ($trigger['type'] ?? ''));
      if (in_array($candidate_type, ['storyline_entry', 'previous_scene_complete'], TRUE)) {
        $type = $candidate_type;
      }
      $condition = trim((string) ($trigger['condition'] ?? ''));
      if ($condition !== '' && $condition !== $this->derivedSceneGateText($type)) {
        $this->migrationWarnings[] = [
          'code' => 'scene_trigger_condition_mismatch',
          'pointer' => '/process_flow/journal_entries',
          'message' => sprintf(
            "Legacy scene trigger condition '%s' differs from derived gate '%s'.",
            $condition,
            $this->derivedSceneGateText($type)),
        ];
      }
      $migrated = ['type' => $type];
      if (!empty($trigger['ref_id']) && is_string($trigger['ref_id'])) {
        $migrated['ref_id'] = $trigger['ref_id'];
      }
      if ($condition !== '') {
        $migrated['condition'] = $condition;
      }
      return $migrated;
    }
    $condition = is_string($trigger) ? trim($trigger) : '';
    $migrated = ['type' => $type];
    if ($condition !== '') {
      $migrated['condition'] = $condition;
      if (strcasecmp($condition, $this->derivedSceneGateText($type)) !== 0) {
        $this->migrationWarnings[] = [
          'code' => 'scene_trigger_condition_mismatch',
          'pointer' => '/process_flow/journal_entries',
          'message' => sprintf(
            "Legacy scene trigger '%s' differs from derived gate '%s'.",
            $condition,
            $this->derivedSceneGateText($type)),
        ];
      }
    }
    return $migrated;
  }

  private function derivedSceneGateText(string $type): string {
    return match ($type) {
      'storyline_entry' => 'Begin the storyline',
      'previous_scene_complete' => 'Complete the previous scene',
      default => 'Complete the previous scene',
    };
  }

  private function chapterSceneMigrationConflicts(
    array $chapters,
    array $scenes,
    array $journal_rows,
  ): array {
    $findings = [];
    $chapters_by_id = [];
    foreach ($chapters as $index => $chapter) {
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
      if ($chapter_id === '') {
        continue;
      }
      $chapters_by_id[$chapter_id] = TRUE;
    }
    $scenes_by_id = [];
    foreach ($scenes as $index => $scene) {
      $scene_id = trim((string) ($scene['scene_id'] ?? ''));
      if ($scene_id === '') {
        continue;
      }
      $scenes_by_id[$scene_id] = $scene;
    }
    foreach ($journal_rows as $index => $entry) {
      $scene_id = trim((string) ($entry['scene_id'] ?? ''));
      $pointer = '/process_flow/journal_entries/' . $index;
      if ($scene_id === '' || !isset($scenes_by_id[$scene_id])) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_chapters_scenes_conflict',
          $pointer,
          sprintf(
            "Legacy journal entry '%s' has no matching explicit scene.",
            $scene_id !== '' ? $scene_id : '#' . $index));
        continue;
      }
      $scene = $scenes_by_id[$scene_id];
      $chapter_id = trim((string) ($entry['chapter_id'] ?? ''));
      if ($chapter_id !== ''
        && trim((string) ($scene['chapter_id'] ?? '')) !== ''
        && trim((string) ($scene['chapter_id'] ?? '')) !== $chapter_id) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_chapters_scenes_conflict',
          $pointer . '/chapter_id',
          sprintf(
            "Scene '%s' has chapter '%s' but legacy entry names '%s'.",
            $scene_id,
            (string) ($scene['chapter_id'] ?? ''),
            $chapter_id));
      }
      foreach (['title', 'summary'] as $field) {
        if (!array_key_exists($field, $entry) || !array_key_exists($field, $scene)) {
          continue;
        }
        if (trim((string) $entry[$field]) !== trim((string) $scene[$field])) {
          $findings[] = $this->questMigrationFinding(
            'quest_migration_chapters_scenes_conflict',
            $pointer . '/' . $field,
            sprintf(
              "Scene '%s' %s differs between legacy and explicit rows.",
              $scene_id,
              $field));
        }
      }
      if (isset($entry['order'], $scene['order'])
        && (int) $entry['order'] !== (int) $scene['order']) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_chapters_scenes_conflict',
          $pointer . '/order',
          sprintf(
            "Scene '%s' order differs between legacy and explicit rows.",
            $scene_id));
      }
    }
    $journal_ids = [];
    foreach ($journal_rows as $entry) {
      $journal_ids[trim((string) ($entry['scene_id'] ?? ''))] = TRUE;
    }
    foreach ($scenes_by_id as $scene_id => $scene) {
      if (!isset($journal_ids[$scene_id])) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_chapters_scenes_conflict',
          '/process_flow/scenes',
          sprintf(
            "Explicit scene '%s' is missing from legacy journal entries.",
            $scene_id));
      }
      $chapter_id = trim((string) ($scene['chapter_id'] ?? ''));
      if ($chapter_id !== '' && !isset($chapters_by_id[$chapter_id])) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_chapters_scenes_conflict',
          '/process_flow/scenes',
          sprintf(
            "Explicit scene '%s' references unknown chapter '%s'.",
            $scene_id,
            $chapter_id));
      }
    }
    return $findings;
  }

  private function warnChapterSceneMigration(array $scenes, array $flow): void {
    $scene_positions = [];
    foreach ($scenes as $index => $scene) {
      $scene_positions[(string) $scene['scene_id']] = $index;
    }
    $chapter_scene_positions = [];
    foreach ($scenes as $index => $scene) {
      $chapter_scene_positions[(string) $scene['chapter_id']][] = $index;
    }
    $task_positions = [];
    $tasks = array_values(array_filter((array) ($flow['tasks'] ?? []), 'is_array'));
    foreach ($tasks as $index => $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id === '') {
        continue;
      }
      $scene_id = trim((string) ($task['scene_id'] ?? ''));
      if ($scene_id === '') {
        $this->migrationWarnings[] = [
          'code' => 'task_scene_binding_ambiguous',
          'pointer' => '/process_flow/tasks/' . $index . '/scene_id',
          'message' => sprintf(
            "Task '%s' has no explicit scene_id; migration will not guess a scene.",
            $task_id),
        ];
        continue;
      }
      $task_positions[$task_id] = $scene_positions[$scene_id] ?? NULL;
      if ($task_positions[$task_id] === NULL) {
        $this->migrationWarnings[] = [
          'code' => 'task_scene_binding_unknown',
          'pointer' => '/process_flow/tasks/' . $index . '/scene_id',
          'message' => sprintf(
            "Task '%s' references unknown scene '%s'.",
            $task_id,
            $scene_id),
        ];
      }
    }
    foreach ($tasks as $index => $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      $targets = $this->normalizeCsvReferences($task['unlocks_to'] ?? []);
      if ($task_id === '' || $targets === [] || !isset($task_positions[$task_id])) {
        continue;
      }
      foreach ($targets as $target) {
        if (isset($task_positions[$target])
          && $task_positions[$task_id] !== NULL
          && $task_positions[$target] < $task_positions[$task_id]) {
          $this->migrationWarnings[] = [
            'code' => 'task_unlock_scene_order_conflict',
            'pointer' => '/process_flow/tasks/' . $index . '/unlocks_to',
            'message' => sprintf(
              "Task '%s' unlocks '%s', which sits in an earlier scene.",
              $task_id,
              $target),
          ];
        }
      }
    }
    if ($scenes === []) {
      return;
    }
    $first = $scenes[0];
    $first_chapter = (string) $first['chapter_id'];
    $first_chapter_scenes = $chapter_scene_positions[$first_chapter] ?? [];
    $reachable = [];
    $entry_index = $chapter_scene_positions[$first_chapter][0] ?? 0;
    $reachable[$entry_index] = TRUE;
    $changed = TRUE;
    while ($changed) {
      $changed = FALSE;
      foreach ($scenes as $index => $scene) {
        if (!isset($reachable[$index])) {
          continue;
        }
        $chapter_id = (string) $scene['chapter_id'];
        $siblings = $chapter_scene_positions[$chapter_id] ?? [];
        $position = array_search($index, $siblings, TRUE);
        if ($position !== FALSE && isset($siblings[$position + 1])
          && !isset($reachable[$siblings[$position + 1]])) {
          $reachable[$siblings[$position + 1]] = TRUE;
          $changed = TRUE;
        }
        if ($position !== FALSE && $position === count($siblings) - 1) {
          $chapter_index = array_search($chapter_id, array_keys($chapter_scene_positions), TRUE);
          $next_chapter = array_keys($chapter_scene_positions)[$chapter_index + 1] ?? NULL;
          if ($next_chapter !== NULL) {
            $next = $chapter_scene_positions[$next_chapter][0] ?? NULL;
            if ($next !== NULL && !isset($reachable[$next])) {
              $reachable[$next] = TRUE;
              $changed = TRUE;
            }
          }
        }
      }
    }
    foreach ($scenes as $index => $scene) {
      if (!isset($reachable[$index])) {
        $this->migrationWarnings[] = [
          'code' => 'scene_unreachable',
          'pointer' => '/process_flow/scenes/' . $index,
          'message' => sprintf(
            "Scene '%s' is not reachable from the storyline entry.",
            (string) $scene['scene_id']),
        ];
      }
    }
  }

  /**
   * Closes the quest graph automatically from authored tasks and approaches.
   *
   * This is a model-normalization step, not a creative inference step: existing
   * task order and authored targets are authoritative. It fills missing graph
   * links only; it never changes a user-authored terminal or target.
   */
  private function normalizeBranchChoicesFromTaskFlow(array $payload): array {
    $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $tasks = array_values(array_filter((array) ($flow['tasks'] ?? []), 'is_array'));
    if ($tasks === []) {
      return $payload;
    }

    $branch_choices = array_values(array_filter((array) ($flow['branch_choices'] ?? []), 'is_array'));
    $task_indexes = [];
    foreach ($tasks as $index => $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id !== '') {
        $task_indexes[$task_id] = $index;
      }
    }

    $used_choice_ids = [];
    $used_decision_ids = [];
    foreach ($branch_choices as $choice) {
      $choice_id = trim((string) ($choice['choice_id'] ?? ''));
      $decision_id = trim((string) ($choice['decision_id'] ?? ''));
      if ($choice_id !== '') {
        $used_choice_ids[$choice_id] = TRUE;
      }
      if ($decision_id !== '') {
        $used_decision_ids[$decision_id] = TRUE;
      }
    }

    $allocate_id = function (string $kind, string $seed) use (&$used_choice_ids, &$used_decision_ids, $payload): string {
      $storyline_id = trim((string) ($payload['storyline_id'] ?? ''));
      $prefix = 'draft-' . $storyline_id . '-' . $kind . '-';
      if ($kind === 'choice') {
        return $this->allocateScopedIdentifier($prefix, $seed, $used_choice_ids);
      }
      return $this->allocateScopedIdentifier($prefix, $seed, $used_decision_ids);
    };

    $linked = $this->linkTaskApproachesToBranchChoices($tasks, $branch_choices);
    foreach ($tasks as $task_index => $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id === '') {
        continue;
      }
      $scene_id = trim((string) ($task['scene_id'] ?? ''));
      $unlock_ids = $this->normalizeCsvReferences($task['unlocks_to'] ?? []);
      $next_task_id = $unlock_ids !== [] ? $unlock_ids[0] : '';
      if ($next_task_id === '' && isset($tasks[$task_index + 1])) {
        $next_task_id = trim((string) ($tasks[$task_index + 1]['task_id'] ?? ''));
      }
      $next_scene_id = '';
      if ($next_task_id !== '' && isset($task_indexes[$next_task_id])) {
        $next_scene_id = trim((string) ($tasks[$task_indexes[$next_task_id]]['scene_id'] ?? ''));
      }

      foreach (array_values(array_filter((array) ($task['approaches'] ?? []), 'is_array')) as $approach_index => $approach) {
        $approach_id = trim((string) ($approach['approach_id'] ?? ''));
        if ($approach_id === '') {
          continue;
        }
        $decision_choice_id = trim((string) ($approach['decision_choice_id'] ?? ''));
        $choice_index = NULL;
        if ($decision_choice_id !== '') {
          foreach ($branch_choices as $index => $choice) {
            if (trim((string) ($choice['choice_id'] ?? '')) === $decision_choice_id
              && trim((string) ($choice['source_task_id'] ?? '')) === $task_id) {
              $choice_index = $index;
              break;
            }
          }
        }
        if ($choice_index === NULL) {
          $choice_index = count($branch_choices);
          $choice_id = $allocate_id('choice', $task_id . '-' . $approach_id);
          $decision_id = $allocate_id('decision', $task_id . '-' . $approach_id);
          $branch_choices[] = [
            'decision_id' => $decision_id,
            'source_task_id' => $task_id,
            'choice_id' => $choice_id,
            'label' => trim((string) ($approach['label'] ?? $approach['outcome_label'] ?? 'Continue')),
            'trigger' => [
              'type' => 'objective_result',
              'condition' => 'completed',
              'source_id' => trim((string) (($approach['objective_ids'][0] ?? ''))),
            ],
            'effects' => $this->normalizeBranchEffects([
              'summary' => trim((string) ($approach['outcome_label'] ?? $approach['label'] ?? 'Continue')),
            ]),
            'target_task_id' => $next_task_id,
            'target_scene_id' => $next_scene_id,
            'terminal' => $next_task_id === '',
            'approach_id' => $approach_id,
          ];
          $task['approaches'][$approach_index]['decision_choice_id'] = $choice_id;
          $task['approaches'][$approach_index]['target_task_id'] = $next_task_id === '' ? '' : $next_task_id;
          $task['approaches'][$approach_index]['target_scene_id'] = $next_task_id === '' ? '' : $next_scene_id;
          $task['approaches'][$approach_index]['terminal'] = $next_task_id === '';
          $tasks[$task_index]['approaches'][$approach_index]['decision_choice_id'] = $choice_id;
          $tasks[$task_index]['approaches'][$approach_index]['target_task_id'] = $next_task_id === '' ? '' : $next_task_id;
          $tasks[$task_index]['approaches'][$approach_index]['target_scene_id'] = $next_task_id === '' ? '' : $next_scene_id;
          $tasks[$task_index]['approaches'][$approach_index]['terminal'] = $next_task_id === '';
        }
        else {
          $choice =& $branch_choices[$choice_index];
          $terminal = $this->normalizeBranchTerminal($choice['terminal'] ?? FALSE);
          $target_task_id = trim((string) ($choice['target_task_id'] ?? ''));
          $target_scene_id = trim((string) ($choice['target_scene_id'] ?? ''));
          if (!$terminal) {
            if ($target_task_id === '' && $next_task_id !== '') {
              $target_task_id = $next_task_id;
            }
            if ($target_scene_id === '' && $target_task_id !== '' && isset($task_indexes[$target_task_id])) {
              $target_scene_id = trim((string) ($tasks[$task_indexes[$target_task_id]]['scene_id'] ?? ''));
            }
            if ($target_task_id === '') {
              $terminal = TRUE;
              $target_scene_id = '';
            }
          }
          $choice['source_task_id'] = $choice['source_task_id'] ?? $task_id;
          $choice['approach_id'] = $choice['approach_id'] ?? $approach_id;
          $choice['target_task_id'] = $terminal ? '' : $target_task_id;
          $choice['target_scene_id'] = $terminal ? '' : $target_scene_id;
          $choice['terminal'] = $terminal;
          $choice['effects'] = $this->normalizeBranchEffects($choice['effects'] ?? []);
          $tasks[$task_index]['approaches'][$approach_index]['target_task_id'] = $terminal ? '' : $target_task_id;
          $tasks[$task_index]['approaches'][$approach_index]['target_scene_id'] = $terminal ? '' : $target_scene_id;
          $tasks[$task_index]['approaches'][$approach_index]['terminal'] = $terminal;
          unset($choice);
        }
      }
    }

    $flow['tasks'] = $tasks;
    $flow['branch_choices'] = $branch_choices;
    $payload['process_flow'] = $flow;
    return $payload;
  }

  private function migrateQuestModelPayload(array $payload): array {
    $flow = $payload['process_flow'] ?? NULL;
    if (!is_array($flow)) {
      return $payload;
    }
    $payload = $this->normalizeBranchChoicesFromTaskFlow($payload);
    $flow = $payload['process_flow'] ?? NULL;
    if (!is_array($flow)) {
      return $payload;
    }
    $payload = $this->migrateReservedTaskIdentifier($payload);
    $payload = $this->migrateChapterScenePayload($payload);
    $flow = $payload['process_flow'];
    $has_legacy_objectives = array_key_exists(
      'objective_completion_criteria', $flow);
    $has_objectives = array_key_exists('objectives', $flow);
    $needs_migration = ($payload['schema_version'] ?? '')
      !== 'journal-model-v1'
      || $has_legacy_objectives
      || !$has_objectives;
    if (!$needs_migration && is_array($flow['tasks'] ?? NULL)) {
      foreach ($flow['tasks'] as $task) {
        if (!is_array($task)) {
          continue;
        }
        if (array_key_exists('goal_text', $task)
          || !array_key_exists('approaches', $task)) {
          $needs_migration = TRUE;
          break;
        }
      }
    }
    if (!$needs_migration && is_array($flow['branch_choices'] ?? NULL)) {
      foreach ($flow['branch_choices'] as $choice) {
        if (is_array($choice)
          && array_key_exists('approach', $choice)
          && $choice['approach'] !== NULL) {
          $needs_migration = TRUE;
          break;
        }
      }
    }
    if (!$needs_migration) {
      return $payload;
    }
    $findings = [];
    $tasks = $this->questMigrationRows(
      $flow, 'tasks', '/process_flow/tasks', $findings);
    $choices = $this->questMigrationRows(
      $flow, 'branch_choices', '/process_flow/branch_choices', $findings);
    $legacy_objectives = $has_legacy_objectives
      ? $this->questMigrationRows(
        $flow,
        'objective_completion_criteria',
        '/process_flow/objective_completion_criteria',
        $findings)
      : [];
    $unified_objectives = $has_objectives
      ? $this->questMigrationRows(
        $flow, 'objectives', '/process_flow/objectives', $findings)
      : [];
    if ($findings !== []) {
      $this->failQuestModelMigration($findings);
    }
    $objectives = $unified_objectives;
    if ($legacy_objectives !== []) {
      if ($unified_objectives !== []
        && $this->canonicalMigrationValue($legacy_objectives)
          !== $this->canonicalMigrationValue($unified_objectives)) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_objectives_conflict',
          '/process_flow',
          'Both objective_completion_criteria and objectives hold rows.');
      }
      if ($unified_objectives === []) {
        $objectives = $legacy_objectives;
      }
    }
    $task_index_by_id = [];
    foreach ($tasks as $index => $task) {
      if (!is_array($task)) {
        continue;
      }
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id === '') {
        continue;
      }
      if (isset($task_index_by_id[$task_id])) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_task_duplicate',
          '/process_flow/tasks/' . $index,
          sprintf("Task '%s' is authored more than once.", $task_id),
          ['task_id' => $task_id]);
        continue;
      }
      $task_index_by_id[$task_id] = $index;
    }
    $objective_index_by_id = [];
    foreach ($objectives as $index => $objective) {
      if (!is_array($objective)) {
        continue;
      }
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      if ($objective_id === '') {
        continue;
      }
      if (isset($objective_index_by_id[$objective_id])) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_objective_duplicate',
          '/process_flow/objectives/' . $index,
          sprintf("Objective '%s' is authored more than once.",
            $objective_id),
          ['objective_id' => $objective_id]);
        continue;
      }
      $objective_index_by_id[$objective_id] = $index;
    }
    $objective_ids_by_task = [];
    foreach ($objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      $objective_task_id = trim((string) ($objective['task_id'] ?? ''));
      if ($objective_id !== '' && $objective_task_id !== '') {
        $objective_ids_by_task[$objective_task_id][] = $objective_id;
      }
    }
    $goal_text_by_task = [];
    foreach ($tasks as $index => &$task) {
      if (!is_array($task)) {
        continue;
      }
      $pointer = '/process_flow/tasks/' . $index;
      $task_id = trim((string) ($task['task_id'] ?? ''));
      $legacy_goal = is_scalar($task['goal_text'] ?? NULL)
        ? trim((string) $task['goal_text'])
        : '';
      $goal = $task['goal'] ?? NULL;
      if ($goal !== NULL && !is_array($goal)) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_goal_invalid',
          $pointer . '/goal',
          'Task goal must be an object.');
        $goal = NULL;
      }
      $goal_text = is_array($goal)
        ? trim((string) ($goal['text'] ?? ''))
        : '';
      if ($goal_text !== '' && $legacy_goal !== ''
        && $goal_text !== $legacy_goal) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_goal_conflict',
          $pointer . '/goal_text',
          sprintf(
            "Task goal_text '%s' disagrees with goal.text '%s'.",
            $legacy_goal,
            $goal_text),
          ['task_id' => $task_id]);
      }
      if ($goal_text === '' && $legacy_goal !== '') {
        $goal = is_array($goal) ? $goal : [];
        $goal['text'] = $legacy_goal;
        $goal_text = $legacy_goal;
      }
      if (is_array($goal)) {
        if (trim((string) ($goal['goal_id'] ?? '')) === ''
          && $task_id !== '') {
          $goal = ['goal_id' => 'goal-' . $task_id] + $goal;
        }
        if (trim((string) ($goal['completion'] ?? '')) === '') {
          $goal['completion'] = 'any_approach';
        }
        $task['goal'] = $goal;
      }
      unset($task['goal_text']);
      if (array_key_exists('approaches', $task)
        && !is_array($task['approaches'])) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_approaches_invalid',
          $pointer . '/approaches',
          'Task approaches must be a list.');
        $task['approaches'] = [];
      }
      if (!array_key_exists('approaches', $task)) {
        $task['approaches'] = [];
      }
      $goal_text_by_task[$task_id] = $goal_text;
    }
    unset($task);
    $claimed_owner = [];
    $task_claimed = [];
    $approach_ids_by_task = [];
    foreach ($tasks as $tindex => &$task) {
      if (!is_array($task) || $task['approaches'] === []) {
        continue;
      }
      $task_id = trim((string) ($task['task_id'] ?? ''));
      foreach ($task['approaches'] as $aindex => &$approach) {
        $apointer = "/process_flow/tasks/$tindex/approaches/$aindex";
        if (!is_array($approach)) {
          $findings[] = $this->questMigrationFinding(
            'quest_migration_approach_invalid',
            $apointer,
            'Each approach must be an object.');
          continue;
        }
        $approach_id = trim((string) ($approach['approach_id'] ?? ''));
        if ($approach_id === '') {
          $findings[] = $this->questMigrationFinding(
            'quest_migration_approach_id_missing',
            $apointer . '/approach_id',
            'Each approach needs a non-empty approach_id.');
        }
        elseif (isset($approach_ids_by_task[$task_id][$approach_id])) {
          $findings[] = $this->questMigrationFinding(
            'quest_migration_approach_duplicate',
            $apointer . '/approach_id',
            sprintf(
              "Approach '%s' is authored more than once on task '%s'.",
              $approach_id,
              $task_id),
            ['task_id' => $task_id, 'approach_id' => $approach_id]);
        }
        else {
          $approach_ids_by_task[$task_id][$approach_id] = TRUE;
        }
        $objective_ids = $this->normalizeCsvReferences(
          $approach['objective_ids'] ?? []);
        foreach ($objective_ids as $oidx => $objective_id) {
          if (!isset($objective_index_by_id[$objective_id])
            && preg_match('/\.objective_id$/', $objective_id) === 1
            && ($objective_ids_by_task[$task_id] ?? []) !== []
            && count($objective_ids_by_task[$task_id]) === 1) {
            $objective_id = $objective_ids_by_task[$task_id][0];
            $objective_ids[$oidx] = $objective_id;
          }
          if (isset($claimed_owner[$objective_id])) {
            $findings[] = $this->questMigrationFinding(
              'quest_migration_objective_multiple_approaches',
              $apointer . '/objective_ids',
              sprintf(
                "Objective '%s' belongs to more than one approach.",
                $objective_id),
              ['objective_id' => $objective_id]);
            continue;
          }
          $claimed_owner[$objective_id] = [
            $tindex,
            $aindex,
            $approach_id,
          ];
          $task_claimed[$task_id] = TRUE;
        }
        if (array_key_exists('objective_ids', $approach)) {
          $approach['objective_ids'] = array_values($objective_ids);
        }
      }
      unset($approach);
    }
    unset($task);
    foreach ($choices as $cindex => &$choice) {
      if (!is_array($choice)) {
        continue;
      }
      $cpointer = '/process_flow/branch_choices/' . $cindex;
      $source_task_id = trim((string) ($choice['source_task_id'] ?? ''));
      if (array_key_exists('approach', $choice)
        && $choice['approach'] !== NULL
        && !is_array($choice['approach'])) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_choice_approach_invalid',
          $cpointer . '/approach',
          'Legacy choice approach must be an object.');
        continue;
      }
      if (is_array($choice['approach'] ?? NULL)) {
        $legacy = $choice['approach'];
        if (!isset($task_index_by_id[$source_task_id])) {
          $findings[] = $this->questMigrationFinding(
            'quest_migration_choice_source_unknown',
            $cpointer . '/source_task_id',
            sprintf(
              "Choice source task '%s' does not exist.",
              $source_task_id),
            ['source_task_id' => $source_task_id]);
        }
        else {
          $task_index = $task_index_by_id[$source_task_id];
          $choice_id = trim((string) ($choice['choice_id'] ?? ''));
          $approach_id = trim((string) ($legacy['approach_id'] ?? ''));
          if ($approach_id === '') {
            $approach_id = $choice_id !== ''
              ? $choice_id
              : sprintf(
                'approach-%s-choice-%d',
                $source_task_id,
                $cindex + 1);
          }
          $linked = trim((string) ($choice['approach_id'] ?? ''));
          if ($linked !== '' && $linked !== $approach_id) {
            $findings[] = $this->questMigrationFinding(
              'quest_migration_choice_approach_link_conflict',
              $cpointer . '/approach_id',
              sprintf(
                "Choice approach_id '%s' disagrees with legacy approach '%s'.",
                $linked,
                $approach_id),
              ['task_id' => $source_task_id, 'approach_id' => $approach_id]);
          }
          $built = $this->buildApproachFromLegacyChoice(
            $choice, $legacy, $approach_id);
          $existing_index = NULL;
          foreach ($tasks[$task_index]['approaches'] as $aindex => $candidate) {
            if (is_array($candidate)
              && trim((string) ($candidate['approach_id'] ?? ''))
                === $approach_id) {
              $existing_index = $aindex;
              break;
            }
          }
          if ($existing_index !== NULL
            && $tasks[$task_index]['approaches'][$existing_index] != $built) {
            $findings[] = $this->questMigrationFinding(
              'quest_migration_approach_conflict',
              $cpointer . '/approach',
              sprintf(
                "Legacy choice approach '%s' disagrees with the task approach.",
                $approach_id),
              ['task_id' => $source_task_id, 'approach_id' => $approach_id]);
          }
          if ($existing_index === NULL) {
            $tasks[$task_index]['approaches'][] = $built;
            $approach_index =
              count($tasks[$task_index]['approaches']) - 1;
          }
          else {
            $approach_index = $existing_index;
          }
          foreach ($built['objective_ids'] as $objective_id) {
            $owner = $claimed_owner[$objective_id] ?? NULL;
            if ($owner !== NULL
              && $owner[0] === $task_index
              && $owner[2] === $approach_id) {
              continue;
            }
            if ($owner !== NULL) {
              $findings[] = $this->questMigrationFinding(
                'quest_migration_objective_multiple_approaches',
                $cpointer . '/approach/objective_ids',
                sprintf(
                  "Objective '%s' belongs to more than one approach.",
                  $objective_id),
                ['objective_id' => $objective_id]);
              continue;
            }
            $claimed_owner[$objective_id] = [
              $task_index,
              $approach_index,
              $approach_id,
            ];
            $task_claimed[$source_task_id] = TRUE;
          }
          $choice['approach_id'] = $approach_id;
        }
        unset($choice['approach']);
      }
      else {
        if (array_key_exists('approach', $choice)) {
          unset($choice['approach']);
        }
        $linked = trim((string) ($choice['approach_id'] ?? ''));
        if ($linked !== '' && isset($task_index_by_id[$source_task_id])) {
          $found = FALSE;
          foreach ($tasks[$task_index_by_id[$source_task_id]]['approaches']
            as $candidate) {
            if (is_array($candidate)
              && trim((string) ($candidate['approach_id'] ?? ''))
                === $linked) {
              $found = TRUE;
              break;
            }
          }
          if (!$found) {
            $findings[] = $this->questMigrationFinding(
              'quest_migration_choice_approach_unknown',
              $cpointer . '/approach_id',
              sprintf(
                "Choice links to unknown approach '%s' on task '%s'.",
                $linked,
                $source_task_id),
              ['task_id' => $source_task_id, 'approach_id' => $linked]);
          }
        }
      }
    }
    unset($choice);
    foreach ($claimed_owner as $objective_id => $owner) {
      if (isset($objective_index_by_id[$objective_id])) {
        continue;
      }
      $findings[] = $this->questMigrationFinding(
        'quest_migration_objective_unknown',
        "/process_flow/tasks/{$owner[0]}/approaches/{$owner[1]}",
        sprintf("Approach references unknown objective '%s'.",
          $objective_id),
        ['objective_id' => $objective_id]);
    }
    $unreferenced_by_task = [];
    foreach ($objectives as $oindex => &$objective) {
      if (!is_array($objective)) {
        continue;
      }
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      if ($objective_id === '') {
        continue;
      }
      $optr = '/process_flow/objectives/' . $oindex;
      $objective_task_id = trim((string) ($objective['task_id'] ?? ''));
      if ($objective_task_id === ''
        && isset($task_index_by_id[$objective_id])) {
        $objective_task_id = $objective_id;
        $objective['task_id'] = $objective_id;
      }
      if (isset($claimed_owner[$objective_id])) {
        $owner_task_index = $claimed_owner[$objective_id][0];
        $owner_task_id = trim(
          (string) ($tasks[$owner_task_index]['task_id'] ?? ''));
        if ($objective_task_id === '') {
          $objective['task_id'] = $owner_task_id;
        }
        elseif (!isset($task_index_by_id[$objective_task_id])) {
          $findings[] = $this->questMigrationFinding(
            'quest_migration_objective_task_unknown',
            $optr . '/task_id',
            sprintf(
              "Objective task_id '%s' does not exist.",
              $objective_task_id),
            ['objective_id' => $objective_id]);
        }
        elseif ($objective_task_id !== $owner_task_id) {
          $findings[] = $this->questMigrationFinding(
            'quest_migration_objective_task_mismatch',
            $optr . '/task_id',
            sprintf(
              "Objective '%s' is owned by an approach of task '%s' but its task_id is '%s'.",
              $objective_id,
              $owner_task_id,
              $objective_task_id),
            [
              'objective_id' => $objective_id,
              'task_id' => $owner_task_id,
            ]);
        }
        continue;
      }
      if ($objective_task_id === ''
        || !isset($task_index_by_id[$objective_task_id])) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_objective_unowned',
          $optr . '/task_id',
          sprintf(
            "Objective '%s' has no approach and no known task.",
            $objective_id),
          ['objective_id' => $objective_id]);
        continue;
      }
      $unreferenced_by_task[$objective_task_id][] = $objective_id;
    }
    unset($objective);
    foreach ($unreferenced_by_task as $task_id => $objective_ids) {
      $task_index = $task_index_by_id[$task_id];
      if (!empty($task_claimed[$task_id])) {
        foreach ($objective_ids as $objective_id) {
          $optr = '/process_flow/objectives/'
            . ($objective_index_by_id[$objective_id] ?? 0);
          $findings[] = $this->questMigrationFinding(
            'quest_migration_objective_unassigned',
            $optr,
            sprintf(
              "Objective '%s' is not claimed by any approach of task '%s', which already has claimed objectives.",
              $objective_id,
              $task_id),
            ['objective_id' => $objective_id, 'task_id' => $task_id]);
        }
        continue;
      }
      $used_ids = [];
      foreach ($tasks[$task_index]['approaches'] as $candidate) {
        if (is_array($candidate)) {
          $used_ids[trim((string) ($candidate['approach_id'] ?? ''))] = TRUE;
        }
      }
      $approach_id = 'approach-' . $task_id . '-primary';
      $suffix = 2;
      while (isset($used_ids[$approach_id])) {
        $approach_id = 'approach-' . $task_id . '-primary-' . $suffix++;
      }
      $goal_text = $goal_text_by_task[$task_id] ?? '';
      $tasks[$task_index]['approaches'][] = [
        'approach_id' => $approach_id,
        'label' => $goal_text !== '' ? $goal_text : 'Main path',
        'visibility' => 'known',
        'objective_ids' => array_values($objective_ids),
        'outcome_label' => $goal_text !== ''
          ? $goal_text
          : 'Complete the task',
      ];
    }
    if ($findings !== []) {
      $this->failQuestModelMigration($findings);
    }
    $next_flow = [];
    foreach ($flow as $key => $value) {
      if ($key === 'objective_completion_criteria') {
        $next_flow['objectives'] = array_values($objectives);
      }
      elseif ($key === 'objectives') {
        $next_flow['objectives'] = array_values($objectives);
      }
      else {
        $next_flow[$key] = $value;
      }
    }
    $next_flow['tasks'] = $tasks;
    $next_flow['branch_choices'] = $choices;
    if (!array_key_exists('objectives', $next_flow)) {
      $next_flow['objectives'] = array_values($objectives);
    }
    $payload['process_flow'] = $next_flow;
    $payload['schema_version'] = 'journal-model-v1';
    return $this->normalizeBranchChoicesFromTaskFlow($payload);
  }

  /**
   * Rewrites the reserved legacy task ID "available" to "task-available".
   *
   * Only task identifiers and references to them change; task status
   * "available" and every other use of the word stay untouched.
   */
  private function migrateReservedTaskIdentifier(array $payload): array {
    $tasks = $payload['process_flow']['tasks'] ?? NULL;
    if (!is_array($tasks)) {
      return $payload;
    }
    $legacy = FALSE;
    foreach ($tasks as $task) {
      if (is_array($task) && trim((string) ($task['task_id'] ?? '')) === 'available') {
        $legacy = TRUE;
        break;
      }
    }
    if (!$legacy) {
      return $payload;
    }
    $rewrite_value = static function (mixed $value): mixed {
      if (is_array($value)) {
        return array_map(
          static fn(mixed $item): mixed => $item === 'available'
            ? 'task-available'
            : $item,
          $value,
        );
      }
      if (!is_string($value)) {
        return $value;
      }
      $parts = explode(',', $value);
      foreach ($parts as $index => $part) {
        if (trim($part) === 'available') {
          $parts[$index] = str_replace('available', 'task-available', $part);
        }
      }
      return implode(',', $parts);
    };
    $task_keys = [
      'task_id',
      'source_task_id',
      'target_task_id',
      'unlocks_after',
      'unlocks_to',
      'quest_id',
    ];
    $rewrite = static function (mixed $value) use (&$rewrite, $task_keys, $rewrite_value): mixed {
      if (!is_array($value)) {
        return $value;
      }
      foreach ($task_keys as $key) {
        if (array_key_exists($key, $value)) {
          $value[$key] = $rewrite_value($value[$key]);
        }
      }
      if (($value['target_type'] ?? '') === 'task' && array_key_exists('target_id', $value)) {
        $value['target_id'] = $rewrite_value($value['target_id']);
      }
      if (($value['subject_type'] ?? '') === 'task' && array_key_exists('subject_id', $value)) {
        $value['subject_id'] = $rewrite_value($value['subject_id']);
      }
      foreach ($value as $key => $child) {
        if (is_array($child)) {
          $value[$key] = $rewrite($child);
        }
      }
      return $value;
    };
    $payload = $rewrite($payload);
    return $payload;
  }

  /**
   * Reads a process_flow row collection for migration.
   */
  private function questMigrationRows(
    array $flow,
    string $key,
    string $pointer,
    array &$findings
  ): array {
    if (!array_key_exists($key, $flow)) {
      return [];
    }
    $rows = $flow[$key];
    if (!is_array($rows) || !array_is_list($rows)) {
      $findings[] = $this->questMigrationFinding(
        'quest_migration_collection_invalid',
        $pointer,
        sprintf("Field '%s' must be a list of rows.", $key));
      return [];
    }
    foreach ($rows as $index => $row) {
      if (!is_array($row) || ($row !== [] && array_is_list($row))) {
        $findings[] = $this->questMigrationFinding(
          'quest_migration_row_invalid',
          $pointer . '/' . $index,
          'Each row must be an object.');
      }
    }
    return $rows;
  }

  /**
   * Builds a task approach entry from a legacy choice-owned approach block.
   */
  private function buildApproachFromLegacyChoice(
    array $choice,
    array $approach,
    string $approach_id
  ): array {
    $label = trim((string) ($approach['label'] ?? $choice['label'] ?? ''));
    $visibility = trim((string) ($approach['visibility'] ?? ''));
    if ($visibility === '') {
      $visibility = 'known';
    }
    $outcome = trim((string) ($approach['outcome_label'] ?? ''));
    if ($outcome === '') {
      $outcome = $label;
    }
    $built = [
      'approach_id' => $approach_id,
      'label' => $label,
      'visibility' => $visibility,
      'objective_ids' => array_values(
        $this->normalizeCsvReferences($approach['objective_ids'] ?? [])),
      'outcome_label' => $outcome,
    ];
    if (is_array($approach['reveal_when'] ?? NULL)
      && $approach['reveal_when'] !== []) {
      $built['reveal_when'] = $approach['reveal_when'];
    }
    if (is_array($approach['rewards'] ?? NULL)
      && $approach['rewards'] !== []) {
      $built['rewards'] = $approach['rewards'];
    }
    foreach (['target_task_id', 'target_scene_id'] as $field) {
      if (is_string($choice[$field] ?? NULL)
        && trim($choice[$field]) !== '') {
        $built[$field] = trim($choice[$field]);
      }
    }
    if (array_key_exists('terminal', $choice)) {
      $built['terminal'] = $choice['terminal'];
    }
    $choice_id = trim((string) ($choice['choice_id'] ?? ''));
    if ($choice_id !== '') {
      $built['decision_choice_id'] = $choice_id;
    }
    return $built;
  }

  /**
   * Returns a stable canonical encoding for equality comparisons.
   */
  private function canonicalMigrationValue(mixed $value): string {
    return (string) json_encode(
      $value,
      JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  }

  /**
   * Builds one migration finding entry.
   */
  private function questMigrationFinding(
    string $code,
    string $pointer,
    string $message,
    array $context = []
  ): array {
    return [
      'code' => $code,
      'pointer' => $pointer,
      'message' => $message,
    ] + $context;
  }

  /**
   * Raises the quest model migration exception with collected findings.
   */
  private function failQuestModelMigration(array $findings): never {
    $codes = array_values(array_unique(array_column($findings, 'code')));
    throw new StorylineQuestModelMigrationException(
      'storyline_quest_model_migration_conflict:'
        . implode(',', $codes),
      $findings);
  }

  /**
   * Remove exact duplicate district and room binding rows while preserving
   * legitimate bindings for different chapters or scenes.
   */
  private function dedupeDistrictAndRoomBindings(array $payload): array {
    if (!is_array($payload['objects'] ?? NULL)) {
      return $payload;
    }
    foreach ([
      'dungeons' => ['dungeon_id', 'chapter_id', 'purpose', 'entrance_room'],
      'rooms' => ['dungeon_id', 'chapter_id', 'scene_id', 'room_id', 'narrative'],
    ] as $kind => $fields) {
      $rows = $payload['objects'][$kind]['generation_specs'] ?? NULL;
      if (!is_array($rows)) {
        continue;
      }
      $seen = [];
      $normalized = [];
      foreach ($rows as $row) {
        if (!is_array($row)) {
          continue;
        }
        $signature = json_encode(array_map(
          static fn(string $field): string => trim((string) ($row[$field] ?? '')),
          $fields,
        ), JSON_THROW_ON_ERROR);
        if (isset($seen[$signature])) {
          continue;
        }
        $seen[$signature] = TRUE;
        $normalized[] = $row;
      }
      $payload['objects'][$kind]['generation_specs'] = $normalized;
    }
    return $payload;
  }

  private function loadDraftRow(string $draft_id): ?array {
    $query = $this->database->select(self::TABLE, 'd');
    $query->leftJoin(self::REVISION_TABLE, 'r', 'r.draft_id = d.draft_id AND r.revision = d.revision');
    $query->leftJoin('users_field_data', 'editor', 'editor.uid = r.owner_uid AND editor.default_langcode = 1');
    $query->addField('r', 'owner_uid', 'updated_by_uid');
    $query->addField('editor', 'name', 'updated_by_name');
    $row = $query
      ->fields('d', [
        'draft_id',
        'owner_uid',
        'source_draft_id',
        'source_revision',
        'source_template_id',
        'revision',
        'status',
        'draft_payload',
        'payload_hash',
        'last_validation_run',
        'created_at',
        'updated_at',
        'published_template_id',
        'published_at',
        'publication_receipt',
      ])
      ->condition('d.draft_id', $draft_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      return NULL;
    }
    $payload = $this->decodePayload((string) ($row['draft_payload'] ?? ''));
    if (!is_array($payload['process_flow'] ?? NULL)) {
      $payload['process_flow'] = [];
    }
    $payload = $this->migrateQuestModelPayload($payload);
    $payload['process_flow']['narrative_architecture'] = $this->normalizeNarrativeArchitecture(
      $payload['process_flow']['narrative_architecture'] ?? []
    );
    $payload = $this->dedupeDistrictAndRoomBindings($payload);
    return [
      'draft_id' => (string) $row['draft_id'],
      'owner_uid' => (int) $row['owner_uid'],
      'updated_by_uid' => (int) $row['updated_by_uid'],
      'updated_by_name' => (string) $row['updated_by_name'],
      'source_draft_id' => (string) ($row['source_draft_id'] ?? ''),
      'source_revision' => isset($row['source_revision']) ? (int) $row['source_revision'] : NULL,
      'source_template_id' => (string) ($row['source_template_id'] ?? ''),
      'revision' => (int) $row['revision'],
      'status' => (string) $row['status'],
      'created_at' => (int) $row['created_at'],
      'updated_at' => (int) $row['updated_at'],
      'published_template_id' => (string) ($row['published_template_id'] ?? ''),
      'published_at' => isset($row['published_at']) ? (int) $row['published_at'] : NULL,
      'publication_receipt' => !empty($row['publication_receipt'])
        ? $this->decodePayload((string) $row['publication_receipt'])
        : NULL,
      'payload_hash' => (string) ($row['payload_hash'] ?? ''),
      'last_validation_run' => $row['last_validation_run'] ?? NULL,
      'payload' => $payload,
    ];
  }

  /**
   * Persists one current draft payload snapshot.
   */
  private function insertRevisionSnapshot(
    string $draft_id,
    int $revision,
    int $editor_uid,
    string $payload_json,
    string $payload_hash,
    int $created_at,
  ): void {
    $this->database->insert(self::REVISION_TABLE)
      ->fields([
        'draft_id' => $draft_id,
        'revision' => $revision,
        'owner_uid' => $editor_uid,
        'draft_payload' => $payload_json,
        'payload_hash' => $payload_hash,
        'created_at' => $created_at,
      ])
      ->execute();
  }

  /**
   * Return the complete empty narrative contract without inventing content.
   */
  private function emptyNarrativeArchitecture(): array {
    $beats = [];
    foreach (self::NARRATIVE_BEATS as $beat_key => $definition) {
      $beats[$beat_key] = array_fill_keys($definition['fields'], '');
    }
    return [
      'beats' => $beats,
      'adventure_requirements' => array_fill_keys(array_keys(self::ADVENTURE_REQUIREMENTS), ''),
      'deferred_checks' => [],
    ];
  }

  /**
   * Assigns a derivative its own canonical identity before it can be published.
   */
  private function deriveOwnedDraftIdentity(array $payload, int $uid): array {
    $source_id = trim((string) ($payload['storyline_id'] ?? 'storyline'));
    $suffix = 'u' . $uid . '-' . substr($this->uuid->generate(), 0, 8);
    $payload['storyline_id'] = substr($this->sanitizeIdentifier($source_id . '-' . $suffix), 0, 191);
    return $payload;
  }

  /**
   * Adds caller-relative ownership capabilities to a draft projection.
   */
  private function projectOwnership(array $draft): array {
    $uid = (int) $this->currentUser->id();
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    if ($this->characters !== NULL) {
      $generation_specs = (array) ($payload['objects']['actors']['generation_specs'] ?? []);
      foreach ($generation_specs as &$actor) {
        if (!is_array($actor)) {
          continue;
        }
        $this->projectLinkedActorSheet($actor);
      }
      unset($actor);
      $payload['objects']['actors']['generation_specs'] = $generation_specs;
      $draft['payload'] = $payload;
    }
    $is_owner = $uid > 0 && (int) ($draft['owner_uid'] ?? 0) === $uid;
    $draft['is_owner'] = $is_owner;
    $draft['can_edit'] = $uid > 0 && (string) ($draft['status'] ?? '') === 'editing';
    $draft['can_copy'] = (string) ($draft['status'] ?? '') !== 'editing';
    return $draft;
  }

  private function projectLinkedActorSheet(array &$actor): void {
    unset($actor['character_sheet_revision'], $actor['character_sheet_spec_hash']);
    $actor_id = trim((string) ($actor['actor_id'] ?? ''));
    $character_id = (int) ($actor['character_id'] ?? 0);
    $mirror_row = $actor_id !== '' && $this->actorMirror !== NULL
      ? $this->actorMirror->libraryRow($actor_id)
      : NULL;
    if ($character_id <= 0 && $mirror_row !== NULL) {
      $character_id = (int) $mirror_row['id'];
      $actor['character_id'] = $character_id;
    }
    if ($character_id <= 0 || $this->characters === NULL) {
      return;
    }
    if ($mirror_row !== NULL && (int) $mirror_row['id'] !== $character_id) {
      throw new \LogicException(
        sprintf('storyline_actor_sheet_link_conflict:%s:%d:%d', $actor_id, $character_id, (int) $mirror_row['id']),
      );
    }
    $sheet = $this->characters->getDraft($character_id);
    $actor['display_name'] = (string) ($sheet['payload']['name'] ?? $actor['display_name'] ?? '');
    foreach (['class', 'ancestry', 'level', 'alignment'] as $field) {
      if (array_key_exists($field, (array) ($sheet['payload'] ?? []))) {
        // Native creature sheets can leave these optional traits unset.
        if ($field !== 'level' && is_string($sheet['payload'][$field]) && trim($sheet['payload'][$field]) === '') {
          unset($actor[$field]);
          continue;
        }
        $actor[$field] = $sheet['payload'][$field];
      }
    }
    $portrait_url = trim((string) (
      $sheet['payload']['portrait_url']
      ?? $sheet['payload']['portrait']
      ?? ''
    ));
    if ($portrait_url === '') {
      $portrait_url = trim((string) $this->database
        ->select('dc_campaign_characters', 'c')
        ->fields('c', ['portrait'])
        ->condition('id', $character_id)
        ->range(0, 1)
        ->execute()
        ->fetchField());
    }
    $actor['portrait_url'] = $portrait_url;
  }

  /**
   * Shared editing does not grant destructive management of another's draft.
   */
  private function assertCanManageDraft(array $draft): void {
    if ((int) $draft['owner_uid'] !== (int) $this->currentUser->id()) {
      throw new \UnexpectedValueException('storyline_draft_not_owner');
    }
  }

  /**
   * Only content administrators may permanently delete archived drafts.
   */
  private function assertCanDeleteArchivedDraft(): void {
    if ((int) $this->currentUser->id() <= 0 || !$this->currentUser->hasPermission('administer dungeoncrawler content')) {
      throw new \UnexpectedValueException('storyline_draft_archived_delete_admin_required');
    }
  }

  /**
   * Keep only canonical narrative fields and normalize them to strings.
   */
  private function normalizeNarrativeArchitecture(mixed $value): array {
    $source = is_array($value) ? $value : [];
    $normalized = $this->emptyNarrativeArchitecture();
    foreach (self::NARRATIVE_BEATS as $beat_key => $definition) {
      $beat = is_array($source['beats'][$beat_key] ?? NULL) ? $source['beats'][$beat_key] : [];
      foreach ($definition['fields'] as $field) {
        $normalized['beats'][$beat_key][$field] = trim((string) ($beat[$field] ?? ''));
      }
    }
    foreach (self::ADVENTURE_REQUIREMENTS as $key => $label) {
      $normalized['adventure_requirements'][$key] = trim((string) (
        $source['adventure_requirements'][$key] ?? ''
      ));
    }
    $normalized['deferred_checks'] = $source['deferred_checks'] ?? [];
    return $normalized;
  }

  /**
   * Project narrative completion for status and synopsis.
   */
  private function narrativeArchitectureStatus(mixed $value): array {
    $architecture = $this->normalizeNarrativeArchitecture($value);
    $beat_checks = [];
    foreach (self::NARRATIVE_BEATS as $beat_key => $definition) {
      $beat_checks[$beat_key] = count(array_filter(
        $architecture['beats'][$beat_key],
        static fn(string $entry): bool => $entry !== '',
      )) === count($definition['fields']);
    }
    $requirement_checks = array_map(
      static fn(string $entry): bool => $entry !== '',
      $architecture['adventure_requirements'],
    );
    $missing = [];
    $authored_missing = [];
    $deferred = array_fill_keys($architecture['deferred_checks'], TRUE);
    foreach ($beat_checks as $key => $complete) {
      if (!$complete) {
        $authored_missing[] = $key;
        if (!isset($deferred["narrative_beat_{$key}"])) {
          $missing[] = $key;
        }
      }
    }
    foreach ($requirement_checks as $key => $complete) {
      if (!$complete) {
        $authored_missing[] = $key;
        if (!isset($deferred["adventure_requirement_{$key}"])) {
          $missing[] = $key;
        }
      }
    }
    return [
      'beats_complete' => count(array_filter($beat_checks)),
      'beats_total' => count($beat_checks),
      'requirements_complete' => count(array_filter($requirement_checks)),
      'requirements_total' => count($requirement_checks),
      'beat_checks' => $beat_checks,
      'requirement_checks' => $requirement_checks,
      'deferred_checks' => $architecture['deferred_checks'],
      'missing' => $missing,
      'authored_missing' => $authored_missing,
      'complete' => $missing === [],
    ];
  }

  /**
   * Converts validator errors into API findings.
   */
  private function validationFindings(array $validation): array {
    $findings = [];
    foreach ((array) ($validation['stages'] ?? []) as $stage_key => $stage) {
      if (!is_array($stage)) {
        continue;
      }
      $stage_name = (string) ($stage['stage'] ?? $stage_key);
      $structured = array_values(array_filter((array) ($stage['findings'] ?? []), 'is_array'));
      if ($structured !== []) {
        foreach ($structured as $finding) {
          if (($finding['severity'] ?? 'error') !== 'error') {
            continue;
          }
          $findings[] = [
            'severity' => 'error',
            'stage' => $stage_name,
            'code' => (string) ($finding['code'] ?? ''),
            'path' => (string) ($finding['path'] ?? ''),
            'message' => (string) ($finding['message'] ?? ''),
          ];
        }
        continue;
      }
      foreach ((array) ($stage['errors'] ?? []) as $error) {
        $findings[] = [
          'severity' => 'error',
          'stage' => $stage_name,
          'message' => (string) $error,
        ];
      }
    }
    return $findings;
  }

  /**
   * Require the dedicated storyline authoring capability.
   */
  private function assertCanEdit(): void {
    if ((int) $this->currentUser->id() <= 0) {
      throw new \UnexpectedValueException('storyline_draft_access_denied');
    }
    if (!$this->currentUser->hasPermission('edit canonical dungeoncrawler storylines')
      && !$this->currentUser->hasPermission('administer dungeoncrawler content')) {
      throw new \UnexpectedValueException('storyline_draft_access_denied');
    }
  }

  private function encodePayload(array $payload): string {
    return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  }

  private function decodePayload(string $payload_json): array {
    try {
      $decoded = json_decode($payload_json, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      throw new \RuntimeException('storyline_draft_payload_corrupt');
    }
    if (!is_array($decoded) || array_is_list($decoded)) {
      throw new \RuntimeException('storyline_draft_payload_corrupt');
    }
    return $decoded;
  }

}
