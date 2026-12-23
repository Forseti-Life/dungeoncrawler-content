<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\CharacterCreationGmService;
use Drupal\dungeoncrawler_content\Service\CharacterImagePromptBuilder;
use Drupal\dungeoncrawler_content\Service\CharacterPortraitGenerationService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\ImageGenerationIntegrationService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests guarded portrait persistence.
 *
 * @group dungeoncrawler_content
 */
class CharacterPortraitGenerationServiceTest extends UnitTestCase {

  /**
   * Unbound actors retain portrait generation and legacy mirroring.
   */
  public function testPortraitPersistsForUnboundActor(): void {
    [$service, $db, $integration, $images] = $this->portraitFixture('unbound');
    $integration->method('generateImage')->willReturn([
      'success' => TRUE,
      'output' => ['image_url' => 'https://example.invalid/portrait.png'],
    ]);
    $images->expects($this->once())->method('persistGeneratedImage')->willReturn([
      'stored' => TRUE,
      'url' => '/portrait.png',
    ]);
    $result = $service->generatePortrait([], 42, 1, 1, ['generate' => TRUE, 'force_regenerate' => TRUE]);
    $this->assertTrue($result['storage']['stored']);
    $this->assertSame('/portrait.png', $db->query('SELECT portrait FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
  }

  /**
   * Portrait writes bump the revision and refresh stale validation.
   */
  public function testPortraitWriteRefreshesValidation(): void {
    [$service, $db, $integration, $images, $gm] = $this->portraitFixture('unbound');
    $integration->method('generateImage')->willReturn([
      'success' => TRUE,
      'output' => ['image_url' => 'https://example.invalid/portrait.png'],
    ]);
    $images->method('persistGeneratedImage')->willReturn([
      'stored' => TRUE,
      'url' => '/portrait.png',
    ]);
    $gm->expects($this->once())->method('refreshValidation')->with(42)->willReturn([]);
    $service->generatePortrait([], 42, 1, 1, ['generate' => TRUE, 'force_regenerate' => TRUE]);
    $this->assertSame(2, (int) $db->query('SELECT version FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
  }

  /**
   * Existing portraits still sync their legacy mirror for unbound actors.
   */
  public function testExistingPortraitSyncsForUnboundActor(): void {
    [$service, $db, $integration, $images] = $this->portraitFixture('unbound');
    $integration->expects($this->never())->method('generateImage');
    $images->method('loadImagesForObject')->willReturn([['public_url' => '/existing.png']]);
    $result = $service->generatePortrait([], 42, 1, 1, ['generate' => TRUE]);
    $this->assertSame('already_exists', $result['reason']);
    $this->assertSame('/existing.png', $db->query('SELECT portrait FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
  }

  /**
   * Storage failures propagate and roll back database changes.
   */
  public function testPortraitStorageFailureRollsBack(): void {
    [$service, $db, $integration, $images] = $this->portraitFixture('unbound');
    $integration->method('generateImage')->willReturn([
      'success' => TRUE,
      'output' => ['image_url' => 'https://example.invalid/portrait.png'],
    ]);
    $images->method('persistGeneratedImage')->willReturnCallback(static function () use ($db): array {
      $db->update('dc_campaign_characters')->fields(['portrait' => 'partial'])->condition('id', 42)->execute();
      throw new \RuntimeException('image storage failed');
    });
    try {
      $service->generatePortrait([], 42, 1, 1, ['generate' => TRUE, 'force_regenerate' => TRUE]);
      $this->fail('Storage failures must propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('image storage failed', $exception->getMessage());
    }
    $this->assertSame('old', $db->query('SELECT portrait FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
  }

  /**
   * Builds isolated actor storage and mocked image services.
   */
  private function portraitFixture(string $kind): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, uuid TEXT, campaign_id INTEGER, instance_id TEXT, source_character_id INTEGER, state_data TEXT, portrait TEXT, version INTEGER)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY, actor_uuid TEXT, campaign_id INTEGER, instance_id TEXT, actor_id TEXT, source_character_id INTEGER, source_hash TEXT)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 42,
      'uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
      'campaign_id' => 1,
      'instance_id' => 'actor',
      'source_character_id' => 10,
      'state_data' => $kind === 'marked' ? '{"storyline_actor_source_hash":"unverified"}' : '{}',
      'portrait' => 'old',
      'version' => 1,
    ])->execute();
    if ($kind === 'bound') {
      $this->insertBinding($db);
    }
    $integration = $this->createMock(ImageGenerationIntegrationService::class);
    $integration->method('getIntegrationStatus')->willReturn([
      'configured_provider' => 'gemini',
      'providers' => ['gemini' => ['enabled' => TRUE, 'has_credentials' => TRUE]],
    ]);
    $images = $this->createMock(GeneratedImageRepository::class);
    $prompt = $this->createMock(CharacterImagePromptBuilder::class);
    $principal = $this->createMock(AccountInterface::class);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->with(1)->willReturn($principal);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('user')->willReturn($storage);
    $commands = $this->createMock(ActorCommandProcessor::class);
    $commands->method('commitPrepared')->willReturnCallback(
      static function (string $uuid, int $revision, string $type, array $fields) use ($db): array {
        $db->update('dc_campaign_characters')->fields([
          'portrait' => $fields['portrait'],
          'version' => $revision + 1,
        ])->condition('uuid', $uuid)->execute();
        return ['committed' => TRUE];
      }
    );
    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entity_type_manager);
    $container->set('dungeoncrawler_content.actor_command_processor', $commands);
    \Drupal::setContainer($container);
    $prompt->method('buildPortraitPrompt')->willReturn('Original character portrait');
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $gm = $this->createMock(CharacterCreationGmService::class);
    return [
      new CharacterPortraitGenerationService($integration, $images, $prompt, $db, $logger_factory, $gm),
      $db,
      $integration,
      $images,
      $gm,
    ];
  }

  /**
   * Inserts a valid durable actor binding.
   */
  private function insertBinding(SqliteConnection $db): void {
    $db->insert('dc_storyline_actor_source_bindings')->fields([
      'campaign_character_id' => 42,
      'actor_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
      'campaign_id' => 1,
      'instance_id' => 'actor',
      'actor_id' => 'source-actor',
      'source_character_id' => 10,
      'source_hash' => str_repeat('a', 64),
    ])->execute();
  }

}
