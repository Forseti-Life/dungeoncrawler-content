<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineRemediationTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineValidationTroubleshootingGuide;

/**
 * Projects storyline draft context for GM assistant turns.
 */
final class StorylineBuilderGmContextAssembler implements EditorGmContextAssemblerInterface {

  public const AUTHORITY_BOUNDARY = [
    'draft_source_of_truth' => 'dungeoncrawler_content_storyline_authoring_drafts',
    'publish_authority' => 'StorylineManagerService::saveTemplate() through StorylineAuthoringDraftService',
    'campaign_runtime_mutation' => 'forbidden',
  ];

  public function __construct(
    private readonly EditorGmToolRegistry $registry,
    private readonly EditorGmIntentParser $intentParser,
    private readonly PlanStorylineRemediationTool $remediationPlanner,
    private readonly StorylineGmWorkService $work,
  ) {}

  public function assemble(EditorGmToolContext $context): array {
    $context = StorylineBuilderGmToolContext::of($context);
    $draft = $context->draft();
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $validation = $context->validation();
    $status = $context->status();
    $quest_repairs = $this->remediationPlanner->assessLinkedQuestReferenceRepairs($context, $payload);
    $deferrable = StorylineAuthoringDraftService::deferrableProgressChecks();
    $optional_open = array_values(array_map(
      static fn(array $check): string => $check['label'],
      array_filter(
        (array) ($status['checklist'] ?? []),
        static fn(array $check): bool => in_array($check['id'], $deferrable, TRUE)
          && !$check['complete'] && !$check['deferred'],
      ),
    ));

    return [
      'tool_id' => StorylineBuilderGmSurface::ID,
      'draft' => [
        'draft_id' => (string) ($draft['draft_id'] ?? ''),
        'revision' => (int) ($draft['revision'] ?? 0),
        'status' => (string) ($draft['status'] ?? ''),
        'updated_at' => (int) ($draft['updated_at'] ?? 0),
      ],
      'storyline' => $payload,
      'current_state' => $status,
      'troubleshooting' => StorylineValidationTroubleshootingGuide::packet($payload, $validation, $status),
      'actor_sheet_workflow' => [
        'inspect_tool' => 'inspect_storyline_actor_sheets',
        'build_tool' => 'build_storyline_actor_sheets',
        'source_of_truth' => 'Native library actor rows through CharacterCreationGmService and ActorCommandProcessor',
        'existing_character_context_required' => FALSE,
        'whole_roster_is_supported' => TRUE,
        'role_driven_native_choices_are_supported' => TRUE,
        'retries_reuse_linked_sheets' => TRUE,
        'campaign_runtime_mutation' => 'forbidden',
        'instructions' => 'For an explicit request or selected option to create a planned roster actor or build its character sheet, execute build_storyline_actor_sheets immediately using the grounded roster actor ID. Omit actor_ids for the whole roster. Do not ask for classes, draft IDs or confirmation; the tool derives native choices, creates missing drafts and links each actor atomically.',
      ],
      'authoring_workflow' => [
        'dependency_site_inspection' => [
          'tool' => 'inspect_storyline_site_pins',
          'instructions' => 'For a dependency or shared-site question, inspect listed site versions and explain missing connector snapshots, direct actor/item conflicts, and unresolved code-derived actor quests in plain language. Some room publications freeze quest default lists, but this does not pin the quest records. Item quest associations are hints, not quest pins. Site readiness does not establish ownership, create dependencies, or certify a complete storyline manifest. Do not publish a site without an explicit request.',
        ],
        'dependency_sharing_inspection' => [
          'tool' => 'inspect_storyline_sharing',
          'instructions' => 'For a shared-object question, list draft candidates then compare the relevant drafts. Explain results in plain language as direct references only: they do not prove ownership, include indirect site contents, select published versions, or create a dependency.',
        ],
        'dependency_quest_inspection' => [
          'tool' => 'inspect_storyline_quest_references',
          'record_source_tool' => 'record_storyline_quest_source',
          'instructions' => 'For quest-related dependency questions, inspect current quest references and explain them in plain language. They are unresolved, not ownership or version pins; ambiguous targets, locations and placeholders must not be guessed. Only when explicitly asked to record an owned task source, use the inspected version and observed source hash with record_storyline_quest_source. Recording history does not publish objects, establish provenance or create a dependency. Draft publication can change quest sources.',
        ],
        'warning_resolution' => [
          'refresh_tool' => 'get_storyline_draft_status',
          'room_validation_tool' => 'revalidate_child_rooms',
          'site_validation_tool' => 'revalidate_child_dungeons',
          'room_image_tool' => 'generate_storyline_room_image',
          'inspect_warning_tool' => 'inspect_storyline_warnings',
          'warning_decision_tool' => 'decide_storyline_warning',
          'institution_background_tool' => 'mark_storyline_institutions_background',
          'review_url' => $status['warning_review_url'] ?? NULL,
          'instructions' => 'Refresh status to inspect current child-object findings. For a missing room image, generate only when the author explicitly requests an image, using the linked room ID and current revision. Explain other findings and use their owning editor or draft tools. Never invent social ties for creatures. When the author says institutions are background worldbuilding or do not affect the story, storyline flow or plot, call mark_storyline_institutions_background instead of replying without a change; omit institution_ids to mark every institution still prompting for a story-flow tie. That clears the "How does this institution affect the story?" creative prompts without touching the narrative. The Review warnings link allows the author to accept or reopen individual current warnings. For a chat request, interpret the author’s answer against the warning decision the agent actually offered, then inspect the warning ID before deciding it; do not depend on one keyword or phrase. Acceptance does not fix a finding or waive errors. Institution seat and leader reference findings are non-blocking warnings that can be accepted or deferred; accepting one through decide_storyline_warning also records the matching deferrable check, and either acceptance or deferral removes it from open warnings and satisfies its checklist row. Scene, task, objective and district validation errors cannot be accepted as warnings and must move to their owning repair route or be explained plainly. When a finding reports that an objective, task or scene has no location target or references a missing district, room, actor or item, analyze what is missing and use the matching troubleshooting packet: cite its evidence lists (available_districts, available_rooms, available_actors, available_items, available_scenes, available_institutions) and suggested_values. First apply any deterministic repair in troubleshooting.suggested_operations with the normal draft tools; it requires no creative decision. Only when no deterministic repair exists, ask one plain-language question that names the missing kind and offers concrete grounded options: an existing item from evidence, creating a new district, room, actor or item, or marking the task non-spatial when the objective is intentionally global. Never guess an ID and never say to ask the GM to fix it. When publication or validation reports linked_quest_pin_unavailable or a missing pinned canonical quest version, explain it in plain language: a quest linked from the storyline is not tied to an available published version. For a task in the current draft, save and revalidate so the draft-owned quest link is rebuilt to the current task quest, then publish; for an external linked quest, update the pin to an available published version or republish that quest only when authorized. Do not invent a quest or version, and do not treat this as a creative decision.',
        ],
        'optional_progress_checks' => [
          'path' => '/process_flow/narrative_architecture/deferred_checks',
          'allowed_check_ids' => $deferrable,
          'open_optional_checks' => $optional_open,
          'instructions' => 'When discussing progression completion, explain that the author can either add missing optional elements or defer those that do not fit a simple story. They can ask the GM to defer specified elements or use Step 2, Defer optional story scaffolding, and save. Deferral excludes checks from the progress denominator without marking content authored; it is reversible and does not waive validation. On an explicit request to defer or restore optional progression elements, use the normal revision-safe draft operations to set this array, preserving other selections. The allowed check IDs cover conflict, branching decision, six beats, four adventure requirements, and institution seat and leader reference warnings. Deferring an institution reference check marks its warning as satisfied for progress without editing the institution. An explicit request to defer all optional story scaffolding may select all of them. Never defer scenes, tasks, objectives, errors, or warnings other than the institution seat and leader reference checks.',
        ],
        'bounded_work' => [
          'plan_tool' => 'plan_storyline_work',
          'apply_tool' => 'apply_storyline_work',
          'max_operations_per_batch' => StorylineGmWorkService::MAX_OPERATIONS,
          'max_patch_bytes' => StorylineGmWorkService::MAX_PATCH_BYTES,
          // Work the draft has moved past is closed first; what remains is current.
          'closed_work' => $this->work->closeSupersededWork($context->draftId),
          'active_work' => $this->work->activeWork($context->draftId),
          'instructions' => 'Large or multi-scene edits start with short work-unit instructions, not a complete operation payload. The client automatically continues checkpointed batches. Resume active_work before planning the same edits again. If the draft revision has advanced since work was planned, continue against the current draft; stale revisions are accepted and completed edits remain saved. Plan work units only for findings whose route is draft_operation; the route on a finding overrides the route on its stage. dungeon_editor findings need a district built or a reusable room placed in it: use route_to_editor to send the author to the District Editor on that district, never work units, remediation or new draft rows. That restriction is only for dungeon_editor findings: placement findings such as storyline_objective_placement_invalid and scene_location_missing have route draft_operation. Repair those with draft operations (or work units when multi-scene or large), preferring a deterministic suggested_operations repair already in troubleshooting. When the missing location, district, room, actor or item must be created or chosen, ask the author one question with grounded existing options, a new-entity option, and a non-spatial option when allowed. Never ask the author to divide the technical workload.',
        ],
        'next_step_contract' => [
          'maximum_items' => 1,
          'maximum_active_questions' => 1,
          'maximum_operations_per_checkpoint' => StorylineGmWorkService::MAX_OPERATIONS,
          'maximum_checkpoints_per_plan' => StorylineGmWorkService::MAX_STEPS,
          'one_creative_decision_or_bounded_action' => TRUE,
          'technical_batching_is_agent_owned' => TRUE,
          'completed_work_must_not_be_reproposed' => TRUE,
        ],
        'updates_apply_immediately' => TRUE,
        'revision_conflicts_are_rejected' => FALSE,
        'vague_creation_option_count' => 3,
        'draft_local_ids_may_be_derived' => TRUE,
        'optional_bindings_never_block_requested_work' => TRUE,
        'mutation_requests_must_use_plan_apply' => TRUE,
        'collection_contracts' => StorylineAuthoringDraftService::collectionAuthoringContract(),
        'identity_contract' => StorylineAuthoringDraftService::identityAuthoringContract(),
        'branching_contract' => StorylineAuthoringDraftService::branchAuthoringContract(),
        'site_topology_contract' => CanonicalSiteTopologyContract::describe(),
        'room_site_binding_plan' => $context->drafts->planRoomDungeonBindings($context->draftId),
        'linked_quest_reference_repairs' => $quest_repairs['repairs'],
        'linked_quest_reference_blockers' => $quest_repairs['blocked'],
        'finalization' => [
          'review_tool' => 'check_storyline_creation_readiness',
          'signoff_tool' => 'publish_storyline_draft',
          'review_is_current_canonical_validation' => TRUE,
          'manual_review_flag_required' => FALSE,
          'final_signoff_is_publication_receipt' => TRUE,
          'publication_receipt' => $draft['publication_receipt'] ?? NULL,
          'instructions' => 'Review runs canonical validation. There is no separate review-completed checkbox or signoff document to invent. An explicit "Review and create" or final-signoff command publishes the current revision through publish_storyline_draft and stores its native publication receipt. That receipt covers the storyline template, not an attested complete set of frozen linked objects. The completion percentage measures authoring, not full object publication or safe dependency reuse. Explain this distinction in plain language when asked. Never substitute another review or change story content for that command.',
        ],
      ],
      'validation_summary' => [
        'valid' => (bool) ($validation['valid'] ?? FALSE),
        'error_count' => count((array) ($validation['errors'] ?? [])),
        'warning_count' => count((array) ($validation['warnings'] ?? [])),
        'errors' => array_values((array) ($validation['errors'] ?? [])),
        'warnings' => array_values((array) ($validation['warnings'] ?? [])),
        'pending_publication' => array_values((array) ($validation['pending_publication'] ?? [])),
        'stages' => array_values(array_filter((array) ($validation['stages'] ?? []), 'is_array')),
      ],
      'narrative_analysis' => is_array($validation['analysis'] ?? NULL) ? $validation['analysis'] : [],
      'authority_boundary' => self::AUTHORITY_BOUNDARY,
      'assistant' => [
        'natural_language_available' => $this->intentParser->isAvailable(),
        'natural_language_may_mutate' => TRUE,
        'must_complete_requested_work' => TRUE,
        'must_return_next_steps' => TRUE,
        'vague_object_creation_requires_options' => 3,
        'detailed_object_requests_execute_immediately' => TRUE,
      ],
      'tools' => $this->registry->manifest(),
    ];
  }

}
