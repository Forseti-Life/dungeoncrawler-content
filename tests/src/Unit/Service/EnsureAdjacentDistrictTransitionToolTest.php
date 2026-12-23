<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DistrictInstantiationService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\EnsureAdjacentDistrictTransitionTool;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;

/**
 * Tests adjacent-level district creation and paired stair transitions.
 *
 * @group dungeoncrawler_content
 */
final class EnsureAdjacentDistrictTransitionToolTest extends UnitTestCase {

  /**
   * @dataProvider adjacentLevels
   */
  public function testCreatesAdjacentDistrictAndPairedTransition(int $current_level, int $target_level): void {
    $fixture = $this->fixture([
      'current_level' => $current_level,
      'target_level' => $target_level,
    ]);
    $result = $fixture['tool']->execute($fixture['arguments'], $fixture['context']);

    $this->assertSame('adjacent_district_transition_ensured', $result['state']);
    $this->assertTrue($result['created']);
    $this->assertSame('new-district-draft', $result['other_district_draft_id']);
    $this->assertSame($target_level, $result['target_level_id']);
    $this->assertSame('paired_stair_room_versions_created', $result['paired_transition']['state']);
    $this->assertSame($fixture['h3_cells'], $result['paired_transition']['h3_cells']);
    $this->assertCount(1, $fixture['state']->create_calls);
    $this->assertSame(
      [$fixture['parent'], 'absalom-context', 'Storyline Level ' . $target_level, 'Forseti', $target_level],
      $fixture['state']->create_calls[0]
    );

    $upper_draft = $target_level > $current_level ? 'new-district-draft' : 'current-draft';
    $lower_draft = $target_level > $current_level ? 'current-draft' : 'new-district-draft';
    $this->assertBaseProfile($fixture, $upper_draft, 0);
    $this->assertBaseProfile($fixture, $lower_draft, 20);

    $this->assertCount(1, $fixture['state']->connector_batches);
    $connectors = $fixture['state']->connector_batches[0];
    $this->assertCount(2, $connectors);
    $upper_level = max($current_level, $target_level);
    $lower_level = min($current_level, $target_level);
    $this->assertSame($upper_level, $connectors[0]['from_level_id']);
    $this->assertSame($lower_level, $connectors[0]['to_level_id']);
    $this->assertSame($lower_level, $connectors[1]['from_level_id']);
    $this->assertSame($upper_level, $connectors[1]['to_level_id']);
    $this->assertSame('new-district-dungeon', $connectors[0]['dungeon_id'] === 'new-district-dungeon' ? 'new-district-dungeon' : $connectors[1]['dungeon_id']);
    foreach ($connectors as $connector) {
      $this->assertSame('stairs', $connector['kind']);
      $this->assertSame('one_way', $connector['direction']);
      $this->assertSame($fixture['h3_cells'][2], $connector['from_h3_index_res14']);
      $this->assertSame($fixture['h3_cells'][2], $connector['to_h3_index_res14']);
    }
    $this->assertSame(['connector-down', 'connector-up'], $result['paired_transition']['connector_ids']);
  }

  public static function adjacentLevels(): array {
    return [
      'up one level' => [0, 1],
      'down one level' => [0, -1],
      'up from underground' => [-1, 0],
    ];
  }

  public function testReusesExistingAdjacentDistrictAndAccessibleDraft(): void {
    $fixture = $this->fixture([
      'catalog' => [[
        'dungeon_id' => 'adjacent-dungeon',
        'world_id' => 'Forseti',
        'level_id' => 1,
        'h3_cell' => $this->parentCell(),
        'map_context_id' => 'absalom-context',
        'status' => 'published',
      ]],
      'latest_accessible' => 'existing-adjacent-draft',
    ]);
    $result = $fixture['tool']->execute($fixture['arguments'], $fixture['context']);

    $this->assertFalse($result['created']);
    $this->assertSame('existing-adjacent-draft', $result['other_district_draft_id']);
    $this->assertSame([], $fixture['state']->create_calls);
    $this->assertSame([], $fixture['state']->fallback_create_calls);
    $this->assertCount(1, $fixture['state']->connector_batches);
  }

  public function testCreatesDraftForExistingDistrictWithoutAccessibleDraft(): void {
    $fixture = $this->fixture([
      'catalog' => [[
        'dungeon_id' => 'adjacent-dungeon',
        'world_id' => 'Forseti',
        'level_id' => 1,
        'h3_cell' => $this->parentCell(),
        'map_context_id' => 'absalom-context',
        'status' => 'published',
      ]],
      'latest_accessible' => NULL,
    ]);
    $result = $fixture['tool']->execute($fixture['arguments'], $fixture['context']);

    $this->assertFalse($result['created']);
    $this->assertSame('created-existing-draft', $result['other_district_draft_id']);
    $this->assertSame(['adjacent-dungeon'], $fixture['state']->fallback_create_calls);
    $this->assertSame([], $fixture['state']->create_calls);
  }

