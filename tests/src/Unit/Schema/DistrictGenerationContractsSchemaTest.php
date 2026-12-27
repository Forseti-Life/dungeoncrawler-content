<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Schema;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Validates the DG-002 district generation contract schemas.
 */
#[Group('dungeoncrawler_content')]
final class DistrictGenerationContractsSchemaTest extends TestCase {

  private const SCHEMA_DIR = __DIR__ . '/../../../../config/schemas';

  private const CONTRACTS = [
    'district_profile.schema.json' => 'District profile',
    'geographic_region.schema.json' => 'Geographic region metadata',
    'district_generation_receipt.schema.json' => 'District generation receipt',
  ];

  public function testContractsDeclareHouseStyle(): void {
    foreach (self::CONTRACTS as $file => $label) {
      $schema = $this->loadSchema($file);
      $this->assertSame('http://json-schema.org/draft-07/schema#', $schema['$schema'] ?? NULL, $label);
      $this->assertSame('https://dungeoncrawler.forseti.life/schemas/' . $file, $schema['$id'] ?? NULL, $label);
      $this->assertIsString($schema['title'] ?? NULL, $label);
      $this->assertNotSame('', trim($schema['title']), $label);
      $this->assertSame('object', $schema['type'] ?? NULL, $label);
      $this->assertFalse($schema['additionalProperties'] ?? NULL, $label);
    }
  }

  public function testContractsReuseCanonicalAggregateMetadataShape(): void {
    $canonical = $this->loadSchema('canonical_dungeon_aggregate.schema.json');
    $canonicalMetadata = $canonical['properties']['metadata'] ?? NULL;
    $this->assertIsArray($canonicalMetadata);
    $this->assertSame(['tags', 'provenance', 'catalog_version'], $canonicalMetadata['required']);

    foreach (self::CONTRACTS as $file => $label) {
      $schema = $this->loadSchema($file);
      $metadata = $schema['definitions']['metadata'] ?? NULL;
      $this->assertIsArray($metadata, $label);
      $this->assertSame($canonicalMetadata['type'], $metadata['type'], $label);
      $this->assertSame($canonicalMetadata['additionalProperties'], $metadata['additionalProperties'], $label);
      $this->assertSame($canonicalMetadata['required'], $metadata['required'], $label);
      $this->assertSame($canonicalMetadata['properties'], $metadata['properties'], $label);
    }
  }

  public function testValidContractFixturesValidate(): void {
    $fixtures = [
      'district_profile.schema.json' => $this->profileFixture(),
      'geographic_region.schema.json' => $this->regionFixture(),
      'district_generation_receipt.schema.json' => $this->receiptFixture(),
    ];

    foreach ($fixtures as $file => $fixture) {
      $schema = $this->loadSchema($file);
      $this->assertSame([], $this->schemaErrors($schema, $schema, $fixture), $file);
    }
  }

  public function testInvalidContractFixturesAreRejected(): void {
    $profile = $this->profileFixture();
    $invalidProfileId = $profile;
    $invalidProfileId['profile_id'] = 'unknown';
    $cityWrongAlgorithm = $profile;
    $cityWrongAlgorithm['layout_algorithm'] = 'minimum_hex_gap_v2';
    $nonCityAlias = $profile;
    $nonCityAlias['profile_id'] = 'forest';
    $nonCityAlias['canonical_theme'] = 'forest';
    $nonCityAlias['dungeon_type'] = 'generic';
    $nonCityAlias['layout_algorithm'] = 'minimum_hex_gap_v2';
    $nonCityAlias['aliases'] = ['urban'];
    $invalidMetadata = $profile;
    $invalidMetadata['metadata']['catalog_version'] = 'not-a-sha256';

    $region = $this->regionFixture();
    $wrongResolutionH8 = $region;
    $wrongResolutionH8['h3_index_h8'] = '8a2a13b322a7fff';
    $missingRegionMetadata = $region;
    unset($missingRegionMetadata['metadata']);

    $receipt = $this->receiptFixture();
    $missingSeedDomains = $receipt;
    unset($missingSeedDomains['seed_domains']);
    $badH10 = $receipt;
    $badH10['h3_r10'] = '8a2a13b322a7ff';
    $readyWithBlockers = $receipt;
    $readyWithBlockers['readiness']['blockers'] = ['missing_elevation'];
    $unknownField = $receipt;
    $unknownField['unexpected'] = TRUE;
    $missingMetadataKey = $receipt;
    unset($missingMetadataKey['metadata']['tags']);

    $cases = [
      'invalid profile id' => ['district_profile.schema.json', $invalidProfileId],
      'city with gap algorithm' => ['district_profile.schema.json', $cityWrongAlgorithm],
      'non-city aliases' => ['district_profile.schema.json', $nonCityAlias],
      'invalid metadata catalog version' => ['district_profile.schema.json', $invalidMetadata],
      'region H8 with wrong resolution' => ['geographic_region.schema.json', $wrongResolutionH8],
      'region missing metadata' => ['geographic_region.schema.json', $missingRegionMetadata],
      'receipt missing seed domains' => ['district_generation_receipt.schema.json', $missingSeedDomains],
      'receipt invalid H10' => ['district_generation_receipt.schema.json', $badH10],
      'ready receipt with blockers' => ['district_generation_receipt.schema.json', $readyWithBlockers],
      'receipt unknown top-level field' => ['district_generation_receipt.schema.json', $unknownField],
      'receipt metadata missing tags' => ['district_generation_receipt.schema.json', $missingMetadataKey],
    ];

    foreach ($cases as $name => [$file, $fixture]) {
      $schema = $this->loadSchema($file);
      $this->assertNotEmpty($this->schemaErrors($schema, $schema, $fixture), $name);
    }
  }

