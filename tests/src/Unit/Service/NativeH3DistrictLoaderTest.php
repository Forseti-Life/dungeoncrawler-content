<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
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
    $this->source($db, 'existing', 'world', 'near');
    $this->source($db, 'new', 'world', 'near');
    $this->source($db, 'different', 'other-world', 'near');
    $this->source($db, 'far', 'world', 'far');
    $this->source($db, 'not-district', 'world', 'near', 'dungeon');
    $db->insert('dc_campaign_dungeons')->fields([
      'campaign_id' => 1, 'source_dungeon_id' => 'existing', 'dungeon_id' => 'existing-instance',
    ])->execute();
    $initialization = $this->createMock(CampaignInitializationService::class);
    $initialization->expects($this->exactly(4))->method('instantiateOrReusePublishedDistrictIntoCampaign')
      ->willReturnCallback(function (int $campaign, array $source) use ($db): string {
        $this->assertTrue($db->inTransaction());
        $this->assertSame(1, $campaign);
        $id = $source['dungeon_id'];
        $this->assertContains($id, ['existing', 'new']);
        $this->assertSame(['kind' => 'published_dungeon', 'dungeon_id' => $id], $source);
        $existing = $db->select('dc_campaign_dungeons', 'd')->fields('d', ['dungeon_id'])
          ->condition('campaign_id', $campaign)->condition('source_dungeon_id', $id)->execute()->fetchField();
        if ($existing !== FALSE) {
          return $existing;
        }
        $db->insert('dc_campaign_dungeons')->fields([
          'campaign_id' => $campaign,
          'source_dungeon_id' => $id,
          'dungeon_id' => 'new-instance',
        ])->execute();
        return 'new-instance';
      });
    $loader = new NativeH3DistrictLoader($db, $initialization);
    $loader->load(1, 'world', ['near']);
    $loader->load(1, 'world', ['near']);
    $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_dungeons}')->fetchField());
  }

  public function testFailedDistrictInstantiationRollsBackTheScopeLoad(): void {
    $db = $this->database();
    $this->source($db, 'first', 'world', 'near');
    $this->source($db, 'second', 'world', 'near');
    $initialization = $this->createMock(CampaignInitializationService::class);
    $initialization->method('instantiateOrReusePublishedDistrictIntoCampaign')
      ->willReturnCallback(function (int $campaign, array $source) use ($db): string {
        if ($source['dungeon_id'] === 'second') {
          throw new \RuntimeException('district initialization failed');
        }
        $db->insert('dc_campaign_dungeons')->fields([
          'campaign_id' => $campaign,
          'source_dungeon_id' => $source['dungeon_id'],
          'dungeon_id' => 'first-instance',
        ])->execute();
        return 'first-instance';
      });
    try {
      (new NativeH3DistrictLoader($db, $initialization))->load(1, 'world', ['near']);
      $this->fail('A failed district load must roll back earlier instances.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district initialization failed', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_dungeons}')->fetchField());
  }

  /**
   * Reject a publication change between scope discovery and instantiation.
   */
  public function testChangedPublicationStopsDistrictScopeLoad(): void {
    $db = $this->database();
    $this->source($db, 'first', 'world', 'near');
    $this->source($db, 'second', 'world', 'near');
    $initialization = $this->createMock(CampaignInitializationService::class);
    $initialization->expects($this->once())->method('instantiateOrReusePublishedDistrictIntoCampaign')
      ->willReturnCallback(function () use ($db): string {
        $db->update('dungeoncrawler_content_dungeons')->fields(['published_version_id' => 'changed'])
          ->condition('dungeon_id', 'second')->execute();
        return 'first-instance';
      });
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('District second publication changed during scope loading.');
    (new NativeH3DistrictLoader($db, $initialization))->load(1, 'world', ['near']);
  }

  private function database(): Connection {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $db->query('CREATE TABLE {dc_campaign_dungeons} (campaign_id INTEGER, source_dungeon_id TEXT, dungeon_id TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT, published_version_id TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (version_id TEXT, dungeon_payload TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, h3_chunk_res11 TEXT, cell_role TEXT, h3_resolution INTEGER)');
    $db->insert('dc_campaigns')->fields(['id' => 1])->execute();
    return $db;
  }

  private function source(Connection $db, string $id, string $context, string $chunk, string $kind = 'district'): void {
    $db->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => $id,
      'published_version_id' => $id . '-version',
    ])->execute();
    $db->insert('dungeoncrawler_content_dungeon_versions')->fields([
      'version_id' => $id . '-version',
      'dungeon_payload' => json_encode(['kind' => $kind, 'metadata' => ['map_context_id' => $context]], JSON_THROW_ON_ERROR),
    ])->execute();
    $db->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => $id, 'h3_chunk_res11' => $chunk, 'cell_role' => 'room_hex', 'h3_resolution' => 14,
    ])->execute();
  }

}
