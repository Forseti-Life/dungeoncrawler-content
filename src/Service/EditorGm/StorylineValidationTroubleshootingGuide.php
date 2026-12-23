<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

/**
 * Converts one existing validation finding into a scoped GM work packet.
 */
final class StorylineValidationTroubleshootingGuide {

  private const RESOLVERS = [
    'generic',
    'storyline_quest_goal',
    'storyline_linked_quest',
    'storyline_entry_quest_giver',
    'storyline_quest_objective',
    'storyline_choice_reward',
    'storyline_dependency_blocker',
    'storyline_actor_materialization',
    'storyline_actor_home',
    'storyline_chapter_reference',
    'storyline_actor_sheet',
    'storyline_entry_broker',
    'storyline_objective_placement',
    'editor_route',
  ];

  private static ?array $registry = NULL;

  /**
   * Builds a packet for the first blocking error or current open warning.
   */
  public static function packet(array $payload, array $validation, array $status): array {
    $selected_message = trim((string) ($status['first_open_warning'] ?? ''));
    [$stage, $finding] = self::selectedFinding($validation, $selected_message);
    if ($stage === []) {
      return [];
    }
    $registry = self::registry();
    $registered_finding = isset($registry['findings'][$finding['code'] ?? '']);
    $entry = self::entry($finding, $stage);
    $route = (string) ($entry['route'] ?? $stage['route'] ?? 'unclassified');
    $route_owner = self::registry()['routes'][$route] ?? [];
    $packet = [
      'finding' => $finding === [] ? [
        'message' => $selected_message,
        'severity' => 'warning',
      ] : $finding,
      'stage' => (string) ($stage['stage'] ?? ''),
      'route' => $route,
      'owner' => (string) ($route_owner['owner'] ?? self::ownerForRoute($route)),
      'tool' => (string) ($route_owner['tool'] ?? ''),
      'resolver' => (string) ($entry['resolver'] ?? 'generic'),
      'verification' => (string) ($entry['verification'] ?? 'selected_code'),
      'code_change_required' => FALSE,
      'coding_handoff' => [],
      'scope_rule' => 'Resolve this finding and other findings on the same owning row only. Do not discuss or edit unrelated warnings.',
    ];
    if (!$registered_finding && ($entry['resolver'] ?? 'generic') === 'generic') {
      $packet['user_action'] = 'Explain the actual finding and inspect the owning data or contract. An unregistered resolver alone does not establish a code defect; do not make unsupported changes.';
    }
    if (($finding['code'] ?? '') === 'quest_metadata_default_used'
      || ($finding['code'] ?? '') === 'quest_metadata_invalid') {
      $task_id = trim((string) (
        $finding['task_id']
        ?? $finding['entity_id']
        ?? $finding['object_ref']['id']
        ?? ''
      ));
      $tasks = array_values(array_filter(
        (array) ($payload['process_flow']['tasks'] ?? []),
        static fn(mixed $task): bool => is_array($task)
          && ($task['task_id'] ?? '') === $task_id,
      ));
      $task = count($tasks) === 1 ? $tasks[0] : NULL;
      $goal = is_array($task['goal'] ?? NULL)
        ? trim((string) ($task['goal']['text'] ?? ''))
        : trim((string) ($task['goal_text'] ?? ''));
      $recommended = [
        'quest_type' => 'module_story',
        'level_min' => 1,
        'level_max' => 1,
        'estimated_duration_minutes' => 15,
        'tags' => [],
        'prerequisites' => [],
        'rewards' => ['xp' => 25, 'gold' => 0, 'items' => []],
        'gm_notes' => $goal !== ''
          ? "Complete the task by achieving: {$goal}"
          : 'Complete the task through its authored approach.',
      ];
      $packet['resolver'] = 'storyline_quest_metadata';
      $packet += [
        'object' => [
          'type' => 'storyline_task',
          'id' => $task_id,
          'goal' => $goal,
          'current_metadata' => is_array($task['quest_metadata'] ?? NULL)
            ? $task['quest_metadata']
            : [],
          'recommended_metadata' => $recommended,
        ],
        'editable' => [
          'tool' => 'plan_storyline_draft_operations',
          'path' => '/process_flow/tasks',
          'match' => ['field' => 'task_id', 'value' => $task_id],
          'fields' => ['quest_metadata'],
        ],
        'resolver' => 'storyline_quest_metadata',
        'user_action' => 'Task quest metadata is missing or invalid. Recommend the grounded setup shown in object.recommended_metadata, or ask for changes to level, duration, rewards, prerequisites or story impact. Apply only metadata for this task or shared quest_defaults; do not invent image, room or district requirements.',
        'verification_codes' => ['quest_metadata_default_used', 'quest_metadata_invalid'],
      ];
    }
    if (($entry['resolver'] ?? 'generic') === 'storyline_quest_goal') {
      $task_id = (string) ($finding['task_id'] ?? '');
      $tasks = array_values(array_filter(
        (array) ($payload['process_flow']['tasks'] ?? []),
        static fn(mixed $task): bool => is_array($task) && ($task['task_id'] ?? '') === $task_id,
      ));
      $objectives = array_values(array_filter(
        (array) ($payload['process_flow']['objectives'] ?? []),
        static fn(mixed $objective): bool => is_array($objective) && ($objective['task_id'] ?? '') === $task_id,
      ));
      $choices = array_values(array_filter(
        (array) ($payload['process_flow']['branch_choices'] ?? []),
        static fn(mixed $choice): bool => is_array($choice) && ($choice['source_task_id'] ?? '') === $task_id,
      ));
      $packet += [
        'object' => [
          'type' => 'storyline_task_goal',
          'id' => $task_id,
          'task' => $tasks[0] ?? NULL,
          'objectives' => $objectives,
          'choices' => $choices,
        ],
        'editable' => [
          'tool' => 'plan_storyline_draft_operations',
          'paths' => ['/process_flow/tasks', '/process_flow/branch_choices'],
        ],
        'user_action' => 'Explain the specific goal error in plain language using this task, its approaches, and its objectives. An approach is a defined way to complete the goal; open resolution also allows unplanned ways. For a missing approach, suggest an existing objective as a possible known approach when it fits, but ask for the creative choice if unclear. Apply changes only when authorized; a task-level choice changes its continuation, so preserve the intended destination.',
        'verification_codes' => ['storyline_quest_goal_invalid'],
      ];
    }
    if (($entry['resolver'] ?? 'generic') === 'storyline_linked_quest') {
      $quest_id = (string) ($finding['quest_id'] ?? '');
      $owned_tasks = array_values(array_filter(
        (array) ($payload['process_flow']['tasks'] ?? []),
        static fn(mixed $task): bool => is_array($task) && ($task['task_id'] ?? '') === $quest_id,
      ));
      $packet['object'] = [
        'type' => 'linked_quest',
        'id' => $quest_id,
        'current_draft_task' => count($owned_tasks) === 1,
      ];
      if (count($owned_tasks) === 1) {
        $packet['route'] = 'quest_template_publication';
        $packet['owner'] = 'StorylineAuthoringDraftService';
        $packet['tool'] = 'publish_storyline_quest_templates';
      }
      $pin_unavailable = ($finding['code'] ?? '') === 'linked_quest_pin_unavailable';
      if ($pin_unavailable) {
        $version = trim((string) ($finding['version'] ?? ''));
        $packet['object']['pinned_version'] = $version !== '' ? $version : NULL;
        $packet['user_action'] = count($owned_tasks) === 1
          ? 'This quest is a task in the current draft, but the storyline link still points at a stale draft-owned quest ID or unpinned record. Save and revalidate the draft so draft-owned quest links are rebuilt to the current task quest, then publish. If a specific published version is unavailable, republish that quest or update the link to an available version. Do not invent a quest or version.'
          : 'This external linked quest does not have an available pinned canonical version. Inspect the quest reference and its published versions, then update the pin to an available version or republish the quest only when authorized; otherwise ask the author how to proceed. Do not invent a quest or version.';
      }
      else {
        $packet['user_action'] = count($owned_tasks) === 1
          ? 'This quest is a task in the current draft. It may not exist canonically before publication. Storyline publication creates task quest records; the authorized publish_storyline_quest_templates tool can create selected task records separately after blocking validation errors are resolved. Neither action is authorized by a request to explain the warning.'
          : 'This quest is not a task in the current draft. Inspect the reference and its canonical owner; do not assume current-draft publication creates it or invent a replacement.';
      }
      $packet['verification_codes'] = ['linked_quest_template_missing', 'linked_quest_pin_unavailable'];
    }
    if (($entry['resolver'] ?? 'generic') === 'storyline_entry_quest_giver') {
      $actors = array_values(array_filter(
        (array) ($payload['objects']['actors']['generation_specs'] ?? []),
        'is_array',
      ));
      $givers = array_values(array_filter($actors, static fn(array $actor): bool =>
        ($actor['role'] ?? '') === 'quest_giver'
        && trim((string) ($actor['actor_id'] ?? '')) !== ''
        && trim((string) ($actor['display_name'] ?? '')) !== ''
      ));
      $packet['object'] = [
        'type' => 'storyline_entry_point',
        'id' => 'entry_point',
        'entry_actor_id' => (string) ($payload['entry_actor_id'] ?? ''),
        'actors' => $actors,
        'quest_giver_candidates' => $givers,
      ];
      $packet['editable'] = [
        'tool' => 'plan_storyline_draft_operations',
        'paths' => ['/entry_actor_id', '/objects/actors/generation_specs'],
      ];
      $packet['user_action'] = 'The entry actor ID is an authored string; the canonical name and briefing are derived from that actor. If exactly one named actor is already a quest giver and no entry actor is selected, set /entry_actor_id to that actor ID. Otherwise explain what is missing and resolve the intended quest giver with the author; do not assume an interaction target gives the quest. If authorized to change an actor role, patch its actor row with an object such as {"role":"quest_giver"}, not a string. Never edit generated canonical metadata directly.';
      $packet['verification_codes'] = ['storyline_entry_quest_giver_missing'];
    }
    if (($entry['resolver'] ?? 'generic') === 'storyline_quest_objective'
      && ($finding['entity_type'] ?? '') === 'storyline_quest_objective') {
      $packet += self::objectivePacket(
        $payload,
        $validation,
        $finding,
        $stage,
        array_values((array) ($entry['fields'] ?? [])),
      );
    }
    if (($entry['resolver'] ?? 'generic') === 'storyline_choice_reward') {
      $approach_id = $finding['approach_id'] ?? NULL;
      $task_id = $finding['task_id'] ?? NULL;
      $tasks = array_values(array_filter(
        (array) ($payload['process_flow']['tasks'] ?? []),
        static fn(mixed $task): bool => is_array($task)
          && ($task['task_id'] ?? NULL) === $task_id,
      ));
      $matches = count($tasks) === 1 ? array_values(array_filter(
        (array) ($tasks[0]['approaches'] ?? []),
        static fn(mixed $approach): bool => is_array($approach)
          && ($approach['approach_id'] ?? NULL) === $approach_id,
      )) : [];
      if (!is_string($approach_id) || $approach_id === '' || !is_string($task_id) || $task_id === ''
        || count($matches) !== 1) {
        throw new \UnexpectedValueException('storyline_choice_reward_finding_identity_invalid');
      }
      $packet += [
        'object' => [
          'type' => 'task_approach',
          'id' => $approach_id,
          'task_id' => $task_id,
          'current_approach' => $matches[0],
        ],
        'editable' => [
          'path' => '/process_flow/tasks',
          'match' => ['fields' => ['task_id' => $task_id]],
          'fields' => ['approach'],
          'tool' => 'plan_storyline_draft_operations',
        ],
        'user_action' => 'For an author-requested repair, use plan_storyline_choice_reward_repair with the saved task and approach IDs. It converts item IDs to item objects and fills missing fields without changing explicit values. Preserve the requested items. Preserve the rest of the approach, state the amounts used, then revalidate. Invalid explicit values need author direction.',
        'verification_codes' => ['approach_rewards_invalid'],
      ];
    }
    if (($entry['resolver'] ?? 'generic') === 'storyline_dependency_blocker') {
      $packet['code_change_required'] = TRUE;
      $packet['coding_handoff'] = [
        'required' => TRUE,
        'reason' => 'Pinned storyline object composition is not implemented.',
        'scope' => 'Implement and verify publication attestation and pinned campaign composition; do not remove or rewrite the dependency as a workaround.',
        'defect_tool' => 'submit_backlog_suggestion',
        'user_action' => 'Explain that the dependency cannot yet be published or used in a campaign.',
      ];
      $packet['user_action'] = 'Explain that the dependency is saved but cannot yet be published or used in a campaign; do not change the story to bypass this limitation.';
    }
    if (($entry['resolver'] ?? 'generic') === 'editor_route') {
      $route_finding = $finding;
      $prerequisite = [];
      if (($finding['code'] ?? '') === 'DCV_AUTHORED_ROOM_NOT_IN_DISTRICT') {
        $missing_room = self::findRelatedFinding(
          $validation,
          'DCV_CANONICAL_ROOM_MISSING',
          (string) ($finding['room_id'] ?? ''),
        );
        if ($missing_room !== []) {
          $route_finding = $missing_room;
          $prerequisite = [
            'selected_error' => $finding['message'],
            'reason' => 'The reusable room must exist canonically before the District Editor can place it.',
          ];
        }
      }
      $packet['object'] = [
        'type' => (string) ($route_finding['entity_type'] ?? 'object'),
        'id' => (string) ($route_finding['entity_id'] ?? ''),
      ];
      $packet['prerequisite'] = $prerequisite;
      $packet['editor_route'] = [
        'tool' => 'route_to_editor',
        'arguments' => [
          'kind' => (string) ($route_finding['entity_type'] ?? ''),
          'id' => (string) ($route_finding['entity_id'] ?? ''),
        ],
      ];
      $packet['user_action'] = 'Open the owning editor and have its GM create or update this canonical object, then return to revalidate.';
    }
    if (($entry['resolver'] ?? 'generic') === 'storyline_actor_materialization'
      && ($finding['entity_type'] ?? '') === 'storyline_actor_materialization') {
      $packet += self::actorMaterializationPacket($payload, $finding, $entry);
    }
    if (($entry['resolver'] ?? 'generic') === 'storyline_actor_home') {
      $packet += [
        'object' => [
          'type' => 'storyline_actor_home',
          'actors' => array_values((array) ($finding['actors'] ?? [])),
        ],
        'editable' => [
          'path' => '/objects/actors/generation_specs',
          'fields' => ['affiliations'],
          'tool' => 'plan_storyline_draft_operations',
        ],
        'evidence' => [
          'available_institutions' => array_values((array) ($payload['objects']['institutions'] ?? [])),
        ],
        'user_question' => 'Which named actor, and which place or kin institution, should be linked as that actor’s home?',
        'verification_codes' => ['actor_home_missing'],
      ];
    }
    if (($entry['resolver'] ?? 'generic') === 'storyline_chapter_reference') {
      $packet += self::chapterReferencePacket($payload, $validation, $finding);
    }
    if (($entry['resolver'] ?? 'generic') === 'storyline_actor_sheet') {
      $actor_ids = [];
      foreach (self::validationFindings($validation) as $actor_finding) {
        if (($actor_finding['code'] ?? '') === 'actor_sheet_missing'
          && trim((string) ($actor_finding['actor_id'] ?? '')) !== '') {
          $actor_ids[] = (string) $actor_finding['actor_id'];
        }
      }
      $packet += [
        'object' => [
          'type' => 'storyline_actor_roster',
          'actor_ids' => array_values(array_unique($actor_ids)),
        ],
        'editable' => [
          'tool' => 'build_storyline_actor_sheets',
          'fields' => [],
          'actor_ids' => array_values(array_unique($actor_ids)),
        ],
        'user_action' => 'Build and link the selected roster character sheets with the native sheet authority, then revalidate.',
        'verification_codes' => ['actor_sheet_missing'],
        'code_change_required' => FALSE,
        'coding_handoff' => [],
      ];
    }
    if (($entry['resolver'] ?? 'generic') === 'storyline_objective_placement') {
      $packet += self::objectivePlacementPacket($payload, $finding, $entry);
    }
    $code = (string) ($finding['code'] ?? '');
    if (in_array($code, [
      'institution_leader_missing',
      'institution_leader_unknown',
      'institution_leader_not_member',
      'institution_seat_missing',
      'institution_seat_unknown',
    ], TRUE)) {
      $institution_id = trim((string) ($finding['institution_id'] ?? ''));
      $institutions = array_values(array_filter(
        (array) ($payload['objects']['institutions'] ?? []),
        static fn(mixed $row): bool => is_array($row) && ($row['institution_id'] ?? '') === $institution_id,
      ));
      $institution = $institutions[0] ?? [];
      $institution_name = trim((string) ($institution['name'] ?? $finding['display_name'] ?? $institution_id));
      $is_leader = str_starts_with($code, 'institution_leader_');
      if ($is_leader) {
        $cast = array_values(array_filter(
          (array) ($payload['objects']['actors']['generation_specs'] ?? []),
          'is_array',
        ));
        $leader_choices = [];
        foreach ($cast as $actor) {
          $actor_id = trim((string) ($actor['actor_id'] ?? ''));
          if ($actor_id === '') {
            continue;
          }
          $leader_choices[] = [
            'actor_id' => $actor_id,
            'name' => trim((string) ($actor['display_name'] ?? $actor['name'] ?? $actor_id)),
          ];
        }
        $current = trim((string) ($institution['leader_actor_id'] ?? ''));
        $suggested = '';
        foreach ($cast as $actor) {
          foreach ((array) ($actor['affiliations'] ?? []) as $affiliation) {
            if (is_array($affiliation)
              && ($affiliation['institution_id'] ?? '') === $institution_id
              && ($affiliation['standing'] ?? '') === 'leader') {
              $suggested = trim((string) ($actor['actor_id'] ?? ''));
              break 2;
            }
          }
        }
        $suggested = $suggested !== '' ? $suggested : (string) ($leader_choices[0]['actor_id'] ?? '');
        $packet += [
          'object' => [
            'type' => 'storyline_institution_leader',
            'institution_id' => $institution_id,
            'name' => $institution_name,
            'current_leader_actor_id' => $current,
            'available_cast' => $leader_choices,
            'suggested_leader_actor_id' => $suggested,
          ],
          'editable' => [
            'tool' => 'plan_storyline_draft_operations',
            'path' => '/objects/institutions',
            'match' => ['field' => 'institution_id', 'value' => $institution_id],
            'fields' => ['leader_actor_id'],
          ],
          'user_action' => $leader_choices === []
            ? "Institution '{$institution_name}' has no leader reference. Needed: a cast member who leads it. Recommendation: add the leader to the cast first, then set leader_actor_id; or defer this warning if the institution does not need an on-screen leader."
            : "Institution '{$institution_name}' has no valid leader reference. Needed: a cast member who leads it (for not_member, give that actor a leader affiliation to the institution). Recommendation: choose one of object.available_cast for leader_actor_id; if none fits, add the leader to the cast first; or defer this warning.",
          'verification_codes' => [
            'institution_leader_missing',
            'institution_leader_unknown',
            'institution_leader_not_member',
          ],
          'code_change_required' => FALSE,
          'coding_handoff' => [],
        ];
      }
      else {
        $places = [];
        foreach ((array) ($payload['objects']['dungeons']['generation_specs'] ?? []) as $district) {
          if (is_array($district) && trim((string) ($district['dungeon_id'] ?? '')) !== '') {
            $places[] = [
              'id' => (string) $district['dungeon_id'],
              'type' => 'district',
              'name' => trim((string) ($district['name'] ?? $district['dungeon_id'])),
            ];
          }
        }
        foreach ((array) ($payload['objects']['rooms']['generation_specs'] ?? []) as $room) {
          if (is_array($room) && trim((string) ($room['room_id'] ?? '')) !== '') {
            $places[] = [
              'id' => (string) $room['room_id'],
              'type' => 'room',
              'name' => trim((string) ($room['name'] ?? $room['room_id'])),
            ];
          }
        }
        $current = trim((string) ($institution['seat_id'] ?? ''));
        $packet += [
          'object' => [
            'type' => 'storyline_institution_seat',
            'institution_id' => $institution_id,
            'name' => $institution_name,
            'current_seat_id' => $current,
            'available_places' => $places,
            'suggested_seat_id' => (string) ($places[0]['id'] ?? ''),
          ],
          'editable' => [
            'tool' => 'plan_storyline_draft_operations',
            'path' => '/objects/institutions',
            'match' => ['field' => 'institution_id', 'value' => $institution_id],
            'fields' => ['seat_id'],
          ],
          'user_action' => $places === []
            ? "Institution '{$institution_name}' has no seat reference and the story has no district or placed room yet. Needed: a location where it is based. Recommendation: create or bind a district/room first, then set seat_id; or defer this warning if the institution needs no physical seat."
            : "Institution '{$institution_name}' has no valid seat reference. Needed: the district or placed room where it is based. Recommendation: set seat_id to one of object.available_places; if none fits, create the location first; or defer this warning.",
          'verification_codes' => ['institution_seat_missing', 'institution_seat_unknown'],
          'code_change_required' => FALSE,
          'coding_handoff' => [],
        ];
      }
    }
    if ($code === 'task_unlock_target_unknown') {
      $task_id = trim((string) ($finding['entity_id'] ?? $finding['task_id'] ?? ''));
      $path = (string) ($finding['path'] ?? '');
      $field = str_contains($path, 'unlocks_to') ? 'unlocks_to' : 'unlocks_after';
      $unknown = [];
      if (preg_match("/unknown\\s+{$field}\\s+task\\s+'([^']+)'/i", (string) ($finding['message'] ?? ''), $match)) {
        $unknown = array_values(array_filter(array_map('trim', explode(',', (string) $match[1]))));
      }
      $task_ids = [];
      foreach ((array) ($payload['process_flow']['tasks'] ?? []) as $task) {
        if (is_array($task) && trim((string) ($task['task_id'] ?? '')) !== '') {
          $task_ids[] = (string) $task['task_id'];
        }
      }
      $packet += [
        'object' => [
          'type' => 'storyline_task_unlock',
          'task_id' => $task_id,
          'field' => $field,
          'unknown_target_ids' => $unknown,
          'available_task_ids' => array_values(array_unique($task_ids)),
        ],
        'editable' => [
          'tool' => 'plan_storyline_draft_operations',
          'path' => "/process_flow/tasks/{$task_id}",
          'fields' => [$field],
        ],
        'user_action' => "Task '{$task_id}' has a {$field} entry that is not a single existing task ID. Needed: one or more existing task IDs from object.available_task_ids. Recommendation: replace the unknown value with matching task ID(s), one per list entry; if the intent is an OR/branch condition, express it with a branch choice instead; or remove the stale unlock.",
        'verification_codes' => ['task_unlock_target_unknown'],
        'code_change_required' => FALSE,
        'coding_handoff' => [],
      ];
    }
    if ($code === 'task_failure_strands_story') {
      $task_id = trim((string) ($finding['task_id'] ?? $finding['entity_id'] ?? ''));
      $tasks = array_values(array_filter(
        (array) ($payload['process_flow']['tasks'] ?? []),
        static fn(mixed $task): bool => is_array($task) && trim((string) ($task['task_id'] ?? '')) !== '',
      ));
      $candidates = [];
      foreach ($tasks as $task) {
        $candidate_id = (string) $task['task_id'];
        if ($candidate_id !== $task_id) {
          $candidates[] = [
            'task_id' => $candidate_id,
            'label' => trim((string) ($task['title'] ?? $task['name'] ?? $candidate_id)),
          ];
        }
      }
      $suggested = [
        'source_task_id' => NULL,
        'trigger' => [
          'when' => [
            'subject_type' => 'task',
            'subject_id' => $task_id,
            'measure' => 'failed',
          ],
        ],
        'suggested_follow_up_task_id' => (string) ($candidates[0]['task_id'] ?? ''),
      ];
      $packet += [
        'object' => [
          'type' => 'storyline_task_failure_continuation',
          'task_id' => $task_id,
          'missing_choice' => $suggested,
          'candidate_follow_up_tasks' => $candidates,
        ],
        'editable' => [
          'tool' => 'plan_storyline_draft_operations',
          'path' => '/process_flow/branch_choices',
          'fields' => ['source_task_id', 'trigger', 'effects'],
        ],
        'suggested_operations' => [[
          'type' => 'append',
          'path' => '/process_flow/branch_choices',
          'value' => $suggested,
        ]],
        'user_action' => "Escort task '{$task_id}' can fail, and failure currently leads nowhere. Needed: a storyline-wide choice (source_task_id: null) whose trigger is when {subject_type: task, subject_id: {$task_id}, measure: failed}, leading to a follow-up task. Recommendation: add that choice targeting one of object.candidate_follow_up_tasks; or defer this warning if a dead-end failure is acceptable in play.",
        'verification_codes' => ['task_failure_strands_story'],
        'code_change_required' => FALSE,
        'coding_handoff' => [],
      ];
    }
    if ($code === 'orphan_reference') {
      $kind = trim((string) ($finding['entity_type'] ?? 'object'));
      $id_value = trim((string) ($finding['entity_id'] ?? ''));
      $path = (string) ($finding['path'] ?? '');
      $available = [];
      foreach (match ($kind) {
        'task' => (array) ($payload['process_flow']['tasks'] ?? []),
        'scene' => (array) ($payload['process_flow']['scenes'] ?? []),
        'objective' => (array) ($payload['process_flow']['objectives'] ?? []),
        'actor' => (array) ($payload['objects']['actors']['generation_specs'] ?? []),
        'institution' => (array) ($payload['objects']['institutions'] ?? []),
        default => [],
      } as $row) {
        if (!is_array($row)) {
          continue;
        }
        $row_id = trim((string) ($row[$kind . '_id'] ?? $row['task_id'] ?? $row['scene_id'] ?? $row['objective_id'] ?? $row['actor_id'] ?? $row['institution_id'] ?? $row['id'] ?? ''));
        if ($row_id !== '') {
          $available[] = $row_id;
        }
      }
      $packet += [
        'object' => [
          'type' => 'storyline_orphan_reference',
          'reference_type' => $kind,
          'referenced_id' => $id_value,
          'path' => $path,
          'available_ids' => array_values(array_unique($available)),
        ],
        'editable' => [
          'tool' => 'plan_storyline_draft_operations',
          'path' => $path,
          'fields' => ['target_id'],
        ],
        'user_action' => "The {$kind} reference '{$id_value}' at {$path} no longer exists in this draft. Needed: point it at a current {$kind} or remove it. Recommendation: choose a matching ID from object.available_ids, or recreate the missing {$kind} if it should still exist, then revalidate.",
        'verification_codes' => ['orphan_reference'],
        'code_change_required' => FALSE,
        'coding_handoff' => [],
      ];
    }
    if ($code === 'storyline_institution_flow_unlinked') {
      $institution_id = trim((string) ($finding['institution_id'] ?? ''));
      $institution_name = trim((string) ($finding['display_name'] ?? $institution_id));
      $scene_ids = [];
      foreach ((array) ($payload['process_flow']['scenes'] ?? []) as $scene) {
        if (is_array($scene) && trim((string) ($scene['scene_id'] ?? '')) !== '') {
          $scene_ids[] = (string) $scene['scene_id'];
        }
      }
      $task_ids = [];
      foreach ((array) ($payload['process_flow']['tasks'] ?? []) as $task) {
        if (is_array($task) && trim((string) ($task['task_id'] ?? '')) !== '') {
          $task_ids[] = (string) $task['task_id'];
        }
      }
      $packet += [
        'object' => [
          'type' => 'storyline_institution_flow',
          'institution_id' => $institution_id,
          'name' => $institution_name,
          'available_scene_ids' => $scene_ids,
          'available_task_ids' => $task_ids,
        ],
        'editable' => [
          'tool' => 'plan_storyline_draft_operations',
          'path' => '/objects/institutions',
          'match' => ['field' => 'institution_id', 'value' => $institution_id],
          'fields' => ['description', 'purpose'],
        ],
        'user_action' => "Institution '{$institution_name}' is in the cast's world but is not connected to the story flow. Needed: a reason it matters. Recommendation: reference it from a scene, task, or actor interaction in the flow (available scenes/tasks are in object), or explicitly mark it as background worldbuilding so it needs no flow role.",
        'verification_codes' => ['storyline_institution_flow_unlinked'],
        'code_change_required' => FALSE,
        'coding_handoff' => [],
      ];
    }
    if (($entry['resolver'] ?? 'generic') === 'storyline_entry_broker') {
      $primary_actor_id = trim((string) ($payload['entry_actor_id'] ?? $finding['primary_quest_giver_id'] ?? ''));
      $broker_ids = [];
      foreach ((array) ($payload['objects']['actors']['generation_specs'] ?? []) as $actor) {
        if (is_array($actor)
          && ($actor['role'] ?? '') === 'broker'
          && trim((string) ($actor['actor_id'] ?? '')) !== $primary_actor_id) {
          $broker_ids[] = trim((string) $actor['actor_id']);
        }
      }
      $broker_ids = array_values(array_unique(array_filter($broker_ids)));
      $direct = $broker_ids === [];
      $broker_id = $direct ? '' : $broker_ids[0];
      $packet += [
        'object' => [
          'type' => 'storyline_entry_point',
          'id' => 'entry_point',
          'primary_actor_id' => $primary_actor_id,
        ],
        'editable' => [
          'tool' => 'plan_storyline_draft_operations',
          'fields' => ['entry_broker_id', 'entry_introduction_path'],
        ],
        'suggested_values' => [
          'entry_broker_id' => $broker_id,
          'entry_introduction_path' => $direct ? 'direct' : 'brokered',
        ],
        'suggested_operations' => [
          [
            'type' => 'set',
            'path' => '/entry_broker_id',
            'value' => $broker_id,
          ],
          [
            'type' => 'set',
            'path' => '/entry_introduction_path',
            'value' => $direct ? 'direct' : 'brokered',
          ],
        ],
        'user_action' => $direct
          ? 'Use direct introduction because the only would-be broker is the primary quest giver.'
          : 'Use the one distinct broker actor on the roster.',
        'verification_codes' => [
          'DCV_STORYLINE_ENTRY_BROKER_REQUIRED',
          'DCV_STORYLINE_ENTRY_BROKER_UNKNOWN',
          'DCV_STORYLINE_ENTRY_BROKER_ROLE',
        ],
        'code_change_required' => FALSE,
        'coding_handoff' => [],
      ];
    }
    return $packet;
  }

