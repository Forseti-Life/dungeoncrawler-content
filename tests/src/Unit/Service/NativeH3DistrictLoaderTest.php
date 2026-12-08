<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\dungeoncrawler_content\Service\NativeH3DistrictLoader;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * Tests canonical district loading and campaign reuse.
 *
 * @group dungeoncrawler_content
 */
class NativeH3DistrictLoaderTest extends UnitTestCase {

  public function testNonDistrictSourcesStillCreateSeparateInstances(): void {
    $source = ['kind' => 'published_dungeon', 'dungeon_id' => 'site', 'version_id' => 'version'];
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $resolver->method('resolvePublishedDungeonSource')->with($source)->willReturn(['aggregate' => ['kind' => 'dungeon']]);
    $initialization = $this->getMockBuilder(CampaignInitializationService::class)
      ->disableOriginalConstructor()->onlyMethods(['instantiatePublishedDungeonIntoCampaign'])->getMock();
    $initialization->expects($this->exactly(2))->method('instantiatePublishedDungeonIntoCampaign')
      ->with(1, $source)->willReturnOnConsecutiveCalls(
        ['runtime_dungeon_id' => 'first'],
        ['runtime_dungeon_id' => 'second']
      );
    (new \ReflectionProperty(CampaignInitializationService::class, 'runtimeCanonicalContentResolver'))->setValue($initialization, $resolver);
    $this->assertSame('first', $initialization->instantiateOrReusePublishedDungeonIntoCampaign(1, $source));
    $this->assertSame('second', $initialization->instantiateOrReusePublishedDungeonIntoCampaign(1, $source));
  }

