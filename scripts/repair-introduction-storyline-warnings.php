<?php

$account = \Drupal::currentUser()->getAccount();
$transaction = NULL;

try {
  $uid = (int) getenv('INTRO_STORYLINE_UID');
  $editor = \Drupal\user\Entity\User::load($uid);
  if (!$editor || !$editor->hasPermission('edit canonical dungeoncrawler storylines')) {
    throw new \RuntimeException('introduction_warning_repair_authorized_editor_required');
  }
  \Drupal::currentUser()->setAccount($editor);

  $draft_id = '1841b0ef-262c-4931-9f7c-97c382f454b7';
  $database = \Drupal::database();
  $transaction = $database->startTransaction();
  $drafts = \Drupal::service('dungeoncrawler_content.storyline_authoring_drafts');
  $draft = $drafts->getDraft($draft_id);
  $payload = $draft['payload'];

  $payload['objects']['institutions'] = array_values(array_filter(
    (array) ($payload['objects']['institutions'] ?? []),
    static fn(array $institution): bool =>
      (string) ($institution['institution_id'] ?? '') !== 'institution_place_nature',
  ));

  $relationships = (array) ($payload['objects']['actors']['relationships'] ?? []);
  $has_fenwick = FALSE;
  foreach ($relationships as $relationship) {
    if ((string) ($relationship['source_actor_id'] ?? '') === 'draft-d095fdad-30d1-48f5-9bbe-dbbc8ef24274-actor-fenwick-noodle-vellanthir') {
      $has_fenwick = TRUE;
      break;
    }
  }
  if (!$has_fenwick) {
    $relationships[] = [
      'source_actor_id' => 'draft-d095fdad-30d1-48f5-9bbe-dbbc8ef24274-actor-fenwick-noodle-vellanthir',
      'target_actor_id' => 'draft-8a3c92a1-0d02-41d5-acb1-7fa9bb263b26-actor-tansy-reedwhistle',
      'attitude' => 'indifferent',
      'bond' => 'rival',
      'notes' => 'Fenwick and Tansy compete to offer the best tavern rumor lead and receive public credit for it.',
    ];
    $relationships[] = [
      'source_actor_id' => 'draft-8a3c92a1-0d02-41d5-acb1-7fa9bb263b26-actor-tansy-reedwhistle',
      'target_actor_id' => 'draft-d095fdad-30d1-48f5-9bbe-dbbc8ef24274-actor-fenwick-noodle-vellanthir',
      'attitude' => 'indifferent',
      'bond' => 'rival',
      'notes' => 'Tansy sees Fenwick as an unreliable rival for tavern gossip and the recruits\' attention.',
    ];
  }
  $payload['objects']['actors']['relationships'] = $relationships;

  $celia_task_id = 'draft-8a3c92a1-0d02-41d5-acb1-7fa9bb263b26-task-present-the-completed-starter-assignments-to-venture-captain-c';
  foreach ((array) ($payload['process_flow']['tasks'] ?? []) as &$task) {
    if ((string) ($task['task_id'] ?? '') === $celia_task_id) {
      $task['unlocks_after'] = '';
      $task['unlock_condition'] = 'complete_all_required';
    }
  }
  unset($task);

  $saved = $drafts->saveDraft($draft_id, (int) $draft['revision'], $payload);
  echo json_encode([
    'draft_id' => $saved['draft_id'],
    'revision' => $saved['revision'],
    'nature_removed' => TRUE,
    'fenwick_relationship_added' => !$has_fenwick,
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
