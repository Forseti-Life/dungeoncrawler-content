<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Tests deterministic published-room selection for runtime generation R2.
 *
 * @group dungeoncrawler_content
 */
final class RuntimeCanonicalContentResolverTest extends TestCase {

  public function testSelectPublishedRoomMatchesCriteria(): void {
    $resolver = new RuntimeCanonicalContentResolver($this->createMock(\Drupal\Core\Database\Connection::class));

    $selected = $resolver->selectPublishedRoomFromCandidates([
      $this->candidate('room-a', 'version-a', 'small', 'chamber', 'stone_floor', ['crypt']),
      $this->candidate('room-b', 'version-b', 'medium', 'chamber', 'stone_floor', ['sewer', 'cistern']),
    ], [
      'tags' => ['sewer'],
      'required_tags' => ['sewer'],
      'size_category' => 'medium',
      'room_type' => 'chamber',
      'terrain_type' => 'stone_floor',
      'seed' => 42,
    ]);

    $this->assertSame('version-b', $selected['room_version_id']);
    $this->assertSame('room-b', $selected['room_id']);
    $this->assertSame(['sewer'], $selected['selection']['matched_tags']);
  }

  public function testSelectPublishedRoomIsDeterministicBySeed(): void {
    $resolver = new RuntimeCanonicalContentResolver($this->createMock(\Drupal\Core\Database\Connection::class));
    $candidates = [
      $this->candidate('room-a', 'version-a', 'medium', 'chamber', 'stone_floor', ['sewer']),
      $this->candidate('room-b', 'version-b', 'medium', 'chamber', 'stone_floor', ['sewer']),
      $this->candidate('room-c', 'version-c', 'medium', 'chamber', 'stone_floor', ['sewer']),
    ];
    $criteria = ['tags' => ['sewer'], 'required_tags' => ['sewer'], 'seed' => 77];

    $first = $resolver->selectPublishedRoomFromCandidates($candidates, $criteria);
    $second = $resolver->selectPublishedRoomFromCandidates(array_reverse($candidates), $criteria);

    $this->assertSame($first['room_version_id'], $second['room_version_id']);
  }

  public function testSelectPublishedRoomHardFailsWhenNoCandidateMatches(): void {
    $resolver = new RuntimeCanonicalContentResolver($this->createMock(\Drupal\Core\Database\Connection::class));

    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('runtime_selection_failed');
    $resolver->selectPublishedRoomFromCandidates([
      $this->candidate('room-a', 'version-a', 'medium', 'chamber', 'stone_floor', ['crypt']),
    ], [
      'required_tags' => ['sewer'],
      'seed' => 1,
    ]);
  }

  public function testExplicitPinResolvesHistoricalDungeonAndItsRoomVersion(): void {
    [$resolver] = $this->dungeonFixture();
    $source = ['dungeon_id' => 'site', 'version_id' => 'old'];
    try {
      $resolver->resolvePublishedDungeonSource($source);
      $this->fail('Ordinary campaign selection must still require the current version.');
    }
    catch (RuntimeGenerationException $exception) {
      $this->assertSame('campaign_source_dungeon_version_not_published', $exception->getMessage());
    }
    $resolved = $resolver->resolvePinnedPublishedDungeonSource($source);
    $this->assertSame('old', $resolved['version_row']['version_id']);
    $this->assertSame('room-old', $resolved['room_versions_by_placement']['placement']['row']['version_id']);
    $this->assertSame('current', $resolver->resolvePublishedDungeonSource(['dungeon_id' => 'site', 'version_id' => 'current'])['version_row']['version_id']);
  }

  public function testCompiledDistrictDoesNotRehydratePlacementRoomVersions(): void {
    [$resolver, $database] = $this->dungeonFixture();
    $payload = json_encode([
      'dungeon_id' => 'site',
      'kind' => 'district',
      'room_placements' => [[
        'placement_id' => 'placement',
        'room_id' => 'removed-room',
        'version_id' => 'removed-version',
        'is_level_entrance' => TRUE,
      ]],
      'metadata' => [
        'compiled_surface' => [
          'schema_version' => 'district-surface-v1',
          'surface_id' => 'district-surface-site',
          'hexes' => [['q' => 0, 'r' => 0, 'group_id' => 'placement']],
          'groups' => [['group_id' => 'placement', 'location_id' => 'site']],
        ],
      ],
    ], JSON_THROW_ON_ERROR);
    $database->update('dungeoncrawler_content_dungeon_versions')
      ->fields([
        'dungeon_payload' => $payload,
        'payload_hash' => hash('sha256', $payload),
      ])
      ->condition('dungeon_id', 'site')
      ->execute();

    $resolved = $resolver->resolvePinnedPublishedDungeonSource([
      'dungeon_id' => 'site',
      'version_id' => 'old',
    ]);
    $this->assertSame([], $resolved['room_versions_by_placement']);
  }

