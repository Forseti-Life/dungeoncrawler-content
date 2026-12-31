<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Service\RoomEditorService;

/**
 * Publishes generated forest/cave candidates through canonical editors.
 */
class ForestCaveCanonicalPublisher {

  public function __construct(
    private readonly Connection $database,
    private readonly RoomEditorService $rooms,
    private readonly DungeonEditorService $dungeons,
    private readonly PublishedDistrictCopyService $copies,
    private readonly UuidInterface $uuid,
  ) {}

  /**
   * Publishes a validated candidate; the caller owns tuple-level locking.
   *
   * @return array<string,mixed>
   *   The current trusted published package for the tuple.
   */
  public function publish(array $snapshot): array {
    $request = $snapshot['request'] ?? NULL;
    $ground = $snapshot['ground'] ?? NULL;
    $published = $snapshot['canonical'] ?? NULL;
    if (!is_array($request) || !is_array($ground) || !is_array($published)
      || !is_array($published['aggregate'] ?? NULL)
      || !is_array($published['aggregate']['metadata'] ?? NULL)) {
      throw new \InvalidArgumentException('forest_cave_candidate_invalid');
    }
    if ($this->copies->loadPublishedByTuple(
      (string) $request['world_id'],
      (int) $request['level_id'],
      (string) $request['district_h3'],
    ) !== NULL) {
      throw new \RuntimeException('forest_cave_canonical_district_already_published');
    }
    if ($this->database->inTransaction()) {
      throw new \LogicException('forest_cave_canonical_publish_inside_transaction');
    }
    $transaction = $this->database->startTransaction();
    try {
      $package = $this->publishTransaction($snapshot, $request, $ground, $published);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);
    return $package;
  }

  private function publishTransaction(array $snapshot, array $request, array $ground, array $published): array {
    $source_id = trim((string) ($published['source']['dungeon_id'] ?? ''));
    if ($source_id === '') {
      throw new \RuntimeException('forest_cave_canonical_source_id_missing');
    }
    $metadata = $published['aggregate']['metadata'];
    unset($metadata['generated_campaign_id'], $metadata['compiled_surface']);
    $metadata['map_context_id'] = 'generated-' . hash('sha256', json_encode([
      $request['world_id'], $request['level_id'],
    ], JSON_THROW_ON_ERROR));
    $metadata['canonical_scope'] = DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED;
    $metadata['forest_cave_proposal'] = $snapshot['proposal'] ?? NULL;
    $metadata['provenance'] = [
      'source' => 'generated_forest_cave_district',
      'source_campaign_id' => (int) $request['campaign_id'],
      'district_h3' => (string) $request['district_h3'],
    ];
    if (!is_array($metadata['forest_cave_proposal'])) {
      throw new \RuntimeException('forest_cave_generation_proposal_missing');
    }

    $room_draft = $this->rooms->createDraft($source_id, (string) ($ground['name'] ?? ''));
    $room_draft_id = (string) ($room_draft['draft_id'] ?? '');
    $room_revision = (int) ($room_draft['revision'] ?? 0);
    if ($room_draft_id === '' || $room_revision < 0) {
      throw new \RuntimeException('forest_cave_room_draft_invalid');
    }
    $this->applyRoom($room_draft_id, $room_revision, 'set_room_metadata', [
      'changes' => [
        'name' => (string) ($ground['name'] ?? ''),
        'description' => (string) ($ground['description'] ?? ''),
        'room_type' => 'street',
        'size_category' => 'district',
        'metadata' => $ground['metadata'] ?? [],
      ],
    ]);
    $room = ['hexes' => (array) ($ground['hexes'] ?? [])];
    $entry = NULL;
    foreach ($room['hexes'] as $hex) {
      if (is_array($hex) && ($hex['passable'] ?? TRUE)
        && \Drupal\dungeoncrawler_content\Geometry\RoomPortEdgePolicy::openEdges($room, $hex) !== []) {
        $entry = ['q' => (int) $hex['q'], 'r' => (int) $hex['r']];
        break;
      }
    }
    if ($entry === NULL) {
      throw new \RuntimeException('forest_cave_canonical_entry_missing');
    }
    $this->applyRoom($room_draft_id, $room_revision, 'set_street_footprint', [
      'hexes' => $ground['hexes'],
      'entry_hex' => $entry,
    ]);
    $room_publication = $this->rooms->publish($room_draft_id, [
      'version' => $this->nextVersion(
        $room_draft['base_version_id'] ?? NULL,
        'dungeoncrawler_content_room_versions',
      ),
      'expected_revision' => $room_revision,
      'expected_base_version_id' => $room_draft['base_version_id'] ?? NULL,
      'publication_note' => 'Publish generated forest/cave district canon.',
    ]);
    $room_version_id = trim((string) ($room_publication['version_id'] ?? ''));
    if ($room_version_id === '') {
      throw new \RuntimeException('forest_cave_canonical_room_publication_invalid');
    }

    $dungeon_draft = $this->dungeons->createDraft($source_id);
    $dungeon_draft_id = (string) ($dungeon_draft['draft_id'] ?? '');
    $dungeon_revision = (int) ($dungeon_draft['revision'] ?? 0);
    if ($dungeon_draft_id === '' || $dungeon_revision < 0) {
      throw new \RuntimeException('forest_cave_dungeon_draft_invalid');
    }
    $this->applyDungeon($dungeon_draft_id, $dungeon_revision, 'set_dungeon_metadata', [
      'changes' => [
        'name' => (string) ($published['aggregate']['name'] ?? ''),
        'description' => (string) ($published['aggregate']['description'] ?? ''),
        'kind' => 'district',
        'metadata' => $metadata,
      ],
    ]);
    $placement = $this->applyDungeon($dungeon_draft_id, $dungeon_revision, 'place_room', [
      'room_id' => $source_id,
      'version_id' => $room_version_id,
      'origin' => ['q' => 0, 'r' => 0],
      'rotation_steps' => 0,
    ]);
    $placement_id = trim((string) ($placement['placement_id'] ?? ''));
    if ($placement_id === '') {
      throw new \RuntimeException('forest_cave_canonical_placement_invalid');
    }
    $this->applyDungeon($dungeon_draft_id, $dungeon_revision, 'set_placement_metadata', [
      'placement_id' => $placement_id,
      'changes' => ['is_level_entrance' => TRUE],
    ]);
    $result = $this->dungeons->publish($dungeon_draft_id, $dungeon_revision, 0, [
      'version' => $this->nextVersion(
        $dungeon_draft['base_version_id'] ?? NULL,
        'dungeoncrawler_content_dungeon_versions',
      ),
      'expected_base_version_id' => $dungeon_draft['base_version_id'] ?? NULL,
      'publication_note' => 'Publish generated forest/cave district canon.',
    ]);
    if (($result['dungeon_id'] ?? NULL) !== $source_id) {
      throw new \RuntimeException('forest_cave_canonical_dungeon_publication_invalid');
    }
    $package = $this->copies->loadPublishedByTuple(
      (string) $request['world_id'],
      (int) $request['level_id'],
      (string) $request['district_h3'],
    );
    if (!is_array($package)
      || ($package['published']['aggregate']['metadata']['canonical_scope'] ?? NULL)
        !== DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED
      || !is_array($package['published']['aggregate']['metadata']['forest_cave_proposal'] ?? NULL)) {
      throw new \RuntimeException('forest_cave_canonical_package_verification_failed');
    }
    return $package;
  }

