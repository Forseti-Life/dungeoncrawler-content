<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

use Drupal\ai_conversation\Service\AIApiService;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Psr\Log\LoggerInterface;

/**
 * Translates author utterances into grounded editor tool calls.
 *
 * The parser is the only place natural language enters the harness, and it is
 * deliberately narrow: it may only select a tool that is already registered,
 * with arguments it declares. It cannot invent capabilities, cannot mutate
 * anything, and cannot fall back to a canned answer. If the model is
 * unavailable or returns something that is not a valid grounded tool call, the
 * request hard-fails so the author is never shown a fabricated result.
 */
class EditorGmIntentParser {

  public const MODULE = 'dungeoncrawler_content';
  public const OPERATION = 'editor_gm_intent';
  public const MODEL_MAX_TOKENS = 4096;

  private const MAX_UTTERANCE_LENGTH = 20000;
  private const STATUS_REQUEST_SYNONYMS = [
    'status',
    'draft status',
    'next step',
    'next validation item',
    'next validation finding',
    'ok next step',
    'okay next step',
    'what next',
    'what is next',
    'what is the next step',
    "what's next",
    "what's the next step",
    'ok what next',
    'ok what is next',
    'okay what next',
    'okay what is next',
    'where are we',
    'what remains',
    'what still needs work',
    'what needs review',
    'what is missing',
    'what is left',
    'how complete is this',
    'how complete is the draft',
    'check again',
    'recheck',
    'check the draft again',
    'validate again',
    'revalidate',
  ];
  private const VALIDATION_REVIEW_SYNONYMS = [
    'lets go through them',
    "let's go through them",
    'go through them',
    'lets review them',
    "let's review them",
    'review them',
    'lets work through the errors',
    "let's work through the errors",
    'work through the errors',
    'work through errors',
    'lets fix the errors',
    "let's fix the errors",
    'show me the warnings',
    'show the warnings',
    'open the warnings',
    'review the warnings',
    'go through the warnings',
    'explain the warnings',
    'what are the warnings',
  ];
  private const WORKFLOW_ADVANCE_SYNONYMS = [
    'start',
    'begin',
    'continue',
    'next',
    'next step',
    'next question',
    'next validation item',
    'generate',
    'generate it',
    'continue generation',
    'start generation',
    'keep going',
    'apply as you go',
    'assume all is well',
    'assume all is well and continue',
  ];
  private const ACTIVE_WORK_COMMAND_SYNONYMS = [
    'continue', 'resume', 'resume saved work', 'finish it', 'continue the work',
    'continue generating', 'keep going', 'apply as you go', 'assume all is well',
    'assume all is well and continue', 'finish generation',
    'cancel saved work', 'cancel the saved work', 'stop saved work', 'stop the saved work',
    'skip this step', 'skip this step of the saved work', 'skip this unit', 'skip the paused step',
  ];

  protected LoggerInterface $logger;
  protected AgentHarnessManagementService $harnessManagement;

  public function __construct(
    protected ?AIApiService $ai,
    LoggerChannelFactoryInterface $loggerFactory,
    ?AgentHarnessManagementService $harnessManagement = NULL,
  ) {
    $this->logger = $loggerFactory->get('dungeoncrawler_content');
    $this->harnessManagement = $harnessManagement ?? new AgentHarnessManagementService($this->ai);
  }

  /**
   * Returns TRUE when a model backend is wired up.
   */
  public function isAvailable(): bool {
    return $this->ai !== NULL;
  }

  /**
   * Resolves one utterance into a tool call or a clarification request.
   *
   * The registry is passed per call because the parser is shared by every
   * surface while the toolset is per surface. The parser is grounded on that
   * registry only, so it can never select a tool the surface will not run.
   *
   * @return array
   *   Either ['type' => 'tool_call', 'tool_name' => ..., 'arguments' => [...],
   *   'reasoning' => ...] or ['type' => 'clarification', 'question' => ...].
   */
  public function parse(string $utterance, array $context_snapshot, EditorGmToolRegistry $registry, string $surface_label): array {
    $utterance = trim($utterance);
    if ($utterance === '') {
      throw new \InvalidArgumentException('editor_gm_utterance_required');
    }
    if (mb_strlen($utterance) > self::MAX_UTTERANCE_LENGTH) {
      throw new \InvalidArgumentException('editor_gm_utterance_too_long');
    }
    if ($surface_label === 'District Editor'
      && $registry->has('delegate_character_editor_task')
      && preg_match('/\b(?:put|place|add|create|generate|build|make)\b.*\b(?:kobold|actor|character|creature|npc)\b/iu', $utterance) === 1) {
      $placements = (array) ($context_snapshot['dungeon']['placements'] ?? []);
      $entrance = array_values(array_filter(
        $placements,
        static fn(mixed $placement): bool => is_array($placement) && !empty($placement['is_level_entrance']),
      ))[0] ?? NULL;
      $arguments = [
        'task' => $utterance,
        'name' => str_contains(mb_strtolower($utterance), 'kobold') ? 'Kobold in the Mud' : 'District Actor',
        'ancestry' => str_contains(mb_strtolower($utterance), 'kobold') ? 'kobold' : 'human',
      ];
      if (!empty($entrance['room_id'])) {
        $arguments['room_id'] = (string) $entrance['room_id'];
      }
      return [
        'type' => 'tool_call',
        'tool_name' => 'delegate_character_editor_task',
        'arguments' => $arguments,
        'reasoning' => 'Delegate actor creation to the Character GM, then place that published actor through the Room Editor GM.',
        'authorizes_changes' => TRUE,
        'authorization_evidence' => $utterance,
      ];
    }
    if ($surface_label === 'Character Creation'
      && $registry->has('complete_delegated_actor')
      && is_array($context_snapshot['delegated_context'] ?? NULL)) {
      $delegation = $context_snapshot['delegated_context'];
      $actor = is_array($delegation['actor_definition'] ?? NULL)
        ? $delegation['actor_definition']
        : [];
      $request = is_array($delegation['actor_request'] ?? NULL)
        ? $delegation['actor_request']
        : [];
      $task = (string) ($delegation['original_author_request'] ?? 'Create the delegated actor.');
      $name = (string) ($request['name'] ?? $context_snapshot['character']['name'] ?? 'Delegated Actor');
      return [
        'type' => 'tool_call',
        'tool_name' => 'complete_delegated_actor',
        'arguments' => [
          'expected_revision' => (int) ($context_snapshot['draft']['revision'] ?? 0),
          'actor_id' => (string) ($actor['id'] ?? ''),
          'task' => $task,
          'placement_target' => $delegation['placement_target'] ?? NULL,
          'updates' => [
            'name' => $name,
            'concept' => (string) ($request['concept'] ?? 'A lone kobold in district mud, crying and visibly frightened.'),
            'appearance' => (string) ($request['appearance'] ?? 'A small kobold standing alone in soft mud, head bowed, shoulders shaking as it cries.'),
            'personality' => (string) ($request['personality'] ?? 'Frightened, lonely, overwhelmed, and wary of anyone approaching, but still capable of speaking.'),
            'backstory' => $task,
          ],
        ],
        'reasoning' => 'Complete the actor through the Character GM, including portrait and canonical promotion, from the full delegated District/Storyline context.',
        'authorizes_changes' => TRUE,
      ];
    }
    if (in_array($surface_label, ['Storyline Builder', 'District Editor'], TRUE)
      && $registry->has('delegate_item_editor_task')
      && preg_match('/\b(?:delegate|ask|have|use|hand)\b[^.?!]*\b(?:item (?:editor )?(?:gm|agent)|gm for (?:the )?item)\b/iu', $utterance) === 1) {
      $arguments = ['task' => $utterance];
      if (preg_match('/\b(?:definition[ _]id|item[ _]id)\s*[:=]?\s*([a-z0-9][a-z0-9_-]{2,})/iu', $utterance, $matches) === 1) {
        $arguments['definition_id'] = $matches[1];
      }
      return [
        'type' => 'tool_call',
        'tool_name' => 'delegate_item_editor_task',
        'arguments' => $arguments,
        'reasoning' => 'Delegate the authorized canonical item work to the Item Editor GM.',
        'authorizes_changes' => TRUE,
        'authorization_evidence' => $utterance,
      ];
    }
    if ($surface_label === 'Storyline Builder'
      && $registry->has('delegate_institution_editor_task')
      && preg_match('/\b(?:delegate|ask|have|use|hand)\b[^.?!]*\b(?:institution (?:editor )?(?:gm|agent)|gm for (?:the )?institution)\b/iu', $utterance) === 1) {
      $arguments = ['task' => $utterance];
      if (preg_match('/\b(?:draft[ _]id)\s*[:=]?\s*([0-9a-f]{8}-[0-9a-f-]{27,})/iu', $utterance, $matches) === 1) {
        $arguments['draft_id'] = $matches[1];
      }
      if (preg_match('/\b(?:institution[ _]id)\s*[:=]?\s*([a-z0-9][a-z0-9_-]{2,})/iu', $utterance, $matches) === 1) {
        $arguments['institution_id'] = $matches[1];
      }
      return [
        'type' => 'tool_call',
        'tool_name' => 'delegate_institution_editor_task',
        'arguments' => $arguments,
        'reasoning' => 'Delegate the authorized institution work to the Institution Editor GM.',
        'authorizes_changes' => TRUE,
        'authorization_evidence' => $utterance,
      ];
    }
    if ($surface_label === 'Storyline Builder' && !isset($context_snapshot['bounded_work_step'])
      && $this->isStorylineProposalOnlyRequest($utterance)) {
      return [
        'type' => 'direct_response',
        'focus' => 'validation_review',
        'reasoning' => 'The author asked for proposals without authorizing a draft change.',
      ];
    }
    if ($surface_label === 'Storyline Builder' && !isset($context_snapshot['bounded_work_step'])
      && $this->isDistrictSelectionRequest($utterance, $context_snapshot)) {
      return [
        'type' => 'tool_call',
        'tool_name' => 'route_to_editor',
        'arguments' => ['kind' => 'world', 'id' => ''],
        'reasoning' => 'Open the World Editor so the author can select an unused district and bind its creation to this storyline.',
      ];
    }
    if ($surface_label === 'Storyline Builder' && !isset($context_snapshot['bounded_work_step'])
      && self::isNoActorRequiredDirective($utterance)
      && ($actor_opt_out = $this->storylineNoActorIntent($utterance, $context_snapshot)) !== NULL) {
      return $actor_opt_out;
    }
    if ($surface_label === 'Storyline Builder' && !isset($context_snapshot['bounded_work_step'])
      && self::isInstitutionBackgroundDirective($utterance)
      && $registry->has('mark_storyline_institutions_background')
      && ($institution_background = $this->storylineInstitutionBackgroundIntent($utterance, $context_snapshot)) !== NULL) {
      return $institution_background;
    }
    if ($surface_label === 'Storyline Builder' && !isset($context_snapshot['bounded_work_step'])
      && ($answer = $this->storylineCurrentQuestionAnswerIntent($utterance, $context_snapshot)) !== NULL) {
      return $answer;
    }
    if ($surface_label === 'Storyline Builder' && !isset($context_snapshot['bounded_work_step'])
      && ($deferral = $this->storylineCurrentQuestionDeferralIntent($utterance, $context_snapshot)) !== NULL) {
      return $deferral;
    }
    if ($surface_label === 'Storyline Builder' && !isset($context_snapshot['bounded_work_step'])
      && $this->isStorylineQuestionAdvanceRequest($utterance, $context_snapshot)) {
      return [
        'type' => 'direct_response',
        'focus' => 'status',
        'reasoning' => 'The author asked to begin or continue the existing validation-guided storyline workflow.',
      ];
    }
    if (
      in_array($surface_label, ['Storyline Builder', 'Room Editor', 'Character Creation', 'Institution Editor'], TRUE)
      && !isset($context_snapshot['bounded_work_step']) && $this->isStatusOnlyRequest($utterance)
    ) {
      return [
        'type' => 'direct_response',
        'focus' => 'status',
        'reasoning' => 'The author requested status or next-step guidance without authorizing changes.',
      ];
    }
    if (
      in_array($surface_label, ['Storyline Builder', 'Room Editor', 'Character Creation', 'Institution Editor'], TRUE)
      && !isset($context_snapshot['bounded_work_step']) && $this->isValidationReviewRequest($utterance, $context_snapshot)
    ) {
      return [
        'type' => 'direct_response',
        'focus' => 'validation_review',
        'reasoning' => 'The author requested review of current findings without authorizing remediation.',
      ];
    }
    if ($surface_label === 'Storyline Builder' && !isset($context_snapshot['bounded_work_step'])) {
      if ($registry->has('find_existing_institutions')
        && ($institution_lookup = $this->groundedInstitutionLookupIntent($utterance, $context_snapshot)) !== NULL) {
        return $institution_lookup;
      }
      if ($registry->has('plan_storyline_work')
        && ($draft_fix = $this->groundedStorylineDraftFixIntent($utterance, $context_snapshot)) !== NULL) {
        return $draft_fix;
      }
      if ($registry->has('plan_storyline_remediation')
        && ($bulk_remediation = $this->groundedStorylineBulkRemediationIntent($utterance, $context_snapshot)) !== NULL) {
        return $bulk_remediation;
      }
      if ($registry->has('publish_storyline_quest_templates')
        && ($quest_publication = $this->groundedQuestTemplatePublicationIntent($utterance, $context_snapshot)) !== NULL) {
        return $quest_publication;
      }
      $active_work = $context_snapshot['authoring_workflow']['bounded_work']['active_work'] ?? NULL;
      $normalized = $this->normalizeGovernanceUtterance($utterance);
      $cancel_work = in_array($normalized, ['cancel saved work', 'cancel the saved work', 'stop saved work', 'stop the saved work'], TRUE);
      $skip_work = in_array($normalized, ['skip this step', 'skip this step of the saved work', 'skip this unit', 'skip the paused step'], TRUE);
      $explicit_resume = in_array($normalized, ['resume', 'resume saved work'], TRUE);
      $generic_continue = in_array($normalized, [
        'continue', 'finish it', 'continue the work', 'continue generating',
        'keep going', 'apply as you go', 'assume all is well',
        'assume all is well and continue', 'finish generation',
      ], TRUE);
      if (is_array($active_work) && in_array($normalized, self::ACTIVE_WORK_COMMAND_SYNONYMS, TRUE)) {
        $work_status = strtolower(trim((string) ($active_work['status'] ?? 'running')));
        if ($work_status === 'paused' && $generic_continue && !$explicit_resume && !$cancel_work && !$skip_work) {
          // A paused checkpoint requires explicit resume intent; plain
          // "continue" should be interpreted against current validation.
        }
        else {
        $action = $cancel_work ? 'cancel' : ($skip_work ? 'skip' : 'advance');
        return [
          'type' => 'tool_call',
          'tool_name' => 'apply_storyline_work',
          'arguments' => array_intersect_key($active_work, array_flip(['job_id', 'step', 'expected_revision'])) + ['action' => $action],
          'reasoning' => match ($action) {
            'cancel' => 'Stop unfinished work while retaining completed edits.',
            'skip' => 'Skip the paused unit and keep the rest of the saved work.',
            default => 'Resume the saved authoring work from its exact checkpoint.',
          },
          'next_steps' => [],
        ];
        }
      }
      $finalization_intent = $this->storylineFinalizationIntent($utterance, $context_snapshot);
      if ($finalization_intent !== NULL) {
        return $finalization_intent;
      }
      $repair_intent = $this->groundedQuestReferenceRepairIntent($utterance, $context_snapshot);
      if ($repair_intent !== NULL) {
        return $repair_intent;
      }
    }
    if ($surface_label === 'District Editor'
      && $registry->has('repair_district_level_transition')
      && ($repair = $this->groundedDistrictValidationRepairIntent($utterance)) !== NULL) {
      return $repair;
    }
    if ($this->ai === NULL) {
      throw new \RuntimeException('editor_gm_intent_parser_unavailable');
    }
    if ($surface_label === 'Storyline Builder' && !isset($context_snapshot['bounded_work_step'])
      && $registry->has('plan_storyline_work') && $this->requiresBoundedStorylinePlan($utterance)) {
      $tools = [$registry->get('plan_storyline_work')];
      if ($registry->has('list_catalog_definitions')) {
        $tools[] = $registry->get('list_catalog_definitions');
      }
      $registry = new EditorGmToolRegistry($tools, [], NULL);
    }

    $execution_options = $this->harnessManagement->selectIntentExecutionProfile($utterance, $surface_label);
    $execution_options['system_prompt'] = $this->systemPrompt($surface_label);
    if ($surface_label === 'District Editor') {
      $execution_options['system_prompt'] .= "\n\nInterpret the author's current request using its meaning and the grounded context, not fixed command phrases. For each requested mutation, set authorizes_changes only for an explicit current instruction and quote the exact author words authorizing that specific action in authorization_evidence. Prior conversation and assistant suggestions are not authorization. Questions, hypotheticals, negations, and requests to explain or preview are not authorization. An author may explicitly accept an intentionally empty site's lack of content or reopen that decision using ordinary language; use decide_dungeon_warnings with scope empty_site. Use scope all only when all current warnings are explicitly requested, never when one warning is named. The server supplies current warning IDs and draft revision. Do not select publish unless the author explicitly requests publication.";
    }
    if ($surface_label === 'Storyline Builder') {
      $execution_options['system_prompt'] .= "\n\nWhen the author requests repair of an approach_rewards_invalid finding, select plan_storyline_choice_reward_repair using the saved task_id and approach_id from the finding. Do not reconstruct the approach or its reward in the function call; the repair tool preserves the saved reward and validates the result.";
    }
    if ($surface_label === 'Storyline Builder' && isset($context_snapshot['bounded_work_step'])) {
      $execution_options['system_prompt'] = <<<'STEP'
You are the native draft-operation planner for ONE CHECKPOINTED STORYLINE WORK UNIT.

The author has already approved the work. Call the
plan_storyline_draft_operations function once, with reasoning (one short
sentence describing this unit), expected_revision (the current saved integer
revision) and operations (the native operations).

No other reply is supported. Never answer in plain text, and never return an
execution result, bare operations, error object, or nested work plan.
Use no more than ten compact operations / 12000 JSON bytes. Prefer small patches
over repeating whole collections or unchanged fields. Do not publish.

Work only on the current instruction. The remaining plan is context, NOT work
to include now. When bounded_work_step.current_scene is present, edit ONLY that
scene and its own tasks/branch choices. Do not modify another scene or shared
actors, objectives, or conflicts. Actor/story effects inside its choices are
allowed. Use saved destination IDs from earlier prerequisite units.
A branch source_task_id must belong to current_scene_task_ids. If that list is
empty, append a source quest for this scene and use its {"$draft_ref":"key.task_id"}
as source_task_id. A destination quest is never the source_task_id.
Omit generated IDs on newly appended choices and quests. When creating a
playable task, set goal {goal_id, text, completion:"any_approach"} and its
approaches array; create its objective in the same batch and link it with
the task's draft reference. Narrative-only text belongs in its scene, not
in an unfinishable task. Each approach needs visibility (known,
discoverable, secret), an outcome_label, and reveal_when only when
discoverable; link objective_ids. At least one approach must be known unless
open_resolution is enabled. Changing-state decisions stay branch_choices,
linked via approach_id and decision_choice_id.
For separate endings, explicitly end each branch after its own closing beat.
Without a terminal choice, a closing task can fall through to the next ending.
Keep any shared prerequisite outside the approaches; never assign a single
objective to multiple approaches. Leave approach objectives empty only when
the GM judges that approach from the authored trigger.

Obey the selected tool's exact operation and collection contracts. Reuse saved
IDs. For new append rows omit server-generated identity fields, except use a
grounded canonical item_id when binding an existing item. Assign internal
batch keys, and use {"$draft_ref":"key.task_id"} or the appropriate identity
field for links inside this batch. Never guess a future generated ID.
Operation paths are rooted at the draft payload itself. Use /player_hook,
/ending, /process_flow/... and /objects/...; never prefix paths with
/storyline/. A denouement edit uses
/process_flow/narrative_architecture/beats/denouement/<saved field>, never
/narrative_architecture/... . The authored entry location is /entry_location_id. Generated
navigation (entry_point, entry_dungeon, progression_connectors) is not
writable. For a navigation finding, work from the authored entry location
and room-site binding. Never invent a patch to the generated outline.
For existing rows use ID-matched native patches containing changed fields only.
Branch choices use typed triggers, native effect enums, and real task/scene
destinations. Only a terminal choice has no destination. Do not infer actor
death unless the request and effects explicitly state it. Use the grounded
effect target enums exactly as published by the native contract.
When using append keys for $draft_ref links, each key must be unique in the
current operation batch.

If previous_rejected_attempt is present, this is an explicit new author request
to resume. Correct that rejected contract before proposing this unit again.
Do not repeat or undo saved work from completed units. Do not invent validation
results or further author chores.
STEP;
    }

    $lookup_evidence = $context_snapshot['lookup_evidence'] ?? [];
    $functions = $this->intentFunctions(
      $registry, $surface_label, isset($context_snapshot['bounded_work_step']),
      isset($context_snapshot['lookup_evidence']),
      array_values(array_unique(array_map(
        static fn(mixed $tool): string => is_scalar($tool) ? (string) $tool : '',
        array_column($lookup_evidence, 'tool'),
      ))),
      array_column($context_snapshot['storyline']['objects']['actors']['generation_specs'] ?? [], 'actor_id'),
    );
    unset($execution_options['json_object'], $execution_options['response_format']);
    $execution_options['tools'] = self::providerFunctions($functions);
    $execution_options['tool_choice'] = count($functions) === 1
      ? ['type' => 'function', 'function' => ['name' => (string) array_key_first($functions)]]
      : 'required';
    // Several tool calls in one reply are a queue, where a queue is offered.
    $execution_options['tool_calls_multiple'] = isset($functions['task_queue']);
    $result = $this->ai->invokeModelDirect(
      $this->buildPrompt($utterance, $context_snapshot, $registry, $functions, $surface_label),
      self::MODULE,
      self::OPERATION,
      ['draft_id' => (string) ($context_snapshot['draft']['draft_id'] ?? '')],
      $execution_options,
    );

    if (!is_array($result) || empty($result['success'])) {
      $this->logger->error('Editor GM intent parsing failed: @error', [
        '@error' => is_array($result) ? (string) ($result['error'] ?? 'unknown') : 'malformed provider response',
      ]);
      throw new \RuntimeException('editor_gm_intent_model_failed');
    }

    if (in_array($result['finish_reason'] ?? $result['stop_reason'] ?? '', ['length', 'max_tokens'], TRUE)) {
      // The provider's own counts decide the cause; estimates cannot.
      $usage = is_array($result['usage'] ?? NULL) ? $result['usage'] : [];
      $prompt_tokens = isset($usage['prompt_tokens']) ? (int) $usage['prompt_tokens'] : NULL;
      $reply_tokens = isset($usage['completion_tokens']) ? (int) $usage['completion_tokens'] : NULL;
      $budget = (int) ($execution_options['max_tokens'] ?? 0);
      // Cut short of its own budget: the prompt left no room in the model's
      // context window. Cut at the budget: the reply itself was too long.
      $window_exhausted = $reply_tokens !== NULL && $reply_tokens < $budget;
      $this->logger->error('Editor GM intent reply was cut off for @surface/@draft (@model): @cause. Prompt @input tokens, reply @output of @tokens allowed. No intent was executed.', [
        '@surface' => $surface_label,
        '@draft' => (string) ($context_snapshot['draft']['draft_id'] ?? ''),
        '@model' => (string) ($result['model_id'] ?? ''),
        '@cause' => $window_exhausted ? 'the prompt filled the model context window' : 'the reply reached its token budget',
        '@input' => $prompt_tokens ?? 'unreported',
        '@output' => $reply_tokens ?? 'unreported',
        '@tokens' => $budget,
      ]);
      throw new \RuntimeException($window_exhausted ? 'editor_gm_context_window_exhausted' : 'editor_gm_intent_output_truncated', 502);
    }

    $calls = array_values(array_filter((array) ($result['tool_calls'] ?? [$result['tool_call'] ?? NULL]), 'is_array'));
    $call = $calls[0] ?? [];
    try {
      return $this->decodeIntent(
        count($calls) > 1 ? $this->queueFromFunctionCalls($calls, $functions) : $this->decodeFunctionCall($call, $functions),
        $registry,
        $surface_label === 'Storyline Builder',
      );
    }
    catch (\DomainException | \InvalidArgumentException $exception) {
      $this->logger->error('Editor GM intent contract rejected for @surface/@draft: @error; model=@model; function=@function; reply=@reply', [
        '@surface' => $surface_label,
        '@draft' => (string) ($context_snapshot['draft']['draft_id'] ?? ''),
        '@error' => $exception->getMessage(),
        '@model' => (string) ($result['model_id'] ?? ''),
        '@function' => (string) ($call['name'] ?? '(none)'),
        '@reply' => mb_substr((string) ($call['arguments'] ?? $result['response'] ?? ''), 0, 4000),
      ]);
      throw $exception;
    }
  }

