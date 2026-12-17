<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\dungeoncrawler_content\Service\InstitutionLibraryService;
use Drupal\dungeoncrawler_content\Service\CampaignSubjectRegistryService;
use Drupal\dungeoncrawler_content\Service\InstitutionNormalizationService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\dungeoncrawler_content\Service\InstitutionMembershipService;
use Drupal\dungeoncrawler_content\Service\QuestRewardContract;
use Drupal\dungeoncrawler_content\Service\QuestValidatorService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\NullLogger;

/**
 * Tests that a task's quest record is built only from its own draft rows.
 *
 * @group dungeoncrawler_content
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder
 */
class StorylineQuestRecordBuilderTest extends UnitTestCase {

  public function testQuestSourceCaptureDetectsContentChangesAtSameVersion(): void {
    [$service, $db] = $this->questSourceFixture();
    $first = $service->describeStorylineQuestSource('quest', '1.0.0');
    $db->update('dc_canonical_quests')->fields(['objectives_schema' => '[{"phase":"changed"}]'])
      ->condition('template_id', 'quest')->execute();
    $second = $service->describeStorylineQuestSource('quest', '1.0.0');
    $this->assertNotSame($first['snapshot_hash'], $second['snapshot_hash']);
    $this->assertSame('[{"phase":"first"}]', $first['snapshot']['source']['objectives_schema']);
    $this->assertSame('[{"phase":"changed"}]', $second['snapshot']['source']['objectives_schema']);
    $this->assertSame('[{"phase":"first"}]', CanonicalQuestTemplateService::requireStorylineQuestSourcePin('quest', $first)['objectives_schema']);
  }

  public function testQuestSourcePinRejectsTampering(): void {
    [$service] = $this->questSourceFixture();
    $pin = $service->describeStorylineQuestSource('quest', '1.0.0');
    $pin['snapshot']['source']['objectives_schema'] = '[]';
    $this->expectExceptionMessage('storyline_quest_source_pin_integrity_invalid:quest');
    CanonicalQuestTemplateService::requireStorylineQuestSourcePin('quest', $pin);
  }

  public function testQuestSourcePinRejectsIntegerToFloatTampering(): void {
    [$service] = $this->questSourceFixture();
    $pin = $service->describeStorylineQuestSource('quest', '1.0.0');
    $pin['snapshot']['source']['level_min'] = 1;
    $pin['snapshot_hash'] = hash('sha256', json_encode($pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    $pin['snapshot']['source']['level_min'] = 1.0;
    $this->expectExceptionMessage('storyline_quest_source_pin_integrity_invalid:quest');
    CanonicalQuestTemplateService::requireStorylineQuestSourcePin('quest', $pin);
  }

  /**
   * Rehashing a padded identity does not make it an exact source pin.
   */
  public function testQuestSourcePinRejectsPaddedIdentityEvenWhenRehashed(): void {
    [$service] = $this->questSourceFixture();
    $original = $service->describeStorylineQuestSource('quest', '1.0.0');
    foreach ([[' quest ', '1.0.0'], ['quest', ' 1.0.0 '], ['quest', ' ']] as [$id, $version]) {
      $pin = $original;
      $pin['snapshot']['template_id'] = $pin['snapshot']['source']['template_id'] = $id;
      $pin['snapshot']['version'] = $pin['snapshot']['source']['version'] = $version;
      $pin['snapshot_hash'] = hash('sha256', json_encode(
        $pin['snapshot'],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
      ));
      try {
        CanonicalQuestTemplateService::requireStorylineQuestSourcePin($id, $pin);
        $this->fail('A rehashed pin must not accept a padded quest identity.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertStringStartsWith('storyline_quest_source_pin_', $exception->getMessage());
      }
    }
  }

  public function testQuestSourceCaptureRejectsAmbiguousVersion(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->insert('dc_canonical_quests')->fields([
      'template_id' => 'quest', 'version' => '1.0.0', 'name' => 'Duplicate',
      'quest_type' => 'story', 'objectives_schema' => '[]',
    ])->execute();
    $this->expectExceptionMessage('quest_template_version_ambiguous:quest');
    $service->describeStorylineQuestSource('quest', '1.0.0');
  }

  public function testQuestTemplateReferenceRequiresVersionWhenMultipleExist(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->insert('dc_canonical_quests')->fields([
      'template_id' => 'quest', 'version' => '2.0.0', 'name' => 'New version',
      'quest_type' => 'story', 'objectives_schema' => '[]',
    ])->execute();
    $this->assertSame('2.0.0', $service->requireCanonicalQuestTemplateRef('quest', '2.0.0')['version']);
    $this->expectExceptionMessage('quest_template_version_ambiguous:quest');
    $service->requireCanonicalQuestTemplateRef('quest');
  }

  public function testQuestSourceRequiresExactIdentityWithCaseInsensitiveDatabase(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_canonical_quests} (template_id TEXT COLLATE NOCASE, version TEXT COLLATE NOCASE, name TEXT, description TEXT, quest_type TEXT, storyline_template_id TEXT, entry_point_actor_id TEXT, entry_point_location_id TEXT, objectives_schema TEXT)');
    foreach (['quest', 'QUEST'] as $id) {
      $db->insert('dc_canonical_quests')->fields([
        'template_id' => $id, 'version' => '1.0-beta', 'name' => $id,
        'description' => '', 'quest_type' => 'story', 'storyline_template_id' => '',
        'entry_point_actor_id' => '', 'entry_point_location_id' => '', 'objectives_schema' => '[]',
      ])->execute();
    }
    $service = new CanonicalQuestTemplateService($db);
    $this->assertSame('quest', $service->requireCanonicalQuestTemplateRow('quest', '1.0-beta')['template_id']);
    $this->assertSame([], $service->describeQuests(['quest'], '1.0-BETA')['quests']);
    foreach ([['quest', '1.0-BETA'], ['Quest', '1.0-beta']] as [$id, $version]) {
      try {
        $service->requireCanonicalQuestTemplateRow($id, $version);
        $this->fail('A case-insensitive SQL match must not substitute a different identity.');
      }
      catch (\OutOfBoundsException $exception) {
        $this->assertSame('quest_template_missing:' . $id, $exception->getMessage());
      }
    }
  }

  public function testQuestSourceCaptureRejectsQuarantinedQuest(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->insert('dungeoncrawler_content_definition_quarantine')->fields([
      'id' => 1, 'family' => 'quest', 'definition_id' => 'quest',
    ])->execute();
    $this->expectExceptionMessage('quest_template_quarantined:quest');
    $service->describeStorylineQuestSource('quest', '1.0.0');
  }

  public function testQuestSourceCaptureRequiresQuarantineStorage(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->schema()->dropTable('dungeoncrawler_content_definition_quarantine');
    $this->expectExceptionMessage('quest_quarantine_storage_unavailable:quest');
    $service->describeStorylineQuestSource('quest', '1.0.0');
  }

  /**
   * Campaign quest prerequisites come from the campaign quest's own payload.
   */
  public function testCampaignQuestPrerequisitesReadQuestData(): void {
    [$authority, $db] = $this->questWriteFixture();
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, quest_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, level INTEGER, character_data TEXT)');
    $db->insert('dc_campaign_quests')->fields([
      'campaign_id' => 1,
      'quest_id' => 'instance',
      'quest_data' => '{"prerequisites":{"level_min":3}}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 7,
      'campaign_id' => 1,
      'instance_id' => 'hero',
      'level' => 2,
      'character_data' => '{}',
    ])->execute();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $validator = new QuestValidatorService($db, $logger_factory, $authority);

    $this->assertSame(
      ['valid' => FALSE, 'missing' => ['Level 3+ required']],
      $validator->validatePrerequisites(1, 'instance', 7),
    );
    $db->update('dc_campaign_quests')->fields([
      'quest_data' => '{"prerequisites":{"level_min":1}}',
    ])->execute();
    $this->assertSame(['valid' => TRUE, 'missing' => []], $validator->validatePrerequisites(1, 'instance', 7));
    $db->update('dc_campaign_quests')->fields(['quest_data' => '{"prerequisites":{'])->execute();
    $this->expectException(\JsonException::class);
    $validator->validatePrerequisites(1, 'instance', 7);
  }

  /**
   * Campaign quest prerequisites ignore canonical template changes.
   */
  public function testCampaignQuestPrerequisitesIgnoreCanonicalChanges(): void {
    [$authority, $db] = $this->questSourceFixture();
    $db->update('dc_canonical_quests')->fields(['prerequisites' => '{"level_min":10}'])->execute();
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, quest_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, level INTEGER, character_data TEXT)');
    $db->insert('dc_campaign_quests')->fields([
      'campaign_id' => 1,
      'quest_id' => 'instance',
      'quest_data' => '{"prerequisites":{"level_min":3}}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 7,
      'campaign_id' => 1,
      'instance_id' => 'hero',
      'level' => 3,
      'character_data' => '{}',
    ])->execute();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $validator = new QuestValidatorService($db, $logger_factory, $authority);

    $this->assertSame(['valid' => TRUE, 'missing' => []], $validator->validatePrerequisites(1, 'instance', 7));
    $db->delete('dc_canonical_quests')->execute();
    $this->assertSame(['valid' => TRUE, 'missing' => []], $validator->validatePrerequisites(1, 'instance', 7));
    $db->update('dc_campaign_quests')->fields([
      'quest_data' => '{"prerequisites":{"level_min":4}}',
    ])->execute();
    $this->assertSame(
      ['valid' => FALSE, 'missing' => ['Level 4+ required']],
      $validator->validatePrerequisites(1, 'instance', 7),
    );
  }

