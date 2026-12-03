<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\ai_conversation\Service\AIApiService;
use Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService;
use Drupal\dungeoncrawler_content\Service\AgentHarness\FoundryGmHarness;
use Drupal\Tests\UnitTestCase;

/**
 * Covers the shared harness to Foundry command boundary.
 *
 * @group dungeoncrawler_content
 */
final class FoundryGmHarnessTest extends UnitTestCase {

  /**
   * Builds a bounded request using original synthetic fixtures.
   */
  private function request(): array {
    $session = '12345678-1234-1234-1234-123456789abc';
    return [
      'version' => 1,
      'type' => 'start',
      'sessionId' => $session,
      'expiresAt' => (int) (microtime(TRUE) * 1000) + 60000,
      'prompt' => 'Make the sentry prone.',
      'context' => [
        'version' => 1,
        'sessionId' => $session,
        'worldId' => 'world',
        'sceneId' => 'scene',
        'distanceUnits' => 'ft',
        'viewedLevelId' => 'level',
        'sceneBounds' => ['width' => 2000, 'height' => 2000],
        'lightAreas' => [],
        'terrainAvailable' => TRUE,
        'terrainAreas' => [],
        'doors' => [],
        'tiles' => [],
        'selection' => [
          'userId' => 'gm',
          'sceneId' => 'scene',
          'levelId' => 'level',
          'activeLayer' => NULL,
          'controlled' => [],
          'targeted' => [],
          'hovered' => [],
        ],
        'tokens' => [['id' => 'token', 'name' => 'Sentry']],
        'actors' => [],
        'regions' => [],
        'statuses' => [['id' => 'prone']],
        'combats' => [[
          'id' => 'combat',
          'name' => 'Practice Encounter',
          'state' => [
            'round' => 1,
            'turn' => 0,
            'turnOrder' => [['id' => 'sentry', 'defeated' => FALSE]],
            'skipDefeated' => TRUE,
          ],
        ],
        ],
      ],
    ];
  }

  /**
   * Builds a harness with a deterministic provider response.
   */
  private function harness(array $calls): FoundryGmHarness {
    $ai = $this->createMock(AIApiService::class);
    $ai->expects($this->once())->method('invokeModelDirect')
      ->willReturnCallback(function ($prompt, $module, $operation, $context, $options) use ($calls): array {
        $this->assertSame('dungeoncrawler_content', $module);
        $this->assertSame('required', $options['tool_choice']);
        $this->assertFalse($options['tool_calls_multiple']);
        $this->assertArrayNotHasKey('json_object', $options);
        $this->assertSame('gm', $context['user_id']);
        return ['success' => TRUE, 'tool_calls' => $calls];
      });
    return new FoundryGmHarness(new AgentHarnessManagementService(), $ai);
  }

  /**
   * Binds selected actions to the authenticated world and viewed scene.
   */
  public function testGroundedActionBindsWorldAndScene(): void {
    $harness = $this->harness([[
      'name' => 'set_status_effect',
      'arguments' => '{"targetType":"token","targetId":"token","statusId":"prone","active":true}',
    ],
    ]);
    $result = $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame('command', $result['type']);
    $this->assertSame('world', $result['command']['arguments']['worldId']);
    $this->assertSame('scene', $result['command']['arguments']['sceneId']);
    $this->assertTrue($result['command']['arguments']['active']);
  }

  /**
   * Saving throws bind the selected token and its grounded actor snapshot.
   */
  public function testSavingThrowGroundsSelectedActor(): void {
    $request = $this->request();
    $request['prompt'] = 'Roll a Dexterity save for this token at DC 15 with advantage.';
    $request['context']['systemId'] = 'dnd5e';
    $request['context']['tokens'][0] += ['actorUuid' => 'Actor.actor', 'actorScope' => 'token'];
    $request['context']['selection']['controlled'] = [[
      'documentType' => 'Token',
      'id' => 'token',
      'uuid' => 'Scene.scene.Token.token',
      'name' => 'Sentry',
      'actorUuid' => 'Actor.actor',
      'bounds' => NULL,
    ],
    ];
    $harness = $this->harness([[
      'name' => 'roll_saving_throw',
      'arguments' => '{"targetId":"token","ability":"dex","dc":15,"mode":"advantage"}',
    ],
    ]);
    $result = $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame('command', $result['type']);
    $this->assertSame('Actor.actor', $result['command']['arguments']['expectedActorUuid']);
    $this->assertSame('token', $result['command']['arguments']['expectedActorScope']);
    $this->assertSame('level', $result['command']['arguments']['levelId']);
  }

