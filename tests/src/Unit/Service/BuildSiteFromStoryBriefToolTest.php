<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonValidationTroubleshootingGuide;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorCanonicalGenerationPlanService;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\BuildSiteFromStoryBriefTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\EnsureAdjacentDistrictTransitionTool;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests that a story's site is built in steps from saved state.
 *
 * @group dungeoncrawler_content
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\BuildSiteFromStoryBriefTool
 */
class BuildSiteFromStoryBriefToolTest extends UnitTestCase {

  /**
   * Missing rooms are built first; nothing is laid out until they exist.
   *
   * @dataProvider siteKinds
   */
  public function testBuildsTheRoomsTheStoryNamesBeforeLayingOut(string $kind): void {
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $rooms->method('isPublished')->willReturnCallback(static fn(string $id): bool => $id === 'cave-mouth');
    $rooms->expects($this->once())->method('build')->with(
      'warren',
      $this->callback(static fn(array $arguments): bool => str_contains($arguments['prompt'], 'Narrow tunnels.')
        && str_contains($arguments['prompt'], 'Skrix') && $arguments['min_hexes'] === 16),
      // The last room of the site has no exit.
      0,
      "Built for the storyline 'The Clan's Blight'.",
    );
    $generation = $this->createMock(EditorCanonicalGenerationPlanService::class);
    $generation->expects($this->once())->method('generateDungeonLayout')->with(
      $this->callback(static fn(array $arguments): bool => $arguments['required_room_ids'] === ['cave-mouth', 'warren']
        && $arguments['room_count'] === 2 && $arguments['publication_ready'] === TRUE
        && str_contains($arguments['prompt'], 'cave-mouth')),
    )->willReturn(['command_plan' => ['steps' => [
      ['command_type' => 'place_room', 'payload' => ['room_id' => 'cave-mouth']],
      ['command_type' => 'place_room', 'payload' => ['room_id' => 'warren']],
    ]]]);
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturn(['draft_id' => 'd1', 'revision' => 3, 'dungeon' => ['dungeon_id' => 'kobold-caves', 'kind' => $kind, 'room_placements' => []]]);
    $applied = [];
    $editor->method('applyCommand')->willReturnCallback(function (string $draft_id, array $command) use (&$applied): array {
      $applied[] = [$command['type'], $command['expected_revision']];
      return ['draft' => ['revision' => $command['expected_revision'] + 1]];
    });
    $editor->method('validateDraft')->willReturn(['is_valid' => TRUE, 'counts' => ['error' => 0, 'warning' => 0, 'info' => 0]]);
    $editor->method('roomLibrary')->willReturn([
      ['room_id' => 'cave-mouth', 'exit_port_count' => 1],
      ['room_id' => 'warren', 'exit_port_count' => 0],
    ]);

    $result = $this->tool($this->brief(['cave-mouth', 'warren']), $rooms, $generation)->execute(['expected_revision' => 3], $this->context($editor));

    $this->assertSame(['warren'], $result['rooms_built_now']);
    $this->assertSame('laid_out', $result['state']);
    $this->assertSame([['place_room', 3], ['place_room', 4]], $applied);
    $this->assertSame(5, $result['revision']);
  }

  /**
   * A site larger than one layout can hold is refused before anything runs.
   */
  public function testRefusesASiteLargerThanOneLayout(): void {
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $rooms->expects($this->never())->method('build');
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturn(['draft_id' => 'd1', 'revision' => 3, 'dungeon' => ['dungeon_id' => 'kobold-caves', 'room_placements' => []]]);

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage("puts 31 rooms in 'kobold-caves'; one site can be laid out with at most 30");
    $ids = array_map(static fn(int $number): string => 'room-' . $number, range(1, 31));
    $this->tool($this->brief($ids), $rooms, $this->createMock(EditorCanonicalGenerationPlanService::class))
      ->execute(['expected_revision' => 3], $this->context($editor));
  }

  public static function siteKinds(): array {
    return [['dungeon'], ['district']];
  }

  /**
   * @dataProvider streetGuidanceCases
   */
  public function testMissingStoryRoomGuidanceMatchesAvailableGround(array $placements, string $tool): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('validateDraft')->willReturn(['findings' => [[
      'severity' => 'error',
      'code' => 'story_room_not_placed',
      'message' => 'Story room not placed: cave-mouth.',
    ]]]);
    $editor->method('describe')->willReturn(['kind' => 'district', 'placements' => $placements]);
    $editor->method('roomLibrary')->willReturn([['room_id' => 'cave-mouth']]);

