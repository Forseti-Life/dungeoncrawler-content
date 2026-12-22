<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\SensoryPerceptionService;
use Drupal\Tests\UnitTestCase;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;

/**
 * @group dungeoncrawler_content
 * @group sensory_perception
 */
class SensoryPerceptionServiceTest extends UnitTestCase {

  public function testRoomChatScopeUsesImmutableSpeechAudienceAndVisibility(): void {
    $service = new SensoryPerceptionService();
    $room = $this->sensoryChatRoom();
    $speaker = $this->sensoryChatActor('pc-1', 42, 0);
    $near = $this->sensoryChatActor('npc-near', 0, 1);
    $far = $this->sensoryChatActor('npc-far', 0, 3);
    $hidden = $this->sensoryChatActor('npc-hidden', 0, 1);
    $hidden['state']['hidden'] = TRUE;
    $entities = [$speaker, $near, $far, $hidden];

    $scope = $service->captureRoomChatScope(
      'pc-1',
      $speaker,
      $room,
      $entities,
      ['speech_volume' => 'relaxed']
    );

    $this->assertSame(
      ['npc-hidden', 'npc-near', 'pc-1'],
      $this->sortedStrings($scope['audience_actor_ids'])
    );
    $this->assertSame(
      ['npc-far', 'npc-near', 'pc-1'],
      $this->sortedStrings($scope['visible_actor_ids'])
    );
    $message = ['sensory_scope' => $scope];
    $this->assertTrue($service->canReadRoomChat($message, 'npc-near'));
    $this->assertFalse($service->canReadRoomChat($message, 'npc-far'));
    $this->assertTrue($service->canReadRoomChat($message, '', 42));
  }

  public function testWhisperTargetBeyondSensoryRangeIsRejected(): void {
    $service = new SensoryPerceptionService();
    $speaker = $this->sensoryChatActor('pc-1', 42, 0);
    $far = $this->sensoryChatActor('npc-far', 0, 3);

    $this->expectException(\OutOfBoundsException::class);
    $service->captureRoomChatScope(
      'pc-1',
      $speaker,
      $this->sensoryChatRoom(),
      [$speaker, $far],
      [
        'speech_volume' => 'whisper',
        'delivery' => 'direct',
        'direct_actor_refs' => ['npc-far'],
        'requires_direct_sensory' => TRUE,
      ]
    );
  }

  public function testDeafenedActorDoesNotEnterSpeechAudience(): void {
    $service = new SensoryPerceptionService();
    $speaker = $this->sensoryChatActor('pc-1', 42, 0);
    $listener = $this->sensoryChatActor('npc-near', 0, 1);
    $listener['deafened'] = TRUE;

    $scope = $service->captureRoomChatScope(
      'pc-1',
      $speaker,
      $this->sensoryChatRoom(),
      [$speaker, $listener]
    );

    $this->assertNotContains(
      'npc-near',
      $scope['audience_actor_ids']
    );
  }

  public function testPhysicalChatAudienceIsNotLimitedByRoomLabel(): void {
    $service = new SensoryPerceptionService();
    $speaker = $this->sensoryChatActor('pc-1', 42, 0);
    $listener = $this->sensoryChatActor('npc-near', 0, 1);
    $listener['placement']['room_id'] = 'another-authoring-room';

    $scope = $service->captureRoomChatScope(
      'pc-1',
      $speaker,
      $this->sensoryChatRoom(),
      [$speaker, $listener],
    );

    $this->assertContains('npc-near', $scope['audience_actor_ids']);
    $this->assertSame('room-1', $scope['location_scope_id']);
    $this->assertArrayNotHasKey('room_id', $scope);
  }

  public function testRoomChatWithoutStoredScopeHardFails(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('room_chat_sensory_scope_missing');
    (new SensoryPerceptionService())->canReadRoomChat(
      ['message' => 'legacy room text'],
      'pc-1',
      42
    );
  }

  public function testActorDefaultsAndZonesUseFiveFootHexIncrements(): void {
    $service = new SensoryPerceptionService();
    $profile = $service->normalizeActorProfile([]);

    $this->assertSame(
      [
        'whisper' => 5,
        'relaxed' => 10,
        'projected' => 25,
      ],
      $profile['speaking_ranges_ft']
    );
    $this->assertSame(
      ['min_ft' => 5, 'max_ft' => 5],
      $profile['interaction_zones']['personal']
    );
    $this->assertSame(5, $profile['touch']['range_ft']);
    $this->assertSame(0, $profile['magic']['range_ft']);
    $this->assertSame(
      15,
      $profile['emissions']['movement_sound_radius_ft']
    );
    $this->assertSame(
      5,
      $profile['emissions']['body_scent_radius_ft']
    );
  }

