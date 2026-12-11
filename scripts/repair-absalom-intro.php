<?php

$account = \Drupal::currentUser()->getAccount();
$transaction = NULL;

try {
  $uid = (int) getenv('INTRO_REPAIR_UID');
  $editor = \Drupal\user\Entity\User::load($uid);
  if (!$editor || !$editor->hasPermission('edit canonical dungeoncrawler storylines')) {
    throw new \RuntimeException('intro_repair_authorized_editor_required');
  }
  \Drupal::currentUser()->setAccount($editor);

  $database = \Drupal::database();
  $transaction = $database->startTransaction();

  $canonicalIds = [
    'tavern_keeper',
    'gribbles_rindsworth',
    'scholar_npc',
    'tal-mission-handler',
  ];

  $registryIds = $canonicalIds;
  $registryRows = $database->select('dungeoncrawler_content_registry', 'r')
    ->fields('r', ['content_id', 'schema_data'])
    ->condition('content_id', $registryIds, 'IN')
    ->execute()
    ->fetchAll(\PDO::FETCH_ASSOC);

  $registryNormalized = [];
  foreach ($registryRows as $row) {
    $schema = json_decode((string) $row['schema_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($schema)) {
      throw new \RuntimeException('intro_repair_registry_payload_invalid:' . $row['content_id']);
    }
    unset($schema['abilities'], $schema['skills'], $schema['spells']);
    $database->update('dungeoncrawler_content_registry')
      ->fields([
        'schema_data' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'updated' => time(),
      ])
      ->condition('content_id', $row['content_id'])
      ->execute();
    $registryNormalized[$row['content_id']] = TRUE;
  }

  $definitions = \Drupal::service('dungeoncrawler_content.canonical_definitions');
  $actorNormalized = [];
  $actorErrors = [];
  foreach ($canonicalIds as $actorId) {
    try {
      if ($definitions->catalogEntry('actor', $actorId) === NULL) {
        continue;
      }
      $payload = $definitions->definitionPayload('actor', $actorId);
      $state = is_array($payload['state_data'] ?? NULL) ? $payload['state_data'] : [];
      unset($state['abilities'], $state['skills']);
      if (in_array($actorId, ['tavern_keeper', 'tal-mission-handler'], TRUE)) {
        $state['spells'] = [
          'daze',
          'detect-magic',
          'light',
          'mage-hand',
          'prestidigitation',
          'bless',
          'soothe',
        ];
      }
      else {
        unset($state['spells']);
      }
      $payload['state_data'] = $state;
      $findings = $definitions->validateDefinition('actor', $payload);
      if ($findings !== []) {
        $actorErrors[$actorId] = array_map(
          static fn(array $finding): string => (string) ($finding['message'] ?? $finding['code'] ?? 'invalid'),
          $findings,
        );
        continue;
      }
      $receipt = $definitions->saveDefinition('actor', $actorId, $payload);
      $actorNormalized[$actorId] = (string) ($receipt['version'] ?? '');
    }
    catch (\Throwable $exception) {
      $actorErrors[$actorId] = get_class($exception) . ':' . $exception->getMessage();
    }
  }

  $drafts = \Drupal::service('dungeoncrawler_content.storyline_authoring_drafts');
  $draftId = '1841b0ef-262c-4931-9f7c-97c382f454b7';
  $draft = $drafts->getDraft($draftId);
  $payload = $draft['payload'];

  $purposes = [
    'npc_tavern_keeper' => 'Welcome the party and explain the starter assignments.',
    'tavern_keeper' => 'Welcome the party and explain the starter assignments.',
    'gribbles_rindsworth' => 'Provide the blackmail-ledger investigation and judge recovery/return.',
    'scholar_npc' => 'Provide the resonance collection and stabilization assignment.',
    'tal-mission-handler' => 'Review completed starter assignments and sign or withhold the adventuring writ.',
    'draft-8a3c92a1-0d02-41d5-acb1-7fa9bb263b26-actor-dorn-halvask' => 'Challenge the party to notice and respond to Celia’s unstated standard.',
    'draft-8a3c92a1-0d02-41d5-acb1-7fa9bb263b26-actor-tansy-reedwhistle' => 'Offer rumor leads while seeking public credit.',
    'draft-d095fdad-30d1-48f5-9bbe-dbbc8ef24274-actor-fenwick-noodle-vellanthir' => 'Provide a clue to the unwritten standard.',
  ];

  foreach ((array) ($payload['objects']['actors']['generation_specs'] ?? []) as &$actor) {
    $actorId = (string) ($actor['actor_id'] ?? '');
    if ($actorId === 'npc_tavern_keeper') {
      $actorId = 'tavern_keeper';
      $actor['actor_id'] = $actorId;
      $actor['location_id'] = 'tavern_entrance';
    }
    if ($actorId === 'tavern_keeper') {
      $actor['contact_id'] = 'tavern_keeper';
      $actor['character_id'] = 5605;
    }
    $purpose = (string) ($purposes[$actorId] ?? '');
    if ($purpose !== '') {
      $actor['motivation'] = $purpose;
      $actor['knowledge'] = $purpose;
    }
  }
  unset($actor);

  $roomPurposes = [
    'tavern_entrance' => 'Opening scene: tavern briefing and quest-giver introductions.',
    'absalom-central-district-ground' => 'Surface exploration and transit scene for the starter assignments.',
    'gilded_tankard_cellar_nook' => 'Hidden-ledger investigation and collection scene.',
  ];
  foreach ((array) ($payload['objects']['rooms']['generation_specs'] ?? []) as &$room) {
    $roomId = (string) ($room['room_id'] ?? '');
    if (isset($roomPurposes[$roomId])) {
      $room['purpose'] = $roomPurposes[$roomId];
    }
  }
  unset($room);

  $dungeonPurposes = [
    'tpl_dungeon_absalom_city' => 'Level 0 Absalom entry district; contains the Gilded Tankard, streets, and cellar nook.',
    'tpl_dungeon_absalom_sewer_district' => 'Level -1 Absalom sewer district for submerged/underworld mechanics and controlled escalation.',
  ];
  foreach ((array) ($payload['objects']['dungeons']['generation_specs'] ?? []) as &$dungeon) {
    $dungeonId = (string) ($dungeon['dungeon_id'] ?? '');
    if (isset($dungeonPurposes[$dungeonId])) {
      $dungeon['purpose'] = $dungeonPurposes[$dungeonId];
    }
  }
  unset($dungeon);

  $saved = $drafts->saveDraft($draftId, (int) $draft['revision'], $payload);

  echo json_encode([
    'draft_id' => $saved['draft_id'],
    'revision' => $saved['revision'],
    'normalized_registry' => array_keys($registryNormalized),
    'normalized_actors' => $actorNormalized,
    'actor_errors' => $actorErrors,
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
catch (\Throwable $exception) {
  if ($transaction !== NULL) {
    $transaction->rollBack();
  }
  throw $exception;
}
