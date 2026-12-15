<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Controller\CharacterApiController;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\CharacterCanonicalizer;
use Drupal\dungeoncrawler_content\Service\CharacterCreationGmService;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\NameGeneratorService;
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
    $repository = $this->createMock(CharacterRepository::class);
    $repository->method('loadCharacter')->willReturnCallback(static function (int $id) use ($db): ?object {
      $row = $db->select('dc_campaign_characters', 'c')
        ->fields('c')
        ->condition('id', $id)
        ->execute()
        ->fetchObject();
      return $row ?: NULL;
    });
    $repository->method('extractHotColumnsFromData')->willReturn([
      'hp_current' => 0,
      'hp_max' => 0,
      'armor_class' => 10,
      'experience_points' => 0,
    ]);
    $canonicalizer = $this->createMock(CharacterCanonicalizer::class);
    $canonicalizer->method('canonicalizeCharacterData')->willReturnCallback(static fn(array $data): array => $data);
    $actor_commands = $this->createMock(ActorCommandProcessor::class);
    $actor_commands->method('commitPrepared')->willReturnCallback(static function (string $uuid, int $revision, string $type, array $fields) use ($db): array {
      $db->update('dc_campaign_characters')
        ->fields(['name' => $fields['name']])
        ->condition('id', 1)
        ->execute();
      return ['committed' => TRUE, 'actor_row_id' => 1];
    });
    $actor_commands->method('createPrepared')->willReturnCallback(static function (string $type, array $fields) use ($db): array {
      $id = $db->insert('dc_campaign_characters')->fields([
        'uuid' => 'new-actor-uuid',
        'uid' => 1,
        'name' => $fields['name'],
        'character_data' => $fields['character_data'],
        'lifecycle_state' => $fields['lifecycle_state'],
        'status' => $fields['status'],
      ])->execute();
      return ['committed' => TRUE, 'actor_row_id' => (int) $id];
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
    $controller = new class($repository, $canonicalizer, $actor_commands, $this->createMock(NameGeneratorService::class), $this->createMock(CharacterCreationGmService::class), $resolver, $csrf, $account) extends CharacterApiController {
      public function __construct($repository, $canonicalizer, $actor_commands, $name_generator, $gm, $resolver, $csrf, private AccountInterface $account) {
        parent::__construct($repository, $canonicalizer, $actor_commands, $name_generator, $gm, $resolver, $csrf);
      }
      public function currentUser() {
        return $this->account;
      }
    };
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $container = new ContainerBuilder();
    $container->set('database', $db);
    $container->set('logger.factory', $logger_factory);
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

}
