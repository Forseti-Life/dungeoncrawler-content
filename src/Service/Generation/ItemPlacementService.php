<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Geometry\PlacementRules;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Deterministic DG-032 item placement planner and room placement adapter.
 *
 * Planning is pure: it reads the DG-030 loot policy, the DG-031 candidate
 * resolver and a canonical room aggregate, then emits planned item placement
 * rows on valid R14 room anchors with source receipts. Persistence only
 * delegates to the existing room object placement authority; it never writes
 * inventory tables.
 */
final class ItemPlacementService {

  public const SCHEMA_VERSION = 'item-placement-plan-v1';

  public const PERSISTENCE_SCHEMA_VERSION = 'item-placement-persistence-v1';

  public const BASIS = 'item_placement_service_v1';

  public const OVERLAY_SOURCE = 'district_storyline_item_overlay';

  public const POLICY_SOURCE = 'item_loot_policy+item_candidate_resolver';

  /**
   * Explicit item collision rules, checked in this order per anchor hex.
   */
  public const COLLISION_RULES = [
    'anchor_hex_must_exist_in_room',
    'anchor_h3_index_res14_must_be_lowercase_resolution_14',
    'anchor_hex_must_not_be_kept_clear_for_ports_or_caller',
    'anchor_terrain_must_not_be_blocking',
    'anchor_hex_must_not_be_occupied_by_existing_placement',
    'planned_anchor_hexes_must_be_unique',
    'planned_h3_index_res14_values_must_be_unique',
    'instance_ids_must_be_unique_across_room_and_plan',
  ];

  public function __construct(
    private readonly ItemLootPolicy $policy,
    private readonly ItemCandidateResolver $resolver,
    private readonly ?CanonicalRoomBuildService $roomBuild = NULL,
  ) {}

  /**
   * Plans item placements without mutating anything.
   *
   * @param array<string, mixed> $request
   *   Keys: profile_id, decision_receipt (or decision), room_role, party_level,
   *   seed, room; optional tags, keep_clear, storyline_overlay.
   *
   * @return array<string, mixed>
   *   Deterministic placement plan with policy, collision and source receipts.
   */
  public function plan(array $request): array {
    $seed = $request['seed'] ?? NULL;
    if (!is_string($seed) || $seed === '' || trim($seed) !== $seed || strlen($seed) > 256) {
      throw new \InvalidArgumentException('item_placement_seed_invalid');
    }
    $room = $request['room'] ?? NULL;
    if (!is_array($room)) {
      throw new \InvalidArgumentException('item_placement_room_required');
    }
    $room_id = $room['room_id'] ?? NULL;
    if (!is_string($room_id) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $room_id)) {
      throw new \InvalidArgumentException('item_placement_room_id_invalid');
    }

    $hexes = $this->validateRoomHexes($room['hexes'] ?? NULL);
    $keep_clear = $this->validateKeepClear($request['keep_clear'] ?? []);
    $room_placements = $this->validateRoomPlacements($room['placements'] ?? [], $room_id);

    $terrain = [];
    $r14_by_hex = [];
    foreach ($hexes as $key => $hex) {
      $terrain[$key] = $hex['terrain_type'];
      $r14_by_hex[$key] = $hex['h3_index_res14'];
    }
    $clear = PlacementRules::keptClear($room, [
      'keep_clear' => $keep_clear,
      'keep_ports_clear' => TRUE,
    ]);

    $occupied = [];
    $existing_instance_ids = [];
    foreach ($room_placements as $placement) {
      if ($placement['instance_id'] !== '') {
        $existing_instance_ids[$placement['instance_id']] = TRUE;
      }
      foreach (PlacementRules::placementHexes($placement) as $occupied_hex) {
        $key = $occupied_hex['q'] . ':' . $occupied_hex['r'];
        $occupied[$key] = $placement['instance_id'];
      }
    }