  public function testMissingCanonicalDistrictIsNotGenerated(): void {
    [$resolver] = $this->dungeonFixture();
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('campaign_source_dungeon_version_not_found');
    $resolver->resolvePublishedDungeonSource(['dungeon_id' => 'missing-district', 'version_id' => 'missing']);
  }

  /**
   * Identity-only selection follows the canonical publication pointer.
   */
  public function testDungeonIdentitySelectsCurrentPublication(): void {
    [$resolver, $database] = $this->dungeonFixture();
    $resolved = $resolver->resolvePublishedDungeonSource(['dungeon_id' => 'site']);
    $this->assertSame('current', $resolved['version_row']['version_id']);
    $database->update('dungeoncrawler_content_dungeons')->fields(['published_version_id' => 'old'])
      ->condition('dungeon_id', 'site')->execute();
    $resolved = $resolver->resolvePublishedDungeonSource(['dungeon_id' => 'site']);
    $this->assertSame('old', $resolved['version_row']['version_id']);
  }

  /**
   * Identity-only selection rejects an unpublished district.
   */
  public function testDungeonIdentityWithoutPublicationFails(): void {
    [$resolver] = $this->dungeonFixture();
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('campaign_source_dungeon_version_not_published');
    $resolver->resolvePublishedDungeonSource(['dungeon_id' => 'missing-district']);
  }

  public function testPinnedDungeonRejectsTamperedPayload(): void {
    [$resolver, $database] = $this->dungeonFixture();
    $database->update('dungeoncrawler_content_dungeon_versions')->fields(['dungeon_payload' => '{}'])
      ->condition('version_id', 'old')->execute();
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('dungeon_aggregate_invalid');
    $resolver->resolvePinnedPublishedDungeonSource(['dungeon_id' => 'site', 'version_id' => 'old']);
  }

  public function testPinnedDungeonRejectsWrongPayloadIdentity(): void {
    [$resolver, $database] = $this->dungeonFixture();
    $payload = '{"dungeon_id":"other","room_placements":[]}';
    $database->update('dungeoncrawler_content_dungeon_versions')->fields([
      'dungeon_payload' => $payload, 'payload_hash' => hash('sha256', $payload),
    ])->condition('version_id', 'old')->execute();
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('dungeon_aggregate_invalid');
    $resolver->resolvePinnedPublishedDungeonSource(['dungeon_id' => 'site', 'version_id' => 'old']);
  }

  /**
   * A collation match is not an exact dungeon version pin.
   */
  public function testPinnedDungeonRejectsCaseEquivalentVersion(): void {
    [$resolver] = $this->dungeonFixture();
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('campaign_source_dungeon_version_identity_invalid');
    $resolver->resolvePinnedPublishedDungeonSource(['dungeon_id' => 'site', 'version_id' => 'OLD']);
  }

  /**
   * The dungeon ID on the version row must also match exactly.
   */
  public function testPinnedDungeonRejectsCaseEquivalentVersionOwner(): void {
    [$resolver, $database] = $this->dungeonFixture();
    $database->update('dungeoncrawler_content_dungeon_versions')->fields(['dungeon_id' => 'Site'])
      ->condition('version_id', 'old')->execute();
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('campaign_source_dungeon_version_identity_invalid');
    $resolver->resolvePinnedPublishedDungeonSource(['dungeon_id' => 'site', 'version_id' => 'old']);
  }

  /**
   * A collation match is not an exact dungeon identity.
   */
  public function testPinnedDungeonRejectsCaseEquivalentIdentityRow(): void {
    [$resolver, $database] = $this->dungeonFixture();
    $database->update('dungeoncrawler_content_dungeons')->fields(['dungeon_id' => 'Site'])
      ->condition('dungeon_id', 'site')->execute();
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('campaign_source_dungeon_identity_invalid');
    $resolver->resolvePinnedPublishedDungeonSource(['dungeon_id' => 'site', 'version_id' => 'old']);
  }

