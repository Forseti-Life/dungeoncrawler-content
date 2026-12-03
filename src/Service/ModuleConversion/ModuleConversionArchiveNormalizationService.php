<?php

namespace Drupal\dungeoncrawler_content\Service\ModuleConversion;

/**
 * First-stage archive normalization for Foundry import media.
 *
 * All raster images are decoded and re-encoded through one deterministic
 * standard before module object inspection begins.
 */
final class ModuleConversionArchiveNormalizationService {

  public const PRESERVE_DIMENSIONS = TRUE;
  public const JPEG_QUALITY = 82;
  public const WEBP_QUALITY = 82;
  public const PNG_COMPRESSION = 9;

  public function __construct(
    private readonly ModuleConversionArchiveInspectorService $inspector,
  ) {}

  /**
   * Normalize every raster image in one archive and retain all other entries.
   *
   * @return array<string,mixed>
   */
  public function normalize(string $archive_path, string $expected_sha256 = ''): array {
    set_time_limit(300);
    $input = realpath($archive_path);
    if ($input === FALSE || !is_file($input) || strtolower(pathinfo($input, PATHINFO_EXTENSION)) !== 'zip') {
      throw new \InvalidArgumentException('module_conversion_normalization_archive_invalid');
    }
    $input_hash = hash_file('sha256', $input);
    if (!is_string($input_hash)) {
      throw new \RuntimeException('module_conversion_normalization_hash_failed');
    }
    $expected_sha256 = strtolower(trim($expected_sha256));
    if ($expected_sha256 !== '' && !hash_equals($expected_sha256, $input_hash)) {
      throw new \InvalidArgumentException('module_conversion_archive_hash_mismatch');
    }
    if (str_ends_with(pathinfo($input, PATHINFO_FILENAME), '-normalized')) {
      return [
        'schema_version' => 'module-image-normalization-v1',
        'already_normalized' => TRUE,
        'source_archive_path' => $input,
        'normalized_archive_path' => $input,
        'source_sha256' => $input_hash,
        'normalized_sha256' => $input_hash,
        'entries' => [],
        'counts' => ['images' => 0, 'changed' => 0, 'unchanged_non_images' => 0],
        'standard' => $this->standard(),
      ];
    }

    $output_path = dirname($input) . '/' . pathinfo($input, PATHINFO_FILENAME) . '-normalized.zip';
    $receipt_path = $output_path . '.json';
    if (is_file($output_path) && is_file($receipt_path)) {
      $receipt = json_decode((string) file_get_contents($receipt_path), TRUE);
      if (is_array($receipt) && ($receipt['source_sha256'] ?? NULL) === $input_hash) {
        $receipt['already_normalized'] = TRUE;
        return $receipt;
      }
    }

    $entries = $this->inspector->listArchiveEntries($input);
    $source_bytes = filesize($input);
    $work_root = sys_get_temp_dir() . '/dc-module-normalization-' . bin2hex(random_bytes(8));
    $input_directory = $work_root . '/archive';
    $temporary_output = $output_path . '.tmp';
    if (!mkdir($input_directory, 0770, TRUE) && !is_dir($input_directory)) {
      throw new \RuntimeException('module_conversion_normalization_workspace_failed');
    }

    $report_entries = [];
    $counts = ['images' => 0, 'changed' => 0, 'unchanged_non_images' => 0];
    $zip = new \ZipArchive();
    if ($zip->open($input, \ZipArchive::RDONLY) !== TRUE) {
      throw new \RuntimeException('module_conversion_normalization_archive_open_failed');
    }
    try {
      foreach ($entries as $index => $entry) {
        if ($entry['is_dir']) {
          continue;
        }
        $relative = (string) $entry['name'];
        $target = $input_directory . '/' . $relative;
        $directory = dirname($target);
        if (!is_dir($directory) && !mkdir($directory, 0770, TRUE) && !is_dir($directory)) {
          throw new \RuntimeException('module_conversion_normalization_directory_failed');
        }
        $bytes = $zip->getFromIndex($index);
        if (!is_string($bytes)) {
          throw new \RuntimeException('module_conversion_normalization_entry_read_failed: ' . $relative);
        }
        file_put_contents($target, $bytes);
        unset($bytes);
        if ($this->isRasterImage($relative)) {
          $counts['images']++;
          $report = $this->normalizeImage($target, $relative, (int) $entry['size']);
          $report_entries[] = $report;
          if ($report['changed']) {
            $counts['changed']++;
          }
        }
        else {
          $counts['unchanged_non_images']++;
        }
      }
    }
    finally {
      $zip->close();
    }

    $output = new \ZipArchive();
    if ($output->open($temporary_output, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== TRUE) {
      $this->removeTree($work_root);
      throw new \RuntimeException('module_conversion_normalization_output_open_failed');
    }
    $output_open = TRUE;
    try {
      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($input_directory, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::LEAVES_ONLY,
      );
      foreach ($iterator as $file) {
        if (!$file->isFile()) {
          continue;
        }
        $entry = substr($file->getPathname(), strlen($input_directory) + 1);
        if (!$output->addFile($file->getPathname(), str_replace('\\', '/', $entry))) {
          throw new \RuntimeException('module_conversion_normalization_output_add_failed: ' . $entry);
        }
      }
      $closed = $output->close();
      $output_open = FALSE;
      if (!$closed) {
        throw new \RuntimeException('module_conversion_normalization_output_close_failed');
      }
      if (!rename($temporary_output, $output_path)) {
        throw new \RuntimeException('module_conversion_normalization_output_move_failed');
      }
    }
    catch (\Throwable $exception) {
      if ($output_open) {
        $output->close();
      }
      if (is_file($temporary_output)) {
        unlink($temporary_output);
      }
      throw $exception;
    }
    finally {
      $this->removeTree($work_root);
    }

    $normalized_hash = hash_file('sha256', $output_path);
    $normalized_bytes = filesize($output_path);
    if (!is_string($normalized_hash) || !is_int($normalized_bytes) || !is_int($source_bytes)) {
      throw new \RuntimeException('module_conversion_normalization_output_invalid');
    }
    $result = [
      'schema_version' => 'module-image-normalization-v1',
      'already_normalized' => FALSE,
      'source_archive_path' => $input,
      'normalized_archive_path' => realpath($output_path),
      'source_sha256' => $input_hash,
      'normalized_sha256' => $normalized_hash,
      'source_bytes' => $source_bytes,
      'normalized_bytes' => $normalized_bytes,
      'entries' => $report_entries,
      'counts' => $counts,
      'standard' => $this->standard(),
    ];
    file_put_contents(
      $receipt_path,
      json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    );
    return $result;
  }

  /**
   * @return array<string,mixed>
   */
  private function normalizeImage(string $path, string $entry, int $source_bytes): array {
    $dimensions = getimagesize($path);
    if (!is_array($dimensions) || !is_int($dimensions[0] ?? NULL) || !is_int($dimensions[1] ?? NULL)) {
      throw new \UnexpectedValueException('module_conversion_image_dimensions_invalid: ' . $entry);
    }
    $source_width = $dimensions[0];
    $source_height = $dimensions[1];
    $mime = strtolower((string) ($dimensions['mime'] ?? ''));
    $target_width = $source_width;
    $target_height = $source_height;
    $image = match ($mime) {
      'image/png' => imagecreatefrompng($path),
      'image/jpeg' => imagecreatefromjpeg($path),
      'image/webp' => function_exists('imagecreatefromwebp') ? imagecreatefromwebp($path) : FALSE,
      'image/gif' => imagecreatefromgif($path),
      default => FALSE,
    };
    if (!$image instanceof \GdImage) {
      throw new \UnexpectedValueException('module_conversion_image_decode_unsupported: ' . $entry);
    }
    $target = $target_width === $source_width && $target_height === $source_height
      ? $image
      : imagecreatetruecolor($target_width, $target_height);
    if (!$target instanceof \GdImage) {
      imagedestroy($image);
      throw new \RuntimeException('module_conversion_image_canvas_failed: ' . $entry);
    }
    if ($target !== $image) {
      $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
      imagealphablending($target, FALSE);
      imagefill($target, 0, 0, $transparent);
      imagesavealpha($target, TRUE);
      if (!imagecopyresampled($target, $image, 0, 0, 0, 0, $target_width, $target_height, $source_width, $source_height)) {
        imagedestroy($target);
        imagedestroy($image);
        throw new \RuntimeException('module_conversion_image_resize_failed: ' . $entry);
      }
      imagedestroy($image);
    }
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $written = match ($extension) {
      'jpg', 'jpeg' => imagejpeg($target, $path, self::JPEG_QUALITY),
      'webp' => function_exists('imagewebp') && imagewebp($target, $path, self::WEBP_QUALITY),
      'gif' => imagegif($target, $path),
      'png' => (static function (\GdImage $target, string $path): bool {
        imagealphablending($target, FALSE);
        imagesavealpha($target, TRUE);
        return imagepng($target, $path, self::PNG_COMPRESSION);
      })($target, $path),
      default => FALSE,
    };
    imagedestroy($target);
    if (!$written) {
      throw new \RuntimeException('module_conversion_image_encode_failed: ' . $entry);
    }
    $normalized_bytes = filesize($path);
    if (!is_int($normalized_bytes)) {
      throw new \RuntimeException('module_conversion_image_size_failed: ' . $entry);
    }
    return [
      'entry' => $entry,
      'format' => $extension,
      'source_bytes' => $source_bytes,
      'normalized_bytes' => $normalized_bytes,
      'source_dimensions' => ['width' => $source_width, 'height' => $source_height],
      'normalized_dimensions' => ['width' => $target_width, 'height' => $target_height],
      'changed' => $source_bytes !== $normalized_bytes || $target_width !== $source_width || $target_height !== $source_height,
    ];
  }

  private function isRasterImage(string $entry): bool {
    return in_array(strtolower(pathinfo($entry, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'webp', 'gif'], TRUE);
  }

  /**
   * @return array<string,mixed>
   */
  private function standard(): array {
    return [
      'preserve_dimensions' => self::PRESERVE_DIMENSIONS,
      'jpeg_quality' => self::JPEG_QUALITY,
      'webp_quality' => self::WEBP_QUALITY,
      'png_compression' => self::PNG_COMPRESSION,
      'formats' => ['png', 'jpg', 'jpeg', 'webp', 'gif'],
    ];
  }

  private function removeTree(string $directory): void {
    if (!is_dir($directory)) {
      return;
    }
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
      if ($item->isDir()) {
        rmdir($item->getPathname());
      }
      else {
        unlink($item->getPathname());
      }
    }
    rmdir($directory);
  }
}