  private function sensoryChatRoom(): array {
    return [
      'room_id' => 'room-1',
      'hexes' => [
        ['q' => 0, 'r' => 0],
        ['q' => 1, 'r' => 0],
        ['q' => 2, 'r' => 0],
        ['q' => 3, 'r' => 0],
      ],
      'obstacles' => [],
    ];
  }

  private function sensoryChatActor(
    string $ref,
    int $character_id,
    int $q
  ): array {
    $actor = [
      'entity_instance_id' => $ref,
      'entity_type' => 'npc',
      'placement' => [
        'room_id' => 'room-1',
        'hex' => ['q' => $q, 'r' => 0],
      ],
      'state' => ['metadata' => []],
    ];
    if ($character_id > 0) {
      $actor['entity_type'] = 'pc';
      $actor['state']['metadata']['character_id'] = $character_id;
    }
    return $actor;
  }

  private function sortedStrings(array $values): array {
    $values = array_values(array_map('strval', $values));
    sort($values);
    return $values;
  }

  public function testHearingAndMovementSoundUseOverlappingFiveFootRadii(): void {
    $service = new SensoryPerceptionService();
    $observer = [
      'position_q' => 0,
      'position_r' => 0,
    ];
    $target = [
      'position_q' => 8,
      'position_r' => 0,
      'armor_category' => 'no_armor',
    ];

    $heard = $service->resolveCheckContext(
      $observer,
      $target,
      [
        'sense' => 'hearing',
        'sound_volume' => 'movement',
      ]
    );
    $target['position_q'] = 9;
    $too_far = $service->resolveCheckContext(
      $observer,
      $target,
      [
        'sense' => 'hearing',
        'sound_volume' => 'movement',
      ]
    );

    $this->assertSame(40, $heard['effective_range_ft']);
    $this->assertTrue($heard['available']);
    $this->assertSame(45, $too_far['distance_ft']);
    $this->assertFalse($too_far['available']);
  }

  public function testNegateAromaBlocksPassiveScentDetection(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->willReturn([[
        'definition_id' => 'spell-negate-aroma',
        'value_payload' => [
          'kind' => 'sensory_emission_suppression',
          'senses' => ['scent'],
          'suppresses_special_abilities' => TRUE,
        ],
      ]]);
    $effects = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $service = new SensoryPerceptionService($effects);
    $observer = [
      'entity_id' => 'tracker',
      'position_q' => 0,
      'position_r' => 0,
      'sensory' => [
        'scent' => [
          'precision' => 'precise',
          'range_ft' => 30,
          'special' => TRUE,
        ],
      ],
    ];
    $target = [
      'entity_id' => 'hidden',
      'position_q' => 1,
      'position_r' => 0,
    ];

    $result = $service->resolveCheckContext(
      $observer,
      $target,
      ['sense' => 'scent', 'actor_detection' => TRUE]
    );

    $this->assertFalse($result['available']);
    $this->assertSame('sense_blocked', $result['denial_reason']);
    $this->assertSame(0, $result['effective_range_ft']);
    $this->assertSame(
      'undetected',
      $service->resolveDetectionState(
        $observer,
        array_replace($target, [
          'invisible' => TRUE,
          'silenced' => TRUE,
        ]),
        []
      )
    );
  }

