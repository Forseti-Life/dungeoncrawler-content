<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\StorylinePublicationStorage;
use Drupal\dungeoncrawler_content\Service\StorylineDependencyResolver;
use Drupal\dungeoncrawler_content\Service\StorylineAdditiveOverlayService;
use Drupal\dungeoncrawler_content\Service\StorylineDefinitionOverlayService;
use Drupal\dungeoncrawler_content\Service\ObjectVersionComparisonService;
use Drupal\dungeoncrawler_content\Service\Actor\CanonicalActorVersionStorage;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\TemplateImportService;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @group dungeoncrawler_content
 */
final class StorylinePublicationStorageTest extends UnitTestCase {

  public function testLatestPublishedIgnoresLegacyUnversionedPublicationRows(): void {
    [$storage, $database] = $this->fixture();
    $versioned = ['template_id' => 'story', 'metadata' => ['version' => '1.2.0']];
    $storage->recordPublished('story', $versioned);
    $legacy = ['template_id' => 'story', 'name' => 'Legacy'];
    $encoded = json_encode($legacy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $database->insert('dc_canonical_storyline_versions')->fields([
      'publication_id' => hash('sha256', $encoded),
      'template_id' => 'story',
      'template_data' => $encoded,
      'created_at' => time() + 1,
      'is_publication' => 1,
    ])->execute();
    $latest = $storage->loadLatestPublished('story');
    $this->assertSame('1.2.0', $latest['version']);
    $this->assertSame($versioned, $latest['template_data']);
  }

  public function testLatestVerifiedLoadsStrictPublishedSnapshot(): void {
    [$storage] = $this->fixture();
    $definition = [
      'template_id' => 'story',
      'metadata' => ['version' => '1.2.0', 'authorship' => ['draft_id' => 'draft-1']],
      'contacts' => [],
      'questline' => (object) ['quest_nodes' => []],
    ];
    $id = $storage->recordPublished('story', $definition);
    $verified = $storage->loadLatestVerified('story');
    $this->assertSame($id, $verified['publication_id']);
    $this->assertSame('1.2.0', $verified['version']);
    $this->assertTrue($verified['is_publication']);
    $this->assertSame(['quest_nodes' => []], $verified['template_data']['questline']);
    $typed = $storage->loadLatestVerified('story', TRUE);
    $this->assertInstanceOf(\stdClass::class, $typed['template_data']);
    $this->assertInstanceOf(\stdClass::class, $typed['template_data']->questline);
    $this->assertSame([], $typed['template_data']->contacts);
  }

  public function testLatestVerifiedReportsUnpublishedStoryline(): void {
    [$storage] = $this->fixture();
    $storage->record('story', ['template_id' => 'story', 'metadata' => ['version' => '1.0.0']]);
    $this->expectExceptionMessage('storyline_publication_not_found:story');
    $storage->loadLatestVerified('story');
  }

  public function testLatestVerifiedRejectsCorruptedPublishedSnapshot(): void {
    [$storage, $database] = $this->fixture();
    $definition = ['template_id' => 'story', 'metadata' => ['version' => '1.0.0']];
    $id = $storage->recordPublished('story', $definition);
    $corrupted = json_encode(['template_id' => 'story', 'metadata' => ['version' => '1.0.0'], 'name' => 'Tampered'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $database->update('dc_canonical_storyline_versions')
      ->fields(['template_data' => $corrupted])
      ->condition('publication_id', $id)
      ->execute();
    $this->expectExceptionMessage('storyline_publication_integrity_invalid:' . $id);
    $storage->loadLatestVerified('story');
  }

  /**
   * Padded identities cannot enter or address a publication graph.
   */
  public function testPublicationAndDependencyRejectPaddedTemplateIdentity(): void {
    [$storage] = $this->fixture();
    $definition = ['template_id' => ' owner '];
    foreach ([
      static fn() => $storage->record(' owner ', $definition),
      static fn() => $storage->load(' owner ', str_repeat('a', 64)),
      static fn() => (new StorylineDependencyResolver($storage))->resolve(' owner ', $definition),
    ] as $operation) {
      try {
        $operation();
        $this->fail('A padded publication identity must fail.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringStartsWith('storyline_', $exception->getMessage());
      }
    }
  }

  public function testAdditiveOverlayExtendsCopyWithoutChangingPublishedSource(): void {
    $source = ['template_id' => 'owner', 'rooms' => [['id' => 'room', 'actors' => ['guide']]], 'metadata' => ['a/b' => ['base' => TRUE]]];
    $result = (new StorylineAdditiveOverlayService())->apply($source, [
      ['op' => 'add', 'path' => '/rooms/0/actors/-', 'value' => 'visitor'],
      ['op' => 'add', 'path' => '/metadata/a~1b/extension', 'value' => ['title' => 'New']],
    ]);
    $this->assertSame(['guide'], $source['rooms'][0]['actors']);
    $this->assertSame(['guide', 'visitor'], $result['rooms'][0]['actors']);
    $this->assertSame(['base' => TRUE, 'extension' => ['title' => 'New']], $result['metadata']['a/b']);
  }

  public function testAdditiveDiffPreservesExistingValuesAndAppendsOnlyNewEntries(): void {
    $service = new StorylineAdditiveOverlayService();
    $campaign = [
      'name' => 'Campaign name',
      'hp' => 0,
      'notes' => ['a/b' => ['known' => TRUE]],
      'clues' => ['bell', ['id' => 'tower', 'known' => TRUE]],
    ];
    $additions = [
      'name' => 'Story name',
      'hp' => 20,
      'notes' => ['a/b' => ['known' => FALSE, 'new~fact' => 'witness']],
      'clues' => [['known' => TRUE, 'id' => 'tower'], 'key', 'key'],
      'role' => 'guide',
    ];
    $operations = $service->additiveDiff($campaign, $additions);
    $this->assertSame(['/notes/a~1b/new~0fact', '/clues/-', '/role'], array_column($operations, 'path'));
    $result = $service->apply($campaign, $operations);
    $this->assertSame('Campaign name', $result['name']);
    $this->assertSame(0, $result['hp']);
    $this->assertSame(['known' => TRUE, 'new~fact' => 'witness'], $result['notes']['a/b']);
    $this->assertSame(['bell', ['id' => 'tower', 'known' => TRUE], 'key'], $result['clues']);
    $this->assertSame('guide', $result['role']);
    $this->assertSame([], $service->additiveDiff($result, $additions));
    $this->assertSame(['role' => 'guide'], $service->apply([], $service->additiveDiff([], ['role' => 'guide'])));
    $this->assertSame([], $service->additiveDiff([], []));
  }

  public function testAdditiveOverlayRejectsReplacingPublishedProperty(): void {
    $this->expectExceptionMessage('storyline_overlay_property_exists:0');
    (new StorylineAdditiveOverlayService())->apply(['template_id' => 'owner'], [
      ['op' => 'add', 'path' => '/template_id', 'value' => 'dependent'],
    ]);
  }

  public function testAdditiveOverlayRejectsInsertionIntoExistingArrayPositions(): void {
    $this->expectExceptionMessage('storyline_overlay_add_target_invalid:0');
    (new StorylineAdditiveOverlayService())->apply(['rooms' => ['one', 'two']], [
      ['op' => 'add', 'path' => '/rooms/0', 'value' => 'replacement'],
    ]);
  }

  public function testAdditiveOverlayRejectsInvalidPointerAndMissingParent(): void {
    $service = new StorylineAdditiveOverlayService();
    try {
      $service->apply(['metadata' => ['name' => 'Owner']], [['op' => 'add', 'path' => '/metadata/bad~2escape', 'value' => 'x']]);
      $this->fail('Invalid pointer escapes must be rejected.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('storyline_overlay_pointer_invalid:0', $exception->getMessage());
    }
    $this->expectExceptionMessage('storyline_overlay_parent_missing:0');
    $service->apply(['metadata' => []], [['op' => 'add', 'path' => '/absent/child', 'value' => 'x']]);
  }

  public function testAdditiveOverlayRejectsNonAddOperations(): void {
    $this->expectExceptionMessage('storyline_overlay_operation_invalid:0');
    (new StorylineAdditiveOverlayService())->apply(['actors' => ['guide']], [
      ['op' => 'remove', 'path' => '/actors/0', 'value' => NULL],
    ]);
  }

  public function testAdditiveOverlayPreservesEmptyObjectsAndDecimalValues(): void {
    $source = ['settings' => (object) [], 'ratio' => 1.0, 'actors' => []];
    $result = (new StorylineAdditiveOverlayService())->apply($source, [
      ['op' => 'add', 'path' => '/actors/-', 'value' => (object) []],
    ]);
    $this->assertSame('{"settings":{},"ratio":1.0,"actors":[{}]}', json_encode($result, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    $this->assertSame('{"settings":{},"ratio":1.0,"actors":[]}', json_encode($source, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
  }

  public function testDefinitionOverlayValidatesPinnedSourceAndResult(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('idProperty')->with('item')->willReturn('item_id');
    $definitions->expects($this->exactly(2))->method('validateDefinition')->willReturn([]);
    $pin = $this->overlayDefinitionPin();
    $result = (new StorylineDefinitionOverlayService(new StorylineAdditiveOverlayService(), $definitions))
      ->apply('item', 'key', '1.0.0', $pin, [['op' => 'add', 'path' => '/traits/-', 'value' => 'magical']]);
    $this->assertSame(['ancient'], $pin['snapshot']['payload']['traits']);
    $this->assertSame(['ancient', 'magical'], $result['traits']);
  }

  public function testDefinitionOverlayRejectsSchemaInvalidAdditions(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('idProperty')->willReturn('item_id');
    $definitions->method('validateDefinition')->willReturnOnConsecutiveCalls([], [[
      'pointer' => '/traits', 'message' => 'Duplicate trait', 'code' => 'duplicate', 'schema_pointer' => '#/traits',
    ]]);
    $this->expectExceptionMessage('storyline_overlay_definition_invalid:item:key:/traits:Duplicate trait');
    (new StorylineDefinitionOverlayService(new StorylineAdditiveOverlayService(), $definitions))
      ->apply('item', 'key', '1.0.0', $this->overlayDefinitionPin(), [['op' => 'add', 'path' => '/traits/-', 'value' => 'ancient']]);
  }

  public function testDefinitionOverlayUsesVersionRatherThanSnapshotHash(): void {
    $pin = $this->overlayDefinitionPin();
    $pin['snapshot']['placeable']['name'] = 'Tampered';
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('idProperty')->willReturn('item_id');
    $definitions->method('validateDefinition')->willReturn([]);
    $result = (new StorylineDefinitionOverlayService(new StorylineAdditiveOverlayService(), $definitions))
      ->apply('item', 'key', '1.0.0', $pin, []);
    $this->assertSame($pin['snapshot']['payload'], $result);
  }

  public function testDefinitionOverlayRejectsWrongVersion(): void {
    $pin = $this->overlayDefinitionPin();
    $pin['snapshot']['definition_version'] = '1.0.1';
    $this->expectExceptionMessage('storyline_overlay_definition_pin_invalid:item:key');
    (new StorylineDefinitionOverlayService(new StorylineAdditiveOverlayService(), $this->createMock(CanonicalDefinitionService::class)))
      ->apply('item', 'key', '1.0.0', $pin, []);
  }

  private function overlayDefinitionPin(): array {
    $payload = ['item_id' => 'key', 'traits' => ['ancient']];
    $snapshot = [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'item', 'definition_id' => 'key', 'definition_version' => '1.0.0',
      'payload' => $payload,
      'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
      'placeable' => ['schema_version' => 'placeable-object-v1', 'family' => 'item', 'definition_id' => 'key', 'definition_version' => '1.0.0'],
    ];
    return [
      'snapshot' => $snapshot,
      'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
    ];
  }

  public function testSnapshotsRemainStableAndIdempotent(): void {
    [$storage, $database] = $this->fixture();
    $first = ['template_id' => 'story', 'name' => 'First'];
    $second = ['template_id' => 'story', 'name' => 'Second'];
    $id = $storage->record('story', $first);
    $this->assertSame($id, $storage->record('story', $first));
    $later = $storage->record('story', $second);
    $this->assertNotSame($id, $later);
    $this->assertSame($first, $storage->load('story', $id)['template_data']);
    $this->assertSame($second, $storage->load('story', $later)['template_data']);
    $this->assertSame(2, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_storyline_versions}')->fetchField());
  }

  /**
   * @dataProvider invalidSnapshotInsertProvider
   */
  public function testSnapshotInsertMustPersistExactUnpublishedContent(string $trigger, string $error): void {
    [$storage, $database] = $this->fixture();
    $definition = ['template_id' => 'story'];
    $database->getClientConnection()->exec($trigger);
    try {
      $storage->record('story', $definition);
      $this->fail('An ignored or altered snapshot insert must fail.');
    }
    catch (\Throwable $exception) {
      $this->assertStringStartsWith($error, $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_storyline_versions}')->fetchField());
  }

  public static function invalidSnapshotInsertProvider(): array {
    return [
      'ignored' => ["CREATE TRIGGER ignore_snapshot BEFORE INSERT ON dc_canonical_storyline_versions BEGIN SELECT RAISE(IGNORE); END", 'storyline_publication_not_found:'],
      'altered' => ["CREATE TRIGGER corrupt_snapshot AFTER INSERT ON dc_canonical_storyline_versions BEGIN UPDATE dc_canonical_storyline_versions SET template_data = '{}' WHERE publication_id = NEW.publication_id; END", 'storyline_publication_integrity_invalid:'],
      'unexpected publication' => ["CREATE TRIGGER publish_snapshot AFTER INSERT ON dc_canonical_storyline_versions BEGIN UPDATE dc_canonical_storyline_versions SET is_publication = 1 WHERE publication_id = NEW.publication_id; END", 'storyline_publication_unexpected_marker:'],
    ];
  }

  /**
   * Collation-equivalent publication IDs cannot masquerade as exact pins.
   */
  public function testPublicationLoadRejectsDifferentlySpelledRowId(): void {
    [$storage, $database] = $this->fixture();
    $id = $storage->record('story', ['template_id' => 'story']);
    $database->update('dc_canonical_storyline_versions')->fields(['publication_id' => strtoupper($id)])
      ->condition('publication_id', $id)->execute();

    $this->expectExceptionMessage('storyline_publication_identity_mismatch:' . $id);
    $storage->load('story', $id);
  }

  /**
   * Idempotent recording must not accept a differently spelled row ID.
   */
  public function testPublicationRecordRejectsDifferentlySpelledRowId(): void {
    [$storage, $database] = $this->fixture();
    $definition = ['template_id' => 'story'];
    $id = $storage->record('story', $definition);
    $database->update('dc_canonical_storyline_versions')->fields(['publication_id' => strtoupper($id)])
      ->condition('publication_id', $id)->execute();

    $this->expectExceptionMessage('storyline_publication_integrity_invalid:' . $id);
    $storage->record('story', $definition);
  }

  /**
   * A matching payload does not excuse a mismatched template row identity.
   */
  public function testPublicationLoadRejectsDifferentlySpelledTemplateRow(): void {
    [$storage, $database] = $this->fixture();
    $id = $storage->record('story', ['template_id' => 'story']);
    $database->update('dc_canonical_storyline_versions')->fields(['template_id' => 'Story'])
      ->condition('publication_id', $id)->execute();

    $this->expectExceptionMessage('storyline_publication_identity_mismatch:' . $id);
    $storage->load('story', $id);
  }

  public function testTamperingIsRejected(): void {
    [$storage, $database] = $this->fixture();
    $id = $storage->record('story', ['template_id' => 'story']);
    $database->update('dc_canonical_storyline_versions')->fields(['template_data' => '{}'])
      ->condition('publication_id', $id)->execute();
    $this->expectExceptionMessage('storyline_publication_integrity_invalid');
    $storage->load('story', $id);
  }

  /**
   * Invalid metadata cannot become an attested publication on replay.
   */
  public function testPublicationRejectsInvalidMetadata(): void {
    foreach ([['created_at' => 0], ['created_at' => -1], ['is_publication' => 2]] as $fields) {
      [$storage, $database] = $this->fixture();
      $definition = ['template_id' => 'story'];
      $id = $storage->record('story', $definition);
      $database->update('dc_canonical_storyline_versions')->fields($fields)->condition('publication_id', $id)->execute();
      foreach ([
        static fn() => $storage->load('story', $id),
        static fn() => $storage->recordPublished('story', $definition),
      ] as $operation) {
        try {
          $operation();
          $this->fail('Invalid publication metadata must not be trusted or repaired implicitly.');
        }
        catch (\UnexpectedValueException $exception) {
          $this->assertSame('storyline_publication_metadata_invalid:' . $id, $exception->getMessage());
        }
      }
    }
  }

  /**
   * A failed publication marker cannot produce a successful receipt.
   */
  public function testPublicationRollsBackWhenMarkerIsNotStored(): void {
    [$storage, $database] = $this->fixture();
    $definition = ['template_id' => 'story'];
    $id = hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $database->getClientConnection()->exec("CREATE TRIGGER ignore_publication BEFORE UPDATE OF is_publication ON dc_canonical_storyline_versions BEGIN SELECT RAISE(IGNORE); END");
    try {
      $storage->recordPublished('story', $definition);
      $this->fail('A missing publication marker must fail.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_publication_not_attested:' . $id, $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_storyline_versions}')->fetchField());
  }

  /**
   * A publication cannot succeed if its stored template is changed during marking.
   */
  public function testPublicationRollsBackWhenMarkedSnapshotIsCorrupted(): void {
    [$storage, $database] = $this->fixture();
    $definition = ['template_id' => 'story'];
    $id = $storage->record('story', $definition);
    $database->getClientConnection()->exec("CREATE TRIGGER corrupt_publication AFTER UPDATE OF is_publication ON dc_canonical_storyline_versions BEGIN UPDATE dc_canonical_storyline_versions SET template_data = '{}' WHERE publication_id = NEW.publication_id; END");
    try {
      $storage->recordPublished('story', $definition);
      $this->fail('A corrupted publication must fail.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_publication_integrity_invalid:' . $id, $exception->getMessage());
    }
    $snapshot = $storage->load('story', $id);
    $this->assertFalse($snapshot['is_publication']);
    $this->assertSame($definition, $snapshot['template_data']);
  }

  public function testWrongStoryCannotResolveAnotherStoriesSnapshot(): void {
    [$storage] = $this->fixture();
    $id = $storage->record('story', ['template_id' => 'story']);
    $this->expectExceptionMessage('storyline_publication_not_found');
    $storage->load('other', $id);
  }

  public function testDependencyGraphResolvesSharedTransitivePinOnceInOrder(): void {
    [$storage] = $this->fixture();
    $base = $storage->recordPublished('base', ['template_id' => 'base']);
    $left = $storage->recordPublished('left', ['template_id' => 'left', 'metadata' => [
      'storyline_dependencies' => [['template_id' => 'base', 'publication_id' => $base]],
    ]]);
    $right = $storage->recordPublished('right', ['template_id' => 'right', 'metadata' => [
      'storyline_dependencies' => [['template_id' => 'base', 'publication_id' => $base]],
    ]]);
    $root = ['template_id' => 'root', 'metadata' => ['storyline_dependencies' => [
      ['template_id' => 'left', 'publication_id' => $left],
      ['template_id' => 'right', 'publication_id' => $right],
    ]]];
    $resolver = new StorylineDependencyResolver($storage);
    $this->assertSame(['base', 'left', 'right'], array_column($resolver->resolve('root', $root), 'template_id'));
    $this->assertSame([], $resolver->resolve('standalone', ['template_id' => 'standalone']));
  }

  public function testDependencyResolvesPublishedStorylineVersion(): void {
    [$manager] = $this->managerFixture();
    $first = $manager->saveTemplate(['template_id' => 'base', 'name' => 'First']);
    $second = $manager->saveTemplate(['template_id' => 'base', 'name' => 'Second']);
    $root = ['template_id' => 'root', 'metadata' => ['storyline_dependencies' => [
      ['template_id' => 'base', 'version' => '1.0.0'],
    ]]];
    $resolved = $manager->resolveTemplateDependencies('root', $root);
    $this->assertSame('First', $resolved[0]['template_data']['name']);
    $this->assertSame('1.0.0', $resolved[0]['template_data']['metadata']['version']);
    $this->assertSame($first['publication_id'], $resolved[0]['publication_id']);
    $root['metadata']['storyline_dependencies'][0]['version'] = '1.0.1';
    $resolved = $manager->resolveTemplateDependencies('root', $root);
    $this->assertSame('Second', $resolved[0]['template_data']['name']);
    $this->assertSame($second['publication_id'], $resolved[0]['publication_id']);
  }

  public function testAuthoredVersionTakesPrecedenceOverOlderTopLevelVersion(): void {
    [$manager] = $this->managerFixture();
    $generated = [
      'schema_version' => 'storyline-template-v1',
      'template_id' => 'story',
      'version' => '1.0.0',
      'name' => 'Generated',
      'synopsis' => 'A story.',
      'questline' => ['primary_quest_id' => 'quest'],
      'metadata' => [],
    ];
    $manager->saveGeneratedTemplate($generated);
    $authored = $manager->saveTemplate($generated + ['description' => 'Extended']);
    $resolved = $manager->resolveTemplateDependencies('root', [
      'template_id' => 'root',
      'metadata' => ['storyline_dependencies' => [['template_id' => 'story', 'version' => '1.0.1']]],
    ]);
    $this->assertSame($authored['publication_id'], $resolved[0]['publication_id']);
    $this->assertSame('1.0.1', $resolved[0]['template_data']['metadata']['version']);
  }

  public function testLegacyPublicationsWithReusedVersionAreAmbiguous(): void {
    [$storage] = $this->fixture();
    $storage->recordPublished('story', ['template_id' => 'story', 'version' => '1.0.0', 'name' => 'First']);
    $storage->recordPublished('story', ['template_id' => 'story', 'version' => '1.0.0', 'name' => 'Second']);
    $this->expectExceptionMessage('storyline_publication_version_ambiguous:story:1.0.0');
    $storage->loadVersion('story', '1.0.0');
  }

  public function testDependencyGraphRejectsCycleThroughOlderRootPublication(): void {
    [$storage] = $this->fixture();
    $root = $storage->recordPublished('root', ['template_id' => 'root']);
    $child = $storage->recordPublished('child', ['template_id' => 'child', 'metadata' => [
      'storyline_dependencies' => [['template_id' => 'root', 'publication_id' => $root]],
    ]]);
    $this->expectExceptionMessage('storyline_dependency_cycle:child:root');
    (new StorylineDependencyResolver($storage))->resolve('root', ['template_id' => 'root', 'metadata' => [
      'storyline_dependencies' => [['template_id' => 'child', 'publication_id' => $child]],
    ]]);
  }

  public function testDependencyGraphRejectsConflictingTransitivePins(): void {
    [$storage] = $this->fixture();
    $base1 = $storage->recordPublished('base', ['template_id' => 'base', 'name' => 'First']);
    $base2 = $storage->recordPublished('base', ['template_id' => 'base', 'name' => 'Second']);
    $child = $storage->recordPublished('child', ['template_id' => 'child', 'metadata' => [
      'storyline_dependencies' => [['template_id' => 'base', 'publication_id' => $base2]],
    ]]);
    $this->expectExceptionMessage('storyline_dependency_version_conflict:base');
    (new StorylineDependencyResolver($storage))->resolve('root', ['template_id' => 'root', 'metadata' => [
      'storyline_dependencies' => [
        ['template_id' => 'base', 'publication_id' => $base1],
        ['template_id' => 'child', 'publication_id' => $child],
      ],
    ]]);
  }

  public function testDependencyGraphRejectsMissingPublicationsAndDuplicateDeclarations(): void {
    [$storage] = $this->fixture();
    $resolver = new StorylineDependencyResolver($storage);
    $id = $storage->recordPublished('base', ['template_id' => 'base']);
    try {
      $resolver->resolve('root', ['template_id' => 'root', 'metadata' => [
        'storyline_dependencies' => [
          ['template_id' => 'base', 'publication_id' => $id],
          ['template_id' => 'base', 'publication_id' => $id],
        ],
      ]]);
      $this->fail('Duplicate dependency declarations must be rejected.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringContainsString('storyline_dependency_duplicate', $exception->getMessage());
    }
    $this->expectExceptionMessage('storyline_publication_not_found');
    $resolver->resolve('root', ['template_id' => 'root', 'metadata' => [
      'storyline_dependencies' => [['template_id' => 'missing', 'publication_id' => str_repeat('0', 64)]],
    ]]);
  }

  public function testDependencyGraphRejectsUnverifiedSnapshot(): void {
    [$storage] = $this->fixture();
    $id = $storage->record('base', ['template_id' => 'base']);
    $this->assertFalse($storage->load('base', $id)['is_publication']);
    $this->expectExceptionMessage('storyline_dependency_publication_unverified');
    (new StorylineDependencyResolver($storage))->resolve('root', ['template_id' => 'root', 'metadata' => [
      'storyline_dependencies' => [['template_id' => 'base', 'publication_id' => $id]],
    ]]);
  }

  public function testDependencyGraphRejectsMalformedEmptyValue(): void {
    [$storage] = $this->fixture();
    $this->expectExceptionMessage('storyline_dependency_list_invalid:root');
    (new StorylineDependencyResolver($storage))->resolve('root', ['template_id' => 'root', 'metadata' => [
      'storyline_dependencies' => NULL,
    ]]);
  }

  public function testResolvedDependencyCanPublishWithoutChangingItsSource(): void {
    [$manager] = $this->managerFixture();
    $base = $manager->saveTemplate(['template_id' => 'base', 'name' => 'Base']);
    $dependency = ['template_id' => 'base', 'version' => '1.0.0'];
    $story = $manager->saveTemplate(['template_id' => 'story', 'name' => 'Story', 'metadata' => [
      'storyline_dependencies' => [$dependency],
    ]]);
    $this->assertSame([$dependency], $story['template_data']['metadata']['storyline_dependencies']);
    $this->assertSame('Base', $manager->getTemplate('base')['name']);
    $this->assertSame($base['publication_id'], $manager->resolveTemplateDependencies('story', $story['template_data'])[0]['publication_id']);
  }

  public function testMissingDependencyCannotPublish(): void {
    [$manager] = $this->managerFixture();
    $this->expectExceptionMessage('storyline_publication_version_not_found:base:1.0.0');
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'Story', 'metadata' => [
      'storyline_dependencies' => [['template_id' => 'base', 'version' => '1.0.0']],
    ]]);
  }

  public function testCompositionGuardRejectsMalformedMetadataInsteadOfTreatingItAsStandalone(): void {
    StorylineDependencyResolver::assertCompositionAvailable('standalone', ['template_id' => 'standalone']);
    $this->expectExceptionMessage('storyline_dependency_metadata_invalid:story');
    StorylineDependencyResolver::assertCompositionAvailable('story', [
      'template_id' => 'story',
      'metadata' => NULL,
    ]);
  }

  public function testRawDependencyCannotCreateStandaloneCampaignStoryline(): void {
    [$manager] = $this->managerFixture();
    $this->expectExceptionMessage('storyline_dependency_composition_not_ready:story');
    $manager->createCampaignStoryline(42, ['template_id' => 'story', 'metadata' => [
      'storyline_dependencies' => [['template_id' => 'base', 'publication_id' => str_repeat('a', 64)]],
    ]]);
  }

  public function testMismatchedIdentityCannotBeRecorded(): void {
    [$storage] = $this->fixture();
    $this->expectExceptionMessage('storyline_publication_identity_mismatch');
    $storage->record('story', ['template_id' => 'other']);
  }

  public function testVerifiedCaptureRejectsChangedPublishedContent(): void {
    [$storage] = $this->fixture();
    $definition = [
      'template_id' => 'story',
      'metadata' => ['authorship' => ['draft_id' => 'draft-1', 'draft_revision' => 3]],
    ];
    $receipt = [
      'template_id' => 'story',
      'draft_id' => 'draft-1',
      'draft_revision' => 3,
      'canonical_template_hash' => hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
    ];
    $id = $storage->recordVerified('story', $definition, $receipt);
    $this->assertSame($definition, $storage->load('story', $id)['template_data']);
    $this->assertTrue($storage->load('story', $id)['is_publication']);
    $definition['name'] = 'Changed';
    $this->expectExceptionMessage('storyline_publication_receipt_hash_mismatch');
    $storage->recordVerified('story', $definition, $receipt);
  }

  public function testTemplateSaveRetainsEarlierPublishedContent(): void {
    [$manager] = $this->managerFixture();
    $first = $manager->saveTemplate(['template_id' => 'story', 'name' => 'First']);
    $second = $manager->saveTemplate(['template_id' => 'story', 'name' => 'Second']);
    $this->assertNotSame($first['publication_id'], $second['publication_id']);
    $this->assertSame('Second', $manager->getTemplate('story')['template_data']['name']);
    $this->assertSame('First', $manager->getTemplatePublication('story', $first['publication_id'])['template_data']['name']);
    $this->assertSame('Second', $manager->getTemplatePublication('story', $second['publication_id'])['template_data']['name']);
  }

  /**
   * Task captures survive the canonical writer's normalization and snapshot.
   */
  public function testTemplateSavePreservesQuestCaptures(): void {
    [$manager] = $this->managerFixture();
    $captures = [['quest_id' => 'task', 'version' => '1.0.0', 'source_hash' => str_repeat('a', 64)]];
    $definition = $manager->prepareStorylineDefinition([
      'template_id' => 'story',
      'name' => 'Story',
      'metadata' => ['quest_source_captures' => $captures],
    ]);
    $saved = $manager->saveTemplate($definition);

    $this->assertSame($captures, $saved['template_data']['metadata']['quest_source_captures']);
    $published = $manager->getTemplatePublication('story', $saved['publication_id']);
    $this->assertSame($captures, $published['template_data']['metadata']['quest_source_captures']);
  }

  public function testGeneratedTemplateWritesUseSnapshotAuthority(): void {
    [$manager] = $this->managerFixture();
    $template = [
      'schema_version' => 'storyline-template-v1',
      'template_id' => 'story',
      'version' => '1.0.0',
      'name' => 'First',
      'synopsis' => 'A story.',
      'questline' => ['primary_quest_id' => 'quest'],
      'metadata' => ['generated_outline' => ['entry_point' => [
        'primary_quest_giver_id' => 'guide', 'primary_location_id' => 'hall',
      ]]],
    ];
    $first = $manager->saveGeneratedTemplate($template);
    $this->assertSame('runtime_generated', $first['source']);
    $this->assertSame('guide', $first['entry_point_actor_id']);
    $this->assertSame('hall', $first['entry_point_location_id']);
    $this->assertSame('quest', $first['primary_quest_id']);
    $this->assertSame(hash('sha256', json_encode($template, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $first['contract_hash']);
    $resolved = $manager->resolveTemplateDependencies('root', [
      'template_id' => 'root',
      'metadata' => ['storyline_dependencies' => [['template_id' => 'story', 'version' => '1.0.0']]],
    ]);
    $this->assertSame('First', $resolved[0]['template_data']['name']);
    $template['name'] = 'Second';
    $second = $manager->saveGeneratedTemplate($template);
    $this->assertSame('1.0.1', $second['version']);
    $this->assertSame('1.0.1', $second['template_data']['version']);
    $this->assertSame('storyline-definition-v1', $second['template_data']['schema_version']);
    $this->assertSame('First', $manager->getTemplatePublication('story', $first['publication_id'])['template_data']['name']);
    $this->assertSame('Second', $manager->getTemplatePublication('story', $second['publication_id'])['template_data']['name']);
    $root = ['template_id' => 'root', 'metadata' => ['storyline_dependencies' => [
      ['template_id' => 'story', 'version' => '1.0.1'],
    ]]];
    $this->assertSame('Second', $manager->resolveTemplateDependencies('root', $root)[0]['template_data']['name']);

    $template['version'] = '2.0.0';
    $third = $manager->saveGeneratedTemplate($template);
    $this->assertSame('2.0.0', $third['version']);
    $this->assertSame('2.0.0', $manager->getTemplate('story')['version']);
  }

  public function testCanonicalImportRetainsOtherStorylinesAndSnapshots(): void {
    [$manager, $database] = $this->managerFixture();
    $previous = $manager->saveTemplate(['template_id' => 'story', 'name' => 'Before']);
    $other = $manager->saveTemplate(['template_id' => 'unrelated', 'name' => 'Unrelated']);
    $importer = $this->importerFixture($database, $manager);
    $database->update('dungeoncrawler_content_storylines')->fields(['version' => '1.0.1'])->execute();
    $database->insert('dc_canonical_storyline_quests')->fields(['storyline_template_id' => 'story', 'marker' => 'stale'])->execute();
    $database->insert('dc_canonical_storyline_quests')->fields(['storyline_template_id' => 'unrelated', 'marker' => 'retained'])->execute();
    $counts = $importer->synchronizeCanonicalContracts();
    $this->assertSame(1, $counts['storylines']);
    $this->assertSame('Imported', $manager->getTemplate('story')['template_data']['name']);
    $this->assertSame('Before', $manager->getTemplatePublication('story', $previous['publication_id'])['template_data']['name']);
    $this->assertSame('Unrelated', $manager->getTemplate('unrelated')['name']);
    $this->assertSame('Unrelated', $manager->getTemplatePublication('unrelated', $other['publication_id'])['template_data']['name']);
    $this->assertSame(['retained'], $database->query('SELECT marker FROM {dc_canonical_storyline_quests}')->fetchCol());
  }

  public function testImportedVersionIsImmutableAndRepeatedImportIsIdempotent(): void {
    [$manager, $database] = $this->managerFixture();
    $importer = $this->importerFixture($database, $manager);
    $importer->synchronizeCanonicalContracts();
    $first = $manager->getTemplate('story');
    $importer->synchronizeCanonicalContracts();
    $this->assertSame($first['template_data'], $manager->getTemplate('story')['template_data']);
    $this->assertSame('Imported', (new StorylinePublicationStorage($database))->loadVersion('story', '1.0.0')['template_data']['name']);
    $database->update('dungeoncrawler_content_storylines')->fields([
      'template_data' => json_encode(['template_id' => 'story', 'name' => 'Changed'], JSON_THROW_ON_ERROR),
    ])->execute();
    try {
      $importer->synchronizeCanonicalContracts();
      $this->fail('Changed content must not reuse a published version.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_publication_version_conflict:story', $exception->getMessage());
    }
    $this->assertSame($first['template_data'], $manager->getTemplate('story')['template_data']);
  }

  public function testCanonicalImportRequiresQuestSourceHistoryBeforeChanges(): void {
    [$manager, $database] = $this->managerFixture();
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'Before']);
    $importer = $this->importerFixture($database, $manager);
    $database->schema()->dropTable('dc_canonical_quest_source_versions');
    try {
      $importer->synchronizeCanonicalContracts();
      $this->fail('Canonical synchronization must require quest source history.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('Canonical contract sync requires table: dc_canonical_quest_source_versions', $exception->getMessage());
    }
    $this->assertSame('Before', $manager->getTemplate('story')['name']);
  }

  public function testFailedCanonicalImportRollsBackRebuiltLinksAndStoryline(): void {
    [$manager, $database] = $this->managerFixture();
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'Before']);
    $importer = $this->importerFixture($database, $manager);
    $database->update('dungeoncrawler_content_storylines')->fields(['version' => '1.0.1'])->execute();
    $database->insert('dc_canonical_storyline_quests')->fields(['storyline_template_id' => 'story', 'marker' => 'existing'])->execute();
    $database->getClientConnection()->exec("CREATE TRIGGER reject_import BEFORE INSERT ON dc_canonical_storyline_versions WHEN NEW.template_data LIKE '%Imported%' BEGIN SELECT RAISE(FAIL, 'reject import snapshot'); END");
    try {
      $importer->synchronizeCanonicalContracts();
      $this->fail('A snapshot failure must roll back canonical synchronization.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('reject import snapshot', $exception->getMessage());
    }
    $this->assertSame('Before', $manager->getTemplate('story')['name']);
    $this->assertSame('existing', $database->query('SELECT marker FROM {dc_canonical_storyline_quests}')->fetchField());
  }

  public function testCanonicalImportRetainsUnrelatedQuestsAndReferences(): void {
    [$manager, $database] = $this->managerFixture();
    $importer = $this->importerFixture($database, $manager);
    $database->insert('dc_canonical_quests')->fields([
      'template_id' => 'unrelated', 'version' => '1.0.0', 'name' => 'Keep',
      'storyline_template_id' => 'other',
    ])->execute();
    $database->insert('dc_canonical_objective_refs')->fields([
      'quest_template_id' => 'unrelated', 'quest_version' => '1.0.0', 'marker' => 'keep',
    ])->execute();
    $database->insert('dc_canonical_objective_refs')->fields([
      'quest_template_id' => 'imported', 'quest_version' => '1.0.0', 'marker' => 'stale',
    ])->execute();
    $database->insert('dungeoncrawler_content_quest_templates')->fields([
      'id' => 1, 'template_id' => 'imported', 'version' => '1.0.0', 'name' => 'Imported quest',
      'description' => '', 'quest_type' => 'story', 'level_min' => 1, 'level_max' => 2,
      'tags' => '[]', 'prerequisites' => '[]', 'story_impact' => '{"storyline_id":"story"}',
      'objectives_schema' => '[]', 'rewards_schema' => '{}',
    ])->execute();
    $this->assertSame(1, $importer->synchronizeCanonicalContracts()['quests']);
    $this->assertSame(1, $importer->synchronizeCanonicalContracts()['quests']);
    $quest_service = new \Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService($database);
    $published = $quest_service->requirePublishedQuestTemplateRow('imported', '1.0.0');
    $this->assertSame('Imported quest', $published['name']);
    $database->update('dungeoncrawler_content_quest_templates')
      ->fields(['rewards_schema' => '[]'])->condition('template_id', 'imported')->execute();
    try {
      $importer->synchronizeCanonicalContracts();
      $this->fail('A published object cannot change to a list under the same version.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('quest_published_version_immutable:imported:1.0.0', $exception->getMessage());
    }
    $database->update('dungeoncrawler_content_quest_templates')
      ->fields(['name' => 'Changed quest', 'rewards_schema' => '{}'])->condition('template_id', 'imported')->execute();
    try {
      $importer->synchronizeCanonicalContracts();
      $this->fail('A published quest version cannot be replaced by an import.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('quest_published_version_immutable:imported:1.0.0', $exception->getMessage());
    }
    $database->update('dungeoncrawler_content_quest_templates')
      ->fields(['version' => '1.0.1'])->condition('template_id', 'imported')->execute();
    $this->assertSame(1, $importer->synchronizeCanonicalContracts()['quests']);
    $this->assertSame('Imported quest', $quest_service->requirePublishedQuestTemplateRow('imported', '1.0.0')['name']);
    $this->assertSame('Changed quest', $quest_service->requirePublishedQuestTemplateRow('imported', '1.0.1')['name']);
    $this->assertSame('Keep', $database->query("SELECT name FROM {dc_canonical_quests} WHERE template_id = 'unrelated'")->fetchField());
    $this->assertSame('keep', $database->query("SELECT marker FROM {dc_canonical_objective_refs} WHERE quest_template_id = 'unrelated'")->fetchField());
    $this->assertSame(0, (int) $database->query("SELECT COUNT(*) FROM {dc_canonical_objective_refs} WHERE quest_template_id = 'imported'")->fetchField());
    $imported = $database->query("SELECT * FROM {dc_canonical_quests} WHERE template_id = 'imported'")->fetchAssoc();
    $this->assertSame('story', $imported['storyline_template_id']);
    $this->assertNull($imported['estimated_duration_minutes']);
    $this->assertSame('{}', $imported['rewards_schema']);
    $this->assertSame(3, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
  }

  public function testFailedImportedQuestPublicationRollsBackCanonicalSync(): void {
    [$manager, $database] = $this->managerFixture();
    $previous = $manager->saveTemplate(['template_id' => 'story', 'name' => 'Before']);
    $importer = $this->importerFixture($database, $manager);
    $database->update('dungeoncrawler_content_storylines')->fields(['version' => '1.0.1'])->execute();
    $database->insert('dungeoncrawler_content_quest_templates')->fields([
      'id' => 1, 'template_id' => 'imported', 'version' => '1.0.0', 'name' => 'Quest',
      'description' => '', 'quest_type' => 'story', 'level_min' => 1, 'level_max' => 2,
      'tags' => '[]', 'prerequisites' => '[]', 'story_impact' => '{"storyline_id":"story"}',
      'objectives_schema' => '[]', 'rewards_schema' => '{}',
    ])->execute();
    $database->getClientConnection()->exec("CREATE TRIGGER reject_quest_publication BEFORE INSERT ON dc_canonical_quest_publications BEGIN SELECT RAISE(FAIL, 'reject quest publication'); END");
    try {
      $importer->synchronizeCanonicalContracts();
      $this->fail('Quest publication failure must roll back the whole import.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('reject quest publication', $exception->getMessage());
    }
    $this->assertSame($previous['template_data'], $manager->getTemplate('story')['template_data']);
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
  }

  public function testImportedStorylineQuestLinkUsesSelectedPublishedVersion(): void {
    [$manager, $database] = $this->managerFixture();
    $importer = $this->importerFixture($database, $manager);
    $definition = [
      'template_id' => 'story', 'name' => 'Imported',
      'chapters' => [['chapter_id' => 'chapter', 'scenes' => [['scene_id' => 'scene', 'quest_ids' => ['quest']]]]],
      'metadata' => [
        'quest_capture_contract' => 'published-v1',
        'quest_source_captures' => [['quest_id' => 'quest', 'version' => '2.0.0']],
      ],
    ];
    $database->update('dungeoncrawler_content_storylines')
      ->fields(['template_data' => json_encode($definition, JSON_THROW_ON_ERROR)])->execute();
    foreach (['1.0.0', '2.0.0'] as $index => $version) {
      $database->insert('dungeoncrawler_content_quest_templates')->fields([
        'id' => $index + 1, 'template_id' => 'quest', 'version' => $version, 'name' => 'Quest ' . $version,
        'description' => '', 'quest_type' => 'story', 'level_min' => 1, 'level_max' => 2,
        'tags' => '[]', 'prerequisites' => '[]', 'story_impact' => '{"storyline_id":"story"}',
        'objectives_schema' => '[]', 'rewards_schema' => '{}',
      ])->execute();
    }
    $importer->synchronizeCanonicalContracts();
    $this->assertSame('2.0.0', $database->query('SELECT quest_version FROM {dc_canonical_storyline_quests}')->fetchField());
    $this->assertSame('2.0.0', $manager->getTemplate('story')['template_data']['metadata']['quest_source_captures'][0]['version']);
  }

  public function testImportedStorylineActorLinkUsesCapturedVersionAndRequiresItsSource(): void {
    [$manager, $database] = $this->managerFixture();
    $importer = $this->importerFixture($database, $manager, ['guide' => '2.0.0']);
    $database->query('CREATE TABLE {dc_canonical_actor_publications} (actor_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY (actor_id, version))');
    $definition = [
      'template_id' => 'story', 'name' => 'Imported',
      'asset_references' => [['asset_type' => 'actor', 'asset_id' => 'guide']],
      'contacts' => [['entity_type' => 'campaign_npc', 'entity_id' => 'guide']],
      'metadata' => [
        'actor_capture_contract' => 'published-v1',
        'actor_source_captures' => [['actor_id' => 'guide', 'version' => '1.0.0']],
      ],
    ];
    $database->update('dungeoncrawler_content_storylines')
      ->fields(['template_data' => json_encode($definition, JSON_THROW_ON_ERROR)])->execute();
    try {
      $importer->synchronizeCanonicalContracts();
      $this->fail('A captured actor version must be available locally.');
    }
    catch (\OutOfBoundsException $exception) {
      $this->assertSame('canonical_actor_version_not_found:guide:1.0.0', $exception->getMessage());
    }
    $this->assertNull($manager->getTemplate('story'));
    $without_capture = $definition;
    $without_capture['metadata']['actor_source_captures'] = [];
    $database->update('dungeoncrawler_content_storylines')
      ->fields(['template_data' => json_encode($without_capture, JSON_THROW_ON_ERROR)])->execute();
    try {
      $importer->synchronizeCanonicalContracts();
      $this->fail('A version-marked storyline must identify its actor version.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_import_actor_version_required:guide', $exception->getMessage());
    }
    $database->update('dungeoncrawler_content_storylines')
      ->fields(['template_data' => json_encode($definition, JSON_THROW_ON_ERROR)])->execute();
    $transaction = $database->startTransaction();
    (new \Drupal\dungeoncrawler_content\Service\Actor\CanonicalActorVersionStorage($database))->record([
      'campaign_id' => 0, 'instance_id' => 'guide', 'type' => 'npc',
      'lifecycle_state' => 'canonical_template', 'name' => 'Guide',
      'character_data' => '{"canonical_actor_version":"1.0.0"}',
    ]);
    unset($transaction);
    $importer->synchronizeCanonicalContracts();
    $this->assertSame(['1.0.0', '1.0.0'], $database->query('SELECT actor_version FROM {dc_canonical_storyline_actors} ORDER BY source_scope')->fetchCol());
  }

  public function testItemVersionCaptureKeepsExactSourcesAndRejectsVersionReuse(): void {
    [, $database] = $this->fixture();
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT)');
    $database->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY (item_id, version))');
    $database->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'lantern', 'version' => '1.0.0',
      'name' => 'Lantern', 'schema_data' => '{"detail":{},"amount":1}',
    ])->execute();
    $storage = new \Drupal\dungeoncrawler_content\Service\CanonicalItemVersionStorage($database);
    $transaction = $database->startTransaction();
    $this->assertSame(['item_id' => 'lantern', 'version' => '1.0.0'], $storage->capture('lantern'));
    $database->update('dungeoncrawler_content_registry')->fields(['schema_data' => '{ "amount": 1, "detail": {} }'])->execute();
    $this->assertSame(['item_id' => 'lantern', 'version' => '1.0.0'], $storage->capture('lantern'));
    $database->update('dungeoncrawler_content_registry')->fields(['schema_data' => '{"detail":[],"amount":1}'])->execute();
    try {
      $storage->capture('lantern');
      $this->fail('A changed item must not reuse a version.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('canonical_item_version_conflict:lantern:1.0.0', $exception->getMessage());
    }
    $database->update('dungeoncrawler_content_registry')->fields(['version' => '1.0.1'])->execute();
    $storage->capture('lantern');
    unset($transaction);
    $this->assertSame('{"detail":{},"amount":1}', $storage->load('lantern', '1.0.0')['schema_data']);
    $this->assertSame('{"detail":[],"amount":1}', $storage->load('lantern', '1.0.1')['schema_data']);
    $database->update('dungeoncrawler_content_registry')->fields(['name' => 'Changed lantern'])->execute();
    $definitions = new \Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService(
      $database, new \Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator(),
    );
    $first = $definitions->requireCanonicalItemVersion('lantern', '1.0.0');
    $this->assertSame('Lantern', $first['label']);
    $this->assertSame('1.0.0', $first['version']);
  }

  public function testCompareStoredActorAndItemVersionsWithoutModifyingThem(): void {
    [, $database] = $this->fixture();
    $database->query('CREATE TABLE {dc_canonical_actor_publications} (actor_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY (actor_id, version))');
    $database->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY (item_id, version))');
    $actors = new CanonicalActorVersionStorage($database);
    $transaction = $database->startTransaction();
    $row = [
      'campaign_id' => 0, 'instance_id' => 'guide', 'lifecycle_state' => 'canonical_template',
      'name' => 'Guide', 'character_data' => '{"canonical_actor_version":"1","notes":{"a/b":null,"old":true},"traits":["kind"]}',
    ];
    $actors->record($row);
    $row['character_data'] = '{"traits":["kind","brave"],"notes":{"a/b":"known","new~key":false},"canonical_actor_version":"2"}';
    $actors->record($row);
    unset($transaction);
    foreach ([
      '1' => ['schema_data' => '{"detail":{},"amount":1,"old":null}', 'tags' => '["light"]'],
      '2' => ['schema_data' => '{ "amount": 2, "detail": [], "new": null }', 'tags' => '["light","tool"]'],
    ] as $version => $source) {
      $database->insert('dc_canonical_item_publications')->fields([
        'item_id' => 'lantern', 'version' => $version, 'source_data' => json_encode($source, JSON_THROW_ON_ERROR),
      ])->execute();
    }

    $comparison = new ObjectVersionComparisonService($database);
    $actor_changes = $comparison->compareActor('guide', '1', '2');
    $this->assertSame([
      ['type' => 'changed', 'path' => '/character_data/canonical_actor_version', 'before' => '1', 'after' => '2'],
      ['type' => 'changed', 'path' => '/character_data/notes/a~1b', 'before' => NULL, 'after' => 'known'],
      ['type' => 'removed', 'path' => '/character_data/notes/old', 'before' => TRUE],
      ['type' => 'added', 'path' => '/character_data/notes/new~0key', 'after' => FALSE],
      ['type' => 'added', 'path' => '/character_data/traits/1', 'after' => 'brave'],
    ], $actor_changes);
    $item_changes = $comparison->compareItem('lantern', '1', '2');
    $this->assertSame(['changed', 'changed', 'removed', 'added', 'added'], array_column($item_changes, 'type'));
    $this->assertSame(['/schema_data/detail', '/schema_data/amount', '/schema_data/old', '/schema_data/new', '/tags/1'], array_column($item_changes, 'path'));
    $this->assertInstanceOf(\stdClass::class, $item_changes[0]['before']);
    $this->assertSame([], $item_changes[0]['after']);
    $this->assertSame([], $comparison->compareActor('guide', '1', '1'));
    $this->assertSame([], $comparison->compareItem('lantern', '1', '1'));
    $this->assertSame('{"detail":{},"amount":1,"old":null}', (new \Drupal\dungeoncrawler_content\Service\CanonicalItemVersionStorage($database))->load('lantern', '1')['schema_data']);
    $this->expectExceptionMessage('canonical_item_version_not_found:lantern:missing');
    $comparison->compareItem('lantern', '1', 'missing');
  }

  public function testComparePublishedQuestVersions(): void {
    [, $database] = $this->fixture();
    $database->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT, version TEXT, source_hash TEXT, PRIMARY KEY (template_id, version))');
    $database->query('CREATE TABLE {dc_canonical_quest_source_versions} (template_id TEXT, version TEXT, source_hash TEXT, source_data TEXT)');
    foreach ([
      '1' => ['version' => '1', 'name' => 'Find the bell', 'objectives_schema' => '[{"id":"bell","text":"Find it"}]', 'rewards_schema' => '{}'],
      '2' => ['version' => '2', 'name' => 'Find the bell', 'objectives_schema' => '[{"id":"bell","text":"Ring it"},{"id":"tower"}]', 'rewards_schema' => '{"clue":true}'],
    ] as $version => $source) {
      $source['template_id'] = 'bell-quest';
      $hash = 'source-' . $version;
      $database->insert('dc_canonical_quest_publications')->fields([
        'template_id' => 'bell-quest', 'version' => $version, 'source_hash' => $hash,
      ])->execute();
      $database->insert('dc_canonical_quest_source_versions')->fields([
        'template_id' => 'bell-quest', 'version' => $version, 'source_hash' => $hash,
        'source_data' => json_encode(['source' => $source], JSON_THROW_ON_ERROR),
      ])->execute();
    }

    $comparison = new ObjectVersionComparisonService($database);
    $changes = $comparison->compareQuest('bell-quest', '1', '2');
    $this->assertSame(
      ['/version', '/objectives_schema/0/text', '/objectives_schema/1', '/rewards_schema/clue'],
      array_column($changes, 'path'),
    );
    $this->assertSame(['changed', 'changed', 'added', 'added'], array_column($changes, 'type'));
    $this->assertSame([], $comparison->compareQuest('bell-quest', '1', '1'));
    $this->expectExceptionMessage('quest_published_version_missing:bell-quest:3');
    $comparison->compareQuest('bell-quest', '1', '3');
  }

  public function testComparePublishedStorylineVersionsPreservesJsonTypes(): void {
    [$storage, $database] = $this->fixture();
    $first = [
      'template_id' => 'story', 'version' => '1', 'name' => 'Village watch',
      'settings' => (object) [], 'tasks' => [['id' => 'bell']],
    ];
    $second = [
      'template_id' => 'story', 'version' => '2', 'name' => 'Village watch',
      'settings' => [], 'tasks' => [['id' => 'bell'], ['id' => 'tower']],
    ];
    $storage->recordPublished('story', $first);
    $storage->recordPublished('story', $second);
    $comparison = new ObjectVersionComparisonService($database);
    $changes = $comparison->compareStoryline('story', '1', '2');
    $this->assertSame(['/version', '/settings', '/tasks/1'], array_column($changes, 'path'));
    $this->assertSame(['changed', 'changed', 'added'], array_column($changes, 'type'));
    $this->assertInstanceOf(\stdClass::class, $changes[1]['before']);
    $this->assertSame([], $changes[1]['after']);
    $this->assertSame([], $comparison->compareStoryline('story', '1', '1'));
    $this->expectExceptionMessage('storyline_publication_version_not_found:story:3');
    $comparison->compareStoryline('story', '1', '3');
  }

  public function testCompareTasksWithinTheirPublishedStoryline(): void {
    [$storage, $database] = $this->fixture();
    $base = [
      'template_id' => 'story', 'version' => '1',
      'questline' => ['quest_nodes' => [['quest_id' => 'bell', 'goal' => 'Find the bell']]],
      'metadata' => ['storyline_builder' => ['objectives' => [
        ['task_id' => 'bell', 'objective_id' => 'one', 'description' => 'Find it'],
        ['task_id' => 'other', 'objective_id' => 'other-objective'],
      ]]],
    ];
    $next = $base;
    $next['version'] = '2';
    $next['questline']['quest_nodes'][0]['goal'] = 'Ring the bell';
    $next['metadata']['storyline_builder']['objectives'][0]['description'] = 'Ring it';
    $next['metadata']['storyline_builder']['objectives'][] = ['task_id' => 'bell', 'objective_id' => 'two'];
    $storage->recordPublished('story', $base);
    $storage->recordPublished('story', $next);
    $empty = $next;
    $empty['version'] = '3';
    $empty['questline']['quest_nodes'] = [];
    $storage->recordPublished('story', $empty);
    $comparison = new ObjectVersionComparisonService($database);
    $changes = $comparison->compareTask('story', 'bell', '1', '2');
    $this->assertSame(['/task/goal', '/objectives/0/description', '/objectives/1'], array_column($changes, 'path'));
    $this->assertSame(['changed', 'changed', 'added'], array_column($changes, 'type'));
    $this->assertSame([], $comparison->compareTask('story', 'bell', '1', '1'));
    $this->assertSame('removed', $comparison->compareTask('story', 'bell', '2', '3')[0]['type']);
    $this->assertSame('added', $comparison->compareTask('story', 'bell', '3', '2')[0]['type']);
    $this->expectExceptionMessage('published_storyline_task_not_found:story:missing');
    $comparison->compareTask('story', 'missing', '1', '2');
  }

  public function testCompareAuthoredInstitutionEntriesWithinTheirStoryline(): void {
    [$storage, $database] = $this->fixture();
    $base = [
      'template_id' => 'story', 'version' => '1',
      'metadata' => ['storyline_builder' => ['institutions' => [
        ['institution_id' => 'guard', 'purpose' => 'Watch the gate'],
      ]]],
    ];
    $next = $base;
    $next['version'] = '2';
    $next['metadata']['storyline_builder']['institutions'][0]['purpose'] = 'Watch the bridge';
    $next['metadata']['storyline_builder']['institutions'][0]['allies'] = ['guild'];
    $storage->recordPublished('story', $base);
    $storage->recordPublished('story', $next);
    $comparison = new ObjectVersionComparisonService($database);
    $changes = $comparison->compareStorylineInstitution('story', 'guard', '1', '2');
    $this->assertSame(['/purpose', '/allies'], array_column($changes, 'path'));
    $this->assertSame(['changed', 'added'], array_column($changes, 'type'));
    $this->assertSame([], $comparison->compareStorylineInstitution('story', 'guard', '1', '1'));
    $this->expectExceptionMessage('published_storyline_institution_not_found:story:missing');
    $comparison->compareStorylineInstitution('story', 'missing', '1', '2');
  }

  public function testComparePublishedSpatialVersionsIncludingHexes(): void {
    [, $database] = $this->fixture();
    $database->query('CREATE TABLE {dungeoncrawler_content_room_versions} (version_id TEXT, room_id TEXT, published_at INTEGER, room_payload TEXT, payload_hash TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (version_id TEXT, dungeon_id TEXT, published_at INTEGER, dungeon_payload TEXT, payload_hash TEXT)');
    foreach ([
      ['room', 'r1', '{"room_id":"hall","hexes":[{"q":0,"r":0,"terrain":"stone"}],"settings":{}}'],
      ['room', 'r2', '{"room_id":"hall","hexes":[{"q":0,"r":0,"terrain":"grass"},{"q":1,"r":0}],"settings":[]}'],
      ['room', 'r3', '{"room_id":"hall","hexes":[{"q":1,"r":0},{"q":0,"r":0,"terrain":"grass"}],"settings":[]}'],
      ['dungeon', 'd1', '{"dungeon_id":"site","rooms":["hall"]}'],
      ['dungeon', 'd2', '{"dungeon_id":"site","rooms":["hall","vault"]}'],
    ] as [$type, $version, $payload]) {
      $database->insert('dungeoncrawler_content_' . $type . '_versions')->fields([
        'version_id' => $version,
        $type . '_id' => $type === 'room' ? 'hall' : 'site',
        'published_at' => 100,
        $type . '_payload' => $payload,
        'payload_hash' => hash('sha256', $payload),
      ])->execute();
    }

    $comparison = new ObjectVersionComparisonService($database);
    $changes = $comparison->compareRoom('hall', 'r1', 'r2');
    $this->assertSame(['/hexes/0/terrain', '/hexes/1', '/settings'], array_column($changes, 'path'));
    $this->assertSame(['changed', 'added', 'changed'], array_column($changes, 'type'));
    $this->assertInstanceOf(\stdClass::class, $changes[2]['before']);
    $this->assertSame([], $changes[2]['after']);
    $this->assertSame(['/rooms/1'], array_column($comparison->compareDungeon('site', 'd1', 'd2'), 'path'));
    $this->assertSame([], $comparison->compareRoom('hall', 'r1', 'r1'));
    $this->assertSame([['type' => 'changed', 'path' => '/terrain', 'before' => 'stone', 'after' => 'grass']], $comparison->compareHex('hall', 'r1', 'r3', 0, 0));
    $this->assertSame('added', $comparison->compareHex('hall', 'r1', 'r3', 1, 0)[0]['type']);
    $this->assertSame('removed', $comparison->compareHex('hall', 'r3', 'r1', 1, 0)[0]['type']);
    $this->assertSame([], $comparison->compareHex('hall', 'r2', 'r3', 0, 0));
    try {
      $comparison->compareHex('hall', 'r1', 'r3', 9, 9);
      $this->fail('A hex absent from both room versions must not be reported as unchanged.');
    }
    catch (\OutOfBoundsException $exception) {
      $this->assertSame('published_room_hex_not_found:hall:9:9', $exception->getMessage());
    }
    try {
      $comparison->compareRoom('wrong-room', 'r1', 'r2');
      $this->fail('A room version must belong to the requested room.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('published_room_version_identity_invalid:r1', $exception->getMessage());
    }
    $database->update('dungeoncrawler_content_dungeon_versions')->fields(['dungeon_payload' => '{"dungeon_id":"site","rooms":[]}'])
      ->condition('version_id', 'd2')->execute();
    $this->expectExceptionMessage('published_dungeon_payload_integrity_invalid:d2');
    $comparison->compareDungeon('site', 'd1', 'd2');
  }

  public function testCompareRoomPlacementByInstanceId(): void {
    [, $database] = $this->fixture();
    $database->query('CREATE TABLE {dungeoncrawler_content_room_versions} (version_id TEXT, room_id TEXT, published_at INTEGER, room_payload TEXT, payload_hash TEXT)');
    foreach ([
      'r1' => '{"room_id":"hall","placements":[{"instance_id":"gate","definition_ref":{"family":"obstacle","version":"1"},"overrides":{} }]}',
      'r2' => '{"room_id":"hall","placements":[{"instance_id":"torch"},{"instance_id":"gate","definition_ref":{"family":"obstacle","version":"2"},"overrides":{"locked":true}}]}',
    ] as $version => $payload) {
      $database->insert('dungeoncrawler_content_room_versions')->fields([
        'version_id' => $version, 'room_id' => 'hall', 'published_at' => 100,
        'room_payload' => $payload, 'payload_hash' => hash('sha256', $payload),
      ])->execute();
    }
    $comparison = new ObjectVersionComparisonService($database);
    $changes = $comparison->comparePlacement('hall', 'gate', 'r1', 'r2');
    $this->assertSame(['/definition_ref/version', '/overrides/locked'], array_column($changes, 'path'));
    $this->assertSame(['changed', 'added'], array_column($changes, 'type'));
    $this->assertSame('added', $comparison->comparePlacement('hall', 'torch', 'r1', 'r2')[0]['type']);
    $this->assertSame('removed', $comparison->comparePlacement('hall', 'torch', 'r2', 'r1')[0]['type']);
    $this->expectExceptionMessage('published_room_placement_not_found:hall:missing');
    $comparison->comparePlacement('hall', 'missing', 'r1', 'r2');
  }

  public function testImportedStorylineQuestLinkRequiresVersionWhenAmbiguous(): void {
    [$manager, $database] = $this->managerFixture();
    $importer = $this->importerFixture($database, $manager);
    $definition = [
      'template_id' => 'story', 'name' => 'Imported',
      'chapters' => [['chapter_id' => 'chapter', 'scenes' => [['scene_id' => 'scene', 'quest_ids' => ['quest']]]]],
    ];
    $database->update('dungeoncrawler_content_storylines')
      ->fields(['template_data' => json_encode($definition, JSON_THROW_ON_ERROR)])->execute();
    foreach (['1.0.0', '2.0.0'] as $index => $version) {
      $database->insert('dungeoncrawler_content_quest_templates')->fields([
        'id' => $index + 1, 'template_id' => 'quest', 'version' => $version, 'name' => 'Quest ' . $version,
        'description' => '', 'quest_type' => 'story', 'level_min' => 1, 'level_max' => 2,
        'tags' => '[]', 'prerequisites' => '[]', 'story_impact' => '{"storyline_id":"story"}',
        'objectives_schema' => '[]', 'rewards_schema' => '{}',
      ])->execute();
    }
    try {
      $importer->synchronizeCanonicalContracts();
      $this->fail('A storyline must identify which quest version it uses.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_import_quest_version_required:quest', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
    $this->assertNull($manager->getTemplate('story'));
  }

  public function testCanonicalImportOwnershipConflictRollsBackStorylineAndQuest(): void {
    [$manager, $database] = $this->managerFixture();
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'Before']);
    $importer = $this->importerFixture($database, $manager);
    $database->update('dungeoncrawler_content_storylines')->fields(['version' => '1.0.1'])->execute();
    $database->insert('dc_canonical_quests')->fields([
      'template_id' => 'quest', 'version' => '1.0.0', 'name' => 'Original',
      'storyline_template_id' => 'other',
    ])->execute();
    $database->insert('dungeoncrawler_content_quest_templates')->fields([
      'id' => 1, 'template_id' => 'quest', 'version' => '1.0.0', 'name' => 'Replacement',
      'description' => '', 'quest_type' => 'story', 'level_min' => 1, 'level_max' => 2,
      'tags' => '[]', 'prerequisites' => '[]', 'story_impact' => '{"storyline_id":"story"}',
      'objectives_schema' => '[]', 'rewards_schema' => '{}',
    ])->execute();
    try {
      $importer->synchronizeCanonicalContracts();
      $this->fail('Import must not transfer a quest owned by another storyline.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_record_owned_elsewhere:quest:other', $exception->getMessage());
    }
    $this->assertSame('Before', $manager->getTemplate('story')['name']);
    $this->assertSame('Original', $database->query("SELECT name FROM {dc_canonical_quests} WHERE template_id = 'quest'")->fetchField());
  }

  public function testFailedSnapshotRollsBackTemplateUpdate(): void {
    [$manager, $database] = $this->managerFixture();
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'First']);
    $database->getClientConnection()->exec("CREATE TRIGGER reject_second BEFORE INSERT ON dc_canonical_storyline_versions WHEN NEW.template_data LIKE '%Second%' BEGIN SELECT RAISE(FAIL, 'reject snapshot'); END");
    try {
      $manager->saveTemplate(['template_id' => 'story', 'name' => 'Second']);
      $this->fail('A snapshot failure must prevent publication.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('reject snapshot', $exception->getMessage());
    }
    $this->assertSame('First', $manager->getTemplate('story')['template_data']['name']);
  }

  public function testChangingAuthorPreservesTheOriginalSnapshot(): void {
    [$manager] = $this->managerFixture();
    $first = $manager->saveTemplate([
      'template_id' => 'story',
      'name' => 'Story',
      'metadata' => ['authorship' => ['author_uid' => 1]],
    ]);
    $author = $this->createMock(AccountInterface::class);
    $author->method('id')->willReturn(2);
    $updated = $manager->setTemplateAuthor('story', $author);
    $this->assertNotSame($first['publication_id'], $updated['publication_id']);
    $this->assertSame(1, $manager->getTemplatePublication('story', $first['publication_id'])['template_data']['metadata']['authorship']['author_uid']);
    $this->assertSame(2, $manager->getTemplatePublication('story', $updated['publication_id'])['template_data']['metadata']['authorship']['author_uid']);
  }

  public function testArchiveAndUnarchivePreserveSnapshots(): void {
    [$manager] = $this->managerFixture();
    $first = $manager->saveTemplate([
      'template_id' => 'story',
      'name' => 'Story',
      'metadata' => ['status' => 'canonical'],
    ]);
    $archived = $manager->archiveTemplate('story', 7);
    $this->assertSame('archived', $archived['status']);
    $this->assertSame('already_archived', $manager->archiveTemplate('story')['status']);
    $this->assertSame('canonical', $manager->getTemplatePublication('story', $first['publication_id'])['template_data']['metadata']['status']);
    $this->assertSame(7, $manager->getTemplatePublication('story', $archived['template']['publication_id'])['template_data']['_archive_meta']['archived_by_uid']);
    $unarchived = $manager->unarchiveTemplate('story');
    $this->assertSame('unarchived', $unarchived['status']);
    $this->assertSame('not_archived', $manager->unarchiveTemplate('story')['status']);
    $this->assertSame($first['publication_id'], $unarchived['template']['publication_id']);
    $this->assertSame('archived', $manager->getTemplatePublication('story', $archived['template']['publication_id'])['template_data']['metadata']['status']);
  }

  public function testArchiveSnapshotFailureRollsBackStatus(): void {
    [$manager, $database] = $this->managerFixture();
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'Story']);
    $database->getClientConnection()->exec("CREATE TRIGGER reject_archive BEFORE INSERT ON dc_canonical_storyline_versions WHEN NEW.template_data LIKE '%_archive_meta%' BEGIN SELECT RAISE(FAIL, 'reject archive snapshot'); END");
    try {
      $manager->archiveTemplate('story');
      $this->fail('A snapshot failure must prevent archival.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('reject archive snapshot', $exception->getMessage());
    }
    $this->assertFalse($manager->isTemplateArchived($manager->getTemplate('story')));
  }

  public function testDeletingTemplateKeepsItsSnapshot(): void {
    [$manager] = $this->managerFixture();
    $saved = $manager->saveTemplate(['template_id' => 'story', 'name' => 'Story']);
    $this->assertTrue($manager->deleteTemplate('story'));
    $this->assertNull($manager->getTemplate('story'));
    $this->assertSame('Story', $manager->getTemplatePublication('story', $saved['publication_id'])['template_data']['name']);
    $this->assertFalse($manager->deleteTemplate('story'));
  }

  public function testDeletingTemplateRemovesCanonicalLinkRows(): void {
    [$manager, $database] = $this->managerFixture();
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'Story']);
    $manager->saveTemplate(['template_id' => 'other', 'name' => 'Other']);
    foreach (['dc_canonical_storyline_actors', 'dc_canonical_storyline_locations', 'dc_canonical_storyline_quests'] as $table) {
      foreach ([['story', '1.0.0'], ['story', '0.9.0'], ['other', '1.0.0']] as [$template_id, $version]) {
        $database->insert($table)->fields([
          'storyline_template_id' => $template_id,
          'storyline_version' => $version,
        ])->execute();
      }
    }
    $this->assertTrue($manager->deleteTemplate('story'));
    foreach (['dc_canonical_storyline_actors', 'dc_canonical_storyline_locations', 'dc_canonical_storyline_quests'] as $table) {
      $this->assertSame(0, (int) $database->select($table, 'x')->condition('storyline_template_id', 'story')->countQuery()->execute()->fetchField());
      $this->assertSame(1, (int) $database->select($table, 'x')->condition('storyline_template_id', 'other')->countQuery()->execute()->fetchField());
    }
  }

  public function testAmbiguousTemplateRowsAreNotOverwritten(): void {
    [$manager, $database] = $this->managerFixture();
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'First']);
    $database->insert('dc_canonical_storylines')->fields([
      'template_id' => 'story', 'name' => 'Other version',
      'template_data' => '{"template_id":"story","name":"Other version"}',
    ])->execute();
    try {
      $manager->saveTemplate(['template_id' => 'story', 'name' => 'Replacement']);
      $this->fail('Ambiguous versions must not be overwritten.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringContainsString('storyline_publication_ambiguous_template', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query("SELECT COUNT(*) FROM {dc_canonical_storylines} WHERE name = 'Replacement'")->fetchField());
  }

  public function testArchiveRejectsAmbiguousTemplateRows(): void {
    [$manager, $database] = $this->managerFixture();
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'First']);
    $database->insert('dc_canonical_storylines')->fields([
      'template_id' => 'story', 'name' => 'Other version',
      'template_data' => '{"template_id":"story","name":"Other version"}',
    ])->execute();
    try {
      $manager->archiveTemplate('story');
      $this->fail('Ambiguous versions must not be archived together.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringContainsString('storyline_publication_ambiguous_template', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query("SELECT COUNT(*) FROM {dc_canonical_storylines} WHERE template_data LIKE '%_archive_meta%'")->fetchField());
  }

  /**
   * Collation-equivalent names cannot read or mutate a different storyline.
   */
  public function testCanonicalTemplateOperationsRejectWrongIdentity(): void {
    [$manager, $database] = $this->managerFixture();
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'Original']);
    $author = $this->createMock(AccountInterface::class);
    $author->method('id')->willReturn(1);
    $operations = [
      fn() => $manager->getTemplate('Story'),
      fn() => $manager->saveTemplate(['template_id' => 'Story', 'name' => 'Changed']),
      fn() => $manager->archiveTemplate('Story'),
      fn() => $manager->deleteTemplate('Story'),
      fn() => $manager->setTemplateAuthor('Story', $author),
    ];
    $changes = (int) $database->query('SELECT total_changes()')->fetchField();
    foreach ($operations as $operation) {
      try {
        $operation();
        $this->fail('A different storyline identity must be rejected.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_publication_template_identity_mismatch:Story', $exception->getMessage());
      }
    }
    $this->assertSame($changes, (int) $database->query('SELECT total_changes()')->fetchField());
    $this->assertSame('Original', $manager->getTemplate('story')['name']);
  }

  private function managerFixture(): array {
    [, $database] = $this->fixture();
    $database->query('CREATE TABLE {dc_canonical_storylines} (template_id TEXT COLLATE NOCASE NOT NULL, version TEXT DEFAULT \'1.0.0\', name TEXT, synopsis TEXT, level_range TEXT, source TEXT, tags TEXT, entry_point_actor_id TEXT, entry_point_location_id TEXT, primary_quest_id TEXT, contract_hash TEXT, template_data TEXT, created_at INTEGER, updated_at INTEGER)');
    foreach (['dc_canonical_storyline_actors', 'dc_canonical_storyline_locations', 'dc_canonical_storyline_quests'] as $table) {
      $database->query("CREATE TABLE {{$table}} (id INTEGER PRIMARY KEY AUTOINCREMENT, storyline_template_id TEXT, storyline_version TEXT, quest_template_id TEXT, quest_version TEXT, actor_id TEXT, actor_version TEXT, actor_role TEXT, location_id TEXT, version TEXT, location_version TEXT, location_type TEXT, location_role TEXT, display_name TEXT, source_module TEXT, payload_json TEXT, chapter_id TEXT, scene_id TEXT, source_scope TEXT, created_at INTEGER, updated_at INTEGER, marker TEXT)");
    }
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $manager = new class(
      $database,
      $logger,
      $this->createMock(UuidInterface::class),
      $this->createMock(CampaignStateService::class),
      $this->createMock(StateValidationService::class),
    ) extends StorylineManagerService {
      protected function assertCanonicalStorylineStorageReady(): void {}

      public function normalizeStorylineDefinition(array $definition): array {
        return $definition;
      }

    };
    return [$manager, $database];
  }

  private function importerFixture(Connection $database, StorylineManagerService $manager, array $actor_versions = []): TemplateImportService {
    foreach ([
      'dc_canonical_locations',
      'dc_canonical_storyline_quests', 'dc_canonical_storyline_actors',
      'dc_canonical_storyline_locations', 'dc_canonical_objective_actor_refs',
      'dc_canonical_objective_location_refs', 'dc_canonical_objective_room_refs',
      'dc_canonical_objective_dungeon_refs', 'dc_canonical_objective_item_refs',
      'dc_canonical_objective_hazard_refs', 'dc_canonical_objective_refs',
    ] as $table) {
      if (!$database->schema()->tableExists($table)) {
        $database->query("CREATE TABLE {{$table}} (storyline_template_id TEXT, storyline_version TEXT, quest_template_id TEXT, quest_version TEXT, actor_id TEXT, actor_version TEXT, actor_role TEXT, location_id TEXT, version TEXT, location_version TEXT, location_type TEXT, location_role TEXT, display_name TEXT, source_module TEXT, payload_json TEXT, chapter_id TEXT, scene_id TEXT, source_scope TEXT, created_at INTEGER, updated_at INTEGER, marker TEXT)");
      }
    }
    $database->query('CREATE TABLE {dc_canonical_quests} (id INTEGER PRIMARY KEY AUTOINCREMENT, template_id TEXT, version TEXT, name TEXT, description TEXT, quest_type TEXT, level_min INTEGER, level_max INTEGER, tags TEXT, prerequisites TEXT, estimated_duration_minutes INTEGER, storyline_template_id TEXT, entry_point_actor_id TEXT, entry_point_location_id TEXT, contract_hash TEXT, objectives_schema TEXT, rewards_schema TEXT, story_impact TEXT, gm_notes TEXT, created_at INTEGER, updated_at INTEGER, UNIQUE(template_id, version))');
    $database->query('CREATE TABLE {dc_canonical_quest_owners} (template_id TEXT PRIMARY KEY, lock_marker INTEGER NOT NULL DEFAULT 0, initialized INTEGER NOT NULL DEFAULT 0, storyline_template_id TEXT)');
    $database->query('CREATE TABLE {dc_canonical_quest_source_versions} (source_hash TEXT PRIMARY KEY, template_id TEXT NOT NULL, version TEXT NOT NULL, source_data TEXT NOT NULL, captured_at INTEGER NOT NULL)');
    $database->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY (template_id, version))');
    $database->query('CREATE TABLE {dungeoncrawler_content_storylines} (id INTEGER, template_id TEXT, version TEXT, name TEXT, synopsis TEXT, source TEXT, template_data TEXT)');
    $database->insert('dungeoncrawler_content_storylines')->fields([
      'id' => 1, 'template_id' => 'story', 'version' => '1.0.0',
      'name' => 'Imported', 'synopsis' => '', 'source' => 'fixture',
      'template_data' => '{"template_id":"story","name":"Imported"}',
    ])->execute();
    $database->query('CREATE TABLE {dungeoncrawler_content_quest_templates} (id INTEGER, template_id TEXT, version TEXT, name TEXT, description TEXT, quest_type TEXT, level_min INTEGER, level_max INTEGER, tags TEXT, prerequisites TEXT, estimated_duration_minutes INTEGER, story_impact TEXT, objectives_schema TEXT, rewards_schema TEXT)');
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('actorDefinitionVersions')->willReturn($actor_versions);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.canonical_definitions', $definitions);
    \Drupal::setContainer($container);
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerInterface::class));
    return new TemplateImportService($database, $this->createMock(ModuleExtensionList::class), $logger, $manager, new \Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService($database));
  }

  private function fixture(): array {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dc_canonical_storyline_versions} (publication_id TEXT COLLATE NOCASE PRIMARY KEY, template_id TEXT COLLATE NOCASE NOT NULL, template_data TEXT NOT NULL, created_at INTEGER NOT NULL, is_publication INTEGER NOT NULL DEFAULT 0)');
    return [new StorylinePublicationStorage($database), $database];
  }

}
