<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\CampaignSubjectRegistryService;
use Drupal\dungeoncrawler_content\Service\InstitutionLibraryService;
use Drupal\dungeoncrawler_content\Service\InstitutionNormalizationService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Covers campaign subject-registry institution resolution.
 *
 * @group dungeoncrawler_content
 * @group social
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\CampaignSubjectRegistryService
 */
class CampaignSubjectRegistryServiceTest extends UnitTestCase {

  /**
   * @covers ::resolveOrCreateInstitutionSubject
   */
  public function testResolveOrCreateInstitutionSubjectInsertsNewRegistryRow(): void {
    $captured_fields = [];
    $database = $this->createMock(Connection::class);
    $database->method('schema')->willReturn($this->buildSchemaMock(TRUE));
    $database->expects($this->once())
      ->method('select')
      ->with('dc_campaign_subject_registry', 'r')
      ->willReturn($this->buildSelectQueryMock(NULL));
    $database->expects($this->once())
      ->method('insert')
      ->with('dc_campaign_subject_registry')
      ->willReturn($this->buildInsertQueryMock($captured_fields, 77));
    $database->expects($this->never())->method('update');

    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(FALSE);
    $relationships->expects($this->never())
      ->method('upsertRuntimeRelationship');

    // A new campaign subject is recorded in the institution library.
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->expects($this->once())
      ->method('ensureRecord')
      ->with('ancestry', 'Elf', 'campaign_runtime')
      ->willReturn('elf');
    $service = new CampaignSubjectRegistryService(
      $database,
      new InstitutionNormalizationService(),
      $relationships,
      $library
    );

    $result = $service->resolveOrCreateInstitutionSubject(42, [
      'domain' => 'race',
      'display_name' => 'Elf',
      'source_asset_type' => 'character_template',
      'source_asset_id' => 'template_elf_inventor',
    ]);

    $this->assertSame(77, $result['id']);
    $this->assertSame('institution_ancestry_elf', $result['subject_id']);
    $this->assertSame('institution', $captured_fields['subject_kind']);
    $this->assertSame('ancestry', $captured_fields['subject_domain']);
    $this->assertSame('ancestry:elf', $captured_fields['subject_key']);
    $this->assertSame('Elf', $captured_fields['display_name']);
    $this->assertSame('elf', $captured_fields['normalized_label']);
    $this->assertSame('character_template', $captured_fields['source_asset_type']);
    $this->assertSame('template_elf_inventor', $captured_fields['source_asset_id']);
  }

  /**
   * @covers ::resolveOrCreateInstitutionSubject
   */
  public function testResolveOrCreateInstitutionSubjectUpdatesExistingRowAndLinksParent(): void {
    $captured_fields = [];
    $database = $this->createMock(Connection::class);
    $database->method('schema')->willReturn($this->buildSchemaMock(TRUE));
    $database->expects($this->once())
      ->method('select')
      ->with('dc_campaign_subject_registry', 'r')
      ->willReturn($this->buildSelectQueryMock([
        'id' => 14,
        'created' => 100,
      ]));
    $database->expects($this->once())
      ->method('update')
      ->with('dc_campaign_subject_registry')
      ->willReturn($this->buildUpdateQueryMock($captured_fields));
    $database->expects($this->once())
      ->method('delete')
      ->with('dc_campaign_relationships')
      ->willReturn($this->buildDeleteQueryMock());
    $database->expects($this->never())->method('insert');

    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->expects($this->once())
      ->method('upsertRuntimeRelationship')
      ->with(
        42,
        $this->callback(static function (array $relationship): bool {
          return ($relationship['source_type'] ?? '') === 'institution'
            && ($relationship['source_id'] ?? '') === 'institution_state_city-watch'
            && ($relationship['target_id'] ?? '') === 'institution_state_fordwatch-crown'
            && ($relationship['relationship_type'] ?? '') === 'institution_parent';
        })
      )
      ->willReturn(1);

    $service = new CampaignSubjectRegistryService(
      $database,
      new InstitutionNormalizationService(),
      $relationships
    );

    $result = $service->resolveOrCreateInstitutionSubject(42, [
      'domain' => 'watch',
      'display_name' => 'City Watch',
      'parent_subject_id' => 'institution_state_fordwatch-crown',
    ]);

    $this->assertSame(14, $result['id']);
    $this->assertSame('institution_state_city-watch', $result['subject_id']);
    $this->assertSame('state', $captured_fields['subject_domain']);
    $this->assertSame('City Watch', $captured_fields['display_name']);
    $this->assertSame('state:city-watch', $captured_fields['subject_key']);
  }

