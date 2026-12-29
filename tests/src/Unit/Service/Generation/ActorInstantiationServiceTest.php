<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Generation\ActorCandidateResolver;
use Drupal\dungeoncrawler_content\Service\Generation\ActorInstantiationService;
use Drupal\dungeoncrawler_content\Service\Generation\ActorPlacementPlanner;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers DG-029 actor instantiation persistence from DG-028 placement plans.
 */
#[Group('dungeoncrawler_content')]
final class ActorInstantiationServiceTest extends UnitTestCase {

  private const CAMPAIGN_ID = 7;
  private const WORLD_ID = 'world-a';
  private const LEVEL_ID = 2;
  private const DISTRICT_ID = 'district-a';
  private const PROFILE_ID = 'forest-cave';

  public function testInstantiateCreatesCampaignActorsThroughCreatePrepared(): void {
    $cells = $this->cells();
    $placements = [
      $this->placement('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.', $cells[0]),
      $this->placement('cave-bat', '1.0.0', 1, 'Cave Bat', 'A chittering cave bat.', $cells[1]),
    ];
    $request = $this->request($placements, [
      $this->candidate('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.'),
      $this->candidate('cave-bat', '1.0.0', 1, 'Cave Bat', 'A chittering cave bat.'),
    ]);
    $log = new \ArrayObject();
    $database = $this->connection([
      'dc_campaign_maps' => [[['world_id' => self::WORLD_ID, 'level_id' => self::LEVEL_ID]]],
      'dc_campaigns' => [self::CAMPAIGN_ID],
      'dc_campaign_characters' => [[]],
      'dungeoncrawler_content_h3_room_cells' => [1, 1],
    ], $log);
    $definitions = $this->definitionService();
    $calls = new \ArrayObject();
    $processor = $this->createMock(ActorCommandProcessor::class);
    $processor->expects(self::exactly(2))->method('createPrepared')
      ->willReturnCallback(function (string $type, array $fields, AccountInterface $principal, bool $placement = TRUE) use ($calls) {
        self::assertSame('actor.campaign.instantiate', $type);
        self::assertFalse($placement);
        self::assertSame(self::CAMPAIGN_ID, (int) $principal->id());
        $calls[] = $fields;
        $row_id = 100 + count($calls);
        return [
          'committed' => TRUE,
          'command_type' => $type,
          'target' => [
            'scope' => 'campaign_instance',
            'actor_uuid' => 'uuid-' . $fields['instance_id'],
            'campaign_id' => self::CAMPAIGN_ID,
          ],
          'actor_row_id' => $row_id,
        ];
      });
    $service = new ActorInstantiationService($database, $definitions, $processor);

    $result = $service->instantiate($request, self::DISTRICT_ID);

    self::assertSame(ActorInstantiationService::SCHEMA_VERSION, $result['schema_version']);
    self::assertSame(ActorInstantiationService::BASIS, $result['basis']);
    self::assertSame(ActorInstantiationService::STATUS_INSTANTIATED, $result['status']);
    self::assertSame(self::CAMPAIGN_ID, $result['campaign_id']);
    self::assertSame(self::DISTRICT_ID, $result['runtime_district_id']);
    self::assertSame(self::WORLD_ID, $result['world_id']);
    self::assertSame(self::LEVEL_ID, $result['level_id']);
    self::assertSame(2, $result['actor_count']);
    self::assertSame(2, $result['created_count']);
    self::assertSame(0, $result['reused_count']);
    self::assertSame(1, $result['source_receipt_count']);
    self::assertSame(64, strlen($result['plan_hash']));
    self::assertSame(64, strlen($result['source_hash']));
    self::assertTrue($result['evidence']['mutation_performed']);
    self::assertTrue($result['evidence']['placement_performed']);
    self::assertTrue($result['evidence']['actor_instantiated']);
    self::assertFalse($result['evidence']['model_prompt_used']);
    self::assertFalse($result['evidence']['placement_binding']);
    self::assertCount(2, $result['placements']);
    self::assertSame(count($placements[0]) + 6, count($result['placements'][0]));
    self::assertSame([], (array) $log);
    self::assertCount(2, $calls);

    foreach ($placements as $index => $placement) {
      $expected_instance_id = 'da-' . substr(
        hash('sha256', self::DISTRICT_ID . ':' . $placement['instance_key']),
        0,
        60,
      );
      self::assertSame($expected_instance_id, $result['placements'][$index]['instance_id']);
      self::assertSame(101 + $index, $result['placements'][$index]['actor_row_id']);
      self::assertSame('uuid-' . $expected_instance_id, $result['placements'][$index]['actor_uuid']);
      self::assertFalse($result['placements'][$index]['reused']);
      self::assertSame($placement['h3_index'], $result['placements'][$index]['h3_index']);

      $fields = $calls[$index];
      self::assertSame([
        'instance_id',
        'campaign_id',
        'type',
        'role',
        'name',
        'level',
        'ancestry',
        'class',
        'hp_current',
        'hp_max',
        'armor_class',
        'experience_points',
        'portrait',
        'position_h3',
        'position_world_id',
        'position_level_id',
        'character_data',
        'state_data',
        'status',
        'lifecycle_state',
        'is_active',
        'joined',
        'updated',
      ], array_keys($fields));
      self::assertSame($expected_instance_id, $fields['instance_id']);
      self::assertSame(self::CAMPAIGN_ID, $fields['campaign_id']);
      self::assertSame('npc', $fields['type']);
      self::assertSame($placement['name'], $fields['name']);
      self::assertSame($placement['level'], $fields['level']);
      self::assertSame($placement['h3_index'], $fields['position_h3']);
      self::assertSame(self::WORLD_ID, $fields['position_world_id']);
      self::assertSame(self::LEVEL_ID, $fields['position_level_id']);
      self::assertSame('campaign_npc', $fields['lifecycle_state']);
      self::assertSame(1, $fields['status']);
      self::assertSame(1, $fields['is_active']);
      self::assertSame($fields['joined'], $fields['updated']);
      $state = json_decode($fields['state_data'], TRUE, flags: JSON_THROW_ON_ERROR);
      $character = json_decode($fields['character_data'], TRUE, flags: JSON_THROW_ON_ERROR);
      self::assertSame($placement['actor_id'], $state['content_id']);
      self::assertSame($placement['actor_id'], $state['source_canonical_actor_id']);
      self::assertSame($placement['version'], $state['source_canonical_actor_version']);
      self::assertSame(self::DISTRICT_ID, $state['_spawn']['room_id']);
      self::assertSame($expected_instance_id, $state['_spawn']['placement_instance_id']);
      self::assertSame($placement['name'], $character['name']);
      self::assertSame('npc', $character['type']);
      self::assertSame(8, $character['step']);
      self::assertSame($state['max_hp'], $fields['hp_max']);
      self::assertSame($state['ac'], $fields['armor_class']);
    }
    self::assertSame(9, $calls[0]['hp_current']);
    self::assertSame(9, $calls[0]['hp_max']);
    self::assertSame(15, $calls[0]['armor_class']);
    self::assertSame('skirmisher', $calls[0]['role']);
  }

