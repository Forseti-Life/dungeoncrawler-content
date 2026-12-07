<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Schema;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\ActiveEffectStoreService;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\ImpactContractService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\Tests\UnitTestCase;

/**
 * Covers progression metadata exposure on character state payloads.
 *
 * @group dungeoncrawler_content
 * @group leveling
 */
class CharacterStateServiceTest extends UnitTestCase {

  /**
   * Runtime vitals override actor sheet values without inventing missing HP.
   */
  public function testRuntimeActorHealthOverlay(): void {
    $cases = [
      [['metadata' => ['stats' => ['currentHp' => 14, 'maxHp' => 20]]], [], 14, 20],
      [['hit_points' => ['current' => 0, 'max' => 20], 'metadata' => ['stats' => ['currentHp' => 14, 'maxHp' => 20]]], [], 0, 20],
      [['metadata' => ['stats' => ['currentHp' => 14, 'maxHp' => 20]]], [['entity_id' => 'actor-1', 'hp' => 0, 'max_hp' => 25]], 0, 25],
      [['active' => TRUE], [], 22, 30],
      [['active' => TRUE], [['entity_id' => 'actor-1', 'hp' => 7]], 7, 30],
      [['metadata' => ['stats' => ['currentHp' => 9, 'maxHp' => 20]], 'stats' => ['currentHp' => 18, 'maxHp' => 20]], [], 9, 20],
      [['stats' => ['currentHp' => 8, 'maxHp' => 10]], [], 8, 10],
    ];

    foreach ($cases as [$actor_state, $participants, $expected_current, $expected_max]) {
      $state = $this->applyRuntimeActorOverlay($actor_state, $participants);

      $this->assertSame(['current' => $expected_current, 'max' => $expected_max, 'temporary' => 3], $state['resources']['hitPoints']);
      $this->assertSame($expected_current, $state['hp_current']);
      $this->assertSame($expected_max, $state['hp_max']);
    }
  }

  public function testRuntimeActorConditionOverlay(): void {
    $metadata = ['conditions' => [['condition_type' => 'frightened', 'value' => 1]]];
    $state = $this->applyRuntimeActorOverlay(['metadata' => $metadata], []);
    $this->assertSame([['condition_type' => 'frightened', 'name' => 'frightened', 'value' => 1]], $state['conditions']);

    $state = $this->applyRuntimeActorOverlay(['metadata' => $metadata, 'conditions' => []], []);
    $this->assertSame([], $state['conditions']);

    $state = $this->applyRuntimeActorOverlay(['metadata' => $metadata], [
      ['entity_id' => 'actor-1', 'conditions' => ['Prone']],
    ]);
    $this->assertSame([['condition_type' => 'prone', 'name' => 'Prone']], $state['conditions']);
  }

  private function applyRuntimeActorOverlay(array $actor_state, array $participants): array {
    $database = $this->createMock(Connection::class);
    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')->willReturn(TRUE);
    $database->method('schema')->willReturn($schema);
    $database->method('select')->willReturnOnConsecutiveCalls(
      $this->buildRuntimeOverlayQueryMock([
        'actor_instance_id' => 'actor-1',
        'entity_payload' => json_encode(['state' => $actor_state]),
      ]),
      $this->buildRuntimeOverlayQueryMock([
        'game_state' => json_encode(['initiative_order' => $participants]),
      ]),
    );
    $service = new CharacterStateService(
      $database,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    );
    $overlay = new \ReflectionMethod($service, 'applyAuthoritativeRuntimeActorOverlay');
    return $overlay->invoke($service, [
      'resources' => ['hitPoints' => ['current' => 22, 'max' => 30, 'temporary' => 3]],
    ], 1, 'actor-1', 42);
  }