  private static function validationFindings(array $validation): array {
    $findings = [];
    foreach ((array) ($validation['stages'] ?? []) as $stage) {
      foreach ((array) ($stage['findings'] ?? []) as $finding) {
        if (is_array($finding)) {
          $findings[] = $finding;
        }
      }
    }
    return $findings;
  }

  private static function chapterReferencePacket(array $payload, array $validation, array $finding): array {
    $unknown_chapter_id = trim((string) ($finding['chapter_id'] ?? ''));
    $canonical_chapter_id = trim((string) ($finding['canonical_chapter_id'] ?? ''));
    $related = self::chapterReferenceFindings($validation);
    foreach ($related as $related_finding) {
      if ($unknown_chapter_id === '') {
        $unknown_chapter_id = trim((string) ($related_finding['chapter_id'] ?? ''));
      }
      if (
        $canonical_chapter_id === ''
        && trim((string) ($related_finding['chapter_id'] ?? '')) === $unknown_chapter_id
      ) {
        $canonical_chapter_id = trim((string) ($related_finding['canonical_chapter_id'] ?? ''));
      }
      if ($canonical_chapter_id !== '' && $unknown_chapter_id !== '') {
        break;
      }
    }
    if ($unknown_chapter_id === '' || $canonical_chapter_id === '' || $unknown_chapter_id === $canonical_chapter_id) {
      return [
        'code_change_required' => TRUE,
        'coding_handoff' => [
          'required' => TRUE,
          'reason' => 'The chapter-reference family does not provide one canonical chapter and one invalid reference value.',
          'scope' => 'Expose an explicit canonical_chapter_id and chapter_id on the validation finding; do not guess or mutate draft data.',
          'defect_tool' => 'submit_backlog_suggestion',
        ],
      ];
    }
    $operations = self::chapterReferenceOperations(
      $payload,
      '',
      $unknown_chapter_id,
      $canonical_chapter_id,
    );
    if ($operations === []) {
      return [
        'code_change_required' => TRUE,
        'coding_handoff' => [
          'required' => TRUE,
          'reason' => 'The invalid chapter is derived but has no patchable chapter_id field in the grounded draft payload.',
          'scope' => 'Expose the owning authored chapter reference path; do not alter derived storyline data.',
          'defect_tool' => 'submit_backlog_suggestion',
        ],
      ];
    }
    return [
      'object' => [
        'type' => 'storyline_chapter_reference_family',
        'id' => $canonical_chapter_id,
        'invalid_chapter_id' => $unknown_chapter_id,
      ],
      'editable' => [
        'tool' => 'plan_storyline_draft_operations',
        'fields' => ['chapter_id'],
        'operation_count' => count($operations),
      ],
      'suggested_values' => [
        'chapter_id' => $canonical_chapter_id,
      ],
      'suggested_operations' => $operations,
      'evidence' => [
        'related_findings' => array_values(array_filter(
          $related,
          static fn(array $item): bool =>
            (string) ($item['chapter_id'] ?? '') === $unknown_chapter_id,
        )),
      ],
      'verification_codes' => array_values(array_unique(array_map(
        static fn(array $item): string => (string) ($item['code'] ?? ''),
        $related,
      ))),
      'user_question' => NULL,
      'code_change_required' => FALSE,
      'coding_handoff' => [],
    ];
  }

