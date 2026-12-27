<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\DistrictProfileRegistry;
use Drupal\dungeoncrawler_content\Service\Generation\DungeonRequiredDecisionPolicy;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the pure DG-020 dungeon-required decision policy.
 */
#[Group('dungeoncrawler_content')]
final class DungeonRequiredDecisionPolicyTest extends UnitTestCase {

  private DungeonRequiredDecisionPolicy $policy;

  protected function setUp(): void {
    parent::setUp();
    $this->policy = new DungeonRequiredDecisionPolicy();
  }

  public function testProfileMatrixAtSurfaceLevelWithoutStoryDemand(): void {
    foreach (DistrictProfileRegistry::PROFILE_IDS as $profile_id) {
      $receipt = $this->policy->decide(['profile_id' => $profile_id]);
      if (in_array($profile_id, DungeonRequiredDecisionPolicy::REQUIRED_PROFILE_IDS, TRUE)) {
        $this->assertSame(DungeonRequiredDecisionPolicy::DECISION_REQUIRED, $receipt['decision'], $profile_id);
        $this->assertTrue($receipt['required'], $profile_id);
        $this->assertSame(DungeonRequiredDecisionPolicy::REASON_PROFILE_REQUIRED, $receipt['reason'], $profile_id);
      }
      elseif (in_array($profile_id, DungeonRequiredDecisionPolicy::OPTIONAL_PROFILE_IDS, TRUE)) {
        $this->assertSame(DungeonRequiredDecisionPolicy::DECISION_OPTIONAL, $receipt['decision'], $profile_id);
        $this->assertFalse($receipt['required'], $profile_id);
        $this->assertSame(DungeonRequiredDecisionPolicy::REASON_PROFILE_OPTIONAL, $receipt['reason'], $profile_id);
      }
      else {
        $this->assertSame(DungeonRequiredDecisionPolicy::DECISION_NONE, $receipt['decision'], $profile_id);
        $this->assertFalse($receipt['required'], $profile_id);
        $this->assertSame(DungeonRequiredDecisionPolicy::REASON_SURFACE_PROFILE_NONE, $receipt['reason'], $profile_id);
      }
      $this->assertSame($profile_id, $receipt['profile_id']);
      $this->assertSame($receipt['profile_id'], $receipt['evidence']['profile_id']);
      $this->assertSame(0, $receipt['evidence']['level_id']);
      $this->assertTrue($receipt['evidence']['level_is_surface']);
      $this->assertFalse($receipt['evidence']['story_demand']['requested']);
    }
  }

  public function testNonzeroLevelAlwaysRequiresDungeonWithoutStoryOverride(): void {
    foreach (['forest' => 1, 'city' => -1, 'outpost' => 4, 'cave' => -12] as $profile_id => $level_id) {
      $receipt = $this->policy->decide([
        'profile_id' => $profile_id,
        'level_id' => $level_id,
      ]);
      $this->assertSame(DungeonRequiredDecisionPolicy::DECISION_REQUIRED, $receipt['decision'], $profile_id);
      $this->assertTrue($receipt['required']);
      $this->assertSame(DungeonRequiredDecisionPolicy::REASON_NONZERO_LEVEL, $receipt['reason']);
      $this->assertSame('level', $receipt['evidence']['decision_source']);
      $this->assertSame($level_id, $receipt['evidence']['level_id']);
      $this->assertFalse($receipt['evidence']['level_is_surface']);
    }
  }

  public function testStoryDemandMatrix(): void {
    $cases = [
      ['forest', ['decision' => 'required'], 'required', DungeonRequiredDecisionPolicy::REASON_STORY_DEMAND_REQUIRED],
      ['city', ['requires_dungeon' => TRUE], 'required', DungeonRequiredDecisionPolicy::REASON_STORY_DEMAND_REQUIRED],
      ['dungeon', ['dungeon_required' => TRUE], 'required', DungeonRequiredDecisionPolicy::REASON_STORY_DEMAND_REQUIRED],
      ['forest', ['decision' => 'optional'], 'optional', DungeonRequiredDecisionPolicy::REASON_STORY_DEMAND_OPTIONAL],
      ['city', ['optional_dungeon' => TRUE], 'optional', DungeonRequiredDecisionPolicy::REASON_STORY_DEMAND_OPTIONAL],
      ['dungeon', ['decision' => 'optional'], 'required', DungeonRequiredDecisionPolicy::REASON_PROFILE_REQUIRED],
      ['city', ['decision' => 'optional'], 'optional', DungeonRequiredDecisionPolicy::REASON_STORY_DEMAND_OPTIONAL],
      ['dungeon', ['decision' => 'none'], 'none', DungeonRequiredDecisionPolicy::REASON_STORY_DEMAND_EXCLUDED],
      ['city', ['allows_dungeon' => FALSE], 'none', DungeonRequiredDecisionPolicy::REASON_STORY_DEMAND_EXCLUDED],
      ['forest', ['allows_dungeon' => TRUE], 'none', DungeonRequiredDecisionPolicy::REASON_SURFACE_PROFILE_NONE],
      ['dungeon', ['requires_dungeon' => FALSE], 'required', DungeonRequiredDecisionPolicy::REASON_PROFILE_REQUIRED],
    ];
    foreach ($cases as [$profile_id, $story_demand, $expected_decision, $expected_reason]) {
      $receipt = $this->policy->decide([
        'profile_id' => $profile_id,
        'story_demand' => $story_demand,
      ]);
      $label = $profile_id . ':' . json_encode($story_demand);
      $this->assertSame($expected_decision, $receipt['decision'], $label);
      $this->assertSame($expected_reason, $receipt['reason'], $label);
      $this->assertTrue($receipt['evidence']['story_demand']['requested'], $label);
    }
  }