  private function buildRuntimeOverlayQueryMock(array $row): object {
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAssoc')->willReturn($row);
    $select = $this->createMock(\Drupal\Core\Database\Query\SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('orderBy')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    return $select;
  }

  /**
   * Verifies spellcasting can persist Mage Armor as a canonical condition.
   */
  public function testCastSpellPersistsHeightenedMageArmorCondition(): void {
    $database = $this->createMock(Connection::class);
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAssoc')->willReturn(FALSE);
    $identity_group = new class() {
      public function condition(...$args): self {
        return $this;
      }
      public function where(...$args): self {
        return $this;
      }
    };
    $select = $this->createMock(\Drupal\Core\Database\Query\SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('orConditionGroup')->willReturn($identity_group);
    $select->method('andConditionGroup')->willReturn($identity_group);
    $select->method('orderBy')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $database->method('select')->with('dc_campaign_characters', 'cc')->willReturn($select);
    $service = new class(
      $database,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    ) extends CharacterStateService {
      public array $savedState = [];

      public function getState(string $character_id, ?int $campaign_id = NULL, ?string $instance_id = NULL): array {
        return [
          'resources' => [
            'spellSlots' => [
              '8' => ['current' => 2, 'max' => 2],
            ],
          ],
          'conditions' => [],
        ];
      }

      protected function saveState(string $character_id, array $state, ?array $campaign_row = NULL): void {
        $this->savedState = $state;
      }
    };

    $result = $service->castSpell('4754', 'mage-armor', 8, FALSE, NULL, NULL);

    $this->assertSame(1, $result['remaining']);
    $this->assertSame('mage_armor', $service->savedState['conditions'][0]['condition_type'] ?? NULL);
    $this->assertSame('Mage Armor', $service->savedState['conditions'][0]['name'] ?? NULL);
    $this->assertSame(1, $service->savedState['conditions'][0]['value'] ?? NULL);
    $this->assertSame(8, $service->savedState['conditions'][0]['cast_rank'] ?? NULL);
    $this->assertSame(2, $service->savedState['conditions'][0]['armor_bonus'] ?? NULL);
    $this->assertSame(2, $service->savedState['conditions'][0]['saving_throw_bonus'] ?? NULL);
  }

  /**
   * Verifies canonical progression metadata is preserved in getState().
   */
  public function testGetStateIncludesProgressionSummary(): void {
    $database = $this->createMock(Connection::class);
    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')->willReturn(FALSE);
    $database->method('schema')->willReturn($schema);
    $database->expects($this->exactly(2))
      ->method('select')
      ->willReturnOnConsecutiveCalls(
        $this->buildLibrarySelectQueryMock((object) [
          'id' => 328,
          'uid' => 17,
          'campaign_id' => 0,
          'character_id' => 0,
          'name' => 'Merisiel',
          'created' => 1,
          'changed' => 2,
          'level' => 2,
          'ancestry' => 'elf',
          'class' => 'rogue',
          'type' => 'pc',
          'portrait' => NULL,
          'hp_current' => 18,
          'hp_max' => 18,
          'armor_class' => 18,
          'character_data' => json_encode([
            'basicInfo' => [
              'name' => 'Merisiel',
              'level' => 2,
              'experiencePoints' => 1250,
              'ancestry' => 'elf',
              'class' => 'rogue',
            ],
            'resources' => [
              'hitPoints' => ['current' => 18, 'max' => 18, 'temporary' => 0],
              'survival' => [
                'daysWithoutFood' => 2,
                'daysWithoutWater' => 1,
                'starvationDamagePhase' => TRUE,
                'thirstDamagePhase' => FALSE,
              ],
            ],
            'progression' => [
              'pendingAdvancementId' => 77,
              'history' => [
                ['advancementId' => 41, 'level' => 2],
              ],
            ],
          ]),
          'default_character_data' => '',
        ]),
        $this->buildCampaignLookupQueryMock(NULL)
      );

    $feat_effect_manager = $this->createMock(FeatEffectManager::class);
    $feat_effect_manager->expects($this->once())
      ->method('buildEffectState')
      ->willReturn([
        'spell_augments' => [],
        'training_grants' => ['skills' => [], 'lore' => [], 'weapons' => [], 'armor' => []],
        'derived_adjustments' => [
          'flags' => [],
          'computed_speed' => 25,
          'hp_max_bonus' => 0,
          'initiative_bonus' => 0,
          'perception_bonus' => 0,
        ],
      ]);

    $image_repository = $this->createMock(GeneratedImageRepository::class);
    $image_repository->expects($this->once())
      ->method('loadImagesForObject')
      ->willReturn([]);
    $image_repository->expects($this->never())
      ->method('resolveClientUrl');

    $impact_service = $this->createMock(ImpactContractService::class);
    $impact_service->expects($this->once())
      ->method('buildPersistentImpacts')
      ->willReturn([]);
    $impact_service->expects($this->exactly(2))
      ->method('normalizeImpactContracts')
      ->willReturn([]);

    $active_effect_store = $this->createMock(ActiveEffectStoreService::class);
    $active_effect_store->expects($this->once())
      ->method('hasStorage')
      ->willReturn(FALSE);
    $active_effect_store->expects($this->once())
      ->method('listActiveEffects')
      ->willReturn([]);
    $active_effect_store->expects($this->once())
      ->method('extractStoredImpacts')
      ->with([])
      ->willReturn([]);
    $active_effect_store->expects($this->never())
      ->method('buildImpactIdentity');

    $service = new CharacterStateService(
      $database,
      $this->createMock(AccountProxyInterface::class),
      $feat_effect_manager,
      $image_repository,
      $this->createMock(NumberGenerationService::class),
      $impact_service,
      $active_effect_store,
    );

    $state = $service->getState('328');

    $this->assertSame(77, $state['progression']['pendingAdvancementId']);
    $this->assertSame(41, $state['progression']['history'][0]['advancementId']);
    $this->assertSame(1250, $state['basicInfo']['experiencePoints']);
    $this->assertSame([
      'daysWithoutFood' => 2,
      'daysWithoutWater' => 1,
      'starvationDamagePhase' => TRUE,
      'thirstDamagePhase' => FALSE,
    ], $state['resources']['survival']);
    $this->assertArrayNotHasKey('days_without_food', $state);
    $this->assertArrayNotHasKey('days_without_water', $state);
    $this->assertArrayNotHasKey('starvation_damage_phase', $state);
    $this->assertArrayNotHasKey('thirst_damage_phase', $state);
  }

  /**
   * Verifies legacy survival mirror fields are ignored in canonical reads.
   */
  public function testGetStateIgnoresLegacySurvivalMirrorFields(): void {
    $database = $this->createMock(Connection::class);
    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')->willReturn(FALSE);
    $database->method('schema')->willReturn($schema);
    $database->expects($this->exactly(2))
      ->method('select')
      ->willReturnOnConsecutiveCalls(
        $this->buildLibrarySelectQueryMock((object) [
          'id' => 329,
          'uid' => 17,
          'campaign_id' => 0,
          'character_id' => 0,
          'name' => 'Valeros',
          'created' => 1,
          'changed' => 2,
          'level' => 2,
          'ancestry' => 'human',
          'class' => 'fighter',
          'type' => 'pc',
          'portrait' => NULL,
          'hp_current' => 18,
          'hp_max' => 18,
          'armor_class' => 18,
          'character_data' => json_encode([
            'basicInfo' => [
              'name' => 'Valeros',
              'level' => 2,
              'experiencePoints' => 1100,
              'ancestry' => 'human',
              'class' => 'fighter',
            ],
            'resources' => [
              'hitPoints' => ['current' => 18, 'max' => 18, 'temporary' => 0],
            ],
            'days_without_food' => 8,
            'days_without_water' => 6,
            'starvation_damage_phase' => TRUE,
            'thirst_damage_phase' => TRUE,
          ]),
          'default_character_data' => '',
        ]),
        $this->buildCampaignLookupQueryMock(NULL)
      );

    $feat_effect_manager = $this->createMock(FeatEffectManager::class);
    $feat_effect_manager->expects($this->once())
      ->method('buildEffectState')
      ->willReturn([
        'spell_augments' => [],
        'training_grants' => ['skills' => [], 'lore' => [], 'weapons' => [], 'armor' => []],
        'derived_adjustments' => [
          'flags' => [],
          'computed_speed' => 25,
          'hp_max_bonus' => 0,
          'initiative_bonus' => 0,
          'perception_bonus' => 0,
        ],
      ]);

    $image_repository = $this->createMock(GeneratedImageRepository::class);
    $image_repository->expects($this->once())
      ->method('loadImagesForObject')
      ->willReturn([]);
    $image_repository->expects($this->never())
      ->method('resolveClientUrl');

    $impact_service = $this->createMock(ImpactContractService::class);
    $impact_service->expects($this->once())
      ->method('buildPersistentImpacts')
      ->willReturn([]);
    $impact_service->expects($this->exactly(2))
      ->method('normalizeImpactContracts')
      ->willReturn([]);

    $active_effect_store = $this->createMock(ActiveEffectStoreService::class);
    $active_effect_store->expects($this->once())
      ->method('hasStorage')
      ->willReturn(FALSE);
    $active_effect_store->expects($this->once())
      ->method('listActiveEffects')
      ->willReturn([]);
    $active_effect_store->expects($this->once())
      ->method('extractStoredImpacts')
      ->with([])
      ->willReturn([]);
    $active_effect_store->expects($this->never())
      ->method('buildImpactIdentity');

    $service = new CharacterStateService(
      $database,
      $this->createMock(AccountProxyInterface::class),
      $feat_effect_manager,
      $image_repository,
      $this->createMock(NumberGenerationService::class),
      $impact_service,
      $active_effect_store,
    );

    $state = $service->getState('329');

    $this->assertSame([
      'daysWithoutFood' => 0,
      'daysWithoutWater' => 0,
      'starvationDamagePhase' => FALSE,
      'thirstDamagePhase' => FALSE,
    ], $state['resources']['survival']);
    $this->assertArrayNotHasKey('days_without_food', $state);
    $this->assertArrayNotHasKey('days_without_water', $state);
    $this->assertArrayNotHasKey('starvation_damage_phase', $state);
    $this->assertArrayNotHasKey('thirst_damage_phase', $state);
  }

  /**
   * Verifies feat effect runtime inputs are normalized to compact feat refs.
   */
  public function testBuildFeatEffectStateStripsEmbeddedFeatDefinitionPayloads(): void {
    $feat_effect_manager = $this->createMock(FeatEffectManager::class);
    $feat_effect_manager->expects($this->once())
      ->method('buildEffectState')
      ->with(
        $this->callback(function (array $payload): bool {
          $this->assertSame([
            [
              'id' => 'adapted-cantrip',
              'name' => 'Adapted Cantrip',
              'feat_params' => [
                'selected_tradition' => 'occult',
                'selected_cantrip' => 'daze',
              ],
            ],
            [
              'id' => 'toughness',
              'name' => 'Toughness',
              'status' => 'todo',
            ],
          ], $payload['feats'] ?? NULL);
          $this->assertSame([
            'adapted-cantrip' => [
              'selected_tradition' => 'occult',
              'selected_cantrip' => 'daze',
            ],
          ], $payload['feat_selections'] ?? NULL);
          return TRUE;
        }),
        $this->callback(function (array $context): bool {
          $this->assertSame(2, $context['level'] ?? NULL);
          $this->assertSame(30, $context['base_speed'] ?? NULL);
          $this->assertSame(18, $context['existing_hp_max'] ?? NULL);
          return TRUE;
        })
      )
      ->willReturn([
        'spell_augments' => [],
        'training_grants' => ['skills' => [], 'lore' => [], 'weapons' => [], 'armor' => []],
        'derived_adjustments' => [
          'flags' => [],
          'computed_speed' => 30,
          'hp_max_bonus' => 0,
          'initiative_bonus' => 0,
          'perception_bonus' => 0,
        ],
      ]);

    $service = new CharacterStateService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $feat_effect_manager,
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    );

    $method = new \ReflectionMethod($service, 'buildFeatEffectState');
    $method->setAccessible(TRUE);
    $method->invoke($service, [
      'basicInfo' => [
        'level' => 2,
        'ancestry' => 'elf',
        'heritage' => '',
        'class' => 'rogue',
      ],
      'movement' => ['speed' => ['base' => 30]],
      'resources' => [
        'hitPoints' => ['max' => 18],
        'featResources' => [],
      ],
      'features' => [
        'feats' => [
          [
            'id' => 'adapted-cantrip',
            'name' => 'Adapted Cantrip',
            'type' => 'ancestry',
            'level' => 1,
            'description' => 'Choose a cantrip from another magical tradition.',
            'traits' => ['elf'],
            'feat_params' => [
              'selected_tradition' => 'occult',
              'selected_cantrip' => 'daze',
            ],
          ],
          [
            'id' => 'toughness',
            'name' => 'Toughness',
            'status' => 'todo',
            'description' => 'Increase your maximum HP.',
          ],
        ],
        'featSelections' => [
          'adapted-cantrip' => [
            'selected_tradition' => 'occult',
            'selected_cantrip' => 'daze',
          ],
        ],
        'classFeatures' => [],
      ],
    ]);
  }

  /**
   * Verifies saveState persists canonical spell/feat mirrors for compatibility.
   */
  public function testSaveStatePersistsDerivedSpellAndFeatMirrors(): void {
    $captured_fields = [];

    $database = $this->createMock(Connection::class);
    $database->expects($this->once())
      ->method('startTransaction')
      ->willReturn(new \stdClass());
    $database->expects($this->once())
      ->method('select')
      ->willReturn($this->buildTargetRowSelectQueryMock(['campaign_id' => 0]));
    $database->expects($this->once())
      ->method('update')
      ->willReturn($this->buildWriteQueryMock($captured_fields));

    $feat_effect_manager = $this->createMock(FeatEffectManager::class);
    $feat_effect_manager->expects($this->once())
      ->method('buildEffectState')
      ->willReturn([
        'spell_augments' => [],
        'training_grants' => ['skills' => [], 'lore' => [], 'weapons' => [], 'armor' => []],
        'derived_adjustments' => [
          'flags' => [],
          'computed_speed' => 25,
          'hp_max_bonus' => 0,
          'initiative_bonus' => 0,
          'perception_bonus' => 0,
        ],
      ]);

    $impact_service = $this->createMock(ImpactContractService::class);
    $impact_service->expects($this->once())
      ->method('buildPersistentImpacts')
      ->willReturn([]);
    $impact_service->expects($this->exactly(2))
      ->method('normalizeImpactContracts')
      ->willReturn([]);

    $active_effect_store = $this->createMock(ActiveEffectStoreService::class);
    $active_effect_store->expects($this->once())
      ->method('hasStorage')
      ->willReturn(FALSE);
    $active_effect_store->expects($this->once())
      ->method('listActiveEffects')
      ->willReturn([]);
    $active_effect_store->expects($this->once())
      ->method('extractStoredImpacts')
      ->with([])
      ->willReturn([]);
    $active_effect_store->expects($this->once())
      ->method('syncCharacterImpacts')
      ->with('328', [], NULL, NULL);
    $active_effect_store->expects($this->never())
      ->method('buildImpactIdentity');

    $service = new CharacterStateService(
      $database,
      $this->createMock(AccountProxyInterface::class),
      $feat_effect_manager,
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $impact_service,
      $active_effect_store,
    );

    $save_state = new \ReflectionMethod($service, 'saveState');
    $save_state->setAccessible(TRUE);
    $save_state->invoke($service, '328', [
      'type' => 'pc',
      'basicInfo' => [
        'name' => 'Ezren',
        'level' => 3,
        'experiencePoints' => 3000,
        'ancestry' => 'human',
        'class' => 'wizard',
      ],
      'resources' => [
        'hitPoints' => ['current' => 18, 'max' => 18, 'temporary' => 0],
        'spellSlots' => [
          'first' => ['current' => 1, 'max' => 5],
        ],
      ],
      'defenses' => [
        'armorClass' => ['total' => 17],
      ],
      'features' => [
        'feats' => [
          [
            'id' => 'adapted-cantrip',
            'name' => 'Adapted Cantrip',
            'description' => 'Choose a cantrip from another magical tradition.',
            'slot_type' => 'ancestry_feat',
            'feat_params' => [
              'selected_tradition' => 'occult',
              'selected_cantrip' => 'daze',
            ],
          ],
        ],
        'featSelections' => [
          'adapted-cantrip' => [
            'selected_tradition' => 'occult',
            'selected_cantrip' => 'daze',
          ],
        ],
      ],
      'spells' => [
        'tradition' => 'arcane',
        'cantrips' => ['detect-magic', 'shield'],
        'first_level' => ['magic-missile', 'sleep'],
        'slots' => [
          'cantrips' => 5,
          'first' => 2,
        ],
        'spellbook_size' => 10,
      ],
      'metadata' => ['version' => 7],
    ], []);

    $stored_character = json_decode((string) $captured_fields['character_data'], TRUE);

    $this->assertArrayNotHasKey('cantrips', $stored_character);
    $this->assertArrayNotHasKey('spells_first', $stored_character);
    $this->assertSame([
      [
        'id' => 'adapted-cantrip',
        'name' => 'Adapted Cantrip',
        'slot_type' => 'ancestry_feat',
        'feat_params' => [
          'selected_tradition' => 'occult',
          'selected_cantrip' => 'daze',
        ],
      ],
    ], $stored_character['feats']);
    $this->assertSame([
      'adapted-cantrip' => [
        'selected_tradition' => 'occult',
        'selected_cantrip' => 'daze',
      ],
    ], $stored_character['feat_selections']);
    $this->assertSame(10, $stored_character['spells']['spellbook_size']);
  }

  /**
   * Verifies consumable text parsing extracts removable/cured condition names.
   *
   * @covers ::parseConditionNamesFromConsumableText
   */
  public function testParseConditionNamesFromConsumableTextExtractsConditionTargets(): void {
    $service = new CharacterStateService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    );

    $method = new \ReflectionMethod($service, 'parseConditionNamesFromConsumableText');
    $method->setAccessible(TRUE);

    $parsed = $method->invoke(
      $service,
      'This tonic removes the Frightened condition and cures Sickened after a minute.'
    );

    $this->assertSame(['frightened', 'sickened'], $parsed);
  }

