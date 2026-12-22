<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService;
use Drupal\dungeoncrawler_content\Service\DungeonConnectorSnapshotStorage;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\InspectStorylineSitePinsTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\InspectStorylineSharingTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\InspectStorylineQuestReferencesTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\RecordStorylineQuestSourceTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\LoadExistingQuestsTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\CompareObjectVersionsTool;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineDungeonManifestService;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;
use Drupal\dungeoncrawler_content\Service\StorylineSharedObjectInspector;
use Drupal\dungeoncrawler_content\Service\ObjectVersionComparisonService;
use Drupal\dungeoncrawler_content\Service\StorylinePublicationStorage;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class StorylineSitePinsToolTest extends UnitTestCase {

  public function testObjectVersionComparisonToolIsReadOnlyAndChecksDraftAccess(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT)');
    foreach (['1' => 'First', '2' => 'Second'] as $version => $name) {
      $db->insert('dc_canonical_item_publications')->fields([
        'item_id' => 'bell', 'version' => $version, 'source_data' => json_encode(['name' => $name], JSON_THROW_ON_ERROR),
      ])->execute();
    }
    $db->query('CREATE TABLE {dungeoncrawler_content_room_versions} (version_id TEXT, room_id TEXT, published_at INTEGER, room_payload TEXT, payload_hash TEXT)');
    foreach (['r1' => 'stone', 'r2' => 'grass'] as $version => $terrain) {
      $payload = json_encode([
        'room_id' => 'hall', 'hexes' => [['q' => 0, 'r' => 0, 'terrain' => $terrain]],
        'placements' => [['instance_id' => 'gate', 'state_defaults' => ['terrain' => $terrain]]],
      ], JSON_THROW_ON_ERROR);
      $db->insert('dungeoncrawler_content_room_versions')->fields([
        'version_id' => $version, 'room_id' => 'hall', 'published_at' => 100,
        'room_payload' => $payload, 'payload_hash' => hash('sha256', $payload),
      ])->execute();
    }
    $db->query('CREATE TABLE {dc_canonical_storyline_versions} (publication_id TEXT PRIMARY KEY, template_id TEXT NOT NULL, template_data TEXT NOT NULL, created_at INTEGER NOT NULL, is_publication INTEGER NOT NULL DEFAULT 0)');
    $publications = new StorylinePublicationStorage($db);
    foreach (['1' => 'First', '2' => 'Second'] as $version => $name) {
      $publications->recordPublished('story', [
        'template_id' => 'story', 'version' => (string) $version,
        'questline' => ['quest_nodes' => [['quest_id' => 'bell-task', 'goal' => $name]]],
        'metadata' => ['storyline_builder' => ['institutions' => [['institution_id' => 'guard', 'purpose' => $name]]]],
      ]);
    }
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->expects($this->once())->method('getDraft')->willReturn(['payload' => []]);
    $context = new StorylineBuilderGmToolContext('draft-1', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));
    $tool = new CompareObjectVersionsTool(new ObjectVersionComparisonService($db));
    $before = (int) $db->query('SELECT total_changes()')->fetchField();
    $result = $tool->execute(['type' => 'item', 'id' => 'bell', 'before_version' => '1', 'after_version' => '2'], $context);
    $this->assertSame([['type' => 'changed', 'path' => '/name', 'before' => 'First', 'after' => 'Second']], $result['changes']);
    $room = $tool->execute(['type' => 'room', 'id' => 'hall', 'before_version' => 'r1', 'after_version' => 'r2'], $context);
    $this->assertSame(['/hexes/0/terrain', '/placements/0/state_defaults/terrain'], array_column($room['changes'], 'path'));
    $hex = $tool->execute(['type' => 'hex', 'id' => 'hall', 'before_version' => 'r1', 'after_version' => 'r2', 'q' => 0, 'r' => 0], $context);
    $this->assertSame(['/terrain'], array_column($hex['changes'], 'path'));
    $this->assertSame(['q' => 0, 'r' => 0], $hex['coordinates']);
    $placement = $tool->execute(['type' => 'placement', 'id' => 'hall', 'placement_id' => 'gate', 'before_version' => 'r1', 'after_version' => 'r2'], $context);
    $this->assertSame(['/state_defaults/terrain'], array_column($placement['changes'], 'path'));
    $task = $tool->execute(['type' => 'task', 'id' => 'story', 'task_id' => 'bell-task', 'before_version' => '1', 'after_version' => '2'], $context);
    $this->assertSame(['/task/goal'], array_column($task['changes'], 'path'));
    $institution = $tool->execute(['type' => 'storyline_institution', 'id' => 'story', 'institution_id' => 'guard', 'before_version' => '1', 'after_version' => '2'], $context);
    $this->assertSame(['/purpose'], array_column($institution['changes'], 'path'));
    $this->assertFalse($tool->definition()->mutating);
    $selectable = (new AgentHarnessManagementService())->filterToolsForNaturalLanguage([
      'families' => ['context' => [$tool->definition()->toArray()]],
    ], 'Storyline Builder');
    $this->assertContains('compare_object_versions', array_column($selectable, 'name'));
    $this->assertSame($before, (int) $db->query('SELECT total_changes()')->fetchField());
    $this->expectExceptionMessage('object_version_type_unsupported:institution');
    $tool->execute(['type' => 'institution', 'id' => 'bell', 'before_version' => '1', 'after_version' => '2'], $context);
  }

  public function testExistingQuestInspectionReportsAmbiguousVersionsWithoutChoosingOne(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_canonical_quests} (template_id TEXT, version TEXT, name TEXT, description TEXT, quest_type TEXT, storyline_template_id TEXT, entry_point_actor_id TEXT, entry_point_location_id TEXT, objectives_schema TEXT, gm_notes TEXT)');
    foreach ([['unique', '1.0', 'story'], ['multiple', '1.0', 'story'], ['multiple', '2.0', 'other'], ['duplicate', '1.0', 'story'], ['duplicate', '1.0', 'other']] as [$id, $version, $owner]) {
      $db->insert('dc_canonical_quests')->fields([
        'template_id' => $id, 'version' => $version, 'name' => $id,
        'description' => '', 'quest_type' => 'story', 'storyline_template_id' => $owner,
        'entry_point_actor_id' => '', 'entry_point_location_id' => '', 'objectives_schema' => '[]',
      ])->execute();
    }
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(['payload' => [
      'storyline_id' => 'story',
      'process_flow' => ['tasks' => array_map(static fn(string $id): array => ['task_id' => $id], ['unique', 'multiple', 'duplicate', 'missing'])],
    ]]);
    $context = new StorylineBuilderGmToolContext('draft-1', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));
    $tool = new LoadExistingQuestsTool(new CanonicalQuestTemplateService($db));
    $changes = (int) $db->query('SELECT total_changes()')->fetchField();
    $result = $tool->execute([], $context);

    $this->assertSame(['unique'], array_column($result['published_quests'], 'task_id'));
    $this->assertTrue($result['published_quests'][0]['belongs_to_this_storyline']);
    $this->assertSame(['missing'], $result['tasks_without_a_published_quest']);
    $this->assertSame('multiple', $result['quests_requiring_version_selection'][0]['task_id']);
    $this->assertSame(['1.0', '2.0'], $result['quests_requiring_version_selection'][0]['available_versions']);
    $this->assertStringContainsString('exact version', $result['quests_requiring_version_selection'][0]['issue']);
    $selected = $tool->execute(['task_id' => 'multiple', 'version' => '2.0'], $context);
    $this->assertSame('2.0', $selected['published_quests'][0]['version']);
    $this->assertFalse($selected['published_quests'][0]['belongs_to_this_storyline']);
    $this->assertFalse($selected['requested_version_not_found']);
    $missing = $tool->execute(['task_id' => 'multiple', 'version' => '3.0'], $context);
    $this->assertTrue($missing['requested_version_not_found']);
    $this->assertSame([], $missing['tasks_without_a_published_quest']);
    $duplicate = $tool->execute(['task_id' => 'duplicate', 'version' => '1.0'], $context);
    $this->assertSame([], $duplicate['published_quests']);
    $this->assertSame(['1.0'], $duplicate['quests_requiring_version_selection'][0]['available_versions']);
    $this->assertFalse($duplicate['requested_version_not_found']);
    $tools = (new AgentHarnessManagementService())->filterToolsForNaturalLanguage([
      'families' => ['context' => [$tool->definition()->toArray()]],
    ], 'Storyline Builder');
    $inspection = array_values(array_filter($tools, static fn(array $entry): bool => $entry['name'] === 'load_existing_quests'));
    $this->assertCount(1, $inspection);
    $this->assertFalse($inspection[0]['mutating']);
    $this->assertContains('version', array_column($inspection[0]['arguments'], 'name'));
    $this->assertSame($changes, (int) $db->query('SELECT total_changes()')->fetchField());
    $this->expectExceptionMessage('argument_invalid:version');
    $tool->execute(['version' => '1.0'], $context);
  }

  public function testReportsMissingSnapshotsWithoutChangingDraftOrSites(): void {
    [$tool, $context, $db] = $this->fixture(['legacy', 'unpublished', 'legacy']);
    $changes = (int) $db->query('SELECT total_changes()')->fetchField();
    $result = $tool->execute([], $context);
    $this->assertSame(['legacy', 'unpublished'], array_column($result['sites'], 'dungeon_id'));
    $this->assertStringContainsString('connector snapshot', $result['sites'][0]['issue']);
    $this->assertStringContainsString('no published version', $result['sites'][1]['issue']);
    $this->assertFalse($result['site_pins_ready']);
    $this->assertFalse($result['direct_definition_comparison_checked']);
    $this->assertFalse($result['complete_storyline_manifest_available']);
    $this->assertSame($changes, (int) $db->query('SELECT total_changes()')->fetchField());
  }

  public function testReportsSitePinsWithoutClaimingCompleteStorylineOwnership(): void {
    [$tool, $context, $db, $storage] = $this->fixture(['legacy']);
    $storage->record('legacy', 'v1', []);
    $result = $tool->execute([], $context);
    $this->assertTrue($result['site_pins_ready']);
    $this->assertTrue($result['direct_definition_comparison_checked']);
    $this->assertTrue($result['direct_definition_compatible']);
    $this->assertFalse($result['complete_storyline_manifest_available']);
    $this->assertStringContainsString('does not create pins', $result['note']);
    $this->assertSame('v1', $result['sites'][0]['version_id']);
    $this->assertSame(0, $result['sites'][0]['room_placements']);
    $this->assertSame([], $result['sites'][0]['unresolved_implicit_actor_quests']);
  }

  public function testReportsUnresolvedActorQuestsWithoutClaimingTheyArePinned(): void {
    $payload = ['name' => 'Keeper'];
    $snapshot = [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'actor', 'definition_id' => 'tavern_keeper', 'definition_version' => '1.0.0',
      'payload' => $payload,
      'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
      'placeable' => ['schema_version' => 'placeable-object-v1', 'family' => 'actor', 'definition_id' => 'tavern_keeper', 'definition_version' => '1.0.0'],
    ];
    [$tool, $context, $db, $storage] = $this->fixture(['legacy'], $snapshot);
    $storage->record('legacy', 'v1', []);
    $changes = (int) $db->query('SELECT total_changes()')->fetchField();
    $result = $tool->execute([], $context);
    $this->assertTrue($result['site_pins_ready']);
    $this->assertFalse($result['complete_storyline_manifest_available']);
    $unresolved = $result['sites'][0]['unresolved_implicit_actor_quests'];
    $this->assertSame('tavern_keeper', $unresolved[0]['actor_id']);
    $this->assertContains('gather_wine', array_column($unresolved[0]['quests'], 'quest_id'));
    $this->assertStringContainsString('remain unresolved, not pinned', $result['note']);
    $this->assertSame($changes, (int) $db->query('SELECT total_changes()')->fetchField());
  }

  /**
   * Frozen quest default lists are distinct from pinned quest records.
   */
  public function testReportsFrozenActorDefaultsWithoutClaimingQuestPins(): void {
    $payload = ['name' => 'Keeper'];
    $snapshot = [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'actor', 'definition_id' => 'tavern_keeper', 'definition_version' => '1.0.0',
      'payload' => $payload,
      'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
      'placeable' => ['schema_version' => 'placeable-object-v1', 'family' => 'actor', 'definition_id' => 'tavern_keeper', 'definition_version' => '1.0.0'],
    ];
    [$tool, $context, , $storage] = $this->fixture(['legacy'], $snapshot, NULL, [
      'schema_version' => 'actor-quest-defaults-v1',
      'actor_id' => 'tavern_keeper',
      'quests' => [],
    ]);
    $storage->record('legacy', 'v1', []);
    $result = $tool->execute([], $context);
    $this->assertSame([], $result['sites'][0]['unresolved_implicit_actor_quests']);
    $this->assertSame([], $result['sites'][0]['snapshot_actor_quest_defaults'][0]['quests']);
    $this->assertStringContainsString('Neither pins the quest records', $result['note']);
    $this->assertFalse($result['complete_storyline_manifest_available']);
  }

  public function testReportsItemQuestAssociationWithoutClaimingQuestPin(): void {
    $payload = ['name' => 'Key', 'quest_association' => ' quest '];
    $snapshot = [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'item', 'definition_id' => 'key', 'definition_version' => '1.0.0',
      'payload' => $payload,
      'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
      'placeable' => ['schema_version' => 'placeable-object-v1', 'family' => 'item', 'definition_id' => 'key', 'definition_version' => '1.0.0'],
    ];
    [$tool, $context, , $storage] = $this->fixture(['legacy'], $snapshot);
    $storage->record('legacy', 'v1', []);
    $result = $tool->execute([], $context);
    $this->assertSame('quest', $result['sites'][0]['unresolved_item_quest_associations'][0]['quest_id']);
    $this->assertStringContainsString('Item quest associations are hints, not quest pins', $result['note']);
  }

  public function testReportsDirectDefinitionConflictInPlainLanguage(): void {
    $snapshot = static function (string $name): array {
      $payload = ['name' => $name];
      return [
        'schema_version' => 'placeable-object-snapshot-v1',
        'family' => 'item', 'definition_id' => 'key', 'definition_version' => '1.0.0',
        'payload' => $payload,
        'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
        'placeable' => ['schema_version' => 'placeable-object-v1', 'family' => 'item', 'definition_id' => 'key', 'definition_version' => '1.0.0'],
      ];
    };
    [$tool, $context, $db, $storage] = $this->fixture(['legacy'], $snapshot('Old'), $snapshot('Current'));
    $storage->record('legacy', 'v1', []);
    $result = $tool->execute([], $context);
    $this->assertTrue($result['site_pins_ready']);
    $this->assertTrue($result['direct_definition_comparison_checked']);
    $this->assertFalse($result['direct_definition_compatible']);
    $this->assertSame('The directly referenced item "key" differs from the version in a published site room.', $result['direct_definition_issue']);
    $this->assertFalse($result['complete_storyline_manifest_available']);
  }

  public function testComparesReadySitesEvenWhenAnotherSiteIsNotPublished(): void {
    [$tool, $context, $db, $storage] = $this->fixture(['legacy', 'unpublished']);
    $storage->record('legacy', 'v1', []);
    $result = $tool->execute([], $context);
    $this->assertFalse($result['site_pins_ready']);
    $this->assertTrue($result['direct_definition_comparison_checked']);
    $this->assertTrue($result['direct_definition_compatible']);
    $this->assertSame(1, $result['direct_definition_sites_checked']);
    $this->assertSame(2, $result['listed_site_count']);
  }

  public function testSiteInspectionAcceptsChangedDraftRevision(): void {
    [$tool] = $this->fixture([]);
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(
      ['revision' => 1, 'payload' => ['objects' => ['dungeons' => ['generation_specs' => []]]]],
      ['revision' => 2],
    );
    $context = new StorylineBuilderGmToolContext('draft-1', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));
    $result = $tool->execute([], $context);
    $this->assertTrue($result['site_pins_ready']);
    $this->assertSame(0, $result['listed_site_count']);
  }

  public function testInspectionIsAvailableToNaturalLanguageWithoutMutation(): void {
    [$tool] = $this->fixture([]);
    $tools = (new AgentHarnessManagementService())->filterToolsForNaturalLanguage([
      'families' => ['context' => [$tool->definition()->toArray()]],
    ], 'Storyline Builder');
    $inspection = array_values(array_filter($tools, static fn(array $entry): bool => $entry['name'] === 'inspect_storyline_site_pins'));
    $this->assertCount(1, $inspection);
    $this->assertFalse($inspection[0]['mutating']);
  }

  public function testSharingInspectionComparesDraftsWithoutClaimingOwnership(): void {
    [$unused, $context, $db] = $this->fixture([]);
    $inspector = new StorylineSharedObjectInspector(new StorylineRealizationService($db));
    $tool = new InspectStorylineSharingTool($inspector);
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturnMap([
      ['left', ['revision' => 2, 'status' => 'editing']],
      ['right', ['revision' => 3, 'status' => 'editing']],
    ]);
    $definitions = [];
    foreach (['left', 'right'] as $id) {
      $definitions[$id] = [
        'template_id' => $id,
        'metadata' => ['storyline_builder' => ['institutions' => [['institution_id' => 'guild']]]],
        'asset_references' => [
          ['asset_type' => 'dungeon', 'asset_id' => 'site'],
          ['asset_type' => $id === 'left' ? 'npc' : 'creature', 'asset_id' => 'shared-actor'],
          ['asset_type' => 'item', 'asset_id' => 'shared-item'],
          ['asset_type' => 'location', 'asset_id' => 'place'] + ($id === 'right' ? ['link_data' => ['dungeon_id' => 'site']] : []),
        ],
      ];
    }
    $drafts->method('previewTemplateDefinition')->willReturnMap([
      ['left', $definitions['left']],
      ['right', $definitions['right']],
    ]);
    $context = new StorylineBuilderGmToolContext('left', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));
    $changes = (int) $db->query('SELECT total_changes()')->fetchField();
    $result = $tool->execute(['other_draft_id' => 'right'], $context);
    $this->assertSame([
      ['family' => 'actor', 'id' => 'shared-actor'],
      ['family' => 'dungeon', 'id' => 'site'],
      ['family' => 'institution', 'id' => 'guild'],
      ['family' => 'item', 'id' => 'shared-item'],
    ], $result['shared_objects']);
    $this->assertFalse($result['complete']);
    $this->assertStringContainsString('does not inspect objects inside sites', $result['note']);
    $this->assertSame([2, 3], array_column($result['drafts'], 'revision'));
    $this->assertSame($changes, (int) $db->query('SELECT total_changes()')->fetchField());
    $tools = (new AgentHarnessManagementService())->filterToolsForNaturalLanguage([
      'families' => ['context' => [$tool->definition()->toArray()]],
    ], 'Storyline Builder');
    $inspection = array_values(array_filter($tools, static fn(array $entry): bool => $entry['name'] === 'inspect_storyline_sharing'));
    $this->assertCount(1, $inspection);
    $this->assertFalse($inspection[0]['mutating']);
  }

  public function testSharingInspectionListsAvailableDrafts(): void {
    [$unused, $context, $db] = $this->fixture([]);
    $tool = new InspectStorylineSharingTool(new StorylineSharedObjectInspector(new StorylineRealizationService($db)));
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->expects($this->once())->method('listDrafts')->willReturn([
      ['draft_id' => 'left', 'storyline_id' => 'left'],
      ['draft_id' => 'right', 'storyline_id' => 'right', 'title' => 'Right', 'revision' => 3, 'status' => 'editing', 'owner_uid' => 99],
    ]);
    $context = new StorylineBuilderGmToolContext('left', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));
    $result = $tool->execute([], $context);
    $this->assertSame([['draft_id' => 'right', 'storyline_id' => 'right', 'title' => 'Right', 'revision' => 3, 'status' => 'editing']], $result['drafts']);
  }

  public function testSharingInspectionAcceptsChangedDraftRevision(): void {
    [$unused, $context, $db] = $this->fixture([]);
    $tool = new InspectStorylineSharingTool(new StorylineSharedObjectInspector(new StorylineRealizationService($db)));
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturnMap([
      ['left', ['revision' => 2, 'status' => 'editing']],
      ['right', ['revision' => 3, 'status' => 'editing']],
    ]);
    $drafts->method('previewTemplateDefinition')->willReturnMap([
      ['left', ['template_id' => 'left', 'metadata' => ['storyline_builder' => []]]],
      ['right', ['template_id' => 'right', 'metadata' => ['storyline_builder' => []]]],
    ]);
    $context = new StorylineBuilderGmToolContext('left', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));
    $result = $tool->execute(['other_draft_id' => 'right'], $context);
    $this->assertSame([2, 3], array_column($result['drafts'], 'revision'));
  }

  public function testQuestReferenceInspectionReportsSourcesAndUnresolvedCasesWithoutWrites(): void {
    [$tool, $context, $db] = $this->questReferenceFixture();
    $changes = (int) $db->query('SELECT total_changes()')->fetchField();
    $result = $tool->execute([], $context);
    $by_id = array_column($result['quests'], NULL, 'quest_id');
    $this->assertSame('1.0', $by_id['quest']['version']);
    $current = (new CanonicalQuestTemplateService($db))->describeStorylineQuestSource('quest', '1.0');
    $this->assertSame($current['snapshot_hash'], $by_id['quest']['observed_source_hash']);
    $this->assertSame(['status' => 'matched', 'source_owner' => 'story', 'authority_owner' => 'story'], $by_id['quest']['ownership_evidence']);
    $this->assertSame([
      ['kind' => 'unresolved_prerequisites', 'path' => 'prerequisites', 'value' => '{"completed_quests":["campaign-quest"],"reputation":[{"institution":"guild","minimum":10}],"items":{"key":2}}'],
      ['kind' => 'unclassified_target', 'path' => 'objectives_schema[0].objectives[0].target', 'value' => 'unknown'],
      ['kind' => 'loot_table', 'path' => 'rewards_schema.items.loot_table', 'value' => 'loot'],
    ], $by_id['quest']['references']);
    $this->assertSame([
      ['kind' => 'campaign_quest', 'value' => 'campaign-quest'],
      ['kind' => 'institution', 'value' => 'guild'],
      ['kind' => 'inventory_item', 'value' => 'key'],
    ], $by_id['quest']['unresolved_prerequisite_references']);
    $this->assertStringContainsString('campaign quests', $result['note']);
    $this->assertStringContainsString('No current canonical quest', $by_id['missing']['issue']);
    $this->assertStringContainsString('More than one', $by_id['multiple']['issue']);
    $this->assertStringContainsString('quarantined', $by_id['quarantined']['issue']);
    $this->assertFalse($result['complete']);
    $this->assertStringContainsString('not pins or ownership', $result['note']);
    $this->assertStringContainsString('not proof of publication', $result['note']);
    $this->assertSame($changes, (int) $db->query('SELECT total_changes()')->fetchField());
    $tools = (new AgentHarnessManagementService())->filterToolsForNaturalLanguage([
      'families' => ['context' => [$tool->definition()->toArray()]],
    ], 'Storyline Builder');
    $inspection = array_values(array_filter($tools, static fn(array $entry): bool => $entry['name'] === 'inspect_storyline_quest_references'));
    $this->assertCount(1, $inspection);
    $this->assertFalse($inspection[0]['mutating']);
  }

  public function testQuestReferenceInspectionAcceptsChangedDraftRevision(): void {
    [$tool] = $this->questReferenceFixture();
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturnOnConsecutiveCalls(['revision' => 1], ['revision' => 2]);
    $drafts->method('previewTemplateDefinition')->willReturn([
      'template_id' => 'story',
      'metadata' => ['storyline_builder' => []],
      'asset_references' => array_map(static fn(string $id): array => ['asset_type' => 'quest', 'asset_id' => $id], [
        'quest', 'missing', 'multiple', 'quarantined',
      ]),
    ]);
    $context = new StorylineBuilderGmToolContext('draft-1', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));
    $this->assertCount(4, $tool->execute([], $context)['quests']);
  }

  public function testQuestReferenceInspectionReportsSourceChangesAtTheSameVersion(): void {
    [$tool, $context, $db] = $this->questReferenceFixture();
    $before = array_column($tool->execute([], $context)['quests'], NULL, 'quest_id')['quest']['observed_source_hash'];
    $db->update('dc_canonical_quests')->fields(['name' => 'Changed quest'])->condition('template_id', 'quest')->execute();
    $after = array_column($tool->execute([], $context)['quests'], NULL, 'quest_id')['quest']['observed_source_hash'];
    $this->assertNotSame($before, $after);
  }

  public function testQuestReferenceInspectionRequiresQuarantineStorage(): void {
    [$tool, $context, $db] = $this->questReferenceFixture();
    $db->schema()->dropTable('dungeoncrawler_content_definition_quarantine');
    $this->expectExceptionMessage('quest_quarantine_storage_unavailable:quest');
    $tool->execute([], $context);
  }

  public function testQuestSourceRecordingToolUsesInspectedRevisionAndPlainLanguage(): void {
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $hash = str_repeat('a', 64);
    $receipt = ['quest_id' => 'quest', 'version' => '1.0', 'source_hash' => $hash];
    $drafts->expects($this->once())->method('recordDraftQuestSource')
      ->with('draft-1', 3, 'quest', '1.0', $hash)->willReturn($receipt);
    $context = new StorylineBuilderGmToolContext('draft-1', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));
    $tool = new RecordStorylineQuestSourceTool();
    $result = $tool->execute([
      'expected_revision' => 3, 'quest_id' => 'quest', 'version' => '1.0', 'observed_source_hash' => $hash,
    ], $context);
    $this->assertSame($receipt, $result['quest_source_capture']);
    $this->assertTrue($tool->definition()->toArray()['mutating']);
    $harness = new AgentHarnessManagementService();
    $tools = $harness->filterToolsForNaturalLanguage(['families' => ['execution' => [$tool->definition()->toArray()]]], 'Storyline Builder');
    $this->assertSame('record_storyline_quest_source', $tools[0]['name']);
    $summary = $harness->synthesizeDeterministicMutationResponse('record_storyline_quest_source', $result, [], 'Storyline Builder');
    $this->assertStringContainsString('did not publish', $summary['answer']);
    $this->assertStringNotContainsString($hash, $summary['answer']);
  }

  public function testQuestReferenceInspectionRejectsMalformedPrerequisites(): void {
    [$tool, $context, $db] = $this->questReferenceFixture();
    $db->update('dc_canonical_quests')->fields([
      'prerequisites' => '{"items":[{"id":["invalid"]}]}',
    ])->condition('template_id', 'quest')->execute();
    $this->expectExceptionMessage('quest_prerequisite_items_invalid');
    $tool->execute([], $context);
  }

  private function questReferenceFixture(): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_canonical_quests} (template_id TEXT, version TEXT, name TEXT, quest_type TEXT, storyline_template_id TEXT, prerequisites TEXT, objectives_schema TEXT, rewards_schema TEXT, gm_notes TEXT)');
    $db->query('CREATE TABLE {dc_canonical_quest_owners} (template_id TEXT PRIMARY KEY, lock_marker INTEGER NOT NULL DEFAULT 0, initialized INTEGER NOT NULL DEFAULT 0, storyline_template_id TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_definition_quarantine} (id INTEGER, family TEXT, definition_id TEXT)');
    foreach ([
      ['quest', '1.0'],
      ['multiple', '1.0'],
      ['multiple', '2.0'],
      ['quarantined', '1.0'],
    ] as [$id, $version]) {
      $db->insert('dc_canonical_quests')->fields([
        'template_id' => $id, 'version' => $version, 'name' => $id, 'quest_type' => 'story',
        'storyline_template_id' => $id === 'quest' ? 'story' : NULL,
        'prerequisites' => '{"completed_quests":["campaign-quest"],"reputation":[{"institution":"guild","minimum":10}],"items":{"key":2}}',
        'objectives_schema' => '[{"phase":1,"objectives":[{"type":"interact","target":"unknown"}]}]',
        'rewards_schema' => '{"items":{"loot_table":"loot"}}',
      ])->execute();
    }
    $db->insert('dc_canonical_quest_owners')->fields([
      'template_id' => 'quest', 'initialized' => 1, 'storyline_template_id' => 'story',
    ])->execute();
    $db->insert('dungeoncrawler_content_definition_quarantine')->fields([
      'id' => 1, 'family' => 'quest', 'definition_id' => 'quarantined',
    ])->execute();
    $validator = (new \ReflectionClass(\Drupal\dungeoncrawler_content\Service\QuestValidatorService::class))->newInstanceWithoutConstructor();
    $tool = new InspectStorylineQuestReferencesTool($db, new CanonicalQuestTemplateService($db), new StorylineRealizationService($db), $validator);
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(['revision' => 1]);
    $drafts->method('previewTemplateDefinition')->willReturn([
      'template_id' => 'story',
      'metadata' => ['storyline_builder' => []],
      'asset_references' => array_map(static fn(string $id): array => ['asset_type' => 'quest', 'asset_id' => $id], [
        'quest', 'missing', 'multiple', 'quarantined',
      ]),
    ]);
    $context = new StorylineBuilderGmToolContext('draft-1', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));
    return [$tool, $context, $db];
  }

  private function fixture(array $ids, ?array $placed_definition = NULL, ?array $direct_definition = NULL, ?array $actor_quest_defaults_snapshot = NULL): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT, published_version_id TEXT, publication_status TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (version_id TEXT PRIMARY KEY, dungeon_id TEXT, dungeon_payload TEXT, payload_hash TEXT, published_at INTEGER)');
    $db->query('CREATE TABLE {dc_dungeon_connector_snapshots} (version_id TEXT PRIMARY KEY, dungeon_id TEXT, snapshot_data TEXT, snapshot_hash TEXT)');
    $payload = json_encode(['dungeon_id' => 'legacy'], JSON_THROW_ON_ERROR);
    $db->insert('dungeoncrawler_content_dungeons')->fields(['dungeon_id' => 'legacy', 'published_version_id' => 'v1', 'publication_status' => 'published'])->execute();
    $db->insert('dungeoncrawler_content_dungeons')->fields(['dungeon_id' => 'unpublished', 'published_version_id' => NULL, 'publication_status' => 'unpublished'])->execute();
    $db->insert('dungeoncrawler_content_dungeon_versions')->fields([
      'version_id' => 'v1', 'dungeon_id' => 'legacy', 'dungeon_payload' => $payload,
      'payload_hash' => hash('sha256', $payload), 'published_at' => 1,
    ])->execute();
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $placement = $placed_definition === NULL ? [] : [[
      'definition_ref' => [
        'family' => $placed_definition['family'],
        'definition_id' => $placed_definition['definition_id'],
        'version' => $placed_definition['definition_version'],
      ],
      'definition_snapshot' => $placed_definition,
    ]];
    if ($actor_quest_defaults_snapshot !== NULL) {
      $placement[0]['actor_quest_defaults_snapshot'] = $actor_quest_defaults_snapshot;
    }
    $resolver->method('resolvePinnedPublishedDungeonSource')->willReturn([
      'aggregate' => ['room_placements' => $placed_definition === NULL ? [] : [['placement_id' => 'p', 'room_id' => 'room', 'version_id' => 'room-v1']]],
      'version_row' => ['payload_hash' => hash('sha256', $payload)],
      'room_versions_by_placement' => $placed_definition === NULL ? [] : ['p' => [
        'row' => ['payload_hash' => str_repeat('b', 64), 'published_at' => 1],
        'room' => ['placements' => $placement],
      ]],
    ]);
    $storage = new DungeonConnectorSnapshotStorage($db);
    $tool = new InspectStorylineSitePinsTool($db, new StorylineDungeonManifestService($resolver, $storage), new StorylineRealizationService($db));
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->with('draft-1')->willReturn([
      'payload' => ['objects' => ['dungeons' => ['generation_specs' => array_map(
        static fn(string $id): array => ['dungeon_id' => $id],
        $ids
      )]]],
    ]);
    $drafts->method('previewTemplateDefinition')->with('draft-1')->willReturn([
      'template_id' => 'story', 'metadata' => ['storyline_builder' => []],
      'asset_references' => $direct_definition === NULL ? [] : [['asset_type' => 'item', 'asset_id' => 'key']],
    ]);
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    if ($direct_definition !== NULL) {
      $definitions->method('placementSnapshot')->with('item', 'key')->willReturn($direct_definition);
    }
    $context = new StorylineBuilderGmToolContext('draft-1', 'editing', $drafts, $definitions);
    return [$tool, $context, $db, $storage];
  }

}
