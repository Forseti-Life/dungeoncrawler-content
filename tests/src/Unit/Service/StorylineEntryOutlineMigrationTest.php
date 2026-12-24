<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\UnitTestCase;

/**
 * Verifies draft entry-anchor resolution and legacy outline migration.
 *
 * @group dungeoncrawler_content
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService
 */
class StorylineEntryOutlineMigrationTest extends UnitTestCase {

  private function service(): StorylineAuthoringDraftService {
    return (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
  }

  private function payload(): array {
    return [
      'entry_actor_id' => 'stale-actor',
      'objects' => [
        'actors' => [
          'generation_specs' => [
            [
              'actor_id' => 'actor-guide',
              'role' => 'quest_giver',
              'display_name' => 'Mira the Guide',
              'location_id' => 'room-two',
              'chapter_id' => 'chapter-two',
              'scene_id' => 'scene-two',
            ],
            [
              'actor_id' => 'actor-extra',
              'role' => 'ally',
              'display_name' => 'Bram',
              'location_id' => 'room-one',
            ],
          ],
        ],
        'rooms' => [
          'generation_specs' => [
            [
              'room_id' => 'room-two',
              'dungeon_id' => 'district-b',
              'scene_id' => 'scene-two',
              'chapter_id' => 'chapter-two',
            ],
          ],
        ],
        'dungeons' => [
          'generation_specs' => [
            ['dungeon_id' => 'district-a', 'chapter_id' => 'chapter-one'],
            ['dungeon_id' => 'district-b', 'chapter_id' => 'chapter-two'],
          ],
        ],
      ],
      'process_flow' => [
        'chapters' => [
          ['chapter_id' => 'chapter-two', 'title' => 'Chapter Two'],
        ],
        'scenes' => [
          ['scene_id' => 'scene-two', 'chapter_id' => 'chapter-two'],
        ],
      ],
    ];
  }

  /**
   * @covers ::resolveDraftEntryContext
   */
  public function testResolveDraftEntryContextUsesAuthoredActorAndRoomChain(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'resolveDraftEntryContext');
    $context = $method->invoke($this->service(), $this->payload());

    $this->assertSame([
      'actor_id' => 'actor-guide',
      'actor_name' => 'Mira the Guide',
      'location_id' => 'room-two',
      'district_id' => 'district-b',
      'chapter_id' => 'chapter-two',
      'scene_id' => 'scene-two',
    ], $context);
  }

  /**
   * @covers ::synchronizeCanonicalTemplateEntryOutline
   */
  public function testSynchronizeMigratesLegacyEntryDungeonAndConnectors(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'synchronizeCanonicalTemplateEntryOutline');
    $template = [
      'metadata' => [
        'generated_outline' => [
          'entry_point' => [
            'primary_quest_giver_id' => 'stale-actor',
            'primary_district_id' => 'district-a',
            'primary_dungeon_id' => 'legacy-dungeon',
          ],
          'entry_dungeon' => [
            'dungeon_id' => 'legacy-dungeon',
            'district_id' => 'district-b',
            'entrance_room_id' => 'room-two',
            'rooms' => [['room_id' => 'room-two']],
            'location_targets' => ['room-two'],
          ],
          'dungeons' => [
            [
              'dungeon_id' => 'legacy-dungeon',
              'boss_id' => 'boss-one',
              'entrance_room_id' => 'room-two',
              'room_count' => 1,
              'rooms' => [
                ['room_id' => 'room-two', 'npc_ids' => ['actor-guide'], 'item_ids' => ['ledger']],
              ],
            ],
          ],
          'progression_connectors' => [
            [
              'target_district_id' => 'unknown-district',
              'target_dungeon_id' => 'district-a',
              'target_room_id' => 'room-removed',
            ],
          ],
        ],
      ],
    ];

    $result = $method->invoke($this->service(), $this->payload(), $template);
    $outline = $result['metadata']['generated_outline'];

    $this->assertSame('actor-guide', $outline['entry_point']['primary_quest_giver_id']);
    $this->assertSame('Mira the Guide', $outline['entry_point']['primary_quest_giver_name']);
    $this->assertSame('room-two', $outline['entry_point']['primary_location_id']);
    $this->assertSame('district-b', $outline['entry_point']['primary_district_id']);
    $this->assertSame('chapter-two', $outline['entry_point']['primary_chapter_id']);
    $this->assertSame('scene-two', $outline['entry_point']['primary_scene_id']);
    $this->assertArrayNotHasKey('primary_dungeon_id', $outline['entry_point']);
    $this->assertSame('Mira the Guide briefs the party on the storyline details.', $outline['entry_point']['detail_summary']);
    $this->assertSame('direct', $outline['entry_point']['introduction_path']);

    $this->assertSame('district-b', $outline['entry_dungeon']['district_id']);
    $this->assertSame('Chapter Two', $outline['entry_dungeon']['name']);
    $this->assertSame('storyline-builder', $outline['entry_dungeon']['style']);
    $this->assertSame(['room-two'], $outline['entry_dungeon']['location_targets']);
    $this->assertArrayNotHasKey('dungeon_id', $outline['entry_dungeon']);
    $this->assertArrayNotHasKey('entrance_room_id', $outline['entry_dungeon']);
    $this->assertArrayNotHasKey('rooms', $outline['entry_dungeon']);

    $dungeon = $outline['dungeons'][0];
    $this->assertSame('district-b', $dungeon['district_id']);
    $this->assertSame('Chapter Two', $dungeon['name']);
    $this->assertSame('storyline-builder', $dungeon['style']);
    $this->assertSame('boss-one', $dungeon['boss_id']);
    $this->assertSame([
      ['location_id' => 'room-two', 'npc_ids' => ['actor-guide'], 'item_ids' => ['ledger']],
    ], $dungeon['location_targets']);
    foreach (['dungeon_id', 'entrance_room_id', 'room_count', 'rooms'] as $legacy_key) {
      $this->assertArrayNotHasKey($legacy_key, $dungeon);
    }

    $connector = $outline['progression_connectors'][0];
    $this->assertSame('district-a', $connector['target_district_id']);
    $this->assertArrayNotHasKey('target_dungeon_id', $connector);
    $this->assertArrayNotHasKey('target_room_id', $connector);
  }

}
