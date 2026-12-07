<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CampaignSubjectRegistryService;
use Drupal\dungeoncrawler_content\Service\InstitutionDispositionMatrixService;
use Drupal\dungeoncrawler_content\Service\InstitutionMembershipService;
use Drupal\dungeoncrawler_content\Service\InstitutionLibraryService;
use Drupal\dungeoncrawler_content\Service\InstitutionNormalizationService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\dungeoncrawler_content\Service\StorylineInstitutionRealizationService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Covers realization of a storyline's authored institutions in a campaign.
 *
 * @group dungeoncrawler_content
 * @group social
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\StorylineInstitutionRealizationService
 */
class StorylineInstitutionRealizationServiceTest extends UnitTestCase {

  /**
   * @covers ::realizeStorylineInstitutions
   */
  public function testRealizesTiedInstitutionsStancesAndTiesThroughTheirAuthorities(): void {
    $subject_inputs = [];
    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('resolveOrCreateInstitutionSubject')
      ->willReturnCallback(static function (int $campaign_id, array $input) use (&$subject_inputs): array {
        $subject_id = 'institution_' . $input['domain'] . '_' . strtolower(str_replace(' ', '-', $input['display_name']));
        $subject_inputs[$subject_id] = $input;
        return ['subject_id' => $subject_id];
      });

    $storyline = $this->buildStoryline();
    $sentiments = [];
    $membership = $this->createMock(InstitutionMembershipService::class);
    $membership->expects($this->once())
      ->method('syncStorylineContactMemberships')
      ->with(42, $storyline)
      ->willReturn(3);
    $membership->method('seedAuthoredInstitutionSentiment')
      ->willReturnCallback(static function (...$arguments) use (&$sentiments): int {
        $sentiments[] = $arguments;
        return 1;
      });

    $edges = [];
    $matrix = $this->createMock(InstitutionDispositionMatrixService::class);
    $matrix->method('seedAuthoredInstitutionDispositionEdge')
      ->willReturnCallback(static function (...$arguments) use (&$edges): int {
        $edges[] = $arguments;
        return 1;
      });

    $service = new StorylineInstitutionRealizationService($registry, new InstitutionNormalizationService(), $membership, $matrix);
    $summary = $service->realizeStorylineInstitutions(42, $storyline);

    $this->assertSame(['subjects' => 4, 'memberships_synced' => 3, 'stances' => 4, 'ties' => 2], $summary);

    // No contact is tied to the Old Kingdom, but Blackroot Clan sits inside
    // it and membership is inherited: it is realized, parents first.
    $this->assertSame(
      ['institution_state_ford-watch', 'institution_state_old-kingdom', 'institution_kin_blackroot-clan', 'institution_kin_blackblack-clan'],
      array_keys($subject_inputs)
    );
    $blackroot = $subject_inputs['institution_kin_blackroot-clan'];
    $this->assertSame('storyline_institution', $blackroot['source_asset_type']);
    $this->assertSame('institution_kin_blackroot-clan', $blackroot['source_asset_id']);
    $this->assertSame('institution_state_old-kingdom', $blackroot['parent_subject_id']);
    $this->assertSame([
      'source_storyline_id' => 'clans-blight-c42',
      'description' => 'Root-farmers of the vale.',
      'purpose' => 'Hold the vale.',
      'seat_id' => 'room-longhouse',
      'leader' => ['entity_id' => 'actor-elder', 'runtime_entity_id' => 'campaign_42_npc_elder'],
    ], $blackroot['metadata']);
    $this->assertSame('institution_kin_blackroot-clan', $subject_inputs['institution_kin_blackblack-clan']['parent_subject_id']);
    $this->assertArrayNotHasKey('leader', $subject_inputs['institution_kin_blackblack-clan']['metadata']);
    $this->assertArrayNotHasKey('purpose', $subject_inputs['institution_kin_blackblack-clan']['metadata']);

    $this->assertSame([
      [42, 'institution_state_ford-watch', 'institution_kin_blackroot-clan', -50, 'storyline_authored', 'storyline-authored-stance', ''],
      [42, 'institution_state_old-kingdom', 'institution_kin_blackroot-clan', 100, 'storyline_authored', 'storyline-authored-stance', 'Fealty.'],
      [42, 'institution_kin_blackblack-clan', 'institution_kin_blackroot-clan', -100, 'storyline_authored', 'storyline-authored-stance', 'Blood-debt.'],
      [42, 'institution_kin_blackblack-clan', 'institution_state_old-kingdom', 50, 'storyline_authored', 'storyline-authored-stance', 'Old oaths.'],
    ], $edges);

    $this->assertSame([
      [42, 'campaign_npc', 'campaign_42_npc_outcast', 'institution_kin_blackroot-clan', -50, 'storyline_authored', 'storyline-authored-exile', 'Authored as exile of the institution in storyline clans-blight-c42.'],
      [42, 'campaign_npc', 'campaign_42_npc_friend', 'institution_kin_blackblack-clan', 50, 'storyline_authored', 'storyline-authored-ally', 'Authored as ally of the institution in storyline clans-blight-c42.'],
    ], $sentiments);
  }

