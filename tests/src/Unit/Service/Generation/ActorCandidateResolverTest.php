<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Generation\ActorCandidateResolver;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contract tests for the pure DG-027 actor candidate resolver.
 */
#[Group('dungeoncrawler_content')]
final class ActorCandidateResolverTest extends UnitTestCase {

  private array $requests = [];

  public function testResolvesCanonicalActorsByProfileRarityTagsAndLevel(): void {
    $resolver = $this->resolver([
      $this->actor('actor-forest-wolf', 'Forest Wolf', 2, 'common', ['beast'], ['forest'], ['row_tags' => []]),
      $this->actor('actor-forest-far', 'Forest Far Wolf', 4, 'common', ['beast'], ['forest']),
      $this->actor('actor-forest-multicell', 'Forest Giant', 2, 'common', ['beast'], ['forest'], ['hex_footprint' => 2]),
      $this->actor('actor-forest-undescribed', 'Forest Shade', 2, 'common', ['beast'], ['forest'], ['description' => '   ']),
      $this->actor('actor-forest-rare', 'Forest Rare Wolf', 2, 'rare', ['beast'], ['forest']),
      $this->actor('actor-forest-no-trait', 'Forest Plain Wolf', 2, 'common', [], ['forest']),
    ]);

    $result = $resolver->resolve([
      'profile_id' => 'forest',
      'rarity' => 'common',
      'tags' => ['Beast'],
      'level' => 2,
    ]);

    $this->assertSame([
      ['actor', [
        'class' => CanonicalDefinitionService::CREATURE_CLASS,
        'limit' => 100,
        'level_min' => 1,
        'level_max' => 3,
        'rarity' => 'common',
        'tags_any' => ['forest', 'humanoid', 'beast'],
      ]],
    ], $this->requests);
    $this->assertSame(ActorCandidateResolver::SCHEMA_VERSION, $result['schema_version']);
    $this->assertSame(ActorCandidateResolver::BASIS, $result['basis']);
    $this->assertSame(ActorCandidateResolver::STATUS_CANONICAL, $result['status']);
    $this->assertSame('forest', $result['profile_id']);
    $this->assertNull($result['fallback_generation']);
    $this->assertCount(1, $result['candidates']);
    $candidate = $result['candidates'][0];
    $this->assertSame('actor-forest-wolf', $candidate['actor_id']);
    $this->assertSame('actor-forest-wolf', $candidate['definition_id']);
    $this->assertSame('1.0.0', $candidate['version']);
    $this->assertSame('Forest Wolf', $candidate['name']);
    $this->assertSame(2, $candidate['level']);
    $this->assertSame('A single-cell forest predator.', $candidate['description']);
    $this->assertSame(1, $candidate['hex_footprint']);
    $this->assertSame('common', $candidate['rarity']);
    $this->assertSame(['beast', 'forest'], $candidate['tags']);
    $this->assertSame(['beast', 'forest'], $candidate['matched_tags']);
    $this->assertSame(0, $candidate['level_distance']);
    $this->assertSame('A single-cell forest predator.', $candidate['payload']['state_data']['description']);
    $this->assertSame(['class' => 'creature', 'level' => 2, 'rarity' => 'common', 'tags' => ['beast']], [
      'class' => $result['criteria']['class'],
      'level' => $result['criteria']['level'],
      'rarity' => $result['criteria']['rarity'],
      'tags' => $result['criteria']['required_tags'],
    ]);
    $this->assertSame([
      ['actor_id' => 'actor-forest-multicell', 'reason' => ActorCandidateResolver::REJECTION_DESCRIPTION_OR_FOOTPRINT],
      ['actor_id' => 'actor-forest-undescribed', 'reason' => ActorCandidateResolver::REJECTION_DESCRIPTION_OR_FOOTPRINT],
    ], $result['rejected_candidates']);
    $this->assertSame(6, $result['evidence']['canonical_candidates_considered']);
    $this->assertSame(1, $result['evidence']['canonical_matches']);
    $this->assertSame(2, $result['evidence']['canonical_rejected']);
    $this->assertFalse($result['evidence']['model_prompt_used']);
    $this->assertFalse($result['evidence']['mutation_performed']);
    $this->assertFalse($result['evidence']['placement_performed']);
    $this->assertFalse($result['evidence']['actor_instantiated']);
  }

