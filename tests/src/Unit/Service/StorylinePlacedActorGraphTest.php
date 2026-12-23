<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Controller\GmStorylineBuilderController;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\RoomEditorService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
class StorylinePlacedActorGraphTest extends UnitTestCase {

  /**
   * @dataProvider castStates
   */
  public function testPlacedActorsUseEditorRoomVersionsAndDoNotDuplicateCast(bool $authored): void {
    $room = [
      'room_id' => 'cistern', 'name' => 'Cistern',
      'placements' => [
        ['definition_ref' => ['family' => 'actor', 'definition_id' => 'swarm']],
        [
          'definition_ref' => ['family' => 'actor', 'definition_id' => 'keeper'],
          'definition_snapshot' => ['payload' => [
            'display_name' => 'Keeper', 'state_data' => ['class' => 'bard'],
          ]],
        ],
        [
          'definition_ref' => ['family' => 'actor', 'definition_id' => 'keeper-alias'],
          'definition_snapshot' => ['payload' => [
            'display_name' => 'Keeper', 'state_data' => ['class' => 'bard'],
          ]],
        ],
        ['definition_ref' => ['family' => 'obstacle', 'definition_id' => 'grate']],
      ],
    ];
    $dungeons = $this->createMock(DungeonEditorService::class);
    $dungeons->method('listDungeons')->willReturn([
      ['dungeon_id' => 'site', 'published_version_id' => 'site-version'],
      ['dungeon_id' => 'unbuilt', 'published_version_id' => NULL],
    ]);
    $dungeons->expects($this->once())->method('openDungeon')->with('site', TRUE)
      ->willReturn(['dungeon' => ['room_placements' => [
        ['room_id' => 'cistern', 'version_id' => 'pinned-room'],
        ['room_id' => 'cistern', 'version_id' => 'pinned-room'],
      ]]]);
    $dungeons->expects($this->never())->method('roomVersion');
    $rooms = $this->createMock(RoomEditorService::class);
    $rooms->expects($this->exactly(2))->method('openRoom')
      ->willReturnMap([
        ['cistern', NULL, ['room' => $room]],
        ['cellar', NULL, ['room' => [
          'room_id' => 'cellar', 'name' => 'Cellar',
          'placements' => [$this->placement('swarm', 'Drain Swarm')],
        ]]],
      ]);
    $payload = ['objects' => [
      'actors' => ['generation_specs' => [['actor_id' => 'keeper']]],
      'dungeons' => ['generation_specs' => [['dungeon_id' => 'site'], ['dungeon_id' => 'unbuilt']]],
      'rooms' => ['generation_specs' => [['room_id' => 'cistern'], ['room_id' => 'cellar']]],
    ]];
    if ($authored) {
      $payload['objects']['actors']['generation_specs'][] = ['actor_id' => 'swarm'];
    }
    $before = $payload;
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->expects($this->once())->method('definitionPayload')->with('actor', 'swarm')
      ->willReturn(['display_name' => 'Drain Swarm', 'state_data' => ['class' => 'creature']]);
    $controller = new GmStorylineBuilderController(
      $this->createMock(StorylineManagerService::class),
      $this->createMock(StorylineAuthoringDraftService::class),
      $rooms, $dungeons, $definitions,
    );
    $method = new \ReflectionMethod($controller, 'placedActorGraphRows');
    $actors = $method->invoke($controller, $payload);

    $this->assertCount(1, $actors);
    $this->assertSame('swarm', $actors[0]['actor_id']);
    $this->assertSame('Drain Swarm', $actors[0]['display_name']);
    $this->assertSame('creature', $actors[0]['class']);
    $this->assertSame(['cistern', 'cellar'], array_column($actors[0]['placed_in_rooms'], 'room_id'));
    $this->assertSame('cistern', $actors[0]['cast_spec']['location_id']);
    $this->assertSame('swarm', $actors[0]['cast_spec']['actor_id']);
    $this->assertSame($before, $payload);

  }