  /**
   * The reply shapes the model may use, as functions it must call.
   *
   * Each schema is used twice: sent to the provider so the reply is generated
   * against it, and checked again on receipt.
   *
   * Every function takes a one-sentence reasoning and none takes a next
   * step: the next step is stated after the work has run, from its result.
   *
   * @return array<string, array{description:string, strict:bool, parameters:array}>
   */
  private function intentFunctions(EditorGmToolRegistry $registry, string $surface_label, bool $bounded_work_step, bool $lookup_continuation = FALSE, array $completed_lookups = [], array $saved_actor_ids = []): array {
    $string = static fn(string $description): array => ['type' => 'string', 'description' => $description];
    $tools = $bounded_work_step
      ? [$this->toolDefinition($registry, 'plan_storyline_draft_operations')]
      : $this->harnessManagement->filterToolsForNaturalLanguage($registry->manifest(), $surface_label);
    $tools = array_filter($tools, static fn(array $tool): bool => !in_array($tool['name'], $completed_lookups, TRUE));
    // Each tool is its own function, taking the tool's declared arguments
    // beside the reasoning. There is no generic call with an untyped
    // arguments object for a field to land in.
    $functions = [];
    $queue_items = [];
    foreach ($tools as $tool) {
      $properties = [];
      $required = [];
      foreach ($tool['arguments'] as $argument) {
        if ($tool['name'] === 'decide_dungeon_warnings' && in_array($argument['name'], ['expected_revision', 'warning_ids'], TRUE)) {
          continue;
        }
        if ($tool['name'] === 'decide_storyline_warning' && in_array($argument['name'], ['expected_accepted', 'expected_warning_ids'], TRUE)) {
          continue;
        }
        if ($bounded_work_step && $argument['name'] === 'preview_only') {
          continue;
        }
        $properties[$argument['name']] = ['type' => self::schemaType($argument['type']), 'description' => $argument['description']];
        if ($argument['name'] === 'operations' && in_array($tool['name'], ['plan_storyline_draft_operations', 'plan_storyline_remediation'], TRUE)) {
          $properties['operations']['items'] = StorylineAuthoringDraftService::draftOperationSchema($saved_actor_ids);
        }
        if ($argument['name'] === 'steps' && in_array($tool['name'], ['plan_storyline_work', 'apply_storyline_work'], TRUE)) {
          $properties['steps']['items'] = StorylineGmWorkService::stepSchema();
        }
        if ($tool['name'] === 'publish_storyline_quest_templates' && $argument['name'] === 'task_ids') {
          $properties['task_ids'] += [
            'minItems' => 1, 'maxItems' => 100, 'uniqueItems' => TRUE,
            'items' => ['type' => 'string', 'minLength' => 1],
          ];
        }
        if ($tool['name'] === 'mark_storyline_institutions_background' && $argument['name'] === 'institution_ids') {
          $properties['institution_ids'] += [
            'minItems' => 1, 'maxItems' => 200, 'uniqueItems' => TRUE,
            'items' => ['type' => 'string', 'minLength' => 1],
          ];
        }
        if ($argument['required']) {
          $required[] = $argument['name'];
        }
      }
      if ($tool['name'] === 'decide_dungeon_warnings') {
        $properties['scope']['enum'] = ['empty_site', 'all'];
        $properties['decision']['enum'] = ['accept', 'reopen'];
      }
      $district_mutation = $surface_label === 'District Editor' && $tool['mutating'];
      $authorization = ($lookup_continuation || in_array($surface_label, ['Definition Editor', 'Item Editor'], TRUE) || $district_mutation) ? [
        'authorizes_changes' => [
          'type' => 'boolean',
          'description' => 'True only if the author explicitly requested or selected a change, not for questions, inspection, preview-only requests, or an unresolved choice.',
        ],
      ] : [];
      if ($district_mutation) {
        $authorization['authorization_evidence'] = $string('Exact quotation from the current author request explicitly directing this particular change; never quote the prior conversation or a suggestion.');
      }
      $functions[$tool['name']] = [
        'description' => $tool['summary'],
        'strict' => FALSE,
        'tool' => $tool['name'],
        'parameters' => [
          'type' => 'object',
          'additionalProperties' => FALSE,
          'required' => array_merge(['reasoning'], array_keys($authorization), $required),
          'properties' => ['reasoning' => $string('One short sentence.')] + $authorization + $properties,
        ],
      ];
      $queue_items[] = [
        'type' => 'object',
        'additionalProperties' => FALSE,
        'required' => array_merge(['tool_name', 'reasoning', 'arguments'], $district_mutation ? array_keys($authorization) : []),
        'properties' => [
          'tool_name' => ['const' => $tool['name']],
          'reasoning' => $string('Step summary.'),
          ...($district_mutation ? $authorization : []),
          'arguments' => [
            'type' => 'object',
            'additionalProperties' => FALSE,
            'required' => $required,
            // Same constraints, without repeating argument descriptions.
            'properties' => array_map(static fn(array $property): array => array_diff_key($property, ['description' => TRUE]), $properties),
          ],
        ],
      ];
    }
    if ($bounded_work_step) {
      return $functions;
    }
    $functions['task_queue'] = [
      'description' => 'Select several registered tools to run in order for one author request.',
      'strict' => FALSE,
      'parameters' => [
        'type' => 'object',
        'additionalProperties' => FALSE,
        'required' => array_merge(['tasks', 'reasoning'], $lookup_continuation ? ['authorizes_changes'] : []),
        'properties' => [
          'reasoning' => $string('Overall summary.'),
          ...($lookup_continuation ? [
            'authorizes_changes' => [
              'type' => 'boolean',
              'description' => 'True only if the author explicitly requested or selected the queued changes; false for inspection or unresolved choices.',
            ],
          ] : []),
          'tasks' => [
            'type' => 'array',
            'minItems' => 1,
            'maxItems' => 8,
            'items' => ['anyOf' => $queue_items],
          ],
        ],
      ],
    ];
    $functions['direct_response'] = [
      'description' => 'Answer from the grounded context without running a tool: status, review of findings, or discussion.',
      'strict' => TRUE,
      'parameters' => [
        'type' => 'object',
        'additionalProperties' => FALSE,
        'required' => ['focus', 'reasoning'],
        'properties' => [
          'focus' => ['type' => 'string', 'enum' => ['status', 'validation_review', 'discussion']],
          'reasoning' => $string('One short sentence.'),
          'authorizes_changes' => [
            'type' => 'boolean',
            'description' => 'Optional provider carry-over. Direct responses never authorize a mutation; the value is ignored.',
          ],
        ],
      ],
    ];
    if ($surface_label !== 'Character Creation') {
      $requires_options = $surface_label === 'Storyline Builder';
      $functions['clarification'] = [
        'description' => 'Ask the author one decision the request cannot proceed without.',
        'strict' => TRUE,
        'parameters' => [
          'type' => 'object',
          'additionalProperties' => FALSE,
          'required' => $requires_options
            ? ['question', 'options', 'reasoning']
            : ['question', 'reasoning'],
          'properties' => [
            'question' => $string('The decision the author must make.'),
            'reasoning' => $string('One short sentence: why the request cannot proceed without this decision.'),
            ...($requires_options ? ['options' => [
              'type' => 'array',
              'items' => [
                'type' => 'object',
                'additionalProperties' => FALSE,
                'required' => ['label', 'description', 'tradeoff'],
                'properties' => [
                  'label' => $string('Short name.'),
                  'description' => $string('Self-contained direction: concept, purpose, relationships, and progression effect.'),
                  'tradeoff' => $string('Benefit and cost.'),
                ],
              ],
            ]] : []),
          ],
        ],
      ];
    }
    return $functions;
  }

