<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationException;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalTemplateGenerationService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\StorylinePublicationStorage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Fixture LLM tests for R7 canonical storyline/quest template generation.
 *
 * @group dungeoncrawler_content
 * @group generation
 */
final class CanonicalTemplateGenerationServiceTest extends TestCase {

  public function testConformingTemplateBundlePublishesCanonicalTemplates(): void {
    $database = $this->database();
    $ai = $this->ai([$this->bundle()]);
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->expects($this->once())->method('saveGeneratedTemplate')
      ->with($this->callback(static fn(array $template): bool => $template['template_id'] === 'runtime-generated'
        && $template['schema_version'] === 'storyline-template-v1'))
      ->willReturn(['version' => '1.0.1', 'publication_id' => 'published-storyline']);
    $quests = $this->createMock(CanonicalQuestTemplateService::class);
    $quests->expects($this->once())->method('saveGeneratedQuestRecord')
      ->with($this->callback(static fn(array $quest): bool => $quest['storyline_template_id'] === 'runtime-generated'))
      ->willReturn(['version' => '1.0.0', 'source_hash' => 'source']);
    $quests->expects($this->once())->method('publishStorylineQuestVersion')
      ->willReturn([
        'template_id' => 'runtime-generated-first-quest',
        'version' => '1.0.1',
        'source_hash' => 'published',
      ]);
    $service = $this->service($ai, $database, $manager, $quests);

    $result = $service->generateStorylineBundle(55, [
      'prompt' => 'bootstrap a sewer informant storyline',
      'theme' => 'sewer',
      'seed' => 42,
    ], TRUE);

    $this->assertSame('canonical_generation', $result['generation_source']);
    $this->assertSame('fixture-model', $result['storyline_definition']['metadata']['generated_by']['model']);
    $this->assertSame('fixture-provider', $result['storyline_definition']['metadata']['generated_by']['provider']);
    $this->assertSame('runtime-generated', $result['published_templates']['storyline']['template_id']);
    $this->assertSame('1.0.1', $result['published_templates']['storyline']['version']);
    $this->assertSame('1.0.1', $result['storyline_definition']['metadata']['version']);
    $this->assertSame('published-storyline', $result['storyline_definition']['metadata']['source_template']['snapshot_id']);
    $this->assertSame('1.0.1', $result['published_templates']['quests'][0]['version']);
    $this->assertSame('1.0.1', $result['storyline_definition']['metadata']['quest_source_captures'][0]['version']);
    $this->assertSame('disabled', $ai->options[0]['thinking']);
  }

  public function testNonconformingThenConformingRetriesWithFindings(): void {
    $bad = $this->bundle();
    unset($bad['quest_templates']);
    $ai = $this->ai([$bad, $this->bundle()]);

    $result = $this->service($ai, $this->database())->generateStorylineBundle(55, [
      'prompt' => 'bootstrap a sewer informant storyline',
      'seed' => 42,
    ], TRUE);

    $this->assertSame('canonical_generation', $result['generation_source']);
    $this->assertSame(2, $ai->calls);
    $this->assertStringContainsString('/quest_templates', $ai->prompts[1]);
  }

  public function testGeneratedBundleReturnsEveryPublishedQuestVersion(): void {
    $bundle = $this->bundle();
    $second = $bundle['quest_templates'][0];
    $second['template_id'] = 'another-quest';
    $bundle['quest_templates'][] = $second;
    $result = $this->service($this->ai([$bundle]), $this->database())->generateStorylineBundle(
      55, ['prompt' => 'Explore the sewers', 'seed' => 42], TRUE,
    );

    $this->assertSame(
      array_column($result['published_templates']['quests'], 'version'),
      array_column($result['quest_templates'], 'version'),
    );
    $this->assertSame(['1.0.1', '1.0.1'], array_column($result['quest_templates'], 'version'));
  }