  public function testInstantiateReusesExactExistingActorsWithoutWriting(): void {
    $cells = $this->cells();
    $placement = $this->placement('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.', $cells[0]);
    $instance_id = 'da-' . substr(
      hash('sha256', self::DISTRICT_ID . ':' . $placement['instance_key']),
      0,
      60,
    );
    $request = $this->request([$placement], [
      $this->candidate('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.'),
    ]);
    $log = new \ArrayObject();
    $database = $this->connection([
      'dc_campaign_maps' => [[['world_id' => self::WORLD_ID, 'level_id' => self::LEVEL_ID]]],
      'dc_campaigns' => [self::CAMPAIGN_ID],
      'dc_campaign_characters' => [[[
        'id' => 55,
        'instance_id' => $instance_id,
        'uuid' => 'uuid-existing',
        'position_h3' => $placement['h3_index'],
        'state_data' => json_encode([
          'source_canonical_actor_id' => 'goblin-scout',
          'source_canonical_actor_version' => '1.0.0',
        ]),
      ]]],
      'dungeoncrawler_content_h3_room_cells' => [1],
    ], $log);
    $processor = $this->createMock(ActorCommandProcessor::class);
    $processor->expects(self::never())->method('createPrepared');
    $service = new ActorInstantiationService($database, $this->definitionService(), $processor);

    $result = $service->instantiate($request, self::DISTRICT_ID);

    self::assertSame(1, $result['actor_count']);
    self::assertSame(0, $result['created_count']);
    self::assertSame(1, $result['reused_count']);
    self::assertTrue($result['placements'][0]['reused']);
    self::assertSame(55, $result['placements'][0]['actor_row_id']);
    self::assertSame('uuid-existing', $result['placements'][0]['actor_uuid']);
    self::assertFalse($result['evidence']['mutation_performed']);
    self::assertFalse($result['evidence']['placement_performed']);
    self::assertFalse($result['evidence']['actor_instantiated']);
    self::assertSame([], (array) $log);
  }