  public function testStoryDemandDecisionStringsAndAliases(): void {
    $cases = [
      'dungeon_required' => DungeonRequiredDecisionPolicy::DECISION_REQUIRED,
      ' REQUIRED ' => DungeonRequiredDecisionPolicy::DECISION_REQUIRED,
      'optional' => DungeonRequiredDecisionPolicy::DECISION_OPTIONAL,
      'maybe' => DungeonRequiredDecisionPolicy::DECISION_OPTIONAL,
      'no_dungeon' => DungeonRequiredDecisionPolicy::DECISION_NONE,
      'forbidden' => DungeonRequiredDecisionPolicy::DECISION_NONE,
    ];
    foreach ($cases as $demand => $expected) {
      $receipt = $this->policy->decide([
        'profile_id' => 'forest',
        'story_demand' => $demand,
      ]);
      $this->assertSame($expected, $receipt['decision'], $demand);
      $this->assertSame($expected, $receipt['evidence']['story_demand']['decision'], $demand);
    }
  }

  public function testStoryDemandListAggregatesRequiredThenExcludedThenOptional(): void {
    $receipt = $this->policy->decide([
      'profile_id' => 'forest',
      'story_demand' => [
        [
          'storyline_id' => 'SL-2',
          'quest_id' => 'Q-10',
          'decision' => 'optional',
        ],
        [
          'storyline_id' => 'SL-1',
          'quest_id' => 'Q-11',
          'requires_dungeon' => TRUE,
        ],
      ],
    ]);
    $this->assertSame(DungeonRequiredDecisionPolicy::DECISION_REQUIRED, $receipt['decision']);
    $this->assertSame(DungeonRequiredDecisionPolicy::REASON_STORY_DEMAND_REQUIRED, $receipt['reason']);
    $this->assertSame(2, $receipt['evidence']['story_demand']['demand_count']);
    $this->assertSame(['SL-2', 'SL-1'], $receipt['evidence']['story_demand']['storyline_ids']);
    $this->assertSame(['Q-10', 'Q-11'], $receipt['evidence']['story_demand']['quest_ids']);

    $excluded = $this->policy->decide([
      'profile_id' => 'city',
      'story_demand' => [
        ['decision' => 'optional'],
        ['allows_dungeon' => FALSE],
      ],
    ]);
    $this->assertSame(DungeonRequiredDecisionPolicy::DECISION_NONE, $excluded['decision']);
    $this->assertSame(DungeonRequiredDecisionPolicy::REASON_STORY_DEMAND_EXCLUDED, $excluded['reason']);
  }

  public function testRegionInputIsPreservedAsEvidenceWithoutChangingDecision(): void {
    $region = [
      'region_code' => 'REG-882A134D45FFFFF',
      'region_name' => 'Mossy Hollow',
      'biome_name' => 'Temperate Forest',
      'environment_type' => 'surface',
      'realm_name' => 'Forseti',
      'color_rgb' => [10, 120, 40],
      'h3_index_h8' => '882a134d45fffff',
    ];
    $from_array = $this->policy->decide([
      'profile_id' => 'forest',
      'region' => $region,
    ]);
    $this->assertSame(DungeonRequiredDecisionPolicy::DECISION_NONE, $from_array['decision']);
    $this->assertTrue($from_array['evidence']['region_present']);
    $this->assertSame('REG-882A134D45FFFFF', $from_array['evidence']['region_code']);
    $this->assertSame('Mossy Hollow', $from_array['evidence']['region_name']);
    $this->assertSame('Temperate Forest', $from_array['evidence']['biome_name']);
    $this->assertSame('surface', $from_array['evidence']['environment_type']);
    $this->assertSame('Forseti', $from_array['evidence']['realm_name']);

    $from_code = $this->policy->decide([
      'profile_id' => 'forest',
      'region' => 'REG-882A134D45FFFFF',
    ]);
    $this->assertSame($from_array['decision'], $from_code['decision']);
    $this->assertTrue($from_code['evidence']['region_present']);
    $this->assertSame('REG-882A134D45FFFFF', $from_code['evidence']['region_code']);

    $from_none = $this->policy->decide(['profile_id' => 'forest']);
    $this->assertFalse($from_none['evidence']['region_present']);
    $this->assertNull($from_none['evidence']['region_code']);
  }