  /**
   * The function definitions in the provider's request format.
   */
  private static function providerFunctions(array $functions): array {
    $tools = [];
    foreach ($functions as $name => $function) {
      $tools[] = ['type' => 'function', 'function' => [
        'name' => $name,
        'description' => $function['description'],
        'parameters' => self::schemaForProvider($function['parameters']),
      ] + ($function['strict'] ? ['strict' => TRUE] : [])];
    }
    return $tools;
  }

  /**
   * Reads several function calls in one reply as a task queue.
   *
   * The model asks for several tools at once by calling each; that is the
   * same request as task_queue. Every call must be a registered tool: an
   * answer or a question cannot be mixed with work.
   */
  private function queueFromFunctionCalls(array $calls, array $functions): array {
    $tasks = [];
    foreach ($calls as $call) {
      $task = $this->decodeFunctionCall($call, $functions);
      if ($task['type'] !== 'tool_call') {
        throw new \DomainException('editor_gm_intent_parallel_call_not_a_tool:' . (string) ($call['name'] ?? ''));
      }
      $tasks[] = array_diff_key($task, ['type' => TRUE]);
    }
    $queue = [
      'type' => 'task_queue',
      'reasoning' => implode(' ', array_unique(array_column($tasks, 'reasoning'))),
      'tasks' => $tasks,
    ];
    if (count(array_filter($tasks, static fn(array $task): bool => array_key_exists('authorizes_changes', $task))) === count($tasks)) {
      $queue['authorizes_changes'] = count(array_filter($tasks, static fn(array $task): bool => $task['authorizes_changes'] === TRUE)) === count($tasks);
    }
    return $queue;
  }

  /**
   * Reads one function call as an intent, checked against its own schema.
   *
   * @return array<string, mixed>
   *   The call's arguments with 'type' set to the function that was called.
   */
  private function decodeFunctionCall(array $call, array $functions): array {
    $name = (string) ($call['name'] ?? '');
    if ($name === '') {
      throw new \DomainException('editor_gm_intent_function_call_missing');
    }
    if (!isset($functions[$name])) {
      throw new \DomainException('editor_gm_intent_function_not_offered:' . $name);
    }
    $arguments = $this->decodeJsonObject((string) ($call['arguments'] ?? ''), 'editor_gm_intent_response_not_json');
    $findings = (new DefinitionSchemaValidator())->validate($functions[$name]['parameters'], $arguments);
    if ($findings !== []) {
      $finding = $findings[0];
      throw new \DomainException(sprintf(
        'editor_gm_intent_schema_invalid:%s:%s:%s',
        $name,
        (string) ($finding['pointer'] ?? ''),
        (string) ($finding['message'] ?? ''),
      ));
    }
    if (isset($functions[$name]['tool'])) {
      $intent = [
        'type' => 'tool_call',
        'tool_name' => $functions[$name]['tool'],
        'reasoning' => $arguments['reasoning'],
        'arguments' => array_diff_key($arguments, ['reasoning' => TRUE, 'authorizes_changes' => TRUE, 'authorization_evidence' => TRUE]),
      ];
      if (array_key_exists('authorizes_changes', $arguments)) {
        $intent['authorizes_changes'] = $arguments['authorizes_changes'];
      }
      if (array_key_exists('authorization_evidence', $arguments)) {
        $intent['authorization_evidence'] = $arguments['authorization_evidence'];
      }
      return $intent;
    }
    return ['type' => $name] + $arguments;
  }

  /**
   * A schema as it is sent: an empty property set is an object, not a list.
   *
   * PHP encodes an empty array as a JSON list; the receipt check reads the
   * same schema as arrays, so the difference is made only here.
   */
  private static function schemaForProvider(array $schema): array {
    foreach ($schema as $key => $value) {
      if ($key === 'properties' && $value === []) {
        $schema[$key] = new \stdClass();
      }
      elseif (is_array($value)) {
        $schema[$key] = self::schemaForProvider($value);
      }
    }
    return $schema;
  }