  public function testPlanAndSourceValidationRejectsInvalidInputsBeforePersistence(): void {
    $cells = $this->cells();
    $base_placement = $this->placement('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.', $cells[0]);
    $base_candidate = $this->candidate('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.');

    $cases = [
      [
        function (array $request): array {
          $request['placement_plan']['schema_version'] = 'wrong';
          return $request;
        },
        \InvalidArgumentException::class,
        'actor_instantiation_plan_invalid',
      ],
      [
        function (array $request): array {
          $request['placement_plan']['evidence']['mutation_performed'] = TRUE;
          return $request;
        },
        \InvalidArgumentException::class,
        'actor_instantiation_plan_invalid',
      ],
      [
        function (array $request): array {
          $request['placement_plan']['actor_count'] = 2;
          return $request;
        },
        \InvalidArgumentException::class,
        'actor_instantiation_plan_invalid',
      ],
      [
        function () use ($base_placement): array {
          $placement = $base_placement;
          $placement['h3_index'] = strtoupper($placement['h3_index']);
          return $this->request([$placement], [$this->candidate('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.')]);
        },
        \InvalidArgumentException::class,
        'actor_instantiation_placement_invalid',
      ],
      [
        function () use ($base_placement, $cells): array {
          $second = $this->placement('cave-bat', '1.0.0', 1, 'Cave Bat', 'A chittering cave bat.', $cells[1]);
          $second['h3_index'] = $base_placement['h3_index'];
          return $this->request([$base_placement, $second], [
            $this->candidate('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.'),
            $this->candidate('cave-bat', '1.0.0', 1, 'Cave Bat', 'A chittering cave bat.'),
          ]);
        },
        \InvalidArgumentException::class,
        'actor_instantiation_placement_duplicate',
      ],
      [
        function (array $request) use ($base_candidate): array {
          $request['candidate_receipts'] = [[
            'schema_version' => ActorCandidateResolver::SCHEMA_VERSION,
            'basis' => ActorCandidateResolver::BASIS,
            'status' => ActorCandidateResolver::STATUS_FALLBACK_GENERATION,
            'profile_id' => self::PROFILE_ID,
            'candidates' => [$base_candidate],
            'evidence' => [
              'model_prompt_used' => FALSE,
              'mutation_performed' => FALSE,
              'placement_performed' => FALSE,
              'actor_instantiated' => FALSE,
            ],
          ]];
          return $request;
        },
        \DomainException::class,
        'actor_instantiation_fallback_generation_required',
      ],
      [
        function (array $request): array {
          $request['candidate_receipts'][0]['candidates'][0]['actor_id'] = 'other-actor';
          return $request;
        },
        \InvalidArgumentException::class,
        'actor_instantiation_source_receipt_mismatch:goblin-scout:1.0.0',
      ],
      [
        function (array $request): array {
          $request['candidate_receipts'][0]['candidates'][0]['name'] = 'Different Name';
          return $request;
        },
        \InvalidArgumentException::class,
        'actor_instantiation_plan_source_mismatch:goblin-scout:1.0.0',
      ],
      [
        function (array $request): array {
          $request['candidate_receipts'][0]['profile_id'] = 'other-profile';
          return $request;
        },
        \InvalidArgumentException::class,
        'actor_instantiation_source_profile_mismatch:other-profile',
      ],
    ];

    foreach ($cases as [$mutator, $exception_class, $message]) {
      $database = $this->createMock(Connection::class);
      $database->expects(self::never())->method('select');
      $database->expects(self::never())->method('startTransaction');
      $definitions = $this->createMock(CanonicalDefinitionService::class);
      $definitions->expects(self::never())->method('requireCanonicalDefinitionRef');
      $processor = $this->createMock(ActorCommandProcessor::class);
      $processor->expects(self::never())->method('createPrepared');
      $request = $mutator($this->request([$base_placement], [$base_candidate]));
      $service = new ActorInstantiationService($database, $definitions, $processor);
      $this->assertThrows(
        fn() => $service->instantiate($request, self::DISTRICT_ID),
        $exception_class,
        $message,
      );
    }
  }

