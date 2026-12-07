<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use PHPUnit\Framework\TestCase;

/**
 * Tests canonical room projection into runtime room payloads.
 *
 * @group dungeoncrawler_content
 */
final class CanonicalRoomProjectionServiceTest extends TestCase {

  public function testNonDistrictPlaceableUsesCampaignDefinition(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 7,
      'content_type' => 'obstacle',
      'content_id' => 'campaign-door',
      'name' => 'Campaign Door',
      'schema_data' => '{"category":"wall","movable":false,"movement":{"blocks_movement":true,"passable":false}}',
    ])->execute();
    $placement = [
      'instance_id' => 'door-1',
      'definition_ref' => ['family' => 'obstacle', 'definition_id' => 'campaign-door'],
      'anchor_hex' => ['q' => 0, 'r' => 0],
      'footprint' => [['q' => 0, 'r' => 0]],
      'facing' => 0,
    ];
    $runtime = (new CanonicalRoomProjectionService($db))->buildRuntimeRoom(
      $this->resolvedRoom([$placement]),
      ['runtime_room_id' => 'runtime-room', 'campaign_id' => 7]
    );
    $obstacle = $runtime['_contents_data']['obstacles'][0];
    $this->assertSame('wall', $obstacle['campaign_definition']['category']);
    $this->assertArrayNotHasKey('definition_snapshot', $obstacle);
  }

  public function testBuildRuntimeRoomCarriesCampaignSourceMetadata(): void {
    $projection = new CanonicalRoomProjectionService();

    $room = $projection->buildRuntimeRoom([
      'room_id' => 'canonical-room-a',
      'room_version_id' => 'version-a',
      'version' => '1.2.3',
      'row' => ['room_id' => 'canonical-room-a', 'version_id' => 'version-a', 'version' => '1.2.3'],
      'selection' => ['score' => 42, 'matched_tags' => ['sewer']],
      'room_payload' => [
        'room_id' => 'canonical-room-a',
        'name' => 'Cistern Hall',
        'description' => 'A wet vaulted room.',
        'room_type' => 'chamber',
        'size_category' => 'medium',
        'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'h3_index_res14' => '8f28308280f18a4']],
        'terrain' => ['type' => 'stone_floor'],
        'lighting' => ['level' => 'dim_light'],
        'entry_ports' => [['port_id' => 'entry-1', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 3, 'label' => 'Entry', 'arrival_facing' => 0, 'is_default' => TRUE]],
        'exit_ports' => [['port_id' => 'exit-1', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'label' => 'Exit', 'kind' => 'door', 'direction' => 'bidirectional', 'default_state' => 'closed']],
        'placements' => [],
        'metadata' => ['tags' => ['sewer']],
      ],
    ], ['runtime_room_id' => 'runtime-room-a']);

    $this->assertSame('runtime-room-a', $room['room_id']);
    $this->assertSame('canonical-room-a', $room['source_room_id']);
    $this->assertSame('version-a', $room['source_room_version_id']);
    $this->assertSame('version-a', $room['metadata']['campaign_source']['room_version_id']);
    $this->assertSame('published_room', $room['metadata']['campaign_source']['kind']);
    $this->assertSame('runtime_canonical_content_resolver', $room['metadata']['campaign_source']['source']);
    $this->assertSame(['sewer'], $room['metadata']['campaign_source']['selection']['matched_tags']);
    $this->assertArrayHasKey('_layout_data', $room);
    $this->assertSame('version-a', $room['_layout_data']['metadata']['campaign_source']['room_version_id']);
  }

  public function testCreatureActorPlacementsFillTheCreaturesBucket(): void {
    $projection = new CanonicalRoomProjectionService();

    $contents = $projection->buildRuntimeRoom($this->resolvedRoom([
      $this->actorPlacement('instance-beast', 'sump-beast', 'creature'),
      $this->actorPlacement('instance-warden', 'cistern-warden', 'npc'),
    ]))['_contents_data'];

    $this->assertSame(['sump-beast'], array_column($contents['creatures'], 'content_id'));
    $this->assertSame(['cistern-warden'], array_column($contents['npcs'], 'content_id'));
    $this->assertCount(2, $contents['entities']);
  }

  public function testActorQuestDefaultsMatchProjectedRoomContents(): void {
    $projection = new CanonicalRoomProjectionService();
    $contents = $projection->buildRuntimeRoom($this->resolvedRoom([
      $this->actorPlacement('keeper', 'tavern_keeper', 'npc'),
    ]))['_contents_data'];
    $this->assertSame(
      CanonicalRoomProjectionService::describeActorQuestDefaults('tavern_keeper'),
      $contents['npcs'][0]['quests'],
    );
    $this->assertContains('gather_wine', array_column($contents['npcs'][0]['quests'], 'quest_id'));
  }

  /**
   * Room publications project their captured defaults, not current code.
   */
  public function testActorQuestSnapshotControlsProjectionIncludingEmptyDefaults(): void {
    $keeper = $this->actorPlacement('keeper', 'tavern_keeper', 'npc');
    $keeper['actor_quest_defaults_snapshot'] = [
      'schema_version' => 'actor-quest-defaults-v1',
      'actor_id' => 'tavern_keeper',
      'quests' => [['quest_id' => 'old-quest', 'title' => 'Old', 'description' => 'Captured']],
    ];
    $projection = new CanonicalRoomProjectionService();
    $contents = $projection->buildRuntimeRoom($this->resolvedRoom([$keeper]))['_contents_data'];
    $this->assertSame(['old-quest'], array_column($contents['npcs'][0]['quests'], 'quest_id'));

    $keeper['actor_quest_defaults_snapshot']['quests'] = [];
    $contents = $projection->buildRuntimeRoom($this->resolvedRoom([$keeper]))['_contents_data'];
    $this->assertSame([], $contents['npcs'][0]['quests']);
    $this->assertSame($keeper['actor_quest_defaults_snapshot'], $contents['npcs'][0]['actor_quest_defaults_snapshot']);
  }

  /**
   * Malformed actor defaults cannot silently fall back to current code.
   */
  public function testActorQuestSnapshotRejectsWrongActor(): void {
    $keeper = $this->actorPlacement('keeper', 'tavern_keeper', 'npc');
    $keeper['actor_quest_defaults_snapshot'] = [
      'schema_version' => 'actor-quest-defaults-v1',
      'actor_id' => 'other',
      'quests' => [],
    ];
    $this->expectExceptionMessage('room_actor_quest_defaults_snapshot_invalid:tavern_keeper');
    (new CanonicalRoomProjectionService())->buildRuntimeRoom($this->resolvedRoom([$keeper]));
  }

  /**
   * Duplicate quest identities in a captured list are invalid.
   */
  public function testActorQuestSnapshotRejectsDuplicateQuestIds(): void {
    $snapshot = CanonicalRoomProjectionService::snapshotActorQuestDefaults('tavern_keeper');
    $snapshot['quests'][] = $snapshot['quests'][0];
    $this->expectExceptionMessage('room_actor_quest_defaults_snapshot_invalid:tavern_keeper');
    CanonicalRoomProjectionService::requireActorQuestDefaultsSnapshot('tavern_keeper', $snapshot);
  }

  /**
   * Captured defaults satisfy the room placement schema.
   */
  public function testActorQuestSnapshotConformsToPlacementSchema(): void {
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/config/schemas/room_placement_instance.schema.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $validator = new DefinitionSchemaValidator();
    $snapshot_schema = $schema['properties']['actor_quest_defaults_snapshot'] + ['$defs' => $schema['$defs']];
    $this->assertSame([], $validator->validate(
      $snapshot_schema,
      CanonicalRoomProjectionService::snapshotActorQuestDefaults('tavern_keeper'),
    ));
    $this->assertSame([], $validator->validate(
      $snapshot_schema,
      CanonicalRoomProjectionService::snapshotActorQuestDefaults('ordinary-actor'),
    ));
    $this->assertSame([], $validator->validate(
      $snapshot_schema,
      CanonicalRoomProjectionService::snapshotActorQuestDefaults('npc_tavern_keeper'),
    ));
  }

  public function testActorPlacementWithoutADefinitionIsNotProjected(): void {
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('published_room_definition_snapshot_unavailable');
    (new CanonicalRoomProjectionService())->buildRuntimeRoom($this->resolvedRoom([$this->actorPlacement('instance-ghost', 'ghost')]));
  }

  public function testRetiredCreatureFamilyPlacementIsNotProjected(): void {
    $placement = $this->actorPlacement('instance-old', 'sump-beast');
    $placement['definition_ref']['family'] = 'creature';

    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('campaign_source_room_instantiation_invalid');
    (new CanonicalRoomProjectionService())->buildRuntimeRoom($this->resolvedRoom([$placement]));
  }

  private function actorPlacement(string $instance_id, string $definition_id, ?string $class = NULL): array {
    $placement = [
      'instance_id' => $instance_id,
      'definition_ref' => ['family' => 'actor', 'definition_id' => $definition_id, 'version' => '1.0.0'],
      'anchor_hex' => ['q' => 0, 'r' => 0],
      'facing' => 0,
      'elevation_ft' => 0,
    ];
    if ($class === NULL) {
      return $placement;
    }
    $payload = [
      'actor_id' => $definition_id,
      'version' => '1.0.0',
      'actor_type' => $class === 'creature' ? 'creature' : 'npc',
      'display_name' => $definition_id,
      'state_data' => ['class' => $class],
    ];
    $placement['definition_snapshot'] = [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'actor',
      'definition_id' => $definition_id,
      'definition_version' => '1.0.0',
      'payload' => $payload,
      'placeable' => [
        'schema_version' => 'placeable-object-v1',
        'family' => 'actor',
        'definition_id' => $definition_id,
        'definition_version' => '1.0.0',
      ],
      'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
    ];
    return $placement;
  }

  private function resolvedRoom(array $placements): array {
    return [
      'room_id' => 'canonical-room-a',
      'room_version_id' => 'version-a',
      'version' => '1.2.3',
      'row' => ['room_id' => 'canonical-room-a', 'version_id' => 'version-a', 'version' => '1.2.3'],
      'room_payload' => [
        'room_id' => 'canonical-room-a',
        'name' => 'Cistern Hall',
        'description' => 'A wet vaulted room.',
        'room_type' => 'chamber',
        'size_category' => 'medium',
        'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'h3_index_res14' => '8f28308280f18a4']],
        'terrain' => ['type' => 'stone_floor'],
        'lighting' => ['level' => 'dim_light'],
        'entry_ports' => [['port_id' => 'entry-1', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 3, 'label' => 'Entry', 'arrival_facing' => 0, 'is_default' => TRUE]],
        'exit_ports' => [],
        'placements' => $placements,
        'metadata' => ['tags' => ['sewer']],
      ],
    ];
  }

}