  public function testReturnsExplicitFallbackGenerationRequestWhenNoCanonicalActorMatches(): void {
    $resolver = $this->resolver([
      $this->actor('actor-city-multicell', 'City Construct', 3, 'rare', ['construct'], ['city'], ['hex_footprint' => 2]),
    ]);

    $result = $resolver->resolve([
      'profile_id' => 'urban',
      'rarity' => 'rare',
      'tags' => ['Construct'],
      'level' => 3,
      'species' => 'construct',
      'seed' => 'district-seed-1',
    ]);

    $this->assertSame([
      ['actor', [
        'class' => CanonicalDefinitionService::CREATURE_CLASS,
        'limit' => 100,
        'level_min' => 2,
        'level_max' => 4,
        'rarity' => 'rare',
        'tags_any' => ['city', 'humanoid', 'construct'],
      ]],
    ], $this->requests);
    $this->assertSame(ActorCandidateResolver::STATUS_FALLBACK_GENERATION, $result['status']);
    $this->assertSame('city', $result['profile_id']);
    $this->assertSame([], $result['candidates']);
    $fallback = $result['fallback_generation'];
    $this->assertTrue($fallback['required']);
    $this->assertSame('actor', $fallback['family']);
    $this->assertSame(ActorCandidateResolver::FALLBACK_REASON_NO_MATCH, $fallback['reason']);
    $this->assertSame([
      'prompt' => 'Create an original level 3 creature for a city district. Include a complete executable stat block, a nonempty description, hex_footprint exactly 1, and spawn.encounter_themes containing "city". Include required traits: construct. Do not reference third-party setting characters.',
      'level' => 3,
      'class' => 'creature',
      'rarity' => 'rare',
      'species' => 'construct',
      'seed' => (int) hexdec(substr(hash('sha256', 'district-seed-1'), 0, 7)),
    ], $fallback['arguments']);
    $this->assertSame(['construct'], $fallback['criteria']['required_tags']);
    $this->assertSame([
      ['actor_id' => 'actor-city-multicell', 'reason' => ActorCandidateResolver::REJECTION_DESCRIPTION_OR_FOOTPRINT],
    ], $result['rejected_candidates']);
    $this->assertSame(1, $result['evidence']['canonical_candidates_considered']);
    $this->assertSame(0, $result['evidence']['canonical_matches']);
    $this->assertFalse($result['evidence']['model_prompt_used']);
    $this->assertFalse($result['evidence']['mutation_performed']);
    $this->assertFalse($result['evidence']['placement_performed']);
    $this->assertFalse($result['evidence']['actor_instantiated']);
  }

  public function testFallbackUsesProvidedPromptAndExplicitLevelBand(): void {
    $resolver = $this->resolver([]);

    $result = $resolver->resolve([
      'rarity' => 'unique',
      'tags' => ['undead'],
      'level_min' => 10,
      'level_max' => 14,
      'prompt' => '  Ancient sealed crypt horror of the drowned city.  ',
      'species' => 'undead',
    ]);

    $this->assertSame([['actor', [
      'class' => CanonicalDefinitionService::CREATURE_CLASS,
      'limit' => 100,
      'level_min' => 10,
      'level_max' => 14,
      'rarity' => 'unique',
      'tags_any' => ['undead'],
    ]]], $this->requests);
    $this->assertNull($result['profile_id']);
    $this->assertSame(ActorCandidateResolver::STATUS_FALLBACK_GENERATION, $result['status']);
    $this->assertSame('Ancient sealed crypt horror of the drowned city.', $result['fallback_generation']['arguments']['prompt']);
    $this->assertSame(12, $result['fallback_generation']['arguments']['level']);
    $this->assertSame('creature', $result['fallback_generation']['arguments']['class']);
    $this->assertSame('unique', $result['fallback_generation']['arguments']['rarity']);
    $this->assertSame('undead', $result['fallback_generation']['arguments']['species']);
    $this->assertArrayNotHasKey('seed', $result['fallback_generation']['arguments']);
  }