  public function testDefinitionValidationRejectsUnavailableRetiredMismatchedAndIncompleteActors(): void {
    $placement = $this->placement(
      'goblin-scout',
      '1.0.0',
      2,
      'Goblin Scout',
      'A wiry goblin skirmisher.',
      $this->cells()[0],
    );
    $request = $this->request([$placement], [
      $this->candidate('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.'),
    ]);

    $cases = [
      [
        function (array &$catalog): void {
          unset($catalog['goblin-scout']);
        },
        \OutOfBoundsException::class,
        'definition_missing:actor:goblin-scout',
      ],
      [
        function (array &$catalog): void {
          $catalog['goblin-scout']['retired'] = TRUE;
        },
        \DomainException::class,
        'definition_retired:actor:goblin-scout',
      ],
      [
        function (array &$catalog): void {
          $catalog['goblin-scout']['ref_version'] = '2.0.0';
        },
        \UnexpectedValueException::class,
        'actor_instantiation_definition_version_mismatch:goblin-scout:1.0.0',
      ],
      [
        function (array &$catalog): void {
          $catalog['goblin-scout']['type'] = 'creature';
        },
        \UnexpectedValueException::class,
        'actor_instantiation_definition_invalid:goblin-scout:1.0.0',
      ],
      [
        function (array &$catalog): void {
          unset($catalog['goblin-scout']['state']['ac']);
        },
        \UnexpectedValueException::class,
        'actor_instantiation_definition_stat_missing:goblin-scout:1.0.0:ac',
      ],
      [
        function (array &$catalog): void {
          $catalog['goblin-scout']['state']['level'] = 4;
        },
        \UnexpectedValueException::class,
        'actor_instantiation_definition_level_mismatch:goblin-scout:1.0.0',
      ],
    ];

    foreach ($cases as [$mutator, $exception_class, $message]) {
      $database = $this->createMock(Connection::class);
      $database->expects(self::never())->method('select');
      $database->expects(self::never())->method('startTransaction');
      $processor = $this->createMock(ActorCommandProcessor::class);
      $processor->expects(self::never())->method('createPrepared');
      $service = new ActorInstantiationService($database, $this->definitionService($mutator), $processor);
      $this->assertThrows(
        fn() => $service->instantiate($request, self::DISTRICT_ID),
        $exception_class,
        $message,
      );
    }
  }

  public function testMapOwnerAndUnmappedCellValidationRejectsWithoutWriting(): void {
    $placement = $this->placement(
      'goblin-scout',
      '1.0.0',
      2,
      'Goblin Scout',
      'A wiry goblin skirmisher.',
      $this->cells()[0],
    );
    $request = $this->request([$placement], [
      $this->candidate('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.'),
    ]);

    $cases = [
      [
        [
          'dc_campaign_maps' => [[['world_id' => self::WORLD_ID, 'level_id' => self::LEVEL_ID]]],
          'dc_campaigns' => [0],
        ],
        'actor_instantiation_campaign_owner_missing',
      ],
      [
        [
          'dc_campaign_maps' => [[['world_id' => self::WORLD_ID, 'level_id' => 9]]],
        ],
        'actor_instantiation_map_invalid',
      ],
      [
        [
          'dc_campaign_maps' => [[]],
        ],
        'actor_instantiation_map_invalid',
      ],
      [
        [
          'dc_campaign_maps' => [[['world_id' => self::WORLD_ID, 'level_id' => self::LEVEL_ID]]],
          'dc_campaigns' => [self::CAMPAIGN_ID],
          'dc_campaign_characters' => [[]],
          'dungeoncrawler_content_h3_room_cells' => [0],
        ],
        'actor_instantiation_placement_unmapped:' . $placement['h3_index'],
      ],
    ];

    foreach ($cases as [$responses, $message]) {
      $log = new \ArrayObject();
      $database = $this->connection($responses, $log);
      $processor = $this->createMock(ActorCommandProcessor::class);
      $processor->expects(self::never())->method('createPrepared');
      $service = new ActorInstantiationService($database, $this->definitionService(), $processor);
      $this->assertThrows(
        fn() => $service->instantiate($request, self::DISTRICT_ID),
        \RuntimeException::class,
        $message,
      );
      self::assertSame([], (array) $log);
    }
  }

