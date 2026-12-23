<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Schema;

use Drupal\Component\Uuid\Php;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DefinitionEditorGmSurface;
use Drupal\dungeoncrawler_content\Service\EditorGm\DistrictInstantiationService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmSurface;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonValidationTroubleshootingGuide;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmHarnessService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorCanonicalGenerationPlanService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorSuiteGmSurface;
use Drupal\dungeoncrawler_content\Service\EditorSuite\EditorReviewFlagService;
use Drupal\dungeoncrawler_content\Service\EditorSuite\EditorSuiteService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser;
use Drupal\dungeoncrawler_content\Service\EditorGm\RoomEditorGmSurface;
use Drupal\dungeoncrawler_content\Service\EditorGm\RoomEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\PlanDungeonCommandsTool;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Service\RoomEditorService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use PHPUnit\Framework\TestCase;

/**
 * Pins the multi-surface GM harness contract (20-gm-harness-extension.md).
 *
 * The Dungeon Editor surface must reach tool parity with the manual editor,
 * stay behind DungeonEditorService, and be unreachable from the Room Editor
 * endpoint (and vice versa).
 *
 * @group dungeoncrawler_content
 */
class DungeonEditorGmContractTest extends TestCase {

  public function testSharedMapContextPlansExistingMetadataCommand(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('describe')->willReturn([]);
    $editor->method('getDraft')->willReturn(['revision' => 3]);
    $context = new DungeonEditorGmToolContext('draft', 'editing', $editor, $this->createMock(CanonicalDefinitionService::class));
    $result = (new PlanDungeonCommandsTool())->execute([
      'goal' => 'set_metadata',
      'parameters' => ['name' => 'District', 'map_context_id' => 'world-a'],
    ], $context);
    $this->assertSame('set_dungeon_metadata', $result['command_plan']['steps'][0]['command_type']);
    $this->assertSame(['changes' => ['name' => 'District', 'metadata' => ['map_context_id' => 'world-a']]], $result['command_plan']['steps'][0]['payload']);
  }

  public function testSetMetadataPlansCanonicalWorldAndSignedLevelSeparatelyFromMapContext(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('describe')->willReturn([]);
    $editor->method('getDraft')->willReturn(['revision' => 3]);
    $context = new DungeonEditorGmToolContext('draft', 'editing', $editor, $this->createMock(CanonicalDefinitionService::class));
    $result = (new PlanDungeonCommandsTool())->execute([
      'goal' => 'set_metadata',
      'parameters' => [
        'world_id' => 'Underdark',
        'level_id' => -2,
        'map_context_id' => 'continental-map',
      ],
    ], $context);

    $this->assertSame([
      'changes' => [
        'metadata' => [
          'map_context_id' => 'continental-map',
          'world_id' => 'Underdark',
          'level_id' => -2,
        ],
      ],
    ], $result['command_plan']['steps'][0]['payload']);
  }

  public function testSetDistrictHexPropertiesPlansBaseAndRoomHexes(): void {
    $model = [
      'revision' => 7,
      'kind' => 'district',
      'base_hexes' => [['q' => 1, 'r' => 2, 'terrain_type' => 'wall', 'elevation_ft' => 0, 'lighting' => 'darkness']],
      'placements' => [[
        'placement_id' => 'placement-1',
        'label' => 'Gatehouse',
        'room' => ['hexes' => [['q' => 3, 'r' => 4, 'terrain_type' => 'floor', 'elevation_ft' => 0, 'lighting' => 'dim_light']]],
      ]],
    ];
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('describe')->willReturn($model);
    $context = new DungeonEditorGmToolContext('draft', 'editing', $editor, $this->createMock(CanonicalDefinitionService::class));

    $tool = new PlanDungeonCommandsTool();
    $base = $tool->execute([
      'goal' => 'set_district_hex_properties',
      'parameters' => ['placement_id' => '', 'q' => 1, 'r' => 2, 'changes' => ['terrain_type' => 'stairs', 'elevation_ft' => -10]],
    ], $context);
    $this->assertSame([
      'placement_id' => '',
      'q' => 1,
      'r' => 2,
      'changes' => ['terrain_type' => 'stairs', 'elevation_ft' => -10],
    ], $base['command_plan']['steps'][0]['payload']);

    $room = $tool->execute([
      'goal' => 'set_district_hex_properties',
      'parameters' => ['placement_id' => 'placement-1', 'q' => 3, 'r' => 4, 'changes' => ['lighting' => 'bright_light']],
    ], $context);
    $this->assertSame('set_district_hex_properties', $room['command_plan']['steps'][0]['command_type']);
    $this->assertSame(['placement_id' => 'placement-1', 'q' => 3, 'r' => 4, 'changes' => ['lighting' => 'bright_light']], $room['command_plan']['steps'][0]['payload']);
  }

