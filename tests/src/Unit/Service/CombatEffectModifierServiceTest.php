<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class CombatEffectModifierServiceTest extends UnitTestCase {

  public function testBanePenaltyOnlyAppliesInsideEnemyAura(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->willReturnCallback(
        static function (string $scope, string $target): array {
          if ($target !== 'enemy') {
            return [];
          }
          return [[
            'id' => 21,
            'definition_id' => 'spell-bane-penalty',
            'source_id' => 'caster',
            'value_payload' => [
              'kind' => 'modifier_effect',
              'stats' => ['attack'],
              'value' => -1,
              'modifier_type' => 'status',
              'aura_definition_id' => 'spell-bane-aura',
            ],
          ]];
        }
      );
    $lifecycle->method('activeTargetEffectsByPayloadKind')
      ->willReturnCallback(
        static function (string $kind): array {
          if ($kind !== 'modifier_aura') {
            return [];
          }
          return [[
            'id' => 9,
            'definition_id' => 'spell-bane-aura',
            'source_id' => 'caster',
            'value_payload' => [
              'kind' => 'modifier_aura',
              'radius_ft' => 5,
              'recipient_team' => 'enemy',
              'requires_save' => TRUE,
            ],
          ]];
        }
      );
    $target_position = 1;
    $store = $this->createMock(EncounterStateService::class);
    $store->method('tryGetState')->willReturnCallback(
      static function (int $id) use (&$target_position): array {
        return [
          'participants' => [[
            'id' => 1,
            'entity_id' => 'caster',
            'team' => 'players',
            'position_h3' => '8e754e64992d6df',
          ], [
            'id' => 2,
            'entity_id' => 'enemy',
            'team' => 'foes',
            'position_h3' => $target_position === 1
              ? '8e754e64992d6df'
              : H3SpatialHelper::h3GridDisk('8e754e64992d6df', $target_position)[1],
          ]],
        ];
      }
    );
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      ),
      $store
    );

    $this->assertSame(-1, $service->resolve(
      'enemy',
      'attack',
      ['encounter_id' => 4]
    )['value']);
    $target_position = 2;
    $this->assertSame(0, $service->resolve(
      'enemy',
      'attack',
      ['encounter_id' => 4]
    )['value']);
  }

  public function testBaneResolvesOnlyUntestedEnemyEntrants(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffectsByPayloadKind')
      ->willReturnCallback(static fn(string $kind): array => $kind !== 'modifier_aura' ? [] : [[
        'id' => 9,
        'definition_id' => 'spell-bane-aura',
        'source_id' => 'caster',
        'value_payload' => [
          'kind' => 'modifier_aura',
          'radius_ft' => 10,
          'recipient_team' => 'enemy',
          'requires_save' => TRUE,
          'save_type' => 'will',
          'spell_dc' => 15,
        ],
      ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $participants = [[
      'id' => 1,
      'entity_id' => 'caster',
      'team' => 'players',
      'position_h3' => '8e754e64992d6df',
    ], [
      'id' => 2,
      'entity_id' => 'enemy',
      'team' => 'foes',
      'position_h3' => H3SpatialHelper::h3GridDisk('8e754e64992d6df', 1)[1],
      'entity_ref' => '{"entity_id":"enemy"}',
    ], [
      'id' => 3,
      'entity_id' => 'ally',
      'team' => 'players',
      'position_h3' => H3SpatialHelper::h3GridDisk('8e754e64992d6df', 1)[1],
      'entity_ref' => '{"entity_id":"ally"}',
    ]];

    $enemy = $service->resolveSaveAreaAuras(
      $participants[1],
      $participants
    );
    $ally = $service->resolveSaveAreaAuras(
      $participants[2],
      $participants
    );
    $participants[1]['entity_ref'] = json_encode([
      'entity_id' => 'enemy',
      'area_save_attempts' => [
        'spell-bane-aura' => ['degree' => 'success'],
      ],
    ]);
    $attempted = $service->resolveSaveAreaAuras(
      $participants[1],
      $participants
    );

    $this->assertCount(1, $enemy);
    $this->assertCount(0, $ally);
    $this->assertCount(0, $attempted);
  }

  public function testBlessAutomaticAuraOnlyAppliesInsideToAllies(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([]);
    $lifecycle->method('activeTargetEffectsByPayloadKind')
      ->willReturnCallback(
        static fn(string $kind): array => $kind !== 'modifier_aura'
          ? []
          : [[
            'id' => 11,
            'definition_id' => 'spell-bless-aura',
            'source_id' => 'caster',
            'value_payload' => [
              'kind' => 'modifier_aura',
              'radius_ft' => 5,
              'recipient_team' => 'ally',
              'requires_save' => FALSE,
              'stats' => ['attack'],
              'value' => 1,
              'modifier_type' => 'status',
            ],
          ]]
      );
    $target_position = 1;
    $store = $this->createMock(EncounterStateService::class);
    $store->method('tryGetState')->willReturnCallback(
      static function (int $id) use (&$target_position): array {
        return [
          'participants' => [[
            'id' => 1,
            'entity_id' => 'caster',
            'team' => 'players',
            'position_h3' => '8e754e64992d6df',
          ], [
            'id' => 2,
            'entity_id' => 'ally',
            'team' => 'players',
            'position_h3' => $target_position <= 1
              ? '8e754e64992d6df'
              : H3SpatialHelper::h3GridDisk('8e754e64992d6df', $target_position)[1],
          ], [
            'id' => 3,
            'entity_id' => 'enemy',
            'team' => 'foes',
            'position_h3' => H3SpatialHelper::h3GridDisk('8e754e64992d6df', 1)[1],
          ]],
        ];
      }
    );
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      ),
      $store
    );

    $this->assertSame(1, $service->resolve(
      'ally',
      'attack',
      ['encounter_id' => 4]
    )['value']);
    $target_position = 2;
    $this->assertSame(0, $service->resolve(
      'ally',
      'attack',
      ['encounter_id' => 4]
    )['value']);
    $this->assertSame(0, $service->resolve(
      'enemy',
      'attack',
      ['encounter_id' => 4]
    )['value']);
  }

  public function testProtectiveWardAuraAddsAcOnlyToAlliesInsideRadius(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([]);
    $lifecycle->method('activeTargetEffectsByPayloadKind')
      ->willReturnCallback(
        static fn(string $kind): array => $kind !== 'modifier_aura'
          ? []
          : [[
            'id' => 12,
            'definition_id' => 'spell-protective-ward-aura',
            'source_id' => 'caster',
            'value_payload' => [
              'kind' => 'modifier_aura',
              'radius_ft' => 5,
              'recipient_team' => 'ally',
              'requires_save' => FALSE,
              'stats' => ['armor_class'],
              'value' => 1,
              'modifier_type' => 'status',
            ],
          ]]
      );
    $store = $this->createMock(EncounterStateService::class);
    $store->method('tryGetState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'team' => 'players',
        'position_h3' => '8e754e64992d6df',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'team' => 'players',
        'position_h3' => H3SpatialHelper::h3GridDisk('8e754e64992d6df', 1)[1],
      ], [
        'id' => 3,
        'entity_id' => 'enemy',
        'team' => 'foes',
        'position_h3' => '8e754e64992d6df',
      ]],
    ]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      ),
      $store
    );

    $this->assertSame(1, $service->resolve(
      'ally',
      'armor_class',
      ['encounter_id' => 4]
    )['value']);
    $this->assertSame(0, $service->resolve(
      'enemy',
      'armor_class',
      ['encounter_id' => 4]
    )['value']);
  }

  public function testCharmBlocksHostileActionsAgainstItsSource(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->with('participant', 'target')
      ->willReturn([[
        'value_payload' => [
          'kind' => 'hostile_action_restriction',
          'against_entity_ref' => 'caster',
        ],
      ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertTrue(
      $service->blocksHostileAction('target', 'caster')
    );
    $this->assertFalse(
      $service->blocksHostileAction('target', 'other')
    );
  }

  public function testDiabolicEdictBranchesTaskBonusAndRefusalPenalty(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturnCallback(
      static function (string $scope, string $target): array {
        if ($target === 'accepted') {
          return [[
            'value_payload' => [
              'kind' => 'modifier_effect',
              'stats' => ['attack', 'skill'],
              'value' => 1,
              'modifier_type' => 'status',
              'required_context_traits' => ['diabolic_edict_task'],
            ],
          ]];
        }
        return [[
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['attack', 'skill'],
            'value' => -1,
            'modifier_type' => 'status',
          ],
        ]];
      }
    );
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(0, $service->resolve(
      'accepted',
      'attack'
    )['value']);
    $this->assertSame(1, $service->resolve(
      'accepted',
      'skill:athletics',
      ['traits' => ['diabolic_edict_task']]
    )['value']);
    $this->assertSame(-1, $service->resolve(
      'refused',
      'attack'
    )['value']);
    $this->assertSame(-1, $service->resolve(
      'refused',
      'skill:deception'
    )['value']);
  }

  public function testDivinersSightUsesOptionalFixedRollAndConsumesIt(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 17,
      'definition_id' => 'spell-diviners-sight',
      'application_policy' => ['consume_on_use' => TRUE],
      'value_payload' => [
        'kind' => 'roll_fortune_effect',
        'forced_roll' => 18,
        'optional_forced_roll' => TRUE,
        'check_kinds' => ['saving_throw', 'skill'],
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(17)
      ->willReturn(['expired' => 1]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $unused = $service->resolveRollOptions('target', [
      'check_kind' => 'saving_throw',
    ]);
    $used = $service->resolveRollOptions('target', [
      'check_kind' => 'skill',
      'use_forced_roll' => TRUE,
    ]);

    $this->assertArrayNotHasKey('forced_roll', $unused);
    $this->assertSame(18, $used['forced_roll']);
    $this->assertCount(1, $used['consumed_effects']);
  }

  public function testFaerieDustBlocksReactionsWhileRestrictionActive(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'value_payload' => [
        'kind' => 'action_restriction',
        'blocks_reactions' => TRUE,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertTrue($service->blocksReactions('target'));
  }

  public function testHealersBlessingAppliesOncePerHealingCast(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $used_keys = [];
    $lifecycle->method('activeTargetEffects')
      ->willReturnCallback(
        static function () use (&$used_keys): array {
          return [[
            'id' => 44,
            'definition_id' => 'spell-healers-blessing',
            'value_payload' => [
              'kind' => 'healing_bonus',
              'value' => 2,
              'value_per_cast_rank_above_one' => 2,
              'modifier_type' => 'status',
              'used_healing_cast_keys' => $used_keys,
            ],
          ]];
        }
      );
    $lifecycle->expects($this->exactly(2))
      ->method('recordTargetEffectPayloadUse')
      ->willReturnCallback(
        static function (
          int $id,
          string $key,
          string $value
        ) use (&$used_keys): array {
          $used_keys[] = $value;
          return [
            'id' => $id,
            'value_payload' => [$key => $used_keys],
          ];
        }
      );
    $lifecycle->method('activeTargetEffectsByPayloadKind')->willReturn([]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $target = [
      'entity_id' => 'target',
      'team' => 'players',
    ];

    $this->assertSame(
      4,
      $service->resolveHealingAuraBonus(
        'heal',
        2,
        $target,
        [],
        'cast-one'
      )
    );
    $this->assertSame(
      2,
      $service->resolveHealingAuraBonus(
        'soothe',
        1,
        $target,
        [],
        'cast-two'
      )
    );
    $this->assertSame(
      0,
      $service->resolveHealingAuraBonus(
        'heal',
        2,
        $target,
        [],
        'cast-one'
      )
    );
    try {
      $service->resolveHealingAuraBonus(
        'heal',
        1,
        $target,
        []
      );
      $this->fail('Healing bonus must require a cast-instance key.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame(
        'Healing bonus requires a canonical healing cast key.',
        $exception->getMessage()
      );
    }
  }

  public function testJumpLeapPolicyExtendsHarnessLeapDistance(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'value_payload' => [
        'kind' => 'leap_policy',
        'maximum_distance_ft' => 30,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(30, $service->resolveLeapDistance('target'));
  }

  public function testChillingSprayProjectsStatusSpeedPenalty(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-chilling-spray-speed',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['speed'],
        'value' => -10,
        'modifier_type' => 'status',
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      -10,
      $service->resolveMovementPolicy('frosted')['speed']
    );
  }

  public function testElementalBetrayalUsesSelectedTraitAndDamageFallback(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->with('participant', 'target')
      ->willReturn([[
        'value_payload' => [
          'kind' => 'elemental_weakness',
          'element' => 'fire',
          'value' => 3,
          'damage_type_fallbacks' => [
            'fire' => 'fire',
            'water' => 'cold',
          ],
        ],
      ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      3,
      $service->resolveElementalWeaknessBonus(
        'target',
        'bludgeoning',
        ['fire']
      )
    );
    $this->assertSame(
      3,
      $service->resolveElementalWeaknessBonus(
        'target',
        'fire',
        []
      )
    );
    $this->assertSame(
      0,
      $service->resolveElementalWeaknessBonus(
        'target',
        'cold',
        []
      )
    );
  }

  public function testHymnFastHealingUsesHighestActiveValue(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'value_payload' => [
        'kind' => 'fast_healing',
        'value' => 4,
      ],
    ], [
      'value_payload' => [
        'kind' => 'fast_healing',
        'value' => 2,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      4,
      $service->resolveFastHealing('target')
    );
  }

  public function testIncendiaryAuraResolvesOnlyFireDamageInRange(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffectsByPayloadKind')
      ->with('fire_damage_aura')
      ->willReturn([[
        'source_id' => 'oracle',
        'definition_id' => 'spell-incendiary-aura',
        'value_payload' => [
          'kind' => 'fire_damage_aura',
          'radius_ft' => 10,
          'trigger_damage_type' => 'fire',
          'persistent_damage_formula' => '2d4',
        ],
      ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $participants = [[
      'entity_id' => 'oracle',
      'position_h3' => '8e754e64992d6df',
    ], [
      'entity_id' => 'near',
      'position_h3' => H3SpatialHelper::h3GridDisk('8e754e64992d6df', 2)[1],
    ], [
      'entity_id' => 'far',
      'position_h3' => H3SpatialHelper::h3GridDisk('8e754e64992d6df', 3)[1],
    ]];

    $this->assertSame(
      '2d4',
      $service->resolveDamageAuraPersistentFormula(
        'fire',
        $participants[1],
        $participants
      )
    );
    $this->assertNull(
      $service->resolveDamageAuraPersistentFormula(
        'cold',
        $participants[1],
        $participants
      )
    );
    $this->assertNull(
      $service->resolveDamageAuraPersistentFormula(
        'fire',
        $participants[2],
        $participants
      )
    );
  }

  public function testNeedleOfVengeanceTriggersOnlyOnProtectedTarget(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-needle-of-vengeance',
      'value_payload' => [
        'kind' => 'hostile_action_damage_consequence',
        'protected_target_ref' => 'ally',
        'damage_type' => 'mental',
        'damage_amount' => 6,
        'spell_dc' => 19,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertCount(
      1,
      $service->resolveHostileActionConsequences('foe', 'ally')
    );
    $this->assertSame(
      [],
      $service->resolveHostileActionConsequences('foe', 'enemy')
    );
  }

  public function testSepulchralMaskResolvesEnemyStartTurnAura(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffectsByPayloadKind')
      ->with('start_turn_damage_aura')
      ->willReturn([[
        'source_id' => 'sorcerer',
        'definition_id' => 'spell-sepulchral-mask',
        'value_payload' => [
          'kind' => 'start_turn_damage_aura',
          'radius_ft' => 10,
          'recipient_team' => 'enemy',
          'damage_formula' => '1d4',
        ],
      ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $participants = [[
      'entity_id' => 'sorcerer',
      'team' => 'player',
      'position_h3' => '8e754e64992d6df',
    ], [
      'entity_id' => 'enemy',
      'team' => 'enemy',
      'position_h3' => H3SpatialHelper::h3GridDisk('8e754e64992d6df', 2)[1],
    ]];

    $auras = $service->resolveStartTurnDamageAuras(
      $participants[1],
      $participants
    );
    $this->assertCount(1, $auras);
    $this->assertSame('1d4', $auras[0]['payload']['damage_formula']);
  }

  public function testVeilOfDreamsConcentrationDisruptionUsesActiveDc(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'value_payload' => [
        'kind' => 'concentrate_disruption',
        'flat_check_dc' => 5,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      5,
      $service->resolveConcentrateDisruptionDc('target')
    );
  }

  public function testCharitableUrgeExposesForcedGiftCompulsion(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'value_payload' => [
        'kind' => 'mind_control_action',
        'allowed_actions' => ['gift_item'],
        'required_actions' => 1,
        'remaining_actions' => 1,
        'action_id' => 'gift_item',
        'repeat_each_turn' => TRUE,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $this->assertSame(
      'gift_item',
      $service->inventoryGiftCompulsions('target')[0]['action_id']
    );
  }

  public function testReapersLanternHalvesHealingWhileAuraActive(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'value_payload' => [
        'kind' => 'healing_multiplier',
        'multiplier' => 0.5,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $this->assertSame(
      0.5,
      $service->healingMultiplier('living-target')
    );
  }

  public function testTouchOfUndeathHalvesPositiveHealing(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->with('participant', 'living-target')
      ->willReturn([[
        'definition_id' => 'spell-touch-of-undeath-healing',
        'value_payload' => [
          'kind' => 'healing_multiplier',
          'multiplier' => 0.5,
          'healing_traits' => ['positive'],
        ],
      ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      0.5,
      $service->healingMultiplier('living-target')
    );
  }

  public function testProtectionUsesHighestApplicableAlignmentBonus(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->with('participant', 'warded')
      ->willReturn([[
        'definition_id' => 'spell-protection-alignment',
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['armor_class', 'saving_throw'],
          'value' => 1,
          'modifier_type' => 'status',
          'required_context_traits' => 'evil',
        ],
      ], [
        'definition_id' => 'spell-protection-alignment-suppression',
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['armor_class', 'saving_throw'],
          'value' => 3,
          'modifier_type' => 'status',
          'required_context_traits' => 'evil',
          'required_context_traits_any' => ['control', 'summoned'],
        ],
      ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      1,
      $service->resolve('warded', 'armor_class', ['traits' => ['evil']])['value']
    );
    $this->assertSame(
      3,
      $service->resolve('warded', 'will_save', [
        'traits' => ['evil', 'control'],
      ])['value']
    );
    $this->assertSame(
      0,
      $service->resolve('warded', 'armor_class', ['traits' => ['good']])['value']
    );
  }

  public function testSavorTheStingGrantsBonusOnlyWhileTargetHasLinkedPain(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->willReturnCallback(
        static function (string $scope, string $target): array {
          if ($target !== 'foe') {
            return [];
          }
          return [[
            'definition_id' => 'spell-savor-the-sting',
            'source_id' => 'cleric',
            'value_payload' => [
              'kind' => 'modifier_effect',
              'stats' => ['attack', 'skill'],
              'value' => 1,
              'modifier_type' => 'status',
              'grants_modifier_to_source' => TRUE,
              'linked_condition' => 'persistent_damage_mental',
            ],
          ]];
        }
      );
    $lifecycle->method('hasActiveTargetEffectDefinition')
      ->willReturnCallback(
        static fn(
          string $scope,
          string $target,
          string $definition
        ): bool => $scope === 'participant'
          && $target === 'foe'
          && $definition === 'persistent_damage_mental'
      );
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      1,
      $service->resolve('cleric', 'attack', [
        'against_entity_ref' => 'foe',
      ])['value']
    );
    $this->assertSame(
      1,
      $service->resolve('cleric', 'skill:religion', [
        'against_entity_ref' => 'foe',
      ])['value']
    );
    $this->assertSame(
      0,
      $service->resolve('other', 'attack', [
        'against_entity_ref' => 'foe',
      ])['value']
    );
  }

  public function testSpiritSenseUsesAnyOfHauntOrSpiritContext(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-spirit-sense',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['perception'],
        'value' => 1,
        'modifier_type' => 'status',
        'required_context_traits_any' => ['spirit', 'haunt'],
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $this->assertSame(
      1,
      $service->resolve(
        'caster',
        'perception',
        ['traits' => ['spirit']]
      )['value']
    );
    $this->assertSame(
      0,
      $service->resolve(
        'caster',
        'perception',
        ['traits' => ['beast']]
      )['value']
    );
  }

  public function testIllOmenGrantsOneUseMisfortuneToAttack(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 41,
      'definition_id' => 'spell-ill-omen',
      'application_policy' => ['consume_on_use' => TRUE],
      'value_payload' => [
        'kind' => 'roll_fortune_effect',
        'grants_misfortune' => TRUE,
        'check_kinds' => ['attack', 'skill'],
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(41)
      ->willReturn(['expired' => 1]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $result = $service->resolveRollOptions(
      'target',
      ['check_kind' => 'attack']
    );
    $this->assertTrue($result['misfortune']);
    $this->assertCount(1, $result['consumed_effects']);
  }

  public function testTrueStrikeExposesAndConsumesCompleteAttackPolicy(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 43,
      'definition_id' => 'spell-true-strike',
      'application_policy' => ['consume_on_use' => TRUE],
      'value_payload' => [
        'kind' => 'roll_fortune_effect',
        'grants_fortune' => TRUE,
        'check_kinds' => ['attack'],
        'ignore_circumstance_attack_penalties' => TRUE,
        'ignore_concealed_hidden_flat_checks' => TRUE,
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(43)
      ->willReturn(['expired' => 1]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $preview = $service->previewRollOptions(
      'caster',
      ['check_kind' => 'attack']
    );
    $resolved = $service->resolveRollOptions(
      'caster',
      ['check_kind' => 'attack']
    );

    $this->assertTrue($preview['grants_fortune']);
    $this->assertTrue(
      $preview['ignore_concealed_hidden_flat_checks']
    );
    $this->assertTrue($resolved['fortune']);
    $this->assertTrue(
      $resolved['ignore_circumstance_attack_penalties']
    );
    $this->assertCount(1, $resolved['consumed_effects']);
  }

  public function testTentacularLimbsPublishesReusableReachPolicy(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 44,
      'definition_id' => 'spell-tentacular-limbs',
      'value_payload' => [
        'kind' => 'reach_policy',
        'unarmed_reach_ft' => 10,
        'touch_spell_reach_ft' => 10,
        'extended_touch_spell_reach_ft' => 30,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame([
      'unarmed_reach_ft' => 10,
      'weapon_reach_ft' => 0,
      'touch_spell_reach_ft' => 10,
      'extended_touch_spell_reach_ft' => 30,
    ], $service->resolveReachPolicy('sorcerer'));
    $this->assertSame([
      'reach_ft' => 30,
      'additional_action_cost' => 1,
    ], $service->resolveTouchSpellReach('sorcerer', TRUE));
  }

  public function testTemporaryGrantSetProjectsNamedCapabilities(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 46,
      'definition_id' => 'spell-wild-morph',
      'value_payload' => [
        'kind' => 'temporary_grant_set',
        'condition_names' => ['Plant Shape', 'Elemental Shape'],
        'attack_profiles' => [[
          'id' => 'untamed-claws',
          'damage' => '1d6',
        ]],
        'unarmed_reach_ft' => 10,
        'weapon_reach_ft' => 15,
        'fly_speed_ft' => 30,
        'critical_precision_resistance' => 5,
        'stock_phrases' => ['Vines extend.'],
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $morph = $service->resolveTemporaryGrantPolicy('druid');
    $reach = $service->resolveReachPolicy('druid');

    $this->assertSame(
      ['Plant Shape', 'Elemental Shape'],
      $morph['condition_names']
    );
    $this->assertSame(30, $service->resolveMovementModeSpeed(
      'druid',
      'fly'
    ));
    $this->assertSame(
      5,
      $service->resolveCriticalPrecisionResistance('druid')
    );
    $this->assertSame(10, $reach['unarmed_reach_ft']);
    $this->assertSame(15, $reach['weapon_reach_ft']);
  }

  public function testActionPolicyAddsLevelOnlyForUntrainedAction(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 45,
      'definition_id' => 'spell-thicket-of-knives-feint',
      'value_payload' => [
        'kind' => 'action_policy',
        'action_ids' => ['feint'],
        'allow_untrained' => TRUE,
        'untrained_proficiency_bonus' => 'level',
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $untrained = $service->resolveActionPolicy(
      'caster',
      'feint',
      'untrained',
      7
    );
    $trained = $service->resolveActionPolicy(
      'caster',
      'feint',
      'trained',
      7
    );

    $this->assertTrue($untrained['active']);
    $this->assertTrue($untrained['allow_untrained']);
    $this->assertSame(7, $untrained['proficiency_bonus']);
    $this->assertSame(0, $trained['proficiency_bonus']);
  }

  public function testTrackingPolicyUsesHigherOfBonusAndSpellDc(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 48,
      'definition_id' => 'spell-pass-without-trace',
      'value_payload' => [
        'kind' => 'tracking_policy',
        'status_bonus' => 4,
        'spell_dc' => 24,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      24,
      $service->resolveTrackingDc('trail-owner', 18)
    );
    $this->assertSame(
      26,
      $service->resolveTrackingDc('trail-owner', 22)
    );
  }

  public function testContactDamagePolicyUsesAdjacencyAndVitalityBoost(): void {
    $effect = [[
      'id' => 49,
      'definition_id' => 'spell-vibrant-thorns',
      'value_payload' => [
        'kind' => 'contact_damage_policy',
        'damage_type' => 'piercing',
        'formula' => '2',
        'boosted_formula' => '2d6',
        'boost_expires_round' => 7,
      ],
    ]];
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn($effect);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $normal = $service->resolveContactDamagePolicy(
      'cleric',
      6,
      FALSE,
      TRUE
    );
    $boosted = $service->resolveContactDamagePolicy(
      'cleric',
      6,
      TRUE,
      FALSE
    );
    $missing = $service->resolveContactDamagePolicy(
      'cleric',
      6,
      FALSE,
      FALSE
    );

    $this->assertSame('2d6', $normal['formula']);
    $this->assertSame('2d6', $boosted['formula']);
    $this->assertSame([], $missing);
  }

  public function testPositiveSpellActivatesContactDamageForNextRound(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 50,
      'definition_id' => 'spell-vibrant-thorns',
      'value_payload' => [
        'kind' => 'contact_damage_policy',
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('setTargetEffectPayloadNumber')
      ->with(
        'participant',
        'cleric',
        'spell-vibrant-thorns',
        'boost_expires_round',
        8
      )
      ->willReturn([]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      1,
      $service->activateContactDamageBoost('cleric', 7)
    );
  }

  public function testTerrainIllusionHonorsObserverDisbelief(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 51,
      'effect_instance_id' => 'eff_warped',
      'definition_id' => 'spell-warped-terrain',
      'value_payload' => [
        'kind' => 'terrain_illusion',
        'difficult_terrain' => TRUE,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $believed = $service->resolveHexTerrainIllusion(
      'observer',
      '2:3',
      []
    );
    $disbelieved = $service->resolveHexTerrainIllusion(
      'observer',
      '2:3',
      [
        'disbelieved_illusions' => [
          'observer' => ['eff_warped' => TRUE],
        ],
      ]
    );

    $this->assertTrue($believed['difficult_terrain']);
    $this->assertFalse($believed['disbelieved']);
    $this->assertFalse($disbelieved['difficult_terrain']);
    $this->assertTrue($disbelieved['disbelieved']);
  }

  public function testSpeechRestrictionPublishesRangeAndPerceptionDc(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 53,
      'definition_id' => 'spell-forced-quiet',
      'value_payload' => [
        'kind' => 'speech_restriction',
        'range_without_check_ft' => 10,
        'perception_dc' => 24,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame([
      'range_without_check_ft' => 10,
      'perception_dc' => 24,
      'active' => TRUE,
    ], $service->resolveSpeechRestriction('speaker'));
  }

  public function testAncestralDefenseGrantsFortuneOnlyToWillSaves(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 42,
      'definition_id' => 'spell-ancestral-defense',
      'application_policy' => ['consume_on_use' => TRUE],
      'value_payload' => [
        'kind' => 'roll_fortune_effect',
        'grants_fortune' => TRUE,
        'check_kinds' => ['saving_throw'],
        'save_types' => ['will'],
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(42)
      ->willReturn(['expired' => 1]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $reflex = $service->resolveRollOptions(
      'oracle',
      [
        'check_kind' => 'saving_throw',
        'save_type' => 'reflex',
      ]
    );
    $will = $service->resolveRollOptions(
      'oracle',
      [
        'check_kind' => 'saving_throw',
        'save_type' => 'will',
      ]
    );

    $this->assertFalse($reflex['fortune']);
    $this->assertTrue($will['fortune']);
    $this->assertCount(1, $will['consumed_effects']);
  }

  public function testBattlefieldPersistenceConsumesStatusSaveBonus(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 43,
      'definition_id' => 'spell-battlefield-persistence',
      'application_policy' => ['consume_on_use' => TRUE],
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['saving_throw'],
        'value' => 2,
        'modifier_type' => 'status',
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(43)
      ->willReturn(['expired' => 1]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $result = $service->resolve(
      'oracle',
      'reflex_save'
    );

    $this->assertSame(2, $result['value']);
    $this->assertCount(1, $result['consumed']);
  }

  public function testExcludedAgainstTargetSuppressesOnlyMatchingAttack(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-draw-ire',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['attack'],
        'value' => -2,
        'modifier_type' => 'status',
        'excluded_against_entity_ref' => 'caster',
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      0,
      $service->resolve('target', 'attack', [
        'against_entity_ref' => 'caster',
      ])['value']
    );
    $this->assertSame(
      -2,
      $service->resolve('target', 'attack', [
        'against_entity_ref' => 'ally',
      ])['value']
    );
  }

  public function testLoremastersEtudeConsumesFortuneOnSkillOnly(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 44,
      'definition_id' => 'spell-loremasters-etude',
      'application_policy' => ['consume_on_use' => TRUE],
      'value_payload' => [
        'kind' => 'roll_fortune_effect',
        'grants_fortune' => TRUE,
        'check_kinds' => ['skill'],
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(44)
      ->willReturn(['expired' => 1]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $attack = $service->resolveRollOptions(
      'ally',
      ['check_kind' => 'attack']
    );
    $skill = $service->resolveRollOptions(
      'ally',
      ['check_kind' => 'skill']
    );

    $this->assertFalse($attack['fortune']);
    $this->assertTrue($skill['fortune']);
    $this->assertCount(1, $skill['consumed_effects']);
  }

  public function testBloodWardAppliesOnlyAgainstSelectedAncestry(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-blood-ward',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['armor_class', 'saving_throw'],
        'required_context_ancestries' => ['dragon'],
        'value' => 2,
        'modifier_type' => 'status',
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      2,
      $service->resolve(
        'warded',
        'armor_class',
        ['ancestries' => ['dragon']]
      )['value']
    );
    $this->assertSame(
      2,
      $service->resolve(
        'warded',
        'reflex_save',
        ['ancestries' => ['dragon']]
      )['value']
    );
    $this->assertSame(
      0,
      $service->resolve(
        'warded',
        'armor_class',
        ['ancestries' => ['fiend']]
      )['value']
    );
  }

  public function testAngelicHaloAddsHighestStatusHealingBonusToAlliesInRange(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffectsByPayloadKind')
      ->with('healing_aura')
      ->willReturn([[
        'definition_id' => 'spell-angelic-halo',
        'source_id' => 'halo-caster',
        'value_payload' => [
          'kind' => 'healing_aura',
          'qualifying_spells' => ['heal'],
          'radius_ft' => 15,
          'recipient_team' => 'ally',
          'value_per_cast_rank' => 2,
          'modifier_type' => 'status',
        ],
      ], [
        'definition_id' => 'spell-sorcerous-potency',
        'source_id' => 'halo-caster',
        'value_payload' => [
          'kind' => 'healing_aura',
          'qualifying_spells' => ['heal'],
          'radius_ft' => 15,
          'recipient_team' => 'ally',
          'value_per_cast_rank' => 1,
          'modifier_type' => 'status',
        ],
      ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $participants = [[
      'entity_id' => 'halo-caster',
      'team' => 'player',
      'position_h3' => '8e754e64992d6df',
    ], [
      'entity_id' => 'ally',
      'team' => 'player',
      'position_h3' => H3SpatialHelper::h3GridDisk('8e754e64992d6df', 2)[1],
    ], [
      'entity_id' => 'enemy',
      'team' => 'enemy',
      'position_h3' => H3SpatialHelper::h3GridDisk('8e754e64992d6df', 1)[1],
    ]];

    $this->assertSame(
      6,
      $service->resolveHealingAuraBonus(
        'heal',
        3,
        $participants[1],
        $participants
      )
    );
    $this->assertSame(
      0,
      $service->resolveHealingAuraBonus(
        'heal',
        3,
        $participants[2],
        $participants
      )
    );
  }

  public function testAncestralMemoriesConsumesOnlySpellAttack(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 33,
      'definition_id' => 'spell-ancestral-memories-attack',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['spell_attack'],
        'value' => 1,
        'modifier_type' => 'status',
      ],
      'application_policy' => [
        'consume_on_use' => TRUE,
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(33)
      ->willReturn(['expired' => 1, 'follow_ups' => []]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      0,
      $service->resolve('caster', 'attack')['value']
    );
    $spell_attack = $service->resolve(
      'caster',
      'spell_attack'
    );
    $this->assertSame(1, $spell_attack['value']);
    $this->assertCount(1, $spell_attack['consumed']);
  }

  public function testAirBubbleReportsCanonicalBreathingSupport(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 35,
      'definition_id' => 'spell-air-bubble',
      'value_payload' => [
        'kind' => 'breathing_support',
        'allows_breathing' => TRUE,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $lifecycle->expects($this->once())
      ->method('expireTargetEffectDefinition')
      ->with('participant', 'target', 'spell-air-bubble')
      ->willReturn(1);

    $this->assertTrue($service->hasBreathingSupport('target'));
    $underwater = $service->resolveBreathingSupportLifecycle(
      'target',
      FALSE
    );
    $this->assertTrue($underwater['supported']);
    $this->assertSame([], $underwater['expired_definition_ids']);

    $surfaced = $service->resolveBreathingSupportLifecycle(
      'target',
      TRUE
    );
    $this->assertFalse($surfaced['supported']);
    $this->assertSame(
      ['spell-air-bubble'],
      $surfaced['expired_definition_ids']
    );
  }

  public function testBitOfLuckConsumesOnlyOnSavingThrow(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 34,
      'definition_id' => 'spell-bit-of-luck',
      'value_payload' => [
        'kind' => 'roll_fortune_effect',
        'grants_fortune' => TRUE,
        'check_kinds' => ['saving_throw'],
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(34)
      ->willReturn(['expired' => 1, 'follow_ups' => []]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $attack = $service->resolveRollOptions(
      'target',
      ['check_kind' => 'attack', 'misfortune' => FALSE]
    );
    $this->assertFalse($attack['fortune']);
    $this->assertArrayNotHasKey('consumed_effects', $attack);

    $save = $service->resolveRollOptions(
      'target',
      ['check_kind' => 'saving_throw', 'misfortune' => FALSE]
    );
    $this->assertTrue($save['fortune']);
    $this->assertFalse($save['fortune_misfortune_cancelled']);
    $this->assertCount(1, $save['consumed_effects']);
  }

  public function testWildingWordReturnsDirectedDamageConsequence(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 37,
      'definition_id' => 'spell-wilding-word-sickened',
      'value_payload' => [
        'kind' => 'damage_consequence_effect',
        'against_entity_ref' => 'caster',
        'condition' => 'sickened',
        'value' => 2,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $result = $service->resolveDamageConsequences(
      'animal',
      'caster',
      4
    );

    $this->assertCount(1, $result);
    $this->assertSame('sickened', $result[0]['condition']);
    $this->assertSame(2, $result[0]['value']);
    $this->assertSame(
      [],
      $service->resolveDamageConsequences(
        'animal',
        'other-caster',
        4
      )
    );
  }

  public function testShroudOfNightImpairmentIsBypassedByDarkvision(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-shroud-of-night-vision',
      'value_payload' => [
        'kind' => 'vision_impairment',
        'concealed_observers' => 'others',
        'darkvision_bypasses' => TRUE,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $normal = $service->resolveVisionImpairment('creature', FALSE);
    $this->assertTrue($normal['impaired']);
    $this->assertTrue($normal['others_concealed']);
    $this->assertFalse(
      $service->resolveVisionImpairment('creature', TRUE)['impaired']
    );
  }

  public function testWashYourLuckOnlyConsumesAgainstMisfortune(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 38,
      'definition_id' => 'spell-wash-your-luck',
      'value_payload' => [
        'kind' => 'roll_fortune_effect',
        'cancels_misfortune' => TRUE,
        'uses' => 1,
      ],
      'application_policy' => [
        'consume_on_use' => TRUE,
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(38)
      ->willReturn([
        'expired' => 1,
        'follow_ups' => [['definition_id' =>
          'spell-wash-your-luck-immunity']],
      ]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $normal = $service->resolveRollOptions(
      'caster',
      ['fortune' => FALSE, 'misfortune' => FALSE]
    );
    $this->assertFalse($normal['fortune']);
    $this->assertFalse($normal['misfortune']);
    $this->assertArrayNotHasKey('consumed_effects', $normal);

    $cancelled = $service->resolveRollOptions(
      'caster',
      ['fortune' => FALSE, 'misfortune' => TRUE]
    );
    $this->assertTrue($cancelled['fortune']);
    $this->assertTrue($cancelled['misfortune']);
    $this->assertTrue($cancelled['fortune_misfortune_cancelled']);
    $this->assertSame(
      'spell-wash-your-luck-immunity',
      $cancelled['consumed_effects'][0]['result']['follow_ups'][0]
        ['definition_id']
    );
  }

  public function testReadTheAirAddsStatusBonusToEachSocialSkill(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 39,
      'definition_id' => 'spell-read-the-air-social-checks',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => [
          'skill:deception',
          'skill:diplomacy',
          'skill:intimidation',
          'skill:performance',
        ],
        'value' => 1,
        'modifier_type' => 'status',
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    foreach ([
      'skill:deception',
      'skill:diplomacy',
      'skill:intimidation',
      'skill:performance',
    ] as $stat) {
      $this->assertSame(1, $service->resolve('caster', $stat)['value']);
    }
    $this->assertSame(
      0,
      $service->resolve('caster', 'skill:athletics')['value']
    );
  }

  public function testBullhornAddsCanonicalPerformanceStatusBonus(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 40,
      'definition_id' => 'spell-bullhorn-performance',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['skill:performance'],
        'value' => 1,
        'modifier_type' => 'status',
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      1,
      $service->resolve('caster', 'skill:performance')['value']
    );
    $this->assertSame(
      0,
      $service->resolve('caster', 'skill:intimidation')['value']
    );
  }

  public function testInfectiousEnthusiasmClaimsPerAllyCopiedOffer(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 55,
      'definition_id' => 'spell-infectious-enthusiasm-offer',
      'source_id' => 'caster',
      'value_payload' => [
        'kind' => 'observed_effect_offer',
        'copied_definition_id' =>
          'spell-infectious-enthusiasm-claimed',
        'copied_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['will_save'],
          'value' => 1,
          'modifier_type' => 'status',
        ],
      ],
    ]]);
    $lifecycle->expects($this->exactly(2))
      ->method('grantTargetEffect')
      ->willReturnCallback(function (
        array $target,
        array $source,
        array $mutation,
        array $context
      ): array {
        static $call = 0;
        $call++;
        if ($call === 1) {
          $this->assertSame('ally', $target['id']);
          $this->assertSame('caster', $source['id']);
          $this->assertSame(
            ['will_save'],
            $mutation['value_payload']['stats']
          );
          $this->assertSame(
            'start_of_turn',
            $mutation['duration']['trigger']
          );
        }
        else {
          $this->assertSame(
            'observed_cast_record',
            $mutation['value_payload']['kind']
          );
        }
        return ['id' => $call === 1 ? 88 : 89];
      });
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(55)
      ->willReturn(['expired' => 1, 'follow_ups' => []]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $result = $service->claimObservedEffect(
      'ally',
      'spell-infectious-enthusiasm-offer',
      [
        'source_actor_id' => 'caster',
        'participant_id' => 2,
        'campaign_id' => 7,
        'encounter_id' => 9,
      ]
    );

    $this->assertSame('caster', $result['source_actor_id']);
    $this->assertSame(
      'spell-infectious-enthusiasm-claimed',
      $result['definition_id']
    );
  }

  public function testObservedCastNegatesCharismaSkillCopyWhenSubjectSawIt(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 56,
      'definition_id' => 'spell-infectious-enthusiasm',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['skill:diplomacy'],
        'value' => 1,
        'modifier_type' => 'status',
        'negate_when_subject_observed_cast' => TRUE,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      0,
      $service->resolve(
        'caster',
        'skill:diplomacy',
        ['subject_observed_cast' => TRUE]
      )['value']
    );
    $this->assertSame(
      1,
      $service->resolve(
        'caster',
        'skill:diplomacy',
        ['subject_observed_cast' => FALSE]
      )['value']
    );
  }

  public function testUsesScopedActiveInstancesAndTypedStacking(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([
      [
        'definition_id' => 'goading-feint',
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['attack'],
          'value' => -2,
          'modifier_type' => 'circumstance',
          'against_entity_ref' => 'actor-1',
        ],
      ],
      [
        'definition_id' => 'other-penalty',
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['attack'],
          'value' => -3,
          'modifier_type' => 'circumstance',
          'against_entity_ref' => 'actor-1',
        ],
      ],
      [
        'definition_id' => 'different-target',
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['attack'],
          'value' => -5,
          'modifier_type' => 'status',
          'against_entity_ref' => 'actor-2',
        ],
      ],
    ]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $result = $service->resolve('enemy', 'attack', [
      'against_entity_ref' => 'actor-1',
      'weapon_type' => 'melee',
    ]);
    $this->assertSame(-3, $result['value']);
    $this->assertCount(1, $result['applied']);
    $this->assertCount(1, $result['ignored']);
  }

  public function testGenericSavingThrowStatMatchesSpecificSaveTypes(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-inspire-defense-save',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['saving_throw'],
        'value' => 1,
        'modifier_type' => 'status',
      ],
    ], [
      'definition_id' => 'spell-inspire-defense-ac',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['armor_class'],
        'value' => 1,
        'modifier_type' => 'status',
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      1,
      $service->resolve('defender', 'fortitude_save')['value']
    );
    $this->assertSame(
      1,
      $service->resolve('defender', 'armor_class')['value']
    );
  }

  public function testRequiredContextTraitFiltersSavingThrowBonus(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-inspire-courage-fear',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['saving_throw'],
        'value' => 1,
        'modifier_type' => 'status',
        'required_context_traits' => ['fear'],
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      1,
      $service->resolve('defender', 'will_save', [
        'traits' => ['fear', 'mental'],
      ])['value']
    );
    $this->assertSame(
      0,
      $service->resolve('defender', 'will_save', [
        'traits' => ['mental'],
      ])['value']
    );
  }

  public function testOneUseCheckEffectConsumesOnlyAppliedBonus(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 41,
      'definition_id' => 'spell-guidance-bonus',
      'application_policy' => [
        'consume_on_use' => TRUE,
      ],
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['skill'],
        'value' => 1,
        'modifier_type' => 'status',
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(41)
      ->willReturn(['expired' => 1, 'follow_ups' => []]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $result = $service->resolve(
      'target',
      'skill:medicine'
    );

    $this->assertSame(1, $result['value']);
    $this->assertCount(1, $result['consumed']);
  }

  public function testConsumeTargetUseReturnsCanonicalAidPreparation(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 42,
      'source_id' => 'caster',
      'definition_id' => 'spell-uplifting-overture',
      'application_policy' => [
        'consume_on_use' => TRUE,
      ],
      'value_payload' => [
        'kind' => 'aid_preparation',
        'skill' => 'skill',
        'failure_becomes_success' => TRUE,
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(42)
      ->willReturn(['expired' => 1, 'follow_ups' => []]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $payload = $service->consumeTargetUse(
      'ally',
      'aid_preparation',
      ['source_id' => 'caster']
    );

    $this->assertSame('caster', $payload['source_id']);
    $this->assertSame('skill', $payload['skill']);
  }

  public function testReadsCanonicalRestrictedActionPayload(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 43,
      'definition_id' => 'spell-allegro',
      'value_payload' => [
        'kind' => 'restricted_action_pool',
        'allowed_scopes' => ['strike', 'stride', 'step'],
        'remaining' => 1,
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $payloads = $service->activeTargetPayloads(
      'ally',
      'restricted_action_pool'
    );

    $this->assertSame(
      ['strike', 'stride', 'step'],
      $payloads[0]['allowed_scopes']
    );
  }

  public function testUnarmedDamageModifierOnlyAppliesToUnarmedWeapon(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 44,
      'definition_id' => 'spell-boost-eidolon',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['unarmed_damage'],
        'value' => 4,
        'modifier_type' => 'status',
      ],
    ]]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $this->assertSame(
      4,
      $service->resolve('eidolon', 'damage', [
        'weapon_category' => 'unarmed',
      ])['value']
    );
    $this->assertSame(
      0,
      $service->resolve('eidolon', 'damage', [
        'weapon_category' => 'weapon',
      ])['value']
    );
  }

}