  public function testOccupiedCellAndConflictingInstanceRejectBeforeWriting(): void {
    $cells = $this->cells();
    $placement = $this->placement('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.', $cells[0]);
    $instance_id = 'da-' . substr(
      hash('sha256', self::DISTRICT_ID . ':' . $placement['instance_key']),
      0,
      60,
    );
    $request = $this->request([$placement], [
      $this->candidate('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.'),
    ]);

    $occupied_log = new \ArrayObject();
    $occupied = $this->connection([
      'dc_campaign_maps' => [[['world_id' => self::WORLD_ID, 'level_id' => self::LEVEL_ID]]],
      'dc_campaigns' => [self::CAMPAIGN_ID],
      'dc_campaign_characters' => [[[
        'id' => 12,
        'instance_id' => 'da-other',
        'uuid' => 'uuid-other',
        'position_h3' => $placement['h3_index'],
        'state_data' => json_encode(['source_canonical_actor_id' => 'cave-bat']),
      ]]],
    ], $occupied_log);
    $processor = $this->createMock(ActorCommandProcessor::class);
    $processor->expects(self::never())->method('createPrepared');
    $this->assertThrows(
      fn() => (new ActorInstantiationService($occupied, $this->definitionService(), $processor))
        ->instantiate($request, self::DISTRICT_ID),
      \RuntimeException::class,
      'actor_instantiation_cell_occupied:' . $placement['h3_index'],
    );
    self::assertSame([], (array) $occupied_log);

    $conflict_log = new \ArrayObject();
    $conflict = $this->connection([
      'dc_campaign_maps' => [[['world_id' => self::WORLD_ID, 'level_id' => self::LEVEL_ID]]],
      'dc_campaigns' => [self::CAMPAIGN_ID],
      'dc_campaign_characters' => [[[
        'id' => 13,
        'instance_id' => $instance_id,
        'uuid' => 'uuid-conflict',
        'position_h3' => $placement['h3_index'],
        'state_data' => json_encode([
          'source_canonical_actor_id' => 'goblin-scout',
          'source_canonical_actor_version' => '2.0.0',
        ]),
      ]]],
    ], $conflict_log);
    $this->assertThrows(
      fn() => (new ActorInstantiationService($conflict, $this->definitionService(), $processor))
        ->instantiate($request, self::DISTRICT_ID),
      \RuntimeException::class,
      'actor_instantiation_instance_conflict:' . $instance_id,
    );
    self::assertSame([], (array) $conflict_log);
  }

  public function testFailureMidPlanRollsBackOuterTransactionAndRethrows(): void {
    $cells = $this->cells();
    $placements = [
      $this->placement('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.', $cells[0]),
      $this->placement('cave-bat', '1.0.0', 1, 'Cave Bat', 'A chittering cave bat.', $cells[1]),
    ];
    $request = $this->request($placements, [
      $this->candidate('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.'),
      $this->candidate('cave-bat', '1.0.0', 1, 'Cave Bat', 'A chittering cave bat.'),
    ]);
    $log = new \ArrayObject();
    $database = $this->connection([
      'dc_campaign_maps' => [[['world_id' => self::WORLD_ID, 'level_id' => self::LEVEL_ID]]],
      'dc_campaigns' => [self::CAMPAIGN_ID],
      'dc_campaign_characters' => [[]],
      'dungeoncrawler_content_h3_room_cells' => [1, 1],
    ], $log);
    $calls = 0;
    $processor = $this->createMock(ActorCommandProcessor::class);
    $processor->expects(self::exactly(2))->method('createPrepared')
      ->willReturnCallback(function () use (&$calls) {
        $calls++;
        if ($calls === 2) {
          throw new \RuntimeException('simulated_second_actor_failure');
        }
        return [
          'committed' => TRUE,
          'actor_row_id' => 501,
          'target' => ['actor_uuid' => 'uuid-501'],
        ];
      });
    $service = new ActorInstantiationService($database, $this->definitionService(), $processor);

    $this->assertThrows(
      fn() => $service->instantiate($request, self::DISTRICT_ID),
      \RuntimeException::class,
      'simulated_second_actor_failure',
    );
    self::assertSame(['rollback'], (array) $log);
    self::assertSame(2, $calls);
  }

