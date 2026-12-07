<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CampaignSubjectRegistryService;
use Drupal\dungeoncrawler_content\Service\InstitutionMembershipService;
use Drupal\dungeoncrawler_content\Service\InstitutionNormalizationService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\Tests\UnitTestCase;

/**
 * Covers institution membership synchronization.
 *
 * @group dungeoncrawler_content
 * @group social
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\InstitutionMembershipService
 */
class InstitutionMembershipServiceTest extends UnitTestCase {

  public function testMembershipSyncRollsBackPreparationAndRelationshipWrites(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options),
      $options,
    );
    $db->query('CREATE TABLE {membership_sync_writes} (kind TEXT)');
    $db->query('CREATE TABLE {dc_campaign_relationships} (id INTEGER, campaign_id INTEGER, relationship_id TEXT, source_type TEXT, source_id TEXT, target_type TEXT, target_id TEXT, relationship_type TEXT, status TEXT, relationship_state TEXT)');

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->method('loadInstitutionSubject')->willReturn([]);
    $registry->method('loadInstitutionAncestorIds')->willReturn([]);
    $registry->method('resolveOrCreateInstitutionSubject')->willReturnCallback(
      static function (int $campaign_id, array $input) use ($db): array {
        $db->insert('membership_sync_writes')->fields(['kind' => 'subject'])->execute();
        return [
          'subject_id' => $input['subject_id'],
          'subject_domain' => 'organization',
          'display_name' => 'Guild',
        ];
      }
    );
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->method('upsertRuntimeRelationship')->willReturnCallback(
      static function (int $campaign_id, array $relationship) use ($db): int {
        $db->insert('membership_sync_writes')->fields(['kind' => 'membership'])->execute();
        return 1;
      }
    );
    $service = new class($db, $registry, new InstitutionNormalizationService(), $relationships) extends InstitutionMembershipService {
      public bool $fail = TRUE;

      protected function seedActorFactionSentiments(int $campaign_id, string $source_type, string $source_id, array $resolved_memberships, bool $preserve_existing = FALSE): void {
        $this->database->insert('membership_sync_writes')->fields(['kind' => 'sentiment'])->execute();
        if ($this->fail) {
          throw new \RuntimeException('sentiment failed');
        }
      }
    };
    $inputs = [['subject_id' => 'institution_organization_guild']];

    try {
      $service->syncMemberships(1, 'campaign_npc', 'npc', $inputs);
      $this->fail('A failed sentiment write must fail the sync.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('sentiment failed', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {membership_sync_writes}')->fetchField());

    $service->fail = FALSE;
    $this->assertSame(1, $service->syncMemberships(1, 'campaign_npc', 'npc', $inputs));
    $this->assertSame(['subject', 'membership', 'sentiment'], $db->query('SELECT kind FROM {membership_sync_writes} ORDER BY rowid')->fetchCol());
  }

  public function testFollowerContextUsesCampaignOwnerWithoutTreatingNpcSourceAsOwner(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options),
      $options,
    );
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, type TEXT, instance_id TEXT, character_id INTEGER, source_character_id INTEGER, ancestry TEXT, class TEXT, state_data TEXT, character_data TEXT)');
    foreach ([
      [12, 42, 'pc', 'owner', NULL, NULL, 'Elf', 'Wizard', '{}', '{}'],
      [99, 42, 'pc', 'other', 12, 12, 'Dwarf', 'Fighter', '{}', '{}'],
      [100, 42, 'npc', 'follower', NULL, 12, NULL, NULL, '{"_campaign_identity":{"source_character_id_role":"owner"}}', '{}'],
      [101, 42, 'npc', 'ordinary', NULL, 12, NULL, NULL, '{}', '{}'],
    ] as $values) {
      $db->insert('dc_campaign_characters')->fields([
        'id', 'campaign_id', 'type', 'instance_id', 'character_id',
        'source_character_id', 'ancestry', 'class', 'state_data', 'character_data',
      ])->values($values)->execute();
    }
    $service = new class(
      $db,
      $this->createMock(CampaignSubjectRegistryService::class),
      new InstitutionNormalizationService(),
      $this->createMock(RelationshipManagerService::class),
    ) extends InstitutionMembershipService {
      public function context(int $campaign_id, string $instance_id, array $data): array {
        return $this->enrichNpcInstitutionInputsFromCampaignContext($campaign_id, $instance_id, $data);
      }
    };
    $this->assertSame(['ancestry' => 'Elf', 'class' => 'Wizard'], $service->context(42, 'follower', []));
    $this->assertSame(['ancestry' => 'Goblin', 'class' => 'Wizard'], $service->context(42, 'follower', ['ancestry' => 'Goblin']));
    $this->assertSame([], $service->context(42, 'ordinary', []));
    $this->assertSame([], $service->context(43, 'follower', []));
  }

  /**
   * Previewed source seeds use the same contact data as runtime membership.
   */
  public function testStorylineContactMembershipPreviewMatchesSourceInputs(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options),
      $options,
    );
    $db->query('CREATE TABLE {dc_campaign_characters} (campaign_id INTEGER, instance_id TEXT, ancestry TEXT, class TEXT, character_data TEXT)');
    $row = [
      'ancestry' => 'elf',
      'class' => 'wizard',
      'character_data' => '{"institution_refs":["institution_place_child"]}',
    ];
    $db->insert('dc_campaign_characters')->fields(['campaign_id' => 42, 'instance_id' => 'guide'] + $row)->execute();
    $service = new class(
      $db,
      $this->createMock(CampaignSubjectRegistryService::class),
      new InstitutionNormalizationService(),
      $this->createMock(RelationshipManagerService::class),
    ) extends InstitutionMembershipService {
      public array $captured = [];

      public function syncCampaignNpcMemberships(int $campaign_id, string $npc_entity_ref, array $npc_data, bool $preserve_existing = FALSE): int {
        $this->captured = $npc_data;
        if ($campaign_id !== 42 || $npc_entity_ref !== 'guide' || !$preserve_existing) {
          throw new \LogicException('unexpected_storyline_membership_scope');
        }
        return 1;
      }

    };
    $selections = ['institution_organization_guild'];
    $preview = $service->describeStorylineContactMembershipInputs($row, $selections);
    $this->assertSame(1, $service->syncStorylineContactMemberships(42, [
      'storyline_data' => ['contacts' => [[
        'entity_id' => 'guide',
        'runtime_entity_id' => 'guide',
        'relationship_state' => ['affiliations' => $selections],
      ]]],
    ]));
    $this->assertSame($preview, $service->buildNpcInstitutionInputs($service->captured));
    $this->assertSame(['institution_place_child', 'institution_organization_guild'], $service->captured['institution_refs']);
  }

  public function testAdditiveMembershipSyncDoesNotDeleteExistingSeeds(): void {
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturnCallback($this->buildSelectCallback(
      relationshipRows: [[
        'id' => 73,
        'relationship_id' => 'campaign_npc--npc_mara--institution_member--institution--institution_organization_wharf-consortium',
        'target_id' => 'institution_organization_wharf-consortium',
        'status' => 'active',
        'relationship_state' => json_encode([
          'edge_kind' => 'institution_membership',
          'source_scope' => 'npc_creation',
          'mutation_state' => 'seeded',
        ]),
      ]]
    ));
    $database->expects($this->never())->method('delete');
    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->expects($this->never())->method('upsertRuntimeRelationship');
    $service = new class($database, $registry, new InstitutionNormalizationService(), $relationships) extends InstitutionMembershipService {
      protected function seedActorFactionSentiments(int $campaign_id, string $source_type, string $source_id, array $resolved_memberships, bool $preserve_existing = FALSE): void {
        if (!$preserve_existing) {
          throw new \LogicException('Additive sync must preserve existing sentiments.');
        }
      }
    };

    $this->assertSame(0, $service->syncMemberships(1, 'campaign_npc', 'npc_mara', [], TRUE));
  }

  /**
   * @covers ::mutateInstitutionSentiment
   */
  public function testMutateInstitutionSentimentMarksEdgeAsTouched(): void {
    $database = $this->createMock(Connection::class);
    $database->method('select')
      ->willReturnCallback($this->buildSelectCallback(
        relationshipRows: [[
          'id' => 91,
          'relationship_id' => 'campaign_character--pc-campaign-wizard--institution_sentiment--institution--institution_organization_wharf-consortium',
          'target_id' => 'institution_organization_wharf-consortium',
          'relationship_state' => json_encode([
            'edge_kind' => 'institution_sentiment',
            'sentiment_domain' => 'political',
            'knowledge_state' => 'unknown',
            'score' => 0,
            'seed_source' => 'actor_creation',
            'seed_profile_key' => 'unknown-neutral-default',
            'mutation_state' => 'seeded',
            'mutation_count' => 0,
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]]
      ));

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->expects($this->once())
      ->method('loadInstitutionSubject')
      ->with(42, 'institution_organization_wharf-consortium')
      ->willReturn([
        'subject_id' => 'institution_organization_wharf-consortium',
        'subject_domain' => 'organization',
        'display_name' => 'The Wharf Consortium',
      ]);

    $captured_relationship = NULL;
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->expects($this->once())
      ->method('upsertRuntimeRelationship')
      ->willReturnCallback(static function (int $campaign_id, array $relationship) use (&$captured_relationship): int {
        $captured_relationship = $relationship;
        return 1;
      });

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $result = $service->mutateInstitutionSentiment(
      42,
      'campaign_character',
      'pc-campaign-wizard',
      'institution_organization_wharf-consortium',
      -20,
      'known',
      [
        'mutation_source' => 'gm_override',
        'reason' => 'Dockside betrayal',
      ]
    );

    $this->assertSame(1, $result);
    $this->assertSame('unfriendly', $captured_relationship['attitude'] ?? '');
    $this->assertSame('known', $captured_relationship['status'] ?? '');
    $this->assertSame(-20, $captured_relationship['relationship_state']['score'] ?? NULL);
    $this->assertSame('mutated', $captured_relationship['relationship_state']['mutation_state'] ?? '');
    $this->assertSame(1, $captured_relationship['relationship_state']['mutation_count'] ?? NULL);
    $this->assertSame('gm_override', $captured_relationship['relationship_state']['last_mutation_source'] ?? '');
    $this->assertSame('Dockside betrayal', $captured_relationship['relationship_state']['last_mutation_reason'] ?? '');
    $this->assertSame('The Wharf Consortium', $captured_relationship['relationship_state']['target_display_name'] ?? '');
    $this->assertGreaterThan(0, $captured_relationship['relationship_state']['touched_at'] ?? 0);
  }

  /**
   * @covers ::seedAuthoredInstitutionSentiment
   */
  public function testSeedAuthoredInstitutionSentimentWritesAbsentEdge(): void {
    $database = $this->createMock(Connection::class);
    $database->method('select')
      ->willReturnCallback($this->buildSelectCallback(
        relationshipRows: []
      ));

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->method('loadInstitutionSubject')
      ->with(42, 'institution_kin_blackroot-clan')
      ->willReturn([
        'subject_id' => 'institution_kin_blackroot-clan',
        'subject_domain' => 'kin',
        'display_name' => 'Blackroot Clan',
      ]);

    $captured_relationship = NULL;
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->expects($this->once())
      ->method('upsertRuntimeRelationship')
      ->willReturnCallback(static function (int $campaign_id, array $relationship) use (&$captured_relationship): int {
        $captured_relationship = $relationship;
        return 7;
      });

    $service = new InstitutionMembershipService($database, $registry, new InstitutionNormalizationService(), $relationships);
    $result = $service->seedAuthoredInstitutionSentiment(
      42,
      'campaign_npc',
      'campaign_42_npc_outcast',
      'institution_kin_blackroot-clan',
      -50,
      'storyline_authored',
      'storyline-authored-exile',
      'Cast out.'
    );

    $this->assertSame(7, $result);
    $this->assertSame('institution_sentiment', $captured_relationship['relationship_type'] ?? '');
    $this->assertSame('unfriendly', $captured_relationship['attitude'] ?? '');
    $this->assertSame('known', $captured_relationship['status'] ?? '');
    $this->assertSame([
      'edge_kind' => 'institution_sentiment',
      'sentiment_domain' => 'political',
      'knowledge_state' => 'known',
      'score' => -50,
      'seed_source' => 'storyline_authored',
      'seed_profile_key' => 'storyline-authored-exile',
      'seed_reason' => 'Cast out.',
      'mutation_state' => 'seeded',
      'mutation_count' => 0,
      'target_display_name' => 'Blackroot Clan',
    ], $captured_relationship['relationship_state'] ?? []);
  }

  public function testSeedAuthoredInstitutionSentimentPreservesUntouchedSeed(): void {
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturnCallback($this->buildSelectCallback(
      relationshipRows: [[
        'id' => 93,
        'relationship_id' => 'campaign_npc--campaign_42_npc_outcast--institution_sentiment--institution--institution_kin_blackroot-clan',
        'target_id' => 'institution_kin_blackroot-clan',
        'relationship_state' => json_encode(['mutation_state' => 'seeded', 'score' => 0]),
      ]]
    ));
    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->method('loadInstitutionSubject')->willReturn([
      'subject_domain' => 'kin',
      'display_name' => 'Blackroot Clan',
    ]);
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->expects($this->never())->method('upsertRuntimeRelationship');
    $service = new InstitutionMembershipService($database, $registry, new InstitutionNormalizationService(), $relationships);

    $this->assertSame(0, $service->seedAuthoredInstitutionSentiment(
      42, 'campaign_npc', 'campaign_42_npc_outcast', 'institution_kin_blackroot-clan',
      -50, 'storyline_authored', 'storyline-authored-exile', 'Cast out.'
    ));
  }

  /**
   * @covers ::seedAuthoredInstitutionSentiment
   */
  public function testSeedAuthoredInstitutionSentimentLeavesMutatedEdgeUntouched(): void {
    $database = $this->createMock(Connection::class);
    $database->method('select')
      ->willReturnCallback($this->buildSelectCallback(
        relationshipRows: [[
          'id' => 94,
          'relationship_id' => 'campaign_npc--campaign_42_npc_outcast--institution_sentiment--institution--institution_kin_blackroot-clan',
          'target_id' => 'institution_kin_blackroot-clan',
          'relationship_state' => json_encode([
            'edge_kind' => 'institution_sentiment',
            'sentiment_domain' => 'political',
            'knowledge_state' => 'known',
            'score' => 60,
            'seed_source' => 'storyline_authored',
            'seed_profile_key' => 'storyline-authored-exile',
            'mutation_state' => 'mutated',
            'mutation_count' => 1,
            'touched_at' => 1700000000,
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]]
      ));

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->method('loadInstitutionSubject')->willReturn([
      'subject_id' => 'institution_kin_blackroot-clan',
      'subject_domain' => 'kin',
      'display_name' => 'Blackroot Clan',
    ]);
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->expects($this->never())->method('upsertRuntimeRelationship');

    $service = new InstitutionMembershipService($database, $registry, new InstitutionNormalizationService(), $relationships);

    $this->assertSame(0, $service->seedAuthoredInstitutionSentiment(
      42,
      'campaign_npc',
      'campaign_42_npc_outcast',
      'institution_kin_blackroot-clan',
      -50,
      'storyline_authored',
      'storyline-authored-exile',
      'Cast out.'
    ));
  }

  /**
   * @covers ::mutateInstitutionMembership
   */
  public function testMutateInstitutionMembershipAbandonsMutableEdge(): void {
    $database = $this->createMock(Connection::class);
    $database->method('select')
      ->willReturnCallback($this->buildSelectCallback(
        relationshipRows: [[
          'id' => 92,
          'relationship_id' => 'campaign_npc--campaign_11_npc_mara--institution_member--institution--institution_organization_wharf-consortium',
          'target_id' => 'institution_organization_wharf-consortium',
          'status' => 'active',
          'relationship_state' => json_encode([
            'edge_kind' => 'institution_membership',
            'institution_domain' => 'organization',
            'institution_display_name' => 'The Wharf Consortium',
            'membership_domain' => 'organization',
            'membership_mutability' => 'mutable',
            'membership_status' => 'active',
            'mutation_state' => 'seeded',
            'mutation_count' => 0,
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]]
      ));

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);

    $captured_relationship = NULL;
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->expects($this->once())
      ->method('upsertRuntimeRelationship')
      ->willReturnCallback(static function (int $campaign_id, array $relationship) use (&$captured_relationship): int {
        $captured_relationship = $relationship;
        return 1;
      });

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $result = $service->mutateInstitutionMembership(
      11,
      'campaign_npc',
      'campaign_11_npc_mara',
      'institution_organization_wharf-consortium',
      'abandoned',
      [
        'mutation_source' => 'quest_outcome',
        'reason' => 'Betrayed the consortium',
      ]
    );

    $this->assertSame(1, $result);
    $this->assertSame('inactive', $captured_relationship['status'] ?? '');
    $this->assertSame('abandoned', $captured_relationship['relationship_state']['membership_status'] ?? '');
    $this->assertSame('mutated', $captured_relationship['relationship_state']['mutation_state'] ?? '');
    $this->assertSame(1, $captured_relationship['relationship_state']['mutation_count'] ?? NULL);
    $this->assertSame('quest_outcome', $captured_relationship['relationship_state']['last_mutation_source'] ?? '');
    $this->assertSame('Betrayed the consortium', $captured_relationship['relationship_state']['last_mutation_reason'] ?? '');
  }

  /**
   * @covers ::mutateInstitutionMembership
   */
  public function testMutateInstitutionMembershipRejectsImmutableEdge(): void {
    $database = $this->createMock(Connection::class);
    $database->method('select')
      ->willReturnCallback($this->buildSelectCallback(
        relationshipRows: [[
          'id' => 93,
          'relationship_id' => 'campaign_character--pc-campaign-hero--institution_member--institution--institution_ancestry_elf',
          'target_id' => 'institution_ancestry_elf',
          'status' => 'active',
          'relationship_state' => json_encode([
            'edge_kind' => 'institution_membership',
            'institution_domain' => 'ancestry',
            'institution_display_name' => 'Elf',
            'membership_domain' => 'identity',
            'membership_mutability' => 'immutable',
            'membership_status' => 'active',
            'mutation_state' => 'seeded',
            'mutation_count' => 0,
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]]
      ));

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);

    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->expects($this->never())
      ->method('upsertRuntimeRelationship');

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('immutable');

    $service->mutateInstitutionMembership(
      42,
      'campaign_character',
      'pc-campaign-hero',
      'institution_ancestry_elf',
      'abandoned'
    );
  }

  /**
   * @covers ::listActorInstitutionSentiments
   */
  public function testListActorInstitutionSentimentsSeparatesKnownAndUnknownNeutral(): void {
    $database = $this->createMock(Connection::class);
    $database->method('select')
      ->willReturnCallback($this->buildSelectCallback(
        relationshipRows: [
          [
            'id' => 101,
            'relationship_id' => 'campaign_character--pc-campaign-wizard--institution_sentiment--institution--institution_organization_wharf-consortium',
            'target_id' => 'institution_organization_wharf-consortium',
            'relationship_state' => json_encode([
              'edge_kind' => 'institution_sentiment',
              'sentiment_domain' => 'political',
              'knowledge_state' => 'unknown',
              'score' => 0,
              'target_display_name' => 'The Wharf Consortium',
              'mutation_state' => 'seeded',
              'mutation_count' => 0,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
          ],
          [
            'id' => 102,
            'relationship_id' => 'campaign_character--pc-campaign-wizard--institution_sentiment--institution--institution_state_city-watch',
            'target_id' => 'institution_state_city-watch',
            'relationship_state' => json_encode([
              'edge_kind' => 'institution_sentiment',
              'sentiment_domain' => 'political',
              'knowledge_state' => 'known',
              'score' => 0,
              'target_display_name' => 'City Watch',
              'mutation_state' => 'mutated',
              'mutation_count' => 2,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
          ],
          [
            'id' => 103,
            'relationship_id' => 'campaign_character--pc-campaign-wizard--institution_sentiment--institution--institution_profession_wizard',
            'target_id' => 'institution_profession_wizard',
            'relationship_state' => json_encode([
              'edge_kind' => 'institution_sentiment',
              'sentiment_domain' => 'class',
              'knowledge_state' => 'known',
              'score' => 25,
              'target_display_name' => 'Wizard',
              'mutation_state' => 'mutated',
              'mutation_count' => 1,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
          ],
        ]
      ));

    $service = new InstitutionMembershipService(
      $database,
      $this->createMock(CampaignSubjectRegistryService::class),
      new InstitutionNormalizationService(),
      $this->createMock(RelationshipManagerService::class)
    );

    $rows = $service->listActorInstitutionSentiments(42, 'campaign_character', 'pc-campaign-wizard', 'political');

    $this->assertCount(2, $rows);
    $this->assertSame('City Watch', $rows[0]['target_display_name']);
    $this->assertSame('known-neutral', $rows[0]['neutrality_kind']);
    $this->assertSame('known', $rows[0]['knowledge_state']);
    $this->assertSame('The Wharf Consortium', $rows[1]['target_display_name']);
    $this->assertSame('unknown-neutral', $rows[1]['neutrality_kind']);
    $this->assertSame('unknown', $rows[1]['knowledge_state']);
  }

  /**
   * @covers ::buildCharacterInstitutionInputs
   */
  public function testBuildCharacterInstitutionInputsReturnsCanonicalSeedMetadata(): void {
    $service = $this->createServiceForInputBuilders();

    $inputs = $service->buildCharacterInstitutionInputs([
      'ancestry' => 'elf',
      'class' => 'fighter',
    ], 'seeded_character');

    $this->assertCount(3, $inputs);
    // No alignment on the sheet is Neutral.
    $this->assertSame('alignment', $inputs[2]['domain'] ?? '');
    $this->assertSame('Neutral', $inputs[2]['display_name'] ?? '');
    $this->assertSame('alignment_default', $inputs[2]['metadata']['source_field'] ?? '');
    $lawful_good = $service->buildCharacterInstitutionInputs(['ancestry' => 'elf', 'class' => 'fighter', 'alignment' => 'LG'], 'seeded_character');
    $this->assertSame(['Lawful', 'Good'], array_column(array_slice($lawful_good, 2), 'display_name'));
    $this->assertSame('ancestry', $inputs[0]['domain'] ?? '');
    $this->assertSame('Elf', $inputs[0]['display_name'] ?? '');
    $this->assertSame('seeded_character', $inputs[0]['metadata']['seed_source'] ?? '');
    $this->assertSame('ancestry', $inputs[0]['metadata']['source_field'] ?? '');
    $this->assertSame('profession', $inputs[1]['domain'] ?? '');
    $this->assertSame('Fighter', $inputs[1]['display_name'] ?? '');
    $this->assertSame('seeded_character', $inputs[1]['metadata']['seed_source'] ?? '');
    $this->assertSame('class', $inputs[1]['metadata']['source_field'] ?? '');
  }

  /**
   * @covers ::buildNpcInstitutionInputs
   */
  public function testBuildNpcInstitutionInputsPrefersOccupationSourceField(): void {
    $service = $this->createServiceForInputBuilders();

    $occupation_inputs = $service->buildNpcInstitutionInputs([
      'occupation' => 'dock worker',
      'class' => 'wizard',
    ], 'seeded_npc');
    $class_inputs = $service->buildNpcInstitutionInputs([
      'class' => 'wizard',
    ], 'seeded_npc');

    $this->assertSame('profession', $occupation_inputs[0]['domain'] ?? '');
    $this->assertSame('Dock Worker', $occupation_inputs[0]['display_name'] ?? '');
    $this->assertSame('occupation', $occupation_inputs[0]['metadata']['source_field'] ?? '');
    $this->assertSame('seeded_npc', $occupation_inputs[0]['metadata']['seed_source'] ?? '');
    $this->assertSame('profession', $class_inputs[0]['domain'] ?? '');
    $this->assertSame('Wizard', $class_inputs[0]['display_name'] ?? '');
    $this->assertSame('class', $class_inputs[0]['metadata']['source_field'] ?? '');
  }

  /**
   * @covers ::syncCampaignCharacterMemberships
   */
  public function testSyncCampaignCharacterMembershipsSeedsAncestryAndClass(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->never())
      ->method('delete')
      ->with('dc_campaign_relationships');
    $database->method('select')
      ->willReturn($this->buildEmptySelectQueryMock());

    $registry_calls = [];
    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->method('resolveOrCreateInstitutionSubject')
      ->willReturnCallback(static function (int $campaign_id, array $input) use (&$registry_calls): array {
        $registry_calls[] = $input;
        $domain = (string) $input['domain'];
        $display_name = (string) $input['display_name'];
        $normalized = strtolower(str_replace(' ', '-', $display_name));
        return [
          'subject_id' => 'institution_' . $domain . '_' . $normalized,
          'subject_domain' => $domain,
          'display_name' => $display_name,
        ];
      });

    $relationship_calls = [];
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->method('upsertRuntimeRelationship')
      ->willReturnCallback(static function (int $campaign_id, array $relationship) use (&$relationship_calls): int {
        $relationship_calls[] = ['campaign_id' => $campaign_id, 'relationship' => $relationship];
        return 1;
      });

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $count = $service->syncCampaignCharacterMemberships(42, 'pc-campaign-hero', [
      'ancestry' => 'elf',
      'class' => 'fighter',
    ]);

    $this->assertSame(3, $count);
    $this->assertGreaterThan(2, count($registry_calls));
    $this->assertContains([
      'domain' => 'ancestry',
      'display_name' => 'Elf',
    ], array_map(static fn(array $input): array => [
      'domain' => $input['domain'] ?? '',
      'display_name' => $input['display_name'] ?? '',
    ], $registry_calls));
    $membership_targets = [];
    $sentiment_targets = [];
    foreach ($relationship_calls as $call) {
      $relationship = $call['relationship'];
      $this->assertSame(42, $call['campaign_id']);
      $this->assertSame('campaign_character', $relationship['source_type'] ?? '');
      $this->assertSame('pc-campaign-hero', $relationship['source_id'] ?? '');
      if (($relationship['relationship_type'] ?? '') === 'institution_member') {
        $membership_targets[$relationship['target_id']] = $relationship['relationship_state'];
      }
      if (($relationship['relationship_type'] ?? '') === 'institution_sentiment') {
        $sentiment_targets[$relationship['target_id']] = $relationship['relationship_state'];
      }
    }
    $this->assertArrayHasKey('institution_ancestry_elf', $membership_targets);
    $this->assertArrayHasKey('institution_profession_fighter', $membership_targets);
    $this->assertSame('identity', $membership_targets['institution_ancestry_elf']['membership_domain'] ?? '');
    $this->assertSame('immutable', $membership_targets['institution_ancestry_elf']['membership_mutability'] ?? '');
    $this->assertSame('vocation', $membership_targets['institution_profession_fighter']['membership_domain'] ?? '');
    $this->assertSame('sticky', $membership_targets['institution_profession_fighter']['membership_mutability'] ?? '');
    $this->assertSame('known', $sentiment_targets['institution_ancestry_elf']['knowledge_state'] ?? '');
    $this->assertSame(100, $sentiment_targets['institution_ancestry_elf']['score'] ?? NULL);
    $this->assertSame('seeded', $sentiment_targets['institution_ancestry_elf']['mutation_state'] ?? '');
    $this->assertSame('unknown', $sentiment_targets['institution_ancestry_dwarf']['knowledge_state'] ?? '');
    $this->assertSame(0, $sentiment_targets['institution_ancestry_dwarf']['score'] ?? NULL);
  }

  /**
   * @covers ::syncCampaignNpcMemberships
   */
  public function testSyncCampaignNpcMembershipsIgnoresGenericNpcClassValues(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->never())
      ->method('delete')
      ->with('dc_campaign_relationships');
    $database->method('select')
      ->willReturn($this->buildEmptySelectQueryMock());

    $registry_calls = [];
    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->method('resolveOrCreateInstitutionSubject')
      ->willReturnCallback(static function (int $campaign_id, array $input) use (&$registry_calls): array {
        $registry_calls[] = $input;
        $domain = (string) $input['domain'];
        $display_name = (string) $input['display_name'];
        $normalized = strtolower(str_replace(' ', '-', $display_name));
        return [
          'subject_id' => 'institution_' . $domain . '_' . $normalized,
          'subject_domain' => $domain,
          'display_name' => $display_name,
        ];
      });

    $relationship_calls = [];
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->method('upsertRuntimeRelationship')
      ->willReturnCallback(static function (int $campaign_id, array $relationship) use (&$relationship_calls): int {
        $relationship_calls[] = ['campaign_id' => $campaign_id, 'relationship' => $relationship];
        return 1;
      });

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $count = $service->syncCampaignNpcMemberships(7, 'campaign_7_npc_bix', [
      'ancestry' => 'goblin',
      'class' => 'creature',
    ]);

    $this->assertSame(1, $count);
    $this->assertSame('Goblin', $registry_calls[0]['display_name'] ?? '');
    $membership_targets = [];
    foreach ($relationship_calls as $call) {
      if (($call['relationship']['relationship_type'] ?? '') === 'institution_member') {
        $membership_targets[] = $call['relationship']['target_id'] ?? '';
      }
    }
    $this->assertSame(['institution_ancestry_goblin'], $membership_targets);
  }

  /**
   * @covers ::buildNpcInstitutionInputs
   * @covers ::syncCampaignNpcMemberships
   */
  public function testSyncCampaignNpcMembershipsUsesExplicitStructuredSubjectIds(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->never())
      ->method('delete')
      ->with('dc_campaign_relationships');
    $database->method('select')
      ->willReturn($this->buildEmptySelectQueryMock());

    $registry_calls = [];
    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->method('resolveOrCreateInstitutionSubject')
      ->willReturnCallback(static function (int $campaign_id, array $input) use (&$registry_calls): array {
        $registry_calls[] = $input;
        $domain = (string) $input['domain'];
        $display_name = (string) $input['display_name'];
        $normalized = strtolower(str_replace(' ', '-', $display_name));
        return [
          'subject_id' => 'institution_' . $domain . '_' . $normalized,
          'subject_domain' => $domain,
          'display_name' => $display_name,
        ];
      });

    $relationship_calls = [];
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->method('upsertRuntimeRelationship')
      ->willReturnCallback(static function (int $campaign_id, array $relationship) use (&$relationship_calls): int {
        $relationship_calls[] = ['campaign_id' => $campaign_id, 'relationship' => $relationship];
        return 1;
      });

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $count = $service->syncCampaignNpcMemberships(9, 'campaign_9_npc_elira', [
      'occupation' => 'scholar',
      'home_settlement_ref' => 'institution_place_fordwatch',
      'religion_refs' => ['institution_faith_sun-oath'],
      'security_affiliation_refs' => ['institution_state_city-watch'],
    ]);

    $this->assertSame(4, $count);
    $creation_calls = array_values(array_filter($registry_calls, static fn (array $call): bool => (string) ($call['metadata']['seed_source'] ?? '') === 'npc_creation'));
    $this->assertCount(4, $creation_calls);
    $membership_targets = [];
    $sentiment_targets = [];
    foreach ($relationship_calls as $call) {
      $relationship = $call['relationship'];
      if (($relationship['relationship_type'] ?? '') === 'institution_member') {
        $membership_targets[$relationship['target_id']] = $relationship['relationship_state'];
      }
      if (($relationship['relationship_type'] ?? '') === 'institution_sentiment') {
        $sentiment_targets[$relationship['target_id']] = $relationship['relationship_state'];
      }
    }
    foreach ([
      'institution_profession_scholar',
      'institution_place_fordwatch',
      'institution_faith_sun-oath',
      'institution_state_city-watch',
    ] as $target_id) {
      $this->assertArrayHasKey($target_id, $membership_targets);
    }
    $this->assertSame('vocation', $membership_targets['institution_profession_scholar']['membership_domain'] ?? '');
    $this->assertSame('mutable', $membership_targets['institution_faith_sun-oath']['membership_mutability'] ?? '');
    $this->assertArrayHasKey('institution_profession_scholar', $sentiment_targets);
  }

  /**
   * @covers ::buildNpcInstitutionInputs
   * @covers ::syncCampaignNpcMemberships
   */
  public function testSyncCampaignNpcMembershipsInstantiatesLibraryFactionRefs(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->never())
      ->method('delete')
      ->with('dc_campaign_relationships');
    $database->method('select')
      ->willReturn($this->buildEmptySelectQueryMock());

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->expects($this->once())
      ->method('resolveOrCreateInstitutionSubject')
      ->with(
        11,
        $this->callback(static function (array $input): bool {
          return ($input['domain'] ?? '') === 'organization'
            && ($input['display_name'] ?? '') === 'The Wharf Consortium'
            && ($input['source_asset_type'] ?? '') === 'library_faction'
            && ($input['source_asset_id'] ?? '') === 'wharf_consortium'
            && (($input['metadata']['source_field'] ?? '') === 'faction_refs')
            && (($input['metadata']['seed_source'] ?? '') === 'npc_creation');
        })
      )
      ->willReturn([
        'subject_id' => 'institution_organization_wharf-consortium',
        'subject_domain' => 'organization',
        'display_name' => 'The Wharf Consortium',
        'source_asset_type' => 'library_faction',
        'source_asset_id' => 'wharf_consortium',
      ]);

    $relationship_calls = [];
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->method('upsertRuntimeRelationship')
      ->willReturnCallback(static function (int $campaign_id, array $relationship) use (&$relationship_calls): int {
        $relationship_calls[] = ['campaign_id' => $campaign_id, 'relationship' => $relationship];
        return 1;
      });

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $count = $service->syncCampaignNpcMemberships(11, 'campaign_11_npc_mara', [
      'faction_refs' => [[
        'source_asset_type' => 'library_faction',
        'source_asset_id' => 'wharf_consortium',
        'display_name' => 'The Wharf Consortium',
      ]],
    ]);

    $this->assertSame(1, $count);
    $membership_state = NULL;
    $sentiment_state = NULL;
    foreach ($relationship_calls as $call) {
      if (($call['relationship']['relationship_type'] ?? '') === 'institution_member') {
        $membership_state = $call['relationship']['relationship_state'];
      }
      if (($call['relationship']['relationship_type'] ?? '') === 'institution_sentiment') {
        $sentiment_state = $call['relationship']['relationship_state'];
      }
    }
    $this->assertSame('organization', $membership_state['institution_domain'] ?? '');
    $this->assertSame('library_faction', $membership_state['source_asset_type'] ?? '');
    $this->assertSame('wharf_consortium', $membership_state['source_asset_id'] ?? '');
    $this->assertSame('political', $sentiment_state['sentiment_domain'] ?? '');
    $this->assertSame('known', $sentiment_state['knowledge_state'] ?? '');
    $this->assertSame('seeded', $sentiment_state['mutation_state'] ?? '');
  }

  /**
   * @covers ::buildNpcInstitutionInputs
   * @covers ::syncCampaignNpcMemberships
   */
  public function testSyncCampaignNpcMembershipsRejectsAssetRefDomainMismatches(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->never())
      ->method('delete');
    $database->expects($this->never())
      ->method('select');
    $database->expects($this->never())
      ->method('startTransaction');

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->expects($this->never())
      ->method('resolveOrCreateInstitutionSubject')
      ->willReturn([]);

    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->expects($this->never())
      ->method('upsertRuntimeRelationship');

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('expected "settlement"');

    $service->syncCampaignNpcMemberships(11, 'campaign_11_npc_mara', [
      'home_settlement_ref' => [
        'domain' => 'state',
        'source_asset_type' => 'library_faction',
        'source_asset_id' => 'fordwatch_crown',
        'display_name' => 'Fordwatch Crown',
      ],
    ]);
  }

  /**
   * @covers ::syncMemberships
   * @covers ::prepareMembershipSyncInputs
   */
  public function testSyncMembershipsDoesNotCollapseDistinctInstitutionsThatShareSourceAssetProvenance(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->once())
      ->method('startTransaction');
    $database->expects($this->never())
      ->method('delete')
      ->with('dc_campaign_relationships');
    $database->method('select')
      ->willReturn($this->buildEmptySelectQueryMock());

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->expects($this->exactly(2))
      ->method('resolveOrCreateInstitutionSubject')
      ->willReturnCallback(static function (int $campaign_id, array $input, bool $preserve_existing): array {
        if (!$preserve_existing) {
          throw new \LogicException('Campaign membership must preserve existing institutions.');
        }
        return match ((string) ($input['display_name'] ?? '')) {
          'The Wharf Consortium' => [
            'subject_id' => 'institution_organization_wharf-consortium',
            'subject_domain' => 'organization',
            'display_name' => 'The Wharf Consortium',
            'source_asset_type' => 'campaign_character_wizard',
            'source_asset_id' => 'pc-97-324',
          ],
          'The Dock Ward' => [
            'subject_id' => 'institution_kin_dock-ward',
            'subject_domain' => 'kin',
            'display_name' => 'The Dock Ward',
            'source_asset_type' => 'campaign_character_wizard',
            'source_asset_id' => 'pc-97-324',
          ],
          default => throw new \RuntimeException('Unexpected institution input.'),
        };
      });

    $relationship_calls = [];
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->method('upsertRuntimeRelationship')
      ->willReturnCallback(static function (int $campaign_id, array $relationship) use (&$relationship_calls): int {
        $relationship_calls[] = $relationship;
        return 1;
      });

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $count = $service->syncMemberships(11, 'campaign_character', 'pc-97-324', [
      [
        'domain' => 'faction',
        'display_name' => 'The Wharf Consortium',
        'source_asset_type' => 'campaign_character_wizard',
        'source_asset_id' => 'pc-97-324',
        'metadata' => ['seed_source' => 'character_creation'],
      ],
      [
        'domain' => 'kin',
        'display_name' => 'The Dock Ward',
        'source_asset_type' => 'campaign_character_wizard',
        'source_asset_id' => 'pc-97-324',
        'metadata' => ['seed_source' => 'character_creation'],
      ],
    ]);

    $this->assertSame(2, $count);
    $membership_targets = [];
    foreach ($relationship_calls as $relationship) {
      if (($relationship['relationship_type'] ?? '') === 'institution_member') {
        $membership_targets[] = $relationship['target_id'] ?? '';
      }
    }
    $this->assertContains('institution_organization_wharf-consortium', $membership_targets);
    $this->assertContains('institution_kin_dock-ward', $membership_targets);
  }

  /**
   * @covers ::syncCampaignNpcMemberships
   * @covers ::seedActorFactionSentiments
   */
  public function testSyncCampaignNpcMembershipsReconcilesSeededFactionSentimentEdges(): void {
    $delete_calls = [];
    $database = $this->createMock(Connection::class);
    $database->method('delete')
      ->willReturnCallback(static function (string $table) use (&$delete_calls): object {
        $delete_calls[] = $table;
        return new class {
          public function condition(string $field, mixed $value, ?string $operator = NULL): static {
            return $this;
          }

          public function execute(): int {
            return 1;
          }
        };
      });
    $database->method('select')
      ->willReturnCallback($this->buildSelectCallback(
        relationshipRows: [[
          'id' => 71,
          'relationship_id' => 'campaign_npc--campaign_11_npc_mara--institution_sentiment--institution--institution_organization_wharf-consortium',
          'target_id' => 'institution_organization_wharf-consortium',
          'relationship_state' => json_encode([
            'edge_kind' => 'institution_sentiment',
            'sentiment_domain' => 'political',
            'knowledge_state' => 'unknown',
            'score' => 0,
            'seed_source' => 'actor_creation',
            'seed_profile_key' => 'unknown-neutral-default',
            'mutation_state' => 'seeded',
            'mutation_count' => 0,
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]],
        subjectRows: [[
          'subject_id' => 'institution_organization_wharf-consortium',
          'display_name' => 'The Wharf Consortium',
        ]]
      ));

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->expects($this->once())
      ->method('resolveOrCreateInstitutionSubject')
      ->willReturn([
        'subject_id' => 'institution_organization_wharf-consortium',
        'subject_domain' => 'organization',
        'display_name' => 'The Wharf Consortium',
        'source_asset_type' => 'library_faction',
        'source_asset_id' => 'wharf_consortium',
      ]);

    $relationship_calls = [];
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->method('upsertRuntimeRelationship')
      ->willReturnCallback(static function (int $campaign_id, array $relationship) use (&$relationship_calls): int {
        $relationship_calls[] = ['campaign_id' => $campaign_id, 'relationship' => $relationship];
        return 1;
      });

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $count = $service->syncCampaignNpcMemberships(11, 'campaign_11_npc_mara', [
      'faction_refs' => [[
        'source_asset_type' => 'library_faction',
        'source_asset_id' => 'wharf_consortium',
        'display_name' => 'The Wharf Consortium',
      ]],
    ]);

    $this->assertSame(1, $count);
    $sentiment_call = NULL;
    foreach ($relationship_calls as $call) {
      if (($call['relationship']['relationship_type'] ?? '') === 'institution_sentiment') {
        $sentiment_call = $call['relationship'];
      }
    }
    $this->assertNotNull($sentiment_call);
    $this->assertSame('known', $sentiment_call['status'] ?? '');
    $this->assertSame(100, $sentiment_call['relationship_state']['score'] ?? NULL);
    $this->assertSame('membership-self-default', $sentiment_call['relationship_state']['seed_profile_key'] ?? '');
    $this->assertSame('seeded', $sentiment_call['relationship_state']['mutation_state'] ?? '');
  }

  /**
   * @covers ::syncCampaignNpcMemberships
   * @covers ::seedActorFactionSentiments
   */
  public function testSyncCampaignNpcMembershipsDoesNotReconcileTouchedFactionSentimentEdges(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->once())
      ->method('startTransaction');
    $database->expects($this->never())
      ->method('delete')
      ->with('dc_campaign_relationships');
    $database->method('select')
      ->willReturnCallback($this->buildSelectCallback(
        relationshipRows: [[
          'id' => 72,
          'relationship_id' => 'campaign_npc--campaign_11_npc_mara--institution_sentiment--institution--institution_organization_wharf-consortium',
          'target_id' => 'institution_organization_wharf-consortium',
          'relationship_state' => json_encode([
            'edge_kind' => 'institution_sentiment',
            'sentiment_domain' => 'political',
            'knowledge_state' => 'known',
            'score' => -40,
            'seed_source' => 'actor_creation',
            'seed_profile_key' => 'unknown-neutral-default',
            'mutation_state' => 'mutated',
            'mutation_count' => 1,
            'touched_at' => 1717000000,
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]],
        subjectRows: [[
          'subject_id' => 'institution_organization_wharf-consortium',
          'display_name' => 'The Wharf Consortium',
        ]]
      ));

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->expects($this->once())
      ->method('resolveOrCreateInstitutionSubject')
      ->willReturn([
        'subject_id' => 'institution_organization_wharf-consortium',
        'subject_domain' => 'organization',
        'display_name' => 'The Wharf Consortium',
        'source_asset_type' => 'library_faction',
        'source_asset_id' => 'wharf_consortium',
      ]);

    $relationship_calls = [];
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->method('upsertRuntimeRelationship')
      ->willReturnCallback(static function (int $campaign_id, array $relationship) use (&$relationship_calls): int {
        $relationship_calls[] = $relationship;
        return 1;
      });

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $count = $service->syncCampaignNpcMemberships(11, 'campaign_11_npc_mara', [
      'faction_refs' => [[
        'source_asset_type' => 'library_faction',
        'source_asset_id' => 'wharf_consortium',
        'display_name' => 'The Wharf Consortium',
      ]],
    ]);

    $this->assertSame(1, $count);
    $sentiment_call_count = 0;
    foreach ($relationship_calls as $relationship) {
      if (($relationship['relationship_type'] ?? '') === 'institution_sentiment') {
        $sentiment_call_count++;
      }
    }
    $this->assertSame(0, $sentiment_call_count);
  }

  /**
   * @covers ::syncCampaignNpcMemberships
   * @covers ::syncMemberships
   */
  public function testSyncCampaignNpcMembershipsDoesNotReactivateTouchedMembershipEdges(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->once())
      ->method('startTransaction');
    $database->expects($this->never())
      ->method('delete');
    $database->method('select')
      ->willReturnCallback($this->buildSelectCallback(
        relationshipRows: [[
          'id' => 73,
          'relationship_id' => 'campaign_npc--campaign_11_npc_mara--institution_member--institution--institution_organization_wharf-consortium',
          'target_id' => 'institution_organization_wharf-consortium',
          'status' => 'inactive',
          'relationship_state' => json_encode([
            'edge_kind' => 'institution_membership',
            'institution_domain' => 'organization',
            'institution_display_name' => 'The Wharf Consortium',
            'source_scope' => 'npc_creation',
            'membership_domain' => 'organization',
            'membership_mutability' => 'mutable',
            'membership_status' => 'abandoned',
            'mutation_state' => 'mutated',
            'mutation_count' => 1,
            'touched_at' => 1717000000,
            'sentiment_domain' => 'political',
            'source_asset_type' => 'library_faction',
            'source_asset_id' => 'wharf_consortium',
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]]
      ));

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->expects($this->once())
      ->method('resolveOrCreateInstitutionSubject')
      ->willReturn([
        'subject_id' => 'institution_organization_wharf-consortium',
        'subject_domain' => 'organization',
        'display_name' => 'The Wharf Consortium',
        'source_asset_type' => 'library_faction',
        'source_asset_id' => 'wharf_consortium',
      ]);

    $relationship_calls = [];
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->method('upsertRuntimeRelationship')
      ->willReturnCallback(static function (int $campaign_id, array $relationship) use (&$relationship_calls): int {
        $relationship_calls[] = $relationship;
        return 1;
      });

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $count = $service->syncCampaignNpcMemberships(11, 'campaign_11_npc_mara', [
      'faction_refs' => [[
        'source_asset_type' => 'library_faction',
        'source_asset_id' => 'wharf_consortium',
        'display_name' => 'The Wharf Consortium',
      ]],
    ]);

    $this->assertSame(0, $count);
    $membership_call_count = 0;
    foreach ($relationship_calls as $relationship) {
      if (($relationship['relationship_type'] ?? '') === 'institution_member') {
        $membership_call_count++;
      }
    }
    $this->assertSame(0, $membership_call_count);
  }

  /**
   * @covers ::buildCharacterInstitutionInputs
   * @covers ::syncCampaignCharacterMemberships
   */
  public function testSyncCampaignCharacterMembershipsUsesExplicitStructuredSubjectIds(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->never())
      ->method('delete')
      ->with('dc_campaign_relationships');
    $database->method('select')
      ->willReturn($this->buildEmptySelectQueryMock());

    $registry_calls = [];
    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);
    $registry->method('resolveOrCreateInstitutionSubject')
      ->willReturnCallback(static function (int $campaign_id, array $input) use (&$registry_calls): array {
        $registry_calls[] = $input;
        $domain = (string) $input['domain'];
        $display_name = (string) $input['display_name'];
        $normalized = strtolower(str_replace(' ', '-', $display_name));
        return [
          'subject_id' => 'institution_' . $domain . '_' . $normalized,
          'subject_domain' => $domain,
          'display_name' => $display_name,
        ];
      });
    $registry->expects($this->exactly(3))
      ->method('loadInstitutionSubject')
      ->willReturnMap([
        [42, 'institution_place_fordwatch', [
          'subject_id' => 'institution_place_fordwatch',
          'subject_domain' => 'place',
          'display_name' => 'Fordwatch',
        ]],
        [42, 'institution_state_city-watch', [
          'subject_id' => 'institution_state_city-watch',
          'subject_domain' => 'state',
          'display_name' => 'City Watch',
        ]],
        [42, 'institution_kin_house-briar', [
          'subject_id' => 'institution_kin_house-briar',
          'subject_domain' => 'kin',
          'display_name' => 'House Briar',
        ]],
      ]);

    $relationship_calls = [];
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(TRUE);
    $relationships->method('upsertRuntimeRelationship')
      ->willReturnCallback(static function (int $campaign_id, array $relationship) use (&$relationship_calls): int {
        $relationship_calls[] = ['campaign_id' => $campaign_id, 'relationship' => $relationship];
        return 1;
      });

    $service = new InstitutionMembershipService(
      $database,
      $registry,
      new InstitutionNormalizationService(),
      $relationships
    );

    $count = $service->syncCampaignCharacterMemberships(42, 'pc-campaign-wizard', [
      'class' => 'wizard',
      'home_settlement_ref' => 'institution_place_fordwatch',
      'security_affiliation_refs' => ['institution_state_city-watch'],
      'family_refs' => ['institution_kin_house-briar'],
    ]);

    $this->assertSame(4, $count);
    $creation_calls = array_values(array_filter($registry_calls, static fn (array $call): bool => (string) ($call['metadata']['seed_source'] ?? '') === 'character_creation'));
    $this->assertCount(1, $creation_calls);
    $this->assertSame('profession', $creation_calls[0]['domain'] ?? '');
    $this->assertSame('Wizard', $creation_calls[0]['display_name'] ?? '');
    $membership_targets = [];
    foreach ($relationship_calls as $call) {
      if (($call['relationship']['relationship_type'] ?? '') === 'institution_member') {
        $membership_targets[$call['relationship']['target_id']] = $call['relationship']['relationship_state'];
      }
    }
    foreach ([
      'institution_profession_wizard',
      'institution_place_fordwatch',
      'institution_state_city-watch',
      'institution_kin_house-briar',
    ] as $target_id) {
      $this->assertArrayHasKey($target_id, $membership_targets);
    }
    $this->assertSame('sticky', $membership_targets['institution_profession_wizard']['membership_mutability'] ?? '');
    $this->assertSame('mutable', $membership_targets['institution_kin_house-briar']['membership_mutability'] ?? '');
  }

  /**
   * Builds an empty select-query mock.
   */
  private function buildEmptySelectQueryMock(): object {
    return new class() {
      public function fields(string $table_alias, array $fields = []): static {
        return $this;
      }

      public function condition(string $field, mixed $value, ?string $operator = NULL): static {
        return $this;
      }

      public function range(int $start, int $length): static {
        return $this;
      }

      public function orderBy(string $field, string $direction = 'ASC'): static {
        return $this;
      }

      public function execute(): static {
        return $this;
      }

      public function fetchAssoc(): array {
        return [];
      }

      public function fetchAll(int $mode = 0): array {
        return [];
      }
    };
  }

  /**
   * Builds a select callback that serves relationship and subject rows.
   */
  private function buildSelectCallback(array $relationshipRows = [], array $subjectRows = []): \Closure {
    return static function (string $table, string $alias) use ($relationshipRows, $subjectRows): object {
      $rows = match ($table) {
        'dc_campaign_relationships' => $relationshipRows,
        'dc_campaign_subject_registry' => $subjectRows,
        default => [],
      };

      return new class($rows) {
        public function __construct(private array $rows) {}

        public function fields(string $table_alias, array $fields = []): static {
          return $this;
        }

        public function condition(string $field, mixed $value, ?string $operator = NULL): static {
          return $this;
        }

        public function range(int $start, int $length): static {
          return $this;
        }

        public function orderBy(string $field, string $direction = 'ASC'): static {
          return $this;
        }

        public function execute(): static {
          return $this;
        }

        public function fetchAssoc(): array {
          return $this->rows[0] ?? [];
        }

        public function fetchAll(int $mode = 0): array {
          return $this->rows;
        }
      };
    };
  }

  /**
   * Builds a delete-query mock.
   */
  private function buildDeleteQueryMock(): object {
    return new class() {
      public function condition(string $field, mixed $value, ?string $operator = NULL): static {
        return $this;
      }

      public function execute(): int {
        return 1;
      }
    };
  }

  private function createServiceForInputBuilders(): InstitutionMembershipService {
    return new InstitutionMembershipService(
      $this->createMock(Connection::class),
      $this->createMock(CampaignSubjectRegistryService::class),
      new InstitutionNormalizationService(),
      $this->createMock(RelationshipManagerService::class)
    );
  }

}