  private static function chapterReferenceFindings(array $validation): array {
    $codes = [
      'DCV_STORYLINE_PRIMARY_CHAPTER_MISMATCH',
      'DCV_STORYLINE_CONTACT_CHAPTER_UNKNOWN',
      'DCV_STORYLINE_ASSET_CHAPTER_UNKNOWN',
      'DCV_STORYLINE_ENTRY_CHAPTER_UNKNOWN',
      'DCV_STORYLINE_ENTRY_SCENE_CHAPTER_MISMATCH',
      'DCV_STORYLINE_ENTRY_LOCATION_CHAPTER_MISMATCH',
    ];
    $findings = [];
    foreach ((array) ($validation['stages'] ?? []) as $stage) {
      foreach ((array) ($stage['findings'] ?? []) as $finding) {
        if (is_array($finding) && in_array((string) ($finding['code'] ?? ''), $codes, TRUE)) {
          $findings[] = $finding;
        }
      }
    }
    return $findings;
  }

  private static function chapterReferenceOperations(
    mixed $value,
    string $path,
    string $unknown_chapter_id,
    string $canonical_chapter_id,
  ): array {
    $operations = [];
    if (!is_array($value)) {
      return $operations;
    }
    foreach ($value as $key => $child) {
      $token = str_replace(['~', '/'], ['~0', '~1'], (string) $key);
      $child_path = $path . '/' . $token;
      if (
        in_array((string) $key, ['chapter_id', 'primary_chapter_id'], TRUE)
        && is_string($child)
        && $child === $unknown_chapter_id
      ) {
        $operations[] = [
          'type' => 'set',
          'path' => $child_path,
          'value' => $canonical_chapter_id,
        ];
        continue;
      }
      if (is_array($child)) {
        $operations = array_merge(
          $operations,
          self::chapterReferenceOperations(
            $child,
            $child_path,
            $unknown_chapter_id,
            $canonical_chapter_id,
          ),
        );
      }
    }
    return $operations;
  }