  /**
   * Duplicate dungeon version rows cannot be pinned.
   */
  public function testPinnedDungeonRejectsAmbiguousVersionRows(): void {
    [$resolver, $database] = $this->dungeonFixture();
    $database->insert('dungeoncrawler_content_dungeon_versions')->fields([
      'version_id' => 'old',
      'dungeon_id' => 'site',
    ])->execute();
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('campaign_source_dungeon_version_identity_invalid');
    $resolver->resolvePinnedPublishedDungeonSource(['dungeon_id' => 'site', 'version_id' => 'old']);
  }

  /**
   * A collation match is not an exact room version pin.
   */
  public function testPinnedRoomRejectsCaseEquivalentVersion(): void {
    [$resolver] = $this->dungeonFixture();
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('campaign_source_room_version_identity_invalid');
    $resolver->loadPublishedRoomVersionForPlacement([
      'placement_id' => 'placement',
      'room_id' => 'room',
      'version_id' => 'ROOM-OLD',
    ]);
  }

  /**
   * The room ID on the version row must also match exactly.
   */
  public function testPinnedRoomRejectsCaseEquivalentVersionOwner(): void {
    [$resolver] = $this->dungeonFixture();
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('campaign_source_room_version_identity_invalid');
    $resolver->loadPublishedRoomVersionForPlacement([
      'placement_id' => 'placement',
      'room_id' => 'ROOM',
      'version_id' => 'room-old',
    ]);
  }

  /**
   * Duplicate room version rows cannot be pinned.
   */
  public function testPinnedRoomRejectsAmbiguousVersionRows(): void {
    [$resolver, $database] = $this->dungeonFixture();
    $database->insert('dungeoncrawler_content_room_versions')->fields([
      'version_id' => 'room-old',
      'room_id' => 'room',
    ])->execute();
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('campaign_source_room_version_identity_invalid');
    $resolver->loadPublishedRoomVersionForPlacement([
      'placement_id' => 'placement',
      'room_id' => 'room',
      'version_id' => 'room-old',
    ]);
  }

  /**
   * A historical room must be published and retain its exact payload.
   */
  public function testPinnedRoomRejectsUnpublishedAndTamperedPayloads(): void {
    [$resolver, $database] = $this->dungeonFixture();
    $placement = ['placement_id' => 'placement', 'room_id' => 'room', 'version_id' => 'room-old'];
    $database->update('dungeoncrawler_content_room_versions')->fields(['published_at' => 0])->execute();
    try {
      $resolver->loadPublishedRoomVersionForPlacement($placement);
      $this->fail('An unpublished room version must not resolve.');
    }
    catch (RuntimeGenerationException $exception) {
      $this->assertSame('campaign_source_room_version_identity_invalid', $exception->getMessage());
    }
    $database->update('dungeoncrawler_content_room_versions')->fields([
      'published_at' => 1,
      'room_payload' => '{"room_id":"changed"}',
    ])->execute();
    $this->expectExceptionMessage('published_room_payload_integrity_invalid');
    $resolver->loadPublishedRoomVersionForPlacement($placement);
  }

