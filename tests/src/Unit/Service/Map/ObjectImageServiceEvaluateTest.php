<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Map;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
#[Group('map_scene')]
class ObjectImageServiceEvaluateTest extends UnitTestCase {

  use MapTestSupport;

  public function testAvailableImageReportsMetadataAndHash(): void {
    $service = $this->objectImageService($this, fn() => $this->availableRows());

    $result = $service->evaluate('terrain', 'grass');

    $this->assertSame('available', $result['status']);
    $this->assertNull($result['missing_reason']);
    $this->assertSame('public://map/asset.png', $result['url']);
    $this->assertSame(64, $result['width']);
    $this->assertSame(48, $result['height']);
    $this->assertSame('image/png', $result['mime_type']);
    $this->assertSame(str_repeat('a', 64), $result['hash']);
    $this->assertSame('dungeoncrawler_content_terrain_images', $result['table_name']);
    $this->assertSame('grass', $result['object_id']);
    $this->assertSame('tile', $result['slot']);
    $this->assertSame('original', $result['variant']);
    $this->assertSame('uuid-9', $result['image_uuid']);
    $this->assertSame(2, $result['version_number']);
  }

  public function testNoRowsIsUnset(): void {
    $service = $this->objectImageService($this, fn() => []);

    $result = $service->evaluate('terrain', 'grass');

    $this->assertSame('missing', $result['status']);
    $this->assertSame('unset', $result['missing_reason']);
    $this->assertSame('no_generated_image_rows', $result['detail']);
    $this->assertNull($result['image_uuid']);
    $this->assertNull($result['version_number']);
  }

  public function testUnresolvedUrlIsFileMissing(): void {
    $service = $this->objectImageService(
      $this,
      fn() => $this->availableRows(),
      static fn(array $row): ?string => NULL,
    );

    $result = $service->evaluate('terrain', 'grass');

    $this->assertSame('missing', $result['status']);
    $this->assertSame('file_missing', $result['missing_reason']);
    $this->assertSame('image_url_unresolved', $result['detail']);
    $this->assertSame('uuid-9', $result['image_uuid']);
  }

  public function testTemporaryStreamUriIsUnsupportedType(): void {
    $rows = $this->availableRows();
    $rows[0]['file_uri'] = 'temporary://map/asset.png';
    $service = $this->objectImageService(
      $this,
      fn() => $rows,
      static fn(array $row): ?string => NULL,
    );

    $result = $service->evaluate('terrain', 'grass');

    $this->assertSame('missing', $result['status']);
    $this->assertSame('unsupported_type', $result['missing_reason']);
    $this->assertSame('temporary_stream_uri', $result['detail']);
  }

  public function testIncompleteMetadataIsLoadFailed(): void {
    $rows = $this->availableRows();
    unset($rows[0]['mime_type']);
    $service = $this->objectImageService($this, fn() => $rows);

    $result = $service->evaluate('terrain', 'grass');

    $this->assertSame('missing', $result['status']);
    $this->assertSame('load_failed', $result['missing_reason']);
    $this->assertSame('image_metadata_incomplete', $result['detail']);
    $this->assertNull($result['url']);
  }

  public function testMalformedSha256FailsLoudly(): void {
    $rows = $this->availableRows();
    $rows[0]['sha256'] = 'not-a-hash';
    $service = $this->objectImageService($this, fn() => $rows);

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('object_image_hash_invalid: dungeoncrawler_content_terrain_images/grass image uuid-9 has malformed sha256');
    $service->evaluate('terrain', 'grass');
  }

  public function testHashMayBeAbsent(): void {
    $rows = $this->availableRows();
    unset($rows[0]['sha256']);
    $service = $this->objectImageService($this, fn() => $rows);

    $result = $service->evaluate('terrain', 'grass');

    $this->assertSame('available', $result['status']);
    $this->assertNull($result['hash']);
  }

}
