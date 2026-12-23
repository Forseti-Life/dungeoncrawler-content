<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Geometry\DistrictSurfaceLocator;

/**
 * Completes arrival (discovery) objectives from where a player stands.
 *
 * Campaigns load whole districts as one room, so "arriving" at an authored
 * location means standing on a hex of that location's district surface group.
 * This is the single authority for explore/investigate objectives that do not
 * require Search: room discovery events and in-district movement both route
 * here.
 */
class LocationPresenceService {

  public function __construct(
    protected Connection $database,
    protected QuestTrackerService $questTracker,
    protected SensoryPerceptionService $sensoryPerception,
  ) {}

  /**
   * Sync arrival objectives for a player actor at its current runtime hex.
   *
   * @return array<int, string>
   *   Completed objective ids.
   */
  public function syncActorArrival(int $campaign_id, string $actor_id, array $dungeon_data): array {
    $actor = NULL;
    foreach ((array) ($dungeon_data['entities'] ?? []) as $entity) {
      if (is_array($entity) && in_array($actor_id, [
        (string) ($entity['instance_id'] ?? ''),
        (string) ($entity['entity_instance_id'] ?? ''),
      ], TRUE)) {
        $actor = $entity;
        break;
      }
    }
    if (!is_array($actor) || ($actor['entity_type'] ?? NULL) !== 'player_character') {
      return [];
    }
    $character_id = (int) $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id'])
      ->condition('c.campaign_id', $campaign_id)
      ->condition('c.instance_id', $actor_id)
      ->condition('c.type', 'pc')
      ->condition('c.role', 'player')
      ->range(0, 1)->execute()->fetchField();
    if ($character_id <= 0) {
      throw new \RuntimeException(sprintf('Arrival sync: player actor %s has no campaign character in campaign %d.', $actor_id, $campaign_id));
    }
    $active_room_id = (string) ($dungeon_data['active_room_id'] ?? '');
    $room = NULL;
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $candidate) {
      if (is_array($candidate) && ($candidate['room_id'] ?? NULL) === $active_room_id) {
        $room = $candidate;
        break;
      }
    }
    if ($room === NULL) {
      throw new \RuntimeException(sprintf('Arrival sync: active room %s is missing from campaign %d.', $active_room_id, $campaign_id));
    }
    return $this->syncArrivalObjectives(
      $campaign_id,
      $character_id,
      $this->sensoryPerception->standingLocationIds($actor, $room)
    );
  }

  /**
   * Sync arrival objectives when a campaign room is first discovered.
   *
   * Every character with quest progress is credited with the room itself;
   * player characters standing in it are also credited with the district
   * surface location under their hex.
   *
   * @param array<int, string> $room_identifiers
   *   Room identifiers carried by the discovery event.
   *
   * @return array<int, string>
   *   Completed objective ids.
   */
  public function syncRoomDiscovery(int $campaign_id, string $room_id, array $room_identifiers): array {
    $row = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['room_id', 'source_room_id', 'layout_data'])
      ->condition('r.campaign_id', $campaign_id)
      ->condition('r.room_id', $room_id)
      ->range(0, 1)->execute()->fetchAssoc();
    if (!is_array($row)) {
      throw new \RuntimeException(sprintf('Room discovery sync: campaign %d room %s is missing.', $campaign_id, $room_id));
    }
    $room = json_decode((string) $row['layout_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $room['room_id'] = $row['room_id'];
    $room['source_room_id'] = $row['source_room_id'];
    $base_ids = array_merge($room_identifiers, DistrictSurfaceLocator::roomLocationIds($room));

    $standing = [];
    $players = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'position_h3', 'position_world_id', 'position_level_id'])
      ->condition('c.campaign_id', $campaign_id)
      ->condition('c.type', 'pc')
      ->condition('c.role', 'player')
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($players as $player) {
      $h3 = strtolower(trim((string) ($player['position_h3'] ?? '')));
      if ($h3 === '') {
        continue;
      }
      $native = (new NativeRoomPositionResolver($this->database))->findTuple(
        $campaign_id,
        (string) ($player['position_world_id'] ?? ''),
        (int) ($player['position_level_id'] ?? 0),
        $h3,
      );
      if (!is_array($native) || (string) $native['room_id'] !== $room_id) {
        continue;
      }
      $standing[(int) $player['id']] = $this->sensoryPerception->standingLocationIds(
        ['position_h3' => $h3, 'q' => (int) $native['q'], 'r' => (int) $native['r'], 'id' => (string) $player['id']],
        $room
      );
    }

    $character_ids = $this->database->select('dc_campaign_quest_progress', 'p')
      ->fields('p', ['character_id'])
      ->condition('p.campaign_id', $campaign_id)
      ->isNotNull('p.character_id')
      ->distinct()
      ->execute()->fetchCol();
    $completed = [];
    foreach ($character_ids as $character_id) {
      $completed = array_merge($completed, $this->syncArrivalObjectives(
        $campaign_id,
        (int) $character_id,
        array_merge($base_ids, $standing[(int) $character_id] ?? [])
      ));
    }
    return $completed;
  }

  /**
   * Complete revealed current-phase arrival objectives at these locations.
   *
   * @param array<int, string> $location_ids
   *   Identifiers of the place the character is standing in.
   *
   * @return array<int, string>
   *   Completed objective ids.
   */
  public function syncArrivalObjectives(int $campaign_id, int $character_id, array $location_ids): array {
    $targets = [];
    foreach ($location_ids as $id) {
      $id = strtolower(trim((string) $id));
      if ($id !== '') {
        $targets[$id] = TRUE;
      }
    }
    if ($targets === []) {
      return [];
    }
    $quest_ids = $this->database->select('dc_campaign_quest_progress', 'p')
      ->fields('p', ['quest_id'])
      ->condition('p.campaign_id', $campaign_id)
      ->condition('p.character_id', $character_id)
      ->isNull('p.completed_at')
      ->execute()->fetchCol();
    $completed = [];
    foreach ($quest_ids as $quest_id) {
      // A completion can advance the phase and reveal further arrival
      // objectives at the same place, so re-read until nothing matches.
      while (TRUE) {
        $progress = $this->database->select('dc_campaign_quest_progress', 'p')
          ->fields('p', ['objective_states', 'current_phase'])
          ->condition('p.campaign_id', $campaign_id)
          ->condition('p.quest_id', $quest_id)
          ->condition('p.character_id', $character_id)
          ->range(0, 1)->execute()->fetchAssoc();
        if (!is_array($progress)) {
          throw new \RuntimeException("Arrival progress missing for campaign {$campaign_id} quest {$quest_id} character {$character_id}.");
        }
        $phases = json_decode((string) $progress['objective_states'], TRUE, 512, JSON_THROW_ON_ERROR);
        $current_phase = max(1, (int) $progress['current_phase']);
        $matches = [];
        foreach ($phases as $phase) {
          if ((int) ($phase['phase'] ?? 0) === $current_phase) {
            $matches = array_values(array_diff(
              $this->collectArrivalMatches((array) ($phase['objectives'] ?? []), $targets),
              $completed
            ));
            break;
          }
        }
        if ($matches === []) {
          break;
        }
        foreach ($matches as $objective_id) {
          $result = $this->questTracker->updateObjectiveProgress($campaign_id, (string) $quest_id, $objective_id, 1, $character_id);
          if (empty($result['success'])) {
            throw new \RuntimeException(sprintf(
              'Arrival progress failed for campaign %d quest %s objective %s character %d: %s',
              $campaign_id, $quest_id, $objective_id, $character_id, (string) ($result['error'] ?? 'unknown error')
            ));
          }
          $completed[] = $objective_id;
        }
      }
    }
    return $completed;
  }

  /**
   * @return array<int, string>
   */
  protected function collectArrivalMatches(array $objectives, array $targets): array {
    $matches = [];
    foreach ($objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      $location = '';
      foreach (['location', 'location_id', 'target'] as $location_field) {
        $location = strtolower(trim((string) ($objective[$location_field] ?? '')));
        if ($location !== '') {
          break;
        }
      }
      $revealed = !array_key_exists('revealed', $objective) || !empty($objective['revealed']);
      if (in_array((string) ($objective['type'] ?? ''), ['explore', 'investigate'], TRUE)
        && empty($objective['search_narration'])
        && empty($objective['completed'])
        && $revealed
        && $location !== ''
        && isset($targets[$location])) {
        $objective_id = trim((string) ($objective['objective_id'] ?? ''));
        if ($objective_id !== '') {
          $matches[] = $objective_id;
        }
      }
      $matches = array_merge($matches, $this->collectArrivalMatches((array) ($objective['children'] ?? []), $targets));
    }
    return array_values(array_unique($matches));
  }

}
