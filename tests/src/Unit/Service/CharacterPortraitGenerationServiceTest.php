<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\CharacterImagePromptBuilder;
use Drupal\dungeoncrawler_content\Service\CharacterPortraitGenerationService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\ImageGenerationIntegrationService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Tests guarded portrait persistence.
 *
 * @group dungeoncrawler_content
 */
class CharacterPortraitGenerationServiceTest extends UnitTestCase {

  /**
   * Bound and marked actors fail before generating or persisting an image.
   */
  public function testPortraitRejectsBoundAndMarkedActors(): void {
    foreach (['bound', 'marked'] as $kind) {
      [$service, $db, $integration, $images] = $this->portraitFixture($kind);
      $integration->expects($this->never())->method('generateImage');
      $images->expects($this->never())->method('persistGeneratedImage');
      try {
        $service->generatePortrait([], 42, 1, 1, ['generate' => TRUE, 'force_regenerate' => TRUE]);
        $this->fail('A bound or marked actor must not receive a portrait.');
      }
      catch (\DomainException $exception) {
        $this->assertSame('storyline_actor_portrait_replacement_forbidden:42', $exception->getMessage());
      }
      $this->assertSame('old', $db->query('SELECT portrait FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
    }
  }

  /**
   * Binding created during generation prevents later portrait persistence.
   */
  public function testPortraitRechecksBindingAfterGeneration(): void {
    [$service, $db, $integration, $images] = $this->portraitFixture('unbound');
    $integration->method('generateImage')->willReturnCallback(function () use ($db): array {
      $this->insertBinding($db);
      return ['success' => TRUE, 'output' => ['image_url' => 'https://example.invalid/portrait.png']];
    });
    $images->expects($this->never())->method('persistGeneratedImage');
    try {
      $service->generatePortrait([], 42, 1, 1, ['generate' => TRUE, 'force_regenerate' => TRUE]);
      $this->fail('A newly bound actor must not receive an image link.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_portrait_replacement_forbidden:42', $exception->getMessage());
    }
    $this->assertSame('old', $db->query('SELECT portrait FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_actor_source_bindings}')->fetchField());
  }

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
   * An actor bound during the existing-image lookup cannot be mirrored.
   */
  public function testExistingPortraitRechecksBindingBeforeMirror(): void {
    [$service, $db, $integration, $images] = $this->portraitFixture('unbound');
    $integration->expects($this->never())->method('generateImage');
    $images->method('loadImagesForObject')->willReturnCallback(function () use ($db): array {
      $this->insertBinding($db);
      return [['public_url' => '/existing.png']];
    });
    try {
      $service->generatePortrait([], 42, 1, 1, ['generate' => TRUE]);
      $this->fail('A newly bound actor must not receive the mirror.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_portrait_replacement_forbidden:42', $exception->getMessage());
    }
    $this->assertSame('old', $db->query('SELECT portrait FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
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
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, uuid TEXT, campaign_id INTEGER, instance_id TEXT, source_character_id INTEGER, state_data TEXT, portrait TEXT)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY, actor_uuid TEXT, campaign_id INTEGER, instance_id TEXT, actor_id TEXT, source_character_id INTEGER, source_hash TEXT)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 42,
      'uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
      'campaign_id' => 1,
      'instance_id' => 'actor',
      'source_character_id' => 10,
      'state_data' => $kind === 'marked' ? '{"storyline_actor_source_hash":"unverified"}' : '{}',
      'portrait' => 'old',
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
    $prompt->method('buildPortraitPrompt')->willReturn('Original character portrait');
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    return [
      new CharacterPortraitGenerationService($integration, $images, $prompt, $db, $logger_factory),
      $db,
      $integration,
      $images,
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