  /**
   * Model-invented, ambiguous or negated save parameters must not roll.
   */
  public function testSavingThrowRequiresExplicitMatchingParameters(): void {
    foreach ([
      'Roll a Dexterity save for Sentry with advantage.',
      'Roll a Dexterity save for Sentry at DC 16 with advantage.',
      'Roll a Dexterity save for Sentry at DC 15.5 with advantage.',
      'Roll a Dexterity save for Sentry at DC 15 without advantage.',
      'Do not roll a Dexterity save for Sentry at DC 15 with advantage.',
      'Roll a Dexterity or Wisdom save for Sentry at DC 15 with advantage.',
      'Roll a Dexterity save for Sentry at DC 15 with advantage or disadvantage.',
    ] as $prompt) {
      $request = $this->request();
      $request['prompt'] = $prompt;
      $request['context']['systemId'] = 'dnd5e';
      $request['context']['tokens'][0] += ['actorUuid' => 'Actor.actor', 'actorScope' => 'token'];
      $harness = $this->harness([[
        'name' => 'roll_saving_throw',
        'arguments' => '{"targetId":"token","ability":"dex","dc":15,"mode":"advantage"}',
      ],
      ]);
      $this->assertSame('reply', $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm'])['type']);
    }
  }

  /**
   * Hover alone cannot select a save target.
   */
  public function testSavingThrowRequiresControlledSelection(): void {
    $request = $this->request();
    $request['prompt'] = 'Roll a Dexterity save for this token at DC 15 with advantage.';
    $request['context']['systemId'] = 'dnd5e';
    $request['context']['tokens'][0] += ['actorUuid' => 'Actor.actor', 'actorScope' => 'token'];
    $request['context']['selection']['hovered'] = [[
      'documentType' => 'Token',
      'id' => 'token',
      'uuid' => 'Scene.scene.Token.token',
      'name' => 'Sentry',
      'actorUuid' => 'Actor.actor',
      'bounds' => NULL,
    ],
    ];
    $harness = $this->harness([[
      'name' => 'roll_saving_throw',
      'arguments' => '{"targetId":"token","ability":"dex","dc":15,"mode":"advantage"}',
    ],
    ]);
    $this->assertSame('reply', $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm'])['type']);
  }

  /**
   * Explicit targeting uses targets, not the controlled token.
   */
  public function testSavingThrowUsesExplicitTargetSelection(): void {
    $request = $this->request();
    $request['prompt'] = 'Roll a normal dexterity save for my targeted token, DC 15.';
    $request['context']['systemId'] = 'dnd5e';
    $request['context']['tokens'][0] += ['actorUuid' => 'Actor.actor', 'actorScope' => 'token'];
    $request['context']['selection']['targeted'] = [[
      'documentType' => 'Token',
      'id' => 'token',
      'uuid' => 'Scene.scene.Token.token',
      'name' => 'Sentry',
      'actorUuid' => 'Actor.actor',
      'bounds' => NULL,
    ],
    ];
    $harness = $this->harness([[
      'name' => 'roll_saving_throw',
      'arguments' => '{"targetId":"token","ability":"dex","dc":15,"mode":"normal"}',
    ],
    ]);
    $result = $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame('command', $result['type']);
    $this->assertSame('token', $result['command']['arguments']['targetId']);
  }

  /**
   * Door commands bind the native state and viewed level without model input.
   */
  public function testDoorGroundsNativeSnapshot(): void {
    $state = ['type' => 'secret', 'state' => 'closed', 'coordinates' => [10, 20, 30, 40], 'levels' => ['level']];
    $request = $this->request();
    $request['context']['doors'] = [['id' => 'door', 'name' => 'Door door', 'state' => $state]];
    $harness = $this->harness([['name' => 'control_door', 'arguments' => '{"doorId":"door","action":"open"}']]);
    $result = $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame($state, $result['command']['arguments']['expectedState']);
    $this->assertSame('level', $result['command']['arguments']['levelId']);
  }

  /**
   * Tile visibility binds the viewed level and native precondition.
   */
  public function testTileVisibilityGroundsSelectedSnapshot(): void {
    $state = [
      'name' => 'Practice Crate',
      'hidden' => FALSE,
      'locked' => TRUE,
      'x' => 100,
      'y' => 200,
      'width' => 150,
      'height' => 100,
      'rotation' => 20,
      'elevation' => 3.5,
      'levels' => ['level'],
    ];
    $request = $this->request();
    $request['prompt'] = 'Hide this selected tile.';
    $request['context']['tiles'] = [['id' => 'tile', 'name' => 'Practice Crate', 'state' => $state]];
    $request['context']['selection']['controlled'] = [[
      'documentType' => 'Tile',
      'id' => 'tile',
      'uuid' => 'Scene.scene.Tile.tile',
      'name' => 'Practice Crate',
      'actorUuid' => NULL,
      'bounds' => NULL,
    ],
    ];
    $harness = $this->harness([['name' => 'set_tile_visibility', 'arguments' => '{"tileId":"tile","hidden":true}']]);
    $result = $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame($state, $result['command']['arguments']['expectedState']);
    $this->assertSame('level', $result['command']['arguments']['levelId']);
    $this->assertTrue($result['command']['arguments']['hidden']);
  }

  /**
   * Selected tile commands cannot cross native level bindings.
   */
  public function testTileVisibilityRejectsWrongLevel(): void {
    $request = $this->request();
    $request['context']['tiles'] = [[
      'id' => 'tile',
      'state' => [
        'name' => '',
        'hidden' => FALSE,
        'locked' => FALSE,
        'x' => 0,
        'y' => 0,
        'width' => 100,
        'height' => 100,
        'rotation' => 0,
        'elevation' => 0,
        'levels' => ['other'],
      ],
    ],
    ];
    $harness = $this->harness([['name' => 'set_tile_visibility', 'arguments' => '{"tileId":"tile","hidden":true}']]);
    $this->expectExceptionMessage('foundry_gm_tile_wrong_level');
    $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Locked doors require an explicit unlock, not an implicit combined action.
   */
  public function testDoorCannotOpenWhileLocked(): void {
    $request = $this->request();
    $request['context']['doors'] = [[
      'id' => 'door',
      'state' => ['type' => 'door', 'state' => 'locked', 'coordinates' => [10, 20, 30, 40], 'levels' => []],
    ],
    ];
    $harness = $this->harness([['name' => 'control_door', 'arguments' => '{"doorId":"door","action":"open"}']]);
    $result = $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame('reply', $result['type']);
    $this->assertStringContainsString('unlock', $result['reply']);
  }

  /**
   * A model cannot target a door on another level.
   */
  public function testDoorRejectsWrongLevel(): void {
    $request = $this->request();
    $request['context']['doors'] = [[
      'id' => 'door',
      'state' => ['type' => 'door', 'state' => 'closed', 'coordinates' => [10, 20, 30, 40], 'levels' => ['other']],
    ],
    ];
    $harness = $this->harness([['name' => 'control_door', 'arguments' => '{"doorId":"door","action":"open"}']]);
    $this->expectExceptionMessage('foundry_gm_door_wrong_level');
    $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Every tool receives selection context and disambiguation instructions.
   */
  public function testSelectionReachesSharedModel(): void {
    $request = $this->request();
    $request['prompt'] = 'Make this token prone.';
    $selected = [
      'documentType' => 'Token',
      'id' => 'token',
      'uuid' => 'Scene.scene.Token.token',
      'name' => 'Sentry',
      'actorUuid' => NULL,
      'bounds' => ['x' => 0, 'y' => 0, 'width' => 100, 'height' => 100],
    ];
    $request['context']['selection']['controlled'] = [$selected];
    $ai = $this->createMock(AIApiService::class);
    $ai->expects($this->once())->method('invokeModelDirect')
      ->willReturnCallback(function ($prompt, $module, $operation, $context, $options) use ($selected): array {
        $decoded = json_decode($prompt, TRUE, 32, JSON_THROW_ON_ERROR);
        $this->assertSame([$selected], $decoded['scene_context']['selection']['controlled']);
        $this->assertStringContainsString('never pick the first', $options['system_prompt']);
        $this->assertStringContainsString('Hovered highlights are informational only', $options['system_prompt']);
        return [
          'success' => TRUE,
          'tool_calls' => [[
            'name' => 'set_status_effect',
            'arguments' => '{"targetType":"token","targetId":"token","statusId":"prone","active":true}',
          ],
          ],
        ];
      });
    $harness = new FoundryGmHarness(new AgentHarnessManagementService(), $ai);
    $result = $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame('token', $result['command']['arguments']['targetId']);
  }

  /**
   * Selections belonging to another user fail before model invocation.
   */
  public function testSelectionUserBindingIsRequired(): void {
    $request = $this->request();
    $request['context']['selection']['userId'] = 'another-gm';
    $ai = $this->createMock(AIApiService::class);
    $ai->expects($this->never())->method('invokeModelDirect');
    $harness = new FoundryGmHarness(new AgentHarnessManagementService(), $ai);
    $this->expectExceptionMessage('foundry_gm_invalid_selection');
    $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Model-selected targets cannot bypass ambiguous or hover-only selection.
   */
  public function testDeicticTargetsRequireOneMatchingControlledObject(): void {
    $selected = [
      'documentType' => 'Token',
      'id' => 'token',
      'uuid' => 'Scene.scene.Token.token',
      'name' => 'Sentry',
      'actorUuid' => NULL,
      'bounds' => NULL,
    ];
    $other = $selected;
    $other['id'] = 'other';
    $other['uuid'] = 'Scene.scene.Token.other';
    foreach ([[], [$selected, $other], [$other]] as $controlled) {
      $request = $this->request();
      $request['prompt'] = 'Hide this token.';
      $request['context']['selection']['controlled'] = $controlled;
      $request['context']['selection']['hovered'] = [$selected];
      $harness = $this->harness([[
        'name' => 'set_token_visibility',
        'arguments' => '{"targetId":"token","hidden":true}',
      ],
      ]);
      $result = $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
      $this->assertSame('reply', $result['type']);
      $this->assertStringContainsString('select one', $result['reply']);
    }
  }

  /**
   * Terrain uses grounded native behavior IDs and snapshots.
   */
  public function testTerrainConfigurationAndDeletionBindSnapshot(): void {
    $state = [
      'name' => 'Practice Mud',
      'x' => 100,
      'y' => 200,
      'width' => 300,
      'height' => 400,
      'magical' => FALSE,
      'enabled' => TRUE,
      'hidden' => FALSE,
    ];
    foreach (['configure_terrain_area', 'delete_terrain_area'] as $tool) {
      $arguments = ['areaId' => 'area'];
      if ($tool === 'configure_terrain_area') {
        $arguments += array_diff_key($state, ['name' => TRUE, 'hidden' => TRUE]);
        $arguments['enabled'] = FALSE;
      }
      $harness = $this->harness([['name' => $tool, 'arguments' => json_encode($arguments)]]);
      $request = $this->request();
      $request['context']['terrainAreas'] = [[
        'id' => 'area',
        'name' => 'Practice Mud',
        'behaviorId' => 'native-behavior',
        'state' => $state,
      ],
      ];
      $result = $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
      $this->assertSame($state, $result['command']['arguments']['expectedState']);
      $this->assertSame('native-behavior', $result['command']['arguments']['behaviorId']);
    }
  }

  /**
   * Terrain extents, availability and model-supplied behavior IDs are guarded.
   */
  public function testTerrainCreationAndBoundaries(): void {
    $arguments = [
      'name' => 'Practice Mud',
      'x' => 100,
      'y' => 200,
      'width' => 300,
      'height' => 400,
      'magical' => FALSE,
      'enabled' => TRUE,
    ];
    $harness = $this->harness([['name' => 'create_terrain_area', 'arguments' => json_encode($arguments)]]);
    $result = $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame('level', $result['command']['arguments']['levelId']);
    $arguments['width'] = 2000;
    $harness = $this->harness([['name' => 'create_terrain_area', 'arguments' => json_encode($arguments)]]);
    $this->expectExceptionMessage('foundry_gm_invalid_light_area_geometry');
    $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Native area creation binds the viewed level, not a model-selected level.
   */
  public function testLightAreaCreationBindsViewedLevel(): void {
    $harness = $this->harness([[
      'name' => 'create_light_area',
      'arguments' => '{"name":"Practice Shade","x":100,"y":200,"bright":10,"dim":20,"negative":true,"enabled":true}',
    ],
    ]);
    $result = $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
    $arguments = $result['command']['arguments'];
    $this->assertSame('level', $arguments['levelId']);
    $this->assertSame('world', $arguments['worldId']);
    $this->assertSame('scene', $arguments['sceneId']);
    $this->assertTrue($arguments['negative']);
    $this->assertArrayNotHasKey('expectedState', $arguments);
  }

  /**
   * Existing area commands carry an immutable originating precondition.
   */
  public function testLightAreaConfigurationCopiesSnapshot(): void {
    $harness = $this->harness([[
      'name' => 'configure_light_area',
      'arguments' => '{"areaId":"area","x":300,"y":400,"bright":5,"dim":15,"negative":false,"enabled":false}',
    ],
    ]);
    $request = $this->request();
    $state = [
      'name' => 'Practice Shade',
      'x' => 100,
      'y' => 200,
      'bright' => 10,
      'dim' => 20,
      'negative' => TRUE,
      'enabled' => TRUE,
    ];
    $request['context']['lightAreas'] = [['id' => 'area', 'name' => 'Practice Shade', 'state' => $state]];
    $result = $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame($state, $result['command']['arguments']['expectedState']);
    $this->assertSame('level', $result['command']['arguments']['levelId']);
    $this->assertFalse($result['command']['arguments']['enabled']);
  }

  /**
   * Deleting an invented or pre-existing scene light cannot be grounded.
   */
  public function testUngroundedLightAreaDeletionIsRejected(): void {
    $harness = $this->harness([[
      'name' => 'delete_light_area',
      'arguments' => '{"areaId":"foreign"}',
    ],
    ]);
    $this->expectExceptionMessage('foundry_gm_ungrounded_id');
    $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Deletion still requires the originating native area state and level.
   */
  public function testGroundedLightAreaDeletionBindsPrecondition(): void {
    $harness = $this->harness([[
      'name' => 'delete_light_area',
      'arguments' => '{"areaId":"area"}',
    ],
    ]);
    $request = $this->request();
    $state = [
      'name' => 'Practice Shade',
      'x' => 100,
      'y' => 200,
      'bright' => 10,
      'dim' => 20,
      'negative' => TRUE,
      'enabled' => TRUE,
    ];
    $request['context']['lightAreas'] = [['id' => 'area', 'name' => 'Practice Shade', 'state' => $state]];
    $result = $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame($state, $result['command']['arguments']['expectedState']);
    $this->assertSame('level', $result['command']['arguments']['levelId']);
  }

  /**
   * Reject positions that native AmbientLight would clamp.
   */
  public function testOutOfSceneAreaCreationIsRejected(): void {
    $harness = $this->harness([[
      'name' => 'create_light_area',
      'arguments' => '{"name":"Practice Shade","x":2001,"y":200,"bright":10,"dim":20,"negative":true,"enabled":true}',
    ],
    ]);
    $this->expectExceptionMessage('foundry_gm_invalid_light_area_geometry');
    $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * The model cannot override scene-level binding.
   */
  public function testModelCannotInjectAreaLevel(): void {
    $harness = $this->harness([[
      'name' => 'create_light_area',
      'arguments' => '{"name":"Practice Shade","x":100,"y":200,"bright":10,"dim":20,"negative":true,"enabled":true,"levelId":"other"}',
    ],
    ]);
    $this->expectExceptionMessage('foundry_gm_invalid_arguments:create_light_area');
    $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Token appearance changes retain the same grounded target boundary.
   */
  public function testTokenOpacityBindsGroundedTarget(): void {
    $harness = $this->harness([[
      'name' => 'set_token_opacity',
      'arguments' => '{"targetId":"token","opacity":0.25}',
    ],
    ]);
    $result = $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame('set_token_opacity', $result['command']['tool']);
    $this->assertSame('token', $result['command']['arguments']['targetId']);
    $this->assertSame(0.25, $result['command']['arguments']['opacity']);
  }

  /**
   * Native darkness uses a boolean flag, not negative luminosity.
   */
  public function testTokenLightUsesNativeDarknessFlag(): void {
    $harness = $this->harness([[
      'name' => 'set_token_light',
      'arguments' => '{"targetId":"token","bright":10.29,"dim":20.01,"negative":true}',
    ],
    ]);
    $result = $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame([
      'worldId' => 'world',
      'sceneId' => 'scene',
      'targetId' => 'token',
      'bright' => 10.29,
      'dim' => 20.01,
      'negative' => TRUE,
    ], $result['command']['arguments']);
  }

  /**
   * Reject precision that native LightData would silently round.
   */
  public function testLightRadiusPrecisionIsExplicit(): void {
    $harness = $this->harness([[
      'name' => 'set_token_light',
      'arguments' => '{"targetId":"token","bright":0.005,"dim":20,"negative":false}',
    ],
    ]);
    $this->expectExceptionMessage('foundry_gm_invalid_light_precision');
    $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Numeric opacity must never accept a boolean.
   */
  public function testBooleanOpacityIsRejected(): void {
    $harness = $this->harness([[
      'name' => 'set_token_opacity',
      'arguments' => '{"targetId":"token","opacity":true}',
    ],
    ]);
    $this->expectExceptionMessage('foundry_gm_invalid_arguments:set_token_opacity');
    $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Missing radii cannot silently use defaults.
   */
  public function testMissingLightRadiusIsRejected(): void {
    $harness = $this->harness([[
      'name' => 'set_token_light',
      'arguments' => '{"targetId":"token","bright":10,"negative":false}',
    ],
    ]);
    $this->expectExceptionMessage('foundry_gm_invalid_arguments:set_token_light');
    $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * The model selects a combat, never its execution precondition.
   */
  public function testCombatCommandCopiesOriginatingState(): void {
    $harness = $this->harness([[
      'name' => 'control_combat',
      'arguments' => '{"combatId":"combat","action":"next_turn"}',
    ],
    ]);
    $request = $this->request();
    $result = $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
    $arguments = $result['command']['arguments'];
    $this->assertSame('control_combat', $result['command']['tool']);
    $this->assertSame('world', $arguments['worldId']);
    $this->assertSame('scene', $arguments['sceneId']);
    $this->assertSame($request['context']['combats'][0]['state'], $arguments['expectedState']);
  }

  /**
   * New encounters can start with nobody's turn selected.
   */
  public function testCombatStartAcceptsNullInitialTurn(): void {
    $harness = $this->harness([[
      'name' => 'control_combat',
      'arguments' => '{"combatId":"combat","action":"start"}',
    ],
    ]);
    $request = $this->request();
    $request['context']['combats'][0]['state']['round'] = 0;
    $request['context']['combats'][0]['state']['turn'] = NULL;
    $result = $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertNull($result['command']['arguments']['expectedState']['turn']);
  }

  /**
   * Forged model preconditions are extra, forbidden arguments.
   */
  public function testModelCannotInjectCombatState(): void {
    $harness = $this->harness([[
      'name' => 'control_combat',
      'arguments' => '{"combatId":"combat","action":"next_turn","expectedState":{}}',
    ],
    ]);
    $this->expectExceptionMessage('foundry_gm_invalid_arguments:control_combat');
    $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Encounters outside the active scene snapshot cannot be selected.
   */
  public function testUngroundedCombatIsRejected(): void {
    $harness = $this->harness([[
      'name' => 'control_combat',
      'arguments' => '{"combatId":"other","action":"start"}',
    ],
    ]);
    $this->expectExceptionMessage('foundry_gm_ungrounded_id');
    $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Combat snapshots must preserve exact boolean and integer types.
   */
  public function testMalformedCombatStateIsRejected(): void {
    $harness = $this->harness([[
      'name' => 'control_combat',
      'arguments' => '{"combatId":"combat","action":"next_turn"}',
    ],
    ]);
    $request = $this->request();
    $request['context']['combats'][0]['state']['round'] = TRUE;
    $this->expectExceptionMessage('foundry_gm_invalid_combat_state');
    $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Advancing an unstarted encounter would bypass native start hooks.
   */
  public function testUnstartedCombatCannotAdvance(): void {
    $harness = $this->harness([[
      'name' => 'control_combat',
      'arguments' => '{"combatId":"combat","action":"next_turn"}',
    ],
    ]);
    $request = $this->request();
    $request['context']['combats'][0]['state']['round'] = 0;
    $request['context']['combats'][0]['state']['turn'] = NULL;
    $this->expectExceptionMessage('foundry_gm_combat_not_ready');
    $harness->plan($request, ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Rejects invented targets.
   */
  public function testGuessedTargetIsRejected(): void {
    $harness = $this->harness([[
      'name' => 'set_status_effect',
      'arguments' => '{"targetType":"token","targetId":"invented","statusId":"prone","active":true}',
    ],
    ]);
    $this->expectExceptionMessage('foundry_gm_ungrounded_id');
    $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Rejects additional arguments from the model.
   */
  public function testModelCannotInjectWorldOrExtraArguments(): void {
    $harness = $this->harness([[
      'name' => 'set_token_visibility',
      'arguments' => '{"targetId":"token","hidden":true,"worldId":"other"}',
    ],
    ]);
    $this->expectExceptionMessage('foundry_gm_invalid_arguments');
    $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Rejects multi-action replies rather than dropping calls.
   */
  public function testMultipleCallsAreNotSilentlyTruncated(): void {
    $call = ['name' => 'respond', 'arguments' => '{"reply":"Which sentry?"}'];
    $harness = $this->harness([$call, $call]);
    $this->expectExceptionMessage('foundry_gm_expected_one_tool');
    $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
  }

  /**
   * Keeps clarification on the non-mutating reply path.
   */
  public function testPlainLanguageClarificationDoesNotIssueCommand(): void {
    $harness = $this->harness([['name' => 'respond', 'arguments' => '{"reply":"Which sentry?"}']]);
    $result = $harness->plan($this->request(), ['worldId' => 'world', 'userId' => 'gm']);
    $this->assertSame('reply', $result['type']);
    $this->assertSame('Which sentry?', $result['reply']);
    $this->assertArrayNotHasKey('command', $result);
  }

  /**
   * Rejects identity mismatches before any model invocation.
   */
  public function testIdentityMismatchNeverInvokesModel(): void {
    $ai = $this->createMock(AIApiService::class);
    $ai->expects($this->never())->method('invokeModelDirect');
    $harness = new FoundryGmHarness(new AgentHarnessManagementService(), $ai);
    $this->expectExceptionMessage('foundry_gm_invalid_request');
    $harness->plan($this->request(), ['worldId' => 'other', 'userId' => 'gm']);
  }

}
