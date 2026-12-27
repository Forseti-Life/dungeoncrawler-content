<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\DungeonLayoutProfileResolver;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictProfileRegistry;
use Drupal\dungeoncrawler_content\Service\Generation\GenerationVocabulary;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\Generation\DistrictProfileRegistry
 *
 * @group dungeoncrawler_content
 */
class DistrictProfileRegistryTest extends UnitTestCase {

  public function testRegistryHasOneProfilePerCanonicalTheme(): void {
    $this->assertSame(GenerationVocabulary::GENERATION_THEMES, DistrictProfileRegistry::PROFILE_IDS);
    $this->assertCount(13, DistrictProfileRegistry::PROFILE_IDS);
    $this->assertSame(
      'minimum_hex_gap_v2',
      DistrictProfileRegistry::getProfile('dungeon')['layout_algorithm']
    );
    $this->assertSame(
      'city_center_cluster_v1',
      DistrictProfileRegistry::getProfile('city')['layout_algorithm']
    );
    foreach (DistrictProfileRegistry::profiles() as $profile_id => $profile) {
      $this->assertSame($profile_id, $profile['profile_id']);
      $this->assertSame($profile_id, $profile['canonical_theme']);
      $this->assertArrayHasKey($profile['dungeon_type'], DistrictProfileRegistry::LAYOUT_ALGORITHM_BY_DUNGEON_TYPE);
    }
  }

  public function testAliasesResolveToCityAndFirstClassProfilesRemainCanonical(): void {
    foreach (['urban', 'metropolis', 'settlement', ' CITY '] as $identifier) {
      $this->assertSame('city', DistrictProfileRegistry::canonicalize($identifier));
      $this->assertSame('city', DistrictProfileRegistry::resolve($identifier)['profile_id']);
    }
    $this->assertSame(['urban', 'metropolis', 'settlement'], DistrictProfileRegistry::aliasesFor('city'));
    $this->assertSame([], DistrictProfileRegistry::aliasesFor('forest'));
    $this->assertSame('forest', DistrictProfileRegistry::profileForTheme('forest')['profile_id']);
    $this->assertSame('mine', DistrictProfileRegistry::profileForTheme('mine')['profile_id']);
    $this->assertSame('cavern', DistrictProfileRegistry::profileForTheme('mine')['dungeon_type']);
    $this->assertNull(DistrictProfileRegistry::profileForTheme('lava'));
  }

  public function testProfileContractsStayConsistentAcrossGenerationConsumers(): void {
    foreach (DistrictProfileRegistry::PROFILE_IDS as $profile_id) {
      $profile = DistrictProfileRegistry::resolve($profile_id);
      $this->assertSame($profile_id, $profile['profile_id']);
      $this->assertSame(DistrictProfileRegistry::DUNGEON_TYPE_BY_PROFILE[$profile_id], $profile['dungeon_type']);
      $this->assertSame(DistrictProfileRegistry::LAYOUT_ALGORITHM_BY_DUNGEON_TYPE[$profile['dungeon_type']], $profile['layout_algorithm']);
      $this->assertSame(DistrictProfileRegistry::terrainOptionsForProfile($profile_id), $profile['terrain_options']);
    }

    $resolver = new DungeonLayoutProfileResolver();
    foreach (['city' => 'city', 'settlement' => 'city', 'mine' => 'cavern', 'forest' => 'generic'] as $identifier => $dungeon_type) {
      $profile = DistrictProfileRegistry::resolve($identifier);
      $this->assertSame($dungeon_type, $profile['dungeon_type']);
      $this->assertSame($dungeon_type, $resolver->resolveProfile(['theme' => $identifier])['dungeon_type']);
    }
  }

