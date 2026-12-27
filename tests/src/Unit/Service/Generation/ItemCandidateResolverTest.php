<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Generation\ItemCandidateResolver;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contract tests for the pure DG-031 item candidate resolver.
 */
#[Group('dungeoncrawler_content')]
final class ItemCandidateResolverTest extends UnitTestCase {

  private array $requests = [];

  public function testResolvesCanonicalItemByProfileRarityTagsAndLevel(): void {
    $resolver = $this->resolver([
      $this->item('item-city-heal', 'City Heal Salve', 2, 'uncommon', ['city', 'healing', 'alchemical']),
      $this->item('item-city-far', 'City Far Salve', 4, 'uncommon', ['city', 'healing']),
      $this->item('item-city-wrong-rarity', 'City Rare Salve', 2, 'rare', ['city', 'healing']),
      $this->item('item-city-missing-tag', 'City Tonic', 2, 'uncommon', ['city']),
    ]);

    $result = $resolver->resolve([
      'profile_id' => 'urban',
      'rarity' => 'uncommon',
      'tags' => ['Healing'],
      'level' => 2,
    ]);

    $this->assertSame([
      ['item', [
        'limit' => 100,
        'level_min' => 1,
        'level_max' => 3,
        'rarity' => 'uncommon',
        'tags_any' => ['city', 'healing'],
      ]],
    ], $this->requests);
    $this->assertSame(ItemCandidateResolver::SCHEMA_VERSION, $result['schema_version']);
    $this->assertSame(ItemCandidateResolver::BASIS, $result['basis']);
    $this->assertSame(ItemCandidateResolver::STATUS_CANONICAL, $result['status']);
    $this->assertSame('city', $result['profile_id']);
    $this->assertSame('item-city-heal', $result['selected']['definition_id']);
    $this->assertSame('uncommon', $result['selected']['rarity']);
    $this->assertSame(['city', 'healing', 'alchemical'], $result['selected']['tags']);
    $this->assertCount(1, $result['candidates']);
    $this->assertSame('item-city-heal', $result['candidates'][0]['definition_id']);
    $this->assertSame(['level_min' => 1, 'level_max' => 3, 'rarity' => 'uncommon'], [
      'level_min' => $result['criteria']['level_min'],
      'level_max' => $result['criteria']['level_max'],
      'rarity' => $result['criteria']['rarity'],
    ]);
    $this->assertNull($result['fallback_generation']);
    $this->assertFalse($result['evidence']['model_prompt_used']);
    $this->assertFalse($result['evidence']['mutation_performed']);
    $this->assertFalse($result['evidence']['placement_performed']);
    $this->assertSame(4, $result['evidence']['canonical_candidates_considered']);
    $this->assertSame(1, $result['evidence']['canonical_matches']);
  }

  public function testReturnsExplicitFallbackGenerationRequestWhenNoCanonicalItemMatches(): void {
    $resolver = $this->resolver([
      $this->item('item-sewer-missing-trait', 'Sewer Rope', 3, 'rare', ['sewer']),
    ]);

    $result = $resolver->resolve([
      'profile_id' => 'sewer',
      'rarity' => 'rare',
      'tags' => ['healing'],
      'level' => 3,
      'seed' => 99,
    ]);

    $this->assertSame(ItemCandidateResolver::STATUS_FALLBACK_GENERATION, $result['status']);
    $this->assertNull($result['selected']);
    $this->assertSame([], $result['candidates']);
    $fallback = $result['fallback_generation'];
    $this->assertTrue($fallback['required']);
    $this->assertSame('item', $fallback['family']);
    $this->assertSame(ItemCandidateResolver::FALLBACK_REASON_NO_MATCH, $fallback['reason']);
    $this->assertSame([
      'prompt' => 'Create a level 3 rare held_item for the sewer profile with required traits: sewer, healing.',
      'level' => 3,
      'rarity' => 'rare',
      'item_type' => 'held_item',
      'seed' => 99,
    ], $fallback['arguments']);
    $this->assertSame(['sewer', 'healing'], $fallback['criteria']['required_tags']);
    $this->assertSame(1, $result['evidence']['canonical_candidates_considered']);
    $this->assertSame(0, $result['evidence']['canonical_matches']);
    $this->assertFalse($result['evidence']['model_prompt_used']);
    $this->assertFalse($result['evidence']['mutation_performed']);
    $this->assertFalse($result['evidence']['placement_performed']);
  }

  public function testFallbackUsesProvidedPromptAndExplicitLevelBand(): void {
    $resolver = $this->resolver([]);

    $result = $resolver->resolve([
      'rarity' => 'legendary',
      'tags' => ['relic'],
      'level_min' => 10,
      'level_max' => 14,
      'prompt' => '  Ancient sealed relic of the drowned city.  ',
      'item_type' => 'relic',
    ]);

    $this->assertSame([['item', [
      'limit' => 100,
      'level_min' => 10,
      'level_max' => 14,
      'rarity' => 'legendary',
      'tags_any' => ['relic'],
    ]]], $this->requests);
    $this->assertSame(ItemCandidateResolver::STATUS_FALLBACK_GENERATION, $result['status']);
    $this->assertSame('Ancient sealed relic of the drowned city.', $result['fallback_generation']['arguments']['prompt']);
    $this->assertSame(12, $result['fallback_generation']['arguments']['level']);
    $this->assertSame('relic', $result['fallback_generation']['arguments']['item_type']);
    $this->assertArrayNotHasKey('seed', $result['fallback_generation']['arguments']);
  }

  public function testRejectsUnknownProfileAndUnsupportedRarity(): void {
    $resolver = $this->resolver([], FALSE);
    try {
      $resolver->resolve(['profile_id' => 'not-a-profile']);
      $this->fail('Expected unknown profile to throw.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertStringContainsString("Unknown district profile 'not-a-profile'", $e->getMessage());
    }

    try {
      $resolver->resolve(['rarity' => 'mythic']);
      $this->fail('Expected unsupported rarity to throw.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('item_candidate_unsupported_rarity:mythic', $e->getMessage());
    }
    $this->assertSame([], $this->requests);
  }

  private function resolver(array $items, bool $expect_publish = TRUE): ItemCandidateResolver {
    $this->requests = [];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $expectation = $expect_publish ? $this->once() : $this->never();
    $definitions->expects($expectation)
      ->method('publishedDefinitions')
      ->willReturnCallback(function (string $family, array $criteria) use ($items): array {
        $this->requests[] = [$family, $criteria];
        return $family === 'item' ? $items : [];
      });
    return new ItemCandidateResolver($definitions);
  }

  private function item(string $id, string $name, int $level, string $rarity, array $tags): array {
    return [
      'family' => 'item',
      'definition_id' => $id,
      'version' => '1.0.0',
      'label' => $name,
      'level' => $level,
      'rarity' => $rarity,
      'tags' => $tags,
      'payload' => [
        'item_id' => $id,
        'name' => $name,
        'item_type' => 'held_item',
        'level' => $level,
        'rarity' => $rarity,
        'traits' => $tags,
        'schema_version' => '1.0.0',
      ],
    ];
  }

}