    $packet = DungeonValidationTroubleshootingGuide::packet($this->context($editor));
    $this->assertSame($tool, $packet['required_tool']);
  }

  public function testSurfaceCompileFindingOrdersGeometryRepairBeforePublication(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('validateDraft')->willReturn(['findings' => [[
      'severity' => 'error',
      'code' => 'district_surface_compile_failed',
      'message' => 'District surface compilation failed: district_surface_h3_identity_invalid.',
    ]]]);
    $editor->method('describe')->willReturn(['kind' => 'district', 'placements' => []]);

    $packet = DungeonValidationTroubleshootingGuide::packet($this->context($editor));

    $this->assertSame('surface_geometry_repair', $packet['workflow']);
    $this->assertSame('plan_dungeon_commands', $packet['required_tool']);
    $this->assertStringContainsString('Move or resize', $packet['prerequisites'][1]);
  }

  public function testStaleSurfaceFindingRequiresCompileAndRoomClearBeforePublish(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('validateDraft')->willReturn(['findings' => [[
      'severity' => 'error',
      'code' => 'district_surface_not_published',
      'message' => 'District draft changes are not in the published campaign surface.',
    ]]]);
    $editor->method('describe')->willReturn(['kind' => 'district', 'placements' => []]);

    $packet = DungeonValidationTroubleshootingGuide::packet($this->context($editor));

    $this->assertSame('surface_publication_gate', $packet['workflow']);
    $this->assertSame('publish_dungeon_version', $packet['required_tool']);
    $this->assertStringContainsString('placed-room', implode(' ', $packet['prerequisites']));
  }

  public static function streetGuidanceCases(): array {
    return [
      [[], 'plan_dungeon_commands'],
      [[['room' => ['room_type' => 'street']]], 'plan_district_building'],
    ];
  }

  private function tool(array $brief, CanonicalRoomBuildService $rooms, EditorCanonicalGenerationPlanService $generation, ?EnsureAdjacentDistrictTransitionTool $vertical = NULL): BuildSiteFromStoryBriefTool {
    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $storylines->method('storyBriefs')->with('dungeon', 'kobold-caves')->willReturn($brief);
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('00000000-0000-4000-8000-000000000000');
    return new BuildSiteFromStoryBriefTool($storylines, $rooms, $generation, $uuid, $vertical);
  }

  /**
   * Requested adjacent openings run after layout and report the final revision.
   */
  public function testMaterializesRequestedAdjacentLevelOpeningsAfterLayout(): void {
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $rooms->method('isPublished')->willReturn(TRUE);
    $generation = $this->createMock(EditorCanonicalGenerationPlanService::class);
    $generation->expects($this->once())->method('generateDungeonLayout')->willReturn(['command_plan' => ['steps' => [
      ['command_type' => 'place_room', 'payload' => ['room_id' => 'cave-mouth']],
    ]]]);
    $revision = 3;
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturnCallback(static function () use (&$revision): array {
      return ['draft_id' => 'd1', 'revision' => $revision, 'dungeon' => [
        'dungeon_id' => 'kobold-caves',
        'kind' => 'district',
        'metadata' => ['level_id' => 0],
        'room_placements' => [],
      ]];
    });
    $editor->method('applyCommand')->willReturnCallback(static function (string $draft_id, array $command) use (&$revision): array {
      $revision = $command['expected_revision'] + 1;
      return ['draft' => ['revision' => $revision]];
    });
    $editor->method('roomLibrary')->willReturn([['room_id' => 'cave-mouth', 'exit_port_count' => 0]]);
    $editor->expects($this->once())->method('validateDraft')->with('d1', 'publication')->willReturn([
      'is_valid' => TRUE,
      'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
    ]);
    $vertical = $this->getMockBuilder(EnsureAdjacentDistrictTransitionTool::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['execute'])
      ->getMock();
    $targets = [];
    $vertical->expects($this->exactly(2))->method('execute')->willReturnCallback(
      static function (array $arguments) use (&$targets, &$revision): array {
        $targets[] = [$arguments['target_level_id'], $arguments['name']];
        $revision += 5;
        return [
          'state' => 'adjacent_district_transition_ensured',
          'created' => $arguments['target_level_id'] === 1,
          'other_district_draft_id' => 'other-' . $arguments['target_level_id'],
          'target_level_id' => $arguments['target_level_id'],
          'paired_transition' => [
            'connector_ids' => ['connector-' . $arguments['target_level_id']],
            'upper' => ['applied_command_plan' => ['final_revision' => $revision]],
            'lower' => ['applied_command_plan' => ['final_revision' => 9]],
          ],
        ];
      },
    );

    $result = $this->tool($this->brief(['cave-mouth']), $rooms, $generation, $vertical)->execute([
      'expected_revision' => 3,
      'level_openings' => ['above', 'below'],
    ], $this->context($editor));

    $this->assertSame('laid_out', $result['state']);
    $this->assertSame(4 + 10, $result['final_revision']);
    $this->assertSame(4 + 10, $result['revision']);
    $this->assertSame([1, -1], array_column($targets, 0));
    $this->assertSame("The Clan's Blight — Above level", $targets[0][1]);
    $this->assertSame(['above', 'below'], $result['level_openings']['requested']);
    $transitions = $result['level_openings']['transitions'];
    $this->assertCount(2, $transitions);
    $this->assertTrue($transitions[0]['created']);
    $this->assertSame('other-1', $transitions[0]['other_district_draft_id']);
    $this->assertSame(['connector-1'], $transitions[0]['connector_ids']);
    $this->assertSame(9, $transitions[0]['upper_final_revision']);
    $this->assertFalse($transitions[1]['created']);
    $this->assertSame(-1, $transitions[1]['target_level_id']);
  }

  /**
   * Re-running an already placed site still ensures requested openings.
   */
  public function testMaterializesOpeningsWhenRoomsAreAlreadyPlaced(): void {
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $rooms->method('isPublished')->willReturn(TRUE);
    $generation = $this->createMock(EditorCanonicalGenerationPlanService::class);
    $generation->expects($this->never())->method('generateDungeonLayout');
    $revision = 7;
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturnCallback(static function () use (&$revision): array {
      return ['draft_id' => 'd1', 'revision' => $revision, 'dungeon' => [
        'dungeon_id' => 'kobold-caves',
        'kind' => 'district',
        'metadata' => ['level_id' => 2],
        'room_placements' => [['room_id' => 'cave-mouth']],
      ]];
    });
    $editor->method('roomLibrary')->willReturn([['room_id' => 'cave-mouth', 'exit_port_count' => 0]]);
    $editor->expects($this->once())->method('validateDraft')->willReturn([
      'is_valid' => TRUE,
      'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
    ]);
    $vertical = $this->getMockBuilder(EnsureAdjacentDistrictTransitionTool::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['execute'])
      ->getMock();
    $vertical->expects($this->once())->method('execute')->with(
      $this->callback(static fn(array $arguments): bool => $arguments['target_level_id'] === 3),
      $this->anything(),
    )->willReturnCallback(static function () use (&$revision): array {
      $revision = 8;
      return [
        'state' => 'adjacent_district_transition_ensured',
        'created' => TRUE,
        'other_district_draft_id' => 'd3',
        'paired_transition' => ['connector_ids' => ['c3']],
      ];
    });

    $result = $this->tool($this->brief(['cave-mouth']), $rooms, $generation, $vertical)->execute([
      'expected_revision' => 7,
      'level_openings' => ['up'],
    ], $this->context($editor));

    $this->assertSame('laid_out', $result['state']);
    $this->assertSame(8, $result['final_revision']);
    $this->assertSame(['above'], $result['level_openings']['requested']);
    $this->assertSame(3, $result['level_openings']['transitions'][0]['target_level_id']);
  }

  public function testRejectsOpeningsWithoutAdjacentDistrictServices(): void {
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $rooms->expects($this->never())->method('build');
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturn(['draft_id' => 'd1', 'revision' => 3, 'dungeon' => [
      'dungeon_id' => 'kobold-caves',
      'kind' => 'district',
      'metadata' => ['level_id' => 0],
      'room_placements' => [],
    ]]);

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('level_openings_require_adjacent_district_services');
    $this->tool($this->brief(['cave-mouth']), $rooms, $this->createMock(EditorCanonicalGenerationPlanService::class))
      ->execute(['expected_revision' => 3, 'level_openings' => ['above']], $this->context($editor));
  }

  public function testRejectsUnknownLevelOpeningNames(): void {
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $rooms->expects($this->never())->method('build');
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturn(['draft_id' => 'd1', 'revision' => 3, 'dungeon' => [
      'dungeon_id' => 'kobold-caves',
      'kind' => 'district',
      'metadata' => ['level_id' => 0],
      'room_placements' => [],
    ]]);

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('level_opening_invalid:sideways');
    $this->tool($this->brief(['cave-mouth']), $rooms, $this->createMock(EditorCanonicalGenerationPlanService::class))
      ->execute(['expected_revision' => 3, 'level_openings' => ['sideways']], $this->context($editor));
  }

  /**
   * Existing rooms that cannot chain into one path are refused by name.
   */
  public function testRefusesRoomsThatCannotFormOnePath(): void {
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $rooms->method('isPublished')->willReturn(TRUE);
    $generation = $this->createMock(EditorCanonicalGenerationPlanService::class);
    $generation->expects($this->never())->method('generateDungeonLayout');
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturn(['draft_id' => 'd1', 'revision' => 3, 'dungeon' => ['dungeon_id' => 'kobold-caves', 'room_placements' => []]]);
    $editor->method('roomLibrary')->willReturn([
      ['room_id' => 'cave-mouth', 'exit_port_count' => 2],
      ['room_id' => 'warren', 'exit_port_count' => 1],
    ]);

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessageMatches('/^story_site_not_a_path: .*Rooms without an exit: none\. Rooms with more than one exit: cave-mouth \(2 exits\)\./');
    $this->tool($this->brief(['cave-mouth', 'warren']), $rooms, $generation)->execute(['expected_revision' => 3], $this->context($editor));
  }


  /**
   * Rooms built this turn are visible in the layout library without a reload.
   */
  public function testInvalidatesCachedRoomLibraryAfterBuildingRooms(): void {
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $rooms->method('isPublished')->willReturnCallback(static fn(string $id): bool => $id === 'cave-mouth');
    $rooms->expects($this->once())->method('build')->with('warren', $this->anything(), 0, "Built for the storyline 'The Clan's Blight'.");
    $generation = $this->createMock(EditorCanonicalGenerationPlanService::class);
    $generation->expects($this->once())->method('generateDungeonLayout')->with(
      $this->callback(static fn(array $arguments): bool => $arguments['required_room_ids'] === ['cave-mouth', 'warren']
        && $arguments['room_count'] === 2),
    )->willReturn(['command_plan' => ['steps' => [
      ['command_type' => 'place_room', 'payload' => ['room_id' => 'cave-mouth']],
      ['command_type' => 'place_room', 'payload' => ['room_id' => 'warren']],
    ]]]);
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturn(['draft_id' => 'd1', 'revision' => 3, 'dungeon' => ['dungeon_id' => 'kobold-caves', 'room_placements' => []]]);
    $editor->method('validateDraft')->willReturn(['is_valid' => TRUE, 'counts' => ['error' => 0, 'warning' => 0, 'info' => 0]]);
    $editor->method('applyCommand')->willReturnCallback(static fn(string $draft_id, array $command): array => ['draft' => ['revision' => $command['expected_revision'] + 1]]);
    $library = [
      [['room_id' => 'cave-mouth', 'exit_port_count' => 1]],
      [['room_id' => 'cave-mouth', 'exit_port_count' => 1], ['room_id' => 'warren', 'exit_port_count' => 0]],
    ];
    $editor->method('roomLibrary')->willReturnCallback(static function () use (&$library): array {
      return array_shift($library);
    });
    $context = $this->context($editor);
    $this->assertCount(1, $context->roomLibrary());

    $result = $this->tool($this->brief(['cave-mouth', 'warren']), $rooms, $generation)->execute(['expected_revision' => 3], $context);

    $this->assertSame('laid_out', $result['state']);
    $this->assertSame(['warren'], $result['rooms_built_now']);
  }

  public function testForwardsOptionalSiteGenerationOptions(): void {
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $rooms->method('isPublished')->willReturn(TRUE);
    $generation = $this->createMock(EditorCanonicalGenerationPlanService::class);
    $generation->expects($this->once())->method('generateDungeonLayout')->with(
      $this->callback(static fn(array $arguments): bool =>
        $arguments['room_count'] === 3
        && $arguments['seed'] === 42
        && $arguments['link_kind'] === 'hallway'
        && $arguments['link_direction'] === 'one_way'
        && $arguments['default_state'] === 'open'
        && str_contains($arguments['prompt'], 'Keep the market central.')
      ),
    )->willReturn(['command_plan' => ['steps' => []]]);
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturn([
      'draft_id' => 'd1',
      'revision' => 3,
      'dungeon' => ['dungeon_id' => 'kobold-caves', 'room_placements' => []],
    ]);
    $editor->method('validateDraft')->willReturn([
      'is_valid' => TRUE,
      'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
    ]);
    $editor->method('roomLibrary')->willReturn([
      ['room_id' => 'cave-mouth', 'exit_port_count' => 1],
      ['room_id' => 'warren', 'exit_port_count' => 0],
    ]);

    $this->tool(
      $this->brief(['cave-mouth', 'warren']),
      $rooms,
      $generation,
    )->execute([
      'expected_revision' => 3,
      'prompt' => 'Keep the market central.',
      'room_count' => 3,
      'seed' => 42,
      'link_kind' => 'hallway',
      'link_direction' => 'one_way',
      'default_state' => 'open',
    ], $this->context($editor));
  }

  /**
   * The selected theme is passed through and omitted when no theme was chosen.
   *
   * @dataProvider themeArguments
   */
  public function testForwardsSelectedThemeToLayout(array $arguments, bool $expected_forwarded): void {
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $rooms->method('isPublished')->willReturn(TRUE);
    $generation = $this->createMock(EditorCanonicalGenerationPlanService::class);
    $generation->expects($this->once())->method('generateDungeonLayout')->with(
      $this->callback(static fn(array $layout): bool => array_key_exists('theme', $layout) === $expected_forwarded
        && (!$expected_forwarded || $layout['theme'] === 'crypt')),
    )->willReturn(['command_plan' => ['steps' => [
      ['command_type' => 'place_room', 'payload' => ['room_id' => 'cave-mouth']],
    ]]]);
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturn(['draft_id' => 'd1', 'revision' => 3, 'dungeon' => ['dungeon_id' => 'kobold-caves', 'room_placements' => []]]);
    $editor->method('validateDraft')->willReturn(['is_valid' => TRUE, 'counts' => ['error' => 0, 'warning' => 0, 'info' => 0]]);
    $editor->method('applyCommand')->willReturn(['draft' => ['revision' => 4]]);
    $editor->method('roomLibrary')->willReturn([['room_id' => 'cave-mouth', 'exit_port_count' => 0]]);

    $this->tool($this->brief(['cave-mouth']), $rooms, $generation)->execute($arguments, $this->context($editor));
  }

  public static function themeArguments(): array {
    return [
      'selected theme' => [['expected_revision' => 3, 'theme' => ' crypt '], TRUE],
      'no selected theme' => [['expected_revision' => 3], FALSE],
      'empty selected theme' => [['expected_revision' => 3, 'theme' => ''], FALSE],
    ];
  }

  private function context(DungeonEditorService $editor): DungeonEditorGmToolContext {
    return new DungeonEditorGmToolContext('d1', 'editing', $editor, $this->createMock(CanonicalDefinitionService::class));
  }

  private function brief(array $room_ids): array {
    return ['kind' => 'dungeon', 'id' => 'kobold-caves', 'storylines' => [[
      'draft_id' => 's1',
      'title' => 'The Clan\'s Blight',
      'status' => 'editing',
      'revision' => 9,
      'premise' => 'A clan must leave its home.',
      'purpose' => 'The kobold cave system.',
      'entrance_room' => 'cave-mouth',
      'starting_cast_at_site' => [],
      'rooms' => array_map(static fn(string $id): array => [
        'room_id' => $id,
        'dungeon_id' => 'kobold-caves',
        'narrative' => 'Narrow tunnels.',
        'scene' => 'The Kobold Caves',
        'scene_summary' => 'The clan bargains or fights.',
        'tasks' => ['Clear or bargain for the caves.'],
        'objectives' => [],
        'starting_cast' => [['name' => 'Skrix', 'role' => 'kobold leader', 'attitude' => 'unfriendly']],
      ], $room_ids),
    ]]];
  }

}
