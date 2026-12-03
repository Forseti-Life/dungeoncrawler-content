<?php

namespace Drupal\dungeoncrawler_content\Service\ModuleConversion;

use Drupal\Core\File\FileSystemInterface;

/**
 * Read-only access to downloaded module archives in private storage.
 */
class ModuleArchiveExplorerService {
  private const TEXT_PREVIEW_DEFAULT_LIMIT = 262144;
  private const TEXT_PREVIEW_MAX_LIMIT = 1048576;
  private const MAX_STAGED_MODULE_BYTES = 536870912;
  private const CONTENT_PACK_TYPES = ['Adventure', 'JournalEntry', 'Scene', 'Item', 'RollTable'];

  public function __construct(
    private readonly FileSystemInterface $fileSystem,
    private readonly ModuleConversionArchiveInspectorService $inspector,
  ) {}

  private function root(): string {
    $path = $this->fileSystem->realpath('private://module-archives');
    if (!is_string($path) || !is_dir($path)) {
      throw new \RuntimeException('module_archive_repository_missing: private://module-archives');
    }
    return $path;
  }

  public function archivePath(string $name): string {
    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,199}\.zip$/D', $name)) {
      throw new \InvalidArgumentException('module_archive_name_invalid');
    }
    $root = $this->root();
    $path = $root . '/' . $name;
    if (is_link($path) || !is_file($path) || realpath($path) !== $path) {
      throw new \OutOfBoundsException('module_archive_not_found');
    }
    return $path;
  }

  /**
   * @return array<int,array{name:string,bytes:int,sha256:string}>
   */
  public function archives(): array {
    $names = [];
    foreach (new \DirectoryIterator($this->root()) as $file) {
      if ($file->isFile() && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,199}\.zip$/D', $file->getFilename())) {
        $names[] = $file->getFilename();
      }
    }
    natcasesort($names);
    $archives = [];
    foreach ($names as $name) {
      $path = $this->archivePath($name);
      $sha256 = hash_file('sha256', $path);
      $bytes = filesize($path);
      if (!is_string($sha256) || !is_int($bytes)) {
        throw new \RuntimeException('module_archive_metadata_unreadable: ' . $name);
      }
      $archives[] = ['name' => $name, 'bytes' => $bytes, 'sha256' => $sha256];
    }
    return $archives;
  }

  /**
   * List installed Foundry modules that contain content/adventure packs.
   *
   * Utility-only modules are intentionally excluded from import intake.
   *
   * @return array<int,array<string,mixed>>
   */
  public function installedContentModules(): array {
    $root = $this->installedModulesRoot();
    if ($root === NULL) {
      return [];
    }
    $modules = [];
    foreach (new \DirectoryIterator($root) as $directory) {
      if (!$directory->isDir() || $directory->isDot() || $directory->isLink()) {
        continue;
      }
      $manifest_path = $directory->getPathname() . '/module.json';
      if (!is_file($manifest_path)) {
        continue;
      }
      $manifest = json_decode((string) file_get_contents($manifest_path), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($manifest) || array_is_list($manifest)) {
        throw new \UnexpectedValueException('foundry_installed_module_manifest_invalid: ' . $directory->getFilename());
      }
      $pack_types = array_values(array_unique(array_map(
        static fn(mixed $pack): string => is_array($pack) ? trim((string) ($pack['type'] ?? '')) : '',
        array_filter((array) ($manifest['packs'] ?? []), 'is_array'),
      )));
      $pack_types = array_values(array_filter($pack_types));
      $content_types = array_values(array_intersect($pack_types, self::CONTENT_PACK_TYPES));
      if ($content_types === []) {
        continue;
      }
      $id = trim((string) ($manifest['id'] ?? $manifest['name'] ?? $directory->getFilename()));
      if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/D', $id)) {
        throw new \UnexpectedValueException('foundry_installed_module_id_invalid: ' . $directory->getFilename());
      }
      $modules[] = [
        'module_id' => $id,
        'title' => trim((string) ($manifest['title'] ?? $id)),
        'version' => trim((string) ($manifest['version'] ?? '')),
        'description' => trim(strip_tags((string) ($manifest['description'] ?? ''))),
        'pack_types' => $content_types,
        'pack_count' => count((array) ($manifest['packs'] ?? [])),
        'directory' => $directory->getFilename(),
        'source' => 'foundry_installed',
      ];
    }
    usort($modules, static fn(array $left, array $right): int => strnatcasecmp((string) $left['title'], (string) $right['title']));
    return $modules;
  }

  /**
   * Stage one installed content/adventure module as an immutable ZIP intake.
   *
   * @return array<string,mixed>
   */
  public function stageInstalledContentModule(string $module_id): array {
    $selected = array_values(array_filter(
      $this->installedContentModules(),
      static fn(array $module): bool => (string) ($module['module_id'] ?? '') === $module_id,
    ));
    if ($selected === []) {
      throw new \OutOfBoundsException('foundry_installed_content_module_not_found');
    }
    $root = $this->installedModulesRoot();
    $module = $selected[0];
    $source = $root . '/' . $module['directory'];
    $real_source = realpath($source);
    if ($real_source === FALSE || !str_starts_with($real_source . '/', $root . '/')) {
      throw new \OutOfBoundsException('foundry_installed_content_module_path_invalid');
    }
    $archive_name = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($module['module_id'] . '-' . $module['version'])) . '.zip';
    $archive_path = $this->root() . '/' . $archive_name;
    if (is_file($archive_path)) {
      return $this->archiveMetadata($archive_name);
    }

    $files = [];
    $total_bytes = 0;
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($real_source, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::LEAVES_ONLY,
    );
    foreach ($iterator as $file) {
      if ($file->isLink() || !$file->isFile()) {
        throw new \UnexpectedValueException('foundry_installed_content_module_link_unsupported: ' . $file->getPathname());
      }
      $bytes = $file->getSize();
      $total_bytes += is_int($bytes) ? $bytes : 0;
      if ($total_bytes > self::MAX_STAGED_MODULE_BYTES) {
        throw new \OverflowException('foundry_installed_content_module_too_large: ' . $module_id);
      }
      $relative = substr($file->getPathname(), strlen($real_source) + 1);
      $files[] = [$file->getPathname(), (string) $module['module_id'] . '/' . str_replace('\\', '/', $relative)];
    }
    $temporary = $archive_path . '.tmp';
    $zip = new \ZipArchive();
    if ($zip->open($temporary, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== TRUE) {
      throw new \RuntimeException('foundry_installed_content_module_zip_open_failed');
    }
    $zip_open = TRUE;
    try {
      foreach ($files as [$path, $entry]) {
        if (!$zip->addFile($path, $entry)) {
          throw new \RuntimeException('foundry_installed_content_module_zip_add_failed: ' . $entry);
        }
      }
      $closed = $zip->close();
      $zip_open = FALSE;
      if (!$closed) {
        throw new \RuntimeException('foundry_installed_content_module_zip_close_failed');
      }
      if (!rename($temporary, $archive_path)) {
        throw new \RuntimeException('foundry_installed_content_module_zip_move_failed');
      }
    }
    catch (\Throwable $exception) {
      if ($zip_open) {
        $zip->close();
      }
      if (is_file($temporary)) {
        unlink($temporary);
      }
      throw $exception;
    }
    return $this->archiveMetadata($archive_name);
  }

  /**
   * @return array<string,mixed>
   */
  private function archiveMetadata(string $name): array {
    $path = $this->archivePath($name);
    $sha256 = hash_file('sha256', $path);
    $bytes = filesize($path);
    if (!is_string($sha256) || !is_int($bytes)) {
      throw new \RuntimeException('module_archive_metadata_unreadable: ' . $name);
    }
    return [
      'name' => $name,
      'bytes' => $bytes,
      'sha256' => $sha256,
      'archive_path' => $path,
    ];
  }

  private function installedModulesRoot(): ?string {
    $candidate = getenv('FOUNDRY_DATA_MODULES_DIR');
    if (!is_string($candidate) || trim($candidate) === '') {
      $candidate = '/var/lib/foundryvtt/Data/Data/modules';
    }
    $root = realpath($candidate);
    return is_string($root) && is_dir($root) ? $root : NULL;
  }

  /**
   * @return array<int,array{name:string,size:int,comp_size:int,is_dir:bool,index:int}>
   */
  public function entries(string $name): array {
    $entries = $this->inspector->listArchiveEntries($this->archivePath($name));
    foreach ($entries as $index => &$entry) {
      $entry['index'] = $index;
    }
    unset($entry);
    return $entries;
  }

  /**
   * @return array{bytes:string,mime:string,filename:string,inline:bool}
   */
  public function entry(string $name, int $index, bool $download = FALSE): array {
    [$entry, $filename, $kind, $mime] = $this->classifyEntry($name, $index);
    $bytes = $this->readEntryBytes($name, $entry);
    return ['bytes' => $bytes, 'mime' => $mime, 'filename' => $filename, 'inline' => $kind !== 'binary' && !$download];
  }

  /**
   * @return array{text:string,offset:int,limit:int,total_bytes:int,next_offset:int|null,truncated:bool,name:string}
   */
  public function entryTextPreview(string $name, int $index, int $offset = 0, int $limit = self::TEXT_PREVIEW_DEFAULT_LIMIT): array {
    if ($offset < 0) {
      throw new \InvalidArgumentException('module_archive_preview_offset_invalid');
    }
    if ($limit < 1 || $limit > self::TEXT_PREVIEW_MAX_LIMIT) {
      throw new \InvalidArgumentException('module_archive_preview_limit_invalid');
    }
    [$entry, , $kind] = $this->classifyEntry($name, $index);
    if ($kind !== 'text') {
      throw new \InvalidArgumentException('module_archive_entry_not_text');
    }
    if ($offset > $entry['size']) {
      throw new \OutOfBoundsException('module_archive_preview_offset_out_of_range');
    }
    $chunk = $this->readEntryRange($name, $entry, $offset, $limit + 1);
    $truncated = strlen($chunk) > $limit;
    if ($truncated) {
      $chunk = substr($chunk, 0, $limit);
    }
    if (!preg_match('//u', $chunk)) {
      throw new \RuntimeException('module_archive_text_invalid_utf8: ' . $entry['name']);
    }
    $length = strlen($chunk);
    return [
      'text' => $chunk,
      'offset' => $offset,
      'limit' => $limit,
      'total_bytes' => $entry['size'],
      'next_offset' => $truncated ? ($offset + $length) : NULL,
      'truncated' => $truncated,
      'name' => $entry['name'],
    ];
  }

  private function classifyEntry(string $name, int $index): array {
    $entries = $this->entries($name);
    if (!isset($entries[$index]) || $entries[$index]['is_dir']) {
      throw new \OutOfBoundsException('module_archive_entry_not_found');
    }
    $entry = $entries[$index];
    $filename = basename($entry['name']);
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $imageTypes = $this->imageMimeTypes();
    if (isset($imageTypes[$extension])) {
      $bytes = $this->readEntryBytes($name, $entry);
      if ((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) === $imageTypes[$extension]) {
        return [$entry, $filename, 'image', $imageTypes[$extension]];
      }
    }
    if ($this->isTextEntry($filename, $extension)) {
      return [$entry, $filename, 'text', 'text/plain; charset=utf-8'];
    }
    return [$entry, $filename, 'binary', 'application/octet-stream'];
  }

  /**
   * @param array{name:string,size:int,comp_size:int,is_dir:bool,index:int} $entry
   */
  private function readEntryBytes(string $archiveName, array $entry): string {
    $zip = new \ZipArchive();
    if ($zip->open($this->archivePath($archiveName), \ZipArchive::RDONLY) !== TRUE) {
      throw new \RuntimeException('module_archive_open_failed');
    }
    try {
      $bytes = $zip->getFromIndex($entry['index']);
    }
    finally {
      $zip->close();
    }
    if (!is_string($bytes) || strlen($bytes) !== $entry['size']) {
      throw new \RuntimeException('module_archive_entry_read_failed: ' . $entry['name']);
    }
    return $bytes;
  }

  /**
   * @param array{name:string,size:int,comp_size:int,is_dir:bool,index:int} $entry
   */
  private function readEntryRange(string $archiveName, array $entry, int $offset, int $length): string {
    if ($length < 0) {
      throw new \InvalidArgumentException('module_archive_preview_length_invalid');
    }
    $zip = new \ZipArchive();
    if ($zip->open($this->archivePath($archiveName), \ZipArchive::RDONLY) !== TRUE) {
      throw new \RuntimeException('module_archive_open_failed');
    }
    $stream = NULL;
    try {
      $stream = $zip->getStream($entry['name']);
      if (!is_resource($stream)) {
        throw new \RuntimeException('module_archive_entry_stream_failed: ' . $entry['name']);
      }
      $remainingSkip = $offset;
      while ($remainingSkip > 0 && !feof($stream)) {
        $chunk = fread($stream, min(8192, $remainingSkip));
        if (!is_string($chunk) || $chunk === '') {
          break;
        }
        $remainingSkip -= strlen($chunk);
      }
      if ($remainingSkip !== 0) {
        throw new \RuntimeException('module_archive_entry_seek_failed: ' . $entry['name']);
      }
      $remainingRead = $length;
      $bytes = '';
      while ($remainingRead > 0 && !feof($stream)) {
        $chunk = fread($stream, min(8192, $remainingRead));
        if (!is_string($chunk) || $chunk === '') {
          break;
        }
        $bytes .= $chunk;
        $remainingRead -= strlen($chunk);
      }
      return $bytes;
    }
    finally {
      if (is_resource($stream)) {
        fclose($stream);
      }
      $zip->close();
    }
  }

  private function imageMimeTypes(): array {
    return [
      'png' => 'image/png',
      'jpg' => 'image/jpeg',
      'jpeg' => 'image/jpeg',
      'gif' => 'image/gif',
      'webp' => 'image/webp',
    ];
  }

  private function isTextEntry(string $filename, string $extension): bool {
    return in_array($extension, ['json', 'jsonl', 'ndjson', 'txt', 'md', 'css', 'js', 'yaml', 'yml', 'html', 'xml', 'svg', 'csv', 'license'], TRUE)
      || in_array(strtoupper($filename), ['LICENSE', 'README', 'CHANGELOG'], TRUE);
  }

}