    $refused = [];
    $eligible = [];
    foreach ($hexes as $key => $hex) {
      $refusal = $this->anchorRefusal($hex, $r14_by_hex[$key], $clear, $terrain, $occupied);
      if ($refusal !== NULL) {
        $refused[] = [
          'q' => $hex['q'],
          'r' => $hex['r'],
          'h3_index_res14' => $r14_by_hex[$key],
          'reason' => $refusal['reason'],
          'blocker' => $refusal['blocker'],
        ];
        continue;
      }
      $eligible[$key] = [
        'q' => $hex['q'],
        'r' => $hex['r'],
        'h3_index_res14' => $r14_by_hex[$key],
      ];
    }
    usort($refused, static fn(array $a, array $b): int => [$a['q'], $a['r'], $a['h3_index_res14'], $a['reason']]
      <=> [$b['q'], $b['r'], $b['h3_index_res14'], $b['reason']]);

    $ranked = [];
    $r14_seen = [];
    foreach ($eligible as $key => $anchor) {
      if (isset($r14_seen[$anchor['h3_index_res14']])) {
        throw new \InvalidArgumentException('item_placement_duplicate_r14:' . $anchor['h3_index_res14']);
      }
      $r14_seen[$anchor['h3_index_res14']] = TRUE;
      $ranked[$key] = self::rank($seed, 'anchor', $anchor['h3_index_res14']);
    }
    uksort($ranked, static function (string $a, string $b) use ($ranked, $eligible): int {
      return [$ranked[$a], $eligible[$a]['h3_index_res14']] <=> [$ranked[$b], $eligible[$b]['h3_index_res14']];
    });
    $anchor_sequence = [];
    foreach (array_keys($ranked) as $key) {
      $anchor_sequence[] = $eligible[$key];
    }

    $claimed_hexes = [];
    $claimed_r14 = [];
    $instance_ids = $existing_instance_ids;

    $overlay_rows = $request['storyline_overlay'] ?? [];
    if (!is_array($overlay_rows)) {
      throw new \InvalidArgumentException('item_placement_storyline_overlay_invalid');
    }
    $overlay_by_id = [];
    foreach ($overlay_rows as $row) {
      $item_id = is_array($row) ? ($row['item_id'] ?? NULL) : NULL;
      if (!is_string($item_id) || trim($item_id) === '' || trim($item_id) !== $item_id || strlen($item_id) > 128) {
        throw new \InvalidArgumentException('item_placement_storyline_item_invalid');
      }
      if (isset($overlay_by_id[$item_id])) {
        throw new \InvalidArgumentException('item_placement_storyline_item_duplicate:' . $item_id);
      }
      $overlay_by_id[$item_id] = $this->normalizeOverlayRow($row, $item_id, $room_id);
    }
    ksort($overlay_by_id, SORT_STRING);
    $overlay_placements = [];
    foreach ($overlay_by_id as $item_id => $row) {
      $key = $row['anchor_hex']['q'] . ':' . $row['anchor_hex']['r'];
      if (!isset($hexes[$key])) {
        throw new \DomainException('item_placement_storyline_anchor_refused:' . $item_id . ':hex_not_in_room');
      }
      $r14 = $r14_by_hex[$key];
      if ($row['storyline_location_h3'] !== NULL && $row['storyline_location_h3'] !== $r14) {
        throw new \DomainException('item_placement_storyline_location_mismatch:' . $item_id);
      }
      $refusal = $this->anchorRefusal($hexes[$key], $r14, $clear, $terrain, $occupied);
      if ($refusal !== NULL) {
        $code = $refusal['reason'];
        if ($refusal['blocker'] !== '') {
          $code .= ':' . $refusal['blocker'];
        }
        throw new \DomainException('item_placement_storyline_anchor_refused:' . $item_id . ':' . $code);
      }
      if (isset($claimed_hexes[$key])) {
        throw new \DomainException('item_placement_storyline_anchor_refused:' . $item_id . ':hex_already_claimed');
      }
      if (isset($claimed_r14[$r14])) {
        throw new \DomainException('item_placement_storyline_anchor_refused:' . $item_id . ':duplicate_r14');
      }
      $instance_id = $this->deterministicUuid($seed, 'overlay:' . $item_id, $room_id);
      if (isset($instance_ids[$instance_id])) {
        throw new \DomainException('item_placement_instance_id_collision:' . $instance_id);
      }
      $claimed_hexes[$key] = TRUE;
      $claimed_r14[$r14] = TRUE;
      $instance_ids[$instance_id] = TRUE;
      $overlay_placements[] = [
        'schema_version' => 'room-placement-v1',
        'instance_id' => $instance_id,
        'definition_ref' => $row['definition_ref'],
        'room_id' => $room_id,
        'anchor_hex' => ['q' => $row['anchor_hex']['q'], 'r' => $row['anchor_hex']['r']],
        'h3_index_res14' => $r14,
        'footprint' => [['q' => 0, 'r' => 0]],
        'facing' => $row['facing'],
        'elevation_ft' => $row['elevation_ft'],
        'state_defaults' => [],
        'overrides' => [],
        'status' => 'planned',
        'source_receipt' => [
          'source' => self::OVERLAY_SOURCE,
          'item_id' => $item_id,
          'storyline_location_h3' => $row['storyline_location_h3'],
          'room_anchor_r14' => $r14,
        ],
      ];
    }

