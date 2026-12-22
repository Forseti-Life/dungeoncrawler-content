<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\ModuleConversion\ModuleConversionReleaseService;
use Drupal\dungeoncrawler_content\Service\RoomEditorService;

/**
 * Selects published canonical content for runtime projection.
 *
 * R2/R3 reconciliation authority: selection failure is a hard
 * runtime_selection_failed error. No generic pool, cached fallback, or legacy
 * generator may be selected after a miss.
 */
class RuntimeCanonicalContentResolver {

  public function __construct(
    private readonly Connection $database,
    private readonly ?DungeonEditorService $dungeonEditor = NULL,
    private readonly ?ModuleConversionReleaseService $moduleReleases = NULL,
  ) {}

  /**
   * Select one published canonical room version by runtime criteria.
   *
   * @return array{room_version_id:string,room_payload:array<string,mixed>,room_id:string,version:string,row:array<string,mixed>,selection:array<string,mixed>}
   */
  public function selectPublishedRoom(array $criteria): array {
    $normalized = $this->normalizeRoomCriteria($criteria);
    $candidates = $this->loadPublishedRoomCandidates();
    return $this->selectPublishedRoomFromCandidates($candidates, $normalized);
  }

  /**
   * Pure deterministic selector used by tests and the DB-backed resolver.
   *
   * @param array<int,array<string,mixed>> $candidates
   *   Candidate rows with decoded room_payload.
   *
   * @return array{room_version_id:string,room_payload:array<string,mixed>,room_id:string,version:string,row:array<string,mixed>,selection:array<string,mixed>}
   */
  public function selectPublishedRoomFromCandidates(array $candidates, array $criteria): array {
    $criteria = $this->normalizeRoomCriteria($criteria);
    $ranked = [];
    $findings = [];
    foreach ($candidates as $index => $candidate) {
      if (!is_array($candidate)) {
        $findings[] = $this->finding('candidate_invalid', '/candidates/' . $index, 'Candidate must be an object.');
        continue;
      }
      $room = is_array($candidate['room_payload'] ?? NULL) ? $candidate['room_payload'] : (is_array($candidate['room'] ?? NULL) ? $candidate['room'] : []);
      $row = is_array($candidate['row'] ?? NULL) ? $candidate['row'] : $candidate;
      $room_id = trim((string) ($row['room_id'] ?? $room['room_id'] ?? ''));
      $version_id = trim((string) ($row['version_id'] ?? $candidate['room_version_id'] ?? ''));
      if ($room_id === '' || $version_id === '' || $room === []) {
        $findings[] = $this->finding('candidate_invalid', '/candidates/' . $index, 'Candidate is missing room_id, version_id, or room_payload.');
        continue;
      }

      $entry_count = count((array) ($room['entry_ports'] ?? []));
      $exit_count = count((array) ($room['exit_ports'] ?? []));
      if ($entry_count < $criteria['min_entry_ports'] || $exit_count < $criteria['min_exit_ports']) {
        $findings[] = $this->finding('candidate_ports_insufficient', '/candidates/' . $index, sprintf('Room %s has %d entry/%d exit ports.', $room_id, $entry_count, $exit_count));
        continue;
      }

      $required_tags = $criteria['required_tags'];
      $candidate_tags = $this->roomTags($room, $row);
      if ($required_tags !== [] && array_intersect($required_tags, $candidate_tags) === []) {
        $findings[] = $this->finding('candidate_tags_mismatch', '/candidates/' . $index, sprintf('Room %s did not match required tags.', $room_id));
        continue;
      }

      $score = 0;
      $desired_size = $criteria['size_category'];
      if ($desired_size !== '' && (string) ($room['size_category'] ?? '') === $desired_size) {
        $score += 100;
      }
      $desired_type = $criteria['room_type'];
      if ($desired_type !== '' && (string) ($room['room_type'] ?? '') === $desired_type) {
        $score += 60;
      }
      $desired_terrain = $criteria['terrain_type'];
      $room_terrain = (string) ($room['terrain']['type'] ?? $room['terrain_type'] ?? '');
      if ($desired_terrain !== '' && $room_terrain === $desired_terrain) {
        $score += 50;
      }
      $requested_tags = $criteria['tags'];
      if ($requested_tags !== []) {
        $score += count(array_intersect($requested_tags, $candidate_tags)) * 20;
      }
      $score += min(20, $entry_count + $exit_count);
      $score += min(20, intdiv(count((array) ($room['hexes'] ?? [])), 5));
      $tie = hash('sha256', $criteria['seed'] . ':' . $room_id . ':' . $version_id);
      $ranked[] = [
        'score' => $score,
        'tie' => $tie,
        'row' => $row,
        'room' => $room,
        'candidate_tags' => $candidate_tags,
      ];
    }

    if ($ranked === []) {
      throw new RuntimeGenerationException('runtime_selection_failed', $findings !== [] ? $findings : [
        $this->finding('runtime_selection_failed', '/criteria', 'No published canonical room matched the requested criteria.'),
      ]);
    }

    usort($ranked, static function (array $a, array $b): int {
      if ($a['score'] !== $b['score']) {
        return $b['score'] <=> $a['score'];
      }
      return strcmp($a['tie'], $b['tie']);
    });

    $selected = $ranked[0];
    $row = $selected['row'];
    $room = $selected['room'];
    return [
      'room_version_id' => (string) ($row['version_id'] ?? ''),
      'room_payload' => $room,
      'room_id' => (string) ($row['room_id'] ?? $room['room_id'] ?? ''),
      'version' => (string) ($row['version'] ?? ''),
      'row' => $row,
      'selection' => [
        'criteria' => $criteria,
        'score' => (int) $selected['score'],
        'matched_tags' => array_values(array_intersect($criteria['tags'], $selected['candidate_tags'])),
      ],
    ];
  }