  public function testProfileAliasesAndInputAliasesResolveCanonically(): void {
    $receipt = $this->policy->decide([
      'profile_id' => 'settlement',
      'level' => '0',
    ]);
    $this->assertSame('city', $receipt['profile_id']);
    $this->assertSame('city', $receipt['evidence']['profile_id']);
    $this->assertSame('settlement', $receipt['evidence']['requested_profile']);
    $this->assertSame(DungeonRequiredDecisionPolicy::DECISION_OPTIONAL, $receipt['decision']);
    $this->assertSame(0, $receipt['evidence']['level_id']);

    $theme = $this->policy->decide(['theme' => 'CAVE']);
    $this->assertSame('cave', $theme['profile_id']);
    $this->assertSame(DungeonRequiredDecisionPolicy::DECISION_REQUIRED, $theme['decision']);

    $profile_array = $this->policy->decide([
      'profile' => ['profile_id' => 'mine'],
    ]);
    $this->assertSame('mine', $profile_array['profile_id']);
    $this->assertSame('cavern', $profile_array['dungeon_type']);
  }

  public function testReceiptEvidenceIsDeterministicAndDeclaresNoModelOrMutation(): void {
    $input = [
      'profile_id' => 'city',
      'region' => ['region_code' => 'REG-1', 'biome_name' => 'Coast'],
      'level_id' => -2,
      'story_demand' => [
        'storyline_id' => 'SL-1',
        'decision' => 'optional',
      ],
    ];
    $first = $this->policy->decide($input);
    $second = $this->policy->decide($input);
    $this->assertSame($first, $second);
    $this->assertSame(DungeonRequiredDecisionPolicy::SCHEMA_VERSION, $first['schema_version']);
    $this->assertSame(DungeonRequiredDecisionPolicy::BASIS, $first['basis']);
    $this->assertFalse($first['evidence']['model_prompt_used']);
    $this->assertFalse($first['evidence']['mutation_performed']);
  }

  public function testInvalidProfileThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("Unknown district profile 'lava'");
    $this->policy->decide(['profile_id' => 'lava']);
  }

  public function testMissingProfileThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('requires a non-empty profile_id');
    $this->policy->decide(['level_id' => 0]);
  }

  public function testInvalidLevelThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('level_id must be an integer');
    $this->policy->decide(['profile_id' => 'dungeon', 'level_id' => 'deep']);
  }

  public function testOutOfRangeLevelThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('outside the allowed range');
    $this->policy->decide([
      'profile_id' => 'dungeon',
      'level_id' => DungeonRequiredDecisionPolicy::MAX_LEVEL_ID + 1,
    ]);
  }

  public function testUnknownStoryDemandDecisionThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("Unknown dungeon story demand decision 'always'");
    $this->policy->decide([
      'profile_id' => 'forest',
      'story_demand' => 'always',
    ]);
  }

  public function testConflictingStoryDemandOutcomesThrow(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Conflicting dungeon story demand outcomes');
    $this->policy->decide([
      'profile_id' => 'forest',
      'story_demand' => [
        'decision' => 'none',
        'requires_dungeon' => TRUE,
      ],
    ]);
  }

  public function testPolicySourceContainsNoModelPromptOrMutationCalls(): void {
    $reflection = new \ReflectionClass(DungeonRequiredDecisionPolicy::class);
    $source = (string) file_get_contents((string) $reflection->getFileName());
    $code = '';
    foreach (token_get_all($source) as $token) {
      if (is_array($token)) {
        if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], TRUE)) {
          continue;
        }
        $code .= $token[1];
      }
      else {
        $code .= $token;
      }
    }

    $forbidden = [
      'insert', 'update', 'delete', 'truncate', 'merge', 'upsert', 'select', 'query',
      'store', 'save', 'publish', 'createLocated', 'startTransaction', 'transaction',
      'commit', 'rollBack', 'insertBlock', 'generate', 'layout', 'prompt', 'chat',
    ];
    $pattern = '/->\s*(' . implode('|', $forbidden) . ')\s*\(/i';
    preg_match_all($pattern, $code, $matches);
    $this->assertSame([], $matches[0], 'Decision policy must remain pure and must not call mutation, generation, or model-prompt methods.');
    $this->assertStringNotContainsString('DungeonEditorService', $code);
    $this->assertStringNotContainsString('http_client', $code);
    $this->assertStringNotContainsString('ai.provider', $code);
    $this->assertStringContainsString('DistrictProfileRegistry::resolve(', $code);
  }

}