  private function loadSchema(string $file): array {
    $path = self::SCHEMA_DIR . '/' . $file;
    $this->assertFileExists($path);
    $decoded = json_decode((string) file_get_contents($path), TRUE);
    $this->assertIsArray($decoded, $file);
    return $decoded;
  }

  private function profileFixture(): array {
    return [
      'profile_id' => 'city',
      'canonical_theme' => 'city',
      'dungeon_type' => 'city',
      'layout_algorithm' => 'city_center_cluster_v1',
      'aliases' => ['urban', 'metropolis', 'settlement'],
      'terrain_options' => ['cobblestone', 'flagstone'],
      'metadata' => $this->metadataFixture(),
    ];
  }

  private function regionFixture(): array {
    return [
      'h3_index_h8' => '8833e1d1e5fffff',
      'source_dataset' => 'koppen_fallback',
      'source_resolution' => '0.008333',
      'source_priority' => 100,
      'region_code' => 'Dfb',
      'region_name' => 'Warm-summer humid continental',
      'biome_name' => 'temperate',
      'realm_name' => 'Forseti',
      'environment_type' => 'temperate_forest',
      'color_rgb' => '#3a7d44',
      'metadata' => $this->metadataFixture(),
    ];
  }

  private function receiptFixture(): array {
    return [
      'schema_version' => 'district-generation-receipt-v1',
      'receipt_id' => 'receipt-0001',
      'generated_at' => '2026-02-10T12:00:00Z',
      'district_id' => 'district-0001',
      'campaign_id' => 'campaign-0001',
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'forest',
      'h3_r8' => '8833e1d1e5fffff',
      'h3_r10' => '8a2a13b322a7fff',
      'seed_domains' => [
        'district' => str_repeat('1', 64),
        'layout' => str_repeat('2', 64),
        'terrain' => str_repeat('3', 64),
        'elevation' => str_repeat('4', 64),
        'population' => str_repeat('5', 64),
      ],
      'source_versions' => [
        'catalog' => '2026.02.1',
        'koppen' => 'v1',
        'elevation' => 'usgs-3dep-2026.1',
      ],
      'elevation_state' => [
        'status' => 'ready',
        'source_dataset' => 'usgs_3dep',
        'source_version' => '2026.1',
        'resolution_meters' => 30,
        'vertical_datum' => 'NAVD88',
        'baseline_meters' => 412.5,
        'prefilled_cells' => 2401,
        'total_cells' => 2401,
        'confidence' => 0.95,
      ],
      'child_artifacts' => [[
        'artifact_id' => 'dungeon-0001',
        'artifact_type' => 'canonical_dungeon',
        'artifact_version' => '0.0.1-runtime.260210.abcdef',
        'status' => 'ready',
        'checksum' => str_repeat('b', 64),
      ]],
      'validation' => [
        'status' => 'passed',
        'valid' => TRUE,
        'errors' => [],
        'warnings' => [],
        'validator_version' => 'schema-v1',
        'checked_at' => '2026-02-10T12:00:01Z',
      ],
      'readiness' => [
        'status' => 'ready',
        'ready' => TRUE,
        'blockers' => [],
        'completed_at' => '2026-02-10T12:00:02Z',
      ],
      'metadata' => $this->metadataFixture(),
    ];
  }

  private function metadataFixture(): array {
    return [
      'tags' => ['dg-002', 'fixture'],
      'provenance' => ['source' => 'unit-test'],
      'catalog_version' => str_repeat('a', 64),
      'map_context_id' => 'map-context-1',
      'world_id' => 'Forseti',
      'level_id' => 0,
      'ceiling_height_ft' => 12,
      'h3_origin' => [
        'latitude' => 64.1466,
        'longitude' => -21.9426,
      ],
    ];
  }