  /**
   * Verifies condition extraction merges explicit fields and parsed text cues.
   *
   * @covers ::extractConsumableConditionNames
   */
  public function testExtractConsumableConditionNamesMergesExplicitAndTextSources(): void {
    $service = new CharacterStateService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    );

    $method = new \ReflectionMethod($service, 'extractConsumableConditionNames');
    $method->setAccessible(TRUE);

    $names = $method->invoke(
      $service,
      [
        'remove_condition' => 'Sickened',
        'description' => 'Also removes the Frightened condition.',
      ],
      TRUE
    );

    $this->assertSame(['sickened', 'frightened'], $names);
  }

  /**
   * Verifies NPC actors hydrate the unified CharacterState sheet contract.
   *
   * @covers ::getState
   */
  public function testGetStateHydratesFullSheetForNpcActor(): void {
    $database = $this->createMock(Connection::class);
    $current_user = $this->createMock(AccountProxyInterface::class);
    $feat_effect_manager = $this->createMock(FeatEffectManager::class);
    $image_repository = $this->createMock(GeneratedImageRepository::class);
    $number_generation = $this->createMock(NumberGenerationService::class);
    $impact_contract = $this->createMock(ImpactContractService::class);
    $active_effect_store = $this->createMock(ActiveEffectStoreService::class);

    $library_record = (object) [
      'id' => 9001,
      'uid' => 0,
      'name' => 'Mission Handler',
      'level' => 3,
      'ancestry' => 'Human',
      'class' => 'Rogue',
      'type' => 'npc',
      'instance_id' => 'tal-mission-handler',
      'hp_current' => 36,
      'hp_max' => 36,
      'armor_class' => 19,
      'created' => 1700000000,
      'changed' => 1700000100,
      'character_data' => json_encode([
        'actor_id' => 'tal-mission-handler',
        'actor_type' => 'npc',
        'name' => 'Mission Handler',
        'level' => 3,
        'ancestry' => 'Human',
        'class' => 'Rogue',
        'abilities' => [
          'strength' => 10,
          'dexterity' => 16,
          'constitution' => 12,
          'intelligence' => 14,
          'wisdom' => 14,
          'charisma' => 16,
        ],
        'saves' => ['fortitude' => 7, 'reflex' => 10, 'will' => 9],
        'perception' => 9,
        'attacks' => [['name' => 'Shortsword', 'bonus' => 10, 'damage' => '1d6+3 piercing']],
        'psychology' => ['desire' => 'Secure the contract'],
        'storyline_binding' => ['scene_id' => 'scene-briefing'],
      ]),
      'default_character_data' => '{}',
    ];

    $database->expects($this->exactly(2))
      ->method('select')
      ->willReturnOnConsecutiveCalls(
        $this->buildLibrarySelectQueryMock($library_record),
        $this->buildCampaignLookupQueryMock(NULL),
      );

    $service = new CharacterStateService(
      $database,
      $current_user,
      $feat_effect_manager,
      $image_repository,
      $number_generation,
      $impact_contract,
      $active_effect_store,
    );

    $state = $service->getState('9001');

    $this->assertSame('npc', $state['type']);
    $this->assertSame('Mission Handler', $state['basicInfo']['name']);
    $this->assertSame(3, $state['basicInfo']['level']);
    $this->assertSame(16, $state['abilities']['dexterity']);
    $this->assertSame(36, $state['resources']['hitPoints']['max']);
    $this->assertSame(13, $state['defenses']['armorClass']['total'] ?? $state['defenses']['armorClass']);
    $this->assertSame(10, $state['saves']['reflex']);
    $this->assertSame(9, $state['perception']);
    $this->assertSame('Shortsword', $state['attacks'][0]['name']);
    $this->assertSame('Secure the contract', $state['psychology']['desire']);
    $this->assertSame('scene-briefing', $state['storylineBinding']['scene_id']);
    $this->assertIsArray($state['npcDefinition']);
  }

  /**
   * Build the initial library-row select query mock.
   */
  private function buildLibrarySelectQueryMock(?object $record): object {
    $statement = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fetchObject'])
      ->getMock();
    $statement->method('fetchObject')->willReturn($record);

    $select = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fields', 'condition', 'execute'])
      ->getMock();
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);

    return $select;
  }

  /**
   * Build the campaign-row lookup query mock.
   */
  private function buildCampaignLookupQueryMock(?array $record): object {
    $statement = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fetchAssoc'])
      ->getMock();
    $statement->method('fetchAssoc')->willReturn($record);

    $condition_group = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['condition', 'where'])
      ->getMock();
    $condition_group->method('condition')->willReturnSelf();
    $condition_group->method('where')->willReturnSelf();

    $select = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fields', 'condition', 'leftJoin', 'orConditionGroup', 'andConditionGroup', 'addExpression', 'orderBy', 'range', 'execute'])
      ->getMock();
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('orConditionGroup')->willReturn($condition_group);
    $select->method('andConditionGroup')->willReturn($condition_group);
    $select->method('orderBy')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('execute')->willReturn($statement);

    return $select;
  }

  /**
   * Build a query mock for the final target-row lookup inside saveState().
   */
  private function buildTargetRowSelectQueryMock(?array $record): object {
    $statement = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fetchAssoc'])
      ->getMock();
    $statement->method('fetchAssoc')->willReturn($record);

    $select = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fields', 'condition', 'execute'])
      ->getMock();
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);

    return $select;
  }

  /**
   * Build a query mock that captures update fields.
   */
  private function buildWriteQueryMock(array &$captured_fields): object {
    $query = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fields', 'condition', 'execute'])
      ->getMock();
    $query->method('fields')->willReturnCallback(function (array $fields) use (&$captured_fields, $query) {
      $captured_fields = $fields;
      return $query;
    });
    $query->method('condition')->willReturnSelf();
    $query->method('execute')->willReturn(1);

    return $query;
  }

}