  /**
   * @covers ::realizeStorylineInstitutions
   */
  public function testRealizesUnaffiliatedInstitutionsAndTheirStances(): void {
    $subjects = [];
    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('resolveOrCreateInstitutionSubject')
      ->willReturnCallback(static function (int $campaign_id, array $input, bool $preserve_existing, bool $additive_metadata) use (&$subjects): array {
        $id = 'institution_' . $input['domain'] . '_' . strtolower(str_replace(' ', '-', $input['display_name']));
        $subjects[$id] = [$input['parent_subject_id'], $preserve_existing, $additive_metadata];
        return ['subject_id' => $id];
      });
    $matrix = $this->createMock(InstitutionDispositionMatrixService::class);
    $matrix->expects($this->once())
      ->method('seedAuthoredInstitutionDispositionEdge')
      ->with(42, 'institution_kin_river-clan', 'institution_state_old-kingdom', 50, 'storyline_authored', 'storyline-authored-stance', 'Old alliance.');
    $membership = $this->createMock(InstitutionMembershipService::class);
    $membership->expects($this->once())->method('syncStorylineContactMemberships')->willReturn(0);
    $service = new StorylineInstitutionRealizationService($registry, new InstitutionNormalizationService(), $membership, $matrix);

    $storyline = [
      'storyline_id' => 'river-story',
      'storyline_data' => [
        'contacts' => [],
        'metadata' => [
          'storyline_builder' => [
            'institutions' => [
              [
                'institution_id' => 'institution_kin_river-clan',
                'domain' => 'family',
                'name' => 'River Clan',
                'parent_institution_id' => 'institution_state_old-kingdom',
                'stances' => [
                  [
                    'toward_institution_id' => 'institution_state_old-kingdom',
                    'attitude' => 'friendly',
                    'reason' => 'Old alliance.',
                  ],
                ],
              ],
              ['institution_id' => 'institution_state_old-kingdom', 'domain' => 'government', 'name' => 'Old Kingdom'],
            ],
          ],
        ],
      ],
    ];

    $this->assertSame(['subjects' => 2, 'memberships_synced' => 0, 'stances' => 1, 'ties' => 0], $service->realizeStorylineInstitutions(42, $storyline));
    $this->assertSame([
      'institution_state_old-kingdom' => ['', TRUE, TRUE],
      'institution_kin_river-clan' => ['institution_state_old-kingdom', TRUE, TRUE],
    ], $subjects);
  }

