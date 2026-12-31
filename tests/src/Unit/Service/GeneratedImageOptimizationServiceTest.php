<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\GeneratedImageOptimizationService;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\GeneratedImageOptimizationService
 * @group dungeoncrawler_content
 */
class GeneratedImageOptimizationServiceTest extends UnitTestCase {

  /**
   * @covers ::optimizeDataUri
   */
  public function testOptimizeDataUriResizesAndConvertsToWebp(): void {
    $service = new GeneratedImageOptimizationService();
    $source_binary = $this->buildPngBinary(1600, 800);
    $data_uri = 'data:image/png;base64,' . base64_encode($source_binary);

    $result = $service->optimizeDataUri($data_uri);

    $this->assertTrue($result['ok']);
    $this->assertSame('image/webp', $result['mime_type']);
    $this->assertSame(1024, $result['width']);
    $this->assertSame(512, $result['height']);
    $this->assertSame(strlen($result['binary']), $result['bytes']);
    $this->assertNotEmpty($result['sha256']);
    $this->assertTrue($result['resized']);
  }

  /**
   * @covers ::optimizeDataUri
   */
  public function testOptimizeDataUriRejectsInvalidDataUri(): void {
    $service = new GeneratedImageOptimizationService();

    $result = $service->optimizeDataUri('not-a-data-uri');

    $this->assertFalse($result['ok']);
    $this->assertSame('invalid_data_uri', $result['reason']);
  }

  public function testOptimizeDataUriRemovesEdgeConnectedCheckerboard(): void {
    $service = new GeneratedImageOptimizationService();
    $source_binary = $this->buildCheckerboardSpriteBinary();
    $data_uri = 'data:image/png;base64,' . base64_encode($source_binary);

    $result = $service->optimizeDataUri($data_uri);

    self::assertTrue($result['ok']);
    self::assertTrue($result['checkerboard_background_removed']);
    $optimized = imagecreatefromstring($result['binary']);
    self::assertInstanceOf(\GdImage::class, $optimized);
    self::assertGreaterThan(0, imagecolorsforindex($optimized, imagecolorat($optimized, 0, 0))['alpha']);
    self::assertSame(0, imagecolorsforindex($optimized, imagecolorat($optimized, 32, 32))['alpha']);
    imagedestroy($optimized);
  }

  public function testOptimizeDataUriPreservesTrueAlpha(): void {
    $service = new GeneratedImageOptimizationService();
    $image = imagecreatetruecolor(64, 64);
    imagealphablending($image, FALSE);
    imagesavealpha($image, TRUE);
    $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
    imagefill($image, 0, 0, $transparent);
    $opaque = imagecolorallocatealpha($image, 120, 80, 40, 0);
    imagefilledrectangle($image, 16, 16, 47, 47, $opaque);
    ob_start();
    imagepng($image);
    $binary = (string) ob_get_clean();
    imagedestroy($image);

    $result = $service->optimizeDataUri('data:image/png;base64,' . base64_encode($binary));

    self::assertTrue($result['ok']);
    self::assertFalse($result['checkerboard_background_removed']);
    $optimized = imagecreatefromstring($result['binary']);
    self::assertGreaterThan(0, imagecolorsforindex($optimized, imagecolorat($optimized, 0, 0))['alpha']);
    self::assertSame(0, imagecolorsforindex($optimized, imagecolorat($optimized, 32, 32))['alpha']);
    imagedestroy($optimized);
  }

  /**
   * Builds a PNG binary fixture.
   */
  private function buildPngBinary(int $width, int $height): string {
    $image = imagecreatetruecolor($width, $height);
    $background = imagecolorallocate($image, 24, 87, 196);
    imagefilledrectangle($image, 0, 0, $width, $height, $background);

    $line = imagecolorallocate($image, 255, 255, 255);
    imageline($image, 0, 0, $width - 1, $height - 1, $line);
    imageline($image, 0, $height - 1, $width - 1, 0, $line);

    ob_start();
    imagepng($image, NULL, 6);
    $binary = ob_get_clean();
    imagedestroy($image);

    return is_string($binary) ? $binary : '';
  }

  private function buildCheckerboardSpriteBinary(): string {
    $image = imagecreatetruecolor(64, 64);
    $light = imagecolorallocate($image, 239, 239, 239);
    $dark = imagecolorallocate($image, 207, 207, 207);
    for ($y = 0; $y < 64; $y += 8) {
      for ($x = 0; $x < 64; $x += 8) {
        imagefilledrectangle($image, $x, $y, $x + 7, $y + 7, (($x + $y) / 8) % 2 === 0 ? $light : $dark);
      }
    }
    $object = imagecolorallocate($image, 80, 120, 45);
    imagefilledellipse($image, 32, 32, 32, 32, $object);
    ob_start();
    imagepng($image, NULL, 6);
    $binary = (string) ob_get_clean();
    imagedestroy($image);
    return $binary;
  }

}
