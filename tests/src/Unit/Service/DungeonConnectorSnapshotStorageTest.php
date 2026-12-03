<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\DungeonConnectorSnapshotStorage;
use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
use Drupal\dungeoncrawler_content\Service\ExitConnectorAuthorityService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class DungeonConnectorSnapshotStorageTest extends UnitTestCase {

  public function testEachPublicationKeepsItsOwnProjection(): void {
    [$storage, $database] = $this->fixture();
    $first = [['dungeon_id' => 'site', 'connection_id' => 'old', 'description' => 'Old']];
    $second = [['dungeon_id' => 'site', 'connection_id' => 'new', 'description' => 'New']];
    $storage->record('site', 'v1', $first);
    $storage->record('site', 'v2', $second);

    $this->assertSame($first, $storage->load('site', 'v1'));
    $this->assertSame($second, $storage->load('site', 'v2'));
    $database->update('dc_dungeon_connector_snapshots')->fields(['snapshot_data' => '{}'])
      ->condition('version_id', 'v1')->execute();
    $this->expectExceptionMessage('dungeon_connector_snapshot_integrity_invalid:v1');
    $storage->load('site', 'v1');
  }

  public function testLegacyPublicationDoesNotAcquireAnInferredProjection(): void {
    [$storage] = $this->fixture();
    $this->expectExceptionMessage('dungeon_connector_snapshot_missing:site:v1');
    $storage->load('site', 'v1');
  }

  public function testSnapshotRejectsChangedDungeonPayload(): void {
    [$storage, $database] = $this->fixture();
    $storage->record('site', 'v1', []);
    $database->update('dungeoncrawler_content_dungeon_versions')->fields(['dungeon_payload' => '{}'])
      ->condition('version_id', 'v1')->execute();
    $this->expectExceptionMessage('published_dungeon_payload_integrity_invalid:v1');
    $storage->load('site', 'v1');
  }

  /**
   * Connector capture requires the exact published version identity.
   */
  public function testSnapshotRejectsCaseEquivalentPublicationVersion(): void {
    [$storage] = $this->fixture();
    $this->expectExceptionMessage('dungeon_connector_snapshot_publication_identity_invalid:site:V1');
    $storage->record('site', 'V1', []);
  }

  /**
   * The connector snapshot row must also match its requested identity.
   */
  public function testSnapshotRejectsCaseEquivalentSnapshotRow(): void {
    [$storage, $database] = $this->fixture();
    $storage->record('site', 'v1', []);
    $database->update('dc_dungeon_connector_snapshots')->fields(['version_id' => 'V1'])
      ->condition('version_id', 'v1')->execute();
    $this->expectExceptionMessage('dungeon_connector_snapshot_identity_invalid:v1');
    $storage->load('site', 'v1');
  }

  public function testSnapshotRejectsDuplicateOrWrongDungeonConnectors(): void {
    [$storage] = $this->fixture();
    $this->expectExceptionMessage('dungeon_connector_snapshot_rows_invalid:site');
    $storage->record('site', 'v1', [
      ['dungeon_id' => 'site', 'connection_id' => 'door'],
      ['dungeon_id' => 'site', 'connection_id' => 'door'],
    ]);
  }

  public function testSnapshotRecordParticipatesInPublicationTransaction(): void {
    [$storage, $database] = $this->fixture();
    $transaction = $database->startTransaction();
    $storage->record('site', 'v1', []);
    $transaction->rollBack();
    $this->expectExceptionMessage('dungeon_connector_snapshot_missing:site:v1');
    $storage->load('site', 'v1');
  }

  public function testExactCampaignProjectionUsesPinnedConnectors(): void {
    [$storage, $database] = $this->fixture();
    $storage->record('site', 'v1', [[
      'dungeon_id' => 'site',
      'connection_id' => 'old-door',
      'from_room_id' => 'first',
      'to_room_id' => 'second',
      'from_hex_q' => 1,
      'from_hex_r' => 0,
      'to_hex_q' => 2,
      'to_hex_r' => 0,
      'from_h3_index_res14' => 'old-from',
      'to_h3_index_res14' => 'old-to',
    ]]);
    $storage->record('site', 'v2', []);
    $source = ['dungeon_id' => 'site', 'version_id' => 'v1'];
    $published = [
      'source' => $source,
      'aggregate' => ['dungeon_id' => 'site', 'name' => 'Site', 'description' => ''],
      'entrance_placement' => ['placement_id' => 'first-placement'],
      'version_row' => ['version' => '1.0.0'],
    ];
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $resolver->expects($this->once())->method('resolvePinnedPublishedDungeonSource')->with($source)->willReturn($published);
    $resolver->expects($this->never())->method('resolvePublishedDungeonSource');
    $rooms = $this->createMock(CanonicalRoomProjectionService::class);
    $rooms->method('instantiatePublishedDungeonCampaignRooms')->willReturn([
      'rooms' => [],
      'rooms_by_placement_id' => [],
      'footprints' => ['first' => ['1:0' => ['first-placement']], 'second' => ['2:0' => ['second-placement']]],
    ]);
    $connectors = $this->createMock(ExitConnectorAuthorityService::class);
    $connectors->expects($this->once())->method('saveCampaignConnector')->with(
      42,
      $this->callback(static fn(array $payload): bool => $payload['connection_id'] === 'old-door'
        && $payload['from_room_id'] === 'first-placement'
        && $payload['to_room_id'] === 'second-placement')
    );
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1);
    $service = (new \ReflectionClass(CampaignInitializationService::class))->newInstanceWithoutConstructor();
    foreach ([
      'database' => $database,
      'time' => $time,
      'runtimeCanonicalContentResolver' => $resolver,
      'canonicalRoomProjection' => $rooms,
      'connectorDefinitionService' => $connectors,
    ] as $property => $value) {
      (new \ReflectionProperty(CampaignInitializationService::class, $property))->setValue($service, $value);
    }

    $result = $service->instantiatePublishedDungeonIntoCampaign(42, $source, 'runtime-site', [
      'exact_published_version' => TRUE,
      'persist_dungeon' => FALSE,
      'persist_sparse_h3' => FALSE,
    ]);
    $this->assertSame('old-door', $result['connections'][0]['connection_id']);
    $this->assertSame('v1', $result['dungeon_data']['source_version_id']);
  }

  public function testExactCampaignProjectionRejectsLegacyVersionBeforeWrites(): void {
    [, $database] = $this->fixture();
    $source = ['dungeon_id' => 'site', 'version_id' => 'v1'];
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $resolver->method('resolvePinnedPublishedDungeonSource')->with($source)->willReturn(['source' => $source]);
    $rooms = $this->createMock(CanonicalRoomProjectionService::class);
    $rooms->expects($this->never())->method('instantiatePublishedDungeonCampaignRooms');
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1);
    $service = (new \ReflectionClass(CampaignInitializationService::class))->newInstanceWithoutConstructor();
    foreach ([
      'database' => $database,
      'time' => $time,
      'runtimeCanonicalContentResolver' => $resolver,
      'canonicalRoomProjection' => $rooms,
    ] as $property => $value) {
      (new \ReflectionProperty(CampaignInitializationService::class, $property))->setValue($service, $value);
    }

    $this->expectExceptionMessage('dungeon_connector_snapshot_missing:site:v1');
    $service->instantiatePublishedDungeonIntoCampaign(42, $source, 'runtime-site', ['exact_published_version' => TRUE]);
  }

  public function testEmptyPinnedProjectionDoesNotReadCurrentConnectors(): void {
    [, $database] = $this->fixture();
    $connectors = $this->createMock(ExitConnectorAuthorityService::class);
    $connectors->expects($this->never())->method('saveCampaignConnector');
    $service = (new \ReflectionClass(CampaignInitializationService::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(CampaignInitializationService::class, 'database'))->setValue($service, $database);
    (new \ReflectionProperty(CampaignInitializationService::class, 'connectorDefinitionService'))->setValue($service, $connectors);
    $seed = new \ReflectionMethod(CampaignInitializationService::class, 'seedPublishedDungeonCampaignConnectors');
    $this->assertSame([], $seed->invoke($service, 42, 'runtime-site', [
      'source' => ['dungeon_id' => 'site'],
    ], [], []));
  }

  private function fixture(): array {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (version_id TEXT COLLATE NOCASE PRIMARY KEY, dungeon_id TEXT COLLATE NOCASE, dungeon_payload TEXT, payload_hash TEXT, published_at INTEGER)');
    $database->query('CREATE TABLE {dc_dungeon_connector_snapshots} (version_id TEXT COLLATE NOCASE PRIMARY KEY, dungeon_id TEXT COLLATE NOCASE, snapshot_data TEXT, snapshot_hash TEXT)');
    $payload = json_encode(['dungeon_id' => 'site'], JSON_THROW_ON_ERROR);
    foreach (['v1', 'v2'] as $version) {
      $database->insert('dungeoncrawler_content_dungeon_versions')->fields([
        'version_id' => $version,
        'dungeon_id' => 'site',
        'dungeon_payload' => $payload,
        'payload_hash' => hash('sha256', $payload),
        'published_at' => 1,
      ])->execute();
    }
    return [new DungeonConnectorSnapshotStorage($database), $database];
  }

}
