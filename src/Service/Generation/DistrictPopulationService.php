<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;

/**
 * Populates a generated campaign district through the canonical actor pipeline.
 *
 * This implementation currently uses the Forest/Cave population rule and
 * receipt storage.
 */
final class DistrictPopulationService implements DistrictPopulationInterface {

  public function __construct(
    private readonly Connection $database,
    private readonly ActorCandidateResolver $candidates,
    private readonly ActorInstantiationService $instantiation,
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
    $campaign_id = (int) $request['campaign_id'];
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
    $occupied = $this->database->select('dc_campaign_characters', 'c')->fields('c', ['position_h3'])
      ->condition('campaign_id', $campaign_id)
      ->condition('position_world_id', $request['world_id'])
      ->condition('position_level_id', $request['level_id'])
      ->execute()->fetchCol();
    $occupied = array_values(array_filter($occupied, static fn($cell): bool => is_string($cell) && $cell !== ''));
    $seed = hash('sha256', json_encode([
      $campaign_id, $request['world_id'], $request['level_id'],
      $request['district_h3'], $request['seed'],
    ], JSON_THROW_ON_ERROR));
    $candidate_receipt = $this->candidates->resolve([
      'profile_id' => (string) ($proposal['profile'] ?? ''),
      'class' => 'creature',
      'level' => (int) $request['party_level'],
    ]);
    $warnings = [];
    if (($candidate_receipt['status'] ?? NULL) !== ActorCandidateResolver::STATUS_CANONICAL) {
      $warning = sprintf(
        'canonical_coverage_missing:%s:%d',
        (string) ($proposal['profile'] ?? ''),
        (int) $request['party_level'],
      );
      $warnings[] = [
        'code' => $warning,
        'message' => 'District generated without creatures because no canonical creature matched this profile and level.',
      ];
      $target = DistrictPopulationPlanner::target((int) $request['party_level'], $seed);
      $placement_plan = [
        'schema_version' => ActorPlacementPlanner::SCHEMA_VERSION,
        'basis' => ActorPlacementPlanner::BASIS,
        'status' => ActorPlacementPlanner::STATUS_PLANNED,
        'profile_id' => (string) ($proposal['profile'] ?? ''),
        'seed' => $seed,
        'party_level' => (int) $request['party_level'],
        'target' => $target,
        'actor_count' => 0,
        'placements' => [],
        'legal_cells' => [],
        'legal_cell_count' => 0,
        'excluded' => [],
        'excluded_counts' => [],
        'evidence' => [
          'candidate_receipts' => 1,
          'canonical_candidates' => 0,
          'placement_count' => 0,
          'coverage_warning' => $warning,
        ],
      ];
      $instantiation_receipt = [
        'actor_count' => 0,
        'placements' => [],
      ];
    }
    else {
      $placement_plan = ActorPlacementPlanner::plan([
        'candidate_receipts' => [$candidate_receipt],
        'layout' => $proposal,
        'profile_id' => (string) ($proposal['profile'] ?? ''),
        'party_level' => (int) $request['party_level'],
        'seed' => $seed,
        'exclusions' => ['occupied_cells' => $occupied],
      ]);
      $instantiation_receipt = $this->instantiation->instantiate([
        'placement_plan' => $placement_plan,
        'candidate_receipts' => [$candidate_receipt],
        'campaign_id' => $campaign_id,
        'world_id' => (string) $request['world_id'],
        'level_id' => (int) $request['level_id'],
      ], $runtime_district_id);
    }
    $snapshot = [
      'schema_version' => 'forest-cave-population-receipt-v2',
      'request' => $request,
      'proposal_hash' => $this->proposalHash($proposal),
      'seed' => $seed,
      'candidate_receipt' => $candidate_receipt,
      'placement_plan' => $placement_plan,
      'instantiation_receipt' => $instantiation_receipt,
      'target' => $placement_plan['target'],
      'population' => [
        'actor_count' => $instantiation_receipt['actor_count'],
        'placements' => $instantiation_receipt['placements'],
      ],
      'warnings' => $warnings,
      'metrics' => [
        'canonical_reused_count' => (int) $instantiation_receipt['actor_count'],
        'canonical_generated_count' => 0,
        'runtime_only_count' => 0,
        'model_calls' => 0,
        'coverage_warning_count' => count($warnings),
      ],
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

class_alias(DistrictPopulationService::class, __NAMESPACE__ . '\ForestCavePopulationService', FALSE);
