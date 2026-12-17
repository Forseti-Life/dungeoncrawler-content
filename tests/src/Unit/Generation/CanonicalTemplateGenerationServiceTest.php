<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationException;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalTemplateGenerationService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Fixture LLM tests for R7 canonical storyline/quest template generation.
 *
 * @group dungeoncrawler_content
 * @group generation
 */
final class CanonicalTemplateGenerationServiceTest extends TestCase {

  public function testConformingTemplateBundleDoesNotPublishCampaignContent(): void {
    $database = $this->database();
    $ai = $this->ai([$this->bundle()]);
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->expects($this->never())->method('saveGeneratedTemplate');
    $quests = $this->createMock(CanonicalQuestTemplateService::class);
    $quests->expects($this->never())->method('saveGeneratedQuestRecord');
    $quests->expects($this->never())->method('publishStorylineQuestVersion');
    $service = $this->service($ai, $database, $manager, $quests);

    $result = $service->generateStorylineBundle(55, [
      'prompt' => 'bootstrap a sewer informant storyline',
      'theme' => 'sewer',
      'seed' => 42,
    ], TRUE);

    $this->assertSame('canonical_generation', $result['generation_source']);
    $this->assertSame('fixture-model', $result['storyline_definition']['metadata']['generated_by']['model']);
    $this->assertSame('fixture-provider', $result['storyline_definition']['metadata']['generated_by']['provider']);
    $this->assertArrayNotHasKey('published_templates', $result);
    $this->assertArrayNotHasKey('source_template', $result['storyline_definition']['metadata']);
    $this->assertArrayNotHasKey('quest_source_captures', $result['storyline_definition']['metadata']);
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

  public function testGeneratedBundleReturnsEveryCampaignQuestDefinition(): void {
    $bundle = $this->bundle();
    $second = $bundle['quest_templates'][0];
    $second['template_id'] = 'another-quest';
    $bundle['quest_templates'][] = $second;
    $result = $this->service($this->ai([$bundle]), $this->database())->generateStorylineBundle(
      55, ['prompt' => 'Explore the sewers', 'seed' => 42], TRUE,
    );

    $ids = array_column($result['quest_templates'], 'template_id');
    $this->assertCount(2, $ids);
    $this->assertStringStartsWith('generated-quest-', $ids[0]);
    $this->assertSame($ids[0] . '-2', $ids[1]);
    $this->assertSame($ids[0], $result['storyline_definition']['questline']['primary_quest_id']);
  }

  public function testGeneratedQuestsGetDistinctIdsAndExpansionKeepsItsId(): void {
    $service = $this->service($this->ai([$this->bundle(), $this->bundle(), $this->bundle()]), $this->database());
    $first = $service->generateStorylineBundle(55, ['prompt' => 'Explore', 'seed' => 42], TRUE);
    $second = $service->generateStorylineBundle(55, ['prompt' => 'Explore', 'seed' => 42], TRUE);
    $id = $first['quest_templates'][0]['template_id'];
    $this->assertNotSame($id, $second['quest_templates'][0]['template_id']);

    $expanded = $service->generateStorylineBundle(55, [
      'prompt' => 'Explore',
      'seed' => 42,
      'first_quest_id' => $id,
      'entry_district_id' => 'district-a',
    ], FALSE);
    $this->assertSame($id, $expanded['quest_templates'][0]['template_id']);
    $this->assertSame($id, $expanded['storyline_definition']['questline']['primary_quest_id']);
    $this->assertSame('district-a', $expanded['campaign_outline']['entry_dungeon']['district_id']);
    $this->assertSame('district-a', $expanded['quest_templates'][0]['entry_point_district_id']);
  }

  public function testGeneratedQuestDoesNotChangeCanonicalQuestWithSameId(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {test_generated_storylines} (template_id TEXT)');
    $database->query('CREATE TABLE {dc_canonical_quests} (id INTEGER PRIMARY KEY, template_id TEXT, version TEXT, storyline_template_id TEXT, name TEXT, gm_notes TEXT)');
    $database->query('CREATE TABLE {dc_canonical_quest_owners} (template_id TEXT PRIMARY KEY, lock_marker INTEGER NOT NULL DEFAULT 0, initialized INTEGER NOT NULL DEFAULT 0, storyline_template_id TEXT)');
    $database->insert('dc_canonical_quests')->fields([
      'template_id' => 'runtime-generated-first-quest',
      'version' => '1.0.0',
      'storyline_template_id' => 'owner',
      'name' => 'Original quest',
    ])->execute();
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->expects($this->never())->method('saveGeneratedTemplate');
    $quests = new CanonicalQuestTemplateService($database);
    $this->service($this->ai([$this->bundle()]), $database, $manager, $quests)->generateStorylineBundle(55, [
      'prompt' => 'bootstrap a sewer informant storyline', 'seed' => 42,
    ], TRUE);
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