  public function testSetDistrictHexPropertiesRejectsInvalidBaseLayerAndChanges(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('describe')->willReturn([
      'revision' => 1,
      'kind' => 'district',
      'base_hexes' => [['q' => 0, 'r' => 0]],
      'placements' => [],
    ]);
    $context = new DungeonEditorGmToolContext('draft', 'editing', $editor, $this->createMock(CanonicalDefinitionService::class));
    $tool = new PlanDungeonCommandsTool();
    foreach ([
      [['placement_id' => '', 'q' => 9, 'r' => 9, 'changes' => ['elevation_ft' => 5]], 'district_hex_not_found:9:9'],
      [['placement_id' => '', 'q' => 0, 'r' => 0, 'changes' => ['elevation_ft' => 25]], 'elevation_ft_out_of_range'],
      [['placement_id' => '', 'q' => 0, 'r' => 0, 'changes' => ['lighting' => 'neon']], 'lighting_invalid'],
      [['placement_id' => '', 'q' => 0, 'r' => 0, 'changes' => []], 'changes_required'],
    ] as [$parameters, $message]) {
      try {
        $tool->execute(['goal' => 'set_district_hex_properties', 'parameters' => $parameters], $context);
        $this->fail('Expected ' . $message);
      }
      catch (\InvalidArgumentException|\DomainException $e) {
        $this->assertSame($message, $e->getMessage());
      }
    }

    $dungeon_editor = $this->createMock(DungeonEditorService::class);
    $dungeon_editor->method('describe')->willReturn(['revision' => 1, 'kind' => 'dungeon', 'placements' => []]);
    $dungeon_context = new DungeonEditorGmToolContext('draft', 'editing', $dungeon_editor, $this->createMock(CanonicalDefinitionService::class));
    $this->expectExceptionMessage('district_hex_base_layer_unavailable');
    $tool->execute([
      'goal' => 'set_district_hex_properties',
      'parameters' => ['placement_id' => '', 'q' => 0, 'r' => 0, 'changes' => ['elevation_ft' => 5]],
    ], $dungeon_context);
  }

  public function testStorylineLocationCommandsPlanValidatedDistrictHexes(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('describe')->willReturn([
      'revision' => 4,
      'kind' => 'district',
      'base_hexes' => [['q' => 1, 'r' => 2]],
      'placements' => [[
        'placement_id' => 'placement-1',
        'label' => 'Taproom',
        'room' => ['hexes' => [['q' => 3, 'r' => 4]]],
      ]],
    ]);
    $context = new DungeonEditorGmToolContext('draft', 'editing', $editor, $this->createMock(CanonicalDefinitionService::class));
    $tool = new PlanDungeonCommandsTool();

    $start = $tool->execute([
      'goal' => 'set_storyline_start_location',
      'parameters' => ['placement_id' => '', 'q' => 1, 'r' => 2],
    ], $context);
    $this->assertSame('set_storyline_start_location', $start['command_plan']['steps'][0]['command_type']);
    $this->assertSame(['placement_id' => '', 'q' => 1, 'r' => 2], $start['command_plan']['steps'][0]['payload']);

    $item = $tool->execute([
      'goal' => 'set_storyline_item_location',
      'parameters' => ['storyline_draft_id' => 'story-1', 'storyline_revision' => 2, 'item_id' => 'item-1', 'placement_id' => 'placement-1', 'q' => 3, 'r' => 4],
    ], $context);
    $this->assertSame('set_storyline_item_location', $item['command_plan']['steps'][0]['command_type']);
    $this->assertSame('item-1', $item['command_plan']['steps'][0]['payload']['item_id']);

    $actor = $tool->execute([
      'goal' => 'set_storyline_actor_location',
      'parameters' => ['storyline_draft_id' => 'story-1', 'storyline_revision' => 2, 'actor_id' => 'actor-1', 'placement_id' => 'placement-1', 'q' => 3, 'r' => 4],
    ], $context);
    $this->assertSame('set_storyline_actor_location', $actor['command_plan']['steps'][0]['command_type']);
    $this->assertSame('actor-1', $actor['command_plan']['steps'][0]['payload']['actor_id']);

    $this->expectExceptionMessage('district_hex_not_found:9:9');
    $tool->execute([
      'goal' => 'set_storyline_start_location',
      'parameters' => ['placement_id' => 'placement-1', 'q' => 9, 'r' => 9],
    ], $context);
  }

