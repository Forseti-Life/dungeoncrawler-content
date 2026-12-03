<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\StorylinePublicationStorage;
use Drupal\dungeoncrawler_content\Service\StorylineDependencyResolver;
use Drupal\dungeoncrawler_content\Service\StorylineAdditiveOverlayService;
use Drupal\dungeoncrawler_content\Service\StorylineDefinitionOverlayService;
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

  public function testDefinitionOverlayRejectsTamperedPlaceableProjection(): void {
    $pin = $this->overlayDefinitionPin();
    $pin['snapshot']['placeable']['name'] = 'Tampered';
    $this->expectExceptionMessage('storyline_overlay_definition_pin_integrity_invalid:item:key');
    (new StorylineDefinitionOverlayService(new StorylineAdditiveOverlayService(), $this->createMock(CanonicalDefinitionService::class)))
      ->apply('item', 'key', '1.0.0', $pin, []);
  }

  public function testDefinitionOverlayRejectsNumericTypeTampering(): void {
    $pin = $this->overlayDefinitionPin();
    $pin['snapshot']['placeable']['multiplier'] = 1.0;
    $pin['snapshot_hash'] = hash('sha256', json_encode($pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    $pin['snapshot']['placeable']['multiplier'] = 1;
    $this->expectExceptionMessage('storyline_overlay_definition_pin_integrity_invalid:item:key');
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

  public function testDependencyCannotPublishBeforeCompositionExists(): void {
    [$manager] = $this->managerFixture();
    $this->expectExceptionMessage('storyline_dependency_composition_not_ready:story');
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'Story', 'metadata' => [
      'storyline_dependencies' => [['template_id' => 'base', 'publication_id' => str_repeat('a', 64)]],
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
    $template['name'] = 'Second';
    $second = $manager->saveGeneratedTemplate($template);
    $this->assertSame('storyline-definition-v1', $second['template_data']['schema_version']);
    $this->assertSame('First', $manager->getTemplatePublication('story', $first['publication_id'])['template_data']['name']);
    $this->assertSame('Second', $manager->getTemplatePublication('story', $second['publication_id'])['template_data']['name']);

    $template['version'] = '2.0.0';
    try {
      $manager->saveGeneratedTemplate($template);
      $this->fail('A conflicting canonical version must not be overwritten.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringContainsString('storyline_publication_version_conflict', $exception->getMessage());
    }
    $this->assertSame('1.0.0', $manager->getTemplate('story')['version']);
  }

  public function testCanonicalImportRetainsOtherStorylinesAndSnapshots(): void {
    [$manager, $database] = $this->managerFixture();
    $previous = $manager->saveTemplate(['template_id' => 'story', 'name' => 'Before']);
    $other = $manager->saveTemplate(['template_id' => 'unrelated', 'name' => 'Unrelated']);
    $importer = $this->importerFixture($database, $manager);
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

  public function testFailedCanonicalImportRollsBackRebuiltLinksAndStoryline(): void {
    [$manager, $database] = $this->managerFixture();
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'Before']);
    $importer = $this->importerFixture($database, $manager);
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
    $this->assertSame('Keep', $database->query("SELECT name FROM {dc_canonical_quests} WHERE template_id = 'unrelated'")->fetchField());
    $this->assertSame('keep', $database->query("SELECT marker FROM {dc_canonical_objective_refs} WHERE quest_template_id = 'unrelated'")->fetchField());
    $this->assertSame(0, (int) $database->query("SELECT COUNT(*) FROM {dc_canonical_objective_refs} WHERE quest_template_id = 'imported'")->fetchField());
    $imported = $database->query("SELECT * FROM {dc_canonical_quests} WHERE template_id = 'imported'")->fetchAssoc();
    $this->assertSame('story', $imported['storyline_template_id']);
    $this->assertNull($imported['estimated_duration_minutes']);
    $this->assertSame('{}', $imported['rewards_schema']);
    $this->assertSame(2, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
  }

  public function testCanonicalImportOwnershipConflictRollsBackStorylineAndQuest(): void {
    [$manager, $database] = $this->managerFixture();
    $manager->saveTemplate(['template_id' => 'story', 'name' => 'Before']);
    $importer = $this->importerFixture($database, $manager);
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

  private function importerFixture(Connection $database, StorylineManagerService $manager): TemplateImportService {
    foreach ([
      'dc_canonical_locations',
      'dc_canonical_storyline_quests', 'dc_canonical_storyline_actors',
      'dc_canonical_storyline_locations', 'dc_canonical_objective_actor_refs',
      'dc_canonical_objective_location_refs', 'dc_canonical_objective_room_refs',
      'dc_canonical_objective_dungeon_refs', 'dc_canonical_objective_item_refs',
      'dc_canonical_objective_hazard_refs', 'dc_canonical_objective_refs',
    ] as $table) {
      $database->query("CREATE TABLE {{$table}} (storyline_template_id TEXT, quest_template_id TEXT, quest_version TEXT, marker TEXT)");
    }
    $database->query('CREATE TABLE {dc_canonical_quests} (id INTEGER PRIMARY KEY AUTOINCREMENT, template_id TEXT, version TEXT, name TEXT, description TEXT, quest_type TEXT, level_min INTEGER, level_max INTEGER, tags TEXT, prerequisites TEXT, estimated_duration_minutes INTEGER, storyline_template_id TEXT, entry_point_actor_id TEXT, entry_point_location_id TEXT, contract_hash TEXT, objectives_schema TEXT, rewards_schema TEXT, story_impact TEXT, created_at INTEGER, updated_at INTEGER, UNIQUE(template_id, version))');
    $database->query('CREATE TABLE {dc_canonical_quest_owners} (template_id TEXT PRIMARY KEY, lock_marker INTEGER NOT NULL DEFAULT 0, initialized INTEGER NOT NULL DEFAULT 0, storyline_template_id TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_storylines} (id INTEGER, template_id TEXT, version TEXT, name TEXT, synopsis TEXT, source TEXT, template_data TEXT)');
    $database->insert('dungeoncrawler_content_storylines')->fields([
      'id' => 1, 'template_id' => 'story', 'version' => '1.0.0',
      'name' => 'Imported', 'synopsis' => '', 'source' => 'fixture',
      'template_data' => '{"template_id":"story","name":"Imported"}',
    ])->execute();
    $database->query('CREATE TABLE {dungeoncrawler_content_quest_templates} (id INTEGER, template_id TEXT, version TEXT, name TEXT, description TEXT, quest_type TEXT, level_min INTEGER, level_max INTEGER, tags TEXT, prerequisites TEXT, estimated_duration_minutes INTEGER, story_impact TEXT, objectives_schema TEXT, rewards_schema TEXT)');
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('actorDefinitionVersions')->willReturn([]);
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