  public function testUncommittedActorReceiptRollsBackAndFails(): void {
    $placement = $this->placement(
      'goblin-scout',
      '1.0.0',
      2,
      'Goblin Scout',
      'A wiry goblin skirmisher.',
      $this->cells()[0],
    );
    $request = $this->request([$placement], [
      $this->candidate('goblin-scout', '1.0.0', 2, 'Goblin Scout', 'A wiry goblin skirmisher.'),
    ]);
    $instance_id = 'da-' . substr(
      hash('sha256', self::DISTRICT_ID . ':' . $placement['instance_key']),
      0,
      60,
    );
    $log = new \ArrayObject();
    $database = $this->connection([
      'dc_campaign_maps' => [[['world_id' => self::WORLD_ID, 'level_id' => self::LEVEL_ID]]],
      'dc_campaigns' => [self::CAMPAIGN_ID],
      'dc_campaign_characters' => [[]],
      'dungeoncrawler_content_h3_room_cells' => [1],
    ], $log);
    $processor = $this->createMock(ActorCommandProcessor::class);
    $processor->expects(self::once())->method('createPrepared')
      ->willReturn(['committed' => FALSE, 'actor_row_id' => 0]);
    $service = new ActorInstantiationService($database, $this->definitionService(), $processor);

    $this->assertThrows(
      fn() => $service->instantiate($request, self::DISTRICT_ID),
      \RuntimeException::class,
      'actor_instantiation_actor_not_committed:' . $instance_id,
    );
    self::assertSame(['rollback'], (array) $log);
  }

  public function testServiceSourceUsesOnlyActorCommandProcessorForWrites(): void {
    $source = file_get_contents((string) (new \ReflectionClass(ActorInstantiationService::class))->getFileName());
    self::assertIsString($source);
    self::assertStringContainsString("createPrepared('actor.campaign.instantiate'", $source);
    foreach (['->insert(', '->update(', '->delete(', '->merge(', '->upsert(', 'storeReceipt', 'saveCampaignActor'] as $forbidden) {
      self::assertStringNotContainsString($forbidden, $source);
    }
  }