  /**
   * Current room pointers must name their own exact published version.
   */
  public function testCurrentRoomRejectsWrongVersionOwnerAndUnpublishedVersion(): void {
    [$resolver, $database] = $this->dungeonFixture();
    $database->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT COLLATE NOCASE, name TEXT, description TEXT, publication_status TEXT, published_version_id TEXT COLLATE NOCASE, environment_tags TEXT, updated INTEGER)');
    $database->insert('dungeoncrawler_content_rooms')->fields([
      'room_id' => 'room',
      'name' => 'Room',
      'publication_status' => 'published',
      'published_version_id' => 'room-old',
      'updated' => 1,
    ])->execute();
    $criteria = ['min_entry_ports' => 0, 'min_exit_ports' => 0];
    $this->assertSame('room-old', $resolver->selectPublishedRoom($criteria)['room_version_id']);
    $database->update('dungeoncrawler_content_room_versions')->fields(['room_id' => 'ROOM'])->execute();
    try {
      $resolver->selectPublishedRoom($criteria);
      $this->fail('A differently spelled room identity must not resolve.');
    }
    catch (RuntimeGenerationException $exception) {
      $this->assertSame('campaign_source_room_version_identity_invalid', $exception->getMessage());
    }
    $database->update('dungeoncrawler_content_room_versions')->fields(['room_id' => 'room', 'published_at' => 0])->execute();
    $this->expectExceptionMessage('campaign_source_room_version_identity_invalid');
    $resolver->selectPublishedRoom($criteria);
  }

  /**
   * Invalid published pointers must not disappear from the selection pool.
   */
  public function testCurrentRoomRejectsMissingPublishedVersions(): void {
    [$resolver, $database] = $this->dungeonFixture();
    $database->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT COLLATE NOCASE, name TEXT, description TEXT, publication_status TEXT, published_version_id TEXT COLLATE NOCASE, environment_tags TEXT, updated INTEGER)');
    $database->insert('dungeoncrawler_content_rooms')->fields([
      'room_id' => 'room',
      'publication_status' => 'published',
      'published_version_id' => 'room-old',
      'updated' => 1,
    ])->execute();
    $database->insert('dungeoncrawler_content_rooms')->fields([
      'room_id' => 'broken',
      'publication_status' => 'published',
      'published_version_id' => 'missing',
      'updated' => 2,
    ])->execute();
    foreach (['missing', '', NULL] as $pointer) {
      $database->update('dungeoncrawler_content_rooms')->fields(['published_version_id' => $pointer])
        ->condition('room_id', 'broken')->execute();
      try {
        $resolver->selectPublishedRoom(['min_entry_ports' => 0, 'min_exit_ports' => 0]);
        $this->fail('A published room with a missing version must not be silently skipped.');
      }
      catch (RuntimeGenerationException $exception) {
        $this->assertSame('campaign_source_room_version_identity_invalid', $exception->getMessage());
      }
    }
  }

  private function dungeonFixture(): array {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT COLLATE NOCASE, name TEXT, description TEXT, theme TEXT, published_version_id TEXT, publication_status TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (version_id TEXT COLLATE NOCASE, dungeon_id TEXT COLLATE NOCASE, version TEXT, schema_version TEXT, dungeon_payload TEXT, payload_hash TEXT, catalog_version TEXT, publication_note TEXT, source TEXT, published_by INTEGER, published_at INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_room_versions} (version_id TEXT COLLATE NOCASE, room_id TEXT COLLATE NOCASE, version TEXT, schema_version TEXT, room_payload TEXT, payload_hash TEXT, catalog_version TEXT, source TEXT, published_at INTEGER)');
    $database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'site', 'published_version_id' => 'current', 'publication_status' => 'published',
    ])->execute();
    $payload = json_encode(['dungeon_id' => 'site', 'room_placements' => [[
      'placement_id' => 'placement', 'room_id' => 'room', 'version_id' => 'room-old', 'is_level_entrance' => TRUE,
    ]]], JSON_THROW_ON_ERROR);
    foreach (['old', 'current'] as $version_id) {
      $database->insert('dungeoncrawler_content_dungeon_versions')->fields([
        'version_id' => $version_id, 'dungeon_id' => 'site', 'dungeon_payload' => $payload,
        'payload_hash' => hash('sha256', $payload), 'published_at' => 1,
      ])->execute();
    }
    $room = '{"room_id":"room"}';
    $database->insert('dungeoncrawler_content_room_versions')->fields([
      'version_id' => 'room-old', 'room_id' => 'room', 'room_payload' => $room,
      'payload_hash' => hash('sha256', $room), 'published_at' => 1,
    ])->execute();
    return [new RuntimeCanonicalContentResolver($database, $this->createMock(DungeonEditorService::class)), $database];
  }

  private function candidate(string $room_id, string $version_id, string $size, string $type, string $terrain, array $tags): array {
    return [
      'row' => [
        'room_id' => $room_id,
        'version_id' => $version_id,
        'version' => '1.0.0',
        'environment_tags' => json_encode($tags),
      ],
      'room_payload' => [
        'schema_version' => 'canonical-room-v1',
        'room_id' => $room_id,
        'name' => $room_id,
        'description' => 'Fixture room.',
        'room_type' => $type,
        'size_category' => $size,
        'terrain' => ['type' => $terrain],
        'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => $terrain, 'h3_index_res14' => '8f28308280f18a4']],
        'entry_ports' => [['port_id' => 'entry-1', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 3, 'label' => 'Entry', 'arrival_facing' => 0, 'is_default' => TRUE]],
        'exit_ports' => [['port_id' => 'exit-1', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'label' => 'Exit', 'kind' => 'door', 'direction' => 'bidirectional', 'default_state' => 'closed']],
        'placements' => [],
        'metadata' => ['tags' => $tags],
      ],
    ];
  }

}
