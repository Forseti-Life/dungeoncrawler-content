<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Schema;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DefinitionEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorDefinitionGenerationService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmHarnessService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry;
use Drupal\dungeoncrawler_content\Service\EditorGm\ItemEditorGmContextAssembler;
use Drupal\dungeoncrawler_content\Service\EditorGm\ItemEditorGmSurface;
use Drupal\dungeoncrawler_content\Service\EditorGm\ItemEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Delegation\DelegateItemEditorTaskTool;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Freezes Item Editor GM surface, scope, and delegation contracts.
 *
 * @group dungeoncrawler_content
 */
final class ItemEditorGmContractTest extends TestCase {

  private const TOOLS = [
    'list_definitions',
    'load_definition',
    'describe_definition_schema',
    'validate_definition',
    'generate_item_definition',
    'plan_definition_patch',
    'update_definition',
    'create_definition',
  ];

  private const TOOLS_WITHOUT_GENERATION = [
    'list_definitions',
    'load_definition',
    'describe_definition_schema',
    'validate_definition',
    'plan_definition_patch',
    'update_definition',
    'create_definition',
  ];

  private function root(): string {
    return dirname(__DIR__, 4);
  }

  private function source(string $relative): string {
    $path = $this->root() . '/' . $relative;
    $this->assertFileExists($path, $relative . ' must exist.');
    return (string) file_get_contents($path);
  }

  private function loggerFactory(): LoggerChannelFactoryInterface {
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    return $factory;
  }

  private function parser(): EditorGmIntentParser {
    return new EditorGmIntentParser(NULL, $this->loggerFactory());
  }

  private function definitions(): CanonicalDefinitionService {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('families')->willReturn(['actor', 'item', 'obstacle', 'trap', 'hazard']);
    $definitions->method('currentVersion')->willReturnCallback(static fn(string $family, string $id): ?string => $id === 'goblin' ? '1.0.0' : NULL);
    $definitions->method('catalog')->willReturn([
      'definitions' => [['family' => 'item', 'definition_id' => 'goblin', 'label' => 'Goblin']],
      'total' => 1,
      'limit' => 40,
      'offset' => 0,
      'catalog_version' => 'catalog-probe',
      'families' => ['actor', 'item', 'obstacle', 'trap', 'hazard'],
    ]);
    $definitions->method('idProperty')->willReturn('item_id');
    $definitions->method('nameProperty')->willReturn('name');
    $definitions->method('schemaForFamily')->willReturn([
      'type' => 'object',
      'required' => ['item_id', 'name'],
      'properties' => [
        'item_id' => ['type' => 'string'],
        'name' => ['type' => 'string'],
      ],
      'additionalProperties' => FALSE,
    ]);
    $definitions->method('loadCanonicalEntry')->willReturn([
      'family' => 'item',
      'definition_id' => 'goblin',
      'name' => 'Goblin',
      'category' => 'item',
      'version' => '1.0.0',
      'schema_data' => ['item_id' => 'goblin', 'name' => 'Goblin'],
      'source_table' => 'dungeoncrawler_content_registry',
    ]);
    $definitions->method('definitionPayload')->willReturn(['item_id' => 'goblin', 'name' => 'Goblin']);
    $definitions->method('validateDefinition')->willReturn([]);
    $definitions->method('imageValidationWarnings')->willReturn([]);
    $definitions->method('publishedRoomsReferencing')->willReturn([['room_id' => 'room-a']]);
    $definitions->method('normalizeSemanticVersion')->willReturnArgument(0);
    $definitions->method('incrementPatch')->willReturn('1.0.1');
    return $definitions;
  }

