<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Schema;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmHarnessService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolRegistry;
use Drupal\dungeoncrawler_content\Service\EditorGm\InstitutionEditorGmContextAssembler;
use Drupal\dungeoncrawler_content\Service\EditorGm\InstitutionEditorGmSurface;
use Drupal\dungeoncrawler_content\Service\EditorGm\InstitutionEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmSurface;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Delegation\DelegateInstitutionEditorTaskTool;
use Drupal\dungeoncrawler_content\Service\EditorSuite\EditorSuiteService;
use Drupal\dungeoncrawler_content\Service\EditorGm\ItemEditorGmSurface;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Yaml\Yaml;

/**
 * Freezes Institution Editor GM surface, scope, and delegation contracts.
 *
 * @group dungeoncrawler_content
 */
final class InstitutionEditorGmContractTest extends TestCase {

  private const DRAFT_ID = '314f4eb7-ff1a-46be-a213-463a1b3b335f';
  private const INSTITUTION_ID = 'flooded-guild';

  private const TOOLS = [
    'describe_storyline_authoring_contract',
    'load_storyline_draft_snapshot',
    'get_storyline_draft_status',
    'find_existing_institutions',
    'preview_storyline_definition',
    'list_catalog_definitions',
    'inspect_catalog_entry',
    'describe_canonical_definition_schema',
    'load_canonical_definition',
    'validate_canonical_definition',
    'plan_canonical_definition_patch',
    'create_canonical_definition',
    'update_canonical_definition',
    'list_rooms',
    'list_dungeons',
    'route_to_editor',
    'plan_storyline_draft_operations',
    'validate_draft',
    'explain_validation_findings',
    'apply_storyline_draft_operations',
  ];

  private ?\Symfony\Component\DependencyInjection\ContainerInterface $previousContainer = NULL;

  protected function setUp(): void {
    parent::setUp();
    $this->previousContainer = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('database', $this->createMock(Connection::class));
    \Drupal::setContainer($container);
  }