  public static function castStates(): array {
    return ['discovered' => [FALSE], 'already in cast' => [TRUE]];
  }

  public function testUnpublishedDungeonDraftContributesCreaturePlacements(): void {
    $dungeons = $this->createMock(DungeonEditorService::class);
    $dungeons->method('listDungeons')->willReturn([]);
    $dungeons->method('latestAccessibleDraftId')->with('site')->willReturn('draft');
    $dungeons->expects($this->once())->method('getDraft')->with('draft')
      ->willReturn(['dungeon' => ['room_placements' => [['room_id' => 'cellar', 'version_id' => 'older-room']]]]);
    $dungeons->expects($this->never())->method('openDungeon');
    $rooms = $this->createMock(RoomEditorService::class);
    $rooms->expects($this->once())->method('openRoom')->with('cellar')->willReturn(['room' => [
      'room_id' => 'cellar', 'name' => 'Current cellar draft',
      'placements' => [$this->placement('swarm', 'Draft Swarm')],
    ]]);
    $controller = new GmStorylineBuilderController(
      $this->createMock(StorylineManagerService::class),
      $this->createMock(StorylineAuthoringDraftService::class),
      $rooms, $dungeons, $this->createMock(CanonicalDefinitionService::class),
    );
    $actors = (new \ReflectionMethod($controller, 'placedActorGraphRows'))->invoke($controller, ['objects' => [
      'dungeons' => ['generation_specs' => [['dungeon_id' => 'site']]],
    ]]);
    $this->assertSame('Draft Swarm', $actors[0]['display_name']);
    $this->assertSame('Current cellar draft', $actors[0]['placed_in_rooms'][0]['name']);
  }

  public function testPlacedActorUsesCanonicalTemplatePortrait(): void {
    $dungeons = $this->createMock(DungeonEditorService::class);
    $dungeons->method('listDungeons')->willReturn([]);
    $dungeons->method('latestAccessibleDraftId')->with('site')->willReturn('draft');
    $dungeons->method('getDraft')->with('draft')
      ->willReturn(['dungeon' => ['room_placements' => [['room_id' => 'cellar']]]]);
    $rooms = $this->createMock(RoomEditorService::class);
    $rooms->method('openRoom')->with('cellar')->willReturn(['room' => [
      'room_id' => 'cellar', 'name' => 'Cellar',
      'placements' => [$this->placement('swarm', 'Drain Swarm')],
    ]]);
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAssoc')->willReturn([
      'id' => 42,
      'portrait' => '/sites/default/files/generated-images/canonical-swarm.webp',
    ]);
    $query = $this->createMock(SelectInterface::class);
    $query->method('fields')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('range')->willReturnSelf();
    $query->method('execute')->willReturn($statement);
    $database = $this->createMock(Connection::class);
    $database->method('select')->with('dc_campaign_characters', 'c')->willReturn($query);
    $controller = new GmStorylineBuilderController(
      $this->createMock(StorylineManagerService::class),
      $this->createMock(StorylineAuthoringDraftService::class),
      $rooms,
      $dungeons,
      $this->createMock(CanonicalDefinitionService::class),
      $this->createMock(\Drupal\Core\Access\CsrfTokenGenerator::class),
      $this->createMock(GeneratedImageRepository::class),
      $database,
    );
    $actors = (new \ReflectionMethod($controller, 'placedActorGraphRows'))->invoke($controller, ['objects' => [
      'dungeons' => ['generation_specs' => [['dungeon_id' => 'site']]],
    ]]);
    $this->assertSame('/sites/default/files/generated-images/canonical-swarm.webp', $actors[0]['portrait_url']);
  }

  private function placement(string $id, string $name): array {
    return [
      'definition_ref' => ['family' => 'actor', 'definition_id' => $id],
      'definition_snapshot' => ['payload' => [
        'display_name' => $name, 'state_data' => ['class' => 'creature'],
      ]],
    ];
  }

}