  /**
   * @covers ::resolveOrCreateInstitutionSubject
   */
  public function testResolveOrCreateInstitutionSubjectKeepsHierarchyWhenInputStatesNoParent(): void {
    $captured_fields = [];
    $database = $this->createMock(Connection::class);
    $database->method('schema')->willReturn($this->buildSchemaMock(TRUE));
    $database->method('select')->willReturn($this->buildSelectQueryMock(['id' => 14, 'created' => 100]));
    $database->method('update')->willReturn($this->buildUpdateQueryMock($captured_fields));
    $database->expects($this->never())->method('delete');

    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->expects($this->never())->method('upsertRuntimeRelationship');

    $service = new CampaignSubjectRegistryService($database, new InstitutionNormalizationService(), $relationships);
    $result = $service->resolveOrCreateInstitutionSubject(42, [
      'domain' => 'watch',
      'display_name' => 'City Watch',
    ]);

    $this->assertSame('institution_state_city-watch', $result['subject_id']);
  }

  /**
   * @covers ::resolveOrCreateInstitutionSubject
   */
  public function testResolveOrCreateInstitutionSubjectMatchesCanonicalRowEvenWhenProvenanceIsProvided(): void {
    $captured_fields = [];
    $captured_conditions = [];
    $database = $this->createMock(Connection::class);
    $database->method('schema')->willReturn($this->buildSchemaMock(TRUE));
    $database->expects($this->once())
      ->method('select')
      ->with('dc_campaign_subject_registry', 'r')
      ->willReturn($this->buildConditionCapturingSelectQueryMock($captured_conditions, [
        'id' => 19,
        'created' => 90,
        'subject_id' => 'institution_organization_wharf-consortium',
      ]));
    $database->expects($this->once())
      ->method('update')
      ->with('dc_campaign_subject_registry')
      ->willReturn($this->buildUpdateQueryMock($captured_fields));
    $database->expects($this->never())->method('insert');

    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(FALSE);
    $relationships->expects($this->never())
      ->method('upsertRuntimeRelationship');

    $service = new CampaignSubjectRegistryService(
      $database,
      new InstitutionNormalizationService(),
      $relationships
    );

    $result = $service->resolveOrCreateInstitutionSubject(42, [
      'domain' => 'faction',
      'display_name' => 'The Wharf Consortium',
      'source_asset_type' => 'library_faction',
      'source_asset_id' => 'wharf_consortium',
    ]);

    $this->assertSame(19, $result['id']);
    $this->assertSame('institution_organization_wharf-consortium', $result['subject_id']);
    $this->assertSame('institution_organization_wharf-consortium', $captured_fields['subject_id']);
    $this->assertSame('organization', $captured_fields['subject_domain']);
    $this->assertSame('library_faction', $captured_fields['source_asset_type']);
    $this->assertSame('wharf_consortium', $captured_fields['source_asset_id']);
    $this->assertSame(42, $captured_conditions['campaign_id'] ?? NULL);
    $this->assertSame('institution', $captured_conditions['subject_kind'] ?? NULL);
    $this->assertSame('organization', $captured_conditions['subject_domain'] ?? NULL);
    $this->assertSame('the-wharf-consortium', $captured_conditions['normalized_label'] ?? NULL);
    $this->assertArrayNotHasKey('source_asset_type', $captured_conditions);
    $this->assertArrayNotHasKey('source_asset_id', $captured_conditions);
  }

