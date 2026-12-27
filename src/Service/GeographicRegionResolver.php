<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Resolves read-only canonical geographic regions for H3 resolution 8 cells.
 *
 * Precedence is canonical geographic overlay, then ecoregion, then the
 * Köppen-Geiger climate lookup as a legacy fallback. Köppen rows remain the
 * source of `color_rgb` whenever available so thematic color stays stable.
 */
class GeographicRegionResolver {

  public const VIEW_CANONICAL = 'dungeoncrawler_content_geographic_region_h8_selected_v';
  public const VIEW_ECOREGION = 'dungeoncrawler_content_ecoregion_h8_selected_v';
  public const VIEW_KOPPEN = 'dungeoncrawler_content_koppen_h8_selected_v';

  /**
   * Fallback priority used only when the legacy Köppen lookup lacks one.
   */
  public const KOPPEN_FALLBACK_PRIORITY = 100;

  public function __construct(private ?Connection $database) {}

  /**
   * Loads and resolves all available H8 region rows.
   *
   * @return array<int, array<string, mixed>>
   *   Resolved region rows keyed by lowercase H3 resolution 8 index.
   */
  public function resolveH8Regions(): array {
    if (!$this->database instanceof Connection) {
      return [];
    }

    $canonical = $this->loadViewRows(self::VIEW_CANONICAL, [
      'h3_index_h8',
      'source_dataset',
      'source_resolution',
      'source_priority',
      'region_code',
      'region_name',
      'biome_name',
      'realm_name',
      'environment_type',
    ]);
    $ecoregion = $this->loadViewRows(self::VIEW_ECOREGION, [
      'h3_index_h8',
      'source_dataset',
      'source_priority',
      'region_code',
      'region_name',
      'biome_name',
      'realm_name',
      'environment_type',
    ]);
    $koppen = $this->loadViewRows(self::VIEW_KOPPEN, [
      'h3_index_h8',
      'source_dataset',
      'source_resolution',
      'climate_code',
      'climate_label',
      'climate_group',
      'color_rgb',
    ]);

    return $this->resolveRegionRows($canonical, $ecoregion, $koppen);
  }

  /**
   * Resolves region rows from already-loaded source rows.
   *
   * @param array<int, array<string, mixed>> $canonical_rows
   *   Canonical geographic overlay rows.
   * @param array<int, array<string, mixed>> $ecoregion_rows
   *   Ecoregion selected-view rows.
   * @param array<int, array<string, mixed>> $koppen_rows
   *   Köppen selected-view rows.
   *
   * @return array<int, array<string, mixed>>
   *   Resolved region rows keyed by lowercase H3 resolution 8 index.
   */
  public function resolveRegionRows(array $canonical_rows, array $ecoregion_rows, array $koppen_rows): array {
    $canonical = $this->indexCandidates($canonical_rows, 'canonical');
    $ecoregion = $this->indexCandidates($ecoregion_rows, 'ecoregion');
    $koppen = $this->indexCandidates($koppen_rows, 'koppen');

    $cells = array_unique(array_merge(
      array_keys($canonical),
      array_keys($ecoregion),
      array_keys($koppen),
    ));

    $resolved = [];
    foreach ($cells as $cell) {
      $koppen_row = $this->selectCandidate($koppen[$cell] ?? []);
      $base = $this->selectCandidate($canonical[$cell] ?? [])
        ?? $this->selectCandidate($ecoregion[$cell] ?? [])
        ?? $koppen_row;
      if ($base === NULL) {
        continue;
      }

      // Köppen color remains authoritative whenever the legacy lookup exists.
      if ($koppen_row !== NULL) {
        $base['color_rgb'] = $koppen_row['color_rgb'];
      }
      $base['h3_index_h8'] = $cell;
      $resolved[$cell] = $base;
    }

    ksort($resolved, SORT_STRING);
    return $resolved;
  }