  /**
   * Resolve and validate a published canonical dungeon source.
   *
   * @return array<string,mixed>
   */
  public function resolvePublishedDungeonSource(array $source): array {
    if (!array_key_exists('version_id', $source)) {
      $dungeon_id = trim((string) ($source['dungeon_id'] ?? ''));
      if ($dungeon_id === '') {
        throw new RuntimeGenerationException('campaign_source_invalid', [
          $this->finding('campaign_source_invalid', '/source/dungeon_id', 'A dungeon identity is required.'),
        ]);
      }
      $rows = $this->database->select('dungeoncrawler_content_dungeons', 'd')
        ->fields('d', ['dungeon_id', 'published_version_id'])
        ->condition('dungeon_id', $dungeon_id)
        ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if (count($rows) !== 1 || ($rows[0]['dungeon_id'] ?? NULL) !== $dungeon_id
        || trim((string) ($rows[0]['published_version_id'] ?? '')) === '') {
        throw new RuntimeGenerationException('campaign_source_dungeon_version_not_published', [
          $this->finding('campaign_source_dungeon_version_not_published', '/source/dungeon_id', sprintf('Dungeon %s has no unique current publication.', $dungeon_id)),
        ]);
      }
      $source['version_id'] = (string) $rows[0]['published_version_id'];
    }
    return $this->resolveDungeonSource($source, FALSE);
  }

  /**
   * Resolves an explicitly pinned historical dungeon and its room versions.
   *
   * This does not project campaign connectors; callers must use a projection
   * derived from the same historical aggregate rather than current rows.
   */
  public function resolvePinnedPublishedDungeonSource(array $source): array {
    return $this->resolveDungeonSource($source, TRUE);
  }

