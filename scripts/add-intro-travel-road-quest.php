<?php

$account = \Drupal::currentUser()->getAccount();
$transaction = NULL;

try {
  $uid = (int) getenv('INTRO_STORYLINE_UID');
  $editor = \Drupal\user\Entity\User::load($uid);
  if (!$editor || !$editor->hasPermission('edit canonical dungeoncrawler storylines')) {
    throw new \RuntimeException('intro_travel_road_authorized_editor_required');
  }
  \Drupal::currentUser()->setAccount($editor);

  $database = \Drupal::database();
  $transaction = $database->startTransaction();
  $draft_id = '1841b0ef-262c-4931-9f7c-97c382f454b7';
  $drafts = \Drupal::service('dungeoncrawler_content.storyline_authoring_drafts');
  $draft = $drafts->getDraft($draft_id);
  $payload = $draft['payload'];

  $task_id = 'travel_the_road';
  $objective_id = 'travel_the_road_descend';
  $journal_id = 'travel-the-road';

  $task_exists = FALSE;
  foreach ((array) ($payload['process_flow']['tasks'] ?? []) as &$task) {
    if ((string) ($task['task_id'] ?? '') === $task_id) {
      $task_exists = TRUE;
      $task['scene_id'] = 'travel-the-road-stair';
      break;
    }
  }
  unset($task);
  if (!$task_exists) {
    $payload['process_flow']['tasks'][] = [
      'task_id' => $task_id,
      'chapter_id' => 'intro-mechanics',
      'scene_id' => 'travel-the-road-stair',
      'status' => 'available',
      'unlocks_after' => '',
      'unlocks_to' => '',
      'unlock_condition' => 'player_choice',
      'goal_text' => 'Travel the road by leaving the Gilded Tankard district and descending the outside staircase into the lower Absalom sewer district.',
      'gm_notes' => 'Eldric offers this as a practical wayfinding assignment: the player leaves the Gilded Tankard ground outside the tavern, follows the standard stair down, and reaches the lower sewer district.',
      'open_resolution' => FALSE,
    ];
  }

  $objective_exists = FALSE;
  foreach ((array) ($payload['process_flow']['objective_completion_criteria'] ?? []) as $objective) {
    if ((string) ($objective['objective_id'] ?? '') === $objective_id) {
      $objective_exists = TRUE;
      break;
    }
  }
  if (!$objective_exists) {
    $payload['process_flow']['objective_completion_criteria'][] = [
      'objective_id' => $objective_id,
      'task_id' => $task_id,
      'type' => 'explore',
      'next_step' => 'Leave the Gilded Tankard, take the outside staircase down, and enter the Absalom sewer district.',
      'target' => '',
      'target_label' => 'Outside staircase',
      'target_aliases' => ['stairs', 'staircase', 'road down'],
      'requires_check' => '',
      'item' => '',
      'location' => 'absalom-central-district-ground',
      'wayfinding_hint' => 'Exit the Gilded Tankard and follow the standard stair outside the tavern down to the sewer district.',
      'search_narration' => '',
      'destination' => 'tpl_dungeon_absalom_sewer_district',
      'kind' => 'reach_destination',
      'metric' => 'entered',
      'description' => 'Take the road down and enter the lower Absalom sewer district.',
      'required' => '1',
    ];
  }

  $journal_exists = FALSE;
  foreach ((array) ($payload['process_flow']['journal_entries'] ?? []) as &$journal) {
    if (($journal['journal_id'] ?? '') === $journal_id
      || (string) ($journal['title'] ?? '') === 'Travel the Road') {
      $journal_exists = TRUE;
      $journal['scene_id'] = 'travel-the-road-stair';
      break;
    }
  }
  unset($journal);
  if (!$journal_exists) {
    $payload['process_flow']['journal_entries'][] = [
      'chapter_id' => 'intro-mechanics',
      'scene_id' => 'travel-the-road-stair',
      'order' => '5',
      'title' => 'Travel the Road',
      'summary' => 'Eldric sends the player outside the Gilded Tankard to descend the standard staircase into the lower Absalom sewer district.',
      'trigger' => 'accept_quest',
      'room_ids' => 'absalom-central-district-ground, absalom-sewer-district-ground',
      'central_conflict' => '',
      'dramatic_function' => 'wayfinding',
      'themes' => 'travel, discovery',
      'character_ids' => 'tavern_keeper',
      'foreshadows_scene_id' => '',
    ];
  }

  $objectives_schema = [[
    'phase' => 1,
    'objectives' => [[
      'objective_id' => $objective_id,
      'type' => 'explore',
      'description' => 'Take the road down and enter the lower Absalom sewer district.',
      'next_step' => 'Leave the Gilded Tankard, take the outside staircase down, and enter the Absalom sewer district.',
      'depends_on' => [],
      'location' => 'absalom-central-district-ground',
      'location_id' => 'absalom-central-district-ground',
      'destination' => 'tpl_dungeon_absalom_sewer_district',
      'wayfinding_hint' => 'Exit the Gilded Tankard and follow the standard stair outside the tavern down to the sewer district.',
      'completion_criteria' => [
        'kind' => 'flag',
        'metric' => 'entered',
        'required_value' => TRUE,
        'description' => 'Complete when the player enters the lower Absalom sewer district.',
      ],
    ]],
  ]];

  $existing = $database->select('dc_canonical_quests', 'q')
    ->fields('q', ['id'])
    ->condition('template_id', $task_id)
    ->execute()
    ->fetchField();
  $quest_fields = [
    'template_id' => $task_id,
    'version' => '1.0.0',
    'name' => 'Travel the Road',
    'quest_type' => 'side_quest',
    'storyline_template_id' => 'introduction-to-game-mechanics',
    'entry_point_actor_id' => 'tavern_keeper',
    'entry_point_location_id' => 'tavern_entrance',
    'objectives_schema' => json_encode($objectives_schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    'rewards_schema' => json_encode([], JSON_THROW_ON_ERROR),
    'story_impact' => 'Introduces the lower Absalom district through Eldric and a physical outside staircase.',
    'description' => 'Go down the outside staircase beside the Gilded Tankard and enter the Absalom sewer district below.',
    'level_min' => 1,
    'level_max' => 20,
    'tags' => json_encode(['tutorial', 'travel', 'underworld', 'intro-mechanics'], JSON_THROW_ON_ERROR),
    'prerequisites' => json_encode([], JSON_THROW_ON_ERROR),
    'estimated_duration_minutes' => 10,
    'updated_at' => time(),
  ];
  if ($existing === FALSE) {
    $quest_fields['created_at'] = time();
    $database->insert('dc_canonical_quests')->fields($quest_fields)->execute();
  }
  else {
    $database->update('dc_canonical_quests')
      ->fields($quest_fields)
      ->condition('template_id', $task_id)
      ->execute();
  }

  $saved = $drafts->saveDraft($draft_id, (int) $draft['revision'], $payload);
  echo json_encode([
    'draft_id' => $saved['draft_id'],
    'revision' => $saved['revision'],
    'quest_id' => $task_id,
    'objective_id' => $objective_id,
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
catch (\Throwable $exception) {
  if ($transaction !== NULL) {
    $transaction->rollBack();
  }
  throw $exception;
}
finally {
  \Drupal::currentUser()->setAccount($account);
}
