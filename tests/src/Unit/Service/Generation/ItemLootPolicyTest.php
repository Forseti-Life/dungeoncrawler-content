<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\DistrictProfileRegistry;
use Drupal\dungeoncrawler_content\Service\Generation\DungeonRequiredDecisionPolicy;
use Drupal\dungeoncrawler_content\Service\Generation\GenerationVocabulary;
use Drupal\dungeoncrawler_content\Service\Generation\ItemLootPolicy;
use Drupal\dungeoncrawler_content\Service\Generation\RoomRoleAllocator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the pure DG-030 district/dungeon/room item loot policy.
 */
#[Group('dungeoncrawler_content')]
final class ItemLootPolicyTest extends UnitTestCase {

  private ItemLootPolicy $policy;
  private DungeonRequiredDecisionPolicy $decisionPolicy;

  protected function setUp(): void {
    parent::setUp();
    $this->policy = new ItemLootPolicy();
    $this->decisionPolicy = new DungeonRequiredDecisionPolicy();
  }

  public function testAllProfilesRolesAndPartyLevelsProduceValidPolicy(): void {
    $levels = [1, 2, 6, 12, 20];
    foreach (DistrictProfileRegistry::PROFILE_IDS as $profile_id) {
      $receipt = $this->decisionPolicy->decide([
        'profile_id' => $profile_id,
        'story_demand' => ['decision' => 'required'],
      ]);
      $this->assertSame('required', $receipt['decision'], $profile_id);
      foreach (RoomRoleAllocator::ROLES as $role) {
        foreach ($levels as $level) {
          $label = sprintf('%s:%s:%d', $profile_id, $role, $level);
          $result = $this->policy->evaluate([
            'profile_id' => $profile_id,
            'decision_receipt' => $receipt,
            'room_role' => $role,
            'party_level' => $level,
          ]);

          $this->assertSame(ItemLootPolicy::SCHEMA_VERSION, $result['schema_version'], $label);
          $this->assertSame(ItemLootPolicy::BASIS, $result['basis'], $label);
          $this->assertSame($profile_id, $result['profile_id'], $label);
          $this->assertSame($role, $result['room_role'], $label);
          $this->assertSame($level, $result['party_level'], $label);
          $this->assertContains($result['decision'], ['required', 'optional'], $label);

          $this->assertIsInt($result['item_count']['min'], $label);
          $this->assertIsInt($result['item_count']['max'], $label);
          $this->assertGreaterThanOrEqual(0, $result['item_count']['min'], $label);
          $this->assertLessThanOrEqual($result['item_count']['max'], $result['item_count']['min'], $label);
          $this->assertSame(max(0, $level - 2), $result['item_level']['min'], $label);
          $this->assertSame(min(25, $level + 2), $result['item_level']['max'], $label);

          $rarity = $result['rarity_policy'];
          $this->assertNotEmpty($rarity['allowed'], $label);
          $this->assertSame(array_values(array_intersect(GenerationVocabulary::ITEM_RARITIES, $rarity['allowed'])), $rarity['allowed'], $label);
          $this->assertSame($rarity['allowed'][count($rarity['allowed']) - 1], $rarity['max_rarity'], $label);
          $this->assertSame($rarity['allowed'], array_keys($rarity['weights']), $label);
          foreach ($rarity['weights'] as $weight) {
            $this->assertGreaterThan(0, $weight, $label);
          }

          $category = $result['category_policy'];
          $this->assertNotEmpty($category['allowed_types'], $label);
          $this->assertSame($category['allowed_types'], array_keys($category['weights']), $label);
          $this->assertSame(
            array_values(array_intersect(GenerationVocabulary::ITEM_TYPES, $category['allowed_types'])),
            $category['allowed_types'],
            $label
          );
          foreach ($category['allowed_types'] as $item_type) {
            $this->assertContains($item_type, GenerationVocabulary::ITEM_TYPES, $label);
            $this->assertNotContains($item_type, ItemLootPolicy::ALWAYS_EXCLUDED_ITEM_TYPES, $label);
            $this->assertGreaterThan(0, $category['weights'][$item_type], $label);
          }
          $this->assertSame(ItemLootPolicy::ALWAYS_EXCLUDED_ITEM_TYPES, $category['excluded_types'], $label);

          $this->assertFalse($result['evidence']['model_prompt_used'], $label);
          $this->assertFalse($result['evidence']['mutation_performed'], $label);
          $this->assertSame($profile_id, $result['evidence']['profile_id'], $label);

          $this->assertSame($result, $this->policy->evaluate([
            'profile_id' => $profile_id,
            'decision_receipt' => $receipt,
            'room_role' => $role,
            'party_level' => $level,
          ]), $label);
        }
      }
    }
  }