  /**
   * @covers ::realizeStorylineInstitutions
   */
  public function testUnaffiliatedInstitutionWithUnknownParentFailsBeforeWriting(): void {
    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->expects($this->never())->method('resolveOrCreateInstitutionSubject');
    $service = new StorylineInstitutionRealizationService(
      $registry,
      new InstitutionNormalizationService(),
      $this->createMock(InstitutionMembershipService::class),
      $this->createMock(InstitutionDispositionMatrixService::class)
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('institution "institution_kin_river-clan" sits inside "missing", which the storyline does not define');
    $service->realizeStorylineInstitutions(42, [
      'storyline_id' => 'river-story',
      'storyline_data' => [
        'metadata' => [
          'storyline_builder' => [
            'institutions' => [
              [
                'institution_id' => 'institution_kin_river-clan',
                'domain' => 'family',
                'name' => 'River Clan',
                'parent_institution_id' => 'missing',
              ],
            ],
          ],
        ],
      ],
    ]);
  }

  public function testInvalidInstitutionStancesFailBeforeWriting(): void {
    foreach ([
      ['target' => 'missing', 'attitude' => 'friendly', 'error' => 'invalid stance target "missing"'],
      ['target' => 'institution_kin_river-clan', 'attitude' => 'friendly', 'error' => 'invalid stance target "institution_kin_river-clan"'],
      ['target' => 'institution_state_old-kingdom', 'attitude' => 'unknown', 'error' => 'unsupported stance attitude "unknown"'],
    ] as $case) {
      $registry = $this->createMock(CampaignSubjectRegistryService::class);
      $registry->expects($this->never())->method('resolveOrCreateInstitutionSubject');
      $matrix = $this->createMock(InstitutionDispositionMatrixService::class);
      $matrix->expects($this->never())->method('seedAuthoredInstitutionDispositionEdge');
      $service = new StorylineInstitutionRealizationService(
        $registry, new InstitutionNormalizationService(), $this->createMock(InstitutionMembershipService::class),
        $matrix
      );
      $storyline = ['storyline_id' => 'river-story', 'storyline_data' => [
        'metadata' => ['storyline_builder' => ['institutions' => [
          [
            'institution_id' => 'institution_kin_river-clan', 'domain' => 'family', 'name' => 'River Clan',
            'stances' => [['toward_institution_id' => $case['target'], 'attitude' => $case['attitude']]],
          ],
          ['institution_id' => 'institution_state_old-kingdom', 'domain' => 'government', 'name' => 'Old Kingdom'],
        ]]],
      ]];
      try {
        $service->realizeStorylineInstitutions(42, $storyline);
        $this->fail('Invalid stance must not be silently skipped or partially applied.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString($case['error'], $exception->getMessage());
      }
    }
  }

  /**
   * @covers ::realizeStorylineInstitutions
   */
  public function testLaterStorylineAddsInitiallyAbsentInstitutionAttributes(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_subject_registry} (id INTEGER PRIMARY KEY, campaign_id INTEGER, subject_id TEXT, subject_kind TEXT, subject_domain TEXT, subject_key TEXT, display_name TEXT, normalized_label TEXT, entity_ref TEXT, source_asset_type TEXT, source_asset_id TEXT, status TEXT, metadata_json TEXT, created INTEGER, changed INTEGER)');
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(FALSE);
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->expects($this->never())->method('ensureRecord');
    $library->expects($this->never())->method('chain');
    $registry = new CampaignSubjectRegistryService($database, new InstitutionNormalizationService(), $relationships, $library);
    $service = new StorylineInstitutionRealizationService(
      $registry,
      new InstitutionNormalizationService(),
      $this->createMock(InstitutionMembershipService::class),
      $this->createMock(InstitutionDispositionMatrixService::class)
    );
    $institution = [
      'institution_id' => 'institution_state_city-watch',
      'domain' => 'watch',
      'name' => 'City Watch',
      'description' => 'Campaign description',
    ];
    $storyline = static fn(string $id, array $entry): array => [
      'storyline_id' => $id,
      'storyline_data' => ['metadata' => ['storyline_builder' => ['institutions' => [$entry]]]],
    ];

    $transaction = $database->startTransaction();
    $service->realizeStorylineInstitutions(42, $storyline('first', $institution));
    unset($transaction);
    $initial = json_decode($database->select('dc_campaign_subject_registry', 'r')->fields('r', ['metadata_json'])->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertArrayNotHasKey('purpose', $initial);
    $this->assertArrayNotHasKey('leader', $initial);

    $database->update('dc_campaign_subject_registry')->fields([
      'display_name' => 'Renamed Watch',
      'normalized_label' => 'renamed-watch',
      'subject_key' => 'state:renamed-watch',
    ])->condition('campaign_id', 42)->execute();
    $institution['description'] = 'Different storyline description';
    $institution['purpose'] = 'Protect the ford';
    $transaction = $database->startTransaction();
    $service->realizeStorylineInstitutions(42, $storyline('second', $institution));
    unset($transaction);
    $updated = json_decode($database->select('dc_campaign_subject_registry', 'r')->fields('r', ['metadata_json'])->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('Campaign description', $updated['description']);
    $this->assertSame('Protect the ford', $updated['purpose']);
    $this->assertSame('first', $updated['source_storyline_id']);
    $rows = $database->select('dc_campaign_subject_registry', 'r')->fields('r')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(1, $rows);
    $this->assertSame('Renamed Watch', $rows[0]['display_name']);
    $this->assertSame('institution_state_city-watch', $rows[0]['subject_id']);
  }

  /**
   * @covers ::realizeStorylineInstitutions
   */
  public function testTieWithoutRealizedNpcFailsLoudly(): void {
    $storyline = $this->buildStoryline();
    unset($storyline['storyline_data']['contacts'][2]['runtime_entity_id']);

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('resolveOrCreateInstitutionSubject')
      ->willReturnCallback(static fn (int $campaign_id, array $input): array => [
        'subject_id' => 'institution_' . $input['domain'] . '_' . strtolower(str_replace(' ', '-', $input['display_name'])),
      ]);
    $membership = $this->createMock(InstitutionMembershipService::class);
    $membership->expects($this->never())->method('seedAuthoredInstitutionSentiment');

    $service = new StorylineInstitutionRealizationService(
      $registry,
      new InstitutionNormalizationService(),
      $membership,
      $this->createMock(InstitutionDispositionMatrixService::class)
    );

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Storyline contact "actor-outcast" is tied to institution "institution_kin_blackroot-clan" but has no runtime_entity_id');
    $service->realizeStorylineInstitutions(42, $storyline);
  }

  /**
   * @covers ::realizeStorylineInstitutions
   */
  public function testUnsupportedStandingFailsBeforeAnythingIsWritten(): void {
    $storyline = $this->buildStoryline();
    $storyline['storyline_data']['contacts'][3]['relationship_state']['authored_affiliations'][0]['standing'] = 'rival';

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->expects($this->never())->method('resolveOrCreateInstitutionSubject');
    $membership = $this->createMock(InstitutionMembershipService::class);
    $membership->expects($this->never())->method('syncStorylineContactMemberships');
    $membership->expects($this->never())->method('seedAuthoredInstitutionSentiment');

    $service = new StorylineInstitutionRealizationService(
      $registry,
      new InstitutionNormalizationService(),
      $membership,
      $this->createMock(InstitutionDispositionMatrixService::class)
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('unsupported standing "rival"');
    $service->realizeStorylineInstitutions(42, $storyline);
  }

  /**
   * A campaign storyline with two clans, a watch and an untied kingdom.
   */
  private function buildStoryline(): array {
    $contact = static fn (string $actor, array $affiliations): array => [
      'entity_type' => 'campaign_npc',
      'entity_id' => 'actor-' . $actor,
      'runtime_entity_id' => 'campaign_42_npc_' . $actor,
      'relationship_state' => ['authored_affiliations' => $affiliations],
    ];

    return [
      'storyline_id' => 'clans-blight-c42',
      'storyline_data' => [
        'metadata' => [
          'template_id' => 'clans-blight',
          'storyline_builder' => [
            'institutions' => [
              [
                'institution_id' => 'institution_kin_blackroot-clan',
                'domain' => 'family',
                'name' => 'Blackroot Clan',
                'description' => 'Root-farmers of the vale.',
                'purpose' => 'Hold the vale.',
                'seat_id' => 'room-longhouse',
                'leader_actor_id' => 'actor-elder',
                'parent_institution_id' => 'institution_state_old-kingdom',
                'stances' => [],
              ],
              [
                'institution_id' => 'institution_kin_blackblack-clan',
                'domain' => 'family',
                'name' => 'Blackblack Clan',
                'parent_institution_id' => 'institution_kin_blackroot-clan',
                'stances' => [
                  ['toward_institution_id' => 'institution_kin_blackroot-clan', 'attitude' => 'hostile', 'reason' => 'Blood-debt.'],
                  ['toward_institution_id' => 'institution_state_old-kingdom', 'attitude' => 'friendly', 'reason' => 'Old oaths.'],
                ],
              ],
              [
                'institution_id' => 'institution_state_ford-watch',
                'domain' => 'security',
                'name' => 'Ford Watch',
                'stances' => [
                  ['toward_institution_id' => 'institution_kin_blackroot-clan', 'attitude' => 'unfriendly'],
                ],
              ],
              [
                'institution_id' => 'institution_state_old-kingdom',
                'domain' => 'government',
                'name' => 'Old Kingdom',
                'stances' => [
                  ['toward_institution_id' => 'institution_kin_blackroot-clan', 'attitude' => 'helpful', 'reason' => 'Fealty.'],
                ],
              ],
            ],
          ],
        ],
        'contacts' => [
          $contact('elder', [['institution_id' => 'institution_kin_blackroot-clan', 'standing' => 'leader']]),
          $contact('rival', [['institution_id' => 'institution_kin_blackblack-clan']]),
          $contact('outcast', [['institution_id' => 'institution_kin_blackroot-clan', 'standing' => 'exile']]),
          $contact('friend', [
            ['institution_id' => 'institution_state_ford-watch', 'standing' => 'member'],
            ['institution_id' => 'institution_kin_blackblack-clan', 'standing' => 'ally'],
          ]),
        ],
      ],
    ];
  }

}