  private function resolveDungeonSource(array $source, bool $allow_historical): array {
    if (!$this->dungeonEditor) {
      throw new RuntimeGenerationException('campaign_source_invalid', [
        $this->finding('campaign_source_invalid', '/dungeon_editor', 'DungeonEditorService is required for published_dungeon source resolution.'),
      ], 500);
    }

    $dungeon_id = trim((string) ($source['dungeon_id'] ?? ''));
    $version_id = trim((string) ($source['version_id'] ?? ''));
    if ($dungeon_id === '' || $version_id === '') {
      throw new RuntimeGenerationException('campaign_source_invalid', [
        $this->finding('campaign_source_invalid', '/source', 'published_dungeon source requires dungeon_id and version_id.'),
      ]);
    }

    $version_rows = $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
      ->fields('v', ['version_id', 'dungeon_id', 'version', 'schema_version', 'dungeon_payload', 'payload_hash', 'catalog_version', 'publication_note', 'source', 'published_by', 'published_at'])
      ->condition('dungeon_id', $dungeon_id)
      ->condition('version_id', $version_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($version_rows === []) {
      throw new RuntimeGenerationException('campaign_source_dungeon_version_not_found', [
        $this->finding('campaign_source_dungeon_version_not_found', '/source/version_id', sprintf('dungeon_id=%s version_id=%s was not found.', $dungeon_id, $version_id)),
      ]);
    }
    if (count($version_rows) !== 1 || ($version_rows[0]['dungeon_id'] ?? NULL) !== $dungeon_id
      || ($version_rows[0]['version_id'] ?? NULL) !== $version_id) {
      throw new RuntimeGenerationException('campaign_source_dungeon_version_identity_invalid', [
        $this->finding('campaign_source_dungeon_version_identity_invalid', '/source/version_id', sprintf('dungeon_id=%s version_id=%s does not identify one exact version.', $dungeon_id, $version_id)),
      ]);
    }
    $version_row = $version_rows[0];

    $identity_rows = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'name', 'description', 'theme', 'published_version_id', 'publication_status'])
      ->condition('dungeon_id', $dungeon_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($identity_rows) > 1 || ($identity_rows !== [] && ($identity_rows[0]['dungeon_id'] ?? NULL) !== $dungeon_id)) {
      throw new RuntimeGenerationException('campaign_source_dungeon_identity_invalid', [
        $this->finding('campaign_source_dungeon_identity_invalid', '/source/dungeon_id', sprintf('dungeon_id=%s does not identify one exact dungeon.', $dungeon_id)),
      ]);
    }
    $identity_row = $identity_rows[0] ?? NULL;
    if ($identity_row === NULL
      || (int) ($version_row['published_at'] ?? 0) <= 0
      || (!$allow_historical && trim((string) ($identity_row['published_version_id'] ?? '')) !== $version_id)) {
      throw new RuntimeGenerationException('campaign_source_dungeon_version_not_published', [
        $this->finding('campaign_source_dungeon_version_not_published', '/source/version_id', sprintf('dungeon_id=%s version_id=%s is not the current published identity.', $dungeon_id, $version_id)),
      ]);
    }

    try {
      $aggregate = DungeonEditorService::decodePublishedDungeonPayload(
        $dungeon_id,
        $version_id,
        (string) $version_row['dungeon_payload'],
        (string) $version_row['payload_hash']
      );
    }
    catch (\JsonException $e) {
      throw new RuntimeGenerationException('dungeon_aggregate_invalid', [
        $this->finding('dungeon_aggregate_invalid', '/dungeon_payload', 'Published dungeon payload is invalid JSON.'),
      ], 422, $e);
    }
    catch (\RuntimeException $e) {
      throw new RuntimeGenerationException('dungeon_aggregate_invalid', [
        $this->finding('dungeon_aggregate_invalid', '/dungeon_payload', $e->getMessage()),
      ], 422, $e);
    }
    if (($aggregate['metadata']['module_conversion']['execution_mode'] ?? NULL) === 'original_scene_generation') {
      $release_id = trim((string) ($source['module_release_id'] ?? ''));
      if ($release_id === '' || $this->moduleReleases === NULL) {
        throw new RuntimeGenerationException('campaign_source_module_release_required', [
          $this->finding('campaign_source_module_release_required', '/source', 'Module-conversion dungeons must launch through a verified module release, not as generic published dungeons.'),
        ]);
      }
      $release_source = $this->moduleReleases->resolveCampaignSource($release_id);
      if ($release_source['dungeon_id'] !== $dungeon_id || $release_source['version_id'] !== $version_id) {
        throw new RuntimeGenerationException('campaign_source_module_release_mismatch', [
          $this->finding('campaign_source_module_release_mismatch', '/source', 'The verified module release does not pin this dungeon version.'),
        ]);
      }
    }
    try {
      $this->dungeonEditor->assertAggregateConforms($aggregate, 'publication');
    }
    catch (\Throwable $e) {
      throw new RuntimeGenerationException('dungeon_aggregate_invalid', [
        $this->finding('dungeon_aggregate_invalid', '/dungeon_payload', 'Published dungeon payload failed publication validation.'),
      ], 422, $e);
    }

    $entrances = array_values(array_filter(
      (array) ($aggregate['room_placements'] ?? []),
      static fn($placement): bool => is_array($placement) && !empty($placement['is_level_entrance'])
    ));
    $is_district = ($aggregate['kind'] ?? NULL) === 'district';
    if (!$is_district && count($entrances) !== 1) {
      throw new RuntimeGenerationException('campaign_source_entrance_ambiguous', [
        $this->finding('campaign_source_entrance_ambiguous', '/room_placements', sprintf('Expected exactly one level entrance, found %d.', count($entrances))),
      ]);
    }

