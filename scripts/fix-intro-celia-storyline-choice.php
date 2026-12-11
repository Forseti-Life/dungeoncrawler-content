<?php

$account = \Drupal::currentUser()->getAccount();
$transaction = NULL;

try {
  $uid = (int) getenv('INTRO_STORYLINE_UID');
  $editor = \Drupal\user\Entity\User::load($uid);
  if (!$editor || !$editor->hasPermission('edit canonical dungeoncrawler storylines')) {
    throw new \RuntimeException('intro_celia_choice_authorized_editor_required');
  }
  \Drupal::currentUser()->setAccount($editor);

  $draft_id = '1841b0ef-262c-4931-9f7c-97c382f454b7';
  $database = \Drupal::database();
  $transaction = $database->startTransaction();
  $drafts = \Drupal::service('dungeoncrawler_content.storyline_authoring_drafts');
  $draft = $drafts->getDraft($draft_id);
  $payload = $draft['payload'];

  $duplicate_ids = [
    'choice-follow-whispers-complete-for-celia',
    'choice-stabilize-resonance-complete-for-celia',
    'choice-recover-ledger-complete-for-celia',
  ];
  $choices = array_values(array_filter(
    (array) ($payload['process_flow']['branch_choices'] ?? []),
    static fn(array $choice): bool =>
      !in_array((string) ($choice['choice_id'] ?? ''), $duplicate_ids, TRUE),
  ));

  $storywide_id = 'choice-all-starter-assignments-complete-for-celia';
  $exists = FALSE;
  foreach ($choices as $choice) {
    if ((string) ($choice['choice_id'] ?? '') === $storywide_id) {
      $exists = TRUE;
      break;
    }
  }
  if (!$exists) {
    $choices[] = [
      'decision_id' => 'intro-all-starter-assignments-complete',
      'source_task_id' => '',
      'choice_id' => $storywide_id,
      'label' => 'Present all completed starter assignments to Celia',
      'trigger' => [
        'type' => 'gm_decision',
        'condition' => 'All three starter assignments are complete: Follow the Whispers, Stabilize Arcane Resonance, and Recover the Blackmail Ledger.',
        'source_id' => 'intro-mechanics',
      ],
      'effects' => [
        'summary' => 'The party proceeds to Celia review with all three starter assignments complete.',
        'actors' => [],
        'environment' => [],
        'storyline' => [],
      ],
      'target_task_id' => 'draft-8a3c92a1-0d02-41d5-acb1-7fa9bb263b26-task-present-the-completed-starter-assignments-to-venture-captain-c',
      'target_scene_id' => 'draft-8a3c92a1-0d02-41d5-acb1-7fa9bb263b26-scene-celia-s-review',
      'terminal' => FALSE,
    ];
  }
  $payload['process_flow']['branch_choices'] = $choices;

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
