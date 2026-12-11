<?php

$account = \Drupal::currentUser()->getAccount();
$transaction = NULL;

try {
  $uid = (int) getenv('INTRO_STORYLINE_UID');
  $editor = \Drupal\user\Entity\User::load($uid);
  if (!$editor || !$editor->hasPermission('edit canonical dungeoncrawler storylines')) {
    throw new \RuntimeException('travel_road_contract_authorized_editor_required');
  }
  \Drupal::currentUser()->setAccount($editor);

  $draft_id = '1841b0ef-262c-4931-9f7c-97c382f454b7';
  $database = \Drupal::database();
  $transaction = $database->startTransaction();
  $drafts = \Drupal::service('dungeoncrawler_content.storyline_authoring_drafts');
  $draft = $drafts->getDraft($draft_id);
  $payload = $draft['payload'];

  foreach ((array) ($payload['process_flow']['tasks'] ?? []) as &$task) {
    if ((string) ($task['task_id'] ?? '') === 'travel_the_road') {
      $task['scene_id'] = 'travel-the-road-stair';
      $task['open_resolution'] = TRUE;
      $task['unlocks_after'] = '';
      $task['unlocks_to'] = '';
    }
  }
  unset($task);

  foreach ((array) ($payload['process_flow']['objective_completion_criteria'] ?? []) as &$objective) {
    if ((string) ($objective['objective_id'] ?? '') === 'travel_the_road_descend') {
      $objective['type'] = 'explore';
      $objective['location'] = 'absalom-central-district-ground';
      unset($objective['destination'], $objective['kind'], $objective['target']);
      $objective['metric'] = 'reached';
      $objective['required'] = '1';
    }
  }
  unset($objective);

  $choices = (array) ($payload['process_flow']['branch_choices'] ?? []);
  $choice_exists = FALSE;
  foreach ($choices as $choice) {
    if ((string) ($choice['choice_id'] ?? '') === 'choice-eldric-offers-travel-the-road') {
      $choice_exists = TRUE;
      break;
    }
  }
  if (!$choice_exists) {
    $choices[] = [
      'decision_id' => 'eldric-travel-the-road',
      'source_task_id' => '',
      'choice_id' => 'choice-eldric-offers-travel-the-road',
      'label' => 'Take Eldric\'s Travel the Road assignment',
      'trigger' => [
        'type' => 'player_choice',
        'condition' => 'Accept Eldric\'s assignment to descend the outside staircase into the lower Absalom district.',
        'interaction' => 'other',
        'source_id' => 'tavern_keeper',
      ],
      'effects' => [
        'summary' => 'Eldric directs the player to the outside stair and marks Travel the Road as available.',
        'actors' => [],
        'environment' => [],
        'storyline' => [],
      ],
      'target_task_id' => 'travel_the_road',
      'target_scene_id' => 'travel-the-road-stair',
      'terminal' => FALSE,
    ];
  }
  $payload['process_flow']['branch_choices'] = $choices;

  $saved = $drafts->saveDraft($draft_id, (int) $draft['revision'], $payload);

  $row = $database->select('dc_canonical_quests', 'q')
    ->fields('q', ['objectives_schema'])
    ->condition('template_id', 'travel_the_road')
    ->execute()
    ->fetchAssoc();
  if ($row) {
    $objectives = json_decode((string) $row['objectives_schema'], TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ($objectives as &$phase) {
      foreach ((array) ($phase['objectives'] ?? []) as &$objective) {
        if ((string) ($objective['objective_id'] ?? '') === 'travel_the_road_descend') {
          $objective['type'] = 'explore';
          $objective['location'] = 'absalom-central-district-ground';
          $objective['location_id'] = 'absalom-central-district-ground';
          unset($objective['destination'], $objective['kind']);
          $objective['completion_criteria'] = [
            'kind' => 'flag',
            'metric' => 'reached',
            'required_value' => TRUE,
            'description' => 'Complete when the player reaches the lower Absalom sewer district.',
          ];
        }
      }
      unset($objective);
    }
    unset($phase);
    $database->update('dc_canonical_quests')
      ->fields([
        'objectives_schema' => json_encode($objectives, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'updated_at' => time(),
      ])
      ->condition('template_id', 'travel_the_road')
      ->execute();
  }

  echo json_encode([
    'draft_id' => $saved['draft_id'],
    'revision' => $saved['revision'],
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
