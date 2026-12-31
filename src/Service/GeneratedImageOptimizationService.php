<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Optimizes generated image binaries for web delivery.
 */
class GeneratedImageOptimizationService {

  /**
   * Maximum output dimension in pixels (longest edge).
   */
  private const MAX_DIMENSION = 1024;

  /**
   * WebP quality for generated output.
   */
  private const WEBP_QUALITY = 82;

  /**
   * Optimizes a data URI image for storage.
   *
   * @return array<string, mixed>
   *   Optimization result.
   */
  public function optimizeDataUri(string $image_data_uri): array {
    if (!extension_loaded('gd')) {
      return ['ok' => FALSE, 'reason' => 'gd_extension_missing'];
    }
    if (!function_exists('imagecreatefromstring')) {
      return ['ok' => FALSE, 'reason' => 'gd_imagecreatefromstring_missing'];
    }
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagecopyresampled')) {
      return ['ok' => FALSE, 'reason' => 'gd_resize_support_missing'];
    }
    if (!function_exists('imagewebp')) {
      return ['ok' => FALSE, 'reason' => 'gd_webp_support_missing'];
    }

    $matches = [];
    if (!preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,(.+)$/s', $image_data_uri, $matches)) {
      return ['ok' => FALSE, 'reason' => 'invalid_data_uri'];
    }

    $binary = base64_decode($matches[2], TRUE);
    if (!is_string($binary) || $binary === '') {
      return ['ok' => FALSE, 'reason' => 'invalid_base64'];
    }

    $source = imagecreatefromstring($binary);
    if ($source === FALSE) {
      return ['ok' => FALSE, 'reason' => 'unsupported_image_binary'];
    }

    $source_width = imagesx($source);
    $source_height = imagesy($source);
    if ($source_width <= 0 || $source_height <= 0) {
      imagedestroy($source);
      return ['ok' => FALSE, 'reason' => 'invalid_dimensions'];
    }
    $source_has_alpha = $this->hasTransparency($source);

    $longest_edge = max($source_width, $source_height);
    $scale = $longest_edge > self::MAX_DIMENSION ? (self::MAX_DIMENSION / $longest_edge) : 1.0;
    $target_width = max(1, (int) round($source_width * $scale));
    $target_height = max(1, (int) round($source_height * $scale));

    $target = imagecreatetruecolor($target_width, $target_height);
    if ($target === FALSE) {
      imagedestroy($source);
      return ['ok' => FALSE, 'reason' => 'target_canvas_failed'];
    }

    imagealphablending($target, FALSE);
    imagesavealpha($target, TRUE);
    $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
    imagefilledrectangle($target, 0, 0, $target_width, $target_height, $transparent);

    $copied = imagecopyresampled(
      $target,
      $source,
      0,
      0,
      0,
      0,
      $target_width,
      $target_height,
      $source_width,
      $source_height
    );

    imagedestroy($source);

    if ($copied === FALSE) {
      imagedestroy($target);
      return ['ok' => FALSE, 'reason' => 'resample_failed'];
    }
    $checkerboard_removed = !$source_has_alpha && $this->removeCheckerboardBackground($target);

    ob_start();
    $encoded = imagewebp($target, NULL, self::WEBP_QUALITY);
    $optimized_binary = ob_get_clean();
    imagedestroy($target);

    if ($encoded !== TRUE || !is_string($optimized_binary) || $optimized_binary === '') {
      return ['ok' => FALSE, 'reason' => 'webp_encode_failed'];
    }

    $dimensions = getimagesizefromstring($optimized_binary);
    if (!is_array($dimensions) || !isset($dimensions[0], $dimensions[1])) {
      return ['ok' => FALSE, 'reason' => 'optimized_dimensions_missing'];
    }