  private static function actorMaterializationPacket(array $payload, array $finding, array $entry): array {
    $actor_id = (string) ($finding['entity_id'] ?? '');
    $actor = NULL;
    foreach ((array) ($payload['objects']['actors']['generation_specs'] ?? []) as $row) {
      if (is_array($row) && ($row['actor_id'] ?? '') === $actor_id) {
        $actor = $row;
        break;
      }
    }
    if ($actor === NULL) {
      return [
        'code_change_required' => TRUE,
        'coding_handoff' => [
          'required' => TRUE,
          'reason' => 'The runtime materialization warning names an actor not present in the authored actor rows.',
          'scope' => 'Expose a safe actor projection resolver for this finding.',
          'defect_tool' => 'submit_backlog_suggestion',
        ],
      ];
    }
    $fields = array_values((array) ($entry['fields'] ?? []));
    $location_id = trim((string) ($actor['location_id'] ?? ''));
    $derived_only = $fields === [];
    return [
      'object' => [
        'type' => 'storyline_actor',
        'id' => $actor_id,
        'current' => $actor,
      ],
      'editable' => $derived_only ? [] : [
        'path' => '/objects/actors/generation_specs',
        'match' => ['field' => 'actor_id', 'value' => $actor_id],
        'fields' => $fields,
        'tool' => 'plan_storyline_draft_operations',
      ],
      'derived_contract' => [
        'entity_type' => 'npc_template',
        'required_before_activation' => TRUE,
        'registry_entity_type' => 'campaign_npc',
        'canonical_actor_id' => $actor_id,
        'canonical_location_id' => $location_id,
      ],
      'system_resolves' => $derived_only,
      'suggested_values' => [],
      'user_question' => $location_id === '' && in_array('location_id', $fields, TRUE)
        ? 'Which storyline location is this actor materialized in?'
        : NULL,
      'verification_codes' => [(string) ($finding['code'] ?? '')],
      'code_change_required' => FALSE,
      'coding_handoff' => [],
    ];
  }