  /**
   * Evaluates the draft-07 subset used by these contracts.
   *
   * @return list<string>
   *   Validation errors; empty when the value conforms.
   */
  private function schemaErrors(array $root, array $schema, mixed $value, string $path = '$', int $depth = 0): array {
    if ($depth > 32) {
      return [$path . ': schema nesting limit exceeded'];
    }
    if (isset($schema['$ref'])) {
      $ref = (string) $schema['$ref'];
      if (!str_starts_with($ref, '#/definitions/')) {
        return [$path . ': unsupported reference ' . $ref];
      }
      $name = substr($ref, strlen('#/definitions/'));
      $definition = $root['definitions'][$name] ?? NULL;
      if (!is_array($definition)) {
        return [$path . ': missing definition ' . $name];
      }
      return $this->schemaErrors($root, $definition, $value, $path, $depth + 1);
    }

    $errors = [];
    if (isset($schema['type']) && !$this->matchesType($value, $schema['type'])) {
      return [$path . ': expected type ' . implode('|', (array) $schema['type'])];
    }
    if (array_key_exists('const', $schema) && $value !== $schema['const']) {
      $errors[] = $path . ': const mismatch';
    }
    if (isset($schema['enum']) && !in_array($value, $schema['enum'], TRUE)) {
      $errors[] = $path . ': value not in enum';
    }
    if (isset($schema['pattern']) && is_string($value)) {
      $pattern = '~' . str_replace('~', '\\~', (string) $schema['pattern']) . '~';
      if (preg_match($pattern, $value) !== 1) {
        $errors[] = $path . ': pattern mismatch';
      }
    }
    if (is_string($value)) {
      $length = mb_strlen($value);
      if (isset($schema['minLength']) && $length < $schema['minLength']) {
        $errors[] = $path . ': shorter than minLength';
      }
      if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
        $errors[] = $path . ': longer than maxLength';
      }
    }
    if (is_int($value) || is_float($value)) {
      if (isset($schema['minimum']) && $value < $schema['minimum']) {
        $errors[] = $path . ': below minimum';
      }
      if (isset($schema['maximum']) && $value > $schema['maximum']) {
        $errors[] = $path . ': above maximum';
      }
    }
    if (is_array($value) && array_is_list($value)) {
      if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
        $errors[] = $path . ': fewer than minItems';
      }
      if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
        $errors[] = $path . ': more than maxItems';
      }
      if (!empty($schema['uniqueItems'])) {
        $seen = [];
        foreach ($value as $item) {
          $key = serialize($item);
          if (isset($seen[$key])) {
            $errors[] = $path . ': duplicate items';
            break;
          }
          $seen[$key] = TRUE;
        }
      }
      if (isset($schema['items']) && is_array($schema['items'])) {
        foreach ($value as $index => $item) {
          $errors = array_merge(
            $errors,
            $this->schemaErrors($root, $schema['items'], $item, $path . '[' . $index . ']', $depth + 1)
          );
        }
      }
    }
    if (is_array($value) && ($value === [] || !array_is_list($value))) {
      if (isset($schema['minProperties']) && count($value) < $schema['minProperties']) {
        $errors[] = $path . ': fewer than minProperties';
      }
      foreach ($schema['required'] ?? [] as $required) {
        if (!array_key_exists($required, $value)) {
          $errors[] = $path . ': missing required property ' . $required;
        }
      }
      $properties = $schema['properties'] ?? [];
      foreach ($value as $key => $item) {
        if (isset($properties[$key]) && is_array($properties[$key])) {
          $errors = array_merge(
            $errors,
            $this->schemaErrors($root, $properties[$key], $item, $path . '.' . $key, $depth + 1)
          );
        }
        elseif (array_key_exists('additionalProperties', $schema)) {
          $additional = $schema['additionalProperties'];
          if ($additional === FALSE) {
            $errors[] = $path . ': unexpected property ' . $key;
          }
          elseif (is_array($additional)) {
            $errors = array_merge(
              $errors,
              $this->schemaErrors($root, $additional, $item, $path . '.' . $key, $depth + 1)
            );
          }
        }
      }
    }
    foreach ($schema['allOf'] ?? [] as $subschema) {
      $errors = array_merge($errors, $this->schemaErrors($root, $subschema, $value, $path, $depth + 1));
    }
    if (isset($schema['not']) && is_array($schema['not'])) {
      if ($this->schemaErrors($root, $schema['not'], $value, $path, $depth + 1) === []) {
        $errors[] = $path . ': matched forbidden schema';
      }
    }
    if (isset($schema['if']) && is_array($schema['if'])) {
      if ($this->schemaErrors($root, $schema['if'], $value, $path, $depth + 1) === []) {
        if (isset($schema['then']) && is_array($schema['then'])) {
          $errors = array_merge($errors, $this->schemaErrors($root, $schema['then'], $value, $path, $depth + 1));
        }
      }
      elseif (isset($schema['else']) && is_array($schema['else'])) {
        $errors = array_merge($errors, $this->schemaErrors($root, $schema['else'], $value, $path, $depth + 1));
      }
    }
    return $errors;
  }

  private function matchesType(mixed $value, string|array $types): bool {
    foreach ((array) $types as $type) {
      $matches = match ($type) {
        'string' => is_string($value),
        'integer' => is_int($value),
        'number' => is_int($value) || is_float($value),
        'boolean' => is_bool($value),
        'array' => is_array($value) && array_is_list($value),
        'object' => is_array($value) && ($value === [] || !array_is_list($value)),
        'null' => $value === NULL,
        default => FALSE,
      };
      if ($matches) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
