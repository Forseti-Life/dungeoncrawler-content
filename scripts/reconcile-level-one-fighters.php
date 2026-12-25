<?php

/**
 * Reconcile level 1 Fighter derived state through actor authority.
 *
 * Run with Drush in dry-run mode:
 *   drush --root=... --uri=... php:script scripts/reconcile-level-one-fighters.php
 *
 * Apply with an administrator account and explicit skill choices for affected
 * player-authored actors:
 *   APPLY_LEVEL_ONE_FIGHTER_RECONCILIATION=1 \
 *   FIGHTER_CLASS_SKILL_CHOICES='{"123":"athletics"}' \
 *   drush --user=1 ... php:script scripts/reconcile-level-one-fighters.php
 */

use Drupal\dungeoncrawler_content\Service\CharacterRulesCatalog;

$apply = getenv('APPLY_LEVEL_ONE_FIGHTER_RECONCILIATION') === '1';
$choice_json = trim((string) getenv('FIGHTER_CLASS_SKILL_CHOICES'));
$choice_overrides = $choice_json === ''
  ? []
  : json_decode($choice_json, TRUE, 512, JSON_THROW_ON_ERROR);
if (!is_array($choice_overrides)) {
  throw new \RuntimeException('FIGHTER_CLASS_SKILL_CHOICES must be a JSON object.');
}

if ($apply && !\Drupal::currentUser()->hasPermission('administer dungeoncrawler content')) {
  throw new \RuntimeException(
    'Applying Fighter reconciliation requires the administer dungeoncrawler content permission.'
  );
}

$database = \Drupal::database();
$creation = \Drupal::service('dungeoncrawler_content.character_creation_gm');
$records = $database->select('dc_campaign_characters', 'c')
  ->fields('c', ['id', 'version', 'name', 'lifecycle_state', 'character_data'])
  ->condition('class', 'fighter')
  ->condition('level', 1)
  ->orderBy('id')
  ->execute()
  ->fetchAll(\PDO::FETCH_ASSOC);

$summary = [
  'mode' => $apply ? 'apply' : 'dry_run',
  'total' => count($records),
  'ready' => 0,
  'needs_class_skill_choice' => 0,
  'applied' => 0,
  'failed' => 0,
];
$needs_choice_ids = [];
$failed = [];

foreach ($records as $record) {
  $character = json_decode((string) $record['character_data'], TRUE);
  if (!is_array($character)) {
    $failed[(string) $record['id']] = 'character_data_invalid_json';
    $summary['failed']++;
    continue;
  }

  $stored_choice = strtolower(trim((string) (
    $character['class_skill_choice']
    ?? $character['wizard']['class_skill_choice']
    ?? ''
  )));
  $override_choice = strtolower(trim((string) (
    $choice_overrides[(string) $record['id']] ?? ''
  )));
  $choice = $override_choice !== '' ? $override_choice : $stored_choice;
  $valid_choices = array_map(
    'strtolower',
    (array) (CharacterRulesCatalog::CLASSES['fighter']['skill_choice']['options'] ?? [])
  );
  if ($choice === '' || !in_array($choice, $valid_choices, TRUE)) {
    $needs_choice_ids[] = (int) $record['id'];
    $summary['needs_class_skill_choice']++;
    continue;
  }

  $summary['ready']++;
  if (!$apply) {
    continue;
  }

  try {
    $receipt = $creation->applyDraftUpdates(
      (int) $record['id'],
      (int) $record['version'],
      ['class_skill_choice' => $choice]
    );
    if (empty($receipt['receipt']['command_type'])) {
      throw new \RuntimeException('actor receipt unavailable');
    }
    $summary['applied']++;
  }
  catch (\Throwable $exception) {
    $failed[(string) $record['id']] = $exception->getMessage();
    $summary['failed']++;
  }
}

echo json_encode(
  [
    'summary' => $summary,
    'needs_class_skill_choice' => $needs_choice_ids,
    'failed' => $failed,
  ],
  JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
) . PHP_EOL;

if ($apply && $summary['failed'] > 0) {
  throw new \RuntimeException('Level 1 Fighter reconciliation completed with failures.');
}
