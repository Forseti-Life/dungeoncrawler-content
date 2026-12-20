<?php

/**
 * @file
 * Focused integration gate for trusted district campaign initialization.
 *
 * Run with:
 *   ./vendor/bin/drush php:script
 *   tests/trusted_district_campaign_initialization_test.php.
 */

declare(strict_types=1);

use Drupal\dungeoncrawler_content\Controller\HexMapController;
use Drupal\dungeoncrawler_content\Controller\CampaignEntityController;
use Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;

$database = \Drupal::database();
$account_switcher = \Drupal::service('account_switcher');
$transaction = $database->startTransaction('trusted_district_campaign_test');
$account_switcher->switchTo(User::load(1));

try {
  $district_copies = \Drupal::service('dungeoncrawler_content.published_district_copy');
  $north_pole_source = [
    'kind' => 'published_dungeon',
    'dungeon_id' => 'new-dungeon-fc96cdcf',
  ];
  $north_pole = $district_copies->loadPublishedSource($north_pole_source);
  $north_pole_cave = $district_copies->loadPublishedSource([
    'kind' => 'published_dungeon',
    'dungeon_id' => 'new-dungeon-79c43765',
  ]);
  if ($north_pole['entry_h3_index_res14'] !== $north_pole_cave['entry_h3_index_res14']) {
    throw new \RuntimeException('The North Pole regression requires matching H3 entries at levels 0 and -1.');
  }
  $north_pole_campaign = \Drupal::service('dungeoncrawler_content.campaign_initialization')->initializeCampaign(
    1, 'North Pole Copy Identity Gate', 'classic_dungeon', 'normal', $north_pole_source,
  );
  $north_pole_maps = $database->select('dc_campaign_maps', 'm')
    ->fields('m', ['dungeon_id', 'source_dungeon_id', 'level_id'])
    ->condition('campaign_id', $north_pole_campaign)
    ->condition('source_dungeon_id', [$north_pole_source['dungeon_id'], 'new-dungeon-79c43765'], 'IN')
    ->execute()->fetchAll(\PDO::FETCH_ASSOC);
  if (count($north_pole_maps) !== 2
    || count(array_unique(array_column($north_pole_maps, 'dungeon_id'))) !== 2
    || count(array_unique(array_column($north_pole_maps, 'level_id'))) !== 2) {
    throw new \RuntimeException('The North Pole surface and cave must be separate campaign copies.');
  }
  foreach ($north_pole_maps as $map) {
    $count = (int) $database->select('dc_campaign_districts', 'r')
      ->condition('campaign_id', $north_pole_campaign)
      ->condition('room_id', $map['dungeon_id'])
      ->countQuery()->execute()->fetchField();
    if ($count !== 1) {
      throw new \RuntimeException('Each North Pole copied map requires its own district surface.');
    }
  }
  $copy_package = $database->select('dungeoncrawler_content_district_copy_packages', 'p')
    ->fields('p', ['version_id', 'dungeon_id'])
    ->condition('dungeon_id', $north_pole_source['dungeon_id'])
    ->orderBy('published_at', 'DESC')
    ->range(0, 1)
    ->execute()
    ->fetchAssoc();
  if (!is_array($copy_package)) {
    throw new \RuntimeException('The current North Pole district has no publication-ready copy package.');
  }

  $initializer = \Drupal::service('dungeoncrawler_content.campaign_initialization');
  $campaign_id = (int) $initializer->initializeCampaign(
    1,
    'Trusted District Copy Gate',
    'classic_dungeon',
    'normal',
    [
      'kind' => 'published_dungeon',
      'dungeon_id' => (string) $copy_package['dungeon_id'],
      'version_id' => (string) $copy_package['version_id'],
    ],
  );
  if ($campaign_id <= 0) {
    throw new \RuntimeException('Trusted district campaign initialization failed.');
  }
  $native_resolver = new NativeRoomPositionResolver($database);
  foreach ([0, -1] as $level) {
    $first_tuple = $native_resolver->findTuple($north_pole_campaign, 'Forseti', $level, $north_pole['entry_h3_index_res14']);
    $second_tuple = $native_resolver->findTuple($campaign_id, 'Forseti', $level, $north_pole['entry_h3_index_res14']);
    if (!is_array($first_tuple) || !is_array($second_tuple)
      || $first_tuple['dungeon_id'] === $second_tuple['dungeon_id']) {
      throw new \RuntimeException('Identical H3 positions must resolve independently in both campaigns and levels.');
    }
  }
  $first_runtime_id = $district_copies->runtimeDistrictId($north_pole, $north_pole_campaign);
  $existing_copy = $district_copies->copyIntoCampaign($north_pole_campaign, $first_runtime_id, $north_pole, time());
  if (($existing_copy['copied'] ?? NULL) !== FALSE) {
    throw new \RuntimeException('A repeated copy of the same campaign source must be idempotent.');
  }
  $database->update('dc_campaign_maps')
    ->fields(['source_dungeon_id' => 'wrong-source'])
    ->condition('campaign_id', $north_pole_campaign)
    ->condition('dungeon_id', $first_runtime_id)
    ->execute();
  try {
    $district_copies->copyIntoCampaign($north_pole_campaign, $first_runtime_id, $north_pole, time());
    throw new \LogicException('A conflicting copied source must not be silently reused.');
  }
  catch (\RuntimeException $e) {
    if (!str_contains($e->getMessage(), 'does not match source')) {
      throw $e;
    }
  }
  finally {
    $database->update('dc_campaign_maps')
      ->fields(['source_dungeon_id' => $north_pole_source['dungeon_id']])
      ->condition('campaign_id', $north_pole_campaign)
      ->condition('dungeon_id', $first_runtime_id)
      ->execute();
  }
  printf("North Pole surface/cave creation and cross-campaign H3 isolation passed.\n");

  $campaign = $database->select('dc_campaigns', 'c')
    ->fields('c', ['campaign_data'])
    ->condition('id', $campaign_id)
    ->execute()
    ->fetchAssoc();
  $campaign_data = json_decode((string) ($campaign['campaign_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
  $active = $campaign_data['state']['active'] ?? [];
  $profile = $campaign_data['profile'] ?? [];
  if (($profile['launch_policy']['default_active_dungeon_id'] ?? NULL) !== ($active['dungeon_id'] ?? NULL)
    || ($profile['launch_policy']['default_active_room_id'] ?? NULL) !== ($active['room_id'] ?? NULL)
    || ($profile['starter_runtime_room_id'] ?? NULL) !== ($active['room_id'] ?? NULL)
    || ($profile['narrative_hub_policy']['primary_room_id'] ?? NULL) !== ($active['room_id'] ?? NULL)
    || ($profile['narrative_hub_policy']['quest_completion_room_id'] ?? NULL) !== ($active['room_id'] ?? NULL)) {
    throw new \RuntimeException('Campaign launch and narrative profiles must reference the copied runtime identity.');
  }
  $context = (array) ($campaign_data['init']['context'] ?? []);
  if (($context['source_kind'] ?? NULL) !== 'published_district_copy'
    || ($context['source_version_id'] ?? NULL) !== (string) $copy_package['version_id']) {
    throw new \RuntimeException('Campaign did not record the trusted-copy source boundary.');
  }

  $rooms = $database->select('dc_campaign_districts', 'r')
    ->fields('r', ['room_id', 'layout_data', 'contents_data'])
    ->condition('campaign_id', $campaign_id)
    ->condition('room_id', $active['room_id'])
    ->execute()
    ->fetchAll(\PDO::FETCH_ASSOC);
  if (count($rooms) < 1) {
    throw new \RuntimeException('Trusted district copy must create the playable district surface.');
  }
  $district_maps = $database->select('dc_campaign_maps', 'm')
    ->fields('m', ['dungeon_id', 'level_id', 'world_id'])
    ->condition('campaign_id', $campaign_id)
    ->execute()
    ->fetchAll(\PDO::FETCH_ASSOC);
  $has_adjacent_level = array_filter(
    $district_maps,
    static fn(array $row): bool => (int) ($row['level_id'] ?? 0) === -1
      && (string) ($row['world_id'] ?? '') === 'Forseti'
  ) !== [];
  if (!$has_adjacent_level) {
    throw new \RuntimeException('The adjacent Forseti level -1 district must be preloaded before play.');
  }
  $map_row = $database->select('dc_campaign_maps', 'm')
    ->fields('m', ['dungeon_id', 'dungeon_data'])
    ->condition('campaign_id', $campaign_id)
    ->condition('dungeon_id', $active['dungeon_id'])
    ->execute()
    ->fetchAssoc();
  $map_data = json_decode((string) ($map_row['dungeon_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
  $district_id = (string) ($map_row['dungeon_id'] ?? '');
  $district_payload = is_array($map_data['district'] ?? NULL) ? $map_data['district'] : [];
  if ($district_id === ''
    || (string) ($rooms[0]['room_id'] ?? '') !== $district_id
    || (string) ($district_payload['district_id'] ?? '') !== $district_id
    || (string) ($district_payload['room_id'] ?? '') !== $district_id
    || (int) ($district_payload['campaign_id'] ?? 0) !== $campaign_id) {
    throw new \RuntimeException('Trusted district copy must use one campaign-scoped identity for district and active-room surfaces.');
  }
  $initial_layout = (string) $rooms[0]['layout_data'];
  $initial_contents = (string) $rooms[0]['contents_data'];

  $initial_actor_count = (int) $database->select('dc_campaign_characters', 'c')
    ->condition('campaign_id', $campaign_id)
    ->countQuery()
    ->execute()
    ->fetchField();
  if ($initial_actor_count !== 0) {
    throw new \RuntimeException('Campaign copy created actor rows before character selection.');
  }

  $character_repository = \Drupal::service('dungeoncrawler_content.character_repository');
  $selected_character = $character_repository->loadCharacter(5871);
  if (!is_object($selected_character)) {
    throw new \RuntimeException('Canonical test character 5871 is unavailable.');
  }
  $runtime_record = \Drupal::service('dungeoncrawler_content.campaign_character_runtime_resolver')
    ->upsertRuntimeRecord($campaign_id, $selected_character, $selected_character);
  $runtime_character_id = (int) ($runtime_record['id'] ?? 0);
  if ($runtime_character_id <= 0) {
    throw new \RuntimeException('Selected character runtime row was not inserted.');
  }

  $actor_started_at = hrtime(TRUE);
  \Drupal::service('dungeoncrawler_content.runtime_bootstrap')
    ->ensureRuntimeReady($campaign_id, $runtime_character_id);
  $actor_ms = (int) round((hrtime(TRUE) - $actor_started_at) / 1000000);
  if ($actor_ms >= 1000) {
    throw new \RuntimeException(sprintf('Actor readiness took %d ms; expected less than 1000 ms.', $actor_ms));
  }

  $map_id = (string) $database->select('dc_campaign_maps', 'm')
    ->fields('m', ['dungeon_id'])
    ->condition('campaign_id', $campaign_id)
    ->condition('dungeon_id', $active['dungeon_id'])
    ->range(0, 1)
    ->execute()
    ->fetchField();
  $position_h3 = (string) $database->select('dc_campaign_characters', 'c')
    ->fields('c', ['position_h3'])
    ->condition('id', $runtime_character_id)
    ->execute()
    ->fetchField();
  $native = (new NativeRoomPositionResolver($database))->findTuple(
    $campaign_id,
    'Forseti',
    0,
    $position_h3,
  );
  if (!is_array($native)) {
    throw new \RuntimeException('Selected actor has no native copied-district position.');
  }
  $district_rows = $database->select('dc_campaign_maps', 'm')
    ->fields('m', ['id', 'dungeon_id', 'campaign_id'])
    ->condition('campaign_id', $campaign_id)
    ->execute()
    ->fetchAll(\PDO::FETCH_ASSOC);
  $actor_h3_query = $database->select('dungeoncrawler_content_h3_room_cells', 'h');
  $actor_h3_query->innerJoin('dc_campaign_maps', 'm', 'm.dungeon_id = h.dungeon_id');
  $actor_h3_rows = $actor_h3_query
    ->fields('h', ['dungeon_id', 'room_id', 'h3_index'])
    ->condition('m.campaign_id', $campaign_id)
    ->condition('m.level_id', 0)
    ->condition('h.h3_index', $position_h3)
    ->execute()
    ->fetchAll(\PDO::FETCH_ASSOC);
  $matching_districts = array_values(array_filter(
    $district_rows,
    static fn(array $row): bool => (string) ($row['dungeon_id'] ?? '') === $map_id
  ));
  if (count($matching_districts) !== 1
    || count($actor_h3_rows) !== 1
    || (string) ($actor_h3_rows[0]['dungeon_id'] ?? '') !== $map_id) {
    throw new \RuntimeException(sprintf(
      'Trusted copy identity did not converge: maps=%s h3=%s expected=%s.',
      json_encode($district_rows, JSON_UNESCAPED_SLASHES),
      json_encode($actor_h3_rows, JSON_UNESCAPED_SLASHES),
      $map_id,
    ));
  }

  $neighbor_h3 = array_values(array_filter(
    H3SpatialHelper::h3GridDisk($position_h3, 1),
    static fn(string $candidate): bool => $candidate !== strtolower($position_h3),
  ));
  $target_h3 = $database->select('dungeoncrawler_content_h3_room_cells', 'c')
    ->fields('c', ['h3_index'])
    ->condition('dungeon_id', $map_id)
    ->condition('room_id', (string) $native['room_id'])
    ->condition('h3_index', $neighbor_h3, 'IN')
    ->condition('cell_role', 'room_hex')
    ->condition('h3_resolution', 14)
    ->range(0, 1)
    ->execute()
    ->fetchField();
  if (!is_string($target_h3) || $target_h3 === '') {
    throw new \RuntimeException('No adjacent copied H3 cell is available for the move gate.');
  }
  $move_request = Request::create(
    sprintf('/api/campaign/%d/entity/%s/move', $campaign_id, $runtime_record['instance_id']),
    'POST',
    [],
    [],
    [],
    ['CONTENT_TYPE' => 'application/json'],
    json_encode([
      'moveId' => 'trusted-copy-move-gate',
      'actorId' => (string) $runtime_record['instance_id'],
      'targetH3' => $target_h3,
    ], JSON_THROW_ON_ERROR),
  );
  $entity_controller = \Drupal::service('class_resolver')
    ->getInstanceFromDefinition(CampaignEntityController::class);
  $move_response = $entity_controller->moveEntity(
    $campaign_id,
    (string) $runtime_record['instance_id'],
    $move_request,
  );
  $move_payload = json_decode((string) $move_response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
  if (!$move_response->isSuccessful() || empty($move_payload['success'])) {
    throw new \RuntimeException('The trusted-copy movement request failed.');
  }
  $runtime_actor = $database->select('dc_campaign_characters', 'c')
    ->fields('c', ['position_h3', 'position_level_id', 'state_data'])
    ->condition('campaign_id', $campaign_id)
    ->condition('id', $runtime_character_id)
    ->execute()
    ->fetchAssoc();
  $runtime_actor_state = json_decode((string) ($runtime_actor['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
  if (($runtime_actor['position_h3'] ?? NULL) !== $target_h3
    || (int) ($runtime_actor['position_level_id'] ?? 0) !== 0
    || ($runtime_actor_state['placement']['h3_index_res14'] ?? NULL) !== $target_h3) {
    throw new \RuntimeException('The actor placement did not receive the committed movement.');
  }
  $level_edge = $database->select('dc_campaign_connections', 'c')
    ->fields('c', ['from_h3_index_res14', 'to_h3_index_res14', 'to_dungeon_id'])
    ->condition('campaign_id', $campaign_id)
    ->condition('kind', 'stairs')
    ->condition('from_level_id', 0)
    ->condition('to_level_id', -1)
    ->condition('is_passable', 1)
    ->range(0, 1)
    ->execute()
    ->fetchAssoc();
  if (!is_array($level_edge)
    || (string) ($level_edge['from_h3_index_res14'] ?? '') === ''
    || (string) ($level_edge['to_h3_index_res14'] ?? '') === '') {
    throw new \RuntimeException('The level 0 to -1 immutable H3 edge is unavailable.');
  }
  $transition_request = Request::create(
    sprintf('/api/campaign/%d/entity/%s/move', $campaign_id, $runtime_record['instance_id']),
    'POST',
    [],
    [],
    [],
    ['CONTENT_TYPE' => 'application/json'],
    json_encode([
      'moveId' => 'trusted-copy-level-transition-gate',
      'actorId' => (string) $runtime_record['instance_id'],
      'targetH3' => (string) $level_edge['from_h3_index_res14'],
    ], JSON_THROW_ON_ERROR),
  );
  $transition_response = $entity_controller->moveEntity(
    $campaign_id,
    (string) $runtime_record['instance_id'],
    $transition_request,
  );
  $transition_payload = json_decode((string) $transition_response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
  $transition_h3 = (string) ($level_edge['from_h3_index_res14'] ?? '');
  if (!$transition_response->isSuccessful()
    || ($transition_payload['data']['targetH3'] ?? NULL) !== $transition_h3) {
    throw new RuntimeException('The level 0 to -1 H3 edge did not transition the actor.');
  }
  $actor_row = $database->select('dc_campaign_characters', 'c')
    ->fields('c', ['position_h3', 'position_level_id'])
    ->condition('id', $runtime_character_id)
    ->execute()
    ->fetchAssoc();
  if (($actor_row['position_h3'] ?? NULL) !== $transition_h3
    || (int) ($actor_row['position_level_id'] ?? 0) !== -1) {
    throw new \RuntimeException('The actor tuple did not commit to world level -1.');
  }
  $native = (new NativeRoomPositionResolver($database))->findTuple(
    $campaign_id,
    'Forseti',
    -1,
    $transition_h3,
  );
  if (!is_array($native)) {
    throw new \RuntimeException('The committed target H3 could not be resolved for launch.');
  }
  $map_id = (string) $native['dungeon_id'];
  $target_layout = $database->select('dc_campaign_districts', 'r')
    ->fields('r', ['layout_data'])
    ->condition('campaign_id', $campaign_id)
    ->condition('room_id', (string) $native['room_id'])
    ->execute()
    ->fetchField();
  $target_hexes = (array) (json_decode((string) $target_layout, TRUE, 512, JSON_THROW_ON_ERROR)['hexes'] ?? []);
  $layout_target_hex = array_values(array_filter(
    $target_hexes,
    static fn(array $hex): bool => strtolower((string) ($hex['h3_index_res14'] ?? '')) === $transition_h3,
  ));
  if ($layout_target_hex === []) {
    throw new \RuntimeException('The normalized lower-level layout is missing the target H3.');
  }

  $request_stack = \Drupal::service('request_stack');
  $request = Request::create('/hexmap', 'GET', [
    'campaign_id' => $campaign_id,
    'character_id' => $runtime_character_id,
    'map_id' => $map_id,
    'room_id' => (string) $native['room_id'],
    'start_q' => (int) $native['q'],
    'start_r' => (int) $native['r'],
    'display_resolution' => 14,
  ]);
  $request_stack->push($request);
  $controller = \Drupal::service('class_resolver')->getInstanceFromDefinition(HexMapController::class);
  $launch_started_at = hrtime(TRUE);
  $render = $controller->demo();
  $launch_ms = (int) round((hrtime(TRUE) - $launch_started_at) / 1000000);
  $request_stack->pop();
  $timings = (array) ($render['#attached']['drupalSettings']['dungeoncrawlerContent']['hexmapBootstrapPerf'] ?? []);
  $visual_state = (array) ($render['#attached']['drupalSettings']['dungeoncrawlerContent']['map_visual_state'] ?? []);
  $visible_player = array_values(array_filter(
    array_merge(
      (array) ($visual_state['occupants']['party'] ?? []),
      (array) ($visual_state['occupants']['entities'] ?? [])
    ),
    static fn(array $occupant): bool => (string) ($occupant['occupant_id'] ?? '') === (string) $runtime_record['instance_id']
  ));
  if (count($visible_player) !== 1) {
    throw new \RuntimeException('The actor is not visible after the level transition refresh.');
  }
  if ($launch_ms >= 5000
    || (int) ($timings['load_dungeon_payload_ms'] ?? 0) >= 1000
    || (int) ($timings['inject_campaign_characters_ms'] ?? 0) >= 1000
    || (int) ($timings['ensure_npc_psychology_ms'] ?? -1) !== 0) {
    throw new \RuntimeException(sprintf(
      'Trusted-copy launch remained expensive: total=%d load=%d actors=%d psychology=%d.',
      $launch_ms,
      (int) ($timings['load_dungeon_payload_ms'] ?? -1),
      (int) ($timings['inject_campaign_characters_ms'] ?? -1),
      (int) ($timings['ensure_npc_psychology_ms'] ?? -1),
    ));
  }

  $room_after_launch = $database->select('dc_campaign_districts', 'r')
    ->fields('r', ['layout_data', 'contents_data'])
    ->condition('campaign_id', $campaign_id)
    ->condition('room_id', (string) $rooms[0]['room_id'])
    ->execute()
    ->fetchAssoc();
  if ((string) ($room_after_launch['layout_data'] ?? '') !== $initial_layout
    || (string) ($room_after_launch['contents_data'] ?? '') !== $initial_contents) {
    throw new \RuntimeException('Hexmap launch mutated the copied district baseline.');
  }

  printf(
    "Trusted district campaign initialization passed: copy campaign=%d actor_ms=%d launch_ms=%d.\n",
    $campaign_id,
    $actor_ms,
    $launch_ms,
  );
}
finally {
  $transaction->rollBack();
  $account_switcher->switchBack();
}
