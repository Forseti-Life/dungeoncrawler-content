<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Schema;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorDefinitionMirror;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\CharacterCreationValidationService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A creature is an actor definition whose class is `creature`.
 *
 * @group dungeoncrawler_content
 */
final class CanonicalDefinitionCreatureTest extends TestCase {

  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  public function testIsCreatureReadsTheActorDefinitionClass(): void {
    $definitions = $this->service([
      $this->actor('sump-beast', 'creature', 2),
      $this->actor('tavern-keeper', 'innkeeper', 3),
      // Only the exact class counts; species and role do not.
      $this->actor('beast-tamer', 'ranger', 3, ['species' => 'creature', 'role' => 'creature']),
    ]);

    $this->assertTrue($definitions->isCreature('sump-beast'));
    $this->assertFalse($definitions->isCreature('tavern-keeper'));
    $this->assertFalse($definitions->isCreature('beast-tamer'));
  }

  public function testIsCreatureHardFailsForAMissingDefinition(): void {
    $definitions = $this->service([$this->actor('sump-beast', 'creature', 2)]);

    $this->expectException(\OutOfBoundsException::class);
    $this->expectExceptionMessage('definition_missing:actor:no-such-actor');
    $definitions->isCreature('no-such-actor');
  }

  public function testCreatureIsNotADefinitionFamily(): void {
    $definitions = $this->service([]);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('definition_family_unsupported');
    $definitions->publishedDefinitions('creature', []);
  }

  public function testCreatureClassUsesCreatureAncestryAndSkipsPcAncestryRules(): void {
    $this->assertTrue(CharacterCreationValidationService::isCreatureCharacter([
      'class' => 'creature',
      'ancestry' => '',
    ]));
    $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Service/CharacterCreationValidationService.php');
    $this->assertStringContainsString("if (\$is_creature && \$step >= 2 && \$step <= 7)", $source);
    $this->assertStringContainsString("'skipped' => 'creature_ancestry'", $source);
    $form_source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Form/CharacterCreationStepForm.php');
    $this->assertStringContainsString('$next_step = 8;', $form_source);
    $mirror_source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Service/Actor/ActorDefinitionMirror.php');
    $this->assertStringContainsString("\$stored['step'] = 8;", $mirror_source);
    $controller_source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Controller/CharacterSetupController.php');
    $this->assertStringContainsString('$active_step = 8;', $controller_source);
  }

  public function testPublishedActorDefinitionsSelectByClassLevelAndTags(): void {
    $definitions = $this->service([
      $this->actor('drowned-dead', 'creature', 3, ['traits' => ['Undead'], 'max_hp' => 40]),
      $this->actor('sump-beast', 'creature', 2, ['spawn' => ['encounter_themes' => ['sewer']], 'rarity' => 'uncommon']),
      $this->actor('sewer-warden', 'guard', 2, ['traits' => ['sewer']]),
      $this->actor('ancient-ooze', 'creature', 9, ['traits' => ['sewer']]),
      $this->actor('retired-rat', 'creature', 2, ['traits' => ['sewer']]),
      // Fails the actor schema: a definition must record its hit points.
      ['state_data' => ['name' => 'Husk', 'class' => 'creature', 'level' => 2, 'traits' => ['sewer'], 'conditions' => []]] + $this->actor('husk', 'creature', 2),
    ], ['actor:retired-rat']);

    $selected = $definitions->publishedDefinitions('actor', [
      'class' => 'creature',
      'level_min' => 1,
      'level_max' => 4,
      'tags_any' => ['Sewer', 'undead'],
    ]);

    $this->assertSame(['sump-beast', 'drowned-dead'], array_column($selected, 'definition_id'));
    $this->assertSame(['actor', 'actor'], array_column($selected, 'family'));
    $this->assertSame([2, 3], array_column($selected, 'level'));
    $this->assertSame(['sewer'], $selected[0]['tags']);
    $this->assertSame('uncommon', $selected[0]['rarity']);
    $this->assertSame(40, $selected[1]['payload']['state_data']['max_hp']);
    $this->assertSame('npc', $selected[1]['payload']['actor_type']);
  }

  public function testPublishedActorDefinitionsRequireAClass(): void {
    $definitions = $this->service([$this->actor('sump-beast', 'creature', 2)]);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('published_definition_class_required');
    $definitions->publishedDefinitions('actor', ['level_min' => 1]);
  }