  /**
   * @covers ::resolveOrCreateInstitutionSubject
   */
  public function testResolveOrCreateInstitutionSubjectPreservesExistingSourceAssetProvenance(): void {
    $captured_fields = [];
    $database = $this->createMock(Connection::class);
    $database->method('schema')->willReturn($this->buildSchemaMock(TRUE));
    $database->expects($this->once())
      ->method('select')
      ->with('dc_campaign_subject_registry', 'r')
      ->willReturn($this->buildSelectQueryMock([
        'id' => 21,
        'created' => 91,
        'subject_id' => 'institution_organization_wharf-consortium',
        'source_asset_type' => 'library_faction',
        'source_asset_id' => 'wharf_consortium',
        'entity_ref' => 'entity_wharf_consortium',
        'status' => 'retired',
        'metadata_json' => json_encode([
          'legacy_note' => 'keep-me',
          'domain' => 'organization',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      ]));
    $database->expects($this->once())
      ->method('update')
      ->with('dc_campaign_subject_registry')
      ->willReturn($this->buildUpdateQueryMock($captured_fields));
    $database->expects($this->never())->method('insert');

    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(FALSE);
    $relationships->expects($this->never())
      ->method('upsertRuntimeRelationship');

    $service = new CampaignSubjectRegistryService(
      $database,
      new InstitutionNormalizationService(),
      $relationships
    );

    $result = $service->resolveOrCreateInstitutionSubject(42, [
      'domain' => 'faction',
      'display_name' => 'The Wharf Consortium',
    ]);

    $this->assertSame(21, $result['id']);
    $this->assertSame('institution_organization_wharf-consortium', $result['subject_id']);
    $this->assertSame('library_faction', $captured_fields['source_asset_type']);
    $this->assertSame('wharf_consortium', $captured_fields['source_asset_id']);
    $this->assertSame('entity_wharf_consortium', $captured_fields['entity_ref']);
    $this->assertSame('retired', $captured_fields['status']);
    $this->assertStringContainsString('"legacy_note":"keep-me"', $captured_fields['metadata_json']);
  }

  /**
   * @covers ::resolveOrCreateInstitutionSubject
   */
  public function testStorylineAddsMissingMetadataWithoutReplacingCampaignValues(): void {
    $captured_fields = [];
    $database = $this->createMock(Connection::class);
    $database->method('schema')->willReturn($this->buildSchemaMock(TRUE));
    $database->method('inTransaction')->willReturn(TRUE);
    $database->method('select')->willReturn($this->buildSelectQueryMock([
      'id' => 21,
      'subject_id' => 'institution_state_city-watch',
      'status' => 'retired',
      'metadata_json' => '{"description":"Campaign description","details":{"rank":"captain"},"tags":["watch"]}',
    ]));
    $database->expects($this->once())->method('update')->willReturn($this->buildUpdateQueryMock($captured_fields));
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(FALSE);
    $relationships->expects($this->never())->method('upsertRuntimeRelationship');
    $service = new CampaignSubjectRegistryService($database, new InstitutionNormalizationService(), $relationships);

    $result = $service->resolveOrCreateInstitutionSubject(42, [
      'domain' => 'watch',
      'display_name' => 'City Watch',
      'metadata' => [
        'description' => 'Storyline description',
        'purpose' => 'Protect the ford',
        'details' => ['rank' => 'guard', 'symbol' => 'torch'],
        'tags' => ['watch', 'river'],
        'leader' => NULL,
      ],
    ], TRUE, TRUE);

    $this->assertSame([
      'description' => 'Campaign description',
      'details' => ['rank' => 'captain', 'symbol' => 'torch'],
      'tags' => ['watch', 'river'],
      'purpose' => 'Protect the ford',
    ], json_decode($captured_fields['metadata_json'], TRUE, 512, JSON_THROW_ON_ERROR));
    $this->assertSame(['metadata_json', 'changed'], array_keys($captured_fields));
    $this->assertSame('retired', $result['status']);
    $this->assertSame('', $result['parent_subject_id']);
  }

  /**
   * @covers ::resolveOrCreateInstitutionSubject
   */
  public function testStorylineMetadataWithNoAdditionsDoesNotRewriteSubject(): void {
    $database = $this->createMock(Connection::class);
    $database->method('schema')->willReturn($this->buildSchemaMock(TRUE));
    $database->method('inTransaction')->willReturn(TRUE);
    $database->method('select')->willReturn($this->buildSelectQueryMock([
      'id' => 21,
      'subject_id' => 'institution_state_city-watch',
      'metadata_json' => '{"description":"Campaign description"}',
    ]));
    $database->expects($this->never())->method('update');
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(FALSE);
    $service = new CampaignSubjectRegistryService($database, new InstitutionNormalizationService(), $relationships);

    $service->resolveOrCreateInstitutionSubject(42, [
      'domain' => 'watch',
      'display_name' => 'City Watch',
      'metadata' => ['description' => 'Storyline description', 'leader' => NULL],
    ], TRUE, TRUE);
  }

  /**
   * @covers ::resolveOrCreateInstitutionSubject
   */
  public function testStorylineMetadataRejectsInvalidJson(): void {
    $database = $this->createMock(Connection::class);
    $database->method('schema')->willReturn($this->buildSchemaMock(TRUE));
    $database->method('inTransaction')->willReturn(TRUE);
    $database->method('select')->willReturn($this->buildSelectQueryMock([
      'id' => 21,
      'subject_id' => 'institution_state_city-watch',
      'metadata_json' => '{bad json',
    ]));
    $database->expects($this->never())->method('update');
    $service = new CampaignSubjectRegistryService($database, new InstitutionNormalizationService(), $this->createMock(RelationshipManagerService::class));

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('Invalid campaign institution metadata: institution_state_city-watch');
    $service->resolveOrCreateInstitutionSubject(42, ['domain' => 'watch', 'display_name' => 'City Watch'], TRUE, TRUE);
  }

  /**
   * @covers ::resolveOrCreateInstitutionSubject
   */
  public function testStorylineMetadataRequiresTransaction(): void {
    $database = $this->createMock(Connection::class);
    $database->method('schema')->willReturn($this->buildSchemaMock(TRUE));
    $database->method('inTransaction')->willReturn(FALSE);
    $database->expects($this->never())->method('select');
    $service = new CampaignSubjectRegistryService($database, new InstitutionNormalizationService(), $this->createMock(RelationshipManagerService::class));

    $this->expectException(\LogicException::class);
    $service->resolveOrCreateInstitutionSubject(42, ['domain' => 'watch', 'display_name' => 'City Watch'], TRUE, TRUE);
  }

  /**
   * @covers ::resolveOrCreateInstitutionSubject
   */
  public function testStorylineMetadataUsesTheAttachmentTransaction(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(
      SqliteConnection::open($options),
      $options,
    );
    $database->query('CREATE TABLE {dc_campaign_subject_registry} (id INTEGER PRIMARY KEY, campaign_id INTEGER, subject_kind TEXT, subject_domain TEXT, normalized_label TEXT, subject_id TEXT, status TEXT, metadata_json TEXT, changed INTEGER)');
    $database->insert('dc_campaign_subject_registry')->fields([
      'id' => 21,
      'campaign_id' => 42,
      'subject_kind' => 'institution',
      'subject_domain' => 'state',
      'normalized_label' => 'city-watch',
      'subject_id' => 'institution_state_city-watch',
      'status' => 'retired',
      'metadata_json' => '{"description":"Campaign description"}',
      'changed' => 0,
    ])->execute();
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(FALSE);
    $service = new CampaignSubjectRegistryService($database, new InstitutionNormalizationService(), $relationships);
    $input = [
      'domain' => 'watch',
      'display_name' => 'City Watch',
      'metadata' => ['description' => 'Storyline description', 'purpose' => 'Protect the ford'],
    ];

    $transaction = $database->startTransaction();
    $service->resolveOrCreateInstitutionSubject(42, $input, TRUE, TRUE);
    $transaction->rollBack();
    unset($transaction);
    $original = $database->select('dc_campaign_subject_registry', 'r')->fields('r')->execute()->fetchAssoc();
    $this->assertSame('{"description":"Campaign description"}', $original['metadata_json']);
    $this->assertSame(0, (int) $original['changed']);

    $transaction = $database->startTransaction();
    $service->resolveOrCreateInstitutionSubject(42, $input, TRUE, TRUE);
    unset($transaction);
    $saved = $database->select('dc_campaign_subject_registry', 'r')->fields('r')->execute()->fetchAssoc();
    $this->assertSame([
      'description' => 'Campaign description',
      'purpose' => 'Protect the ford',
    ], json_decode($saved['metadata_json'], TRUE, 512, JSON_THROW_ON_ERROR));
    $this->assertSame('retired', $saved['status']);
    $this->assertGreaterThan(0, (int) $saved['changed']);
  }

  /**
   * A different storyline leader must not supply another leader's runtime ID.
   */
  public function testStorylineLeaderAdditionsPreserveLeaderIdentity(): void {
    [$database, $service] = $this->buildStorylineHierarchyFixture();
    $database->update('dc_campaign_subject_registry')
      ->fields(['metadata_json' => '{"leader":{"entity_id":"leader-a"}}'])
      ->condition('subject_id', 'institution_state_city-watch')
      ->execute();
    $input = [
      'domain' => 'state',
      'display_name' => 'City Watch',
      'metadata' => ['leader' => ['entity_id' => 'leader-b', 'runtime_entity_id' => 'npc_b']],
    ];
    $transaction = $database->startTransaction();
    $service->resolveOrCreateInstitutionSubject(42, $input, TRUE, TRUE);
    $row = $service->loadInstitutionSubject(42, 'institution_state_city-watch');
    $this->assertSame(['leader' => ['entity_id' => 'leader-a']], json_decode($row['metadata_json'], TRUE, 512, JSON_THROW_ON_ERROR));

    $input['metadata']['leader'] = ['entity_id' => 'leader-a', 'runtime_entity_id' => 'npc_a'];
    $service->resolveOrCreateInstitutionSubject(42, $input, TRUE, TRUE);
    unset($transaction);
    $row = $service->loadInstitutionSubject(42, 'institution_state_city-watch');
    $this->assertSame(['leader' => ['entity_id' => 'leader-a', 'runtime_entity_id' => 'npc_a']], json_decode($row['metadata_json'], TRUE, 512, JSON_THROW_ON_ERROR));
  }

  public function testStorylineAddsLeaderIdentityOnlyWhenRuntimeIdentityMatches(): void {
    [$database, $service] = $this->buildStorylineHierarchyFixture();
    $database->update('dc_campaign_subject_registry')
      ->fields(['metadata_json' => '{"leader":{"runtime_entity_id":"npc_a"}}'])
      ->condition('subject_id', 'institution_state_city-watch')
      ->execute();
    $input = [
      'domain' => 'state',
      'display_name' => 'City Watch',
      'metadata' => ['leader' => ['entity_id' => 'leader-b', 'runtime_entity_id' => 'npc_b']],
    ];
    $transaction = $database->startTransaction();
    $service->resolveOrCreateInstitutionSubject(42, $input, TRUE, TRUE);
    $row = $service->loadInstitutionSubject(42, 'institution_state_city-watch');
    $this->assertSame(['leader' => ['runtime_entity_id' => 'npc_a']], json_decode($row['metadata_json'], TRUE, 512, JSON_THROW_ON_ERROR));

    $input['metadata']['leader'] = ['entity_id' => 'leader-a', 'runtime_entity_id' => 'npc_a'];
    $service->resolveOrCreateInstitutionSubject(42, $input, TRUE, TRUE);
    $service->resolveOrCreateInstitutionSubject(42, $input, TRUE, TRUE);
    unset($transaction);
    $row = $service->loadInstitutionSubject(42, 'institution_state_city-watch');
    $this->assertSame(['leader' => ['runtime_entity_id' => 'npc_a', 'entity_id' => 'leader-a']], json_decode($row['metadata_json'], TRUE, 512, JSON_THROW_ON_ERROR));
  }

  /**
   * A missing parent is additive; an existing parent stays authoritative.
   */
  public function testStorylineAddsMissingInstitutionParentWithoutReplacingOne(): void {
    [$database, $service] = $this->buildStorylineHierarchyFixture();
    $input = [
      'domain' => 'state',
      'display_name' => 'City Watch',
      'parent_subject_id' => 'institution_state_river-crown',
      'metadata' => ['purpose' => 'Protect the ford'],
    ];

    $transaction = $database->startTransaction();
    $result = $service->resolveOrCreateInstitutionSubject(42, $input, TRUE, TRUE);
    $this->assertSame('institution_state_river-crown', $result['parent_subject_id']);
    $transaction->rollBack();
    unset($transaction);
    $this->assertSame([], $service->loadInstitutionAncestorIds(42, 'institution_state_city-watch'));

    $transaction = $database->startTransaction();
    $service->resolveOrCreateInstitutionSubject(42, $input, TRUE, TRUE);
    $service->resolveOrCreateInstitutionSubject(42, $input, TRUE, TRUE);
    $input['parent_subject_id'] = 'institution_state_other-crown';
    $result = $service->resolveOrCreateInstitutionSubject(42, $input, TRUE, TRUE);
    unset($transaction);
    $this->assertSame('institution_state_river-crown', $result['parent_subject_id']);
    $this->assertSame(['institution_state_river-crown'], $service->loadInstitutionAncestorIds(42, 'institution_state_city-watch'));
    $this->assertSame(1, (int) $database->select('dc_campaign_relationships', 'r')->countQuery()->execute()->fetchField());
    $row = $service->loadInstitutionSubject(42, 'institution_state_city-watch');
    $this->assertSame('retired', $row['status']);
    $this->assertSame(['description' => 'Campaign description', 'purpose' => 'Protect the ford'], json_decode($row['metadata_json'], TRUE, 512, JSON_THROW_ON_ERROR));
  }

  /**
   * A parent addition must not create a cycle in the campaign hierarchy.
   */
  public function testStorylineRejectsInstitutionParentCycleAndRollsBack(): void {
    [$database, $service, $relationships] = $this->buildStorylineHierarchyFixture();
    $relationships->upsertRuntimeRelationship(42, [
      'source_type' => 'institution',
      'source_id' => 'institution_state_river-crown',
      'target_type' => 'institution',
      'target_id' => 'institution_state_city-watch',
      'relationship_type' => 'institution_parent',
    ]);

    $transaction = $database->startTransaction();
    try {
      $service->resolveOrCreateInstitutionSubject(42, [
        'domain' => 'state',
        'display_name' => 'City Watch',
        'parent_subject_id' => 'institution_state_river-crown',
        'metadata' => ['purpose' => 'Protect the ford'],
      ], TRUE, TRUE);
      $this->fail('A storyline must not create an institution hierarchy cycle.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_institution_parent_cycle:institution_state_city-watch:institution_state_river-crown', $exception->getMessage());
      $transaction->rollBack();
    }
    unset($transaction);
    $this->assertSame([], $service->loadInstitutionAncestorIds(42, 'institution_state_city-watch'));
    $row = $service->loadInstitutionSubject(42, 'institution_state_city-watch');
    $this->assertSame('{"description":"Campaign description"}', $row['metadata_json']);
  }

  /**
   * Creates institution and relationship storage for hierarchy tests.
   */
  private function buildStorylineHierarchyFixture(): array {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $schema = dungeoncrawler_content_schema();
    foreach (['dc_campaign_subject_registry', 'dc_campaign_relationships', 'dungeoncrawler_content_relationships'] as $table) {
      $database->schema()->createTable($table, $schema[$table]);
    }
    foreach (['city-watch', 'river-crown', 'other-crown'] as $label) {
      $database->insert('dc_campaign_subject_registry')->fields([
        'campaign_id' => 42,
        'subject_kind' => 'institution',
        'subject_domain' => 'state',
        'subject_id' => 'institution_state_' . $label,
        'subject_key' => 'state:' . $label,
        'display_name' => ucwords(str_replace('-', ' ', $label)),
        'normalized_label' => $label,
        'status' => 'retired',
        'metadata_json' => '{"description":"Campaign description"}',
      ])->execute();
    }
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $relationships = new RelationshipManagerService($database, $logger_factory, $this->createMock(CampaignStateService::class));
    $service = new CampaignSubjectRegistryService($database, new InstitutionNormalizationService(), $relationships);
    return [$database, $service, $relationships];
  }

  /**
   * @covers ::loadInstitutionSubject
   */
  public function testLoadInstitutionSubjectReturnsExistingRegistryRow(): void {
    $database = $this->createMock(Connection::class);
    $database->method('schema')->willReturn($this->buildSchemaMock(TRUE));
    $database->expects($this->once())
      ->method('select')
      ->with('dc_campaign_subject_registry', 'r')
      ->willReturn($this->buildSelectQueryMock([
        'id' => 22,
        'subject_id' => 'institution_place_fordwatch',
        'subject_domain' => 'place',
        'display_name' => 'Fordwatch',
      ]));

    $service = new CampaignSubjectRegistryService(
      $database,
      new InstitutionNormalizationService(),
      $this->createMock(RelationshipManagerService::class)
    );

    $record = $service->loadInstitutionSubject(42, 'institution_place_fordwatch');

    $this->assertSame('institution_place_fordwatch', $record['subject_id']);
    $this->assertSame('place', $record['subject_domain']);
    $this->assertSame('Fordwatch', $record['display_name']);
  }

  /**
   * Builds a schema-handler mock.
   */
  private function buildSchemaMock(bool $table_exists): object {
    return new class($table_exists) {
      public function __construct(private bool $tableExists) {}

      public function tableExists(string $table): bool {
        return $table === 'dc_campaign_subject_registry' ? $this->tableExists : FALSE;
      }
    };
  }

  /**
   * Builds a select-query mock that returns one record.
   */
  private function buildSelectQueryMock(?array $record): object {
    return new class($record) {
      public function __construct(private ?array $record) {}

      public function fields(string $table_alias, array $fields = []): static {
        return $this;
      }

      public function condition(string $field, mixed $value): static {
        return $this;
      }

      public function range(int $start, int $length): static {
        return $this;
      }

      /**
       * Marks the query as locked.
       */
      public function forUpdate(): static {
        return $this;
      }

      public function execute(): object {
        return new class($this->record) {
          public function __construct(private ?array $record) {}

          public function fetchAssoc(): ?array {
            return $this->record;
          }
        };
      }
    };
  }

  /**
   * Builds a select-query mock that captures simple equality conditions.
   */
  private function buildConditionCapturingSelectQueryMock(array &$captured_conditions, ?array $record): object {
    return new class($captured_conditions, $record) {
      public function __construct(private array &$capturedConditions, private ?array $record) {}

      public function fields(string $table_alias, array $fields = []): static {
        return $this;
      }

      public function condition(string $field, mixed $value): static {
        $this->capturedConditions[$field] = $value;
        return $this;
      }

      public function range(int $start, int $length): static {
        return $this;
      }

      public function execute(): object {
        return new class($this->record) {
          public function __construct(private ?array $record) {}

          public function fetchAssoc(): ?array {
            return $this->record;
          }
        };
      }
    };
  }

  /**
   * Builds an insert-query mock and captures written fields.
   */
  private function buildInsertQueryMock(array &$captured_fields, int $result): object {
    return new class($captured_fields, $result) {
      public function __construct(private array &$capturedFields, private int $result) {}

      public function fields(array $fields): static {
        $this->capturedFields = $fields;
        return $this;
      }

      public function execute(): int {
        return $this->result;
      }
    };
  }

  /**
   * Builds an update-query mock and captures written fields.
   */
  private function buildUpdateQueryMock(array &$captured_fields): object {
    return new class($captured_fields) {
      public function __construct(private array &$capturedFields) {}

      public function fields(array $fields): static {
        $this->capturedFields = $fields;
        return $this;
      }

      public function condition(string $field, mixed $value): static {
        return $this;
      }

      public function execute(): int {
        return 1;
      }
    };
  }

  /**
   * Builds a delete-query mock.
   */
  private function buildDeleteQueryMock(): object {
    return new class {
      public function condition(string $field, mixed $value): static {
        return $this;
      }

      public function execute(): int {
        return 1;
      }
    };
  }

}
