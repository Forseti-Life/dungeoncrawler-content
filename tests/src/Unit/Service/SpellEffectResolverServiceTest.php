<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\DeityService;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\EffectApplicationService;
use Drupal\dungeoncrawler_content\Service\EffectMutationContractService;
use Drupal\dungeoncrawler_content\Service\EffectTargetAdapterRegistryService;
use Drupal\dungeoncrawler_content\Service\GmSpellAdjudicationService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\RoomChatService;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use Drupal\Core\Database\Connection;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 * @group reaction
 */
class SpellEffectResolverServiceTest extends TestCase {

  public function testAccessLoreBindsSelectedSkillAndSpellcastingModifier(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'access_lore',
      'mutations' => [[
        'kind' => 'modifier_effect',
        'target_scopes' => ['participant'],
        'definition_id' => 'spell-access-lore',
        'application_policy' => [
          'apply_to_source' => TRUE,
        ],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'runtime_bindings' => [
            'lore_skill' => 'lore_skill',
          ],
          'dynamic_skill_stat' => TRUE,
          'value_formula' => 'level_plus_proficiency_bonus',
        ],
      ]],
    ];

    $result = $service->resolveBatch(
      9,
      'caster',
      [],
      $spell,
      3,
      20,
      0,
      1,
      NULL,
      NULL,
      [
        'lore_skill' => 'Warfare Lore',
        'level' => 7,
        'spellcasting_proficiency_bonus' => 6,
      ]
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(['skill:warfare_lore'], $mutation['value_payload']['stats']);
    $this->assertSame(13, $mutation['value_payload']['value']);
    $this->assertArrayNotHasKey('runtime_bindings', $mutation['value_payload']);
    $this->assertArrayNotHasKey('dynamic_skill_stat', $mutation['value_payload']);
    $this->assertArrayNotHasKey('value_formula', $mutation['value_payload']);
  }

  public function testAttackThenSaveCriticalHitWorsensEnfeebleOutcome(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target","fortitude_save":0}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->with(20)->willReturn(10);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'ray_of_enfeeblement',
        'name' => 'Ray of Enfeeblement',
        'requires_attack_roll' => TRUE,
        'save_after_successful_attack' => TRUE,
        'critical_attack_worsens_save_one_degree' => TRUE,
        'save_type' => 'fortitude',
        'duration' => '1 minute',
        'conditions_caused' => ['enfeebled'],
        'effects' => [
          'outcomes' => [
            'Critical Success' => 'The target is unaffected.',
            'Success' => 'The target becomes enfeebled 1.',
            'Failure' => 'The target becomes enfeebled 2.',
            'Critical Failure' => 'The target becomes enfeebled 3.',
          ],
        ],
      ],
      1,
      15,
      8,
      2,
      NULL,
      [
        'roll' => 20,
        'total' => 30,
        'degree' => 'critical_success',
      ]
    );

    $target = $result['target_results'][0];
    $this->assertSame('critical_failure', $target['degree']);
    $this->assertSame(
      'critical_success',
      $target['roll_policy']['spell_attack_degree']
    );
    $condition = array_values(array_filter(
      $target['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'condition_apply'
    ))[0];
    $this->assertSame('enfeebled', $condition['condition']);
    $this->assertSame(3, $condition['value']);
  }

  public function testAgonizingDespairHeightensDamageAndFrightenedBySaveDegree(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'will' => 0,
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'agonizing_despair',
        'rank' => 3,
        'save_type' => 'will',
        'damage' => [[
          'formula' => '4d6',
          'type' => 'mental',
        ]],
        'heightened_scaling' => [[
          'type' => 'step',
          'step' => 1,
          'text' => 'Increase the damage by 2d6.',
        ]],
        'effects' => ['outcomes' => [
          'Success' => 'The target takes half damage and becomes frightened 1.',
          'Failure' => 'The target takes full damage and becomes frightened 2.',
          'Critical Failure' => 'The target takes double damage and becomes frightened 3.',
        ]],
        'mutations' => [[
          'kind' => 'condition_apply',
          'condition' => 'frightened',
          'value' => 1,
          'degree' => 'success',
        ], [
          'kind' => 'condition_apply',
          'condition' => 'frightened',
          'value' => 2,
          'degree' => 'failure',
        ], [
          'kind' => 'condition_apply',
          'condition' => 'frightened',
          'value' => 3,
          'degree' => 'critical_failure',
        ]],
      ],
      4,
      15,
      0,
      2
    );

    $target = $result['target_results'][0];
    $this->assertSame('critical_failure', $target['degree']);
    $this->assertSame(12, $result['damage']);
    $conditions = array_values(array_filter(
      $target['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'condition_apply'
    ));
    $this->assertCount(1, $conditions);
    $this->assertSame('frightened', $conditions[0]['condition']);
    $this->assertSame(3, $conditions[0]['value']);
  }

  public function testAncestralDefenseQueuesWillFortuneAndAncestorAdjudication(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'oracle',
        'entity_ref' => '{"entity_id":"oracle"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'oracle',
      [],
      [
        'id' => 'ancestral_defense',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-ancestral-defense',
          'application_policy' => [
            'apply_to_source' => TRUE,
            'consume_on_use' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'roll_fortune_effect',
            'grants_fortune' => TRUE,
            'check_kinds' => ['saving_throw'],
            'save_types' => ['will'],
          ],
        ], [
          'kind' => 'gm_adjudication',
          'application_policy' => ['apply_to_source' => TRUE],
          'value_payload' => [
            'adjudication_type' => 'oracle_predominant_ancestor',
            'gm_prompt' => 'Resolve the predominant ancestor.',
          ],
        ]],
      ],
      3,
      20,
      0,
      0
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame(
      ['effect_instance_upsert', 'gm_adjudication'],
      array_column($mutations, 'kind')
    );
    $this->assertSame(
      ['will'],
      $mutations[0]['value_payload']['save_types']
    );
  }

  public function testAqueousOrbBindsSustainedAreaOriginAndAdjudication(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      [],
      [
        'id' => 'aqueous_orb',
        'duration' => 'sustained up to 1 minute',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-aqueous-orb',
          'application_policy' => [
            'apply_to_source' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'sustained_movable_area',
            'shape' => 'sphere',
            'diameter_ft' => 10,
            'max_movement_ft' => 10,
            'runtime_bindings' => [
              'center_hex' => 'target_hex',
            ],
          ],
          'sustain_repeat' => TRUE,
        ], [
          'kind' => 'gm_adjudication',
          'application_policy' => ['apply_to_source' => TRUE],
          'value_payload' => [
            'adjudication_type' => 'aqueous_orb_resolution',
            'gm_prompt' => 'Resolve the orb.',
          ],
          'sustain_repeat' => TRUE,
        ]],
      ],
      3,
      20,
      0,
      2,
      NULL,
      NULL,
      [
        'target_hex' => ['q' => 4, 'r' => -1],
      ]
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame(
      ['q' => 4, 'r' => -1],
      $mutations[0]['value_payload']['center_hex']
    );
    $this->assertSame(10, $mutations[0]['value_payload']['max_movement_ft']);
    $this->assertTrue($mutations[0]['sustain_repeat']);
    $this->assertSame('gm_adjudication', $mutations[1]['kind']);
  }

  public function testArmorOfBonesBuildsRankScaledTypedResistance(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'oracle',
        'entity_ref' => '{"entity_id":"oracle"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'oracle',
      [],
      [
        'id' => 'armor_of_bones',
        'mutations' => [[
          'kind' => 'modifier_effect',
          'definition_id' => 'spell-armor-of-bones',
          'application_policy' => ['apply_to_source' => TRUE],
          'base_rank' => 3,
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => [
              'resistance:cold',
              'resistance:electricity',
              'resistance:fire',
              'resistance:piercing',
              'resistance:slashing',
            ],
            'base_value' => 3,
            'value_formula' => 'base_plus_one_per_rank',
          ],
        ]],
      ],
      6,
      20,
      0,
      1
    );

    $payload = $result['target_results'][0]['mutations'][0]['value_payload'];
    $this->assertSame(6, $payload['value']);
    $this->assertContains('resistance:piercing', $payload['stats']);
    $this->assertContains('resistance:fire', $payload['stats']);
    $this->assertArrayNotHasKey('value_formula', $payload);
  }

  public function testBattlefieldPersistenceQueuesConsumableSaveBonusAndAdjudication(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'oracle',
        'entity_ref' => '{"entity_id":"oracle"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'oracle',
      [],
      [
        'id' => 'battlefield_persistence',
        'mutations' => [[
          'kind' => 'modifier_effect',
          'definition_id' => 'spell-battlefield-persistence',
          'application_policy' => [
            'apply_to_source' => TRUE,
            'consume_on_use' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['saving_throw'],
            'value' => 2,
            'modifier_type' => 'status',
          ],
        ], [
          'kind' => 'gm_adjudication',
          'application_policy' => ['apply_to_source' => TRUE],
          'value_payload' => [
            'adjudication_type' => 'battlefield_persistence_incapacitation',
            'gm_prompt' => 'Apply the +2 incapacitation level.',
          ],
        ]],
      ],
      3,
      20,
      0,
      0
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame(2, $mutations[0]['value_payload']['value']);
    $this->assertTrue(
      $mutations[0]['application_policy']['consume_on_use']
    );
    $this->assertSame('gm_adjudication', $mutations[1]['kind']);
  }

  public function testRankOneSpeedSpellsUseSharedSpeedModifierPath(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $fleet = $service->resolveBatch(
      9,
      'caster',
      [],
      [
        'id' => 'fleet_step',
        'mutations' => [[
          'kind' => 'modifier_effect',
          'application_policy' => ['apply_to_source' => TRUE],
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['speed'],
            'value' => 30,
            'modifier_type' => 'status',
          ],
        ]],
      ],
      1,
      15,
      0,
      2
    );
    $tailwind = $service->resolveBatch(
      9,
      'caster',
      [],
      [
        'id' => 'longstrider',
        'mutations' => [[
          'kind' => 'modifier_effect',
          'application_policy' => ['apply_to_source' => TRUE],
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 3600],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['speed'],
            'value' => 10,
            'modifier_type' => 'status',
          ],
          'rank_overrides' => [[
            'minimum_rank' => 2,
            'duration' => [
              'type' => 'fixed_seconds',
              'seconds' => 28800,
            ],
          ]],
        ]],
      ],
      2,
      15,
      0,
      2
    );

    $fleet_mutation = $fleet['target_results'][0]['mutations'][0];
    $tailwind_mutation = $tailwind['target_results'][0]['mutations'][0];
    $this->assertSame(30, $fleet_mutation['value_payload']['value']);
    $this->assertSame(60, $fleet_mutation['duration']['seconds']);
    $this->assertSame(10, $tailwind_mutation['value_payload']['value']);
    $this->assertSame(28800, $tailwind_mutation['duration']['seconds']);
  }

  public function testForceBarrageUsesActionAndRankMissileScaling(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'magic_missile',
        'rank' => 1,
        'damage' => [[
          'formula' => '1d4+1',
          'type' => 'force',
        ]],
      ],
      3,
      15,
      0,
      3
    );

    $this->assertSame(12, $result['damage']);
    $this->assertSame(12, $result['damage_packets'][0]['amount']);
  }

  public function testHealAnimalAndSootheUseSharedHealingPrimitives(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $heal_animal = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'heal_animal',
        'healing' => ['formula' => '1d8'],
        'heightened_scaling' => [[
          'type' => 'step',
          'step' => 1,
          'text' => 'The amount of healing increases by 1d8.',
        ]],
      ],
      2,
      15,
      0,
      1
    );
    $soothe = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'soothe',
        'healing' => ['formula' => '1d10+4'],
        'heightened_scaling' => [[
          'type' => 'step',
          'step' => 1,
          'text' => 'The amount of healing increases by 1d10+4.',
        ]],
        'mutations' => [[
          'kind' => 'modifier_effect',
          'definition_id' => 'spell-soothe',
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['saving_throw'],
            'value' => 2,
            'modifier_type' => 'status',
            'required_context_traits' => ['mental'],
          ],
        ]],
      ],
      2,
      15,
      0,
      2
    );

    $this->assertSame(2, $heal_animal['healing']);
    $this->assertSame(10, $soothe['healing']);
    $modifier = array_values(array_filter(
      $soothe['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'modifier_effect'
    ))[0];
    $this->assertSame(
      ['mental'],
      $modifier['value_payload']['required_context_traits']
    );
  }

  public function testConcordantChoirUsesSharedDamageScaling(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
        'position_q' => 0,
        'position_r' => 0,
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'position_q' => 4,
        'position_r' => 0,
        'fortitude' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $choir = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'concordant_choir',
        'rank' => 1,
        'save_type' => 'basic_fortitude',
        'damage' => [[
          'formula' => '2d4',
          'type' => 'sonic',
        ]],
        'heightened_scaling' => [[
          'type' => 'step',
          'step' => 1,
          'text' => 'The damage increases by 2d4.',
        ]],
      ],
      2,
      15,
      0,
      2
    );
    $this->assertSame(8, $choir['damage']);
  }

  public function testTempestSurgeAndForceFangUseSharedDamagePrimitives(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'reflex' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $tempest = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'tempest_surge',
        'rank' => 1,
        'save_type' => 'basic_reflex',
        'damage' => [[
          'formula' => '1d12',
          'type' => 'electricity',
        ]],
        'heightened_scaling' => [[
          'type' => 'step',
          'step' => 1,
          'text' => 'The initial damage increases by 1d12.',
        ]],
        'mutations' => [[
          'kind' => 'condition_apply',
          'condition' => 'clumsy',
          'value' => 2,
          'degree' => 'critical_failure',
        ], [
          'kind' => 'persistent_damage',
          'condition' => 'persistent_damage_electricity',
          'damage_type' => 'electricity',
          'degree' => 'critical_failure',
          'base_rank' => 1,
          'base_amount' => 1,
          'amount_formula' => 'base_plus_one_per_rank',
        ]],
      ],
      2,
      15,
      0,
      2
    );
    $fang = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'force_fang',
        'rank' => 1,
        'damage' => [[
          'formula' => '1d4+1',
          'type' => 'force',
        ]],
        'heightened_scaling' => [[
          'type' => 'step',
          'step' => 2,
          'text' => 'The damage increases by 1d4+1.',
        ]],
      ],
      3,
      15,
      0,
      1
    );

    $this->assertSame(4, $tempest['damage']);
    $tempest_mutations = $tempest['target_results'][0]['mutations'];
    $persistent = array_values(array_filter(
      $tempest_mutations,
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'persistent_damage'
    ))[0];
    $this->assertSame(2, $persistent['amount']);
    $this->assertSame(4, $fang['damage']);
  }

  public function testRankOneIllusionsUseSharedSensoryState(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $ventriloquism = $service->resolveBatch(
      9,
      'caster',
      [],
      [
        'id' => 'ventriloquism',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'application_policy' => ['apply_to_source' => TRUE],
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 600],
          'value_payload' => [
            'kind' => 'sensory_illusion',
            'sense' => 'hearing',
            'runtime_bindings' => ['disbelief_dc' => 'spell_dc'],
          ],
          'rank_overrides' => [[
            'minimum_rank' => 2,
            'duration' => ['type' => 'fixed_seconds', 'seconds' => 3600],
          ]],
        ]],
      ],
      2,
      21,
      0,
      2,
      NULL,
      NULL,
      ['spell_dc' => 21]
    );
    $object = $service->resolveBatch(
      9,
      'caster',
      [[
        'scope' => 'hex',
        'id' => '4:0',
      ]],
      [
        'id' => 'illusory_object',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['hex'],
          'value_payload' => [
            'kind' => 'sensory_illusion',
            'senses' => ['sight'],
            'runtime_bindings' => [
              'illusion_description' => 'illusion_description',
              'disbelief_dc' => 'spell_dc',
            ],
          ],
        ]],
      ],
      1,
      21,
      0,
      2,
      NULL,
      NULL,
      [
        'illusion_description' => 'a silent stone fountain',
        'spell_dc' => 21,
      ]
    );

    $voice = $ventriloquism['target_results'][0]['mutations'][0];
    $image = $object['target_results'][0]['mutations'][0];
    $this->assertSame(3600, $voice['duration']['seconds']);
    $this->assertSame(21, $voice['value_payload']['disbelief_dc']);
    $this->assertSame(
      'a silent stone fountain',
      $image['value_payload']['illusion_description']
    );
  }

  public function testMendingAndItemFacadeUseSharedObjectPaths(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $mending = $service->resolveBatch(
      9,
      'caster',
      [['scope' => 'object', 'id' => 'door']],
      [
        'id' => 'mending',
        'mutations' => [[
          'kind' => 'durability',
          'target_scopes' => ['item', 'object'],
          'amount_formula' => 'five_times_cast_rank',
        ]],
      ],
      3,
      15,
      0,
      10
    );
    $facade = $service->resolveBatch(
      9,
      'caster',
      [['scope' => 'item', 'id' => 'sword']],
      [
        'id' => 'item_facade',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['item', 'object'],
          'definition_id' => 'spell-item-facade',
          'value_payload' => [
            'kind' => 'sensory_illusion',
            'runtime_bindings' => [
              'facade_appearance' => 'facade_appearance',
              'disbelief_dc' => 'spell_dc',
            ],
            'runtime_input_options' => [
              'facade_appearance' => ['decrepit', 'perfect'],
            ],
          ],
        ]],
      ],
      1,
      18,
      0,
      2,
      NULL,
      NULL,
      [
        'facade_appearance' => 'perfect',
        'spell_dc' => 18,
      ]
    );

    $this->assertSame(
      15,
      $mending['target_results'][0]['mutations'][0]['amount']
    );
    $payload = $facade['target_results'][0]['mutations'][0]
      ['value_payload'];
    $this->assertSame('perfect', $payload['facade_appearance']);
    $this->assertSame(18, $payload['disbelief_dc']);
  }

  public function testRankOneDivinationsUseSharedGmAdjudicationPath(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $alignment = $service->resolveBatch(
      9,
      'caster',
      [],
      [
        'id' => 'detect_alignment',
        'mutations' => [[
          'kind' => 'gm_adjudication',
          'application_policy' => ['apply_to_source' => TRUE],
          'value_payload' => [
            'adjudication_type' => 'detect_alignment',
          ],
        ]],
      ],
      1,
      18,
      0,
      2
    );
    $poison = $service->resolveBatch(
      9,
      'caster',
      [['scope' => 'item', 'id' => 'cup']],
      [
        'id' => 'detect_poison',
        'mutations' => [[
          'kind' => 'inspect',
          'target_scopes' => ['item', 'object', 'participant'],
          'inspection_type' => 'poison',
          'rank_overrides' => [[
            'minimum_rank' => 2,
            'include_details' => TRUE,
          ]],
        ]],
      ],
      2,
      18,
      0,
      2
    );
    $fate = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'read_fate',
        'mutations' => [[
          'kind' => 'gm_adjudication',
          'target_scopes' => ['participant'],
          'value_payload' => [
            'adjudication_type' => 'read_fate',
          ],
        ], [
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-read-fate-immunity',
          'target_scopes' => ['participant'],
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 86400,
          ],
          'value_payload' => [
            'kind' => 'temporary_immunity',
          ],
        ]],
      ],
      1,
      18,
      0,
      1
    );

    $this->assertSame(
      'detect_alignment',
      $alignment['target_results'][0]['mutations'][0]
        ['value_payload']['adjudication_type']
    );
    $this->assertSame(
      'poison',
      $poison['target_results'][0]['mutations'][0]
        ['inspection_type']
    );
    $this->assertTrue(
      $poison['target_results'][0]['mutations'][0]
        ['include_details']
    );
    $this->assertSame(
      86400,
      $fate['target_results'][0]['mutations'][1]
        ['duration']['seconds']
    );
  }

  public function testNecromancersGenerosityHealsControlledUndeadMinion(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => json_encode([
          'entity_id' => 'caster',
          'character_id' => 44,
        ], JSON_THROW_ON_ERROR),
      ], [
        'id' => 2,
        'entity_id' => 'minion',
        'entity_ref' => json_encode([
          'entity_id' => 'minion',
          'traits' => ['undead'],
          'owner_character_id' => 44,
          'permanent_controlled_by_source' => TRUE,
        ], JSON_THROW_ON_ERROR),
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['minion'],
      [
        'id' => 'necromancers_generosity',
        'healing_target_policy' => 'undead',
        'healing' => ['formula' => '1d8+4'],
        'target_preconditions' => [
          'required_traits' => ['undead'],
          'ownership' => 'permanently_controlled_by_source',
        ],
        'heightened_scaling' => [[
          'type' => 'step',
          'step' => 1,
          'text' => 'The amount of healing increases by 1d8+4.',
        ]],
        'mutations' => [[
          'kind' => 'modifier_effect',
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['saving_throw'],
            'value' => 2,
            'required_context_traits' => ['positive'],
          ],
        ]],
      ],
      2,
      18,
      0,
      2
    );

    $this->assertSame(10, $result['healing']);
    $modifier = array_values(array_filter(
      $result['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'modifier_effect'
    ))[0];
    $this->assertSame(
      ['positive'],
      $modifier['value_payload']['required_context_traits']
    );
  }

  public function testTouchOfObedienceUsesSaveDegreeConditionDurations(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'will' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'touch_of_obedience',
        'save_type' => 'will',
        'mutations' => [[
          'kind' => 'condition_apply',
          'condition' => 'stupefied',
          'value' => 1,
          'degree' => 'success',
          'duration' => ['type' => 'turn_end', 'remaining' => 1],
        ], [
          'kind' => 'condition_apply',
          'condition' => 'stupefied',
          'value' => 1,
          'degree' => 'failure',
          'duration' => ['type' => 'rounds', 'remaining' => 1],
        ], [
          'kind' => 'condition_apply',
          'condition' => 'stupefied',
          'value' => 1,
          'degree' => 'critical_failure',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 60,
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame('stupefied', $mutation['condition']);
    $this->assertSame(1, $mutation['value']);
    $this->assertSame(60, $mutation['duration']['seconds']);
  }

  public function testDrawIreBindsAttackPenaltyExcludingCaster(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'will' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'draw_ire',
        'rank' => 1,
        'save_type' => 'will',
        'damage' => [[
          'formula' => '1d10',
          'type' => 'mental',
        ]],
        'effects' => ['outcomes' => [
          'Success' => 'The target takes half damage and the penalty.',
          'Failure' => 'The target takes full damage and the penalty.',
          'Critical Failure' => 'The target takes double damage.',
        ]],
        'mutations' => [[
          'kind' => 'modifier_effect',
          'degree' => 'critical_failure',
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['attack'],
            'value' => -2,
            'modifier_type' => 'status',
            'runtime_bindings' => [
              'excluded_against_entity_ref' => 'actor_id',
            ],
          ],
        ]],
      ],
      1,
      15,
      0,
      2,
      NULL,
      NULL,
      ['actor_id' => 'caster']
    );

    $this->assertSame(2, $result['damage']);
    $mutation = $result['target_results'][0]['mutations'][1];
    $this->assertSame(-2, $mutation['value_payload']['value']);
    $this->assertSame(
      'caster',
      $mutation['value_payload']['excluded_against_entity_ref']
    );
  }

  public function testDazzlingFlashUsesSaveConditionDurations(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'fortitude' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'dazzling_flash',
        'save_type' => 'fortitude',
        'mutations' => [[
          'kind' => 'condition_apply',
          'condition' => 'blinded',
          'value' => 1,
          'degree' => 'critical_failure',
          'duration' => ['type' => 'rounds', 'remaining' => 1],
        ], [
          'kind' => 'condition_apply',
          'condition' => 'dazzled',
          'value' => 1,
          'degree' => 'critical_failure',
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 3600],
        ]],
      ],
      1,
      15,
      0,
      2
    );

    $conditions = $result['target_results'][0]['mutations'];
    $this->assertSame(
      ['blinded', 'dazzled'],
      array_column($conditions, 'condition')
    );
    $this->assertSame(1, $conditions[0]['duration']['remaining']);
    $this->assertSame(3600, $conditions[1]['duration']['seconds']);
  }

  public function testCreateWaterSpawnsOneDayConsumableWater(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      [],
      [
        'id' => 'create_water',
        'mutations' => [[
          'kind' => 'transient_item_spawn',
          'application_policy' => [
            'apply_to_source' => TRUE,
            'replace_source_definition' => TRUE,
          ],
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 86400,
          ],
          'value_payload' => [
            'source_definition' => 'spell:create_water',
            'max_uses' => 1,
            'consume_on_use' => TRUE,
            'item' => [
              'id' => 'created_water',
              'name' => 'Conjured Water',
              'liquid_volume_gallons' => 2,
            ],
          ],
        ]],
      ],
      1,
      15,
      0,
      2
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame('transient_item_spawn', $mutation['kind']);
    $this->assertSame(86400, $mutation['duration']['seconds']);
    $this->assertSame(
      2,
      $mutation['value_payload']['item']['liquid_volume_gallons']
    );
    $this->assertTrue($mutation['value_payload']['consume_on_use']);
  }

  public function testHarmDamagesLivingAndHealsUndeadByTrait(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'living',
        'entity_ref' => '{"entity_id":"living","traits":["living"]}',
        'fortitude' => 0,
      ], [
        'id' => 3,
        'entity_id' => 'undead',
        'entity_ref' => '{"entity_id":"undead","traits":["undead"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'harm',
      'rank' => 1,
      'healing_target_policy' => 'undead',
      'healing' => ['formula' => '1d8'],
      'healing_flat_bonus_per_rank' => 0,
      'damage' => [[
        'formula' => '1d8',
        'type' => 'negative',
        'required_target_traits' => ['living'],
      ]],
      'target_trait_save_types' => [[
        'required_traits' => ['living'],
        'save_type' => 'basic_fortitude',
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 1,
        'text' => 'The amount of healing or damage increases by 1d8.',
      ]],
    ];

    $living = $service->resolveBatch(
      9, 'caster', ['living'], $spell, 2, 15, 0, 1
    );
    $undead = $service->resolveBatch(
      9, 'caster', ['undead'], $spell, 2, 15, 0, 1
    );

    $this->assertSame(
      'critical_failure',
      $living['target_results'][0]['degree']
    );
    $this->assertSame(4, $living['damage']);
    $this->assertSame(0, $living['healing']);
    $this->assertSame(0, $undead['damage']);
    $this->assertSame(2, $undead['healing']);
  }

  public function testMudPitCreatesDifficultTerrainOverlay(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      [[
        'scope' => 'hex',
        'id' => '3:1',
      ]],
      [
        'id' => 'mud_pit',
        'mutations' => [[
          'kind' => 'terrain_overlay',
          'target_scopes' => ['hex'],
          'definition_id' => 'spell-mud-pit',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 60,
          ],
          'value_payload' => [
            'kind' => 'terrain_overlay',
            'overlay' => 'mud',
            'difficult_terrain' => TRUE,
          ],
        ]],
      ],
      1,
      15,
      0,
      3
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame('terrain_overlay', $mutation['kind']);
    $this->assertSame('mud', $mutation['value_payload']['overlay']);
    $this->assertTrue(
      $mutation['value_payload']['difficult_terrain']
    );
    $this->assertSame(60, $mutation['duration']['seconds']);
  }

  public function testMindlinkBindsOneTimeTransferWithoutChannelState(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'mindlink',
        'runtime_inputs' => [[
          'key' => 'mindlink_message',
          'required' => TRUE,
        ]],
        'mutations' => [[
          'kind' => 'gm_adjudication',
          'target_scopes' => ['participant'],
          'value_payload' => [
            'adjudication_type' => 'mindlink_transfer',
            'runtime_inputs' => [[
              'key' => 'mindlink_message',
              'required' => TRUE,
            ]],
          ],
        ]],
      ],
      1,
      15,
      0,
      2,
      NULL,
      NULL,
      ['mindlink_message' => 'The west stair is trapped.']
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame('gm_adjudication', $mutation['kind']);
    $this->assertSame(
      'mindlink_transfer',
      $mutation['value_payload']['adjudication_type']
    );
    $this->assertArrayNotHasKey('channel_state', $mutation);
  }

  public function testLoremastersEtudeCreatesOneUseSkillFortune(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'bard',
        'entity_ref' => '{"entity_id":"bard"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"entity_id":"ally"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'bard',
      ['ally'],
      [
        'id' => 'loremasters_etude',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-loremasters-etude',
          'application_policy' => ['consume_on_use' => TRUE],
          'value_payload' => [
            'kind' => 'roll_fortune_effect',
            'grants_fortune' => TRUE,
            'check_kinds' => ['skill'],
            'uses' => 1,
          ],
        ]],
      ],
      1,
      15,
      0,
      0
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(
      ['skill'],
      $mutation['value_payload']['check_kinds']
    );
    $this->assertTrue(
      $mutation['application_policy']['consume_on_use']
    );
    $this->assertSame(1, $mutation['value_payload']['uses']);
  }

  public function testSoothingWordsBuildsTypedWillBonusesAndCounteract(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"entity_id":"ally"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'cleric',
      ['ally'],
      [
        'id' => 'soothing_words',
        'rank' => 1,
        'mutations' => [[
          'kind' => 'modifier_effect',
          'definition_id' => 'spell-soothing-words-will',
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['will_save'],
            'value' => 1,
            'modifier_type' => 'status',
          ],
          'rank_overrides' => [[
            'minimum_rank' => 5,
            'value_payload' => ['value' => 2],
          ]],
        ], [
          'kind' => 'modifier_effect',
          'definition_id' => 'spell-soothing-words-emotion',
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['will_save'],
            'value' => 2,
            'modifier_type' => 'status',
            'required_context_traits' => ['emotion'],
          ],
          'rank_overrides' => [[
            'minimum_rank' => 5,
            'value_payload' => ['value' => 3],
          ]],
        ], [
          'kind' => 'gm_adjudication',
          'value_payload' => [
            'adjudication_type' => 'soothing_words_counteract',
          ],
        ]],
      ],
      5,
      20,
      0,
      1
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame(2, $mutations[0]['value_payload']['value']);
    $this->assertSame(3, $mutations[1]['value_payload']['value']);
    $this->assertSame(
      ['emotion'],
      $mutations[1]['value_payload']['required_context_traits']
    );
    $this->assertSame('gm_adjudication', $mutations[2]['kind']);
  }

  public function testAntHaulBuildsEightHourBulkThresholdBonuses(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'porter',
        'entity_ref' => '{"entity_id":"porter"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['porter'],
      [
        'id' => 'ant_haul',
        'rank' => 1,
        'mutations' => [[
          'kind' => 'modifier_effect',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-ant-haul-encumbered',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 28800,
          ],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['bulk_encumbered'],
            'value' => 3,
            'modifier_type' => 'untyped',
          ],
        ], [
          'kind' => 'modifier_effect',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-ant-haul-maximum',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 28800,
          ],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['bulk_maximum'],
            'value' => 6,
            'modifier_type' => 'untyped',
          ],
        ]],
      ],
      1,
      20,
      0,
      1
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertCount(2, $mutations);
    $this->assertSame(['bulk_encumbered'], $mutations[0]['value_payload']['stats']);
    $this->assertSame(3, $mutations[0]['value_payload']['value']);
    $this->assertSame(28800, $mutations[0]['duration']['seconds']);
    $this->assertSame(['bulk_maximum'], $mutations[1]['value_payload']['stats']);
    $this->assertSame(6, $mutations[1]['value_payload']['value']);
    $this->assertSame(28800, $mutations[1]['duration']['seconds']);
  }

  public function testTouchOfUndeathBuildsDegreeSpecificHealingSuppression(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
      ], [
        'id' => 2,
        'entity_id' => 'living-target',
        'entity_ref' => '{"entity_id":"living-target"}',
        'fortitude' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnOnConsecutiveCalls(6, 1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'touch_of_undeath',
      'rank' => 1,
      'save_type' => 'fortitude',
      'mutations' => [[
        'kind' => 'modifier_effect',
        'degree' => 'failure',
        'definition_id' => 'spell-touch-of-undeath-healing',
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'value_payload' => [
          'kind' => 'healing_multiplier',
          'multiplier' => 0.5,
          'healing_traits' => ['positive'],
        ],
      ], [
        'kind' => 'modifier_effect',
        'degree' => 'critical_failure',
        'definition_id' => 'spell-touch-of-undeath-healing',
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
        'value_payload' => [
          'kind' => 'healing_multiplier',
          'multiplier' => 0.5,
          'healing_traits' => ['positive'],
        ],
      ]],
    ];

    $failure = $service->resolveBatch(
      9,
      'cleric',
      ['living-target'],
      $spell,
      1,
      15,
      0,
      1
    );
    $critical = $service->resolveBatch(
      9,
      'cleric',
      ['living-target'],
      $spell,
      1,
      15,
      0,
      1
    );

    $failure_mutations =
      $failure['target_results'][0]['mutations'];
    $critical_mutations =
      $critical['target_results'][0]['mutations'];
    $this->assertCount(1, $failure_mutations);
    $this->assertSame(
      1,
      $failure_mutations[0]['duration']['remaining']
    );
    $this->assertSame(
      0.5,
      $failure_mutations[0]['value_payload']['multiplier']
    );
    $this->assertCount(1, $critical_mutations);
    $this->assertSame(
      60,
      $critical_mutations[0]['duration']['seconds']
    );
  }

  public function testLayOnHandsBranchesLivingHealingAndUndeadPenalty(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'champion',
        'entity_ref' => '{"entity_id":"champion","traits":["living"]}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"entity_id":"ally","traits":["living"]}',
      ], [
        'id' => 3,
        'entity_id' => 'undead',
        'entity_ref' => '{"entity_id":"undead","traits":["undead"]}',
        'fortitude' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $sides): int => $sides === 20 ? 1 : 3
      );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'lay_on_hands',
      'rank' => 1,
      'healing' => ['formula' => '6'],
      'target_trait_save_types' => [[
        'required_traits' => ['undead'],
        'save_type' => 'basic_fortitude',
      ]],
      'damage' => [[
        'formula' => '1d6',
        'type' => 'positive',
        'required_target_traits' => ['undead'],
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 1,
        'text' => 'The amount of healing increases by 6, and the damage increases by 1d6.',
      ]],
      'mutations' => [[
        'kind' => 'modifier_effect',
        'target_roles' => ['ally'],
        'branch_target_traits' => ['living'],
        'definition_id' => 'spell-lay-on-hands-ac',
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['ac'],
          'value' => 2,
          'modifier_type' => 'status',
        ],
      ], [
        'kind' => 'modifier_effect',
        'degree' => 'critical_failure',
        'branch_target_traits' => ['undead'],
        'definition_id' => 'spell-lay-on-hands-ac',
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['ac'],
          'value' => -2,
          'modifier_type' => 'status',
        ],
      ]],
    ];

    $living = $service->resolveBatch(
      9,
      'champion',
      [['scope' => 'participant', 'id' => 'ally', 'target_role' => 'ally']],
      $spell,
      2,
      15,
      0,
      1
    );
    $undead = $service->resolveBatch(
      9,
      'champion',
      ['undead'],
      $spell,
      1,
      15,
      0,
      1
    );

    $this->assertSame(12, $living['healing']);
    $living_ac = array_values(array_filter(
      $living['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['definition_id'] ?? '') === 'spell-lay-on-hands-ac'
    ));
    $undead_ac = array_values(array_filter(
      $undead['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['definition_id'] ?? '') === 'spell-lay-on-hands-ac'
    ));
    $this->assertCount(1, $living_ac);
    $this->assertSame(
      2,
      $living_ac[0]['value_payload']['value']
    );
    $this->assertSame(6, $undead['damage']);
    $this->assertCount(1, $undead_ac);
    $this->assertSame(
      -2,
      $undead_ac[0]['value_payload']['value']
    );
  }

  public function testWakingNightmareWakesAndTerrifiesAnUnconsciousTarget(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
      ], [
        'id' => 2,
        'entity_id' => 'sleeper',
        'entity_ref' => '{"entity_id":"sleeper"}',
        'will' => 0,
      ]],
    ]);
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('hasCondition')
      ->willReturnCallback(
        static fn(int $participant, string $condition, int $encounter): bool =>
          $participant === 2 && $condition === 'unconscious' && $encounter === 9
      );
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $conditions,
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'cleric',
      ['sleeper'],
      [
        'id' => 'waking_nightmare',
        'rank' => 1,
        'save_type' => 'will',
        'mutations' => [[
          'kind' => 'condition_remove',
          'condition' => 'unconscious',
          'branch_target_traits' => ['unconscious'],
        ], [
          'kind' => 'condition_apply',
          'condition' => 'frightened',
          'value' => 3,
          'degree' => 'critical_failure',
          'duration' => ['type' => 'turn_end', 'remaining' => 1],
        ], [
          'kind' => 'condition_apply',
          'condition' => 'fleeing',
          'value' => 1,
          'degree' => 'critical_failure',
          'branch_target_traits' => ['unconscious'],
          'duration' => ['type' => 'rounds', 'remaining' => 1],
        ]],
        'conditions_caused' => ['fleeing', 'frightened'],
      ],
      1,
      15,
      0,
      2
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame('critical_failure', $result['target_results'][0]['degree']);
    $this->assertSame(
      ['condition_remove', 'condition_apply', 'condition_apply'],
      array_column($mutations, 'kind')
    );
    $this->assertSame('unconscious', $mutations[0]['condition']);
    $this->assertSame('frightened', $mutations[1]['condition']);
    $this->assertSame(3, $mutations[1]['value']);
    $this->assertSame('fleeing', $mutations[2]['condition']);
  }

  public function testProtectionBindsAlignmentAndControlBonus(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'warded',
        'entity_ref' => '{"entity_id":"warded"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['warded'],
      [
        'id' => 'protection',
        'rank' => 1,
        'runtime_trait_maps' => [
          'protected_alignment' => [
            'chaotic' => 'lawful',
            'evil' => 'good',
            'good' => 'evil',
            'lawful' => 'chaotic',
          ],
        ],
        'mutations' => [[
          'kind' => 'modifier_effect',
          'definition_id' => 'spell-protection-alignment',
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['armor_class', 'saving_throw'],
            'value' => 1,
            'modifier_type' => 'status',
            'runtime_bindings' => [
              'required_context_traits' => 'protected_alignment',
            ],
            'runtime_input_options' => [
              'protected_alignment' => ['chaotic', 'evil', 'good', 'lawful'],
            ],
          ],
        ], [
          'kind' => 'modifier_effect',
          'definition_id' => 'spell-protection-alignment-suppression',
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['armor_class', 'saving_throw'],
            'value' => 3,
            'modifier_type' => 'status',
            'required_context_traits_any' => ['control', 'summoned'],
            'runtime_bindings' => [
              'required_context_traits' => 'protected_alignment',
            ],
            'runtime_input_options' => [
              'protected_alignment' => ['chaotic', 'evil', 'good', 'lawful'],
            ],
          ],
        ]],
      ],
      1,
      15,
      0,
      2,
      NULL,
      NULL,
      ['protected_alignment' => 'evil']
    );

    $this->assertSame(['good'], $result['spell_traits']);
    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame('evil', $mutations[0]['value_payload']['required_context_traits']);
    $this->assertSame('evil', $mutations[1]['value_payload']['required_context_traits']);
    $this->assertSame(1, $mutations[0]['value_payload']['value']);
    $this->assertSame(3, $mutations[1]['value_payload']['value']);
    $this->assertSame(
      ['control', 'summoned'],
      $mutations[1]['value_payload']['required_context_traits_any']
    );
  }

  public function testNegateAromaBuildsScentSuppressionEffect(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'negate_aroma',
        'rank' => 1,
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-negate-aroma',
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 3600],
          'value_payload' => [
            'kind' => 'sensory_emission_suppression',
            'senses' => ['scent'],
            'suppresses_special_abilities' => TRUE,
          ],
        ]],
      ],
      1,
      15,
      0,
      2
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(3600, $mutation['duration']['seconds']);
    $this->assertSame(
      ['scent'],
      $mutation['value_payload']['senses']
    );
    $this->assertTrue(
      $mutation['value_payload']['suppresses_special_abilities']
    );
  }

  public function testPhantomPainLinksPersistentDamageToSickened(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'will' => 0,
      ]],
    ]);
    $d20_rolls = [6, 15];
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static function (int $sides) use (&$d20_rolls): int {
          if ($sides === 20) {
            return array_shift($d20_rolls);
          }
          return 2;
        }
      );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'phantom_pain',
      'rank' => 1,
      'duration' => '1 minute',
      'save_type' => 'will',
      'damage' => [[
        'formula' => '2d4',
        'type' => 'mental',
      ], [
        'formula' => '1d4',
        'type' => 'mental',
        'persistent' => TRUE,
        'degrees' => ['failure', 'critical_failure'],
        'condition_link_group' => 'spell-phantom-pain',
        'heightened_scaling' => [[
          'type' => 'step',
          'step' => 1,
          'text' => 'The persistent mental damage increases by 1d4.',
        ]],
      ]],
      'effects' => [
        'outcomes' => [
          'Success' => 'The target takes full initial damage but no persistent damage.',
          'Failure' => 'The target takes full initial and persistent damage.',
          'Critical Failure' => 'As failure.',
        ],
      ],
      'mutations' => [[
        'kind' => 'condition_apply',
        'degree' => 'failure',
        'condition' => 'sickened',
        'value' => 1,
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
        'source' => [
          'action_id' => 'spell:phantom_pain',
          'condition_link_group' => 'spell-phantom-pain',
          'ends_linked_conditions' => ['persistent_damage_mental'],
        ],
      ]],
    ];

    $failure = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      $spell,
      1,
      15,
      0,
      2
    )['target_results'][0];
    $success = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      $spell,
      1,
      15,
      0,
      2
    )['target_results'][0];

    $persistent = array_values(array_filter(
      $failure['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'persistent_damage'
    ));
    $sickened = array_values(array_filter(
      $failure['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['condition'] ?? '') === 'sickened'
    ));
    $success_persistent = array_filter(
      $success['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'persistent_damage'
    );

    $this->assertSame(4, $failure['damage']);
    $this->assertCount(1, $persistent);
    $this->assertSame(2, $persistent[0]['amount']);
    $this->assertSame(
      'spell-phantom-pain',
      $persistent[0]['source']['condition_link_group']
    );
    $this->assertCount(1, $sickened);
    $this->assertSame(
      ['persistent_damage_mental'],
      $sickened[0]['source']['ends_linked_conditions']
    );
    $this->assertCount(0, $success_persistent);
  }

  public function testSavorTheStingBuildsLinkedCasterBonusOnFailure(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'will' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $sides): int => $sides === 20 ? 1 : 2
      );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'cleric',
      ['target'],
      [
        'id' => 'savor_the_sting',
        'rank' => 1,
        'save_type' => 'will',
        'damage' => [[
          'formula' => '1d4',
          'type' => 'mental',
        ], [
          'formula' => '1d4',
          'type' => 'mental',
          'persistent' => TRUE,
          'degrees' => ['failure', 'critical_failure'],
        ]],
        'effects' => ['outcomes' => [
          'Success' => 'The target takes half damage and no persistent damage.',
          'Failure' => 'The target takes full initial and persistent damage.',
          'Critical Failure' => 'The target takes double initial and persistent damage.',
        ]],
        'mutations' => [[
          'kind' => 'modifier_effect',
          'degree' => 'critical_failure',
          'definition_id' => 'spell-savor-the-sting',
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['attack', 'skill'],
            'value' => 1,
            'modifier_type' => 'status',
            'grants_modifier_to_source' => TRUE,
            'linked_condition' => 'persistent_damage_mental',
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );

    $mutations = $result['target_results'][0]['mutations'];
    $boost = array_values(array_filter(
      $mutations,
      static fn(array $mutation): bool =>
        ($mutation['definition_id'] ?? '') === 'spell-savor-the-sting'
    ));
    $this->assertSame(4, $result['damage']);
    $this->assertCount(1, $boost);
    $this->assertTrue(
      $boost[0]['value_payload']['grants_modifier_to_source']
    );
    $this->assertSame(
      'persistent_damage_mental',
      $boost[0]['value_payload']['linked_condition']
    );
  }

  public function testSpiderStingBuildsResolvedPoisonAffliction(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'fortitude' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $sides): int => $sides === 20 ? 10 : 2
      );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $affliction = [
      'name' => 'Spider Venom',
      'type' => 'poison',
      'save_type' => 'Fortitude',
      'max_duration' => 4,
      'max_stage' => 2,
      'stage_by_degree' => [
        'failure' => 1,
        'critical_failure' => 2,
      ],
      'stages' => [
        ['effects' => 'enfeebled 1', 'damage' => [[
          'formula' => '1d4',
          'type' => 'poison',
        ]]],
        ['effects' => 'enfeebled 2', 'damage' => [[
          'formula' => '1d4',
          'type' => 'poison',
        ]]],
      ],
      'runtime_bindings' => ['save_dc' => 'spell_dc'],
    ];

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'spider_sting',
        'rank' => 1,
        'save_type' => 'fortitude',
        'damage' => [[
          'formula' => '1d4',
          'type' => 'piercing',
        ], [
          'formula' => '1d4',
          'type' => 'poison',
          'degrees' => ['success'],
        ]],
        'effects' => ['outcomes' => [
          'Critical Success' => 'The target is unaffected.',
          'Success' => 'The target takes 1d4 poison damage.',
          'Failure' => 'The target is afflicted with spider venom at stage 1.',
          'Critical Failure' => 'The target is afflicted with spider venom at stage 2.',
        ]],
        'mutations' => [[
          'kind' => 'affliction_apply',
          'degree' => 'failure',
          'value_payload' => $affliction,
        ]],
      ],
      1,
      17,
      0,
      2,
      NULL,
      NULL,
      ['spell_dc' => 17]
    );

    $afflictions = array_values(array_filter(
      $result['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'affliction_apply'
    ));
    $this->assertSame(2, $result['damage']);
    $this->assertCount(1, $afflictions);
    $this->assertSame(17, $afflictions[0]['value_payload']['save_dc']);
    $this->assertSame(
      1,
      $afflictions[0]['value_payload']['stage_by_degree']['failure']
    );
  }

  public function testGravitationalPullUsesTowardSourceForcedMovement(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
        'position_q' => 0,
        'position_r' => 0,
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'fortitude' => 0,
        'position_q' => 3,
        'position_r' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(8);
    $movement = $this->createMock(MovementResolverService::class);
    $movement->expects($this->once())
      ->method('computeForcedMovement')
      ->with(
        ['q' => 3, 'r' => 0],
        ['q' => 0, 'r' => 0],
        10,
        $this->isType('array')
      )
      ->willReturn([
        'actual_feet' => 10,
        'final_hex' => ['q' => 1, 'r' => 0],
        'is_forced' => TRUE,
      ]);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator()),
      NULL,
      NULL,
      $movement
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'gravitational_pull',
        'rank' => 1,
        'save_type' => 'fortitude',
        'mutations' => [[
          'kind' => 'forced_movement',
          'degree' => 'failure',
          'distance_ft' => 10,
          'direction' => 'toward_source',
        ]],
      ],
      1,
      15,
      0,
      1,
      NULL,
      NULL,
      ['dungeon_data' => [
        'active_room_id' => 'room',
        'rooms' => [['room_id' => 'room', 'hexes' => [
          ['q' => 0, 'r' => 0],
          ['q' => 1, 'r' => 0],
          ['q' => 2, 'r' => 0],
          ['q' => 3, 'r' => 0],
        ]]],
      ]]
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame('forced_movement', $mutation['kind']);
    $this->assertSame(
      ['q' => 1, 'r' => 0],
      $mutation['to']
    );
    $this->assertSame(10, $mutation['actual_distance_ft']);
  }

  public function testGoblinPoxBuildsDiseaseStageAndSickenedSuccess(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'fortitude' => 0,
      ]],
    ]);
    $rolls = [10];
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static function (int $sides) use (&$rolls): int {
          return $sides === 20 ? array_shift($rolls) : 1;
        }
      );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $affliction = [
      'name' => 'Goblin Pox',
      'type' => 'disease',
      'save_type' => 'Fortitude',
      'max_stage' => 3,
      'stage_by_degree' => [
        'failure' => 1,
        'critical_failure' => 2,
      ],
      'stages' => [
        ['effects' => 'sickened 1'],
        ['effects' => 'sickened 1, slowed 1'],
        [
          'effects' => 'sickened 1',
          'effect_mutations' => [[
            'kind' => 'effect_instance_upsert',
            'definition_id' => 'spell-goblin-pox-sickened-floor',
            'value_payload' => [
              'kind' => 'condition_floor',
              'condition' => 'sickened',
              'minimum' => 1,
            ],
          ]],
        ],
      ],
      'runtime_bindings' => ['save_dc' => 'spell_dc'],
    ];

    $failure = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'goblin_pox',
        'rank' => 1,
        'save_type' => 'fortitude',
        'mutations' => [[
          'kind' => 'affliction_apply',
          'degree' => 'failure',
          'value_payload' => $affliction,
        ]],
      ],
      1,
      17,
      0,
      2,
      NULL,
      NULL,
      ['spell_dc' => 17]
    )['target_results'][0];

    $this->assertSame('failure', $failure['degree']);
    $this->assertCount(1, $failure['mutations']);
    $this->assertSame(
      'disease',
      $failure['mutations'][0]['value_payload']['type']
    );
    $this->assertSame(
      'spell-goblin-pox-sickened-floor',
      $failure['mutations'][0]['value_payload']['stages'][2]
        ['effect_mutations'][0]['definition_id']
    );
  }

  public function testBaneBuildsEnemySaveAttemptAndAreaBoundPenalty(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
        'team' => 'players',
      ], [
        'id' => 2,
        'entity_id' => 'enemy',
        'entity_ref' => '{"entity_id":"enemy"}',
        'team' => 'foes',
        'will' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $sides): int => $sides === 20 ? 8 : 1
      );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['enemy'],
      [
        'id' => 'bane',
        'rank' => 1,
        'save_type' => 'will',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-bane-aura',
          'application_policy' => ['apply_to_source' => TRUE],
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
          'value_payload' => [
            'kind' => 'modifier_aura',
            'radius_ft' => 5,
            'recipient_team' => 'enemy',
            'requires_save' => TRUE,
            'save_type' => 'will',
            'runtime_bindings' => ['spell_dc' => 'spell_dc'],
          ],
        ], [
          'kind' => 'area_save_attempt',
          'recipient_team' => 'enemy',
          'value_payload' => [
            'aura_definition_id' => 'spell-bane-aura',
          ],
        ], [
          'kind' => 'modifier_effect',
          'degree' => 'failure',
          'recipient_team' => 'enemy',
          'definition_id' => 'spell-bane-penalty',
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['attack'],
            'value' => -1,
            'modifier_type' => 'status',
            'aura_definition_id' => 'spell-bane-aura',
          ],
        ]],
      ],
      1,
      15,
      0,
      2,
      NULL,
      NULL,
      ['spell_dc' => 15]
    );

    $enemy = $result['target_results'][0];
    $this->assertSame('failure', $enemy['degree']);
    $this->assertSame(
      ['area_save_attempt', 'modifier_effect'],
      array_column($enemy['mutations'], 'kind')
    );
    $this->assertSame(
      'failure',
      $enemy['mutations'][0]['resolved_degree']
    );
    $this->assertSame(
      'spell-bane-aura',
      $enemy['mutations'][1]['value_payload']['aura_definition_id']
    );
    $source = $result['target_results'][1];
    $this->assertSame(
      'spell-bane-aura',
      $source['mutations'][0]['definition_id']
    );
    $this->assertSame(
      15,
      $source['mutations'][0]['value_payload']['spell_dc']
    );
  }

  public function testBlessBuildsAutomaticAllyAttackAura(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
        'team' => 'players',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      [],
      [
        'id' => 'bless',
        'rank' => 1,
        'targets' => 'self',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'application_policy' => [
            'apply_to_source' => TRUE,
            'replace_source_definition' => TRUE,
          ],
          'definition_id' => 'spell-bless-aura',
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
          'value_payload' => [
            'kind' => 'modifier_aura',
            'radius_ft' => 5,
            'recipient_team' => 'ally',
            'requires_save' => FALSE,
            'stats' => ['attack'],
            'value' => 1,
            'modifier_type' => 'status',
          ],
        ]],
      ],
      1,
      15,
      0,
      2
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame('spell-bless-aura', $mutation['definition_id']);
    $this->assertSame('modifier_aura', $mutation['value_payload']['kind']);
    $this->assertSame('ally', $mutation['value_payload']['recipient_team']);
    $this->assertSame(1, $mutation['value_payload']['value']);
    $this->assertSame(60, $mutation['duration']['seconds']);
  }

  public function testCharmAppliesRecentHostilityBonusAndDirectedEffects(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
        'team' => 'players',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'team' => 'foes',
        'will' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(11);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'charm',
      'rank' => 1,
      'save_type' => 'will',
      'save_context_modifiers' => [[
        'stat' => 'will_save',
        'runtime_input' => 'recently_hostile',
        'when_true' => TRUE,
        'value' => 4,
      ]],
      'mutations' => [[
        'kind' => 'effect_instance_upsert',
        'degree' => 'failure',
        'definition_id' => 'spell-charm-attitude',
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 3600],
        'rank_overrides' => [[
          'minimum_rank' => 4,
          'duration' => [
            'type' => 'until_trigger',
            'trigger' => 'next_daily_preparations',
          ],
        ]],
        'value_payload' => [
          'kind' => 'relationship_attitude_override',
          'minimum_attitude' => 'friendly',
          'advance_if_at_or_above' => 'friendly',
          'advance_step' => 1,
          'against_source_actor' => TRUE,
        ],
      ], [
        'kind' => 'effect_instance_upsert',
        'degree' => 'failure',
        'definition_id' => 'spell-charm-hostile-action',
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 3600],
        'value_payload' => [
          'kind' => 'hostile_action_restriction',
          'against_source_actor' => TRUE,
        ],
      ]],
    ];

    $hostile = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      $spell,
      4,
      15,
      0,
      2,
      NULL,
      NULL,
      ['recently_hostile' => TRUE]
    )['target_results'][0];
    $ordinary = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      $spell,
      4,
      15,
      0,
      2,
      NULL,
      NULL,
      ['recently_hostile' => FALSE]
    )['target_results'][0];

    $this->assertSame('success', $hostile['degree']);
    $this->assertSame(15, $hostile['total']);
    $this->assertSame('failure', $ordinary['degree']);
    $this->assertCount(2, $ordinary['mutations']);
    $this->assertSame(
      'caster',
      $ordinary['mutations'][0]['value_payload']['against_entity_ref']
    );
    $this->assertSame(
      'next_daily_preparations',
      $ordinary['mutations'][0]['duration']['trigger']
    );
  }

  public function testCharmingTouchUsesTenMinuteDirectedEffects(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'will' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(8);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'cleric',
      ['target'],
      [
        'id' => 'charming_touch',
        'rank' => 1,
        'save_type' => 'will',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'degree' => 'failure',
          'definition_id' => 'spell-charming-touch-attitude',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 600,
            'triggers' => ['hostile_action'],
          ],
          'value_payload' => [
            'kind' => 'relationship_attitude_override',
            'minimum_attitude' => 'friendly',
            'against_source_actor' => TRUE,
          ],
        ], [
          'kind' => 'effect_instance_upsert',
          'degree' => 'failure',
          'definition_id' => 'spell-charming-touch-hostile-action',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 600,
            'triggers' => ['hostile_action'],
          ],
          'value_payload' => [
            'kind' => 'hostile_action_restriction',
            'against_source_actor' => TRUE,
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame('failure', $result['target_results'][0]['degree']);
    $this->assertCount(2, $mutations);
    $this->assertSame(600, $mutations[0]['duration']['seconds']);
    $this->assertSame(
      ['hostile_action'],
      $mutations[0]['duration']['triggers']
    );
    $this->assertSame(
      'cleric',
      $mutations[1]['value_payload']['against_entity_ref']
    );
  }

  public function testCommandMaterializesSelectedHarnessDirectiveAndActionCount(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'will' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $mutation = [
      'kind' => 'effect_instance_upsert',
      'degree' => 'critical_failure',
      'definition_id' => 'spell-command',
      'duration' => ['type' => 'turns', 'remaining' => 1],
      'value_payload' => [
        'kind' => 'mind_control_action',
        'required_actions' => 3,
        'remaining_actions' => 3,
        'blocks_delay' => TRUE,
        'blocks_reactions' => TRUE,
        'runtime_bindings' => ['command' => 'command'],
        'runtime_input_options' => [
          'command' => [
            'approach',
            'flee',
            'release',
            'drop_prone',
            'stand',
          ],
        ],
      ],
    ];

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'command',
        'rank' => 1,
        'save_type' => 'will',
        'mutations' => [$mutation],
      ],
      1,
      15,
      0,
      2,
      NULL,
      NULL,
      ['command' => 'flee']
    );

    $directed = $result['target_results'][0]['mutations'][0];
    $this->assertSame('critical_failure', $result['target_results'][0]['degree']);
    $this->assertSame('mind_control_action', $directed['value_payload']['kind']);
    $this->assertSame('flee', $directed['value_payload']['command']);
    $this->assertSame(3, $directed['value_payload']['remaining_actions']);
    $this->assertSame(1, $directed['duration']['remaining']);
  }

  public function testCommandRejectsUnapprovedHarnessCommand(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'will' => 0,
      ]],
    ]);
    $service = new SpellEffectResolverService(
      $encounters,
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $this->createMock(NumberGenerationService::class),
        new CombatCalculator()
      )
    );

    $this->expectExceptionMessage(
      "Spell 'command' runtime input 'command' must be one of:"
    );
    $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'command',
        'rank' => 1,
        'save_type' => 'will',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-command',
          'value_payload' => [
            'kind' => 'mind_control_action',
            'runtime_bindings' => ['command' => 'command'],
            'runtime_input_options' => [
              'command' => ['approach', 'flee'],
            ],
          ],
        ]],
      ],
      1,
      15,
      0,
      2,
      NULL,
      NULL,
      ['command' => 'attack']
    );
  }

  public function testCounterPerformanceUsesBetterReplacementTotalOnce(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'will' => 0,
        'entity_ref' => json_encode([
          'entity_id' => 'target',
          'pending_saving_throw_replacement' => [
            'source' => 'counter_performance',
            'save_type' => 'will',
            'spell_id' => 'sonic_burst',
            'roll' => 13,
            'total' => 18,
          ],
        ]),
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(3);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->expects($this->once())
      ->method('updateParticipant')
      ->with(
        2,
        $this->callback(
          static fn(array $fields): bool =>
            !isset(
              $fields['entity_ref']
                ['pending_saving_throw_replacement']
            )
        )
      );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator()),
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      $store
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'sonic_burst',
        'rank' => 1,
        'save_type' => 'will',
        'mutations' => [[
          'kind' => 'condition_apply',
          'degree' => 'failure',
          'condition' => 'stunned',
          'value' => 1,
        ]],
      ],
      1,
      15,
      0,
      2
    );

    $target = $result['target_results'][0];
    $this->assertSame(18, $target['total']);
    $this->assertSame('success', $target['degree']);
    $this->assertSame(
      18,
      $target['roll_policy']['save_replacement']['replacement_total']
    );
    $this->assertCount(0, $target['mutations']);
  }

  public function testDiabolicEdictQueuesGmInterpretationAndTargetChoice(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $request = [
      'kind' => 'effect_instance_upsert',
      'definition_id' => 'spell-diabolic-edict-decision',
      'duration' => ['type' => 'rounds', 'remaining' => 1],
      'value_payload' => [
        'kind' => 'actor_decision_request',
        'runtime_bindings' => [
          'task' => 'edict_task',
          'reward' => 'edict_reward',
        ],
        'options' => [
          'accept' => [[
            'kind' => 'modifier_effect',
            'value_payload' => [
              'value' => 1,
              'required_context_traits' => ['diabolic_edict_task'],
            ],
          ]],
          'refuse' => [[
            'kind' => 'modifier_effect',
            'value_payload' => ['value' => -1],
          ]],
        ],
      ],
    ];

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'diabolic_edict',
        'rank' => 1,
        'mutations' => [
          [
            'kind' => 'gm_adjudication',
            'value_payload' => [
              'adjudication_type' => 'diabolic_edict_task',
              'gm_prompt' => 'Interpret the task.',
            ],
          ],
          $request,
        ],
      ],
      1,
      15,
      0,
      1,
      NULL,
      NULL,
      [
        'edict_task' => 'Secure the gate.',
        'edict_reward' => 'One favor.',
      ]
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame('gm_adjudication', $mutations[0]['kind']);
    $this->assertSame(
      'actor_decision_request',
      $mutations[1]['value_payload']['kind']
    );
    $this->assertSame(
      'Secure the gate.',
      $mutations[1]['value_payload']['task']
    );
    $this->assertSame(
      1,
      $mutations[1]['value_payload']['options']['accept'][0]
        ['value_payload']['value']
    );
  }

  public function testDivinersSightRollsAndStoresOneUseD20AtCast(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->with(20, NULL, 'foresight')
      ->willReturn(17);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'diviners_sight',
        'rank' => 1,
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-diviners-sight',
          'duration' => [
            'type' => 'until_trigger',
            'trigger' => 'end_of_turn',
            'trigger_owner' => 'source',
          ],
          'application_policy' => [
            'consume_on_use' => TRUE,
            'replace_source_definition' => TRUE,
            'replace_target_definition' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'roll_fortune_effect',
            'roll_d20_on_cast' => TRUE,
            'optional_forced_roll' => TRUE,
            'check_kinds' => ['saving_throw', 'skill'],
            'uses' => 1,
          ],
        ], [
          'kind' => 'gm_adjudication',
          'value_payload' => [
            'adjudication_type' => 'diviners_sight_secret',
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(17, $mutation['value_payload']['forced_roll']);
    $this->assertArrayNotHasKey(
      'roll_d20_on_cast',
      $mutation['value_payload']
    );
    $this->assertTrue(
      $mutation['application_policy']['replace_target_definition']
    );
    $this->assertSame(
      'diviners_sight_secret',
      $result['target_results'][0]['mutations'][1]
        ['value_payload']['adjudication_type']
    );
  }

  public function testFaerieDustBuildsStackedFailurePenalties(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'will' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $mutations = [[
      'kind' => 'modifier_effect',
      'degree' => 'critical_failure',
      'definition_id' => 'spell-faerie-dust-penalty',
      'duration' => ['type' => 'rounds', 'remaining' => 1],
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['perception', 'will_save'],
        'value' => -2,
        'modifier_type' => 'status',
      ],
    ], [
      'kind' => 'modifier_effect',
      'degree' => 'critical_failure',
      'definition_id' => 'spell-faerie-dust-lingering',
      'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['perception', 'will_save'],
        'value' => -1,
        'modifier_type' => 'status',
      ],
    ], [
      'kind' => 'effect_instance_upsert',
      'degree' => 'critical_failure',
      'definition_id' => 'spell-faerie-dust-reactions',
      'duration' => ['type' => 'rounds', 'remaining' => 1],
      'value_payload' => [
        'kind' => 'action_restriction',
        'blocks_reactions' => TRUE,
      ],
    ]];

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'faerie_dust',
        'rank' => 1,
        'save_type' => 'will',
        'mutations' => $mutations,
      ],
      1,
      15,
      0,
      3
    );

    $target = $result['target_results'][0];
    $this->assertSame('critical_failure', $target['degree']);
    $this->assertCount(3, $target['mutations']);
    $this->assertSame(
      -2,
      $target['mutations'][0]['value_payload']['value']
    );
    $this->assertSame(
      60,
      $target['mutations'][1]['duration']['seconds']
    );
    $this->assertTrue(
      $target['mutations'][2]['value_payload']['blocks_reactions']
    );
  }

  public function testHealersBlessingBuildsTargetHealingBonus(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'cleric',
      ['target'],
      [
        'id' => 'healers_blessing',
        'rank' => 1,
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-healers-blessing',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 60,
          ],
          'value_payload' => [
            'kind' => 'healing_bonus',
            'value' => 2,
            'value_per_cast_rank_above_one' => 2,
            'modifier_type' => 'status',
            'used_healing_cast_keys' => [],
          ],
        ]],
      ],
      4,
      15,
      0,
      1
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(2, $mutation['value_payload']['value']);
    $this->assertSame(
      2,
      $mutation['value_payload']['value_per_cast_rank_above_one']
    );
    $this->assertSame([], $mutation['value_payload']['used_healing_cast_keys']);
  }

  public function testJumpMaterializesMovementAndHeightenedLeapPolicy(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'jump',
      'rank' => 1,
      'mutations' => [[
        'kind' => 'movement',
        'maximum_cast_rank' => 2,
        'max_distance_ft' => 30,
        'movement_type' => 'leap',
        'application_policy' => ['apply_to_source' => TRUE],
      ], [
        'kind' => 'effect_instance_upsert',
        'minimum_cast_rank' => 3,
        'definition_id' => 'spell-jump-leap',
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
        'value_payload' => [
          'kind' => 'leap_policy',
          'maximum_distance_ft' => 30,
        ],
      ]],
    ];

    $base = $service->resolveBatch(
      9,
      'caster',
      [],
      $spell,
      1,
      15,
      0,
      1,
      NULL,
      NULL,
      ['destination_hex' => ['q' => 5, 'r' => 0]]
    );
    $heightened = $service->resolveBatch(
      9,
      'caster',
      ['caster'],
      $spell,
      3,
      15,
      0,
      1
    );

    $this->assertSame(
      ['q' => 5, 'r' => 0],
      $base['target_results'][0]['mutations'][0]['to']
    );
    $this->assertSame(
      30,
      $base['target_results'][0]['mutations'][0]['max_distance_ft']
    );
    $this->assertSame(
      'leap_policy',
      $heightened['target_results'][0]['mutations'][0]
        ['value_payload']['kind']
    );
  }

  public function testAirBubbleBuildsOneMinuteBreathingSupport(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'swimmer',
        'entity_ref' => '{"instance_id":"swimmer"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['swimmer'],
      [
        'id' => 'air_bubble',
        'duration' => '1 minute',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-air-bubble',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 60,
          ],
          'value_payload' => [
            'kind' => 'breathing_support',
            'allows_breathing' => TRUE,
            'end_when_breathable' => TRUE,
          ],
        ]],
      ],
      1,
      15,
      0,
      0
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(60, $mutation['duration']['seconds']);
    $this->assertTrue(
      $mutation['value_payload']['allows_breathing']
    );
    $this->assertTrue(
      $mutation['value_payload']['end_when_breathable']
    );
  }

  public function testAnimalAlliesUsesBasicReflexAreaAndStepHeightening(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'foe-a',
        'hp' => 30,
        'reflex' => 0,
        'entity_ref' => '{"entity_id":"foe-a"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(9);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'animal_allies',
      'name' => 'Animal Allies',
      'area' => '5-foot emanation',
      'targeting' => 'self_area',
      'target_selection_policy' => [
        'mode' => 'all',
        'target_filter' => 'enemies',
      ],
      'save_type' => 'basic_reflex',
      'damage' => [[
        'formula' => '3d4',
        'type' => 'piercing',
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 1,
        'text' => 'The damage increases by 3d4.',
      ]],
    ];

    $base = $service->resolveBatch(
      1,
      'caster',
      ['foe-a'],
      $spell,
      1,
      15,
      0,
      2
    );
    $heightened = $service->resolveBatch(
      1,
      'caster',
      ['foe-a'],
      $spell,
      2,
      15,
      0,
      2
    );

    $this->assertSame('critical_failure', $base['target_results'][0]['degree']);
    $this->assertSame('piercing', $base['damage_packets'][0]['damage_type']);
    $this->assertSame(6, $base['damage']);
    $this->assertSame(12, $heightened['damage']);
  }

  public function testBitOfLuckUsesBetterSavingThrowAndConsumes(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"instance_id":"target"}',
      ]],
    ]);
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getFortuneFlags')->willReturn([]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->expects($this->exactly(2))
      ->method('rollPathfinderDie')
      ->willReturnOnConsecutiveCalls(4, 17);
    $rolls = new EffectRollModifierService($number, new CombatCalculator());
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->with('participant', 'target')
      ->willReturn([[
        'id' => 33,
        'definition_id' => 'spell-bit-of-luck',
        'value_payload' => [
          'kind' => 'roll_fortune_effect',
          'grants_fortune' => TRUE,
          'check_kinds' => ['saving_throw'],
        ],
      ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(33)
      ->willReturn(['expired' => 1, 'follow_ups' => []]);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $conditions,
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'save_spell',
        'save_type' => 'will',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'test-save-effect',
          'value_payload' => ['kind' => 'test'],
        ]],
      ],
      1,
      15,
      0,
      2
    );

    $save = $result['target_results'][0];
    $this->assertSame([4, 17], $save['roll_policy']['natural_rolls']);
    $this->assertSame(17, $save['roll']);
    $this->assertSame('success', $save['degree']);
  }

  public function testBurningHandsUsesBasicReflexConeAndStepHeightening(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'hp' => 30,
        'reflex' => 0,
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'burning_hands',
      'area' => '15-foot cone',
      'targeting' => 'self_area',
      'save_type' => 'basic_reflex',
      'damage' => [[
        'formula' => '2d6',
        'type' => 'fire',
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 1,
        'text' => 'The damage increases by 2d6.',
      ]],
    ];

    $base = $service->resolveBatch(
      1,
      'caster',
      ['target'],
      $spell,
      1,
      15,
      0,
      2
    );
    $heightened = $service->resolveBatch(
      1,
      'caster',
      ['target'],
      $spell,
      2,
      15,
      0,
      2
    );

    $this->assertSame('critical_failure', $base['target_results'][0]['degree']);
    $this->assertSame('fire', $base['damage_packets'][0]['damage_type']);
    $this->assertSame(4, $base['damage']);
    $this->assertSame(8, $heightened['damage']);
  }

  public function testColorSprayUsesDegreeSpecificConditionDurations(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'will' => 0,
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(10);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $mutations = [[
      'kind' => 'condition_apply',
      'condition' => 'stunned',
      'value' => 1,
      'degree' => 'failure',
      'duration' => ['type' => 'rounds', 'remaining' => 1],
    ], [
      'kind' => 'condition_apply',
      'condition' => 'blinded',
      'value' => 1,
      'degree' => 'failure',
      'duration' => ['type' => 'rounds', 'remaining' => 1],
    ], [
      'kind' => 'condition_apply',
      'condition' => 'dazzled',
      'value' => 1,
      'degree' => 'failure',
      'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
    ]];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['target'],
      [
        'id' => 'color_spray',
        'save_type' => 'will',
        'conditions_caused' => ['blinded', 'stunned', 'dazzled'],
        'effects' => ['outcomes' => [
          'Failure' =>
            'The creature is stunned 1, blinded for 1 round, and dazzled for 1 minute.',
        ]],
        'mutations' => $mutations,
      ],
      1,
      15,
      0,
      2
    );

    $conditions = array_column(
      $result['target_results'][0]['mutations'],
      'condition'
    );
    $this->assertSame(
      ['stunned', 'blinded', 'dazzled'],
      $conditions
    );
    $this->assertSame(
      60,
      $result['target_results'][0]['mutations'][2]
        ['duration']['seconds']
    );
  }

  public function testFearAppliesFrightenedAndFleeingByDegree(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'will' => 0,
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      1,
      'caster',
      ['target'],
      [
        'id' => 'fear',
        'rank' => 1,
        'save_type' => 'will',
        'conditions_caused' => ['frightened', 'fleeing'],
        'effects' => ['outcomes' => [
          'Critical Failure' =>
            'The target is frightened 3 and fleeing for 1 round.',
        ]],
        'mutations' => [[
          'kind' => 'condition_apply',
          'condition' => 'frightened',
          'value' => 3,
          'degree' => 'critical_failure',
          'duration' => ['type' => 'turn_end', 'remaining' => 1],
        ], [
          'kind' => 'condition_apply',
          'condition' => 'fleeing',
          'value' => 1,
          'degree' => 'critical_failure',
          'duration' => ['type' => 'rounds', 'remaining' => 1],
        ]],
      ],
      1,
      15,
      0,
      2
    );

    $conditions = $result['target_results'][0]['mutations'];
    $this->assertSame('critical_failure', $result['target_results'][0]['degree']);
    $this->assertSame(['frightened', 'fleeing'], array_column(
      $conditions,
      'condition'
    ));
    $this->assertSame([3, 1], array_column($conditions, 'value'));
  }

  public function testShockingGraspUsesMetalAttackBonusAndPersistentDamage(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'metal-construct',
        'ac' => 16,
        'entity_ref' => '{"entity_id":"metal-construct","traits":["metal"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $sides): int => $sides === 20 ? 15 : 1
      );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'shocking_grasp',
      'rank' => 1,
      'requires_attack_roll' => TRUE,
      'description' =>
        'A target wearing metal armor or is made of metal takes persistent electricity damage.',
      'contextual_attack_bonuses' => [[
        'required_target_traits' => ['metal'],
        'value' => 1,
        'modifier_type' => 'circumstance',
      ]],
      'damage' => [[
        'formula' => '2d12',
        'type' => 'electricity',
        'persistent' => FALSE,
      ], [
        'formula' => '1d4',
        'type' => 'electricity',
        'persistent' => TRUE,
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 1,
        'text' =>
          'The damage increases by 1d12, and the persistent electricity damage increases by 1.',
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['metal-construct'],
      $spell,
      2,
      15,
      0,
      2,
      NULL
    );

    $target = $result['target_results'][0];
    $this->assertSame(16, $target['total']);
    $this->assertSame('success', $target['degree']);
    $this->assertSame(3, $target['damage']);
    $persistent = array_values(array_filter(
      $target['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'persistent_damage'
    ));
    $this->assertSame(2, $persistent[0]['amount']);
  }

  public function testGrimTendrilsUsesSaveDamageAndPersistentBleedHeightening(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'living',
        'hp' => 30,
        'fortitude' => 0,
        'entity_ref' => '{"entity_id":"living","traits":["humanoid"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'grim_tendrils',
      'rank' => 1,
      'area' => '30-foot line',
      'target_preconditions' => [
        'excluded_traits' => ['undead'],
      ],
      'save_type' => 'basic_fortitude',
      'damage' => [[
        'formula' => '2d4',
        'type' => 'negative',
        'persistent' => FALSE,
      ], [
        'formula' => '1',
        'type' => 'bleed',
        'persistent' => TRUE,
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 1,
        'text' =>
          'The negative damage increases by 2d4, and the persistent bleed damage increases by 1.',
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['living'],
      $spell,
      2,
      15,
      0,
      2
    );

    $target = $result['target_results'][0];
    $this->assertSame('critical_failure', $target['degree']);
    $this->assertSame(8, $target['damage']);
    $persistent = array_values(array_filter(
      $target['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'persistent_damage'
          && $mutation['damage_type'] === 'bleed'
    ));
    $this->assertSame(4, $persistent[0]['amount']);
  }

  public function testGrimTendrilsRejectsUndeadTarget(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'undead',
        'entity_ref' => '{"entity_id":"undead","traits":["undead"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("cannot target trait 'undead'");
    $service->resolveBatch(
      1,
      'caster',
      ['undead'],
      [
        'id' => 'grim_tendrils',
        'target_preconditions' => [
          'excluded_traits' => ['undead'],
        ],
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'test',
        ]],
      ],
      1,
      15,
      0,
      2
    );
  }

  public function testFireRayAddsPersistentDamageOnlyOnCriticalHit(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'ac' => 15,
        'hp' => 30,
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'fire_ray',
      'requires_attack_roll' => TRUE,
      'damage' => [[
        'formula' => '2d6',
        'type' => 'fire',
        'persistent' => FALSE,
      ], [
        'formula' => '1d4',
        'type' => 'fire',
        'persistent' => TRUE,
        'critical_success_only' => TRUE,
      ]],
    ];

    $critical = $service->resolveBatch(
      1,
      'caster',
      ['target'],
      $spell,
      1,
      15,
      0,
      2,
      NULL,
      [
        'roll' => 20,
        'total' => 20,
        'degree' => 'critical_success',
      ]
    );
    $success = $service->resolveBatch(
      1,
      'caster',
      ['target'],
      $spell,
      1,
      15,
      0,
      2,
      NULL,
      [
        'roll' => 15,
        'total' => 15,
        'degree' => 'success',
      ]
    );

    $this->assertSame(4, $critical['damage']);
    $this->assertCount(
      1,
      array_filter(
        $critical['target_results'][0]['mutations'],
        static fn(array $mutation): bool =>
          $mutation['kind'] === 'persistent_damage'
      )
    );
    $this->assertCount(
      0,
      array_filter(
        $success['target_results'][0]['mutations'],
        static fn(array $mutation): bool =>
          $mutation['kind'] === 'persistent_damage'
      )
    );
  }

  public function testForceBoltAutomaticallyHitsAndHeightensEveryTwoRanks(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'hp' => 30,
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'force_bolt',
      'rank' => 1,
      'damage' => [[
        'formula' => '1d4+1',
        'type' => 'force',
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 2,
        'text' => 'The damage increases by 1d4+1.',
      ]],
    ];

    $base = $service->resolveBatch(
      1, 'caster', ['target'], $spell, 1, 15, 0, 1
    );
    $heightened = $service->resolveBatch(
      1, 'caster', ['target'], $spell, 3, 15, 0, 1
    );

    $this->assertSame('automatic', $base['target_results'][0]['degree']);
    $this->assertNull($base['target_results'][0]['roll']);
    $this->assertSame(2, $base['damage']);
    $this->assertSame(4, $heightened['damage']);
  }

  public function testAugmentSummoningRequiresOwnedSummonAndAddsSharedBonus(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster","character_id":"77"}',
      ], [
        'id' => 2,
        'entity_id' => 'summon',
        'entity_ref' => '{"entity_id":"summon","owner_character_id":"77","traits":["summoned"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'augment_summoning',
      'target_preconditions' => [
        'required_traits' => ['summoned'],
        'ownership' => 'summoned_by_source',
      ],
      'mutations' => [[
        'kind' => 'modifier_effect',
        'definition_id' => 'spell-augment-summoning',
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['attack', 'saving_throw'],
          'value' => 1,
          'modifier_type' => 'status',
        ],
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['summon'],
      $spell,
      1,
      15,
      0,
      1
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(['attack', 'saving_throw'], $mutation['value_payload']['stats']);
    $this->assertSame(60, $mutation['duration']['seconds']);
  }

  public function testAugmentSummoningRejectsOtherOwnerSummon(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster","character_id":"77"}',
      ], [
        'id' => 2,
        'entity_id' => 'summon',
        'entity_ref' => '{"entity_id":"summon","owner_character_id":"88","traits":["summoned"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage(
      'requires a target summoned by the source actor'
    );
    $service->resolveBatch(
      1,
      'caster',
      ['summon'],
      [
        'id' => 'augment_summoning',
        'target_preconditions' => [
          'required_traits' => ['summoned'],
          'ownership' => 'summoned_by_source',
        ],
        'mutations' => [[
          'kind' => 'modifier_effect',
          'definition_id' => 'spell-augment-summoning',
          'value_payload' => [
            'stats' => ['attack'],
            'value' => 1,
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );
  }

  public function testAgileFeetBuildsSpeedTerrainAndMovementActionEffects(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      1,
      'caster',
      [],
      [
        'id' => 'agile_feet',
        'targets' => 'self',
        'mutations' => [[
          'kind' => 'modifier_effect',
          'definition_id' => 'spell-agile-feet-speed',
          'duration' => [
            'type' => 'until_trigger',
            'trigger' => 'end_of_turn',
          ],
          'application_policy' => ['apply_to_source' => TRUE],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['speed'],
            'value' => 5,
            'modifier_type' => 'status',
            'ignore_difficult_terrain' => TRUE,
          ],
        ], [
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-agile-feet-movement',
          'duration' => [
            'type' => 'until_trigger',
            'trigger' => 'end_of_turn',
          ],
          'application_policy' => [
            'apply_to_source' => TRUE,
            'consume_on_use' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'restricted_action_pool',
            'allowed_scopes' => ['stride', 'step'],
            'remaining' => 1,
            'expires' => 'end_of_turn',
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame(5, $mutations[0]['value_payload']['value']);
    $this->assertTrue(
      $mutations[0]['value_payload']['ignore_difficult_terrain']
    );
    $this->assertSame(
      ['stride', 'step'],
      $mutations[1]['value_payload']['allowed_scopes']
    );
  }

  public function testAlarmBindsPlacedWardRuntimeAnchorAndInputs(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'alarm',
      'targeting' => 'area_origin',
      'targets' => 'self',
      'mutations' => [[
        'kind' => 'effect_instance_upsert',
        'definition_id' => 'spell-alarm-ward',
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 28800],
        'application_policy' => [
          'apply_to_source' => TRUE,
          'replace_source_definition' => TRUE,
        ],
        'value_payload' => [
          'kind' => 'area_entry_effect',
          'shape' => 'burst',
          'radius_ft' => 20,
          'runtime_bindings' => [
            'anchor_hex' => 'target_hex',
            'room_id' => 'room_id',
            'password' => 'alarm_password',
            'notification' => 'alarm_notification',
          ],
        ],
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      [],
      $spell,
      1,
      15,
      0,
      10,
      NULL,
      NULL,
      [
        'target_hex' => ['q' => 3, 'r' => 4],
        'room_id' => 'room-1',
        'alarm_password' => 'moonrise',
        'alarm_notification' => 'mental',
      ]
    );

    $payload = $result['target_results'][0]['mutations'][0]
      ['value_payload'];
    $this->assertSame(['q' => 3, 'r' => 4], $payload['anchor_hex']);
    $this->assertSame('room-1', $payload['room_id']);
    $this->assertSame('moonrise', $payload['password']);
    $this->assertSame('mental', $payload['notification']);
  }

  public function testAncestralMemoriesBuildsOneUseSpellAccuracyEffect(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      1,
      'caster',
      [],
      [
        'id' => 'ancestral_memories',
        'range' => 'self',
        'targets' => 'self',
        'mutations' => [[
          'kind' => 'modifier_effect',
          'definition_id' => 'spell-ancestral-memories-attack',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 60,
          ],
          'application_policy' => [
            'apply_to_source' => TRUE,
            'consume_on_use' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['spell_attack'],
            'value' => 1,
            'modifier_type' => 'status',
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(['spell_attack'], $mutation['value_payload']['stats']);
    $this->assertSame(1, $mutation['value_payload']['value']);
    $this->assertSame(60, $mutation['duration']['seconds']);
    $this->assertTrue(
      $mutation['application_policy']['consume_on_use']
    );
  }

  public function testHealTwoActionAddsFlatAndAngelicHaloHealing(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'healer',
        'team' => 'player',
        'position_q' => 2,
        'position_r' => 0,
        'entity_ref' => '{"entity_id":"healer"}',
      ], [
        'id' => 2,
        'entity_id' => 'halo-caster',
        'team' => 'player',
        'position_q' => 0,
        'position_r' => 0,
        'entity_ref' => '{"entity_id":"halo-caster"}',
      ], [
        'id' => 3,
        'entity_id' => 'ally',
        'team' => 'player',
        'position_q' => 1,
        'position_r' => 0,
        'hp' => 10,
        'entity_ref' => '{"entity_id":"ally"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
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
      ]]);
    $rolls = new EffectRollModifierService(
      $number,
      new CombatCalculator()
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );

    $result = $service->resolveBatch(
      1,
      'healer',
      ['ally'],
      [
        'id' => 'heal',
        'rank' => 1,
        'healing' => ['formula' => '1d8'],
        'healing_flat_bonus_per_rank' => 8,
        'heightened_scaling' => [[
          'type' => 'step',
          'step' => 1,
          'text' => 'The amount of healing increases by 1d8.',
        ]],
      ],
      1,
      15,
      0,
      2
    );

    $this->assertSame(11, $result['healing']);
    $this->assertSame(
      11,
      $result['target_results'][0]['mutations'][0]['amount']
    );
  }

  public function testHealOneAndThreeActionVariantsDoNotAddTwoActionFlatBonus(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'living',
        'hp' => 10,
        'entity_ref' => '{"entity_id":"living"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $rolls = new EffectRollModifierService(
      $number,
      new CombatCalculator()
    );
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffectsByPayloadKind')
      ->with('healing_aura')
      ->willReturn([]);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );
    $base = [
      'id' => 'heal',
      'rank' => 1,
      'healing' => ['formula' => '1d8'],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 1,
        'text' => 'The amount of healing increases by 1d8.',
      ]],
    ];

    $one = $service->resolveBatch(
      1, 'caster', ['living'], $base, 1, 15, 0, 1
    );
    $three = $service->resolveBatch(
      1,
      'caster',
      ['living'],
      $base,
      1,
      15,
      0,
      3
    );

    $this->assertSame(1, $one['healing']);
    $this->assertSame(1, $three['healing']);
  }

  public function testAngelicHaloBuildsOneMinuteSourceAura(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      1,
      'caster',
      [],
      [
        'id' => 'angelic_halo',
        'targets' => 'self',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-angelic-halo',
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
          'application_policy' => [
            'apply_to_source' => TRUE,
            'replace_source_definition' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'healing_aura',
            'qualifying_spells' => ['heal'],
            'radius_ft' => 15,
            'recipient_team' => 'ally',
            'value_per_cast_rank' => 2,
            'modifier_type' => 'status',
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(60, $mutation['duration']['seconds']);
    $this->assertSame(
      ['heal'],
      $mutation['value_payload']['qualifying_spells']
    );
  }

  public function testKnowTheWayQueuesSelfGmAdjudication(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('hasActiveTargetEffectDefinition')
      ->willReturn(FALSE);
    $rolls = new EffectRollModifierService(
      $number,
      new CombatCalculator()
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      [],
      [
        'id' => 'know_direction',
        'mutations' => [[
          'kind' => 'gm_adjudication',
          'target_scopes' => ['participant'],
          'application_policy' => [
            'apply_to_source' => TRUE,
          ],
          'value_payload' => [
            'adjudication_type' => 'know_the_way',
          ],
        ]],
      ],
      1,
      15,
      0,
      2
    );

    $this->assertSame(
      'caster',
      $result['target_results'][0]['target_id']
    );
    $this->assertSame(
      'know_the_way',
      $result['target_results'][0]['mutations'][0]
        ['value_payload']['adjudication_type']
    );
  }

  public function testReadTheAirAddsSocialSkillStatusBonusForOneMinute(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $mutation = [
      'kind' => 'modifier_effect',
      'target_scopes' => ['participant'],
      'definition_id' => 'spell-read-the-air-social-checks',
      'duration' => [
        'type' => 'fixed_seconds',
        'seconds' => 60,
      ],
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
    ];

    $result = $service->resolveBatch(
      9,
      'caster',
      [],
      [
        'id' => 'read_the_air',
        'targets' => 'self',
        'duration' => '1 minute',
        'mutations' => [$mutation],
      ],
      1,
      15,
      0,
      2
    );

    $resolved = $result['target_results'][0]['mutations'][0];
    $this->assertSame('caster', $result['target_results'][0]['target_id']);
    $this->assertSame(60, $resolved['duration']['seconds']);
    $this->assertSame(1, $resolved['value_payload']['value']);
    $this->assertSame(
      [
        'skill:deception',
        'skill:diplomacy',
        'skill:intimidation',
        'skill:performance',
      ],
      $resolved['value_payload']['stats']
    );
  }

  public function testWashYourLuckCreatesOneUseFortuneEffectAndImmunity(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('hasActiveTargetEffectDefinition')
      ->willReturn(FALSE);
    $rolls = new EffectRollModifierService(
      $number,
      new CombatCalculator()
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );
    $mutation = [
      'kind' => 'effect_instance_upsert',
      'target_scopes' => ['participant'],
      'definition_id' => 'spell-wash-your-luck',
      'duration' => [
        'type' => 'fixed_seconds',
        'seconds' => 60,
      ],
      'application_policy' => [
        'consume_on_use' => TRUE,
        'replace_source_definition' => TRUE,
      ],
      'trigger_policy' => [
        'on_consume' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-wash-your-luck-immunity',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 600,
          ],
          'value_payload' => [
            'kind' => 'temporary_immunity',
            'spell_id' => 'wash_your_luck',
          ],
        ]],
      ],
      'value_payload' => [
        'kind' => 'roll_fortune_effect',
        'cancels_misfortune' => TRUE,
        'uses' => 1,
      ],
    ];

    $result = $service->resolveBatch(
      9,
      'caster',
      [],
      [
        'id' => 'wash_your_luck',
        'targets' => 'self',
        'temporary_immunity_definition_id' =>
          'spell-wash-your-luck-immunity',
        'temporary_immunity_scope' => 'source',
        'mutations' => [$mutation],
      ],
      1,
      15,
      0,
      2
    );

    $resolved = $result['target_results'][0]['mutations'][0];
    $this->assertSame('caster', $result['target_results'][0]['target_id']);
    $this->assertTrue(
      $resolved['value_payload']['cancels_misfortune']
    );
    $this->assertSame(60, $resolved['duration']['seconds']);
    $immunity = $resolved['trigger_policy']['on_consume'][0];
    $this->assertSame(
      'spell-wash-your-luck-immunity',
      $immunity['definition_id']
    );
    $this->assertSame(600, $immunity['duration']['seconds']);
  }

  public function testWashYourLuckConsumesOnMisfortuneSavingThrow(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"instance_id":"target"}',
      ]],
    ]);
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getFortuneFlags')
      ->with(2, 9)
      ->willReturn([
        'has_fortune' => FALSE,
        'has_misfortune' => TRUE,
      ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->expects($this->once())
      ->method('rollPathfinderDie')
      ->with(20)
      ->willReturn(14);
    $rolls = new EffectRollModifierService($number, new CombatCalculator());
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->with('participant', 'target')
      ->willReturn([[
        'id' => 72,
        'definition_id' => 'spell-wash-your-luck',
        'value_payload' => [
          'kind' => 'roll_fortune_effect',
          'cancels_misfortune' => TRUE,
        ],
      ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(72)
      ->willReturn(['expired' => 1, 'follow_ups' => []]);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $conditions,
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'test_save_spell',
        'save_type' => 'will',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'test-save-effect',
          'value_payload' => ['kind' => 'test'],
        ]],
      ],
      1,
      15,
      0,
      2
    );

    $this->assertSame(
      14,
      $result['target_results'][0]['roll']
    );
    $this->assertSame(
      'failure',
      $result['target_results'][0]['degree']
    );
    $this->assertTrue(
      $result['target_results'][0]['roll_policy']
        ['fortune_misfortune_cancelled']
    );
    $this->assertSame(
      [14],
      $result['target_results'][0]['roll_policy']['natural_rolls']
    );
  }

  public function testTameBuildsScopedAttitudeEffectAndDailyImmunity(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'dog',
        'entity_ref' => '{"instance_id":"dog","traits":["animal","domesticated"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(10);
    $rolls = new EffectRollModifierService($number, new CombatCalculator());
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('hasActiveTargetEffectDefinition')
      ->willReturn(FALSE);
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getFortuneFlags')->willReturn([]);
    $conditions->method('hasCondition')->willReturn(FALSE);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $conditions,
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );
    $attitude_mutation = [
      'kind' => 'effect_instance_upsert',
      'target_scopes' => ['participant'],
      'definition_id' => 'spell-tame-attitude',
      'degree' => 'failure',
      'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
      'rank_overrides' => [[
        'minimum_rank' => 3,
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 600],
      ]],
      'value_payload' => [
        'kind' => 'relationship_attitude_override',
        'attitude_step' => 1,
        'against_source_actor' => TRUE,
      ],
    ];
    $immunity_mutation = [
      'kind' => 'effect_instance_upsert',
      'target_scopes' => ['participant'],
      'definition_id' => 'spell-tame-immunity',
      'duration' => ['type' => 'fixed_seconds', 'seconds' => 86400],
      'value_payload' => [
        'kind' => 'temporary_immunity',
        'spell_id' => 'tame',
      ],
    ];

    $result = $service->resolveBatch(
      9,
      'caster',
      ['dog'],
      [
        'id' => 'tame',
        'save_type' => 'will',
        'temporary_immunity_definition_id' =>
          'spell-tame-immunity',
        'target_preconditions' => [
          'required_traits' => ['animal', 'domesticated'],
          'excluded_traits' => ['hostile'],
        ],
        'mutations' => [$attitude_mutation, $immunity_mutation],
      ],
      3,
      15,
      0,
      2
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame('failure', $result['target_results'][0]['degree']);
    $this->assertSame(
      'caster',
      $mutations[0]['value_payload']['against_entity_ref']
    );
    $this->assertSame(600, $mutations[0]['duration']['seconds']);
    $this->assertSame(86400, $mutations[1]['duration']['seconds']);
  }

  public function testTameRejectsNonDomesticatedTarget(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'wolf',
        'entity_ref' => '{"instance_id":"wolf","traits":["animal"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("requires target trait 'domesticated'");
    $service->resolveBatch(
      9,
      'caster',
      ['wolf'],
      [
        'id' => 'tame',
        'target_preconditions' => [
          'required_traits' => ['animal', 'domesticated'],
          'excluded_traits' => ['hostile'],
        ],
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'spell-tame-attitude',
        ]],
      ],
      1,
      15,
      0,
      2
    );
  }

  public function testWildingWordAppliesSustainedPenaltyAndImmunity(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'animal',
        'entity_ref' => '{"instance_id":"animal","traits":["animal"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(12);
    $rolls = new EffectRollModifierService($number, new CombatCalculator());
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('hasActiveTargetEffectDefinition')
      ->willReturn(FALSE);
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getFortuneFlags')->willReturn([]);
    $conditions->method('hasCondition')->willReturn(FALSE);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $conditions,
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );
    $mutations = [[
      'kind' => 'modifier_effect',
      'target_scopes' => ['participant'],
      'definition_id' => 'spell-wilding-word-penalty',
      'degree' => 'success',
      'duration' => [
        'type' => 'until_trigger',
        'trigger' => 'sustained_spell_end',
      ],
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['attack', 'skill'],
        'value' => -2,
        'modifier_type' => 'status',
        'against_source_actor' => TRUE,
      ],
    ], [
      'kind' => 'effect_instance_upsert',
      'target_scopes' => ['participant'],
      'definition_id' => 'spell-wilding-word-immunity',
      'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
      'value_payload' => [
        'kind' => 'temporary_immunity',
        'spell_id' => 'wilding_word',
      ],
    ]];

    $result = $service->resolveBatch(
      9,
      'caster',
      ['animal'],
      [
        'id' => 'wilding_word',
        'save_type' => 'will',
        'duration' => 'sustained up to 1 minute',
        'temporary_immunity_definition_id' =>
          'spell-wilding-word-immunity',
        'target_preconditions' => [
          'required_any_traits' => ['animal', 'fungus', 'plant'],
        ],
        'mutations' => $mutations,
      ],
      1,
      10,
      0,
      1
    );

    $resolved = $result['target_results'][0]['mutations'];
    $this->assertSame('success', $result['target_results'][0]['degree']);
    $this->assertSame(
      'caster',
      $resolved[0]['value_payload']['against_entity_ref']
    );
    $this->assertSame(-2, $resolved[0]['value_payload']['value']);
    $this->assertSame(
      'sustained_spell_end',
      $resolved[0]['duration']['trigger']
    );
    $this->assertSame(60, $resolved[1]['duration']['seconds']);
  }

  public function testWildingWordCriticalFailureAppliesSickenedTwo(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'plant',
        'entity_ref' => '{"instance_id":"plant","traits":["plant"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $rolls = new EffectRollModifierService($number, new CombatCalculator());
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getFortuneFlags')->willReturn([]);
    $conditions->method('hasCondition')->willReturn(FALSE);
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('hasActiveTargetEffectDefinition')
      ->willReturn(FALSE);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $conditions,
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['plant'],
      [
        'id' => 'wilding_word',
        'save_type' => 'will',
        'duration' => 'sustained up to 1 minute',
        'target_preconditions' => [
          'required_any_traits' => ['animal', 'fungus', 'plant'],
        ],
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-wilding-word-sickened',
          'degree' => 'critical_failure',
          'duration' => [
            'type' => 'until_trigger',
            'trigger' => 'sustained_spell_end',
          ],
          'value_payload' => [
            'kind' => 'damage_consequence_effect',
            'against_source_actor' => TRUE,
            'condition' => 'sickened',
            'value' => 2,
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );

    $consequence = $result['target_results'][0]['mutations'][0]
      ['value_payload'];
    $this->assertSame(
      'critical_failure',
      $result['target_results'][0]['degree']
    );
    $this->assertSame('caster', $consequence['against_entity_ref']);
    $this->assertSame('sickened', $consequence['condition']);
    $this->assertSame(2, $consequence['value']);
  }

  public function testShroudOfNightWillingAllySelectsFailureWithoutRoll(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"instance_id":"ally","darkvision":false}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->expects($this->never())->method('rollPathfinderDie');
    $rolls = new EffectRollModifierService($number, new CombatCalculator());
    $conditions = $this->createMock(ConditionManager::class);
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('hasActiveTargetEffectDefinition')
      ->willReturn(FALSE);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $conditions,
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );
    $mutations = [[
      'kind' => 'effect_instance_upsert',
      'target_scopes' => ['participant'],
      'definition_id' => 'spell-shroud-of-night-vision',
      'degree' => 'failure',
      'duration' => [
        'type' => 'until_trigger',
        'trigger' => 'sustained_spell_end',
      ],
      'value_payload' => [
        'kind' => 'vision_impairment',
        'concealed_observers' => 'others',
        'darkvision_bypasses' => TRUE,
      ],
    ], [
      'kind' => 'effect_instance_upsert',
      'target_scopes' => ['participant'],
      'definition_id' => 'spell-shroud-of-night-immunity',
      'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
      'value_payload' => [
        'kind' => 'temporary_immunity',
        'spell_id' => 'shroud_of_night',
      ],
    ]];

    $result = $service->resolveBatch(
      9,
      'caster',
      ['ally'],
      [
        'id' => 'shroud_of_night',
        'save_type' => 'will',
        'allows_willing_ally_save_degree' => TRUE,
        'temporary_immunity_definition_id' =>
          'spell-shroud-of-night-immunity',
        'mutations' => $mutations,
      ],
      1,
      15,
      0,
      1,
      NULL,
      NULL,
      ['willing_ally_save_degree' => 'failure']
    );

    $resolved = $result['target_results'][0];
    $this->assertSame('failure', $resolved['degree']);
    $this->assertNull($resolved['roll']);
    $this->assertSame(
      'vision_impairment',
      $resolved['mutations'][0]['value_payload']['kind']
    );
    $this->assertSame(60, $resolved['mutations'][1]['duration']['seconds']);
  }

  public function testNonWillingSpellRejectsSaveDegreeOverride(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"instance_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('does not allow willing save outcome');
    $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'ordinary_save_spell',
        'save_type' => 'will',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'definition_id' => 'ordinary-save-effect',
        ]],
      ],
      1,
      15,
      0,
      1,
      NULL,
      NULL,
      ['willing_ally_save_degree' => 'failure']
    );
  }

  public function testProtectCompanionBindsOwnedTargetAndSourceReaction(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster","character_id":"77"}',
      ], [
        'id' => 2,
        'entity_id' => 'eidolon',
        'entity_ref' => '{"instance_id":"eidolon","owner_character_id":"77","traits":["eidolon","minion"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $mutations = [[
      'kind' => 'modifier_effect',
      'target_scopes' => ['participant'],
      'target_roles' => ['companion'],
      'definition_id' => 'spell-protect-companion-ac',
      'duration' => [
        'type' => 'rounds',
        'trigger' => 'start_of_turn',
        'remaining' => 1,
      ],
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['armor_class'],
        'value' => 1,
        'modifier_type' => 'circumstance',
      ],
    ], [
      'kind' => 'modifier_effect',
      'target_scopes' => ['participant'],
      'definition_id' => 'spell-protect-companion-reaction',
      'application_policy' => [
        'apply_to_source' => TRUE,
      ],
      'value_payload' => [
        'kind' => 'protect_companion_reaction',
        'protected_target_role' => 'companion',
        'damage_reduction' => 10,
        'caster_hp_loss' => 5,
      ],
    ]];

    $result = $service->resolveBatch(
      9,
      'caster',
      [[
        'scope' => 'participant',
        'id' => 'eidolon',
        'target_role' => 'companion',
      ]],
      [
        'id' => 'protect_companion',
        'mutations' => $mutations,
      ],
      1,
      15,
      0,
      1
    );

    $by_target = [];
    foreach ($result['target_results'] as $target_result) {
      $by_target[$target_result['target_id']] = $target_result;
    }
    $this->assertSame(
      1,
      $by_target['eidolon']['mutations'][0]['value_payload']['value']
    );
    $this->assertSame(
      'eidolon',
      $by_target['caster']['mutations'][0]['value_payload']
        ['protected_target_ref']
    );
  }

  public function testObjectReadingReflectsStoredImprintInGmContext(): void {
    $effects = $this->createMock(EffectLifecycleService::class);
    $effects->method('activeTargetEffects')
      ->with('object', 'object-7')
      ->willReturn([[
        'definition_id' => 'spell-imprint-message',
        'value_payload' => [
          'kind' => 'psychic_object_imprint',
          'imprinted_message' => 'Trust the eastern door.',
        ],
      ]]);
    $chat = $this->createMock(RoomChatService::class);
    $chat->expects($this->once())
      ->method('postMessage')
      ->willReturnCallback(function (...$arguments): array {
        $options = $arguments[11] ?? [];
        $this->assertSame(
          'Trust the eastern door.',
          $options['gm_context']['target_object']['imprints'][0]
            ['message']
        );
        return [
          'message' => ['message' => 'Mira reads the object.'],
          'gm_response' => [
            'message' => 'The object holds a warning.',
          ],
        ];
      });
    $service = new GmSpellAdjudicationService($chat, $effects);
    $result = $service->adjudicate(
      [
        'scope' => 'object',
        'id' => 'object-7',
      ],
      [
        'value_payload' => [
          'adjudication_type' => 'object_reading',
          'gm_prompt' => 'Read one emotional event.',
        ],
      ],
      [
        'campaign_id' => 7,
        'room_id' => 'room-1',
        'spell_id' => 'object_reading',
        'spell_name' => 'Object Reading',
        'cast_rank' => 1,
        'source' => ['id' => 'caster'],
        'runtime_context' => [
          'actor_id' => 'caster',
          'actor_name' => 'Mira',
          'character_id' => 44,
          'dungeon_data' => [
            'active_room_id' => 'room-1',
            'rooms' => [[
              'room_id' => 'room-1',
            ]],
          ],
        ],
      ]
    );

    $this->assertSame(
      'The object holds a warning.',
      $result['narration']
    );
  }

  public function testHeatMetalItemAdjudicationIncludesCarrierContext(): void {
    $chat = $this->createMock(RoomChatService::class);
    $chat->expects($this->once())
      ->method('postMessage')
      ->willReturnCallback(function (...$arguments): array {
        $options = $arguments[11] ?? [];
        $this->assertSame(
          'fighter',
          $options['gm_context']['target_object']['owner_ref']
        );
        $this->assertSame(
          'carried',
          $options['gm_context']['target_object']['location_type']
        );
        return [
          'message' => ['message' => 'Heat Metal resolves.'],
          'gm_response' => [
            'message' => 'The fighter releases the searing blade.',
          ],
        ];
      });
    $service = new GmSpellAdjudicationService($chat);
    $result = $service->adjudicate(
      ['scope' => 'item', 'id' => 'sword-7'],
      [
        'value_payload' => [
          'adjudication_type' => 'heat_metal_carried_item',
          'gm_prompt' => 'Resolve the held metal item.',
          'runtime_inputs' => [[
            'key' => 'release_hot_item',
            'required' => FALSE,
          ]],
        ],
      ],
      [
        'campaign_id' => 7,
        'room_id' => 'room-1',
        'spell_id' => 'heat_metal',
        'spell_name' => 'Heat Metal',
        'cast_rank' => 2,
        'source' => ['id' => 'caster'],
        'runtime_context' => [
          'actor_id' => 'caster',
          'actor_name' => 'Mira',
          'character_id' => 44,
          'release_hot_item' => 'yes',
          'dungeon_data' => [
            'active_room_id' => 'room-1',
            'rooms' => [['room_id' => 'room-1']],
            'entities' => [[
              'entity_instance_id' => 'fighter',
              'state' => [
                'inventory' => [
                  'carried' => [[
                    'item_instance_id' => 'sword-7',
                    'name' => 'Sword',
                  ]],
                ],
              ],
            ]],
          ],
        ],
      ]
    );
    $this->assertSame(
      'The fighter releases the searing blade.',
      $result['narration']
    );
  }

  public function testApproximateQueuesGmAdjudicationAfterStateResolution(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster","character_id":"44","name":"Mira"}',
      ]],
    ]);
    $chat = $this->createMock(RoomChatService::class);
    $chat->expects($this->once())
      ->method('postMessage')
      ->willReturn([
        'message' => ['message' => 'Mira casts Approximate.'],
        'gm_response' => [
          'message' => 'About 200 coins are clearly visible.',
        ],
      ]);
    $number = $this->createMock(NumberGenerationService::class);
    $contract = new CombatResolutionContractService();
    $effect_application = new EffectApplicationService(
      $this->createMock(Connection::class),
      new EffectMutationContractService(),
      new EffectTargetAdapterRegistryService(),
      $contract
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      $contract,
      new EffectRollModifierService($number, new CombatCalculator()),
      $effect_application,
      NULL,
      NULL,
      NULL,
      NULL,
      new GmSpellAdjudicationService($chat)
    );

    $result = $service->resolve(
      9,
      'caster',
      [],
      [
        'id' => 'approximate',
        'name' => 'Approximate',
        'mutations' => [[
          'kind' => 'gm_adjudication',
          'target_scopes' => ['participant'],
          'application_policy' => ['apply_to_source' => TRUE],
          'value_payload' => [
            'adjudication_type' => 'approximate_visible_objects',
            'runtime_inputs' => [['key' => 'object_kind']],
            'gm_prompt' => 'Estimate the visible quantity.',
          ],
        ]],
      ],
      1,
      15,
      0,
      2,
      NULL,
      NULL,
      [
        'campaign_id' => 7,
        'room_id' => 'room-1',
        'actor_id' => 'caster',
        'actor_name' => 'Mira',
        'character_id' => 44,
        'target_hex' => ['q' => 2, 'r' => 3],
        'object_kind' => 'dented copper coins',
        'dungeon_data' => [
          'active_room_id' => 'room-1',
          'rooms' => [[
            'room_id' => 'room-1',
            'description' => 'A dusty vault.',
          ]],
        ],
      ]
    );

    $this->assertSame([], $result['application']['target_results']);
    $this->assertSame(
      'About 200 coins are clearly visible.',
      $result['gm_adjudications'][0]['narration']
    );
  }

  public function testBullhornBuildsPerformanceReachAndUsageContract(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      [],
      [
        'id' => 'bullhorn',
        'targets' => 'self',
        'mutations' => [[
          'kind' => 'modifier_effect',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-bullhorn-performance',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 600,
          ],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['skill:performance'],
            'value' => 1,
            'modifier_type' => 'status',
          ],
        ], [
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-bullhorn-reach',
          'value_payload' => [
            'kind' => 'sensory_reach',
            'sense' => 'hearing',
            'max_ft' => 50,
            'requires_explicit_use' => TRUE,
          ],
          'rank_overrides' => [[
            'minimum_rank' => 7,
            'value_payload' => ['max_ft' => 530],
          ]],
        ], [
          'kind' => 'gm_adjudication',
          'target_scopes' => ['participant'],
          'value_payload' => [
            'adjudication_type' => 'bullhorn_usage_explanation',
            'gm_prompt' => 'Explain explicit Bullhorn use.',
          ],
        ]],
      ],
      7,
      15,
      0,
      2
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame(1, $mutations[0]['value_payload']['value']);
    $this->assertSame(
      ['skill:performance'],
      $mutations[0]['value_payload']['stats']
    );
    $this->assertSame(530, $mutations[1]['value_payload']['max_ft']);
    $this->assertTrue(
      $mutations[1]['value_payload']['requires_explicit_use']
    );
    $this->assertSame(
      'bullhorn_usage_explanation',
      $mutations[2]['value_payload']['adjudication_type']
    );
  }

  public function testDetectMagicQueuesCanonicalMagicSensePulse(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      [],
      [
        'id' => 'detect_magic',
        'mutations' => [[
          'kind' => 'gm_adjudication',
          'target_scopes' => ['participant'],
          'application_policy' => [
            'apply_to_source' => TRUE,
          ],
          'value_payload' => [
            'adjudication_type' => 'detect_magic',
            'runtime_inputs' => [[
              'key' => 'ignore_known_magic',
              'required' => FALSE,
            ]],
            'gm_prompt' => 'Pulse the magic sense.',
          ],
        ]],
      ],
      4,
      15,
      0,
      2
    );

    $this->assertSame(
      'detect_magic',
      $result['target_results'][0]['mutations'][0]
        ['value_payload']['adjudication_type']
    );
    $this->assertSame(
      'caster',
      $result['effect_batch']['targets'][0]['target']['id']
    );
  }

  public function testGhostSoundCreatesSustainedHexIllusionContract(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      [[
        'scope' => 'hex',
        'id' => '4:0',
      ]],
      [
        'id' => 'ghost_sound',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['hex'],
          'definition_id' => 'spell-ghost-sound',
          'value_payload' => [
            'kind' => 'sensory_illusion',
            'sense' => 'hearing',
            'sound_radius_ft' => 25,
            'allows_disbelief' => TRUE,
            'runtime_bindings' => [
              'sound_description' => 'sound_description',
              'disbelief_dc' => 'spell_dc',
            ],
          ],
        ]],
      ],
      5,
      15,
      0,
      2,
      NULL,
      NULL,
      [
        'sound_description' => 'a heavy door creaking',
        'spell_dc' => 20,
      ]
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame('4:0', $result['target_results'][0]['target_id']);
    $this->assertSame(
      'a heavy door creaking',
      $mutation['value_payload']['sound_description']
    );
    $this->assertSame(20, $mutation['value_payload']['disbelief_dc']);
    $this->assertArrayNotHasKey(
      'runtime_bindings',
      $mutation['value_payload']
    );
  }

  public function testBrainDrainAdjudicatesRecallUsingTargetSkill(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => json_encode([
          'instance_id' => 'caster',
        ], JSON_THROW_ON_ERROR),
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => json_encode([
          'instance_id' => 'target',
          'name' => 'Scholar',
          'skills' => [
            'occultism' => 7,
          ],
        ], JSON_THROW_ON_ERROR),
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'brain_drain',
      'rank' => 1,
      'name' => 'Brain Drain',
      'save_type' => 'basic_will',
      'damage' => [[
        'formula' => '1d8',
        'type' => 'mental',
      ]],
      'mutations' => [[
        'kind' => 'gm_adjudication',
        'degree' => 'critical_failure',
        'target_scopes' => ['participant'],
        'definition_id' => 'spell-brain-drain-recall',
        'value_payload' => [
          'adjudication_type' => 'brain_drain_recall_knowledge',
          'gm_prompt' => 'Use the supplied target skill.',
          'runtime_inputs' => [[
            'key' => 'recall_knowledge_skill',
            'required' => TRUE,
            'options' => ['occultism'],
          ]],
        ],
      ]],
    ];
    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      $spell,
      1,
      15,
      0,
      2,
      NULL,
      NULL,
      ['recall_knowledge_skill' => 'occultism']
    );

    $this->assertSame(
      'critical_failure',
      $result['target_results'][0]['degree']
    );
    $this->assertSame(
      7,
      $result['adjudication_targets'][0]['actor_entity']
        ['skills']['occultism']
    );
    $mutation = array_values(array_filter(
      $result['target_results'][0]['mutations'],
      static fn(array $candidate): bool =>
        ($candidate['kind'] ?? '') === 'gm_adjudication'
    ))[0] ?? NULL;
    $this->assertIsArray($mutation);
    $this->assertSame('gm_adjudication', $mutation['kind']);

    $chat = $this->createMock(RoomChatService::class);
    $chat->expects($this->once())
      ->method('postMessage')
      ->willReturnCallback(function (...$arguments): array {
        $options = $arguments[11] ?? [];
        $this->assertSame(
          7,
          $options['gm_context']['target_actor']
            ['skill_modifiers']['occultism']
        );
        return [
          'message' => ['message' => 'Brain Drain resolves.'],
          'gm_response' => ['message' => 'A forbidden secret surfaces.'],
        ];
      });
    $adjudication = new GmSpellAdjudicationService($chat);
    $target = array_replace(
      $result['effect_batch']['targets'][0]['target'],
      $result['adjudication_targets'][0]
    );
    $response = $adjudication->adjudicate(
      $target,
      $mutation,
      [
        'campaign_id' => 7,
        'room_id' => 'room-1',
        'spell_id' => 'brain_drain',
        'spell_name' => 'Brain Drain',
        'cast_rank' => 1,
        'source' => [
          'id' => 'caster',
        ],
        'runtime_context' => [
          'actor_id' => 'caster',
          'actor_name' => 'Mira',
          'character_id' => 44,
          'recall_knowledge_skill' => 'occultism',
          'dungeon_data' => [
            'active_room_id' => 'room-1',
            'rooms' => [[
              'room_id' => 'room-1',
            ]],
          ],
        ],
      ]
    );
    $this->assertSame(
      'A forbidden secret surfaces.',
      $response['narration']
    );
  }

  public function testElementalBetrayalBindsElementAndHeightening(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"instance_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'elemental_betrayal',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-elemental-betrayal',
          'value_payload' => [
            'kind' => 'elemental_weakness',
            'value_formula' => 'base_plus_one_per_two_ranks',
            'base_value' => 2,
            'runtime_bindings' => [
              'element' => 'betrayal_element',
            ],
          ],
        ]],
      ],
      3,
      15,
      0,
      1,
      NULL,
      NULL,
      ['betrayal_element' => 'water']
    );

    $payload = $result['target_results'][0]['mutations'][0]
      ['value_payload'];
    $this->assertSame('water', $payload['element']);
    $this->assertSame(3, $payload['value']);
  }

  public function testHymnOfHealingMaterializesFastHealingAndTempHp(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"instance_id":"ally"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      ['ally'],
      [
        'id' => 'hymn_of_healing',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-hymn-fast',
          'value_payload' => [
            'kind' => 'fast_healing',
            'value_formula' => 'base_plus_two_per_rank',
            'base_value' => 2,
          ],
        ], [
          'kind' => 'temporary_hp',
          'target_scopes' => ['participant'],
          'amount_formula' => 'base_plus_two_per_rank',
          'base_amount' => 2,
          'source' => ['action_id' => 'spell:hymn'],
        ]],
      ],
      3,
      15,
      0,
      2
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame(6, $mutations[0]['value_payload']['value']);
    $this->assertSame(6, $mutations[1]['amount']);
  }

  public function testIllOmenUsesDegreeSpecificMisfortuneLifecycle(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"instance_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'ill_omen',
      'save_type' => 'will',
      'mutations' => [[
        'kind' => 'effect_instance_upsert',
        'degree' => 'failure',
        'target_scopes' => ['participant'],
        'application_policy' => ['consume_on_use' => TRUE],
        'value_payload' => [
          'kind' => 'roll_fortune_effect',
          'grants_misfortune' => TRUE,
          'check_kinds' => ['attack', 'skill'],
        ],
      ], [
        'kind' => 'effect_instance_upsert',
        'degree' => 'critical_failure',
        'target_scopes' => ['participant'],
        'value_payload' => [
          'kind' => 'roll_fortune_effect',
          'grants_misfortune' => TRUE,
          'check_kinds' => ['attack', 'skill'],
        ],
      ]],
    ];
    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      $spell,
      1,
      30,
      0,
      2
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame('critical_failure', $result['target_results'][0]['degree']);
    $this->assertFalse(
      (bool) ($mutation['application_policy']['consume_on_use'] ?? FALSE)
    );
  }

  public function testImprintMessageWritesReplaceableObjectImprint(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      [[
        'scope' => 'object',
        'id' => 'object-7',
      ]],
      [
        'id' => 'imprint_message',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['object'],
          'definition_id' => 'spell-imprint-message',
          'application_policy' => [
            'replace_source_definition' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'psychic_object_imprint',
            'runtime_bindings' => [
              'imprinted_message' => 'imprinted_message',
            ],
          ],
        ]],
      ],
      1,
      15,
      0,
      2,
      NULL,
      NULL,
      ['imprinted_message' => 'Trust the eastern door.']
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame('object-7', $result['target_results'][0]['target_id']);
    $this->assertSame(
      'Trust the eastern door.',
      $mutation['value_payload']['imprinted_message']
    );
    $this->assertTrue(
      $mutation['application_policy']['replace_source_definition']
    );
  }

  public function testLifeBoostUsesDoubleSpellRankFastHealing(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"instance_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'life_boost',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-life-boost',
          'duration' => ['type' => 'rounds', 'remaining' => 4],
          'value_payload' => [
            'kind' => 'fast_healing',
            'value_formula' => 'double_cast_rank',
            'value' => 2,
          ],
        ]],
      ],
      5,
      15,
      0,
      1
    );
    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(10, $mutation['value_payload']['value']);
    $this->assertSame(4, $mutation['duration']['remaining']);
  }

  public function testNeedleOfVengeanceBindsProtectedTargetAndRankDamage(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
        'team' => 'player',
      ], [
        'id' => 2,
        'entity_id' => 'foe',
        'entity_ref' => '{"instance_id":"foe"}',
        'team' => 'enemy',
      ], [
        'id' => 3,
        'entity_id' => 'ally',
        'entity_ref' => '{"instance_id":"ally"}',
        'team' => 'player',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      [[
        'scope' => 'participant',
        'id' => 'foe',
        'target_role' => 'enemy',
      ], [
        'scope' => 'participant',
        'id' => 'ally',
        'target_role' => 'protected',
      ]],
      [
        'id' => 'needle_of_vengeance',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'target_roles' => ['enemy'],
          'definition_id' => 'spell-needle-of-vengeance',
          'value_payload' => [
            'kind' => 'hostile_action_damage_consequence',
            'protected_target_role' => 'protected',
            'damage_type' => 'mental',
            'damage_formula' => 'base_plus_two_per_rank',
            'base_damage' => 2,
            'runtime_bindings' => ['spell_dc' => 'spell_dc'],
          ],
        ]],
      ],
      3,
      19,
      0,
      1,
      NULL,
      NULL,
      ['spell_dc' => 19]
    );
    $foe_result = array_values(array_filter(
      $result['target_results'],
      static fn(array $entry): bool =>
        $entry['target_id'] === 'foe'
    ))[0];
    $payload = $foe_result['mutations'][0]['value_payload'];
    $this->assertSame('ally', $payload['protected_target_ref']);
    $this->assertSame(6, $payload['damage_amount']);
    $this->assertSame(19, $payload['spell_dc']);
  }

  public function testSoulSiphonMarksActualDamageForTempHpTransfer(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"instance_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(5);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'soul_siphon',
        'save_type' => 'fortitude',
        'transfer_damage_as_temporary_hp_to_source' => TRUE,
        'damage' => [[
          'formula' => '1d4',
          'type' => 'negative',
        ]],
      ],
      1,
      15,
      0,
      1
    );
    $damage = array_values(array_filter(
      $result['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'damage'
    ))[0];
    $this->assertTrue(
      $damage['source']['transfer_damage_as_temporary_hp_to_source']
    );
  }

  public function testTouchOfCorruptionSelectsUndeadHealingBranch(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster","traits":["undead"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      ['caster'],
      [
        'id' => 'touch_of_corruption',
        'mutations' => [[
          'kind' => 'heal',
          'target_scopes' => ['participant'],
          'amount_formula' => 'base_plus_six_per_rank',
          'base_amount' => 6,
          'branch_target_traits' => ['undead'],
        ], [
          'kind' => 'modifier_effect',
          'target_scopes' => ['participant'],
          'branch_target_traits' => ['undead'],
          'requires_target_is_source' => TRUE,
          'definition_id' => 'self-damage',
          'value_payload' => ['kind' => 'modifier_effect', 'value' => 2],
        ]],
      ],
      3,
      15,
      0,
      1
    );
    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame(18, $mutations[0]['amount']);
    $this->assertSame('modifier_effect', $mutations[1]['kind']);
  }

  public function testFungalInfestationBuildsPersistentPoisonAndWeakness(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"instance_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'fungal_infestation',
        'save_type' => 'fortitude',
        'damage' => [[
          'formula' => '2d6',
          'type' => 'poison',
          'persistent' => TRUE,
        ]],
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'degree' => 'critical_failure',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-fungal-weakness',
          'value_payload' => [
            'kind' => 'damage_weakness',
            'damage_types' => ['fire', 'slashing'],
            'value_formula' => 'base_plus_two_per_two_ranks',
            'base_value' => 2,
            'linked_condition' => 'persistent_damage_poison',
          ],
        ]],
      ],
      4,
      20,
      0,
      2
    );
    $mutations = $result['target_results'][0]['mutations'];
    $persistent = array_values(array_filter(
      $mutations,
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'persistent_damage'
    ))[0];
    $weakness = array_values(array_filter(
      $mutations,
      static fn(array $mutation): bool =>
        ($mutation['value_payload']['kind'] ?? '')
          === 'damage_weakness'
    ))[0];
    $this->assertSame('poison', $persistent['damage_type']);
    $this->assertSame(4, $weakness['value_payload']['value']);
  }

  public function testSoothingMistBranchesByUndeadTrait(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'living',
        'entity_ref' => '{"instance_id":"living","traits":["humanoid"]}',
      ], [
        'id' => 3,
        'entity_id' => 'undead',
        'entity_ref' => '{"instance_id":"undead","traits":["undead"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(4);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'soothing_mist',
      'save_type' => 'basic_fortitude',
      'mutations' => [[
        'kind' => 'heal',
        'target_scopes' => ['participant'],
        'amount' => 8,
        'excluded_target_traits' => ['undead'],
      ], [
        'kind' => 'persistent_damage',
        'degree' => 'failure',
        'target_scopes' => ['participant'],
        'branch_target_traits' => ['undead'],
        'condition' => 'persistent_damage_positive',
        'damage_type' => 'positive',
        'amount' => 2,
      ]],
    ];
    $living = $service->resolveBatch(
      9, 'caster', ['living'], $spell,       2, 10, 0, 2
    );
    $undead = $service->resolveBatch(
      9, 'caster', ['undead'], $spell,       2, 10, 0, 2
    );
    $this->assertSame(
      'heal',
      $living['target_results'][0]['mutations'][0]['kind']
    );
    $this->assertSame(
      'persistent_damage',
      $undead['target_results'][0]['mutations'][0]['kind']
    );
  }

  public function testAnimatedAssaultUsesCastAndSustainDamagePhases(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"instance_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(9);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'animated_assault',
      'rank' => 2,
      'save_type' => 'basic_reflex',
      'damage' => [[
        'formula' => '2d10',
        'type' => 'bludgeoning',
        'application_phase' => 'cast',
      ], [
        'formula' => '1d10',
        'type' => 'bludgeoning',
        'application_phase' => 'sustain',
      ]],
    ];

    $cast = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      $spell,
      2,
      15,
      0,
      2
    );
    $sustain = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      $spell,
      2,
      15,
      0,
      1,
      NULL,
      NULL,
      ['is_sustain_spell' => TRUE]
    );

    $this->assertSame(18, $cast['damage']);
    $this->assertSame(9, $sustain['damage']);
  }

  public function testBlisteringInvectiveAppliesLanguageSaveBonus(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"instance_id":"target","will_save":0}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(5);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $spell = [
      'id' => 'blistering_invective',
      'save_type' => 'will',
      'language_dependent_save_bonus' => [
        'runtime_input' => 'target_understands_language',
        'when_value' => 'no',
        'bonus' => 4,
      ],
      'damage' => [[
        'formula' => '2d6',
        'type' => 'fire',
        'persistent' => TRUE,
      ]],
    ];

    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      $spell,
      2,
      8,
      0,
      2,
      NULL,
      NULL,
      ['target_understands_language' => 'no']
    );
    $this->assertSame(
      'success',
      $result['target_results'][0]['degree']
    );
  }

  public function testNoxiousVaporsBuildsAreaSaveAndConcealmentEffects(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"instance_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'noxious_vapors',
        'rank' => 1,
        'save_type' => 'basic_fortitude',
        'damage' => [[
          'formula' => '1d6',
          'type' => 'poison',
        ]],
        'mutations' => [[
          'kind' => 'condition_apply',
          'target_scopes' => ['participant'],
          'condition' => 'concealed',
          'value' => 1,
          'duration' => ['type' => 'rounds', 'remaining' => 1],
        ], [
          'kind' => 'condition_apply',
          'degree' => 'critical_failure',
          'target_scopes' => ['participant'],
          'condition' => 'sickened',
          'value' => 1,
          'duration' => ['type' => 'rounds', 'remaining' => 1],
        ]],
      ],
      1,
      20,
      0,
      2
    );
    $mutations = $result['target_results'][0]['mutations'];
    $conditions = array_column(
      array_values(array_filter(
        $mutations,
        static fn(array $mutation): bool =>
          $mutation['kind'] === 'condition_apply'
      )),
      'condition'
    );
    $this->assertContains('concealed', $conditions);
    $this->assertContains('sickened', $conditions);
    $this->assertSame(
      'critical_failure',
      $result['target_results'][0]['degree']
    );
  }

  public function testInvisibleItemCreatesUndetectedPerceptionEffect(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      [[
        'scope' => 'item',
        'id' => 'item-7',
      ]],
      [
        'id' => 'invisible_item',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['item'],
          'definition_id' => 'spell-invisible-item',
          'value_payload' => [
            'kind' => 'object_invisibility',
            'initial_visibility' => 'undetected',
            'perception_transition' => 'hidden_target',
            'expire_on_trigger' => 'hostile_action',
          ],
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 3600,
          ],
        ]],
      ],
      1,
      15,
      0,
      2
    );
    $mutation = $result['target_results'][0]['mutations'][0];

    $this->assertSame(
      'undetected',
      $mutation['value_payload']['initial_visibility']
    );
    $this->assertSame(
      'hidden_target',
      $mutation['value_payload']['perception_transition']
    );
  }

  public function testBloodWardBindsAncestryAndRankFiveBonus(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"instance_id":"ally"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['ally'],
      [
        'id' => 'blood_ward',
        'rank' => 1,
        'mutations' => [[
          'kind' => 'modifier_effect',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-blood-ward',
          'value_payload' => [
            'kind' => 'modifier_effect',
            'value' => 1,
            'modifier_type' => 'status',
            'stats' => ['armor_class', 'saving_throw'],
            'runtime_bindings' => [
              'required_context_ancestries' =>
                'warded_creature_ancestry',
            ],
            'runtime_input_options' => [
              'warded_creature_ancestry' => ['dragon', 'fiend'],
            ],
          ],
          'rank_overrides' => [[
            'minimum_rank' => 5,
            'value_payload' => ['value' => 2],
          ]],
        ]],
      ],
      5,
      19,
      0,
      1,
      NULL,
      NULL,
      ['warded_creature_ancestry' => 'dragon']
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(
      ['dragon'],
      (array) $mutation['value_payload']['required_context_ancestries']
    );
    $this->assertSame(2, $mutation['value_payload']['value']);
    $this->assertArrayNotHasKey(
      'runtime_input_options',
      $mutation['value_payload']
    );
  }

  public function testInfectiousEnthusiasmBuildsSelectedSelfBonusAndAllyOffer(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"instance_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"instance_id":"ally"}',
        'team' => 'player',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    $result = $service->resolveBatch(
      9,
      'caster',
      ['ally'],
      [
        'id' => 'infectious_enthusiasm',
        'mutations' => [[
          'kind' => 'modifier_effect',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-infectious-enthusiasm',
          'application_policy' => [
            'apply_to_source' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'allowed_stats' => [
              'attack',
              'will_save',
              'charisma_skill',
            ],
            'value' => 1,
            'modifier_type' => 'status',
          ],
        ], [
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-infectious-enthusiasm-offer',
          'value_payload' => [
            'kind' => 'observed_effect_offer',
            'allowed_stats' => [
              'attack',
              'will_save',
              'charisma_skill',
            ],
            'copied_payload' => [
              'value' => 1,
              'modifier_type' => 'status',
            ],
          ],
        ]],
      ],
      1,
      15,
      0,
      2,
      NULL,
      NULL,
      ['effect_stat' => 'charisma_skill']
    );

    $this->assertCount(2, $result['target_results']);
    $by_target = [];
    foreach ($result['target_results'] as $target_result) {
      $by_target[$target_result['target_id']] =
        $target_result['mutations'][0]['value_payload'];
    }
    $self = $by_target['caster'];
    $offer = $by_target['ally'];
    $this->assertSame(
      [
        'skill:deception',
        'skill:diplomacy',
        'skill:intimidation',
        'skill:performance',
      ],
      $self['stats']
    );
    $this->assertTrue(
      $self['negate_when_subject_observed_cast']
    );
    $this->assertSame(
      $self['stats'],
      $offer['copied_payload']['stats']
    );
  }

  public function testGaleBlastAppliesAreaDamageAndCanonicalForcedMovement(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
        'position_q' => 0,
        'position_r' => 0,
      ], [
        'id' => 2,
        'entity_id' => 'defender',
        'entity_ref' => '{"entity_id":"defender"}',
        'hp' => 20,
        'fortitude' => 0,
        'position_q' => 1,
        'position_r' => 0,
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturnOnConsecutiveCalls(
      8,
      1,
      8,
      6
    );
    $movement = $this->createMock(MovementResolverService::class);
    $movement->method('computeForcedMovement')->willReturnCallback(
      static function (
        array $from,
        array $direction,
        int $distance,
        array $dungeon
      ): array {
        return [
          'actual_feet' => $distance,
          'final_hex' => [
            'q' => $distance / 5 + 1,
            'r' => 0,
          ],
          'is_forced' => TRUE,
        ];
      }

    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      ),
      NULL,
      NULL,
      $movement
    );
    $spell = [
      'id' => 'gale_blast',
      'name' => 'Gale Blast',
      'rank' => 0,
      'area' => '5-foot emanation',
      'save_type' => 'fortitude',
      'damage' => [[
        'formula' => '0',
        'type' => 'bludgeoning',
        'ability_modifier' => 'spellcasting',
      ]],
      'effects' => ['outcomes' => [
        'Critical Success' => 'The creature is unaffected.',
        'Success' => 'The creature takes half damage.',
        'Failure' => 'The creature takes full damage and is pushed 5 feet away from you.',
        'Critical Failure' => 'The creature takes double damage and is pushed 10 feet away from you.',
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 2,
        'text' => 'The damage increases by 1d6.',
      ]],
      'mutations' => [[
        'kind' => 'forced_movement',
        'target_scopes' => ['participant'],
        'degree' => 'failure',
        'distance_ft' => 5,
        'direction' => 'away_from_source',
      ], [
        'kind' => 'forced_movement',
        'target_scopes' => ['participant'],
        'degree' => 'critical_failure',
        'distance_ft' => 10,
        'direction' => 'away_from_source',
      ]],
    ];
    $context = [
      'dungeon_data' => [
        'active_room_id' => 'room',
        'rooms' => [[
          'room_id' => 'room',
          'hexes' => [
            ['q' => 0, 'r' => 0],
            ['q' => 1, 'r' => 0],
            ['q' => 2, 'r' => 0],
            ['q' => 3, 'r' => 0],
          ],
        ]],
      ],
    ];

    $failure = $service->resolveBatch(
      1, 'caster', ['defender'], $spell, 1, 15, 0, 2, 4,
      NULL, $context
    );
    $critical_failure = $service->resolveBatch(
      1, 'caster', ['defender'], $spell, 1, 15, 0, 2, 4,
      NULL, $context
    );

    $this->assertSame(4, $failure['damage']);
    $this->assertSame(
      5,
      $failure['target_results'][0]['mutations'][1]['distance_ft']
    );
    $this->assertSame(
      ['q' => 2, 'r' => 0],
      $failure['target_results'][0]['mutations'][1]['to']
    );
    $this->assertSame(8, $critical_failure['damage']);
    $this->assertSame(
      10,
      $critical_failure['target_results'][0]['mutations'][1]['distance_ft']
    );
    $this->assertSame(
      ['q' => 3, 'r' => 0],
      $critical_failure['target_results'][0]['mutations'][1]['to']
    );

    $heightened = $service->resolveBatch(
      1, 'caster', ['defender'], $spell, 3, 15, 0, 2, 4,
      NULL, $context
    );
    $this->assertSame(10, $heightened['damage']);
    $this->assertSame(
      5,
      $heightened['target_results'][0]['mutations'][1]['actual_distance_ft']
    );
  }

  public function testLightCompilesOneItemEffectAtBaseAndHeightenedRanks(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'light',
      'name' => 'Light',
      'rank' => 0,
      'mutations' => [[
        'kind' => 'effect_instance_upsert',
        'effect_kind' => 'illumination',
        'effect_name' => 'light',
        'target_scopes' => ['item', 'object'],
        'definition_id' => 'spell-light',
        'duration' => [
          'type' => 'until_trigger',
          'trigger' => 'next_daily_preparations',
        ],
        'application_policy' => [
          'replace_source_definition' => TRUE,
        ],
        'value_payload' => [
          'effect' => 'light',
          'bright_light_radius_ft' => 20,
          'dim_light_radius_ft' => 20,
        ],
        'rank_overrides' => [[
          'minimum_rank' => 4,
          'value_payload' => [
            'bright_light_radius_ft' => 60,
            'dim_light_radius_ft' => 60,
          ],
        ]],
      ]],
    ];

    $base = $service->resolveBatch(
      1,
      'caster',
      [['scope' => 'item', 'id' => 'item-lantern']],
      $spell,
      1,
      0,
      0,
      2
    );
    $heightened = $service->resolveBatch(
      1,
      'caster',
      [['scope' => 'item', 'id' => 'item-lantern']],
      $spell,
      4,
      0,
      0,
      2
    );

    $base_mutation =
      $base['effect_batch']['targets'][0]['mutations'][0];
    $heightened_mutation =
      $heightened['effect_batch']['targets'][0]['mutations'][0];
    $this->assertSame('item', $base['effect_batch']['targets'][0]['target']['scope']);
    $this->assertSame('effect_instance_upsert', $base_mutation['kind']);
    $this->assertSame('light', $base_mutation['effect_name']);
    $this->assertSame(
      20,
      $base_mutation['value_payload']['bright_light_radius_ft']
    );
    $this->assertSame(
      60,
      $heightened_mutation['value_payload']['bright_light_radius_ft']
    );
    $this->assertSame(
      'next_daily_preparations',
      $base_mutation['duration']['trigger']
    );
    $this->assertTrue(
      $base_mutation['application_policy']['replace_source_definition']
    );
    $this->assertArrayNotHasKey('rank_overrides', $heightened_mutation);
  }

  public function testSigilUsesParticipantAndObjectLifecycleContracts(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'caster',
          'entity_ref' => '{"entity_id":"caster"}',
        ],
        [
          'id' => 2,
          'entity_id' => 'target-creature',
          'entity_ref' => '{"entity_id":"target-creature"}',
        ],
      ],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'sigil',
      'name' => 'Sigil',
      'rank' => 0,
      'mutations' => [[
        'kind' => 'effect_instance_upsert',
        'target_scopes' => ['participant'],
        'definition_id' => 'spell-sigil',
        'effect_name' => 'sigil',
        'duration' => [
          'type' => 'fixed_seconds',
          'seconds' => 604800,
        ],
        'value_payload' => ['effect' => 'sigil'],
      ], [
        'kind' => 'effect_instance_upsert',
        'target_scopes' => ['item', 'object'],
        'definition_id' => 'spell-sigil',
        'effect_name' => 'sigil',
        'value_payload' => ['effect' => 'sigil'],
      ]],
    ];

    $creature = $service->resolveBatch(
      1,
      'caster',
      ['target-creature'],
      $spell,
      1,
      0,
      0,
      2
    );
    $object = $service->resolveBatch(
      1,
      'caster',
      [['scope' => 'item', 'id' => 'item-door']],
      $spell,
      1,
      0,
      0,
      2
    );

    $creature_mutation =
      $creature['effect_batch']['targets'][0]['mutations'][0];
    $object_mutation =
      $object['effect_batch']['targets'][0]['mutations'][0];
    $this->assertSame(
      604800,
      $creature_mutation['duration']['seconds']
    );
    $this->assertArrayNotHasKey('duration', $object_mutation);
    $this->assertSame('sigil', $creature_mutation['effect_name']);
  }

  public function testShieldBuildsAcImpactAndHeightenedHardness(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'shield',
      'name' => 'Shield',
      'rank' => 0,
      'targets' => 'self',
      'mutations' => [[
        'kind' => 'modifier_effect',
        'target_scopes' => ['participant'],
        'definition_id' => 'spell-shield',
        'effect_name' => 'shield',
        'value' => 1,
        'stat' => 'armor_class',
        'modifier_type' => 'circumstance',
        'duration' => [
          'type' => 'until_trigger',
          'trigger' => 'start_of_next_turn',
        ],
        'value_payload' => [
          'ac_bonus' => 1,
          'hardness' => 5,
          'impacts' => [[
            'target' => 'defenses.armorClass.otherBonuses',
            'operation' => 'add',
            'value' => 1,
          ]],
        ],
        'rank_overrides' => [
          [
            'minimum_rank' => 3,
            'value_payload' => ['hardness' => 10],
          ],
          [
            'minimum_rank' => 5,
            'value_payload' => ['hardness' => 15],
          ],
          [
            'minimum_rank' => 7,
            'value_payload' => ['hardness' => 20],
          ],
          [
            'minimum_rank' => 9,
            'value_payload' => ['hardness' => 25],
          ],
        ],
      ]],
    ];

    $cases = [
      [1, 5],
      [3, 10],
      [5, 15],
      [7, 20],
      [9, 25],
    ];
    foreach ($cases as [$rank, $hardness]) {
      $result = $service->resolveBatch(
        1,
        'caster',
        [],
        $spell,
        $rank,
        0,
        0,
        1
      );
      $mutation =
        $result['effect_batch']['targets'][0]['mutations'][0];
      $this->assertSame(
        $hardness,
        $mutation['value_payload']['hardness']
      );
      $this->assertSame(
        1,
        $mutation['value_payload']['impacts'][0]['value']
      );
      $this->assertSame(
        'start_of_next_turn',
        $mutation['duration']['trigger']
      );
    }
  }

  public function testAcidSplashUsesAttackSplashCriticalPersistentAndHeightening(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'caster',
          'entity_ref' => '{"entity_id":"caster"}',
        ],
        [
          'id' => 2,
          'entity_id' => 'defender',
          'ac' => 10,
          'hp' => 20,
          'entity_ref' => '{"entity_id":"defender"}',
        ],
      ],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(6);
    $spell = [
      'id' => 'acid_splash',
      'name' => 'Acid Splash',
      'rank' => 0,
      'requires_attack_roll' => TRUE,
      'damage' => [[
        'formula' => '1d6',
        'type' => 'acid',
        'rank_formulas' => [
          ['minimum_rank' => 1, 'formula' => '1d6'],
          [
            'minimum_rank' => 3,
            'formula' => '1d6',
            'ability_modifier' => 'spellcasting',
          ],
          [
            'minimum_rank' => 5,
            'formula' => '2d6',
            'ability_modifier' => 'spellcasting',
          ],
        ],
      ], [
        'formula' => '1',
        'type' => 'acid',
        'splash' => TRUE,
        'critical_multiplier' => 1,
        'rank_formulas' => [
          ['minimum_rank' => 1, 'formula' => '1'],
          ['minimum_rank' => 5, 'formula' => '2'],
        ],
      ], [
        'formula' => '1',
        'type' => 'acid',
        'persistent' => TRUE,
        'critical_success_only' => TRUE,
        'rank_formulas' => [
          ['minimum_rank' => 1, 'formula' => '1'],
          ['minimum_rank' => 3, 'formula' => '2'],
          ['minimum_rank' => 5, 'formula' => '3'],
        ],
      ]],
    ];
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );

    $base = $service->resolveBatch(
      1,
      'caster',
      ['defender'],
      $spell,
      1,
      15,
      6,
      2,
      NULL,
      ['degree' => 'success', 'roll' => 10, 'total' => 16]
    );
    $critical = $service->resolveBatch(
      1,
      'caster',
      ['defender'],
      $spell,
      5,
      15,
      6,
      2,
      4,
      ['degree' => 'critical_success', 'roll' => 20, 'total' => 26]
    );

    $this->assertSame(7, $base['damage']);
    $this->assertCount(
      0,
      array_filter(
        $base['target_results'][0]['mutations'],
        static fn(array $mutation): bool =>
          $mutation['kind'] === 'persistent_damage'
      )
    );
    $this->assertSame(34, $critical['damage']);
    $persistent = array_values(array_filter(
      $critical['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'persistent_damage'
    ));
    $this->assertCount(1, $persistent);
    $this->assertSame(3, $persistent[0]['amount']);
  }

  public function testRayOfFrostAppliesSlowOnlyOnCriticalSuccess(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'caster',
          'entity_ref' => '{"entity_id":"caster"}',
        ],
        [
          'id' => 2,
          'entity_id' => 'defender',
          'ac' => 10,
          'hp' => 20,
          'entity_ref' => '{"entity_id":"defender"}',
        ],
      ],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(4);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'ray_of_frost',
      'name' => 'Ray of Frost',
      'rank' => 0,
      'requires_attack_roll' => TRUE,
      'heightened_scaling' => [[
        'label' => '+1',
        'type' => 'step',
        'step' => 1,
        'text' => 'The damage increases by 1d4 and the persistent fire damage increases by 1d4.',
      ]],
      'damage' => [[
        'formula' => '1d4',
        'type' => 'cold',
        'ability_modifier' => 'spellcasting',
      ]],
      'mutations' => [[
        'kind' => 'modifier_effect',
        'target_scopes' => ['participant'],
        'definition_id' => 'spell-ray-of-frost-slow',
        'effect_name' => 'ray of frost slow',
        'degree' => 'critical_success',
        'value' => -10,
        'stats' => ['speed'],
        'modifier_type' => 'status',
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['speed'],
          'value' => -10,
          'modifier_type' => 'status',
        ],
      ]],
    ];

    $success = $service->resolveBatch(
      1,
      'caster',
      ['defender'],
      $spell,
      3,
      15,
      6,
      2,
      4,
      ['degree' => 'success', 'roll' => 10, 'total' => 16]
    );
    $critical = $service->resolveBatch(
      1,
      'caster',
      ['defender'],
      $spell,
      3,
      15,
      6,
      2,
      4,
      ['degree' => 'critical_success', 'roll' => 20, 'total' => 26]
    );

    $this->assertSame(0, count(array_filter(
      $success['effect_batch']['targets'][0]['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'modifier_effect'
    )));
    $this->assertSame(1, count(array_filter(
      $critical['effect_batch']['targets'][0]['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'modifier_effect'
    )));
    $this->assertSame(16, $success['damage']);
    $this->assertSame(32, $critical['damage']);
  }

  public function testProduceFlameUsesCriticalOnlyPersistentAndStepHeightening(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'caster',
          'entity_ref' => '{"entity_id":"caster"}',
        ],
        [
          'id' => 2,
          'entity_id' => 'defender',
          'ac' => 10,
          'hp' => 30,
          'entity_ref' => '{"entity_id":"defender"}',
        ],
      ],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(4);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'produce_flame',
      'name' => 'Produce Flame',
      'rank' => 0,
      'requires_attack_roll' => TRUE,
      'heightened_scaling' => [[
        'label' => '+1',
        'type' => 'step',
        'step' => 1,
        'text' => 'The damage increases by 1d4.',
      ]],
      'damage' => [[
        'formula' => '1d4',
        'type' => 'fire',
        'persistent' => TRUE,
        'critical_success_only' => TRUE,
        'heightened_scaling' => [[
          'type' => 'step',
          'step' => 1,
          'text' => 'persistent fire damage increases by 1d4.',
        ]],
      ], [
        'formula' => '1d4',
        'type' => 'fire',
        'persistent' => FALSE,
        'ability_modifier' => 'spellcasting',
      ]],
    ];

    $success = $service->resolveBatch(
      1,
      'caster',
      ['defender'],
      $spell,
      3,
      15,
      6,
      2,
      4,
      ['degree' => 'success', 'roll' => 10, 'total' => 16]
    );
    $critical = $service->resolveBatch(
      1,
      'caster',
      ['defender'],
      $spell,
      3,
      15,
      6,
      2,
      4,
      ['degree' => 'critical_success', 'roll' => 20, 'total' => 26]
    );

    $this->assertSame(16, $success['damage']);
    $this->assertSame(32, $critical['damage']);
    $success_persistent = array_filter(
      $success['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'persistent_damage'
    );
    $critical_persistent = array_values(array_filter(
      $critical['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'persistent_damage'
    ));
    $this->assertCount(0, $success_persistent);
    $this->assertCount(1, $critical_persistent);
    $this->assertSame(12, $critical_persistent[0]['amount']);
  }

  public function testElectricArcUsesTwoBasicReflexTargetsIndependently(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'caster',
          'entity_ref' => '{"entity_id":"caster"}',
        ],
        [
          'id' => 2,
          'entity_id' => 'defender-one',
          'hp' => 20,
          'reflex' => 1,
          'entity_ref' => '{"entity_id":"defender-one","saves":{"reflex":1}}',
        ],
        [
          'id' => 3,
          'entity_id' => 'defender-two',
          'hp' => 20,
          'reflex' => 8,
          'entity_ref' => '{"entity_id":"defender-two","saves":{"reflex":8}}',
        ],
      ],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $roll = 0;
    $number->method('rollPathfinderDie')->willReturnCallback(
      static function (int $size) use (&$roll): int {
        $roll++;
        return match ($roll) {
          1 => 4,
          2 => 4,
          3 => 20,
          default => 4,
        };
      }
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'electric_arc',
      'name' => 'Electric Arc',
      'rank' => 0,
      'save_type' => 'basic_reflex',
      'target_selection_policy' => [
        'mode' => 'choose_up_to',
        'minimum' => 1,
        'maximum' => 2,
      ],
      'damage' => [[
        'formula' => '1d4',
        'type' => 'electricity',
        'ability_modifier' => 'spellcasting',
      ]],
      'heightened_scaling' => [[
        'label' => '+1',
        'type' => 'step',
        'step' => 1,
        'text' => 'The damage increases by 1d4.',
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['defender-one', 'defender-two'],
      $spell,
      1,
      30,
      0,
      2,
      4
    );

    $this->assertCount(2, $result['target_results']);
    $this->assertSame(
      'critical_failure',
      $result['target_results'][0]['degree']
    );
    $this->assertSame(16, $result['target_results'][0]['damage']);
    $this->assertSame('success', $result['target_results'][1]['degree']);
    $this->assertSame(4, $result['target_results'][1]['damage']);
    $this->assertSame(20, $result['damage']);
  }

  public function testHauntingHymnUsesBasicFortitudeAndCriticalDeafening(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'caster',
          'entity_ref' => '{"entity_id":"caster"}',
        ],
        [
          'id' => 2,
          'entity_id' => 'listener',
          'hp' => 20,
          'fortitude' => 0,
          'entity_ref' => '{"entity_id":"listener","saves":{"fortitude":0}}',
        ],
      ],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturnCallback(
      static fn(int $size): int => $size === 20 ? 1 : 4
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'haunting_hymn',
      'name' => 'Haunting Hymn',
      'rank' => 0,
      'area' => '15-foot cone',
      'save_type' => 'basic_fortitude',
      'damage' => [[
        'formula' => '0',
        'type' => 'sonic',
        'ability_modifier' => 'spellcasting',
      ]],
      'mutations' => [[
        'kind' => 'condition_apply',
        'target_scopes' => ['participant'],
        'degree' => 'critical_failure',
        'condition' => 'deafened',
        'value' => 1,
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['listener'],
      $spell,
      3,
      18,
      0,
      1,
      4
    );

    $this->assertSame('critical_failure', $result['target_results'][0]['degree']);
    $this->assertSame(8, $result['damage']);
    $conditions = array_values(array_filter(
      $result['effect_batch']['targets'][0]['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'condition_apply'
    ));
    $this->assertCount(1, $conditions);
    $this->assertSame('deafened', $conditions[0]['condition']);
    $this->assertSame(60, $conditions[0]['duration']['seconds']);
  }

  public function testDazeUsesAbilityDamageAndCriticalFailureCondition(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'caster',
          'entity_ref' => '{"entity_id":"caster"}',
        ],
        [
          'id' => 2,
          'entity_id' => 'defender-one',
          'hp' => 20,
          'will' => 0,
          'entity_ref' => '{"entity_id":"defender-one","saves":{"will":0}}',
        ],
        [
          'id' => 3,
          'entity_id' => 'defender-two',
          'hp' => 20,
          'will' => 14,
          'entity_ref' => '{"entity_id":"defender-two","saves":{"will":14}}',
        ],
      ],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $rolls = [4, 20];
    $number->method('rollPathfinderDie')->willReturnCallback(
      static function (int $size) use (&$rolls): int {
        return $size === 20 ? (int) array_shift($rolls) : 4;
      }
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'daze',
      'name' => 'Daze',
      'rank' => 0,
      'save_type' => 'basic_will',
      'damage' => [[
        'formula' => '0',
        'type' => 'mental',
        'ability_modifier' => 'spellcasting',
      ]],
      'heightened_scaling' => [[
        'label' => '+2',
        'type' => 'step',
        'step' => 2,
        'text' => 'The damage increases by 1d6.',
      ]],
      'mutations' => [[
        'kind' => 'condition_apply',
        'target_scopes' => ['participant'],
        'degree' => 'critical_failure',
        'condition' => 'stunned',
        'value' => 1,
        'duration' => ['type' => 'rounds', 'remaining' => 1],
      ]],
    ];

    $failed = $service->resolveBatch(
      1,
      'caster',
      ['defender-one'],
      $spell,
      1,
      15,
      0,
      2,
      4
    );
    $saved = $service->resolveBatch(
      1,
      'caster',
      ['defender-two'],
      $spell,
      1,
      15,
      0,
      2,
      4
    );

    $this->assertSame('critical_failure', $failed['target_results'][0]['degree']);
    $this->assertSame(8, $failed['damage']);
    $conditions = array_values(array_filter(
      $failed['effect_batch']['targets'][0]['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'condition_apply'
    ));
    $this->assertCount(1, $conditions);
    $this->assertSame('stunned', $conditions[0]['condition']);
    $this->assertSame(1, $conditions[0]['value']);
    $this->assertSame('critical_success', $saved['target_results'][0]['degree']);
    $this->assertSame(0, $saved['damage']);
    $this->assertCount(
      0,
      $saved['effect_batch']['targets'][0]['mutations']
    );
  }

  public function testTelekineticProjectileRequiresAllowedDamageType(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'caster',
          'entity_ref' => '{"entity_id":"caster"}',
        ],
        [
          'id' => 2,
          'entity_id' => 'defender',
          'ac' => 10,
          'hp' => 20,
          'entity_ref' => '{"entity_id":"defender"}',
        ],
      ],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(6);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'telekinetic_projectile',
      'name' => 'Telekinetic Projectile',
      'rank' => 0,
      'requires_attack_roll' => TRUE,
      'damage' => [[
        'formula' => '1d6',
        'type' => 'selected',
        'allowed_types' => [
          'bludgeoning',
          'piercing',
          'slashing',
        ],
        'ability_modifier' => 'spellcasting',
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['defender'],
      $spell,
      1,
      15,
      6,
      2,
      4,
      ['degree' => 'critical_success', 'roll' => 20, 'total' => 26],
      ['damage_type' => 'bludgeoning']
    );
    $this->assertSame(20, $result['damage']);
    $this->assertSame(
      'bludgeoning',
      $result['damage_packets'][0]['damage_type']
    );

    $this->expectException(\InvalidArgumentException::class);
    $service->resolveBatch(
      1,
      'caster',
      ['defender'],
      $spell,
      1,
      15,
      6,
      2,
      4,
      ['degree' => 'success', 'roll' => 10, 'total' => 16],
      ['damage_type' => 'fire']
    );
  }

  public function testGougingClawSelectsDamageTypeAndScalesCriticalBleed(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'defender',
        'ac' => 10,
        'hp' => 30,
        'entity_ref' => '{"entity_id":"defender"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'gouging_claw',
      'name' => 'Gouging Claw',
      'rank' => 0,
      'requires_attack_roll' => TRUE,
      'damage' => [[
        'formula' => '1d6',
        'type' => 'selected',
        'allowed_types' => ['piercing', 'slashing'],
        'ability_modifier' => 'spellcasting',
      ], [
        'formula' => '1d4',
        'type' => 'bleed',
        'persistent' => TRUE,
        'critical_success_only' => TRUE,
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 1,
        'text' => 'The damage increases by 1d6 and the persistent bleed damage on a critical increases by 1d4.',
      ]],
    ];
    $attack = [
      'degree' => 'critical_success',
      'roll' => 20,
      'total' => 26,
    ];

    $base = $service->resolveBatch(
      1, 'caster', ['defender'], $spell, 1, 15, 6, 2, 4,
      $attack, ['damage_type' => 'slashing']
    );
    $heightened = $service->resolveBatch(
      1, 'caster', ['defender'], $spell, 2, 15, 6, 2, 4,
      $attack, ['damage_type' => 'piercing']
    );

    $this->assertSame(10, $base['damage']);
    $base_persistent = array_values(array_filter(
      $base['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'persistent_damage'
    ));
    $this->assertSame(1, $base_persistent[0]['amount']);
    $this->assertSame(
      'slashing',
      $base['damage_packets'][0]['damage_type']
    );
    $this->assertSame(12, $heightened['damage']);
    $heightened_persistent = array_values(array_filter(
      $heightened['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'persistent_damage'
    ));
    $this->assertSame(2, $heightened_persistent[0]['amount']);
  }

  public function testDivineLanceRequiresDamageTypeHeldByDeity(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster","basicInfo":{"deity":"iomedae"}}',
      ], [
        'id' => 2,
        'entity_id' => 'defender',
        'ac' => 10,
        'hp' => 30,
        'entity_ref' => '{"entity_id":"defender"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $deities = $this->createMock(DeityService::class);
    $deities->method('getByInput')->with('iomedae')->willReturn([
      'id' => 'iomedae',
      'alignment' => 'LG',
    ]);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      ),
      NULL,
      NULL,
      NULL,
      $deities
    );
    $spell = [
      'id' => 'divine_lance',
      'name' => 'Divine Lance',
      'rank' => 0,
      'requires_attack_roll' => TRUE,
      'damage' => [[
        'formula' => '1d4',
        'type' => 'selected',
        'allowed_types' => ['chaotic', 'evil', 'good', 'lawful'],
        'ability_modifier' => 'spellcasting',
        'requires_source_deity_alignment' => TRUE,
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 1,
        'text' => 'The damage increases by 1d4.',
      ]],
    ];
    $attack = [
      'degree' => 'critical_success',
      'roll' => 20,
      'total' => 26,
    ];

    $result = $service->resolveBatch(
      1, 'caster', ['defender'], $spell, 2, 15, 6, 2, 4,
      $attack, ['damage_type' => 'good']
    );
    $this->assertSame(12, $result['damage']);
    $this->assertSame('good', $result['damage_packets'][0]['damage_type']);

    $this->expectException(\InvalidArgumentException::class);
    $service->resolveBatch(
      1, 'caster', ['defender'], $spell, 1, 15, 6, 2, 4,
      $attack, ['damage_type' => 'evil']
    );
  }

  public function testSpoutUsesBasicReflexAndHeightenedWaterDamage(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'defender',
        'hp' => 30,
        'reflex' => 0,
        'entity_ref' => '{"entity_id":"defender"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturnOnConsecutiveCalls(
      1,
      1,
      1,
      1,
      1
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'spout',
      'name' => 'Spout',
      'rank' => 0,
      'save_type' => 'basic_reflex',
      'damage' => [[
        'formula' => '1d4',
        'type' => 'bludgeoning',
        'ability_modifier' => 'spellcasting',
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 1,
        'text' => 'The damage increases by 1d4.',
      ]],
    ];

    $critical_failure = $service->resolveBatch(
      1, 'caster', ['defender'], $spell, 1, 15, 0, 2, 4
    );
    $heightened_failure = $service->resolveBatch(
      1, 'caster', ['defender'], $spell, 2, 15, 0, 2, 4
    );

    $this->assertSame(10, $critical_failure['damage']);
    $this->assertSame('critical_failure', $critical_failure['target_results'][0]['degree']);
    $this->assertSame(12, $heightened_failure['damage']);
  }

  public function testVoidWarpBranchesForLivingAndUndeadTargets(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'living',
        'hp' => 30,
        'fortitude' => 0,
        'entity_ref' => '{"entity_id":"living","traits":["living"]}',
      ], [
        'id' => 3,
        'entity_id' => 'undead',
        'hp' => 30,
        'fortitude' => 0,
        'will' => 0,
        'entity_ref' => '{"entity_id":"undead","traits":["undead"],"saves":{"fortitude":0,"will":0}}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturnOnConsecutiveCalls(
      1,
      1,
      1,
      1,
      1,
      8
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'chill_touch',
      'name' => 'Void Warp',
      'rank' => 0,
      'save_type' => 'basic_fortitude',
      'damage' => [[
        'formula' => '1d4',
        'type' => 'negative',
        'ability_modifier' => 'spellcasting',
        'excluded_target_traits' => ['undead'],
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 1,
        'text' => 'The damage increases by 1d4.',
      ]],
      'mutations' => [[
        'kind' => 'condition_apply',
        'target_scopes' => ['participant'],
        'degree' => 'critical_failure',
        'condition' => 'enfeebled',
        'value' => 1,
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'excluded_target_traits' => ['undead'],
      ], [
        'kind' => 'condition_apply',
        'target_scopes' => ['participant'],
        'degree' => 'failure',
        'condition' => 'flat_footed',
        'value' => 1,
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'branch_target_traits' => ['undead'],
      ], [
        'kind' => 'condition_apply',
        'target_scopes' => ['participant'],
        'degree' => 'critical_failure',
        'condition' => 'flat_footed',
        'value' => 1,
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'branch_target_traits' => ['undead'],
      ], [
        'kind' => 'condition_apply',
        'target_scopes' => ['participant'],
        'degree' => 'critical_failure',
        'condition' => 'fleeing',
        'value' => 1,
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'branch_target_traits' => ['undead'],
        'secondary_save_type' => 'will',
        'secondary_apply_degrees' => ['failure', 'critical_failure'],
      ]],
    ];

    $living = $service->resolveBatch(
      1, 'caster', ['living'], $spell, 2, 15, 0, 2, 4
    );
    $undead = $service->resolveBatch(
      1, 'caster', ['undead'], $spell, 2, 15, 0, 2, 4
    );
    $undead_failure = $service->resolveBatch(
      1, 'caster', ['undead'], $spell, 1, 15, 0, 2, 4
    );

    $this->assertSame(12, $living['damage']);
    $this->assertSame(
      ['enfeebled'],
      array_values(array_map(
        static fn(array $mutation): string => $mutation['condition'],
        array_filter(
          $living['target_results'][0]['mutations'],
          static fn(array $mutation): bool =>
            $mutation['kind'] === 'condition_apply'
        )
      ))
    );
    $this->assertSame(0, $undead['damage']);
    $this->assertSame(
      ['flat_footed', 'fleeing'],
      array_values(array_map(
        static fn(array $mutation): string => $mutation['condition'],
        array_filter(
          $undead['target_results'][0]['mutations'],
          static fn(array $mutation): bool =>
            $mutation['kind'] === 'condition_apply'
        )
      ))
    );
    $this->assertSame(
      'will',
      $undead['target_results'][0]['secondary_checks'][0]['save_type']
    );
    $this->assertSame(
      ['flat_footed'],
      array_values(array_map(
        static fn(array $mutation): string => $mutation['condition'],
        array_filter(
          $undead_failure['target_results'][0]['mutations'],
          static fn(array $mutation): bool =>
            $mutation['kind'] === 'condition_apply'
        )
      ))
    );
  }

  public function testScatterScreeCreatesOneReplacementGroupForBothHexes(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'defender',
        'hp' => 30,
        'reflex' => 0,
        'entity_ref' => '{"entity_id":"defender"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(1);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'scatter_scree',
      'name' => 'Scatter Scree',
      'rank' => 0,
      'save_type' => 'basic_reflex',
      'damage' => [[
        'formula' => '1d4',
        'type' => 'bludgeoning',
        'ability_modifier' => 'spellcasting',
      ]],
      'mutations' => [[
        'kind' => 'terrain_overlay',
        'target_scopes' => ['hex'],
        'definition_id' => 'spell-scatter-scree',
        'effect_name' => 'scatter scree',
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
        'application_policy' => [
          'replace_source_definition' => TRUE,
        ],
        'value_payload' => [
          'kind' => 'terrain_overlay',
          'overlay' => 'rubble',
          'difficult_terrain' => TRUE,
          'clear_action' => 'interact',
        ],
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      [
        ['scope' => 'participant', 'id' => 'defender'],
        ['scope' => 'hex', 'id' => '4:2'],
        ['scope' => 'hex', 'id' => '5:2'],
      ],
      $spell,
      1,
      15,
      0,
      2,
      4
    );

    $this->assertSame(10, $result['damage']);
    $first_hex = $result['effect_batch']['targets'][1]['mutations'][0];
    $second_hex = $result['effect_batch']['targets'][2]['mutations'][0];
    $this->assertTrue(
      $first_hex['application_policy']['replace_source_definition']
    );
    $this->assertArrayNotHasKey(
      'replace_source_definition',
      $second_hex['application_policy']
    );
    $this->assertTrue(
      $second_hex['value_payload']['difficult_terrain']
    );
  }

  public function testTelekineticHandCompilesCampaignItemDestinationAndRankBulk(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'mage_hand',
      'name' => 'Telekinetic Hand',
      'rank' => 0,
      'mutations' => [[
        'kind' => 'movement',
        'target_scopes' => ['item'],
        'max_distance_ft' => 20,
        'max_bulk' => 0.1,
        'sustain_repeat' => TRUE,
        'rank_overrides' => [
          ['minimum_rank' => 3, 'max_bulk' => 1],
          ['minimum_rank' => 7, 'max_bulk' => 2],
        ],
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      [[
        'scope' => 'item',
        'id' => 'campaign-item-9',
      ]],
      $spell,
      3,
      0,
      0,
      2,
      NULL,
      NULL,
      [
        'destination_hex' => ['q' => 4, 'r' => 0],
        'destination_room_id' => 'room-a',
      ]
    );

    $mutation = $result['effect_batch']['targets'][0]['mutations'][0];
    $this->assertSame('campaign-item-9', $result['effect_batch']['targets'][0]['target']['id']);
    $this->assertSame(['q' => 4, 'r' => 0], $mutation['to']);
    $this->assertSame('room-a', $mutation['room_id']);
    $this->assertSame(1, $mutation['max_bulk']);
    $this->assertSame(20, $mutation['max_distance_ft']);
  }

  public function testReadAuraResolvesCanonicalCampaignItemInspection(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );

    $result = $service->resolveBatch(
      1,
      'caster',
      [[
        'scope' => 'item',
        'id' => 'campaign-wand-1',
      ]],
      [
        'id' => 'read_aura',
        'name' => 'Read Aura',
        'rank' => 0,
        'mutations' => [[
          'kind' => 'inspect',
          'target_scopes' => ['item'],
          'inspect_type' => 'magic_aura',
        ]],
      ],
      1,
      0,
      0,
      2
    );

    $this->assertSame(
      'inspect',
      $result['effect_batch']['targets'][0]['mutations'][0]['kind']
    );
    $this->assertSame(
      'magic_aura',
      $result['effect_batch']['targets'][0]['mutations'][0]['inspect_type']
    );
  }

  public function testRallyingAnthemBuildsDefenseEffectsAndSaveBonus(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'defender',
        'hp' => 30,
        'fortitude' => 0,
        'entity_ref' => '{"entity_id":"defender"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(10);
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-inspire-defense-save',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['saving_throw'],
        'value' => 1,
        'modifier_type' => 'status',
      ],
    ]]);
    $rolls = new EffectRollModifierService(
      $number,
      new CombatCalculator()
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService(
        $lifecycle,
        $rolls
      )
    );
    $spell = [
      'id' => 'inspire_defense',
      'name' => 'Rallying Anthem',
      'rank' => 0,
      'save_type' => 'will',
      'damage' => [[
        'formula' => '0',
        'type' => 'mental',
      ]],
      'mutations' => [[
        'kind' => 'modifier_effect',
        'definition_id' => 'spell-inspire-defense-ac',
        'target_scopes' => ['participant'],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['armor_class'],
          'value' => 1,
          'modifier_type' => 'status',
        ],
      ], [
        'kind' => 'modifier_effect',
        'definition_id' => 'spell-inspire-defense-save',
        'target_scopes' => ['participant'],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['saving_throw'],
          'value' => 1,
          'modifier_type' => 'status',
        ],
      ], [
        'kind' => 'modifier_effect',
        'definition_id' => 'spell-inspire-defense-resistance',
        'target_scopes' => ['participant'],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['physical_resistance'],
          'value_formula' => 'half_cast_rank_min_1',
          'modifier_type' => 'untyped',
        ],
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['defender'],
      $spell,
      4,
      11,
      0,
      1
    );

    $this->assertSame('success', $result['target_results'][0]['degree']);
    $this->assertCount(
      3,
      $result['target_results'][0]['mutations']
    );
    $this->assertSame(
      1,
      $result['target_results'][0]['mutations'][0]['value_payload']['value']
    );
    $this->assertSame(
      1,
      $result['target_results'][0]['mutations'][1]['value_payload']['value']
    );
    $this->assertSame(
      2,
      $result['target_results'][0]['mutations'][2]['value_payload']['value']
    );
  }

  public function testCourageousAnthemLimitsSaveBonusToFearEffects(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'defender',
        'will' => 0,
        'hp' => 30,
        'entity_ref' => '{"entity_id":"defender"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn(10);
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
    $rolls = new EffectRollModifierService(
      $number,
      new CombatCalculator()
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );
    $spell = [
      'id' => 'inspire_courage',
      'name' => 'Courageous Anthem',
      'rank' => 0,
      'save_type' => 'will',
      'traits' => ['fear', 'mental'],
      'damage' => [[
        'formula' => '0',
        'type' => 'mental',
      ]],
      'mutations' => [[
        'kind' => 'modifier_effect',
        'definition_id' => 'spell-inspire-courage-attack',
        'target_scopes' => ['participant'],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['attack'],
          'value' => 1,
          'modifier_type' => 'status',
        ],
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['defender'],
      $spell,
      1,
      11,
      0,
      1
    );
    $this->assertSame('success', $result['target_results'][0]['degree']);

    $spell['traits'] = ['mental'];
    $result = $service->resolveBatch(
      1,
      'caster',
      ['defender'],
      $spell,
      1,
      11,
      0,
      1
    );
    $this->assertSame('failure', $result['target_results'][0]['degree']);
  }

  public function testGuidanceUsesSelectedOneUseCheckStatAndBlocksImmunity(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"entity_id":"ally"}',
      ]],
    ]);
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([]);
    $rolls = new EffectRollModifierService(
      $this->createMock(NumberGenerationService::class),
      new CombatCalculator()
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );
    $spell = [
      'id' => 'guidance',
      'name' => 'Guidance',
      'rank' => 0,
      'temporary_immunity_definition_id' => 'spell-guidance-immunity',
      'mutations' => [[
        'kind' => 'modifier_effect',
        'target_scopes' => ['participant'],
        'definition_id' => 'spell-guidance-bonus',
        'duration' => [
          'type' => 'until_trigger',
          'trigger' => 'start_of_turn',
        ],
        'application_policy' => [
          'consume_on_use' => TRUE,
        ],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'value' => 1,
          'modifier_type' => 'status',
          'allowed_stats' => [
            'attack',
            'perception',
            'saving_throw',
            'skill',
          ],
        ],
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['ally'],
      $spell,
      1,
      15,
      0,
      1,
      NULL,
      NULL,
      ['effect_stat' => 'skill']
    );
    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(['skill'], $mutation['value_payload']['stats']);
    $this->assertTrue(
      $mutation['application_policy']['consume_on_use']
    );

    $this->expectException(\InvalidArgumentException::class);
    $service->resolveBatch(
      1,
      'caster',
      ['ally'],
      $spell,
      1,
      15,
      0,
      1
    );
  }

  public function testGuidanceRejectsActiveTemporaryImmunity(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"entity_id":"ally"}',
      ]],
    ]);
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('hasActiveTargetEffectDefinition')
      ->willReturn(TRUE);
    $rolls = new EffectRollModifierService(
      $this->createMock(NumberGenerationService::class),
      new CombatCalculator()
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('temporarily immune');
    $service->resolveBatch(
      1,
      'caster',
      ['ally'],
      [
        'id' => 'guidance',
        'temporary_immunity_definition_id' => 'spell-guidance-immunity',
        'mutations' => [[
          'kind' => 'modifier_effect',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-guidance-bonus',
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['skill'],
            'value' => 1,
            'modifier_type' => 'status',
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );
  }

  public function testDiscernSecretsCreatesSustainedSelectedCheckEffect(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"entity_id":"ally"}',
      ]],
    ]);
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('hasActiveTargetEffectDefinition')
      ->willReturn(FALSE);
    $rolls = new EffectRollModifierService(
      $this->createMock(NumberGenerationService::class),
      new CombatCalculator()
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );
    $spell = [
      'id' => 'discern_secrets',
      'name' => 'Discern Secrets',
      'temporary_immunity_definition_id' =>
        'spell-discern-secrets-immunity',
      'mutations' => [[
        'kind' => 'modifier_effect',
        'target_scopes' => ['participant'],
        'definition_id' => 'spell-discern-secrets',
        'duration' => [
          'type' => 'until_trigger',
          'trigger' => 'sustained_spell_end',
        ],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'value' => 1,
          'modifier_type' => 'status',
          'allowed_stats' => ['skill', 'perception'],
        ],
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['ally'],
      $spell,
      3,
      15,
      0,
      1,
      NULL,
      NULL,
      ['effect_stat' => 'perception']
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(
      ['perception'],
      $mutation['value_payload']['stats']
    );
    $this->assertSame(
      'sustained_spell_end',
      $mutation['duration']['trigger']
    );
  }

  public function testUpliftingOvertureCreatesCanonicalAidPreparation(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"entity_id":"ally"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );

    $result = $service->resolveBatch(
      1,
      'caster',
      ['ally'],
      [
        'id' => 'inspire_competence',
        'name' => 'Uplifting Overture',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-uplifting-overture',
          'application_policy' => [
            'consume_on_use' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'aid_preparation',
            'skill' => 'skill',
            'allowed_stats' => ['skill'],
            'failure_becomes_success' => TRUE,
            'legendary_critical_success' => TRUE,
          ],
        ]],
      ],
      1,
      15,
      0,
      1,
      NULL,
      NULL,
      ['effect_stat' => 'skill']
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(
      'aid_preparation',
      $mutation['value_payload']['kind']
    );
    $this->assertSame(
      ['skill'],
      $mutation['value_payload']['stats']
    );
  }

  public function testStokeTheHeartUsesSustainedRankScaledDamageBonus(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('hasActiveTargetEffectDefinition')
      ->willReturn(FALSE);
    $number = $this->createMock(NumberGenerationService::class);
    $rolls = new EffectRollModifierService(
      $number,
      new CombatCalculator()
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      $rolls,
      NULL,
      NULL,
      NULL,
      NULL,
      new CombatEffectModifierService($lifecycle, $rolls)
    );
    $spell = [
      'id' => 'stoke_the_heart',
      'name' => 'Stoke the Heart',
      'duration' => 'sustained up to 1 minute',
      'temporary_immunity_definition_id' =>
        'spell-stoke-the-heart-immunity',
      'mutations' => [[
        'kind' => 'modifier_effect',
        'target_scopes' => ['participant'],
        'definition_id' => 'spell-stoke-the-heart',
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['damage'],
          'value_formula' => 'base_plus_one_per_two_ranks',
          'base_value' => 2,
          'modifier_type' => 'status',
        ],
        'duration' => [
          'type' => 'until_trigger',
          'trigger' => 'sustained_spell_end',
        ],
      ]],
    ];

    $values = [];
    foreach ([1, 3, 5] as $rank) {
      $result = $service->resolveBatch(
        1,
        'caster',
        ['target'],
        $spell,
        $rank,
        15,
        0,
        1
      );
      $values[] = $result['target_results'][0]
        ['mutations'][0]['value_payload']['value'];
    }

    $this->assertSame([2, 3, 4], $values);
  }

  public function testSongOfStrengthBuildsSharedAthleticsEffects(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'song_of_strength',
      'targets' => 'self',
      'mutations' => [[
        'kind' => 'modifier_effect',
        'definition_id' => 'spell-song-of-strength-athletics',
        'target_scopes' => ['participant'],
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['athletics'],
          'value' => 1,
          'modifier_type' => 'status',
        ],
      ], [
        'kind' => 'modifier_effect',
        'definition_id' => 'spell-song-of-strength-athletics-dc',
        'target_scopes' => ['participant'],
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['skill:athletics_dc'],
          'value' => 1,
          'modifier_type' => 'status',
        ],
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      [],
      $spell,
      1,
      15,
      0,
      1
    );

    $this->assertCount(
      2,
      $result['target_results'][0]['mutations']
    );
  }

  public function testDirgeOfDoomBuildsFrightenedAndSharedFloor(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'enemy',
        'entity_ref' => '{"entity_id":"enemy"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );

    $result = $service->resolveBatch(
      1,
      'caster',
      ['enemy'],
      [
        'id' => 'dirge_of_doom',
        'mutations' => [[
          'kind' => 'condition_apply',
          'target_scopes' => ['participant'],
          'condition' => 'frightened',
          'value' => 1,
          'duration' => ['type' => 'rounds', 'remaining' => 1],
        ], [
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-dirge-of-doom',
          'duration' => [
            'type' => 'until_trigger',
            'trigger' => 'end_of_turn',
          ],
          'value_payload' => [
            'kind' => 'condition_floor',
            'condition' => 'frightened',
            'minimum' => 1,
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );

    $this->assertCount(
      2,
      $result['target_results'][0]['mutations']
    );
    $this->assertSame(
      'condition_floor',
      $result['target_results'][0]['mutations'][1]
        ['value_payload']['kind']
    );
  }

  public function testAllegroBuildsRestrictedActionPoolEffect(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"entity_id":"ally"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );

    $result = $service->resolveBatch(
      1,
      'caster',
      ['ally'],
      [
        'id' => 'allegro',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-allegro',
          'duration' => [
            'type' => 'until_trigger',
            'trigger' => 'end_of_turn',
          ],
          'value_payload' => [
            'kind' => 'restricted_action_pool',
            'allowed_scopes' => ['strike', 'stride', 'step'],
            'remaining' => 1,
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );

    $payload = $result['target_results'][0]
      ['mutations'][0]['value_payload'];
    $this->assertSame(
      ['strike', 'stride', 'step'],
      $payload['allowed_scopes']
    );
  }

  public function testMessageCompilesRankedCampaignChatChannel(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'message',
      'mutations' => [[
        'kind' => 'communication_channel_open',
        'target_scopes' => ['participant'],
        'source_ability' => 'message',
        'channel_metadata' => ['range' => 120],
        'rank_overrides' => [[
          'minimum_rank' => 3,
          'channel_metadata' => ['range' => 500],
        ]],
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['target'],
      $spell,
      3,
      15,
      0,
      1
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame('message', $mutation['source_ability']);
    $this->assertSame(500, $mutation['channel_metadata']['range']);
  }

  public function testForbiddingWardBindsEnemyRefOnlyToAllyDefense(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'team' => 'player',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'team' => 'player',
        'entity_ref' => '{"entity_id":"ally"}',
      ], [
        'id' => 3,
        'entity_id' => 'enemy',
        'team' => 'enemy',
        'entity_ref' => '{"entity_id":"enemy"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );

    $result = $service->resolveBatch(
      1,
      'caster',
      [[
        'scope' => 'participant',
        'id' => 'ally',
        'target_role' => 'ally',
      ], [
        'scope' => 'participant',
        'id' => 'enemy',
        'target_role' => 'enemy',
      ]],
      [
        'id' => 'forbidding_ward',
        'mutations' => [[
          'kind' => 'modifier_effect',
          'target_scopes' => ['participant'],
          'target_roles' => ['ally'],
          'definition_id' => 'spell-forbidding-ward-ac',
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['armor_class'],
            'value' => 1,
            'modifier_type' => 'status',
            'against_target_role' => 'enemy',
          ],
        ]],
      ],
      1,
      15,
      0,
      2
    );

    $this->assertCount(
      1,
      $result['target_results'][0]['mutations']
    );
    $this->assertCount(
      0,
      $result['target_results'][1]['mutations']
    );
    $this->assertSame(
      'enemy',
      $result['target_results'][0]['mutations'][0]
        ['value_payload']['against_entity_ref']
    );
  }

  public function testBoostEidolonDerivesDamageFromUnarmedDice(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'eidolon-9',
        'entity_ref' => json_encode([
          'entity_id' => 'eidolon-9',
          'traits' => ['eidolon'],
          'attacks' => [[
            'category' => 'unarmed',
            'damage_dice' => '2d8',
          ]],
        ]),
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );

    $result = $service->resolveBatch(
      1,
      'caster',
      [[
        'scope' => 'participant',
        'id' => 'eidolon-9',
        'target_role' => 'eidolon',
      ]],
      [
        'id' => 'boost_eidolon',
        'mutations' => [[
          'kind' => 'modifier_effect',
          'target_scopes' => ['participant'],
          'target_roles' => ['eidolon'],
          'definition_id' => 'spell-boost-eidolon',
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['unarmed_damage'],
            'value_formula' => 'two_per_unarmed_damage_die_max_8',
            'modifier_type' => 'status',
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );

    $this->assertSame(
      4,
      $result['target_results'][0]['mutations'][0]
        ['value_payload']['value']
    );
  }

  /**
   * Shared transient-item mutations are resolved onto the source actor.
   */
  public function testTransientItemSpellsSelfResolveAndHeightenRuntimePayload(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"character_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $cases = [
      [
        'id' => 'summon_instrument',
        'rank' => 5,
        'item_id' => 'summoned_instrument',
        'field' => 'name',
        'expected' => 'Virtuoso Lute',
        'override' => [
          'minimum_rank' => 5,
          'value_payload' => [
            'item' => ['quality' => 'virtuoso'],
          ],
        ],
      ],
      [
        'id' => 'healing_plaster',
        'rank' => 3,
        'item_id' => 'healing_plaster',
        'field' => 'medicine_item_bonus',
        'expected' => 1,
        'override' => [
          'minimum_rank' => 3,
          'value_payload' => [
            'benefits' => ['medicine_item_bonus' => 1],
          ],
        ],
      ],
    ];

    foreach ($cases as $case) {
      $payload = [
        'item' => [
          'id' => $case['item_id'],
          'name' => 'Temporary Item',
          'type' => 'consumable',
        ],
        'benefits' => ['medicine_item_bonus' => 0],
      ];
      if ($case['id'] === 'summon_instrument') {
        $payload['allowed_item_variants'] = [[
          'id' => 'lute',
          'name' => 'Lute',
        ]];
      }
      $result = $service->resolveBatch(
        1,
        'caster',
        [],
        [
          'id' => $case['id'],
          'mutations' => [[
            'kind' => 'transient_item_spawn',
            'target_scopes' => ['participant'],
            'duration' => [
              'type' => 'fixed_seconds',
              'seconds' => 600,
            ],
            'value_payload' => $payload,
            'rank_overrides' => [$case['override']],
          ]],
        ],
        $case['rank'],
        15,
        0,
        1,
        NULL,
        NULL,
        $case['id'] === 'summon_instrument'
          ? ['item_variant' => 'lute']
          : []
      );

      $this->assertSame(
        'caster',
        $result['effect_batch']['targets'][0]['target']['id']
      );
      $resolved = $result['target_results'][0]['mutations'][0]
        ['value_payload'];
      $actual = $case['field'] === 'name'
        ? $resolved['item']['name']
        : $resolved['benefits']['medicine_item_bonus'];
      $this->assertSame($case['expected'], $actual);
    }
  }

  /**
   * @dataProvider unsupportedPhaseFiveContracts
   */
  public function testUnsupportedPhaseFiveContractHardFailsAtResolution(
    string $spell_id
  ): void {
    $service = new SpellEffectResolverService(
      $this->createMock(EncounterStateService::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $this->createMock(NumberGenerationService::class),
        new CombatCalculator()
      )
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage(
      "Spell '{$spell_id}' has no executable mechanics contract."
    );
    $service->resolveBatch(
      1,
      'caster',
      ['target'],
      [
        'id' => $spell_id,
        'damage' => [[
          'formula' => 'none',
          'type' => 'none',
        ]],
        'conditions_caused' => ['none'],
        'mutations' => [],
      ],
      1,
      15,
      0,
      1
    );
  }

  public static function unsupportedPhaseFiveContracts(): array {
    return [
      'allegro' => ['allegro'],
      'boost-eidolon' => ['boost_eidolon'],
      'dirge-of-doom' => ['dirge_of_doom'],
      'discern-secrets' => ['discern_secrets'],
      'forbidding-ward' => ['forbidding_ward'],
      'guidance' => ['guidance'],
      'house-of-imaginary-walls' => ['house_of_imaginary_walls'],
      'message' => ['message'],
      'song-of-strength' => ['song_of_strength'],
      'stoke-the-heart' => ['stoke_the_heart'],
      'uplifting-overture' => ['inspire_competence'],
    ];
  }

  public function testStabilizeRequiresDyingAndRemovesOnlyDying(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 2,
        'entity_id' => 'dying-creature',
        'entity_ref' => '{"entity_id":"dying-creature"}',
      ], [
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->expects($this->once())
      ->method('hasCondition')
      ->with(2, 'dying', 91)
      ->willReturn(TRUE);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $conditions,
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'stabilize',
      'name' => 'Stabilize',
      'rank' => 0,
      'mutations' => [[
        'kind' => 'condition_remove',
        'target_scopes' => ['participant'],
        'condition' => 'dying',
        'requires_target_conditions' => ['dying'],
      ]],
    ];

    $result = $service->resolveBatch(
      91,
      'caster',
      ['dying-creature'],
      $spell,
      1,
      0,
      0,
      2
    );
    $mutations = $result['effect_batch']['targets'][0]['mutations'];
    $this->assertCount(1, $mutations);
    $this->assertSame('condition_remove', $mutations[0]['kind']);
    $this->assertSame('dying', $mutations[0]['condition']);
    $this->assertCount(1, $mutations);
  }

  public function testTanglefootUsesCriticalAndSuccessOutcomeMutations(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'ac' => 10,
        'hp' => 20,
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $base_mutation = static function (
      string $kind,
      string $degree
    ): array {
      if ($kind === 'condition_apply') {
        return [
          'kind' => $kind,
          'target_scopes' => ['participant'],
          'degree' => $degree,
          'condition' => 'immobilized',
          'value' => 1,
          'duration' => ['type' => 'rounds', 'remaining' => 1],
          'rank_overrides' => [[
            'minimum_rank' => 4,
            'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
          ]],
        ];
      }
      return [
        'kind' => $kind,
        'target_scopes' => ['participant'],
        'degree' => $degree,
        'definition_id' => 'spell-tanglefoot-speed',
        'effect_name' => 'tanglefoot speed penalty',
        'stats' => ['speed'],
        'value' => -10,
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['speed'],
          'value' => -10,
        ],
        'rank_overrides' => [[
          'minimum_rank' => 4,
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
        ]],
      ];
    };
    $spell = [
      'id' => 'tanglefoot',
      'name' => 'Tanglefoot',
      'rank' => 0,
      'requires_attack_roll' => TRUE,
      'mutations' => [
        $base_mutation('condition_apply', 'critical_success'),
        $base_mutation('modifier_effect', 'critical_success'),
        $base_mutation('modifier_effect', 'success'),
      ],
    ];

    $critical = $service->resolveBatch(
      1,
      'caster',
      ['target'],
      $spell,
      4,
      15,
      6,
      2,
      NULL,
      ['degree' => 'critical_success', 'roll' => 20, 'total' => 26]
    );
    $success = $service->resolveBatch(
      1,
      'caster',
      ['target'],
      $spell,
      4,
      15,
      6,
      2,
      NULL,
      ['degree' => 'success', 'roll' => 10, 'total' => 16]
    );

    $critical_mutations =
      $critical['effect_batch']['targets'][0]['mutations'];
    $success_mutations =
      $success['effect_batch']['targets'][0]['mutations'];
    $this->assertCount(2, $critical_mutations);
    $this->assertCount(1, $success_mutations);
    $this->assertSame(
      'immobilized',
      $critical_mutations[0]['condition']
    );
    $this->assertSame(
      60,
      $critical_mutations[0]['duration']['seconds']
    );
    $this->assertSame(
      -10,
      $success_mutations[0]['value_payload']['value']
    );
  }

  public function testPuffOfPoisonAppliesSaveDegreesToInitialAndPersistentDamage(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'caster',
          'entity_ref' => '{"entity_id":"caster"}',
        ],
        [
          'id' => 2,
          'entity_id' => 'defender',
          'hp' => 20,
          'fortitude' => 0,
          'entity_ref' => '{"entity_id":"defender"}',
        ],
      ],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturnOnConsecutiveCalls(
      20,
      15,
      8,
      1,
      8,
      6
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'puff_of_poison',
      'name' => 'Puff of Poison',
      'rank' => 0,
      'save_type' => 'fortitude',
      'damage' => [[
        'formula' => '0',
        'type' => 'poison',
        'ability_modifier' => 'spellcasting',
      ], [
        'formula' => '2',
        'type' => 'poison',
        'persistent' => TRUE,
      ]],
      'effects' => ['outcomes' => [
        'Critical Success' => 'The creature is unaffected.',
        'Success' => 'The target takes half initial and persistent damage.',
        'Failure' => 'The target takes full initial and persistent damage.',
        'Critical Failure' => 'The target takes double initial and persistent damage.',
      ]],
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 2,
        'text' => 'The initial poison damage increases by 1d8 and the persistent poison damage increases by 1.',
      ]],
    ];

    $cases = [
      ['critical_success', 0, 0],
      ['success', 2, 1],
      ['failure', 4, 2],
      ['critical_failure', 8, 4],
    ];
    foreach ($cases as [$degree, $initial, $persistent]) {
      $result = $service->resolveBatch(
        1,
        'caster',
        ['defender'],
        $spell,
        1,
        15,
        0,
        2,
        4,
        NULL
      );
      $this->assertSame($initial, $result['damage']);
      $persistent_mutations = array_values(array_filter(
        $result['target_results'][0]['mutations'],
        static fn(array $mutation): bool =>
          $mutation['kind'] === 'persistent_damage'
      ));
      if ($persistent === 0) {
        $this->assertCount(0, $persistent_mutations);
      }
      else {
        $this->assertSame(
          $persistent,
          $persistent_mutations[0]['amount']
        );
      }
    }

    $heightened = $service->resolveBatch(
      1,
      'caster',
      ['defender'],
      $spell,
      3,
      15,
      0,
      2,
      4
    );
    $this->assertSame(10, $heightened['damage']);
    $persistent_mutations = array_values(array_filter(
      $heightened['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'persistent_damage'
    ));
    $this->assertSame(3, $persistent_mutations[0]['amount']);
  }

  public function testDisruptUndeadRequiresUndeadAndAppliesCriticalCondition(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'caster',
          'entity_ref' => '{"entity_id":"caster"}',
        ],
        [
          'id' => 2,
          'entity_id' => 'skeleton',
          'hp' => 20,
          'fortitude' => 0,
          'entity_ref' => '{"entity_id":"skeleton","traits":["undead"],"saves":{"fortitude":0}}',
        ],
      ],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturnCallback(
      static function (int $size): int {
        return $size === 20 ? 1 : 6;
      }
    );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService(
        $number,
        new CombatCalculator()
      )
    );
    $spell = [
      'id' => 'disrupt_undead',
      'name' => 'Disrupt Undead',
      'rank' => 0,
      'save_type' => 'basic_fortitude',
      'damage' => [[
        'formula' => '1d6',
        'type' => 'positive',
        'ability_modifier' => 'spellcasting',
      ]],
      'mutations' => [[
        'kind' => 'condition_apply',
        'target_scopes' => ['participant'],
        'degree' => 'critical_failure',
        'condition' => 'enfeebled',
        'value' => 1,
        'requires_target_traits' => ['undead'],
        'duration' => ['type' => 'rounds', 'remaining' => 1],
      ]],
    ];

    $result = $service->resolveBatch(
      1,
      'caster',
      ['skeleton'],
      $spell,
      1,
      15,
      0,
      2,
      4
    );

    $this->assertSame('critical_failure', $result['target_results'][0]['degree']);
    $this->assertSame(20, $result['damage']);
    $conditions = array_values(array_filter(
      $result['effect_batch']['targets'][0]['mutations'],
      static fn(array $mutation): bool =>
        $mutation['kind'] === 'condition_apply'
    ));
    $this->assertCount(1, $conditions);
    $this->assertSame('enfeebled', $conditions[0]['condition']);
  }

  public function testForcedSuccessfulReflectionAppliesSpellPayloadToCaster(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'caster',
          'ac' => 14,
          'hp' => 20,
          'entity_ref' => '{"entity_id":"caster"}',
        ],
        [
          'id' => 2,
          'entity_id' => 'defender',
          'ac' => 18,
          'hp' => 20,
          'entity_ref' => '{"entity_id":"defender"}',
        ],
      ],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->expects($this->exactly(3))
      ->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $size): int => $size === 4 ? 4 : 1
      );
    $calculator = $this->createMock(CombatCalculator::class);
    $calculator->method('calculateDegreeOfSuccess')->willReturn('critical_failure');
    $conditions = $this->createMock(ConditionManager::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $conditions,
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, $calculator)
    );

    $result = $service->resolveBatch(
      44,
      'defender',
      ['caster'],
      [
        'id' => 'test-bolt',
        'name' => 'Test Bolt',
        'rank' => 1,
        'requires_attack_roll' => TRUE,
        'damage' => [[
          'formula' => '1d4',
          'type' => 'fire',
        ]],
      ],
      1,
      15,
      5,
      2,
      NULL,
      ['degree' => 'success', 'roll' => 1, 'total' => 6]
    );

    $this->assertSame(4, $result['damage']);
    $this->assertSame('caster', $result['target_results'][0]['target_id']);
    $this->assertSame('success', $result['target_results'][0]['degree']);

    $normal = $service->resolveBatch(
      44,
      'caster',
      ['defender'],
      [
        'id' => 'test-bolt',
        'name' => 'Test Bolt',
        'rank' => 1,
        'requires_attack_roll' => TRUE,
        'damage' => [[
          'formula' => '1d4',
          'type' => 'fire',
        ]],
      ],
      1,
      15,
      5,
      2
    );
    $this->assertSame(0, $normal['damage']);
    $this->assertSame('critical_failure', $normal['target_results'][0]['degree']);
    $this->assertSame(
      'damage',
      $result['effect_batch']['targets'][0]['mutations'][0]['kind']
    );
  }

  public function testBatchSupportsMixedNonParticipantSpellTargets(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollExpression')->willReturn(['total' => 8]);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      55,
      'caster',
      [
        ['scope' => 'item', 'id' => 'item-1'],
        ['scope' => 'hex', 'id' => '3:4'],
      ],
      [
        'id' => 'mixed-effect',
        'name' => 'Mixed Effect',
        'rank' => 2,
        'damage' => [[
          'formula' => '1d8',
          'type' => 'fire',
        ]],
        'mutations' => [[
          'kind' => 'terrain_overlay',
          'overlay' => 'fire',
          'target_scopes' => ['hex'],
        ]],
      ],
      2,
      20,
      0,
      2
    );
    $this->assertSame('item', $result['effect_batch']['targets'][0]['target']['scope']);
    $this->assertSame(
      'damage',
      $result['effect_batch']['targets'][0]['mutations'][0]['kind']
    );
    $this->assertSame('hex', $result['effect_batch']['targets'][1]['target']['scope']);
    $this->assertSame(
      'terrain_overlay',
      $result['effect_batch']['targets'][1]['mutations'][0]['kind']
    );
  }

}