  private static function findRelatedFinding(array $validation, string $code, string $entity_id): array {
    foreach ((array) ($validation['stages'] ?? []) as $stage) {
      foreach ((array) ($stage['findings'] ?? []) as $finding) {
        if (is_array($finding)
          && ($finding['code'] ?? '') === $code
          && ($finding['entity_id'] ?? '') === $entity_id) {
          return $finding + ['route' => (string) ($stage['route'] ?? '')];
        }
      }
    }
    return [];
  }

  private static function selectedFinding(array $validation, string $message): array {
    foreach ((array) ($validation['stages'] ?? []) as $stage) {
      if (!is_array($stage) || (array) ($stage['errors'] ?? []) === []) {
        continue;
      }
      $errors = (array) $stage['errors'];
      $selected = (string) reset($errors);
      foreach ((array) ($stage['findings'] ?? []) as $finding) {
        if (is_array($finding) && ($finding['message'] ?? '') === $selected) {
          return [$stage, $finding];
        }
      }
      foreach ((array) ($stage['findings'] ?? []) as $finding) {
        if (is_array($finding)) {
          return [$stage, $finding + ['message' => trim((string) ($finding['message'] ?? $selected))]];
        }
      }
      return [$stage, ['message' => $selected, 'severity' => 'error']];
    }
    foreach ((array) ($validation['stages'] ?? []) as $stage) {
      if (!is_array($stage)) {
        continue;
      }
      $warnings = (array) ($stage['warnings'] ?? []);
      if ($message !== '' && in_array($message, $warnings, TRUE)) {
        foreach ((array) ($stage['findings'] ?? []) as $finding) {
          if (is_array($finding) && ($finding['message'] ?? '') === $message) {
            return [$stage, $finding];
          }
        }
        return [$stage, ['message' => $message, 'severity' => 'warning']];
      }
    }
    foreach ((array) ($validation['stages'] ?? []) as $stage) {
      if (is_array($stage) && (array) ($stage['warnings'] ?? []) !== []) {
        $warnings = (array) $stage['warnings'];
        $selected = (string) reset($warnings);
        foreach ((array) ($stage['findings'] ?? []) as $finding) {
          if (is_array($finding) && ($finding['message'] ?? '') === $selected) {
            return [$stage, $finding];
          }
        }
        return [$stage, ['message' => $selected, 'severity' => 'warning']];
      }
    }
    return [[], []];
  }