    $policy_input = [];
    foreach (['profile_id', 'theme', 'profile', 'decision_receipt', 'dungeon_decision', 'decision', 'room_role', 'role', 'party_level'] as $key) {
      if (array_key_exists($key, $request) && $request[$key] !== NULL) {
        $policy_input[$key] = $request[$key];
      }
    }
    $policy_receipt = $this->policy->evaluate($policy_input);

    $count_range = $policy_receipt['item_count'];
    $target_count = $this->pickInt(
      $seed,
      'item-count',
      '',
      (int) $count_range['min'],
      (int) $count_range['max']
    );
    $level_min = (int) $policy_receipt['item_level']['min'];
    $level_max = (int) $policy_receipt['item_level']['max'];
    $rarity_weights = $this->allowedRarityWeights($policy_receipt);
    $type_weights = $this->allowedTypeWeights($policy_receipt);
    $tags = $request['tags'] ?? NULL;

    $policy_placements = [];
    $pending = [];
    $anchor_index = 0;
    for ($index = 0; $index < $target_count; $index++) {
      $rarity = $this->pickWeighted($seed, 'item-rarity', (string) $index, $rarity_weights);
      $item_type = $this->pickWeighted($seed, 'item-type', (string) $index, $type_weights);
      $level = $this->pickInt($seed, 'item-level', (string) $index, $level_min, $level_max);
      $facing = $this->pickInt($seed, 'item-facing', (string) $index, 0, 5);
      $resolver_seed = (int) hexdec(substr(self::rank($seed, 'resolver-seed', (string) $index), 0, 7));
      $candidate_request = [
        'profile_id' => $policy_receipt['profile_id'],
        'rarity' => $rarity,
        'item_type' => $item_type,
        'level' => $level,
        'level_min' => $level_min,
        'level_max' => $level_max,
      ];
      if ($tags !== NULL && $tags !== '' && $tags !== []) {
        $candidate_request['tags'] = $tags;
      }
      $candidate_request['seed'] = $resolver_seed;
      $resolution = $this->resolver->resolve($candidate_request);

      if ($resolution['status'] !== ItemCandidateResolver::STATUS_CANONICAL || $resolution['selected'] === NULL) {
        $pending[] = [
          'index' => $index,
          'candidate_request' => $candidate_request,
          'resolver_status' => $resolution['status'],
          'fallback_generation' => $resolution['fallback_generation'],
          'source_receipt' => [
            'source' => 'item_candidate_resolver',
            'policy' => $policy_receipt,
            'candidate' => $resolution,
          ],
        ];
        continue;
      }

      while (isset($anchor_sequence[$anchor_index])) {
        $candidate_anchor = $anchor_sequence[$anchor_index];
        $candidate_key = $candidate_anchor['q'] . ':' . $candidate_anchor['r'];
        if (!isset($claimed_hexes[$candidate_key]) && !isset($claimed_r14[$candidate_anchor['h3_index_res14']])) {
          break;
        }
        $anchor_index++;
      }
      if (!isset($anchor_sequence[$anchor_index])) {
        throw new \DomainException('item_placement_insufficient_anchors');
      }
      $anchor = $anchor_sequence[$anchor_index];
      $anchor_key = $anchor['q'] . ':' . $anchor['r'];
      $selected = $resolution['selected'];
      $instance_id = $this->deterministicUuid($seed, 'item:' . $index, $room_id);
      if (isset($instance_ids[$instance_id])) {
        throw new \DomainException('item_placement_instance_id_collision:' . $instance_id);
      }
      $claimed_hexes[$anchor_key] = TRUE;
      $claimed_r14[$anchor['h3_index_res14']] = TRUE;
      $instance_ids[$instance_id] = TRUE;
      $anchor_index++;
      $policy_placements[] = [
        'schema_version' => 'room-placement-v1',
        'instance_id' => $instance_id,
        'definition_ref' => [
          'family' => 'item',
          'definition_id' => $selected['definition_id'],
          'version' => $selected['version'],
        ],
        'room_id' => $room_id,
        'anchor_hex' => ['q' => $anchor['q'], 'r' => $anchor['r']],
        'h3_index_res14' => $anchor['h3_index_res14'],
        'footprint' => [['q' => 0, 'r' => 0]],
        'facing' => $facing,
        'elevation_ft' => 0,
        'state_defaults' => [],
        'overrides' => [],
        'status' => 'planned',
        'source_receipt' => [
          'source' => self::POLICY_SOURCE,
          'item_index' => $index,
          'selection' => [
            'rarity' => $rarity,
            'item_type' => $item_type,
            'level' => $level,
            'level_min' => $level_min,
            'level_max' => $level_max,
            'resolver_seed' => $resolver_seed,
          ],
          'policy' => $policy_receipt,
          'candidate' => $resolution,
        ],
      ];
    }

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'room_id' => $room_id,
      'seed' => $seed,
      'profile_id' => $policy_receipt['profile_id'],
      'room_role' => $policy_receipt['room_role'],
      'party_level' => $policy_receipt['party_level'],
      'r14_resolution' => H3SpatialHelper::TACTICAL_RESOLUTION,
      'target_item_count' => $target_count,
      'policy' => $policy_receipt,
      'collision_rules' => self::COLLISION_RULES,
      'anchor_candidates' => $anchor_sequence,
      'placements' => array_merge($overlay_placements, $policy_placements),
      'pending_generation' => $pending,
      'refused' => $refused,
      'evidence' => [
        'model_prompt_used' => FALSE,
        'mutation_performed' => FALSE,
        'placement_performed' => FALSE,
        'inventory_table_writes' => FALSE,
        'eligible_anchor_count' => count($anchor_sequence),
        'overlay_placement_count' => count($overlay_placements),
        'policy_placement_count' => count($policy_placements),
        'pending_generation_count' => count($pending),
      ],
    ];
  }

  /**
   * Applies a plan through the canonical room object placement authority.
   *
   * Inventory tables are never written here; inventory hydration remains the
   * projection/inventory owner's job.
   *
   * @param array<string, mixed> $plan
   *   Output of plan().
   * @param string $operation
   *   Bulk operation label forwarded to the room placement authority.
   * @param string $publication_note
   *   Publication note forwarded to the room placement authority.
   *
   * @return array<string, mixed>
   *   Persistence receipt with the resulting room version and source receipts.
   */
  public function persist(array $plan, string $operation, string $publication_note): array {
    if (($plan['schema_version'] ?? NULL) !== self::SCHEMA_VERSION || ($plan['basis'] ?? NULL) !== self::BASIS) {
      throw new \InvalidArgumentException('item_placement_plan_invalid');
    }
    if ($operation === '' || trim($operation) !== $operation) {
      throw new \InvalidArgumentException('item_placement_operation_invalid');
    }
    if ($publication_note === '' || trim($publication_note) !== $publication_note) {
      throw new \InvalidArgumentException('item_placement_publication_note_invalid');
    }
    if ($this->roomBuild === NULL) {
      throw new \DomainException('item_placement_persistence_unavailable');
    }
    $pending = $plan['pending_generation'] ?? [];
    if (!is_array($pending)) {
      throw new \InvalidArgumentException('item_placement_plan_invalid');
    }
    if ($pending !== []) {
      throw new \DomainException('item_placement_pending_generation:' . count($pending));
    }
    $room_id = $plan['room_id'] ?? NULL;
    if (!is_string($room_id) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $room_id)) {
      throw new \InvalidArgumentException('item_placement_plan_invalid');
    }
    $placements = $plan['placements'] ?? NULL;
    if (!is_array($placements) || $placements === []) {
      throw new \DomainException('item_placement_plan_empty:' . $room_id);
    }

    $items = [];
    $receipts = [];
    foreach ($placements as $placement) {
      if (!is_array($placement)) {
        throw new \InvalidArgumentException('item_placement_plan_invalid');
      }
      $ref = $placement['definition_ref'] ?? NULL;
      $anchor = $placement['anchor_hex'] ?? NULL;
      $instance_id = $placement['instance_id'] ?? NULL;
      $facing = $placement['facing'] ?? NULL;
      $elevation = $placement['elevation_ft'] ?? NULL;
      if (!is_array($ref)
        || ($ref['family'] ?? NULL) !== 'item'
        || !is_string($ref['definition_id'] ?? NULL)
        || !preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $ref['definition_id'])
        || !is_string($ref['version'] ?? NULL)
        || !preg_match('/^\d+\.\d+\.\d+$/', $ref['version'])
        || !is_array($anchor)
        || !is_int($anchor['q'] ?? NULL)
        || !is_int($anchor['r'] ?? NULL)
        || !is_string($instance_id)
        || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $instance_id)
        || !is_int($facing) || $facing < 0 || $facing > 5
        || !is_int($elevation) || $elevation < -20 || $elevation > 20) {
        throw new \InvalidArgumentException('item_placement_plan_invalid');
      }
      $items[] = [
        'definition_ref' => [
          'family' => 'item',
          'definition_id' => $ref['definition_id'],
          'version' => $ref['version'],
        ],
        'anchor_hex' => ['q' => $anchor['q'], 'r' => $anchor['r']],
        'facing' => $facing,
        'elevation_ft' => $elevation,
        'instance_id' => $instance_id,
      ];
      $receipts[] = [
        'instance_id' => $instance_id,
        'definition_ref' => [
          'family' => 'item',
          'definition_id' => $ref['definition_id'],
          'version' => $ref['version'],
        ],
        'anchor_hex' => ['q' => $anchor['q'], 'r' => $anchor['r']],
        'h3_index_res14' => $placement['h3_index_res14'] ?? NULL,
        'source_receipt' => $placement['source_receipt'] ?? NULL,
      ];
    }

    $room_version = $this->roomBuild->placeRoomObjects($room_id, $items, $operation, $publication_note);
    foreach (['room_id', 'version', 'version_id'] as $required_key) {
      if (!is_string($room_version[$required_key] ?? NULL) || $room_version[$required_key] === '') {
        throw new \DomainException('item_placement_persistence_result_invalid:' . $required_key);
      }
    }

    return [
      'schema_version' => self::PERSISTENCE_SCHEMA_VERSION,
      'basis' => self::BASIS,
      'room_id' => $room_id,
      'operation' => $operation,
      'publication_note' => $publication_note,
      'plan' => [
        'schema_version' => $plan['schema_version'],
        'seed' => $plan['seed'] ?? NULL,
        'checksum' => hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)),
      ],
      'placements' => $receipts,
      'room_version' => $room_version,
      'evidence' => [
        'model_prompt_used' => FALSE,
        'mutation_performed' => TRUE,
        'placement_performed' => TRUE,
        'inventory_table_writes' => FALSE,
        'inventory_write_authority' => 'canonical_room_projection_service',
      ],
    ];
  }

  /**
   * @return array<string, array{q:int,r:int,terrain_type:string,h3_index_res14:string}>
   */
  private function validateRoomHexes(mixed $hexes): array {
    if (!is_array($hexes)) {
      throw new \InvalidArgumentException('item_placement_room_hexes_invalid');
    }
    $validated = [];
    foreach ($hexes as $hex) {
      if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)
        || !is_string($hex['terrain_type'] ?? NULL) || trim($hex['terrain_type']) === '') {
        throw new \InvalidArgumentException('item_placement_room_hex_invalid');
      }
      $key = $hex['q'] . ':' . $hex['r'];
      if (isset($validated[$key])) {
        throw new \InvalidArgumentException('item_placement_room_hex_duplicate:' . $key);
      }
      $raw = $hex['h3_index_res14'] ?? '';
      $validated[$key] = [
        'q' => $hex['q'],
        'r' => $hex['r'],
        'terrain_type' => $hex['terrain_type'],
        'h3_index_res14' => is_string($raw) ? $raw : '',
      ];
    }
    ksort($validated, SORT_STRING);
    return $validated;
  }

  /**
   * @return list<array{q:int,r:int}>
   */
  private function validateKeepClear(mixed $keep_clear): array {
    if (!is_array($keep_clear)) {
      throw new \InvalidArgumentException('item_placement_keep_clear_invalid');
    }
    $validated = [];
    foreach ($keep_clear as $hex) {
      if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
        throw new \InvalidArgumentException('item_placement_keep_clear_invalid');
      }
      $validated[] = ['q' => $hex['q'], 'r' => $hex['r']];
    }
    return $validated;
  }

  /**
   * @return list<array<string, mixed>>
   */
  private function validateRoomPlacements(mixed $placements, string $room_id): array {
    if (!is_array($placements)) {
      throw new \InvalidArgumentException('item_placement_room_placements_invalid');
    }
    $validated = [];
    foreach ($placements as $placement) {
      $instance_id = is_array($placement) ? ($placement['instance_id'] ?? '') : '';
      $anchor = is_array($placement) ? ($placement['anchor_hex'] ?? NULL) : NULL;
      if (!is_array($placement) || !is_array($anchor)
        || !is_int($anchor['q'] ?? NULL) || !is_int($anchor['r'] ?? NULL)) {
        throw new \InvalidArgumentException('item_placement_room_placement_invalid:' . (string) $instance_id);
      }
      $facing = $placement['facing'] ?? 0;
      $footprint = $placement['footprint'] ?? [['q' => 0, 'r' => 0]];
      if (!is_int($facing) || $facing < 0 || $facing > 5 || !is_array($footprint) || $footprint === []) {
        throw new \InvalidArgumentException('item_placement_room_placement_invalid:' . (string) $instance_id);
      }
      $normalized_footprint = [];
      foreach ($footprint as $offset) {
        if (!is_array($offset) || !is_int($offset['q'] ?? NULL) || !is_int($offset['r'] ?? NULL)) {
          throw new \InvalidArgumentException('item_placement_room_placement_invalid:' . (string) $instance_id);
        }
        $normalized_footprint[] = ['q' => $offset['q'], 'r' => $offset['r']];
      }
      $validated[] = [
        'schema_version' => (string) ($placement['schema_version'] ?? 'room-placement-v1'),
        'instance_id' => is_string($instance_id) ? $instance_id : '',
        'definition_ref' => is_array($placement['definition_ref'] ?? NULL) ? $placement['definition_ref'] : [],
        'room_id' => (string) ($placement['room_id'] ?? $room_id),
        'anchor_hex' => ['q' => $anchor['q'], 'r' => $anchor['r']],
        'footprint' => $normalized_footprint,
        'facing' => $facing,
        'elevation_ft' => is_int($placement['elevation_ft'] ?? NULL) ? $placement['elevation_ft'] : 0,
        'state_defaults' => [],
        'overrides' => is_array($placement['overrides'] ?? NULL) ? $placement['overrides'] : [],
      ];
    }
    return $validated;
  }

  private function anchorRefusal(
    array $hex,
    string $r14,
    array $clear,
    array $terrain,
    array $occupied
  ): ?array {
    $key = $hex['q'] . ':' . $hex['r'];
    $r14_refusal = $this->r14Refusal($r14);
    if ($r14_refusal !== NULL) {
      return $r14_refusal;
    }
    $rules_refusal = PlacementRules::refusal($terrain, $clear, $occupied, 'item', $key);
    if ($rules_refusal !== NULL) {
      return $rules_refusal;
    }
    if (isset($occupied[$key])) {
      return ['reason' => 'hex_occupied_by_placement', 'blocker' => (string) $occupied[$key]];
    }
    return NULL;
  }

  private function r14Refusal(string $r14): ?array {
    if ($r14 === '') {
      return ['reason' => 'hex_missing_r14', 'blocker' => ''];
    }
    if ($r14 !== strtolower($r14) || !preg_match('/^[0-9a-f]{1,16}$/', $r14)) {
      return ['reason' => 'hex_r14_invalid', 'blocker' => $r14];
    }
    try {
      $resolution = H3SpatialHelper::h3CellResolution($r14);
    }
    catch (\Throwable) {
      return ['reason' => 'hex_r14_invalid', 'blocker' => $r14];
    }
    if ($resolution !== H3SpatialHelper::TACTICAL_RESOLUTION) {
      return ['reason' => 'hex_r14_invalid', 'blocker' => $r14];
    }
    return NULL;
  }

  /**
   * @return array<string, mixed>
   */
  private function normalizeOverlayRow(array $row, string $item_id, string $room_id): array {
    $ref = $row['definition_ref'] ?? NULL;
    if (!is_array($ref)
      || ($ref['family'] ?? NULL) !== 'item'
      || !is_string($ref['definition_id'] ?? NULL)
      || !preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $ref['definition_id'])
      || !is_string($ref['version'] ?? NULL)
      || !preg_match('/^\d+\.\d+\.\d+$/', $ref['version'])) {
      throw new \InvalidArgumentException('item_placement_storyline_definition_invalid:' . $item_id);
    }
    $anchor = $row['anchor_hex'] ?? NULL;
    if (!is_array($anchor) || !is_int($anchor['q'] ?? NULL) || !is_int($anchor['r'] ?? NULL)) {
      throw new \InvalidArgumentException('item_placement_storyline_anchor_invalid:' . $item_id);
    }
    $location = $row['storyline_location_h3'] ?? NULL;
    if ($location !== NULL) {
      if (!is_string($location) || $location === '' || $location !== strtolower($location)) {
        throw new \InvalidArgumentException('item_placement_storyline_location_invalid:' . $item_id);
      }
    }
    $facing = $row['facing'] ?? 0;
    $elevation = $row['elevation_ft'] ?? 0;
    if (!is_int($facing) || $facing < 0 || $facing > 5) {
      throw new \InvalidArgumentException('item_placement_storyline_facing_invalid:' . $item_id);
    }
    if (!is_int($elevation) || $elevation < -20 || $elevation > 20) {
      throw new \InvalidArgumentException('item_placement_storyline_elevation_invalid:' . $item_id);
    }
    return [
      'definition_ref' => [
        'family' => 'item',
        'definition_id' => $ref['definition_id'],
        'version' => $ref['version'],
      ],
      'anchor_hex' => ['q' => $anchor['q'], 'r' => $anchor['r']],
      'storyline_location_h3' => $location,
      'facing' => $facing,
      'elevation_ft' => $elevation,
      'room_id' => $room_id,
    ];
  }

  /**
   * @return array<string, int>
   */
  private function allowedRarityWeights(array $policy): array {
    $weights = $this->sanitizeWeights($policy['rarity_policy']['weights'] ?? NULL);
    $allowed = $policy['rarity_policy']['allowed'] ?? NULL;
    if (is_array($allowed)) {
      $weights = array_intersect_key($weights, array_flip(array_filter($allowed, 'is_string')));
    }
    if ($weights === []) {
      throw new \InvalidArgumentException('item_placement_policy_rarity_unavailable');
    }
    return $weights;
  }

  /**
   * @return array<string, int>
   */
  private function allowedTypeWeights(array $policy): array {
    $weights = $this->sanitizeWeights($policy['category_policy']['weights'] ?? NULL);
    $allowed = $policy['category_policy']['allowed_types'] ?? NULL;
    if (is_array($allowed)) {
      $weights = array_intersect_key($weights, array_flip(array_filter($allowed, 'is_string')));
    }
    $excluded = $policy['category_policy']['excluded_types'] ?? [];
    if (is_array($excluded)) {
      $weights = array_diff_key($weights, array_flip(array_merge(
        ItemLootPolicy::ALWAYS_EXCLUDED_ITEM_TYPES,
        array_filter($excluded, 'is_string')
      )));
    }
    if ($weights === []) {
      throw new \InvalidArgumentException('item_placement_policy_item_type_unavailable');
    }
    return $weights;
  }

  /**
   * @return array<string, int>
   */
  private function sanitizeWeights(mixed $weights): array {
    if (!is_array($weights)) {
      throw new \InvalidArgumentException('item_placement_policy_weights_invalid');
    }
    $sanitized = [];
    foreach ($weights as $key => $weight) {
      if (!is_string($key) || $key === '' || !is_int($weight) || $weight <= 0) {
        throw new \InvalidArgumentException('item_placement_policy_weights_invalid');
      }
      $sanitized[$key] = $weight;
    }
    return $sanitized;
  }

  /**
   * @param array<string, int> $weights
   */
  private function pickWeighted(string $seed, string $domain, string $value, array $weights): string {
    $total = array_sum($weights);
    $draw = self::draw($seed, $domain, $value);
    $target = intdiv($draw * $total, 4294967296);
    foreach ($weights as $key => $weight) {
      if ($target < $weight) {
        return $key;
      }
      $target -= $weight;
    }
    return array_key_last($weights);
  }

  private function pickInt(string $seed, string $domain, string $value, int $min, int $max): int {
    if ($max < $min) {
      throw new \InvalidArgumentException('item_placement_range_invalid:' . $domain);
    }
    $span = $max - $min + 1;
    $draw = self::draw($seed, $domain, $value);
    return $min + intdiv($draw * $span, 4294967296);
  }

  private function deterministicUuid(string $seed, string $domain, string $room_id): string {
    $hash = self::rank($seed, 'instance:' . $domain, $room_id);
    return sprintf(
      '%s-%s-%s-%s-%s',
      substr($hash, 0, 8),
      substr($hash, 8, 4),
      '5' . substr($hash, 13, 3),
      dechex((hexdec($hash[16]) & 3) | 8) . substr($hash, 17, 3),
      substr($hash, 20, 12)
    );
  }

  private static function draw(string $seed, string $domain, string $value): int {
    return (int) hexdec(substr(self::rank($seed, $domain, $value), 0, 8));
  }

  private static function rank(string $seed, string $domain, string $value): string {
    return hash('sha256', json_encode([$seed, $domain, $value], JSON_THROW_ON_ERROR));
  }

}
