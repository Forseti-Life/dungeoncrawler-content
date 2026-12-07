<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EffectMutationContractService;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\EffectApplicationService;
use Drupal\dungeoncrawler_content\Service\EffectTargetAdapterInterface;
use Drupal\dungeoncrawler_content\Service\EffectTargetAdapterRegistryService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\SpellDefinitionCompilerService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class SpellDefinitionCompilerServiceTest extends UnitTestCase {

  public function testBaneRepeatActionGrowsSingleCanonicalAura(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->expects($this->once())
      ->method('incrementTargetEffectPayloadNumber')
      ->with(
        'participant',
        'caster',
        'spell-bane-aura',
        'radius_ft',
        5.0,
        NULL
      )
      ->willReturn([
        'value_payload' => [
          'radius_ft' => 10,
        ],
      ]);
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
              'radius_ft' => 10,
              'recipient_team' => 'enemy',
              'requires_save' => TRUE,
              'save_type' => 'will',
              'spell_dc' => 15,
              'on_failure' => [
                'kind' => 'modifier_effect',
                'definition_id' => 'spell-bane-penalty',
                'stats' => ['attack'],
                'value' => -1,
                'modifier_type' => 'status',
              ],
            ],
          ]];
        }
      );
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
        'team' => 'players',
        'position_q' => 0,
        'position_r' => 0,
      ], [
        'id' => 2,
        'entity_id' => 'enemy',
        'entity_ref' => '{"entity_id":"enemy"}',
        'team' => 'foes',
        'position_q' => 1,
        'position_r' => 0,
      ]],
    ]);
    $store->method('updateParticipant')->willReturn(TRUE);
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->with(20)->willReturn(5);
    $applied = [];
    $adapter = new class($applied) implements EffectTargetAdapterInterface {
      private array $applied;
      public function __construct(array &$applied) {
        $this->applied =& $applied;
      }
      public function scope(): string {
        return 'participant';
      }
      public function capabilities(): array {
        return ['effect_host', 'conditionable'];
      }
      public function applyMutation(
        array $target,
        array $mutation,
        array $context
      ): array {
        $this->applied[] = $mutation;
        return ['kind' => (string) $mutation['kind']];
      }
    };
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(
      SqliteConnection::open($options),
      $options
    );
    $application = new EffectApplicationService(
      $database,
      new EffectMutationContractService(),
      new EffectTargetAdapterRegistryService([$adapter]),
      new \Drupal\dungeoncrawler_content\Service\CombatResolutionContractService()
    );
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $modifier = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        $numbers,
        new CombatCalculator()
      ),
      $store
    );
    foreach ([
      'combatEffectModifier' => $modifier,
      'encounterStore' => $store,
      'numberGenerationService' => $numbers,
      'combatCalculator' => new CombatCalculator(),
      'effectApplication' => $application,
    ] as $property => $value) {
      $reflection = new \ReflectionProperty(
        EncounterActionExecutor::class,
        $property
      );
      $reflection->setValue($executor, $value);
    }

    $result = $executor->repeatCanonicalAoeAction(
      9,
      'caster',
      [
        'definition_id' => 'spell-bane-aura',
        'radius_increment_ft' => 5,
      ]
    );

    $this->assertSame(10, $result['radius_ft']);
    $this->assertSame(['enemy'], $result['checked_targets']);
    $this->assertSame(
      'spell-bane-aura',
      $applied[0]['value_payload']['aura_definition_id']
    );
    $this->assertSame(-1, $applied[0]['value_payload']['value']);
  }

  public function testProtectiveWardRepeatActionCapsAuraAtThirtyFeet(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->expects($this->once())
      ->method('incrementTargetEffectPayloadNumber')
      ->with(
        'participant',
        'caster',
        'spell-protective-ward-aura',
        'radius_ft',
        5.0,
        30.0
      )
      ->willReturn([
        'value_payload' => [
          'radius_ft' => 30,
        ],
      ]);
    $lifecycle->method('activeTargetEffectsByPayloadKind')
      ->willReturn([]);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
        'team' => 'players',
        'position_q' => 0,
        'position_r' => 0,
      ]],
    ]);
    $executor = (new \ReflectionClass(
      EncounterActionExecutor::class
    ))->newInstanceWithoutConstructor();
    $modifier = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      ),
      $store
    );
    (new \ReflectionProperty(
      EncounterActionExecutor::class,
      'combatEffectModifier'
    ))->setValue($executor, $modifier);
    (new \ReflectionProperty(
      EncounterActionExecutor::class,
      'encounterStore'
    ))->setValue($executor, $store);

    $result = $executor->repeatCanonicalAoeAction(
      9,
      'caster',
      [
        'definition_id' => 'spell-protective-ward-aura',
        'radius_increment_ft' => 5,
        'maximum_radius_ft' => 30,
      ]
    );

    $this->assertSame(30, $result['radius_ft']);
  }

  public function testCharmRestrictionBlocksStrikeBeforeWeaponResolution(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->with('participant', 'target')
      ->willReturn([[
        'value_payload' => [
          'kind' => 'hostile_action_restriction',
          'against_entity_ref' => 'caster',
        ],
      ]]);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ], [
        'id' => 2,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $modifier = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      ),
      $store
    );
    $targeting = $this->createMock(
      \Drupal\dungeoncrawler_content\Service\ActionTargetingService::class
    );
    $targeting->method('normalizeTargetRefs')->willReturn(['caster']);
    $targeting->method('validateTargetSelectionConstraints')
      ->willReturn(['valid' => TRUE]);
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    foreach ([
      'combatEffectModifier' => $modifier,
      'encounterStore' => $store,
      'actionTargetingService' => $targeting,
      'logger' => new \Psr\Log\NullLogger(),
    ] as $property => $value) {
      $reflection = new \ReflectionProperty(
        EncounterActionExecutor::class,
        $property
      );
      $reflection->setValue($executor, $value);
    }
    $state = [];
    $weapon_called = FALSE;

    $result = $executor->processStrike(
      9,
      'target',
      'caster',
      [],
      $state,
      [],
      1,
      static function () use (&$weapon_called): array {
        $weapon_called = TRUE;
        return [];
      }
    );

    $this->assertFalse($weapon_called);
    $this->assertStringContainsString('protected', $result['error']);
  }

  public function testDiabolicEdictResolvesTargetActorChoiceThroughEffects(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 22,
      'definition_id' => 'spell-diabolic-edict-decision',
      'value_payload' => [
        'kind' => 'actor_decision_request',
        'task' => 'Secure the northern gate.',
        'reward' => 'One favor.',
        'options' => [
          'accept' => [[
            'kind' => 'modifier_effect',
            'definition_id' => 'spell-diabolic-edict-bonus',
            'duration' => ['type' => 'rounds', 'remaining' => 1],
            'value_payload' => [
              'kind' => 'modifier_effect',
              'stats' => ['attack', 'skill'],
              'value' => 1,
              'required_context_traits' => ['diabolic_edict_task'],
            ],
          ]],
          'refuse' => [[
            'kind' => 'modifier_effect',
            'definition_id' => 'spell-diabolic-edict-penalty',
            'duration' => ['type' => 'rounds', 'remaining' => 1],
            'value_payload' => [
              'kind' => 'modifier_effect',
              'stats' => ['attack', 'skill'],
              'value' => -1,
            ],
          ]],
        ],
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('expireTargetEffectDefinition')
      ->with(
        'participant',
        'target',
        'spell-diabolic-edict-decision'
      )
      ->willReturn(1);
    $modifier = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 2,
        'entity_id' => 'target',
      ]],
    ]);
    $applied = [];
    $adapter = new class($applied) implements EffectTargetAdapterInterface {
      private array $applied;
      public function __construct(array &$applied) {
        $this->applied =& $applied;
      }
      public function scope(): string {
        return 'participant';
      }
      public function capabilities(): array {
        return ['effect_host'];
      }
      public function applyMutation(
        array $target,
        array $mutation,
        array $context
      ): array {
        $this->applied[] = $mutation;
        return ['kind' => (string) $mutation['kind']];
      }
    };
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(
      SqliteConnection::open($options),
      $options
    );
    $application = new EffectApplicationService(
      $database,
      new EffectMutationContractService(),
      new EffectTargetAdapterRegistryService([$adapter]),
      new \Drupal\dungeoncrawler_content\Service\CombatResolutionContractService()
    );
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    foreach ([
      'combatEffectModifier' => $modifier,
      'encounterStore' => $store,
      'effectApplication' => $application,
    ] as $property => $value) {
      $reflection = new \ReflectionProperty(
        EncounterActionExecutor::class,
        $property
      );
      $reflection->setValue($executor, $value);
    }

    $executor->resolveActorDecision(9, 'target', 'accept');

    $this->assertSame(
      'spell-diabolic-edict-bonus',
      $applied[0]['definition_id']
    );
    $this->assertSame('accept', $applied[0]['metadata']['choice']);
    $this->assertSame(
      'Secure the northern gate.',
      $applied[0]['metadata']['task']
    );
  }

  public function testFaerieDustCombinesActionAndRankRadiusGrowth(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $variant = new \ReflectionMethod(
      $executor,
      'materializeSpellCastVariant'
    );
    $rank = new \ReflectionMethod(
      $executor,
      'materializeSpellAreaForRank'
    );
    $spell = [
      'id' => 'faerie_dust',
      'rank' => 1,
      'cast_variants' => [[
        'id' => 'three_actions',
        'action_cost' => 3,
        'area' => '15-foot burst',
        'area_options' => [
          'shape' => 'burst',
          'size_ft' => 15,
        ],
      ]],
      'area_rank_increment_ft' => 5,
      'area_rank_increment_every' => 3,
    ];

    $selected = $variant->invoke($executor, $spell, 3);
    $rank4 = $rank->invoke($executor, $selected, 4);
    $rank7 = $rank->invoke($executor, $selected, 7);

    $this->assertSame(20, $rank4['area_options']['size_ft']);
    $this->assertSame(25, $rank7['area_options']['size_ft']);
  }

  public function testJumpRankThreeMaterializesTouchedTarget(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(
      $executor,
      'materializeSpellTargetForRank'
    );
    $spell = [
      'id' => 'jump',
      'range' => 'none',
      'targets' => 'none',
      'targeting' => 'hex',
      'target_rank_overrides' => [[
        'minimum_rank' => 3,
        'range' => 'touch',
        'targets' => '1 touched creature',
        'targeting' => 'entity',
      ]],
    ];

    $base = $method->invoke($executor, $spell, 1);
    $heightened = $method->invoke($executor, $spell, 3);

    $this->assertSame('none', $base['targets']);
    $this->assertSame('1 touched creature', $heightened['targets']);
    $this->assertSame('entity', $heightened['targeting']);
  }

  public function testMagicStoneMaterializesActionCountTargetVariant(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(
      $executor,
      'materializeSpellCastVariant'
    );
    $spell = [
      'id' => 'magic_stone',
      'cast_variants' => [
        [
          'id' => 'one_stone',
          'action_cost' => 1,
          'target_selection_policy' => [
            'mode' => 'choose_exactly',
            'minimum' => 1,
            'maximum' => 1,
          ],
        ],
        [
          'id' => 'three_stones',
          'action_cost' => 3,
          'target_selection_policy' => [
            'mode' => 'choose_exactly',
            'minimum' => 3,
            'maximum' => 3,
          ],
        ],
      ],
    ];

    $three = $method->invoke($executor, $spell, 3);
    $this->assertSame(
      'three_stones',
      $three['selected_cast_variant_id']
    );
    $this->assertSame(
      3,
      $three['target_selection_policy']['maximum']
    );
    $this->assertArrayNotHasKey('cast_variants', $three);
  }

  public function testTargetGrantedTransientItemUsesExplicitTargeting(): void {
    $compiler = new SpellDefinitionCompilerService(
      new EffectMutationContractService()
    );
    $request = $compiler->compile(
      [
        'id' => 'nymphs_token',
        'targets' => '1 ally',
        'mutations' => [[
          'kind' => 'transient_item_spawn',
          'value_payload' => ['grant_to_target' => TRUE],
        ]],
      ],
      [
        'scope' => 'participant',
        'id' => 'caster',
      ],
      [[
        'scope' => 'participant',
        'id' => 'ally',
      ]]
    );

    $this->assertSame(
      'single',
      $request['targeting']['mode']
    );
  }

  public function testNegateAromaRankFiveMaterializesRangeAndTenTargets(): void {
    $compiler = new SpellDefinitionCompilerService(
      new EffectMutationContractService()
    );
    $request = $compiler->compile(
      [
        'id' => 'negate_aroma',
        'range' => 'touch',
        'range_rank_overrides' => [[
          'minimum_rank' => 5,
          'range' => '30 feet',
        ]],
        'target_selection_policy' => [
          'mode' => 'choose_exactly',
          'minimum' => 1,
          'maximum' => 1,
          'rank_overrides' => [[
            'minimum_rank' => 5,
            'minimum' => 1,
            'maximum' => 10,
          ]],
        ],
      ],
      ['scope' => 'participant', 'id' => 'caster'],
      array_map(
        static fn(int $index): array => [
          'scope' => 'participant',
          'id' => 'target-' . $index,
        ],
        range(1, 10)
      ),
      ['cast_rank' => 5]
    );

    $this->assertSame('30 feet', $request['targeting']['range']);
    $this->assertSame(10, $request['targeting']['selection_policy']['maximum']);
  }

  public function testGravitationalPullCastVariantsPreserveDistanceAndTargets(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(
      $executor,
      'materializeSpellCastVariant'
    );
    $spell = [
      'id' => 'gravitational_pull',
      'cast_variants' => [
        [
          'id' => 'one_action',
          'action_cost' => 1,
          'target_selection_policy' => [
            'mode' => 'choose_exactly',
            'minimum' => 1,
            'maximum' => 1,
          ],
          'mutations' => [[
            'kind' => 'forced_movement',
            'distance_ft' => 10,
          ]],
        ],
        [
          'id' => 'two_actions',
          'action_cost' => 2,
          'target_selection_policy' => [
            'mode' => 'choose_exactly',
            'minimum' => 1,
            'maximum' => 1,
          ],
          'mutations' => [[
            'kind' => 'forced_movement',
            'distance_ft' => 20,
          ]],
        ],
        [
          'id' => 'three_actions',
          'action_cost' => 3,
          'target_selection_policy' => [
            'mode' => 'choose_up_to',
            'minimum' => 1,
            'maximum' => 5,
          ],
          'mutations' => [[
            'kind' => 'forced_movement',
            'distance_ft' => 10,
          ]],
        ],
      ],
    ];

    $two = $method->invoke($executor, $spell, 2);
    $three = $method->invoke($executor, $spell, 3);
    $this->assertSame(20, $two['mutations'][0]['distance_ft']);
    $this->assertSame(5, $three['target_selection_policy']['maximum']);
  }

  public function testTurnActionReplayMutationRegistersWaitingContract(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(
      $executor,
      'registerTurnActionReplayContracts'
    );
    $state = [];
    $method->invokeArgs($executor, [
      &$state,
      ['id' => 'deja_vu'],
      [
        'target_results' => [[
          'target_id' => 'victim',
          'mutations' => [[
            'definition_id' => 'spell-deja-vu',
            'value_payload' => [
              'kind' => 'turn_action_replay',
              'capture_turns' => 1,
              'replay_turns' => 1,
              'impossible_action_condition' => 'stupefied',
              'impossible_action_condition_value' => 1,
            ],
          ]],
        ]],
      ],
    ]);

    $this->assertSame(
      'waiting',
      $state['turn_action_replays']['victim']['stage']
    );
    $this->assertSame(
      'stupefied',
      $state['turn_action_replays']['victim']
        ['impossible_action_condition']
    );
  }

  public function testTransientItemCreationAppliesWithoutMapTarget(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(
      $executor,
      'spellEffectsApplyToSource'
    );
    $method->setAccessible(TRUE);

    $this->assertTrue($method->invoke($executor, [
      'mutations' => [[
        'kind' => 'transient_item_spawn',
      ]],
    ]));
    $this->assertFalse($method->invoke($executor, [
      'mutations' => [[
        'kind' => 'modifier_effect',
      ]],
    ]));
  }

  public function testCompilesAreaSpellAndSelectionIntoCommonRequest(): void {
    $compiler = new SpellDefinitionCompilerService(
      new EffectMutationContractService()
    );
    $request = $compiler->compile([
      'id' => 'fireburst',
      'area' => '30-foot burst',
      'requires_attack_roll' => FALSE,
      'save_type' => 'basic_reflex',
      'damage_roll_policy' => 'shared',
      'target_selection_policy' => [
        'mode' => 'choose_up_to',
        'minimum' => 1,
        'maximum' => 2,
      ],
      'damage' => [[
        'formula' => '6d6',
        'type' => 'fire',
      ]],
      'mutations' => [[
        'kind' => 'terrain_overlay',
        'overlay' => 'fire',
      ]],
    ], [
      'scope' => 'participant',
      'id' => 'caster-1',
      'participant_id' => 1,
    ], [
      [
        'scope' => 'participant',
        'id' => 'enemy-1',
        'participant_id' => 2,
      ],
      [
        'scope' => 'hex',
        'id' => '3:4',
      ],
    ], [
      'spell_dc' => 23,
    ]);
    $this->assertSame('area', $request['targeting']['mode']);
    $this->assertSame(
      'choose_up_to',
      $request['targeting']['selection_policy']['mode']
    );
    $this->assertSame('save', $request['check_plan']['kind']);
    $this->assertSame(
      'terrain_overlay',
      $request['effect_spec']['mutations'][0]['kind']
    );
  }

  public function testTargetSelectionPolicyUsesCastRankOverride(): void {
    $compiler = new SpellDefinitionCompilerService(
      new EffectMutationContractService()
    );
    $request = $compiler->compile([
      'id' => 'fear',
      'target_selection_policy' => [
        'mode' => 'choose_up_to',
        'minimum' => 1,
        'maximum' => 1,
        'rank_overrides' => [[
          'minimum_rank' => 3,
          'maximum' => 5,
        ]],
      ],
      'mutations' => [[
        'kind' => 'condition_apply',
        'condition' => 'frightened',
        'value' => 1,
      ]],
    ], [
      'scope' => 'participant',
      'id' => 'caster',
    ], [[
      'scope' => 'participant',
      'id' => 'target',
    ]], [
      'cast_rank' => 3,
    ]);

    $policy = $request['targeting']['selection_policy'];
    $this->assertSame(5, $policy['maximum']);
    $this->assertArrayNotHasKey('rank_overrides', $policy);
  }

  public function testHealMaterializesOneOfThreeCastVariants(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(
      $executor,
      'materializeSpellCastVariant'
    );
    $method->setAccessible(TRUE);
    $spell = [
      'id' => 'heal',
      'range' => 'varies',
      'cast_variants' => [[
        'id' => 'touch',
        'action_cost' => 1,
        'range' => 'touch',
        'healing_flat_bonus_per_rank' => 0,
      ], [
        'id' => 'ranged',
        'action_cost' => 2,
        'range' => '30 feet',
        'healing_flat_bonus_per_rank' => 8,
      ], [
        'id' => 'emanation',
        'action_cost' => 3,
        'area' => '30-foot emanation',
        'targeting' => 'self_area',
      ]],
    ];

    $two_action = $method->invoke($executor, $spell, 2);
    $three_action = $method->invoke($executor, $spell, 3);

    $this->assertSame('ranged', $two_action['selected_cast_variant_id']);
    $this->assertSame('30 feet', $two_action['range']);
    $this->assertSame(8, $two_action['healing_flat_bonus_per_rank']);
    $this->assertSame('self_area', $three_action['targeting']);
    $this->assertSame('30-foot emanation', $three_action['area']);
    $this->assertArrayNotHasKey('cast_variants', $three_action);
  }

  public function testSelectableAreaSpellShapeUsesOneCanonicalTemplate(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $normalize = new \ReflectionMethod(
      $executor,
      'normalizeAreaTemplate'
    );
    $normalize->setAccessible(TRUE);
    $template = $normalize->invoke(
      $executor,
      ['area_shape' => 'cone'],
      ['area' => '60-foot line or 30-foot cone']
    );
    $this->assertSame('cone', $template['shape']);
    $this->assertSame(30, $template['size_ft']);

    $this->expectException(\RuntimeException::class);
    $normalize->invoke(
      $executor,
      [],
      ['area' => '60-foot line or 30-foot cone']
    );
  }

  public function testSpellTargetMaximumIsDeclarative(): void {
    $compiler = new SpellDefinitionCompilerService(
      new EffectMutationContractService()
    );
    $base = [
      'id' => 'electric-arc',
      'targets' => '1 or 2 creatures',
      'target_selection_policy' => [
        'mode' => 'choose_up_to',
        'minimum' => 1,
        'maximum' => 2,
      ],
      'save_type' => 'basic_reflex',
    ];
    $source = [
      'scope' => 'participant',
      'id' => 'caster',
      'participant_id' => 1,
    ];
    $target = static fn(string $id, int $participant_id): array => [
      'scope' => 'participant',
      'id' => $id,
      'participant_id' => $participant_id,
    ];

    $request = $compiler->compile(
      $base,
      $source,
      [$target('one', 2), $target('two', 3)]
    );
    $this->assertSame('explicit_multi', $request['targeting']['mode']);

    $this->expectException(\InvalidArgumentException::class);
    $compiler->compile(
      $base,
      $source,
      [
        $target('one', 2),
        $target('two', 3),
        $target('three', 4),
      ]
    );
  }

  public function testHauntingHymnCompilesFifteenFootCone(): void {
    $compiler = new SpellDefinitionCompilerService(
      new EffectMutationContractService()
    );
    $request = $compiler->compile([
      'id' => 'haunting_hymn',
      'area' => '15-foot cone',
      'target_selection_policy' => [
        'mode' => 'all',
      ],
      'save_type' => 'basic_fortitude',
    ], [
      'scope' => 'participant',
      'id' => 'caster',
      'participant_id' => 1,
    ], [[
      'scope' => 'participant',
      'id' => 'listener',
      'participant_id' => 2,
    ]], [
      'spell_dc' => 18,
    ]);
    $this->assertSame('area', $request['targeting']['mode']);
    $this->assertSame(
      '15-foot cone',
      $request['targeting']['area']
    );
    $this->assertSame('save', $request['check_plan']['kind']);
  }

  public function testPuffOfPoisonCompilesFortitudeAndMixedDamage(): void {
    $compiler = new SpellDefinitionCompilerService(
      new EffectMutationContractService()
    );
    $request = $compiler->compile([
      'id' => 'puff_of_poison',
      'targets' => '1 creature',
      'range' => '5 feet',
      'area' => 'none',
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
      'heightened_scaling' => [[
        'type' => 'step',
        'step' => 2,
        'text' => 'The initial poison damage increases by 1d8 and the persistent poison damage increases by 1.',
      ]],
    ], [
      'scope' => 'participant',
      'id' => 'caster',
      'participant_id' => 1,
    ], [[
      'scope' => 'participant',
      'id' => 'defender',
      'participant_id' => 2,
    ]], [
      'spell_dc' => 18,
    ]);

    $this->assertSame('single', $request['targeting']['mode']);
    $this->assertSame('5 feet', $request['targeting']['range']);
    $this->assertSame('save', $request['check_plan']['kind']);
    $this->assertSame(
      'fortitude',
      $request['check_plan']['save_type']
    );
    $this->assertCount(2, $request['effect_spec']['damage']);
    $this->assertTrue(
      $request['effect_spec']['damage'][1]['persistent']
    );
  }

  public function testGaleBlastCompilesFiveFootEmanation(): void {
    $compiler = new SpellDefinitionCompilerService(
      new EffectMutationContractService()
    );
    $request = $compiler->compile([
      'id' => 'gale_blast',
      'area' => '5-foot emanation',
      'target_selection_policy' => ['mode' => 'all'],
      'save_type' => 'fortitude',
      'mutations' => [[
        'kind' => 'forced_movement',
        'target_scopes' => ['participant'],
        'degree' => 'failure',
        'distance_ft' => 5,
        'direction' => 'away_from_source',
      ]],
    ], [
      'scope' => 'participant',
      'id' => 'caster',
      'participant_id' => 1,
    ], [[
      'scope' => 'participant',
      'id' => 'defender',
      'participant_id' => 2,
    ]], [
      'spell_dc' => 18,
    ]);

    $this->assertSame('area', $request['targeting']['mode']);
    $this->assertSame(
      '5-foot emanation',
      $request['targeting']['area']
    );
    $this->assertSame(
      'forced_movement',
      $request['effect_spec']['mutations'][0]['kind']
    );
  }

  public function testSpoutUsesDeclaredCubeOrWaterBurstTemplate(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $normalize = new \ReflectionMethod(
      $executor,
      'normalizeAreaTemplate'
    );
    $normalize->setAccessible(TRUE);
    $contract = [
      'area' => 'a 5-foot cube',
      'area_options' => [[
        'shape' => 'cube',
        'size_ft' => 5,
      ], [
        'shape' => 'burst',
        'size_ft' => 5,
        'requires_terrain_type' => 'water',
      ]],
    ];

    $burst = $normalize->invoke(
      $executor,
      [
        'area_shape' => 'burst',
        'target_hex' => ['q' => 4, 'r' => 7],
      ],
      $contract
    );
    $this->assertSame('burst', $burst['shape']);
    $this->assertSame(5, $burst['size_ft']);
    $this->assertSame('water', $burst['requires_terrain_type']);
    $this->assertSame(['q' => 4, 'r' => 7], $burst['origin_hex']);

    $this->expectException(\RuntimeException::class);
    $normalize->invoke($executor, [], $contract);
  }

  public function testSpoutWaterBurstRequiresWaterAtSelectedOrigin(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $require = new \ReflectionMethod(
      $executor,
      'requireAreaTerrain'
    );
    $require->setAccessible(TRUE);
    $dungeon = [
      'active_room_id' => 'room',
      'rooms' => [[
        'room_id' => 'room',
        'hexes' => [[
          'q' => 4,
          'r' => 7,
          'terrain_type' => 'shallow_water',
        ]],
      ]],
    ];
    $template = [
      'requires_terrain_type' => 'water',
      'origin_hex' => ['q' => 4, 'r' => 7],
    ];

    $require->invoke($executor, $template, $dungeon, 'spout');
    $this->expectException(\RuntimeException::class);
    $dungeon['rooms'][0]['hexes'][0]['terrain_type'] = 'natural_earth';
    $require->invoke($executor, $template, $dungeon, 'spout');
  }

  public function testScatterScreeUsesOneDirectionalDoubleCubeOption(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $normalize = new \ReflectionMethod(
      $executor,
      'normalizeAreaTemplate'
    );
    $normalize->setAccessible(TRUE);
    $template = $normalize->invoke(
      $executor,
      [
        'direction' => 'E',
        'target_hex' => ['q' => 5, 'r' => 2],
      ],
      [
        'area' => 'two contiguous 5-foot cubes',
        'area_options' => [[
          'shape' => 'double_cube',
          'size_ft' => 5,
          'requires_direction' => TRUE,
        ]],
      ]
    );

    $this->assertSame('double_cube', $template['shape']);
    $this->assertSame('E', $template['direction']);
    $this->assertSame(['q' => 5, 'r' => 2], $template['origin_hex']);
  }

  public function testTelekineticHandNormalizesObjectTargetAsCampaignItem(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $normalize = new \ReflectionMethod(
      $executor,
      'normalizeNonParticipantSpellTargets'
    );
    $normalize->setAccessible(TRUE);

    $targets = $normalize->invoke(
      $executor,
      [[
        'target_kind' => 'entity',
        'target_ref' => 'campaign-item-9',
      ]],
      [
        'mutations' => [[
          'kind' => 'movement',
          'target_scopes' => ['item'],
          'sustain_repeat' => TRUE,
        ]],
      ]
    );

    $this->assertSame([[
      'scope' => 'item',
      'id' => 'campaign-item-9',
    ]], $targets);
  }

  public function testTelekineticHandRegistersRepeatableSustainState(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $register = new \ReflectionMethod(
      $executor,
      'registerSustainedSpell'
    );
    $register->setAccessible(TRUE);
    $state = ['round' => 3];

    $register->invokeArgs(
      $executor,
      [
        &$state,
        'caster',
        [
          'id' => 'mage_hand',
          'duration' => 'sustained',
          'mutations' => [[
            'kind' => 'movement',
            'sustain_repeat' => TRUE,
          ]],
        ],
        3,
        [[
          'scope' => 'item',
          'id' => 'campaign-item-9',
        ]],
        [],
      ]
    );

    $registered = $state['spells']['sustained']['caster']['mage_hand'];
    $this->assertTrue($registered['sustain_repeat']);
    $this->assertSame(3, $registered['cast_rank']);
    $this->assertSame(
      'campaign-item-9',
      $registered['target_set'][0]['id']
    );
  }

  public function testAqueousOrbRegistersRepeatableSustainAndMaximumRounds(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $register = new \ReflectionMethod(
      $executor,
      'registerSustainedSpell'
    );
    $register->setAccessible(TRUE);
    $state = ['round' => 2];
    $register->invokeArgs(
      $executor,
      [
        &$state,
        'caster',
        [
          'id' => 'aqueous_orb',
          'duration' => 'sustained up to 1 minute',
          'mutations' => [[
            'kind' => 'effect_instance_upsert',
            'sustain_repeat' => TRUE,
          ], [
            'kind' => 'gm_adjudication',
            'sustain_repeat' => TRUE,
          ]],
        ],
        3,
        [[
          'scope' => 'hex',
          'id' => '4:-1',
        ]],
        [],
      ]
    );

    $registered = $state['spells']['sustained']['caster']['aqueous_orb'];
    $this->assertTrue($registered['sustain_repeat']);
    $this->assertSame(10, $registered['max_rounds']);
    $this->assertSame('4:-1', $registered['target_set'][0]['id']);
  }

  public function testConcordantChoirMaterializesAreaCastVariant(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $materialize = new \ReflectionMethod(
      $executor,
      'materializeSpellCastVariant'
    );
    $materialize->setAccessible(TRUE);
    $spell = $materialize->invoke(
      $executor,
      [
        'id' => 'concordant_choir',
        'cast_variants' => [[
          'id' => 'single',
          'action_cost' => 1,
          'damage' => [[
            'formula' => '1d4',
            'type' => 'sonic',
          ]],
        ], [
          'id' => 'burst',
          'action_cost' => 2,
          'targeting' => 'area_origin',
          'area_options' => [[
            'shape' => 'burst',
            'size_ft' => 10,
          ]],
          'damage' => [[
            'formula' => '2d4',
            'type' => 'sonic',
          ]],
        ]],
      ],
      2
    );

    $this->assertSame('burst', $spell['selected_cast_variant_id']);
    $this->assertSame('2d4', $spell['damage'][0]['formula']);
    $this->assertSame(10, $spell['area_options'][0]['size_ft']);
  }

  public function testDazzlingFlashMaterializesHeightenedArea(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(
      $executor,
      'materializeSpellAreaForRank'
    );
    $method->setAccessible(TRUE);

    $spell = $method->invoke($executor, [
      'id' => 'dazzling_flash',
      'area' => '15-foot cone',
      'area_options' => [[
        'shape' => 'cone',
        'size_ft' => 15,
      ]],
      'area_rank_overrides' => [[
        'minimum_rank' => 3,
        'area' => '30-foot cone',
        'area_options' => [[
          'shape' => 'cone',
          'size_ft' => 30,
        ]],
      ]],
    ], 3);

    $this->assertSame('30-foot cone', $spell['area']);
    $this->assertSame(30, $spell['area_options'][0]['size_ft']);
    $this->assertArrayNotHasKey('area_rank_overrides', $spell);
  }

  public function testSustainedSpellStoresDefinitionsAndMaximumRounds(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $register = new \ReflectionMethod(
      $executor,
      'registerSustainedSpell'
    );
    $register->setAccessible(TRUE);
    $state = ['round' => 2];

    $register->invokeArgs($executor, [
      &$state,
      'caster',
      [
        'id' => 'discern_secrets',
        'duration' => 'sustained up to 1 minute',
        'mutations' => [[
          'definition_id' => 'spell-discern-secrets',
          'kind' => 'modifier_effect',
        ]],
      ],
      3,
      [[
        'scope' => 'participant',
        'id' => 'ally',
      ]],
      [],
    ]);

    $registered = $state['spells']['sustained']['caster']['discern_secrets'];
    $this->assertSame(10, $registered['max_rounds']);
    $this->assertSame(
      ['spell-discern-secrets'],
      $registered['effect_definition_ids']
    );
  }

  public function testDismissibleSpellRegistersWithoutSustainAction(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $register = new \ReflectionMethod(
      $executor,
      'registerSustainedSpell'
    );
    $register->setAccessible(TRUE);
    $state = ['round' => 2];

    $register->invokeArgs($executor, [
      &$state,
      'caster',
      [
        'id' => 'bullhorn',
        'duration' => '10 minutes',
        'dismissible' => TRUE,
        'mutations' => [[
          'definition_id' => 'spell-bullhorn-reach',
          'kind' => 'effect_instance_upsert',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 600,
          ],
        ]],
      ],
      1,
      [[
        'scope' => 'participant',
        'id' => 'caster',
      ]],
      [],
    ]);

    $registered = $state['spells']['sustained']['caster']['bullhorn'];
    $this->assertFalse($registered['sustain_required']);
    $this->assertGreaterThan(time(), $registered['expires_at']);
    $this->assertSame(
      ['spell-bullhorn-reach'],
      $registered['effect_definition_ids']
    );
  }

  public function testPrestidigitationStoresGmModesForEverySustain(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $register = new \ReflectionMethod(
      $executor,
      'registerSustainedSpell'
    );
    $register->setAccessible(TRUE);
    $state = ['round' => 1];
    $inputs = [[
      'key' => 'prestidigitation_mode',
      'options' => ['cook', 'lift', 'make', 'tidy'],
    ], [
      'key' => 'effect_detail',
    ]];

    $register->invokeArgs($executor, [
      &$state,
      'caster',
      [
        'id' => 'prestidigitation',
        'duration' => 'sustained',
        'mutations' => [[
          'kind' => 'gm_adjudication',
          'sustain_repeat' => TRUE,
          'value_payload' => [
            'runtime_inputs' => $inputs,
          ],
        ]],
      ],
      1,
      [[
        'scope' => 'participant',
        'id' => 'caster',
      ]],
      ['prestidigitation_mode' => 'cook'],
    ]);

    $registered = $state['spells']['sustained']['caster']
      ['prestidigitation'];
    $this->assertTrue($registered['sustain_repeat']);
    $this->assertSame($inputs, $registered['gm_runtime_inputs']);
  }

  public function testDismissSustainedSpellExpiresCanonicalTargetEffects(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->expects($this->once())
      ->method('expireTargetEffectDefinition')
      ->with(
        'participant',
        'ally',
        'spell-discern-secrets'
      )
      ->willReturn(1);
    $modifier = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    (new \ReflectionProperty(
      $executor,
      'combatEffectModifier'
    ))->setValue($executor, $modifier);

    $result = $executor->dismissCanonicalSpellEffects([
      'target_set' => [[
        'scope' => 'participant',
        'id' => 'ally',
      ]],
      'effect_definition_ids' => [
        'spell-discern-secrets',
      ],
    ]);

    $this->assertSame(
      1,
      $result['participant:ally']['spell-discern-secrets']
    );
  }

  public function testDiscernSecretsAppliesRankedTargetPolicy(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $resolve = new \ReflectionMethod(
      $executor,
      'resolveTargetSelectionPolicyForRank'
    );
    $resolve->setAccessible(TRUE);
    $spell = [
      'target_selection_policy' => [
        'mode' => 'all',
        'minimum' => 1,
        'maximum' => 1,
        'rank_overrides' => [[
          'minimum_rank' => 5,
          'maximum' => 2,
        ]],
      ],
    ];

    $base = $resolve->invoke($executor, $spell, 4);
    $heightened = $resolve->invoke($executor, $spell, 5);

    $this->assertSame(1, $base['maximum']);
    $this->assertSame(2, $heightened['maximum']);
  }

  public function testReadAuraRankPolicySupportsTenThenUnlimited(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $resolve = new \ReflectionMethod(
      $executor,
      'resolveTargetSelectionPolicyForRank'
    );
    $resolve->setAccessible(TRUE);
    $spell = [
      'target_selection_policy' => [
        'minimum' => 1,
        'maximum' => 1,
        'completion_policy' => 'manual',
        'rank_overrides' => [[
          'minimum_rank' => 3,
          'maximum' => 10,
          'completion_policy' => 'manual',
        ], [
          'minimum_rank' => 6,
          'unlimited' => TRUE,
          'completion_policy' => 'manual',
        ]],
      ],
    ];

    $rank_three = $resolve->invoke($executor, $spell, 3);
    $rank_six = $resolve->invoke($executor, $spell, 6);

    $this->assertSame(10, $rank_three['maximum']);
    $this->assertTrue($rank_six['unlimited']);
    $this->assertArrayNotHasKey('maximum', $rank_six);
  }

  public function testForbiddingWardValidatesAndPreservesAllyEnemyRoles(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $resolve = new \ReflectionMethod(
      $executor,
      'resolveSpellRoleTargets'
    );
    $resolve->setAccessible(TRUE);

    $result = $resolve->invoke(
      $executor,
      [
        'target_selection_policy' => [
          'roles' => [[
            'id' => 'ally',
            'minimum' => 1,
            'maximum' => 1,
          ], [
            'id' => 'enemy',
            'minimum' => 1,
            'maximum' => 1,
          ]],
        ],
      ],
      [
        'participants' => [[
          'id' => 2,
          'entity_id' => 'ally',
          'team' => 'player',
        ], [
          'id' => 3,
          'entity_id' => 'enemy',
          'team' => 'enemy',
        ]],
      ],
      [
        'entity_id' => 'caster',
        'team' => 'player',
      ],
      [[
        'target_ref' => 'ally',
        'target_role' => 'ally',
      ], [
        'target_ref' => 'enemy',
        'target_role' => 'enemy',
      ]]
    );

    $this->assertSame('ally', $result[0]['target_role']);
    $this->assertSame('enemy', $result[1]['target_role']);
  }

  public function testBoostEidolonRequiresActorOwnedEidolonRole(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $resolve = new \ReflectionMethod(
      $executor,
      'resolveSpellRoleTargets'
    );
    $resolve->setAccessible(TRUE);

    $result = $resolve->invoke(
      $executor,
      [
        'target_selection_policy' => [
          'roles' => [[
            'id' => 'eidolon',
            'minimum' => 1,
            'maximum' => 1,
            'relationship' => 'owned_by_actor',
            'required_trait' => 'eidolon',
          ]],
        ],
      ],
      [
        'participants' => [[
          'id' => 2,
          'entity_id' => 'eidolon-9',
          'team' => 'player',
          'entity_ref' => json_encode([
            'entity_id' => 'eidolon-9',
            'traits' => ['eidolon'],
            'metadata' => ['owner_character_id' => 9],
          ]),
        ]],
      ],
      [
        'entity_id' => 'pc-9',
        'team' => 'player',
        'entity_ref' => json_encode([
          'entity_id' => 'pc-9',
          'character_id' => 9,
        ]),
      ],
      [[
        'target_ref' => 'eidolon-9',
        'target_role' => 'eidolon',
      ]]
    );

    $this->assertSame('eidolon', $result[0]['target_role']);
  }

  public function testReadAuraCompilesCampaignItemInspection(): void {
    $compiler = new SpellDefinitionCompilerService(
      new EffectMutationContractService()
    );
    $request = $compiler->compile([
      'id' => 'read_aura',
      'targets' => '1 object',
      'mutations' => [[
        'kind' => 'inspect',
        'target_scopes' => ['item'],
        'inspect_type' => 'magic_aura',
      ]],
    ], [
      'scope' => 'participant',
      'id' => 'caster',
      'participant_id' => 1,
    ], [[
      'scope' => 'item',
      'id' => 'campaign-wand-1',
    ]]);

    $this->assertSame(
      'inspect',
      $request['effect_spec']['mutations'][0]['kind']
    );
    $this->assertSame(
      'item',
      $request['targeting']['targets'][0]['scope']
    );

    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $summarize = new \ReflectionMethod(
      $executor,
      'buildSpellObjectMutationSummary'
    );
    $summarize->setAccessible(TRUE);
    $this->assertSame(
      'Read Aura found an evocation aura on campaign-wand-1.',
      $summarize->invoke($executor, 'Read Aura', [[
        'target' => [
          'scope' => 'item',
          'id' => 'campaign-wand-1',
        ],
        'mutations' => [[
          'kind' => 'inspect',
          'item_instance_id' => 'campaign-wand-1',
          'magical' => TRUE,
          'school' => 'evocation',
        ]],
      ]])
    );
  }

  public function testRallyingAnthemAreaIncludesCasterAndAllies(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $normalize = new \ReflectionMethod(
      $executor,
      'normalizeAreaTemplate'
    );
    $normalize->setAccessible(TRUE);

    $template = $normalize->invoke($executor, [], [
      'area' => '60-foot emanation',
      'include_origin' => TRUE,
      'target_selection_policy' => [
        'mode' => 'all',
        'target_filter' => 'allies',
      ],
    ]);

    $this->assertSame('emanation', $template['shape']);
    $this->assertSame(60, $template['size_ft']);
    $this->assertTrue($template['include_origin']);
    $this->assertSame('allies', $template['target_filter']);
  }

  public function testCourageousAnthemUsesSelfCenteredAllyEmanation(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $normalize = new \ReflectionMethod(
      $executor,
      'normalizeAreaTemplate'
    );
    $normalize->setAccessible(TRUE);

    $template = $normalize->invoke($executor, [], [
      'area' => '60-foot emanation',
      'include_origin' => TRUE,
      'target_selection_policy' => [
        'mode' => 'all',
        'target_filter' => 'allies',
      ],
    ]);

    $this->assertSame('emanation', $template['shape']);
    $this->assertTrue($template['include_origin']);
    $this->assertSame('allies', $template['target_filter']);
  }

  public function testDirgeOfDoomUsesSelfCenteredEnemyEmanation(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $normalize = new \ReflectionMethod(
      $executor,
      'normalizeAreaTemplate'
    );
    $normalize->setAccessible(TRUE);

    $template = $normalize->invoke($executor, [], [
      'area' => '30-foot emanation',
      'target_selection_policy' => [
        'mode' => 'all',
        'target_filter' => 'enemies',
      ],
    ]);

    $this->assertSame('enemies', $template['target_filter']);
    $this->assertFalse($template['include_origin']);
  }

}
