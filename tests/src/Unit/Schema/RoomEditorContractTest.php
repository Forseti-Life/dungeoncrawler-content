<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Schema;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Controller\RoomEditorController;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\RoomCommandRejectedException;
use Drupal\dungeoncrawler_content\Service\RoomEditorService;
use Drupal\dungeoncrawler_content\Service\TerrainGeneratorService;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Verifies the canonical Room Editor contract and authority boundaries.
 *
 * @group dungeoncrawler_content
 * @group room_editor
 */
class RoomEditorContractTest extends UnitTestCase {

  public function testBuildingShapePreviewProducesRevisionGuardedSafePlan(): void {
    $room = ['room_id' => 'street', 'room_type' => 'street', 'hexes' => [], 'placements' => [], 'entry_ports' => [], 'exit_ports' => []];
    for ($q = 0; $q <= 5; $q++) {
      for ($r = 0; $r <= 3; $r++) {
        $room['hexes'][] = ['q' => $q, 'r' => $r, 'terrain_type' => 'stone_floor'];
      }
    }
    $district = ['revision' => 7, 'kind' => 'district', 'placements' => [
      ['placement_id' => 'street', 'room_id' => 'street', 'resolved' => TRUE, 'origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0, 'room' => ['room_type' => 'street', 'hexes' => $room['hexes'], 'ports' => []]],
      ['placement_id' => 'house', 'room_id' => 'house', 'resolved' => TRUE, 'origin' => ['q' => 4, 'r' => 0], 'rotation_steps' => 0, 'room' => ['room_type' => 'room', 'hexes' => [['q' => 0, 'r' => 0]], 'ports' => [['q' => 0, 'r' => 0, 'edge' => 3]]]],
    ]];
    $editor = $this->createMock(RoomEditorService::class);
    $editor->method('getDraft')->willReturn(['revision' => 2, 'room' => $room]);
    $editor->method('describeDistrictDraft')->willReturn($district);
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('catalogEntry')->willReturn(['definition_version' => '1.0.0', 'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]]]);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\RoomEditorGmToolContext('draft', 'editing', $editor, $definitions);
    $result = (new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\PlaceShapeTool('place_line'))->execute([
      'family' => 'obstacle',
      'definition_id' => 'city_building_test',
      'district_draft_id' => 'district',
      'from_hex' => ['q' => 0, 'r' => 0],
      'to_hex' => ['q' => 3, 'r' => 0],
    ], $context);
    $this->assertSame(1, $result['infill_preview']['accepted_count']);
    $this->assertSame(3, $result['infill_preview']['rejected_count']);
    $step = $result['command_plan']['steps'][0];
    $this->assertSame('place_objects_bulk', $step['command_type']);
    $this->assertSame(7, $step['payload']['district_revision']);
    $this->assertSame('district', $step['payload']['district_draft_id']);
    $this->assertCount(1, $step['payload']['items']);
  }

  public function testPublishedRoomCanBeForkedWithoutReplacingExistingDraft(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options),
      $options
    );
    $db->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT PRIMARY KEY, published_version_id TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_room_versions} (version_id TEXT PRIMARY KEY, room_id TEXT, published_at INTEGER, room_payload TEXT, payload_hash TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_room_editor_drafts} (draft_id TEXT PRIMARY KEY, room_id TEXT, base_version_id TEXT, revision INTEGER, status TEXT, room_payload TEXT, payload_hash TEXT, created_by INTEGER, updated_by INTEGER, created_at INTEGER, updated_at INTEGER, published_version_id TEXT, active_owner_key TEXT UNIQUE)');
    $published = json_encode(['room_id' => 'room', 'name' => 'Published'], JSON_THROW_ON_ERROR);
    $db->insert('dungeoncrawler_content_rooms')->fields(['room_id' => 'room', 'published_version_id' => 'version'])->execute();
    $db->insert('dungeoncrawler_content_room_versions')->fields([
      'version_id' => 'version', 'room_id' => 'room', 'published_at' => 1,
      'room_payload' => $published, 'payload_hash' => hash('sha256', $published),
    ])->execute();
    $old = json_encode(['room_id' => 'room', 'name' => 'Existing work'], JSON_THROW_ON_ERROR);
    $db->insert('dungeoncrawler_content_room_editor_drafts')->fields([
      'draft_id' => 'old-draft', 'room_id' => 'room', 'base_version_id' => 'version', 'revision' => 3,
      'status' => 'active', 'room_payload' => $old, 'payload_hash' => hash('sha256', $old),
      'created_by' => 1, 'updated_by' => 1, 'created_at' => 1, 'updated_at' => 1, 'active_owner_key' => 'room:1',
    ])->execute();
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('new-draft');
    $service = new class($db, $account, $uuid, $this->createMock(CanonicalDefinitionService::class)) extends RoomEditorService {
      public function getDraft(string $draft_id): array {
        $row = $this->database->select('dungeoncrawler_content_room_editor_drafts', 'd')
          ->fields('d')->condition('draft_id', $draft_id)->execute()->fetchAssoc();
        return ['draft_id' => $draft_id, 'room' => json_decode($row['room_payload'], TRUE, 512, JSON_THROW_ON_ERROR)];
      }
    };
    $fork = $service->createDraft('room', NULL, TRUE);
    $this->assertSame('new-draft', $fork['draft_id']);
    $this->assertSame('Published', $fork['room']['name']);
    $this->assertSame($old, $db->select('dungeoncrawler_content_room_editor_drafts', 'd')
      ->fields('d', ['room_payload'])->condition('draft_id', 'old-draft')->execute()->fetchField());
  }

  public function testRoomBackLinkUsesItsDungeonParent(): void {
    $root = dirname(__DIR__, 4);
    $controller = (string) file_get_contents($root . '/src/Controller/RoomEditorController.php');
    $template = (string) file_get_contents($root . '/templates/room-editor.html.twig');

    $this->assertStringContainsString('parentDungeons', $controller);
    $this->assertStringContainsString("query->get('dungeon_id'", $controller);
    $this->assertStringContainsString("back_label = count(\$parent) === 1 ? 'Back to Dungeon Editor'", $controller);
    $this->assertStringContainsString('back_url: back_url', $template);
    $module = (string) file_get_contents($root . '/dungeoncrawler_content.module');
    $this->assertMatchesRegularExpression("/'room_editor'\\s*=>\\s*\\[.*?'back_url'\\s*=>\\s*NULL.*?'back_label'\\s*=>\\s*NULL/s", $module);
  }

