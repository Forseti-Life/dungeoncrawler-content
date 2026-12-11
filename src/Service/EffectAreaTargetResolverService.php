<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Resolves mixed-scope candidates inside one canonical area template.
 */
final class EffectAreaTargetResolverService {

  public function __construct(
    private readonly AreaResolverService $areaResolver,
    private readonly EffectMutationContractService $contract
  ) {}

  /**
   * @param array<string, mixed> $encounter
   * @param array<string, mixed> $dungeon_data
   * @param array<string, mixed> $actor
   * @param array<string, mixed> $template
   * @param array<string, mixed> $policy
   *
   * @return array<int, array<string, mixed>>
   */
  public function resolve(
    array $encounter,
    array $dungeon_data,
    array $actor,
    array $template,
    array $policy = []
  ): array {
    $candidates = $this->collectCandidates($encounter, $dungeon_data);
    $origin_h3 = strtolower(trim((string) (
      $template['origin_h3']
      ?? $template['target_h3']
      ?? $actor['position_h3']
      ?? ''
    )));
    $origin = $this->resolveH3PresentationHex($dungeon_data, $origin_h3);
    $geometry_rows = [];
    foreach ($candidates as $index => $candidate) {
      if (!isset($candidate['hex']['q'], $candidate['hex']['r'])) {
        continue;
      }
      $geometry_rows[] = [
        'id' => $index + 1,
        'q' => (int) $candidate['hex']['q'],
        'r' => (int) $candidate['hex']['r'],
        'position_h3' => strtolower(trim((string) ($candidate['hex']['h3_index_res14'] ?? $candidate['hex']['h3_index'] ?? ''))),
      ];
    }
    $shape = strtolower((string) ($template['shape'] ?? ''));
    $size_feet = max(1, (int) ($template['size_ft'] ?? 0));
    $hexes = max(1, (int) ceil($size_feet / 5));
    $matching_ids = match ($shape) {
      'burst' => $this->areaResolver->resolveBurst(
        (int) $origin['q'],
        (int) $origin['r'],
        $hexes,
        $geometry_rows
      ),
      'emanation' => $this->areaResolver->resolveEmanation(
        ['q' => (int) $origin['q'], 'r' => (int) $origin['r']],
        $hexes,
        $geometry_rows,
        !empty($template['include_origin'])
      ),
      'cone' => $this->areaResolver->resolveCone(
        ['q' => (int) $origin['q'], 'r' => (int) $origin['r']],
        (string) ($template['direction'] ?? 'E'),
        $hexes,
        $geometry_rows
      ),
      'double_cube' => $this->areaResolver->resolveDoubleCube(
        ['q' => (int) $origin['q'], 'r' => (int) $origin['r']],
        (string) ($template['direction'] ?? 'E'),
        $geometry_rows
      ),
      'line' => $this->areaResolver->resolveLine(
        ['q' => (int) $origin['q'], 'r' => (int) $origin['r']],
        (string) ($template['direction'] ?? 'E'),
        $hexes,
        $geometry_rows
      ),
      default => throw new \RuntimeException(
        "Unsupported mixed-scope area shape '{$shape}'."
      ),
    };
    $matching = array_fill_keys(
      array_map('intval', $matching_ids),
      TRUE
    );
    $allowed_scopes = array_values(array_map(
      'strtolower',
      array_map('strval', (array) ($policy['allowed_scopes'] ?? []))
    ));
    $target_filter = strtolower(trim((string) (
      $policy['target_filter'] ?? $template['target_filter'] ?? 'all'
    )));
    $actor_team = strtolower((string) ($actor['team'] ?? ''));
    $actor_id = trim((string) (
      $actor['entity_id'] ?? $actor['id'] ?? ''
    ));
    $exclude_self = !empty($policy['exclude_self']);
    $resolved = [];
    foreach ($candidates as $index => $candidate) {
      if (!isset($matching[$index + 1])) {
        continue;
      }
      if ($allowed_scopes !== []
        && !in_array($candidate['scope'], $allowed_scopes, TRUE)) {
        continue;
      }
      if ($exclude_self
        && $candidate['scope'] === 'participant'
        && trim((string) ($candidate['id'] ?? '')) === $actor_id) {
        continue;
      }
      $candidate_team = strtolower((string) ($candidate['team'] ?? ''));
      if ($candidate['scope'] === 'participant'
        && $target_filter === 'enemies'
        && $actor_team !== ''
        && $candidate_team === $actor_team) {
        continue;
      }
      if ($candidate['scope'] === 'participant'
        && $target_filter === 'allies'
        && $actor_team !== ''
        && $candidate_team !== $actor_team) {
        continue;
      }
      $resolved[] = $this->contract->validateTargetRef($candidate);
    }
    return $resolved;
  }