  public function testUnknownProfileThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("Unknown district profile 'lava'; allowed values: dungeon, cave, underground, crypt, underdark, demonic, ruins, mine, sewer, city, fortress, outpost, forest");
    DistrictProfileRegistry::resolve('lava');
  }

  public function testVocabularyCompatibilityProjections(): void {
    $this->assertSame(
      ['dungeon', 'cave', 'underground', 'crypt', 'underdark', 'demonic', 'ruins', 'mine', 'sewer', 'city', 'fortress', 'outpost', 'forest'],
      GenerationVocabulary::GENERATION_THEMES
    );
    $this->assertSame('city', GenerationVocabulary::normalizeTheme(' CITY '));
    $this->assertSame('city', GenerationVocabulary::normalizeTheme('urban'));
    $this->assertSame('city', GenerationVocabulary::normalizeTheme(' Metropolis '));
    $this->assertSame('dungeon', GenerationVocabulary::normalizeTheme('lava'));
    $this->assertSame(['stone_floor', 'flagstone', 'marble'], GenerationVocabulary::runtimeTerrainOptionsForTheme('crypt'));
    $this->assertSame(['stone_floor'], GenerationVocabulary::runtimeTerrainOptionsForTheme('city'));
    $this->assertSame(['stone_floor'], GenerationVocabulary::runtimeTerrainOptionsForTheme('settlement'));
    $this->assertSame(['stone_floor'], GenerationVocabulary::runtimeTerrainOptionsForTheme('unknown'));
  }

  public function testResolverCompatibilityThroughRegistry(): void {
    $resolver = new DungeonLayoutProfileResolver();
    $this->assertSame(DungeonLayoutProfileResolver::DUNGEON_TYPE_BY_THEME, DistrictProfileRegistry::DUNGEON_TYPE_BY_THEME);
    $this->assertSame(
      DungeonLayoutProfileResolver::DUNGEON_LAYOUT_ALGORITHM_BY_TYPE,
      DistrictProfileRegistry::LAYOUT_ALGORITHM_BY_DUNGEON_TYPE
    );

    $city = $resolver->resolveProfile(['theme' => 'settlement']);
    $this->assertSame('city', $city['dungeon_type']);
    $this->assertSame('city_center_cluster_v1', $city['layout_algorithm']);

    $forest = $resolver->resolveProfile(['theme' => 'forest']);
    $this->assertSame('generic', $forest['dungeon_type']);

    $mine = $resolver->resolveProfile(['theme' => 'mine']);
    $this->assertSame('cavern', $mine['dungeon_type']);

    $resolver->validateContext(['theme' => 'metropolis', 'layout_algorithm' => 'city_center_cluster_v1']);
    $this->assertSame(
      ['dungeon_type' => 'generic', 'layout_algorithm' => 'minimum_hex_gap_v2'],
      $resolver->resolveProfile([])
    );
  }

  public function testResolverUnsupportedThemePreservesMessage(): void {
    $resolver = new DungeonLayoutProfileResolver();
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("theme 'lava' is unsupported for dungeon-type resolution; allowed values: urban, city, metropolis, settlement, cave, underground, crypt, underdark, demonic, ruins, fortress, outpost, mine, sewer, forest, dungeon");
    $resolver->resolveProfile(['theme' => 'lava']);
  }

  public function testResolverInvalidCompatibilityPreservesMessage(): void {
    $resolver = new DungeonLayoutProfileResolver();
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("layout_algorithm 'minimum_hex_gap_v2' is invalid for dungeon_type 'city'; required value: city_center_cluster_v1");
    $resolver->resolveProfile(['dungeon_type' => 'city', 'layout_algorithm' => 'minimum_hex_gap_v2']);
  }

  public function testResolverValidateContextUnsupportedDungeonTypePreservesMessage(): void {
    $resolver = new DungeonLayoutProfileResolver();
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("dungeon_type 'urban' is unsupported; allowed values: generic, city, cavern, fortress, underworld, ruins, outpost");
    $resolver->validateContext(['dungeon_type' => 'urban']);
  }

  public function testMetadataDefaultsAndValidation(): void {
    $minimal = [
      'tags' => ['city'],
      'provenance' => [],
      'catalog_version' => str_repeat('a', 64),
    ];

    $level_zero = DistrictProfileRegistry::normalizeProfileMetadata($minimal);
    $this->assertSame('Forseti', $level_zero['world_id']);
    $this->assertSame(0, $level_zero['level_id']);
    $this->assertSame(1000, $level_zero['ceiling_height_ft']);

    $subzero = DistrictProfileRegistry::normalizeProfileMetadata($minimal + ['world_id' => 'Alpha', 'level_id' => -2]);
    $this->assertSame('Alpha', $subzero['world_id']);
    $this->assertSame(-2, $subzero['level_id']);
    $this->assertSame(15, $subzero['ceiling_height_ft']);

    DistrictProfileRegistry::validateProfileMetadata($minimal + ['level_id' => 0, 'ceiling_height_ft' => 5000]);
    DistrictProfileRegistry::validateProfileMetadata($minimal + ['level_id' => -1, 'ceiling_height_ft' => 1]);
    DistrictProfileRegistry::validateProfileMetadata($minimal + ['level_id' => 2, 'ceiling_height_ft' => 20]);
    DistrictProfileRegistry::validateProfileMetadata($minimal + [
      'h3_origin' => ['latitude' => -90, 'longitude' => 180],
      'map_context_id' => 'map-ctx',
    ]);
  }

  /**
   * @dataProvider invalidMetadataProvider
   */
  public function testInvalidMetadataIsRejected(array $overrides, string $message): void {
    $metadata = $overrides + [
      'tags' => ['city'],
      'provenance' => [],
      'catalog_version' => str_repeat('a', 64),
    ];
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage($message);
    DistrictProfileRegistry::validateProfileMetadata($metadata);
  }

  public static function invalidMetadataProvider(): array {
    return [
      'missing tags' => [['tags' => NULL], 'metadata.tags must be an array of strings.'],
      'duplicate tags' => [['tags' => ['a', 'a']], 'metadata.tags items must be unique.'],
      'too many tags' => [['tags' => array_map('strval', range(1, 51))], 'metadata.tags must contain at most 50 items.'],
      'bad catalog version' => [['catalog_version' => str_repeat('A', 64)], 'metadata.catalog_version must be a 64-character lowercase hexadecimal string.'],
      'whitespace world id' => [['world_id' => ' Alpha '], 'metadata.world_id must be a non-empty string without leading or trailing whitespace.'],
      'non-int level' => [['level_id' => '0'], 'metadata.level_id must be an integer.'],
      'level zero short ceiling' => [['level_id' => 0, 'ceiling_height_ft' => 1], 'metadata.ceiling_height_ft must be at least 2 for level 0.'],
      'subzero tall ceiling' => [['level_id' => -1, 'ceiling_height_ft' => 21], 'metadata.ceiling_height_ft must be at most 20 for nonzero levels.'],
      'positive short ceiling' => [['level_id' => 1, 'ceiling_height_ft' => 1], 'metadata.ceiling_height_ft must be at least 2 for positive levels.'],
      'bad h3 prop' => [['h3_origin' => ['latitude' => 0, 'longitude' => 0, 'altitude' => 1]], "metadata.h3_origin contains unsupported property 'altitude'."],
      'bad h3 latitude' => [['h3_origin' => ['latitude' => 91, 'longitude' => 0]], 'metadata.h3_origin.latitude must be between -90 and 90.'],
    ];
  }

}