  public function testRejectsDuplicateAndMalformedCandidatesWithFallback(): void {
    $resolver = $this->resolver([
      $this->actor('actor-cave-bat', 'Cave Bat', 1, 'common', ['beast'], ['cave']),
      $this->actor('actor-cave-bat', 'Cave Bat Duplicate', 1, 'common', ['beast'], ['cave']),
      ['definition_id' => '', 'payload' => ['state_data' => ['hex_footprint' => 1, 'description' => 'Nameless fixture.']]],
    ]);

    $result = $resolver->resolve([
      'theme' => 'cave',
      'tags' => ['dragon'],
      'limit' => 999,
    ]);

    $this->assertSame([['actor', [
      'class' => CanonicalDefinitionService::CREATURE_CLASS,
      'limit' => ActorCandidateResolver::MAX_LIMIT,
      'tags_any' => ['cave', 'humanoid', 'dragon'],
    ]]], $this->requests);
    $this->assertSame(ActorCandidateResolver::STATUS_FALLBACK_GENERATION, $result['status']);
    $this->assertSame('cave', $result['profile_id']);
    $this->assertSame(3, $result['evidence']['canonical_candidates_considered']);
    $this->assertSame(0, $result['evidence']['canonical_matches']);
    $this->assertSame([
      ['actor_id' => 'actor-cave-bat', 'reason' => ActorCandidateResolver::REJECTION_DUPLICATE],
      ['actor_id' => '', 'reason' => ActorCandidateResolver::REJECTION_INVALID_PAYLOAD],
    ], $result['rejected_candidates']);
    $this->assertSame('Create an original level 1 creature for a cave district. Include a complete executable stat block, a nonempty description, hex_footprint exactly 1, and spawn.encounter_themes containing "cave". Include required traits: dragon. Do not reference third-party setting characters.', $result['fallback_generation']['arguments']['prompt']);
  }

  public function testHumanoidCandidatesMatchAnyProfile(): void {
    $resolver = $this->resolver([
      $this->actor('actor-humanoid', 'Forestless Scout', 1, 'common', ['scout'], ['humanoid']),
    ]);

    $result = $resolver->resolve([
      'profile_id' => 'forest',
      'rarity' => 'common',
      'level' => 1,
    ]);

    self::assertSame(ActorCandidateResolver::STATUS_CANONICAL, $result['status']);
    self::assertSame('actor-humanoid', $result['candidates'][0]['actor_id']);
    self::assertContains('humanoid', $result['candidates'][0]['matched_tags']);
  }

  public function testRejectsInvalidRequestsWithoutQueryingCanonicalDefinitions(): void {
    $resolver = $this->resolver([], 0);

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
      $this->assertSame('actor_candidate_unsupported_rarity:mythic', $e->getMessage());
    }

    try {
      $resolver->resolve(['class' => 'npc']);
      $this->fail('Expected unsupported class to throw.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('actor_candidate_unsupported_class:npc', $e->getMessage());
    }

    try {
      $resolver->resolve(['level_min' => 5, 'level_max' => 2]);
      $this->fail('Expected invalid level band to throw.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('actor_candidate_invalid_level_band', $e->getMessage());
    }

    $this->assertSame([], $this->requests);
  }

  public function testFallbackRejectsUnsupportedSpeciesAndInvalidSeed(): void {
    $resolver = $this->resolver([], 2);

    try {
      $resolver->resolve(['species' => 'dragon-king']);
      $this->fail('Expected unsupported species to throw.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('actor_candidate_unsupported_species:dragon-king', $e->getMessage());
    }

    try {
      $resolver->resolve(['seed' => -1]);
      $this->fail('Expected invalid seed to throw.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('actor_candidate_invalid_seed', $e->getMessage());
    }
  }

  private function resolver(array $actors, int $expected_calls = 1): ActorCandidateResolver {
    $this->requests = [];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $expectation = $expected_calls === 0 ? $this->never() : $this->exactly($expected_calls);
    $definitions->expects($expectation)
      ->method('publishedDefinitions')
      ->willReturnCallback(function (string $family, array $criteria) use ($actors): array {
        $this->requests[] = [$family, $criteria];
        return $family === 'actor' ? $actors : [];
      });
    return new ActorCandidateResolver($definitions);
  }

  private function actor(
    string $id,
    string $name,
    int $level,
    string $rarity,
    array $traits,
    array $themes,
    array $overrides = [],
  ): array {
    $description = array_key_exists('description', $overrides)
      ? $overrides['description']
      : 'A single-cell forest predator.';
    $hex_footprint = $overrides['hex_footprint'] ?? 1;
    $row_tags = $overrides['row_tags'] ?? array_values(array_unique(array_merge($traits, $themes)));

    return [
      'family' => 'actor',
      'definition_id' => $id,
      'version' => '1.0.0',
      'label' => $name,
      'level' => $level,
      'rarity' => $rarity,
      'tags' => $row_tags,
      'payload' => [
        'actor_id' => $id,
        'version' => '1.0.0',
        'actor_type' => 'npc',
        'display_name' => $name,
        'state_data' => [
          'name' => $name,
          'class' => CanonicalDefinitionService::CREATURE_CLASS,
          'level' => $level,
          'rarity' => $rarity,
          'portrait' => '/canonical/' . $id . '.png',
          'hex_footprint' => $hex_footprint,
          'description' => $description,
          'traits' => $traits,
          'spawn' => ['encounter_themes' => $themes],
        ],
      ],
    ];
  }

}
