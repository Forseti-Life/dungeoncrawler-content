<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ContentRegistry;
use Drupal\dungeoncrawler_content\Service\CanonicalItemVersionStorage;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests ContentRegistry normalization and packaged imports.
 *
 * @group dungeoncrawler_content
 * @group content
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\ContentRegistry
 */
class ContentRegistryTest extends UnitTestCase {

  /**
   * Current item sources are captured in batches without creating history.
   */
  public function testUpdateCapturesOnlyMissingCurrentItemPublications(): void {
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    [, $database] = $this->itemRegistryFixture();
    for ($i = 0; $i < 101; $i++) {
      $database->insert('dungeoncrawler_content_registry')->fields([
        'content_type' => 'item',
        'content_id' => 'item-' . $i,
        'name' => 'Current ' . $i,
        'version' => '2',
        'tags' => '[]',
        'schema_data' => '{}',
      ])->execute();
    }
    $database->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'spell',
      'content_id' => 'spell',
      'name' => 'Spell',
      'version' => '2',
      'tags' => '[]',
      'schema_data' => '{}',
    ])->execute();
    $database->insert('dc_canonical_item_publications')->fields([
      'item_id' => 'item-0',
      'version' => '1',
      'source_data' => '{"name":"Historical"}',
    ])->execute();
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('database', $database);
    \Drupal::setContainer($container);
    try {
      $sandbox = [];
      dungeoncrawler_content_update_10267($sandbox);
      $this->assertLessThan(1, $sandbox['#finished']);
      dungeoncrawler_content_update_10267($sandbox);
      $this->assertSame(1, $sandbox['#finished']);
      $this->assertSame(101, $sandbox['processed']);
      $storage = new CanonicalItemVersionStorage($database);
      $this->assertSame('Current 0', $storage->loadCurrent('item-0')['name']);
      $this->assertSame('Historical', $storage->load('item-0', '1')['name']);
      $this->assertSame(102, (int) $database->select('dc_canonical_item_publications', 'p')->countQuery()->execute()->fetchField());
      $sandbox = [];
      dungeoncrawler_content_update_10267($sandbox);
      $this->assertSame(1, $sandbox['#finished']);
      $this->assertSame(0, $sandbox['processed']);
    }
    finally {
      $previous !== NULL ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testItemImportsPreserveVersionsAndRejectSameVersionChanges(): void {
    [$registry, $database] = $this->itemRegistryFixture();
    $item = [
      'content_id' => 'lantern', 'name' => 'Old lantern', 'level' => 1,
      'rarity' => 'common', 'tags' => [], 'schema_data' => ['name' => 'Old lantern'],
      'source_file' => 'items/lantern.json', 'version' => 'live-aon',
    ];
    $registry->writeRecord('item', $item);
    $registry->writeRecord('item', $item);
    $item['name'] = 'New lantern';
    $item['schema_data']['name'] = 'New lantern';
    $item['version'] = '1.0';
    $registry->writeRecord('item', $item);

    $versions = new CanonicalItemVersionStorage($database);
    $this->assertSame('Old lantern', $versions->load('lantern', 'live-aon')['name']);
    $this->assertSame('New lantern', $versions->load('lantern', '1.0')['name']);
    $item['name'] = 'Changed without a version';
    try {
      $registry->writeRecord('item', $item);
      $this->fail('A changed item must not reuse a version.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('canonical_item_version_conflict:lantern:1.0', $exception->getMessage());
    }
    $row = $database->select('dungeoncrawler_content_registry', 'r')->fields('r')
      ->condition('content_id', 'lantern')->execute()->fetchAssoc();
    $this->assertSame('New lantern', $row['name']);
    $this->assertSame('1.0', $row['version']);
  }

  public function testItemUpdatesPreserveOldVersionAndRollBackConflicts(): void {
    [$registry, $database] = $this->itemRegistryFixture();
    $database->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'lantern', 'name' => 'Old',
      'version' => 'live-aon', 'schema_data' => '{"name":"Old"}',
    ])->execute();
    $this->assertTrue($registry->updateContent('item', 'lantern', [
      'content_id' => 'lantern', 'name' => 'New', 'item_type' => 'equipment', 'version' => '2.0',
    ]));
    $versions = new CanonicalItemVersionStorage($database);
    $this->assertSame('Old', $versions->load('lantern', 'live-aon')['name']);
    $this->assertSame('New', $versions->load('lantern', '2.0')['name']);
    try {
      $registry->updateContent('item', 'lantern', [
        'content_id' => 'lantern', 'name' => 'Conflict', 'item_type' => 'equipment', 'version' => '2.0',
      ]);
      $this->fail('A changed item must not reuse a version.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('canonical_item_version_conflict:lantern:2.0', $exception->getMessage());
    }
    $this->assertSame('New', $database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['name'])->condition('content_id', 'lantern')->execute()->fetchField());
  }

  private function itemRegistryFixture(): array {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_file TEXT, version TEXT, created INTEGER, updated INTEGER, UNIQUE(content_type, content_id))');
    $database->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY(item_id, version))');
    $registry = new class($database, $this->createMock(LoggerChannelFactoryInterface::class)) extends ContentRegistry {
      public function __construct($database, $logger) {
        $this->database = $database;
        $this->loggerFactory = $logger;
      }

      public function writeRecord(string $type, array $record): void {
        $this->upsertRegistryRecord($type, $record);
      }

      public function validateContent(string $content_type, array $content_data): array {
        return ['valid' => TRUE, 'errors' => []];
      }
    };
    return [$registry, $database];
  }

  /**
   * @covers ::normalizeContentData
   */
  public function testNormalizeContentDataCanonicalizesSpellIds(): void {
    $registry = $this->buildRegistry();

    $data = $registry->normalizeContentData('spell', [
      'id' => 'acid_splash',
      'spell_id' => 'acid_splash',
      'content_id' => 'acid_splash',
      'spell_type' => 'CANTRIP',
      'school' => 'EVOCATION',
      'rarity' => 'COMMON',
      'save_type' => "basic_reflex_or_will_(target's_choice)",
    ]);

    $this->assertSame('acid-splash', $data['id']);
    $this->assertSame('acid-splash', $data['spell_id']);
    $this->assertSame('acid-splash', $data['content_id']);
    $this->assertSame('cantrip', $data['spell_type']);
    $this->assertSame('evocation', $data['school']);
    $this->assertSame('common', $data['rarity']);
    $this->assertSame('basic_reflex_or_will_choice', $data['save_type']);
  }

  /**
   * @covers ::normalizeContentData
   */
  public function testNormalizeContentDataCanonicalizesFeatIds(): void {
    $registry = $this->buildRegistry();

    $data = $registry->normalizeContentData('feat', [
      'id' => 'Unconventional_Weaponry',
      'feat_id' => 'Unconventional_Weaponry',
      'content_id' => 'Unconventional_Weaponry',
      'type' => 'GENERAL',
      'source_book' => 'APG',
      'class' => 'Battle Oracle',
      'ancestry' => 'Half-Elf',
      'skill' => 'Arcana',
      'traits' => ['General', 'Human'],
    ]);

    $this->assertSame('unconventional-weaponry', $data['id']);
    $this->assertSame('unconventional-weaponry', $data['feat_id']);
    $this->assertSame('unconventional-weaponry', $data['content_id']);
    $this->assertSame('general', $data['type']);
    $this->assertSame('apg', $data['source_book']);
    $this->assertSame('battle-oracle', $data['class']);
    $this->assertSame('half-elf', $data['ancestry']);
    $this->assertSame('arcana', $data['skill']);
    $this->assertSame(['General', 'Human'], $data['traits']);
  }

  /**
   * @covers ::getContentTypes
   */
  public function testGetContentTypesIncludesSpell(): void {
    $registry = $this->buildRegistry();
    $this->assertContains('spell', $registry->getContentTypes());
  }

  /**
   * @covers ::getContentTypes
   */
  public function testGetContentTypesIncludesFeat(): void {
    $registry = $this->buildRegistry();
    $this->assertContains('feat', $registry->getContentTypes());
  }

  /**
   * @covers ::importContentFromJson
   * @covers ::prepareRegistryRecords
   * @covers ::prepareRegistryRecord
   */
  public function testImportContentFromJsonSupportsSpellIntermediaryPayloads(): void {
    $validator = $this->createMock(StateValidationService::class);
    $validator->method('validateSpellDefinition')->willReturn(['valid' => TRUE, 'errors' => []]);
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT)');
    $registry = new class($validator, $database) extends ContentRegistry {

      public array $upserts = [];

      public function __construct(StateValidationService $validator, SqliteConnection $database) {
        $this->stateValidationService = $validator;
        $this->database = $database;
        $this->loggerFactory = new class {
          public function get(string $channel): object {
            return new class {
              public function warning(string $message, array $context = []): void {}
              public function error(string $message, array $context = []): void {}
              public function notice(string $message, array $context = []): void {}
            };
          }
        };
      }

      protected function getImportDirectories(string $content_type): array {
        return ['/tmp'];
      }

      protected function scanForJsonFiles(string $dir): array {
        return ['__spell_payload__'];
      }

      protected function loadJsonFile(string $file): array {
        return [
          'records' => [
            [
              'content_type' => 'spell',
              'content_id' => 'acid_splash',
              'name' => 'Acid Splash',
              'level' => 0,
              'rarity' => 'common',
              'tags' => ['arcane', 'cantrip', 'evocation', 'primal'],
              'schema_data' => [
                'id' => 'acid_splash',
                'name' => 'Acid Splash',
                'rank' => 0,
                'spell_type' => 'cantrip',
                'school' => 'evocation',
                'traditions' => ['arcane', 'primal'],
                'components' => ['somatic', 'verbal'],
                'rarity' => 'common',
              ],
              'source_file' => 'intermediary/PF2E Core Rulebook - Fourth Printing.txt',
              'version' => 'core-raw-text-v1',
            ],
          ],
          'needs_review' => [
            [
              'content_type' => 'spell',
              'content_id' => 'broken_spell',
              'name' => 'Broken Spell',
            ],
          ],
        ];
      }

      protected function sanitizeTextFields(array $data): array {
        return $data;
      }

      protected function upsertRegistryRecord(string $content_type, array $record): void {
        $this->upserts[] = [$content_type, $record];
      }

    };

    $count = $registry->importContentFromJson('spell');

    $this->assertSame(1, $count);
    $this->assertCount(1, $registry->upserts);
    $this->assertSame('spell', $registry->upserts[0][0]);
    $this->assertSame('acid-splash', $registry->upserts[0][1]['content_id']);
    $this->assertSame('acid-splash', $registry->upserts[0][1]['schema_data']['id']);
    $this->assertSame('acid-splash', $registry->upserts[0][1]['schema_data']['spell_id']);
    $this->assertSame(0, $registry->upserts[0][1]['schema_data']['level']);
    $this->assertSame('intermediary/PF2E Core Rulebook - Fourth Printing.txt', $registry->upserts[0][1]['source_file']);
  }

  /**
   * @covers ::importContentFromJson
   * @covers ::prepareRegistryRecords
   * @covers ::prepareRegistryRecord
   */
  public function testImportContentFromJsonSupportsPackagedFeatRecords(): void {
    $validator = $this->createMock(StateValidationService::class);
    $validator->method('validateFeatDefinition')->willReturn(['valid' => TRUE, 'errors' => []]);
    $registry = new class($validator) extends ContentRegistry {

      public array $upserts = [];

      public function __construct(StateValidationService $validator) {
        $this->stateValidationService = $validator;
        $this->loggerFactory = new class {
          public function get(string $channel): object {
            return new class {
              public function warning(string $message, array $context = []): void {}
              public function error(string $message, array $context = []): void {}
              public function notice(string $message, array $context = []): void {}
            };
          }
        };
      }

      protected function getImportDirectories(string $content_type): array {
        return ['/tmp'];
      }

      protected function scanForJsonFiles(string $dir): array {
        return ['/tmp/character-manager-bootstrap.json'];
      }

      protected function loadJsonFile(string $file): array {
        return [
          'records' => [[
            'content_type' => 'feat',
            'content_id' => 'Unconventional_Weaponry',
            'name' => 'Unconventional Weaponry',
            'level' => 1,
            'schema_data' => [
              'id' => 'Unconventional_Weaponry',
              'feat_id' => 'Unconventional_Weaponry',
              'content_id' => 'Unconventional_Weaponry',
              'name' => 'Unconventional Weaponry',
              'type' => 'GENERAL',
              'level' => 1,
              'source_book' => 'CRB',
              'traits' => ['Human'],
              'prerequisites' => 'none',
              'benefit' => 'Choose one uncommon weapon.',
            ],
            'source_file' => 'feats/character-manager-bootstrap.json',
            'version' => 'character-manager-bootstrap-v1',
          ]],
        ];
      }

      protected function upsertRegistryRecord(string $content_type, array $record): void {
        $this->upserts[] = [$content_type, $record];
      }

    };

    $count = $registry->importContentFromJson('feat');

    $this->assertSame(1, $count);
    $this->assertCount(1, $registry->upserts);
    $this->assertSame('feat', $registry->upserts[0][0]);
    $this->assertSame('unconventional-weaponry', $registry->upserts[0][1]['content_id']);
    $this->assertSame('general', $registry->upserts[0][1]['schema_data']['type']);
    $this->assertSame('feats/character-manager-bootstrap.json', $registry->upserts[0][1]['source_file']);
    $this->assertSame('character-manager-bootstrap-v1', $registry->upserts[0][1]['version']);
  }

  /**
   * @covers ::normalizeContentIdAliases
   */
  public function testNormalizeContentIdAliasesNormalizesConfiguredFields(): void {
    $registry = $this->buildRegistry();
    $method = new \ReflectionMethod($registry, 'normalizeContentIdAliases');
    $method->setAccessible(TRUE);

    $normalized = $method->invoke(
      $registry,
      [
        'id' => ' Acid_Arrow ',
        'spell_id' => 'ACID_ARROW',
        'content_id' => 'acid_arrow',
      ],
      ['id', 'spell_id', 'content_id'],
      static fn(string $value): string => strtolower(str_replace('_', '-', trim($value)))
    );

    $this->assertSame('acid-arrow', $normalized['id']);
    $this->assertSame('acid-arrow', $normalized['spell_id']);
    $this->assertSame('acid-arrow', $normalized['content_id']);
  }

  /**
   * @covers ::normalizeContentIdAliases
   */
  public function testNormalizeContentIdAliasesSkipsEmptyOrNonStringValues(): void {
    $registry = $this->buildRegistry();
    $method = new \ReflectionMethod($registry, 'normalizeContentIdAliases');
    $method->setAccessible(TRUE);

    $normalized = $method->invoke(
      $registry,
      [
        'id' => '',
        'spell_id' => 42,
        'content_id' => "Dragon's Fury",
      ],
      ['id', 'spell_id', 'content_id'],
      static fn(string $value): string => trim($value)
    );

    $this->assertSame('', $normalized['id']);
    $this->assertSame(42, $normalized['spell_id']);
    $this->assertSame("Dragon's Fury", $normalized['content_id']);
  }

  /**
   * Builds a lightweight registry instance for normalization tests.
   */
  private function buildRegistry(): ContentRegistry {
    return new class extends ContentRegistry {

      /**
       * Test double constructor avoids Drupal service lookup.
       */
      public function __construct() {}

    };
  }

}
