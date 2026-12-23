<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorDraftStatusProjection;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylinePublicationCheckProjection;
use Drupal\dungeoncrawler_content\Service\StorylinePublicationStorage;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers published-integrity projection checks.
 *
 * @group dungeoncrawler_content
 */
#[Group('dungeoncrawler_content')]
final class StorylinePublicationCheckProjectionTest extends UnitTestCase {

  private function database(): Connection {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_canonical_storyline_versions} (publication_id TEXT COLLATE NOCASE PRIMARY KEY, template_id TEXT COLLATE NOCASE NOT NULL, template_data TEXT NOT NULL, created_at INTEGER NOT NULL, is_publication INTEGER NOT NULL DEFAULT 0)');
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT)');
    $database->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY (item_id, version))');
    $database->query('CREATE TABLE {dc_canonical_actor_publications} (actor_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY (actor_id, version))');
    $database->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY (template_id, version))');
    $database->query('CREATE TABLE {dc_canonical_quest_source_versions} (source_hash TEXT PRIMARY KEY, template_id TEXT NOT NULL, version TEXT NOT NULL, source_data TEXT NOT NULL, captured_at INTEGER NOT NULL)');
    $database->query('CREATE TABLE {dungeoncrawler_content_definition_quarantine} (id INTEGER PRIMARY KEY AUTOINCREMENT, family TEXT, definition_id TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_definition_lifecycle} (family TEXT, definition_id TEXT, status TEXT)');
    $database->query('CREATE TABLE {dc_campaign_characters} (campaign_id INTEGER, instance_id TEXT, lifecycle_state TEXT, type TEXT, name TEXT, character_data TEXT, status INTEGER)');
    return $database;
  }

  private function seedItem(Connection $database, string $item_id = 'lantern', string $version = '1.0.0', string $name = 'Lantern'): void {
    $database->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item',
      'content_id' => $item_id,
      'version' => $version,
      'name' => $name,
      'level' => 1,
      'rarity' => 'common',
      'tags' => '["light"]',
      'schema_data' => '{"detail":{},"amount":1}',
    ])->execute();
    $database->insert('dc_canonical_item_publications')->fields([
      'item_id' => $item_id,
      'version' => $version,
      'source_data' => json_encode([
        'name' => $name,
        'level' => 1,
        'rarity' => 'common',
        'tags' => '["light"]',
        'schema_data' => '{"detail":{},"amount":1}',
      ], JSON_THROW_ON_ERROR),
    ])->execute();
  }

  private function seedActor(Connection $database, string $actor_id = 'guide', string $version = '1.0.0'): void {
    $database->insert('dc_campaign_characters')->fields([
      'campaign_id' => 0,
      'instance_id' => $actor_id,
      'lifecycle_state' => 'canonical_template',
      'type' => 'npc',
      'name' => 'Guide',
      'character_data' => json_encode(['canonical_actor_version' => $version], JSON_THROW_ON_ERROR),
    ])->execute();
    $database->insert('dc_canonical_actor_publications')->fields([
      'actor_id' => $actor_id,
      'version' => $version,
      'source_data' => json_encode([
        'name' => 'Guide',
        'character_data' => json_encode(['canonical_actor_version' => $version], JSON_THROW_ON_ERROR),
      ], JSON_THROW_ON_ERROR),
    ])->execute();
  }

  private function seedQuest(Connection $database, string $quest_id, string $version = '1.0.0'): void {
    $hash = hash('sha256', $quest_id . '@' . $version);
    $database->insert('dc_canonical_quest_publications')->fields([
      'template_id' => $quest_id,
      'version' => $version,
      'source_hash' => $hash,
    ])->execute();
    $database->insert('dc_canonical_quest_source_versions')->fields([
      'source_hash' => $hash,
      'template_id' => $quest_id,
      'version' => $version,
      'source_data' => json_encode([
        'source' => ['template_id' => $quest_id, 'version' => $version],
      ], JSON_THROW_ON_ERROR),
      'captured_at' => time(),
    ])->execute();
  }

  private function snapshot(): array {
    $template_id = 'story';
    $quest_id = StorylineQuestRecordBuilder::scopedQuestId($template_id, 'task-1');
    return [
      'template_id' => $template_id,
      'metadata' => [
        'version' => '1.0.0',
        'generated_outline' => [
          'dungeons' => [['rooms' => [['item_ids' => ['lantern']]]]],
        ],
        'storyline_builder' => [
          'objectives' => [[
            'objective_id' => 'obj-1',
            'task_id' => 'task-1',
            'type' => 'acquire',
            'item_id' => 'lantern',
            'scene_id' => 'scene-1',
          ]],
          'institutions' => [[
            'institution_id' => 'institution_state_dawn-watch',
            'domain' => 'state',
            'name' => 'Dawn Watch',
            'leader_actor_id' => 'guide',
            'member_actor_ids' => ['guide'],
            'seat_id' => 'seat-1',
          ]],
        ],
        'item_source_captures' => [['item_id' => 'lantern', 'version' => '1.0.0']],
        'actor_source_captures' => [['actor_id' => 'guide', 'version' => '1.0.0']],
        'quest_source_captures' => [['quest_id' => $quest_id, 'version' => '1.0.0']],
      ],
      'chapters' => [[
        'chapter_id' => 'chapter-1',
        'scenes' => [[
          'scene_id' => 'scene-1',
          'asset_references' => [
            ['asset_type' => 'item', 'asset_id' => 'lantern', 'link_data' => []],
            ['asset_type' => 'npc', 'asset_id' => 'guide', 'link_data' => []],
            ['asset_type' => 'room', 'asset_id' => 'seat-1', 'link_data' => []],
          ],
        ]],
      ]],
      'contacts' => [[
        'entity_id' => 'guide',
        'relationship_state' => [
          'chapter_id' => 'chapter-1',
          'scene_id' => 'scene-1',
          'location_id' => 'seat-1',
          'runtime_materialization' => [
            'canonical_actor_id' => 'guide',
            'canonical_location_id' => 'seat-1',
          ],
        ],
      ]],
      'questline' => [
        'quest_nodes' => [[
          'quest_id' => $quest_id,
          'chapter_id' => 'chapter-1',
          'scene_id' => 'scene-1',
          'status' => 'available',
        ]],
      ],
    ];
  }

  private function publish(Connection $database, array $snapshot, string $template_id = 'story'): array {
    $snapshot['template_id'] = $template_id;
    $snapshot['metadata']['version'] = '1.0.0';
    (new StorylinePublicationStorage($database))->recordPublished($template_id, $snapshot);
    return StorylinePublicationCheckProjection::loadSnapshot($database, $template_id);
  }

  private function assertCheckContract(array $result, string $type, string $object_id, string $state): void {
    $this->assertSame($state, $result['state'], json_encode($result['violations']));
    $check = $result['check'];
    $this->assertSame('pub:' . $type . ':' . $object_id, $check['check_id']);
    $this->assertSame($type, $check['object_type']);
    $this->assertSame($object_id, $check['object_id']);
    $this->assertSame('pub', $check['check_type']);
    $this->assertSame('publication_snapshot', $check['source']);
    $this->assertSame($state === 'fail', $check['blocks_publish']);
    $this->assertSame(in_array($state, ['pass', 'fail'], TRUE), $check['counts_toward_completion']);
    $this->assertSame($state === 'na' ? NULL : 'automated', $check['resolution']);
    $this->assertSame(in_array($state, ['fail', 'warn'], TRUE), $check['finding_code'] !== NULL);
    $this->assertSame(EditorDraftStatusProjection::checkCounts([$check]), $result['counts']);
    if (in_array($state, ['fail', 'warn'], TRUE)) {
      $this->assertSame($result['violations'][0]['code'], $check['finding_code']);
      $this->assertNotSame([], $result['violations']);
    }
    else {
      $this->assertSame([], $result['violations']);
    }
  }

  private function codes(array $result): array {
    return array_map(static fn(array $violation): string => (string) $violation['code'], $result['violations']);
  }

  public function testUnpublishedPublicationMakesEveryCheckNotApplicable(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $publication = StorylinePublicationCheckProjection::loadSnapshot($database, 'story');
    $this->assertSame('unpublished', $publication['status']);
    $this->assertNull($publication['error']);

    $subjects = [
      ['item', 'lantern'],
      ['actor', 'guide'],
      ['institution', 'institution_state_dawn-watch'],
      ['task', 'task-1'],
      ['objective', 'obj-1'],
    ];
    foreach ($subjects as [$type, $id]) {
      $result = StorylinePublicationCheckProjection::evaluate($type, $id, $publication, ['database' => $database]);
      $this->assertCheckContract($result, $type, $id, 'na');
      $this->assertSame('Not published; published integrity is not applicable.', $result['check']['detail']);
      $this->assertSame(['reason' => 'unpublished'], $result['evidence']);
    }

    $empty = StorylinePublicationCheckProjection::loadSnapshot($database, '');
    $this->assertSame('unpublished', $empty['status']);
  }

  public function testLoadSnapshotRequiresVerifiedPublishedSnapshot(): void {
    $database = $this->database();
    $published = $this->publish($database, $this->snapshot());
    $this->assertSame('loaded', $published['status']);
    $this->assertSame('story', $published['template_id']);
    $this->assertSame('1.0.0', $published['version']);
    $this->assertNotEmpty($published['publication_id']);

    $result = StorylinePublicationCheckProjection::actor($published, 'guide', ['database' => $database]);
    $this->assertSame('fail', $result['state']);
    $this->assertSame('pub:actor:guide', $result['check']['check_id']);
    $this->assertTrue($result['check']['blocks_publish']);

    $database->update('dc_canonical_storyline_versions')
      ->fields(['template_data' => '{"template_id":"story","version":"1.0.0","tampered":true}'])
      ->execute();
    $tampered = StorylinePublicationCheckProjection::loadSnapshot($database, 'story');
    $this->assertSame('error', $tampered['status']);
    $this->assertNotNull($tampered['error']);

    foreach (['item' => 'lantern', 'actor' => 'guide', 'institution' => 'institution_state_dawn-watch', 'task' => 'task-1', 'objective' => 'obj-1'] as $type => $id) {
      $error = StorylinePublicationCheckProjection::evaluate($type, $id, $tampered, ['database' => $database]);
      $this->assertSame('fail', $error['state']);
      $this->assertSame('pub_snapshot_invalid', $error['check']['finding_code']);
      $this->assertTrue($error['check']['blocks_publish']);
    }
  }

  public function testUnpublishedRecordIsNotTreatedAsVerified(): void {
    $database = $this->database();
    $snapshot = $this->snapshot();
    $snapshot['template_id'] = 'story';
    $snapshot['metadata']['version'] = '1.0.0';
    (new StorylinePublicationStorage($database))->record('story', $snapshot);
    $publication = StorylinePublicationCheckProjection::loadSnapshot($database, 'story');
    $this->assertSame('unpublished', $publication['status']);
    $this->assertNotNull($publication['error']);
    $result = StorylinePublicationCheckProjection::item($publication, 'lantern', ['database' => $database]);
    $this->assertSame('na', $result['state']);
  }

  public function testItemPublicationPassesWhenIntact(): void {
    $database = $this->database();
    $this->seedItem($database);
    $publication = $this->publish($database, $this->snapshot());

    $result = StorylinePublicationCheckProjection::item($publication, 'lantern', ['database' => $database]);
    $this->assertCheckContract($result, 'item', 'lantern', 'pass');
    $this->assertSame('Published item is intact in the verified snapshot.', $result['check']['detail']);
    $this->assertSame('lantern', $result['check']['evidence']['item_id']);
    $this->assertSame('story', $result['check']['evidence']['template_id']);
    $this->assertSame('1.0.0', $result['check']['evidence']['version']);
  }

  public function testItemPublicationFailsForDefinitionStateAndPinDefects(): void {
    $database = $this->database();
    $this->seedItem($database);
    $snapshot = $this->snapshot();
    $publication = $this->publish($database, $snapshot);

    $database->delete('dungeoncrawler_content_registry')->execute();
    $missing = StorylinePublicationCheckProjection::item($publication, 'lantern', ['database' => $database]);
    $this->assertCheckContract($missing, 'item', 'lantern', 'fail');
    $this->assertContains('pub_item_missing_definition', $this->codes($missing));

    $database->insert('dungeoncrawler_content_definition_quarantine')->fields([
      'family' => 'item', 'definition_id' => 'lantern',
    ])->execute();
    $quarantined = StorylinePublicationCheckProjection::item($publication, 'lantern', ['database' => $database]);
    $this->assertContains('pub_item_quarantined', $this->codes($quarantined));
    $database->delete('dungeoncrawler_content_definition_quarantine')->execute();

    $database->insert('dungeoncrawler_content_definition_lifecycle')->fields([
      'family' => 'item', 'definition_id' => 'lantern', 'status' => 'retired',
    ])->execute();
    $retired = StorylinePublicationCheckProjection::item($publication, 'lantern', ['database' => $database]);
    $this->assertContains('pub_item_retired', $this->codes($retired));
    $database->delete('dungeoncrawler_content_definition_lifecycle')->execute();

    $snapshot = $this->snapshot();
    $snapshot['metadata']['item_source_captures'] = [];
    $pin_missing = StorylinePublicationCheckProjection::item(['status' => 'loaded', 'snapshot' => $snapshot, 'template_id' => 'story'], 'lantern', ['database' => $database]);
    $this->assertContains('pub_item_pin_missing', $this->codes($pin_missing));

    $without_table = $this->database();
    $this->seedItem($without_table);
    $without_table->delete('dc_canonical_item_publications')->execute();
    $pin_invalid = StorylinePublicationCheckProjection::item($publication, 'lantern', ['database' => $without_table]);
    $this->assertContains('pub_item_pin_invalid', $this->codes($pin_invalid));
  }

  public function testItemPublicationFailsForSourceMismatchAndDanglingReferences(): void {
    $database = $this->database();
    $this->seedItem($database);
    $publication = $this->publish($database, $this->snapshot());
    $database->update('dungeoncrawler_content_registry')
      ->fields(['name' => 'Changed lantern'])
      ->condition('content_id', 'lantern')
      ->execute();
    $mismatch = StorylinePublicationCheckProjection::item($publication, 'lantern', ['database' => $database]);
    $this->assertCheckContract($mismatch, 'item', 'lantern', 'fail');
    $this->assertSame('pub_item_source_mismatch', $mismatch['check']['finding_code']);
    $this->assertSame('name', $mismatch['violations'][0]['evidence']['field']);

    $dangling_db = $this->database();
    $this->seedItem($dangling_db);
    $snapshot = $this->snapshot();
    $snapshot['chapters'][0]['scenes'][0]['asset_references'][0]['link_data'] = [
      'quest_id' => 'missing-quest',
      'actor_id' => 'missing-actor',
      'prerequisite_ids' => ['missing-item'],
    ];
    $dangling = StorylinePublicationCheckProjection::item($this->publish($dangling_db, $snapshot), 'lantern', ['database' => $dangling_db]);
    $codes = $this->codes($dangling);
    $this->assertSame('pub_item_reference_missing', $dangling['check']['finding_code']);
    $this->assertCount(3, $codes);
    foreach ($codes as $code) {
      $this->assertSame('pub_item_reference_missing', $code);
    }
  }

  public function testActorPublicationPassesWhenIntact(): void {
    $database = $this->database();
    $this->seedActor($database);
    $publication = $this->publish($database, $this->snapshot());

    $result = StorylinePublicationCheckProjection::actor($publication, 'guide', ['database' => $database]);
    $this->assertCheckContract($result, 'actor', 'guide', 'pass');
    $this->assertSame('Published actor is intact in the verified snapshot.', $result['check']['detail']);
    $this->assertSame('guide', $result['check']['evidence']['actor_id']);
  }

  public function testActorPublicationFailsForBrokenSheetProvenanceAndPin(): void {
    $database = $this->database();
    $this->seedActor($database);
    $publication = $this->publish($database, $this->snapshot());

    $database->update('dc_campaign_characters')
      ->fields(['character_data' => '{"name":"Guide"}'])
      ->condition('instance_id', 'guide')
      ->execute();
    $missing_version = StorylinePublicationCheckProjection::actor($publication, 'guide', ['database' => $database]);
    $this->assertCheckContract($missing_version, 'actor', 'guide', 'fail');
    $this->assertSame('pub_actor_sheet_provenance_invalid', $missing_version['check']['finding_code']);

    $database->update('dc_campaign_characters')
      ->fields(['character_data' => '{"canonical_actor_version":"1.0.0"}'])
      ->condition('instance_id', 'guide')
      ->execute();
    $database->update('dc_canonical_actor_publications')
      ->fields(['source_data' => json_encode(['character_data' => json_encode(['canonical_actor_version' => '2.0.0'])], JSON_THROW_ON_ERROR)])
      ->condition('actor_id', 'guide')
      ->execute();
    $mismatch = StorylinePublicationCheckProjection::actor($publication, 'guide', ['database' => $database]);
    $this->assertSame('pub_actor_sheet_provenance_invalid', $mismatch['check']['finding_code']);

    $database->delete('dc_canonical_actor_publications')->execute();
    $pin_invalid = StorylinePublicationCheckProjection::actor($publication, 'guide', ['database' => $database]);
    $this->assertContains('pub_actor_pin_invalid', $this->codes($pin_invalid));

    $snapshot = $this->snapshot();
    $snapshot['metadata']['actor_source_captures'] = [];
    $pin_missing = StorylinePublicationCheckProjection::actor(['status' => 'loaded', 'snapshot' => $snapshot, 'template_id' => 'story'], 'guide', ['database' => $database]);
    $this->assertContains('pub_actor_pin_missing', $this->codes($pin_missing));
  }

  public function testActorPublicationFailsForMissingPlacementAndDefinition(): void {
    $database = $this->database();
    $this->seedActor($database);
    $snapshot = $this->snapshot();
    $snapshot['contacts'][0]['relationship_state']['chapter_id'] = 'missing-chapter';
    $snapshot['contacts'][0]['relationship_state']['scene_id'] = 'missing-scene';
    $snapshot['contacts'][0]['relationship_state']['location_id'] = 'missing-location';
    $snapshot['contacts'][0]['relationship_state']['runtime_materialization'] = [
      'canonical_actor_id' => 'other-actor',
      'canonical_location_id' => 'missing-runtime-location',
    ];
    $snapshot['chapters'][0]['scenes'][0]['asset_references'][1]['chapter_id'] = 'missing-reference-chapter';
    $snapshot['chapters'][0]['scenes'][0]['asset_references'][1]['link_data'] = ['location_id' => 'missing-link-location'];
    $publication = $this->publish($database, $snapshot);

    $placement = StorylinePublicationCheckProjection::actor($publication, 'guide', ['database' => $database]);
    $this->assertCheckContract($placement, 'actor', 'guide', 'fail');
    $this->assertSame('pub_actor_placement_missing', $placement['check']['finding_code']);
    $this->assertCount(7, $placement['violations']);

    $database->delete('dc_campaign_characters')->execute();
    $database->delete('dc_canonical_actor_publications')->execute();
    $missing = StorylinePublicationCheckProjection::actor($publication, 'guide', ['database' => $database]);
    $this->assertContains('pub_actor_missing_definition', $this->codes($missing));

    $snapshot = $this->snapshot();
    $snapshot['contacts'] = [];
    $snapshot['chapters'][0]['scenes'][0]['asset_references'][1]['asset_id'] = 'other-actor';
    $missing_definition = StorylinePublicationCheckProjection::actor(['status' => 'loaded', 'snapshot' => $snapshot, 'template_id' => 'story'], 'guide', []);
    $this->assertSame('pub_actor_missing_definition', $missing_definition['check']['finding_code']);
  }

  public function testInstitutionPublicationPassesWhenIntact(): void {
    $database = $this->database();
    $this->seedActor($database);
    $publication = $this->publish($database, $this->snapshot());

    $result = StorylinePublicationCheckProjection::institution($publication, 'institution_state_dawn-watch', ['database' => $database]);
    $this->assertCheckContract($result, 'institution', 'institution_state_dawn-watch', 'pass');
    $this->assertSame('Published institution is intact in the verified snapshot.', $result['check']['detail']);
    $this->assertSame('institution_state_dawn-watch', $result['check']['evidence']['institution_id']);
  }

  public function testInstitutionPublicationWarnsForMissingSeatLeaderMemberAndReferences(): void {
    $database = $this->database();
    $this->seedActor($database);
    $snapshot = $this->snapshot();
    $snapshot['metadata']['storyline_builder']['institutions'][0] = [
      'institution_id' => 'institution_state_dawn-watch',
      'domain' => 'state',
      'name' => 'Dawn Watch',
      'leader_actor_id' => 'missing-leader',
      'seat_id' => 'missing-seat',
      'parent_institution_id' => 'missing-parent',
      'stances' => [['toward_institution_id' => 'missing-target'], 'broken-stance'],
    ];
    $publication = $this->publish($database, $snapshot);

    $result = StorylinePublicationCheckProjection::institution($publication, 'institution_state_dawn-watch', ['database' => $database]);
    $this->assertCheckContract($result, 'institution', 'institution_state_dawn-watch', 'warn');
    $codes = $this->codes($result);
    $this->assertContains('pub_institution_leader_missing', $codes);
    $this->assertContains('pub_institution_seat_missing', $codes);
    $this->assertContains('pub_institution_reference_missing', $codes);
    $this->assertContains('pub_institution_stance_missing', $codes);

    $snapshot['metadata']['storyline_builder']['institutions'][0]['leader_actor_id'] = 'guide';
    $snapshot['metadata']['storyline_builder']['institutions'][0]['member_actor_ids'] = [];
    $snapshot['metadata']['storyline_builder']['institutions'][0]['stances'] = [];
    $snapshot['metadata']['storyline_builder']['institutions'][0]['parent_institution_id'] = '';
    $snapshot['metadata']['storyline_builder']['institutions'][0]['seat_id'] = 'seat-1';
    $snapshot['contacts'] = [];
    $member = StorylinePublicationCheckProjection::institution(['status' => 'loaded', 'snapshot' => $snapshot, 'template_id' => 'story'], 'institution_state_dawn-watch', ['database' => $database]);
    $this->assertContains('pub_institution_member_missing', $this->codes($member));

    $missing = StorylinePublicationCheckProjection::institution($publication, 'institution_unknown', ['database' => $database]);
    $this->assertCheckContract($missing, 'institution', 'institution_unknown', 'warn');
    $this->assertSame('pub_institution_missing', $missing['check']['finding_code']);
  }

  public function testInstitutionPublicationWarnsForNonDeterministicIdentity(): void {
    $database = $this->database();
    $this->seedActor($database);
    $snapshot = $this->snapshot();
    $row = $snapshot['metadata']['storyline_builder']['institutions'][0];
    $row['institution_id'] = 'legacy-id';
    $snapshot['metadata']['storyline_builder']['institutions'] = [$row];
    $publication = $this->publish($database, $snapshot);

    $result = StorylinePublicationCheckProjection::institution($publication, 'institution_state_dawn-watch', ['database' => $database]);
    $this->assertCheckContract($result, 'institution', 'institution_state_dawn-watch', 'warn');
    $this->assertSame('pub_institution_identity_invalid', $result['check']['finding_code']);

    $snapshot['metadata']['storyline_builder']['institutions'] = [
      ['institution_id' => 'institution_state_dawn-watch', 'domain' => 'state', 'name' => 'Dawn Watch', 'leader_actor_id' => 'guide', 'member_actor_ids' => ['guide'], 'seat_id' => 'seat-1'],
      ['institution_id' => 'institution_state_dawn-watch', 'domain' => 'state', 'name' => 'Dawn Watch', 'leader_actor_id' => 'guide', 'member_actor_ids' => ['guide'], 'seat_id' => 'seat-1'],
    ];
    $duplicate = StorylinePublicationCheckProjection::institution(['status' => 'loaded', 'snapshot' => $snapshot, 'template_id' => 'story'], 'institution_state_dawn-watch', ['database' => $database]);
    $this->assertSame('pub_institution_identity_invalid', $duplicate['check']['finding_code']);

    $snapshot['metadata']['storyline_builder']['institutions'] = [
      ['institution_id' => 'institution_x', 'domain' => '', 'name' => 'X'],
    ];
    $invalid = StorylinePublicationCheckProjection::institution(['status' => 'loaded', 'snapshot' => $snapshot, 'template_id' => 'story'], 'institution_x', ['database' => $database]);
    $this->assertSame('pub_institution_identity_invalid', $invalid['check']['finding_code']);
  }

  public function testTaskPublicationPassesWhenIntact(): void {
    $database = $this->database();
    $this->seedItem($database);
    $quest_id = StorylineQuestRecordBuilder::scopedQuestId('story', 'task-1');
    $this->seedQuest($database, $quest_id);
    $publication = $this->publish($database, $this->snapshot());

    $task = ['task_id' => 'task-1', 'objective_ids' => ['obj-1']];
    $result = StorylinePublicationCheckProjection::task($publication, 'task-1', ['database' => $database, 'task' => $task]);
    $this->assertCheckContract($result, 'task', 'task-1', 'pass');
    $this->assertSame('Published task is intact in the verified snapshot.', $result['check']['detail']);
    $this->assertSame('task-1', $result['check']['evidence']['task_id']);
  }

  public function testTaskPublicationFailsForMissingTaskAndBrokenBindings(): void {
    $database = $this->database();
    $this->seedQuest($database, StorylineQuestRecordBuilder::scopedQuestId('story', 'task-1'));
    $snapshot = $this->snapshot();
    $snapshot['questline']['quest_nodes'][0]['chapter_id'] = 'missing-chapter';
    $snapshot['questline']['quest_nodes'][0]['scene_id'] = 'missing-scene';
    $publication = $this->publish($database, $snapshot);

    $binding = StorylinePublicationCheckProjection::task($publication, 'task-1', ['database' => $database, 'task' => ['task_id' => 'task-1']]);
    $this->assertCheckContract($binding, 'task', 'task-1', 'fail');
    $this->assertSame('pub_task_binding_missing', $binding['check']['finding_code']);
    $this->assertCount(2, $binding['violations']);

    $missing = StorylinePublicationCheckProjection::task($publication, 'missing-task', []);
    $this->assertCheckContract($missing, 'task', 'missing-task', 'fail');
    $this->assertSame('pub_task_missing', $missing['check']['finding_code']);

    $snapshot = $this->snapshot();
    $snapshot['questline']['quest_nodes'][0]['chapter_id'] = '';
    $snapshot['questline']['quest_nodes'][0]['scene_id'] = '';
    $empty = StorylinePublicationCheckProjection::task(['status' => 'loaded', 'snapshot' => $snapshot, 'template_id' => 'story'], 'task-1', []);
    $this->assertCheckContract($empty, 'task', 'task-1', 'fail');
    $this->assertContains('pub_task_binding_missing', $this->codes($empty));
  }

  public function testTaskPublicationFailsForQuestPinAndTargetDefects(): void {
    $database = $this->database();
    $quest_id = StorylineQuestRecordBuilder::scopedQuestId('story', 'task-1');
    $this->seedItem($database);
    $publication = $this->publish($database, $this->snapshot());

    $pin_invalid = StorylinePublicationCheckProjection::task($publication, 'task-1', ['database' => $database]);
    $this->assertCheckContract($pin_invalid, 'task', 'task-1', 'fail');
    $this->assertContains('pub_task_pin_invalid', $this->codes($pin_invalid));

    $this->seedQuest($database, $quest_id);
    $database->insert('dungeoncrawler_content_definition_quarantine')->fields([
      'family' => 'quest', 'definition_id' => $quest_id,
    ])->execute();
    $quarantined = StorylinePublicationCheckProjection::task($publication, 'task-1', ['database' => $database]);
    $this->assertContains('pub_task_pin_quarantined', $this->codes($quarantined));
    $database->delete('dungeoncrawler_content_definition_quarantine')->execute();

    $database->insert('dungeoncrawler_content_definition_lifecycle')->fields([
      'family' => 'quest', 'definition_id' => $quest_id, 'status' => 'retired',
    ])->execute();
    $retired = StorylinePublicationCheckProjection::task($publication, 'task-1', ['database' => $database]);
    $this->assertContains('pub_task_pin_retired', $this->codes($retired));
    $database->delete('dungeoncrawler_content_definition_lifecycle')->execute();

    $snapshot = $this->snapshot();
    $snapshot['questline']['quest_nodes'][0]['unlocks_to'] = ['missing-quest'];
    $snapshot['questline']['quest_nodes'][0]['choices'] = [
      ['target_quest_id' => 'missing-choice-quest'],
      ['target_scene_id' => 'missing-choice-scene'],
      ['trigger' => ['type' => 'objective_result', 'source_id' => 'missing-source-objective']],
    ];
    $targets = StorylinePublicationCheckProjection::task(['status' => 'loaded', 'snapshot' => $snapshot, 'template_id' => 'story'], 'task-1', ['database' => $database]);
    $this->assertSame('pub_task_target_missing', $targets['check']['finding_code']);
    $this->assertCount(4, $targets['violations']);

    $task = [
      'task_id' => 'task-1',
      'objective_ids' => ['obj-1', 'missing-objective'],
      'target_type' => 'actor',
      'target_id' => 'missing-actor',
      'quest_metadata' => [
        'prerequisites' => ['items' => [['item_id' => 'missing-item']]],
        'story_impact' => [['actor_id' => 'missing-impact-actor']],
      ],
    ];
    $canonical = StorylinePublicationCheckProjection::task($publication, 'task-1', ['database' => $database, 'task' => $task]);
    $codes = $this->codes($canonical);
    $this->assertContains('pub_task_target_missing', $codes);
    $this->assertGreaterThanOrEqual(3, count(array_filter($codes, static fn(string $code): bool => $code === 'pub_task_target_missing')));
  }

  public function testTaskPublicationFailsForPinnedCanonicalTargets(): void {
    $database = $this->database();
    $quest_id = StorylineQuestRecordBuilder::scopedQuestId('story', 'task-1');
    $this->seedQuest($database, $quest_id);
    $this->seedItem($database);
    $this->seedActor($database);
    $publication = $this->publish($database, $this->snapshot());
    $database->insert('dungeoncrawler_content_definition_quarantine')->fields([
      'family' => 'item', 'definition_id' => 'lantern',
    ])->execute();
    $database->insert('dungeoncrawler_content_definition_lifecycle')->fields([
      'family' => 'actor', 'definition_id' => 'guide', 'status' => 'retired',
    ])->execute();

    $task = [
      'task_id' => 'task-1',
      'quest_metadata' => [
        'rewards' => ['items' => [['item_id' => 'lantern']]],
        'story_impact' => [['actor_id' => 'guide']],
      ],
    ];
    $result = StorylinePublicationCheckProjection::task($publication, 'task-1', ['database' => $database, 'task' => $task]);
    $this->assertCheckContract($result, 'task', 'task-1', 'fail');
    $codes = $this->codes($result);
    $this->assertContains('pub_task_target_quarantined', $codes);
    $this->assertContains('pub_task_target_retired', $codes);
  }

  public function testObjectivePublicationPassesWhenIntactAndFailsWhenBroken(): void {
    $database = $this->database();
    $this->seedItem($database);
    $this->seedActor($database);
    $publication = $this->publish($database, $this->snapshot());

    $result = StorylinePublicationCheckProjection::objective($publication, 'obj-1', ['database' => $database]);
    $this->assertCheckContract($result, 'objective', 'obj-1', 'pass');
    $this->assertSame('Published objective is intact in the verified snapshot.', $result['check']['detail']);
    $this->assertSame('obj-1', $result['check']['evidence']['objective_id']);

    $missing = StorylinePublicationCheckProjection::objective($publication, 'missing-obj', ['database' => $database]);
    $this->assertCheckContract($missing, 'objective', 'missing-obj', 'fail');
    $this->assertSame('pub_objective_missing', $missing['check']['finding_code']);

    $snapshot = $this->snapshot();
    $snapshot['metadata']['storyline_builder']['objectives'][0]['task_id'] = 'unknown-task';
    $snapshot['metadata']['storyline_builder']['objectives'][0]['scene_id'] = 'missing-scene';
    $unbound = StorylinePublicationCheckProjection::objective(['status' => 'loaded', 'snapshot' => $snapshot, 'template_id' => 'story'], 'obj-1', ['database' => $database]);
    $this->assertSame('pub_objective_target_missing', $unbound['check']['finding_code']);
    $this->assertCount(2, $unbound['violations']);

    $snapshot = $this->snapshot();
    $snapshot['metadata']['storyline_builder']['objectives'][0]['item_id'] = 'missing-item';
    $target_missing = StorylinePublicationCheckProjection::objective(['status' => 'loaded', 'snapshot' => $snapshot, 'template_id' => 'story'], 'obj-1', ['database' => $database]);
    $this->assertContains('pub_objective_target_missing', $this->codes($target_missing));
  }

  public function testObjectivePublicationFailsForPinnedTargetStateAndSupportsTriggerFallback(): void {
    $database = $this->database();
    $this->seedItem($database);
    $this->seedActor($database);
    $this->seedQuest($database, StorylineQuestRecordBuilder::scopedQuestId('story', 'task-1'));
    $publication = $this->publish($database, $this->snapshot());
    $database->insert('dungeoncrawler_content_definition_quarantine')->fields([
      'family' => 'item', 'definition_id' => 'lantern',
    ])->execute();
    $database->insert('dungeoncrawler_content_definition_lifecycle')->fields([
      'family' => 'item', 'definition_id' => 'lantern', 'status' => 'retired',
    ])->execute();

    $target_state = StorylinePublicationCheckProjection::objective($publication, 'obj-1', ['database' => $database]);
    $this->assertCheckContract($target_state, 'objective', 'obj-1', 'fail');
    $codes = $this->codes($target_state);
    $this->assertContains('pub_objective_target_quarantined', $codes);
    $this->assertContains('pub_objective_target_retired', $codes);

    $snapshot = $this->snapshot();
    $snapshot['metadata']['storyline_builder']['objectives'] = [];
    $snapshot['questline']['quest_nodes'][0]['choices'] = [[
      'trigger' => ['type' => 'objective_result', 'source_id' => 'obj-trigger'],
    ]];
    $fallback = StorylinePublicationCheckProjection::objective(
      ['status' => 'loaded', 'snapshot' => $snapshot, 'template_id' => 'story'],
      'obj-trigger',
      ['objective' => ['objective_id' => 'obj-trigger', 'task_id' => 'task-1']],
    );
    $this->assertCheckContract($fallback, 'objective', 'obj-trigger', 'pass');
  }

  public function testEvaluateRejectsUnknownTypeOrEmptyIdentity(): void {
    foreach ([['unknown', 'obj-1'], ['item', ''], ['', 'obj-1']] as [$type, $id]) {
      try {
        StorylinePublicationCheckProjection::evaluate($type, $id, ['status' => 'unpublished']);
        $this->fail('Invalid subject must be rejected.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame('publication_check_subject_invalid', $exception->getMessage());
      }
    }
  }

}