  /**
   * Reputation uses the campaign institution and mutable campaign standing.
   */
  public function testReputationUsesCampaignInstitutionAndCurrentStanding(): void {
    [$authority, $db] = $this->questSourceFixture();
    $db->delete('dc_canonical_quests')->execute();
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, quest_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, level INTEGER, character_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_subject_registry} (campaign_id INTEGER, subject_id TEXT, subject_kind TEXT, normalized_label TEXT, source_asset_type TEXT, source_asset_id TEXT, display_name TEXT)');
    $db->insert('dc_campaign_quests')->fields([
      'campaign_id' => 1,
      'quest_id' => 'instance',
      'quest_data' => '{"prerequisites":{"reputation":[{"institution":"guild","minimum":3}]}}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 7,
      'campaign_id' => 1,
      'instance_id' => 'hero',
      'level' => 1,
      'character_data' => '{}',
    ])->execute();
    $db->insert('dc_campaign_subject_registry')->fields([
      'campaign_id' => 1,
      'subject_id' => 'institution_organization_guild',
      'subject_kind' => 'institution',
      'normalized_label' => 'renamed-guild',
      'source_asset_type' => 'library_faction',
      'source_asset_id' => 'guild',
      'display_name' => 'Renamed Guild',
    ])->execute();
    $db->insert('dc_campaign_subject_registry')->fields([
      'campaign_id' => 2,
      'subject_id' => 'other-guild',
      'subject_kind' => 'institution',
      'normalized_label' => 'guild',
      'source_asset_id' => 'guild',
      'display_name' => 'Other Campaign Guild',
    ])->execute();
    $db->insert('dc_campaign_subject_registry')->fields([
      'campaign_id' => 1,
      'subject_id' => 'unrelated',
      'subject_kind' => 'institution',
      'normalized_label' => 'unrelated',
      'source_asset_type' => 'campaign_character_wizard',
      'source_asset_id' => 'guild',
      'display_name' => 'Unrelated',
    ])->execute();
    $score = 2;
    $membership = $this->createMock(InstitutionMembershipService::class);
    $membership->method('listActorInstitutionSentiments')->willReturnCallback(
      static function ($campaign, $type, $actor) use (&$score): array {
        return [['target_id' => 'institution_organization_guild', 'score' => $score]];
      },
    );
    $subjects = new CampaignSubjectRegistryService($db, new InstitutionNormalizationService(), $this->createMock(RelationshipManagerService::class));
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $validator = new QuestValidatorService($db, $logger_factory, $authority, $membership, $subjects);
    $this->assertSame(
      ['valid' => FALSE, 'missing' => ['Standing with Renamed Guild requires 3 (current 2)']],
      $validator->validatePrerequisites(1, 'instance', 7),
    );
    $score = 3;
    $this->assertSame(['valid' => TRUE, 'missing' => []], $validator->validatePrerequisites(1, 'instance', 7));
    $this->assertSame('institution_organization_guild', $subjects->findInstitutionByReference(1, 'institution_organization_guild')['subject_id']);
    $db->insert('dc_campaign_subject_registry')->fields([
      'campaign_id' => 1,
      'subject_id' => 'another-guild',
      'subject_kind' => 'institution',
      'normalized_label' => 'guild',
      'source_asset_id' => 'another',
      'display_name' => 'Another Guild',
    ])->execute();
    $this->expectExceptionMessage('campaign_institution_reference_ambiguous:guild');
    $validator->validatePrerequisites(1, 'instance', 7);
  }

  /**
   * Campaign quest prerequisites require a payload with prerequisites data.
   */
  public function testCampaignQuestPrerequisitesRequireQuestDataPayload(): void {
    [$authority, $db] = $this->questSourceFixture();
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, quest_data TEXT)');
    $db->insert('dc_campaign_quests')->fields([
      'campaign_id' => 1, 'quest_id' => 'instance', 'quest_data' => '{}',
    ])->execute();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $validator = new QuestValidatorService($db, $logger_factory, $authority);
    try {
      $validator->validatePrerequisites(1, 'instance', 1);
      $this->fail('Prerequisites without a campaign payload must fail.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('campaign_quest_prerequisites_missing:instance', $exception->getMessage());
    }
    $db->update('dc_campaign_quests')->fields(['quest_data' => 'not-json'])->execute();
    $this->expectException(\JsonException::class);
    $validator->validatePrerequisites(1, 'instance', 1);
  }

  public function testStorylineQuestWriteRequiresTransaction(): void {
    [$service] = $this->questWriteFixture();
    $this->expectExceptionMessage('storyline_quest_record_transaction_required');
    $service->saveStorylineQuestRecord($this->questWriteRecord('owner', 'Original'));
  }

  public function testStorylineQuestWritePreservesOtherOwnersAndUpdatesItsOwnVersion(): void {
    [$service, $db] = $this->questWriteFixture();
    $transaction = $db->startTransaction();
    $this->assertTrue($service->saveStorylineQuestRecord($this->questWriteRecord('owner', 'Original'))['created']);
    $this->assertFalse($service->saveStorylineQuestRecord($this->questWriteRecord('owner', 'Updated'))['created']);
    try {
      $service->saveStorylineQuestRecord($this->questWriteRecord('other', 'Replacement'));
      $this->fail('A different storyline must not overwrite the quest.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_record_owned_elsewhere:quest:owner', $exception->getMessage());
    }
    $row = $db->select('dc_canonical_quests', 'q')->fields('q')->condition('template_id', 'quest')->execute()->fetchAssoc();
    $this->assertSame('owner', $row['storyline_template_id']);
    $this->assertSame('Updated', $row['name']);
    $this->assertFalse($service->saveStorylineQuestRecord($this->questWriteRecord('owner', 'Ignored'), TRUE)['created']);
    $this->assertSame('Updated', $db->select('dc_canonical_quests', 'q')->fields('q', ['name'])->condition('template_id', 'quest')->execute()->fetchField());
  }

  /**
   * Same-version edits retain their distinct exact source contents.
   */
  public function testQuestWriterRecordsExactSourceHistory(): void {
    [$service, $db] = $this->questWriteFixture();
    $first = $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $second = $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Updated'));
    $this->assertNotSame($first['source_hash'], $second['source_hash']);
    $old = $service->loadRecordedQuestSource('quest', '1.0.0', $first['source_hash']);
    $new = $service->loadRecordedQuestSource('quest', '1.0.0', $second['source_hash']);
    $this->assertSame('Original', $old['snapshot']['source']['name']);
    $this->assertSame('Updated', $new['snapshot']['source']['name']);
    $db->delete('dc_canonical_quests')->condition('template_id', 'quest')->execute();
    $this->assertSame($old, $service->loadRecordedQuestSource('quest', '1.0.0', $first['source_hash']));
  }

  /**
   * Published version identities continue to resolve their original content.
   */
  public function testPublishedQuestVersionsRemainImmutable(): void {
    [$service, $db] = $this->questWriteFixture();
    $db->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY(template_id, version))');
    $transaction = $db->startTransaction();
    $first = $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $db->insert('dc_canonical_quest_source_versions')->fields([
      'source_hash' => str_repeat('a', 64), 'template_id' => 'quest', 'version' => '1.0.1',
      'source_data' => '{}', 'captured_at' => 1,
    ])->execute();
    $db->query('CREATE TABLE {dc_campaign_quests} (source_template_id TEXT, template_version TEXT)');
    $db->insert('dc_campaign_quests')->fields(['source_template_id' => 'quest', 'template_version' => '1.0.2'])->execute();
    $published_first = $service->publishStorylineQuestVersion('quest', $first['version'], 'owner');
    unset($transaction);
    $transaction = $db->startTransaction();
    $second = $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Updated'));
    $published_second = $service->publishStorylineQuestVersion('quest', $second['version'], 'owner');
    unset($transaction);

    $this->assertSame('1.0.3', $published_first['version']);
    $this->assertNotSame($published_first['version'], $published_second['version']);
    $this->assertSame('Original', $service->requireCanonicalQuestTemplateRow('quest', $published_first['version'])['name']);
    $this->assertSame('Updated', $service->requireCanonicalQuestTemplateRow('quest', $published_second['version'])['name']);
    $this->assertSame('Updated', $service->requireCanonicalQuestTemplateRow('quest')['name']);
    $replacement = $this->questWriteRecord('owner', 'Replacement');
    $replacement['version'] = $published_first['version'];
    try {
      $service->saveGeneratedQuestRecord($replacement);
      $this->fail('A published version must not be overwritten.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('quest_published_version_immutable:quest:' . $published_first['version'], $exception->getMessage());
    }
    $db->delete('dc_canonical_quests')->execute();
    $this->assertSame('Original', $service->requireCanonicalQuestTemplateRow('quest', $published_first['version'])['name']);
  }

  /**
   * Published sources use the version contract rather than a hash check.
   */
  public function testPublishedQuestVersionDoesNotDependOnContentHash(): void {
    [$service, $db] = $this->questWriteFixture();
    $db->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY(template_id, version))');
    $transaction = $db->startTransaction();
    $source = $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $published = $service->publishStorylineQuestVersion('quest', $source['version'], 'owner');
    unset($transaction);
    $key = str_repeat('f', 64);
    $db->update('dc_canonical_quest_source_versions')->fields(['source_hash' => $key])
      ->condition('source_hash', $published['source_hash'])->execute();
    $db->update('dc_canonical_quest_publications')->fields(['source_hash' => $key])
      ->condition('template_id', 'quest')->condition('version', $published['version'])->execute();

    $this->assertSame('Original', $service->requirePublishedQuestTemplateRow('quest', $published['version'])['name']);
    $db->delete('dc_canonical_quest_source_versions')->condition('source_hash', $key)->execute();
    $this->expectExceptionMessage('quest_published_source_missing:quest:' . $published['version']);
    $service->requireCanonicalQuestTemplateRow('quest', $published['version']);
  }

  /**
   * Published canonical versions do not change a campaign quest's prerequisites.
   */
  public function testCampaignQuestPrerequisitesIgnorePublishedCanonicalVersions(): void {
    [$authority, $db] = $this->questWriteFixture();
    $db->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY(template_id, version))');
    $record = $this->questWriteRecord('owner', 'Original');
    $record['prerequisites'] = ['level_min' => 3];
    $transaction = $db->startTransaction();
    $first = $authority->saveGeneratedQuestRecord($record);
    $version_a = $authority->publishStorylineQuestVersion('quest', $first['version'], 'owner')['version'];
    unset($transaction);
    $record['prerequisites'] = ['level_min' => 5];
    $transaction = $db->startTransaction();
    $second = $authority->saveGeneratedQuestRecord($record);
    $version_b = $authority->publishStorylineQuestVersion('quest', $second['version'], 'owner')['version'];
    unset($transaction);
    $this->assertNotSame($version_a, $version_b);
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, quest_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, level INTEGER, character_data TEXT)');
    $db->insert('dc_campaign_quests')->fields([
      'campaign_id' => 1,
      'quest_id' => 'instance',
      'quest_data' => '{"prerequisites":{"level_min":3}}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 7, 'campaign_id' => 1, 'instance_id' => 'hero', 'level' => 3, 'character_data' => '{}',
    ])->execute();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $validator = new QuestValidatorService($db, $logger_factory, $authority);
    $this->assertSame(['valid' => TRUE, 'missing' => []], $validator->validatePrerequisites(1, 'instance', 7));
    $db->update('dc_campaign_quests')->fields([
      'quest_data' => '{"prerequisites":{"level_min":5}}',
    ])->execute();
    $this->assertSame(['valid' => FALSE, 'missing' => ['Level 5+ required']], $validator->validatePrerequisites(1, 'instance', 7));
  }

  /**
   * Corrupt history fails rather than becoming a valid source pin.
   */
  public function testQuestSourceHistoryRejectsTamperedContent(): void {
    [$service, $db] = $this->questWriteFixture();
    $receipt = $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $db->update('dc_canonical_quest_source_versions')->fields(['source_data' => '{}'])
      ->condition('source_hash', $receipt['source_hash'])->execute();
    $this->expectException(\UnexpectedValueException::class);
    $service->loadRecordedQuestSource('quest', '1.0.0', $receipt['source_hash']);
  }

  public function testQuestSourceHistoryRejectsTamperedMetadata(): void {
    foreach ([
      ['template_id' => 'QUEST'],
      ['version' => '2.0.0'],
      ['captured_at' => 0],
    ] as $altered) {
      [$service, $db] = $this->questWriteFixture();
      $receipt = $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
      $db->update('dc_canonical_quest_source_versions')->fields($altered)->execute();
      try {
        $service->loadRecordedQuestSource('quest', '1.0.0', $receipt['source_hash']);
        $this->fail('Altered source history metadata must not be accepted.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertStringStartsWith('storyline_quest_source_history_invalid:quest:', $exception->getMessage());
      }
    }
  }

  public function testQuestSourceHistoryRejectsCollationEquivalentHash(): void {
    [$service, $db] = $this->questWriteFixture();
    $receipt = $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $db->update('dc_canonical_quest_source_versions')->fields(['source_hash' => strtoupper($receipt['source_hash'])])->execute();
    $this->expectException(\UnexpectedValueException::class);
    $service->loadRecordedQuestSource('quest', '1.0.0', $receipt['source_hash']);
  }

  public function testLegacyQuestCanBeRecordedWithoutChangingItsCurrentSource(): void {
    [$service, $db, $pin] = $this->legacyQuestCaptureFixture();
    $captured = $service->recordCurrentStorylineQuestSource('quest', '1.0.0', 'owner', $pin['snapshot_hash']);
    $this->assertSame($pin, $captured);
    $this->assertSame($pin, $service->describeStorylineQuestSource('quest', '1.0.0'));
    $this->assertSame($pin, $service->loadRecordedQuestSource('quest', '1.0.0', $pin['snapshot_hash']));
    $this->assertSame($pin, $service->recordCurrentStorylineQuestSource('quest', '1.0.0', 'owner', $pin['snapshot_hash']));
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
  }

  public function testQuestOwnershipEvidenceReportsRegistrationAndConflictsWithoutWriting(): void {
    [$service, $db] = $this->questWriteFixture();
    $receipt = $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $pin = $service->loadRecordedQuestSource('quest', '1.0.0', $receipt['source_hash']);
    $changes = (int) $db->query('SELECT total_changes()')->fetchField();
    $this->assertSame(
      ['status' => 'matched', 'source_owner' => 'owner', 'authority_owner' => 'owner'],
      $service->describeStorylineQuestOwnership('quest', $pin),
    );
    $this->assertSame($changes, (int) $db->query('SELECT total_changes()')->fetchField());
    $db->delete('dc_canonical_quest_owners')->execute();
    $this->assertSame(
      ['status' => 'unregistered', 'source_owner' => 'owner', 'authority_owner' => NULL],
      $service->describeStorylineQuestOwnership('quest', $pin),
    );
    $db->insert('dc_canonical_quest_owners')->fields([
      'template_id' => 'quest', 'initialized' => 1, 'storyline_template_id' => 'other',
    ])->execute();
    $this->assertSame(
      ['status' => 'mismatch', 'source_owner' => 'owner', 'authority_owner' => 'other'],
      $service->describeStorylineQuestOwnership('quest', $pin),
    );
  }

  public function testQuestOwnershipEvidenceDistinguishesUnownedAndInvalidAuthority(): void {
    [$service, $db] = $this->questWriteFixture(':memory:', TRUE);
    $receipt = $service->saveGeneratedQuestRecord($this->questWriteRecord('', 'Original'));
    $pin = $service->loadRecordedQuestSource('quest', '1.0.0', $receipt['source_hash']);
    $this->assertSame(
      ['status' => 'unowned', 'source_owner' => NULL, 'authority_owner' => NULL],
      $service->describeStorylineQuestOwnership('quest', $pin),
    );
    $db->update('dc_canonical_quest_owners')->fields(['template_id' => 'QUEST'])->execute();
    $this->expectExceptionMessage('storyline_quest_owner_record_invalid:quest');
    $service->describeStorylineQuestOwnership('quest', $pin);
  }

  public function testLegacyQuestCaptureRejectsStaleSourceAndRollsBackOwner(): void {
    [$service, $db, $pin] = $this->legacyQuestCaptureFixture();
    $db->update('dc_canonical_quests')->fields(['name' => 'Concurrent edit'])->execute();
    try {
      $service->recordCurrentStorylineQuestSource('quest', '1.0.0', 'owner', $pin['snapshot_hash']);
      $this->fail('A stale quest source must not be recorded.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_source_revision_conflict:quest:1.0.0', $exception->getMessage());
    }
    $this->assertSame('Concurrent edit', $db->query('SELECT name FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_owners}')->fetchField());
  }

  public function testLegacyQuestCaptureRejectsAnotherOwnerAndQuarantine(): void {
    [$service, $db, $pin] = $this->legacyQuestCaptureFixture();
    try {
      $service->recordCurrentStorylineQuestSource('quest', '1.0.0', 'other', $pin['snapshot_hash']);
      $this->fail('A source capture must not transfer quest ownership.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_record_owned_elsewhere:quest:owner', $exception->getMessage());
    }
    $db->insert('dungeoncrawler_content_definition_quarantine')->fields(['family' => 'quest', 'definition_id' => 'quest'])->execute();
    try {
      $service->recordCurrentStorylineQuestSource('quest', '1.0.0', 'owner', $pin['snapshot_hash']);
      $this->fail('A quarantined quest must not be recorded for a candidate.');
    }
    catch (\OutOfBoundsException $exception) {
      $this->assertSame('quest_template_quarantined:quest', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_owners}')->fetchField());
  }

  /**
   * Source history rolls back with the canonical quest write.
   */
  public function testQuestSourceHistoryRollsBackWithCanonicalWrite(): void {
    [$service, $db] = $this->questWriteFixture();
    $db->getClientConnection()->exec("CREATE TRIGGER reject_source BEFORE INSERT ON dc_canonical_quest_source_versions BEGIN SELECT RAISE(FAIL, 'reject source'); END");
    try {
      $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
      $this->fail('A failed history write must fail the canonical quest write.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('reject source', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_owners}')->fetchField());
  }

  public function testIgnoredQuestUpdateRollsBackSourceHistory(): void {
    [$service, $db] = $this->questWriteFixture();
    $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $db->delete('dc_canonical_quest_source_versions')->execute();
    $db->getClientConnection()->exec('CREATE TRIGGER ignore_quest_update BEFORE UPDATE ON dc_canonical_quests BEGIN SELECT RAISE(IGNORE); END');
    try {
      $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Updated'));
      $this->fail('An ignored quest update must not return a source receipt.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_source_write_mismatch:quest:name', $exception->getMessage());
    }
    $this->assertSame('Original', $db->query('SELECT name FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
  }

  public function testAlteredQuestInsertRollsBackSourceHistory(): void {
    [$service, $db] = $this->questWriteFixture();
    $db->getClientConnection()->exec('CREATE TRIGGER alter_quest_insert AFTER INSERT ON dc_canonical_quests BEGIN UPDATE dc_canonical_quests SET created_at = 0 WHERE id = NEW.id; END');
    try {
      $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
      $this->fail('An altered quest insert must not return a source receipt.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_source_write_mismatch:quest:created_at', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_owners}')->fetchField());
  }

  public function testCreateOnlyReceiptIncludesSourceWithoutChangingExistingQuest(): void {
    [$service, $db] = $this->questWriteFixture();
    $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $db->delete('dc_canonical_quest_source_versions')->execute();
    $transaction = $db->startTransaction();
    $receipt = $service->saveStorylineQuestRecord($this->questWriteRecord('owner', 'Ignored'), TRUE);
    unset($transaction);
    $this->assertFalse($receipt['created']);
    $this->assertSame('1.0.0', $receipt['version']);
    $this->assertSame('Original', $db->query('SELECT name FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame($receipt['source_hash'], $db->query('SELECT source_hash FROM {dc_canonical_quest_source_versions}')->fetchField());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
  }

  public function testGeneratedQuestWriterCannotReplaceAnotherStoryline(): void {
    [$service, $db] = $this->questWriteFixture();
    $transaction = $db->startTransaction();
    $service->saveStorylineQuestRecord($this->questWriteRecord('owner', 'Original'));
    unset($transaction);
    try {
      $service->saveGeneratedQuestRecord($this->questWriteRecord('other', 'Replacement'));
      $this->fail('A generated quest must not replace another storyline owner.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_record_owned_elsewhere:quest:owner', $exception->getMessage());
    }
    $row = $db->select('dc_canonical_quests', 'q')->fields('q')->condition('template_id', 'quest')->execute()->fetchAssoc();
    $this->assertSame('owner', $row['storyline_template_id']);
    $this->assertSame('Original', $row['name']);
  }

  public function testGeneratedUnownedQuestCanBeUpdatedWithoutTakingOwnership(): void {
    [$service, $db] = $this->questWriteFixture();
    $record = $this->questWriteRecord('', 'Original');
    $this->assertTrue($service->saveGeneratedQuestRecord($record)['created']);
    $record['name'] = 'Updated';
    $this->assertFalse($service->saveGeneratedQuestRecord($record)['created']);
    $row = $db->select('dc_canonical_quests', 'q')->fields('q')->condition('template_id', 'quest')->execute()->fetchAssoc();
    $this->assertNull($row['storyline_template_id']);
    $this->assertSame('Updated', $row['name']);
  }

  public function testQuestOwnerConflictIsRejectedAcrossVersions(): void {
    [$service, $db] = $this->questWriteFixture();
    $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $other = $this->questWriteRecord('other', 'Replacement');
    $other['version'] = '2.0.0';
    try {
      $service->saveGeneratedQuestRecord($other);
      $this->fail('A new version must not bypass the quest owner check.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_record_owned_elsewhere:quest:owner', $exception->getMessage());
    }
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
  }

  public function testQuestOwnerRejectsCaseInsensitiveLegacyIdentityCollision(): void {
    [$service, $db] = $this->questWriteFixture(':memory:', TRUE);
    $db->insert('dc_canonical_quests')->fields([
      'template_id' => 'QUEST', 'version' => '1.0.0', 'storyline_template_id' => 'owner', 'name' => 'Original',
    ])->execute();
    try {
      $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Replacement'));
      $this->fail('A collated match must not be updated under a different exact identity.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_record_identity_conflict:quest', $exception->getMessage());
    }
    $row = $db->select('dc_canonical_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->assertSame('QUEST', $row['template_id']);
    $this->assertSame('Original', $row['name']);
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_owners}')->fetchField());
  }

  public function testQuestOwnerRejectsIdentityCollisionAfterInitialization(): void {
    [$service, $db] = $this->questWriteFixture(':memory:', TRUE);
    $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $db->insert('dc_canonical_quests')->fields([
      'template_id' => 'QUEST', 'version' => '2.0.0', 'storyline_template_id' => 'owner', 'name' => 'Conflicting',
    ])->execute();
    try {
      $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Replacement'));
      $this->fail('A collated alias must not be accepted after ownership initialization.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_record_identity_conflict:quest', $exception->getMessage());
    }
    $this->assertSame('Original', $db->query("SELECT name FROM {dc_canonical_quests} WHERE version = '1.0.0'")->fetchField());
  }

  public function testQuestOwnerSurvivesDeletionOfAllQuestVersions(): void {
    [$service, $db] = $this->questWriteFixture();
    $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $db->delete('dc_canonical_quests')->condition('template_id', 'quest')->execute();
    try {
      $service->saveGeneratedQuestRecord($this->questWriteRecord('other', 'Replacement'));
      $this->fail('Deleting versions must not transfer ownership.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_record_owned_elsewhere:quest:owner', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
  }

  public function testQuestOwnerInitializationRejectsConflictingLegacyVersions(): void {
    [$service, $db] = $this->questWriteFixture();
    $db->insert('dc_canonical_quests')->fields([
      'template_id' => 'quest', 'version' => '1.0.0', 'storyline_template_id' => 'owner',
    ])->execute();
    $db->insert('dc_canonical_quests')->fields([
      'template_id' => 'quest', 'version' => '2.0.0', 'storyline_template_id' => 'other',
    ])->execute();
    try {
      $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Replacement'));
      $this->fail('Conflicting legacy versions must not initialize an owner.');
    }
    catch (\DomainException $exception) {
      $this->assertStringStartsWith('storyline_quest_record_owned_elsewhere:quest:', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_owners}')->fetchField());
  }

  public function testQuestOwnerRejectsCorruptUninitializedAuthority(): void {
    [$service, $db] = $this->questWriteFixture();
    $db->insert('dc_canonical_quest_owners')->fields([
      'template_id' => 'quest', 'initialized' => 0, 'storyline_template_id' => 'owner',
    ])->execute();
    try {
      $service->saveGeneratedQuestRecord($this->questWriteRecord('other', 'Replacement'));
      $this->fail('A corrupt authority must not be reinitialized.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_owner_record_invalid:quest', $exception->getMessage());
    }
    $this->assertSame('owner', $db->query('SELECT storyline_template_id FROM {dc_canonical_quest_owners}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
  }

  public function testQuestOwnerRollsBackWithOuterTransaction(): void {
    [$service, $db] = $this->questWriteFixture();
    $transaction = $db->startTransaction();
    $service->saveStorylineQuestRecord($this->questWriteRecord('owner', 'Original'));
    $transaction->rollBack();
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_owners}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $this->assertTrue($service->saveGeneratedQuestRecord($this->questWriteRecord('other', 'New'))['created']);
  }

  public function testQuestOwnerSerializesConcurrentDifferentVersions(): void {
    $path = tempnam(sys_get_temp_dir(), 'quest-owner-');
    $this->assertIsString($path);
    try {
      [$first, $first_db] = $this->questWriteFixture($path);
      $options = ['database' => $path];
      $second_db = new Connection(Connection::open($options), $options);
      $second_db->query('PRAGMA busy_timeout = 0');
      $second = new CanonicalQuestTemplateService($second_db);
      $transaction = $first_db->startTransaction();
      $first->saveStorylineQuestRecord($this->questWriteRecord('owner', 'Original'));
      $other = $this->questWriteRecord('other', 'Replacement');
      $other['version'] = '2.0.0';
      try {
        $second->saveGeneratedQuestRecord($other);
        $this->fail('A concurrent writer must not bypass the owner lock.');
      }
      catch (\Exception $exception) {
        $this->assertStringContainsString('locked', strtolower($exception->getMessage()));
      }
      unset($transaction);
      try {
        $second->saveGeneratedQuestRecord($other);
        $this->fail('A later version must not acquire another owner.');
      }
      catch (\DomainException $exception) {
        $this->assertSame('storyline_quest_record_owned_elsewhere:quest:owner', $exception->getMessage());
      }
      $this->assertSame(1, (int) $second_db->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    }
    finally {
      unset($transaction, $first, $first_db, $second, $second_db);
      unlink($path);
    }
  }

  public function testStorylineCannotClaimExistingUnownedQuestImplicitly(): void {
    [$service, $db] = $this->questWriteFixture();
    $service->saveGeneratedQuestRecord($this->questWriteRecord('', 'Original'));
    $transaction = $db->startTransaction();
    try {
      $service->saveStorylineQuestRecord($this->questWriteRecord('owner', 'Replacement'), TRUE);
      $this->fail('Create-only must not silently claim an unowned quest.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_record_owned_elsewhere:quest:', $exception->getMessage());
    }
    $row = $db->select('dc_canonical_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->assertNull($row['storyline_template_id']);
    $this->assertSame('Original', $row['name']);
  }

  public function testQuestReferenceRepairCannotTransferOwnership(): void {
    [$service, $db] = $this->questWriteFixture();
    $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $assessment = $service->assessStorylineReferenceRepairs(['quest'], 'other');
    $this->assertSame([], $assessment['repairs']);
    $this->assertSame([['template_id' => 'quest', 'current_owner' => 'owner', 'requested_storyline' => 'other']], $assessment['blocked']);
    try {
      $service->planStorylineReferenceRepairs(['quest'], 'other');
      $this->fail('A remediation plan must not transfer a quest.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_record_owned_elsewhere:quest:owner', $exception->getMessage());
    }
    try {
      $service->applyStorylineReferenceRepair([
        'template_id' => 'quest', 'version' => '1.0.0', 'storyline_template_id' => 'other',
        'expected_row_hash' => str_repeat('0', 64),
      ]);
      $this->fail('A crafted remediation must not transfer a quest.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_record_owned_elsewhere:quest:owner', $exception->getMessage());
    }
    $this->assertSame('owner', $db->query("SELECT storyline_template_id FROM {dc_canonical_quests} WHERE template_id = 'quest'")->fetchField());
  }

  public function testQuestReferenceRepairMayAlignTheExistingOwnersMetadata(): void {
    [$service, $db] = $this->questWriteFixture();
    $original = $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $plans = $service->planStorylineReferenceRepairs(['quest'], 'owner');
    $this->assertCount(1, $plans);
    $receipt = $service->applyStorylineReferenceRepair($plans[0]);
    $this->assertTrue($receipt['storyline_references_repaired']);
    $row = $db->query("SELECT storyline_template_id, story_impact FROM {dc_canonical_quests} WHERE template_id = 'quest'")->fetchAssoc();
    $this->assertSame('owner', $row['storyline_template_id']);
    $this->assertSame('owner', json_decode($row['story_impact'], TRUE, 512, JSON_THROW_ON_ERROR)['storyline_id']);
    $before = $service->loadRecordedQuestSource('quest', '1.0.0', $original['source_hash']);
    $after = $service->loadRecordedQuestSource('quest', '1.0.0', $receipt['source_hash']);
    $this->assertNotSame($original['source_hash'], $receipt['source_hash']);
    $this->assertSame([], json_decode($before['snapshot']['source']['story_impact'], TRUE, 512, JSON_THROW_ON_ERROR));
    $this->assertSame('owner', json_decode($after['snapshot']['source']['story_impact'], TRUE, 512, JSON_THROW_ON_ERROR)['storyline_id']);
  }

  public function testIgnoredQuestReferenceRepairRollsBackSourceHistory(): void {
    [$service, $db] = $this->questWriteFixture();
    $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $db->delete('dc_canonical_quest_source_versions')->execute();
    $plan = $service->planStorylineReferenceRepairs(['quest'], 'owner')[0];
    $db->getClientConnection()->exec('CREATE TRIGGER ignore_quest_update BEFORE UPDATE ON dc_canonical_quests BEGIN SELECT RAISE(IGNORE); END');
    try {
      $service->applyStorylineReferenceRepair($plan);
      $this->fail('An ignored repair must not return a source receipt.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_source_write_mismatch:quest:story_impact', $exception->getMessage());
    }
    $this->assertSame('[]', $db->query('SELECT story_impact FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
  }

  public function testQuestReferenceRepairReportsMismatchedOwnerAuthority(): void {
    [$service, $db] = $this->questWriteFixture();
    $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $db->update('dc_canonical_quests')->fields(['storyline_template_id' => 'other'])->condition('template_id', 'quest')->execute();
    $assessment = $service->assessStorylineReferenceRepairs(['quest'], 'owner');
    $this->assertSame([], $assessment['repairs']);
    $this->assertSame('owner_record_mismatch', $assessment['blocked'][0]['reason']);
    $this->assertSame('owner', $assessment['blocked'][0]['current_owner']);
    $this->assertSame('other', $assessment['blocked'][0]['record_owner']);
    $this->expectExceptionMessage('storyline_quest_owner_record_mismatch:quest');
    $service->planStorylineReferenceRepairs(['quest'], 'owner');
  }

  public function testQuestReferenceRepairConflictRollsBackOwnerInitialization(): void {
    [$service, $db] = $this->questWriteFixture();
    $db->insert('dc_canonical_quests')->fields([
      'template_id' => 'quest', 'version' => '1.0.0', 'storyline_template_id' => 'owner',
      'story_impact' => '{}',
    ])->execute();
    try {
      $service->applyStorylineReferenceRepair([
        'template_id' => 'quest', 'version' => '1.0.0', 'storyline_template_id' => 'owner',
        'expected_row_hash' => str_repeat('0', 64),
      ]);
      $this->fail('A stale repair must not initialize ownership.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('quest_storyline_reference_revision_conflict:quest', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_owners}')->fetchField());
  }

  private function legacyQuestCaptureFixture(): array {
    [$service, $db] = $this->questWriteFixture();
    $db->query('CREATE TABLE {dungeoncrawler_content_definition_quarantine} (id INTEGER PRIMARY KEY, family TEXT NOT NULL, definition_id TEXT NOT NULL)');
    $service->saveGeneratedQuestRecord($this->questWriteRecord('owner', 'Original'));
    $db->delete('dc_canonical_quest_source_versions')->execute();
    $db->delete('dc_canonical_quest_owners')->execute();
    return [$service, $db, $service->describeStorylineQuestSource('quest', '1.0.0')];
  }

  private function questWriteFixture(string $database = ':memory:', bool $case_insensitive = FALSE): array {
    $options = ['database' => $database];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_canonical_quests} (
      id INTEGER PRIMARY KEY AUTOINCREMENT, template_id TEXT' . ($case_insensitive ? ' COLLATE NOCASE' : '') . ', version TEXT, name TEXT, description TEXT, quest_type TEXT,
      level_min INTEGER, level_max INTEGER, tags TEXT, prerequisites TEXT, estimated_duration_minutes INTEGER,
      storyline_template_id TEXT, entry_point_actor_id TEXT, entry_point_location_id TEXT, contract_hash TEXT,
      objectives_schema TEXT, rewards_schema TEXT, story_impact TEXT, created_at INTEGER, updated_at INTEGER,
      UNIQUE(template_id, version)
    )');
    $db->query('CREATE TABLE {dc_canonical_quest_owners} (template_id TEXT' . ($case_insensitive ? ' COLLATE NOCASE' : '') . ' PRIMARY KEY, lock_marker INTEGER NOT NULL DEFAULT 0, initialized INTEGER NOT NULL DEFAULT 0, storyline_template_id TEXT)');
    $db->query('CREATE TABLE {dc_canonical_quest_source_versions} (source_hash TEXT COLLATE NOCASE PRIMARY KEY, template_id TEXT COLLATE NOCASE NOT NULL, version TEXT NOT NULL, source_data TEXT NOT NULL, captured_at INTEGER NOT NULL)');
    return [new CanonicalQuestTemplateService($db), $db];
  }

  private function questWriteRecord(string $owner, string $name): array {
    return [
      'template_id' => 'quest', 'version' => '1.0.0', 'storyline_template_id' => $owner,
      'name' => $name, 'description' => '', 'quest_type' => 'story', 'level_min' => 1, 'level_max' => 1,
      'tags' => [], 'prerequisites' => [], 'estimated_duration_minutes' => 1,
      'entry_point_actor_id' => NULL, 'entry_point_location_id' => NULL,
      'objectives_schema' => [['phase' => 1, 'objectives' => []]],
      'rewards_schema' => [], 'story_impact' => [],
    ];
  }

  public function testQuestSourceReferencesIncludeNestedObjectivesAndLootWithoutClassifyingTargets(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->update('dc_canonical_quests')->fields([
      'entry_point_actor_id' => 'guide',
      'entry_point_location_id' => 'opening-scene',
      'objectives_schema' => json_encode([['phase' => 1, 'objectives' => [[
        'type' => 'composite',
        'target' => 'ambiguous',
        'children' => [['type' => 'collect', 'item' => '{item_name}', 'location_id' => 'room']],
      ]]]], JSON_THROW_ON_ERROR),
      'rewards_schema' => '{"items":{"loot_table":"treasure"}}',
    ])->condition('template_id', 'quest')->execute();
    $pin = $service->describeStorylineQuestSource('quest', '1.0.0');
    $this->assertSame([
      ['kind' => 'actor', 'path' => 'entry_point_actor_id', 'value' => 'guide'],
      ['kind' => 'location', 'path' => 'entry_point_location_id', 'value' => 'opening-scene'],
      ['kind' => 'unclassified_target', 'path' => 'objectives_schema[0].objectives[0].target', 'value' => 'ambiguous'],
      ['kind' => 'item', 'path' => 'objectives_schema[0].objectives[0].children[0].item', 'value' => '{item_name}'],
      ['kind' => 'location', 'path' => 'objectives_schema[0].objectives[0].children[0].location_id', 'value' => 'room'],
      ['kind' => 'loot_table', 'path' => 'rewards_schema.items.loot_table', 'value' => 'treasure'],
    ], CanonicalQuestTemplateService::describeStorylineQuestReferences('quest', $pin));
  }

  public function testQuestSourceReferencesRejectMalformedObjectives(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->update('dc_canonical_quests')->fields(['objectives_schema' => '[{"phase":1}]'])
      ->condition('template_id', 'quest')->execute();
    $pin = $service->describeStorylineQuestSource('quest', '1.0.0');
    $this->expectExceptionMessage('storyline_quest_reference_phase_invalid:quest:0');
    CanonicalQuestTemplateService::describeStorylineQuestReferences('quest', $pin);
  }

  /**
   * Reference capture includes each nested field the tracker can inspect.
   */
  public function testQuestSourceReferencesIncludeRuntimeNestedObjectiveFields(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->update('dc_canonical_quests')->fields([
      'objectives_schema' => '[{"objectives":[{"type":"composite","objectives":[{"item":"key","sub_objectives":[{"location_id":"room"}]}]}]}]',
    ])->condition('template_id', 'quest')->execute();
    $pin = $service->describeStorylineQuestSource('quest', '1.0.0');
    $this->assertSame([
      ['kind' => 'item', 'path' => 'objectives_schema[0].objectives[0].objectives[0].item', 'value' => 'key'],
      [
        'kind' => 'location',
        'path' => 'objectives_schema[0].objectives[0].objectives[0].sub_objectives[0].location_id',
        'value' => 'room',
      ],
    ], CanonicalQuestTemplateService::describeStorylineQuestReferences('quest', $pin));
  }

  /**
   * Object-shaped children cannot become empty lists through decoding.
   */
  public function testQuestSourceRejectsObjectInsteadOfNestedObjectiveList(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->update('dc_canonical_quests')->fields([
      'objectives_schema' => '[{"objectives":[{"type":"composite","sub_objectives":{}}]}]',
    ])->condition('template_id', 'quest')->execute();
    $pin = $service->describeStorylineQuestSource('quest', '1.0.0');
    $this->expectExceptionMessage('storyline_quest_reference_children_invalid:objectives_schema[0].objectives[0]:sub_objectives');
    CanonicalQuestTemplateService::describeStorylineQuestReferences('quest', $pin);
  }

  public function testQuestSourceReferencesIncludeRewardItemForms(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->update('dc_canonical_quests')->fields([
      'objectives_schema' => '[]',
      'rewards_schema' => '{"items":["key",{"item_id":"sword"},{"id":"shield"}],"reputation":[{"institution":"guild","amount":2}]}',
    ])->condition('template_id', 'quest')->execute();
    $pin = $service->describeStorylineQuestSource('quest', '1.0.0');
    $this->assertSame([
      ['kind' => 'item', 'path' => 'rewards_schema.items[0]', 'value' => 'key'],
      ['kind' => 'item', 'path' => 'rewards_schema.items[1].item_id', 'value' => 'sword'],
      ['kind' => 'item', 'path' => 'rewards_schema.items[2].id', 'value' => 'shield'],
      ['kind' => 'institution', 'path' => 'rewards_schema.reputation[0].institution', 'value' => 'guild'],
    ], CanonicalQuestTemplateService::describeStorylineQuestReferences('quest', $pin));
  }

  public function testQuestSourceReferencesKeepNonemptyPrerequisitesUnresolved(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->update('dc_canonical_quests')->fields([
      'objectives_schema' => '[]',
      'prerequisites' => '{"completed_quests":["another"],"items":["key"]}',
    ])->condition('template_id', 'quest')->execute();
    $pin = $service->describeStorylineQuestSource('quest', '1.0.0');
    $this->assertSame([[
      'kind' => 'unresolved_prerequisites',
      'path' => 'prerequisites',
      'value' => '{"completed_quests":["another"],"items":["key"]}',
    ]], CanonicalQuestTemplateService::describeStorylineQuestReferences('quest', $pin));
  }

  public function testQuestSourceReferencesRejectInvalidReputation(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->update('dc_canonical_quests')->fields([
      'objectives_schema' => '[]', 'rewards_schema' => '{"reputation":[{"institution":""}]}',
    ])->condition('template_id', 'quest')->execute();
    $pin = $service->describeStorylineQuestSource('quest', '1.0.0');
    $this->expectExceptionMessage('storyline_quest_reference_reputation_entry_invalid:quest:0');
    CanonicalQuestTemplateService::describeStorylineQuestReferences('quest', $pin);
  }

  public function testQuestSourceReferencesRejectEmptyRewardItem(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->update('dc_canonical_quests')->fields([
      'objectives_schema' => '[]', 'rewards_schema' => '{"items":[""]}',
    ])->condition('template_id', 'quest')->execute();
    $pin = $service->describeStorylineQuestSource('quest', '1.0.0');
    $this->expectExceptionMessage('storyline_quest_reference_reward_entry_invalid:quest:rewards_schema.items[0]');
    CanonicalQuestTemplateService::describeStorylineQuestReferences('quest', $pin);
  }

  public function testQuestSourceReferencesRejectLootTableInsideItemList(): void {
    [$service, $db] = $this->questSourceFixture();
    $db->update('dc_canonical_quests')->fields([
      'objectives_schema' => '[]', 'rewards_schema' => '{"items":[{"loot_table":"treasure"}]}',
    ])->condition('template_id', 'quest')->execute();
    $pin = $service->describeStorylineQuestSource('quest', '1.0.0');
    $this->expectExceptionMessage('storyline_quest_reference_reward_entry_invalid:quest:rewards_schema.items[0]');
    CanonicalQuestTemplateService::describeStorylineQuestReferences('quest', $pin);
  }

  public function testQuestSourceReferencesRejectTamperedPin(): void {
    [$service] = $this->questSourceFixture();
    $pin = $service->describeStorylineQuestSource('quest', '1.0.0');
    $pin['snapshot']['source']['rewards_schema'] = '{"items":["changed"]}';
    $this->expectExceptionMessage('storyline_quest_source_pin_integrity_invalid:quest');
    CanonicalQuestTemplateService::describeStorylineQuestReferences('quest', $pin);
  }

  private function questSourceFixture(): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_definition_quarantine} (id INTEGER, family TEXT, definition_id TEXT)');
    $db->query('CREATE TABLE {dc_canonical_quests} (template_id TEXT, version TEXT, name TEXT, quest_type TEXT, objectives_schema TEXT, rewards_schema TEXT, prerequisites TEXT, entry_point_actor_id TEXT, entry_point_location_id TEXT)');
    $db->insert('dc_canonical_quests')->fields([
      'template_id' => 'quest', 'version' => '1.0.0', 'name' => 'Quest',
      'quest_type' => 'story', 'objectives_schema' => '[{"phase":"first"}]',
      'rewards_schema' => '{}',
    ])->execute();
    return [new CanonicalQuestTemplateService($db), $db];
  }

  /**
   * An escort task is published with its escort objective and destination.
   *
   * @covers ::questRecord
   * @covers ::objective
   */
  public function testEscortTaskPublishesItsAuthoredObjective(): void {
    $record = $this->builder()->questRecord(
      ['task_id' => 'escort-north', 'chapter_id' => 'chapter-1', 'scene_id' => 'road', 'goal_text' => ''],
      [[
        'objective_id' => 'reach-the-road',
        'task_id' => 'escort-north',
        'type' => 'escort',
        'destination' => 'north-road',
        'description' => 'Bring the clan to the north road.',
        'next_step' => 'Lead the clan out of the camp.',
      ]],
      ['entry_actor_id' => 'captain', 'objects' => ['items' => ['generation_specs' => [
        ['item_id' => 'clan-token', 'quest_id' => 'escort-north', 'acquisition' => 'reward'],
        ['item_id' => 'map', 'quest_id' => 'escort-north', 'acquisition' => 'found'],
      ]]]],
      'the-clans-blight',
    );
    $objective = $record['objectives_schema'][0]['objectives'][0];

    $this->assertSame(StorylineQuestRecordBuilder::scopedQuestId('the-clans-blight', 'escort-north'), $record['template_id']);
    $this->assertSame('the-clans-blight', $record['storyline_template_id']);
    $this->assertSame('Bring the clan to the north road.', $record['description']);
    $this->assertSame(['clan-token'], $record['rewards_schema']['items']);
    $this->assertSame('escort', $objective['type']);
    $this->assertSame('north-road', $objective['destination']);
    $this->assertSame('north-road', $objective['destination_id']);
    $this->assertArrayNotHasKey('target', $objective, 'No target is invented for a type that has none.');
    $this->assertSame('flag', $objective['completion_criteria']['kind']);
    $this->assertSame([], (ObjectiveTypeTestFactory::service())->validateObjectivePhases($record['objectives_schema']));
  }

  public function testCanonicalLocationIdDoesNotPublishLegacyLocationFields(): void {
    $objective = $this->builder()->objective([
      'objective_id' => 'escort-clan',
      'type' => 'escort',
      'location_id' => 'north-road',
      'description' => 'Escort the clan.',
    ]);

    $this->assertSame('north-road', $objective['location_id']);
    $this->assertArrayNotHasKey('destination', $objective);
    $this->assertArrayNotHasKey('destination_id', $objective);
    $this->assertArrayNotHasKey('location', $objective);
  }

  /**
   * A counted objective takes its count from the row and nowhere else.
   *
   * @covers ::objective
   * @covers ::rowErrors
   */
  public function testCountedObjectiveUsesTheAuthoredCount(): void {
    $row = ['objective_id' => 'thin-the-pack', 'type' => 'kill', 'target' => 'wolf', 'required' => 3];
    $objective = $this->builder()->objective($row);
    $this->assertSame(3, $objective['target_count']);
    $this->assertSame(3, $objective['completion_criteria']['target_count']);
    $this->assertSame([], $this->builder()->rowErrors($row));

    unset($row['required']);
    $this->assertNull($this->builder()->objective($row)['target_count']);
    $this->assertStringContainsString('Set required to the number needed', implode(' ', $this->builder()->rowErrors($row)));
  }

  public function testPlayerGuidanceFieldsAreProjectedToCanonicalObjective(): void {
    $objective = $this->builder()->objective([
      'objective_id' => 'meet-gribbles',
      'type' => 'interact',
      'target' => 'gribbles_rindsworth',
      'target_label' => 'Gribbles Rindsworth',
      'target_aliases' => ['Gribbles', 'the fence'],
      'wayfinding_hint' => "Look for Gribbles' corner in the tavern.",
    ]);
    $this->assertSame('Gribbles Rindsworth', $objective['target_label']);
    $this->assertSame(['Gribbles', 'the fence'], $objective['target_aliases']);
    $this->assertSame("Look for Gribbles' corner in the tavern.", $objective['wayfinding_hint']);
  }

  /**
   * A location context anchors a collected item in the published quest.
   *
   * @covers ::rowErrors
   * @covers ::objective
   */
  public function testCollectObjectiveCarriesItsLocationAnchor(): void {
    $row = [
      'objective_id' => 'retrieve-trimmer',
      'type' => 'collect',
      'item' => 'ltba-magical-hedge-trimmer',
      'location' => 'ltba-tomb-hazard-room',
      'required' => 1,
      'description' => 'Recover the hedge trimmer from the tomb.',
    ];

    $this->assertSame([], $this->builder()->rowErrors($row));
    $objective = $this->builder()->objective($row);
    $this->assertSame('ltba-tomb-hazard-room', $objective['location']);
    $this->assertSame('ltba-tomb-hazard-room', $objective['location_id']);
  }

  /**
   * A row that sets another type's target field is rejected.
   *
   * @covers ::rowErrors
   */
  public function testRowSettingAnotherTypesTargetIsRejected(): void {
    $errors = $this->builder()->rowErrors([
      'objective_id' => 'mixed', 'type' => 'explore', 'location' => 'cave', 'target' => 'wolf',
    ]);
    $this->assertSame(["Objective 'mixed' has type 'explore' but sets 'target', which that type does not use. Use 'location'."], $errors);
  }

  /**
   * A persuasion objective is an interact objective that requires a Request.
   *
   * @covers ::rowErrors
   * @covers ::objective
   */
  public function testRequestRequirementIsPublishedAndOnlyValidOnInteract(): void {
    $row = ['objective_id' => 'win-the-chieftain', 'type' => 'interact', 'target' => 'blackroot-chieftain', 'requires_check' => 'request'];

    $this->assertSame([], $this->builder()->rowErrors($row));
    $this->assertSame('request', $this->builder()->objective($row)['requires_check']);
    $this->assertStringContainsString('only an interact objective uses', implode(' ', $this->builder()->rowErrors(['type' => 'explore', 'target' => '', 'location' => 'cave'] + $row)));
    $this->assertStringContainsString("requires_check 'intimidate'", implode(' ', $this->builder()->rowErrors(['requires_check' => 'intimidate'] + $row)));
    $this->assertStringContainsString('names no target', implode(' ', $this->builder()->rowErrors(['target' => ''] + $row)));
    $this->assertArrayNotHasKey('requires_check', $this->builder()->objective(['requires_check' => ''] + $row));
  }

  /**
   * A task with no objective rows has no record; none is generated for it.
   *
   * @covers ::questRecord
   */
  public function testTaskWithoutObjectiveRowsHasNoRecord(): void {
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('storyline_quest_record_objective_required:lonely-task');
    $this->builder()->questRecord(['task_id' => 'lonely-task'], [], [], 'the-clans-blight');
  }

  private function builder(): StorylineQuestRecordBuilder {
    return new StorylineQuestRecordBuilder(ObjectiveTypeTestFactory::service());
  }

  public function testFixedSearchClueIsProjectedOnlyForExploreObjectives(): void {
    $row = ['objective_id' => 'find-manhole', 'type' => 'explore', 'location' => 'street', 'search_narration' => 'Rats slip beneath a manhole cover.'];
    $builder = $this->builder();
    $this->assertSame([], $builder->rowErrors($row));
    $objective = $builder->objective($row);
    $this->assertSame('street', $objective['location_id']);
    $this->assertSame($row['search_narration'], $objective['search_narration']);
    $this->assertStringContainsString('only an explore objective uses', implode(' ', $builder->rowErrors(['type' => 'interact'] + $row)));
  }

  public function testScopedQuestIdIsDeterministicAndStorylineScoped(): void {
    $first = StorylineQuestRecordBuilder::scopedQuestId('story-a', 'report-in');
    $this->assertSame($first, StorylineQuestRecordBuilder::scopedQuestId('story-a', 'report-in'));
    $this->assertNotSame($first, StorylineQuestRecordBuilder::scopedQuestId('story-b', 'report-in'));
    $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9_-]{0,99}$/', $first);
    $this->assertStringStartsWith('story-a-report-in-', $first);
  }

  public function testScopedQuestIdCapsLengthAndRejectsEmptyIdentity(): void {
    $long = StorylineQuestRecordBuilder::scopedQuestId(str_repeat('a', 150), str_repeat('b', 150));
    $this->assertLessThanOrEqual(100, strlen($long));
    $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9_-]{0,99}$/', $long);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('storyline_quest_record_identity_required');
    StorylineQuestRecordBuilder::scopedQuestId('story', '   ');
  }

  /**
   * Builder rewards and prerequisites come from the dependency projection.
   *
   * @covers ::questRecord
   */
  public function testProjectionDrivesRewardsAndPrerequisitesOnRocksFixture(): void {
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/quest_subsystem/rocks-shaped.json'), TRUE);
    $payload = $fixture['payload'];
    $record = $this->builder()->questRecord(
      $payload['process_flow']['tasks'][0],
      $payload['process_flow']['objective_completion_criteria'],
      $payload,
      'rocks-shaped-story',
    );

    $this->assertSame(['xp' => 60, 'gold' => 0, 'items' => []], $record['rewards_schema']);
    $this->assertNotSame(QuestRewardContract::DEFAULT_BASE_XP, $record['rewards_schema']['xp']);
    $this->assertSame([], $record['prerequisites']);
  }

  /**
   * A reward item and an unlock edge are published on the dependent quest.
   *
   * @covers ::questRecord
   */
  public function testProjectionPublishesQuestRewardsAndPrerequisites(): void {
    $payload = [
      'process_flow' => [
        'tasks' => [
          ['task_id' => 'prep', 'goal_text' => 'Prepare', 'chapter_id' => 'chapter-one', 'scene_id' => 'scene-one'],
          [
            'task_id' => 'finish',
            'goal_text' => 'Finish',
            'chapter_id' => 'chapter-one',
            'scene_id' => 'scene-one',
            'unlocks_after' => ['prep'],
          ],
        ],
      ],
      'objects' => [
        'items' => [
          'generation_specs' => [[
            'item_id' => 'synthetic-reward-item',
            'acquisition' => 'reward',
            'quest_id' => 'finish',
            'purpose' => 'Awarded with 25 gold.',
          ]],
        ],
      ],
    ];
    $rows = [[
      'objective_id' => 'finish-step',
      'task_id' => 'finish',
      'type' => 'explore',
      'location' => 'courtyard',
      'description' => 'Look around.',
    ]];
    $record = $this->builder()->questRecord($payload['process_flow']['tasks'][1], $rows, $payload, 'synthetic-story');

    $this->assertSame(['xp' => 60, 'gold' => 25, 'items' => ['synthetic-reward-item']], $record['rewards_schema']);
    $this->assertSame(
      ['completed_quests' => [StorylineQuestRecordBuilder::scopedQuestId('synthetic-story', 'prep')]],
      $record['prerequisites'],
    );
  }

}