    $room_versions_by_placement = [];
    $seen_placements = [];
    foreach ((array) ($aggregate['room_placements'] ?? []) as $placement) {
      if (!is_array($placement)) {
        throw new RuntimeGenerationException('campaign_source_room_instantiation_invalid', [
          $this->finding('campaign_source_room_instantiation_invalid', '/room_placements', 'Room placement payload must be an object.'),
        ]);
      }
      $placement_id = trim((string) ($placement['placement_id'] ?? ''));
      if ($placement_id === '' || isset($seen_placements[$placement_id])) {
        throw new RuntimeGenerationException('campaign_source_placement_id_conflict', [
          $this->finding('campaign_source_placement_id_conflict', '/room_placements', sprintf('Duplicate or blank placement_id "%s".', $placement_id)),
        ]);
      }
      $seen_placements[$placement_id] = TRUE;
      if ($is_district) {
        continue;
      }
      $room_versions_by_placement[$placement_id] = $this->loadPublishedRoomVersionForPlacement($placement);
    }

    return [
      'source' => $source,
      'identity_row' => $identity_row,
      'version_row' => $version_row,
      'aggregate' => $aggregate,
      'entrance_placement' => $entrances[0],
      'room_versions_by_placement' => $room_versions_by_placement,
    ];
  }

  /**
   * Load the pinned room version for one dungeon placement.
   *
   * @return array{row:array<string,mixed>,room:array<string,mixed>}
   */
  public function loadPublishedRoomVersionForPlacement(array $placement): array {
    $placement_id = trim((string) ($placement['placement_id'] ?? ''));
    $source_room_id = trim((string) ($placement['room_id'] ?? ''));
    $version_id = trim((string) ($placement['version_id'] ?? ''));
    if ($placement_id === '' || $source_room_id === '' || $version_id === '') {
      throw new RuntimeGenerationException('campaign_source_room_version_not_found', [
        $this->finding('campaign_source_room_version_not_found', '/placement', sprintf('Placement %s is missing room_id or version_id.', $placement_id !== '' ? $placement_id : 'unknown')),
      ]);
    }
    $rows = $this->database->select('dungeoncrawler_content_room_versions', 'v')
      ->fields('v', ['version_id', 'room_id', 'version', 'schema_version', 'room_payload', 'payload_hash', 'catalog_version', 'source', 'published_at'])
      ->condition('version_id', $version_id)
      ->condition('room_id', $source_room_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      throw new RuntimeGenerationException('campaign_source_room_version_not_found', [
        $this->finding('campaign_source_room_version_not_found', '/placement/version_id', sprintf('placement_id=%s room_id=%s version_id=%s.', $placement_id, $source_room_id, $version_id)),
      ]);
    }
    if (count($rows) !== 1 || ($rows[0]['room_id'] ?? NULL) !== $source_room_id
      || ($rows[0]['version_id'] ?? NULL) !== $version_id) {
      throw new RuntimeGenerationException('campaign_source_room_version_identity_invalid', [
        $this->finding('campaign_source_room_version_identity_invalid', '/placement/version_id', sprintf('placement_id=%s room_id=%s version_id=%s does not identify one exact version.', $placement_id, $source_room_id, $version_id)),
      ]);
    }
    $row = $rows[0];
    $room = $this->decodePublishedRoomSource($row, $version_id, '/placement/room_payload');
    return ['row' => $row, 'room' => $room];
  }

  /**
   * @return array<int,array<string,mixed>>
   */
  private function loadPublishedRoomCandidates(): array {
    $query = $this->database->select('dungeoncrawler_content_rooms', 'r');
    $query->leftJoin('dungeoncrawler_content_room_versions', 'v', 'v.version_id = r.published_version_id');
    $query->fields('r', ['room_id', 'name', 'description', 'publication_status', 'published_version_id', 'environment_tags']);
    $query->fields('v', ['version_id', 'version', 'schema_version', 'room_payload', 'payload_hash', 'catalog_version', 'source', 'published_at']);
    $query->addField('v', 'room_id', 'version_room_id');
    $rows = $query
      ->condition('r.publication_status', 'published')
      ->orderBy('r.updated', 'DESC')
      ->range(0, 250)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $candidates = [];
    foreach ($rows as $index => $row) {
      if (!is_array($row)) {
        continue;
      }
      if (($row['room_id'] ?? NULL) !== ($row['version_room_id'] ?? NULL)
        || ($row['published_version_id'] ?? NULL) !== ($row['version_id'] ?? NULL)) {
        throw new RuntimeGenerationException('campaign_source_room_version_identity_invalid', [
          $this->finding('campaign_source_room_version_identity_invalid', '/rows/' . $index, sprintf('Published room %s has a missing or mismatched version pointer %s.', (string) ($row['room_id'] ?? ''), (string) ($row['published_version_id'] ?? ''))),
        ]);
      }
      $room = $this->decodePublishedRoomSource($row, (string) ($row['version_id'] ?? ''), '/rows/' . $index . '/room_payload');
      $candidates[] = ['row' => $row, 'room_payload' => $room];
    }
    return $candidates;
  }

  private function normalizeRoomCriteria(array $criteria): array {
    $seed = $criteria['seed'] ?? 0;
    if (!is_int($seed)) {
      $seed = abs((int) sprintf('%u', crc32(json_encode($criteria, JSON_UNESCAPED_SLASHES) ?: 'runtime-room')));
    }
    return [
      'tags' => $this->normalizeTags($criteria['tags'] ?? []),
      'required_tags' => $this->normalizeTags($criteria['required_tags'] ?? []),
      'size_category' => $this->normalizeToken((string) ($criteria['size_category'] ?? $criteria['room_size'] ?? '')),
      'room_type' => $this->normalizeToken((string) ($criteria['room_type'] ?? '')),
      'terrain_type' => $this->normalizeToken((string) ($criteria['terrain_type'] ?? '')),
      'min_entry_ports' => max(0, (int) ($criteria['min_entry_ports'] ?? 1)),
      'min_exit_ports' => max(0, (int) ($criteria['min_exit_ports'] ?? 1)),
      'seed' => $seed,
    ];
  }

  /**
   * @return array<int,string>
   */
  private function normalizeTags(mixed $tags): array {
    if (is_string($tags)) {
      $tags = preg_split('/[^a-zA-Z0-9_:-]+/', $tags) ?: [];
    }
    if (!is_array($tags)) {
      return [];
    }
    $normalized = [];
    foreach ($tags as $tag) {
      if (!is_scalar($tag)) {
        continue;
      }
      $token = $this->normalizeToken((string) $tag);
      if ($token !== '') {
        $normalized[] = $token;
      }
    }
    return array_values(array_unique($normalized));
  }

  private function normalizeToken(string $value): string {
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9_:-]+/', '_', $value) ?? '';
    return trim($value, '_');
  }

  /**
   * @return array<int,string>
   */
  private function roomTags(array $room, array $row): array {
    $raw = [];
    foreach ([$room['metadata']['tags'] ?? [], $row['environment_tags'] ?? []] as $tags) {
      if (is_string($tags)) {
        $decoded = json_decode($tags, TRUE);
        $tags = is_array($decoded) ? $decoded : preg_split('/[^a-zA-Z0-9_:-]+/', $tags);
      }
      if (is_array($tags)) {
        $raw = array_merge($raw, $tags);
      }
    }
    $raw[] = $room['room_type'] ?? '';
    $raw[] = $room['size_category'] ?? '';
    $raw[] = $room['terrain']['type'] ?? $room['terrain_type'] ?? '';
    return $this->normalizeTags($raw);
  }

  private function decodePublishedRoomSource(array $row, string $version_id, string $pointer): array {
    try {
      return RoomEditorService::decodePublishedRoomSource($version_id, $row);
    }
    catch (\JsonException $e) {
      throw new RuntimeGenerationException('campaign_source_room_instantiation_invalid', [
        $this->finding('campaign_source_room_instantiation_invalid', $pointer, 'Room payload is invalid JSON.'),
      ], 422, $e);
    }
    catch (\RuntimeException $e) {
      $code = match ($e->getMessage()) {
        'published_room_version_identity_invalid:' . $version_id => 'campaign_source_room_version_identity_invalid',
        'published_room_payload_integrity_invalid:' . $version_id => 'published_room_payload_integrity_invalid',
        'published_room_identity_mismatch:' . $version_id => 'campaign_source_room_instantiation_invalid',
        default => throw $e,
      };
      throw new RuntimeGenerationException($code, [
        $this->finding($code, $pointer, $e->getMessage()),
      ], 422, $e);
    }
  }

  private function finding(string $code, string $pointer, string $message): array {
    return ['code' => $code, 'pointer' => $pointer, 'message' => $message, 'severity' => 'error'];
  }

}