  public function testForwardsNamePurposeAndExplicitH3Path(): void {
    $fixture = $this->fixture([
      'custom_h3_cells' => TRUE,
    ]);
    $custom = $fixture['custom_h3_cells'];
    $options = array_merge($fixture['arguments'], [
      'name' => 'Lower Vault',
      'purpose' => 'Route into the vault.',
      'h3_cells' => $custom,
    ]);
    $result = $fixture['tool']->execute($options, $fixture['context']);

    $this->assertSame($custom, $result['paired_transition']['h3_cells']);
    $this->assertSame('Lower Vault', $fixture['state']->create_calls[0][2]);
    $this->assertSame('Route into the vault.', $fixture['state']->apply_operations[0][0]['value']['purpose']);
    $this->assertSame('chapter-1', $fixture['state']->apply_operations[0][0]['value']['chapter_id']);
  }

  public function testRejectsNonAdjacentTargetLevel(): void {
    $fixture = $this->fixture(['target_level' => 2]);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('adjacent_district_level_invalid');
    $fixture['tool']->execute($fixture['arguments'], $fixture['context']);
  }

  public function testRejectsMissingCurrentLevelId(): void {
    $fixture = $this->fixture(['omit_current_level' => TRUE]);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('adjacent_district_level_invalid');
    $fixture['tool']->execute($fixture['arguments'], $fixture['context']);
  }

  /**
   * @dataProvider missingLocationKeys
   */
  public function testRejectsMissingLocationMetadata(string $key): void {
    $fixture = $this->fixture(['omit_metadata_key' => $key]);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('adjacent_district_location_missing');
    $fixture['tool']->execute($fixture['arguments'], $fixture['context']);
  }

  public static function missingLocationKeys(): array {
    return [
      'world_id' => ['world_id'],
      'map_context_id' => ['map_context_id'],
      'h3_origin' => ['h3_origin'],
    ];
  }

  public function testRejectsAmbiguousAdjacentDistrictCatalog(): void {
    $match = [
      'world_id' => 'Forseti',
      'level_id' => 1,
      'h3_cell' => $this->parentCell(),
      'map_context_id' => 'absalom-context',
    ];
    $fixture = $this->fixture([
      'catalog' => [
        ['dungeon_id' => 'adjacent-a'] + $match,
        ['dungeon_id' => 'adjacent-b'] + $match,
      ],
    ]);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('adjacent_district_ambiguous:1');
    $fixture['tool']->execute($fixture['arguments'], $fixture['context']);
  }

  /**
   * @dataProvider invalidStorylineParents
   */
  public function testRejectsMissingOrMultipleEditingStorylineParents(array $parents): void {
    $fixture = $this->fixture(['storyline_parents' => $parents]);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('adjacent_district_storyline_context_invalid');
    $fixture['tool']->execute($fixture['arguments'], $fixture['context']);
  }

  public static function invalidStorylineParents(): array {
    return [
      'none' => [[]],
      'none editing' => [[['draft_id' => 'story-draft', 'status' => 'published']]],
      'multiple editing' => [[
        ['draft_id' => 'story-a', 'status' => 'editing'],
        ['draft_id' => 'story-b', 'status' => 'editing'],
      ]],
    ];
  }

  public function testRejectsMissingAdjacentDistrictDraft(): void {
    $fixture = $this->fixture([
      'catalog' => [[
        'dungeon_id' => 'adjacent-dungeon',
        'world_id' => 'Forseti',
        'level_id' => 1,
        'h3_cell' => $this->parentCell(),
        'map_context_id' => 'absalom-context',
      ]],
      'latest_accessible' => NULL,
      'fallback_create_empty' => TRUE,
    ]);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('adjacent_district_draft_missing');
    $fixture['tool']->execute($fixture['arguments'], $fixture['context']);
  }

  private function assertBaseProfile(array $fixture, string $draft_id, int $first_elevation): void {
    $commands = $fixture['state']->commands[$draft_id] ?? [];
    $this->assertCount(5, $commands);
    $local_hexes = array_map(
      static fn(string $cell): array => H3SpatialHelper::h3CellOffset($fixture['anchor'], $cell),
      $fixture['h3_cells']
    );
    foreach ($commands as $index => $command) {
      $this->assertSame('set_district_hex_properties', $command['type']);
      $this->assertSame('', $command['payload']['placement_id']);
      $this->assertSame($local_hexes[$index]['q'], $command['payload']['q']);
      $this->assertSame($local_hexes[$index]['r'], $command['payload']['r']);
      $this->assertSame('stairs', $command['payload']['changes']['terrain_type']);
      $this->assertSame($first_elevation - (5 * $index), $command['payload']['changes']['elevation_ft']);
    }
  }