  protected function tearDown(): void {
    if ($this->previousContainer !== NULL) {
      \Drupal::setContainer($this->previousContainer);
    }
    else {
      \Drupal::unsetContainer();
    }
    parent::tearDown();
  }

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
    return $this->createMock(CanonicalDefinitionService::class);
  }

  private function draft(): array {
    return [
      'draft_id' => self::DRAFT_ID,
      'revision' => 7,
      'status' => 'draft',
      'updated_at' => 1788888888,
      'payload' => [
        'objects' => [
          'institutions' => [
            ['institution_id' => 'civic-watch', 'name' => 'Civic Watch', 'domain' => 'organization'],
            ['institution_id' => self::INSTITUTION_ID, 'name' => 'Flooded Guild', 'domain' => 'organization'],
          ],
        ],
        'process_flow' => ['tasks' => []],
      ],
    ];
  }

  private function validation(bool $valid = TRUE, array $errors = []): array {
    return [
      'profile' => 'editing',
      'valid' => $valid,
      'errors' => $errors,
      'warnings' => [],
      'pending_publication' => [],
      'stages' => [
        [
          'stage' => 'schema',
          'route' => 'draft_operation',
          'errors' => $errors,
          'warnings' => [],
          'findings' => array_map(static fn(string $message): array => [
            'code' => 'institution_row_invalid',
            'message' => $message,
          ], $errors),
        ],
      ],
    ];
  }

  private function drafts(
    ?array $draft = NULL,
    ?array $validation = NULL,
    ?array $institutionStatus = NULL,
  ): StorylineAuthoringDraftService {
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn($draft ?? $this->draft());
    $drafts->method('latestDraftValidation')->willReturn($validation ?? $this->validation());
    $drafts->method('summarizeDraftState')->willReturn([
      'revision' => 7,
      'completion_percent' => 40,
      'institutions' => 2,
    ]);
    $status = $institutionStatus ?? [
      'institution_id' => self::INSTITUTION_ID,
      'name' => 'Flooded Guild',
      'member_count' => 2,
    ];
    $drafts->method('institutionStatus')->willReturnCallback(
      static function (string $draft_id, string $institution_id) use ($status): array {
        if (($status['institution_id'] ?? '') === $institution_id) {
          return $status;
        }
        throw new \OutOfBoundsException('institution_not_found:' . $institution_id);
      },
    );
    return $drafts;
  }

  private function harness(?StorylineAuthoringDraftService $drafts = NULL): EditorGmHarnessService {
    $parser = $this->parser();
    $drafts ??= $this->drafts();
    return new EditorGmHarnessService([
      new InstitutionEditorGmSurface(
        $drafts,
        $this->definitions(),
        $this->createMock(EditorSuiteService::class),
        $parser,
      ),
    ], $parser);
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

  public function testInstitutionGmToolsetMatchesStorylineDraftAuthority(): void {
    $harness = $this->harness();
    $manifest = $harness->manifest('institution_editor');
    $this->assertSame(20, $manifest['tool_count']);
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
    $this->assertSame([
      'apply_storyline_draft_operations',
      'create_canonical_definition',
      'update_canonical_definition',
    ], $mutating);

    $surface = $harness->surface('institution_editor');
    $this->assertSame('institution_editor', $surface->id());
    $this->assertSame('Institution Editor', $surface->label());
    $this->assertSame('draft', $surface->scope());
    $this->assertSame(['editing'], $surface->validationProfiles());
    $this->assertSame([], $surface->supportedCommandTypes());
    $this->assertFalse($surface->registry()->has('delegate_institution_editor_task'));
    $this->assertFalse($surface->registry()->has('delegate_item_editor_task'));
    $this->assertFalse($surface->registry()->has('delegate_actor_creation_task'));

    // Actor creation stays out of the Institution Editor; actor members are
    // built through the character sheet workflow instead.
    $tool = $surface->registry()->get('create_canonical_definition');
    $this->assertTrue($tool->definition()->mutating);
    try {
      $tool->execute([
        'family' => 'actor',
        'payload' => ['actor_id' => 'kobold-scout', 'name' => 'Kobold Scout'],
      ], $surface->createContext(self::DRAFT_ID, 'editing', ['institution_id' => self::INSTITUTION_ID]));
      $this->fail('Institution surface must refuse actor creation.');
    }
    catch (\DomainException $e) {
      $this->assertSame('canonical_definition_family_not_created_here:actor', $e->getMessage());
    }
  }

  public function testInstitutionScopeRequiresDraftAndCarriesInstitutionId(): void {
    $harness = $this->harness();
    $surface = $harness->surface('institution_editor');

    foreach ([
      ['editor_gm_draft_required:institution_editor', static fn() => $surface->createContext(NULL, 'editing', ['institution_id' => self::INSTITUTION_ID])],
      ['editor_gm_draft_required:institution_editor', static fn() => $surface->createContext('   ', 'editing', ['institution_id' => self::INSTITUTION_ID])],
      ['editor_gm_draft_required:institution_editor', static fn() => $harness->describe('institution_editor', NULL, 'editing', ['institution_id' => self::INSTITUTION_ID])],
    ] as [$code, $call]) {
      try {
        $call();
        $this->fail('Expected ' . $code);
      }
      catch (\LogicException $e) {
        $this->assertSame($code, $e->getMessage());
      }
    }

    $context = $surface->createContext(NULL, 'editing', [
      'draft_id' => self::DRAFT_ID,
      'institution_id' => '  ' . self::INSTITUTION_ID . '  ',
    ]);
    $this->assertInstanceOf(InstitutionEditorGmToolContext::class, $context);
    $this->assertSame(self::DRAFT_ID, $context->draftId);
    $this->assertSame(self::INSTITUTION_ID, $context->institutionId);
    $this->assertSame('institution_editor', $context->surfaceId());

    $snapshot = $harness->describe('institution_editor', self::DRAFT_ID, 'editing', [
      'institution_id' => ' ' . self::INSTITUTION_ID . ' ',
    ]);
    $this->assertSame('institution_editor', $snapshot['tool_id']);
    $this->assertSame('editor_context_snapshot', $snapshot['route_family']);
    $this->assertSame([
      'draft_id' => self::DRAFT_ID,
      'institution_id' => self::INSTITUTION_ID,
    ], $snapshot['context_snapshot']['scope']);
    $this->assertSame('institution_editor', $snapshot['context_snapshot']['tool_id']);
    $this->assertSame(self::INSTITUTION_ID, $snapshot['context_snapshot']['institution']['institution_id']);
    $this->assertSame(20, $snapshot['context_snapshot']['tools']['tool_count']);
  }

  public function testInstitutionContextBindsToInstitutionSurfaceAndScopedRow(): void {
    $drafts = $this->drafts();
    $context = new InstitutionEditorGmToolContext(
      self::DRAFT_ID,
      'editing',
      $drafts,
      $this->definitions(),
      self::INSTITUTION_ID,
    );
    $this->assertSame('institution_editor', $context->surfaceId());
    $this->assertInstanceOf(StorylineBuilderGmToolContext::class, $context);
    $this->assertSame($context, InstitutionEditorGmToolContext::of($context));
    $this->assertSame(self::INSTITUTION_ID, $context->institution()['institution_id']);
    $this->assertSame('Flooded Guild', $context->institution()['name']);

    $missing = new InstitutionEditorGmToolContext(
      self::DRAFT_ID,
      'editing',
      $drafts,
      $this->definitions(),
      'missing-row',
    );
    $this->assertNull($missing->institution());

    try {
      InstitutionEditorGmToolContext::of(new StorylineBuilderGmToolContext(
        self::DRAFT_ID,
        'editing',
        $drafts,
        $this->definitions(),
      ));
      $this->fail('Institution context must not accept a Storyline Builder context.');
    }
    catch (\LogicException $e) {
      $this->assertSame('editor_gm_context_surface_mismatch:storyline_builder', $e->getMessage());
    }

    $freshDrafts = $this->createMock(StorylineAuthoringDraftService::class);
    $freshDrafts->expects($this->once())
      ->method('latestDraftValidation')
      ->with(self::DRAFT_ID, 7)
      ->willReturn(NULL);
    $freshDrafts->expects($this->once())
      ->method('getDraft')
      ->with(self::DRAFT_ID)
      ->willReturn($this->draft());
    $freshDrafts->expects($this->once())
      ->method('validateDraft')
      ->with(self::DRAFT_ID, 'editing')
      ->willReturn($this->validation());
    $freshDrafts->expects($this->once())
      ->method('rememberDraftValidation')
      ->with($this->draft(), $this->validation());
    $freshDrafts->method('summarizeDraftState')->willReturn(['revision' => 7]);

    $fresh = new InstitutionEditorGmToolContext(
      self::DRAFT_ID,
      'editing',
      $freshDrafts,
      $this->definitions(),
      self::INSTITUTION_ID,
    );
    $this->assertSame($this->validation(), $fresh->validation());
    $this->assertSame($this->validation(), $fresh->validation());
    $this->assertSame(['revision' => 7], $fresh->status());
    $this->assertSame(['revision' => 7], $fresh->status());
  }

  public function testInstitutionAssemblerProjectsScopedDraftContext(): void {
    $parser = $this->parser();
    $drafts = $this->drafts();
    $surface = new InstitutionEditorGmSurface(
      $drafts,
      $this->definitions(),
      $this->createMock(EditorSuiteService::class),
      $parser,
    );
    $assembler = new InstitutionEditorGmContextAssembler($surface->registry(), $parser);

    $context = new InstitutionEditorGmToolContext(
      self::DRAFT_ID,
      'editing',
      $drafts,
      $this->definitions(),
      self::INSTITUTION_ID,
    );
    $snapshot = $assembler->assemble($context);

    $this->assertSame('institution_editor', $snapshot['tool_id']);
    $this->assertSame([
      'draft_id' => self::DRAFT_ID,
      'institution_id' => self::INSTITUTION_ID,
    ], $snapshot['scope']);
    $this->assertSame([
      'draft_id' => self::DRAFT_ID,
      'revision' => 7,
      'status' => 'draft',
      'updated_at' => 1788888888,
    ], $snapshot['draft']);
    $this->assertSame('Flooded Guild', $snapshot['institution']['name']);
    $this->assertSame([
      'institution_id' => self::INSTITUTION_ID,
      'name' => 'Flooded Guild',
      'member_count' => 2,
    ], $snapshot['institution_status']);
    $this->assertArrayHasKey('objects', $snapshot['storyline']);
    $this->assertSame(['revision' => 7, 'completion_percent' => 40, 'institutions' => 2], $snapshot['current_state']);
    $this->assertSame([], $snapshot['troubleshooting']);

    $workflow = $snapshot['authoring_workflow'];
    $this->assertSame('plan_storyline_draft_operations', $workflow['plan_tool']);
    $this->assertSame('apply_storyline_draft_operations', $workflow['apply_tool']);
    $this->assertTrue($workflow['updates_apply_immediately']);
    $this->assertFalse($workflow['revision_conflicts_are_rejected']);
    $this->assertTrue($workflow['mutation_requests_must_use_plan_apply']);
    $this->assertCount(4, $workflow['institution_rules']);
    $this->assertSame(['/objects/institutions'], array_keys($workflow['collection_contracts']));
    $this->assertIsArray($workflow['identity_contract']);

    $this->assertSame([
      'valid' => TRUE,
      'error_count' => 0,
      'warning_count' => 0,
      'errors' => [],
      'warnings' => [],
      'pending_publication' => [],
      'stages' => $this->validation()['stages'],
    ], $snapshot['validation_summary']);
    $this->assertSame(InstitutionEditorGmContextAssembler::AUTHORITY_BOUNDARY, $snapshot['authority_boundary']);
    $this->assertSame('forbidden', $snapshot['authority_boundary']['campaign_runtime_mutation']);
    $this->assertTrue($snapshot['assistant']['natural_language_may_mutate']);
    $this->assertTrue($snapshot['assistant']['must_complete_requested_work']);
    $this->assertTrue($snapshot['assistant']['must_return_next_steps']);
    $this->assertSame(3, $snapshot['assistant']['vague_object_creation_requires_options']);
    $this->assertTrue($snapshot['assistant']['detailed_object_requests_execute_immediately']);
    $this->assertFalse($snapshot['assistant']['natural_language_available']);
    $this->assertSame(20, $snapshot['tools']['tool_count']);

    // Unknown institution rows and validation findings surface safely.
    $error = 'Institution row is missing a name.';
    $errored_drafts = $this->drafts($this->draft(), $this->validation(FALSE, [$error]), [
      'institution_id' => 'another-row',
    ]);
    $errored = new InstitutionEditorGmToolContext(
      self::DRAFT_ID,
      'editing',
      $errored_drafts,
      $this->definitions(),
      'missing-row',
    );
    $errored_snapshot = $assembler->assemble($errored);
    $this->assertNull($errored_snapshot['institution']);
    $this->assertNull($errored_snapshot['institution_status']);
    $this->assertSame(1, $errored_snapshot['validation_summary']['error_count']);
    $this->assertSame([$error], $errored_snapshot['validation_summary']['errors']);
    $this->assertNotSame([], $errored_snapshot['troubleshooting']);
    $this->assertSame('schema', $errored_snapshot['troubleshooting']['stage']);
    $this->assertSame($error, $errored_snapshot['troubleshooting']['finding']['message']);
    $this->assertSame('draft_operation', $errored_snapshot['troubleshooting']['route']);
  }

  public function testInstitutionHarnessValidatesRequestScopeAndNaturalLanguage(): void {
    $harness = $this->harness();
    $base = [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => [
        'tool_id' => 'institution_editor',
        'draft_id' => self::DRAFT_ID,
        'validation_profile' => 'editing',
        'scope' => ['institution_id' => self::INSTITUTION_ID],
      ],
      'intent' => ['type' => 'natural_language', 'utterance' => 'rename this institution'],
    ];

    $mismatch = $base;
    $mismatch['tool_context']['draft_id'] = '11111111-1111-4111-8111-111111111111';
    try {
      $harness->handle('institution_editor', self::DRAFT_ID, $mismatch);
      $this->fail('Mismatched draft must be rejected.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('editor_gm_draft_id_mismatch', $e->getMessage());
    }

    try {
      $harness->handle('institution_editor', NULL, $base);
      $this->fail('Institution editor requires a draft.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('editor_gm_draft_required:institution_editor', $e->getMessage());
    }

    try {
      $harness->handle('institution_editor', self::DRAFT_ID, $base);
      $this->fail('Unavailable parser must hard-fail before any mutation can happen.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('editor_gm_intent_parser_unavailable', $e->getMessage());
    }

    $parser = $this->parser();
    $item = new ItemEditorGmSurface($this->definitions(), $parser);
    $combined = new EditorGmHarnessService([
      $item,
      new InstitutionEditorGmSurface(
        $this->drafts(),
        $this->definitions(),
        $this->createMock(EditorSuiteService::class),
        $parser,
      ),
    ], $parser);
    $wrong_surface = $base;
    $wrong_surface['tool_context']['tool_id'] = 'item_editor';
    try {
      $combined->handle('institution_editor', self::DRAFT_ID, $wrong_surface);
      $this->fail('Request tool_id must match the routed surface.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('editor_gm_tool_id_surface_mismatch:item_editor', $e->getMessage());
    }

    try {
      $item->createContext(self::DRAFT_ID, 'editing', ['family' => 'item']);
      $this->fail('Item editor must not accept a draft.');
    }
    catch (\LogicException $e) {
      $this->assertSame('editor_gm_draft_not_applicable:item_editor', $e->getMessage());
    }
  }

  public function testInstitutionHarnessForwardsScopeIntoContextSnapshot(): void {
    $drafts = $this->drafts();
    $drafts->method('persistedDraftStatus')->willReturn([
      'draft_id' => self::DRAFT_ID,
      'completion' => ['percent' => 40],
      'next_steps' => [],
    ]);
    $harness = $this->harness($drafts);
    $request = [
      'schema_version' => EditorGmHarnessService::REQUEST_CONTRACT_VERSION,
      'tool_context' => [
        'tool_id' => 'institution_editor',
        'draft_id' => self::DRAFT_ID,
        'validation_profile' => 'editing',
        'scope' => ['institution_id' => self::INSTITUTION_ID],
      ],
      'intent' => [
        'type' => 'tool_call',
        'tool_name' => 'get_storyline_draft_status',
        'arguments' => [],
      ],
    ];
    $envelope = $harness->handle('institution_editor', self::DRAFT_ID, $request);
    $this->assertSame('institution_editor', $envelope['tool_id']);
    $this->assertSame(self::INSTITUTION_ID, $envelope['context_snapshot']['scope']['institution_id']);
    $this->assertSame(self::DRAFT_ID, $envelope['context_snapshot']['scope']['draft_id']);
    $this->assertSame(40, $envelope['tool_result']['completion']['percent']);
    $this->assertSame('get_storyline_draft_status', $envelope['tool_calls'][0]['tool']);
  }

  public function testRoutesServicesAndPageMounts(): void {
    $routes = Yaml::parseFile($this->root() . '/dungeoncrawler_content.routing.yml');
    foreach (['institution_editor_gm_describe' => 'GET', 'institution_editor_gm_execute' => 'POST'] as $suffix => $method) {
      $route = $routes['dungeoncrawler_content.' . $suffix];
      $this->assertSame('/api/institution-editor/drafts/{draft_id}/gm', $route['path']);
      $this->assertSame([$method], $route['methods']);
      $this->assertSame('institution_editor', $route['defaults']['_surface']);
      $this->assertSame('TRUE', $route['requirements']['_user_is_logged_in']);
      $this->assertSame('edit canonical dungeoncrawler storylines', $route['requirements']['_permission']);
      $this->assertSame('[0-9a-f-]{36}', $route['requirements']['draft_id']);
    }
    $this->assertTrue($routes['dungeoncrawler_content.institution_editor_gm_execute']['requirements']['_csrf_request_header_mode']);

    $services = Yaml::parseFile($this->root() . '/dungeoncrawler_content.services.yml', Yaml::PARSE_CUSTOM_TAGS)['services'];
    $this->assertArrayHasKey('dungeoncrawler_content.editor_gm_surface.institution_editor', $services);
    $this->assertSame(InstitutionEditorGmSurface::class, $services['dungeoncrawler_content.editor_gm_surface.institution_editor']['class']);
    $surface_args = $services['dungeoncrawler_content.editor_gm_surface.institution_editor']['arguments'];
    $this->assertSame('@dungeoncrawler_content.storyline_authoring_drafts', $surface_args[0]);
    $this->assertSame('@dungeoncrawler_content.canonical_definitions', $surface_args[1]);
    $this->assertSame('@dungeoncrawler_content.editor_suite', $surface_args[2]);
    $this->assertSame('@dungeoncrawler_content.editor_gm_intent_parser', $surface_args[3]);
    $harness_args = $services['dungeoncrawler_content.editor_gm_harness']['arguments'][0];
    $this->assertContains('@dungeoncrawler_content.editor_gm_surface.institution_editor', $harness_args);
    $this->assertSame(
      '@dungeoncrawler_content.editor_gm_surface.institution_editor',
      $harness_args[array_key_last($harness_args)],
    );

    $schema = json_decode($this->source('config/schemas/editor_gm_request.schema.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $tool_context = $schema['properties']['tool_context'];
    $this->assertContains('institution_editor', $tool_context['properties']['tool_id']['enum']);
    $scope = $tool_context['properties']['scope'];
    $this->assertFalse($scope['additionalProperties']);
    $this->assertArrayHasKey('institution_id', $scope['properties']);
    $this->assertArrayHasKey('family', $scope['properties']);
    $this->assertSame([['required' => ['family']], ['required' => ['institution_id']]], $scope['anyOf']);
    $response_schema = json_decode($this->source('config/schemas/editor_gm_response.schema.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertContains('institution_editor', $response_schema['properties']['tool_id']['enum']);

    $template = $this->source('templates/storyline-institution-editor-page.html.twig');
    $this->assertStringContainsString("surface: 'institution-editor'", $template);
    $this->assertStringContainsString("'gm-preview-institution'", $template);
    $this->assertStringContainsString("'gm-apply-institution'", $template);
    $this->assertStringContainsString("'gm-discard-institution'", $template);

    $script = $this->source('js/institution-editor.js');
    $this->assertStringContainsString("toolId: 'institution_editor'", $script);
    $this->assertStringContainsString('draftId: this.settings.draftId', $script);
    $this->assertStringContainsString('scope: { institution_id: this.settings.institutionId }', $script);
    $this->assertStringContainsString("context.tool_id || 'institution_editor'", $script);
    $this->assertStringContainsString("'profile', 'editing'", $script);
    $this->assertStringContainsString("'institution_id'", $script);
    $this->assertStringContainsString('data-institution-editor-action', $script);

    $controller = $this->source('src/Controller/GmStorylineBuilderController.php');
    $this->assertStringContainsString("'dungeoncrawler_content.institution_editor_gm_describe'", $controller);
    $this->assertStringContainsString("'dungeoncrawler_content.institution_editor_gm_execute'", $controller);
    $this->assertStringContainsString("'institution_id' => \$institution_id", $controller);
    $gm_controller = $this->source('src/Controller/EditorGmController.php');
    $this->assertStringContainsString("'institution_editor' => 'Institution Editor GM'", $gm_controller);
  }

  public function testDelegationToolAndSurfaceRegistration(): void {
    $tool = new DelegateInstitutionEditorTaskTool();
    $definition = $tool->definition();
    $this->assertSame('delegate_institution_editor_task', $definition->name);
    $this->assertTrue($definition->mutating);
    $this->assertSame(['draft_id', 'institution_id', 'name', 'task'], array_column($definition->arguments, 'name'));
    try {
      $tool->execute(['task' => 'add a guild'], new InstitutionEditorGmToolContext(
        self::DRAFT_ID,
        'editing',
        $this->drafts(),
        $this->definitions(),
        self::INSTITUTION_ID,
      ));
      $this->fail('Delegation must run through the harness.');
    }
    catch (\LogicException $e) {
      $this->assertSame('delegate_institution_editor_task_must_run_through_editor_gm_harness', $e->getMessage());
    }

    $storyline = $this->source('src/Service/EditorGm/StorylineBuilderGmSurface.php');
    $this->assertStringContainsString('new DelegateInstitutionEditorTaskTool()', $storyline);
    $this->assertStringContainsString('new DelegateItemEditorTaskTool()', $storyline);
    $harness = $this->source('src/Service/EditorGm/EditorGmHarnessService.php');
    $this->assertStringContainsString('executeInstitutionEditorDelegation', $harness);
    $this->assertStringContainsString("'delegate_institution_editor_task'", $harness);
    $this->assertStringContainsString('institution_editor_delegation_requires_storyline_surface', $harness);
    $this->assertStringContainsString('institution_editor_delegation_draft_missing', $harness);
    $this->assertStringContainsString("'storyline_draft_write_intent'", $harness);
    $this->assertStringContainsString("'delegated_authorization'", $harness);
    $this->assertStringContainsString("'editor_agent_delegation'", $harness);
  }

  public function testIntentParserDelegatesInstitutionWorkToInstitutionEditor(): void {
    $parser = $this->parser();
    $registry = new EditorGmToolRegistry([new DelegateInstitutionEditorTaskTool()], [], NULL);

    $utterance = sprintf(
      'Please delegate to the institution editor GM draft_id: %s institution_id: %s add the missing warehouse',
      self::DRAFT_ID,
      self::INSTITUTION_ID,
    );
    $result = $parser->parse($utterance, [], $registry, 'Storyline Builder');
    $this->assertSame('tool_call', $result['type']);
    $this->assertSame('delegate_institution_editor_task', $result['tool_name']);
    $this->assertTrue($result['authorizes_changes']);
    $this->assertSame($utterance, $result['authorization_evidence']);
    $this->assertSame(self::DRAFT_ID, $result['arguments']['draft_id']);
    $this->assertSame(self::INSTITUTION_ID, $result['arguments']['institution_id']);
    $this->assertSame($utterance, $result['arguments']['task']);
    $this->assertSame('Delegate the authorized institution work to the Institution Editor GM.', $result['reasoning']);

    $without_ids = $parser->parse('Have the institution agent add a guild', [], $registry, 'Storyline Builder');
    $this->assertSame('delegate_institution_editor_task', $without_ids['tool_name']);
    $this->assertArrayNotHasKey('draft_id', $without_ids['arguments']);
    $this->assertArrayNotHasKey('institution_id', $without_ids['arguments']);

    // Only Storyline Builder may delegate to the Institution Editor GM.
    foreach (['District Editor', 'Institution Editor'] as $surface) {
      try {
        $parser->parse('Delegate to the institution editor GM add a guild', [], $registry, $surface);
        $this->fail('Unexpected institution delegation on ' . $surface);
      }
      catch (\RuntimeException $e) {
        $this->assertSame('editor_gm_intent_parser_unavailable', $e->getMessage());
      }
    }

    $source = $this->source('src/Service/EditorGm/EditorGmIntentParser.php');
    $this->assertStringContainsString("\$surface_label === 'Storyline Builder'", $source);
    $this->assertStringContainsString("delegate_institution_editor_task", $source);
    $this->assertStringContainsString("'Institution Editor'", $source);
    $this->assertStringContainsString('Institution Editor GM', $source);
  }

}