  private function generation(CanonicalDefinitionService $definitions): EditorDefinitionGenerationService {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1788888888);
    return new EditorDefinitionGenerationService(
      new CanonicalGenerationService(NULL, $time, $this->loggerFactory()),
      $definitions,
    );
  }

  private function harness(?CanonicalDefinitionService $definitions = NULL, bool $with_generation = TRUE): EditorGmHarnessService {
    $parser = $this->parser();
    $definitions ??= $this->definitions();
    return new EditorGmHarnessService([
      new ItemEditorGmSurface($definitions, $parser, $with_generation ? $this->generation($definitions) : NULL),
    ], $parser);
  }

  public function testItemGmToolsetMatchesDefinitionAuthority(): void {
    $harness = $this->harness();
    $manifest = $harness->manifest('item_editor');
    $this->assertSame(8, $manifest['tool_count']);
    $this->assertSame([], $manifest['supported_command_types']);
    $this->assertSame([], $manifest['command_payload_contracts']);

    $names = [];
    $mutating = [];
    foreach ($manifest['families'] as $tools) {
      foreach ($tools as $tool) {
        $names[] = $tool['name'];
        if ($tool['mutating']) {
          $mutating[] = $tool['name'];
        }
      }
    }
    sort($names);
    $expected = self::TOOLS;
    sort($expected);
    $this->assertSame($expected, $names);
    sort($mutating);
    $this->assertSame(['create_definition', 'update_definition'], $mutating);

    foreach (self::TOOLS as $tool) {
      $this->assertTrue($harness->surface('item_editor')->registry()->has($tool));
    }
    $this->assertFalse($harness->surface('item_editor')->registry()->has('generate_actor_definition'));
    $this->assertFalse($harness->surface('item_editor')->registry()->has('apply_actor_changes'));
    $this->assertFalse($harness->surface('item_editor')->registry()->has('apply_storyline_draft_operations'));

    $without_generation = $this->harness(NULL, FALSE);
    $this->assertSame(7, $without_generation->manifest('item_editor')['tool_count']);
    $this->assertSame([
      'list_definitions',
      'load_definition',
      'describe_definition_schema',
      'update_definition',
      'create_definition',
      'plan_definition_patch',
      'validate_definition',
    ], $this->manifestNames($without_generation->manifest('item_editor')));

    $surface = $harness->surface('item_editor');
    $this->assertSame('item_editor', $surface->id());
    $this->assertSame('Item Editor', $surface->label());
    $this->assertSame('definition', $surface->scope());
    $this->assertSame(['editing'], $surface->validationProfiles());
  }

  private function manifestNames(array $manifest): array {
    $names = [];
    foreach ($manifest['families'] as $tools) {
      foreach ($tools as $tool) {
        $names[] = $tool['name'];
      }
    }
    return $names;
  }

  public function testItemScopeIsDraftlessAndItemOnly(): void {
    $harness = $this->harness();
    $snapshot = $harness->describe('item_editor', NULL, 'editing', ['family' => 'item', 'definition_id' => 'goblin']);
    $this->assertSame('item_editor', $snapshot['tool_id']);
    $this->assertSame('item', $snapshot['context_snapshot']['scope']['family']);
    $this->assertSame('goblin', $snapshot['context_snapshot']['scope']['definition_id']);

    $no_definition = $harness->describe('item_editor', NULL, 'editing', ['family' => 'item']);
    $this->assertNull($no_definition['context_snapshot']['scope']['definition_id']);

    foreach ([
      ['editor_gm_definition_scope_invalid:family', static fn() => $harness->describe('item_editor', NULL, 'editing', ['family' => 'actor', 'definition_id' => 'goblin'])],
      ['editor_gm_definition_scope_invalid:definition_not_found', static fn() => $harness->describe('item_editor', NULL, 'editing', ['family' => 'item', 'definition_id' => 'missing'])],
      ['editor_gm_draft_not_applicable:item_editor', static fn() => $harness->describe('item_editor', '11111111-1111-4111-8111-111111111111', 'editing', ['family' => 'item'])],
    ] as [$code, $call]) {
      try {
        $call();
        $this->fail('Expected ' . $code);
      }
      catch (\InvalidArgumentException $e) {
        $this->assertSame($code, $e->getMessage());
      }
    }

    $surface = $harness->surface('item_editor');
    try {
      $surface->createContext('11111111-1111-4111-8111-111111111111', 'editing', ['family' => 'item']);
      $this->fail('Item editor scope must not accept a draft.');
    }
    catch (\LogicException $e) {
      $this->assertSame('editor_gm_draft_not_applicable:item_editor', $e->getMessage());
    }

    $context = new ItemEditorGmToolContext('editing', $this->definitions(), 'goblin');
    $this->assertSame('item', $context->scopedFamily());
    $this->assertSame('item', $context->scopedFamily(['family' => 'item']));
    $this->assertSame('goblin', $context->scopedDefinitionId());
    $this->assertSame('other', $context->scopedDefinitionId(['definition_id' => 'other']));
    try {
      $context->scopedFamily(['family' => 'actor']);
      $this->fail('Item context must reject a non-item family.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('editor_gm_definition_scope_invalid:family', $e->getMessage());
    }
    try {
      (new ItemEditorGmToolContext('editing', $this->definitions()))->scopedDefinitionId();
      $this->fail('Required definition id must hard-fail.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('argument_required:definition_id', $e->getMessage());
    }
  }

  public function testItemToolContextBindsToItemSurface(): void {
    $definitions = $this->definitions();
    $item = new ItemEditorGmToolContext('editing', $definitions, 'goblin');
    $this->assertSame('item_editor', $item->surfaceId());
    $this->assertInstanceOf(DefinitionEditorGmToolContext::class, $item);
    $this->assertSame($item, DefinitionEditorGmToolContext::of($item));

    try {
      ItemEditorGmToolContext::of(new DefinitionEditorGmToolContext('editing', $definitions, 'item'));
      $this->fail('Item context must not accept a generic definition context.');
    }
    catch (\LogicException $e) {
      $this->assertSame('editor_gm_context_surface_mismatch:definition_editor', $e->getMessage());
    }

    $parser = $this->parser();
    $surface = new ItemEditorGmSurface($definitions, $parser);
    $assembler = new ItemEditorGmContextAssembler($surface->registry(), $parser);

    $empty = $assembler->assemble(new ItemEditorGmToolContext('editing', $definitions));
    $this->assertSame('item_editor', $empty['tool_id']);
    $this->assertSame(['family' => 'item', 'definition_id' => NULL], $empty['scope']);
    $this->assertNull($empty['definition']);
    $this->assertNull($empty['payload']);
    $this->assertSame('item', $empty['family']['family']);
    $this->assertSame(1, $empty['family']['total']);
    $this->assertSame('item_id', $empty['family']['id_property']);
    $this->assertSame(['item'], $empty['family']['families']);
    $this->assertSame(['profile' => 'editing', 'valid' => TRUE, 'error_count' => 0, 'warning_count' => 0, 'info_count' => 0], $empty['validation_summary']);
    $this->assertTrue($empty['assistant']['natural_language_may_mutate']);
    $this->assertFalse($empty['assistant']['natural_language_available']);
    $this->assertSame(7, $empty['tools']['tool_count']);

    $loaded = $assembler->assemble($item);
    $this->assertSame('item', $loaded['definition']['family']);
    $this->assertSame('goblin', $loaded['definition']['definition_id']);
    $this->assertSame('Goblin', $loaded['definition']['name']);
    $this->assertSame('1.0.0', $loaded['definition']['version']);
    $this->assertSame([['room_id' => 'room-a']], $loaded['definition']['affected_published_rooms']);
    $this->assertSame(['item_id' => 'goblin', 'name' => 'Goblin'], $loaded['payload']);
  }

  public function testNaturalLanguageHasNoMutationAuthority(): void {
    $harness = $this->harness();
    $request = [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => ['tool_id' => 'item_editor', 'validation_profile' => 'editing', 'scope' => ['family' => 'item', 'definition_id' => 'goblin']],
      'intent' => ['type' => 'natural_language', 'utterance' => 'rename this item'],
    ];
    try {
      $harness->handle('item_editor', NULL, $request);
      $this->fail('Unavailable parser must hard-fail before any mutation can happen.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('editor_gm_intent_parser_unavailable', $e->getMessage());
    }

    $source = $this->source('src/Service/EditorGm/EditorGmHarnessService.php');
    $this->assertStringContainsString('requires_approval', $source);
    $this->assertStringContainsString('proposed_execution', $source);
    $this->assertStringContainsString('if (!$definition->mutating)', $source);
    $this->assertStringContainsString('ItemEditorGmSurface::ID', $source);
  }

  public function testRoutesServicesAndPageMounts(): void {
    $routes = Yaml::parseFile($this->root() . '/dungeoncrawler_content.routing.yml');
    foreach (['item_editor_gm_describe' => 'GET', 'item_editor_gm_execute' => 'POST'] as $suffix => $method) {
      $route = $routes['dungeoncrawler_content.' . $suffix];
      $this->assertSame('/api/canonical-library/item/gm', $route['path']);
      $this->assertSame([$method], $route['methods']);
      $this->assertSame('item_editor', $route['defaults']['_surface']);
      $this->assertSame('TRUE', $route['requirements']['_user_is_logged_in']);
      $this->assertArrayNotHasKey('_permission', $route['requirements']);
    }
    $this->assertTrue($routes['dungeoncrawler_content.item_editor_gm_execute']['requirements']['_csrf_request_header_mode']);

    $services = Yaml::parseFile($this->root() . '/dungeoncrawler_content.services.yml', Yaml::PARSE_CUSTOM_TAGS)['services'];
    $this->assertArrayHasKey('dungeoncrawler_content.editor_gm_surface.item_editor', $services);
    $this->assertSame(ItemEditorGmSurface::class, $services['dungeoncrawler_content.editor_gm_surface.item_editor']['class']);
    $this->assertContains('@dungeoncrawler_content.editor_gm_surface.item_editor', $services['dungeoncrawler_content.editor_gm_harness']['arguments'][0]);

    $schema = json_decode($this->source('config/schemas/editor_gm_request.schema.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertContains('item_editor', $schema['properties']['tool_context']['properties']['tool_id']['enum']);
    $response_schema = json_decode($this->source('config/schemas/editor_gm_response.schema.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertContains('item_editor', $response_schema['properties']['tool_id']['enum']);

    $form = $this->source('src/Form/SchemaDrivenDefinitionForm.php');
    $this->assertStringContainsString('dungeoncrawler_content.item_editor_gm_describe', $form);
    $this->assertStringContainsString("'toolId' => \$storyline_item_surface ? 'item_editor' : 'definition_editor'", $form);
    $this->assertStringContainsString("'surfaceLabel' => \$storyline_item_surface ? 'Item Editor' : 'Definition Editor'", $form);
    $this->assertStringContainsString("\$scope = ['family' => \$family];", $form);
    $this->assertStringContainsString("if (\$family !== 'item' || !\\Drupal::hasContainer())", $form);

    $shell = $this->source('js/v2/editor/DefinitionEditorShell.js');
    $this->assertStringContainsString("this.toolId = String(settings.toolId || 'definition_editor')", $shell);
    $this->assertStringContainsString('toolId: this.toolId', $shell);
    $this->assertStringContainsString('this.surfaceLabel', $shell);

    $controller = $this->source('src/Controller/EditorGmController.php');
    $this->assertStringContainsString("'item_editor' => 'Item Editor GM'", $controller);
    $this->assertStringContainsString("'item:'", $controller);
  }

  public function testDelegationToolAndSurfaceRegistration(): void {
    $tool = new DelegateItemEditorTaskTool();
    $definition = $tool->definition();
    $this->assertSame('delegate_item_editor_task', $definition->name);
    $this->assertTrue($definition->mutating);
    $this->assertSame(['definition_id', 'name', 'task'], array_column($definition->arguments, 'name'));
    try {
      $tool->execute(['task' => 'update'], new ItemEditorGmToolContext('editing', $this->definitions()));
      $this->fail('Delegation must run through the harness.');
    }
    catch (\LogicException $e) {
      $this->assertSame('delegate_item_editor_task_must_run_through_editor_gm_harness', $e->getMessage());
    }

    $dungeon = $this->source('src/Service/EditorGm/DungeonEditorGmSurface.php');
    $storyline = $this->source('src/Service/EditorGm/StorylineBuilderGmSurface.php');
    $this->assertStringContainsString('new DelegateItemEditorTaskTool()', $dungeon);
    $this->assertStringContainsString('new DelegateItemEditorTaskTool()', $storyline);
    $harness = $this->source('src/Service/EditorGm/EditorGmHarnessService.php');
    $this->assertStringContainsString('executeItemEditorDelegation', $harness);
    $this->assertStringContainsString('item_editor_delegation_requires_storyline_or_dungeon_surface', $harness);
    $this->assertStringContainsString("'editor_agent_delegation'", $harness);
    $this->assertStringContainsString("'delegated_authorization'", $harness);
  }

  public function testIntentParserDelegatesItemWorkToItemEditor(): void {
    $parser = $this->parser();
    $registry = new EditorGmToolRegistry([new DelegateItemEditorTaskTool()], [], NULL);

    $result = $parser->parse(
      'Please delegate to the item editor GM definition_id: sword update the sword damage',
      [],
      $registry,
      'Storyline Builder',
    );
    $this->assertSame('tool_call', $result['type']);
    $this->assertSame('delegate_item_editor_task', $result['tool_name']);
    $this->assertTrue($result['authorizes_changes']);
    $this->assertSame('sword', $result['arguments']['definition_id']);
    $this->assertStringContainsString('update the sword damage', $result['arguments']['task']);

    $district = $parser->parse('Have the item agent fix definition_id: shield', [], $registry, 'District Editor');
    $this->assertSame('delegate_item_editor_task', $district['tool_name']);
    $this->assertSame('shield', $district['arguments']['definition_id']);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('editor_gm_intent_parser_unavailable');
    $parser->parse('Delegate to the item editor GM definition_id: sword', [], $registry, 'Item Editor');
  }

  public function testDelegationFastPathsOnlyWireKnownSurfaces(): void {
    $parser = $this->source('src/Service/EditorGm/EditorGmIntentParser.php');
    $this->assertStringContainsString("'Storyline Builder', 'District Editor'", $parser);
    $this->assertStringContainsString("delegate_item_editor_task", $parser);
    $this->assertStringContainsString("delegate_institution_editor_task", $parser);
    $this->assertStringContainsString("'Item Editor'", $parser);
    $this->assertStringContainsString("'Institution Editor'", $parser);

    // Surfaces that own item work expose the delegation tool; the Item Editor does not delegate to itself.
    $dungeon = $this->source('src/Service/EditorGm/DungeonEditorGmSurface.php');
    $storyline = $this->source('src/Service/EditorGm/StorylineBuilderGmSurface.php');
    $this->assertStringContainsString('new DelegateItemEditorTaskTool()', $dungeon);
    $this->assertStringContainsString('new DelegateItemEditorTaskTool()', $storyline);
    $this->assertStringContainsString('new DelegateInstitutionEditorTaskTool()', $storyline);
    $this->assertFalse((new ItemEditorGmSurface($this->definitions(), $this->parser()))->registry()->has('delegate_item_editor_task'));
  }

}