  private static function objectivePacket(array $payload, array $validation, array $finding, array $stage, array $configured_fields): array {
    $quest_id = (string) ($finding['entity_id'] ?? '');
    $rows = array_values(array_filter(
      (array) ($payload['process_flow']['objectives'] ?? []),
      static fn(mixed $row): bool => is_array($row) && ($row['task_id'] ?? '') === $quest_id,
    ));
    $index = (int) ($finding['objective_index'] ?? -1);
    $objective = $rows[$index] ?? [];
    $actors = array_values(array_filter((array) ($payload['objects']['actors']['generation_specs'] ?? []), 'is_array'));
    $actor_map = [];
    foreach ($actors as $actor) {
      $actor_map[(string) ($actor['actor_id'] ?? '')] = $actor;
      $actor_map[(string) ($actor['contact_id'] ?? '')] = $actor;
    }
    $target = $actor_map[(string) ($objective['target'] ?? '')] ?? [];
    $suggested = [];
    $display_name = trim((string) ($target['display_name'] ?? ''));
    $fields = [];
    if ($display_name !== '') {
      $suggested['target_label'] = $display_name;
      $aliases = array_values(array_unique(array_filter([
        str_contains($display_name, ' ') ? explode(' ', $display_name)[0] : $display_name,
      ])));
      if ($aliases !== []) {
        $suggested['target_aliases'] = $aliases;
      }
    }
    foreach ((array) ($stage['findings'] ?? []) as $related) {
      if (($related['entity_id'] ?? '') === $quest_id
        && ($related['objective_index'] ?? NULL) === $index
        && ($related['field'] ?? NULL) !== NULL) {
        $fields[] = $related['field'];
      }
    }
    if ($fields === []) {
      $fields = array_filter([(string) ($finding['field'] ?? '')]);
    }
    $fields = array_values(array_intersect(array_unique($fields), $configured_fields));
    $replacement_value = [];
    if (($finding['code'] ?? '') === 'DCV_OBJECTIVE_TYPE_FIELD_CONFLICT' && $objective !== []) {
      $replacement_value = $objective;
      foreach ($fields as $field) {
        unset($replacement_value[$field]);
      }
    }
    $needs_input = $objective === [] || (
      in_array('target_label', $fields, TRUE) && !isset($suggested['target_label'])
    ) || in_array('target_label', $fields, TRUE) && $display_name === '';
    $question = $needs_input
      ? 'Which exact player-facing target label should this objective use?'
      : NULL;
    return [
      'object' => [
        'type' => 'storyline_objective',
        'id' => (string) ($objective['objective_id'] ?? ''),
        'quest_id' => $quest_id,
        'phase_index' => (int) ($finding['phase_index'] ?? 0),
        'objective_index' => $index,
        'current' => $objective,
      ],
      'evidence' => [
        'task' => self::taskContext($payload, $quest_id),
        'target_actor' => $target === [] ? [] : array_intersect_key($target, array_flip([
          'actor_id', 'contact_id', 'display_name', 'role', 'chapter_id', 'scene_id', 'location_id',
        ])),
      ],
      'editable' => [
        'path' => '/process_flow/objectives',
        'match' => ['field' => 'objective_id', 'value' => (string) ($objective['objective_id'] ?? '')],
        'fields' => array_values(array_unique($fields)),
        'tool' => 'plan_storyline_draft_operations',
      ],
      'suggested_values' => $suggested,
      'replacement_value' => $replacement_value,
      'user_question' => $question,
      'verification_codes' => array_values(array_unique(array_map(
        static fn(array $item): string => (string) ($item['code'] ?? ''),
        array_filter(
          (array) ($stage['findings'] ?? []),
          static fn(mixed $item): bool => is_array($item)
            && ($item['entity_id'] ?? '') === $quest_id
            && ($item['objective_index'] ?? -1) === $index,
        ),
      ))),
    ];
  }

