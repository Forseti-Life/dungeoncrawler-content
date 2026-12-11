<?php

$account = \Drupal::currentUser()->getAccount();
$transaction = NULL;

try {
  $uid = (int) getenv('INTRO_STORYLINE_UID');
  $editor = \Drupal\user\Entity\User::load($uid);
  if (!$editor || !$editor->hasPermission('edit canonical dungeoncrawler storylines')) {
    throw new \RuntimeException('introduction_quest_repair_authorized_editor_required');
  }
  \Drupal::currentUser()->setAccount($editor);

  $database = \Drupal::database();
  $transaction = $database->startTransaction();
  $draft_id = '1841b0ef-262c-4931-9f7c-97c382f454b7';
  $drafts = \Drupal::service('dungeoncrawler_content.storyline_authoring_drafts');
  $draft = $drafts->getDraft($draft_id);
  $payload = $draft['payload'];

  $goals = [
    'follow_the_whispers' => [
      'goal_text' => 'Follow the contraband whisper route from Gribbles, search Absalom streets, and report the route to Eldric.',
      'gm_notes' => 'This starter assignment teaches social investigation, location exploration, Search, and quest-objective reporting. The route clue remains discoverable through the streets room.',
    ],
    'stabilize_arcane_resonance' => [
      'goal_text' => 'Take Marta\'s resonance assignment, gather the required samples, and help stabilize the resonance.',
      'gm_notes' => 'This starter assignment teaches NPC briefing, item/sample collection, and a narrated stabilization follow-through.',
    ],
    'recover_blackmail_ledger' => [
      'goal_text' => 'Find the hidden ledger cache, recover the ledger in the cellar nook, and return it to Gribbles.',
      'gm_notes' => 'This starter assignment teaches room search, hidden-object discovery, cellar wayfinding, and return-to-giver resolution.',
    ],
  ];

  foreach ((array) ($payload['process_flow']['tasks'] ?? []) as &$task) {
    $task_id = (string) ($task['task_id'] ?? '');
    if (isset($goals[$task_id])) {
      $task = array_replace($task, $goals[$task_id]);
    }
  }
  unset($task);

  $tasks = &$payload['process_flow']['tasks'];
  foreach ([0, 1, 2] as $index) {
    $tasks[$index]['unlocks_after'] = '';
    $tasks[$index]['unlocks_to'] = '';
    $tasks[$index]['unlock_condition'] = 'player_choice';
  }
  $tasks[3]['unlocks_after'] = 'follow_the_whispers, stabilize_arcane_resonance, recover_blackmail_ledger';
  $tasks[3]['unlock_condition'] = 'complete_all_required';
  unset($tasks);

  foreach ((array) ($payload['process_flow']['journal_entries'] ?? []) as &$journal) {
    if (($journal['title'] ?? '') === 'Core Mechanics Assignments') {
      $journal['summary'] = 'Three parallel starter assignments teach dialogue, exploration, Search, collection, and delivery. Complete the whisper route, resonance stabilization, and ledger recovery before Celia reviews the party.';
      $journal['character_ids'] = 'tavern_keeper, gribbles_rindsworth, scholar_npc';
    }
  }
  unset($journal);

  $payload_json = json_encode(
    $payload,
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
  );
  $next_revision = (int) $draft['revision'] + 1;
  $database->update('dungeoncrawler_content_storyline_authoring_drafts')
    ->fields([
      'revision' => $next_revision,
      'draft_payload' => $payload_json,
      'payload_hash' => hash('sha256', $payload_json),
      'updated_at' => time(),
    ])
    ->condition('draft_id', $draft_id)
    ->condition('revision', (int) $draft['revision'])
    ->execute();

  $quest_row = $database->select('dc_canonical_quests', 'q')
    ->fields('q', ['objectives_schema'])
    ->condition('template_id', 'follow_the_whispers')
    ->execute()
    ->fetchAssoc();
  if (!$quest_row) {
    throw new \RuntimeException('intro_quest_repair_missing_quest:follow_the_whispers');
  }
  $objectives = json_decode((string) $quest_row['objectives_schema'], TRUE, 512, JSON_THROW_ON_ERROR);
  $changed = FALSE;
  foreach ($objectives as &$phase) {
    foreach ((array) ($phase['objectives'] ?? []) as &$objective) {
      if (($objective['objective_id'] ?? '') === 'report_whisper_route') {
        $objective['target'] = 'tavern_keeper';
        $objective['target_label'] = 'Eldric';
        $objective['target_aliases'] = ['Eldric', 'tavern keeper'];
        $changed = TRUE;
      }
    }
    unset($objective);
  }
  unset($phase);
  if (!$changed) {
    throw new \RuntimeException('intro_quest_repair_missing_objective:report_whisper_route');
  }
  $database->update('dc_canonical_quests')
    ->fields([
      'objectives_schema' => json_encode($objectives, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
      'updated_at' => time(),
    ])
    ->condition('template_id', 'follow_the_whispers')
    ->execute();

  echo json_encode([
    'draft_id' => $draft_id,
    'revision' => $next_revision,
    'tasks_repaired' => 7,
    'journals_repaired' => 5,
    'canonical_objective_repaired' => 'follow_the_whispers/report_whisper_route',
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
