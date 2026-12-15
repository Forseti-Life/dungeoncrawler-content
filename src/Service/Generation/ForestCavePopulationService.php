<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\UserSession;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;

/**
 * Materializes a district's immutable creature plan through actor authority.
 */
final class ForestCavePopulationService implements ForestCavePopulationInterface {

  public function __construct(
    private readonly Connection $database,
    private readonly DistrictActorPopulationService $planner,
    private readonly ActorCommandProcessor $actors,
  ) {}

  public function populate(array $request, string $runtime_district_id, array $proposal): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('forest_cave_population_transaction_required');
    }
    if (($request['population_rule'] ?? NULL) !== ForestCaveDistrictQueue::POPULATION_RULE
      || !is_int($request['campaign_id'] ?? NULL) || $request['campaign_id'] <= 0
      || !is_int($request['party_level'] ?? NULL) || $request['party_level'] <= 0
      || !is_string($request['world_id'] ?? NULL) || $request['world_id'] === ''
      || !is_int($request['level_id'] ?? NULL)
      || !is_string($request['district_h3'] ?? NULL)
      || !is_string($request['seed'] ?? NULL) || $request['seed'] === ''
      || $runtime_district_id === '') {
      throw new \InvalidArgumentException('forest_cave_population_request_invalid');
    }
    $campaign_id = $request['campaign_id'];
    $existing = $this->database->select('dc_forest_cave_population', 'p')->fields('p')
      ->condition('campaign_id', $campaign_id)->condition('runtime_district_id', $runtime_district_id)
      ->forUpdate()->execute()->fetchAssoc();
    if (is_array($existing)) {
      $json = (string) $existing['population_payload'];
      if (!hash_equals((string) $existing['payload_hash'], hash('sha256', $json))) {
        throw new \RuntimeException('forest_cave_population_snapshot_integrity_invalid');
      }
      $saved = json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
      if (($saved['request'] ?? NULL) !== $request || ($saved['proposal_hash'] ?? NULL) !== $this->proposalHash($proposal)) {
        throw new \RuntimeException('forest_cave_population_snapshot_conflict');
      }
      return;
    }
    $map = $this->database->select('dc_campaign_maps', 'm')->fields('m', ['world_id', 'level_id'])
      ->condition('campaign_id', $campaign_id)->condition('dungeon_id', $runtime_district_id)
      ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($map) !== 1 || $map[0]['world_id'] !== $request['world_id']
      || (int) $map[0]['level_id'] !== $request['level_id']) {
      throw new \RuntimeException('forest_cave_population_map_invalid');
    }
    $owner = $this->database->select('dc_campaigns', 'c')->fields('c', ['uid'])
      ->condition('id', $campaign_id)->range(0, 1)->execute()->fetchField();
    if ((int) $owner <= 0) {
      throw new \RuntimeException('forest_cave_population_campaign_owner_missing');
    }
    $occupied = $this->database->select('dc_campaign_characters', 'c')->fields('c', ['position_h3'])
      ->condition('campaign_id', $campaign_id)->condition('position_world_id', $request['world_id'])
      ->condition('position_level_id', $request['level_id'])->execute()->fetchCol();
    $occupied = array_values(array_filter($occupied, static fn($cell): bool => is_string($cell) && $cell !== ''));
    $seed = hash('sha256', json_encode([
      $request['campaign_id'], $request['world_id'], $request['level_id'],
      $request['district_h3'], $request['seed'],
    ], JSON_THROW_ON_ERROR));
    $prepared = $this->planner->prepare($request['party_level'], $proposal, $seed, $occupied);
    $principal = new UserSession(['uid' => (int) $owner]);
    foreach ($prepared['population']['placements'] as &$placement) {
      $key = $placement['actor_id'] . ':' . $placement['version'];
      $payload = $prepared['definition_payloads'][$key] ?? NULL;
      $state = is_array($payload) ? ($payload['state_data'] ?? NULL) : NULL;
      if (!is_array($state) || ($payload['actor_type'] ?? NULL) !== 'npc'
        || ($payload['actor_id'] ?? NULL) !== $placement['actor_id']
        || ($payload['version'] ?? NULL) !== $placement['version']) {
        throw new \UnexpectedValueException('forest_cave_population_definition_invalid:' . $key);
      }
      foreach (['hp_current', 'max_hp', 'ac', 'level'] as $field) {
        if (!is_int($state[$field] ?? NULL)) {
          throw new \UnexpectedValueException('forest_cave_population_stat_missing:' . $key . ':' . $field);
        }
      }
      $mapped = $this->database->select('dungeoncrawler_content_h3_room_cells', 'h')
        ->condition('dungeon_id', $runtime_district_id)->condition('room_id', $runtime_district_id)
        ->condition('h3_resolution', 14)->condition('cell_role', 'room_hex')
        ->condition('h3_index', $placement['h3_index'])->countQuery()->execute()->fetchField();
      if ((int) $mapped !== 1) {
        throw new \RuntimeException('forest_cave_population_placement_unmapped');
      }
      $instance_id = 'fc-' . substr(hash('sha256', $runtime_district_id . ':' . $placement['instance_key']), 0, 60);
      $placement['instance_id'] = $instance_id;
      $state['content_id'] = $placement['actor_id'];
      $state['source_canonical_actor_id'] = $placement['actor_id'];
      $state['source_canonical_actor_version'] = $placement['version'];
      $state['_spawn'] = ['room_id' => $runtime_district_id, 'placement_instance_id' => $instance_id];
      $character = array_replace($state, ['name' => $placement['name'], 'type' => 'npc', 'step' => 8]);
      $receipt = $this->actors->createPrepared('actor.campaign.instantiate', [
        'instance_id' => $instance_id,
        'campaign_id' => $campaign_id,
        'type' => 'npc',
        'role' => (string) ($state['role'] ?? 'npc'),
        'name' => $placement['name'],
        'level' => $state['level'],
        'ancestry' => (string) ($state['ancestry'] ?? ''),
        'class' => (string) ($state['class'] ?? ''),
        'hp_current' => $state['hp_current'],
        'hp_max' => $state['max_hp'],
        'armor_class' => $state['ac'],
        'experience_points' => (int) ($state['experience_points'] ?? 0),
        'portrait' => (string) ($state['portrait'] ?? ''),
        'position_h3' => $placement['h3_index'],
        'position_world_id' => $request['world_id'],
        'position_level_id' => $request['level_id'],
        'character_data' => json_encode($character, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'state_data' => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'status' => 1,
        'lifecycle_state' => 'campaign_npc',
        'is_active' => 1,
        'joined' => time(),
        'updated' => time(),
      ], $principal);
      if (($receipt['committed'] ?? FALSE) !== TRUE || (int) ($receipt['actor_row_id'] ?? 0) <= 0) {
        throw new \RuntimeException('forest_cave_population_actor_not_committed');
      }
    }
    unset($placement);
    $snapshot = [
      'request' => $request,
      'proposal_hash' => $this->proposalHash($proposal),
      'seed' => $seed,
      'target' => $prepared['target'],
      'population' => $prepared['population'],
      'definition_payloads' => $prepared['definition_payloads'],
      'rejected_definitions' => $prepared['rejected_definitions'],
    ];
    $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $this->database->insert('dc_forest_cave_population')->fields([
      'runtime_district_id' => $runtime_district_id,
      'campaign_id' => $campaign_id,
      'population_payload' => $json,
      'payload_hash' => hash('sha256', $json),
      'created' => time(),
    ])->execute();
  }

  private function proposalHash(array $proposal): string {
    return hash('sha256', json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
  }

}