  /**
   * An unambiguous exact actor can be frozen.
   */
  public function testSnapshotCapturesOneExactActorSource(): void {
    $snapshot = $this->service([$this->actor('guide', 'guard', 2)])->placementSnapshot('actor', 'guide');

    $this->assertTrue(CanonicalDefinitionService::placementSnapshotMatches($snapshot, 'actor', 'guide', '1.0.0'));
  }

  /**
   * Database collation must not substitute a different actor identity.
   */
  public function testSnapshotRejectsDifferentlySpelledActorSource(): void {
    $definitions = $this->service([$this->actor('Guide', 'guard', 2)]);

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('definition_snapshot_source_identity_mismatch:actor:guide');
    $definitions->placementSnapshot('actor', 'guide');
  }

  /**
   * Multiple actor versions must not be resolved by arbitrary row order.
   */
  public function testSnapshotRejectsMultipleActorSources(): void {
    $older = $this->actor('guide', 'guard', 2);
    $older['version'] = '0.9.0';
    $definitions = $this->service([$older, $this->actor('guide', 'guard', 2)]);

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('definition_snapshot_source_ambiguous:actor:guide');
    $definitions->placementSnapshot('actor', 'guide');
  }

  /**
   * Database collation must not substitute a different registry identity.
   */
  public function testSnapshotRejectsDifferentlySpelledRegistrySource(): void {
    $definitions = $this->service([], [], [
      [
        'content_id' => 'Key',
        'content_type' => 'item',
        'name' => 'Key',
        'version' => '1.0.0',
        'schema_data' => '{}',
      ],
    ]);

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('definition_snapshot_source_identity_mismatch:item:key');
    $definitions->placementSnapshot('item', 'key');
  }

  /**
   * An unambiguous exact registry entry can be frozen.
   */
  public function testSnapshotCapturesOneExactRegistrySource(): void {
    $snapshot = $this->service([], [], [
      [
        'content_id' => 'key',
        'content_type' => 'item',
        'name' => 'Key',
        'version' => '1.0.0',
        'schema_data' => '{}',
      ],
    ])->placementSnapshot('item', 'key');

    $this->assertTrue(CanonicalDefinitionService::placementSnapshotMatches($snapshot, 'item', 'key', '1.0.0'));
  }