  /**
   * Loads rows from a view, degrading to an empty list when absent.
   *
   * @param string $view
   *   View name.
   * @param array<int, string> $fields
   *   Fields to select.
   *
   * @return array<int, array<string, mixed>>
   *   Rows from the view.
   */
  private function loadViewRows(string $view, array $fields): array {
    try {
      return $this->database->select($view, 'r')
        ->fields('r', $fields)
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC)
        ?: [];
    }
    catch (\Throwable $exception) {
      $message = strtolower($exception->getMessage());
      if (str_contains($message, 'does not exist')
        || str_contains($message, 'no such table')
        || str_contains($message, 'unknown table')) {
        return [];
      }
      throw $exception;
    }
  }

  /**
   * Normalizes and groups candidate rows by their H8 cell.
   */
  private function indexCandidates(array $rows, string $kind): array {
    $indexed = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $cell = strtolower(trim((string) ($row['h3_index_h8'] ?? '')));
      if ($cell === '') {
        continue;
      }
      $candidate = match ($kind) {
        'canonical' => $this->normalizeCanonical($row),
        'ecoregion' => $this->normalizeEcoregion($row),
        'koppen' => $this->normalizeKoppen($row),
        default => NULL,
      };
      if ($candidate !== NULL) {
        $indexed[$cell][] = $candidate;
      }
    }
    return $indexed;
  }

  /**
   * Normalizes a canonical overlay row to the payload region shape.
   */
  private function normalizeCanonical(array $row): ?array {
    $code = trim((string) ($row['region_code'] ?? ''));
    if ($code === '') {
      return NULL;
    }
    $name = trim((string) ($row['region_name'] ?? ''));
    return [
      'source_dataset' => (string) ($row['source_dataset'] ?? ''),
      'source_resolution' => (string) ($row['source_resolution'] ?? ''),
      'source_priority' => $this->priority($row['source_priority'] ?? NULL, 0),
      'region_code' => $code,
      'region_name' => $name !== '' ? $name : $code,
      'biome_name' => (string) ($row['biome_name'] ?? ''),
      'realm_name' => (string) ($row['realm_name'] ?? ''),
      'environment_type' => $this->fieldOrFallback($row['environment_type'] ?? '', $name !== '' ? $name : $code),
      'color_rgb' => (string) ($row['color_rgb'] ?? ''),
    ];
  }

  /**
   * Normalizes an ecoregion selected-view row.
   */
  private function normalizeEcoregion(array $row): ?array {
    $code = trim((string) ($row['region_code'] ?? ''));
    if ($code === '') {
      return NULL;
    }
    $name = trim((string) ($row['region_name'] ?? ''));
    return [
      'source_dataset' => (string) ($row['source_dataset'] ?? ''),
      'source_resolution' => '',
      'source_priority' => $this->priority($row['source_priority'] ?? NULL, 0),
      'region_code' => $code,
      'region_name' => $name !== '' ? $name : $code,
      'biome_name' => (string) ($row['biome_name'] ?? ''),
      'realm_name' => (string) ($row['realm_name'] ?? ''),
      'environment_type' => $this->fieldOrFallback($row['environment_type'] ?? '', $name !== '' ? $name : $code),
      'color_rgb' => '',
    ];
  }

  /**
   * Normalizes a Köppen selected-view row to the payload region shape.
   */
  private function normalizeKoppen(array $row): ?array {
    $code = trim((string) ($row['climate_code'] ?? ''));
    if ($code === '') {
      return NULL;
    }
    $label = trim((string) ($row['climate_label'] ?? ''));
    $label = $label !== '' ? $label : $code;
    return [
      'source_dataset' => (string) ($row['source_dataset'] ?? ''),
      'source_resolution' => (string) ($row['source_resolution'] ?? ''),
      'source_priority' => self::KOPPEN_FALLBACK_PRIORITY,
      'region_code' => $code,
      'region_name' => $label,
      'biome_name' => (string) ($row['climate_group'] ?? ''),
      'realm_name' => '',
      'environment_type' => $label,
      'color_rgb' => (string) ($row['color_rgb'] ?? ''),
    ];
  }

  /**
   * Selects the highest-priority candidate deterministically.
   */
  private function selectCandidate(array $candidates): ?array {
    if ($candidates === []) {
      return NULL;
    }
    usort($candidates, static fn(array $a, array $b): int =>
      ($a['source_priority'] <=> $b['source_priority'])
      ?: strcmp($a['region_code'], $b['region_code'])
      ?: strcmp($a['source_dataset'], $b['source_dataset']));
    return $candidates[0];
  }

  private function priority(mixed $value, int $fallback): int {
    $priority = filter_var($value, FILTER_VALIDATE_INT);
    return $priority === FALSE ? $fallback : (int) $priority;
  }

  private function fieldOrFallback(mixed $value, string $fallback): string {
    $field = trim((string) $value);
    return $field !== '' ? $field : $fallback;
  }

}