    return [
      'ok' => TRUE,
      'binary' => $optimized_binary,
      'mime_type' => 'image/webp',
      'width' => (int) $dimensions[0],
      'height' => (int) $dimensions[1],
      'bytes' => strlen($optimized_binary),
      'sha256' => hash('sha256', $optimized_binary),
      'source_mime_type' => $matches[1],
      'source_width' => $source_width,
      'source_height' => $source_height,
      'resized' => ($target_width !== $source_width || $target_height !== $source_height),
      'checkerboard_background_removed' => $checkerboard_removed,
    ];
  }

  private function hasTransparency(\GdImage $image): bool {
    $width = imagesx($image);
    $height = imagesy($image);
    for ($y = 0; $y < $height; $y++) {
      for ($x = 0; $x < $width; $x++) {
        if ((imagecolorat($image, $x, $y) & 0x7F000000) !== 0) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  private function removeCheckerboardBackground(\GdImage $image): bool {
    $palette = $this->edgeCheckerboardPalette($image);
    if (count($palette) < 2) {
      return FALSE;
    }

    $width = imagesx($image);
    $height = imagesy($image);
    $pixel_count = $width * $height;
    $visited = str_repeat("\0", $pixel_count);
    $queue = new \SplQueue();
    $matches = static function (int $x, int $y) use ($image, $palette): bool {
      $pixel = imagecolorsforindex($image, imagecolorat($image, $x, $y));
      foreach ($palette as $color) {
        if (abs($pixel['red'] - $color[0]) <= 24
          && abs($pixel['green'] - $color[1]) <= 24
          && abs($pixel['blue'] - $color[2]) <= 24) {
          return TRUE;
        }
      }
      return FALSE;
    };
    $enqueue = static function (int $x, int $y) use ($width, $height, &$visited, $queue, $matches): void {
      if ($x < 0 || $y < 0 || $x >= $width || $y >= $height) {
        return;
      }
      $offset = $y * $width + $x;
      if ($visited[$offset] !== "\0" || !$matches($x, $y)) {
        return;
      }
      $visited[$offset] = "\1";
      $queue->enqueue($offset);
    };

    for ($x = 0; $x < $width; $x++) {
      $enqueue($x, 0);
      $enqueue($x, $height - 1);
    }
    for ($y = 1; $y < $height - 1; $y++) {
      $enqueue(0, $y);
      $enqueue($width - 1, $y);
    }
    if ($queue->isEmpty()) {
      return FALSE;
    }

    $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
    $removed = 0;
    while (!$queue->isEmpty()) {
      $offset = (int) $queue->dequeue();
      $x = $offset % $width;
      $y = intdiv($offset, $width);
      imagesetpixel($image, $x, $y, $transparent);
      $removed++;
      $enqueue($x - 1, $y);
      $enqueue($x + 1, $y);
      $enqueue($x, $y - 1);
      $enqueue($x, $y + 1);
    }
    return $removed > 0;
  }

  /**
   * @return list<array{0:int,1:int,2:int}>
   */
  private function edgeCheckerboardPalette(\GdImage $image): array {
    $width = imagesx($image);
    $height = imagesy($image);
    $bins = [];
    $sample = static function (int $x, int $y) use ($image, &$bins): void {
      $pixel = imagecolorsforindex($image, imagecolorat($image, $x, $y));
      $red = (int) $pixel['red'];
      $green = (int) $pixel['green'];
      $blue = (int) $pixel['blue'];
      if (min($red, $green, $blue) < 170 || max($red, $green, $blue) - min($red, $green, $blue) > 24) {
        return;
      }
      $key = sprintf(
        '%03d:%03d:%03d',
        intdiv($red, 12) * 12,
        intdiv($green, 12) * 12,
        intdiv($blue, 12) * 12,
      );
      if (!isset($bins[$key])) {
        $bins[$key] = [0, $red, $green, $blue];
      }
      $bins[$key][0]++;
    };
    $edgeStep = max(1, intdiv(min($width, $height), 128));
    for ($x = 0; $x < $width; $x += $edgeStep) {
      $sample($x, 0);
      $sample($x, $height - 1);
    }
    for ($y = $edgeStep; $y < $height - 1; $y += $edgeStep) {
      $sample(0, $y);
      $sample($width - 1, $y);
    }
    uasort($bins, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
    $top = array_values(array_slice($bins, 0, 2));
    if (count($top) < 2 || $top[1][0] < max(2, (int) round($top[0][0] * 0.15))) {
      return [];
    }
    $delta = max(
      abs($top[0][1] - $top[1][1]),
      abs($top[0][2] - $top[1][2]),
      abs($top[0][3] - $top[1][3]),
    );
    if ($delta < 8) {
      return [];
    }
    return [array_slice($top[0], 1, 3), array_slice($top[1], 1, 3)];
  }

}