  /**
   * Builds the scoped packet for an objective spatial placement finding.
   */
  private static function objectivePlacementPacket(array $payload, array $finding, array $entry): array {
    $message = trim((string) ($finding['message'] ?? ''));
    $objective_id = trim((string) ($finding['entity_id'] ?? ''));
    $task_id = trim((string) ($finding['task_id'] ?? ''));
    if ($objective_id === '') {
      foreach (["/Objective '([^']+)'/", "/targeted by objective '([^']+)'/"] as $pattern) {
        if (preg_match($pattern, $message, $matches) === 1) {
          $objective_id = trim((string) $matches[1]);
          break;
        }
      }
    }
    $matches = [];
    if ($objective_id !== '') {
      foreach ((array) ($payload['process_flow']['objectives'] ?? []) as $index => $row) {
        if (!is_array($row) || (string) ($row['objective_id'] ?? '') !== $objective_id) {
          continue;
        }
        $row_task = trim((string) ($row['task_id'] ?? ''));
        if ($task_id !== '' && $row_task !== '' && $row_task !== $task_id) {
          continue;
        }
        $matches[] = [(int) $index, $row];
      }
    }
    $ambiguous = count($matches) > 1;
    [$index, $objective] = count($matches) === 1 ? $matches[0] : [-1, []];
    if ($objective !== []) {
      $task_id = trim((string) ($objective['task_id'] ?? $task_id));
    }
    $objective_type = strtolower(trim((string) ($objective['type'] ?? '')));
    $family = self::objectivePlacementFamily($message);
    $fields = match ($family) {
      'actor_missing', 'actor_unknown', 'actor_unreachable' => ['target'],
      'item_missing', 'item_unknown', 'item_placement' => ['item'],
      'location_missing', 'location_unreachable' => $objective_type === 'escort'
        ? ['destination', 'location_id', 'location']
        : ['location', 'location_id', 'destination'],
      default => ['location', 'location_id', 'destination', 'target', 'item'],
    };
    $configured_fields = array_values(array_filter(array_map('strval', (array) ($entry['fields'] ?? []))));
    if ($configured_fields !== []) {
      $fields = array_values(array_intersect($fields, $configured_fields));
    }
    $suggested = [];
    $operations = [];
    if ($objective !== [] && !$ambiguous && in_array($family, ['location_missing', 'location_unreachable'], TRUE)) {
      foreach (self::deterministicObjectivePlacementValues($objective) as $field => $value) {
        if (!in_array($field, $fields, TRUE)) {
          continue;
        }
        $suggested[$field] = $value;
        $operations[] = [
          'type' => 'set',
          'path' => '/process_flow/objectives/' . $index . '/' . $field,
          'value' => $value,
        ];
      }
    }
    $task_context = $task_id === '' ? [] : self::taskContext($payload, $task_id);
    foreach ((array) ($payload['process_flow']['tasks'] ?? []) as $task) {
      if (is_array($task) && (string) ($task['task_id'] ?? '') === $task_id) {
        if (array_key_exists('spatial', $task)) {
          $task_context['spatial'] = $task['spatial'];
        }
        if (array_key_exists('non_spatial', $task)) {
          $task_context['non_spatial'] = $task['non_spatial'];
        }
        break;
      }
    }
    $evidence = [
      'task' => $task_context,
      'available_rooms' => self::placementEvidenceRows((array) ($payload['objects']['rooms']['generation_specs'] ?? []), ['room_id', 'dungeon_id', 'scene_id', 'name', 'title', 'display_name', 'label']),
      'available_districts' => self::placementEvidenceRows((array) ($payload['objects']['dungeons']['generation_specs'] ?? []), ['dungeon_id', 'name', 'title', 'display_name', 'label']),
      'available_scenes' => self::placementEvidenceRows((array) ($payload['process_flow']['scenes'] ?? []), ['scene_id', 'title', 'chapter_id']),
      'available_actors' => self::placementEvidenceRows((array) ($payload['objects']['actors']['generation_specs'] ?? []), ['actor_id', 'contact_id', 'display_name', 'role', 'location_id', 'scene_id']),
      'available_items' => self::placementEvidenceRows((array) ($payload['objects']['items']['generation_specs'] ?? []), ['item_id', 'name', 'title', 'display_name', 'purpose', 'storyline_location_h3', 'inventory_actor_id', 'storage_object_id']),
      'available_institutions' => self::placementEvidenceRows((array) ($payload['objects']['institutions'] ?? []), ['institution_id', 'name', 'domain']),
    ];
    $user_question = NULL;
    if ($ambiguous) {
      $user_question = sprintf('More than one objective uses the ID "%s". Which task owns the objective this finding refers to?', $objective_id);
      $user_action = 'Do not change an ambiguous objective identity. Ask the author which task owns this objective.';
    }
    elseif ($objective === []) {
      $user_question = sprintf('The finding references objective "%s", but it was not found in the saved draft. Should this finding be skipped, or should the objective reference be corrected?', $objective_id);
      $user_action = 'Inspect the message reference before editing. Ask the author whether to skip this finding or correct the reference.';
    }
    elseif ($operations !== []) {
      $field_list = implode(', ', array_keys($suggested));
      $source_value = reset($suggested);
      $user_action = sprintf(
        'Deterministic repair: objective "%s" already stores placement ID "%s" in another placement field. Use plan_storyline_draft_operations to set %s to "%s", then revalidate. No creative decision is needed.',
        $objective_id,
        (string) $source_value,
        $field_list,
        (string) $source_value,
      );
    }
    else {
      [$user_question, $user_action] = self::objectivePlacementQuestion($family, $objective_id, $objective_type, $message);
    }
    return [
      'object' => [
        'type' => 'storyline_objective',
        'id' => $objective_id,
        'task_id' => $task_id,
        'objective_index' => $index,
        'current' => $objective,
      ],
      'evidence' => $evidence,
      'editable' => [
        'path' => '/process_flow/objectives',
        'match' => ['field' => 'objective_id', 'value' => $objective_id],
        'fields' => $fields,
        'tool' => 'plan_storyline_draft_operations',
      ],
      'suggested_values' => $suggested,
      'suggested_operations' => $operations,
      'user_question' => $user_question,
      'user_action' => $user_action,
      'verification_codes' => ['storyline_objective_placement_invalid'],
      'code_change_required' => FALSE,
      'coding_handoff' => [],
    ];
  }

  /**
   * Classifies an objective placement finding message into a plain-language case.
   */
  private static function objectivePlacementFamily(string $message): string {
    if (preg_match('/Mark its task non-spatial|non-spatial/i', $message) === 1) {
      return 'non_spatial';
    }
    if (preg_match('/^Composite child |authors no evaluable composite children/', $message) === 1) {
      return 'composite';
    }
    if (str_starts_with($message, 'Institution ')) {
      return 'institution';
    }
    if (str_contains($message, 'has no actor target')) {
      return 'actor_missing';
    }
    if (preg_match('/targets actor .*which is not instantiated/i', $message) === 1) {
      return 'actor_unknown';
    }
    if (str_starts_with($message, 'Actor ')) {
      return 'actor_unreachable';
    }
    if (str_contains($message, 'has no item target')) {
      return 'item_missing';
    }
    if (preg_match('/targets item .*which is not instantiated/i', $message) === 1) {
      return 'item_unknown';
    }
    if (str_starts_with($message, 'Item ') || preg_match('/requires \d+ of item/', $message) === 1) {
      return 'item_placement';
    }
    if (str_contains($message, 'has no location target')) {
      return 'location_missing';
    }
    if (str_starts_with($message, 'Location ') || str_contains($message, 'is not placed where the task can reach it')) {
      return 'location_unreachable';
    }
    return 'placement_generic';
  }

  /**
   * Mirrors an already stored placement ID into the canonical objective fields.
   */
  private static function deterministicObjectivePlacementValues(array $objective): array {
    $type = strtolower(trim((string) ($objective['type'] ?? '')));
    $location = trim((string) ($objective['location'] ?? ''));
    $location_id = trim((string) ($objective['location_id'] ?? ''));
    $destination = trim((string) ($objective['destination'] ?? ''));
    $destination_id = trim((string) ($objective['destination_id'] ?? ''));
    $values = [];
    if ($type === 'escort') {
      if ($destination === '') {
        $source = self::firstPlacementValue([$location_id, $destination_id, $location]);
        if ($source !== '') {
          $values['destination'] = $source;
        }
      }
      if ($location_id === '') {
        $source = self::firstPlacementValue([$destination, $destination_id, $location]);
        if ($source !== '') {
          $values['location_id'] = $source;
        }
      }
      if ($location === '') {
        $source = self::firstPlacementValue([$location_id, $destination]);
        if ($source !== '') {
          $values['location'] = $source;
        }
      }
      return $values;
    }
    if ($location === '') {
      $source = self::firstPlacementValue([$location_id, $destination, $destination_id]);
      if ($source !== '') {
        $values['location'] = $source;
      }
    }
    if ($type === 'explore' && $location_id === '') {
      $source = self::firstPlacementValue([$location, $destination, $destination_id]);
      if ($source !== '') {
        $values['location_id'] = $source;
      }
    }
    return $values;
  }

