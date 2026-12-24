<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Map;

use Drupal\Tests\UnitTestCase;

use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
#[Group('map_scene')]
class MapAssetCatalogTest extends UnitTestCase {

  use MapTestSupport;

  public function testKeyHelpersUseCanonicalPrefixes(): void {
    $this->assertSame('terrain:grass', \Drupal\dungeoncrawler_content\Service\Map\MapAssetCatalog::terrainKey('grass'));
    $this->assertSame('object:obstacle:column', \Drupal\dungeoncrawler_content\Service\Map\MapAssetCatalog::objectKey('obstacle', 'column'));
    $this->assertSame('token:actor:hero-1', \Drupal\dungeoncrawler_content\Service\Map\MapAssetCatalog::objectKey('actor', 'hero-1'));
    $this->assertSame('source_map:room:room-1', \Drupal\dungeoncrawler_content\Service\Map\MapAssetCatalog::sourceMapKey('room', 'room-1'));
    $this->assertSame('object:item:rope', \Drupal\dungeoncrawler_content\Service\Map\MapAssetCatalog::refKey('item:rope'));
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('map_asset_target_type_invalid:district');
    \Drupal\dungeoncrawler_content\Service\Map\MapAssetCatalog::sourceMapKey('district', 'd1');
  }

  public function testAvailableTerrainResolvesExactCanonicalRecord(): void {
    $catalog = $this->catalog($this, fn() => $this->availableRows());
    $record = $catalog->terrain('grass');

    $this->assertSame([
      'asset_key' => 'terrain:grass',
      'kind' => 'terrain',
      'variant' => 'original',
      'status' => 'available',
      'url' => 'public://map/asset.png',
      'missing_reason' => NULL,
      'source' => 'generated_image',
      'hash' => str_repeat('a', 64),
      'width' => 64,
      'height' => 48,
      'mime_type' => 'image/png',
    ], $record);
  }

  public function testMissingTerrainKeepsExplicitReason(): void {
    $catalog = $this->catalog($this, fn() => []);
    $record = $catalog->terrain('snow');

    $this->assertSame('missing', $record['status']);
    $this->assertSame('unset', $record['missing_reason']);
    $this->assertNull($record['url']);
    $this->assertSame('generated_image', $record['source']);
    $this->assertSame('terrain:snow', $record['asset_key']);
    $this->assertSame('original', $record['variant']);
  }

  public function testPermissionDeniedSkipsImageLookup(): void {
    $catalog = $this->catalog($this, function (): array {
      $this->fail('Image lookup must not run when permission is denied.');
    });
    $record = $catalog->terrain('grass', FALSE);

    $this->assertSame('missing', $record['status']);
    $this->assertSame('permission_denied', $record['missing_reason']);
    $this->assertSame('map_asset_catalog', $record['source']);
    $this->assertSame('original', $record['variant']);
  }

  public function testMissingDefinitionMapsToUnsetMissingRecord(): void {
    $catalog = $this->catalog($this, fn() => [], NULL, []);
    $record = $catalog->objectRef('obstacle:column');

    $this->assertSame('object:obstacle:column', $record['asset_key']);
    $this->assertSame('object', $record['kind']);
    $this->assertSame('missing', $record['status']);
    $this->assertSame('unset', $record['missing_reason']);
    $this->assertSame('original', $record['variant']);
  }

  public function testActorRefProducesTokenAsset(): void {
    $catalog = $this->catalog($this, fn() => $this->availableRows(), NULL, [], ['dc_campaign_characters' => 5]);
    $record = $catalog->objectRef('actor:hero-1');

    $this->assertSame('token:actor:hero-1', $record['asset_key']);
    $this->assertSame('token', $record['kind']);
    $this->assertSame('available', $record['status']);
  }

  public function testSourceMapAcceptsBareRoomId(): void {
    $catalog = $this->catalog($this, fn() => $this->availableRows());
    $record = $catalog->sourceMap('room-1');

    $this->assertSame('source_map:room:room-1', $record['asset_key']);
    $this->assertSame('source_map', $record['kind']);
    $this->assertSame('available', $record['status']);
    $this->assertSame('establishing', $record['variant']);
  }

  public function testResolveQueryDeduplicatesAndSortsByAssetKey(): void {
    $catalog = $this->catalog($this, fn() => $this->availableRows());
    $records = $catalog->resolveQuery([
      'terrain_types' => ['snow', 'grass', 'grass'],
      'object_refs' => ['actor:hero-1', 'obstacle:column'],
      'source_map' => 'room:room-1',
    ]);

    $this->assertSame([
      'object:obstacle:column',
      'source_map:room:room-1',
      'terrain:grass',
      'terrain:snow',
      'token:actor:hero-1',
    ], array_keys($records));
  }

  public function testInvalidObjectRefThrows(): void {
    $catalog = $this->catalog($this, fn() => []);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('map_asset_ref_invalid');
    $catalog->objectRef('not-a-ref');
  }

}