  public function testBullhornRangeRequiresExplicitUseAndIsQuantized(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 9,
      'definition_id' => 'spell-bullhorn-reach',
      'value_payload' => [
        'kind' => 'sensory_reach',
        'sense' => 'hearing',
        'max_ft' => 50,
        'requires_explicit_use' => TRUE,
      ],
    ]]);
    $number = $this->createMock(NumberGenerationService::class);
    $effects = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $service = new SensoryPerceptionService($effects);
    $actor = [
      'entity_instance_id' => 'caster',
      'sensory' => [
        'speaking_ranges_ft' => [
          'whisper' => 5,
          'relaxed' => 10,
          'projected' => 25,
        ],
      ],
    ];

    $normal = $service->resolveSpeaking(
      'caster',
      $actor,
      ['speech_volume' => 'projected']
    );
    $amplified = $service->resolveSpeaking(
      'caster',
      $actor,
      [
        'speech_volume' => 'projected',
        'utterance' => 'I am using Bullhorn to address the courtyard.',
      ]
    );

    $this->assertSame(25, $normal['effective_range_ft']);
    $this->assertTrue($normal['augmentation_active']);
    $this->assertFalse($normal['augmentation_used']);
    $this->assertSame(50, $amplified['effective_range_ft']);
    $this->assertTrue($amplified['augmentation_used']);
    $profile = $service->actorProfile('caster', $actor);
    $this->assertSame(
      50,
      $profile['active_augmentations'][0]['max_ft']
    );
    $this->assertTrue(
      $profile['active_augmentations'][0]['requires_explicit_use']
    );
  }

  public function testCheckProjectionUsesHexDistanceBarrierAndSenseRange(): void {
    $service = new SensoryPerceptionService();
    $observer = [
      'sensory' => [
        'vision' => ['precision' => 'precise'],
      ],
    ];
    $target = [
      'position_q' => 2,
      'position_r' => 0,
    ];
    $observer['position_q'] = 0;
    $observer['position_r'] = 0;

    $visible = $service->resolveCheckContext(
      $observer,
      $target,
      ['sense' => 'vision', 'light_level' => 'bright']
    );
    $blocked = $service->resolveCheckContext(
      $observer,
      $target,
      [
        'sense' => 'vision',
        'light_level' => 'bright',
        'barrier_between' => TRUE,
      ]
    );
    $heard = $service->resolveCheckContext(
      $observer,
      $target,
      [
        'sense' => 'hearing',
        'speech_volume' => 'relaxed',
      ]
    );

    $this->assertSame(10, $visible['distance_ft']);
    $this->assertSame('social', $visible['interaction_zone']);
    $this->assertTrue($visible['available']);
    $this->assertFalse($blocked['available']);
    $this->assertTrue($heard['available']);
  }

  public function testSearchProjectionIncludesOnlyPositionedActors(): void {
    $service = new SensoryPerceptionService();
    $projection = $service->projectRoom(
      'actor-1',
      [
        'entity_instance_id' => 'actor-1',
        'position_q' => 0,
        'position_r' => 0,
      ],
      [
        'entities' => [[
          'entity_instance_id' => 'actor-2',
          'name' => 'Listener',
          'position_q' => 1,
          'position_r' => 0,
        ], [
          'entity_instance_id' => 'unplaced',
          'name' => 'Unknown Location',
        ]],
      ],
      ['speech_volume' => 'relaxed']
    );

    $this->assertCount(1, $projection['targets']);
    $this->assertSame(5, $projection['targets'][0]['distance_ft']);
    $this->assertSame(
      'personal',
      $projection['targets'][0]['interaction_zone']
    );
    $this->assertTrue($projection['targets'][0]['audible']);
  }

  public function testMovementSoundCreatesDetectionAlertAtRadiusOverlap(): void {
    $service = new SensoryPerceptionService();
    $observer = [
      'position_q' => 0,
      'position_r' => 0,
    ];
    $target = [
      'position_q' => 8,
      'position_r' => 0,
      'is_invisible' => TRUE,
      'armor_category' => 'no_armor',
    ];

    $state = $service->resolveDetectionState(
      $observer,
      $target,
      [
        'distance_ft' => 40,
        'light_level' => 'dark',
        'same_surface' => TRUE,
      ]
    );
    $target['position_q'] = 9;
    $state_too_far = $service->resolveDetectionState(
      $observer,
      $target,
      [
        'distance_ft' => 45,
        'light_level' => 'dark',
        'same_surface' => TRUE,
      ]
    );

    $this->assertSame('hidden', $state);
    $this->assertSame('undetected', $state_too_far);
  }

  public function testMagicDetectionDefaultsToZeroAndUsesTemporaryPulseRange(): void {
    $service = new SensoryPerceptionService();
    $observer = [
      'position_q' => 0,
      'position_r' => 0,
    ];
    $target = [
      'position_q' => 6,
      'position_r' => 0,
      'is_magical' => TRUE,
    ];

    $permanent = $service->resolveCheckContext(
      $observer,
      $target,
      ['sense' => 'magic']
    );
    $pulse = $service->resolveCheckContext(
      $observer,
      $target,
      [
        'sense' => 'magic',
        'temporary_sense_range_ft' => 30,
      ]
    );

    $this->assertSame(0, $permanent['effective_range_ft']);
    $this->assertFalse($permanent['available']);
    $this->assertSame(30, $pulse['effective_range_ft']);
    $this->assertTrue($pulse['available']);
  }

  public function testSearchCanDisbelieveAuditoryIllusionWithinOverlapRange(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->willReturnCallback(
        static fn(string $scope, string $id): array =>
          $scope === 'hex' && $id === '4:0'
            ? [[
              'effect_instance_id' => 'illusion-1',
              'definition_id' => 'spell-ghost-sound',
              'value_payload' => [
                'kind' => 'sensory_illusion',
                'sense' => 'hearing',
                'sound_radius_ft' => 25,
                'sound_description' => 'a heavy door creaking',
                'disbelief_dc' => 16,
              ],
            ]]
            : []
      );
    $service = new SensoryPerceptionService(NULL, $lifecycle);
    $dungeon = [
      'rooms' => [[
        'room_id' => 'room-1',
        'hexes' => [[
          'q' => 4,
          'r' => 0,
        ]],
      ]],
    ];

    $results = $service->resolveIllusionDisbelief(
      [
        'entity_instance_id' => 'listener',
        'position_q' => 0,
        'position_r' => 0,
      ],
      $dungeon,
      17
    );

    $this->assertCount(1, $results);
    $this->assertSame(50, $results[0]['effective_range_ft']);
    $this->assertSame('believed', $results[0]['illusion_state_before']);
    $this->assertSame('disbelieved', $results[0]['illusion_state']);
    $this->assertTrue($results[0]['state_changed']);
    $this->assertTrue($results[0]['disbelieved']);
  }

  public function testSearchCanDisbelieveVisualTerrainIllusion(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->willReturn([[
        'effect_instance_id' => 'warped-1',
        'definition_id' => 'spell-warped-terrain',
        'value_payload' => [
          'kind' => 'terrain_illusion',
          'sense' => 'sight',
          'visual_description' => 'treacherous-looking ground',
          'disbelief_dc' => 18,
          'difficult_terrain' => TRUE,
        ],
      ]]);
    $service = new SensoryPerceptionService(NULL, $lifecycle);
    $dungeon = [
      'rooms' => [[
        'room_id' => 'room-1',
        'hexes' => [['q' => 1, 'r' => 0]],
      ]],
    ];

    $results = $service->resolveIllusionDisbelief(
      [
        'entity_instance_id' => 'listener',
        'position_q' => 0,
        'position_r' => 0,
        'vision' => ['range_ft' => 60],
      ],
      $dungeon,
      18
    );

    $this->assertCount(1, $results);
    $this->assertSame('sight', $results[0]['sense']);
    $this->assertTrue($results[0]['disbelieved']);
    $this->assertSame(
      'treacherous-looking ground',
      $results[0]['description']
    );
  }

  public function testSpeechRestrictionRequiresPerceptionBeyondTenFeet(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 54,
      'definition_id' => 'spell-forced-quiet',
      'value_payload' => [
        'kind' => 'speech_restriction',
        'range_without_check_ft' => 10,
        'perception_dc' => 24,
      ],
    ]]);
    $number = new NumberGenerationService();
    $modifier = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $service = new SensoryPerceptionService($modifier);
    $speaker = $this->sensoryChatActor('speaker', 42, 0);
    $listener = $this->sensoryChatActor('listener', 43, 3);

    $blocked = $service->resolveCheckContext(
      $listener,
      $speaker,
      [
        'sense' => 'hearing',
        'speaker_ref' => 'speaker',
        'speech_volume' => 'relaxed',
      ]
    );
    $heard = $service->resolveCheckContext(
      $listener,
      $speaker,
      [
        'sense' => 'hearing',
        'speaker_ref' => 'speaker',
        'speech_volume' => 'relaxed',
        'perception_total' => 24,
      ]
    );

    $this->assertFalse($blocked['available']);
    $this->assertSame('sense_blocked', $blocked['denial_reason']);
    $this->assertTrue($heard['available']);
  }

  public function testPerceptionTransitionsShareOneStateMachine(): void {
    $service = new SensoryPerceptionService();

    $detected = $service->resolvePerceptionTransition(
      'hidden_target',
      'undetected',
      'success'
    );
    $observed = $service->resolvePerceptionTransition(
      'hidden_target',
      'hidden',
      'critical_success'
    );
    $imprecise = $service->resolvePerceptionTransition(
      'hidden_target',
      'hidden',
      'critical_success',
      'imprecise'
    );
    $disbelieved = $service->resolvePerceptionTransition(
      'illusory_subject',
      'believed',
      'success'
    );
    $failed_disbelief = $service->resolvePerceptionTransition(
      'illusory_subject',
      'believed',
      'failure'
    );

    $this->assertSame('hidden', $detected['state']);
    $this->assertSame('observed', $observed['state']);
    $this->assertSame('hidden', $imprecise['state']);
    $this->assertSame('disbelieved', $disbelieved['state']);
    $this->assertSame('believed', $failed_disbelief['state']);
    $this->assertFalse($failed_disbelief['changed']);
  }

  public function testPreviouslyDisbelievedIllusionRemainsDestroyedForActor(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'effect_instance_id' => 'illusion-1',
      'definition_id' => 'spell-ghost-sound',
      'value_payload' => [
        'kind' => 'sensory_illusion',
        'sense' => 'hearing',
        'sound_radius_ft' => 25,
        'sound_description' => 'a heavy door creaking',
        'disbelief_dc' => 16,
      ],
    ]]);
    $service = new SensoryPerceptionService(NULL, $lifecycle);

    $results = $service->resolveIllusionDisbelief(
      [
        'entity_instance_id' => 'listener',
        'position_q' => 0,
        'position_r' => 0,
      ],
      [
        'game_state' => [
          'disbelieved_illusions' => [
            'listener' => ['illusion-1' => ['round' => 2]],
          ],
        ],
        'rooms' => [[
          'room_id' => 'room-1',
          'hexes' => [['q' => 0, 'r' => 0]],
        ]],
      ],
      1
    );

    $this->assertCount(1, $results);
    $this->assertSame('disbelieved', $results[0]['illusion_state_before']);
    $this->assertSame('disbelieved', $results[0]['illusion_state']);
    $this->assertFalse($results[0]['state_changed']);
  }


  public function testFenceDoesNotBlockSight(): void {
    $service = new SensoryPerceptionService();
    $hexes = [];
    for ($q = 0; $q <= 4; $q++) {
      $hexes[] = [
        'q' => $q,
        'r' => 0,
        'terrain_type' => $q === 2 ? 'fence' : 'forest',
      ];
    }
    $scope = $service->perceptionScope(
      [
        'entity_instance_id' => 'pc-1',
        'position' => ['q' => 0, 'r' => 0, 'h3_index' => 'h3-origin'],
      ],
      ['room_id' => 'room-1', 'hexes' => $hexes, 'obstacles' => []],
      25,
    );
    $this->assertContains('4:0', $scope['sight_hex_keys']);
  }

  public function testActorPerceptionAreaBlocksSightBehindWallButStillHears(): void {
    $service = new SensoryPerceptionService();
    $hexes = [];
    for ($q = 0; $q <= 4; $q++) {
      $hexes[] = [
        'q' => $q,
        'r' => 0,
        'terrain_type' => $q === 2 ? 'wall' : 'forest',
      ];
    }
    $room = [
      'room_id' => 'district-1',
      'hexes' => $hexes,
      'obstacles' => [],
    ];
    $district = [
      'room_id' => 'district-1',
      'name' => 'Rocks',
      'description' => 'A quiet forest.',
      'environment_tags' => ['forest'],
      'layout' => ['hexes' => $hexes],
    ];
    $actor = [
      'campaign_character_id' => 10,
      'position_world_id' => 'Forseti',
      'position_level_id' => 0,
      'position_h3' => 'h3-origin',
      'position' => ['q' => 0, 'r' => 0, 'h3_index' => 'h3-origin'],
      'state' => ['metadata' => []],
    ];
    $identity = [
      'campaign_character_id' => 10,
      'actor_ref' => 'pc-1',
      'actor_instance_id' => 'pc-1',
      'actor_type' => 'pc',
      'role' => 'player',
      'name' => 'Burasco',
      'perception_area_id' => 'apa:10:pc-1',
    ];
    $origin = [
      'world_id' => 'Forseti',
      'level_id' => 0,
      'h3' => 'h3-origin',
      'q' => 0,
      'r' => 0,
      'district_id' => 'district-1',
      'room_id' => 'district-1',
    ];
    $other_actor = [
      'campaign_character_id' => 11,
      'state' => ['metadata' => []],
    ];
    $other_identity = [
      'campaign_character_id' => 11,
      'actor_ref' => 'npc-goblin',
      'actor_instance_id' => 'npc-goblin',
      'actor_type' => 'npc',
      'role' => 'npc',
      'name' => 'Goblin',
      'perception_area_id' => 'apa:10:npc-goblin',
    ];
    $other_origin = $origin + ['q' => 3, 'r' => 0, 'h3' => 'h3-goblin'];
    $other_origin['q'] = 3;
    $other_origin['h3'] = 'h3-goblin';

    $area = $service->computeActorPerceptionArea(
      10,
      $actor,
      $identity,
      $origin,
      $room,
      $district,
      [['actor' => $other_actor, 'identity' => $other_identity, 'origin' => $other_origin]]
    );

    $this->assertSame('apa:10:pc-1', $area['area_id']);
    $this->assertNotContains('3:0', $area['sight_hex_keys']);
    $this->assertContains('2:0', $area['sight_hex_keys']);
    $this->assertContains('3:0', $area['hearing_hex_keys']);
    $this->assertCount(1, $area['sensed_actors']);
    $this->assertFalse($area['sensed_actors'][0]['visible']);
    $this->assertTrue($area['sensed_actors'][0]['audible']);
    $this->assertContains('hearing', $area['sensed_actors'][0]['perceived_via']);
    $this->assertStringContainsString('You can hear Goblin.', $area['perception_narrative']);
    $this->assertStringNotContainsString('You can see Goblin', $area['perception_narrative']);
  }

  public function testPerceptionDeliveryGateHonorsSightHearingAndScopes(): void {
    $service = new SensoryPerceptionService();
    $emitter_identity = ['actor_ref' => 'pc-1', 'actor_type' => 'pc', 'role' => 'player'];
    $origin = ['world_id' => 'Forseti', 'level_id' => 0, 'q' => 0, 'r' => 0, 'district_id' => 'd1'];
    $recipient = ['actor_ref' => 'pc-2', 'actor_type' => 'pc', 'role' => 'player'];
    $behind_wall = [
      'positioned' => TRUE,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'district_id' => 'd1',
      'origin_q' => 2,
      'origin_r' => 0,
      'sight_hex_keys' => ['2:0', '3:0'],
      'hearing_hex_keys' => ['2:0', '1:0', '0:0', '3:0'],
    ];

    $seen = $service->perceptionDeliveryGate(
      $recipient,
      array_merge($behind_wall, ['origin_q' => 1, 'sight_hex_keys' => ['1:0', '0:0'], 'hearing_hex_keys' => ['1:0', '0:0']]),
      $emitter_identity,
      $origin,
      ['scope' => 'physical', 'type' => 'chat', 'radius' => 30, 'targets' => []]
    );
    $heard = $service->perceptionDeliveryGate(
      $recipient,
      $behind_wall,
      $emitter_identity,
      $origin,
      ['scope' => 'physical', 'type' => 'chat', 'radius' => 30, 'targets' => []]
    );
    $narrative_blocked = $service->perceptionDeliveryGate(
      $recipient,
      $behind_wall,
      $emitter_identity,
      $origin,
      ['scope' => 'physical', 'type' => 'narrative', 'radius' => 30, 'targets' => []]
    );
    $direct_other = $service->perceptionDeliveryGate(
      $recipient,
      $behind_wall,
      $emitter_identity,
      $origin,
      ['scope' => 'direct', 'type' => 'chat', 'radius' => 30, 'targets' => ['pc-3']]
    );
    $direct_target = $service->perceptionDeliveryGate(
      $recipient,
      $behind_wall,
      $emitter_identity,
      $origin,
      ['scope' => 'direct', 'type' => 'chat', 'radius' => 30, 'targets' => ['pc-2']]
    );
    $party = $service->perceptionDeliveryGate(
      $recipient,
      NULL,
      $emitter_identity,
      $origin,
      ['scope' => 'party', 'type' => 'narrative', 'radius' => 0, 'targets' => []]
    );
    $gm = $service->perceptionDeliveryGate(
      ['actor_ref' => 'gm:5', 'actor_type' => 'gm', 'role' => 'gm'],
      NULL,
      $emitter_identity,
      $origin,
      ['scope' => 'physical', 'type' => 'narrative', 'radius' => 0, 'targets' => []]
    );

    $this->assertTrue($seen['deliver']);
    $this->assertSame('sight', $seen['via']);
    $this->assertTrue($heard['deliver']);
    $this->assertSame('hearing', $heard['via']);
    $this->assertFalse($narrative_blocked['deliver']);
    $this->assertFalse($direct_other['deliver']);
    $this->assertTrue($direct_target['deliver']);
    $this->assertSame('direct', $direct_target['via']);
    $this->assertTrue($party['deliver']);
    $this->assertSame('scope', $party['via']);
    $this->assertTrue($gm['deliver']);
    $this->assertSame('broadcast', $gm['via']);
  }

}