  private const DUNGEON_TOOLS = [
    'load_dungeon_draft',
    'describe_validation_troubleshooting',
    'route_to_editor',
    'delegate_room_editor_task',
    'delegate_character_editor_task',
    'delegate_item_editor_task',
    'summarize_level_topology',
    'list_published_rooms',
    'inspect_room_version',
    'list_catalog_definitions',
    'inspect_catalog_entry',
    'validate_dungeon',
    'describe_publication_readiness',
    'explain_validation_findings',
    'revalidate_child_rooms',
    'load_canonical_definition',
    'update_canonical_definition',
    'generate_dungeon_layout',
    'plan_dungeon_commands',
    'plan_room_placement',
    'plan_port_links',
    'plan_district_building',
    'plan_district_buildings',
    'inspect_district',
    'preview_command_plan',
    'plan_canonical_definition_patch',
    'apply_dungeon_commands',
    'publish_dungeon_version',
    'decide_dungeon_warnings',
    'edit_district_hex',
  ];

  private function root(): string {
    return dirname(__DIR__, 4);
  }

  private function source(string $relative): string {
    $path = $this->root() . '/' . $relative;
    $this->assertFileExists($path, $relative . ' must exist.');
    return (string) file_get_contents($path);
  }

  private function parser(): EditorGmIntentParser {
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    return new EditorGmIntentParser(NULL, $factory);
  }

  private function harness(): EditorGmHarnessService {
    $parser = $this->parser();
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $generation = $this->createMock(EditorCanonicalGenerationPlanService::class);
    $suite = $this->createMock(EditorSuiteService::class);
    return new EditorGmHarnessService([
      new RoomEditorGmSurface($this->createMock(RoomEditorService::class), $definitions, $parser, new Php(), $generation),
      new DungeonEditorGmSurface($this->createMock(DungeonEditorService::class), $definitions, $parser, new Php(), $generation, NULL, NULL, $suite),
      new DefinitionEditorGmSurface($definitions, $parser),
      new EditorSuiteGmSurface($this->createMock(EditorSuiteService::class), $this->createMock(EditorReviewFlagService::class), $definitions, $parser),
    ], $parser);
  }