  private function applyRoom(string $draft_id, int &$revision, string $type, array $payload): void {
    $result = $this->rooms->applyCommand($draft_id, [
      'command_id' => $this->uuid->generate(),
      'expected_revision' => $revision,
      'type' => $type,
      'payload' => $payload,
      'issued_at' => gmdate(DATE_RFC3339),
    ]);
    $next_revision = (int) ($result['draft']['revision'] ?? 0);
    if ($next_revision <= $revision) {
      throw new \RuntimeException('forest_cave_room_revision_invalid');
    }
    $revision = $next_revision;
  }

  private function applyDungeon(string $draft_id, int &$revision, string $type, array $payload): array {
    $result = $this->dungeons->applyCommand($draft_id, [
      'command_id' => $this->uuid->generate(),
      'expected_revision' => $revision,
      'type' => $type,
      'payload' => $payload,
      'issued_at' => gmdate(DATE_RFC3339),
    ]);
    $next_revision = (int) ($result['result_revision'] ?? 0);
    if ($next_revision <= $revision) {
      throw new \RuntimeException('forest_cave_dungeon_revision_invalid');
    }
    $revision = $next_revision;
    return $result;
  }

  private function nextVersion(mixed $base_version_id, string $table): string {
    if (!is_string($base_version_id) || trim($base_version_id) === '') {
      return '1.0.0';
    }
    $base_version = $this->database->select($table, 'v')
      ->fields('v', ['version'])
      ->condition('version_id', $base_version_id)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if (!is_string($base_version) || preg_match('/^(\d+)\.(\d+)\.(\d+)$/D', $base_version, $match) !== 1) {
      throw new \RuntimeException('forest_cave_canonical_base_version_invalid');
    }
    return sprintf('%d.%d.%d', (int) $match[1], (int) $match[2], (int) $match[3] + 1);
  }

}
