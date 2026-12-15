<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Hunt Prey and Hunter's Edge authority for Rangers.
 */
final class RangerRuntimeService {

  /**
   * Ranger Warden Spells (APG focus spells).
   *
   * Warden spells use the ranger's primal focus pool.
   * Refocus activity: 10 minutes spent in nature.
   * Warden spell effects are terrain-based or creature-type bonuses per spell.
   */
  public const RANGER_WARDEN_SPELLS = [
    'pool' => [
      'tradition'      => 'primal',
      'refocus_method' => '10 minutes spent in nature',
      'pool_shared'    => TRUE,
      'pool_note'      => 'Warden spells draw from the same primal focus pool as other ranger focus spells. Refocus in nature counts toward the general focus pool (same FP pool, different activity name).',
    ],
    'spells' => [
      'animal-form' => [
        'id'          => 'animal-form',
        'name'        => 'Animal Form (Warden)',
        'action_cost' => 2,
        'fp_cost'     => 1,
        'traits'      => ['Focus', 'Morph', 'Polymorph', 'Primal', 'Transmutation'],
        'description' => 'Assume the form of a small or medium animal native to the terrain you scouted. Gain that animal\'s natural attacks and movement modes for 1 minute.',
      ],
      'terrain-form' => [
        'id'          => 'terrain-form',
        'name'        => 'Terrain Form',
        'action_cost' => 2,
        'fp_cost'     => 1,
        'traits'      => ['Focus', 'Morph', 'Primal', 'Transmutation'],
        'terrain_based' => TRUE,
        'description' => 'Your body adapts to the favored terrain. Gain a movement benefit (climb speed, swim speed, burrow speed, or similar) appropriate to the terrain for 10 minutes.',
      ],
      'warden-s-boon' => [
        'id'          => 'wardens-boon',
        'name'        => "Warden's Boon",
        'action_cost' => 1,
        'fp_cost'     => 1,
        'traits'      => ['Focus', 'Primal', 'Transmutation'],
        'creature_type_bonus' => TRUE,
        'description' => 'You and allies within 30 ft gain +1 status bonus to attack rolls and skill checks against creatures of a type matching your Warden Spells feat selection for 1 minute.',
      ],
    ],
  ];

  public const EDGES = ['flurry', 'precision', 'outwit'];

  public function __construct(
    private readonly NumberGenerationService $numberGeneration = new NumberGenerationService()
  ) {}

  /**
   * Initialize Ranger prey and edge state.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $edge = strtolower(trim((string) (
      $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? $character_data['hunters_edge']
      ?? ''
    )));
    if ($edge !== '' && !in_array($edge, self::EDGES, TRUE)) {
      throw new \RuntimeException("Unsupported Ranger Hunter's Edge '{$edge}'.");
    }
    $character_data['ranger_state'] = array_replace_recursive([
      'edge' => $edge,
      'prey' => [],
      'shared_prey' => [],
      'precision_hits_round' => [],
    ], is_array($character_data['ranger_state'] ?? NULL)
      ? $character_data['ranger_state']
      : []);
    return $character_data;
  }

  /**
   * Replace or expand the active hunted-prey set.
   *
   * @param array<string, mixed> $character_data
   * @param array<int, string> $target_ids
   *
   * @return array<string, mixed>
   */
  public function huntPrey(
    array $character_data,
    array $target_ids,
    bool $preserve_existing = FALSE
  ): array {
    $character_data = $this->initialize($character_data);
    $limit = max(1, (int) (
      $character_data['ranger_state']['max_prey']
      ?? 1
    ));
    $ids = array_values(array_unique(array_filter(array_map(
      'strval',
      $target_ids
    ))));
    if ($ids === []) {
      throw new \RuntimeException('Hunt Prey requires at least one target.');
    }
    $existing = $preserve_existing
      ? array_values((array) ($character_data['ranger_state']['prey'] ?? []))
      : [];
    $prey = array_slice(array_values(array_unique(array_merge(
      $existing,
      $ids
    ))), 0, $limit);
    $character_data['ranger_state']['prey'] = $prey;
    $character_data['ranger_state']['designated_at'] = time();
    return $character_data;
  }