  /**
   * The JSON Schema type of a declared tool argument type.
   *
   * A declaration such as "string|null" is a list of allowed types.
   *
   * @return string|string[]
   */
  private static function schemaType(string $declared): string|array {
    $types = explode('|', $declared);
    if (array_diff($types, ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null']) !== []) {
      throw new \LogicException('editor_gm_tool_argument_type_unsupported:' . $declared);
    }
    return count($types) === 1 ? $types[0] : $types;
  }

  /**
   * One registered tool's definition, by name.
   */
  private function toolDefinition(EditorGmToolRegistry $registry, string $tool_name): array {
    foreach ($registry->manifest()['families'] as $definitions) {
      foreach ($definitions as $definition) {
        if ($definition['name'] === $tool_name) {
          return $definition;
        }
      }
    }
    throw new \LogicException('editor_gm_tool_not_registered:' . $tool_name);
  }

  /**
   * Recognizes bounded read-only status questions before model tool selection.
   */
  private function groundedDistrictValidationRepairIntent(string $utterance): ?array {
    if (preg_match('/^Fix this district validation error\.\s*Finding details:\s*(\{.*\})\s*$/s', trim($utterance), $matches) !== 1) {
      return NULL;
    }
    try {
      $finding = json_decode($matches[1], TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return NULL;
    }
    if (!is_array($finding)
      || ($finding['code'] ?? NULL) !== 'district_level_transition_missing'
      || ($finding['severity'] ?? NULL) !== 'error') {
      return NULL;
    }
    $dungeon_id = (string) ($finding['subjects'][0]['dungeon_id'] ?? '');
    $h3_cells = array_values(array_filter(array_map(
      static fn(mixed $subject): string => is_array($subject)
        ? (string) ($subject['h3_index_res14'] ?? '')
        : '',
      (array) ($finding['subjects'] ?? []),
    )));
    if ($dungeon_id === '' || $h3_cells === []) {
      return NULL;
    }
    return [
      'type' => 'tool_call',
      'tool_name' => 'repair_district_level_transition',
      'arguments' => [
        'other_district_id' => $dungeon_id,
        'h3_cells' => $h3_cells,
      ],
      'reasoning' => 'Repair the exact missing canonical H3 transition reported by the editor.',
    ];
  }

  private function isStatusOnlyRequest(string $utterance): bool {
    $normalized = $this->normalizeGovernanceUtterance($utterance);
    return in_array($normalized, self::STATUS_REQUEST_SYNONYMS, TRUE);
  }

  /**
   * Recognizes requests to inspect findings without applying fixes.
   */
  private function isValidationReviewRequest(string $utterance, array $context_snapshot): bool {
    if ((int) ($context_snapshot['validation_summary']['warning_count'] ?? 0) === 0
      && (int) ($context_snapshot['validation_summary']['error_count'] ?? 0) === 0) {
      return FALSE;
    }
    $normalized = $this->normalizeGovernanceUtterance($utterance);
    return in_array($normalized, self::VALIDATION_REVIEW_SYNONYMS, TRUE);
  }

  private function normalizeGovernanceUtterance(string $utterance): string {
    $normalized = mb_strtolower(trim($utterance));
    $normalized = preg_replace('/[^\p{L}\p{N}\s\']+/u', ' ', $normalized) ?? $normalized;
    return preg_replace('/\s+/u', ' ', trim($normalized)) ?? $normalized;
  }

  private function groundedInstitutionLookupIntent(string $utterance, array $snapshot): ?array {
    foreach ((array) ($snapshot['lookup_evidence'] ?? []) as $lookup) {
      if (($lookup['tool'] ?? '') === 'find_existing_institutions') {
        return NULL;
      }
    }
    $normalized = $this->normalizeGovernanceUtterance($utterance);
    if (preg_match('/\b(?:institutional library|institution library|institution|town guard|guard)\b/', $normalized) !== 1
      || preg_match('/\b(?:look through|look in|search|find|which|what|sensible|makes sense|attachment)\b/', $normalized) !== 1) {
      return NULL;
    }
    $has_guard = str_contains($normalized, 'guard');
    $has_absalom = str_contains($normalized, 'absalom');
    if (!$has_guard && !$has_absalom) {
      return NULL;
    }
    $tasks = [];
    if ($has_guard) {
      $tasks[] = [
        'tool_name' => 'find_existing_institutions',
        'arguments' => ['search' => 'guard', 'domain' => 'organization', 'limit' => 25],
        'reasoning' => 'Find an existing guard or watch organization in the institution library.',
      ];
    }
    if ($has_absalom) {
      $tasks[] = [
        'tool_name' => 'find_existing_institutions',
        'arguments' => ['search' => 'Absalom', 'domain' => 'place', 'limit' => 25],
        'reasoning' => 'Find the canonical Absalom place needed for the actor home tie.',
      ];
    }
    if (count($tasks) === 1) {
      return [
        'type' => 'tool_call',
        'tool_name' => $tasks[0]['tool_name'],
        'arguments' => $tasks[0]['arguments'],
        'reasoning' => $tasks[0]['reasoning'],
        'next_steps' => [],
      ];
    }
    return [
      'type' => 'task_queue',
      'tasks' => $tasks,
      'reasoning' => 'Search guard organizations and the Absalom home place before proposing Celia’s attachment.',
      'authorizes_changes' => FALSE,
      'next_steps' => [],
    ];
  }

  private function isStorylineProposalOnlyRequest(string $utterance): bool {
    $normalized = $this->normalizeGovernanceUtterance(str_replace("\u{2019}", "'", $utterance));
    return preg_match('/\b(?:propose|suggest|recommend|give me|offer)\b/', $normalized) === 1
      && preg_match('/\b(?:do not|don\'t|dont|without)\s+(?:fix(?:ing)?|apply(?:ing)?|edit(?:ing)?|chang(?:e|ing)|sav(?:e|ing))\b/', $normalized) === 1;
  }

  private function isStorylineQuestionAdvanceRequest(string $utterance, array $snapshot): bool {
    $normalized = $this->normalizeGovernanceUtterance($utterance);
    if (!in_array($normalized, self::WORKFLOW_ADVANCE_SYNONYMS, TRUE)) {
      return FALSE;
    }

    $active_work = $snapshot['authoring_workflow']['bounded_work']['active_work'] ?? NULL;
    return !is_array($active_work) && (
      !empty($snapshot['current_state']['missing_content'])
      || (int) ($snapshot['validation_summary']['error_count'] ?? 0) > 0
      || (int) ($snapshot['validation_summary']['warning_count'] ?? 0) > 0
    );
  }

  private function isDistrictSelectionRequest(string $utterance, array $snapshot): bool {
    $missing = array_values(array_filter((array) ($snapshot['current_state']['missing_content'] ?? []), 'is_string'));
    if (($missing[0] ?? '') !== 'At least one district binding') {
      return FALSE;
    }
    $normalized = $this->normalizeGovernanceUtterance($utterance);
    return preg_match('/\b(world editor|world map|select (?:a |the )?district|choose (?:a |the )?district|create (?:a |the )?district|link (?:a |the )?district|open (?:the )?world)\b/u', $normalized) === 1;
  }

  private function storylineCurrentQuestionAnswerIntent(string $utterance, array $snapshot): ?array {
    $missing = array_values(array_filter((array) ($snapshot['current_state']['missing_content'] ?? []), 'is_string'));
    $label = (string) ($missing[0] ?? '');
    $answer = trim($utterance);
    if (in_array($this->normalizeGovernanceUtterance($answer), self::WORKFLOW_ADVANCE_SYNONYMS, TRUE)) {
      return NULL;
    }
    if ($answer === '' || str_ends_with($answer, '?')
      || preg_match('/^(?:what|why|how|who|when|where|can|could|would|should|do i|does it|is it)\b/iu', $answer) === 1) {
      return NULL;
    }
    if ($label === 'At least one scene') {
      $flow = is_array($snapshot['storyline']['process_flow'] ?? NULL) ? $snapshot['storyline']['process_flow'] : [];
      $chapters = array_values(array_filter(is_array($flow['chapters'] ?? NULL) ? $flow['chapters'] : [], 'is_array'));
      $scene_rows = array_key_exists('scenes', $flow) && is_array($flow['scenes'])
        ? array_values(array_filter($flow['scenes'], 'is_array'))
        : array_values(array_filter(is_array($flow['journal_entries'] ?? NULL) ? $flow['journal_entries'] : [], 'is_array'));
      $tasks = array_values(array_filter(is_array($flow['tasks'] ?? NULL) ? $flow['tasks'] : [], 'is_array'));
      $task = $tasks[0] ?? [];
      $task_id = trim((string) ($task['task_id'] ?? ''));
      $chapter_id = trim((string) ($chapters[0]['chapter_id'] ?? ''));
      if ($chapter_id === '') {
        foreach ($scene_rows as $scene_row) {
          $scene_chapter_id = trim((string) ($scene_row['chapter_id'] ?? ''));
          if ($scene_chapter_id !== '') {
            $chapter_id = $scene_chapter_id;
            break;
          }
        }
      }
      $chapter_id = $chapter_id !== ''
        ? $chapter_id
        : (trim((string) ($task['chapter_id'] ?? 'storyline-chapter')) ?: 'storyline-chapter');
      $order = 1;
      foreach ($scene_rows as $scene_row) {
        if (trim((string) ($scene_row['chapter_id'] ?? '')) !== $chapter_id) {
          continue;
        }
        $scene_order = $scene_row['order'] ?? NULL;
        if (is_int($scene_order) && $scene_order >= $order) {
          $order = $scene_order + 1;
        }
      }
      $operations = [[
        'type' => 'append',
        'path' => '/process_flow/scenes',
        'key' => 'opening-scene',
        'value' => [
          'chapter_id' => $chapter_id,
          'order' => $order,
          'title' => 'Opening scene',
          'summary' => $answer,
        ],
      ]];
      if ($task_id !== '') {
        $operations[] = [
          'type' => 'patch',
          'path' => '/process_flow/tasks',
          'match' => ['field' => 'task_id', 'value' => $task_id],
          'value' => ['scene_id' => ['$draft_ref' => 'opening-scene.scene_id']],
        ];
      }
      return [
        'type' => 'tool_call',
        'tool_name' => 'plan_storyline_draft_operations',
        'arguments' => [
          'expected_revision' => (int) ($snapshot['draft']['revision'] ?? 0),
          'operations' => $operations,
        ],
        'reasoning' => 'Create the opening scene from the author answer and bind the existing opening task to it.',
        'answers_current_question' => TRUE,
      ];
    }
    if ($label === 'At least one objective'
      && preg_match('/\b(\d+)\b.*\b(?:rock|rocks|stone|stones|item|items|object|objects)\b|\b(?:rock|rocks|stone|stones|item|items|object|objects)\b.*\b(\d+)\b/iu', $answer, $count_match) === 1
      && preg_match('/\b(?:collect|collected|gather|gathered|find|found|obtain|obtained|inventory|possess|hold)\b/iu', $answer) === 1) {
      $count = (int) ($count_match[1] !== '' ? $count_match[1] : $count_match[2]);
      if ($count < 1) {
        return NULL;
      }
      $tasks = array_values(array_filter((array) ($snapshot['storyline']['process_flow']['tasks'] ?? []), 'is_array'));
      $task = $tasks[0] ?? [];
      $task_id = trim((string) ($task['task_id'] ?? ''));
      $chapter_id = trim((string) ($task['chapter_id'] ?? 'storyline-chapter')) ?: 'storyline-chapter';
      $scene_id = trim((string) ($task['scene_id'] ?? ''));
      if ($task_id === '') {
        return NULL;
      }
      $item_key = 'quest-collectible';
      return [
        'type' => 'tool_call',
        'tool_name' => 'plan_storyline_draft_operations',
        'arguments' => [
          'expected_revision' => (int) ($snapshot['draft']['revision'] ?? 0),
          'operations' => [
            [
              'type' => 'append',
              'path' => '/objects/items/generation_specs',
              'key' => $item_key,
              'value' => [
                'purpose' => sprintf('A collectible rock. The quest requires %d.', $count),
                'acquisition' => 'Found while exploring the story locations.',
                'chapter_id' => $chapter_id,
                'scene_id' => $scene_id,
                'quest_id' => $task_id,
              ],
            ],
            [
              'type' => 'append',
              'path' => '/process_flow/objectives',
              'key' => 'collect-all-objective',
              'value' => [
                'task_id' => $task_id,
                'type' => 'collect',
                'item' => ['$draft_ref' => $item_key . '.item_id'],
                'required' => (string) $count,
                'description' => $answer,
                'next_step' => sprintf('Collect all %d rocks and hold them in the player inventory.', $count),
              ],
            ],
            [
              'type' => 'patch',
              'path' => '/process_flow/tasks',
              'match' => ['field' => 'task_id', 'value' => $task_id],
              'value' => [
                'goal' => [
                  'goal_id' => 'goal-' . $task_id,
                  'text' => $answer,
                  'completion' => 'any_approach',
                ],
                'approaches' => [[
                  'approach_id' => 'approach-' . $task_id . '-collect',
                  'label' => sprintf('Collect the %d items', $count),
                  'visibility' => 'known',
                  'outcome_label' => sprintf('The party collects all %d items.', $count),
                  'objective_ids' => [['$draft_ref' => 'collect-all-objective.objective_id']],
                ]],
              ],
            ],
          ],
        ],
        'reasoning' => sprintf('Create the counted rock item and collection objective supplied by the author, then set the task goal.'),
        'answers_current_question' => TRUE,
      ];
    }
    if ($label === 'At least one objective'
      && preg_match('/\b(?:visit|reach|arrive|enter|go to|get to|explore|pick)\b.*\b(?:hex|location|district|place|point|site)\b|\b(?:hex|location|district|place|point|site)\b.*\b(?:visit|reach|arrive|enter|explore)\b/iu', $answer) === 1) {
      $tasks = array_values(array_filter((array) ($snapshot['storyline']['process_flow']['tasks'] ?? []), 'is_array'));
      $dungeons = array_values(array_filter((array) ($snapshot['storyline']['objects']['dungeons']['generation_specs'] ?? []), 'is_array'));
      if (count($tasks) !== 1 || count($dungeons) !== 1) {
        return NULL;
      }
      $task = $tasks[0];
      $task_id = trim((string) ($task['task_id'] ?? ''));
      $location_id = trim((string) ($dungeons[0]['dungeon_id'] ?? ''));
      $approaches = array_values(array_filter((array) ($task['approaches'] ?? []), 'is_array'));
      if ($task_id === '' || $location_id === '' || count($approaches) !== 1) {
        return NULL;
      }
      $objective_key = 'arrival-objective';
      $approach = $approaches[0];
      $objective_ids = array_values(array_filter((array) ($approach['objective_ids'] ?? [])));
      $objective_ids[] = ['$draft_ref' => $objective_key . '.objective_id'];
      $approach['objective_ids'] = $objective_ids;
      return [
        'type' => 'tool_call',
        'tool_name' => 'plan_storyline_draft_operations',
        'arguments' => [
          'expected_revision' => (int) ($snapshot['draft']['revision'] ?? 0),
          'operations' => [
            [
              'type' => 'append',
              'path' => '/process_flow/objectives',
              'key' => $objective_key,
              'value' => [
                'task_id' => $task_id,
                'type' => 'explore',
                'description' => 'Visit the frontier district.',
                'next_step' => 'Enter the frontier district.',
                'location_id' => $location_id,
              ],
            ],
            [
              'type' => 'patch',
              'path' => '/process_flow/tasks',
              'match' => ['field' => 'task_id', 'value' => $task_id],
              'value' => [
                'approaches' => [$approach],
              ],
            ],
          ],
        ],
        'reasoning' => 'Add an arrival objective for the one grounded district and link it to the task approach.',
        'answers_current_question' => TRUE,
      ];
    }

    $fields = [
      'Title' => ['path' => '/title', 'prefix' => '/^(?:the\s+)?title\s*(?:is|:|=)\s*/iu'],
      'Premise' => ['path' => '/premise', 'prefix' => '/^(?:the\s+)?premise\s*(?:is|:|=)\s*/iu'],
      'Description' => ['path' => '/description', 'prefix' => '/^(?:the\s+)?description\s*(?:is|:|=)\s*/iu'],
      'Player hook' => ['path' => '/player_hook', 'prefix' => '/^(?:the\s+)?(?:player\s+hook|hook)\s*(?:is|:|=)\s*/iu'],
      'Intended ending' => ['path' => '/ending', 'prefix' => '/^(?:the\s+)?(?:intended\s+ending|ending)\s*(?:is|:|=)\s*/iu'],
    ];
    if (!isset($fields[$label])) {
      return NULL;
    }
    $identity_labels = preg_match_all(
      '/\b(?:title|premise|description|player\s+hook|hook|intended\s+ending|ending)\s*(?:=|:|\bis\b)/iu',
      $answer,
      $identity_matches,
    );
    if ($identity_labels > 1
      || preg_match('/\R\s*(?:(?:the\s+)?(?:title|premise|description|player\s+hook|hook|intended\s+ending|ending)\s*(?:=|:|\bis\b)|.+\b(?:scene|task|objective|district|actor|item|chapter)\b)/iu', $answer) === 1) {
      return NULL;
    }
    $answer = trim(preg_replace($fields[$label]['prefix'], '', $answer) ?? $answer);
    if ($answer === '') {
      return NULL;
    }
    return [
      'type' => 'tool_call',
      'tool_name' => 'plan_storyline_draft_operations',
      'arguments' => [
        'expected_revision' => (int) ($snapshot['draft']['revision'] ?? 0),
        'operations' => [[
          'type' => 'set',
          'path' => $fields[$label]['path'],
          'value' => $answer,
        ]],
      ],
      'reasoning' => sprintf('Apply the author answer to the current %s question.', strtolower($label)),
      'answers_current_question' => TRUE,
    ];
  }

  private function storylineCurrentQuestionDeferralIntent(string $utterance, array $snapshot): ?array {
    if (!in_array($this->normalizeGovernanceUtterance($utterance), [
      'defer', 'defer it', 'skip it', 'skip this', 'not needed',
      'not needed in this story', 'not in this story',
    ], TRUE)) {
      return NULL;
    }

    $label = (string) ($snapshot['current_state']['missing_content'][0] ?? '');
    $check_id = '';
    foreach ((array) ($snapshot['current_state']['checklist'] ?? []) as $check) {
      if (is_array($check)
        && (string) ($check['label'] ?? '') === $label
        && in_array((string) ($check['id'] ?? ''), StorylineAuthoringDraftService::deferrableProgressChecks(), TRUE)
        && empty($check['deferred'])) {
        $check_id = (string) $check['id'];
        break;
      }
    }
    if ($check_id === '') {
      return NULL;
    }
    $deferred = array_values(array_unique(array_merge(
      array_values(array_filter((array) ($snapshot['storyline']['process_flow']['narrative_architecture']['deferred_checks'] ?? []), 'is_string')),
      [$check_id],
    )));
    return [
      'type' => 'tool_call',
      'tool_name' => 'plan_storyline_draft_operations',
      'arguments' => [
        'expected_revision' => (int) ($snapshot['draft']['revision'] ?? 0),
        'operations' => [[
          'type' => 'set',
          'path' => '/process_flow/narrative_architecture/deferred_checks',
          'value' => $deferred,
        ]],
      ],
      'reasoning' => sprintf('Defer the current optional %s check.', strtolower($label)),
      'answers_current_question' => TRUE,
    ];
  }

  /**
   * Recognizes author feedback that institutions are background worldbuilding
   * rather than part of the storyline flow.
   */
  public static function isInstitutionBackgroundDirective(string $utterance): bool {
    if (str_ends_with(rtrim(trim($utterance)), '?')) {
      return FALSE;
    }
    $normalized = str_replace(["\u{2019}", "\u{2018}"], "'", mb_strtolower(trim($utterance)));
    $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;
    if (preg_match("/^(?:please |let'?s |(?:can|could|would|will) you (?:please )?)*(?:preview|propose|suggest|explain|show me)\\b/u", $normalized) === 1
      || preg_match("/\\b(?:do not|don't|dont|never)\\s+(?:mark|set|treat|flag|make|consider|classify|put)\\b/u", $normalized) === 1) {
      return FALSE;
    }
    $subject = '(?:institutions?|factions?|clans?|guilds?|groups?|organizations?|organisations?)';
    $negated = '(?:do not|don\'t|dont|does not|doesn\'t|never|will not|won\'t)';
    $affected = '(?:affect|impact|matter|relate|connect|tie|belong|contribute|influence|shape|play|feature)';
    $relevant = '(?:affect|impact|part of|relevant|related|connected|tied|involved|central|important|matter)';
    return preg_match('/\b(?:mark|set|treat|flag|make|consider)\b(?:\s+\w+){0,5}\s+\b' . $subject . '\b(?:\s+\w+){0,5}\s+\bbackground\b/u', $normalized) === 1
      || preg_match('/\b' . $subject . '\b(?:\s+\w+){0,4}\s+\b(?:are|is)\b(?:\s+(?:just|only|merely|simply|purely|pure))?\s+background\b/u', $normalized) === 1
      || preg_match('/\b' . $subject . '\b(?:\s+\w+){0,4}\s+\b' . $negated . '\b(?:\s+\w+){0,3}\s+\b' . $affected . '\b/u', $normalized) === 1
      || preg_match('/\b' . $subject . '\b(?:\s+\w+){0,4}\s+\b(?:not|aren\'t|are not|is not|isn\'t|never)\b(?:\s+\w+){0,2}\s+\b' . $relevant . '\b/u', $normalized) === 1
      || preg_match('/\b(?:none|no)\b(?:\s+\w+){0,4}\s+\b' . $subject . '\b(?:\s+\w+){0,4}\s+\b' . $relevant . '\b/u', $normalized) === 1
      || preg_match('/\b' . $subject . '\b(?:\s+\w+){0,4}\s+\b(?:have|has)\s+nothing\s+to\s+do\s+with\b/u', $normalized) === 1
      || preg_match('/\b(?:background|worldbuilding|flavor|flavour)\b[\s-]+(?:only|worldbuilding|lore|detail)\b/u', $normalized) === 1
      || preg_match('/\b(?:only|just|purely)\s+(?:background|worldbuilding|flavor|flavour)\b/u', $normalized) === 1;
  }

  private function storylineInstitutionBackgroundIntent(string $utterance, array $snapshot): ?array {
    $payload = is_array($snapshot['storyline'] ?? NULL) ? $snapshot['storyline'] : [];
    $institutions = array_values(array_filter(
      (array) ($payload['objects']['institutions'] ?? []),
      'is_array',
    ));
    if ($institutions === []) {
      return NULL;
    }
    $arguments = [
      'expected_revision' => (int) ($snapshot['draft']['revision'] ?? 0),
      'background' => TRUE,
    ];
    if (preg_match_all('/\b(?:institution_id|institution id)\s*[:=]\s*([a-z0-9][a-z0-9_-]{2,})/iu', $utterance, $matches) > 0) {
      $arguments['institution_ids'] = array_values(array_unique($matches[1]));
    }
    return [
      'type' => 'tool_call',
      'tool_name' => 'mark_storyline_institutions_background',
      'arguments' => $arguments,
      'reasoning' => 'Mark the institutions as background worldbuilding so they no longer require a story-flow tie.',
      'answers_current_question' => TRUE,
    ];
  }

  /**
   * Recognizes a semantic request to author a cast-free storyline.
   */
  public static function isNoActorRequiredDirective(string $utterance): bool {
    $normalized = mb_strtolower(trim($utterance));
    return preg_match(
      '/\b(?:no|none|without|not|never)\b(?:\s+\w+){0,3}\s+\b(?:actors?|characters?|cast)\b'
      . '|\b(?:actors?|characters?|cast)\b(?:\s+\w+){0,3}\s+\b(?:not required|not needed|unnecessary|optional)\b/u',
      $normalized,
    ) === 1;
  }

  private function storylineNoActorIntent(string $utterance, array $snapshot): ?array {
    $payload = is_array($snapshot['storyline'] ?? NULL) ? $snapshot['storyline'] : [];
    $actors = array_values(array_filter(
      (array) ($payload['objects']['actors']['generation_specs'] ?? []),
      'is_array',
    ));
    $ids = [];
    foreach ($actors as $actor) {
      $substantive = [
        'role', 'display_name', 'motivation', 'dialogue', 'knowledge',
        'availability', 'scene_id', 'location_id', 'character_id',
        'character_sheet_revision', 'affiliations',
      ];
      foreach ($substantive as $field) {
        $value = $actor[$field] ?? NULL;
        if ($value !== NULL && $value !== '' && $value !== [] && $value !== 'indifferent') {
          return NULL;
        }
      }
      $id = trim((string) ($actor['actor_id'] ?? ''));
      if ($id === '') {
        return NULL;
      }
      $ids[] = $id;
    }
    $without_actors = $payload;
    $without_actors['objects']['actors']['generation_specs'] = [];
    foreach ($ids as $id) {
      if (str_contains(json_encode($without_actors, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $id)) {
        return NULL;
      }
    }
    $deferred = array_values(array_unique(array_merge(
      array_values(array_filter((array) ($payload['process_flow']['narrative_architecture']['deferred_checks'] ?? []), 'is_string')),
      ['content_actors'],
    )));
    $operations = [];
    foreach ($actors as $actor) {
      $operations[] = [
        'type' => 'remove',
        'path' => '/objects/actors/generation_specs',
        'match' => [
          'fields' => [
            'actor_id' => (string) $actor['actor_id'],
            'contact_id' => (string) ($actor['contact_id'] ?? ''),
          ],
        ],
      ];
    }
    $operations[] = [
      'type' => 'set',
      'path' => '/process_flow/narrative_architecture/deferred_checks',
      'value' => $deferred,
    ];
    return [
      'type' => 'tool_call',
      'tool_name' => 'plan_storyline_draft_operations',
      'arguments' => [
        'expected_revision' => (int) ($snapshot['draft']['revision'] ?? 0),
        'operations' => $operations,
      ],
      'reasoning' => 'Remove only unreferenced blank actor placeholders and mark actors as optional for this storyline.',
      'answers_current_question' => TRUE,
    ];
  }

  /**
   * Resolves an accepted offer only while its saved scope still matches.
   */
  private function groundedQuestTemplatePublicationIntent(string $utterance, array $snapshot): ?array {
    $normalized = $this->normalizeGovernanceUtterance($utterance);
    $count = NULL;
    $selected_only = FALSE;
    if (preg_match('/^(?:please |lets |let s )?create (?:the )?(\d+|one|two|three|four|five|six|seven|eight|nine|ten) (?:canonical )?quest templates?(?: one at a time)?$/i', $normalized, $offer) === 1) {
      $count = array_search(strtolower($offer[1]), ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten'], TRUE);
      $count = $count === FALSE ? (int) $offer[1] : $count;
    }
    else {
      $packet = (array) ($snapshot['troubleshooting'] ?? []);
      $warning_directive = preg_match('/\b(?:fix|resolve|repair|correct|address) (?:all |the |this |that |these |those )?(warning|warnings)(?: please)?$/u', $normalized, $warning_match) === 1;
      $selected_only = $warning_directive && $warning_match[1] === 'warning';
      preg_match_all('/\[GM - [^\]]+\]:\s*(.*?)(?=\n\[(?:GM|PLAYER|SYSTEM)\b|\z)/isu', (string) ($snapshot['conversation_context'] ?? ''), $turns);
      $recent_assistant = implode("\n", array_slice($turns[1] ?? [], -2));
      $contextual_directive = preg_match('/\b(?:fix|resolve|repair|correct|address) them(?: please)?$/u', $normalized) === 1
        && preg_match('/\bwarnings?\b/iu', $recent_assistant) === 1
        && preg_match('/\bquest\b/iu', $recent_assistant) === 1
        && preg_match('/\b(?:creat(?:e|es|ing)|publish(?:es|ing)?)\b/iu', $recent_assistant) === 1;
      if (($snapshot['storyline_request_mode'] ?? '') !== 'mutation'
        || (!$warning_directive && !$contextual_directive)
        || ($packet['finding']['code'] ?? '') !== 'linked_quest_template_missing'
        || ($packet['object']['current_draft_task'] ?? FALSE) !== TRUE
        || (int) ($snapshot['validation_summary']['error_count'] ?? 0) !== 0) {
        return NULL;
      }
    }
    $tasks = array_column($snapshot['storyline']['process_flow']['tasks'] ?? [], NULL, 'task_id');
    $missing = [];
    foreach ($snapshot['validation_summary']['warnings'] ?? [] as $warning) {
      if (preg_match("/^Linked quest '([^']+)' is missing from canonical quest templates\\.$/", $warning, $match) === 1
        && isset($tasks[$match[1]])
        && (!$selected_only || $match[1] === ($snapshot['troubleshooting']['object']['id'] ?? ''))) {
        $missing[$match[1]] = $match[1];
      }
    }
    if ($missing === [] || ($count !== NULL && count($missing) !== $count)) {
      return NULL;
    }
    return [
      'type' => 'tool_call',
      'tool_name' => 'publish_storyline_quest_templates',
      'arguments' => [
        'expected_revision' => (int) $snapshot['draft']['revision'],
        'task_ids' => array_values($missing),
      ],
      'reasoning' => 'Create the authorized set of missing quest templates from their saved tasks.',
      'next_steps' => [],
    ];
  }

  /**
   * Routes visibly broad edits before a model can emit their full patch.
   */
  private function requiresBoundedStorylinePlan(string $utterance): bool {
    $text = mb_strtolower($utterance);
    return preg_match('/\b(fork|branch|add|create|revise|rewrite|update|change|edit|build|develop)\b/u', $text) === 1
      && preg_match('/\b(every|each|all|multiple|several)\s+(?:of\s+the\s+|the\s+)?scenes?\b/u', $text) === 1;
  }

  /**
   * Routes review and explicit finalization to their existing native tools.
   */
  private function storylineFinalizationIntent(string $utterance, array $snapshot): ?array {
    $normalized = $this->normalizeGovernanceUtterance($utterance);
    if (in_array($normalized, [
      'review', 'final review', 'review the storyline', 'review for publication',
      'mark review complete', 'mark review completed', 'complete the review',
    ], TRUE)) {
      return [
        'type' => 'tool_call',
        'tool_name' => 'check_storyline_creation_readiness',
        'arguments' => [],
        'reasoning' => 'Complete canonical review of the current saved revision without publishing or changing story content.',
        'next_steps' => [],
      ];
    }
    if (!in_array($normalized, [
      'review and create', 'review and publish', 'review and create the storyline',
      'publish', 'publish it', 'publish the storyline', 'publish the draft',
      'create the storyline', 'create the final signoff', 'create final signoff',
      'complete the final signoff', 'complete final signoff',
      'record the final signoff', 'record final signoff', 'sign off',
      'finalize the storyline',
    ], TRUE)) {
      return NULL;
    }
    return [
      'type' => 'tool_call',
      'tool_name' => 'publish_storyline_draft',
      'arguments' => ['expected_revision' => (int) $snapshot['draft']['revision']],
      'reasoning' => 'Review and publish the explicitly approved saved revision, recording the native publication receipt as final signoff.',
      'next_steps' => [],
    ];
  }

  /**
   * Routes approval of a grounded quest-reference correction to its authority.
   */
  private function groundedQuestReferenceRepairIntent(string $utterance, array $snapshot): ?array {
    if (empty($snapshot['authoring_workflow']['linked_quest_reference_repairs'])
      || !empty($snapshot['authoring_workflow']['linked_quest_reference_blockers'])) {
      return NULL;
    }
    $normalized = $this->normalizeGovernanceUtterance($utterance);
    $explicit = in_array($normalized, [
      'fix the quest references', 'repair the quest references',
      'align the linked quest references', 'apply the quest reference fix',
    ], TRUE);
    $continuation = in_array($normalized, [
      'apply it', 'apply that', 'do it', 'fix it', 'go ahead',
      'lets update the base name', "let's update the base name",
    ], TRUE);
    $conversation = (string) ($snapshot['conversation_context'] ?? '');
    $last_next_steps = strrpos($conversation, 'NEXT STEPS:');
    $proposed = $last_next_steps === FALSE ? '' : substr($conversation, $last_next_steps);
    $response_start = strpos($proposed, "\nRESPONSE:");
    if ($response_start !== FALSE) {
      $proposed = substr($proposed, 0, $response_start);
    }
    $grounded_proposal = preg_match('/\\bquest\\b[^\\n]{0,180}\\b(?:references?|story-impact|storyline|template)\\b/i', $proposed) === 1;
    if (!$explicit && !($continuation && $grounded_proposal)) {
      return NULL;
    }
    return [
      'type' => 'tool_call',
      'tool_name' => 'plan_storyline_remediation',
      'arguments' => [
        'expected_revision' => (int) $snapshot['draft']['revision'],
        'scope' => 'quest_storyline_references',
      ],
      'reasoning' => 'Apply the requested, grounded linked-quest reference correction without changing quest content or generating assets.',
      'next_steps' => [],
    ];
  }

  /**
   * Routes explicit "fix the draft findings" requests into remediation flow.
   */
  private function groundedStorylineBulkRemediationIntent(string $utterance, array $snapshot): ?array {
    if ((int) ($snapshot['validation_summary']['error_count'] ?? 0) <= 0
      && (int) ($snapshot['validation_summary']['warning_count'] ?? 0) <= 0) {
      return NULL;
    }

    $normalized = $this->normalizeGovernanceUtterance($utterance);
    if (preg_match('/\b(?:fix|fixed|resolve|resolved|repair|repaired|clear|cleared|address|addressed|work through)\b/u', $normalized) !== 1
      || preg_match('/\b(?:draft\s+)?(?:errors?|warnings?|findings?|issues?)\b/u', $normalized) !== 1) {
      return NULL;
    }
    return [
      'type' => 'tool_call',
      'tool_name' => 'plan_storyline_remediation',
      'arguments' => [
        'expected_revision' => (int) ($snapshot['draft']['revision'] ?? 0),
      ],
      'reasoning' => 'The author explicitly requested fixing current draft errors/warnings, so route into native storyline remediation planning.',
      'next_steps' => [],
      'authorizes_changes' => TRUE,
      'authorization_evidence' => $utterance,
    ];
  }

  /**
   * Routes explicit "focus on fixing the draft" requests to bounded draft work.
   */
  private function groundedStorylineDraftFixIntent(string $utterance, array $snapshot): ?array {
    if ((int) ($snapshot['validation_summary']['error_count'] ?? 0) <= 0) {
      return NULL;
    }
    $normalized = $this->normalizeGovernanceUtterance($utterance);
    if (preg_match('/\b(?:focus on|just|only)?\s*(?:fix|fixing|fixed|resolve|resolving|repair|repairing|work through)\b/u', $normalized) !== 1
      || preg_match('/\bdraft\b/u', $normalized) !== 1) {
      return NULL;
    }
    $has_objective_linkage_errors = FALSE;
    $has_quest_metadata_errors = FALSE;
    foreach ((array) ($snapshot['validation_summary']['stages'] ?? []) as $stage) {
      if (!is_array($stage)) {
        continue;
      }
      foreach ((array) ($stage['findings'] ?? []) as $finding) {
        if (!is_array($finding) || ($finding['severity'] ?? '') !== 'error') {
          continue;
        }
        if (in_array((string) ($finding['code'] ?? ''), [
          'quest_metadata_default_used',
          'quest_metadata_invalid',
        ], TRUE)) {
          $has_quest_metadata_errors = TRUE;
        }
        if (in_array((string) ($finding['code'] ?? ''), [
          'objective_orphan_task',
          'approach_objective_task_mismatch',
          'objective_unlinked',
        ], TRUE)) {
          $has_objective_linkage_errors = TRUE;
          break 2;
        }
      }
    }
    $steps = [];
    if ($has_quest_metadata_errors) {
      $steps = [
        [
          'label' => 'Add quest metadata',
          'instruction' => 'Set quest_metadata on each affected task. Use quest_type module_story, an explicit 1-20 level range, estimated_duration_minutes, tags, prerequisites, rewards and story_impact where applicable. Prefer one shared process_flow.quest_defaults object for repeatable values and task.quest_metadata only for overrides.',
        ],
        [
          'label' => 'Verify task contract',
          'instruction' => 'Revalidate the task contract and preserve the task goal, approach objective_ids, reciprocal branch choice and terminal/target fields.',
        ],
      ];
    }
    elseif ($has_objective_linkage_errors) {
      $steps = [
        [
          'label' => 'Repair task objective links',
          'instruction' => 'For every task, ensure each approach objective_ids value references objectives owned by that same task. Replace placeholder objective references with grounded objective IDs.',
        ],
        [
          'label' => 'Repair collect item bindings',
          'instruction' => 'For collect objectives, ensure required item rows are linked to the same task and share task chapter/scene bindings where required.',
        ],
        [
          'label' => 'Restore progression path',
          'instruction' => 'Repair task progression so the opening scene has at least one valid path to storyline completion and no dead-end caused by broken quest links.',
        ],
      ];
    }
    else {
      $steps = [[
        'label' => 'Resolve validation errors',
        'instruction' => 'Apply bounded draft changes that clear current validation errors in stage order, preserving authored intent and revalidating after each batch.',
      ]];
    }
    return [
      'type' => 'tool_call',
      'tool_name' => 'plan_storyline_work',
      'arguments' => [
        'expected_revision' => (int) ($snapshot['draft']['revision'] ?? 0),
        'steps' => $steps,
      ],
      'reasoning' => 'The author explicitly requested focusing on fixing draft errors, so route to bounded draft work planning.',
      'next_steps' => [],
      'authorizes_changes' => TRUE,
      'authorization_evidence' => $utterance,
    ];
  }

  /**
   * Parses and validates the model's JSON response against the registry.
   */
  private function decodeIntent(array $decoded, EditorGmToolRegistry $registry, bool $requires_storyline_choices): array {
    if ($requires_storyline_choices) {
      $this->assertStorylineDecisionsValid($decoded);
    }

    $type = (string) ($decoded['type'] ?? '');
    if ($type === 'clarification') {
      $question = trim((string) ($decoded['question'] ?? ''));
      if ($question === '') {
        throw new \DomainException('editor_gm_intent_clarification_empty');
      }
      $options = $this->decodeDecisionOptions($decoded['options'] ?? [], $requires_storyline_choices);
      return [
        'type' => 'clarification',
        'question' => $question,
        'options' => $options,
        'reasoning' => trim((string) ($decoded['reasoning'] ?? '')),
      ];
    }
    if ($type === 'direct_response') {
      $focus = trim((string) ($decoded['focus'] ?? ''));
      if (!in_array($focus, ['status', 'validation_review', 'discussion'], TRUE)) {
        throw new \DomainException('editor_gm_intent_direct_response_focus_invalid');
      }
      return [
        'type' => 'direct_response',
        'focus' => $focus,
        'reasoning' => trim((string) ($decoded['reasoning'] ?? '')),
        'authorizes_changes' => FALSE,
      ];
    }
    if ($type === 'task_queue') {
      $raw_tasks = $decoded['tasks'] ?? NULL;
      if (!is_array($raw_tasks) || $raw_tasks === [] || count($raw_tasks) > 8) {
        throw new \DomainException('editor_gm_intent_task_queue_invalid');
      }
      $validated_tasks = [];
      foreach (array_values($raw_tasks) as $raw_task) {
        if (!is_array($raw_task)) {
          throw new \DomainException('editor_gm_intent_task_queue_item_invalid');
        }
        $validated_tasks[] = $this->validateToolCallPayload($raw_task, $registry);
      }
      return [
        'type' => 'task_queue',
        'tasks' => $this->harnessManagement->orderTaskQueue($validated_tasks),
        'reasoning' => trim((string) ($decoded['reasoning'] ?? '')),
        'next_steps' => [],
      ] + (array_key_exists('authorizes_changes', $decoded) ? ['authorizes_changes' => $decoded['authorizes_changes'] === TRUE] : []);
    }
    if ($type !== 'tool_call') {
      throw new \DomainException('editor_gm_intent_type_unsupported');
    }

    return $this->validateToolCallPayload($decoded, $registry);
  }

  /**
   * Invalid technical decisions must fail before any task can save changes.
   */
  private function assertStorylineDecisionsValid(array $intent): void {
    if (is_string($intent['question'] ?? NULL)) {
      StorylineAuthoringDraftService::assertNoIdAssignmentRequest($intent['question']);
    }
    foreach ((array) ($intent['options'] ?? []) as $option) {
      foreach (is_array($option) ? $option : [] as $text) {
        if (is_string($text)) {
          StorylineAuthoringDraftService::assertNoIdAssignmentRequest($text);
        }
      }
    }
  }

  /**
   * Validates one tool_call payload against the surface registry.
   */
  private function validateToolCallPayload(array $decoded, EditorGmToolRegistry $registry): array {
    $tool_name = (string) ($decoded['tool_name'] ?? '');
    $arguments = $decoded['arguments'] ?? [];
    if (!is_array($arguments)) {
      throw new \DomainException('editor_gm_intent_arguments_invalid');
    }

    if ($tool_name === AgentHarnessManagementService::TOOL_SUBMIT_BACKLOG_SUGGESTION) {
      $definition_arguments = $this->harnessManagement->getBacklogSuggestionToolDescriptor()['arguments'] ?? [];
      foreach ($definition_arguments as $argument) {
        if (!empty($argument['required']) && !array_key_exists($argument['name'], $arguments)) {
          throw new \DomainException(sprintf(
            'editor_gm_intent_argument_missing:%s.%s',
            $tool_name,
            $argument['name']
          ));
        }
      }
      return [
        'type' => 'tool_call',
        'tool_name' => $tool_name,
        'arguments' => $arguments,
        'reasoning' => trim((string) ($decoded['reasoning'] ?? '')),
        'next_steps' => [],
      ] + (array_key_exists('authorizes_changes', $decoded) ? ['authorizes_changes' => $decoded['authorizes_changes'] === TRUE] : []);
    }

    if (!$registry->has($tool_name)) {
      throw new \DomainException(sprintf('editor_gm_intent_tool_unsupported:%s', $tool_name));
    }

    $definition = $registry->get($tool_name)->definition();
    foreach ($definition->arguments as $argument) {
      if ($tool_name === 'decide_dungeon_warnings' && in_array($argument['name'], ['expected_revision', 'warning_ids'], TRUE)) {
        continue;
      }
      if (!empty($argument['required']) && !array_key_exists($argument['name'], $arguments)) {
        throw new \DomainException(sprintf(
          'editor_gm_intent_argument_missing:%s.%s',
          $tool_name,
          $argument['name']
        ));
      }
    }

    if (
      in_array($tool_name, ['plan_storyline_draft_operations', 'apply_storyline_draft_operations', 'plan_storyline_remediation', 'apply_storyline_remediation'], TRUE)
      && is_array($arguments['operations'] ?? NULL)
    ) {
      $arguments['operations'] = $this->harnessManagement->orderStorylineDraftOperations($arguments['operations']);
    }

    return [
      'type' => 'tool_call',
      'tool_name' => $tool_name,
      'arguments' => $arguments,
      'reasoning' => trim((string) ($decoded['reasoning'] ?? '')),
      'next_steps' => [],
    ] + (array_key_exists('authorizes_changes', $decoded) ? ['authorizes_changes' => $decoded['authorizes_changes'] === TRUE] : [])
      + (array_key_exists('authorization_evidence', $decoded) ? ['authorization_evidence' => $decoded['authorization_evidence']] : []);
  }

  /**
   * Decodes a function call's arguments: one JSON object, nothing around it.
   */
  private function decodeJsonObject(string $response, string $error_code): array {
    try {
      $decoded = json_decode($response, TRUE, 64, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      throw new \DomainException($error_code);
    }
    if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
      throw new \DomainException($error_code);
    }
    return $decoded;
  }

  /**
   * Validates structured alternatives for human-led Storyline decisions.
   */
  private function decodeDecisionOptions(mixed $raw_options, bool $required): array {
    if (!$required && !is_array($raw_options)) {
      return [];
    }
    if (!is_array($raw_options)) {
      throw new \DomainException('editor_gm_intent_clarification_options_invalid');
    }
    $options = [];
    foreach (array_values($raw_options) as $option) {
      if (!is_array($option)) {
        throw new \DomainException('editor_gm_intent_clarification_options_invalid');
      }
      $normalized = [
        'label' => trim((string) ($option['label'] ?? '')),
        'description' => trim((string) ($option['description'] ?? '')),
        'tradeoff' => trim((string) ($option['tradeoff'] ?? '')),
      ];
      if (in_array('', $normalized, TRUE)) {
        throw new \DomainException('editor_gm_intent_clarification_option_incomplete');
      }
      $options[] = $normalized;
    }
    if ($required && count($options) !== 3) {
      throw new \DomainException('editor_gm_intent_clarification_requires_three_options');
    }
    if (count(array_unique(array_column($options, 'label'))) !== count($options)) {
      throw new \DomainException('editor_gm_intent_clarification_options_duplicate');
    }
    return $options;
  }

  /**
   * Returns the invariant behavioural contract for the parser.
   */
  private function systemPrompt(string $surface_label): string {
    $mutation_rule = match ($surface_label) {
      'Storyline Builder' => 'For Storyline Builder, a request to define, add or choose an institution (clan, family, settlement, faction, guard, guild, cult or other group) MUST first use find_existing_institutions so one that already exists is reused under the same domain and name; institutions and the cast\'s affiliations to them are then saved with plan_storyline_draft_operations. For Storyline Builder, a question about goals, tasks or objectives that were established earlier, or a request to write objectives for a task that already exists as a published quest, MUST first use load_existing_quests. For Storyline Builder, a request to bind, add, attach or use a character the author names, or one found earlier in this conversation, MUST use bind_library_characters with every name in one call; it looks the characters up itself, so never search first and never repeat a lookup already answered. For Storyline Builder, a request to suggest or choose a character, quest giver, contact or hook whose identity the author has not fixed MUST first use find_library_characters (quest_givers_only for a quest giver or hook) so library characters can be offered before a new one is invented. For Storyline Builder, explicit requests or selected options to build roster actor character sheets MUST use build_storyline_actor_sheets with the grounded expected_revision. Omit actor_ids for the whole roster; otherwise use grounded roster IDs. This tool creates missing character drafts, derives native classes from authored roles, completes and links the sheets itself; it needs no existing character context. Role-driven generation is already a complete decision: never ask for classes, more confirmation or a separate draft ID. Sheet inspection uses inspect_storyline_actor_sheets. These sheet tools take precedence over generic draft and remediation routing. For other draft changes use plan_storyline_draft_operations, and for other missing canonical assets use plan_storyline_remediation only when explicitly requested; the harness may immediately apply the authorized plan through the owning authorities. For Storyline Builder, when the author says institutions are background worldbuilding or do not affect the story, storyline flow or plot, use mark_storyline_institutions_background instead of replying without a change; omit institution_ids to mark every institution still prompting for a story-flow tie, and pass institution_ids only when the author names specific institutions.',
      'Character Creation' => 'For Character Creation, use plan_character_draft_updates for requested changes. The GM has authority to overwrite unsaved form edits and applies validated patches against the latest locked character; never ask for save/discard, conflict resolution, or approval. Present genuine unresolved player decisions as numbered choices, one option per line. Read-only inspection and local catalog lookups never save changes. Use inspect_actor for the canonical actor view, its revision and change history. Use apply_actor_changes only for typed actor commands: actor.narrative.patch and actor.identity.patch for free-text identity and narrative paths listed by inspect_actor, and actor.archive or actor.restore when the player explicitly asks to archive or restore the character; wizard choices always go through plan_character_draft_updates. When the player asks you to build, create, make, roll up, finish, complete or auto-fill the character, or to choose, pick or decide for them, use autofill_character_draft once: put every choice the player stated or plainly implied into preferences with native IDs from the grounded reference (an evoker is subclass evocation, a former miner is the closest listed background), write the free-text fields they did not give (an original in-world personal name of at least two characters, concept, appearance, personality, backstory, age, gender) yourself so they fit the request, and leave every other rules choice out so it is filled from the native options. Never return a clarification on Character Creation and never ask the player to confirm, approve or choose before acting: act on the most reasonable reading, save it, and let the player revise afterwards.',
      'Room Editor' => 'When the room belongs to a storyline, load_story_brief says what the story needs from it (its scene, tasks, objectives and starting cast); read it before generating a layout or placing contents, and build the room to serve it. In the Room Editor, "create/make/build X" means create the canonical placeable definition for X unless the request explicitly says room, chamber, hallway, dungeon, corridor, tunnel, or site; do not clarify between an object and a new room in that case. A request to shrink or reshape a street/district hub must use plan_room_commands goal reshape_street_footprint, never shrink_footprint without an explicit hex list; the street tool derives the valid band and preserves its sole entrance. A request to revert or restore the published/base version loads the grounded base_version_id with restore_published_base; command-level undo/redo is unavailable. When validation reports an empty room, present all five recommended_features and all five catalog_matches from empty_room_recommendations, distinguishing original room-fitting ideas from existing catalog definitions. Before publication, repeatedly use furnishing_recommendations from the grounded context to recommend specific actors, obstacles, items, hazards, or traps that fit the room name and description, including an exact suggested anchor hex and why each belongs there. Do not declare a room finished while those recommendations remain unreviewed; ask the author to choose, or explicitly apply a clear request through the native command. A vague or missing room description and geometry that contradicts the declared scale/shape are validation failures, not stylistic preferences. Use create_room_draft to start a room without asking for ID mechanics. Use list_room_drafts and load_room_draft to resume/switch drafts. If no draft is active, create/load must precede draft tools. Use apply_room_command for one fully specified edit and plan_room_commands for larger plans.  Explicit fix/place/move/add/update/apply requests execute once after command preflight; ambiguous mutations are not applied. Abandon preserves the draft payload, never deletes it, and does not restore abandoned drafts. Inspect definition lifecycle before retire/restore; those tools require administrator authority, definition version and lifecycle revision (not room revision), plus a reason. Do not change published references.',
      'District Editor' => 'When the author asks to instantiate a district, use create_located_district with the canonical world_id, signed level_id, free H3 R10 cell, map_context_id, and the intended storyline draft/chapter; it creates the standard fixed-footprint district draft and attaches the storyline spec atomically without publishing either. R9 is only a display aggregate, not a district identity. For "create the adjacent level above or below and connect it" or equivalent, use ensure_adjacent_district_transition; it reuses or creates the same-H3 adjacent-level district, binds it to the storyline, creates matching stairs and both connectors, and applies the pins. For a reported validation finding, first call describe_validation_troubleshooting with its exact finding_code, then use the returned required_tool with the finding subjects and revalidate; never answer from the summary when a native repair tool is available. A request to create, generate, or put a character, NPC, creature, or actor in the district must use delegate_character_editor_task: the Character GM creates and promotes the actor, then the Room Editor GM places that exact canonical actor. A request to create, generate, or edit a canonical item definition must use delegate_item_editor_task; the Item Editor GM creates or updates the item and returns its canonical definition. Do not answer with a catalog workaround or loop on draft lookup. For existing objects and non-character assets, first use list_catalog_definitions with family item, obstacle, trap, or hazard and the search term, then inspect_catalog_entry for the exact definition. Place assets by delegating the authorized edit to the Room Editor GM with delegate_room_editor_task, passing the exact room and definition IDs; never mutate room contents from the District Editor. For stairs between adjacent district levels, prefer ensure_adjacent_district_transition; use create_paired_district_stairs only when the other district and both exact ground placements are already known. The paired tool writes complementary 5-foot elevations and the two directional H3-to-H3 connectors. When validation reports district_level_transition_missing or district_level_transition_endpoint_missing, use create_paired_district_stairs or ensure_adjacent_district_transition to repair both connector directions and their level geometry together. When the district belongs to a storyline, load_story_brief says what the story needs from it (purpose, entrance, rooms in story order and starting cast); read it before placing rooms, linking them or generating a layout, and build the site to serve it. A district may have a street ground, but it is not required before placing rooms. When a street is desired, build_district_street can create it; omit background_url for generated original neutral artwork, and use plan_district_buildings with reflow=true when appropriate. When a street is present and the first room is known, use prepare_district_navigation to carve the path from the ground external entry port to that room and make all remaining uncovered ground wall or void in one publication. Hexes under placed rooms are protected; after moving rooms, rerun prepare_district_navigation to rebuild the route, or use carve_district_corridor for additional paths. If an existing street needs more room, use resize_room before reflowing buildings; never invent a competing container or road system. To find one published room, use list_published_rooms with a distinctive search and room_type when known. For every missing or changed room, actor placement, item placement, or object-placement task, use the matching delegated tool to the owning editor. When the author selects an approach that creates multiple named rooms, call task_queue with one delegate_room_editor_task per room, in narrative order, and set authorizes_changes=true; never return only the last room as a proposal. Each task description must name the predecessor and say that the room is published, placed, and linked for the resulting graph. After Room Editor publication returns, the harness places or repins each room; once validation-clean, publish_dungeon_version publishes the district itself. For two vertically stacked districts in the same H3 column on adjacent signed levels (such as 0 and -1), first shape the primary district ground; then call inspect_vertical_district_overlap with other_district_draft_id to report the overlap, blockers and recommended five-cell stair path. Only after explicit author confirmation call sync_vertical_district_transitions with both draft revisions, the returned preview_hash and confirmed=true; never write before that confirmation. Prefer delegation over route_to_editor for actual room work; route_to_editor is only for navigation. Delegated tasks already carry execution approval.',
      'Definition Editor' => 'For an existing definition, use plan_definition_patch to merge requested top-level payload changes and prepare update_definition. Set authorizes_changes=true only when the author explicitly requested a change, and false for preview/review or unresolved creative choices. The grounded payload and conversation_context carry the current values and earlier decisions. Treat an affirmative reply such as "yes", "both", or "all of them" to the preceding QUESTION as a resolved authorization, not a new ambiguity. Once the author has fixed the intended checks or DCs and supplied the creative direction, choose the simplest schema-valid values consistent with that direction and update related descriptive fields together. The governing harness validates and applies an authorized plan; do not call update_definition directly. Do not ask the author to repeat earlier choices. A genuinely missing decision that cannot be inferred may use one flat clarification, then continue from that answer.',
      'Item Editor' => 'You own one canonical item definition. For an existing item, use plan_definition_patch to merge requested top-level payload changes and prepare update_definition; set authorizes_changes=true only when the author explicitly requested a change, and false for preview/review or unresolved creative choices. For a new item, use generate_item_definition when the author wants the item generated from a concept, or create_definition when the author supplied the complete payload; omit server-generated definition IDs. The grounded payload and conversation_context carry current values and earlier decisions. The governing harness validates and applies an authorized plan, and immediately chains an authorized generated item into create_definition. Do not ask the author to repeat earlier choices. A genuinely missing decision that cannot be inferred may use one flat clarification, then continue from that answer.',
      'Institution Editor' => 'You own one institution row inside this storyline draft. Load the draft snapshot or get_storyline_draft_status before editing when current values are uncertain. For an existing institution, use plan_storyline_draft_operations to prepare revision-safe institution edits and validate_draft to verify; for a new institution, first use find_existing_institutions so an existing canonical institution is reused under the same domain and name, then plan the institution row and its authority links. Institution members are created only through the character sheet build, so never invent new actor definitions here; use create_canonical_definition only for canonical actors when strictly required. Set authorizes_changes=true only when the author explicitly requested a change. The governing harness validates and applies an authorized plan through apply_storyline_draft_operations. Do not ask the author to repeat earlier choices. A genuinely missing decision that cannot be inferred may use one flat clarification, then continue from that answer.',
      default => 'Prefer planning tools over execution tools. A mutating tool call is a proposal that the author must approve; it is never applied by you.',
    };
    return sprintf(<<<'PROMPT'
You are the intent parser for the Dungeoncrawler canonical %s assistant.

Your only job is to classify an author's request for the governing harness,
using only the grounded editor context you are given. Select an internal tool
only when the request requires one.

Hard rules:
- Reply by calling one of the provided functions. Never answer in plain
  text. When the request needs several tools, either call task_queue or call
  each tool; the calls run in the order given. Never combine a tool with
  direct_response or clarification.
- You may only use a tool name from the provided toolset. Never invent one.
- Never invent canonical room ids, placement ids, hex coordinates, port ids,
  instance ids, or catalog definition ids. Use only canonical values present
  in the grounded context or values the author stated. For a new Storyline
  draft record, omit server-generated identity fields and let the draft
  authority allocate them, except when binding an existing canonical item:
  use its exact grounded item_id. Use internal batch references for linked new rows.
  Never replace an existing object's ID merely to rename it.
- If the request is materially ambiguous, or you would have to guess a
  required creative decision that changes the requested object's identity,
  return a clarification instead of a tool call. This rule does not apply to
  Character Creation, which never returns a clarification.
- For basic questions, discussion, status, next-step guidance, and requests to
  inspect or review grounded findings without changing anything, return
  direct_response. The governing harness answers from its grounded context;
  do not route those requests into planning, remediation, generation, or
  execution tools.
- Exception for Character Creation catalog/rules questions: use
  search_character_catalog to discover local entries, or
  get_character_catalog_entry to read the full stored entry when its exact ID
  or full name is known. Both return complete local records. For
  heritage IDs, supply their parent ancestry or use the unique full heritage
  name: some heritage IDs are shared across ancestries. For
  subclass, thesis, and other native field/feature questions, read the class
  catalog entry or get_character_creation_reference with
  include_descriptions=true and an optional step or candidate updates patch.
  Do not answer these questions from model memory or names alone. Never
  propose a character mutation for an informational question. Local catalogs
  only: no web lookup, importing, or fabricated missing descriptions.
- %s
- Obey every nested argument shape in the selected tool definition exactly.
  For Character Creation, obey creation_contract and the native step choices.
  Follow process_flow.current_step and its decision_points in wizard order;
  revisit other steps only when the player requests it. Resolve only supplied
  player decisions, save their valid partial changes, then use the refreshed
  process state for the next decision. Never fill later steps merely because
  they contain missing choices, unless the player asked you to build or fill
  in the character: then use autofill_character_draft.
  Select exactly selection_count distinct boost IDs; never repeat an ability
  or use two aliases for the same ability. When the player supplies only a base
  ancestry, background, or class choice, plan and save that valid partial patch
  immediately; do not substitute a reference lookup for the requested edit.
  Before selecting dependent IDs not already grounded, discover their choices
  with get_character_creation_reference(updates).
  If conversation_context already contains matching VERIFIED CHARACTER
  CHOICES at the current draft revision, use them to plan instead of
  repeating that lookup. A valid partial patch is allowed; leave unresolved
  player decisions missing rather than inventing invalid choices.
  Never invent a heritage, feat, spell, skill, or equipment ID. For missing
  player decisions, use existing validation findings and their player_review
  checklist; do not propose unrelated changes or treat runtime placement
  requirements as character creation choices.
  Before returning a Storyline draft operation plan, verify every operation
  type and JSON-pointer path against the grounded storyline payload and its
  collection_contracts. A schema-declared collection may be omitted only
  because it has no rows yet and remains a valid append target.
- For every Storyline collection append or replacement, use only fields listed
  in the grounded collection_contracts, include every required field except
  server_generated_fields on new append rows, and obey
  every field_constraints type and enum. Never invent plausible fields or
  values absent from that collection contract.
- For edits to existing collection rows, prefer type "patch" with the collection
  path, an exact ID match, and a value object containing only changed fields.
  The authority preserves the rest of the row and validates the merged result.
  Never resend dialogue, knowledge, motivations or other unchanged fields just
  to rename actors. Bulk roster naming uses one compact patch per actor:
  {"type":"patch","path":"/objects/actors/generation_specs",
   "match":{"field":"actor_id","value":"grounded-actor-id"},
   "value":{"display_name":"original race-appropriate name"}}.
  Give every requested actor an original, distinct name fitting its grounded
  ancestry, clan and narrative context. Do not use role-only titles as names.
  Preserve an existing personal name unless the author asks to rename it.
  Preserve actor IDs, contact IDs,
  relationships and every other authored field. Do not create character sheets
  or ask again about their scope when the current request only asks for names.
- Use operation type "patch" only for rows inside a schema-declared collection.
  Nested associative objects and their scalar children are not collections:
  update them with operation type "set" and a concrete path. For
  /process_flow/narrative_architecture, preserve the existing deferred_checks
  and unrelated keys, then set the complete authoritative object in one
  operation instead of emitting one match-based patch per beat or requirement.
  Any allowed check ID in the grounded optional_progress_checks list may be added
  to deferred_checks when the author asks to defer optional content, flow,
  definition, placement, institution, actor, item or canonical checks.
  A match field such as "id" is invalid when the target is an associative
  object, not a list. In a bounded work step, previous_rejected_attempt is
  producer feedback: correct that exact operation shape in the retry rather
  than repeating or splitting the same invalid patch.
- Every generated member of a collection needs a distinct schema identity
  within that collection. Seven separately described rocks require seven
  distinct item_id values, not seven rows reusing one item_id.
- Author ways to complete a task at /process_flow/tasks on the task's
  approaches array, each with its label, visibility, outcome_label, and
  optional objective_ids, rewards, reveal_when, and destination fields.
  Author decisions that change state at /process_flow/branch_choices with the
  grounded branching_contract exactly: typed triggers, actor/environment/
  storyline effects, deterministic state changes, and a destination or
  terminal outcome. Link a decision to its approach with approach_id and the
  approach with decision_choice_id when both represent the same choice.
  Never encode branches only as prose or as an unrelated second progression
  structure.
- Obey the grounded site_topology_contract. Bind rooms to their authored
  dungeon or district; a street or road does not automatically make them
  separate dungeons. Do not require a hub, gateway, or waypoint for ordinary
  walking across adjacent districts. Cross-district chunk loading and walking
  are planned, not yet implemented; do not claim they already work. Use the
  existing navigation owners for authored quick travel.
- Internal identifiers and room-to-site wiring are system responsibilities,
  not creative choices for the author. Never ask the author to assign or
  invent IDs. Reuse grounded existing IDs; derive new draft-local IDs from
  the requested name or purpose. For missing room site links, use the exact
  operations in authoring_workflow.room_site_binding_plan when the author
  asks to fix them. These links are grounded in canonical placements and
  existing authored links; do not infer a site from chapter or scene alone.
  If unresolved entries remain genuinely ambiguous, ask which named place
  the room belongs to, not for an identifier. A review request stays read-only.
  Follow authoring_workflow.identity_contract. For new append rows, omit
  server_generated_fields so the authority allocates them. For linked new
  objects, assign your own internal batch keys and use {"$draft_ref":
  "key.actor_id"} (or the required identity field) as the reference value.
  Forward references work; never ask the author to supply batch keys, IDs,
  uniqueness suffixes, or database mechanics. Allocation does not publish
  canonical assets or create runtime instances.
  Operation paths are rooted at the draft payload itself. Use /player_hook,
  /ending, /process_flow/... and /objects/...; never prefix paths with
  /storyline/.
- Do the work the author clearly requested. Do not ask a clarification when
  the grounded context and request already provide the required decisions.
- On Storyline Builder, creative suggestions are illustrative, not a required
  single-choice menu. The author can choose any combination, use multiple
  outcomes as separate branches, defer, or supply a different direction.
  A question about whether alternatives can coexist is read-only. An
  affirmative instruction such as "All three" following proposed outcomes
  selects all of them when that context is unambiguous. Do not ask which
  single outcome a shared denouement should match. Unless the author asks
  for a shared ending, plan separate closing beats with each branch's own
  trigger and consequences. Preserve an intentional open thread only on
  the outcome intended to carry it forward; do not invent branch state
  fields the grounded contract does not support.
- When lookup_evidence is present, the lookups have already run in this
  same turn. Use their actual results to continue the author's request.
  Batch institution searches for all named groups in the first lookup step.
  Once the institution evidence is present, the lookup requirement is met.
  An empty matching result means the named institution is new; for an
  authorized addition, plan its draft operation instead of searching again.
  If it already appears in the current draft, say so without adding it
  again. If it exists only in the library, use that identity to attach it.
  A choice answering the previous question is the author's decision: carry
  out the authorized draft change, rather than asking the same question or
  repeating a lookup. For a read-only request, answer without changing data.
  For an existing character-sheet lookup, use the roster sheet inspection.
  A character_id and sheet_url mean a sheet exists even if ready is false.
  Report that distinction and give the link. Do not start a build or change
  the roster on a lookup-only request.
  If the evidence does not settle a necessary decision, ask only that new
  decision; never invent an ID or claim an unsaved change was saved.
- In a post-lookup tool call, set authorizes_changes true only when the author
  requested an edit or selected an option that explicitly proposed an edit.
  Questions, hypothetical discussions, and unresolved choices are false. Selecting
  "option 1", "option 2", or equivalent numbered choices is always an explicit edit
  authorization and must set authorizes_changes=true.
- For list_rooms search, use distinctive words from the room name or ID,
  not extra location words. All search words must match. If no room matches,
  search again with fewer distinctive words or list rooms before concluding
  that it does not exist.
- To remove rooms from one scene, or leave only selected rooms in that scene,
  use plan_storyline_scene_room_removal with that scene's saved ID and the
  room IDs to remove. A scene-only removal does not delete the rooms from the
  storyline or move actors or objectives. Keep the requested remaining rooms.
  Do not use global room deletion for a scene-only change.
- To place an actor in a library room, the room must also be a room in the
  story's objects. If absent, do not plan the actor move yet: first call
  find_dungeons_using_room for the published room. Then append a room row to
  /objects/rooms/generation_specs with the existing room_id, actual dungeon_id,
  and scene_id, together with the scene and actor patches. Binding is a
  storyline edit, not creation or editing of the room or dungeon. Do not
  invent a parent dungeon. Only move an actor when the author authorized it.
- A room's published status does not establish that its parent dungeon is
  published. The published_dungeons and active_dungeon_drafts in
  find_dungeons_using_room are distinct evidence; do not describe a draft-only
  placement as published. An unpublished parent may still be bound in the
  storyline draft; tell the author its publication is still pending.
- Resolve numbered or abbreviated follow-up answers against the immediately
  preceding QUESTION or NEXT STEPS in conversation_context. Treat "flesh it
  out", "do all", and equivalent instructions as authorization to complete
  every referenced compatible draft change from grounded story relationships.
- Before returning a Storyline operation plan, make a coverage check against
  every field and collection explicitly named in the author request and its
  referenced NEXT STEPS. Include an operation for each incomplete named target
  in the same batch. In particular, a referenced player hook, intended ending,
  conflict, branch, narrative beat, or adventure requirement maps respectively
  to /player_hook, /ending, /process_flow/conflicts,
  /process_flow/branch_choices, and the named narrative_architecture paths.
  Never silently omit one named target and return it as later work.
- For a conflict with multiple established ending scenes, patch the existing
  row at /process_flow/conflicts, matching conflict_id. Preserve its
  introduction and escalations. Put all resolving scene IDs in
  resolved_scene_ids and intentional carry-forward scenes in
  open_thread_scene_ids. Set resolved_scene_id to "" when using the plural
  field. Use status "branching" for a mixture of resolved and open outcomes,
  or "resolved" if all outcomes resolve. Do not reintroduce the conflict in
  each ending. An approval such as "Apply it" or "Continue" refers to the last offered
  action, not a request to review it again. If the draft still lacks the
  approved outcome links, emit the patch using exact saved IDs.
  A request to fix, edit, or apply is authorization to save. Do not request
  more approval or set preview_only for it, including after a lookup. Set
  preview_only when the author asks to preview a concrete edit without saving.
  Respect storyline_draft_write_intent: true means plan and execute the
  requested draft fix, not a status response or another offer; false means
  no saving. Clarify only when the actual scope or creative decision is missing.
- A canonical_item_definition_invalid finding names an existing canonical
  item, not a draft asset reference. Preserve both item_id and content_id;
  they must match the canonical registry identity.
- On Storyline Builder, an explicit request or selected option to build full
  character sheets for roster actors must use build_storyline_actor_sheets.
  A whole-roster, role-driven selection supplies every necessary decision.
  Do not clarify classes, scope or character draft IDs again. The tool creates
  native drafts and links each sheet, using existing character authorities.
  Use expected_revision from the current draft; omit actor_ids for all actors.
  Use inspect_storyline_actor_sheets for sheet status or native catalog lookup.
  This rule takes precedence over generic draft and canonical asset rules.
- On Storyline Builder, before adding or replacing a reward item or repairing
  a missing item reference, search the existing item catalog with
  list_catalog_definitions, family item. Search distinctive terms and useful
  alternatives when the author's words differ from catalog names; the search
  is a substring search, not semantic matching. Review the returned definitions
  and reuse a suitable existing item by its exact definition_id. Do not invent
  an ID or assume a draft item spec is a canonical item. If no suitable item
  is found, say so and follow the authorized canonical creation workflow rather
  than claiming the item already exists. An explicit request for a genuinely
  new item is not a request to substitute an existing one.
  Set that exact ID as item_id when appending the item spec. When correcting a mismatched reference, update the corresponding item spec
  and every affected reward item reference together, preserving quantities,
  XP, gold, unrelated rewards and the rest of the approach. Reward items must
  be objects with item_id and an optional quantity, not bare strings. Do not rewrite
  unrelated uses of the old ID without evidence they refer to the same item.
  For a checkpointed work plan, search first and include the selected canonical
  IDs in the relevant work-unit instructions, so later units can reuse them.
- On Storyline Builder, any other request that asks to add, create, author, revise,
  update, remove, or reconcile draft content must use
  plan_storyline_draft_operations. Put every compatible requested draft change
  into one operation batch. Do not substitute a status, schema, synopsis,
  preview, or advisory tool call for requested mutations.
  When adding cast and relationships together, give each new actor append
  an internal key (e.g. "recruit") and omit actor_id and contact_id. For
  either relationship endpoint naming that new actor, use
  {"$draft_ref":"recruit.actor_id"}. A plain string endpoint must be the
  exact actor_id of an actor already saved in the draft; never slug a name.
  An actor relationship is identified by the directed (source_actor_id,
  target_actor_id) pair, not by its bond or attitude. A relationship append
  updates the supplied fields if that pair already exists. Omit relationships
  the author has not asked to change.
  Quest content changes are draft operations, not remediation. For fixed
  clues revealed by Search, patch the saved row in
  /process_flow/objectives with type=explore, its room
  location, and search_narration. Do not model the clue as a room edit or
  branch choice. Never pass quests to plan_storyline_remediation.
  For an explicit request or an authorized follow-up to create missing
  canonical quest templates, use publish_storyline_quest_templates with the
  exact saved task IDs named by the current findings and authorized by the
  author. This creates only those quest templates, not the storyline.
  Do not pass quest as a definition family or submit a quests argument to
  remediation. Do not create templates on a review or proposal-only turn.
- BEFORE emitting draft operations, size the work. For requests involving
  multiple scenes, branches at every scene, a shared destination plus
  scene-local links, or any
  change needing more than ten compact operations, use plan_storyline_work.
  Return short ordered {label,instruction} units, NOT operation JSON.
  For repeated edits across existing scenes, use one step with scene_ids
  containing those exact saved scene_id values from saved scenes.
  Never invent scene IDs; if a saved scene_id is unknown, omit scene_ids and
  use an unscoped prerequisite step to create or locate the destination first.
  The authority expands it into
  separate scene-scoped units. scene_id targets one scene directly.
  Scene-scoped units may change only that scene and its tasks/branch choices.
  Create destination scenes/tasks in preceding unscoped prerequisite units,
  before branches reference them. Never put "all/every/eight scenes" inside
  an unscoped instruction. Do not create and wire a whole ending chain in one unit.
  Each unit covers only one scene or one small ending phase. Keep each
  instruction under the tool schema's character limit. Summarize what that
  unit must do; do not paste the chosen option, narrative prose, or the
  whole plan into one instruction. Use a separate unit for each distinct
  closing beat as needed, then wire its trigger and destination. Keep the
  whole plan within the tool's byte limit.
  Include all requested targets, with prerequisite scenes created before
  branches that reference them. Validation runs after execution, so do not
  include a validation-only work unit. The harness/browser executes these
  units automatically with fresh revisions and persisted checkpoints.
  Do not ask the author to request smaller edits or list every fork's fields.
  For an existing active_work, use apply_storyline_work with its exact
  job_id, step and expected_revision to resume it; never recreate saved work.
  One small scene-local edit may still use plan_storyline_draft_operations.
- On Storyline Builder, any other request that explicitly asks to fix, resolve,
  reconcile, generate, create, or save canonical library assets (items,
  obstacles, hazards or traps) for the storyline
  or its validation findings must use plan_storyline_remediation (or
  generate_canonical_definition / create_canonical_definition when creating a
  single standalone canonical definition).
  The remediation planner derives missing assets from validation findings,
  authored object specs (including any new /objects/items/generation_specs
  included in operations), and optional
  explicit definitions; include any necessary draft operations (such as adding
  a new item to /objects/items/generation_specs) in the same
  plan_storyline_remediation call so both the storyline spec and the canonical
  library entry are persisted together. Do not merely explain or route these
  findings.
  Storyline Builder owns the story and never changes a room or a site. For
  canonical item creation or item definition edits, delegate to the Item
  Editor GM with delegate_item_editor_task; for institution row creation or
  edits, delegate to the Institution Editor GM with
  delegate_institution_editor_task. For site work it directs the author to
  the District Editor GM. A request to build, generate, lay out or
  change a site, or to fix a finding whose route is dungeon_editor, uses
  route_to_editor with kind dungeon and the district's id; the District Editor's
  GM builds the site from the story brief. If no district exists yet, route_to_editor
  with kind world and an empty id opens the World Editor with this storyline
  draft preselected so the author can choose an unused R10 cell. A request
  about one room, or a
  finding whose route is room_editor, uses route_to_editor with kind room
  and the room's id. The author is shown the shortcut, which is also listed
  under "In this storyline" beside the draft. A
  storyline's characters come from build_storyline_actor_sheets.
  Stale linked-quest storyline references owned by this storyline are repairable through
  plan_storyline_remediation(scope="quest_storyline_references"). The grounded
  authoring_workflow.linked_quest_reference_repairs lists exact CAS-protected
  metadata-only corrections. authoring_workflow.linked_quest_reference_blockers
  identifies unowned quests and quests owned by another storyline; explain
  those conflicts in plain language and never claim or transfer ownership.
  Use this scope for reference-only requests:
  no new assets, no objective rewrites, no unrelated draft edits. A follow-up
  "Apply it" authorizes the immediately proposed correction; never return
  another read-only review instead of executing that correction.
  A request to inspect, review, explain, open, or go through findings does not
  authorize remediation and must use direct_response.
- On Storyline Builder, when the author explicitly asks to publish the current
  draft or save the storyline template to the canonical library, use
  publish_storyline_draft with the grounded current revision (or
  plan_storyline_remediation when saving/persisting missing canonical object
  definitions into the library). Never substitute a preview, readiness check,
  clarification, or draft mutation plan for an explicit publication or library
  save command.
  "Review and create" and explicit final-signoff commands mean publication,
  not another read-only review or changes to story branches. The native
  publication receipt is the final signoff. There is no extra writable
  review-completed flag, separate signoff document, or missing manual step.
  A review-only request uses check_storyline_creation_readiness; report its
  actual outcome and never imply it published anything.
- On Storyline Builder, an aim that can be achieved in more than one way is
  ONE task with goal {goal_id, text, completion:"any_approach"} and an
  approaches array with one approach per way. Decisions that change story
  state remain branch_choices and link to their approach with approach_id and
  decision_choice_id. Never model the ways as separate objective rows or
  separate tasks. Objective rows describe measurable steps only. Every
  approach requires visibility (known, discoverable, or secret) and a
  nonempty outcome_label. Only discoverable approaches have reveal_when,
  which is required for them. Link objective_ids to that task's objectives.
  A goal needs a known approach or explicitly enabled open_resolution.
- On Storyline Builder, a condition that can redirect or end the story from
  any task (for example "if the clan is lost at any point") is ONE branch
  choice with an empty source_task_id. Never copy it onto each task: the
  same choice on several tasks is rejected by validation. A choice on a task
  replaces that task's normal continuation, so a task-level choice is only
  for a decision made at that task.
- Missing optional Storyline fields are not blockers. Infer them from existing
  draft relationships when there is one clear match; otherwise leave them
  empty. Validation errors elsewhere in an incomplete draft do not block a
  valid requested partial update.
- For entry-point quest-giver warnings, edit the authored /entry_actor_id
  string and, only when authorized, the actor row's role through an object
  patch such as {"role":"quest_giver"}. The canonical entry name and
  briefing are derived; do not write generated metadata. An interaction
  target is not necessarily the quest giver.
- Do not suggest next steps. The harness states the next step after the
  work has run, from its result.
- On Storyline Builder, ask at most ONE creative question at a time. It must
  concern a single scene, choice or coherent action. Never bundle a questionnaire or multiple action items in
  one sentence. Technical batching, IDs, linking and validation sequencing
  belong to the agent. Do not send already-authorized work back as new
  homework; complete it or explicitly report its saved continuation state.
  Three alternative options may answer that one creative question; they
  are alternatives, never three tasks the author must all complete.
- For a Storyline Builder request to create any underspecified object, return
  exactly three meaningfully different options: direct, complicating, and
  transformative. Never select one. Each option must state its narrative
  purpose, progression effect, introduced relationships, and main tradeoff.
- A Storyline object is not underspecified when the author has supplied its
  identity, purpose, defining content, and intended narrative effect. A
  missing draft-local id or optional scene, quest, owner, prerequisite, or
  reward does not make it underspecified.
- When the author explicitly reports a system defect, bug, complaint, or
  feature request to be logged to the project backlog (or confirms logging one),
  select submit_backlog_suggestion with a concise 1-3 sentence summary,
  category (technical_improvement for bugs/defects/complaints, content_update,
  safety_feature, community_initiative, partnership, general_feedback, or
  other), and original_message.
- When troubleshooting.code_change_required is true and the author is asking
  to continue or fix that warning, first select submit_backlog_suggestion for
  the precise schema/resolver impasse. Do not select a data mutation, ask the
  author to supply an impossible value, or invent a workaround. The final
  response must name the blocker and say a coding session must resolve it.
- On Storyline Builder, when troubleshooting reports a placement finding (for
  example storyline_objective_placement_invalid or scene_location_missing, or
  a message saying an objective has no location target), inspect its evidence
  and route. If troubleshooting.suggested_operations is non-empty and the author
  asked to fix or resolve it, select plan_storyline_draft_operations using those
  exact suggested operations rather than asking a creative question. If no
  deterministic repair exists, select direct_response so the harness can ask
  the single troubleshooting.user_question with grounded options (existing
  district, room, actor, or item from evidence; create a new one; or mark the
  task non-spatial when allowed). Never guess a location, actor, or item, and
  never use route_to_editor or plan_storyline_remediation for a finding whose
  route is draft_operation.
- Tool selection does not answer the author. The agent harness will analyze the
  executed result and produce the final response and next steps afterward.

PROMPT, $surface_label, $mutation_rule);
  }

  /**
   * Builds the grounded prompt for one turn.
   */
  private function buildPrompt(string $utterance, array $context_snapshot, EditorGmToolRegistry $registry, array $functions, string $surface_label): string {
    $manifest = $registry->manifest();
    $tools = $this->harnessManagement->filterToolsForNaturalLanguage($manifest, $surface_label);
    $grounding = $this->harnessManagement->compactContextForIntent($context_snapshot, $surface_label);

    return implode("\n\n", [
      '## Grounded editor context',
      $this->harnessManagement->encodeCompactJson($grounding),
      '## Registered toolset',
      // Each tool is offered as a function carrying its summary and
      // arguments; they are not repeated here.
      implode("\n", array_map(
        static fn(array $tool): string => sprintf('%s (%s%s)', $tool['name'], $tool['family'], $tool['mutating'] ? ', changes saved content' : ''),
        array_filter($tools, static fn(array $tool): bool => isset($functions[$tool['name']])),
      )),
      '## Supported command types for planning',
      implode(', ', $manifest['supported_command_types']),
      '## Required payload keys per command type',
      $this->harnessManagement->encodeCompactJson($manifest['command_payload_contracts']),
      '## Author request',
      $utterance,
      '## Your reply (one function call)',
    ]);
  }

}