  /**
   * @return array{0:string,1:string}
   */
  private function cells(): array {
    $cells = H3SpatialHelper::h3GridDisk(
      H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14),
      2,
    );
    self::assertGreaterThanOrEqual(2, count($cells));
    return [$cells[0], $cells[1]];
  }

  private function placement(string $actor_id, string $version, int $level, string $name, string $description, string $cell): array {
    return [
      'instance_key' => hash('sha256', $actor_id . ':' . $version . ':' . $cell),
      'actor_id' => $actor_id,
      'version' => $version,
      'level' => $level,
      'name' => $name,
      'description' => $description,
      'h3_index' => $cell,
    ];
  }

  private function candidate(string $actor_id, string $version, int $level, string $name, string $description): array {
    return [
      'actor_id' => $actor_id,
      'version' => $version,
      'level' => $level,
      'name' => $name,
      'description' => $description,
      'hex_footprint' => 1,
    ];
  }

  private function request(array $placements, array $candidates, string $profile_id = self::PROFILE_ID): array {
    return [
      'campaign_id' => self::CAMPAIGN_ID,
      'world_id' => self::WORLD_ID,
      'level_id' => self::LEVEL_ID,
      'placement_plan' => [
        'schema_version' => ActorPlacementPlanner::SCHEMA_VERSION,
        'basis' => ActorPlacementPlanner::BASIS,
        'status' => ActorPlacementPlanner::STATUS_PLANNED,
        'profile_id' => $profile_id,
        'seed' => 'seed-a',
        'party_level' => 3,
        'actor_count' => count($placements),
        'target' => ['actor_count' => count($placements)],
        'placements' => $placements,
        'evidence' => [
          'model_prompt_used' => FALSE,
          'mutation_performed' => FALSE,
          'placement_performed' => FALSE,
          'actor_instantiated' => FALSE,
        ],
      ],
      'candidate_receipts' => [[
        'schema_version' => ActorCandidateResolver::SCHEMA_VERSION,
        'basis' => ActorCandidateResolver::BASIS,
        'status' => ActorCandidateResolver::STATUS_CANONICAL,
        'profile_id' => $profile_id,
        'candidates' => $candidates,
        'evidence' => [
          'model_prompt_used' => FALSE,
          'mutation_performed' => FALSE,
          'placement_performed' => FALSE,
          'actor_instantiated' => FALSE,
        ],
      ]],
    ];
  }

  private function connection(array $responses, \ArrayObject $log): Connection {
    $queues = $responses;
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturnCallback(function (string $table) use (&$queues) {
      if (empty($queues[$table])) {
        throw new \RuntimeException('unexpected_select:' . $table);
      }
      $result = array_shift($queues[$table]);
      return $this->selectMock($result);
    });
    $database->method('startTransaction')->willReturnCallback(function () use ($log) {
      return new class($log) {

        public function __construct(private \ArrayObject $log) {}

        public function rollBack(): void {
          $this->log[] = 'rollback';
        }

      };
    });
    return $database;
  }

  private function selectMock(mixed $result): SelectInterface {
    $select = $this->createMock(SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('countQuery')->willReturnSelf();
    $select->method('execute')->willReturn(new class($result) {

      public function __construct(private mixed $result) {}

      public function fetchAll(int $mode = \PDO::FETCH_ASSOC): array {
        return is_array($this->result) ? $this->result : [];
      }

      public function fetchField(int $index = 0): mixed {
        return $this->result;
      }

    });
    return $select;
  }

  private function definitionService(?callable $mutator = NULL): CanonicalDefinitionService {
    $catalog = [
      'goblin-scout' => [
        'version' => '1.0.0',
        'ref_version' => '1.0.0',
        'payload_version' => '1.0.0',
        'type' => 'npc',
        'name' => 'Goblin Scout',
        'state' => [
          'hp_current' => 9,
          'max_hp' => 9,
          'ac' => 15,
          'level' => 2,
          'role' => 'skirmisher',
          'ancestry' => 'goblin',
          'class' => 'scout',
          'experience_points' => 25,
          'portrait' => 'goblin-scout.png',
        ],
      ],
      'cave-bat' => [
        'version' => '1.0.0',
        'ref_version' => '1.0.0',
        'payload_version' => '1.0.0',
        'type' => 'npc',
        'name' => 'Cave Bat',
        'state' => [
          'hp_current' => 4,
          'max_hp' => 4,
          'ac' => 12,
          'level' => 1,
          'role' => 'brute',
          'ancestry' => 'bat',
          'class' => 'animal',
          'portrait' => 'cave-bat.png',
        ],
      ],
    ];
    if ($mutator !== NULL) {
      $mutator($catalog);
    }

    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('requireCanonicalDefinitionRef')->willReturnCallback(function (string $family, string $definition_id) use ($catalog) {
      self::assertSame('actor', $family);
      if (!isset($catalog[$definition_id])) {
        throw new \OutOfBoundsException('definition_missing:actor:' . $definition_id);
      }
      return [
        'definition_id' => $definition_id,
        'version' => $catalog[$definition_id]['ref_version'],
        'family' => 'actor',
        'label' => $catalog[$definition_id]['name'],
        'category' => $catalog[$definition_id]['type'],
        'source_table' => 'dc_campaign_characters',
        'source_hash' => str_repeat('a', 64),
      ];
    });
    $definitions->method('assertDefinitionSelectable')->willReturnCallback(function (string $family, string $definition_id) use ($catalog) {
      self::assertSame('actor', $family);
      if (!isset($catalog[$definition_id])) {
        throw new \OutOfBoundsException('definition_missing:actor:' . $definition_id);
      }
      if (!empty($catalog[$definition_id]['retired'])) {
        throw new \DomainException('definition_retired:actor:' . $definition_id);
      }
    });
    $definitions->method('definitionPayload')->willReturnCallback(function (string $family, string $definition_id) use ($catalog) {
      self::assertSame('actor', $family);
      if (!isset($catalog[$definition_id])) {
        throw new \OutOfBoundsException('definition_not_found');
      }
      return [
        'actor_id' => $definition_id,
        'version' => $catalog[$definition_id]['payload_version'],
        'actor_type' => $catalog[$definition_id]['type'],
        'display_name' => $catalog[$definition_id]['name'],
        'state_data' => $catalog[$definition_id]['state'],
      ];
    });
    return $definitions;
  }

  private function assertThrows(callable $callable, string $exception_class, string $message): void {
    try {
      $callable();
    }
    catch (\Throwable $exception) {
      self::assertInstanceOf($exception_class, $exception, $exception->getMessage());
      self::assertSame($message, $exception->getMessage());
      return;
    }
    self::fail('Expected ' . $exception_class . ': ' . $message);
  }

}