  /**
   * Verifies every registered Room Editor schema is strict and readable.
   */
  public function testRoomEditorSchemasAreRegisteredAndStrict(): void {
    $module_root = dirname(__DIR__, 4);
    $registry = json_decode((string) file_get_contents($module_root . '/config/schemas/contract_registry.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $contracts = [
      'canonical_room_aggregate',
      'room_placement_instance',
      'placeable_object_definition',
      'room_editor_draft',
      'room_editor_command',
      'room_editor_command_result',
      'room_editor_validation_result',
      'room_editor_publication',
      'editor_gm_request',
      'editor_gm_response',
      'editor_gm_tool_definition',
      'editor_gm_command_plan',
    ];

    foreach ($contracts as $contract) {
      $this->assertArrayHasKey($contract, $registry['contracts']);
      $path = $module_root . '/config/schemas/' . $registry['contracts'][$contract]['schema'];
      $schema = json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame('http://json-schema.org/draft-07/schema#', $schema['$schema']);
      if (($schema['type'] ?? NULL) === 'object') {
        $this->assertFalse($schema['additionalProperties'], $contract . ' must reject undeclared top-level fields.');
      }
    }
  }

  /**
   * Verifies the aggregate limit and placement family contract.
   */
  public function testAggregateAndPlacementBoundsMatchArchitecture(): void {
    $schema_root = dirname(__DIR__, 4) . '/config/schemas/';
    $room = json_decode((string) file_get_contents($schema_root . 'canonical_room_aggregate.schema.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $placement = json_decode((string) file_get_contents($schema_root . 'room_placement_instance.schema.json'), TRUE, 512, JSON_THROW_ON_ERROR);

    $this->assertSame(1, $room['properties']['hexes']['minItems']);
    $this->assertSame('street', $room['if']['properties']['room_type']['const']);
    $this->assertSame(50000, $room['then']['properties']['hexes']['maxItems']);
    $this->assertSame(10000, $room['else']['properties']['hexes']['maxItems']);
    $this->assertSame(2500, $room['properties']['placements']['maxItems']);
    $this->assertSame(20, $room['properties']['entry_ports']['maxItems']);
    $this->assertSame(50, $room['properties']['exit_ports']['maxItems']);
    $this->assertSame(
      ['actor', 'item', 'obstacle', 'trap', 'hazard'],
      $placement['properties']['definition_ref']['properties']['family']['enum']
    );
  }

  /**
   * Verifies route permissions and campaign-runtime isolation.
   */
  public function testRoutesAreAuthenticatedAndServiceAvoidsCampaignTables(): void {
    $module_root = dirname(__DIR__, 4);
    $routes = Yaml::parseFile($module_root . '/dungeoncrawler_content.routing.yml');
    $this->assertSame(
      'TRUE',
      $routes['dungeoncrawler_content.room_editor']['requirements']['_user_is_logged_in']
    );
    $this->assertArrayNotHasKey('_permission', $routes['dungeoncrawler_content.room_editor']['requirements']);
    $this->assertArrayNotHasKey('_permission', $routes['dungeoncrawler_content.room_editor_publish']['requirements']);

    $service = (string) file_get_contents($module_root . '/src/Service/RoomEditorService.php');
    $this->assertStringNotContainsString('dc_campaign_districts', $service);
    $this->assertStringNotContainsString('dungeoncrawler_content_room_templates', $service);
  }

  /**
   * Verifies the editor GM harness routes, permissions, and authority boundary.
   *
   * The editor harness is a sibling of the runtime GM stack. It must never
   * reach campaign runtime authority, and the manual editor must never depend
   * on the harness in return.
   */
  public function testEditorGmHarnessIsScopedToTheEditorAuthority(): void {
    $module_root = dirname(__DIR__, 4);

    $routes = Yaml::parseFile($module_root . '/dungeoncrawler_content.routing.yml');
    foreach ([
      'dungeoncrawler_content.room_editor_gm_describe' => 'GET',
      'dungeoncrawler_content.room_editor_gm_execute' => 'POST',
    ] as $route_name => $method) {
      $this->assertArrayHasKey($route_name, $routes);
      $route = $routes[$route_name];
      $this->assertSame('/api/room-editor/drafts/{draft_id}/gm', $route['path']);
      $this->assertSame([$method], $route['methods']);
      $this->assertArrayNotHasKey('_permission', $route['requirements']);
      $this->assertSame('[0-9a-f-]{36}', $route['requirements']['draft_id']);
    }

    $services = Yaml::parseFile($module_root . '/dungeoncrawler_content.services.yml')['services'];
    $this->assertSame(
      [
        [
          '@dungeoncrawler_content.editor_gm_surface.room_editor',
          '@dungeoncrawler_content.editor_gm_surface.dungeon_editor',
          '@dungeoncrawler_content.editor_gm_surface.definition_editor',
          '@dungeoncrawler_content.editor_gm_surface.editor_suite',
          '@dungeoncrawler_content.editor_gm_surface.storyline_builder',
        ],
        '@dungeoncrawler_content.editor_gm_intent_parser',
        '@?ai_conversation.ai_api_service',
        '@logger.factory',
      ],
      $services['dungeoncrawler_content.editor_gm_harness']['arguments'],
      'The harness owns no editor authority of its own; every surface brings its own.'
    );
    $this->assertSame(
      [
        '@dungeoncrawler_content.room_editor',
        '@dungeoncrawler_content.canonical_definitions',
        '@dungeoncrawler_content.editor_gm_intent_parser',
        '@uuid',
        '@dungeoncrawler_content.editor_canonical_generation_plan',
      ],
      $services['dungeoncrawler_content.editor_gm_surface.room_editor']['arguments']
    );
    $this->assertSame(
      [
        '@?ai_conversation.ai_api_service',
        '@logger.factory',
      ],
      $services['dungeoncrawler_content.editor_gm_intent_parser']['arguments'],
      'The intent parser must treat the model provider as optional and hard fail without it, and must hold no toolset of its own.'
    );
    $this->assertSame(
      ['@database', '@current_user', '@uuid', '@dungeoncrawler_content.canonical_definitions'],
      $services['dungeoncrawler_content.room_editor']['arguments'],
      'RoomEditorService may depend only on storage, identity and the definition authority. It must never depend on the editor GM harness.'
    );

    foreach ([
      '/src/Service/EditorGm/EditorGmHarnessService.php',
      '/src/Service/EditorGm/EditorGmToolRegistry.php',
      '/src/Service/EditorGm/RoomEditorGmSurface.php',
      '/src/Controller/EditorGmController.php',
    ] as $relative_path) {
      $source = (string) file_get_contents($module_root . $relative_path);
      $this->assertStringNotContainsString('GameMasterSubsystemService', $source);
      $this->assertStringNotContainsString('GmToolExecutionService', $source);
      $this->assertStringNotContainsString('dc_campaign_', $source);
    }

    $this->assertFileDoesNotExist(
      $module_root . '/src/Service/EditorToolGmHarnessService.php',
      'Only one live editor GM entrypoint may exist.'
    );
  }

  /**
   * Verifies the assistant toolset covers every Room Editor command type.
   *
   * Tool parity is a hard requirement: anything the human can do through the
   * manual toolbar must be reachable by the assistant through the harness.
   */
  public function testEditorGmToolsetCoversEveryRoomEditorCommandType(): void {
    $module_root = dirname(__DIR__, 4);
    $command_schema = json_decode(
      (string) file_get_contents($module_root . '/config/schemas/room_editor_command.schema.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $surface_source = (string) file_get_contents($module_root . '/src/Service/EditorGm/RoomEditorGmSurface.php');
    $planning_source = (string) file_get_contents($module_root . '/src/Service/EditorGm/Tool/PlanRoomCommandsTool.php')
      . (string) file_get_contents($module_root . '/src/Service/EditorGm/EditorCanonicalGenerationPlanService.php');

    foreach ($command_schema['properties']['type']['enum'] as $type) {
      $this->assertStringContainsString(
        "'" . $type . "'",
        $surface_source,
        sprintf('Command type %s must be declared in the Room Editor surface toolset.', $type)
      );
      $this->assertStringContainsString(
        "'" . $type . "'",
        $planning_source,
        sprintf('Command type %s must be planned by a Room Editor planning tool.', $type)
      );
    }
    $this->assertStringContainsString(
      "'room_editor_command.schema.json'",
      $surface_source,
      'The Room Editor surface must ground payload contracts on the room command schema.'
    );

    foreach (glob($module_root . '/src/Service/EditorGm/Tool/*.php') as $tool_path) {
      $source = (string) file_get_contents($tool_path);
      $this->assertStringContainsString(
        'implements EditorGmToolInterface',
        $source,
        basename($tool_path) . ' must be a declared harness tool.'
      );
      $this->assertStringNotContainsString(
        '$this->database',
        $source,
        basename($tool_path) . ' must resolve all state through RoomEditorService.'
      );
    }
  }

  /**
   * Verifies planning tools cannot mutate and cannot bypass execution tools.
   *
   * Planning must stay a proposal step: plans are previewed through the
   * non-persisting simulation seam and only reach the draft through the
   * execution family.
   */
  public function testPlanningToolsAreNonMutatingProposals(): void {
    $module_root = dirname(__DIR__, 4);

    $service = (string) file_get_contents($module_root . '/src/Service/RoomEditorService.php');
    $this->assertStringContainsString(
      'public function simulateCommands(',
      $service,
      'Plan preview requires a non-persisting simulation seam.'
    );

    foreach ([
      'PlanRoomCommandsTool',
      'PreviewCommandPlanTool',
      'PlanCanonicalDefinitionPatchTool',
      'GenerateCanonicalDefinitionTool',
    ] as $class) {
      $source = (string) file_get_contents($module_root . '/src/Service/EditorGm/Tool/' . $class . '.php');
      $this->assertStringContainsString('FAMILY_PLANNING', $source, $class . ' must declare the planning family.');
      foreach (['applyCommand(', 'saveDefinition(', 'publish(', 'createDraft('] as $mutator) {
        $this->assertStringNotContainsString(
          '->' . $mutator,
          $source,
          $class . ' must not call the mutating method ' . $mutator
        );
      }
    }

    $surface_source = (string) file_get_contents($module_root . '/src/Service/EditorGm/RoomEditorGmSurface.php');
    foreach ([
      'DescribeCanonicalDefinitionSchemaTool',
      'LoadCanonicalDefinitionTool',
      'ValidateCanonicalDefinitionTool',
      'GenerateCanonicalDefinitionTool',
      'PlanCanonicalDefinitionPatchTool',
      'CreateCanonicalDefinitionTool',
      'UpdateCanonicalDefinitionTool',
    ] as $canonical_tool_class) {
      $this->assertStringContainsString(
        'new ' . $canonical_tool_class . '(',
        $surface_source,
        sprintf('Canonical library tool %s must be registered on the Room Editor GM surface.', $canonical_tool_class)
      );
    }

    $plan_schema = json_decode(
      (string) file_get_contents($module_root . '/config/schemas/editor_gm_command_plan.schema.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $command_schema = json_decode(
      (string) file_get_contents($module_root . '/config/schemas/room_editor_command.schema.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $dungeon_schema = json_decode(
      (string) file_get_contents($module_root . '/config/schemas/dungeon_editor_command.schema.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $plan_types = $plan_schema['$defs']['step']['properties']['command_type']['enum'];
    $this->assertSame(array_values(array_unique($plan_types)), $plan_types, 'Plan command types must not repeat.');
    $expected = array_values(array_unique(array_merge($command_schema['properties']['type']['enum'], $dungeon_schema['properties']['type']['enum'])));
    sort($expected);
    $actual = $plan_types;
    sort($actual);
    $this->assertSame(
      $expected,
      $actual,
      'Planned steps must be constrained to exactly the union of real Room Editor and Dungeon Editor command types.'
    );
    $this->assertStringContainsString(
      'editor_gm_command_plan_type_unsupported',
      (string) file_get_contents($module_root . '/src/Service/EditorGm/EditorGmHarnessService.php'),
      'The harness must narrow each plan to the command types of the surface that produced it.'
    );
  }

  /**
   * Verifies natural language may read and propose, but never mutate.
   */
  public function testNaturalLanguageIntentCannotMutate(): void {
    $module_root = dirname(__DIR__, 4);

    $request = json_decode(
      (string) file_get_contents($module_root . '/config/schemas/editor_gm_request.schema.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $variants = [];
    foreach ($request['properties']['intent']['oneOf'] as $variant) {
      $variants[$variant['properties']['type']['const']] = $variant;
    }
    $this->assertSame(['tool_call', 'natural_language'], array_keys($variants));
    $this->assertSame(['type', 'tool_name', 'arguments'], $variants['tool_call']['required']);
    $this->assertSame(['type', 'utterance'], $variants['natural_language']['required']);
    foreach ($variants as $variant) {
      $this->assertFalse($variant['additionalProperties']);
    }

    $response = json_decode(
      (string) file_get_contents($module_root . '/config/schemas/editor_gm_response.schema.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $this->assertContains('editor_intent_proposal', $response['properties']['route_family']['enum']);

    $harness = (string) file_get_contents($module_root . '/src/Service/EditorGm/EditorGmHarnessService.php');
    $this->assertStringContainsString('private function handleUtterance(', $harness);
    $this->assertMatchesRegularExpression(
      '/if \(!\$definition->mutating\) \{\s*return \$this->executeTool\(/',
      $harness,
      'Utterances may only execute non-mutating tools directly.'
    );
    $this->assertStringContainsString("'requires_approval' => TRUE", $harness);

    $parser = (string) file_get_contents($module_root . '/src/Service/EditorGm/EditorGmIntentParser.php');
    foreach ([
      'editor_gm_intent_parser_unavailable',
      'editor_gm_intent_model_failed',
      'editor_gm_intent_tool_unsupported',
    ] as $failure_code) {
      $this->assertStringContainsString($failure_code, $parser, 'The parser must hard fail rather than guess.');
    }
    foreach (['@dungeoncrawler_content.room_editor', 'RoomEditorService'] as $forbidden) {
      $this->assertStringNotContainsString(
        $forbidden,
        $parser,
        'The intent parser must not hold any mutation authority.'
      );
    }
  }

  /**
   * The validator interprets port edges instead of merely range checking them.
   *
   * Every one of the 117 legacy ports was authored with edge 0 because the
   * field was never interpreted. The rule below is what makes the field mean
   * something, and it must resolve direction through the single geometry
   * authority rather than a private copy of the edge table.
   */
  public function testValidatorEnforcesPortEdgeFacesTheBoundary(): void {
    $service = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Service/RoomEditorService.php');
    $this->assertStringContainsString("'port_edge_not_boundary'", $service);
    $this->assertStringContainsString('RoomPlacementTransformer::neighbor(', $service);
    $this->assertStringNotContainsString('EDGE_DIRECTIONS = ', $service, 'EDGE_DIRECTIONS has exactly one home.');
  }

  public function testRoomEditorExposesAndSavesCanonicalMetadata(): void {
    $template = (string) file_get_contents(dirname(__DIR__, 4) . '/templates/room-editor.html.twig');
    $shell = (string) file_get_contents(dirname(__DIR__, 4) . '/js/v2/editor/RoomEditorShell.js');

    foreach ([
      'data-room-editor-meta="description"',
      'data-room-editor-meta="size_category"',
      'data-room-editor-meta="terrain_type"',
      'data-room-editor-meta="lighting_level"',
      'data-room-editor-meta="ceiling_height_ft"',
      'data-room-editor-meta="safe_for_rest"',
    ] as $field) {
      $this->assertStringContainsString($field, $template);
    }
    $this->assertStringContainsString('_saveRoomMetadata()', $shell);
    $this->assertStringContainsString("changes: {", $shell);
    $this->assertStringContainsString("ceiling_height_ft: numberOrNull('ceiling_height_ft')", $shell);
  }

  /**
   * Commands may repair legacy findings but may not introduce new ones.
   */
  public function testRoomEditorCommandContractAllowsOnlyPreExistingErrors(): void {
    $service = $this->roomEditorService();
    $assert_no_new_errors = new \ReflectionMethod(RoomEditorService::class, 'assertNoIntroducedValidationErrors');
    $assert_no_new_errors->setAccessible(TRUE);

    $legacy = $this->legacyRoomWithTwoBadPortEdges();
    $this->assertSame(
      ['port_edge_not_boundary', 'port_edge_not_boundary'],
      array_column($service->validateAggregate($legacy)['findings'], 'code')
    );

    $one_fixed = $legacy;
    $one_fixed['entry_ports'][0]['edge'] = 3;
    $assert_no_new_errors->invoke($service, $legacy, $one_fixed);
    $this->assertSame(['port_edge_not_boundary'], array_column($service->validateAggregate($one_fixed)['findings'], 'code'));

    $both_fixed = $one_fixed;
    $both_fixed['exit_ports'][0]['edge'] = 0;
    $assert_no_new_errors->invoke($service, $one_fixed, $both_fixed);
    $this->assertSame([], $service->validateAggregate($both_fixed)['findings']);

    $introduced = $both_fixed;
    $introduced['entry_ports'][0]['edge'] = 0;
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('port_edge_not_boundary');
    $assert_no_new_errors->invoke($service, $both_fixed, $introduced);
  }

  /**
   * A repair is rejected when it adds a different validation error.
   */
  public function testRoomEditorCommandContractRejectsRepairThatBreaksAnotherField(): void {
    $service = $this->roomEditorService();
    $assert_no_new_errors = new \ReflectionMethod(RoomEditorService::class, 'assertNoIntroducedValidationErrors');
    $assert_no_new_errors->setAccessible(TRUE);

    $legacy = $this->legacyRoomWithTwoBadPortEdges();
    $changed = $legacy;
    $changed['entry_ports'][0]['edge'] = 3;
    $changed['name'] = '';

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('room_name_invalid');
    $assert_no_new_errors->invoke($service, $legacy, $changed);
  }

  public function testRejectedRoomCommandReturnsValidationFindings(): void {
    $service = $this->roomEditorService();
    $assert_no_new_errors = new \ReflectionMethod(RoomEditorService::class, 'assertNoIntroducedValidationErrors');
    $assert_no_new_errors->setAccessible(TRUE);
    $before = $this->legacyRoomWithTwoBadPortEdges();
    $after = $before;
    $after['name'] = '';

    try {
      $assert_no_new_errors->invoke($service, $before, $after);
      $this->fail('Expected the invalid room command to be rejected.');
    }
    catch (RoomCommandRejectedException $exception) {
      $this->assertSame('room_name_invalid', $exception->getMessage());
      $this->assertSame('room_name_invalid', $exception->getFindings()[0]['code']);
      $this->assertSame('/name', $exception->getFindings()[0]['path']);

      $controller = (new \ReflectionClass(RoomEditorController::class))->newInstanceWithoutConstructor();
      $error_response = new \ReflectionMethod(RoomEditorController::class, 'errorResponse');
      $error_response->setAccessible(TRUE);
      $response = $error_response->invoke($controller, $exception);
      $payload = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);

      $this->assertSame(422, $response->getStatusCode());
      $this->assertSame($exception->getFindings(), $payload['error']['findings']);
    }
  }

  public function testTerrainCommandCanUpdateHexLighting(): void {
    $service = $this->roomEditorService();
    $mutate = new \ReflectionMethod(RoomEditorService::class, 'mutate');
    $room = $this->legacyRoomWithTwoBadPortEdges();
    $hex = $room['hexes'][0];
    $hex['lighting'] = 'darkness';
    $room['hexes'][0] = $hex;
    $updated = $mutate->invoke($service, $room, 'set_hex_terrain', [
      'hex' => ['q' => $hex['q'], 'r' => $hex['r'], 'lighting' => 'bright_light'],
      'terrain_type' => $hex['terrain_type'],
    ], 'draft');
    $this->assertSame('bright_light', $updated['hexes'][0]['lighting']);
  }

  public function testGrassTerrainIsCanonicalAndPassable(): void {
    $service = $this->roomEditorService();
    $room = $this->legacyRoomWithTwoBadPortEdges();
    $room['hexes'][0]['terrain_type'] = 'grass';
    $validation = $service->validateAggregate($room);
    $terrain_findings = array_filter(
      $validation['findings'],
      static fn(array $finding): bool => in_array($finding['code'], ['terrain_type_invalid', 'room_terrain_invalid'], TRUE),
    );
    $this->assertSame([], array_values($terrain_findings));
    $properties = (new TerrainGeneratorService())->getTerrainProperties('grass');
    $this->assertTrue($properties['passable']);
    $this->assertFalse($properties['difficult_terrain']);
  }

  public function testGenericStairsTerrainUsesElevationDerivedDirection(): void {
    $service = $this->roomEditorService();
    $room = $this->legacyRoomWithTwoBadPortEdges();
    $shell = (string) file_get_contents(dirname(__DIR__, 4) . '/js/v2/editor/RoomEditorShell.js');
    $this->assertStringContainsString('Stairs (slope from adjacent elevations)', $shell);
    $this->assertStringContainsString('No platform (neither floor)', $shell);
    $this->assertStringContainsString('Open Air (20+ ft fall)', $shell);
    foreach (['stairs', 'stairs_up', 'stairs_down', 'noplatform', 'open_air'] as $terrain) {
      $candidate = $room;
      $candidate['hexes'][0]['terrain_type'] = $terrain;
      $validation = $service->validateAggregate($candidate);
      $terrain_findings = array_filter(
        $validation['findings'],
        static fn(array $finding): bool => in_array($finding['code'], ['terrain_type_invalid', 'room_terrain_invalid'], TRUE),
      );
      $this->assertSame([], array_values($terrain_findings), sprintf('%s must be a canonical terrain type.', $terrain));
    }
    $room['hexes'][0]['terrain_type'] = 'stairs_custom';
    $validation = $service->validateAggregate($room);
    $this->assertContains('terrain_type_invalid', array_column($validation['findings'], 'code'));

    foreach (['upstair', 'bottomstair'] as $legacy_direction) {
      $room['hexes'][0]['terrain_type'] = $legacy_direction;
      $validation = $service->validateAggregate($room);
      $this->assertContains('terrain_type_invalid', array_column($validation['findings'], 'code'));
    }
  }

  /**
   * Collision checks include rotated non-anchor cells.
   */
  public function testSolidPlacementCollisionChecksRotatedFootprint(): void {
    $service = $this->roomEditorService();
    $collision = new \ReflectionMethod(RoomEditorService::class, 'assertPlacementFits');
    $room = ['hexes' => [
      ['q' => 10, 'r' => 20, 'terrain_type' => 'stone_floor'],
      ['q' => 10, 'r' => 21, 'terrain_type' => 'stone_floor'],
      ['q' => 11, 'r' => 20, 'terrain_type' => 'stone_floor'],
    ], 'placements' => [[
      'instance_id' => 'building',
      'definition_ref' => ['family' => 'obstacle'],
      'anchor_hex' => ['q' => 10, 'r' => 20],
      'facing' => 1,
      'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
    ]]];
    $candidate = [
      'definition_ref' => ['family' => 'actor'],
      'anchor_hex' => ['q' => 10, 'r' => 21],
      'facing' => 0,
    ];
    $collision->invoke($service, $room, $candidate, 'building');
    $candidate['anchor_hex'] = ['q' => 11, 'r' => 20];
    $collision->invoke($service, $room, $candidate, NULL);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('placement_collision');
    $candidate['anchor_hex'] = ['q' => 10, 'r' => 21];
    $collision->invoke($service, $room, $candidate, NULL);
  }

  /**
   * Failed bulk moves remain obstacles to other moves.
   */
  public function testBulkMoveRechecksRejectedObjectsOriginalFootprints(): void {
    $room = $this->legacyRoomWithTwoBadPortEdges();
    $room['entry_ports'] = $room['exit_ports'] = [];
    foreach ([2, 3, 4, 5] as $q) {
      $room['hexes'][] = ['q' => $q, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'];
    }
    foreach ([0, 2] as $q) {
      $room['placements'][] = [
        'instance_id' => 'building-' . $q,
        'definition_ref' => ['family' => 'obstacle', 'definition_id' => 'building', 'version' => '1.0.0'],
        'anchor_hex' => ['q' => $q, 'r' => 0],
        'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
        'facing' => 0,
      ];
    }
    $move = new \ReflectionMethod(RoomEditorService::class, 'mutate');
    $shifted = $move->invoke($this->roomEditorService(), $room, 'move_objects_bulk', [
      'operation_id' => '1277c479-0fe1-40c6-8de8-066b9ead1d97',
      'items' => [
        ['instance_id' => 'building-0', 'anchor_hex' => ['q' => 1, 'r' => 0]],
        ['instance_id' => 'building-2', 'anchor_hex' => ['q' => 3, 'r' => 0]],
      ],
    ], 'draft');
    $this->assertSame([1, 3], array_column(array_column($shifted['placements'], 'anchor_hex'), 'q'));
    $result = $move->invoke($this->roomEditorService(), $room, 'move_objects_bulk', [
      'operation_id' => '1277c479-0fe1-40c6-8de8-066b9ead1d97',
      'items' => [
        ['instance_id' => 'building-0', 'anchor_hex' => ['q' => 2, 'r' => 0]],
        ['instance_id' => 'building-2', 'anchor_hex' => ['q' => 5, 'r' => 0]],
      ],
    ], 'draft');
    $this->assertSame($room['placements'], $result['placements']);
    $this->assertSame(['hex_blocked_by_object', 'hex_not_in_room'], array_column($result['metadata']['placement_gaps'], 'reason'));
  }

  /**
   * Bulk placement considers all cells of an existing solid object.
   */
  public function testBulkPlacementRespectsEntireExistingFootprint(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('definitionExists')->willReturn(TRUE);
    $definitions->method('catalogEntry')->willReturn([
      'definition_version' => '1.0.0',
      'footprint' => [['q' => 0, 'r' => 0]],
    ]);
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('3277c479-0fe1-40c6-8de8-066b9ead1d97');
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $uuid,
      $definitions,
    );
    $room = $this->legacyRoomWithTwoBadPortEdges();
    $room['entry_ports'] = $room['exit_ports'] = [];
    $room['hexes'][] = ['q' => 2, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'];
    $definition = ['family' => 'obstacle', 'definition_id' => 'building', 'version' => '1.0.0'];
    $room['placements'][] = [
      'instance_id' => 'building',
      'definition_ref' => $definition,
      'anchor_hex' => ['q' => 0, 'r' => 0],
      'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
      'facing' => 0,
    ];
    $mutate = new \ReflectionMethod(RoomEditorService::class, 'mutate');
    $result = $mutate->invoke($service, $room, 'place_objects_bulk', [
      'operation_id' => '1277c479-0fe1-40c6-8de8-066b9ead1d97',
      'items' => [
        ['definition_ref' => $definition, 'anchor_hex' => ['q' => 1, 'r' => 0]],
        ['definition_ref' => $definition, 'anchor_hex' => ['q' => 2, 'r' => 0], 'instance_id' => '2277c479-0fe1-40c6-8de8-066b9ead1d97'],
      ],
    ], 'draft');
    $this->assertCount(2, $result['placements']);
    $this->assertSame(['q' => 2, 'r' => 0], $result['placements'][1]['anchor_hex']);
    $this->assertSame('hex_blocked_by_object', $result['metadata']['placement_gaps'][0]['reason']);
  }

  /**
   * Canonical large shapes are placed as one object and checked as a whole.
   */
  public function testRoomScaleDefinitionPlacementUsesFullFootprint(): void {
    $definition = \Drupal\dungeoncrawler_content\Service\CityBuildingCatalog::definitions()[2];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('definitionExists')->willReturn(TRUE);
    $definitions->method('catalogEntry')->willReturn([
      'definition_version' => '1.0.0',
      'footprint' => $definition['footprint'],
    ]);
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );
    $room = $this->legacyRoomWithTwoBadPortEdges();
    $room['entry_ports'] = $room['exit_ports'] = [];
    $room['hexes'] = [];
    for ($q = 0; $q < 8; $q++) {
      for ($r = 0; $r < 8; $r++) {
        $room['hexes'][] = ['q' => $q, 'r' => $r, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'];
      }
    }
    $mutate = new \ReflectionMethod(RoomEditorService::class, 'mutate');
    $payload = [
      'instance_id' => '1277c479-0fe1-40c6-8de8-066b9ead1d97',
      'definition_ref' => ['family' => 'obstacle', 'definition_id' => $definition['object_id'], 'version' => '1.0.0'],
      'anchor_hex' => ['q' => 1, 'r' => 1],
    ];
    $placed = $mutate->invoke($service, $room, 'place_object', $payload, 'draft');
    $this->assertSame($definition['footprint'], $placed['placements'][0]['footprint']);
    $this->assertCount(30, $placed['placements'][0]['footprint']);
    $payload['anchor_hex'] = ['q' => 4, 'r' => 1];
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('placement_outside_room');
    $mutate->invoke($service, $room, 'place_object', $payload, 'draft');
  }

  public function testLadderAndRopeItemsUseTheExistingPlacementPathOnStairTerrain(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('definitionExists')->willReturn(TRUE);
    $definitions->method('catalogEntry')->willReturn([
      'definition_version' => '1.0.0',
      'footprint' => [['q' => 0, 'r' => 0]],
    ]);
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturnOnConsecutiveCalls(
      '3277c479-0fe1-40c6-8de8-066b9ead1d97',
      '4277c479-0fe1-40c6-8de8-066b9ead1d97',
    );
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $uuid,
      $definitions,
    );
    $room = $this->legacyRoomWithTwoBadPortEdges();
    $room['entry_ports'] = $room['exit_ports'] = [];
    $room['hexes'][0]['terrain_type'] = 'stairs_down';
    $room['hexes'][] = ['q' => 2, 'r' => 0, 'terrain_type' => 'stairs_up', 'elevation_ft' => 0, 'lighting' => 'bright_light'];
    $mutate = new \ReflectionMethod(RoomEditorService::class, 'mutate');

    foreach (['rope', 'ladder'] as $index => $definition_id) {
      $room = $mutate->invoke($service, $room, 'place_object', [
        'definition_ref' => ['family' => 'item', 'definition_id' => $definition_id, 'version' => '1.0.0'],
        'anchor_hex' => ['q' => $index * 2, 'r' => 0],
      ], 'draft');
    }

    $this->assertSame(['rope', 'ladder'], array_column(array_column($room['placements'], 'definition_ref'), 'definition_id'));
    $terrain_by_coordinate = [];
    foreach ($room['hexes'] as $hex) {
      $terrain_by_coordinate[$hex['q'] . ':' . $hex['r']] = $hex['terrain_type'];
    }
    $this->assertSame('stairs_down', $terrain_by_coordinate['0:0']);
    $this->assertSame('stairs_up', $terrain_by_coordinate['2:0']);
  }

  /**
   * Moving and rotating a footprint cannot take it outside the room.
   */
  public function testMovingAndRotatingChecksEveryFootprintHex(): void {
    $room = $this->legacyRoomWithTwoBadPortEdges();
    $room['entry_ports'] = $room['exit_ports'] = [];
    $room['hexes'][] = ['q' => 2, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'];
    $room['placements'][] = [
      'instance_id' => 'building',
      'definition_ref' => ['family' => 'obstacle'],
      'anchor_hex' => ['q' => 0, 'r' => 0],
      'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
      'facing' => 0,
    ];
    $move = new \ReflectionMethod(RoomEditorService::class, 'mutate');
    $moved = $move->invoke($this->roomEditorService(), $room, 'move_object', [
      'instance_id' => 'building',
      'anchor_hex' => ['q' => 1, 'r' => 0],
    ], 'draft');
    $this->assertSame(['q' => 1, 'r' => 0], $moved['placements'][0]['anchor_hex']);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('placement_outside_room');
    $move->invoke($this->roomEditorService(), $room, 'rotate_object', ['instance_id' => 'building', 'facing' => 1], 'draft');
  }

  /**
   * Hex removal cannot cut a cell out of an object.
   */
  public function testRemovingNonAnchorFootprintHexIsRejected(): void {
    $room = $this->legacyRoomWithTwoBadPortEdges();
    $room['entry_ports'] = $room['exit_ports'] = [];
    $room['placements'][] = [
      'anchor_hex' => ['q' => 0, 'r' => 0],
      'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
      'facing' => 0,
    ];
    $mutate = new \ReflectionMethod(RoomEditorService::class, 'mutate');
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('hex_has_placements');
    $mutate->invoke($this->roomEditorService(), $room, 'remove_hex', ['hex' => ['q' => 1, 'r' => 0]], 'draft');
  }

  /**
   * Aggregate validation catches overlapping and out-of-bounds cells.
   */
  public function testAggregateDetectsFootprintOverlapAndOutOfBounds(): void {
    $room = $this->legacyRoomWithTwoBadPortEdges();
    $room['placements'] = [
      [
        'instance_id' => '1277c479-0fe1-40c6-8de8-066b9ead1d97',
        'definition_ref' => ['family' => 'obstacle', 'definition_id' => 'building', 'version' => '1.0.0'],
        'room_id' => 'contract_room',
        'anchor_hex' => ['q' => 0, 'r' => 0],
        'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
        'facing' => 0,
        'elevation_ft' => 0,
      ],
      [
        'instance_id' => '2277c479-0fe1-40c6-8de8-066b9ead1d97',
        'definition_ref' => ['family' => 'obstacle', 'definition_id' => 'building', 'version' => '1.0.0'],
        'room_id' => 'contract_room',
        'anchor_hex' => ['q' => 1, 'r' => 0],
        'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
        'facing' => 0,
        'elevation_ft' => 0,
      ],
    ];
    $findings = array_column($this->roomEditorService()->validateAggregate($room)['findings'], 'code');
    $this->assertContains('placement_collision', $findings);
    $this->assertContains('placement_outside_room', $findings);
  }

  /**
   * Shrink previews protect every cell of an object.
   */
  public function testShrinkPreviewRejectsNonAnchorFootprintHex(): void {
    $tool = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\PlanRoomCommandsTool();
    $method = new \ReflectionMethod($tool, 'planShrinkFootprint');
    $room = $this->legacyRoomWithTwoBadPortEdges();
    $room['entry_ports'] = $room['exit_ports'] = [];
    $room['placements'][] = [
      'anchor_hex' => ['q' => 0, 'r' => 0],
      'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
      'facing' => 0,
    ];
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('hex_has_placements:1,0');
    $method->invoke($tool, ['hexes' => [['q' => 1, 'r' => 0]]], $room);
  }

  public function testReplacingAnObjectDiscardsItsOldDefinitionSnapshot(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('definitionExists')->willReturn(TRUE);
    $definitions->method('catalogEntry')->willReturn([
      'definition_version' => '1.0.0',
      'footprint' => [['q' => 0, 'r' => 0]],
    ]);
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );
    $room = $this->legacyRoomWithTwoBadPortEdges();
    $id = '1277c479-0fe1-40c6-8de8-066b9ead1d97';
    $room['placements'][] = [
      'instance_id' => $id,
      'definition_ref' => ['family' => 'obstacle', 'definition_id' => 'old', 'version' => '1.0.0'],
      'definition_snapshot' => ['definition_id' => 'old'],
      'anchor_hex' => ['q' => 0, 'r' => 0],
      'footprint' => [['q' => 0, 'r' => 0]],
      'facing' => 0,
    ];
    $mutate = new \ReflectionMethod(RoomEditorService::class, 'mutate');
    $updated = $mutate->invoke($service, $room, 'replace_objects_bulk', [
      'instance_ids' => [$id],
      'definition_ref' => ['family' => 'obstacle', 'definition_id' => 'new', 'version' => '1.0.0'],
    ], 'draft');
    $this->assertSame('new', $updated['placements'][0]['definition_ref']['definition_id']);
    $this->assertArrayNotHasKey('definition_snapshot', $updated['placements'][0]);
  }

  public function testBulkHexRemovalMatchesSingleCommandsAndRejectsUnsafeTargets(): void {
    $service = $this->roomEditorService();
    $mutate = new \ReflectionMethod(RoomEditorService::class, 'mutate');
    $room = $this->legacyRoomWithTwoBadPortEdges();
    foreach ([2, 3, 4] as $q) {
      $room['hexes'][] = ['q' => $q, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'];
    }
    $room['placements'][] = [
      'anchor_hex' => ['q' => 4, 'r' => 0],
      'footprint' => [['q' => 0, 'r' => 0]],
      'facing' => 0,
    ];
    $hexes = [['q' => 2, 'r' => 0], ['q' => 3, 'r' => 0]];
    $batch = $mutate->invoke($service, $room, 'remove_hexes', ['hexes' => $hexes], 'draft');
    $single = $room;
    foreach ($hexes as $hex) {
      $single = $mutate->invoke($service, $single, 'remove_hex', ['hex' => $hex], 'draft');
    }
    $this->assertSame($single, $batch);
    $legacy = $room;
    $legacy['hexes'][] = $room['hexes'][2];
    $legacy['hexes'][] = NULL;
    $repaired = $mutate->invoke($service, $legacy, 'remove_hex', ['hex' => $hexes[0]], 'draft');
    $this->assertCount(count($legacy['hexes']) - 1, $repaired['hexes']);
    $this->assertContains($room['hexes'][2], $repaired['hexes']);
    $this->assertContains(NULL, $repaired['hexes']);
    foreach ([
      [[['q' => 2, 'r' => 0], ['q' => 9, 'r' => 0]], 'hex_not_found'],
      [[['q' => 2, 'r' => 0], ['q' => 2, 'r' => 0]], 'hex_duplicate'],
      [[['q' => 2, 'r' => 0], ['q' => 0, 'r' => 0]], 'hex_has_ports'],
      [[['q' => 2, 'r' => 0], ['q' => 4, 'r' => 0]], 'hex_has_placements'],
      [[['q' => 2, 'r' => '0']], 'hex_coordinate_invalid'],
      [[], 'hexes_list_invalid'],
    ] as [$targets, $error]) {
      try {
        $mutate->invoke($service, $room, 'remove_hexes', ['hexes' => $targets], 'draft');
        $this->fail("Expected $error.");
      }
      catch (\InvalidArgumentException|\DomainException $exception) {
        $this->assertSame($error, $exception->getMessage());
      }
    }
  }

  public function testBulkShrinkPlanningChunksLargeSelections(): void {
    $tool = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\PlanRoomCommandsTool();
    $method = new \ReflectionMethod($tool, 'planShrinkFootprint');
    $hexes = [];
    for ($q = 0; $q <= 5000; $q++) {
      $hexes[] = ['q' => $q, 'r' => 0];
    }
    $steps = $method->invoke($tool, ['hexes' => $hexes], [
      'hexes' => $hexes, 'placements' => [], 'entry_ports' => [], 'exit_ports' => [],
    ]);
    $this->assertSame(['remove_hexes', 'remove_hexes'], array_column($steps, 'command_type'));
    $this->assertCount(5000, $steps[0]['payload']['hexes']);
    $this->assertCount(1, $steps[1]['payload']['hexes']);
  }

  /**
   * Simulation is pinned to the same introduced-error rule as applyCommand().
   */
  public function testRoomEditorSimulationUsesApplyCommandValidationContract(): void {
    $service = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Service/RoomEditorService.php');
    $this->assertMatchesRegularExpression(
      '/public function applyCommand\(.*?assertNoIntroducedValidationErrors/s',
      $service
    );
    $this->assertMatchesRegularExpression(
      '/public function simulateCommands\(.*?assertNoIntroducedValidationErrors/s',
      $service
    );
  }

  /**
   * Verifies fresh installs and update paths define all persistence.
   */
  public function testInstallDefinesRoomEditorPersistenceAndUpdates(): void {
    $install = (string) file_get_contents(dirname(__DIR__, 4) . '/dungeoncrawler_content.install');
    foreach ([
      'dungeoncrawler_content_room_versions',
      'dungeoncrawler_content_room_editor_drafts',
      'dungeoncrawler_content_room_editor_commands',
      'dungeoncrawler_content_update_10189',
      'dungeoncrawler_content_update_10190',
      'dungeoncrawler_content_update_10191',
      'dungeoncrawler_content_update_10192',
      'dungeoncrawler_content_update_10268',
    ] as $needle) {
      $this->assertStringContainsString($needle, $install);
    }
  }

  /**
   * Verifies every Room Editor command can be planned via PlanRoomCommandsTool.
   */
  public function testPlanRoomCommandsToolPlansAllCommandTypes(): void {
    $room_editor = $this->createMock(RoomEditorService::class);
    $room_editor->method('getDraft')->willReturn([
      'draft_id' => '11111111-1111-4111-8111-111111111111',
      'room_id' => 'contract_room',
      'revision' => 3,
      'status' => 'active',
      'room' => [
        'schema_version' => 'canonical-room-v1',
        'room_id' => 'contract_room',
        'name' => 'Contract Room',
        'description' => 'A contract test room.',
        'room_type' => 'chamber',
        'size_category' => 'small',
        'hexes' => [
          ['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
          ['q' => 1, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
          ['q' => 2, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
          ['q' => 3, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
        ],
        'terrain' => ['type' => 'stone_floor'],
        'lighting' => ['level' => 'bright_light', 'light_sources' => []],
        'entry_ports' => [
          ['port_id' => 'entry-default', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 3, 'label' => 'Default Entry', 'arrival_facing' => 0, 'is_default' => TRUE, 'tags' => []],
          ['port_id' => 'entry-secondary', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 4, 'label' => 'Side Entry', 'arrival_facing' => 1, 'is_default' => FALSE, 'tags' => []],
        ],
        'exit_ports' => [
          ['port_id' => 'exit-east', 'hex' => ['q' => 1, 'r' => 0], 'edge' => 0, 'label' => 'East Door', 'kind' => 'door', 'direction' => 'bidirectional', 'default_state' => 'open', 'destination_hint' => NULL, 'linked_placement_id' => NULL, 'requirements' => [], 'tags' => []],
        ],
        'placements' => [
          [
            'instance_id' => '22222222-2222-4222-8222-222222222222',
            'definition_ref' => ['family' => 'actor', 'definition_id' => 'npc_tavern_keeper', 'version' => '1.0.0'],
            'anchor_hex' => ['q' => 0, 'r' => 0],
            'footprint' => [['q' => 0, 'r' => 0]],
            'facing' => 0,
            'elevation_ft' => 0,
            'overrides' => [],
          ],
        ],
        'environmental_effects' => [],
        'gameplay_defaults' => ['safe_for_rest' => FALSE, 'visibility' => 'visible'],
        'metadata' => ['tags' => [], 'provenance' => ['source' => 'contract-test']],
      ],
    ]);
    $room_editor->method('validateDraft')->willReturn([
      'is_valid' => TRUE,
      'profile' => 'editing',
      'findings' => [],
      'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
    ]);
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\RoomEditorGmToolContext(
      '11111111-1111-4111-8111-111111111111',
      'editing',
      $room_editor,
      $this->createMock(CanonicalDefinitionService::class),
    );
    $tool = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\PlanRoomCommandsTool();

    $cases = [
      ['goal' => 'set_metadata', 'parameters' => ['name' => 'Renamed Room'], 'expected' => 'set_room_metadata'],
      ['goal' => 'expand_footprint', 'parameters' => ['hexes' => [['q' => 4, 'r' => 0]]], 'expected' => 'add_hex'],
      ['goal' => 'shrink_footprint', 'parameters' => ['hexes' => [['q' => 2, 'r' => 0]]], 'expected' => 'remove_hex'],
      ['goal' => 'shrink_footprint', 'parameters' => ['hexes' => [['q' => 2, 'r' => 0], ['q' => 3, 'r' => 0]]], 'expected' => 'remove_hexes'],
      ['goal' => 'retheme_terrain', 'parameters' => ['terrain_type' => 'rough_stone', 'hexes' => [['q' => 2, 'r' => 0]]], 'expected' => 'set_hex_terrain'],
      ['goal' => 'retheme_terrain', 'parameters' => ['terrain_type' => 'rough_stone'], 'expected' => 'set_hexes_terrain'],
      ['goal' => 'level_elevation', 'parameters' => ['elevation_ft' => 10, 'hexes' => [['q' => 2, 'r' => 0]]], 'expected' => 'set_hex_elevation'],
      ['goal' => 'place_objects', 'parameters' => ['placements' => [['family' => 'item', 'definition_id' => 'torch', 'version' => '1.0.0', 'anchor_hex' => ['q' => 2, 'r' => 0], 'facing' => 2]]], 'expected' => 'place_object'],
      ['goal' => 'move_objects', 'parameters' => ['moves' => [['instance_id' => '22222222-2222-4222-8222-222222222222', 'anchor_hex' => ['q' => 2, 'r' => 0]]]], 'expected' => 'move_object'],
      ['goal' => 'rotate_objects', 'parameters' => ['rotations' => [['instance_id' => '22222222-2222-4222-8222-222222222222', 'facing' => 3]]], 'expected' => 'rotate_object'],
      ['goal' => 'update_object_overrides', 'parameters' => ['updates' => [['instance_id' => '22222222-2222-4222-8222-222222222222', 'overrides' => ['display_name' => 'Eldric']]]], 'expected' => 'update_object_overrides'],
      ['goal' => 'repin_definition_refs', 'parameters' => [], 'expected' => 'repin_definition_refs'],
      ['goal' => 'duplicate_objects', 'parameters' => ['duplicates' => [['instance_id' => '22222222-2222-4222-8222-222222222222', 'anchor_hex' => ['q' => 2, 'r' => 0]]]], 'expected' => 'duplicate_object'],
      ['goal' => 'clear_placements', 'parameters' => ['instance_ids' => ['22222222-2222-4222-8222-222222222222']], 'expected' => 'remove_object'],
      ['goal' => 'bulk_place_objects', 'parameters' => ['family' => 'obstacle', 'definition_id' => 'overgrown_hedge', 'hexes' => [['q' => 2, 'r' => 0]]], 'expected' => 'place_objects_bulk'],
      ['goal' => 'bulk_move_objects', 'parameters' => ['moves' => [['instance_id' => '22222222-2222-4222-8222-222222222222', 'anchor_hex' => ['q' => 2, 'r' => 0]]]], 'expected' => 'move_objects_bulk'],
      ['goal' => 'bulk_remove_objects', 'parameters' => ['instance_ids' => ['22222222-2222-4222-8222-222222222222']], 'expected' => 'remove_objects_bulk'],
      ['goal' => 'bulk_replace_objects', 'parameters' => ['instance_ids' => ['22222222-2222-4222-8222-222222222222'], 'family' => 'obstacle', 'definition_id' => 'stone_pillar'], 'expected' => 'replace_objects_bulk'],
      ['goal' => 'dismiss_placement_gaps', 'parameters' => ['gap_ids' => ['44444444-4444-4444-8444-444444444444'], 'reason' => 'accepted'], 'expected' => 'dismiss_placement_gaps'],
      ['goal' => 'add_entry_ports', 'parameters' => ['ports' => [['port_id' => 'entry-north', 'hex' => ['q' => 2, 'r' => 0], 'edge' => 1, 'label' => 'North Entry']]], 'expected' => 'add_entry_port'],
      ['goal' => 'update_entry_ports', 'parameters' => ['ports' => [['port_id' => 'entry-secondary', 'changes' => ['label' => 'Updated Side Entry']]]], 'expected' => 'update_entry_port'],
      ['goal' => 'remove_entry_ports', 'parameters' => ['port_ids' => ['entry-secondary']], 'expected' => 'remove_entry_port'],
      ['goal' => 'add_exit_ports', 'parameters' => ['ports' => [['port_id' => 'exit-north', 'hex' => ['q' => 2, 'r' => 0], 'edge' => 1, 'label' => 'North Door']]], 'expected' => 'add_exit_port'],
      ['goal' => 'update_exit_ports', 'parameters' => ['ports' => [['port_id' => 'exit-east', 'changes' => ['default_state' => 'locked']]]], 'expected' => 'update_exit_port'],
      ['goal' => 'remove_exit_ports', 'parameters' => ['port_ids' => ['exit-east']], 'expected' => 'remove_exit_port'],
    ];

    $planned_types = [];
    foreach ($cases as $case) {
      $result = $tool->execute(['goal' => $case['goal'], 'parameters' => $case['parameters']], $context);
      $this->assertSame($case['expected'], $result['command_plan']['steps'][0]['command_type']);
      $planned_types[] = $result['command_plan']['steps'][0]['command_type'];
    }

    $street_hexes = [];
    for ($q = -20; $q <= 20; $q++) {
      for ($r = -2; $r <= 2; $r++) {
        $street_hexes[] = [
          'q' => $q,
          'r' => $r,
          'terrain_type' => 'stone_floor',
          'elevation_ft' => 0,
        ];
      }
    }
    $reshape = new \ReflectionMethod($tool, 'planReshapeStreetFootprint');
    $street_steps = $reshape->invoke($tool, [], [
      'room_type' => 'street',
      'hexes' => $street_hexes,
      'entry_ports' => [[
        'hex' => ['q' => -20, 'r' => 0],
      ]],
    ]);
    $this->assertSame('set_street_footprint', $street_steps[0]['command_type']);
    array_splice($planned_types, 4, 0, ['set_street_footprint']);
    array_splice($planned_types, 5, 0, ['set_district_footprint']);
    $restore = $tool->execute([
      'goal' => 'restore_published_base',
      'parameters' => ['version_id' => '44444444-4444-4444-8444-444444444444'],
    ], $context);
    $this->assertSame('restore_published_base', $restore['command_plan']['steps'][0]['command_type']);
    array_splice($planned_types, 6, 0, ['restore_published_base']);

    $this->assertSame(
      \Drupal\dungeoncrawler_content\Service\EditorGm\RoomEditorGmSurface::SUPPORTED_COMMAND_TYPES,
      $planned_types,
      'PlanRoomCommandsTool must be able to plan every single supported Room Editor command type.'
    );
  }

  public function testPlanDistrictFootprintUsesCanonicalFootprintAndRequiresSingleEntry(): void {
    $entry = [
      'port_id' => 'entry-default',
      'hex' => ['q' => 0, 'r' => 0],
      'edge' => 3,
      'label' => 'Default Entry',
      'arrival_facing' => 0,
      'is_default' => TRUE,
      'tags' => [],
    ];
    $make_context = function (array $room): \Drupal\dungeoncrawler_content\Service\EditorGm\RoomEditorGmToolContext {
      $room_editor = $this->createMock(RoomEditorService::class);
      $room_editor->method('getDraft')->willReturn([
        'draft_id' => '11111111-1111-4111-8111-111111111111',
        'room_id' => 'contract_room',
        'revision' => 3,
        'status' => 'active',
        'room' => $room,
      ]);
      return new \Drupal\dungeoncrawler_content\Service\EditorGm\RoomEditorGmToolContext(
        '11111111-1111-4111-8111-111111111111',
        'editing',
        $room_editor,
        $this->createMock(CanonicalDefinitionService::class),
      );
    };
    $tool = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\PlanRoomCommandsTool();
    $origin = ['latitude' => 64.75, 'longitude' => -147.35];
    $room = [
      'entry_ports' => [$entry],
      'exit_ports' => [],
    ];
    $result = $tool->execute([
      'goal' => 'set_district_footprint',
      'parameters' => ['h3_origin' => $origin, 'terrain_type' => 'stone_floor'],
    ], $make_context($room));
    $this->assertSame('set_district_footprint', $result['command_plan']['steps'][0]['command_type']);
    $this->assertSame([
      'h3_origin' => $origin,
      'terrain_type' => 'stone_floor',
    ], $result['command_plan']['steps'][0]['payload']);

    $invalid_rooms = [
      ['entry_ports' => [$entry, $entry], 'exit_ports' => []],
      ['entry_ports' => [$entry], 'exit_ports' => [['port_id' => 'exit-1']]],
    ];
    foreach ($invalid_rooms as $invalid_room) {
      try {
        $tool->execute([
          'goal' => 'set_district_footprint',
          'parameters' => ['h3_origin' => $origin, 'terrain_type' => 'stone_floor'],
        ], $make_context($invalid_room));
        $this->fail('District footprint planning must reject rooms outside its port contract.');
      }
      catch (\DomainException $exception) {
        $this->assertSame('district_footprint_requires_single_entry_without_exits', $exception->getMessage());
      }
    }
  }

  public function testRoomCommandHistoryIsNotPersisted(): void {
    $service = (string) file_get_contents(
      dirname(__DIR__, 4) . '/src/Service/RoomEditorService.php'
    );
    $this->assertStringNotContainsString(
      "insert('dungeoncrawler_content_room_editor_commands')",
      $service
    );
    $this->assertStringContainsString(
      'room_command_history_disabled',
      $service
    );
  }

  public function testCleanupUpdatesAreTopLevelFunctions(): void {
    $install = (string) file_get_contents(
      dirname(__DIR__, 4) . '/dungeoncrawler_content.install'
    );
    foreach ([10269, 10270] as $update) {
      $this->assertSame(
        1,
        preg_match(
          '/^function dungeoncrawler_content_update_'
          . $update
          . '\(\): string/m',
          $install
        )
      );
    }
  }

  public function testCanonicalRoomBuildUsesSharedPublicationPreparationAuthority(): void {
    $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Service/Generation/CanonicalRoomBuildService.php');
    $publish = substr(
      $source,
      strpos($source, 'private function publishEdited('),
      (strpos($source, 'private function shrinkDraft(') ?: strlen($source))
        - strpos($source, 'private function publishEdited('),
    );
    $this->assertStringNotContainsString("command('remove_object'", $publish);
    $this->assertStringNotContainsString("command('place_object'", $publish);
    $this->assertStringContainsString("roomEditor->publish(", $publish);
  }

  private function roomEditorService(): RoomEditorService {
    return new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(CanonicalDefinitionService::class),
    );
  }

  private function legacyRoomWithTwoBadPortEdges(): array {
    return [
      'schema_version' => 'canonical-room-v1',
      'room_id' => 'contract_room',
      'name' => 'Contract Room',
      'description' => 'A deliberately empty contract test chamber with no furnishings, kept bare so its port geometry can be repaired in isolation.',
      'room_type' => 'chamber',
      'size_category' => 'small',
      'hexes' => [
        ['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
        ['q' => 1, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
      ],
      'terrain' => ['type' => 'stone_floor'],
      'lighting' => ['level' => 'bright_light', 'light_sources' => []],
      'entry_ports' => [[
        'port_id' => 'entry-1',
        'hex' => ['q' => 0, 'r' => 0],
        'edge' => 0,
        'label' => 'Entry',
        'arrival_facing' => 0,
        'is_default' => TRUE,
        'tags' => [],
      ]],
      'exit_ports' => [[
        'port_id' => 'exit-1',
        'hex' => ['q' => 1, 'r' => 0],
        'edge' => 3,
        'label' => 'Exit',
        'kind' => 'door',
        'direction' => 'bidirectional',
        'default_state' => 'open',
        'destination_hint' => NULL,
        'linked_placement_id' => NULL,
        'requirements' => [],
        'tags' => [],
      ]],
      'placements' => [],
      'environmental_effects' => [],
      'gameplay_defaults' => ['safe_for_rest' => FALSE, 'visibility' => 'visible'],
      'metadata' => ['tags' => [], 'provenance' => ['source' => 'contract-test']],
    ];
  }

}
