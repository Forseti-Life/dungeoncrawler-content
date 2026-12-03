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

  public function testConformingTemplateBundlePublishesCanonicalTemplates(): void {
    $database = $this->database();
    $ai = $this->ai([$this->bundle()]);
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->expects($this->once())->method('saveGeneratedTemplate')
      ->with($this->callback(static fn(array $template): bool => $template['template_id'] === 'runtime-generated'
        && $template['schema_version'] === 'storyline-template-v1'));
    $quests = $this->createMock(CanonicalQuestTemplateService::class);
    $quests->expects($this->once())->method('saveGeneratedQuestRecord')
      ->with($this->callback(static fn(array $quest): bool => $quest['storyline_template_id'] === 'runtime-generated'))
      ->willReturn([]);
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
      return [];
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
    $quests = $this->createMock(CanonicalQuestTemplateService::class);
    $quests->expects($this->once())->method('saveGeneratedQuestRecord')->willReturn([]);
    $service = $this->service(NULL, $this->database(), NULL, $quests);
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
    $this->assertSame('original-island-exploration', $service->publishQuestTemplate($template)['template_id']);

    $template['metadata']['rights_status'] = 'unreviewed';
    $this->expectException(CanonicalGenerationException::class);
    $this->expectExceptionMessage('generation_nonconforming');
    $service->publishQuestTemplate($template);
  }

  private function service(?object $ai, Connection $database, ?StorylineManagerService $manager = NULL, ?CanonicalQuestTemplateService $quests = NULL): CanonicalTemplateGenerationService {
    $core = new CanonicalGenerationService($ai, $this->time(), $this->loggerFactory());
    return new CanonicalTemplateGenerationService($database, $core, new DefinitionSchemaValidator(), $manager ?? $this->createMock(StorylineManagerService::class), $quests ?? $this->createMock(CanonicalQuestTemplateService::class));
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
