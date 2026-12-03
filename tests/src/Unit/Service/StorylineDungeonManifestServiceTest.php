<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\DungeonConnectorSnapshotStorage;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\dungeoncrawler_content\Service\InstitutionLibraryService;
use Drupal\dungeoncrawler_content\Service\InstitutionMembershipService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\QuestValidatorService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\dungeoncrawler_content\Service\StorylineDungeonManifestService;
use Drupal\dungeoncrawler_content\Service\StorylineObjectManifestService;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class StorylineDungeonManifestServiceTest extends UnitTestCase {

  public function testManifestPinsRoomConnectorsAndEmbeddedDefinitions(): void {
    $snapshot = $this->definitionSnapshot('item', 'key', '1.0.0', 'Old key');
    [$service, $storage] = $this->fixture([$this->placement($snapshot)]);
    $storage->record('site', 'v1', [['dungeon_id' => 'site', 'connection_id' => 'door']]);
    $manifest = $service->describe('site', 'v1');
    $this->assertSame('storyline-dungeon-manifest-v1', $manifest['schema_version']);
    $this->assertSame('room-v1', $manifest['rooms_by_placement']['placement']['version_id']);
    $this->assertSame(str_repeat('b', 64), $manifest['rooms_by_placement']['placement']['payload_hash']);
    $this->assertSame('key', $manifest['placed_definitions']['item'][0]['definition_id']);
    $this->assertSame(
      hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
      $manifest['placed_definitions']['item'][0]['snapshot_hash']
    );
    $this->assertSame(
      hash('sha256', json_encode([['dungeon_id' => 'site', 'connection_id' => 'door']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
      $manifest['connector_rows_hash']
    );
  }

  public function testLegacyConnectorsAreNotInferred(): void {
    [$service] = $this->fixture([]);
    $this->expectExceptionMessage('dungeon_connector_snapshot_missing:site:v1');
    $service->describe('site', 'v1');
  }

  public function testSiteManifestReportsItemQuestAssociationAsHint(): void {
    $snapshot = $this->definitionSnapshot('item', 'key', '1.0.0', 'Key');
    $snapshot['payload']['quest_association'] = ' quest ';
    $snapshot['payload_hash'] = hash('sha256', json_encode($snapshot['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $item = $this->placement($snapshot);
    $item['instance_id'] = 'key-instance';
    [$service, $storage] = $this->fixture([$item]);
    $storage->record('site', 'v1', []);
    $this->assertSame([[
      'room_placement_id' => 'placement', 'item_instance_id' => 'key-instance',
      'item_id' => 'key', 'quest_id' => 'quest',
    ]], $service->describe('site', 'v1')['unresolved_item_quest_associations']);
  }

  public function testSiteManifestReportsRuntimeActorQuestDefaultsAsUnresolved(): void {
    $actor = $this->placement($this->definitionSnapshot('actor', 'tavern_keeper', '1.0.0', 'Keeper'));
    $actor['instance_id'] = 'keeper-instance';
    [$service, $storage] = $this->fixture([$actor]);
    $storage->record('site', 'v1', []);
    $defaults = $service->describe('site', 'v1')['unresolved_implicit_actor_quests'];
    $this->assertSame('placement', $defaults[0]['room_placement_id']);
    $this->assertSame('keeper-instance', $defaults[0]['actor_instance_id']);
    $this->assertSame('tavern_keeper', $defaults[0]['actor_id']);
    $this->assertContains('gather_wine', array_column($defaults[0]['quests'], 'quest_id'));
    $this->assertSame(
      \Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService::describeActorQuestDefaults('tavern_keeper'),
      $defaults[0]['quests'],
    );
  }

  /**
   * Legacy actors with no current defaults still depend on mutable code.
   */
  public function testSiteManifestReportsEmptyLegacyActorDefaultsAsUnresolved(): void {
    $actor = $this->placement($this->definitionSnapshot('actor', 'ordinary-actor', '1.0.0', 'Actor'));
    [$service, $storage] = $this->fixture([$actor]);
    $storage->record('site', 'v1', []);
    $manifest = $service->describe('site', 'v1');
    $this->assertSame('ordinary-actor', $manifest['unresolved_implicit_actor_quests'][0]['actor_id']);
    $this->assertSame([], $manifest['unresolved_implicit_actor_quests'][0]['quests']);
    $this->assertSame([], $manifest['snapshot_actor_quest_defaults']);
  }

  /**
   * A room's captured default list remains distinct from quest record pins.
   */
  public function testSiteManifestUsesCapturedActorQuestDefaults(): void {
    $actor = $this->placement($this->definitionSnapshot('actor', 'tavern_keeper', '1.0.0', 'Keeper'));
    $actor['actor_quest_defaults_snapshot'] = [
      'schema_version' => 'actor-quest-defaults-v1',
      'actor_id' => 'tavern_keeper',
      'quests' => [['quest_id' => 'older-quest', 'title' => 'Old', 'description' => 'Captured']],
    ];
    [$service, $storage] = $this->fixture([$actor]);
    $storage->record('site', 'v1', []);
    $manifest = $service->describe('site', 'v1');
    $this->assertSame([], $manifest['unresolved_implicit_actor_quests']);
    $this->assertSame('older-quest', $manifest['snapshot_actor_quest_defaults'][0]['quests'][0]['quest_id']);
  }

  public function testSiteManifestReportsAliasedStarterDefaults(): void {
    $actor = $this->placement($this->definitionSnapshot('actor', 'npc_tavern_keeper', '1.0.0', 'Keeper'));
    [$service, $storage] = $this->fixture([$actor]);
    $storage->record('site', 'v1', []);
    $legacy = $service->describe('site', 'v1')['unresolved_implicit_actor_quests'][0];
    $this->assertSame([], $legacy['quests']);
    $this->assertContains('gather_wine', array_column($legacy['starter_quests'], 'quest_id'));

    $actor['actor_quest_defaults_snapshot'] = \Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService::snapshotActorQuestDefaults('npc_tavern_keeper');
    [$service, $storage] = $this->fixture([$actor]);
    $storage->record('site', 'v1', []);
    $captured = $service->describe('site', 'v1')['snapshot_actor_quest_defaults'][0];
    $this->assertSame($legacy['starter_quests'], $captured['starter_quests']);
  }

  public function testSiteManifestRejectsActorDefaultsOnNonActor(): void {
    $item = $this->placement($this->definitionSnapshot('item', 'key', '1.0.0', 'Key'));
    $item['actor_quest_defaults_snapshot'] = [];
    [$service, $storage] = $this->fixture([$item]);
    $storage->record('site', 'v1', []);
    $this->expectExceptionMessage('room_actor_quest_defaults_family_invalid:key');
    $service->describe('site', 'v1');
  }

  /**
   * Malformed captured actor defaults cannot be interpreted as legacy data.
   */
  public function testSiteManifestRejectsInvalidActorQuestDefaultsSnapshot(): void {
    $actor = $this->placement($this->definitionSnapshot('actor', 'tavern_keeper', '1.0.0', 'Keeper'));
    $actor['actor_quest_defaults_snapshot'] = NULL;
    [$service, $storage] = $this->fixture([$actor]);
    $storage->record('site', 'v1', []);
    $this->expectExceptionMessage('room_actor_quest_defaults_snapshot_invalid:tavern_keeper');
    $service->describe('site', 'v1');
  }

  public function testMissingOrCorruptDefinitionSnapshotIsRejected(): void {
    $snapshot = $this->definitionSnapshot('item', 'key', '1.0.0', 'Old key');
    $snapshot['payload']['name'] = 'Changed';
    [$service, $storage] = $this->fixture([$this->placement($snapshot)]);
    $storage->record('site', 'v1', []);
    $this->expectExceptionMessage('storyline_dungeon_manifest_definition_invalid:placement:item:key');
    $service->describe('site', 'v1');
  }

  public function testUnpublishedRoomVersionIsRejected(): void {
    [$service, $storage] = $this->fixture([], NULL, 0);
    $storage->record('site', 'v1', []);
    $this->expectExceptionMessage('storyline_dungeon_manifest_room_unpublished:placement');
    $service->describe('site', 'v1');
  }

  public function testConflictingVersionsOfTheSameDefinitionAreRejected(): void {
    [$service, $storage] = $this->fixture([
      $this->placement($this->definitionSnapshot('item', 'key', '1.0.0', 'Old key')),
      $this->placement($this->definitionSnapshot('item', 'key', '1.0.1', 'New key')),
    ]);
    $storage->record('site', 'v1', []);
    $this->expectExceptionMessage('storyline_dungeon_manifest_definition_conflict:item:key');
    $service->describe('site', 'v1');
  }

  public function testSetDeduplicatesPinsAndRejectsDifferentDungeonVersions(): void {
    [$service, $storage] = $this->fixture([]);
    $storage->record('site', 'v1', []);
    $pin = ['dungeon_id' => 'site', 'version_id' => 'v1'];
    $this->assertCount(1, $service->describeSet([$pin, $pin])['dungeons']);
    $this->expectExceptionMessage('storyline_dungeon_manifest_version_conflict:site');
    $service->describeSet([$pin, ['dungeon_id' => 'site', 'version_id' => 'v2']]);
  }

  public function testSetRejectsSharedRoomsWithDifferentVersions(): void {
    [$service, $storage] = $this->fixture([], ['entities' => [], 'room_version_id' => 'room-v2']);
    $storage->record('site', 'v1', []);
    $storage->record('other', 'v2', []);
    $this->expectExceptionMessage('storyline_dungeon_manifest_room_conflict:room');
    $service->describeSet([['dungeon_id' => 'site', 'version_id' => 'v1'], ['dungeon_id' => 'other', 'version_id' => 'v2']]);
  }

  public function testSetRejectsSharedDefinitionsWithDifferentSnapshots(): void {
    [$service, $storage] = $this->fixture(
      [$this->placement($this->definitionSnapshot('item', 'key', '1.0.0', 'Old key'))],
      ['entities' => [$this->placement($this->definitionSnapshot('item', 'key', '1.0.0', 'Changed key'))], 'room_id' => 'other-room']
    );
    $storage->record('site', 'v1', []);
    $storage->record('other', 'v2', []);
    $this->expectExceptionMessage('storyline_dungeon_manifest_definition_conflict:item:key');
    $service->describeSet([['dungeon_id' => 'site', 'version_id' => 'v1'], ['dungeon_id' => 'other', 'version_id' => 'v2']]);
  }

  public function testDirectDefinitionsMustMatchPinnedRoomContents(): void {
    $snapshot = $this->definitionSnapshot('item', 'key', '1.0.0', 'Old key');
    [$service, $storage] = $this->fixture([$this->placement($snapshot)]);
    $storage->record('site', 'v1', []);
    $manifest = $service->describeSet([['dungeon_id' => 'site', 'version_id' => 'v1']]);
    $service->assertDirectDefinitionCompatibility($manifest, [$snapshot]);
    $changed = $this->definitionSnapshot('item', 'key', '1.0.0', 'Changed key');
    $this->expectExceptionMessage('storyline_direct_definition_site_conflict:item:key');
    $service->assertDirectDefinitionCompatibility($manifest, [$changed]);
  }

  public function testDirectDefinitionComparisonRejectsInvalidSnapshot(): void {
    [$service, $storage] = $this->fixture([]);
    $storage->record('site', 'v1', []);
    $manifest = $service->describeSet([['dungeon_id' => 'site', 'version_id' => 'v1']]);
    $snapshot = $this->definitionSnapshot('item', 'key', '1.0.0', 'Key');
    $snapshot['payload']['name'] = 'Tampered';
    $this->expectExceptionMessage('storyline_direct_definition_snapshot_invalid:item:key');
    $service->assertDirectDefinitionCompatibility($manifest, [$snapshot]);
  }

  public function testDirectDefinitionComparisonDetectsNumericTypeConflicts(): void {
    [$service, $storage] = $this->fixture([]);
    $storage->record('site', 'v1', []);
    $manifest = $service->describeSet([['dungeon_id' => 'site', 'version_id' => 'v1']]);
    $first = $this->definitionSnapshot('item', 'key', '1.0.0', 'Key');
    $first['placeable']['multiplier'] = 1.0;
    $second = $first;
    $second['placeable']['multiplier'] = 1;
    $this->expectExceptionMessage('storyline_direct_definition_conflict:item:key');
    $service->assertDirectDefinitionCompatibility($manifest, [$first, $second]);
  }

  public function testCandidateCombinesExactSourcesWithoutClaimingCompleteness(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture();
    $result = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $this->assertSame('storyline-object-candidate-v1', $result['schema_version']);
    $this->assertFalse($result['complete']);
    $this->assertSame('room-v1', $result['site_manifests']['dungeons'][0]['rooms_by_placement']['placement']['version_id']);
    $this->assertSame('key', $result['items']['key']['definition_id']);
    $this->assertSame('quest-v1', $result['quests']['quest']['snapshot']['version']);
    $this->assertSame([
      ['kind' => 'item', 'path' => 'rewards_schema.items[0]', 'value' => 'key'],
    ], $result['unresolved_quest_references']['quest']);
    $this->assertSame(['custom' => ['custom-id' => TRUE]], $result['other_direct_references']);
    $this->assertSame(hash('sha256', '{"template_id":"story"}'), $result['template_hash']);
    $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $result['candidate_content_hash']);
  }

  public function testCandidateHashBindsTemplateAndObjectContents(): void {
    [$first, $site_pin, $quest_pin] = $this->candidateFixture();
    [$second] = $this->candidateFixture('room', 'Key', TRUE);
    $definition = ['template_id' => 'story'];
    $first_candidate = $first->describeCandidate($definition, [$site_pin], [$quest_pin]);
    $second_candidate = $second->describeCandidate($definition, [$site_pin], [$quest_pin]);
    $this->assertSame($first_candidate['candidate_content_hash'], $first->describeCandidate($definition, [$site_pin], [$quest_pin])['candidate_content_hash']);
    $this->assertSame($first_candidate['template_hash'], $second_candidate['template_hash']);
    $this->assertNotSame($first_candidate['candidate_content_hash'], $second_candidate['candidate_content_hash']);
  }

  public function testCandidateHashDistinguishesIntegerAndFloatInTemplate(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture();
    $integer = $service->describeCandidate(['template_id' => 'story', 'metadata' => ['ratio' => 1]], [$site_pin], [$quest_pin]);
    $float = $service->describeCandidate(['template_id' => 'story', 'metadata' => ['ratio' => 1.0]], [$site_pin], [$quest_pin]);
    $this->assertSame($integer['template_hash'], $float['template_hash']);
    $this->assertNotSame($integer['template_content_hash'], $float['template_content_hash']);
    $this->assertNotSame($integer['candidate_content_hash'], $float['candidate_content_hash']);
  }

  public function testCandidateRequiresEveryDirectSiteAndQuestPin(): void {
    [$service, $site_pin] = $this->candidateFixture();
    $this->expectExceptionMessage('storyline_object_manifest_pins_incomplete:quest');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin], []);
  }

  public function testCandidateCapturesOnlyExplicitFrozenSiteQuestSources(): void {
    $actor = $this->placement($this->definitionSnapshot('actor', 'keeper', '1.0.0', 'Keeper'));
    $actor['instance_id'] = 'keeper-instance';
    $actor['actor_quest_defaults_snapshot'] = [
      'schema_version' => 'actor-quest-defaults-v1',
      'actor_id' => 'keeper',
      'quests' => [['quest_id' => 'room-quest', 'title' => 'Task', 'description' => 'A task']],
    ];
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(site_actor: $actor);
    $without = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $this->assertArrayNotHasKey('room-quest', $without['quests']);
    $this->assertSame('keeper-instance', $without['unresolved_site_actor_quest_references']['room-quest'][0]['actor_instance_id']);
    $with = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [
      $quest_pin, ['quest_id' => 'room-quest', 'version' => '1.0.0'],
    ]);
    $this->assertSame('1.0.0', $with['quests']['room-quest']['snapshot']['version']);
    $this->assertNotSame($without['candidate_content_hash'], $with['candidate_content_hash']);
    $this->assertFalse($with['complete']);
  }

  public function testCandidateRejectsUnreferencedExtraQuestPin(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture();
    $this->expectExceptionMessage('storyline_object_manifest_pins_incomplete:quest');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin], [
      $quest_pin, ['quest_id' => 'unrelated', 'version' => '1.0.0'],
    ]);
  }

  public function testCandidateAcceptsExplicitStarterAliasQuestPin(): void {
    $actor = $this->placement($this->definitionSnapshot('actor', 'npc_tavern_keeper', '1.0.0', 'Keeper'));
    $actor['actor_quest_defaults_snapshot'] = \Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService::snapshotActorQuestDefaults('npc_tavern_keeper');
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(site_actor: $actor);
    $candidate = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [
      $quest_pin, ['quest_id' => 'gather_wine', 'version' => '1.0.0'],
    ]);
    $this->assertSame('starter_quests', $candidate['unresolved_site_actor_quest_references']['gather_wine'][0]['list']);
    $this->assertSame('gather_wine', $candidate['quests']['gather_wine']['snapshot']['template_id']);
  }

  public function testCandidateDoesNotInferQuestPinFromLegacyActorDefaults(): void {
    $actor = $this->placement($this->definitionSnapshot('actor', 'tavern_keeper', '1.0.0', 'Keeper'));
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(site_actor: $actor);
    $this->expectExceptionMessage('storyline_object_manifest_pins_incomplete:quest');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin], [
      $quest_pin, ['quest_id' => 'gather_wine', 'version' => '1.0.0'],
    ]);
  }

  public function testCandidateRejectsRoomMissingFromPinnedSite(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture('other-room');
    $this->expectExceptionMessage('storyline_object_manifest_room_binding_invalid:site:other-room');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
  }

  public function testCandidateRejectsDirectDefinitionThatDiffersFromRoom(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture('room', 'Different');
    $this->expectExceptionMessage('storyline_direct_definition_site_conflict:item:key');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
  }

  public function testCandidateCapturesRuntimeActorAndDefinitionSeparately(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture('room', 'Key', TRUE);
    $result = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $this->assertSame('{"institution_refs":["institution_place_child"]}', $result['actors']['guide']['runtime_source']['snapshot']['source']['character_data']);
    $this->assertSame('guide', $result['actors']['guide']['definition_snapshot']['definition_id']);
  }

  public function testCandidateRejectsInconsistentActorSourceAndDefinition(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(with_actor: TRUE, reject_actor_conflict: TRUE);
    $this->expectExceptionMessage('storyline_actor_definition_source_conflict:guide');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
  }

  public function testCandidateIncludesDirectInstitutionSources(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture();
    $result = $service->describeCandidate([
      'template_id' => 'story',
      'metadata' => ['storyline_builder' => ['institutions' => [['institution_id' => 'institution_place_child']]]],
    ], [$site_pin], [$quest_pin]);
    $this->assertSame(['institution_place_child' => 'institution_place_child'], $result['institutions']['roots']);
    $this->assertFalse($result['complete']);
  }

  public function testCandidateCapturesLootTablesAndTheirItemDefinitions(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(with_loot: TRUE);
    $result = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $this->assertSame('treasure', $result['quest_loot_tables']['treasure']['snapshot']['table_id']);
    $this->assertSame('key', $result['quest_loot_items']['key']['definition_id']);
    $this->assertSame('Key', $result['unresolved_reward_inventory_registry_sources']['key']['snapshot']['registry_template']['name']);
    $this->assertSame('storyline-quest-giver-policy-source-v1', $result['unresolved_quest_giver_policy_source']['snapshot']['schema_version']);
    $this->assertSame('storyline-objective-type-source-v1', $result['unresolved_objective_type_source']['snapshot']['schema_version']);
    $this->assertFalse($result['complete']);
  }

  public function testCandidateCapturesRewardRegistryAbsenceWithoutInventingAnItem(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(rewards: '{"items":["custom-reward"]}');
    $result = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $this->assertNull($result['unresolved_reward_inventory_registry_sources']['custom-reward']['snapshot']['registry_template']);
    $this->assertArrayNotHasKey('custom-reward', $result['unresolved_reward_inventory_item_definitions']);
    $this->assertFalse($result['complete']);
  }

  public function testCandidateRejectsRewardRegistryAndDirectDefinitionDisagreement(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'key', 'name' => 'Changed', 'schema_data' => '{"name":"Changed"}',
    ])->execute();
    $inventory = new \Drupal\dungeoncrawler_content\Service\InventoryManagementService(
      $db,
      $this->createMock(\Drupal\Core\Session\AccountProxyInterface::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CharacterStateService::class),
    );
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(inventory: $inventory);
    $this->expectExceptionMessage('storyline_inventory_definition_source_conflict:key');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
  }

  public function testCandidateDescribesPrerequisitesWithoutInventingTemplatePins(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(prerequisites: json_encode([
      'level_min' => 2,
      'completed_quests' => ['campaign-quest-1'],
      'reputation' => [['institution' => 'guild', 'minimum' => 10]],
      'items' => ['key' => 2],
      'custom_rule' => 'unresolved',
    ], JSON_THROW_ON_ERROR));
    $result = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $this->assertSame([
      ['kind' => 'campaign_quest', 'value' => 'campaign-quest-1'],
      ['kind' => 'institution', 'value' => 'guild'],
      ['kind' => 'inventory_item', 'value' => 'key'],
      ['kind' => 'uninterpreted_field', 'value' => 'custom_rule'],
    ], $result['unresolved_quest_prerequisite_references']['quest']);
    $this->assertSame(['guild' => 'institution_place_guild'], $result['institutions']['roots']);
    $this->assertFalse($result['complete']);
  }

  public function testCandidateRejectsMalformedPrerequisiteReferences(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(prerequisites: '{"reputation":[{"institution":"guild","minimum":"10"}]}');
    $this->expectExceptionMessage('quest_prerequisite_reputation_invalid');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
  }

  public function testCandidateCapturesPrerequisiteInstitutionAndItsParent(): void {
    [$library] = $this->institutionFixture();
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(
      prerequisites: '{"reputation":[{"institution":"child","minimum":10}]}', institution_library: $library
    );
    $result = $service->describeCandidate([
      'template_id' => 'story',
      'metadata' => ['storyline_builder' => ['institutions' => [['institution_id' => 'child']]]],
    ], [$site_pin], [$quest_pin]);
    $this->assertSame(['child' => 'institution_place_child'], $result['institutions']['roots']);
    $this->assertSame(['institution_place_child', 'institution_place_parent'], array_keys($result['institutions']['sources']));
    $this->assertSame('institution_place_parent', InstitutionLibraryService::requireStorylineInstitutionSourcePin(
      'institution_place_child', $result['institutions']['sources']['institution_place_child']
    )['parentSubjectId']);
  }

  public function testCandidateRejectsMissingPrerequisiteInstitution(): void {
    [$library] = $this->institutionFixture();
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(
      prerequisites: '{"reputation":[{"institution":"missing","minimum":10}]}', institution_library: $library
    );
    $this->expectExceptionMessage('storyline_institution_source_missing:missing');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
  }

  public function testCandidateCapturesRewardInstitutionAndParent(): void {
    [$library] = $this->institutionFixture();
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(
      institution_library: $library, rewards: '{"items":[],"reputation":[{"institution":" child ","amount":1}]}'
    );
    $result = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $this->assertSame(['child' => 'institution_place_child'], $result['institutions']['roots']);
    $this->assertSame(['institution_place_child', 'institution_place_parent'], array_keys($result['institutions']['sources']));
    $this->assertFalse($result['complete']);
  }

  public function testPrerequisiteReferencesFollowRuntimeNormalization(): void {
    $validator = (new \ReflectionClass(QuestValidatorService::class))->newInstanceWithoutConstructor();
    $this->assertSame([
      ['kind' => 'campaign_quest', 'value' => 'first'],
      ['kind' => 'campaign_quest', 'value' => 'second'],
      ['kind' => 'institution', 'value' => 'guild'],
      ['kind' => 'inventory_item', 'value' => 'key'],
      ['kind' => 'inventory_item', 'value' => 'torch'],
    ], $validator->describePrerequisiteReferences([
      'completed_quests' => [' first ', 'first', '', 'second'],
      'reputation' => [['institution' => ' guild ', 'minimum' => 0]],
      'items' => [['id' => ' key ', 'quantity' => 2], 'torch'],
    ]));
    $this->assertSame([
      ['kind' => 'campaign_quest', 'value' => 'first'],
      ['kind' => 'inventory_item', 'value' => 'key'],
    ], $validator->describePrerequisiteReferences([
      'completed_quests' => ' first ',
      'items' => ['item_id' => ' key ', 'quantity' => 1],
    ]));
  }

  public function testPrerequisiteReferencesRejectNestedItemIdentifiers(): void {
    $validator = (new \ReflectionClass(QuestValidatorService::class))->newInstanceWithoutConstructor();
    $this->expectExceptionMessage('quest_prerequisite_items_invalid');
    $validator->describePrerequisiteReferences(['items' => [['id' => ['key']]]]);
  }

  public function testCandidateReportsActorRelationshipTargetWithoutInventingItsPin(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture();
    $result = $service->describeCandidate([
      'template_id' => 'story',
      'contacts' => [[
        'entity_id' => 'guide',
        'introduces_to' => [['entity_type' => 'npc_template', 'entity_id' => 'other']],
      ]],
    ], [$site_pin], [$quest_pin]);
    $this->assertSame([[
      'source_actor_id' => 'guide',
      'target_actor_id' => 'other',
      'target_type' => 'npc_template',
      'target_source_captured' => FALSE,
      'path' => 'contacts[0].introduces_to[0]',
    ]], $result['unresolved_actor_relationship_references']);
    $this->assertFalse($result['complete']);
  }

  public function testCandidateDescribesExplicitActorAndContactAffiliationsWithoutResolvingThem(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture('room', 'Key', TRUE);
    $result = $service->describeCandidate([
      'template_id' => 'story',
      'contacts' => [[
        'entity_id' => 'guide',
        'relationship_state' => ['affiliations' => [[
          'library_asset_type' => 'institution',
          'library_asset_id' => 'guild',
          'display_name' => 'Guild',
          'domain' => 'organization',
        ]]],
      ]],
    ], [$site_pin], [$quest_pin]);
    $inputs = $result['unresolved_actor_affiliation_inputs'];
    $this->assertSame('institution_place_child', $inputs['actor_sources']['guide'][0]['subject_id']);
    $this->assertTrue($inputs['storyline_contacts'][0]['source_captured']);
    $this->assertSame('guild', $inputs['storyline_contacts'][0]['inputs'][0]['source_asset_id']);
    $this->assertSame('institution', $inputs['storyline_contacts'][0]['inputs'][0]['source_asset_type']);
    $this->assertTrue($inputs['storyline_contacts'][0]['campaign_membership_context_unresolved']);
    $seeded = $inputs['storyline_contacts'][0]['source_only_membership_inputs'];
    $this->assertSame('Unknown Ancestry', $seeded[0]['display_name']);
    $this->assertSame('Unknown Profession', $seeded[1]['display_name']);
    $this->assertContains('guild', array_column($seeded, 'source_asset_id'));
    $this->assertFalse($result['complete']);
  }

  /**
   * Actor row ancestry and class contribute to source-only membership seeds.
   */
  public function testCandidateReportsActorMembershipSeedsWithoutClaimingCampaignResolution(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(actor_source: [
      'character_data' => '{}',
      'ancestry' => 'elf',
      'class' => 'wizard',
    ], with_actor: TRUE);
    $result = $service->describeCandidate([
      'template_id' => 'story',
      'contacts' => [[
        'entity_id' => 'guide',
        'relationship_state' => ['affiliations' => ['institution_place_child']],
      ]],
    ], [$site_pin], [$quest_pin]);
    $contact = $result['unresolved_actor_affiliation_inputs']['storyline_contacts'][0];
    $this->assertTrue($contact['campaign_membership_context_unresolved']);
    $this->assertSame('Elf', $contact['source_only_membership_inputs'][0]['display_name']);
    $this->assertSame('Wizard', $contact['source_only_membership_inputs'][1]['display_name']);
    $this->assertContains('institution_place_child', array_column($contact['source_only_membership_inputs'], 'subject_id'));
    $this->assertFalse($result['complete']);
  }

  public function testCandidateReportsActorInventoryInputsAsSeparateUnresolvedLayers(): void {
    $source = [
      'default_character_data' => '{"inventory":{"carried":[{"id":"default-key"}]}}',
      'character_data' => '{"equipment":[{"name":"Iron Shield","equipped":true}]}',
      'state_data' => '{"inventory":{"stashed":[{"id":"state-key"}]}}',
    ];
    [$service, $site_pin, $quest_pin] = $this->candidateFixture('room', 'Key', TRUE, FALSE, '[]', NULL, NULL, $source);
    $result = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $layers = $result['unresolved_actor_inventory_inputs']['guide'];
    $this->assertSame('default-key', $layers['default_character_data'][0]['item']['id']);
    $this->assertSame('iron_shield', $layers['character_data'][0]['item']['id']);
    $this->assertSame('worn', $layers['character_data'][0]['location']);
    $this->assertSame('state-key', $layers['state_data'][0]['item']['id']);
    $this->assertSame('stashed', $layers['state_data'][0]['location']);
    $this->assertSame(['default-key', 'iron_shield', 'state-key'], array_keys($result['unresolved_actor_inventory_registry_sources']));
    $this->assertNull($result['unresolved_actor_inventory_registry_sources']['iron_shield']['snapshot']['registry_template']);
    $this->assertFalse($result['complete']);
  }

  public function testCandidateRejectsInvalidActorInventoryLayer(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture('room', 'Key', TRUE, FALSE, '[]', NULL, NULL, [
      'character_data' => '{}', 'default_character_data' => 'null',
    ]);
    $this->expectExceptionMessage('storyline_actor_inventory_source_invalid:guide:default_character_data');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
  }

  public function testCandidateHashTracksActorInventoryRegistrySource(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'other-key', 'name' => 'Old key', 'schema_data' => '{}',
    ])->execute();
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'key', 'name' => 'Key', 'schema_data' => '{"name":"Key"}',
    ])->execute();
    $inventory = new \Drupal\dungeoncrawler_content\Service\InventoryManagementService(
      $db,
      $this->createMock(\Drupal\Core\Session\AccountProxyInterface::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CharacterStateService::class),
    );
    [$service, $site_pin, $quest_pin] = $this->candidateFixture('room', 'Key', TRUE, FALSE, '[]', NULL, NULL, [
      'character_data' => '{"inventory":{"carried":[{"id":"other-key"}]}}',
    ], $inventory, inventory_snapshot: function (string $id) use ($db): array {
      $row = $db->select('dungeoncrawler_content_registry', 'r')->fields('r')->condition('content_id', $id)->execute()->fetchAssoc();
      $snapshot = $this->definitionSnapshot('item', $id, '1.0.0', $row['name']);
      $snapshot['payload'] = json_decode($row['schema_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $snapshot['payload_hash'] = hash('sha256', json_encode($snapshot['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
      return $snapshot;
    });
    $first = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $db->update('dungeoncrawler_content_registry')->fields(['name' => 'New key'])
      ->condition('content_id', 'other-key')->execute();
    $second = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $this->assertSame('Old key', $first['unresolved_actor_inventory_registry_sources']['other-key']['snapshot']['registry_template']['name']);
    $this->assertSame('New key', $second['unresolved_actor_inventory_registry_sources']['other-key']['snapshot']['registry_template']['name']);
    $this->assertSame('New key', $second['unresolved_actor_inventory_item_definitions']['other-key']['placeable']['label']);
    $this->assertNotSame($first['candidate_content_hash'], $second['candidate_content_hash']);
  }

  /**
   * Shared direct and inventory items must have one consistent registry input.
   */
  public function testCandidateRejectsInventoryAndDirectItemDisagreement(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item',
      'content_id' => 'key',
      'name' => 'Key',
      'schema_data' => '{"name":"Key"}',
    ])->execute();
    $inventory = new \Drupal\dungeoncrawler_content\Service\InventoryManagementService(
      $db,
      $this->createMock(\Drupal\Core\Session\AccountProxyInterface::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CharacterStateService::class),
    );
    [$service, $site_pin, $quest_pin] = $this->candidateFixture('room', 'Key', TRUE, FALSE, '[]', NULL, NULL, [
      'character_data' => '{"inventory":{"carried":[{"id":"key"}]}}',
    ], $inventory);
    $result = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
  }

  /**
   * Inventory items must also agree with definitions frozen in site rooms.
   */
  public function testCandidateRejectsInventoryAndSiteItemDisagreement(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item',
      'content_id' => 'other-key',
      'name' => 'Old key',
      'schema_data' => '{"name":"Old key"}',
    ])->execute();
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'key', 'name' => 'Key', 'schema_data' => '{"name":"Key"}',
    ])->execute();
    $inventory = new \Drupal\dungeoncrawler_content\Service\InventoryManagementService(
      $db,
      $this->createMock(\Drupal\Core\Session\AccountProxyInterface::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CharacterStateService::class),
    );
    [$service, $site_pin, $quest_pin] = $this->candidateFixture(
      with_actor: TRUE,
      actor_source: ['character_data' => '{"inventory":{"carried":[{"id":"other-key"}]}}'],
      inventory: $inventory,
      inventory_snapshot: function (string $id) use ($db): array {
        $row = $db->select('dungeoncrawler_content_registry', 'r')->fields('r')->condition('content_id', $id)->execute()->fetchAssoc();
        return $this->definitionSnapshot('item', $id, '1.0.0', $row['name']);
      },
      site_snapshot_override: $this->definitionSnapshot('item', 'other-key', '1.0.0', 'Old key'),
    );
    $result = $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $this->assertSame('Old key', $result['unresolved_actor_inventory_item_definitions']['other-key']['placeable']['label']);
    $db->update('dungeoncrawler_content_registry')->fields([
      'name' => 'New key',
      'schema_data' => '{"name":"New key"}',
    ])->condition('content_id', 'other-key')->execute();
    try {
      $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
      $this->fail('A conflicting site item must be rejected.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_direct_definition_site_conflict:item:other-key', $exception->getMessage());
    }
    $db->delete('dungeoncrawler_content_registry')->condition('content_id', 'other-key')->execute();
    $this->expectExceptionMessage('storyline_inventory_definition_source_conflict:other-key');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $this->assertSame('Key', $result['unresolved_actor_inventory_registry_sources']['key']['snapshot']['registry_template']['name']);
    foreach ([
      ['schema_data' => '{"name":"Changed"}'],
      ['name' => 'Changed'],
    ] as $change) {
      $db->update('dungeoncrawler_content_registry')->fields($change)->condition('content_id', 'key')->execute();
      try {
        $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
        $this->fail('A conflicting inventory source must be rejected.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_inventory_definition_source_conflict:key', $exception->getMessage());
      }
      $db->update('dungeoncrawler_content_registry')->fields(['name' => 'Key', 'schema_data' => '{"name":"Key"}'])
        ->condition('content_id', 'key')->execute();
    }
    $db->delete('dungeoncrawler_content_registry')->condition('content_id', 'key')->execute();
    $this->expectExceptionMessage('storyline_inventory_definition_source_conflict:key');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin], [$quest_pin]);
    $this->assertFalse($second['complete']);
  }

  public function testInstitutionCapturePinsParentChainAndDetectsTampering(): void {
    [$library, $db] = $this->institutionFixture();
    $sources = $library->describeStorylineInstitutionSources(['institution_place_child']);
    $this->assertSame(['institution_place_child' => 'institution_place_child'], $sources['roots']);
    $this->assertSame(['institution_place_child', 'institution_place_parent'], array_keys($sources['sources']));
    $child = $sources['sources']['institution_place_child'];
    $this->assertSame('institution_place_parent', InstitutionLibraryService::requireStorylineInstitutionSourcePin('institution_place_child', $child)['parentSubjectId']);
    $db->update('dc_library_institution_manifest')->fields(['normalized_payload_json' => json_encode([
      'canonicalLabel' => 'Changed', 'canonicalSlug' => 'child', 'domain' => 'place',
      'librarySubjectId' => 'institution_place_child', 'parentSubjectId' => 'institution_place_parent',
    ], JSON_THROW_ON_ERROR)])->condition('source_asset_id', 'child')->execute();
    $this->assertNotSame($child['snapshot_hash'], $library->describeStorylineInstitutionSources(['institution_place_child'])['sources']['institution_place_child']['snapshot_hash']);
    $child['snapshot']['source']['canonicalLabel'] = 'Tampered';
    $this->expectExceptionMessage('storyline_institution_source_pin_integrity_invalid:institution_place_child');
    InstitutionLibraryService::requireStorylineInstitutionSourcePin('institution_place_child', $child);
  }

  /**
   * Captured roots resolve after library changes and reject incorrect aliases.
   */
  public function testCapturedInstitutionReferencesResolveWithoutCurrentLibrary(): void {
    [$library, $db] = $this->institutionFixture();
    $sources = $library->describeStorylineInstitutionSources(['child', 'institution_place_child']);
    $db->delete('dc_library_institution_manifest')->execute();
    foreach (['child', 'institution_place_child'] as $reference) {
      $this->assertSame(
        'Child',
        InstitutionLibraryService::requireStorylineInstitutionReference($reference, $sources)['canonicalLabel'],
      );
    }
    $sources['roots']['parent'] = 'institution_place_child';
    $this->expectExceptionMessage('storyline_institution_reference_invalid:parent');
    InstitutionLibraryService::requireStorylineInstitutionReference('parent', $sources);
  }

  public function testInstitutionCaptureRejectsMissingParent(): void {
    [$library, $db] = $this->institutionFixture();
    $db->delete('dc_library_institution_manifest')->condition('source_asset_id', 'parent')->execute();
    $this->expectExceptionMessage('storyline_institution_source_missing:institution_place_parent');
    $library->describeStorylineInstitutionSources(['child']);
  }

  public function testInstitutionLookupRejectsWrongCaseAndAmbiguousRows(): void {
    [$library, $db] = $this->institutionFixture();
    try {
      $library->loadRow('Child');
      $this->fail('A differently spelled institution must not be selected.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('institution_library_identity_invalid:Child', $exception->getMessage());
    }
    $row = $db->select('dc_library_institution_manifest', 'm')
      ->fields('m')->condition('source_asset_id', 'child')->execute()->fetchAssoc();
    $db->insert('dc_library_institution_manifest')->fields($row)->execute();
    $this->expectExceptionMessage('institution_library_identity_invalid:child');
    $library->describeStorylineInstitutionSources(['child']);
  }

  public function testInstitutionCaptureRejectsParentCycle(): void {
    [$library, $db] = $this->institutionFixture();
    $db->update('dc_library_institution_manifest')->fields(['normalized_payload_json' => json_encode([
      'canonicalLabel' => 'Parent', 'canonicalSlug' => 'parent', 'domain' => 'place',
      'librarySubjectId' => 'institution_place_parent', 'parentSubjectId' => 'institution_place_child',
    ], JSON_THROW_ON_ERROR)])->condition('source_asset_id', 'parent')->execute();
    $this->expectExceptionMessage('storyline_institution_parent_cycle:institution_place_child');
    $library->describeStorylineInstitutionSources(['institution_place_child']);
  }

  private function institutionFixture(): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_library_institution_manifest} (source_table TEXT, source_file TEXT, source_asset_id TEXT COLLATE NOCASE, row_type TEXT, classification TEXT, status TEXT, normalized_payload_json TEXT)');
    foreach (['parent' => '', 'child' => 'institution_place_parent', 'guild' => ''] as $slug => $parent) {
      $db->insert('dc_library_institution_manifest')->fields([
        'source_table' => InstitutionLibraryService::SOURCE_TABLE,
        'source_file' => InstitutionLibraryService::SOURCE_FILE,
        'source_asset_id' => $slug,
        'row_type' => InstitutionLibraryService::ROW_TYPE,
        'classification' => InstitutionLibraryService::CLASSIFICATION,
        'status' => InstitutionLibraryService::STATUS_NORMALIZED,
        'normalized_payload_json' => json_encode([
          'canonicalLabel' => ucfirst($slug), 'canonicalSlug' => $slug, 'domain' => 'place',
          'librarySubjectId' => 'institution_place_' . $slug, 'parentSubjectId' => $parent,
        ], JSON_THROW_ON_ERROR),
      ])->execute();
    }
    return [new InstitutionLibraryService($db), $db];
  }

  public function testCandidateRejectsDuplicateSitePins(): void {
    [$service, $site_pin, $quest_pin] = $this->candidateFixture();
    $this->expectExceptionMessage('storyline_object_manifest_pin_invalid:dungeon_id');
    $service->describeCandidate(['template_id' => 'story'], [$site_pin, $site_pin], [$quest_pin]);
  }

  private function candidateFixture(string $room_id = 'room', string $direct_name = 'Key', bool $with_actor = FALSE, bool $with_loot = FALSE, string $prerequisites = '[]', ?InstitutionLibraryService $institution_library = NULL, ?string $rewards = NULL, ?array $actor_source = NULL, ?\Drupal\dungeoncrawler_content\Service\InventoryManagementService $inventory = NULL, bool $reject_actor_conflict = FALSE, ?callable $inventory_snapshot = NULL, ?array $site_snapshot_override = NULL, ?array $site_actor = NULL): array {
    $site_snapshot = $site_snapshot_override ?? $this->definitionSnapshot('item', 'key', '1.0.0', 'Key');
    $placements = [$this->placement($site_snapshot)];
    if ($site_actor !== NULL) {
      $placements[] = $site_actor;
    }
    [$dungeons, $storage] = $this->fixture($placements);
    $storage->record('site', 'v1', []);
    $realization = $this->createMock(StorylineRealizationService::class);
    $realization->method('describeStorylineAssets')->willReturn([
      'dungeons' => [['dungeon_id' => 'site']],
      'rooms' => [['room_id' => $room_id, 'dungeon_id' => 'site']],
      'actors' => $with_actor ? [['entity_ref' => 'guide']] : [],
      'items' => [['content_id' => 'key']],
      'quests' => [['quest_id' => 'quest']],
    ]);
    $realization->method('describeStorylineReferenceIdentities')->willReturn(['custom' => ['custom-id' => TRUE]]);
    if ($with_actor) {
      $realization->method('describeStorylineActorSource')->with('guide')->willReturn([
        'snapshot' => ['source' => $actor_source ?? ['character_data' => '{"institution_refs":["institution_place_child"]}']], 'snapshot_hash' => str_repeat('c', 64),
      ]);
    }
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('placementSnapshot')->willReturnCallback(function (string $family, string $id) use ($direct_name, $inventory_snapshot): array {
      if ($family === 'item' && $id === 'key') {
        return $this->definitionSnapshot('item', 'key', '1.0.0', $direct_name);
      }
      if ($family === 'actor' && $id === 'guide') {
        return $this->definitionSnapshot('actor', 'guide', '1.0.0', 'Guide');
      }
      if ($family === 'item' && $inventory_snapshot !== NULL) {
        return $inventory_snapshot($id);
      }
      throw new \LogicException('unexpected_definition_snapshot:' . $family . ':' . $id);
    });
    if ($reject_actor_conflict) {
      $realization->expects($this->once())->method('assertStorylineActorSourcePin')->with('guide', $this->isType('array'));
      $definitions->expects($this->once())->method('assertActorSnapshotMatchesSource')
        ->with('guide', $this->isType('array'), $actor_source ?? ['character_data' => '{"institution_refs":["institution_place_child"]}'])
        ->willThrowException(new \UnexpectedValueException('storyline_actor_definition_source_conflict:guide'));
    }
    $quests = $this->createMock(CanonicalQuestTemplateService::class);
    $snapshot = [
      'schema_version' => 'storyline-quest-source-v1',
      'template_id' => 'quest',
      'version' => 'quest-v1',
      'source' => [
        'template_id' => 'quest', 'version' => 'quest-v1',
        'prerequisites' => $prerequisites,
        'objectives_schema' => '[]',
        'rewards_schema' => $rewards ?? ($with_loot ? '{"items":{"loot_table":"treasure"}}' : '{"items":["key"]}'),
      ],
    ];
    $quests->method('describeStorylineQuestSource')->willReturnCallback(static function (string $id, string $version) use ($snapshot): array {
      $captured = $snapshot;
      $captured['template_id'] = $captured['source']['template_id'] = $id;
      $captured['version'] = $captured['source']['version'] = $version;
      return [
        'snapshot' => $captured,
        'snapshot_hash' => hash('sha256', json_encode($captured, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
      ];
    });
    if ($institution_library === NULL) {
      [$institution_library] = $this->institutionFixture();
    }
    $generator = $this->createMock(QuestGeneratorService::class);
    $generator->method('describeStorylineObjectiveTypeSource')->willReturn([
      'snapshot' => ['schema_version' => 'storyline-objective-type-source-v1'],
      'snapshot_hash' => str_repeat('b', 64),
    ]);
    $generator->method('describeStorylineQuestGiverPolicySource')->willReturn([
      'snapshot' => ['schema_version' => 'storyline-quest-giver-policy-source-v1'],
      'snapshot_hash' => str_repeat('a', 64),
    ]);
    $generator->method('requireStorylineQuestGiverPolicySource')->willReturn([]);
    $loot_snapshot = [
      'schema_version' => 'storyline-quest-loot-source-v1',
      'table_id' => 'treasure',
      'entries' => [['item_id' => 'key', 'weight' => 1]],
    ];
    $generator->method('describeStorylineQuestLootTableSource')->with('treasure')->willReturn([
      'snapshot' => $loot_snapshot,
      'snapshot_hash' => hash('sha256', json_encode($loot_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
    ]);
    if ($inventory === NULL) {
      $inventory = $this->createMock(\Drupal\dungeoncrawler_content\Service\InventoryManagementService::class);
      $inventory->method('describeStorylineInventoryItemSource')->willReturnCallback(static fn(string $id): array => [
        'snapshot' => [
          'item_id' => $id,
          'registry_template' => $id === 'key' ? ['name' => $direct_name, 'schema' => ['name' => $direct_name]] : NULL,
        ],
        'snapshot_hash' => str_repeat('d', 64),
      ]);
      $inventory->method('requireStorylineInventoryItemSource')->willReturnCallback(
        static fn(string $id, array $pin): ?array => $pin['snapshot']['registry_template'],
      );
    }
    return [
      new StorylineObjectManifestService(
        $realization, $dungeons, $definitions, $quests, $institution_library, $generator,
        (new \ReflectionClass(QuestValidatorService::class))->newInstanceWithoutConstructor(),
        (new \ReflectionClass(InstitutionMembershipService::class))->newInstanceWithoutConstructor(),
        $inventory,
      ),
      ['dungeon_id' => 'site', 'version_id' => 'v1'],
      ['quest_id' => 'quest', 'version' => 'quest-v1'],
    ];
  }

  private function fixture(array $entities, ?array $second = NULL, int $room_published_at = 1): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (version_id TEXT PRIMARY KEY, dungeon_id TEXT, dungeon_payload TEXT, payload_hash TEXT, published_at INTEGER)');
    $db->query('CREATE TABLE {dc_dungeon_connector_snapshots} (version_id TEXT PRIMARY KEY, dungeon_id TEXT, snapshot_data TEXT, snapshot_hash TEXT)');
    $payload = json_encode(['dungeon_id' => 'site'], JSON_THROW_ON_ERROR);
    $db->insert('dungeoncrawler_content_dungeon_versions')->fields([
      'version_id' => 'v1', 'dungeon_id' => 'site', 'dungeon_payload' => $payload,
      'payload_hash' => hash('sha256', $payload), 'published_at' => 1,
    ])->execute();
    $versions = [
      'site:v1' => [
        'aggregate' => ['room_placements' => [['placement_id' => 'placement', 'room_id' => 'room', 'version_id' => 'room-v1']]],
        'version_row' => ['payload_hash' => hash('sha256', $payload)],
        'room_versions_by_placement' => ['placement' => [
          'row' => ['payload_hash' => str_repeat('b', 64), 'published_at' => $room_published_at],
          'room' => ['placements' => $entities],
        ]],
      ],
    ];
    if ($second !== NULL) {
      $other_payload = json_encode(['dungeon_id' => 'other'], JSON_THROW_ON_ERROR);
      $db->insert('dungeoncrawler_content_dungeon_versions')->fields([
        'version_id' => 'v2', 'dungeon_id' => 'other', 'dungeon_payload' => $other_payload,
        'payload_hash' => hash('sha256', $other_payload), 'published_at' => 1,
      ])->execute();
      $versions['other:v2'] = [
        'aggregate' => ['room_placements' => [[
          'placement_id' => 'other-placement', 'room_id' => $second['room_id'] ?? 'room',
          'version_id' => $second['room_version_id'] ?? 'room-v1',
        ]]],
        'version_row' => ['payload_hash' => hash('sha256', $other_payload)],
        'room_versions_by_placement' => ['other-placement' => [
          'row' => ['payload_hash' => str_repeat('b', 64), 'published_at' => 1],
          'room' => ['placements' => $second['entities']],
        ]],
      ];
    }
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $resolver->method('resolvePinnedPublishedDungeonSource')
      ->willReturnCallback(static fn(array $source): array => $versions[$source['dungeon_id'] . ':' . $source['version_id']]);
    $storage = new DungeonConnectorSnapshotStorage($db);
    return [new StorylineDungeonManifestService($resolver, $storage), $storage];
  }

  private function definitionSnapshot(string $family, string $id, string $version, string $name): array {
    $payload = ['name' => $name];
    return [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => $family,
      'definition_id' => $id,
      'definition_version' => $version,
      'payload' => $payload,
      'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
      'placeable' => [
        'schema_version' => 'placeable-object-v1',
        'family' => $family,
        'definition_id' => $id,
        'definition_version' => $version,
        'label' => $name,
      ],
    ];
  }

  private function placement(array $snapshot): array {
    return [
      'definition_ref' => [
        'family' => $snapshot['family'],
        'definition_id' => $snapshot['definition_id'],
        'version' => $snapshot['definition_version'],
      ],
      'definition_snapshot' => $snapshot,
    ];
  }

}