  private static function firstPlacementValue(array $values): string {
    foreach ($values as $value) {
      $value = trim((string) $value);
      if ($value !== '') {
        return $value;
      }
    }
    return '';
  }

  /**
   * Produces the one author question and action for a placement issue without a deterministic repair.
   */
  private static function objectivePlacementQuestion(string $family, string $objective_id, string $objective_type, string $message): array {
    $label = sprintf('objective "%s"%s', $objective_id, $objective_type === '' ? '' : ' (' . $objective_type . ')');
    $question = match ($family) {
      'location_missing' => sprintf('Which existing room or district should %s target? Pick one from evidence.available_rooms or evidence.available_districts, or create a new district or room and place it.', $label),
      'location_unreachable' => sprintf('The location targeted by %s is not reachable where the task runs. Which reachable room or district should it use? Pick one from evidence.available_rooms or evidence.available_districts, or create a new district or room, or move the referenced place into a reachable district.', $label),
      'actor_missing', 'actor_unknown' => sprintf('Which actor should %s target? Pick one from evidence.available_actors, or create a new actor and place it in a reachable room or district.', $label),
      'actor_unreachable' => sprintf('The actor targeted by %s is not reachable where the task runs. Which reachable actor should it target, or where should that actor be placed? Pick an existing actor and room/district, or create a new actor or district/room.', $label),
      'item_missing', 'item_unknown' => sprintf('Which item should %s use? Pick one from evidence.available_items, or create a new item and give it a placement in a reachable scene, room, or district.', $label),
      'item_placement' => sprintf('The item targeted by %s is not placed in a reachable room or location, or not enough copies are placed. Should the item placement be fixed in its existing room/scene, or should the objective target a different existing item? Pick from evidence.available_items or create a new item.', $label),
      'institution' => sprintf('The institution referenced by %s has no reachable placed seat. Which existing institution seat (room or district) should be made reachable, or which other existing institution should %s target? Pick from evidence.available_institutions, rooms, or districts, or create a new institution/seat.', $label, $label),
      'non_spatial' => sprintf('%s has no authored spatial placement. Should it target an existing room or district, should a new district or room be created, or should its task be explicitly marked non-spatial with "spatial": false?', $label),
      'composite' => sprintf('A child objective of %s has a placement problem: %s. Should the child target an existing room/actor/item, or should a new district, room, actor, or item be created?', $label, $message),
      default => sprintf('How should %s be placed? Pick an existing room, district, actor, or item from evidence, create a new district, room, actor, or item, or mark its task non-spatial when the objective is intentionally global.', $label),
    };
    $actions = [
      'location_missing' => 'Ask the author which existing room or district this objective should target, or whether to create a new district or room. Do not guess a location.',
      'location_unreachable' => 'Explain that the referenced place is not reachable where the task runs. Ask the author to pick a reachable room or district, create a new one, or adjust placement of the referenced place.',
      'actor_missing' => 'Ask which existing actor this objective should target, or whether to create a new actor and place it.',
      'actor_unknown' => 'Explain that the target actor ID is not present in the storyline objects. Ask which existing actor to use, or whether to create a new actor.',
      'actor_unreachable' => 'Explain that the targeted actor cannot be reached where the task runs. Ask which reachable actor or placement the author wants.',
      'item_missing' => 'Ask which existing item this objective should use, or whether to create a new item and place it.',
      'item_unknown' => 'Explain that the target item ID is not present in the storyline objects. Ask which existing item to use, or whether to create a new item.',
      'item_placement' => 'Explain the item placement problem. Ask whether to fix the item placement or switch to another existing item, or create a new item.',
      'institution' => 'Explain that the institution has no reachable placed seat, or is not authored. Ask which institution/seat to use or whether to create one.',
      'non_spatial' => 'Ask whether this objective should use an existing room/district, a new district or room, or whether its task is intentionally non-spatial (spatial: false).',
      'composite' => 'Ask how the failing child objective should be placed, offering existing targets or creating a new district, room, actor, or item.',
      'default' => 'Ask one placement question offering existing targets, creating a new district, room, actor, or item, or marking the task non-spatial.',
    ];
    return [$question, $actions[$family] ?? $actions['default']];
  }

  /**
   * Trims evidence rows to identifying fields for placement candidates.
   */
  private static function placementEvidenceRows(array $rows, array $keys): array {
    $evidence = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $trimmed = [];
      foreach ($keys as $key) {
        if (array_key_exists($key, $row) && $row[$key] !== '' && $row[$key] !== NULL) {
          $trimmed[$key] = $row[$key];
        }
      }
      if ($trimmed !== []) {
        $evidence[] = $trimmed;
      }
    }
    return $evidence;
  }

  private static function taskContext(array $payload, string $task_id): array {
    foreach ((array) ($payload['process_flow']['tasks'] ?? []) as $task) {
      if (is_array($task) && ($task['task_id'] ?? '') === $task_id) {
        return array_intersect_key($task, array_flip(['task_id', 'chapter_id', 'scene_id', 'goal', 'goal_text', 'status']));
      }
    }
    return [];
  }

  private static function ownerForRoute(string $route): string {
    return match ($route) {
      'draft_operation' => 'StorylineAuthoringDraftService',
      'canonical_definition' => 'CanonicalDefinitionService',
      'actor_sheet_build' => 'StorylineActorSheetService',
      'dungeon_editor' => 'DungeonEditorGmService',
      'room_editor' => 'RoomEditorGmService',
      default => 'unresolved_validation_owner',
    };
  }

  private static function entry(array $finding, array $stage): array {
    $registry = self::registry();
    $finding_entry = is_array($registry['findings'][$finding['code'] ?? ''] ?? NULL)
      ? $registry['findings'][$finding['code']]
      : [];
    $stage_entry = is_array($registry['stages'][$stage['stage'] ?? ''] ?? NULL)
      ? $registry['stages'][$stage['stage']]
      : [];
    return array_replace((array) ($registry['default'] ?? []), $stage_entry, $finding_entry);
  }

  private static function registry(): array {
    if (self::$registry !== NULL) {
      return self::$registry;
    }
    $path = dirname(__DIR__, 3) . '/config/storyline_validation_troubleshooting.json';
    $registry = json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
    if (($registry['schema_version'] ?? '') !== 'storyline-validation-troubleshooting-v1'
      || !is_array($registry['routes'] ?? NULL)
      || !is_array($registry['stages'] ?? NULL)
      || !is_array($registry['findings'] ?? NULL)) {
      throw new \UnexpectedValueException('storyline_validation_troubleshooting_registry_invalid');
    }
    foreach ($registry['stages'] as $stage => $entry) {
      if (!is_array($entry)
        || !isset($registry['routes'][$entry['route'] ?? ''])
        || !in_array($entry['resolver'] ?? '', self::RESOLVERS, TRUE)) {
        throw new \UnexpectedValueException('storyline_validation_troubleshooting_stage_invalid:' . $stage);
      }
    }
    foreach ($registry['findings'] as $code => $entry) {
      if (!is_array($entry)
        || !isset($registry['routes'][$entry['route'] ?? ''])
        || !in_array($entry['resolver'] ?? '', self::RESOLVERS, TRUE)) {
        throw new \UnexpectedValueException('storyline_validation_troubleshooting_entry_invalid:' . $code);
      }
    }
    self::$registry = $registry;
    return $registry;
  }

}