  public function testActorAndItemEditsAdvanceTheirVersionWithoutRoomReferences(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_id TEXT, content_type TEXT, name TEXT, version TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, updated INTEGER, created INTEGER, source_file TEXT)');
    $database->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY (item_id, version))');
    $database->query('CREATE TABLE {dungeoncrawler_content_room_versions} (room_id TEXT, version_id TEXT, version TEXT, room_payload TEXT)');
    $database->query('CREATE TABLE {dc_canonical_actors} (actor_id TEXT, version TEXT, display_name TEXT, actor_type TEXT, source_module TEXT, metadata TEXT, state_data TEXT, updated_at INTEGER)');
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('definitionRecords')->willReturn([$this->actor('guide', 'guard', 2, ['max_hp' => 20])]);
    $mirror->expects($this->once())->method('mirror')
      ->with('guide', $this->callback(static fn(array $payload): bool => $payload['version'] === '1.0.1'))
      ->willReturn(['status' => 'updated']);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_definition_mirror', $mirror);
    $container->set('current_user', $this->createMock(AccountProxyInterface::class));
    \Drupal::setContainer($container);
    $definitions = new CanonicalDefinitionService($database, new DefinitionSchemaValidator());
    $actor = [
      'actor_id' => 'guide', 'version' => '1.0.0', 'actor_type' => 'npc', 'display_name' => 'Guide',
      'state_data' => ['name' => 'Guide', 'class' => 'guard', 'level' => 2, 'hp_current' => 20, 'max_hp' => 20, 'conditions' => []],
    ];
    $this->assertSame('1.0.1', $definitions->saveDefinition('actor', 'guide', $actor, '1.0.0')['version']);

    $item = [
      'schema_version' => '1.0.0', 'item_id' => 'key', 'name' => 'Key',
      'item_type' => 'held_item', 'level' => 1, 'rarity' => 'common',
      'traits' => [], 'description' => 'An iron key.',
    ];
    $this->assertSame('1.0.0', $definitions->saveDefinition('item', NULL, $item)['version']);
    $database->delete('dc_canonical_item_publications')->condition('item_id', 'key')->execute();
    $item['description'] = 'An old iron key.';
    $saved = $definitions->saveDefinition('item', 'key', $item, '1.0.0');
    $this->assertSame('1.0.1', $saved['version']);
    $this->assertSame([], $saved['affected_rooms']);
    $this->assertSame('1.0.1', $definitions->currentVersion('item', 'key'));
    $versions = new \Drupal\dungeoncrawler_content\Service\CanonicalItemVersionStorage($database);
    $this->assertSame('An iron key.', json_decode($versions->load('key', '1.0.0')['schema_data'], TRUE)['description']);
    $this->assertSame('An old iron key.', json_decode($versions->load('key', '1.0.1')['schema_data'], TRUE)['description']);
  }

  public function testItemEditRejectsConcurrentVersionChange(): void {
    $options = ['database' => ':memory:'];
    $database = new class(SqliteConnection::open($options), $options) extends SqliteConnection {
      public bool $advanceBeforeTransaction = FALSE;

      public function startTransaction($name = '') {
        if ($this->advanceBeforeTransaction) {
          $this->advanceBeforeTransaction = FALSE;
          $this->update('dungeoncrawler_content_registry')->fields(['version' => '1.0.1'])
            ->condition('content_id', 'key')->execute();
        }
        return parent::startTransaction($name);
      }
    };
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_id TEXT, content_type TEXT, name TEXT, version TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, updated INTEGER, created INTEGER, source_file TEXT)');
    $database->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY (item_id, version))');
    $database->query('CREATE TABLE {dungeoncrawler_content_room_versions} (room_id TEXT, version_id TEXT, version TEXT, room_payload TEXT)');
    $definitions = new CanonicalDefinitionService($database, new DefinitionSchemaValidator());
    $item = [
      'schema_version' => '1.0.0', 'item_id' => 'key', 'name' => 'Key',
      'item_type' => 'held_item', 'level' => 1, 'rarity' => 'common',
      'traits' => [], 'description' => 'An iron key.',
    ];
    $definitions->saveDefinition('item', NULL, $item);
    $database->advanceBeforeTransaction = TRUE;
    $item['description'] = 'A changed key.';
    try {
      $definitions->saveDefinition('item', 'key', $item, '1.0.0');
      $this->fail('A concurrent edit must not be overwritten.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('definition_version_conflict', $exception->getMessage());
    }
    $row = $database->select('dungeoncrawler_content_registry', 'r')->fields('r')
      ->condition('content_id', 'key')->execute()->fetchAssoc();
    $this->assertSame('1.0.1', $row['version']);
    $this->assertSame('An iron key.', json_decode($row['schema_data'], TRUE)['description']);
  }

  /**
   * Recorded v1 placement history survives registry edits and deletion.
   */
  public function testRecordedItemPlacementSnapshotRetainsHistory(): void {
    [$definitions, $db] = $this->snapshotDatabaseFixture(TRUE);
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $db->schema()->createTable('dc_canonical_item_definition_versions', dungeoncrawler_content_schema()['dc_canonical_item_definition_versions']);
    $db->update('dungeoncrawler_content_registry')->fields(['schema_data' => '{"amount":1.0}'])->execute();
    $pin = $definitions->describeStorylineItemDefinition('key');
    $this->assertSame(1.0, $pin['snapshot']['payload']['amount']);
    $this->assertSame($pin, $definitions->recordCurrentStorylineItemDefinition('key', $pin['snapshot_hash']));
    $this->assertSame($pin, $definitions->recordCurrentStorylineItemDefinition('key', $pin['snapshot_hash']));
    $db->update('dungeoncrawler_content_registry')->fields(['schema_data' => '{"amount":1}'])->execute();
    $this->assertNotSame($pin['snapshot_hash'], $definitions->describeStorylineItemDefinition('key')['snapshot_hash']);
    try {
      $definitions->recordCurrentStorylineItemDefinition('key', $pin['snapshot_hash']);
      $this->fail('A stale snapshot must not be recorded as current.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_item_definition_revision_conflict:key', $exception->getMessage());
    }
    $db->delete('dungeoncrawler_content_registry')->execute();
    $this->assertSame($pin, $definitions->describeRecordedStorylineItemDefinition('key', $pin['snapshot_hash']));
    $db->update('dc_canonical_item_definition_versions')->fields(['snapshot_data' => '{}'])->execute();
    $this->expectExceptionMessage('storyline_item_definition_history_invalid:key:');
    $definitions->describeRecordedStorylineItemDefinition('key', $pin['snapshot_hash']);
  }

  /**
   * A modified history write rolls back rather than claiming success.
   */
  public function testRecordedItemPlacementSnapshotRejectsAlteredWrite(): void {
    [$definitions, $db] = $this->snapshotDatabaseFixture(TRUE);
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $db->schema()->createTable('dc_canonical_item_definition_versions', dungeoncrawler_content_schema()['dc_canonical_item_definition_versions']);
    $pin = $definitions->describeStorylineItemDefinition('key');
    $db->getClientConnection()->exec("CREATE TRIGGER alter_item_definition AFTER INSERT ON dc_canonical_item_definition_versions BEGIN UPDATE dc_canonical_item_definition_versions SET snapshot_data = '{}' WHERE snapshot_hash = NEW.snapshot_hash; END");
    try {
      $definitions->recordCurrentStorylineItemDefinition('key', $pin['snapshot_hash']);
      $this->fail('An altered snapshot write must fail.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringStartsWith('storyline_item_definition_history_invalid:key:', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_item_definition_versions}')->fetchField());
  }

  /**
   * Recorded history cannot bypass current quarantine decisions.
   */
  public function testRecordedItemPlacementSnapshotRespectsQuarantine(): void {
    [$definitions, $db] = $this->snapshotDatabaseFixture(TRUE);
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $db->schema()->createTable('dc_canonical_item_definition_versions', dungeoncrawler_content_schema()['dc_canonical_item_definition_versions']);
    $pin = $definitions->describeStorylineItemDefinition('key');
    $definitions->recordCurrentStorylineItemDefinition('key', $pin['snapshot_hash']);
    $db->insert('dungeoncrawler_content_definition_quarantine')->fields(['family' => 'item', 'definition_id' => 'key'])->execute();
    $this->expectExceptionMessage('definition_quarantined:item:key');
    $definitions->describeRecordedStorylineItemDefinition('key', $pin['snapshot_hash']);
  }

  /**
   * Missing storage, source, and incorrect identity cannot produce history.
   */
  public function testRecordedItemPlacementSnapshotRejectsMissingInputsAndWrongIdentity(): void {
    [$definitions, $db] = $this->snapshotDatabaseFixture(TRUE);
    $pin = $definitions->describeStorylineItemDefinition('key');
    try {
      $definitions->recordCurrentStorylineItemDefinition('key', $pin['snapshot_hash']);
      $this->fail('Missing history storage must fail.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_item_definition_history_unavailable', $exception->getMessage());
    }
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $db->schema()->createTable('dc_canonical_item_definition_versions', dungeoncrawler_content_schema()['dc_canonical_item_definition_versions']);
    $definitions->recordCurrentStorylineItemDefinition('key', $pin['snapshot_hash']);
    try {
      $definitions->describeRecordedStorylineItemDefinition('other', $pin['snapshot_hash']);
      $this->fail('A snapshot cannot be read under a different item identity.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringStartsWith('storyline_item_definition_history_invalid:other:', $exception->getMessage());
    }
    $db->delete('dungeoncrawler_content_registry')->execute();
    try {
      $definitions->recordCurrentStorylineItemDefinition('key', $pin['snapshot_hash']);
      $this->fail('A missing current source must fail.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_item_definition_source_invalid:key', $exception->getMessage());
    }
    $db->schema()->dropTable('dungeoncrawler_content_definition_quarantine');
    $this->expectExceptionMessage('definition_quarantine_storage_unavailable:item:key');
    $definitions->describeRecordedStorylineItemDefinition('key', $pin['snapshot_hash']);
  }

  /**
   * Ignored writes cannot be reported as recorded history.
   */
  public function testRecordedItemPlacementSnapshotRejectsIgnoredWrite(): void {
    [$definitions, $db] = $this->snapshotDatabaseFixture(TRUE);
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $db->schema()->createTable('dc_canonical_item_definition_versions', dungeoncrawler_content_schema()['dc_canonical_item_definition_versions']);
    $pin = $definitions->describeStorylineItemDefinition('key');
    $db->getClientConnection()->exec('CREATE TRIGGER ignore_item_definition BEFORE INSERT ON dc_canonical_item_definition_versions BEGIN SELECT RAISE(IGNORE); END');
    try {
      $definitions->recordCurrentStorylineItemDefinition('key', $pin['snapshot_hash']);
      $this->fail('An ignored snapshot write must fail.');
    }
    catch (\OutOfBoundsException $exception) {
      $this->assertStringStartsWith('storyline_item_definition_history_missing:key:', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_item_definition_versions}')->fetchField());
  }

  /**
   * Snapshot creation requires quarantine evidence for both source families.
   */
  #[DataProvider('snapshotFamilyProvider')]
  public function testSnapshotRejectsUnavailableQuarantineStorage(string $family, string $id): void {
    [$definitions] = $this->snapshotDatabaseFixture(FALSE);

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('definition_quarantine_storage_unavailable:' . $family . ':' . $id);
    $definitions->placementSnapshot($family, $id);
  }

  /**
   * A quarantined source cannot be frozen, even if it is in the library.
   */
  #[DataProvider('snapshotFamilyProvider')]
  public function testSnapshotRejectsQuarantinedSource(string $family, string $id): void {
    [$definitions, $db] = $this->snapshotDatabaseFixture(TRUE);
    $db->insert('dungeoncrawler_content_definition_quarantine')->fields([
      'family' => $family,
      'definition_id' => $id,
    ])->execute();

    $this->expectException(\OutOfBoundsException::class);
    $this->expectExceptionMessage('definition_quarantined:' . $family . ':' . $id);
    $definitions->placementSnapshot($family, $id);
  }

  /**
   * Provides snapshot definition families.
   */
  public static function snapshotFamilyProvider(): array {
    return [
      'actor' => ['actor', 'guide'],
      'item' => ['item', 'key'],
    ];
  }

  /**
   * Other quarantined definitions do not prevent an exact healthy capture.
   */
  public function testSnapshotAllowsUnquarantinedRegistrySource(): void {
    [$definitions, $db] = $this->snapshotDatabaseFixture(TRUE);
    $db->insert('dungeoncrawler_content_definition_quarantine')->fields([
      'family' => 'actor',
      'definition_id' => 'key',
    ])->execute();
    $snapshot = $definitions->placementSnapshot('item', 'key');
    $this->assertTrue(CanonicalDefinitionService::placementSnapshotMatches($snapshot, 'item', 'key', '1.0.0'));
  }

  /**
   * Malformed source payloads cannot be silently frozen as empty definitions.
   */
  #[DataProvider('invalidSnapshotPayloadProvider')]
  public function testSnapshotRejectsInvalidRegistryPayload(string $payload): void {
    [$definitions, $db] = $this->snapshotDatabaseFixture(TRUE);
    $db->update('dungeoncrawler_content_registry')
      ->fields(['schema_data' => $payload])
      ->condition('content_id', 'key')
      ->execute();

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('definition_snapshot_source_invalid:item:key');
    $definitions->placementSnapshot('item', 'key');
  }

  /**
   * Provides invalid registry payloads.
   */
  public static function invalidSnapshotPayloadProvider(): array {
    return [
      'invalid JSON' => ['{'],
      'scalar JSON' => ['null'],
      'array JSON' => ['[]'],
    ];
  }

  /**
   * Registry content type must also match exactly.
   */
  public function testSnapshotRejectsDifferentlySpelledRegistryFamily(): void {
    $definitions = $this->service([], [], [
      [
        'content_id' => 'key',
        'content_type' => 'Item',
        'name' => 'Key',
        'version' => '1.0.0',
        'schema_data' => '{}',
      ],
    ]);

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('definition_snapshot_source_identity_mismatch:item:key');
    $definitions->placementSnapshot('item', 'key');
  }

  /**
   * Ambiguous registry rows cannot be frozen.
   */
  public function testSnapshotRejectsAmbiguousRegistrySources(): void {
    $row = [
      'content_id' => 'key',
      'content_type' => 'item',
      'name' => 'Key',
      'version' => '1.0.0',
      'schema_data' => '{}',
    ];
    $definitions = $this->service([], [], [$row, $row]);

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('definition_snapshot_source_ambiguous:item:key');
    $definitions->placementSnapshot('item', 'key');
  }

  /**
   * Snapshot identity must be canonical before any lookup.
   */
  public function testSnapshotRejectsWhitespaceInRequestedIdentity(): void {
    $definitions = $this->service([$this->actor('guide', 'guard', 2)]);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('definition_snapshot_identity_invalid:actor: guide');
    $definitions->placementSnapshot('actor', ' guide');
  }

  /**
   * Actor source and placeable definition must represent the same edit.
   */
  public function testActorSnapshotMustMatchCapturedRuntimeSource(): void {
    $actor = $this->actor('guide', 'guard', 2);
    $definitions = $this->service([$actor]);
    $snapshot = $definitions->placementSnapshot('actor', 'guide');
    $mirror = new ActorDefinitionMirror(
      $this->createMock(Connection::class),
      $this->createMock(CharacterRepository::class),
      $this->createMock(ActorCommandProcessor::class),
      $definitions,
    );
    \Drupal::getContainer()->set('dungeoncrawler_content.actor_definition_mirror', $mirror);
    $stored = $actor['state_data'] + [
      'canonical_actor_version' => '1.0.0',
      'canonical_definition' => ['source_module' => NULL, 'metadata' => NULL],
    ];
    $source = [
      'name' => 'Guide',
      'character_data' => json_encode($stored, JSON_THROW_ON_ERROR),
    ];
    $definitions->assertActorSnapshotMatchesSource('guide', $snapshot, $source);
    $this->addToAssertionCount(1);

    foreach ([
      ['name' => 'Changed'] + $source,
      ['character_data' => json_encode(['canonical_actor_version' => '1.0.1'] + $stored, JSON_THROW_ON_ERROR)] + $source,
      ['character_data' => json_encode(['class' => 'wizard'] + $stored, JSON_THROW_ON_ERROR)] + $source,
    ] as $changed_source) {
      try {
        $definitions->assertActorSnapshotMatchesSource('guide', $snapshot, $changed_source);
        $this->fail('Differing actor inputs must be rejected.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_actor_definition_source_conflict:guide', $exception->getMessage());
      }
    }
  }

  /**
   * Actor placement history survives library edits and deletion.
   */
  public function testRecordedActorDefinitionSurvivesLibraryChanges(): void {
    [$definitions, $db] = $this->actorDefinitionHistoryFixture();
    $first = $definitions->describeStorylineActorDefinition('guide');
    $this->assertSame($first, $definitions->recordCurrentStorylineActorDefinition('guide', $first['snapshot_hash']));
    $this->assertSame($first, $definitions->recordCurrentStorylineActorDefinition('guide', $first['snapshot_hash']));
    $db->update('dc_campaign_characters')->fields(['name' => 'Changed'])->condition('id', 42)->execute();
    try {
      $definitions->recordCurrentStorylineActorDefinition('guide', $first['snapshot_hash']);
      $this->fail('Stale actor placement hashes must fail.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_definition_revision_conflict:guide', $exception->getMessage());
    }
    $second = $definitions->describeStorylineActorDefinition('guide');
    $this->assertNotSame($first['snapshot_hash'], $second['snapshot_hash']);
    $definitions->recordCurrentStorylineActorDefinition('guide', $second['snapshot_hash']);
    $db->delete('dc_campaign_characters')->condition('id', 42)->execute();
    $this->assertSame($first, $definitions->describeRecordedStorylineActorDefinition('guide', $first['snapshot_hash']));
    $this->assertSame($second, $definitions->describeRecordedStorylineActorDefinition('guide', $second['snapshot_hash']));
    $db->insert('dungeoncrawler_content_definition_quarantine')->fields(['family' => 'actor', 'definition_id' => 'guide'])->execute();
    $this->expectExceptionMessage('definition_quarantined:actor:guide');
    $definitions->describeRecordedStorylineActorDefinition('guide', $first['snapshot_hash']);
  }

  /**
   * History rejects tampering and rolls back a changed source during capture.
   */
  public function testRecordedActorDefinitionRejectsCorruptOrChangedSource(): void {
    [$definitions, $db] = $this->actorDefinitionHistoryFixture();
    $pin = $definitions->describeStorylineActorDefinition('guide');
    $db->getClientConnection()->exec("CREATE TRIGGER alter_actor_definition AFTER INSERT ON dc_canonical_actor_definition_versions BEGIN UPDATE dc_campaign_characters SET name = 'Changed' WHERE id = 42; END");
    try {
      $definitions->recordCurrentStorylineActorDefinition('guide', $pin['snapshot_hash']);
      $this->fail('A changed source must roll back capture.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringStartsWith('storyline_actor_definition_history_integrity_invalid:guide:', $exception->getMessage());
    }
    $this->assertSame('Guide', $db->query('SELECT name FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_actor_definition_versions}')->fetchField());
    $db->getClientConnection()->exec('DROP TRIGGER alter_actor_definition');
    $definitions->recordCurrentStorylineActorDefinition('guide', $pin['snapshot_hash']);
    $db->update('dc_canonical_actor_definition_versions')->fields(['snapshot_data' => '{}'])->execute();
    $this->expectExceptionMessage('storyline_actor_definition_history_invalid:guide:');
    $definitions->describeRecordedStorylineActorDefinition('guide', $pin['snapshot_hash']);
  }

  /**
   * Actor placement capture cannot use an unavailable library actor.
   */
  public function testActorDefinitionCaptureRejectsArchivedSource(): void {
    [$definitions, $db] = $this->actorDefinitionHistoryFixture();
    $pin = $definitions->describeStorylineActorDefinition('guide');
    $db->update('dc_campaign_characters')->fields(['status' => 2])->condition('id', 42)->execute();
    try {
      $definitions->recordCurrentStorylineActorDefinition('guide', $pin['snapshot_hash']);
      $this->fail('Archived actor definitions must not be captured.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_definition_source_invalid:guide', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_actor_definition_versions}')->fetchField());
  }

  /**
   * Creates real actor and definition history storage.
   */
  private function actorDefinitionHistoryFixture(): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, type TEXT, status INTEGER, lifecycle_state TEXT, name TEXT, character_data TEXT, changed INTEGER)');
    $db->query('CREATE TABLE {dc_canonical_actors} (actor_id TEXT, version TEXT, display_name TEXT, actor_type TEXT, source_module TEXT, metadata TEXT, state_data TEXT, updated_at INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_definition_quarantine} (id INTEGER PRIMARY KEY, family TEXT, definition_id TEXT)');
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $db->schema()->createTable('dc_canonical_actor_definition_versions', dungeoncrawler_content_schema()['dc_canonical_actor_definition_versions']);
    $actor = $this->actor('guide', 'guard', 2);
    $stored = $actor['state_data'] + [
      'canonical_actor_version' => '1.0.0',
      'canonical_definition' => ['source_module' => NULL, 'metadata' => NULL],
    ];
    $db->insert('dc_campaign_characters')->fields([
      'id' => 42, 'campaign_id' => 0, 'instance_id' => 'guide', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'canonical_template', 'name' => 'Guide',
      'character_data' => json_encode($stored, JSON_THROW_ON_ERROR), 'changed' => 1,
    ])->execute();
    $definitions = new CanonicalDefinitionService($db, new DefinitionSchemaValidator());
    $mirror = new ActorDefinitionMirror(
      $db,
      $this->createMock(CharacterRepository::class),
      $this->createMock(ActorCommandProcessor::class),
      $definitions
    );
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_definition_mirror', $mirror);
    \Drupal::setContainer($container);
    return [$definitions, $db];
  }

  /**
   * Native library scaffolding is not part of a canonical actor definition.
   */
  public function testActorDefinitionProjectionDropsNativeSheetScaffolding(): void {
    [$definitions, $database] = $this->actorDefinitionHistoryFixture();
    $stored = json_decode(
      (string) $database->select('dc_campaign_characters', 'c')
        ->fields('c', ['character_data'])
        ->condition('instance_id', 'guide')
        ->execute()
        ->fetchField(),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $stored['basicInfo'] = ['ancestry' => 'elf'];
    $stored['wizard'] = ['name' => 'Guide'];
    $stored['step'] = 8;
    $database->update('dc_campaign_characters')->fields([
      'character_data' => json_encode(
        $stored,
        JSON_THROW_ON_ERROR
      ),
    ])->condition('instance_id', 'guide')->execute();

    $payload = $definitions->definitionPayload('actor', 'guide');

    $this->assertArrayNotHasKey('basicInfo', $payload['state_data']);
    $this->assertArrayNotHasKey('wizard', $payload['state_data']);
    $this->assertArrayNotHasKey('step', $payload['state_data']);
  }

  /**
   * One library actor record, as ActorDefinitionMirror reports it.
   */
  private function actor(string $id, string $class, int $level, array $state = []): array {
    return [
      'actor_id' => $id,
      'version' => '1.0.0',
      'display_name' => ucwords(str_replace('-', ' ', $id)),
      'actor_type' => 'npc',
      'source_module' => NULL,
      'metadata' => NULL,
      'state_data' => $state + [
        'name' => ucwords(str_replace('-', ' ', $id)),
        'class' => $class,
        'level' => $level,
        'hp_current' => 20,
        'conditions' => [],
      ],
      'updated_at' => 0,
      'source_table' => 'dc_campaign_characters',
    ];
  }

  /**
   * Creates real registry and optional quarantine storage for snapshot tests.
   */
  private function snapshotDatabaseFixture(bool $quarantine_table): array {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_id TEXT, content_type TEXT, name TEXT, version TEXT, schema_data TEXT)');
    $database->insert('dungeoncrawler_content_registry')->fields([
      'content_id' => 'key',
      'content_type' => 'item',
      'name' => 'Key',
      'version' => '1.0.0',
      'schema_data' => '{}',
    ])->execute();
    if ($quarantine_table) {
      $database->query('CREATE TABLE {dungeoncrawler_content_definition_quarantine} (id INTEGER PRIMARY KEY, family TEXT, definition_id TEXT)');
    }
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('definitionRecords')->willReturn([$this->actor('guide', 'guard', 2)]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_definition_mirror', $mirror);
    \Drupal::setContainer($container);
    return [new CanonicalDefinitionService($database, new DefinitionSchemaValidator()), $database];
  }

  /**
   * The real service over a library of actor records and no registry rows.
   *
   * @param array<int, array<string, mixed>> $records
   *   Library actor records.
   * @param string[] $retired
   *   `family:definition_id` keys of retired definitions.
   * @param array<int, array<string, mixed>> $registry
   *   Registry rows returned by the database.
   */
  private function service(array $records, array $retired = [], array $registry = []): CanonicalDefinitionService {
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('definitionRecords')->willReturnCallback(
      static fn(?string $id = NULL): array => array_values(array_filter(
        $records,
        static fn(array $record): bool => $id === NULL || strcasecmp($record['actor_id'], $id) === 0,
      ))
    );
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_definition_mirror', $mirror);
    \Drupal::setContainer($container);

    $rows = [
      'dc_canonical_actors' => [],
      'dungeoncrawler_content_registry' => $registry,
      'dungeoncrawler_content_definition_quarantine' => [],
      'dungeoncrawler_content_definition_lifecycle' => array_map(static function (string $key): array {
        [$family, $definition_id] = explode(':', $key, 2);
        return ['family' => $family, 'definition_id' => $definition_id];
      }, $retired),
    ];
    $database = $this->createMock(Connection::class);
    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')->willReturn(TRUE);
    $database->method('schema')->willReturn($schema);
    $database->method('select')->willReturnCallback(function (string $table) use ($rows): SelectInterface {
      $statement = new class($rows[$table]) {

        public function __construct(private readonly array $rows) {}

        public function fetchAll(int $mode): array {
          return $this->rows;
        }

        /**
         * Returns an empty quarantine query result.
         */
        public function fetchField(): bool {
          return FALSE;
        }

      };
      $query = $this->createMock(SelectInterface::class);
      $query->method('fields')->willReturnSelf();
      $query->method('condition')->willReturnSelf();
      $query->method('range')->willReturnSelf();
      $query->method('execute')->willReturn($statement);
      return $query;
    });

    return new CanonicalDefinitionService($database, new DefinitionSchemaValidator());
  }

}