  /**
   * Generation preserves both quest history and publication atomicity.
   */
  public function testGeneratedStorylineCapturesQuestVersionsAcrossRegeneration(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $schema = dungeoncrawler_content_schema();
    foreach ([
      'dc_canonical_storylines', 'dc_canonical_storyline_versions',
      'dc_canonical_quests', 'dc_canonical_quest_owners',
      'dc_canonical_quest_source_versions', 'dc_canonical_quest_publications',
    ] as $table) {
      $database->schema()->createTable($table, $schema[$table]);
    }
    $manager = new class(
      $database, $this->loggerFactory(), $this->createMock(UuidInterface::class),
      $this->createMock(CampaignStateService::class), $this->createMock(StateValidationService::class),
    ) extends StorylineManagerService {

      /**
       * This fixture creates only the tables needed for publication.
       */
      protected function assertCanonicalStorylineStorageReady(): void {}

    };
    $quests = new CanonicalQuestTemplateService($database);
    $first_bundle = $this->bundle();
    $second_bundle = $first_bundle;
    $second_bundle['quest_templates'][0]['name'] = 'A different lead';
    $ai = $this->ai([$first_bundle, $second_bundle]);
    $service = $this->service($ai, $database, $manager, $quests);
    $request = ['prompt' => 'Explore the sewers', 'seed' => 42];

    $first = $service->generateStorylineBundle(55, $request, TRUE);
    $second = $service->generateStorylineBundle(55, $request, TRUE);
    $first_capture = $first['storyline_definition']['metadata']['quest_source_captures'][0];
    $second_capture = $second['storyline_definition']['metadata']['quest_source_captures'][0];
    $this->assertSame(['quest_id', 'version'], array_keys($first_capture));
    $this->assertSame(['quest_id', 'version'], array_keys($second_capture));
    $this->assertSame('1.0.1', $first_capture['version']);
    $this->assertSame('1.0.2', $second_capture['version']);
    $this->assertSame($first_capture['version'], $first['quest_templates'][0]['version']);
    $this->assertSame($second_capture['version'], $second['quest_templates'][0]['version']);
    $this->assertSame('Follow the Sluice Lead', $quests->requirePublishedQuestTemplateRow($first_capture['quest_id'], $first_capture['version'])['name']);
    $this->assertSame('A different lead', $quests->requirePublishedQuestTemplateRow($second_capture['quest_id'], $second_capture['version'])['name']);
    $publications = new StorylinePublicationStorage($database);
    $this->assertSame([$first_capture], $publications->loadVersion('runtime-generated', '1.0.0')['template_data']['metadata']['quest_source_captures']);
    $this->assertSame([$second_capture], $publications->loadVersion('runtime-generated', '1.0.1')['template_data']['metadata']['quest_source_captures']);
    $this->assertSame($publications->loadVersion('runtime-generated', '1.0.0')['publication_id'], $first['storyline_definition']['metadata']['source_template']['snapshot_id']);
    $this->assertSame('1.0.1', $second['storyline_definition']['metadata']['source_template']['version']);
    $database->query('CREATE TABLE {dc_campaign_quests} (source_template_id TEXT, template_version TEXT)');
    $database->insert('dc_campaign_quests')->fields([
      'source_template_id' => $first_capture['quest_id'],
      'template_version' => '2.3.8',
    ])->execute();
    $third = $service->generateStorylineBundle(55, $request, TRUE);
    $this->assertSame('2.3.9', $third['published_templates']['quests'][0]['version']);
    $this->assertSame('2.3.9', $third['quest_templates'][0]['version']);
    $database->getClientConnection()->exec("CREATE TRIGGER reject_generated_story BEFORE INSERT ON dc_canonical_storyline_versions BEGIN SELECT RAISE(FAIL, 'reject storyline'); END");
    try {
      $service->generateStorylineBundle(55, $request, TRUE);
      $this->fail('A failed storyline publication must roll back its quest publication.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('reject storyline', $exception->getMessage());
    }
    $this->assertSame(3, (int) $database->select('dc_canonical_quest_publications', 'p')->countQuery()->execute()->fetchField());
    $this->assertSame('1.0.2', $manager->getTemplate('runtime-generated')['version']);
  }

  public function testQuestOwnershipConflictRollsBackGeneratedStoryline(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {test_generated_storylines} (template_id TEXT)');
    $database->query('CREATE TABLE {dc_canonical_quests} (id INTEGER PRIMARY KEY, template_id TEXT, version TEXT, storyline_template_id TEXT, name TEXT)');
    $database->query('CREATE TABLE {dc_canonical_quest_owners} (template_id TEXT PRIMARY KEY, lock_marker INTEGER NOT NULL DEFAULT 0, initialized INTEGER NOT NULL DEFAULT 0, storyline_template_id TEXT)');
    $database->insert('dc_canonical_quests')->fields([
      'template_id' => 'runtime-generated-first-quest',
      'version' => '1.0.0',
      'storyline_template_id' => 'owner',
      'name' => 'Original quest',
    ])->execute();
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('saveGeneratedTemplate')->willReturnCallback(static function (array $template) use ($database): array {
      $database->insert('test_generated_storylines')->fields(['template_id' => $template['template_id']])->execute();
      return ['version' => $template['version']];
    });
    $quests = new CanonicalQuestTemplateService($database);
    try {
      $this->service($this->ai([$this->bundle()]), $database, $manager, $quests)->generateStorylineBundle(55, [
        'prompt' => 'bootstrap a sewer informant storyline', 'seed' => 42,
      ], TRUE);
      $this->fail('Quest ownership conflicts must abort publication.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_record_owned_elsewhere:runtime-generated-first-quest:owner', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {test_generated_storylines}')->fetchField());
    $this->assertSame('Original quest', $database->select('dc_canonical_quests', 'q')
      ->fields('q', ['name'])->condition('template_id', 'runtime-generated-first-quest')->execute()->fetchField());
  }

  public function testNonconformingTwiceHardFails(): void {
    $bad = $this->bundle();
    unset($bad['quest_templates']);
    $ai = $this->ai([$bad, $bad]);

    $this->expectException(CanonicalGenerationException::class);
    $this->expectExceptionMessage('generation_nonconforming');

    try {
      $this->service($ai, $this->database())->generateStorylineBundle(55, [
        'prompt' => 'bootstrap a sewer informant storyline',
        'seed' => 42,
      ], TRUE);
    }
    catch (CanonicalGenerationException $e) {
      $this->assertSame('/quest_templates', $e->getFindings()[0]['pointer']);
      throw $e;
    }
  }

  public function testProviderUnavailableHardFails(): void {
    $this->expectException(CanonicalGenerationException::class);
    $this->expectExceptionMessage('generation_provider_unavailable');

    $this->service(NULL, $this->database())->generateStorylineBundle(55, [
      'prompt' => 'bootstrap a sewer informant storyline',
      'seed' => 42,
    ], TRUE);
  }

  public function testReviewedOriginalQuestUsesCanonicalPublicationPath(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $schema = dungeoncrawler_content_schema();
    foreach ([
      'dc_canonical_quests', 'dc_canonical_quest_owners',
      'dc_canonical_quest_source_versions', 'dc_canonical_quest_publications',
    ] as $table) {
      $database->schema()->createTable($table, $schema[$table]);
    }
    $quests = new CanonicalQuestTemplateService($database);
    $service = $this->service(NULL, $database, NULL, $quests);
    $template = [
      'schema_version' => 'quest-template-v1',
      'template_id' => 'original-island-exploration',
      'version' => '1.0.0',
      'name' => 'Chart the Passage',
      'description' => 'Explore the original island passages.',
      'quest_type' => 'main',
      'level_min' => 1,
      'level_max' => 4,
      'tags' => ['island'],
      'objectives_schema' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'visit-first-room',
          'type' => 'explore',
          'description' => 'Explore the first room.',
          'next_step' => 'Travel to the first room.',
          'location_id' => 'pinned-room-placement',
          'completion_criteria' => [
            'kind' => 'flag',
            'metric' => 'discovered',
            'required_value' => TRUE,
            'description' => 'Complete when the room is discovered.',
          ],
        ]],
      ]],
      'rewards_schema' => ['xp' => ['base' => 50, 'per_level' => 0]],
      'metadata' => [
        'rights_status' => 'project_original',
        'reviewed_by' => 1,
        'source_release_id' => 'reviewed-revision',
      ],
    ];
    $published = $service->publishQuestTemplate($template);
    $this->assertSame('original-island-exploration', $published['template_id']);
    $this->assertSame('1.0.0', $published['version']);
    $this->assertSame('Chart the Passage',
      $quests->requirePublishedQuestTemplateRow($published['template_id'], $published['version'])['name']);
    try {
      $service->publishQuestTemplate($template);
      $this->fail('A published quest version must not be overwritten.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('quest_published_version_immutable:original-island-exploration:1.0.0', $exception->getMessage());
    }
    $database->update('dc_canonical_quests')->fields(['name' => 'Changed draft'])->execute();
    $this->assertSame('Chart the Passage',
      $quests->requireCanonicalQuestTemplateRow($published['template_id'], $published['version'])['name']);

    $database->getClientConnection()->exec(
      "CREATE TRIGGER reject_quest_publication BEFORE INSERT ON dc_canonical_quest_publications BEGIN SELECT RAISE(FAIL, 'reject quest publication'); END"
    );
    $other = $template;
    $other['template_id'] = 'another-original-quest';
    try {
      $service->publishQuestTemplate($other);
      $this->fail('A failed quest publication must roll back the source write.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('reject quest publication', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->select('dc_canonical_quests', 'q')
      ->condition('template_id', $other['template_id'])->countQuery()->execute()->fetchField());

    $template['metadata']['rights_status'] = 'unreviewed';
    $this->expectException(CanonicalGenerationException::class);
    $this->expectExceptionMessage('generation_nonconforming');
    $service->publishQuestTemplate($template);
  }

  private function service(?object $ai, Connection $database, ?StorylineManagerService $manager = NULL, ?CanonicalQuestTemplateService $quests = NULL): CanonicalTemplateGenerationService {
    $core = new CanonicalGenerationService($ai, $this->time(), $this->loggerFactory());
    if ($manager === NULL) {
      $manager = $this->createMock(StorylineManagerService::class);
      $manager->method('saveGeneratedTemplate')->willReturnCallback(static fn(array $template): array => [
        'version' => $template['version'], 'publication_id' => 'published-storyline',
      ]);
    }
    if ($quests === NULL) {
      $quests = $this->createMock(CanonicalQuestTemplateService::class);
      $quests->method('saveGeneratedQuestRecord')->willReturn(['version' => '1.0.0', 'source_hash' => 'source']);
      $quests->method('publishStorylineQuestVersion')->willReturnCallback(static fn(string $id): array => [
        'template_id' => $id, 'version' => '1.0.1', 'source_hash' => 'published',
      ]);
    }
    return new CanonicalTemplateGenerationService($database, $core, new DefinitionSchemaValidator(), $manager, $quests);
  }

  private function database(): Connection {
    $database = $this->createMock(Connection::class);
    $database->method('startTransaction')->willReturn(new class {
      public function rollBack(): void {}
    });
    return $database;
  }

  private function ai(array $responses): object {
    return new class($responses) {
      public int $calls = 0;
      public array $prompts = [];
      public array $options = [];

      public function __construct(private array $responses) {}

      public function invokeModelDirect(string $prompt, string $module, string $operation, array $metadata, array $options): array {
        $this->prompts[] = $prompt;
        $this->options[] = $options;
        $response = $this->responses[min($this->calls, count($this->responses) - 1)];
        $this->calls++;
        return [
          'success' => TRUE,
          'response' => json_encode($response, JSON_UNESCAPED_SLASHES),
          'model_id' => 'fixture-model',
          'provider' => 'fixture-provider',
          'finish_reason' => 'stop',
          'reasoning_tokens' => 0,
        ];
      }
    };
  }

  private function loggerFactory(): LoggerChannelFactoryInterface {
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    return $factory;
  }

  private function time(): TimeInterface {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1788888888);
    return $time;
  }

  private function bundle(): array {
    return [
      'storyline_template' => [
        'template_id' => 'runtime-generated',
        'name' => 'Runtime Generated',
        'synopsis' => 'A generated sewer storyline.',
        'goal' => 'Find the source of the sewer warnings.',
        'quest_giver_name' => 'Mara Cisternwatch',
        'lead_text' => 'Mara points the party toward the lower sluice.',
      ],
      'quest_templates' => [[
        'template_id' => 'runtime-generated-first-quest',
        'name' => 'Follow the Sluice Lead',
        'description' => 'Follow Mara’s lead to the lower sluice.',
        'quest_type' => 'main',
        'level_min' => 1,
        'level_max' => 4,
        'objectives_schema' => [[
          'phase' => 1,
          'objectives' => [[
            'objective_id' => 'follow-sluice-lead',
            'type' => 'explore',
            'description' => 'Reach the lower sluice.',
            'next_step' => 'Travel to the lower sluice.',
            'completion_criteria' => [
              'kind' => 'flag',
              'metric' => 'sluice_reached',
              'description' => 'The party reaches the lower sluice.',
              'required_value' => TRUE,
            ],
          ]],
        ]],
        'rewards_schema' => ['xp' => 80],
      ]],
    ];
  }

}
