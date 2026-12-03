<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\ContentRegistry;
use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests storyline normalization and deterministic progression logic.
 *
 * @group dungeoncrawler_content
 * @group storyline
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\StorylineManagerService
 */
class StorylineManagerServiceTest extends UnitTestCase {

  /**
   * Tests that usage ignores superseded versions and keeps distinct identities.
   */
  public function testPlaceUsageShowsOnlyCurrentVersionsPerStoryline(): void {
    $row = static function (string $draft_id, string $storyline_id, string $status, string $place, string $room): array {
      return [
        'draft_id' => $draft_id,
        'status' => $status,
        'revision' => 1,
        'published_template_id' => $status === 'published' ? $storyline_id : NULL,
        'draft_payload' => json_encode([
          'storyline_id' => $storyline_id,
          'title' => 'Same title',
          'objects' => [
            'dungeons' => ['generation_specs' => [['dungeon_id' => $place]]],
            'rooms' => ['generation_specs' => [['dungeon_id' => $place, 'room_id' => $room]]],
          ],
        ], JSON_THROW_ON_ERROR),
      ];
    };
    $rows = [
      $row('editing-current', 'ONE', 'editing', 'new-place', 'new-room'),
      $row('editing-old', 'one', 'editing', 'old-place', 'old-room'),
      $row('published-old', 'one', 'published', 'old-place', 'old-room'),
      $row('published-current', 'one', 'published', 'current-place', 'current-room'),
      $row('another-story', 'two', 'editing', 'current-place', 'current-room'),
    ];
    $service = $this->buildPlaceUsageService($rows, [
      'one' => ['template_data' => ['metadata' => ['authorship' => ['draft_id' => 'published-current']]]],
    ]);

    $index = $service->placeUsageIndex();
    $this->assertArrayNotHasKey('old-place', $index['dungeons']);
    $this->assertArrayNotHasKey('old-room', $index['rooms']);
    $this->assertSame(['editing-current'], array_column($index['dungeons']['new-place'], 'draft_id'));
    $this->assertSame(['published-current', 'another-story'], array_column($index['dungeons']['current-place'], 'draft_id'));
    $this->assertSame(['published-current', 'another-story'], array_column($index['rooms']['current-room'], 'draft_id'));
  }

  public function testStoryBriefsPreferLatestDraftOtherwiseCurrentPublication(): void {
    $row = static fn(string $id, string $status): array => [
      'draft_id' => $id,
      'status' => $status,
      'revision' => 1,
      'published_template_id' => $status === 'published' ? 'story' : NULL,
      'draft_payload' => json_encode([
        'storyline_id' => 'story', 'title' => 'Story',
        'objects' => [
          'dungeons' => ['generation_specs' => [['dungeon_id' => 'city']]],
          'rooms' => ['generation_specs' => [['dungeon_id' => 'city', 'room_id' => $id]]],
        ],
      ], JSON_THROW_ON_ERROR),
    ];
    $service = $this->buildPlaceUsageService([
      $row('editing-current', 'editing'),
      $row('editing-old', 'editing'),
      $row('published-old', 'published'),
      $row('published-current', 'published'),
    ], ['story' => ['template_data' => ['metadata' => ['authorship' => ['draft_id' => 'published-current']]]]]);
    $briefs = $service->readStoryBriefs('dungeon', 'city')['storylines'];
    $this->assertSame(['editing-current'], array_column($briefs, 'draft_id'));
    $this->assertSame(['editing-current'], array_map(
      static fn(array $brief): string => $brief['rooms'][0]['room_id'],
      $briefs,
    ));
    $published_only = $this->buildPlaceUsageService([
      $row('published-old', 'published'),
      $row('published-current', 'published'),
    ], ['story' => ['template_data' => ['metadata' => ['authorship' => ['draft_id' => 'published-current']]]]]);
    $this->assertSame(['published-current'], array_column($published_only->readStoryBriefs('dungeon', 'city')['storylines'], 'draft_id'));

    $draft_elsewhere = $row('editing-current', 'editing');
    $payload = json_decode($draft_elsewhere['draft_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    $payload['objects']['dungeons']['generation_specs'][0]['dungeon_id'] = 'elsewhere';
    $payload['objects']['rooms']['generation_specs'][0]['dungeon_id'] = 'elsewhere';
    $draft_elsewhere['draft_payload'] = json_encode($payload, JSON_THROW_ON_ERROR);
    $removed = $this->buildPlaceUsageService([
      $draft_elsewhere,
      $row('published-current', 'published'),
    ], ['story' => ['template_data' => ['metadata' => ['authorship' => ['draft_id' => 'published-current']]]]]);
    $this->assertSame([], $removed->readStoryBriefs('dungeon', 'city')['storylines']);
  }

  /**
   * Tests that a missing canonical publication pointer is reported.
   */
  public function testPlaceUsageRejectsMissingCurrentPublication(): void {
    $rows = [
      [
        'draft_id' => 'published-old',
        'status' => 'published',
        'published_template_id' => 'one',
        'draft_payload' => json_encode(['storyline_id' => 'one'], JSON_THROW_ON_ERROR),
      ],
    ];
    $service = $this->buildPlaceUsageService($rows, ['one' => ['template_data' => []]]);
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('storyline_place_usage_current_publication_missing:one');
    $service->placeUsageIndex();
  }

  /**
   * Builds a storyline authority with a controlled usage query.
   */
  private function buildPlaceUsageService(array $rows, array $templates): StorylineAuthoringDraftService {
    $result = new class($rows) {

      /**
       * Creates a query result containing the given rows.
       */
      public function __construct(private array $rows) {}

      /**
       * Returns the query rows.
       */
      public function fetchAll($mode): array {
        return $this->rows;
      }

    };
    $query = $this->createMock(SelectInterface::class);
    $query->method('fields')->willReturnSelf();
    $query->expects($this->once())->method('condition')->with('status', ['editing', 'published'], 'IN')->willReturnSelf();
    $query->method('orderBy')->willReturnSelf();
    $query->method('execute')->willReturn($result);
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn($query);
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('getTemplate')->willReturnCallback(static fn(string $id): ?array => $templates[$id] ?? NULL);

    return new StorylineAuthoringDraftService(
      $database,
      $manager,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
    );
  }

  /**
   * @covers ::normalizeTemplateDefinition
   */
  public function testNormalizeTemplateDefinitionBuildsChapterSceneQuestMap(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $method->setAccessible(TRUE);

    $normalized = $method->invoke($service, [
      'name' => 'Little Trouble in Big Absalom',
      'chapters' => [
        [
          'name' => 'The Tomb',
          'scenes' => [
            [
              'name' => 'Vault Entry',
              'quest_ids' => ['kobold-scout'],
            ],
          ],
        ],
        [
          'name' => "Grandma's House",
          'quest_ids' => ['find-trimmer'],
        ],
      ],
    ]);

    $this->assertSame('little-trouble-in-big-absalom', $normalized['template_id']);
    $this->assertSame('the-tomb', $normalized['chapters'][0]['chapter_id']);
    $this->assertSame('vault-entry', $normalized['chapters'][0]['scenes'][0]['scene_id']);
    $this->assertSame('the-tomb', $normalized['linked_quests']['kobold-scout']['chapter_id']);
    $this->assertSame('vault-entry', $normalized['linked_quests']['kobold-scout']['scene_id']);
    $this->assertSame('grandma-s-house', $normalized['linked_quests']['find-trimmer']['chapter_id']);
    $this->assertSame('questline', $normalized['storyline_type']);
    $this->assertSame('kobold-scout', $normalized['questline']['primary_quest_id']);
    $this->assertSame(['kobold-scout', 'find-trimmer'], $normalized['questline']['ordered_quest_ids']);
    $this->assertSame(['find-trimmer'], $normalized['questline']['quest_nodes'][0]['unlocks_to']);
    $this->assertSame(['kobold-scout'], $normalized['questline']['quest_nodes'][1]['unlocks_after']);
    $this->assertTrue(
      in_array('quest', array_column($normalized['asset_references'], 'asset_type'), TRUE)
    );
  }

  /**
   * @covers ::normalizeTemplateDefinition
   */
  public function testNormalizeTemplateDefinitionCollectsTopLevelAndSceneAssetReferences(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $method->setAccessible(TRUE);

    $normalized = $method->invoke($service, [
      'name' => 'Asset Heavy Story',
      'asset_references' => [
        [
          'asset_type' => 'character',
          'asset_id' => 'hero-1',
          'asset_role' => 'protagonist',
        ],
      ],
      'chapters' => [
        [
          'name' => 'Chapter One',
          'scenes' => [
            [
              'name' => 'Scene One',
              'quest_ids' => ['quest-a'],
              'asset_references' => [
                [
                  'asset_type' => 'room',
                  'asset_id' => 'room-1',
                  'asset_role' => 'set-piece',
                ],
              ],
            ],
          ],
        ],
      ],
    ]);

    $this->assertContains([
      'asset_type' => 'character',
      'asset_id' => 'hero-1',
      'asset_role' => 'protagonist',
      'chapter_id' => '',
      'scene_id' => '',
      'source_scope' => 'storyline',
      'notes' => '',
      'link_data' => [],
    ], $normalized['asset_references']);

    $this->assertContains([
      'asset_type' => 'room',
      'asset_id' => 'room-1',
      'asset_role' => 'set-piece',
      'chapter_id' => 'chapter-one',
      'scene_id' => 'scene-one',
      'source_scope' => 'scene',
      'notes' => '',
      'link_data' => [],
    ], $normalized['asset_references']);
  }

  /**
   * @covers ::normalizeTemplateDefinition
   */
  public function testNormalizeTemplateDefinitionNormalizesContactsAndSeedsBrokerFallback(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $method->setAccessible(TRUE);

    $normalized = $method->invoke($service, [
      'name' => 'Contact Story',
      'asset_references' => [
        [
          'asset_type' => 'npc',
          'asset_id' => 'quest-contact',
          'asset_role' => 'quest-giver',
        ],
      ],
      'contacts' => [
        [
          'contact_id' => 'quest-giver-contact',
          'entity_type' => 'npc_template',
          'entity_id' => 'quest-contact',
          'role' => 'quest_giver',
          'display_name' => 'Quest Contact',
          'attitude' => 'friendly',
        ],
      ],
      'chapters' => [],
    ]);

    $this->assertCount(2, $normalized['contacts']);
    $this->assertSame('npc_template', $normalized['contacts'][0]['entity_type']);
    $this->assertSame('quest_giver', $normalized['contacts'][0]['role']);
    $this->assertSame('campaign_npc', $normalized['contacts'][1]['entity_type']);
    $this->assertSame('npc_tavern_keeper', $normalized['contacts'][1]['entity_id']);
    $this->assertSame('knows', $normalized['contacts'][1]['introduces_to'][0]['relationship_type']);
  }

  /**
   * @covers ::normalizeTemplateDefinition
   */
  public function testNormalizeTemplateDefinitionBackfillsCanonicalMetadataContract(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $method->setAccessible(TRUE);

    $normalized = $method->invoke($service, [
      'name' => 'Bootstrap Lead Story',
      'source' => 'npc-storyline-bootstrap',
      'contacts' => [
        [
          'contact_id' => 'eldric-contact',
          'entity_type' => 'campaign_npc',
          'entity_id' => 'npc_tavern_keeper',
          'role' => 'quest_giver',
          'display_name' => 'Eldric',
          'attitude' => 'friendly',
        ],
      ],
      'chapters' => [
        [
          'name' => 'Threshold of Lore',
          'scenes' => [
            [
              'name' => 'Old Library Stairs',
              'quest_ids' => ['threshold-lore-quest'],
            ],
          ],
        ],
      ],
    ]);

    $this->assertSame('Bootstrap Lead Story', $normalized['metadata']['goal']);
    $this->assertSame('bootstrap', $normalized['metadata']['generated_outline']['generation_phase']);
    $this->assertSame('Bootstrap Lead Story', $normalized['metadata']['generated_outline']['goal']);
    $this->assertSame('threshold-of-lore', $normalized['metadata']['generated_outline']['entry_dungeon']['dungeon_id']);
    $this->assertSame('old-library-stairs', $normalized['metadata']['generated_outline']['entry_dungeon']['entrance_room_id']);
    $this->assertSame('npc_tavern_keeper', $normalized['metadata']['generated_outline']['bootstrap_handoff']['speaker_npc_id']);
    $this->assertSame('Eldric', $normalized['metadata']['generated_outline']['bootstrap_handoff']['speaker_name']);
    $this->assertSame('threshold-of-lore-bootstrap-handoff', $normalized['metadata']['generated_outline']['progression_connectors'][0]['connector_id']);
    $this->assertSame('npc_direction', $normalized['metadata']['generated_outline']['progression_connectors'][0]['mechanism']);
    $this->assertSame('tavern_entrance', $normalized['metadata']['generated_outline']['progression_connectors'][0]['from_location_id']);
    $this->assertSame('old-library-stairs', $normalized['metadata']['generated_outline']['progression_connectors'][0]['target_room_id']);
    $this->assertSame('threshold-of-lore', $normalized['contacts'][0]['relationship_state']['chapter_id']);
    $this->assertSame('old-library-stairs', $normalized['contacts'][0]['relationship_state']['scene_id']);
    $this->assertTrue(
      in_array('npc_tavern_keeper', array_map(static fn(array $reference): string => (string) ($reference['asset_id'] ?? ''), array_filter($normalized['asset_references'], static fn(array $reference): bool => (string) ($reference['asset_role'] ?? '') === 'quest-giver')), TRUE)
    );
  }

  /**
   * @covers ::validateNormalizedStorylineDefinition
   */
  public function testValidateNormalizedStorylineDefinitionRejectsUnknownRoomNpcReferences(): void {
    $service = $this->buildService();
    $normalize = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $normalize->setAccessible(TRUE);

    $normalized = $normalize->invoke($service, [
      'name' => 'Broken NPC Story',
      'source' => 'storyline-generator',
      'tags' => ['generated'],
      'metadata' => [
        'goal' => 'Stop the sentinel.',
        'generated_outline' => [
          'generation_phase' => 'expanded',
          'goal' => 'Stop the sentinel.',
          'big_boss' => [
            'boss_id' => 'known-boss',
            'name' => 'Known Boss',
            'style' => 'ruin',
            'dungeon_id' => 'broken-vault',
          ],
          'dungeons' => [[
            'dungeon_id' => 'broken-vault',
            'name' => 'Broken Vault',
            'boss_id' => 'known-boss',
            'style' => 'ruin',
            'entrance_room_id' => 'broken-vault-room-1',
            'boss_room_id' => 'broken-vault-room-1',
            'room_count' => 1,
            'rooms' => [[
              'room_id' => 'broken-vault-room-1',
              'name' => 'Broken Entrance',
              'room_role' => 'entrance',
              'style' => 'ruin',
              'summary' => 'A broken room.',
              'npc_ids' => ['missing-npc'],
              'item_ids' => [],
              'encounter_connector' => ['threat_level' => 'low'],
              'treasure_connector' => ['loot_table_id' => 'core_starter_adventure'],
            ]],
          ]],
        ],
      ],
      'contacts' => [[
        'contact_id' => 'quest-giver-contact',
        'entity_type' => 'npc_template',
        'entity_id' => 'known-contact',
        'role' => 'quest_giver',
        'display_name' => 'Known Contact',
        'attitude' => 'friendly',
      ]],
      'chapters' => [[
        'name' => 'Broken Vault',
        'scenes' => [[
          'name' => 'Broken Entrance',
          'quest_ids' => ['broken-quest'],
        ]],
      ]],
    ]);

    $validation = $service->validateNormalizedStorylineDefinition($normalized);
    $this->assertFalse($validation['valid']);
    $this->assertStringContainsString("unknown NPC 'missing-npc'", implode('; ', $validation['errors'] ?? []));
  }

  /**
   * @covers ::validateRuntimeStorylineContract
   */
  public function testValidateRuntimeStorylineContractRejectsUnknownRoomNpcReferences(): void {
    $service = $this->buildService();
    $normalize = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $normalize->setAccessible(TRUE);

    $normalized = $normalize->invoke($service, [
      'name' => 'Broken Runtime Story',
      'source' => 'storyline-generator',
      'metadata' => [
        'goal' => 'Stop the sentinel.',
        'generated_outline' => [
          'generation_phase' => 'expanded',
          'goal' => 'Stop the sentinel.',
          'big_boss' => [
            'boss_id' => 'known-boss',
            'name' => 'Known Boss',
            'style' => 'ruin',
            'dungeon_id' => 'broken-vault',
          ],
          'dungeons' => [[
            'dungeon_id' => 'broken-vault',
            'name' => 'Broken Vault',
            'boss_id' => 'known-boss',
            'style' => 'ruin',
            'entrance_room_id' => 'broken-vault-room-1',
            'boss_room_id' => 'broken-vault-room-1',
            'room_count' => 1,
            'rooms' => [[
              'room_id' => 'broken-vault-room-1',
              'name' => 'Broken Entrance',
              'room_role' => 'entrance',
              'style' => 'ruin',
              'summary' => 'A broken room.',
              'npc_ids' => ['missing-npc'],
              'item_ids' => [],
              'encounter_connector' => ['threat_level' => 'low'],
              'treasure_connector' => ['loot_table_id' => 'core_starter_adventure'],
            ]],
          ]],
        ],
      ],
      'contacts' => [[
        'contact_id' => 'quest-giver-contact',
        'entity_type' => 'npc_template',
        'entity_id' => 'known-contact',
        'role' => 'quest_giver',
        'display_name' => 'Known Contact',
        'attitude' => 'friendly',
      ]],
      'chapters' => [[
        'name' => 'Broken Vault',
        'scenes' => [[
          'name' => 'Broken Entrance',
          'quest_ids' => ['broken-quest'],
        ]],
      ]],
    ]);

    $runtime = [
      'schema_version' => StorylineManagerService::STORYLINE_RUNTIME_SCHEMA_VERSION,
      'storyline_type' => 'questline',
      'metadata' => $normalized['metadata'],
      'chapters' => $normalized['chapters'],
      'linked_quests' => $normalized['linked_quests'],
      'questline' => $normalized['questline'],
      'asset_references' => $normalized['asset_references'],
      'contacts' => $normalized['contacts'],
      'unlocked_chapter_ids' => ['broken-vault'],
      'unlocked_scene_ids' => ['broken-entrance'],
      'current_chapter_id' => 'broken-vault',
      'current_scene_id' => 'broken-entrance',
      'status' => 'active',
      'variables' => [],
    ];

    $validation = $service->validateRuntimeStorylineContract($runtime);
    $this->assertFalse($validation['valid']);
    $this->assertStringContainsString("unknown NPC 'missing-npc'", implode('; ', $validation['errors'] ?? []));
  }

  /**
   * @covers ::normalizeRuntimeStorylineData
   */
  public function testNormalizeRuntimeStorylineDataRepairsLegacyBootstrapOutlineReferences(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'normalizeRuntimeStorylineData');
    $method->setAccessible(TRUE);

    $normalized = $method->invoke($service, [
      'schema_version' => StorylineManagerService::STORYLINE_RUNTIME_SCHEMA_VERSION,
      'storyline_type' => 'questline',
      'storyline_id' => 'torment-and-legacy',
      'template_id' => 'torment-and-legacy',
      'name' => 'Torment and Legacy',
      'metadata' => [
        'generated_outline' => [
          'generation_phase' => 'bootstrap',
          'entry_point' => [
            'primary_location_id' => 'tal-briefing-room',
          ],
          'entry_dungeon' => [
            'name' => 'Onboarding',
            'dungeon_id' => 'onboarding',
            'entrance_room_id' => 'briefing',
          ],
          'progression_connectors' => [[
            'connector_id' => 'onboarding-bootstrap-handoff',
            'source_type' => 'npc',
            'source_id' => 'tal-mission-handler',
            'target_dungeon_id' => 'onboarding',
            'target_room_id' => 'briefing',
          ]],
        ],
      ],
      'chapters' => [[
        'chapter_id' => 'torment-and-legacy-entry-dungeon',
        'name' => 'Onboarding',
        'scenes' => [[
          'scene_id' => 'torment-and-legacy-entry-dungeon-entrance',
          'name' => 'Adventure Briefing',
          'quest_ids' => ['torment-and-legacy-entry-dungeon-entrance-quest'],
        ]],
      ]],
      'linked_quests' => [],
      'questline' => [
        'primary_quest_id' => 'torment-and-legacy-entry-dungeon-entrance-quest',
        'ordered_quest_ids' => ['torment-and-legacy-entry-dungeon-entrance-quest'],
        'quest_nodes' => [],
      ],
      'asset_references' => [],
      'contacts' => [],
      'unlocked_chapter_ids' => ['torment-and-legacy-entry-dungeon'],
      'unlocked_scene_ids' => ['torment-and-legacy-entry-dungeon-entrance'],
      'current_chapter_id' => 'torment-and-legacy-entry-dungeon',
      'current_scene_id' => 'torment-and-legacy-entry-dungeon-entrance',
      'status' => 'available',
      'variables' => [],
    ]);

    $this->assertArrayNotHasKey('storyline_id', $normalized);
    $this->assertArrayNotHasKey('template_id', $normalized);
    $this->assertArrayNotHasKey('name', $normalized);
    $this->assertSame('torment-and-legacy', $normalized['metadata']['template_id']);
    $this->assertSame('Torment and Legacy', $normalized['metadata']['name']);
    $this->assertSame('torment-and-legacy-entry-dungeon', $normalized['metadata']['generated_outline']['entry_dungeon']['dungeon_id']);
    $this->assertSame('tal-briefing-room', $normalized['metadata']['generated_outline']['entry_dungeon']['entrance_room_id']);
    $this->assertSame('torment-and-legacy-entry-dungeon', $normalized['metadata']['generated_outline']['progression_connectors'][0]['target_dungeon_id']);
    $this->assertSame('tal-briefing-room', $normalized['metadata']['generated_outline']['progression_connectors'][0]['target_room_id']);
  }

  /**
   * @covers ::synchronizeStorylineDataWithQuestStates
   */
  public function testSynchronizeStorylineDataAdvancesToNextSceneWhenCurrentSceneQuestsComplete(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'synchronizeStorylineDataWithQuestStates');
    $method->setAccessible(TRUE);

    $storyline_data = [
      'metadata' => [
        'generated_outline' => [
          'entry_point' => [
            'primary_quest_giver_id' => 'test-questgiver',
            'primary_quest_giver_name' => 'Test Questgiver',
            'primary_dungeon_id' => 'tpl_dungeon_tavern_basement',
            'primary_chapter_id' => 'chapter-1',
            'primary_scene_id' => 'scene-1',
            'primary_location_id' => 'tpl_room_tavern_entrance',
            'introduction_path' => 'direct',
            'detail_summary' => 'A test storyline.',
          ],
        ],
      ],
      'contacts' => [[
        'entity_id' => 'test-questgiver',
        'entity_type' => 'campaign_npc',
        'role' => 'quest_giver',
        'relationship_state' => ['chapter_id' => 'chapter-1', 'scene_id' => 'scene-1'],
      ]],
      'asset_references' => [[
        'asset_type' => 'room',
        'asset_id' => 'tpl_room_tavern_entrance',
        'asset_role' => 'entrance',
        'chapter_id' => 'chapter-1',
        'scene_id' => 'scene-1',
      ]],
      'chapters' => [
        [
          'chapter_id' => 'chapter-1',
          'name' => 'Chapter One',
          'quest_ids' => [],
          'scenes' => [
            [
              'scene_id' => 'scene-1',
              'name' => 'Scene One',
              'quest_ids' => ['quest-a'],
            ],
            [
              'scene_id' => 'scene-2',
              'name' => 'Scene Two',
              'quest_ids' => ['quest-b'],
            ],
          ],
        ],
      ],
      'linked_quests' => [
        'quest-a' => ['quest_id' => 'quest-a', 'chapter_id' => 'chapter-1', 'scene_id' => 'scene-1', 'status' => 'active'],
        'quest-b' => ['quest_id' => 'quest-b', 'chapter_id' => 'chapter-1', 'scene_id' => 'scene-2', 'status' => 'available'],
      ],
      'unlocked_chapter_ids' => ['chapter-1'],
      'unlocked_scene_ids' => ['scene-1'],
      'status' => 'active',
      'variables' => [],
    ];

    $result = $method->invoke($service, $storyline_data, 'chapter-1', 'scene-1', [
      'quest-a' => 'completed',
      'quest-b' => 'available',
    ]);

    $this->assertSame('chapter-1', $result['current_chapter_id']);
    $this->assertSame('scene-2', $result['current_scene_id']);
    $this->assertSame('active', $result['status']);
    $this->assertContains('scene-2', $result['storyline_data']['unlocked_scene_ids']);
    $this->assertSame('completed', $result['storyline_data']['linked_quests']['quest-a']['status']);
  }