  public function testProfileRoleAndLevelMapping(): void {
    $demon_boss = $this->policy->evaluate([
      'profile_id' => 'demonic',
      'decision' => 'required',
      'room_role' => 'boss',
      'party_level' => 15,
    ]);
    $this->assertSame('legendary', $demon_boss['rarity_policy']['max_rarity']);
    $this->assertSame(2, $demon_boss['item_count']['min']);
    $this->assertSame(4, $demon_boss['item_count']['max']);
    $this->assertContains('artifact', $demon_boss['category_policy']['allowed_types']);
    $this->assertContains('magic_item', $demon_boss['category_policy']['allowed_types']);
    $this->assertGreaterThan(
      $demon_boss['category_policy']['weights']['weapon'],
      $demon_boss['category_policy']['weights']['magic_item']
    );

    $sewer_entry = $this->policy->evaluate([
      'profile_id' => 'sewer',
      'decision' => 'required',
      'room_role' => 'entry',
      'party_level' => 1,
    ]);
    $this->assertSame('common', $sewer_entry['rarity_policy']['max_rarity']);
    $this->assertSame(0, $sewer_entry['item_count']['min']);
    $this->assertSame(1, $sewer_entry['item_count']['max']);
    $this->assertNotContains('relic', $sewer_entry['category_policy']['allowed_types']);
    $this->assertNotContains('artifact', $sewer_entry['category_policy']['allowed_types']);
    $this->assertContains('adventuring_gear', $sewer_entry['category_policy']['allowed_types']);

    $forest_loot = $this->policy->evaluate([
      'profile_id' => 'forest',
      'decision' => 'required',
      'room_role' => 'loot',
      'party_level' => 9,
    ]);
    $this->assertSame('rare', $forest_loot['rarity_policy']['max_rarity']);
    $this->assertSame(['common', 'uncommon', 'rare'], $forest_loot['rarity_policy']['allowed']);
    $this->assertContains('material', array_keys($forest_loot['category_policy']['weights']));

    $city_service = $this->policy->evaluate([
      'profile_id' => 'city',
      'decision' => 'required',
      'room_role' => 'service',
      'party_level' => 5,
    ]);
    $this->assertContains('consumable', $city_service['category_policy']['allowed_types']);
    $this->assertContains('held_item', $city_service['category_policy']['allowed_types']);
    $this->assertSame('uncommon', $city_service['rarity_policy']['max_rarity']);
    $this->assertSame(['common', 'uncommon'], $city_service['rarity_policy']['allowed']);
  }

  public function testOptionalDecisionReducesCountsAndRarityCeiling(): void {
    $base = [
      'profile_id' => 'city',
      'room_role' => 'boss',
      'party_level' => 15,
    ];
    $required = $this->policy->evaluate($base + ['decision' => 'required']);
    $optional_receipt = $this->decisionPolicy->decide([
      'profile_id' => 'city',
      'story_demand' => ['decision' => 'optional'],
    ]);
    $this->assertSame('optional', $optional_receipt['decision']);
    $optional = $this->policy->evaluate([
      'profile_id' => 'city',
      'decision_receipt' => $optional_receipt,
      'room_role' => 'boss',
      'party_level' => 15,
    ]);

    $this->assertSame('required', $required['decision']);
    $this->assertSame('optional', $optional['decision']);
    $this->assertSame('epic', $required['rarity_policy']['max_rarity']);
    $this->assertSame('rare', $optional['rarity_policy']['max_rarity']);
    $this->assertSame(2, $required['item_count']['min']);
    $this->assertSame(4, $required['item_count']['max']);
    $this->assertSame(1, $optional['item_count']['min']);
    $this->assertSame(3, $optional['item_count']['max']);
    $this->assertLessThanOrEqual($required['item_count']['max'], $optional['item_count']['max']);
  }

