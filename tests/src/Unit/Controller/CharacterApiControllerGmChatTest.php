<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Controller\CharacterApiController;
use Drupal\dungeoncrawler_content\Service\CharacterCreationGmService;
use Drupal\dungeoncrawler_content\Service\CharacterManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Unit tests for GM chat controller validation.
 *
 * @group dungeoncrawler_content
 * @group controller
 * @group unit
 */
class CharacterApiControllerGmChatTest extends TestCase {

  public function testCharacterSaveRollsBackWhenFollowerSynchronizationFails(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options),
      $options,
    );
    $db->query('CREATE TABLE {dc_campaign_characters} (
      id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, campaign_id INTEGER, character_id INTEGER,
      source_character_id INTEGER, instance_id TEXT, uid INTEGER, name TEXT, level INTEGER,
      ancestry TEXT, class TEXT, hp_current INTEGER, hp_max INTEGER, armor_class INTEGER,
      experience_points INTEGER, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER,
      character_data TEXT, default_locations TEXT, portrait TEXT, lifecycle_state TEXT,
      status INTEGER, created INTEGER, changed INTEGER
    )');
    $db->insert('dc_campaign_characters')->fields(['id' => 1, 'uid' => 1, 'name' => 'Before'])->execute();
    $manager = $this->createMock(CharacterManager::class);
    $manager->method('loadCharacter')->willReturn((object) [
      'id' => 1, 'uid' => 1, 'name' => 'Before', 'ancestry' => '', 'class' => '',
    ]);
    $manager->method('canonicalizeCharacterData')->willReturnCallback(static fn(array $data): array => $data);
    $manager->method('extractHotColumnsFromData')->willReturn(['hp_current' => 0, 'hp_max' => 0, 'armor_class' => 10, 'experience_points' => 0]);
    $manager->method('updateCharacter')->willReturnCallback(static function ($id, array $fields) use ($db): bool {
      $db->update('dc_campaign_characters')->fields(['name' => $fields['name']])->condition('id', $id)->execute();
      return TRUE;
    });
    $fail = TRUE;
    $resolver = $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService::class);
    $resolver->method('ensureCanonicalLibraryFollowerDataset')->willReturnCallback(static function () use (&$fail): array {
      if ($fail) {
        throw new \RuntimeException('follower_sync_failed');
      }
      return [];
    });
    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->method('validate')->willReturn(TRUE);
    $account = $this->createMock(AccountInterface::class);
    $account->method('isAuthenticated')->willReturn(TRUE);
    $account->method('id')->willReturn('1');
    $controller = new class($manager, $this->createMock(CharacterCreationGmService::class), $resolver, $csrf, $account) extends CharacterApiController {
      public function __construct($manager, $gm, $resolver, $csrf, private AccountInterface $account) {
        parent::__construct($manager, $gm, $resolver, $csrf);
      }
      public function currentUser() {
        return $this->account;
      }
    };
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $clock = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(123);
    $uuid = $this->createMock(\Drupal\Component\Uuid\UuidInterface::class);
    $uuid->method('generate')->willReturn('new-uuid');
    $container = new ContainerBuilder();
    $container->set('database', $db);
    $container->set('logger.factory', $logger_factory);
    $container->set('datetime.time', $clock);
    $container->set('uuid', $uuid);
    Drupal::setContainer($container);

    $request = static function (array $body): Request {
      $request = new Request([], [], [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR));
      $request->headers->set('X-CSRF-Token', 'valid');
      return $request;
    };
    $this->assertSame(500, $controller->saveCharacter($request(['character_id' => 1, 'name' => 'Changed']))->getStatusCode());
    $this->assertSame('Before', $db->query('SELECT name FROM {dc_campaign_characters} WHERE id = 1')->fetchField());
    $this->assertSame(500, $controller->saveCharacter($request(['name' => 'New']))->getStatusCode());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters}')->fetchField());
    $fail = FALSE;
    $this->assertSame(200, $controller->saveCharacter($request(['character_id' => 1, 'name' => 'Changed']))->getStatusCode());
    $this->assertSame('Changed', $db->query('SELECT name FROM {dc_campaign_characters} WHERE id = 1')->fetchField());
    $this->assertSame(200, $controller->saveCharacter($request(['name' => 'New']))->getStatusCode());
    $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters}')->fetchField());
  }

  /**
   * Tests blank GM chat messages are rejected before service execution.
   */
  public function testGmChatRejectsBlankMessage(): void {
    $character_manager = $this->createMock(CharacterManager::class);
    $gm_service = $this->createMock(CharacterCreationGmService::class);
    $gm_service->expects($this->never())->method('handleMessage');

    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->expects($this->once())
      ->method('validate')
      ->with('valid-token', 'rest')
      ->willReturn(TRUE);

    $account = $this->createMock(AccountInterface::class);
    $account->method('isAuthenticated')->willReturn(TRUE);

    $controller = new class($character_manager, $gm_service, $csrf, $account) extends CharacterApiController {
      public function __construct(CharacterManager $character_manager, CharacterCreationGmService $character_creation_gm, CsrfTokenGenerator $csrf_token, private AccountInterface $account) {
        parent::__construct($character_manager, $character_creation_gm, $csrf_token);
      }

      public function currentUser() {
        return $this->account;
      }
    };

    $request = new Request([], [], [], [], [], [], json_encode([
      'step' => 1,
      'message' => '   ',
    ]));
    $request->headers->set('X-CSRF-Token', 'valid-token');

    $response = $controller->gmChat($request);
    $payload = json_decode((string) $response->getContent(), TRUE);

    $this->assertSame(400, $response->getStatusCode());
    $this->assertFalse($payload['success'] ?? TRUE);
    $this->assertSame('Message is required', $payload['error'] ?? '');
  }

  /**
   * Tests successful GM chat responses expose reload intent to the client.
   */
  public function testGmChatReturnsReloadRequiredFlag(): void {
    $character_manager = $this->createMock(CharacterManager::class);
    $gm_service = $this->createMock(CharacterCreationGmService::class);
    $gm_service->expects($this->once())
      ->method('handleMessage')
      ->with(NULL, NULL, 1, 'Recommend a class.')
      ->willReturn([
        'reply' => 'Try fighter.',
        'character_id' => 42,
        'step' => 1,
        'history' => [['role' => 'assistant', 'content' => 'Try fighter.']],
        'applied_updates' => [],
        'reload_required' => FALSE,
        'reload_url' => '/characters/create/step/1?character_id=42',
        'summary' => ['step' => 1],
      ]);

    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->expects($this->once())
      ->method('validate')
      ->with('valid-token', 'rest')
      ->willReturn(TRUE);

    $account = $this->createMock(AccountInterface::class);
    $account->method('isAuthenticated')->willReturn(TRUE);

    $controller = new class($character_manager, $gm_service, $csrf, $account) extends CharacterApiController {
      public function __construct(CharacterManager $character_manager, CharacterCreationGmService $character_creation_gm, CsrfTokenGenerator $csrf_token, private AccountInterface $account) {
        parent::__construct($character_manager, $character_creation_gm, $csrf_token);
      }

      public function currentUser() {
        return $this->account;
      }
    };

    $request = new Request([], [], [], [], [], [], json_encode([
      'step' => 1,
      'message' => 'Recommend a class.',
    ]));
    $request->headers->set('X-CSRF-Token', 'valid-token');

    $response = $controller->gmChat($request);
    $payload = json_decode((string) $response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($payload['success'] ?? FALSE);
    $this->assertArrayHasKey('reload_required', $payload);
    $this->assertFalse($payload['reload_required']);
    $this->assertSame('/characters/create/step/1?character_id=42', $payload['reload_url'] ?? '');
  }

  /**
   * Tests validation errors preserve their client status code.
   */
  public function testGmChatReturnsClientValidationStatus(): void {
    $character_manager = $this->createMock(CharacterManager::class);
    $gm_service = $this->createMock(CharacterCreationGmService::class);
    $gm_service->expects($this->once())
      ->method('handleMessage')
      ->willThrowException(new \InvalidArgumentException('GM faction creation update is incomplete.', 400));

    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->expects($this->once())
      ->method('validate')
      ->with('valid-token', 'rest')
      ->willReturn(TRUE);

    $account = $this->createMock(AccountInterface::class);
    $account->method('isAuthenticated')->willReturn(TRUE);

    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->with('dungeoncrawler_content')->willReturn($logger);
    $container = new ContainerBuilder();
    $container->set('logger.factory', $logger_factory);
    Drupal::setContainer($container);

    $controller = new class($character_manager, $gm_service, $csrf, $account) extends CharacterApiController {
      public function __construct(CharacterManager $character_manager, CharacterCreationGmService $character_creation_gm, CsrfTokenGenerator $csrf_token, private AccountInterface $account) {
        parent::__construct($character_manager, $character_creation_gm, $csrf_token);
      }

      public function currentUser() {
        return $this->account;
      }
    };

    $request = new Request([], [], [], [], [], [], json_encode([
      'step' => 1,
      'message' => 'Create a new dockside faction.',
    ]));
    $request->headers->set('X-CSRF-Token', 'valid-token');

    $response = $controller->gmChat($request);
    $payload = json_decode((string) $response->getContent(), TRUE);

    $this->assertSame(400, $response->getStatusCode());
    $this->assertFalse($payload['success'] ?? TRUE);
    $this->assertSame('GM faction creation update is incomplete.', $payload['error'] ?? '');
  }

}