  /**
   * @covers ::synchronizeStorylineDataWithQuestStates
   */
  public function testSynchronizeStorylineDataCompletesStorylineAtEndOfFinalScene(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'synchronizeStorylineDataWithQuestStates');
    $method->setAccessible(TRUE);

    $storyline_data = [
      'metadata' => [
        'generated_outline' => [
          'entry_point' => [
            'primary_quest_giver_id' => 'test-questgiver',
            'primary_quest_giver_name' => 'Test Questgiver',
            'primary_dungeon_id' => 'tpl_dungeon_tavern_basement',
            'primary_chapter_id' => 'chapter-1',
            'primary_scene_id' => 'scene-1',
            'primary_location_id' => 'tpl_room_tavern_entrance',
            'introduction_path' => 'direct',
            'detail_summary' => 'A test storyline.',
          ],
        ],
      ],
      'contacts' => [[
        'entity_id' => 'test-questgiver',
        'entity_type' => 'campaign_npc',
        'role' => 'quest_giver',
        'relationship_state' => ['chapter_id' => 'chapter-1', 'scene_id' => 'scene-1'],
      ]],
      'asset_references' => [[
        'asset_type' => 'room',
        'asset_id' => 'tpl_room_tavern_entrance',
        'asset_role' => 'entrance',
        'chapter_id' => 'chapter-1',
        'scene_id' => 'scene-1',
      ]],
      'chapters' => [
        [
          'chapter_id' => 'chapter-1',
          'name' => 'Chapter One',
          'quest_ids' => [],
          'scenes' => [
            [
              'scene_id' => 'scene-1',
              'name' => 'Scene One',
              'quest_ids' => ['quest-a'],
            ],
          ],
        ],
      ],
      'linked_quests' => [
        'quest-a' => ['quest_id' => 'quest-a', 'chapter_id' => 'chapter-1', 'scene_id' => 'scene-1', 'status' => 'active'],
      ],
      'unlocked_chapter_ids' => ['chapter-1'],
      'unlocked_scene_ids' => ['scene-1'],
      'status' => 'active',
      'variables' => [],
    ];

    $result = $method->invoke($service, $storyline_data, 'chapter-1', 'scene-1', [
      'quest-a' => 'completed',
    ]);