  public function testProfileAliasAndDecisionReceiptProfileMatching(): void {
    $receipt = $this->decisionPolicy->decide(['profile_id' => 'city']);
    $result = $this->policy->evaluate([
      'theme' => 'urban',
      'decision_receipt' => $receipt,
      'role' => 'loot',
      'party_level' => '4',
    ]);
    $this->assertSame('city', $result['profile_id']);
    $this->assertSame('urban', $result['evidence']['requested_profile']);
    $this->assertSame(4, $result['party_level']);
    $this->assertSame('city_center_cluster_v1', $result['layout_algorithm']);

    $dungeon_receipt = $this->decisionPolicy->decide(['profile_id' => 'dungeon']);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("does not match requested profile 'cave'");
    $this->policy->evaluate([
      'profile_id' => 'cave',
      'decision_receipt' => $dungeon_receipt,
      'room_role' => 'loot',
      'party_level' => 4,
    ]);
  }

  public function testNoneDecisionReceiptRejectsPolicy(): void {
    $receipt = $this->decisionPolicy->decide([
      'profile_id' => 'dungeon',
      'story_demand' => ['decision' => 'none'],
    ]);
    $this->assertSame('none', $receipt['decision']);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('decision_receipt.decision is none');
    $this->policy->evaluate([
      'profile_id' => 'dungeon',
      'decision_receipt' => $receipt,
      'room_role' => 'loot',
      'party_level' => 4,
    ]);
  }

  public function testInvalidInputsThrow(): void {
    $cases = [
      [
        'requires a non-empty profile_id',
        [
          'decision' => 'required',
          'room_role' => 'loot',
          'party_level' => 4,
        ],
      ],
      [
        'decision_receipt is required',
        [
          'profile_id' => 'dungeon',
          'room_role' => 'loot',
          'party_level' => 4,
        ],
      ],
      [
        'decision_receipt.decision must be',
        [
          'profile_id' => 'dungeon',
          'decision' => 'maybe',
          'room_role' => 'loot',
          'party_level' => 4,
        ],
      ],
      [
        'room_role is required',
        [
          'profile_id' => 'dungeon',
          'decision' => 'required',
          'party_level' => 4,
        ],
      ],
      [
        'room_role must be one of',
        [
          'profile_id' => 'dungeon',
          'decision' => 'required',
          'room_role' => 'treasury',
          'party_level' => 4,
        ],
      ],
      [
        'party_level is required',
        [
          'profile_id' => 'dungeon',
          'decision' => 'required',
          'room_role' => 'loot',
        ],
      ],
      [
        'party_level must be an integer between 1 and 20',
        [
          'profile_id' => 'dungeon',
          'decision' => 'required',
          'room_role' => 'loot',
          'party_level' => 21,
        ],
      ],
      [
        'decision_receipt.schema_version must be',
        [
          'profile_id' => 'dungeon',
          'decision' => ['decision' => 'required', 'schema_version' => 'wrong-v1'],
          'room_role' => 'loot',
          'party_level' => 4,
        ],
      ],
      [
        'decision_receipt.required conflicts',
        [
          'profile_id' => 'dungeon',
          'decision' => ['decision' => 'optional', 'required' => TRUE],
          'room_role' => 'loot',
          'party_level' => 4,
        ],
      ],
      [
        'party_level must be an integer between 1 and 20',
        [
          'profile_id' => 'dungeon',
          'decision' => 'required',
          'room_role' => 'loot',
          'party_level' => 'four',
        ],
      ],
    ];
    foreach ($cases as [$expected_message, $input]) {
      try {
        $this->policy->evaluate($input);
        $this->fail('Expected InvalidArgumentException for: ' . $expected_message);
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString($expected_message, $exception->getMessage());
      }
    }
  }

  public function testPolicySourceContainsNoGenerationMutationOrModelCalls(): void {
    $reflection = new \ReflectionClass(ItemLootPolicy::class);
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
      'placeItem', 'spawnItem', 'roll',
    ];
    $pattern = '/->\s*(' . implode('|', $forbidden) . ')\s*\(/i';
    preg_match_all($pattern, $code, $matches);
    $this->assertSame([], $matches[0], 'Item loot policy must remain pure and must not call mutation, generation, placement, roll, or model-prompt methods.');
    $this->assertStringNotContainsString('DungeonEditorService', $code);
    $this->assertStringNotContainsString('http_client', $code);
    $this->assertStringNotContainsString('ai.provider', $code);
    $this->assertStringContainsString('DistrictProfileRegistry::resolve(', $code);
    $this->assertStringContainsString('GenerationVocabulary::ITEM_RARITIES', $code);
    $this->assertStringContainsString('GenerationVocabulary::ITEM_TYPES', $code);
  }

}