  public function testLoadsOnlyMatchingPublishedDistrictsOnce(): void {
    $db = $this->database();
    $this->source($db, 'existing', 'near', 'near');
    $this->source($db, 'new', 'near', 'near');
    $this->source($db, 'different-world', 'near', 'near', 'district', 0, 'other-world');
    $this->source($db, 'different-level', 'near', 'near', 'district', 1);
    $this->source($db, 'far', 'near', 'far');
    $this->source($db, 'not-district', 'near', 'near', 'dungeon');
    $db->insert('dc_campaign_maps')->fields([
      'campaign_id' => 1,
      'source_dungeon_id' => 'existing',
      'dungeon_id' => 'existing-instance',
      'dungeon_data' => $this->runtimeMapData('world', 0, 'near'),
      'world_id' => 'world',
    ])->execute();
    $initialization = $this->createMock(CampaignInitializationService::class);
    $initialization->expects($this->exactly(4))->method('instantiateOrReusePublishedDistrictIntoCampaign')
      ->willReturnCallback(function (int $campaign, array $source) use ($db): string {
        $this->assertTrue($db->inTransaction());
        $this->assertSame(1, $campaign);
        $id = $source['dungeon_id'];
        $this->assertContains($id, ['existing', 'new']);
        $this->assertSame(['kind' => 'published_dungeon', 'dungeon_id' => $id], $source);
        $existing = $db->select('dc_campaign_maps', 'd')->fields('d', ['dungeon_id'])
          ->condition('campaign_id', $campaign)->condition('source_dungeon_id', $id)->execute()->fetchField();
        if ($existing !== FALSE) {
          return $existing;
        }
        $db->insert('dc_campaign_maps')->fields([
          'campaign_id' => $campaign, 'source_dungeon_id' => $id, 'dungeon_id' => 'new-instance',
          'dungeon_data' => $this->runtimeMapData('world', 0, 'near'),
          'world_id' => 'world',
        ])->execute();
        return 'new-instance';
      });
    $loader = new NativeH3DistrictLoader($db, $initialization, $this->createMock(ConnectorDefinitionService::class));
    $loader->load(1, 'world', 0, 'near', ['near']);
    $loader->load(1, 'world', 0, 'near', ['near']);
    $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_maps}')->fetchField());
  }

  public function testFailedDistrictInstantiationRollsBackTheScopeLoad(): void {
    $db = $this->database();
    $this->source($db, 'first', 'near', 'near');
    $this->source($db, 'second', 'near', 'near');
    $initialization = $this->createMock(CampaignInitializationService::class);
    $initialization->method('instantiateOrReusePublishedDistrictIntoCampaign')
      ->willReturnCallback(function (int $campaign, array $source) use ($db): string {
        if ($source['dungeon_id'] === 'second') {
          throw new \RuntimeException('district initialization failed');
        }
        $db->insert('dc_campaign_maps')->fields([
          'campaign_id' => $campaign,
          'source_dungeon_id' => $source['dungeon_id'],
          'dungeon_id' => 'first-instance',
        ])->execute();
        return 'first-instance';
      });
    try {
      (new NativeH3DistrictLoader($db, $initialization, $this->createMock(ConnectorDefinitionService::class)))
        ->load(1, 'world', 0, 'near', ['near']);
      $this->fail('A failed district load must roll back earlier instances.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district initialization failed', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_maps}')->fetchField());
  }

  public function testDistrictWithoutCanonicalIdentityFailsExplicitly(): void {
    $db = $this->database();
    $this->source($db, 'missing-identity', 'near', 'near');
    $db->update('dungeoncrawler_content_dungeon_versions')->fields([
      'dungeon_payload' => json_encode([
        'kind' => 'district',
        'metadata' => ['map_context_id' => 'near'],
      ], JSON_THROW_ON_ERROR),
    ])->condition('version_id', 'missing-identity-version')->execute();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('invalid canonical H3 world, level, or map context identity');
    (new NativeH3DistrictLoader(
      $db,
      $this->createMock(CampaignInitializationService::class),
      $this->createMock(ConnectorDefinitionService::class),
    ))
      ->load(1, 'world', 0, 'near', ['near']);
  }

  public function testDistrictWithoutMapContextIsNotJoinedToAnAuthoredMap(): void {
    $db = $this->database();
    $this->source($db, 'ungrouped', NULL, 'near');
    $initialization = $this->createMock(CampaignInitializationService::class);
    $initialization->expects($this->never())->method('instantiateOrReusePublishedDistrictIntoCampaign');

    (new NativeH3DistrictLoader($db, $initialization, $this->createMock(ConnectorDefinitionService::class)))
      ->load(1, 'world', 0, 'near', ['near']);
  }

  /**
   * Scope loading does not reject a publication change after discovery.
   */
  public function testChangedPublicationDoesNotStopDistrictScopeLoad(): void {
    $db = $this->database();
    $this->source($db, 'first', 'near', 'near');
    $this->source($db, 'second', 'near', 'near');
    $initialization = $this->createMock(CampaignInitializationService::class);
    $initialization->expects($this->exactly(2))->method('instantiateOrReusePublishedDistrictIntoCampaign')
      ->willReturnCallback(function (int $campaign, array $source) use ($db): string {
        if ($source['dungeon_id'] === 'first') {
          $db->update('dungeoncrawler_content_dungeons')->fields(['published_version_id' => 'changed'])
            ->condition('dungeon_id', 'second')->execute();
        }
        return $source['dungeon_id'] . '-instance';
      });
    (new NativeH3DistrictLoader($db, $initialization, $this->createMock(ConnectorDefinitionService::class)))
      ->load(1, 'world', 0, 'near', ['near']);
  }

  private function database(): Connection {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $db->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, source_dungeon_id TEXT, dungeon_id TEXT, dungeon_data TEXT, world_id TEXT)');
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, source_room_id TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_connections} (connection_id TEXT, dungeon_id TEXT, to_dungeon_id TEXT, world_id TEXT, from_level_id INTEGER, to_level_id INTEGER, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT, direction TEXT, kind TEXT, default_state TEXT, description TEXT, travel_cost INTEGER, is_discovered_default INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT, published_version_id TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (version_id TEXT, dungeon_payload TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, h3_chunk_res11 TEXT, cell_role TEXT, h3_resolution INTEGER)');
    $db->insert('dc_campaigns')->fields(['id' => 1])->execute();
    return $db;
  }

  private function runtimeMapData(string $world, int $level, string $context): string {
    return json_encode([
      'hex_map' => [
        'metadata' => [
          'canonical_metadata' => [
            'world_id' => $world,
            'level_id' => $level,
            'map_context_id' => $context,
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);
  }

  private function source(
    Connection $db,
    string $id,
    ?string $context,
    string $chunk,
    string $kind = 'district',
    int $level_id = 0,
    string $world_id = 'world',
  ): void {
    $db->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => $id,
      'published_version_id' => $id . '-version',
    ])->execute();
    $metadata = [
      'world_id' => $world_id,
      'level_id' => $level_id,
    ];
    if ($context !== NULL) {
      $metadata['map_context_id'] = $context;
    }
    $db->insert('dungeoncrawler_content_dungeon_versions')->fields([
      'version_id' => $id . '-version',
      'dungeon_payload' => json_encode(['kind' => $kind, 'metadata' => $metadata], JSON_THROW_ON_ERROR),
    ])->execute();
    $db->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => $id, 'h3_chunk_res11' => $chunk, 'cell_role' => 'room_hex', 'h3_resolution' => 14,
    ])->execute();
  }

}