    $this->assertSame('completed', $result['status']);
    $this->assertCount(1, $result['events']);
    $this->assertSame('storyline_completed', $result['events'][0]['event_type']);
  }

  /**
   * @covers ::buildStorylineQuestGenerationContext
   */
  public function testBuildStorylineQuestGenerationContextPrefersQuestLinkSceneAndCarriesStorylineTemplate(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'buildStorylineQuestGenerationContext');
    $method->setAccessible(TRUE);

    $context = $method->invoke(
      $service,
      [
        'metadata' => ['template_id' => 'ltba-storyline'],
        'current_scene_id' => 'storyline-scene',
        'current_chapter_id' => 'storyline-chapter',
      ],
      [
        'current_scene_id' => 'row-scene',
        'current_chapter_id' => 'row-chapter',
      ],
      [
        'scene_id' => 'quest-scene',
        'chapter_id' => 'quest-chapter',
      ],
      [
        'location_id' => 'triggering-location',
      ]
    );

    $this->assertSame('quest-scene', $context['location']);
    $this->assertSame('offered', $context['initial_status']);
    $this->assertSame('ltba-storyline', $context['storyline_template_id']);
    $this->assertSame('quest-chapter', $context['storyline_chapter_id']);
    $this->assertSame('quest-scene', $context['storyline_scene_id']);
  }

  /**
   * @covers ::mergeStorylineQuestStatus
   */
  public function testMergeStorylineQuestStatusPrefersMostAdvancedStatus(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'mergeStorylineQuestStatus');
    $method->setAccessible(TRUE);

    $this->assertSame('completed', $method->invoke($service, 'offered', 'completed'));
    $this->assertSame('active', $method->invoke($service, 'active', 'lead'));
    $this->assertSame('available', $method->invoke($service, NULL, 'available'));
  }

  /**
   * @covers ::validateObjectiveControlChainStage
   */
  public function testValidateObjectiveControlChainStageRuntimeSkipsTemplateFallbackWhenRuntimeQuestMissing(): void {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');
    $service = new class(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $this->buildStateValidationServiceMock(),
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    ) extends StorylineManagerService {
      protected function loadRuntimeQuestObjectivePayload(string $quest_id): ?array {
        return NULL;
      }

      protected function loadQuestTemplateObjectivePhases(string $template_id): ?array {
        throw new \RuntimeException('template fallback should not run for runtime payload validation');
      }
    };

    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateObjectiveControlChainStage');
    $method->setAccessible(TRUE);
    $errors = $method->invoke($service, [
      'metadata' => [],
      'chapters' => [],
      'linked_quests' => [],
      'questline' => [
        'primary_quest_id' => 'collect_spellbooks',
        'ordered_quest_ids' => ['collect_spellbooks'],
        'quest_nodes' => [['quest_id' => 'collect_spellbooks']],
      ],
      'asset_references' => [],
      'contacts' => [],
      'unlocked_chapter_ids' => [],
      'unlocked_scene_ids' => [],
      'current_chapter_id' => '',
      'current_scene_id' => '',
      'status' => 'available',
      'variables' => [],
    ], 'runtime');

    $this->assertSame([], $errors);
  }

  /**
   * Other builder metadata must not replace canonical quest objectives.
   *
   * @covers ::validateObjectiveControlChainStage
   */
  public function testCanonicalObjectivesAreUsedWhenBuilderHasNoObjectiveRows(): void {
    $uuid = $this->createMock(UuidInterface::class);
    $service = new class(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $this->buildStateValidationServiceMock(),
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    ) extends StorylineManagerService {
      protected function loadQuestTemplateObjectivePhases(string $template_id): ?array {
        return NULL;
      }
    };
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateObjectiveControlChainStage');
    $definition = [
      'metadata' => ['storyline_builder' => ['identity' => []]],
      'questline' => ['quest_nodes' => [['quest_id' => 'task-a']]],
    ];
    $findings = [];
    $arguments = [$definition, 'definition', &$findings];
    $this->assertContains("Quest 'task-a' is missing canonical quest template objectives for objective control-chain validation.", $method->invokeArgs($service, $arguments));

    $definition['metadata']['storyline_builder']['objective_completion_criteria'] = [];
    $arguments = [$definition, 'definition', &$findings];
    $this->assertContains("Task 'task-a' has no objective. Every task needs at least one objective row whose task_id is 'task-a'.", $method->invokeArgs($service, $arguments));
  }

  /**
   * A builder storyline whose tasks each have a typed, linked objective passes.
   *
   * @covers ::validateStorylineBuilderObjectives
   */
  public function testBuilderObjectivesValidateAsTheObjectivesTheyPublishAs(): void {
    $findings = [];
    $errors = $this->validateBuilderObjectives([
      $this->objectiveRow('report-in', 'inform-the-captain'),
      $this->objectiveRow('hear-the-answer', 'inform-the-captain', ['target' => 'guide']),
    ], ['inform-the-captain'], $findings);

    $this->assertSame([], $errors);
    $this->assertSame([], $findings);
  }

  /**
   * An objective is linked by task_id only; a matching objective_id is not a link.
   *
   * @covers ::validateStorylineBuilderObjectives
   */
  public function testBuilderObjectiveIsLinkedByTaskIdOnly(): void {
    $findings = [];
    $row = $this->objectiveRow('inform-the-captain', '');
    $this->validateBuilderObjectives([$row], ['inform-the-captain'], $findings);

    $this->assertSame(
      ['objective_unlinked', 'quest_objective_missing'],
      array_column($findings, 'code'),
    );
    $this->assertSame('inform-the-captain', $findings[0]['objective_id']);
    $this->assertSame('inform-the-captain', $findings[1]['quest_id']);
  }

  /**
   * A row is checked against its type: nothing is filled in for it.
   *
   * @covers ::validateStorylineBuilderObjectives
   */
  public function testBuilderObjectiveWithoutTypeTargetOrActionIsRejected(): void {
    $findings = [];
    $errors = $this->validateBuilderObjectives([
      ['objective_id' => 'vague', 'task_id' => 'inform-the-captain', 'description' => 'Do the thing.'],
      $this->objectiveRow('no-target', 'escort-north', ['type' => 'escort', 'target' => '', 'destination' => '']),
      $this->objectiveRow('no-action', 'report-back', ['next_step' => '']),
      $this->objectiveRow('wrong-kind', 'count-heads', ['type' => 'kill', 'kind' => 'combat', 'required' => 2]),
    ], ['inform-the-captain', 'escort-north', 'report-back', 'count-heads'], $findings);
    $joined = implode("\n", $errors);

    $this->assertStringContainsString("Objective 'vague' has no type. Set type to one of: collect, kill, investigate, interact, explore, escort.", $joined);
    $this->assertStringContainsString('missing required field destination', $joined);
    $this->assertStringContainsString('next_step HOW trigger is required', $joined);
    $this->assertStringContainsString("Objective 'wrong-kind' has kind 'combat', but type 'kill' completes by 'count'.", $joined);
  }

  /**
   * A request can only be required of an actor of the storyline.
   *
   * @covers ::validateStorylineBuilderObjectives
   */
  public function testRequestGatedObjectiveMustTargetAStorylineActor(): void {
    $findings = [];
    $this->validateBuilderObjectives([
      $this->objectiveRow('win-the-captain', 'ask-the-captain', ['requires_check' => 'request']),
    ], ['ask-the-captain'], $findings);
    $this->assertSame([], array_column($findings, 'code'));

    $findings = [];
    $this->validateBuilderObjectives([
      $this->objectiveRow('win-a-stranger', 'ask-a-stranger', ['requires_check' => 'request', 'target' => 'stranger']),
    ], ['ask-a-stranger'], $findings);
    $this->assertContains('request_target_unknown', array_column($findings, 'code'));
  }

  /**
   * One result tracked on two tasks is alternatives written as steps.
   *
   * @covers ::validateStorylineBuilderObjectives
   */
  public function testBuilderObjectivesSharingAMetricAcrossTasksAreRejected(): void {
    $findings = [];
    $this->validateBuilderObjectives([
      $this->objectiveRow('shelter-with-kin', 'negotiate-shelter', ['metric' => 'home_secured']),
      $this->objectiveRow('win-the-caves', 'confront-kobolds', ['metric' => 'home_secured']),
    ], ['negotiate-shelter', 'confront-kobolds'], $findings);

    $this->assertSame(['objective_metric_shared_across_tasks'], array_column($findings, 'code'));
    $this->assertSame(['shelter-with-kin', 'win-the-caves'], $findings[0]['objective_ids']);

    $findings = [];
    $errors = $this->validateBuilderObjectives([
      $this->objectiveRow('first-step', 'negotiate-shelter', ['metric' => 'home_secured']),
      $this->objectiveRow('second-step', 'negotiate-shelter', ['metric' => 'home_secured']),
    ], ['negotiate-shelter'], $findings);
    $this->assertSame([], $errors, 'Rows of one task are steps and may share a metric.');
  }

  /**
   * An approach may only name objectives of its own task.
   *
   * @covers ::validateStorylineBuilderObjectives
   */
  public function testApproachNamingAnotherTasksObjectiveIsRejected(): void {
    $findings = [];
    $this->validateBuilderObjectives([
      $this->objectiveRow('talk-to-kin', 'find-a-home'),
      $this->objectiveRow('elsewhere', 'other-task'),
    ], ['find-a-home', 'other-task'], $findings, [
      'find-a-home' => [
        'goal' => ['goal_text' => 'Find the clan a home.', 'gm_notes' => '', 'open_resolution' => FALSE],
        'choices' => [[
          'decision_id' => 'home',
          'choice_id' => 'with-kin',
          'label' => 'Shelter with kin',
          'approach' => ['visibility' => 'known', 'outcome_label' => 'The kin take them in.', 'objective_ids' => ['elsewhere']],
        ]],
      ],
    ]);

    $this->assertSame(['approach_objective_outside_task'], array_column($findings, 'code'));
  }

  /**
   * One valid interact objective row for a builder storyline.
   */
  private function objectiveRow(string $objective_id, string $task_id, array $overrides = []): array {
    return $overrides + [
      'objective_id' => $objective_id,
      'task_id' => $task_id,
      'type' => 'interact',
      'target' => 'captain',
      'description' => 'Tell the captain what happened.',
      'next_step' => 'Speak with the captain at the briefing.',
    ];
  }

  /**
   * Runs objective validation for a builder storyline with the given tasks.
   */
  private function validateBuilderObjectives(array $rows, array $task_ids, array &$findings, array $node_overrides = []): array {
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateObjectiveControlChainStage');
    $method->setAccessible(TRUE);
    $nodes = array_map(
      static fn(string $task_id): array => ($node_overrides[$task_id] ?? []) + ['quest_id' => $task_id, 'choices' => []],
      $task_ids,
    );
    $arguments = [[
      'metadata' => ['storyline_builder' => ['identity' => [], 'objective_completion_criteria' => $rows]],
      'questline' => ['primary_quest_id' => $task_ids[0], 'ordered_quest_ids' => $task_ids, 'quest_nodes' => $nodes],
      'contacts' => [['entity_id' => 'captain'], ['entity_id' => 'guide']],
      'asset_references' => [],
      'chapters' => [],
    ], 'definition', &$findings];

    return $method->invokeArgs($this->buildService(), $arguments);
  }

  /**
   * @covers ::createCampaignStoryline
   */
  public function testCreateCampaignStorylineFinalizesPersistedStorylineLifecycle(): void {
    $insert = $this->createMock(\Drupal\Core\Database\Query\Insert::class);
    $insert->expects($this->once())
      ->method('fields')
      ->with($this->callback(static function (array $fields): bool {
        return $fields['storyline_id'] === 'test-storyline-65'
          && $fields['template_id'] === 'test-template'
          && $fields['name'] === 'Test Storyline';
      }))
      ->willReturnSelf();
    $insert->expects($this->once())
      ->method('execute')
      ->willReturn('1');

    $database = $this->createMock(Connection::class);
    $database->expects($this->once())
      ->method('insert')
      ->with('dc_campaign_storylines')
      ->willReturn($insert);

    $campaign_state = $this->createMock(CampaignStateService::class);
    $campaign_state->expects($this->once())
      ->method('getState')
      ->with(65)
      ->willReturn(['state' => []]);

    $uuid = $this->createMock(UuidInterface::class);
    $service = new class($database, $this->buildLoggerFactory(), $uuid, $campaign_state, $this->buildStateValidationServiceMock()) extends StorylineManagerService {
      public array $finalizedStorylines = [];

      protected function assertStorylineStorageReady(): void {}

      public function normalizeStorylineDefinition(array $definition): array {
        return [
          'template_id' => 'test-template',
          'name' => 'Test Storyline',
          'asset_references' => [],
          'linked_quests' => [],
        ];
      }

      protected function buildInitialStorylineState(array $normalized, array $options): array {
        return [
          'current_chapter_id' => '',
          'current_scene_id' => '',
          'variables' => [],
          'storyline_data' => [
            'linked_quests' => [],
            'asset_references' => [],
          ],
        ];
      }

      protected function generateCampaignStorylineId(int $campaign_id, string $base): string {
        return 'test-storyline-65';
      }

      protected function attachQuestReferences(int $campaign_id, string $storyline_id, array $linked_quests): void {}

      protected function syncCampaignStorylineAssetLinks(int $campaign_id, string $storyline_id, array $asset_references): void {}

      protected function logStorylineEvent(int $campaign_id, string $storyline_id, string $event_type, array $event_data, ?string $narrative_text = NULL): void {}

      protected function persistCampaignStorylinePointers(int $campaign_id, string $storyline_id, bool $primary): void {}

      protected function finalizePersistedCampaignStoryline(int $campaign_id, string $storyline_id, array $options = []): ?array {
        $this->finalizedStorylines[] = [$campaign_id, $storyline_id];
        return [
          'storyline_id' => $storyline_id,
          'storyline_data' => [],
        ];
      }
    };

    $result = $service->createCampaignStoryline(65, ['name' => 'Ignored']);

    $this->assertSame([['65', 'test-storyline-65']], array_map(
      static fn(array $call): array => [(string) $call[0], (string) $call[1]],
      $service->finalizedStorylines
    ));
    $this->assertSame('test-storyline-65', $result['storyline_id']);
  }

  /**
   * @covers ::replaceCampaignStorylineDefinition
   */
  public function testReplaceCampaignStorylineDefinitionFinalizesPersistedStorylineLifecycle(): void {
    $statement = $this->createMock(\Drupal\Core\Database\StatementInterface::class);
    $statement->expects($this->once())
      ->method('fetchAssoc')
      ->willReturn([
        'status' => 'available',
        'storyline_data' => json_encode([
          'metadata' => [
            'generated_outline' => [
              'generation_phase' => 'bootstrap',
            ],
          ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'variables' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'activated_at' => 0,
      ]);

    $select = $this->createMock(\Drupal\Core\Database\Query\SelectInterface::class);
    $select->expects($this->once())
      ->method('fields')
      ->with('s')
      ->willReturnSelf();
    $select->expects($this->exactly(2))
      ->method('condition')
      ->willReturnSelf();
    $select->expects($this->once())
      ->method('range')
      ->with(0, 1)
      ->willReturnSelf();
    $select->expects($this->once())
      ->method('execute')
      ->willReturn($statement);

    $update = $this->createMock(\Drupal\Core\Database\Query\Update::class);
    $update->expects($this->once())
      ->method('fields')
      ->with($this->callback(static function (array $fields): bool {
        return $fields['template_id'] === 'replacement-template'
          && $fields['name'] === 'Replacement Storyline'
          && $fields['status'] === 'available';
      }))
      ->willReturnSelf();
    $update->expects($this->exactly(2))
      ->method('condition')
      ->willReturnSelf();
    $update->expects($this->once())
      ->method('execute')
      ->willReturn(1);

    $database = $this->createMock(Connection::class);
    $database->expects($this->once())
      ->method('select')
      ->with('dc_campaign_storylines', 's')
      ->willReturn($select);
    $database->expects($this->once())
      ->method('update')
      ->with('dc_campaign_storylines')
      ->willReturn($update);

    $uuid = $this->createMock(UuidInterface::class);
    $service = new class($database, $this->buildLoggerFactory(), $uuid, $this->createMock(CampaignStateService::class), $this->buildStateValidationServiceMock()) extends StorylineManagerService {
      public array $finalizedStorylines = [];

      protected function assertStorylineStorageReady(): void {}

      public function normalizeStorylineDefinition(array $definition): array {
        return [
          'template_id' => 'replacement-template',
          'name' => 'Replacement Storyline',
          'asset_references' => [],
          'linked_quests' => [],
          'metadata' => [
            'generated_outline' => [
              'generation_phase' => 'expanded',
            ],
          ],
        ];
      }

      protected function buildInitialStorylineState(array $normalized, array $options): array {
        return [
          'current_chapter_id' => '',
          'current_scene_id' => '',
          'variables' => [],
          'storyline_data' => [
            'linked_quests' => [],
            'asset_references' => [],
            'metadata' => [
              'generated_outline' => [
                'generation_phase' => 'expanded',
              ],
            ],
          ],
        ];
      }

      protected function attachQuestReferences(int $campaign_id, string $storyline_id, array $linked_quests): void {}

      protected function syncCampaignStorylineAssetLinks(int $campaign_id, string $storyline_id, array $asset_references): void {}

      protected function logStorylineEvent(int $campaign_id, string $storyline_id, string $event_type, array $event_data, ?string $narrative_text = NULL): void {}

      protected function finalizePersistedCampaignStoryline(int $campaign_id, string $storyline_id, array $options = []): ?array {
        $this->finalizedStorylines[] = [$campaign_id, $storyline_id];
        return [
          'storyline_id' => $storyline_id,
          'storyline_data' => [],
        ];
      }
    };

    $result = $service->replaceCampaignStorylineDefinition(65, 'existing-storyline', ['name' => 'Ignored']);

    $this->assertSame([['65', 'existing-storyline']], array_map(
      static fn(array $call): array => [(string) $call[0], (string) $call[1]],
      $service->finalizedStorylines
    ));
    $this->assertSame('existing-storyline', $result['storyline_id']);
  }

  /**
   * @covers ::advanceCampaignStoryline
   */
  public function testAdvanceCampaignStorylineRejectsInvalidRuntimeContractBeforePersist(): void {
    $statement = $this->createMock(\Drupal\Core\Database\StatementInterface::class);
    $statement->expects($this->once())
      ->method('fetchAssoc')
      ->willReturn([
        'status' => 'active',
        'current_chapter_id' => 'chapter-1',
        'current_scene_id' => 'scene-1',
        'storyline_data' => json_encode([
          'schema_version' => StorylineManagerService::STORYLINE_RUNTIME_SCHEMA_VERSION,
          'storyline_type' => 'questline',
          'metadata' => [],
          'chapters' => [],
          'linked_quests' => [],
          'questline' => [
            'primary_quest_id' => '',
            'ordered_quest_ids' => [],
            'quest_nodes' => [],
          ],
          'asset_references' => [],
          'contacts' => [],
          'unlocked_chapter_ids' => ['chapter-1'],
          'unlocked_scene_ids' => ['scene-1'],
          'status' => 'active',
          'variables' => [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'variables' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      ]);

    $select = $this->createMock(\Drupal\Core\Database\Query\SelectInterface::class);
    $select->expects($this->once())
      ->method('fields')
      ->with('s')
      ->willReturnSelf();
    $select->expects($this->exactly(2))
      ->method('condition')
      ->willReturnSelf();
    $select->expects($this->once())
      ->method('execute')
      ->willReturn($statement);

    $database = $this->createMock(Connection::class);
    $database->expects($this->once())
      ->method('select')
      ->with('dc_campaign_storylines', 's')
      ->willReturn($select);
    $database->expects($this->never())
      ->method('update');

    $uuid = $this->createMock(UuidInterface::class);
    $service = new class($database, $this->buildLoggerFactory(), $uuid, $this->createMock(CampaignStateService::class), $this->buildStateValidationServiceMock()) extends StorylineManagerService {
      protected function assertStorylineStorageReady(): void {}

      protected function synchronizeStorylineProgress(array $row): array {
        return $row;
      }

      public function validateRuntimeStorylineContract(array $storyline_data): array {
        return [
          'valid' => FALSE,
          'errors' => ['forced-invalid-runtime'],
        ];
      }
    };

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Storyline runtime failed validation during advance: forced-invalid-runtime');

    $service->advanceCampaignStoryline(65, 'existing-storyline', [
      'chapter_id' => 'chapter-2',
      'scene_id' => 'scene-2',
      'status' => 'active',
    ]);
  }

  /**
   * @covers ::validateStorylineEndToEndContract
   */
  public function testValidateStorylineEndToEndContractReturnsStagedResultsForValidRuntime(): void {
    $service = $this->buildService();
    $normalize = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $normalize->setAccessible(TRUE);

    $normalized = $normalize->invoke($service, [
      'name' => 'Valid Runtime Story',
      'source' => 'npc-storyline-bootstrap',
      'asset_references' => [
        [
          'asset_type' => 'dungeon',
          'asset_id' => 'tpl_dungeon_tavern_basement',
          'asset_role' => 'entry-dungeon',
          'chapter_id' => 'tpl_dungeon_tavern_basement',
          'scene_id' => 'tavern_entrance',
        ],
        [
          'asset_type' => 'room',
          'asset_id' => 'tavern_entrance',
          'asset_role' => 'entry-room',
          'chapter_id' => 'tpl_dungeon_tavern_basement',
          'scene_id' => 'tavern_entrance',
        ],
        [
          'asset_type' => 'room',
          'asset_id' => 'tpl_room_tavern_entrance',
          'asset_role' => 'entrance',
          'chapter_id' => 'tpl_dungeon_tavern_basement',
          'scene_id' => 'tavern_entrance',
        ],
      ],
      'contacts' => [[
        'contact_id' => 'eldric-contact',
        'entity_type' => 'campaign_npc',
        'entity_id' => 'npc_tavern_keeper',
        'role' => 'quest_giver',
        'display_name' => 'Eldric',
        'attitude' => 'friendly',
        'relationship_state' => [
          'chapter_id' => 'tpl_dungeon_tavern_basement',
          'scene_id' => 'tavern_entrance',
        ],
      ]],
      'chapters' => [[
        'chapter_id' => 'tpl_dungeon_tavern_basement',
        'name' => 'Absalom',
        'scenes' => [[
          'scene_id' => 'tavern_entrance',
          'name' => 'The Gilded Tankard',
          'quest_ids' => ['bootstrap-quest'],
        ]],
      ]],
      'metadata' => [
        'generated_outline' => [
          'entry_point' => [
            'primary_quest_giver_id' => 'npc_tavern_keeper',
            'primary_quest_giver_name' => 'Eldric',
            'primary_dungeon_id' => 'tpl_dungeon_tavern_basement',
            'primary_chapter_id' => 'tpl_dungeon_tavern_basement',
            'primary_scene_id' => 'tavern_entrance',
            'primary_location_id' => 'tpl_room_tavern_entrance',
            'introduction_path' => 'direct',
            'detail_summary' => 'Eldric briefs the party on the first lead.',
          ],
        ],
      ],
    ]);

    $runtime = [
      'schema_version' => StorylineManagerService::STORYLINE_RUNTIME_SCHEMA_VERSION,
      'storyline_type' => 'questline',
      'metadata' => $normalized['metadata'],
      'chapters' => $normalized['chapters'],
      'linked_quests' => $normalized['linked_quests'],
      'questline' => $normalized['questline'],
      'asset_references' => $normalized['asset_references'],
      'contacts' => $normalized['contacts'],
      'unlocked_chapter_ids' => ['tpl_dungeon_tavern_basement'],
      'unlocked_scene_ids' => ['tavern_entrance'],
      'current_chapter_id' => 'tpl_dungeon_tavern_basement',
      'current_scene_id' => 'tavern_entrance',
      'status' => 'active',
      'variables' => [],
    ];

    $validation = $service->validateStorylineEndToEndContract($runtime, 'runtime');

    $this->assertTrue($validation['valid']);
    $this->assertSame('runtime', $validation['payload_type']);
    $this->assertArrayHasKey('stages', $validation);
    $this->assertTrue($validation['stages']['schema']['valid']);
    $this->assertTrue($validation['stages']['cross_references']['valid']);
    $this->assertTrue($validation['stages']['questline_progression']['valid']);
    $this->assertTrue($validation['stages']['navigation_progression']['valid']);
    $this->assertTrue($validation['stages']['objective_control_chain']['valid']);
    $this->assertTrue($validation['stages']['entity_type_contracts']['valid']);
    $this->assertTrue($validation['stages']['task_contracts']['valid']);
    $this->assertTrue($validation['stages']['objective_playability']['valid']);
    $this->assertTrue($validation['stages']['entity_linkage']['valid']);
    $this->assertTrue($validation['stages']['dungeon_room_contracts']['valid']);
  }

  /**
   * @covers ::validateReferencedDungeonEntityContractStub
   */
  public function testValidateReferencedDungeonEntityContractStubValidatesEachDungeonRoomContract(): void {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');

    $service = new class($this->createMock(Connection::class), $this->buildLoggerFactory(), $uuid, $this->createMock(CampaignStateService::class), $this->buildStateValidationServiceMock()) extends StorylineManagerService {
      public array $validatedRooms = [];

      protected function loadCanonicalDungeonEntity(string $dungeon_id): ?array {
        return [
          'dungeon_id' => $dungeon_id,
          'name' => 'Test Dungeon',
          'dungeon_data' => json_encode([
            'entry_room' => 'room-a',
            'rooms' => ['room-a', 'room-b'],
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
      }

      protected function validateReferencedLocationEntityContractStub(string $entity_type, string $entity_id, array $context, array &$findings = []): array {
        $this->validatedRooms[] = [
          'entity_type' => $entity_type,
          'entity_id' => $entity_id,
          'path' => (string) ($context['path'] ?? ''),
        ];

        if ($entity_id === 'room-b') {
          return [
            $this->formatEntityTypeContractError(
              $entity_type,
              $entity_id,
              $context,
              'room contents_data contract is required.'
            ),
          ];
        }

        return [];
      }

      public function exposeValidateReferencedDungeonEntityContractStub(string $entity_type, string $entity_id, array $context): array {
        return $this->validateReferencedDungeonEntityContractStub($entity_type, $entity_id, $context);
      }
    };

    $errors = $service->exposeValidateReferencedDungeonEntityContractStub('dungeon', 'test-dungeon', [
      'path' => 'asset_references[0]',
      'source' => 'asset_reference',
    ]);

    $this->assertSame(
      ['room-a', 'room-b'],
      array_values(array_map(static fn(array $call): string => $call['entity_id'], $service->validatedRooms))
    );
    $this->assertSame(
      ['asset_references[0].dungeon_data.entry_room', 'asset_references[0].dungeon_data.rooms[1]'],
      array_values(array_map(static fn(array $call): string => $call['path'], $service->validatedRooms))
    );
    $this->assertStringContainsString(
      '[entity_type_contracts:room] asset_references[0].dungeon_data.rooms[1] (room-b): room contents_data contract is required.',
      implode('; ', $errors)
    );
  }

  /**
   * @covers ::validateStorylineEndToEndContract
   */
  public function testValidateStorylineEndToEndContractRejectsUnknownCurrentScenePointer(): void {
    $service = $this->buildService();
    $normalize = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $normalize->setAccessible(TRUE);

    $normalized = $normalize->invoke($service, [
      'name' => 'Pointer Validation Story',
      'source' => 'npc-storyline-bootstrap',
      'chapters' => [[
        'name' => 'Bootstrap Chapter',
        'scenes' => [[
          'name' => 'Bootstrap Scene',
          'quest_ids' => ['bootstrap-quest'],
        ]],
      ]],
    ]);

    $runtime = [
      'schema_version' => StorylineManagerService::STORYLINE_RUNTIME_SCHEMA_VERSION,
      'storyline_type' => 'questline',
      'metadata' => $normalized['metadata'],
      'chapters' => $normalized['chapters'],
      'linked_quests' => $normalized['linked_quests'],
      'questline' => $normalized['questline'],
      'asset_references' => $normalized['asset_references'],
      'contacts' => $normalized['contacts'],
      'unlocked_chapter_ids' => ['bootstrap-chapter'],
      'unlocked_scene_ids' => ['bootstrap-scene'],
      'current_chapter_id' => 'bootstrap-chapter',
      'current_scene_id' => 'missing-scene',
      'status' => 'active',
      'variables' => [],
    ];

    $validation = $service->validateStorylineEndToEndContract($runtime, 'runtime');

    $this->assertFalse($validation['valid']);
    $this->assertFalse($validation['stages']['cross_references']['valid']);
    $this->assertStringContainsString(
      "Current scene 'missing-scene' is not defined by the storyline.",
      implode('; ', $validation['stages']['cross_references']['errors'] ?? [])
    );
  }

  /**
   * @covers ::validateStorylineEndToEndContract
   */
  public function testValidateStorylineEndToEndContractRequiresCurrentPointersToBeUnlocked(): void {
    $service = $this->buildService();
    $normalize = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $normalize->setAccessible(TRUE);

    $normalized = $normalize->invoke($service, [
      'name' => 'Unlocked Pointer Story',
      'source' => 'npc-storyline-bootstrap',
      'chapters' => [[
        'name' => 'Bootstrap Chapter',
        'scenes' => [[
          'name' => 'Bootstrap Scene',
          'quest_ids' => ['bootstrap-quest'],
        ]],
      ]],
    ]);

    $runtime = [
      'schema_version' => StorylineManagerService::STORYLINE_RUNTIME_SCHEMA_VERSION,
      'storyline_type' => 'questline',
      'metadata' => $normalized['metadata'],
      'chapters' => $normalized['chapters'],
      'linked_quests' => $normalized['linked_quests'],
      'questline' => $normalized['questline'],
      'asset_references' => $normalized['asset_references'],
      'contacts' => $normalized['contacts'],
      'unlocked_chapter_ids' => [],
      'unlocked_scene_ids' => [],
      'current_chapter_id' => 'bootstrap-chapter',
      'current_scene_id' => 'bootstrap-scene',
      'status' => 'active',
      'variables' => [],
    ];

    $validation = $service->validateStorylineEndToEndContract($runtime, 'runtime');

    $this->assertFalse($validation['valid']);
    $this->assertFalse($validation['stages']['cross_references']['valid']);
    $joined_errors = implode('; ', $validation['stages']['cross_references']['errors'] ?? []);
    $this->assertStringContainsString(
      "Current chapter 'bootstrap-chapter' must be present in unlocked_chapter_ids.",
      $joined_errors
    );
    $this->assertStringContainsString(
      "Current scene 'bootstrap-scene' must be present in unlocked_scene_ids.",
      $joined_errors
    );
  }

  /**
   * @covers ::validateStorylineEndToEndContract
   */
  public function testValidateStorylineEndToEndContractRejectsUnreachableQuestNode(): void {
    $service = $this->buildService();
    $normalize = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $normalize->setAccessible(TRUE);

    $normalized = $normalize->invoke($service, [
      'name' => 'Unreachable Quest Story',
      'source' => 'npc-storyline-bootstrap',
      'chapters' => [[
        'name' => 'Entry Chapter',
        'scenes' => [[
          'name' => 'Entry Scene',
          'quest_ids' => ['entry-quest'],
        ]],
      ]],
    ]);

    $runtime = [
      'schema_version' => StorylineManagerService::STORYLINE_RUNTIME_SCHEMA_VERSION,
      'storyline_type' => 'questline',
      'metadata' => $normalized['metadata'],
      'chapters' => $normalized['chapters'],
      'linked_quests' => $normalized['linked_quests'],
      'questline' => $normalized['questline'],
      'asset_references' => $normalized['asset_references'],
      'contacts' => $normalized['contacts'],
      'unlocked_chapter_ids' => ['entry-chapter'],
      'unlocked_scene_ids' => ['entry-scene'],
      'current_chapter_id' => 'entry-chapter',
      'current_scene_id' => 'entry-scene',
      'status' => 'active',
      'variables' => [],
    ];

    $runtime['linked_quests']['orphan-quest'] = [
      'quest_id' => 'orphan-quest',
      'chapter_id' => 'entry-chapter',
      'scene_id' => 'entry-scene',
      'status' => 'available',
    ];
    $runtime['questline']['ordered_quest_ids'][] = 'orphan-quest';
    $runtime['questline']['quest_nodes'][] = [
      'quest_id' => 'orphan-quest',
      'required_chapter_id' => 'entry-chapter',
      'required_scene_id' => 'entry-scene',
      'unlocks_after' => [],
      'unlocks_to' => [],
    ];

    $validation = $service->validateStorylineEndToEndContract($runtime, 'runtime');

    $this->assertFalse($validation['valid']);
    $this->assertFalse($validation['stages']['questline_progression']['valid']);
    $this->assertStringContainsString(
      "unreachable from primary quest",
      implode('; ', $validation['stages']['questline_progression']['errors'] ?? [])
    );
  }

  public function testBootstrapNavigationUsesTheEntryRoomsDungeonBinding(): void {
    $service = $this->buildService();
    $normalize = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $definition = [
      'name' => 'Entry Navigation Story',
      'source' => 'npc-storyline-bootstrap',
      'metadata' => [
        'generated_outline' => [
          'entry_point' => ['primary_location_id' => 'tavern_entrance'],
        ],
      ],
      'chapters' => [[
        'chapter_id' => 'opening',
        'name' => 'Opening',
        'scenes' => [['scene_id' => 'first-scene', 'name' => 'First Scene']],
      ]],
      'asset_references' => [
        ['asset_type' => 'dungeon', 'asset_id' => 'trial-temple', 'chapter_id' => 'opening'],
        ['asset_type' => 'dungeon', 'asset_id' => 'city-site'],
        [
          'asset_type' => 'room',
          'asset_id' => 'tavern_entrance',
          'link_data' => ['dungeon_id' => 'city-site'],
        ],
      ],
    ];
    $outline = $normalize->invoke($service, $definition)['metadata']['generated_outline'];
    $this->assertSame('city-site', $outline['entry_point']['primary_dungeon_id']);
    $this->assertSame('city-site', $outline['entry_dungeon']['dungeon_id']);
    $this->assertSame('city-site', $outline['progression_connectors'][0]['target_dungeon_id']);
    $this->assertSame('tavern_entrance', $outline['progression_connectors'][0]['target_room_id']);

    $definition['metadata']['generated_outline']['entry_point']['primary_dungeon_id'] = 'trial-temple';
    $outline = $normalize->invoke($service, $definition)['metadata']['generated_outline'];
    $this->assertSame('trial-temple', $outline['entry_point']['primary_dungeon_id']);
  }

  public function testTargetedEntryRoomBindingRepairRequiresUniqueCanonicalPlacement(): void {
    $service = $this->buildService();
    $rooms = [
      ['room_id' => 'tavern_entrance', 'dungeon_id' => 'missing-temple'],
      ['room_id' => 'another-room', 'dungeon_id' => 'missing-temple'],
    ];
    $sites = [['dungeon_id' => 'city-site']];

    $this->assertSame([], $service->resolveAuthoredRoomDungeonBindings($rooms, $sites)['resolved']);
    $repair = $service->resolveAuthoredRoomDungeonBindings($rooms, $sites, 'tavern_entrance');
    $this->assertSame([[
      'index' => 0, 'room_id' => 'tavern_entrance', 'dungeon_id' => 'city-site', 'evidence' => 'unique_canonical_placement',
    ]], $repair['resolved']);
    $this->assertSame($rooms[1], $repair['rooms'][1]);
    $this->assertSame([], $service->resolveAuthoredRoomDungeonBindings($repair['rooms'], $sites, 'tavern_entrance')['resolved']);

    $sites[] = ['dungeon_id' => 'other-city-site'];
    $this->assertSame([], $service->resolveAuthoredRoomDungeonBindings($rooms, $sites, 'tavern_entrance')['resolved']);
  }

  /**
   * @covers ::validateStorylineEndToEndContract
   */
  public function testValidateStorylineEndToEndContractRequiresEntryPointMetadata(): void {
    $service = $this->buildService();
    $normalize = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $normalize->setAccessible(TRUE);

    $normalized = $normalize->invoke($service, [
      'name' => 'Entry Point Required Story',
      'source' => 'npc-storyline-bootstrap',
      'contacts' => [[
        'contact_id' => 'quest-giver-contact',
        'entity_type' => 'npc_template',
        'entity_id' => 'entry-point-giver',
        'role' => 'quest_giver',
        'display_name' => 'Entry Point Giver',
        'attitude' => 'friendly',
      ]],
      'chapters' => [[
        'name' => 'Entry Chapter',
        'scenes' => [[
          'name' => 'Entry Scene',
          'quest_ids' => ['entry-quest'],
        ]],
      ]],
    ]);

    $runtime = [
      'schema_version' => StorylineManagerService::STORYLINE_RUNTIME_SCHEMA_VERSION,
      'storyline_type' => 'questline',
      'metadata' => $normalized['metadata'],
      'chapters' => $normalized['chapters'],
      'linked_quests' => $normalized['linked_quests'],
      'questline' => $normalized['questline'],
      'asset_references' => $normalized['asset_references'],
      'contacts' => $normalized['contacts'],
      'unlocked_chapter_ids' => ['entry-chapter'],
      'unlocked_scene_ids' => ['entry-scene'],
      'current_chapter_id' => 'entry-chapter',
      'current_scene_id' => 'entry-scene',
      'status' => 'active',
      'variables' => [],
    ];
    unset($runtime['metadata']['generated_outline']['entry_point']);

    $validation = $service->validateStorylineEndToEndContract($runtime, 'runtime');

    $this->assertFalse($validation['valid']);
    $this->assertFalse($validation['stages']['cross_references']['valid']);
    $this->assertStringContainsString(
      'entry_point is required',
      implode('; ', $validation['stages']['cross_references']['errors'] ?? [])
    );
  }

  /**
   * @covers ::validateStorylineEndToEndContract
   */
  public function testValidateStorylineEndToEndContractRequiresBrokerIntroductionEdgeWhenBrokered(): void {
    $service = $this->buildService();
    $normalize = new \ReflectionMethod(StorylineManagerService::class, 'normalizeTemplateDefinition');
    $normalize->setAccessible(TRUE);

    $normalized = $normalize->invoke($service, [
      'name' => 'Brokered Entry Story',
      'source' => 'npc-storyline-bootstrap',
      'contacts' => [
        [
          'contact_id' => 'eldric-broker',
          'entity_type' => 'campaign_npc',
          'entity_id' => 'npc_tavern_keeper',
          'role' => 'broker',
          'display_name' => 'Eldric',
          'attitude' => 'friendly',
          'introduces_to' => [],
        ],
        [
          'contact_id' => 'okoro-contact',
          'entity_type' => 'npc_template',
          'entity_id' => 'okoro',
          'role' => 'quest_giver',
          'display_name' => 'Okoro',
          'attitude' => 'friendly',
        ],
      ],
      'chapters' => [[
        'name' => 'Entry Chapter',
        'scenes' => [[
          'name' => 'Entry Scene',
          'quest_ids' => ['entry-quest'],
        ]],
      ]],
    ]);

    $runtime = [
      'schema_version' => StorylineManagerService::STORYLINE_RUNTIME_SCHEMA_VERSION,
      'storyline_type' => 'questline',
      'metadata' => $normalized['metadata'],
      'chapters' => $normalized['chapters'],
      'linked_quests' => $normalized['linked_quests'],
      'questline' => $normalized['questline'],
      'asset_references' => $normalized['asset_references'],
      'contacts' => $normalized['contacts'],
      'unlocked_chapter_ids' => ['entry-chapter'],
      'unlocked_scene_ids' => ['entry-scene'],
      'current_chapter_id' => 'entry-chapter',
      'current_scene_id' => 'entry-scene',
      'status' => 'active',
      'variables' => [],
    ];

    $runtime['metadata']['generated_outline']['entry_point']['introduction_path'] = 'brokered';
    $runtime['metadata']['generated_outline']['entry_point']['broker_id'] = 'npc_tavern_keeper';
    foreach ($runtime['contacts'] as &$contact) {
      if ((string) ($contact['entity_id'] ?? '') === 'npc_tavern_keeper') {
        $contact['introduces_to'] = [];
      }
    }
    unset($contact);

    $validation = $service->validateStorylineEndToEndContract($runtime, 'runtime');

    $this->assertFalse($validation['valid']);
    $this->assertFalse($validation['stages']['cross_references']['valid']);
    $this->assertStringContainsString(
      "must explicitly introduce primary quest giver",
      implode('; ', $validation['stages']['cross_references']['errors'] ?? [])
    );
  }

  /**
   * @covers ::validateStorylineEndToEndContract
   */
  public function testValidateStorylineEndToEndContractDefinitionRejectsConnectorRoomOutsideTargetDungeon(): void {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');
    $state_validation = $this->buildStateValidationServiceMock();

    $service = new class(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $state_validation,
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    ) extends StorylineManagerService {
      protected function loadCanonicalLocationTemplateIndex(): array {
        return [
          'dungeon_ids' => ['dungeon-alpha' => TRUE],
          'room_ids' => ['room-alpha' => TRUE, 'room-beta' => TRUE],
          'dungeon_room_ids' => [
            'dungeon-alpha' => ['room-alpha' => TRUE],
          ],
          'errors' => [],
        ];
      }

      protected function validateDungeonRoomContractsStage(array $storyline_data, string $payload_type): array {
        return [];
      }
    };

    $definition = [
      'schema_version' => StorylineManagerService::STORYLINE_DEFINITION_SCHEMA_VERSION,
      'storyline_type' => 'questline',
      'metadata' => [
        'generated_outline' => [
          'entry_dungeon' => [
            'dungeon_id' => 'dungeon-alpha',
            'entrance_room_id' => 'room-alpha',
          ],
          'progression_connectors' => [[
            'connector_id' => 'connector-a',
            'source_type' => 'scene',
            'source_id' => 'scene-one',
            'target_dungeon_id' => 'dungeon-alpha',
            'target_room_id' => 'room-beta',
          ]],
        ],
      ],
      'chapters' => [[
        'chapter_id' => 'chapter-one',
        'name' => 'Chapter One',
        'scenes' => [[
          'scene_id' => 'scene-one',
          'name' => 'Scene One',
          'quest_ids' => [],
        ]],
      ]],
      'linked_quests' => [],
      'questline' => [
        'primary_quest_id' => '',
        'ordered_quest_ids' => [],
        'quest_nodes' => [],
      ],
      'asset_references' => [],
      'contacts' => [],
    ];

    $validation = $service->validateStorylineEndToEndContract($definition, 'definition');

    $this->assertFalse($validation['stages']['navigation_progression']['valid']);
    $this->assertStringContainsString(
      'DCV_NAV_CONNECTOR_TARGET_ROOM_NOT_IN_DUNGEON',
      implode('; ', $validation['stages']['navigation_progression']['errors'] ?? [])
    );
  }

  /**
   * @covers ::validateStorylineEndToEndContract
   */
  public function testValidateStorylineEndToEndContractRuntimeSkipsCanonicalNavigationLookupChecks(): void {
    $service = $this->buildServiceWithObjectiveType();
    $runtime = [
      'schema_version' => StorylineManagerService::STORYLINE_RUNTIME_SCHEMA_VERSION,
      'storyline_type' => 'questline',
      'metadata' => [
        'generated_outline' => [
          'entry_point' => [
            'primary_quest_giver_id' => 'npc-guide',
            'primary_quest_giver_name' => 'Guide',
            'primary_dungeon_id' => 'missing-dungeon',
            'primary_chapter_id' => 'chapter-one',
            'primary_scene_id' => 'scene-one',
            'primary_location_id' => 'missing-room',
            'introduction_path' => 'direct',
            'detail_summary' => 'Guide briefing.',
          ],
          'entry_dungeon' => [
            'dungeon_id' => 'missing-dungeon',
            'entrance_room_id' => 'missing-room',
          ],
          'progression_connectors' => [[
            'connector_id' => 'connector-a',
            'source_type' => 'scene',
            'source_id' => 'scene-one',
            'target_dungeon_id' => 'missing-dungeon',
            'target_room_id' => 'missing-room',
          ]],
        ],
      ],
      'chapters' => [[
        'chapter_id' => 'chapter-one',
        'name' => 'Chapter One',
        'scenes' => [[
          'scene_id' => 'scene-one',
          'name' => 'Scene One',
          'quest_ids' => [],
        ]],
      ]],
      'linked_quests' => [],
      'questline' => [
        'primary_quest_id' => '',
        'ordered_quest_ids' => [],
        'quest_nodes' => [],
      ],
      'asset_references' => [],
      'contacts' => [],
      'unlocked_chapter_ids' => ['chapter-one'],
      'unlocked_scene_ids' => ['scene-one'],
      'current_chapter_id' => 'chapter-one',
      'current_scene_id' => 'scene-one',
      'status' => 'active',
      'variables' => [],
    ];

    $validation = $service->validateStorylineEndToEndContract($runtime, 'runtime');

    $this->assertTrue($validation['stages']['navigation_progression']['valid']);
    $this->assertSame([], $validation['stages']['navigation_progression']['errors']);
  }

  /**
   * @covers ::validateStorylineEndToEndContract
   */
  public function testValidateStorylineEndToEndContractDefinitionRejectsInvalidConnectorSourceReference(): void {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');
    $state_validation = $this->buildStateValidationServiceMock();

    $service = new class(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $state_validation,
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    ) extends StorylineManagerService {
      protected function loadCanonicalLocationTemplateIndex(): array {
        return [
          'dungeon_ids' => ['dungeon-alpha' => TRUE],
          'room_ids' => ['room-alpha' => TRUE],
          'dungeon_room_ids' => [
            'dungeon-alpha' => ['room-alpha' => TRUE],
          ],
          'errors' => [],
        ];
      }

      protected function validateDungeonRoomContractsStage(array $storyline_data, string $payload_type): array {
        return [];
      }
    };

    $definition = [
      'schema_version' => StorylineManagerService::STORYLINE_DEFINITION_SCHEMA_VERSION,
      'storyline_type' => 'questline',
      'metadata' => [
        'generated_outline' => [
          'entry_dungeon' => [
            'dungeon_id' => 'dungeon-alpha',
            'entrance_room_id' => 'room-alpha',
          ],
          'progression_connectors' => [[
            'connector_id' => 'connector-b',
            'source_type' => 'npc',
            'source_id' => 'missing-npc',
            'target_dungeon_id' => 'dungeon-alpha',
            'target_room_id' => 'room-alpha',
          ]],
        ],
      ],
      'chapters' => [[
        'chapter_id' => 'chapter-one',
        'name' => 'Chapter One',
        'scenes' => [[
          'scene_id' => 'scene-one',
          'name' => 'Scene One',
          'quest_ids' => [],
        ]],
      ]],
      'linked_quests' => [],
      'questline' => [
        'primary_quest_id' => '',
        'ordered_quest_ids' => [],
        'quest_nodes' => [],
      ],
      'asset_references' => [],
      'contacts' => [],
    ];

    $validation = $service->validateStorylineEndToEndContract($definition, 'definition');

    $this->assertFalse($validation['stages']['navigation_progression']['valid']);
    $this->assertStringContainsString(
      'DCV_NAV_CONNECTOR_SOURCE_INVALID',
      implode('; ', $validation['stages']['navigation_progression']['errors'] ?? [])
    );
  }

  /**
   * @covers ::listTemplates
   */
  public function testListTemplatesUsesCanonicalStorageGate(): void {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');

    $service = new class(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $this->buildStateValidationServiceMock(),
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    ) extends StorylineManagerService {
      protected function assertCanonicalStorylineStorageReady(): void {
        throw new \RuntimeException('canonical-gate-invoked');
      }
    };

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('canonical-gate-invoked');
    $service->listTemplates();
  }

  /**
   * @covers ::isCanonicalStorylineStorageReady
   */
  public function testCanonicalStorageReadinessDoesNotRequireLegacyStorylineTable(): void {
    $schema = $this->createMock(\Drupal\Core\Database\Schema::class);
    $schema->method('tableExists')
      ->willReturnCallback(static fn(string $table): bool => in_array($table, ['dc_canonical_storylines', 'dc_canonical_quests'], TRUE));
    $schema->method('fieldExists')
      ->willReturnCallback(static fn(string $table, string $field): bool => $table === 'dc_canonical_storylines' && in_array($field, ['template_id', 'name', 'template_data', 'created_at', 'updated_at'], TRUE));

    $connection = $this->createMock(Connection::class);
    $connection->method('schema')->willReturn($schema);

    $service = new StorylineManagerService(
      $connection,
      $this->buildLoggerFactory(),
      $this->createMock(UuidInterface::class),
      $this->createMock(CampaignStateService::class),
      $this->buildStateValidationServiceMock(),
      $this->createMock(StorylineQuestLifecycleService::class)
    );

    $method = new \ReflectionMethod(StorylineManagerService::class, 'isCanonicalStorylineStorageReady');
    $method->setAccessible(TRUE);

    $this->assertTrue($method->invoke($service));
  }

  /**
   * @covers ::assertCanonicalStorylineStorageReady
   */
  public function testAssertCanonicalStorageReadyReportsContractIssues(): void {
    $schema = $this->createMock(\Drupal\Core\Database\Schema::class);
    $schema->method('tableExists')
      ->willReturnCallback(static fn(string $table): bool => $table === 'dc_canonical_storylines');
    $schema->method('fieldExists')
      ->willReturnCallback(static fn(string $table, string $field): bool => $table === 'dc_canonical_storylines' && $field !== 'template_data');

    $connection = $this->createMock(Connection::class);
    $connection->method('schema')->willReturn($schema);

    $service = new StorylineManagerService(
      $connection,
      $this->buildLoggerFactory(),
      $this->createMock(UuidInterface::class),
      $this->createMock(CampaignStateService::class),
      $this->buildStateValidationServiceMock(),
      $this->createMock(StorylineQuestLifecycleService::class)
    );

    $method = new \ReflectionMethod(StorylineManagerService::class, 'assertCanonicalStorylineStorageReady');
    $method->setAccessible(TRUE);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('missing table dc_canonical_quests');
    $this->expectExceptionMessage('missing field dc_canonical_storylines.template_data');
    $method->invoke($service);
  }

  /**
   * @covers ::validateStorylineEndToEndContract
   */
  public function testValidateStorylineEndToEndContractRejectsUnsupportedPayloadType(): void {
    $service = $this->buildService();
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Unsupported storyline payload type');

    $service->validateStorylineEndToEndContract([], 'unsupported');
  }

  /**
   * @covers ::validateObjectivePlayabilityStage
   * @covers ::validateObjectivePlayabilityNodeRecursive
   * @covers ::objectiveNeedsNamedTargetGuidance
   */
  public function testValidateObjectivePlayabilityStageRejectsMissingNamedGuidanceContract(): void {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');
    $service = new class(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $this->buildStateValidationServiceMock(),
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    ) extends StorylineManagerService {
      protected function loadQuestTemplateObjectivePhases(string $template_id): ?array {
        return [[
          'phase' => 1,
          'objectives' => [[
            'objective_id' => 'reach-vault-entry',
            'type' => 'explore',
            'description' => 'Reach the vault entry with the Hookclaw team.',
            'target' => 'ltba-hookclaw-vault-guide',
            'location_id' => 'ltba-vault-entry',
            'next_step' => 'Follow Zikza into the first vault chamber to begin the delve.',
            'completion_criteria' => [
              'kind' => 'flag',
              'metric' => 'objective_reached',
              'required_value' => TRUE,
              'description' => 'Arrive at the vault entry.',
            ],
          ]],
        ]];
      }
    };

    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateObjectivePlayabilityStage');
    $method->setAccessible(TRUE);
    $errors = $method->invoke($service, [
      'linked_quests' => [
        'ltba-enter-the-vault' => ['quest_id' => 'ltba-enter-the-vault'],
      ],
    ], 'definition');

    $error_text = implode('; ', $errors);
    $this->assertStringContainsString('DCV_OBJ_PLAYABILITY_MISSING_TARGET_LABEL', $error_text);
    $this->assertStringContainsString('DCV_OBJ_PLAYABILITY_MISSING_TARGET_ALIASES', $error_text);
    $this->assertStringContainsString('DCV_OBJ_PLAYABILITY_MISSING_WAYFINDING_HINT', $error_text);
    $finding_method = new \ReflectionMethod(StorylineManagerService::class, 'objectivePlayabilityFindings');
    $finding_method->setAccessible(TRUE);
    $findings = $finding_method->invoke($service, $errors);
    $this->assertSame('ltba-enter-the-vault', $findings[0]['entity_id'] ?? NULL);
    $this->assertSame('target_label', $findings[0]['field'] ?? NULL);
    $this->assertSame(0, $findings[0]['objective_index'] ?? NULL);
  }

  /**
   * @covers ::validateObjectivePlayabilityStage
   * @covers ::validateObjectivePlayabilityNodeRecursive
   * @covers ::objectiveNeedsNamedTargetGuidance
   */
  public function testValidateObjectivePlayabilityStageAcceptsNamedGuidanceContract(): void {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');
    $service = new class(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $this->buildStateValidationServiceMock(),
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    ) extends StorylineManagerService {
      protected function loadQuestTemplateObjectivePhases(string $template_id): ?array {
        return [[
          'phase' => 1,
          'objectives' => [[
            'objective_id' => 'reach-vault-entry',
            'type' => 'explore',
            'description' => 'Reach the vault entry with the Hookclaw team.',
            'target' => 'ltba-hookclaw-vault-guide',
            'target_label' => 'Zikza Hookclaw',
            'target_aliases' => ['Zika Hookclaw', 'Hookclaw guide'],
            'location_id' => 'ltba-vault-entry',
            'wayfinding_hint' => 'Head to the docks and follow Hookclaw markers to the vault entry.',
            'next_step' => 'Follow Zikza into the first vault chamber to begin the delve.',
            'completion_criteria' => [
              'kind' => 'flag',
              'metric' => 'objective_reached',
              'required_value' => TRUE,
              'description' => 'Arrive at the vault entry.',
            ],
          ]],
        ]];
      }
    };

    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateObjectivePlayabilityStage');
    $method->setAccessible(TRUE);
    $errors = $method->invoke($service, [
      'linked_quests' => [
        'ltba-enter-the-vault' => ['quest_id' => 'ltba-enter-the-vault'],
      ],
    ], 'definition');

    $this->assertSame([], $errors);
  }

  /**
   * @covers ::validateObjectivePlayabilityStage
   * @covers ::validateObjectivePlayabilityNodeRecursive
   */
  public function testValidateObjectivePlayabilityStageRejectsNonstandardTargetIdAnchorField(): void {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');
    $service = new class(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $this->buildStateValidationServiceMock(),
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    ) extends StorylineManagerService {
      protected function loadQuestTemplateObjectivePhases(string $template_id): ?array {
        return [[
          'phase' => 1,
          'objectives' => [[
            'objective_id' => 'talk-guide',
            'type' => 'interact',
            'description' => 'Speak with the mission guide to receive orders.',
            'target' => '',
            'target_id' => 'ltba-hookclaw-vault-guide',
            'target_label' => 'Zikza Hookclaw',
            'target_aliases' => ['Zika Hookclaw', 'Hookclaw guide'],
            'next_step' => 'Speak with Zikza and confirm you are ready to proceed.',
            'completion_criteria' => [
              'kind' => 'flag',
              'metric' => 'conversation_complete',
              'required_value' => TRUE,
              'description' => 'Complete when conversation with the guide is confirmed.',
            ],
          ]],
        ]];
      }
    };

    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateObjectivePlayabilityStage');
    $method->setAccessible(TRUE);
    $errors = $method->invoke($service, [
      'linked_quests' => [
        'ltba-enter-the-vault' => ['quest_id' => 'ltba-enter-the-vault'],
      ],
    ], 'definition');

    $this->assertStringContainsString(
      'DCV_OBJ_PLAYABILITY_NONSTANDARD_TARGET_FIELD',
      implode('; ', $errors)
    );
  }

  /**
   * @covers ::validateEntityLinkageStage
   * @covers ::validateActorRuntimeMaterializationContractForNode
   */
  public function testValidateEntityLinkageStageRejectsInteractActorWithoutRuntimeMaterializationContract(): void {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');
    $service = new class(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $this->buildStateValidationServiceMock(),
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    ) extends StorylineManagerService {
      protected function loadCanonicalLocationTemplateIndex(): array {
        return [
          'dungeon_ids' => [],
          'room_ids' => ['guide-room' => TRUE],
          'dungeon_room_ids' => [],
          'errors' => [],
        ];
      }

      protected function loadQuestTemplateObjectivePhases(string $template_id): ?array {
        return [[
          'phase' => 1,
          'objectives' => [[
            'objective_id' => 'talk-guide',
            'type' => 'interact',
            'description' => 'Speak with the guide.',
            'target' => 'npc-guide',
            'location_id' => 'guide-room',
          ]],
        ]];
      }
    };

    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateEntityLinkageStage');
    $method->setAccessible(TRUE);
    $findings = [];
    $errors = $method->invokeArgs($service, [[
      'linked_quests' => [
        'guide-quest' => ['quest_id' => 'guide-quest'],
      ],
      'contacts' => [[
        'contact_id' => 'guide-contact',
        'entity_type' => 'npc_template',
        'entity_id' => 'npc-guide',
        'relationship_state' => [
          'scene_id' => 'guide-room',
        ],
      ]],
      'asset_references' => [[
        'asset_type' => 'room',
        'asset_id' => 'guide-room',
      ]],
      'chapters' => [[
        'chapter_id' => 'chapter-one',
        'scenes' => [[
          'scene_id' => 'guide-room',
          'quest_ids' => ['guide-quest'],
        ]],
      ]],
    ], 'definition', &$findings]);

    $error_text = implode('; ', $errors);
    $this->assertStringContainsString('DCV_ACTOR_RUNTIME_MATERIALIZATION_REQUIRED_FLAG', $error_text);
    $this->assertStringContainsString('DCV_ACTOR_RUNTIME_MATERIALIZATION_MISSING_REGISTRY_TYPE', $error_text);
    $this->assertStringContainsString('DCV_ACTOR_RUNTIME_MATERIALIZATION_MISSING_ACTOR', $error_text);
    $this->assertStringContainsString('DCV_ACTOR_RUNTIME_MATERIALIZATION_MISSING_LOCATION', $error_text);
    $this->assertSame([
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_REQUIRED_FLAG',
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_MISSING_REGISTRY_TYPE',
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_MISSING_ACTOR',
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_MISSING_LOCATION',
    ], array_column($findings, 'code'));
    $this->assertSame('npc-guide', $findings[0]['entity_id']);
  }

  /**
   * @covers ::validateEntityLinkageStage
   * @covers ::validateActorRuntimeMaterializationContractForNode
   */
  public function testValidateEntityLinkageStageAcceptsInteractActorRuntimeMaterializationContract(): void {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');
    $service = new class(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $this->buildStateValidationServiceMock(),
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    ) extends StorylineManagerService {
      protected function loadCanonicalLocationTemplateIndex(): array {
        return [
          'dungeon_ids' => [],
          'room_ids' => ['guide-room' => TRUE],
          'dungeon_room_ids' => [],
          'errors' => [],
        ];
      }

      protected function loadQuestTemplateObjectivePhases(string $template_id): ?array {
        return [[
          'phase' => 1,
          'objectives' => [[
            'objective_id' => 'talk-guide',
            'type' => 'interact',
            'description' => 'Speak with the guide.',
            'target' => 'npc-guide',
            'location_id' => 'guide-room',
          ]],
        ]];
      }
    };

    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateEntityLinkageStage');
    $method->setAccessible(TRUE);
    $errors = $method->invoke($service, [
      'linked_quests' => [
        'guide-quest' => ['quest_id' => 'guide-quest'],
      ],
      'contacts' => [[
        'contact_id' => 'guide-contact',
        'entity_type' => 'npc_template',
        'entity_id' => 'npc-guide',
        'relationship_state' => [
          'scene_id' => 'guide-room',
          'runtime_materialization' => [
            'required_before_activation' => TRUE,
            'registry_entity_type' => 'campaign_npc',
            'canonical_actor_id' => 'npc-guide',
            'canonical_location_id' => 'guide-room',
          ],
        ],
      ]],
      'asset_references' => [[
        'asset_type' => 'room',
        'asset_id' => 'guide-room',
      ]],
      'chapters' => [[
        'chapter_id' => 'chapter-one',
        'scenes' => [[
          'scene_id' => 'guide-room',
          'quest_ids' => ['guide-quest'],
        ]],
      ]],
    ], 'definition');

    $this->assertSame([], $errors);
  }

  /**
   * @covers ::validateEntityLinkageStage
   * @covers ::validateActorRuntimeMaterializationContractForNode
   */
  public function testValidateEntityLinkageStageRejectsRuntimeMaterializationWithCampaignNpcEntityType(): void {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');
    $service = new class(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $this->buildStateValidationServiceMock(),
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    ) extends StorylineManagerService {
      protected function loadCanonicalLocationTemplateIndex(): array {
        return [
          'dungeon_ids' => [],
          'room_ids' => ['guide-room' => TRUE],
          'dungeon_room_ids' => [],
          'errors' => [],
        ];
      }

      protected function loadQuestTemplateObjectivePhases(string $template_id): ?array {
        return [[
          'phase' => 1,
          'objectives' => [[
            'objective_id' => 'talk-guide',
            'type' => 'interact',
            'description' => 'Speak with the guide.',
            'target' => 'npc-guide',
            'location_id' => 'guide-room',
          ]],
        ]];
      }
    };

    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateEntityLinkageStage');
    $method->setAccessible(TRUE);
    $errors = $method->invoke($service, [
      'linked_quests' => [
        'guide-quest' => ['quest_id' => 'guide-quest'],
      ],
      'contacts' => [[
        'contact_id' => 'guide-contact',
        'entity_type' => 'campaign_npc',
        'entity_id' => 'npc-guide',
        'relationship_state' => [
          'scene_id' => 'guide-room',
          'runtime_materialization' => [
            'required_before_activation' => TRUE,
            'registry_entity_type' => 'campaign_npc',
            'canonical_actor_id' => 'npc-guide',
            'canonical_location_id' => 'guide-room',
          ],
        ],
      ]],
      'asset_references' => [[
        'asset_type' => 'room',
        'asset_id' => 'guide-room',
      ]],
      'chapters' => [[
        'chapter_id' => 'chapter-one',
        'scenes' => [[
          'scene_id' => 'guide-room',
          'quest_ids' => ['guide-quest'],
        ]],
      ]],
    ], 'definition');

    $this->assertStringContainsString(
      'DCV_ACTOR_RUNTIME_MATERIALIZATION_ENTITY_TYPE_INVALID',
      implode('; ', $errors)
    );
  }

  /**
   * @covers ::validateQuestObjectiveControlChain
   */
  public function testValidateQuestObjectiveControlChainRejectsUnknownDependencies(): void {
    $service = $this->buildServiceWithObjectiveType();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateQuestObjectiveControlChain');
    $method->setAccessible(TRUE);

    $errors = $method->invoke(
      $service,
      [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'speak-with-guide',
          'type' => 'interact',
          'description' => 'Speak with the guide.',
          'target' => 'npc-guide',
          'depends_on' => ['missing-objective'],
          'completion_criteria' => [
            'kind' => 'flag',
            'metric' => 'completed',
            'required_value' => TRUE,
            'description' => 'Complete after speaking with the guide.',
          ],
        ]],
      ]],
      [
        'target_ids' => ['npc-guide' => TRUE],
        'item_ids' => [],
        'location_ids' => [],
      ],
      'quest template dependency-check'
    );

    $this->assertNotEmpty($errors);
    $this->assertStringContainsString("depends_on references unknown objective 'missing-objective'", implode('; ', $errors));
  }

  /**
   * @covers ::validateQuestObjectiveControlChain
   */
  public function testValidateQuestObjectiveControlChainRejectsUnanchoredInteractionTargets(): void {
    $service = $this->buildServiceWithObjectiveType();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateQuestObjectiveControlChain');
    $method->setAccessible(TRUE);

    $errors = $method->invoke(
      $service,
      [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'speak-with-guide',
          'type' => 'interact',
          'description' => 'Speak with the guide.',
          'target' => 'npc-missing',
          'completion_criteria' => [
            'kind' => 'flag',
            'metric' => 'completed',
            'required_value' => TRUE,
            'description' => 'Complete after speaking with the guide.',
          ],
        ]],
      ]],
      [
        'target_ids' => [],
        'item_ids' => [],
        'location_ids' => [],
      ],
      'quest template anchor-check'
    );

    $this->assertNotEmpty($errors);
    $this->assertStringContainsString("target 'npc-missing' is not anchored", implode('; ', $errors));
  }

  /**
   * @covers ::validateQuestObjectiveControlChain
   */
  public function testValidateQuestObjectiveControlChainRequiresHowTriggerNextStep(): void {
    $service = $this->buildServiceWithObjectiveType();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateQuestObjectiveControlChain');
    $method->setAccessible(TRUE);

    $errors = $method->invoke(
      $service,
      [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'inspect-ledger',
          'type' => 'investigate',
          'description' => 'Inspect the ledger for clues.',
          'target' => 'campus-ledger',
          'completion_criteria' => [
            'kind' => 'count',
            'metric' => 'current',
            'target_count' => 1,
            'description' => 'Complete after one successful investigation pass.',
          ],
        ]],
      ]],
      [
        'target_ids' => ['campus-ledger' => TRUE],
        'item_ids' => [],
        'location_ids' => [],
      ],
      'quest template missing-how'
    );

    $this->assertNotEmpty($errors);
    $this->assertStringContainsString('next_step HOW trigger is required', implode('; ', $errors));
  }

  /**
   * @covers ::validateQuestObjectiveControlChain
   */
  public function testValidateQuestObjectiveControlChainAcceptsLinkedInteractionChain(): void {
    $service = $this->buildServiceWithObjectiveType();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateQuestObjectiveControlChain');
    $method->setAccessible(TRUE);

    $errors = $method->invoke(
      $service,
      [[
        'phase' => 1,
        'objectives' => [
          [
            'objective_id' => 'speak-with-guide',
            'type' => 'interact',
            'description' => 'Speak with the guide.',
            'target' => 'npc-guide',
            'next_step' => 'Talk to the guide in the staging room.',
            'completion_criteria' => [
              'kind' => 'flag',
              'metric' => 'completed',
              'required_value' => TRUE,
              'description' => 'Complete after speaking with the guide.',
            ],
          ],
          [
            'objective_id' => 'reach-vault-entry',
            'type' => 'explore',
            'description' => 'Reach the vault entry.',
            'location' => 'Vault Entry',
            'location_id' => 'vault-entry-room',
            'depends_on' => ['speak-with-guide'],
            'next_step' => 'Move into the vault entry room.',
            'completion_criteria' => [
              'kind' => 'flag',
              'metric' => 'discovered',
              'required_value' => TRUE,
              'description' => 'Complete when vault entry is discovered.',
            ],
          ],
          [
            'objective_id' => 'recover-key',
            'type' => 'collect',
            'description' => 'Recover the vault key.',
            'item' => 'vault-key',
            'depends_on' => ['reach-vault-entry'],
            'next_step' => 'Search the room and loot the key.',
            'completion_criteria' => [
              'kind' => 'count',
              'metric' => 'current',
              'target_count' => 1,
              'description' => 'Collect the vault key.',
            ],
          ],
        ],
      ]],
      [
        'target_ids' => ['npc-guide' => TRUE],
        'item_ids' => ['vault-key' => TRUE],
        'location_ids' => ['vault-entry-room' => TRUE],
      ],
      'quest template valid-chain'
    );

    $this->assertSame([], $errors);
  }

  /**
   * @covers ::validateObjectiveControlChainForGeneratedTemplates
   */
  public function testValidateObjectiveControlChainForGeneratedTemplatesRejectsEmptyObjectiveSchemas(): void {
    $service = $this->buildServiceWithObjectiveType();

    $errors = $service->validateObjectiveControlChainForGeneratedTemplates(
      [
        'contacts' => [],
        'asset_references' => [],
        'chapters' => [],
      ],
      [
        [
          'template_id' => 'empty-template',
          'objectives_schema' => [],
        ],
      ]
    );

    $this->assertNotEmpty($errors);
    $this->assertStringContainsString(
      "Quest template 'empty-template' has an empty objectives_schema payload.",
      implode('; ', $errors)
    );
  }

  /**
   * @covers ::validateObjectiveControlChainForGeneratedTemplates
   */
  public function testValidateObjectiveControlChainForGeneratedTemplatesAcceptsValidGeneratedTemplatePayload(): void {
    $service = $this->buildServiceWithObjectiveType();

    $errors = $service->validateObjectiveControlChainForGeneratedTemplates(
      [
        'contacts' => [
          [
            'entity_id' => 'npc-guide',
          ],
        ],
        'asset_references' => [
          [
            'asset_type' => 'room',
            'asset_id' => 'vault-entry-room',
          ],
        ],
        'chapters' => [
          [
            'chapter_id' => 'vault-chapter',
            'scenes' => [
              [
                'scene_id' => 'vault-entry-room',
              ],
            ],
          ],
        ],
      ],
      [
        [
          'template_id' => 'generated-valid-template',
          'objectives_schema' => [
            [
              'phase' => 1,
              'objectives' => [
                [
                  'objective_id' => 'speak-with-guide',
                  'type' => 'interact',
                  'description' => 'Speak with the guide.',
                  'target' => 'npc-guide',
                  'next_step' => 'Talk to the guide in the entry chamber.',
                  'completion_criteria' => [
                    'kind' => 'flag',
                    'metric' => 'completed',
                    'required_value' => TRUE,
                    'description' => 'Complete after speaking with the guide.',
                  ],
                ],
              ],
            ],
          ],
        ],
      ]
    );

    $this->assertSame([], $errors);
  }

  /**
   * @covers ::analyzeStorylineNarrative
   */
  public function testAnalyzeStorylineNarrativeIncludesQuestsNotDuplicatedInSceneLists(): void {
    $service = $this->buildService();
    $storyline = $this->buildNarrativeAnalysisFixture();
    $scene_id = $storyline['chapters'][0]['scenes'][0]['scene_id'];
    $storyline['questline']['quest_nodes'] = [
      [
        'quest_id' => 'original-lantern-search',
        'scene_id' => $scene_id,
        'choices' => [
          [
            'decision_id' => 'original-search-route',
            'choice_id' => 'original-follow-river',
            'label' => 'Follow the river',
            'terminal' => FALSE,
            'target_quest_id' => 'original-recover-lantern',
          ],
        ],
      ],
      [
        'quest_id' => 'original-recover-lantern',
        'scene_id' => $scene_id,
        'choices' => [],
      ],
    ];
    $analysis = $service->analyzeStorylineNarrative($storyline);
    $nodes = array_column($analysis['graph']['nodes'], NULL, 'id');
    $this->assertArrayHasKey('quest:original-lantern-search', $nodes);
    $this->assertArrayHasKey('quest:original-recover-lantern', $nodes);
    foreach ($analysis['graph']['edges'] as $edge) {
      $this->assertArrayHasKey($edge['source'], $nodes);
      $this->assertArrayHasKey($edge['target'], $nodes);
    }
    $this->assertContains([
      'source' => 'scene:' . $scene_id,
      'target' => 'quest:original-lantern-search',
      'type' => 'advances',
    ], $analysis['graph']['edges']);
  }

  /**
   * @covers ::analyzeStorylineNarrative
   */
  public function testAnalyzeStorylineNarrativeBuildsTimelineConflictAndRelationshipGraph(): void {
    $service = $this->buildService();
    $storyline = $this->buildNarrativeAnalysisFixture();

    $analysis = $service->analyzeStorylineNarrative($storyline);

    $this->assertSame('storyline-narrative-analysis-v1', $analysis['schema_version']);
    $this->assertSame(2, $analysis['metrics']['scene_count']);
    $this->assertSame(2, $analysis['metrics']['actor_count']);
    $this->assertSame(1, $analysis['metrics']['conflict_count']);
    $this->assertSame(0, $analysis['metrics']['unresolved_conflict_count']);
    $this->assertSame([], array_values(array_filter(
      $analysis['findings'],
      static fn(array $finding): bool => ($finding['severity'] ?? '') === 'error'
    )));
    $edge_types = array_column($analysis['graph']['edges'], 'type');
    $this->assertContains('authored_order', $edge_types);
    $this->assertContains('foreshadows', $edge_types);
    $this->assertContains('relationship', $edge_types);
    $this->assertContains('introduces_conflict', $edge_types);
    $this->assertContains('resolved_by', $edge_types);
  }

  /**
   * @covers ::analyzeStorylineNarrative
   */
  public function testAnalyzeStorylineNarrativeFindsChronologyAndContinuityConflicts(): void {
    $service = $this->buildService();
    $storyline = $this->buildNarrativeAnalysisFixture();
    $storyline['chapters'][0]['scenes'][1]['order'] = 1;
    $storyline['metadata']['storyline_analysis']['scene_annotations']['scene-two']['foreshadowing'] = [[
      'target_scene_id' => 'scene-one',
      'description' => 'Invalid backward foreshadow.',
    ]];
    $storyline['metadata']['storyline_analysis']['scene_annotations']['scene-two']['relationship_changes'][0]['before'] = 10;
    $storyline['metadata']['storyline_analysis']['conflicts'][0]['introduced_scene_id'] = 'scene-two';
    $storyline['metadata']['storyline_analysis']['conflicts'][0]['resolved_scene_id'] = 'scene-one';

    $analysis = $service->analyzeStorylineNarrative($storyline);
    $codes = array_column($analysis['findings'], 'code');

    $this->assertContains('DCV_NARRATIVE_DUPLICATE_SCENE_ORDER', $codes);
    $this->assertContains('DCV_NARRATIVE_FORESHADOW_TARGET_NOT_LATER', $codes);
    $this->assertContains('DCV_NARRATIVE_RELATIONSHIP_DISCONTINUITY', $codes);
    $this->assertContains('DCV_NARRATIVE_CONFLICT_RESOLVED_BEFORE_INTRODUCTION', $codes);
  }

  /**
   * @covers ::analyzeStorylineNarrative
   */
  public function testAnalyzeStorylineNarrativeAllowsSingleSceneConflictWithoutEscalations(): void {
    $service = $this->buildService();
    $storyline = $this->buildNarrativeAnalysisFixture();
    $storyline['metadata']['storyline_analysis']['conflicts'] = [[
      'conflict_id' => 'tal-opening-fight',
      'title' => 'The Opening Threat',
      'actor_ids' => ['guide'],
      'introduced_scene_id' => 'scene-two',
      'escalation_scene_ids' => [],
      'resolved_scene_id' => 'scene-two',
      'status' => 'resolved',
    ]];

    $analysis = $service->analyzeStorylineNarrative($storyline);
    $codes = array_column($analysis['findings'], 'code');

    $this->assertNotContains('DCV_NARRATIVE_CONFLICT_RESOLUTION_OUT_OF_ORDER', $codes);
  }

  /**
   * @covers ::analyzeStorylineNarrative
   */
  public function testAnalyzeStorylineNarrativeRejectsResolutionNotLaterThanEscalation(): void {
    $service = $this->buildService();
    $storyline = $this->buildNarrativeAnalysisFixture();
    $storyline['metadata']['storyline_analysis']['conflicts'] = [[
      'conflict_id' => 'tal-opening-fight',
      'title' => 'The Opening Threat',
      'actor_ids' => ['guide'],
      'introduced_scene_id' => 'scene-one',
      'escalation_scene_ids' => ['scene-two'],
      'resolved_scene_id' => 'scene-two',
      'status' => 'resolved',
    ]];

    $analysis = $service->analyzeStorylineNarrative($storyline);
    $codes = array_column($analysis['findings'], 'code');

    $this->assertContains('DCV_NARRATIVE_CONFLICT_RESOLUTION_OUT_OF_ORDER', $codes);
  }

  public function testAnalyzeStorylineNarrativeLinksResolvedAndOpenBranchEndings(): void {
    $service = $this->buildService();
    $storyline = $this->buildNarrativeAnalysisFixture();
    $storyline['chapters'][0]['scenes'][] = ['scene_id' => 'scene-three', 'name' => 'Open ending', 'order' => 3];
    $storyline['chapters'][0]['scenes'][] = ['scene_id' => 'scene-four', 'name' => 'Alternative ending', 'order' => 4];
    $narrative = &$storyline['metadata']['storyline_analysis'];
    $narrative['scene_annotations']['scene-three'] = ['central_conflict' => 'Loyalty versus duty'];
    $narrative['scene_annotations']['scene-four'] = ['central_conflict' => 'Loyalty versus duty'];
    $narrative['conflicts'][0] = array_replace($narrative['conflicts'][0], [
      'status' => 'branching',
      'resolved_scene_id' => '',
      'resolved_scene_ids' => ['scene-two', 'scene-four'],
      'open_thread_scene_ids' => ['scene-three'],
    ]);

    $analysis = $service->analyzeStorylineNarrative($storyline);
    $this->assertNotContains('DCV_NARRATIVE_CONFLICT_ARC_MISSING', array_column($analysis['findings'], 'code'));
    $this->assertSame([], array_values(array_filter($analysis['findings'], static fn(array $finding): bool => $finding['severity'] === 'error')));
    $this->assertContains(['source' => 'conflict:loyalty-conflict', 'target' => 'scene:scene-two', 'type' => 'resolved_by'], $analysis['graph']['edges']);
    $this->assertContains(['source' => 'conflict:loyalty-conflict', 'target' => 'scene:scene-four', 'type' => 'resolved_by'], $analysis['graph']['edges']);
    $this->assertContains(['source' => 'conflict:loyalty-conflict', 'target' => 'scene:scene-three', 'type' => 'carried_forward_at'], $analysis['graph']['edges']);

    $narrative['conflicts'][0]['open_thread_scene_ids'] = ['scene-two', 'nonexistent'];
    $codes = array_column($service->analyzeStorylineNarrative($storyline)['findings'], 'code');
    $this->assertContains('DCV_NARRATIVE_CONFLICT_OUTCOMES_INVALID', $codes);
    $this->assertContains('DCV_NARRATIVE_CONFLICT_RESOLUTION_UNKNOWN', $codes);
  }

  /**
   * @covers \Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService::branchAuthoringContract
   */
  public function testBranchAuthoringContractPublishesEnumValuesFromManagerConstants(): void {
    $contract = StorylineAuthoringDraftService::branchAuthoringContract();

    $this->assertSame(StorylineManagerService::STORYLINE_BRANCH_TRIGGER_TYPES, $contract['trigger']['types']);
    $this->assertSame(StorylineManagerService::STORYLINE_BRANCH_INTERACTIONS, $contract['trigger']['action_interactions']);
    $this->assertSame(StorylineManagerService::STORYLINE_BRANCH_INTERACTIONS, $contract['effects']['actor_interactions']);
    $this->assertSame(StorylineManagerService::STORYLINE_BRANCH_ENVIRONMENT_TARGET_TYPES, $contract['effects']['environment_target_types']);
    $this->assertSame(StorylineManagerService::STORYLINE_BRANCH_TARGET_TYPES, $contract['effects']['storyline_target_types']);
    $this->assertSame(StorylineManagerService::STORYLINE_BRANCH_OPERATIONS, $contract['effects']['storyline_operations']);
    $this->assertSame(StorylineManagerService::STORYLINE_BRANCH_STATE_CHANGE_OPERATIONS, $contract['effects']['state_change_operations']);
  }

  /**
   * @covers ::validateStorylineBranchEffects
   * @covers ::validateStorylineBranchStateChanges
   */
  public function testBranchEffectEnumErrorsListAllowedValues(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateStorylineBranchEffects');
    $method->setAccessible(TRUE);

    $errors = $method->invoke(
      $service,
      [
        'summary' => 'test',
        'actors' => [[
          'actor_id' => 'actor-1',
          'interaction' => 'invalid-interaction',
          'effect' => 'effect',
          'state_changes' => [['key' => 'x', 'operation' => 'invalid-op', 'value' => 1]],
        ]],
        'environment' => [[
          'target_type' => 'invalid-target',
          'target_id' => 'room-1',
          'effect' => 'effect',
          'state_changes' => [],
        ]],
        'storyline' => [[
          'target_type' => 'invalid-story-target',
          'target_id' => 'task-1',
          'source_actor_id' => 'actor-1',
          'operation' => 'invalid-story-op',
          'effect' => 'effect',
          'state_changes' => [],
        ]],
      ],
      ['type' => 'player_choice'],
      'choice-1',
      'task-1',
      [
        'template_id' => 'storyline-1',
        'contacts' => [['contact_id' => 'actor-1', 'entity_id' => 'actor-1']],
        'asset_references' => [['asset_id' => 'room-1']],
        'chapters' => [['chapter_id' => 'chapter-1', 'scenes' => [['scene_id' => 'scene-1']]]],
        'questline' => ['quest_nodes' => [['quest_id' => 'task-1']]],
        'metadata' => ['storyline_analysis' => ['conflicts' => [['conflict_id' => 'conflict-1']]]],
      ],
    );

    $joined = implode(' ', $errors);
    $this->assertStringContainsString('Allowed: room, dungeon, location, world', $joined);
    $this->assertStringContainsString('Allowed: task, scene, conflict, chapter, storyline', $joined);
    $this->assertStringContainsString('Allowed: unlock, lock, reveal, conceal, redirect, escalate, resolve, set', $joined);
    $this->assertStringContainsString('Allowed: set, increment, decrement, add, remove', $joined);
    $this->assertStringContainsString('one of: other, attacked, killed', $joined);
  }

  /**
   * @covers ::validateQuestlineProgressionFlow
   */
  public function testQuestlineReciprocalErrorsAreNotHiddenByUnrelatedChoiceNodes(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateQuestlineProgressionFlow');
    $method->setAccessible(TRUE);

    $storyline = [
      'questline' => [
        'primary_quest_id' => 'a',
        'ordered_quest_ids' => ['a', 'b', 'c', 'd'],
        'quest_nodes' => [
          [
            'quest_id' => 'a',
            'chapter_id' => 'chapter-1',
            'scene_id' => 'scene-1',
            'unlocks_after' => [],
            'unlocks_to' => ['b'],
            'choices' => [],
          ],
          [
            'quest_id' => 'b',
            'chapter_id' => 'chapter-1',
            'scene_id' => 'scene-1',
            'unlocks_after' => [],
            'unlocks_to' => ['c'],
            'choices' => [],
          ],
          [
            'quest_id' => 'c',
            'chapter_id' => 'chapter-1',
            'scene_id' => 'scene-1',
            'unlocks_after' => ['b'],
            'unlocks_to' => ['d'],
            'choices' => [
              [
                'decision_id' => 'c-branch',
                'choice_id' => 'c-choice-1',
                'label' => 'Continue',
                'trigger' => [
                  'type' => 'player_choice',
                  'condition' => 'Pick continue.',
                  'source_id' => 'c',
                ],
                'effects' => ['summary' => 'Continue.', 'actors' => [], 'environment' => [], 'storyline' => []],
                'target_quest_id' => 'd',
                'target_scene_id' => 'scene-1',
                'terminal' => FALSE,
              ],
              [
                'decision_id' => 'c-branch',
                'choice_id' => 'c-choice-2',
                'label' => 'Stop',
                'trigger' => [
                  'type' => 'player_choice',
                  'condition' => 'Pick stop.',
                  'source_id' => 'c',
                ],
                'effects' => ['summary' => 'Stop.', 'actors' => [], 'environment' => [], 'storyline' => []],
                'target_quest_id' => 'd',
                'target_scene_id' => 'scene-1',
                'terminal' => FALSE,
              ],
            ],
          ],
          [
            'quest_id' => 'd',
            'chapter_id' => 'chapter-1',
            'scene_id' => 'scene-1',
            'unlocks_after' => ['c'],
            'unlocks_to' => [],
            'choices' => [],
          ],
        ],
      ],
      'chapters' => [
        [
          'chapter_id' => 'chapter-1',
          'scenes' => [
            [
              'scene_id' => 'scene-1',
              'quest_ids' => ['a', 'b', 'c', 'd'],
            ],
          ],
        ],
      ],
      'metadata' => [
        'generated_outline' => [
          'entry_point' => [
            'primary_scene_id' => 'scene-1',
            'primary_chapter_id' => 'chapter-1',
          ],
        ],
      ],
    ];

    $errors = $method->invoke($service, $storyline, 'definition');
    $reciprocal = array_values(array_filter(
      $errors,
      static fn(string $error): bool => str_contains($error, "Questline edge 'a' -> 'b' is missing the reciprocal unlocks_after reference."),
    ));

    $this->assertCount(1, $reciprocal);
  }

  /**
   * @covers ::validateQuestlineProgressionFlow
   */
  public function testPrimaryChapterMismatchHasStructuredRepairFinding(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateQuestlineProgressionFlow');
    $method->setAccessible(TRUE);
    $storyline = [
      'questline' => [
        'primary_quest_id' => 'follow_the_whispers',
        'ordered_quest_ids' => ['follow_the_whispers'],
        'quest_nodes' => [[
          'quest_id' => 'follow_the_whispers',
          'chapter_id' => 'intro-mechanics',
          'scene_id' => 'tavern-foundations',
          'unlocks_after' => [],
          'unlocks_to' => [],
          'choices' => [],
        ]],
      ],
      'chapters' => [[
        'chapter_id' => 'intro-mechanics',
        'scenes' => [[
          'scene_id' => 'tavern-foundations',
          'quest_ids' => ['follow_the_whispers'],
        ]],
      ]],
      'metadata' => [
        'generated_outline' => [
          'entry_point' => [
            'primary_scene_id' => 'tavern-foundations',
            'primary_chapter_id' => 'introduction-to-game-mechanics-chapter',
          ],
        ],
      ],
    ];
    $findings = [];

    $errors = $method->invokeArgs($service, [$storyline, 'definition', &$findings]);

    $this->assertCount(1, $errors);
    $this->assertSame('DCV_STORYLINE_PRIMARY_CHAPTER_MISMATCH', $findings[0]['code']);
    $this->assertSame('intro-mechanics', $findings[0]['canonical_chapter_id']);
    $this->assertSame('introduction-to-game-mechanics-chapter', $findings[0]['chapter_id']);
  }

  /**
   * @covers ::validateQuestlineProgressionFlow
   */
  public function testDecisionWithOneChoiceIsAFixedOutcomeNotAnError(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateQuestlineProgressionFlow');
    $method->setAccessible(TRUE);
    $node = static fn(string $id, array $after, array $to, array $choices = []): array => [
      'quest_id' => $id, 'chapter_id' => 'chapter-1', 'scene_id' => 'scene-1',
      'unlocks_after' => $after, 'unlocks_to' => $to, 'choices' => $choices,
    ];
    $errors = $method->invoke($service, [
      'questline' => [
        'primary_quest_id' => 'inform-the-captain',
        'ordered_quest_ids' => ['inform-the-captain', 'epilogue'],
        'quest_nodes' => [
          $node('inform-the-captain', [], ['epilogue'], [[
            'decision_id' => 'report',
            'choice_id' => 'report-in-person',
            'label' => 'Report to the captain',
            'trigger' => ['type' => 'player_choice', 'condition' => 'The party reports.', 'source_id' => 'inform-the-captain'],
            'effects' => ['summary' => 'The captain hears the report.', 'actors' => [], 'environment' => [], 'storyline' => []],
            'target_quest_id' => 'epilogue',
            'target_scene_id' => 'scene-1',
            'terminal' => FALSE,
          ]]),
          $node('epilogue', ['inform-the-captain'], []),
        ],
      ],
      'chapters' => [['chapter_id' => 'chapter-1', 'scenes' => [['scene_id' => 'scene-1', 'quest_ids' => ['inform-the-captain', 'epilogue']]]]],
      'metadata' => ['generated_outline' => ['entry_point' => ['primary_scene_id' => 'scene-1', 'primary_chapter_id' => 'chapter-1']]],
    ], 'definition');

    $this->assertSame([], $errors);
  }

  /**
   * A storyline-wide choice makes its target reachable without being an edge.
   *
   * @covers ::validateQuestlineProgressionFlow
   */
  public function testStorylineWideChoiceReachesItsTargetAndIsNotAnEdge(): void {
    $questline = $this->linearQuestline(['start', 'finish', 'debrief']);
    // debrief is entered only through the storyline-wide choice.
    $questline['quest_nodes'][1]['unlocks_to'] = [];
    $questline['quest_nodes'][2]['unlocks_after'] = [];
    $questline['storyline_choices'] = [$this->branchChoice('clan-lost', 'debrief')];
    $findings = [];
    $this->assertSame([], $this->validateProgression($questline, $findings));

    // Leading back to the first task is not a cycle: an exit is not an edge.
    $questline['storyline_choices'] = [$this->branchChoice('start-over', 'start')];
    $errors = $this->validateProgression($questline, $findings);
    $this->assertStringNotContainsString('cycle', implode(' ', $errors));
    $this->assertStringContainsString("'debrief' is unreachable", implode(' ', $errors));

    $questline['storyline_choices'] = [$this->branchChoice('nowhere', 'missing-task')];
    $this->assertStringContainsString(
      "Storyline-wide choice 'd-nowhere:nowhere' targets unknown quest 'missing-task'.",
      implode(' ', $this->validateProgression($questline, $findings)),
    );
  }

  /**
   * The same choice on several tasks is rejected; a shared label alone is not.
   *
   * @covers ::validateQuestlineProgressionFlow
   */
  public function testChoiceClonedAcrossTasksIsRejected(): void {
    $questline = $this->linearQuestline(['start', 'middle', 'finish']);
    $clone = fn(string $id): array => ['label' => 'Clan lost', 'target_quest_id' => '', 'target_scene_id' => '', 'terminal' => TRUE]
      + $this->branchChoice($id, '');
    $questline['quest_nodes'][0]['choices'] = [$clone('lost-1'), $this->branchChoice('go-1', 'middle')];
    $questline['quest_nodes'][1]['choices'] = [$clone('lost-2'), $this->branchChoice('go-2', 'finish')];
    $findings = [];
    $this->validateProgression($questline, $findings);
    $this->assertSame(['choice_cloned_across_tasks'], array_column($findings, 'code'));
    $this->assertSame(['start', 'middle'], $findings[0]['task_ids']);
    $this->assertSame(['lost-1', 'lost-2'], $findings[0]['choice_ids']);

    // Same label, different outcome: two different choices.
    $questline['quest_nodes'][1]['choices'][0] = ['label' => 'Clan lost'] + $this->branchChoice('lost-2', 'finish');
    $findings = [];
    $this->validateProgression($questline, $findings);
    $this->assertSame([], $findings);
  }

  /**
   * @covers ::applyStorylineBranchChoice
   */
  public function testStorylineWideChoiceResolvesAtRuntimeWithoutASourceTask(): void {
    $method = new \ReflectionMethod(StorylineManagerService::class, 'applyStorylineBranchChoice');
    $method->setAccessible(TRUE);
    $questline = $this->linearQuestline(['start', 'debrief']);
    $questline['storyline_choices'] = [$this->branchChoice('clan-lost', 'debrief')];
    $result = $method->invoke($this->buildService(), [
      'questline' => $questline,
      'chapters' => [['chapter_id' => 'chapter-1', 'scenes' => [['scene_id' => 'scene-1']]]],
    ], [], ['decision_id' => 'd-clan-lost', 'choice_id' => 'clan-lost']);

    $this->assertSame('', $result['source_quest_id']);
    $this->assertSame('debrief', $result['target_quest_id']);
    $this->assertSame('chapter-1', $result['target_chapter_id']);
    $this->assertSame('clan-lost', $result['variables']['branch_choices']['d-clan-lost']);
  }

  /**
   * A questline of tasks that each continue to the next.
   */
  private function linearQuestline(array $task_ids): array {
    $nodes = [];
    foreach ($task_ids as $index => $task_id) {
      $nodes[] = [
        'quest_id' => $task_id,
        'chapter_id' => 'chapter-1',
        'scene_id' => 'scene-1',
        'unlocks_after' => $index > 0 ? [$task_ids[$index - 1]] : [],
        'unlocks_to' => isset($task_ids[$index + 1]) ? [$task_ids[$index + 1]] : [],
        'choices' => [],
      ];
    }
    return ['primary_quest_id' => $task_ids[0], 'ordered_quest_ids' => $task_ids, 'quest_nodes' => $nodes];
  }

  /**
   * One valid choice leading to a task, each its own decision.
   */
  private function branchChoice(string $choice_id, string $target_task_id): array {
    return [
      'decision_id' => 'd-' . $choice_id,
      'choice_id' => $choice_id,
      'label' => 'Choice ' . $choice_id,
      'trigger' => ['type' => 'gm_decision', 'condition' => 'The condition holds.', 'source_id' => 'clan'],
      'effects' => ['summary' => 'The story turns.', 'actors' => [], 'environment' => [], 'storyline' => []],
      'target_quest_id' => $target_task_id,
      'target_scene_id' => 'scene-1',
      'terminal' => FALSE,
    ];
  }

  /**
   * Runs questline progression validation and collects its findings.
   */
  private function validateProgression(array $questline, array &$findings): array {
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateQuestlineProgressionFlow');
    $method->setAccessible(TRUE);
    $task_ids = array_column($questline['quest_nodes'], 'quest_id');
    $arguments = [[
      'questline' => $questline,
      'chapters' => [['chapter_id' => 'chapter-1', 'scenes' => [['scene_id' => 'scene-1', 'quest_ids' => $task_ids]]]],
      'metadata' => ['generated_outline' => ['entry_point' => ['primary_scene_id' => 'scene-1', 'primary_chapter_id' => 'chapter-1']]],
    ], 'definition', &$findings];
    return $method->invokeArgs($this->buildService(), $arguments);
  }

  /**
   * @covers ::validateQuestlineProgressionFlow
   */
  public function testQuestlineCycleErrorIncludesTerminalGuidance(): void {
    $service = $this->buildService();
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateQuestlineProgressionFlow');
    $method->setAccessible(TRUE);

    $storyline = [
      'questline' => [
        'primary_quest_id' => 'a',
        'ordered_quest_ids' => ['a', 'b'],
        'quest_nodes' => [
          [
            'quest_id' => 'a',
            'chapter_id' => 'chapter-1',
            'scene_id' => 'scene-1',
            'unlocks_after' => [],
            'unlocks_to' => ['b'],
            'choices' => [],
          ],
          [
            'quest_id' => 'b',
            'chapter_id' => 'chapter-1',
            'scene_id' => 'scene-1',
            'unlocks_after' => ['a'],
            'unlocks_to' => ['a'],
            'choices' => [],
          ],
        ],
      ],
      'chapters' => [
        [
          'chapter_id' => 'chapter-1',
          'scenes' => [
            ['scene_id' => 'scene-1', 'quest_ids' => ['a', 'b']],
          ],
        ],
      ],
      'metadata' => [
        'generated_outline' => [
          'entry_point' => [
            'primary_scene_id' => 'scene-1',
            'primary_chapter_id' => 'chapter-1',
          ],
        ],
      ],
    ];

    $errors = $method->invoke($service, $storyline, 'definition');
    $joined = implode("\n", $errors);
    $this->assertStringContainsString('Questline progression cycle detected', $joined);
    $this->assertStringContainsString('make that choice terminal or point it at a later task', $joined);
  }

  /**
   * Project-authored fixture for narrative analysis behavior.
   */
  private function buildNarrativeAnalysisFixture(): array {
    return [
      'contacts' => [
        ['entity_id' => 'guide', 'display_name' => 'Guide'],
        ['entity_id' => 'rival', 'display_name' => 'Rival'],
      ],
      'chapters' => [[
        'chapter_id' => 'chapter-one',
        'name' => 'First Chapter',
        'order' => 1,
        'scenes' => [
          [
            'scene_id' => 'scene-one',
            'name' => 'The Warning',
            'order' => 1,
            'quest_ids' => ['quest-one'],
          ],
          [
            'scene_id' => 'scene-two',
            'name' => 'The Choice',
            'order' => 2,
            'quest_ids' => ['quest-two'],
          ],
        ],
      ]],
      'metadata' => [
        'storyline_analysis' => [
          'scene_annotations' => [
            'scene-one' => [
              'character_ids' => ['guide', 'rival'],
              'foreshadowing' => [[
                'target_scene_id' => 'scene-two',
                'description' => 'The warning predicts the choice.',
              ]],
              'relationship_changes' => [[
                'source_actor_id' => 'guide',
                'target_actor_id' => 'rival',
                'before' => 0,
                'after' => -20,
                'reason' => 'The rival rejects the warning.',
              ]],
            ],
            'scene-two' => [
              'character_ids' => ['guide', 'rival'],
              'foreshadowing' => [],
              'relationship_changes' => [[
                'source_actor_id' => 'guide',
                'target_actor_id' => 'rival',
                'before' => -20,
                'after' => 15,
                'reason' => 'They reconcile after the choice.',
              ]],
            ],
          ],
          'conflicts' => [[
            'conflict_id' => 'loyalty-conflict',
            'title' => 'Loyalty versus duty',
            'actor_ids' => ['guide', 'rival'],
            'introduced_scene_id' => 'scene-one',
            'escalation_scene_ids' => [],
            'resolved_scene_id' => 'scene-two',
            'status' => 'resolved',
          ]],
        ],
      ],
    ];
  }

  /**
   * Builds a lightweight service instance.
   */
  private function buildService(): StorylineManagerService {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');
    $state_validation = $this->buildStateValidationServiceMock();

    return new class(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $state_validation,
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    ) extends StorylineManagerService {
      protected function loadCanonicalCharacterEntityByInstanceId(string $instance_id): ?array {
        if (str_starts_with($instance_id, 'missing-') || str_starts_with($instance_id, 'unknown-')) {
          return NULL;
        }

        return [
          'instance_id' => $instance_id,
          'state_data' => json_encode([
            'name' => 'Known NPC',
            'class' => 'fighter',
            'level' => 1,
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
      }

      protected function loadCanonicalRegistryEntity(string $content_type, string $content_id): ?array {
        if (str_starts_with($content_id, 'missing-') || str_starts_with($content_id, 'unknown-')) {
          return NULL;
        }

        return [
          'content_id' => $content_id,
          'content_type' => $content_type,
          'name' => 'Known Entity',
          'schema_data' => json_encode([
            'name' => 'Known Entity',
            'content_id' => $content_id,
            'type' => $content_type,
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
      }

      protected function loadCanonicalRoomEntity(string $room_id): ?array {
        if (str_starts_with($room_id, 'missing-') || str_starts_with($room_id, 'unknown-')) {
          return NULL;
        }

        return [
          'room_id' => $room_id,
          'name' => 'Known Room',
          'layout_data' => json_encode(['hexes' => []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
          'contents_data' => json_encode(['objects' => []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
      }

      protected function loadCanonicalDungeonEntity(string $dungeon_id): ?array {
        if (str_starts_with($dungeon_id, 'missing-') || str_starts_with($dungeon_id, 'unknown-')) {
          return NULL;
        }

        return [
          'dungeon_id' => $dungeon_id,
          'name' => 'Known Dungeon',
          'dungeon_data' => json_encode([
            'entry_room' => 'tavern_entrance',
            'rooms' => ['tavern_entrance'],
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
      }
    };
  }

  /**
   * Builds a lightweight service instance with objective-type validation wired.
   */
  private function buildServiceWithObjectiveType(): StorylineManagerService {
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('12345678-1234-1234-1234-1234567890ab');
    $state_validation = $this->buildStateValidationServiceMock();

    return new StorylineManagerService(
      $this->createMock(Connection::class),
      $this->buildLoggerFactory(),
      $uuid,
      $this->createMock(CampaignStateService::class),
      $state_validation,
      NULL,
      new ObjectiveTypeService(),
      $this->buildContentRegistryMock()
    );
  }

  /**
   * Builds a validator mock for storyline contract stages.
   */
  private function buildStateValidationServiceMock(): StateValidationService {
    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateStorylineDefinition')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);
    $state_validation->method('validateStorylineRuntime')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);
    $state_validation->method('validateItemDefinition')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    return $state_validation;
  }

  /**
   * Builds a logger factory mock returning a channel mock.
   */
  private function buildLoggerFactory(): LoggerChannelFactoryInterface {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($logger);
    return $factory;
  }

  /**
   * Builds a permissive content-registry mock for canonical validation tests.
   */
  private function buildContentRegistryMock(): ContentRegistry {
    $registry = $this->createMock(ContentRegistry::class);
    $registry->method('validateContent')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);
    return $registry;
  }

}
