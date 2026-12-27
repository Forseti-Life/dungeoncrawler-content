<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\RegionNamingService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
class RegionNamingServiceTest extends UnitTestCase {

  private const CELL = '882a000000003';

  public function testDeterministicNamingAndOverlayContract(): void {
    $service = new RegionNamingService();
    $cell = self::CELL;
    $seed = 42;

    $name = $service->nameForCell($cell, $seed);
    $this->assertNotSame('', $name);
    $this->assertSame($name, $service->nameForCell(strtoupper($cell), $seed));
    $this->assertNotSame($name, $service->nameForCell($cell, $seed + 1));

    $context = [
      'source_dataset' => 'epa_l4',
      'source_resolution' => 'h8',
      'source_priority' => 1,
      'region_code' => '63a',
      'region_name' => 'Blue Ridge',
      'biome_name' => 'Temperate Broadleaf Forest',
      'realm_name' => 'Nearctic',
      'environment_type' => 'Eastern Temperate Forest',
      'color_rgb' => '100 200 100',
    ];
    $first = $service->createRegion($cell, $seed, [], ['context' => $context]);
    $second = (new RegionNamingService())->createRegion($cell, $seed, [], ['context' => $context]);

    $this->assertSame($first, $second);
    $this->assertSame([
      'h3_index_h8',
      'source_dataset',
      'source_resolution',
      'source_priority',
      'region_code',
      'region_name',
      'biome_name',
      'realm_name',
      'environment_type',
      'attributes_json',
    ], array_keys($first));
    $this->assertSame($cell, $first['h3_index_h8']);
    $this->assertSame(RegionNamingService::SOURCE_DATASET, $first['source_dataset']);
    $this->assertSame(RegionNamingService::SOURCE_RESOLUTION, $first['source_resolution']);
    $this->assertSame(1, $first['source_priority']);
    $this->assertSame('R8-' . strtoupper($cell), $first['region_code']);
    $this->assertSame($name, $first['region_name']);
    $this->assertSame('Temperate Broadleaf Forest', $first['biome_name']);
    $this->assertSame('Nearctic', $first['realm_name']);
    $this->assertSame('Eastern Temperate Forest', $first['environment_type']);

    $attributes = json_decode($first['attributes_json'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('deterministic', $attributes['strategy']);
    $this->assertSame($seed, $attributes['seed']);
    $this->assertSame(0, $attributes['attempt']);
    $this->assertSame('Blue Ridge', $attributes['resolved_context']['region_name']);
  }

  public function testCollisionCausesExplicitDeterministicRetry(): void {
    $service = new RegionNamingService();
    $cell = self::CELL;
    $seed = 7;
    $base = $service->nameForCell($cell, $seed);

    $retry = $service->createRegion($cell, $seed, [$base]);
    $this->assertNotSame($base, $retry['region_name']);
    $this->assertStringStartsWith($base . ' ', $retry['region_name']);
    $this->assertSame($retry, $service->createRegion($cell, $seed, [['region_name' => $base]]));
    $attributes = json_decode($retry['attributes_json'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(1, $attributes['attempt']);
    $this->assertSame($retry['region_name'], $service->buildCandidate($cell, $seed, 1)['region_name']);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('region_name_collision');
    $service->createRegion($cell, $seed, [$base], ['max_attempts' => 1]);
  }

  public function testProviderProposalRetainedAndInvalidProviderDoesNotFallback(): void {
    $service = new RegionNamingService();
    $cell = self::CELL;
    $seed = 11;
    $proposal = [
      'region_name' => 'The Sunken Archive',
      'region_code' => 'SUNKEN-ARCHIVE',
      'biome_name' => 'Wetlands',
      'realm_name' => 'Nearctic',
      'environment_type' => 'Marsh',
      'source_priority' => 2,
      'model' => 'test-model',
      'provider' => 'test-provider',
      'provenance' => ['prompt_hash' => 'sha256:abc123', 'seed' => $seed],
    ];

    $row = $service->createRegion($cell, $seed, [], ['provider_proposal' => $proposal]);
    $this->assertSame('The Sunken Archive', $row['region_name']);
    $this->assertSame('SUNKEN-ARCHIVE', $row['region_code']);
    $this->assertSame(2, $row['source_priority']);
    $this->assertSame('Wetlands', $row['biome_name']);
    $this->assertSame('Marsh', $row['environment_type']);
    $attributes = json_decode($row['attributes_json'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('provider', $attributes['strategy']);
    $this->assertSame($proposal, $attributes['provenance']);

    $base = $service->nameForCell($cell, $seed);
    try {
      $service->createRegion($cell, $seed, [], ['provider_proposal' => ['region_name' => '   ']]);
      $this->fail('Invalid provider proposal must not fall back to deterministic naming.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringStartsWith('region_provider_invalid', $exception->getMessage());
    }
    $this->assertNotSame($base, $row['region_name']);

    try {
      $service->createRegion($cell, $seed, [$proposal['region_name']], ['provider_proposal' => $proposal]);
      $this->fail('Explicit provider name collisions must raise a collision error.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('region_name_collision', $exception->getMessage());
    }
  }

  public function testManualOverrideSupportedAndStillCollisionChecked(): void {
    $service = new RegionNamingService();
    $cell = self::CELL;
    $seed = 99;

    $row = $service->createRegion($cell, $seed, [], [
      'manual_override' => ['region_name' => 'GM Charter Region', 'region_code' => 'GM-CHARTER'],
      'provider_proposal' => ['region_name' => 'Ignored Provider Name'],
    ]);
    $this->assertSame('GM Charter Region', $row['region_name']);
    $this->assertSame('GM-CHARTER', $row['region_code']);
    $attributes = json_decode($row['attributes_json'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('manual', $attributes['strategy']);
    $this->assertSame('GM Charter Region', $attributes['manual_override']['region_name']);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('region_name_collision');
    $service->createRegion($cell, $seed, ['gm charter region'], [
      'manual_override' => 'GM Charter Region',
    ]);
  }

}
