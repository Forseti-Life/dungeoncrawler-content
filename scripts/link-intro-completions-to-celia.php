<?php

$account = \Drupal::currentUser()->getAccount();
$transaction = NULL;

try {
  $uid = (int) getenv('INTRO_STORYLINE_UID');
  $editor = \Drupal\user\Entity\User::load($uid);
  if (!$editor || !$editor->hasPermission('edit canonical dungeoncrawler storylines')) {
    throw new \RuntimeException('intro_celia_link_authorized_editor_required');
  }
  \Drupal::currentUser()->setAccount($editor);

  $draft_id = '1841b0ef-262c-4931-9f7c-97c382f454b7';
  $database = \Drupal::database();
  $transaction = $database->startTransaction();
  $drafts = \Drupal::service('dungeoncrawler_content.storyline_authoring_drafts');
  $draft = $drafts->getDraft($draft_id);
  $payload = $draft['payload'];

  $celia_task_id = 'draft-8a3c92a1-0d02-41d5-acb1-7fa9bb263b26-task-present-the-completed-starter-assignments-to-venture-captain-c';
  $celia_scene_id = 'draft-8a3c92a1-0d02-41d5-acb1-7fa9bb263b26-scene-celia-s-review';

  $links = [
    [
      'choice_id' => 'choice-follow-whispers-complete-for-celia',
      'source_task_id' => 'follow_the_whispers',
      'objective_id' => 'report_whisper_route',
      'label' => 'Complete the whisper-route assignment and proceed to Celia',
      'condition' => 'Report the identified whisper route to Eldric.',
    ],
    [
      'choice_id' => 'choice-stabilize-resonance-complete-for-celia',
      'source_task_id' => 'stabilize_arcane_resonance',
      'objective_id' => 'stabilize_codex_with_marta',
      'label' => 'Complete resonance stabilization and proceed to Celia',
      'condition' => 'Complete the resonance stabilization with Marta.',
    ],
    [
      'choice_id' => 'choice-recover-ledger-complete-for-celia',
      'source_task_id' => 'recover_blackmail_ledger',
      'objective_id' => 'return_ledger_to_gribbles',
      'label' => 'Return the ledger and proceed to Celia',
      'condition' => 'Return the recovered ledger to Gribbles.',
    ],
  ];

  $choices = (array) ($payload['process_flow']['branch_choices'] ?? []);
  $existing_ids = array_fill_keys(array_column($choices, 'choice_id'), TRUE);
  $added = 0;
  foreach ($links as $index => $link) {
    if (isset($existing_ids[$link['choice_id']])) {
      continue;
    }
    $choices[] = [
      'approach' => [
        'visibility' => 'known',
        'outcome_label' => 'The starter assignment is complete and proceeds to Celia review.',
        'objective_ids' => [$link['objective_id']],
      ],
      'decision_id' => 'intro-starter-completion-' . ($index + 1),
      'source_task_id' => $link['source_task_id'],
      'choice_id' => $link['choice_id'],
      'label' => $link['label'],
      'trigger' => [
        'type' => 'objective_result',
        'condition' => $link['condition'],
        'interaction' => 'other',
        'source_id' => $link['objective_id'],
      ],
      'effects' => [
        'summary' => 'This starter assignment is complete and proceeds to Celia review.',
        'actors' => [],
        'environment' => [],
        'storyline' => [],
      ],
      'target_task_id' => $celia_task_id,
      'target_scene_id' => $celia_scene_id,
      'terminal' => FALSE,
    ];
    $added++;
  }
  $payload['process_flow']['branch_choices'] = $choices;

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
    'choices_added' => $added,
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
