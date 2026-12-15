<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;

/**
 * Prepares validated creature definitions and placements without spawning.
 */
final class DistrictActorPopulationService {

  public function __construct(
    private readonly CanonicalDefinitionService $definitions,
    private readonly CanonicalDefinitionGenerationService $generation,
  ) {}

  /**
   * @param array<string,mixed> $layout
   *   ForestCaveDistrictPlanner proposal.
   * @param list<string> $occupied_cells
   *   Existing actor and other occupied native cells.
   */
  public function prepare(int $party_level, array $layout, string $seed, array $occupied_cells = []): array {
    $target = DistrictPopulationPlanner::target($party_level, $seed);
    $profile = $layout['profile'] ?? NULL;
    if (!in_array($profile, ['forest', 'cave'], TRUE)
      || !is_array($layout['cells'] ?? NULL)
      || !is_array($layout['obstacles'] ?? NULL)
      || !is_array($layout['protected_cells'] ?? NULL)
      || !array_is_list($occupied_cells)) {
      throw new \InvalidArgumentException('district_population_layout_invalid');
    }
    $blocked = array_fill_keys([
      ...$occupied_cells,
      ...$layout['protected_cells'],
      ...array_column($layout['obstacles'], 'h3_index'),
    ], TRUE);
    $available = [];
    foreach ($layout['cells'] as $cell) {
      if (!is_array($cell) || !is_string($cell['h3_index'] ?? NULL)
        || !is_bool($cell['passable'] ?? NULL)) {
        throw new \InvalidArgumentException('district_population_layout_cell_invalid');
      }
      if ($cell['passable'] && !isset($blocked[$cell['h3_index']])) {
        $available[] = $cell['h3_index'];
      }
    }
    if (count($available) < $target['actor_count']) {
      throw new \DomainException('district_population_insufficient_legal_cells');
    }
    $resolved = [];
    $candidates = [];
    $rejected = [];
    foreach ($this->definitions->publishedDefinitions('actor', [
      'class' => CanonicalDefinitionService::CREATURE_CLASS,
      'tags_any' => [$profile],
      'limit' => 250,
    ]) as $definition) {
      $payload = $definition['payload'];
      $state = $payload['state_data'];
      if (($state['hex_footprint'] ?? NULL) !== 1 || trim((string) ($state['description'] ?? '')) === '') {
        $rejected[] = ['actor_id' => $definition['definition_id'], 'reason' => 'description_or_single_cell_footprint_missing'];
        continue;
      }
      $candidate = $this->candidate($payload);
      $resolved[$candidate['actor_id'] . ':' . $candidate['version']] = $payload;
      $candidates[] = $candidate;
    }
    if ($candidates === []) {
      $generated = $this->generation->generateRuntimeDefinition('actor', [
        'class' => CanonicalDefinitionService::CREATURE_CLASS,
        'level' => $party_level,
        'seed' => (int) hexdec(substr(hash('sha256', $seed), 0, 7)),
        'prompt' => sprintf(
          'Create an original level %d creature for a %s district. Include a complete executable stat block, a nonempty description, hex_footprint exactly 1, and spawn.encounter_themes containing "%s". Do not reference third-party setting characters.',
          $party_level, $profile, $profile,
        ),
      ]);
      $payload = $generated['payload'];
      if ($this->definitions->validateDefinition('actor', $payload) !== []
        || ($payload['state_data']['class'] ?? NULL) !== CanonicalDefinitionService::CREATURE_CLASS
        || !in_array($profile, $payload['state_data']['spawn']['encounter_themes'] ?? [], TRUE)) {
        throw new \DomainException('district_population_generated_definition_invalid');
      }
      $candidate = $this->candidate($payload);
      $resolved[$candidate['actor_id'] . ':' . $candidate['version']] = $payload;
      $candidates[] = $candidate;
    }
    return [
      'target' => $target,
      'population' => DistrictPopulationPlanner::plan($target['actor_count'], $candidates, $available, $seed),
      'definition_payloads' => $resolved,
      'rejected_definitions' => $rejected,
    ];
  }

  private function candidate(array $payload): array {
    $state = $payload['state_data'];
    if (trim((string) ($state['description'] ?? '')) === '' || ($state['hex_footprint'] ?? NULL) !== 1) {
      throw new \DomainException('district_population_definition_description_or_footprint_invalid');
    }
    return [
      'actor_id' => $payload['actor_id'],
      'version' => $payload['version'],
      'level' => $state['level'],
      'name' => $payload['display_name'],
      'description' => $state['description'],
      'hex_footprint' => $state['hex_footprint'],
    ];
  }

}