  /**
   * Change or validate the Hunter's Edge.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectEdge(array $character_data, string $edge): array {
    $character_data = $this->initialize($character_data);
    $edge = strtolower(trim($edge));
    if (!in_array($edge, self::EDGES, TRUE)) {
      throw new \RuntimeException("Unsupported Ranger Hunter's Edge '{$edge}'.");
    }
    $character_data['ranger_state']['edge'] = $edge;
    $character_data['subclass'] = $edge;
    $character_data['basicInfo']['subclass'] = $edge;
    return $character_data;
  }

  /**
   * Share Hunt Prey benefits with one ally.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function sharePrey(
    array $character_data,
    string $ally_id,
    ?string $target_id = NULL
  ): array {
    $character_data = $this->initialize($character_data);
    $prey = array_values((array) $character_data['ranger_state']['prey']);
    $target_id ??= $prey[0] ?? '';
    if ($target_id === '' || !in_array($target_id, $prey, TRUE)) {
      throw new \RuntimeException('Shared Prey target must be an active hunted prey.');
    }
    $limit = max(1, (int) (
      $character_data['ranger_state']['shared_ally_limit'] ?? 1
    ));
    $shared = array_values((array) (
      $character_data['ranger_state']['shared_prey'] ?? []
    ));
    $remaining = array_values(array_filter(
      $shared,
      static fn(array $entry): bool => ($entry['ally_id'] ?? '') !== $ally_id
    ));
    $remaining[] = [
      'ally_id' => $ally_id,
      'target_id' => $target_id,
      'edge' => (string) $character_data['ranger_state']['edge'],
    ];
    $character_data['ranger_state']['shared_prey'] = array_slice(
      $remaining,
      -$limit
    );
    return $character_data;
  }

  /**
   * Determine whether a target is active prey.
   *
   * @param array<string, mixed> $character_data
   */
  public function isPrey(array $character_data, string $target_id): bool {
    return in_array(
      $target_id,
      array_map('strval', (array) (
        $character_data['ranger_state']['prey'] ?? []
      )),
      TRUE
    );
  }

  /**
   * Resolve the attack MAP for one Ranger Strike against a target.
   *
   * @param array<string, mixed> $character_data
   * @param array<string, mixed> $weapon
   */
  public function resolveMapPenalty(
    array $character_data,
    string $target_id,
    int $attack_number,
    array $weapon = []
  ): ?int {
    if (!$this->isPrey($character_data, $target_id)
      || strtolower((string) (
        $character_data['ranger_state']['edge'] ?? ''
      )) !== 'flurry') {
      return NULL;
    }
    $agile = !empty($weapon['is_agile']);
    $level = max(1, (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    ));
    $masterful = $level >= 17
      && in_array(
        strtolower((string) ($weapon['proficiency_rank'] ?? '')),
        ['master', 'legendary'],
        TRUE
      );
    $index = min(2, max(0, $attack_number - 1));
    if ($masterful) {
      return ($agile ? [0, -1, -2] : [0, -2, -4])[$index];
    }
    return ($agile ? [0, -2, -4] : [0, -3, -6])[$index];
  }

  /**
   * Consume the Precision edge's per-round hit slot.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array{character_data:array<string,mixed>,damage:int}
   */
  public function consumePrecisionHit(
    array $character_data,
    string $target_id,
    int $round
  ): array {
    if (!$this->isPrey($character_data, $target_id)
      || strtolower((string) (
        $character_data['ranger_state']['edge'] ?? ''
      )) !== 'precision') {
      return ['character_data' => $character_data, 'damage' => 0];
    }
    $level = max(1, (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    ));
    $dice = $level >= 19 ? 3 : ($level >= 11 ? 2 : 1);
    $hits = (int) (
      $character_data['ranger_state']['precision_hits_round'][$round] ?? 0
    );
    $masterful_limit = $level >= 17 ? 3 : 1;
    if ($hits >= $masterful_limit) {
      return ['character_data' => $character_data, 'damage' => 0];
    }
    $character_data['ranger_state']['precision_hits_round'][$round] =
      $hits + 1;
    $damage = 0;
    for ($index = 0; $index < $dice; $index++) {
      $damage += $this->numberGeneration->rollPathfinderDie(8);
    }
    return ['character_data' => $character_data, 'damage' => $damage];
  }

  /**
   * Project Hunter's Edge skill and AC bonuses.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function outwitProjection(
    array $character_data,
    string $target_id,
    array $skills = []
  ): array {
    if (!$this->isPrey($character_data, $target_id)
      || strtolower((string) (
        $character_data['ranger_state']['edge'] ?? ''
      )) !== 'outwit') {
      return ['skill_bonuses' => [], 'armor_class' => 0];
    }
    $level = max(1, (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    ));
    $bonuses = [];
    foreach (['deception', 'intimidation', 'stealth', 'recall_knowledge'] as $skill) {
      $rank = strtolower((string) ($skills[$skill] ?? ''));
      $bonus = $level >= 17
        && in_array($rank, ['master', 'legendary'], TRUE)
        ? 4
        : 2;
      $bonuses[$skill] = $bonus;
    }
    return [
      'skill_bonuses' => $bonuses,
      'armor_class' => $level >= 17 ? 2 : 1,
    ];
  }

}