  /**
   * Builds a fixture around the current district GM tool context.
   *
   * @return array<string, mixed>
   */
  private function fixture(array $options = []): array {
    $initial = H3SpatialHelper::latLngToH3Index(64.75, -147.35, H3SpatialHelper::TACTICAL_RESOLUTION);
    $parent = H3SpatialHelper::h3CellParent($initial, H3SpatialHelper::DISTRICT_RESOLUTION);
    $centre = H3SpatialHelper::h3CellCenter($parent);
    $origin = ['latitude' => $centre['latitude'], 'longitude' => $centre['longitude']];
    $anchor = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
    $current_level = $options['current_level'] ?? 0;
    $target_level = $options['target_level'] ?? ($current_level + 1);
    $state = new \stdClass();
    $state->commands = [];
    $state->create_calls = [];
    $state->fallback_create_calls = [];
    $state->apply_operations = [];
    $state->connector_batches = [];
    $state->connector_ids = [];

    $current_metadata = [
      'world_id' => 'Forseti',
      'level_id' => $current_level,
      'map_context_id' => 'absalom-context',
      'h3_origin' => $origin,
    ];
    if (!empty($options['omit_current_level'])) {
      unset($current_metadata['level_id']);
    }
    if (!empty($options['omit_metadata_key'])) {
      unset($current_metadata[$options['omit_metadata_key']]);
    }
    $drafts = [
      'current-draft' => [
        'draft_id' => 'current-draft',
        'revision' => 3,
        'status' => 'active',
        'dungeon' => [
          'dungeon_id' => 'current-dungeon',
          'kind' => 'district',
          'metadata' => $current_metadata,
        ],
      ],
    ];
    if (!empty($options['latest_accessible'])) {
      $drafts[$options['latest_accessible']] = $this->adjacentDraft(
        $options['latest_accessible'],
        'adjacent-dungeon',
        $target_level,
        $origin
      );
    }

    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturnCallback(
      static function (string $draft_id) use (&$drafts): array {
        if (!isset($drafts[$draft_id])) {
          throw new \OutOfBoundsException('draft_not_found:' . $draft_id);
        }
        return $drafts[$draft_id];
      }
    );
    $editor->method('describe')->willReturnCallback(
      static function (string $draft_id) use (&$drafts): array {
        $origin = $drafts[$draft_id]['dungeon']['metadata']['h3_origin'];
        $index = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
        $base_hexes = array_map(
          static fn(string $cell): array => H3SpatialHelper::h3CellOffset($index, $cell) + [
            'terrain_type' => 'wall',
            'elevation_ft' => 0,
          ],
          H3SpatialHelper::districtTacticalCells($index)
        );
        return [
          'revision' => (int) $drafts[$draft_id]['revision'],
          'placements' => [],
          'occupancy' => [],
          'base_hexes' => $base_hexes,
        ];
      }
    );
    $editor->method('applyCommand')->willReturnCallback(
      static function (string $draft_id, array $command) use (&$drafts, $state): array {
        $state->commands[$draft_id][] = $command;
        $drafts[$draft_id]['revision'] = (int) $drafts[$draft_id]['revision'] + 1;
        return ['result_revision' => $drafts[$draft_id]['revision']];
      }
    );
    $editor->method('districtLocationCatalog')->willReturn($options['catalog'] ?? []);
    $editor->method('storylineParents')->willReturn(
      $options['storyline_parents'] ?? [['draft_id' => 'story-draft', 'status' => 'editing']]
    );
    $editor->method('latestAccessibleDraftId')->willReturn($options['latest_accessible'] ?? NULL);
    $editor->method('createDraft')->willReturnCallback(
      static function (string $dungeon_id) use (&$drafts, $state, $options, $target_level, $origin): array {
        $state->fallback_create_calls[] = $dungeon_id;
        if (!empty($options['fallback_create_empty'])) {
          return [];
        }
        $draft = [
          'draft_id' => 'created-existing-draft',
          'revision' => 1,
          'status' => 'active',
          'dungeon' => [
            'dungeon_id' => $dungeon_id,
            'kind' => 'district',
            'metadata' => [
              'world_id' => 'Forseti',
              'level_id' => $target_level,
              'map_context_id' => 'absalom-context',
              'h3_origin' => $origin,
            ],
          ],
        ];
        $drafts['created-existing-draft'] = $draft;
        return $draft;
      }
    );
    $editor->method('createLocatedDistrictDraft')->willReturnCallback(
      static function (string $cell, string $context, string $name, string $world_id, int $level_id) use (&$drafts, $state): array {
        $state->create_calls[] = [$cell, $context, $name, $world_id, $level_id];
        $centre = H3SpatialHelper::h3CellCenter($cell);
        $draft = [
          'draft_id' => 'new-district-draft',
          'revision' => 1,
          'status' => 'active',
          'dungeon' => [
            'dungeon_id' => 'new-district-dungeon',
            'kind' => 'district',
            'metadata' => [
              'world_id' => $world_id,
              'level_id' => $level_id,
              'map_context_id' => $context,
              'h3_origin' => ['latitude' => $centre['latitude'], 'longitude' => $centre['longitude']],
            ],
          ],
        ];
        $drafts['new-district-draft'] = $draft;
        return $draft;
      }
    );

    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $storylines->method('getDraft')->willReturn([
      'draft_id' => 'story-draft',
      'revision' => 7,
      'status' => 'editing',
      'payload' => [
        'process_flow' => [
          'chapters' => [['chapter_id' => 'chapter-1']],
        ],
      ],
    ]);
    $storylines->method('planDraftOperations')->willReturn(['has_changes' => TRUE, 'result_revision' => 8]);
    $storylines->method('applyDraftOperations')->willReturnCallback(
      static function (string $storyline_id, int $revision, string $operation_id, array $operations) use ($state): array {
        $state->apply_operations[] = $operations;
        return ['result_revision' => $revision + 1];
      }
    );

    $transaction = new class {
      public function rollBack(): void {}
    };
    $database = $this->createMock(Connection::class);
    $database->method('startTransaction')->willReturn($transaction);

    $uuid_counter = 0;
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturnCallback(static function () use (&$uuid_counter): string {
      return sprintf('uuid-%04d', ++$uuid_counter);
    });

    $districts = new DistrictInstantiationService($database, $editor, $storylines, $uuid);
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $connectors = $this->createMock(ConnectorDefinitionService::class);
    $connectors->method('saveCanonicalConnectors')->willReturnCallback(
      static function (array $payloads) use ($state): array {
        $state->connector_batches[] = $payloads;
        $state->connector_ids = ['connector-down', 'connector-up'];
        return $state->connector_ids;
      }
    );
    $tool = new EnsureAdjacentDistrictTransitionTool($districts, $storylines, $rooms, $connectors, $uuid);
    $context = new DungeonEditorGmToolContext(
      'current-draft',
      'editing',
      $editor,
      $this->createMock(CanonicalDefinitionService::class)
    );
    $h3_cells = [];
    if (!empty($options['custom_h3_cells'])) {
      for ($q = 5; $q < 10; $q++) {
        $cell = H3SpatialHelper::h3CellAtOffset($anchor, $q, 0);
        $this->assertSame($parent, H3SpatialHelper::h3CellParent($cell, H3SpatialHelper::DISTRICT_RESOLUTION));
        $h3_cells[] = $cell;
      }
    }
    else {
      for ($r = 0; $r < 5; $r++) {
        $cell = H3SpatialHelper::h3CellAtOffset($anchor, 0, $r);
        $this->assertSame($parent, H3SpatialHelper::h3CellParent($cell, H3SpatialHelper::DISTRICT_RESOLUTION));
        $h3_cells[] = $cell;
      }
    }
    return [
      'tool' => $tool,
      'context' => $context,
      'state' => $state,
      'arguments' => ['target_level_id' => $target_level],
      'parent' => $parent,
      'anchor' => $anchor,
      'h3_cells' => $h3_cells,
      'custom_h3_cells' => $h3_cells,
    ];
  }

  private function adjacentDraft(string $draft_id, string $dungeon_id, int $level_id, array $origin): array {
    return [
      'draft_id' => $draft_id,
      'revision' => 2,
      'status' => 'active',
      'dungeon' => [
        'dungeon_id' => $dungeon_id,
        'kind' => 'district',
        'metadata' => [
          'world_id' => 'Forseti',
          'level_id' => $level_id,
          'map_context_id' => 'absalom-context',
          'h3_origin' => $origin,
        ],
      ],
    ];
  }

  private function parentCell(): string {
    $initial = H3SpatialHelper::latLngToH3Index(64.75, -147.35, H3SpatialHelper::TACTICAL_RESOLUTION);
    return H3SpatialHelper::h3CellParent($initial, H3SpatialHelper::DISTRICT_RESOLUTION);
  }

}
