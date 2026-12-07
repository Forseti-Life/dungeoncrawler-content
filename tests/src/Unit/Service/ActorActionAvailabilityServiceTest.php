<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ActorActionAvailabilityService;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\SpellCatalogService;
use Drupal\dungeoncrawler_content\Service\MindControlSubsystemService;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\ActorActionAvailabilityService
 *
 * @group dungeoncrawler_content
 * @group service
 */
class ActorActionAvailabilityServiceTest extends UnitTestCase {

  public function testCommandExposesOnlyHarnessPrimitiveAndForcedParameters(): void {
    $mind = $this->createMock(MindControlSubsystemService::class);
    $mind->method('activeDirective')->with('target')->willReturn([
      'definition_id' => 'spell-command',
      'command' => 'approach',
      'allowed_actions' => ['stride'],
      'required_actions' => 1,
      'remaining_actions' => 1,
      'forced_parameters' => [
        'movement_relation' => 'toward_source',
        'movement_target_ref' => 'caster',
      ],
      'blocks_delay' => TRUE,
      'blocks_reactions' => TRUE,
    ]);
    $service = new ActorActionAvailabilityService(
      NULL,
      NULL,
      $mind
    );

    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'target',
        'actions_remaining' => 3,
        'reaction_available' => TRUE,
      ],
    ], [], 'target');

    $this->assertSame(
      ['stride'],
      $availability['available_actions']
    );
    $stride = array_values(array_filter(
      $availability['action_contract']['actions'],
      static fn(array $action): bool =>
        ($action['id'] ?? '') === 'stride'
    ))[0];
    $this->assertSame(
      'toward_source',
      $stride['forced_parameters']['movement_relation']
    );
    $this->assertTrue($stride['available']);
  }

  public function testCommandablePrimitivesAreInCanonicalHarnessContract(): void {
    $service = new ActorActionAvailabilityService();
    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'actor',
        'actions_remaining' => 1,
      ],
    ], [], 'actor');

    foreach (['release', 'stand', 'drop_prone', 'hold_position'] as $id) {
      $this->assertContains($id, $availability['available_actions']);
      $this->assertNotNull(
        array_values(array_filter(
          $availability['action_contract']['actions'],
          static fn(array $action): bool =>
            ($action['id'] ?? '') === $id
        ))[0] ?? NULL
      );
    }
  }

  public function testDiabolicEdictExposesAcceptAndRefuseHarnessChoices(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-diabolic-edict-decision',
      'value_payload' => [
        'kind' => 'actor_decision_request',
        'task' => 'Secure the northern gate.',
        'reward' => 'A favor from the caster.',
      ],
    ]]);
    $effects = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $service = new ActorActionAvailabilityService(
      NULL,
      $effects
    );

    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'target',
        'actions_remaining' => 3,
      ],
    ], [], 'target');

    $this->assertContains(
      'actor_decision_accept',
      $availability['available_actions']
    );
    $this->assertContains(
      'actor_decision_refuse',
      $availability['available_actions']
    );
  }

  public function testFaerieDustRemovesReactionFromHarnessAvailability(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'value_payload' => [
        'kind' => 'action_restriction',
        'blocks_reactions' => TRUE,
      ],
    ]]);
    $effects = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $service = new ActorActionAvailabilityService(NULL, $effects);

    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'target',
        'actions_remaining' => 2,
        'reaction_available' => TRUE,
      ],
      'reaction_window' => [
        'status' => 'open',
        'window_id' => 'window',
        'actors' => [
          'target' => [
            'status' => 'pending',
            'options' => [['id' => 'shield_block']],
          ],
        ],
      ],
    ], [], 'target');

    $this->assertNotContains(
      'reaction',
      $availability['available_actions']
    );
    $this->assertNotNull($availability['availability_envelope']);
  }

  public function testSustainedSpellAddsSustainActionForActiveCaster(): void {
    $service = new ActorActionAvailabilityService();
    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 2,
      ],
      'spells' => [
        'sustained' => [
          'pc-1' => [
            'mage_hand' => [
              'cast_rank' => 3,
              'target_set' => [[
                'scope' => 'item',
                'id' => 'item-1',
              ]],
            ],
          ],
        ],
      ],
    ], [], 'pc-1');

    $this->assertContains(
      'sustain_spell',
      $availability['available_actions']
    );
    $this->assertContains(
      'dismiss_spell',
      $availability['available_actions']
    );
  }

  public function testDismissibleSpellDoesNotAddSustainAction(): void {
    $service = new ActorActionAvailabilityService();
    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 2,
      ],
      'spells' => [
        'sustained' => [
          'pc-1' => [
            'bullhorn' => [
              'cast_rank' => 1,
              'sustain_required' => FALSE,
              'expires_at' => time() + 600,
            ],
          ],
        ],
      ],
    ], [], 'pc-1');

    $this->assertNotContains(
      'sustain_spell',
      $availability['available_actions']
    );
    $this->assertContains(
      'dismiss_spell',
      $availability['available_actions']
    );
  }

  public function testSelfAppliedDismissibleConditionAddsDismissSpell(): void {
    $service = new ActorActionAvailabilityService();
    $availability = $service->resolveEncounterAvailability(
      [
        'turn' => [
          'entity' => 'vex',
          'actions_remaining' => 0,
        ],
      ],
      [
        'entities' => [[
          'entity_instance_id' => 'vex',
          'state' => [
            'conditions' => [[
              'id' => 'vex-invisibility',
              'name' => 'Invisible',
              'condition_type' => 'invisible',
              'source_spell_id' => 'invisibility',
              'source_actor_id' => 'vex',
              'self_applied' => TRUE,
              'dismissible' => TRUE,
            ]],
          ],
        ]],
      ],
      'vex'
    );

    $this->assertContains(
      'dismiss_spell',
      $availability['available_actions']
    );
  }

  public function testBaneRepeatAreaActionStartsOnFollowingTurn(): void {
    $service = new ActorActionAvailabilityService();
    $state = [
      'round' => 2,
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 2,
      ],
      'spells' => [
        'sustained' => [
          'pc-1' => [
            'bane' => [
              'start_round' => 1,
              'sustain_required' => FALSE,
              'dismissible' => FALSE,
              'repeat_action' => [
                'action' => 'expand_aoe',
                'radius_increment_ft' => 5,
              ],
              'expires_at' => time() + 60,
            ],
          ],
        ],
      ],
    ];

    $available = $service->resolveEncounterAvailability(
      $state,
      [],
      'pc-1'
    )['available_actions'];
    $this->assertContains('repeat_aoe_action', $available);
    $this->assertNotContains('sustain_spell', $available);
    $this->assertNotContains('dismiss_spell', $available);

    $state['round'] = 1;
    $same_round = $service->resolveEncounterAvailability(
      $state,
      [],
      'pc-1'
    )['available_actions'];
    $this->assertNotContains('repeat_aoe_action', $same_round);
  }

  public function testAllegroRestrictedPoolKeepsStepAndStrideAvailable(): void {
    $service = new ActorActionAvailabilityService();
    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 0,
        'restricted_action_pools' => [[
          'source_id' => 'spell-allegro',
          'allowed_scopes' => ['strike', 'stride', 'step'],
          'remaining' => 1,
        ]],
      ],
    ], [], 'pc-1');

    $this->assertContains('strike', $availability['available_actions']);
    $this->assertContains('stride', $availability['available_actions']);
    $this->assertContains('step', $availability['available_actions']);
  }

  public function testAgileFeetActivePoolAppearsImmediatelyAtZeroActions(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturnCallback(
      static function (string $scope, string $actor): array {
        if ($scope !== 'participant' || $actor !== 'pc-1') {
          return [];
        }
        return [[
          'id' => 91,
          'instance_id' => 91,
          'definition_id' => 'spell-agile-feet-movement',
          'value_payload' => [
            'kind' => 'restricted_action_pool',
            'allowed_scopes' => ['stride', 'step'],
            'remaining' => 1,
            'expires' => 'end_of_turn',
          ],
        ]];
      }
    );
    $effects = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $service = new ActorActionAvailabilityService(NULL, $effects);
    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 0,
        'restricted_action_pools' => [],
      ],
    ], [], 'pc-1');

    $this->assertContains('stride', $availability['available_actions']);
    $this->assertContains('step', $availability['available_actions']);
    $this->assertSame(
      'active-effect:spell-agile-feet-movement:91',
      $availability['availability_envelope']
        ['restricted_action_pools'][0]['source_id']
    );
  }

  public function testHealCastVariantsBecomeDistinctActionOptions(): void {
    $catalog = $this->createMock(SpellCatalogService::class);
    $catalog->method('getSpell')->willReturn([
      'id' => 'heal',
      'name' => 'Heal',
      'rank' => 1,
      'cast_variants' => [[
        'id' => 'touch',
        'label' => 'Heal (1 action — touch)',
        'action_cost' => 1,
        'targeting' => 'ally',
        'range_ft' => 0,
      ], [
        'id' => 'ranged',
        'label' => 'Heal (2 actions — 30 feet)',
        'action_cost' => 2,
        'targeting' => 'ally',
        'range_ft' => 30,
      ], [
        'id' => 'emanation',
        'label' => 'Heal (3 actions — 30-foot emanation)',
        'action_cost' => 3,
        'targeting' => 'self_area',
      ]],
    ]);
    $service = new ActorActionAvailabilityService($catalog);
    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 3,
      ],
    ], [
      'entities' => [[
        'entity_instance_id' => 'pc-1',
        'state' => [
          'spells' => [
            'first_level' => [[
              'id' => 'heal',
              'spell_level' => 1,
            ]],
          ],
        ],
      ]],
    ], 'pc-1');

    $options = $availability['action_contract']
      ['action_option_families']['cast_spell']['options'];
    $this->assertCount(3, $options);
    $costs = array_column($options, 'action_cost');
    sort($costs);
    $this->assertSame([1, 2, 3], $costs);
    foreach ($options as $option) {
      $this->assertSame('heal', $option['metadata']['spell_id']);
    }
  }

  public function testSpellOptionsIncludeCanonicalRuntimeDamageTypes(): void {
    $catalog = $this->createMock(SpellCatalogService::class);
    $catalog->method('getSpell')->willReturn([
      'id' => 'telekinetic-projectile',
      'name' => 'Telekinetic Projectile',
      'damage' => [[
        'formula' => '1d6',
        'type' => 'selected',
        'allowed_types' => [
          'bludgeoning',
          'piercing',
          'slashing',
        ],
      ]],
      'targets' => '1 creature',
    ]);
    $service = new ActorActionAvailabilityService($catalog);
    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 3,
      ],
    ], [
      'entities' => [[
        'entity_instance_id' => 'pc-1',
        'state' => [
          'spells' => [
            'cantrips' => [[
              'id' => 'telekinetic-projectile',
              'name' => 'Telekinetic Projectile',
            ]],
          ],
        ],
      ]],
    ], 'pc-1');

    $option = $availability['action_contract']['action_option_families']
      ['cast_spell']['options'][0];
    $this->assertSame(
      ['bludgeoning', 'piercing', 'slashing'],
      $option['metadata']['damage'][0]['allowed_types']
    );
  }

  public function testCantripTargetPolicyMaterializesEffectiveRankOverride(): void {
    $catalog = $this->createMock(SpellCatalogService::class);
    $catalog->method('getSpell')->willReturn([
      'id' => 'discern-secrets',
      'name' => 'Discern Secrets',
      'rank' => 0,
      'is_cantrip' => TRUE,
      'target_selection_policy' => [
        'mode' => 'all',
        'minimum' => 1,
        'maximum' => 1,
        'rank_overrides' => [[
          'minimum_rank' => 5,
          'maximum' => 2,
        ]],
      ],
    ]);
    $service = new ActorActionAvailabilityService($catalog);
    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 3,
      ],
    ], [
      'entities' => [[
        'entity_instance_id' => 'pc-1',
        'state' => [
          'basicInfo' => ['level' => 9],
          'spells' => [
            'cantrips' => [[
              'id' => 'discern-secrets',
              'name' => 'Discern Secrets',
            ]],
          ],
        ],
      ]],
    ], 'pc-1');

    $metadata = $availability['action_contract']['action_option_families']
      ['cast_spell']['options'][0]['metadata'];
    $this->assertSame(5, $metadata['effective_rank']);
    $this->assertSame(2, $metadata['max_targets']);
  }

  public function testReadAuraRankSixAllowsUnlimitedManualTargets(): void {
    $catalog = $this->createMock(SpellCatalogService::class);
    $catalog->method('getSpell')->willReturn([
      'id' => 'read-aura',
      'name' => 'Read Aura',
      'rank' => 0,
      'is_cantrip' => TRUE,
      'target_selection_policy' => [
        'minimum' => 1,
        'maximum' => 1,
        'completion_policy' => 'manual',
        'rank_overrides' => [[
          'minimum_rank' => 6,
          'unlimited' => TRUE,
          'completion_policy' => 'manual',
        ]],
      ],
    ]);
    $service = new ActorActionAvailabilityService($catalog);
    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 3,
      ],
    ], [
      'entities' => [[
        'entity_instance_id' => 'pc-1',
        'state' => [
          'basicInfo' => ['level' => 11],
          'spells' => [
            'cantrips' => [['id' => 'read-aura']],
          ],
        ],
      ]],
    ], 'pc-1');

    $metadata = $availability['action_contract']['action_option_families']
      ['cast_spell']['options'][0]['metadata'];
    $this->assertSame(6, $metadata['effective_rank']);
    $this->assertTrue($metadata['target_unlimited']);
    $this->assertSame('manual', $metadata['completion_policy']);
    $this->assertArrayNotHasKey('max_targets', $metadata);
  }

  public function testGhostSoundCantripUsesRankAwareRange(): void {
    $catalog = $this->createMock(SpellCatalogService::class);
    $catalog->method('getSpell')->willReturn([
      'id' => 'ghost_sound',
      'name' => 'Ghost Sound',
      'rank' => 0,
      'is_cantrip' => TRUE,
      'range_ft' => 30,
      'range_ft_rank_overrides' => [[
        'minimum_rank' => 3,
        'range_ft' => 60,
      ], [
        'minimum_rank' => 5,
        'range_ft' => 120,
      ]],
    ]);
    $service = new ActorActionAvailabilityService($catalog);
    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 3,
      ],
    ], [
      'entities' => [[
        'entity_instance_id' => 'pc-1',
        'state' => [
          'basicInfo' => ['level' => 9],
          'spells' => [
            'cantrips' => [['id' => 'ghost_sound']],
          ],
        ],
      ]],
    ], 'pc-1');

    $metadata = $availability['action_contract']['action_option_families']
      ['cast_spell']['options'][0]['metadata'];
    $this->assertSame(5, $metadata['effective_rank']);
    $this->assertSame(120, $metadata['range_ft']);
  }

  public function testObservedEnthusiasmOfferMakesCatchActionAvailable(): void {
    $lifecycle = $this->createMock(
      \Drupal\dungeoncrawler_content\Service\EffectLifecycleService::class
    );
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 55,
      'definition_id' => 'spell-infectious-enthusiasm-offer',
      'value_payload' => [
        'kind' => 'observed_effect_offer',
      ],
    ]]);
    $modifier = new \Drupal\dungeoncrawler_content\Service\CombatEffectModifierService(
      $lifecycle,
      new \Drupal\dungeoncrawler_content\Service\EffectRollModifierService(
        new \Drupal\dungeoncrawler_content\Service\NumberGenerationService(),
        new \Drupal\dungeoncrawler_content\Service\CombatCalculator()
      )
    );
    $service = new ActorActionAvailabilityService(NULL, $modifier);

    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'ally',
        'actions_remaining' => 1,
      ],
    ], [], 'ally');

    $this->assertContains(
      'share_infectious_enthusiasm',
      $availability['available_actions']
    );
  }

  public function testOffTurnActorReceivesReactionFromOpenWindow(): void {
    $service = new ActorActionAvailabilityService();
    $state = [
      'turn' => [
        'entity' => 'attacker',
        'actions_remaining' => 3,
        'reaction_available' => FALSE,
      ],
      'reaction_window' => [
        'status' => 'open',
        'window_id' => 'window-reaction',
        'trigger' => ['type' => 'move'],
        'actors' => [
          'defender' => [
            'status' => 'pending',
            'options' => [['id' => 'attack-of-opportunity', 'label' => 'Attack of Opportunity']],
          ],
        ],
      ],
    ];

    $availability = $service->resolveEncounterAvailability($state, [], 'defender');

    $this->assertContains('reaction', $availability['available_actions']);
    $this->assertSame(
      'attack-of-opportunity',
      $availability['availability_envelope']['reaction_window']['reaction_options'][0]['id']
    );
    $this->assertSame(
      'window-reaction',
      $availability['action_contract']['action_option_families']['reaction']['context']['window_id']
    );
  }

  public function testRestrictedStrikePoolKeepsOnlyStrikeAvailableAfterOrdinaryActions(): void {
    $service = new ActorActionAvailabilityService();
    $availability = $service->resolveEncounterAvailability([
      'turn' => [
        'entity' => 'fighter',
        'actions_remaining' => 0,
        'reaction_available' => FALSE,
        'restricted_action_pools' => [[
          'source_id' => 'weapon-supremacy',
          'allowed_scope' => 'strike',
          'remaining' => 1,
        ]],
      ],
    ], [], 'fighter');

    $this->assertContains('strike', $availability['available_actions']);
    $this->assertNotContains('cast_spell', $availability['available_actions']);
    $this->assertSame(
      1,
      $availability['availability_envelope']['restricted_action_pools'][0]['remaining']
    );
  }

  /**
   * @covers ::resolveEncounterAvailability
   */
  public function testResolveEncounterAvailabilityAddsHighOptionFamilyActions(): void {
    $service = new ActorActionAvailabilityService();

    $game_state = [
      'encounter_id' => 77,
      'encounter_context' => ['room_id' => 'room-a'],
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 3,
        'reaction_available' => FALSE,
      ],
    ];
    $dungeon_data = [
      'active_room_id' => 'room-a',
      'entities' => [
        [
          'entity_instance_id' => 'pc-1',
          'state' => [
            'spells' => [
              'prepared' => [
                ['id' => 'magic_missile', 'name' => 'Magic Missile', 'action_cost' => 2],
              ],
            ],
            'skills' => [
              'medicine' => ['modifier' => 7, 'proficiency' => 'trained'],
            ],
            'feats' => [
              ['id' => 'power_attack', 'name' => 'Power Attack'],
            ],
            'inventory' => [
              'items' => [
                ['item_id' => 'healing-potion', 'name' => 'Healing Potion', 'item_type' => 'consumable'],
                ['item_id' => 'wand-of-shield', 'name' => 'Wand of Shield', 'activatable' => TRUE],
              ],
            ],
          ],
        ],
      ],
      'rooms' => [
        [
          'room_id' => 'room-a',
          'hazards' => [
            ['id' => 'needle_trap', 'name' => 'Needle Trap', 'is_discovered' => TRUE],
          ],
        ],
      ],
    ];

    $availability = $service->resolveEncounterAvailability($game_state, $dungeon_data, 'pc-1');

    $this->assertContains('cast_spell', $availability['available_actions']);
    $this->assertContains('skill', $availability['available_actions']);
    $this->assertContains('feat', $availability['available_actions']);
    $this->assertContains('consume_item', $availability['available_actions']);
    $this->assertContains('activate_item', $availability['available_actions']);
    $this->assertContains('trigger_hazard', $availability['available_actions']);

    $families = $availability['action_contract']['action_option_families'] ?? [];
    $this->assertSame(1, $families['cast_spell']['option_count'] ?? NULL);
    $this->assertSame(1, $families['skill']['option_count'] ?? NULL);
    $this->assertSame(1, $families['feat']['option_count'] ?? NULL);
    $this->assertSame(1, $families['consume_item']['option_count'] ?? NULL);
    $this->assertSame(1, $families['activate_item']['option_count'] ?? NULL);
    $this->assertSame(1, $families['trigger_hazard']['option_count'] ?? NULL);
  }

  /**
   * @covers ::resolveEncounterAvailability
   */
  public function testResolveEncounterAvailabilityKeepsHighOptionActionsOutOfTurn(): void {
    $service = new ActorActionAvailabilityService();

    $game_state = [
      'encounter_id' => 88,
      'encounter_context' => ['room_id' => 'room-b'],
      'turn' => [
        'entity' => 'pc-active',
        'actions_remaining' => 3,
        'reaction_available' => FALSE,
      ],
    ];
    $dungeon_data = [
      'active_room_id' => 'room-b',
      'entities' => [
        [
          'entity_instance_id' => 'pc-other',
          'state' => [
            'spells' => ['prepared' => [['id' => 'shield']]],
            'skills' => ['arcana' => ['modifier' => 5, 'proficiency' => 'trained']],
            'feats' => [['id' => 'intimidating-glare']],
            'inventory' => ['items' => [['item_id' => 'elixir-of-life', 'item_type' => 'consumable']]],
          ],
        ],
      ],
      'rooms' => [
        [
          'room_id' => 'room-b',
          'hazards' => [
            ['id' => 'fire_rune', 'is_discovered' => TRUE],
          ],
        ],
      ],
    ];

    $availability = $service->resolveEncounterAvailability($game_state, $dungeon_data, 'pc-other');

    $this->assertNotContains('cast_spell', $availability['available_actions']);
    $this->assertNotContains('skill', $availability['available_actions']);
    $this->assertNotContains('feat', $availability['available_actions']);
    $this->assertNotContains('consume_item', $availability['available_actions']);
    $this->assertNotContains('trigger_hazard', $availability['available_actions']);

    $families = $availability['action_contract']['action_option_families'] ?? [];
    $this->assertFalse((bool) ($families['cast_spell']['is_action_currently_legal'] ?? TRUE));
    $this->assertFalse((bool) ($families['skill']['is_action_currently_legal'] ?? TRUE));
    $this->assertFalse((bool) ($families['feat']['is_action_currently_legal'] ?? TRUE));
    $this->assertFalse((bool) ($families['consume_item']['is_action_currently_legal'] ?? TRUE));
    $this->assertFalse((bool) ($families['trigger_hazard']['is_action_currently_legal'] ?? TRUE));
  }

  /**
   * @covers ::resolveEncounterAvailability
   */
  public function testResolveEncounterAvailabilityKeepsMapKeyAsOptionIdWhenMissingInlineId(): void {
    $service = new ActorActionAvailabilityService();

    $game_state = [
      'encounter_id' => 99,
      'turn' => [
        'entity' => 'pc-7',
        'actions_remaining' => 3,
        'reaction_available' => FALSE,
      ],
    ];
    $dungeon_data = [
      'entities' => [
        [
          'entity_instance_id' => 'pc-7',
          'state' => [
            'spellbook' => [
              'spells' => [
                'acid-splash' => ['name' => 'Acid Splash'],
              ],
            ],
          ],
        ],
      ],
    ];

    $availability = $service->resolveEncounterAvailability($game_state, $dungeon_data, 'pc-7');
    $families = $availability['action_contract']['action_option_families'] ?? [];
    $spell_options = $families['cast_spell']['options'] ?? [];

    $this->assertSame('acid-splash', $spell_options[0]['id'] ?? NULL);
    $this->assertSame('Acid Splash', $spell_options[0]['label'] ?? NULL);
  }

  /**
   * @covers ::resolveEncounterAvailability
   */
  public function testResolveEncounterAvailabilityResolvesActorFromEntityRefContentId(): void {
    $service = new ActorActionAvailabilityService();

    $game_state = [
      'encounter_id' => 101,
      'turn' => [
        'entity' => 'pc-content-5',
        'actions_remaining' => 3,
        'reaction_available' => FALSE,
      ],
    ];
    $dungeon_data = [
      'entities' => [
        [
          'entity_instance_id' => 'runtime-actor-1',
          'entity_ref' => ['content_id' => 'pc-content-5'],
          'state' => [
            'spells' => [
              'known' => [
                ['id' => 'ray-of-frost', 'name' => 'Ray of Frost', 'action_cost' => 2],
              ],
            ],
          ],
        ],
      ],
    ];

    $availability = $service->resolveEncounterAvailability($game_state, $dungeon_data, 'pc-content-5');
    $families = $availability['action_contract']['action_option_families'] ?? [];

    $this->assertSame(1, $families['cast_spell']['option_count'] ?? NULL);
    $this->assertContains('cast_spell', $availability['available_actions']);
  }

  /**
   * @covers ::resolveEncounterAvailability
   */
  public function testResolveEncounterAvailabilityHumanizesFallbackOptionLabels(): void {
    $service = new ActorActionAvailabilityService();

    $game_state = [
      'encounter_id' => 104,
      'turn' => [
        'entity' => 'pc-9',
        'actions_remaining' => 3,
        'reaction_available' => FALSE,
      ],
    ];
    $dungeon_data = [
      'entities' => [
        [
          'entity_instance_id' => 'pc-9',
          'state' => [
            'spellbook' => [
              'spells' => [
                'arcane-cascade' => [],
              ],
            ],
          ],
        ],
      ],
    ];

    $availability = $service->resolveEncounterAvailability($game_state, $dungeon_data, 'pc-9');
    $families = $availability['action_contract']['action_option_families'] ?? [];
    $spell_options = $families['cast_spell']['options'] ?? [];

    $this->assertSame('arcane-cascade', $spell_options[0]['id'] ?? NULL);
    $this->assertSame('Arcane Cascade', $spell_options[0]['label'] ?? NULL);
  }

  /**
   * @covers ::resolveEncounterAvailability
   */
  public function testResolveEncounterAvailabilitySupportsRankedSpellListShape(): void {
    $service = new ActorActionAvailabilityService();

    $game_state = [
      'encounter_id' => 105,
      'turn' => [
        'entity' => 'pc-12',
        'actions_remaining' => 3,
        'reaction_available' => FALSE,
      ],
    ];
    $dungeon_data = [
      'entities' => [
        [
          'entity_instance_id' => 'pc-12',
          'state' => [
            'spells' => [
              'cantrips' => ['shield'],
              'first_level' => ['magic-missile'],
            ],
          ],
        ],
      ],
    ];

    $availability = $service->resolveEncounterAvailability($game_state, $dungeon_data, 'pc-12');
    $families = $availability['action_contract']['action_option_families'] ?? [];
    $spell_options = $families['cast_spell']['options'] ?? [];

    $this->assertSame(2, $families['cast_spell']['option_count'] ?? NULL);
    $this->assertSame(['magic-missile', 'shield'], array_column($spell_options, 'id'));
  }

  /**
   * @covers ::resolveEncounterAvailability
   */
  public function testResolveEncounterAvailabilityPreservesKeyedHazardIds(): void {
    $service = new ActorActionAvailabilityService();

    $game_state = [
      'encounter_id' => 103,
      'encounter_context' => ['room_id' => 'room-z'],
      'turn' => [
        'entity' => 'pc-3',
        'actions_remaining' => 3,
        'reaction_available' => FALSE,
      ],
    ];
    $dungeon_data = [
      'active_room_id' => 'room-z',
      'entities' => [
        ['entity_instance_id' => 'pc-3', 'state' => []],
      ],
      'rooms' => [
        [
          'room_id' => 'room-z',
          'hazards' => [
            'falling-net' => ['name' => 'Falling Net', 'is_discovered' => TRUE],
          ],
        ],
      ],
    ];

    $availability = $service->resolveEncounterAvailability($game_state, $dungeon_data, 'pc-3');
    $families = $availability['action_contract']['action_option_families'] ?? [];
    $hazard_options = $families['trigger_hazard']['options'] ?? [];

    $this->assertSame('falling-net', $hazard_options[0]['id'] ?? NULL);
    $this->assertContains('trigger_hazard', $availability['available_actions']);
  }

  /**
   * @covers ::buildActionContractFromAvailableActions
   */
  public function testBuildActionContractFiltersUnknownFamiliesAndNormalizesOptions(): void {
    $service = new ActorActionAvailabilityService();
    $contract = $service->buildActionContractFromAvailableActions(
      ['cast_spell'],
      'pc-1',
      'pc-1',
      [
        'unknown_family_action' => [
          'family' => 'unknown',
          'options' => [['id' => 'x']],
        ],
        'cast_spell' => [
          'family' => 'spells',
          'options' => [
            ['id' => 'ray-of-frost', 'label' => 'Ray of Frost'],
            ['id' => 'acid-splash', 'label' => 'Acid Splash'],
            ['id' => 'ray-of-frost', 'label' => 'Duplicate Ray of Frost'],
          ],
        ],
      ]
    );

    $families = $contract['action_option_families'] ?? [];
    $this->assertArrayHasKey('cast_spell', $families);
    $this->assertArrayNotHasKey('unknown_family_action', $families);
    $this->assertSame(['acid-splash', 'ray-of-frost'], array_column($families['cast_spell']['options'] ?? [], 'id'));
    $this->assertSame(2, $families['cast_spell']['option_count'] ?? NULL);
  }

  /**
   * @covers ::resolveEncounterAvailability
   */
  public function testResolveEncounterAvailabilityInfersHostileSpellTargetingWhenCreatureTargeted(): void {
    $service = new ActorActionAvailabilityService();

    $availability = $service->resolveEncounterAvailability([
      'encounter_id' => 501,
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 3,
        'reaction_available' => FALSE,
      ],
    ], [
      'entities' => [
        [
          'entity_instance_id' => 'pc-1',
          'state' => [
            'spells' => [
              'prepared' => [
                ['id' => 'ray-of-frost', 'name' => 'Ray of Frost', 'target' => '1 creature'],
              ],
            ],
          ],
        ],
      ],
    ], 'pc-1');

    $families = $availability['action_contract']['action_option_families'] ?? [];
    $spells = $families['cast_spell']['options'] ?? [];
    $this->assertSame('hostile_entity', $spells[0]['targeting'] ?? NULL);
  }

  /**
   * @covers ::resolveEncounterAvailability
   */
  public function testResolveEncounterAvailabilityInfersSelfSpellTargeting(): void {
    $service = new ActorActionAvailabilityService();

    $availability = $service->resolveEncounterAvailability([
      'encounter_id' => 502,
      'turn' => [
        'entity' => 'pc-1',
        'actions_remaining' => 3,
        'reaction_available' => FALSE,
      ],
    ], [
      'entities' => [
        [
          'entity_instance_id' => 'pc-1',
          'state' => [
            'spells' => [
              'prepared' => [
                ['id' => 'shield', 'name' => 'Shield', 'target' => 'Self'],
              ],
            ],
          ],
        ],
      ],
    ], 'pc-1');

    $families = $availability['action_contract']['action_option_families'] ?? [];
    $spells = $families['cast_spell']['options'] ?? [];
    $this->assertSame('self', $spells[0]['targeting'] ?? NULL);
  }

}