  /**
   * @param array<string, mixed> $encounter
   * @param array<string, mixed> $dungeon_data
   *
   * @return array<int, array<string, mixed>>
   */
  private function collectCandidates(
    array $encounter,
    array $dungeon_data
  ): array {
    $candidates = [];
    $item_rows = (array) ($dungeon_data['items'] ?? []);
    $object_rows = (array) ($dungeon_data['objects'] ?? []);
    $hazard_rows = (array) ($dungeon_data['hazards'] ?? []);
    $hex_rows = (array) ($dungeon_data['hexes'] ?? []);
    $room_sources = [
      $dungeon_data['active_room_contents'] ?? NULL,
      $dungeon_data['active_room'] ?? NULL,
    ];
    foreach ($room_sources as $room_source) {
      if (!is_array($room_source)) {
        continue;
      }
      $contents = is_array($room_source['contents'] ?? NULL)
        ? $room_source['contents']
        : $room_source;
      $item_rows = array_merge(
        $item_rows,
        (array) ($contents['items'] ?? [])
      );
      $object_rows = array_merge(
        $object_rows,
        (array) ($contents['objects'] ?? [])
      );
      $hazard_rows = array_merge(
        $hazard_rows,
        (array) ($contents['hazards'] ?? [])
      );
      $hex_rows = array_merge(
        $hex_rows,
        (array) ($contents['hexes'] ?? [])
      );
    }
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      $candidates[] = [
        'scope' => 'participant',
        'id' => (string) (
          $participant['entity_id'] ?? $participant['id'] ?? ''
        ),
        'entity_ref' => (string) (
          $participant['entity_id'] ?? $participant['id'] ?? ''
        ),
        'participant_id' => (int) ($participant['id'] ?? 0),
        'team' => (string) ($participant['team'] ?? ''),
        'hex' => $this->normalizeHex($participant),
        'selectable' => TRUE,
      ];
    }
    foreach ($item_rows as $item) {
      $candidates[] = [
        'scope' => 'item',
        'id' => (string) (
          $item['item_instance_id'] ?? $item['instance_id'] ?? $item['id'] ?? ''
        ),
        'hex' => $this->normalizeHex($item),
        'selectable' => TRUE,
      ];
    }
    foreach ($object_rows as $object) {
      $candidates[] = [
        'scope' => 'object',
        'id' => (string) (
          $object['instance_id'] ?? $object['id'] ?? $object['object_id'] ?? ''
        ),
        'hex' => $this->normalizeHex($object),
        'selectable' => TRUE,
      ];
    }
    foreach ($hazard_rows as $hazard) {
      $candidates[] = [
        'scope' => 'hazard',
        'id' => (string) (
          $hazard['instance_id'] ?? $hazard['id'] ?? $hazard['hazard_ref'] ?? ''
        ),
        'hex' => $this->normalizeHex($hazard),
        'selectable' => TRUE,
      ];
    }
    foreach ($hex_rows as $hex) {
      $normalized = $this->normalizeHex($hex);
      $candidates[] = [
        'scope' => 'hex',
        'id' => (string) (
          $hex['id'] ?? $hex['hex_id'] ?? ($normalized['q'] . ':' . $normalized['r'])
        ),
        'hex' => $normalized,
        'selectable' => TRUE,
      ];
    }
    $valid = array_values(array_filter(
      $candidates,
      static fn(array $candidate): bool =>
        trim((string) ($candidate['id'] ?? '')) !== ''
    ));
    $unique = [];
    $seen = [];
    foreach ($valid as $candidate) {
      $key = $candidate['scope'] . ':' . $candidate['id'];
      if (isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;
      $unique[] = $candidate;
    }
    return $unique;
  }

  private function resolveH3PresentationHex(array $dungeon_data, string $h3): array {
    if ($h3 !== '') {
      foreach ((array) ($dungeon_data['rooms'] ?? []) as $room) {
        if (!is_array($room)) {
          continue;
        }
        foreach ((array) ($room['hexes'] ?? []) as $hex) {
          if (!is_array($hex)) {
            continue;
          }
          if (strtolower(trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? ''))) === $h3) {
            $q = $hex['q'] ?? NULL;
            $r = $hex['r'] ?? NULL;
            if (is_numeric($q) && is_numeric($r)) {
              return ['q' => (int) $q, 'r' => (int) $r];
            }
          }
        }
      }
      throw new \RuntimeException(sprintf('H3 area origin %s is not present in the dungeon payload.', $h3));
    }
    throw new \RuntimeException('Area resolution requires an origin H3 index.');
  }

  /**
   * @param array<string, mixed> $entity
   *
   * @return array{q:int,r:int}
   */
  private function normalizeHex(array $entity): array {
    $position = is_array($entity['position'] ?? NULL)
      ? $entity['position']
      : [];
    return [
      'q' => (int) ($position['q'] ?? $entity['q'] ?? 0),
      'r' => (int) ($position['r'] ?? $entity['r'] ?? 0),
    ];
  }

}
