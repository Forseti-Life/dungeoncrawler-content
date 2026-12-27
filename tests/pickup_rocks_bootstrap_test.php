<?php

/**
 * Untouched Pickup Rocks campaign bootstrap gate, rolled back after execution.
 * Run from the Drupal web root: drush php:script modules/custom/dungeoncrawler_content/tests/pickup_rocks_bootstrap_test.php
 */

declare(strict_types=1);

use Drupal\Core\Form\FormState;
use Drupal\dungeoncrawler_content\Controller\CampaignController;
use Drupal\dungeoncrawler_content\Controller\CampaignEntityController;
use Symfony\Component\HttpFoundation\Request;
use Drupal\dungeoncrawler_content\Form\CampaignCreateForm;
use Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\user\Entity\User;

$db = \Drupal::database();
$transaction = $db->startTransaction('pickup_rocks_untouched_e2e');
$switcher = \Drupal::service('account_switcher');
$switcher->switchTo(User::load(1));
try {
  $form_state = (new FormState())->setValues([
    'name' => 'Pickup Rocks Untouched E2E',
    'theme' => 'pickup_rocks',
  ]);
  \Drupal::formBuilder()->submitForm(CampaignCreateForm::class, $form_state);
  if ($form_state->getErrors()) {
    throw new \RuntimeException('Campaign creation validation: ' . json_encode($form_state->getErrors(), JSON_THROW_ON_ERROR));
  }
  $form_state->setProgrammed(FALSE);
  $redirect = $form_state->getRedirect();
  $parameters = $redirect ? $redirect->getRouteParameters() : [];
  $campaign_id = (int) ($parameters['campaign_id'] ?? 0);
  if ($campaign_id <= 0) {
    $messages = \Drupal::messenger()->messagesByType('error');
    throw new \RuntimeException('Campaign creation did not redirect: ' . json_encode($messages, JSON_THROW_ON_ERROR));
  }
  printf("Created fresh Pickup Rocks campaign %d.\n", $campaign_id);

  $repository = \Drupal::service('dungeoncrawler_content.character_repository');
  $selected = NULL;
  foreach ($repository->getUserCharacters() as $candidate) {
    $data = $repository->getCharacterData($candidate);
    if ((int) ($candidate->campaign_id ?? 0) === 0
      && (int) $candidate->status === 1
      && ($candidate->type ?? '') === 'pc'
      && ($candidate->role ?? '') === 'player'
      && ($candidate->lifecycle_state ?? '') !== 'draft_library'
      && (int) ($data['character']['step'] ?? 8) >= 8) {
      $selected = $candidate;
      break;
    }
  }
  if (!$selected) {
    throw new \RuntimeException('No completed unattached player character is available to select.');
  }
  $controller = \Drupal::service('class_resolver')->getInstanceFromDefinition(CampaignController::class);
  $response = $controller->selectCharacter($campaign_id, (int) $selected->id);
  if (!$response->isRedirection() || !str_contains($response->getTargetUrl(), '/hexmap')) {
    throw new \RuntimeException('Character selection did not redirect to hexmap.');
  }
  $actor = $db->select('dc_campaign_characters', 'c')->fields('c')
    ->condition('campaign_id', $campaign_id)->condition('source_character_id', (int) $selected->id)
    ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
  if (count($actor) !== 1) {
    throw new \RuntimeException('Character selection did not create exactly one actor: ' . count($actor));
  }
  $actor = $actor[0];
  $h3 = (string) $actor['position_h3'];
  $world = (string) $actor['position_world_id'];
  $level = (int) $actor['position_level_id'];
  $position = (new NativeRoomPositionResolver($db))->findTuple($campaign_id, $world, $level, $h3);
  if (!is_array($position)) {
    throw new \RuntimeException("Selected actor has no native position: world=$world level=$level h3=$h3");
  }
  printf("Selected actor %s at %s, R10 %s, world %s level %d.\n", $actor['instance_id'], $h3, H3SpatialHelper::h3CellParent($h3, 10), $world, $level);
  $scope = \Drupal::service('dungeoncrawler_content.native_h3_scope')->forActor(
    $campaign_id, (string) $position['dungeon_id'], (int) $actor['id'], 1, 14, NULL, TRUE, TRUE,
  );
  if (!is_array($scope)) {
    throw new \RuntimeException('Selected actor has no native H3 scope.');
  }
  $origin_r10 = H3SpatialHelper::h3CellParent($h3, 10);
  $neighborhood = H3SpatialHelper::h3GridDisk($origin_r10, 1);
  $states = $scope['streaming_status'] ?? [];
  if (count($neighborhood) !== 7 || array_diff($neighborhood, array_keys($states)) || array_diff(array_keys($states), $neighborhood)) {
    throw new \RuntimeException('Expected exactly current R10 plus six same-level neighbors: ' . json_encode($states, JSON_THROW_ON_ERROR));
  }
  foreach ($neighborhood as $district) {
    $entry = $states[$district];
    if (($entry['status'] ?? '') !== 'ready' || empty($entry['source_id']) || empty($entry['source_version_id']) || (int) ($entry['realized_cells'] ?? 0) <= 0) {
      throw new \RuntimeException('Same-level district is not ready and realized: ' . json_encode($entry, JSON_THROW_ON_ERROR));
    }
  }
  printf("All seven same-level canonical districts are ready and realized.\n");
  $target_district = array_values(array_filter($neighborhood, static fn(string $id): bool => $id !== $origin_r10))[0];
  $target_map = $db->select('dc_campaign_maps', 'm')->fields('m', ['dungeon_id'])
    ->condition('campaign_id', $campaign_id)->condition('source_dungeon_id', $states[$target_district]['source_id'])
    ->condition('level_id', $level)->execute()->fetchField();
  if (!is_string($target_map) || $target_map === '') {
    throw new \RuntimeException('Ready neighboring district has no campaign map: ' . $target_district);
  }
  $layout_json = $db->select('dc_campaign_districts', 'd')->fields('d', ['layout_data'])
    ->condition('campaign_id', $campaign_id)->condition('room_id', $target_map)->execute()->fetchField();
  $layout = json_decode((string) $layout_json, TRUE, 512, JSON_THROW_ON_ERROR);
  $candidates = [];
  foreach ($layout['hexes'] ?? [] as $hex) {
    $cell = strtolower((string) ($hex['h3_index_res14'] ?? ''));
    if ($cell === '' || ($hex['passable'] ?? TRUE) === FALSE
      || in_array(strtolower((string) ($hex['terrain_type'] ?? '')), ['void', 'wall', 'solid_rock', 'chasm', 'pit', 'noplatform', 'open_air'], TRUE)) continue;
    $candidates[$cell] = H3SpatialHelper::h3GridDistance($h3, $cell);
  }
  if ($candidates === []) throw new \RuntimeException('Neighbor has no passable R14 candidate: ' . $target_district);
  asort($candidates, SORT_NUMERIC);
  $target_h3 = array_key_first($candidates);
  $entity_controller = \Drupal::service('class_resolver')->getInstanceFromDefinition(CampaignEntityController::class);
  $move_request = Request::create('/api/campaign/' . $campaign_id . '/entity/' . $actor['instance_id'] . '/move', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
    'moveId' => 'pickup-rocks-e2e-first-neighbor', 'actorId' => $actor['instance_id'], 'targetH3' => $target_h3,
  ], JSON_THROW_ON_ERROR));
  $move_response = $entity_controller->moveEntity($campaign_id, $actor['instance_id'], $move_request);
  $payload = json_decode((string) $move_response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
  if (!$move_response->isSuccessful() || empty($payload['success'])) {
    throw new \RuntimeException('Ordinary move to nearest passable neighbor ' . $target_h3 . ' failed HTTP ' . $move_response->getStatusCode() . ': ' . json_encode($payload, JSON_THROW_ON_ERROR));
  }
  $committed_h3 = (string) $db->select('dc_campaign_characters', 'c')->fields('c', ['position_h3'])->condition('id', $actor['id'])->execute()->fetchField();
  if ($committed_h3 !== $target_h3 || H3SpatialHelper::h3CellParent($committed_h3, 10) !== $target_district) {
    throw new \RuntimeException('Committed actor H3 does not match target district.');
  }
  printf("Committed ordinary move from %s to %s (%s).\n", $h3, $target_h3, $target_district);
  $new_scope = \Drupal::service('dungeoncrawler_content.native_h3_scope')->forActor(
    $campaign_id, $target_map, (int) $actor['id'], 1, 14, NULL, TRUE, TRUE,
  );
  if (!is_array($new_scope) || ($new_scope['h3_index_res14'] ?? '') !== $target_h3
    || ($new_scope['district_r10'] ?? '') !== $target_district) {
    throw new \RuntimeException('Actor H3/R10 scope did not follow committed move: ' . json_encode($new_scope, JSON_THROW_ON_ERROR));
  }
  $expected_new = H3SpatialHelper::h3GridDisk($target_district, 1);
  $new_states = $new_scope['streaming_status'] ?? [];
  if (array_diff($expected_new, array_keys($new_states)) || array_diff(array_keys($new_states), $expected_new)) {
    throw new \RuntimeException('Scope delta does not match the new seven-district neighborhood: ' . json_encode(array_keys($new_states), JSON_THROW_ON_ERROR));
  }
  $entered = array_values(array_diff($expected_new, $neighborhood));
  $left = array_values(array_diff($neighborhood, $expected_new));
  printf("Scope delta entered=%s left=%s.\n", json_encode($entered), json_encode($left));
  $missing = NULL;
  foreach ($entered as $district) {
    $status = $new_states[$district];
    if (($status['status'] ?? '') === 'missing' && ($status['generation_required'] ?? FALSE) === TRUE) {
      $missing = $district;
      break;
    }
  }
  if ($missing === NULL) throw new \RuntimeException('Expected an ungenerated neighboring district for approval testing.');
  $queue = \Drupal::service('dungeoncrawler_content.forest_cave_district_queue');
  if ($queue->status($campaign_id, $world, $level, $missing) !== NULL) {
    throw new \RuntimeException('Missing district was automatically enqueued before approval: ' . $missing);
  }
  $missing_h3 = H3SpatialHelper::h3CellCenterIndex($missing, 14);
  $request = static fn(array $body): Request => Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
  $missing_move = $entity_controller->moveEntity($campaign_id, $actor['instance_id'], $request([
    'moveId' => 'pickup-rocks-e2e-missing', 'actorId' => $actor['instance_id'], 'targetH3' => $missing_h3,
  ]));
  $missing_body = json_decode((string) $missing_move->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
  if ($missing_move->getStatusCode() !== 404 || ($missing_body['code'] ?? '') !== 'district_missing'
    || ($missing_body['district']['generation_required'] ?? FALSE) !== TRUE) {
    throw new \RuntimeException('Missing target did not request approval: HTTP ' . $missing_move->getStatusCode() . ' ' . json_encode($missing_body, JSON_THROW_ON_ERROR));
  }
  $cancel = $entity_controller->generateDistrict($request(['targetH3' => $missing_h3, 'acknowledge' => FALSE]), $campaign_id, $actor['instance_id']);
  if ($cancel->getStatusCode() !== 400 || $queue->status($campaign_id, $world, $level, $missing) !== NULL) {
    throw new \RuntimeException('Cancelled generation unexpectedly queued work: HTTP ' . $cancel->getStatusCode() . ' ' . $cancel->getContent());
  }
  $approval = $entity_controller->generateDistrict($request(['targetH3' => $missing_h3, 'acknowledge' => TRUE]), $campaign_id, $actor['instance_id']);
  if ($approval->getStatusCode() !== 202 || $queue->status($campaign_id, $world, $level, $missing) === NULL) {
    throw new \RuntimeException('Explicit approval did not enqueue generation: HTTP ' . $approval->getStatusCode() . ' ' . $approval->getContent());
  }
  printf("Missing %s was not queued on discovery or cancellation, and was queued after approval.\n", $missing);
  $current_h3 = $target_h3;
  $current_r10 = $target_district;
  $previous_disk = $expected_new;
  $remaining = array_fill_keys(array_values(array_diff($neighborhood, [$origin_r10, $target_district])), TRUE);
  while ($remaining !== []) {
    $adjacent = array_values(array_intersect(array_keys($remaining), H3SpatialHelper::h3GridDisk($current_r10, 1)));
    if ($adjacent === []) {
      $return = $entity_controller->moveEntity($campaign_id, $actor['instance_id'], $request([
        'moveId' => 'pickup-rocks-e2e-return-origin-' . count($remaining), 'actorId' => $actor['instance_id'], 'targetH3' => $h3,
      ]));
      $return_body = json_decode((string) $return->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!$return->isSuccessful() || empty($return_body['success'])) throw new \RuntimeException('Return to origin failed: HTTP ' . $return->getStatusCode() . ' ' . json_encode($return_body, JSON_THROW_ON_ERROR));
      try {
        \Drupal::service('dungeoncrawler_content.district_predictive_prefetch')->prefetchAfterMovement(
          $campaign_id, $world, $level, $return_body['data']['path'],
        );
      }
      catch (\Throwable $exception) {
        throw new \RuntimeException('Approved missing district breaks confirmed-movement prefetch: ' . $exception->getMessage(), 0, $exception);
      }
      $current_h3 = $h3;
      $current_r10 = $origin_r10;
      $previous_disk = $neighborhood;
      continue;
    }
    $next_r10 = $adjacent[0];
    $next_map = $db->select('dc_campaign_maps', 'm')->fields('m', ['dungeon_id'])
      ->condition('campaign_id', $campaign_id)->condition('source_dungeon_id', $states[$next_r10]['source_id'])
      ->condition('level_id', $level)->execute()->fetchField();
    if (!is_string($next_map) || $next_map === '') throw new \RuntimeException('Previously realized campaign map disappeared: ' . $next_r10);
    $layout_json = $db->select('dc_campaign_districts', 'd')->fields('d', ['layout_data'])
      ->condition('campaign_id', $campaign_id)->condition('room_id', $next_map)->execute()->fetchField();
    $layout = json_decode((string) $layout_json, TRUE, 512, JSON_THROW_ON_ERROR);
    $candidates = [];
    foreach ($layout['hexes'] ?? [] as $hex) {
      $cell = strtolower((string) ($hex['h3_index_res14'] ?? ''));
      if ($cell === '' || ($hex['passable'] ?? TRUE) === FALSE
        || in_array(strtolower((string) ($hex['terrain_type'] ?? '')), ['void', 'wall', 'solid_rock', 'chasm', 'pit', 'noplatform', 'open_air'], TRUE)) continue;
      $candidates[$cell] = H3SpatialHelper::h3GridDistance($current_h3, $cell);
    }
    if ($candidates === []) {
      $blocked_h3 = (string) ($layout['hexes'][0]['h3_index_res14'] ?? '');
      if ($blocked_h3 === '') throw new \RuntimeException('Neighbor has no R14 geometry: ' . $next_r10);
      $blocked = $entity_controller->moveEntity($campaign_id, $actor['instance_id'], $request([
        'moveId' => 'pickup-rocks-e2e-blocked-' . $next_r10, 'actorId' => $actor['instance_id'], 'targetH3' => $blocked_h3,
      ]));
      if ($blocked->isSuccessful()) throw new \RuntimeException('All-wall district accepted movement: ' . $next_r10);
      $stored_h3 = (string) $db->select('dc_campaign_characters', 'c')->fields('c', ['position_h3'])->condition('id', $actor['id'])->execute()->fetchField();
      if ($stored_h3 !== $current_h3) throw new \RuntimeException('Blocked movement changed actor H3: ' . $next_r10);
      $terrain_counts = array_count_values(array_map(static fn(array $hex): string => (string) ($hex['terrain_type'] ?? ''), $layout['hexes']));
      throw new \RuntimeException('Ready neighboring district is not traversable: R10=' . $next_r10
        . ' source=' . $states[$next_r10]['source_id'] . ' version=' . $states[$next_r10]['source_version_id']
        . ' terrain=' . json_encode($terrain_counts, JSON_THROW_ON_ERROR)
        . ' move=' . $blocked->getStatusCode() . ' ' . $blocked->getContent());
    }
    asort($candidates, SORT_NUMERIC);
    $next_h3 = array_key_first($candidates);
    $move = $entity_controller->moveEntity($campaign_id, $actor['instance_id'], $request([
      'moveId' => 'pickup-rocks-e2e-' . $next_r10, 'actorId' => $actor['instance_id'], 'targetH3' => $next_h3,
    ]));
    $body = json_decode((string) $move->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!$move->isSuccessful() || empty($body['success'])) {
      throw new \RuntimeException('Ordinary move ' . $current_h3 . ' -> ' . $next_h3 . ' failed HTTP ' . $move->getStatusCode() . ': ' . json_encode($body, JSON_THROW_ON_ERROR));
    }
    $stored_h3 = (string) $db->select('dc_campaign_characters', 'c')->fields('c', ['position_h3'])->condition('id', $actor['id'])->execute()->fetchField();
    if ($stored_h3 !== $next_h3 || H3SpatialHelper::h3CellParent($stored_h3, 10) !== $next_r10) throw new \RuntimeException('Actor H3/R10 not persisted after move to ' . $next_r10);
    $next_scope = \Drupal::service('dungeoncrawler_content.native_h3_scope')->forActor($campaign_id, $next_map, (int) $actor['id'], 1, 14, NULL, TRUE, TRUE);
    $expected_disk = H3SpatialHelper::h3GridDisk($next_r10, 1);
    if (!is_array($next_scope) || ($next_scope['h3_index_res14'] ?? '') !== $next_h3 || ($next_scope['district_r10'] ?? '') !== $next_r10
      || array_diff($expected_disk, array_keys($next_scope['streaming_status'] ?? []))
      || array_diff(array_keys($next_scope['streaming_status'] ?? []), $expected_disk)) {
      throw new \RuntimeException('Actor ownership or scope delta invalid after move to ' . $next_r10);
    }
    printf("Committed %s -> %s; scope entered=%s left=%s.\n", $current_r10, $next_r10, json_encode(array_values(array_diff($expected_disk, $previous_disk))), json_encode(array_values(array_diff($previous_disk, $expected_disk))));
    $current_h3 = $next_h3;
    $current_r10 = $next_r10;
    $previous_disk = $expected_disk;
    unset($remaining[$next_r10]);
  }
  printf("Checked all six initial neighboring districts; wall-only districts remained unentered.\n");
  $vertical = \Drupal::service('dungeoncrawler_content.native_h3_scope')->reachableVerticalDistricts($origin_r10, $world, $level);
  printf("Origin vertical eligibility: %s\n", json_encode($vertical, JSON_THROW_ON_ERROR));
}
finally {
  $transaction->rollBack();
  $switcher->switchBack();
}