  /**
   * Every dungeon command type is plannable by a dungeon surface tool.
   */
  public function testDungeonToolsetCoversEveryDungeonCommandType(): void {
    $schema = json_decode($this->source('config/schemas/dungeon_editor_command.schema.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame($schema['properties']['type']['enum'], DungeonEditorGmSurface::SUPPORTED_COMMAND_TYPES);

    $planning_source = '';
    foreach (glob($this->root() . '/src/Service/EditorGm/Tool/Dungeon/Plan*Tool.php') as $path) {
      $planning_source .= (string) file_get_contents($path);
    }

    foreach ($schema['properties']['type']['enum'] as $type) {
      $this->assertStringContainsString(
        "'" . $type . "'",
        $planning_source,
        sprintf('Command type %s must be planned by a dungeon surface planning tool.', $type)
      );
    }

    $tool_files = glob($this->root() . '/src/Service/EditorGm/Tool/Dungeon/*Tool.php');
    $this->assertNotEmpty($tool_files);
    foreach ($tool_files as $path) {
      $source = (string) file_get_contents($path);
      $this->assertStringContainsString('implements EditorGmToolInterface', $source, basename($path));
      $this->assertStringContainsString('DungeonEditorGmToolContext::of($context)', $source, basename($path) . ' must narrow to the dungeon surface context.');
      $this->assertStringNotContainsString('$this->database', $source, basename($path) . ' must resolve all state through DungeonEditorService.');
      $this->assertStringNotContainsString('RoomEditorService', $source, basename($path) . ' must not reach the room authority.');
    }
  }

  public function testDungeonCanSearchPublishedRoomsAndRouteMissingRooms(): void {
    $manifest = $this->harness()->manifest('dungeon_editor');
    $tools = array_merge(...array_values($manifest['families']));
    $by_name = array_column($tools, NULL, 'name');
    $this->assertContains('search', array_column($by_name['list_published_rooms']['arguments'], 'name'));
    $this->assertArrayHasKey('route_to_editor', $by_name);
    $delegated = array_column($by_name['delegate_room_editor_task']['arguments'], NULL, 'name');
    $this->assertFalse($delegated['room_id']['required'], 'The Dungeon GM may delegate a newly named room without inventing its ID.');
    $harness = $this->source('src/Service/EditorGm/EditorGmHarnessService.php');
    $this->assertStringContainsString('$child = $this->handle(', $harness, 'Dungeon delegation must invoke the Room Editor GM.');
    $this->assertStringNotContainsString('deterministic_brief_task', $harness, 'Dungeon delegation must not replace the Room Editor GM with a metadata shortcut.');
    $this->assertStringNotContainsString("&& \$room_draft['base_version_id'] === NULL", $harness, 'Existing rooms must also be publishable through delegated Room Editor work.');
    $this->assertStringContainsString('delegated_room_publication_validation_failed:', $harness, 'Invalid delegated room work must not fall back to a stale published version.');
  }

  public function testDungeonGmCanGenerateAndResizeDistrictGround(): void {
    $parser = $this->parser();
    $surface = new DungeonEditorGmSurface(
      $this->createMock(DungeonEditorService::class),
      $this->createMock(CanonicalDefinitionService::class),
      $parser,
      new Php(),
      NULL,
      $this->createMock(StorylineAuthoringDraftService::class),
      $this->createMock(CanonicalRoomBuildService::class),
      NULL,
      new DistrictInstantiationService(
        $this->createMock(Connection::class),
        $this->createMock(DungeonEditorService::class),
        $this->createMock(StorylineAuthoringDraftService::class),
        new Php(),
      ),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService::class),
    );
    $tools = array_merge(...array_values($surface->registry()->manifest()['families']));
    $by_name = array_column($tools, NULL, 'name');
    $street = array_column($by_name['build_district_street']['arguments'], NULL, 'name');

    $this->assertFalse($street['background_url']['required'], 'The GM may generate original district ground artwork.');
    $this->assertArrayHasKey('resize_room', $by_name, 'The GM can grow district ground for future rooms.');
    $this->assertArrayHasKey('prepare_district_navigation', $by_name, 'The GM can carve district access and block remaining ground in one operation.');
    $this->assertArrayHasKey('create_district_slope_set', $by_name, 'The GM can author a connected stair profile on district ground.');
    $this->assertArrayHasKey('create_located_district', $by_name, 'The GM can claim a free canonical world-layer cell and attach its district to a storyline.');
    $this->assertArrayHasKey('ensure_adjacent_district_transition', $by_name, 'The GM can create or reuse an adjacent level, bind it, and connect it in one action.');
    $this->assertArrayHasKey('create_paired_district_stairs', $by_name, 'The GM can author matching five-cell stairs between adjacent district layers.');
    $this->assertArrayHasKey('inspect_vertical_district_overlap', $by_name, 'The GM can inspect overlap between vertically stacked districts.');
    $this->assertArrayHasKey('sync_vertical_district_transitions', $by_name, 'The GM can write confirmed stair transitions between vertically stacked districts.');
    $this->assertArrayHasKey('repair_district_level_transition', $by_name, 'The GM can repair the level missing canonical stairs.');
    $slope_arguments = array_column($by_name['create_district_slope_set']['arguments'], NULL, 'name');
    $this->assertTrue($slope_arguments['profile']['required']);
    foreach (DungeonEditorService::FINDING_ROUTES as $code => $route) {
      $this->assertArrayHasKey($code, DungeonValidationTroubleshootingGuide::REQUIRED_TOOLS, $route . ' finding ' . $code . ' needs a GM repair route.');
      $this->assertArrayHasKey(
        DungeonValidationTroubleshootingGuide::REQUIRED_TOOLS[$code],
        $by_name,
        'The GM manifest must expose the tool assigned to ' . $code . '.',
      );
    }
    $intent = $parser->parse(
      'Fix this district validation error. Finding details: {"code":"district_level_transition_missing","severity":"error","message":"missing","route":"room_editor","subjects":[{"dungeon_id":"upper-district","h3_index_res14":"8e0326233ab03a7","adjacent_level_id":0}],"hex":{"q":2,"r":0},"pointer":null}',
      [],
      $surface->registry(),
      'District Editor',
    );
    $this->assertSame('repair_district_level_transition', $intent['tool_name']);
    $this->assertSame('upper-district', $intent['arguments']['other_district_id']);
    $this->assertSame(['8e0326233ab03a7'], $intent['arguments']['h3_cells']);
    $this->assertStringContainsString('never return only the last room as a proposal', $this->source('src/Service/EditorGm/EditorGmIntentParser.php'));
  }

  public function testWarningResolutionMutatesAndAppliesReturnedDungeonPlan(): void {
    $harness = $this->harness();
    $method = new \ReflectionMethod($harness, 'isDirectEditorMutationDirective');
    $this->assertTrue($method->invoke($harness, "Let's work through the warnings."));

    $source = $this->source('src/Service/EditorGm/EditorGmHarnessService.php');
    $this->assertStringContainsString("'apply_dungeon_commands'", $source);
    $this->assertStringContainsString('editor_execution_command_plan_invalid', $source);
    $this->assertStringContainsString('$definition->mutating' . "\n" . '      && $this->isDirectEditorMutationDirective($author_message)', $source);
    $this->assertStringContainsString('isDirectEditorMutationDirective($utterance)', $source);
    $this->assertStringContainsString('roomDistrictNavigationBridge', $source);
    $this->assertStringContainsString("'path_terrain' => 'water_shallow'", $source);
    $this->assertStringContainsString("'blocked_terrain' => 'wall'", $source);
    $harness = $this->source('src/Service/EditorGm/EditorGmHarnessService.php');
    $this->assertStringContainsString('$delegated_room_batch', $harness);
    $this->assertStringContainsString('task_queue_status', $harness);
  }

  /**
   * The live surface manifests exactly the declared toolset and command types.
   */
  public function testDungeonSurfaceManifest(): void {
    $harness = $this->harness();
    $this->assertSame(['room_editor', 'dungeon_editor', 'definition_editor', 'editor_suite'], $harness->surfaceIds());

    $manifest = $harness->manifest('dungeon_editor');
    $this->assertSame(DungeonEditorService::SUPPORTED_COMMANDS, $manifest['supported_command_types']);
    $this->assertSame(count(self::DUNGEON_TOOLS), $manifest['tool_count']);

    $names = [];
    $by_name = [];
    foreach ($manifest['families'] as $family => $definitions) {
      foreach ($definitions as $definition) {
        $names[] = $definition['name'];
        $by_name[$definition['name']] = $definition + ['family_key' => $family];
      }
    }
    sort($names);
    $expected = self::DUNGEON_TOOLS;
    sort($expected);
    $this->assertSame($expected, $names);

    foreach (['plan_dungeon_commands', 'plan_room_placement', 'plan_port_links', 'plan_district_building', 'preview_command_plan', 'plan_canonical_definition_patch'] as $planning) {
      $this->assertSame('planning', $by_name[$planning]['family_key']);
      $this->assertFalse($by_name[$planning]['mutating'], $planning . ' must be a proposal.');
    }
    $this->assertSame('planning', $by_name['generate_dungeon_layout']['family_key']);
    $this->assertFalse($by_name['generate_dungeon_layout']['mutating']);
    $this->assertTrue($by_name['apply_dungeon_commands']['mutating']);
    $this->assertSame('execution', $by_name['apply_dungeon_commands']['family_key']);
    $this->assertTrue($by_name['update_canonical_definition']['mutating']);

    foreach (['link_ports' => ['from', 'to', 'kind', 'direction', 'default_state'], 'place_room' => ['room_id', 'version_id', 'origin', 'rotation_steps']] as $type => $required) {
      $this->assertSame($required, $manifest['command_payload_contracts'][$type]);
    }

    $room = $harness->manifest('room_editor');
    $this->assertSame(RoomEditorGmSurface::SUPPORTED_COMMAND_TYPES, $room['supported_command_types']);
    $this->assertFalse($harness->surface('room_editor')->registry()->has('apply_dungeon_commands'));
    $this->assertFalse($harness->surface('dungeon_editor')->registry()->has('apply_room_commands'));
    $this->assertFalse($harness->surface('dungeon_editor')->registry()->has('publish_room_version'));
    $this->assertTrue($harness->surface('dungeon_editor')->registry()->has('publish_dungeon_version'));
    $this->assertTrue($harness->surface('dungeon_editor')->registry()->has('describe_publication_readiness'));
  }

  /**
   * A surface can only be driven through its own endpoint with its own id.
   */
  public function testSurfaceResolutionHardFails(): void {
    $harness = $this->harness();

    try {
      $harness->surface('campaign_editor');
      $this->fail('Unknown surface must be rejected.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('editor_gm_surface_unsupported:campaign_editor', $e->getMessage());
    }

    $draft_id = '11111111-1111-4111-8111-111111111111';
    $request = [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'room_editor', 'draft_id' => $draft_id, 'validation_profile' => 'editing'],
      'intent' => ['type' => 'tool_call', 'tool_name' => 'validate_draft', 'arguments' => []],
    ];
    try {
      $harness->handle('dungeon_editor', $draft_id, $request);
      $this->fail('Room envelope on the dungeon endpoint must be rejected.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('editor_gm_tool_id_surface_mismatch:room_editor', $e->getMessage());
    }

    $request['tool_context']['tool_id'] = 'dungeon_editor';
    $request['tool_context']['validation_profile'] = 'preview';
    try {
      $harness->handle('dungeon_editor', $draft_id, $request);
      $this->fail('The dungeon surface has no preview profile.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('validation_profile_invalid', $e->getMessage());
    }

    $request['tool_context']['validation_profile'] = 'editing';
    $request['intent']['type'] = 'natural_language';
    $request['intent']['utterance'] = 'seal the north hall';
    unset($request['intent']['tool_name'], $request['intent']['arguments']);
    $dungeon_editor = $this->createMock(DungeonEditorService::class);
    $dungeon_editor->method('getDraft')->willReturn([
      'draft_id' => $draft_id,
      'dungeon_id' => NULL,
      'base_version_id' => NULL,
      'revision' => 0,
      'status' => 'active',
      'dungeon' => ['name' => 'Blank', 'room_placements' => [], 'port_links' => [], 'regions' => []],
      'payload_hash' => '',
      'updated_at' => '',
    ]);
    $dungeon_editor->method('validateDraft')->willReturn(['profile' => 'editing', 'is_valid' => TRUE, 'findings' => [], 'counts' => ['error' => 0, 'warning' => 0, 'info' => 0]]);
    $parser = $this->parser();
    $harness = new EditorGmHarnessService([
      new DungeonEditorGmSurface($dungeon_editor, $this->createMock(CanonicalDefinitionService::class), $parser, new Php()),
    ], $parser);
    try {
      $harness->handle('dungeon_editor', $draft_id, $request);
      $this->fail('Without a model provider natural language must hard fail.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('editor_gm_intent_parser_unavailable', $e->getMessage());
    }

    $snapshot = $harness->describe('dungeon_editor', $draft_id);
    $this->assertSame('dungeon_editor', $snapshot['tool_id']);
    $this->assertSame('dungeon_editor', $snapshot['context_snapshot']['tool_id']);
    $this->assertFalse($snapshot['context_snapshot']['assistant']['natural_language_available']);
    $this->assertTrue($snapshot['context_snapshot']['assistant']['natural_language_may_mutate']);
    $this->assertSame('DungeonEditorService', $snapshot['context_snapshot']['authority_boundary']['mutation_gateway']);
  }

  /**
   * A tool registered for one surface cannot run against another's context.
   */
  public function testToolContextsDoNotCross(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $dungeon = new DungeonEditorGmToolContext('11111111-1111-4111-8111-111111111111', 'editing', $this->createMock(DungeonEditorService::class), $definitions);
    $this->assertSame('dungeon_editor', $dungeon->surfaceId());
    $this->assertSame($dungeon, DungeonEditorGmToolContext::of($dungeon));

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('editor_gm_context_surface_mismatch:dungeon_editor');
    RoomEditorGmToolContext::of($dungeon);
  }

  /**
   * Shared harness pieces hold no editor authority.
   */
  public function testSharedHarnessHoldsNoAuthority(): void {
    foreach ([
      'src/Service/EditorGm/EditorGmHarnessService.php',
      'src/Service/EditorGm/EditorGmIntentParser.php',
      'src/Service/EditorGm/EditorGmToolRegistry.php',
      'src/Controller/EditorGmController.php',
    ] as $relative) {
      $source = $this->source($relative);
      foreach (['RoomEditorService', 'DungeonEditorService', '$this->database', 'GameMasterSubsystemService', 'GmToolExecutionService', 'dc_campaign_'] as $forbidden) {
        $this->assertStringNotContainsString($forbidden, $source, $relative . ' must not reference ' . $forbidden);
      }
    }
    $this->assertStringNotContainsString('$this->registry', $this->source('src/Service/EditorGm/EditorGmIntentParser.php'), 'The parser is grounded per call on the surface registry.');

    $request = json_decode($this->source('config/schemas/editor_gm_request.schema.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(['room_editor', 'dungeon_editor', 'definition_editor', 'editor_suite', 'item_editor', 'institution_editor'], $request['properties']['tool_context']['properties']['tool_id']['enum']);
  }

}
