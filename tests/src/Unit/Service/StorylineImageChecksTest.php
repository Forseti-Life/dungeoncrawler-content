<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorDefinitionMirror;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CharacterCreationGmService;
use Drupal\dungeoncrawler_content\Service\EditorGm\ImageCheckProjection;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\InstitutionLibraryService;
use Drupal\dungeoncrawler_content\Service\ObjectImageTargetResolver;
use Drupal\dungeoncrawler_content\Service\ObjectImageValidationService;
use Drupal\dungeoncrawler_content\Service\QuestStructureValidatorService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\Tests\UnitTestCase;

/**
 * Integration tests for storyline image validation checks.
 *
 * @group dungeoncrawler_content
 */
class StorylineImageChecksTest extends UnitTestCase {

  public function testTaskAndObjectiveImageChecksPassWhenAllTargetsResolve(): void {
    $service = $this->service();
    $flow = $this->taskObjectiveFlow();
    $flow['scenes'][0]['room_ids'] = ['room-one'];
    $flow['tasks'][0]['quest_metadata']['rewards']['items'] = [['item_id' => 'item-rock']];
    $objects = $this->taskObjectiveObjects() + [
      'rooms' => ['generation_specs' => [[
        'room_id' => 'room-one',
        'dungeon_id' => '',
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-one',
      ]]],
    ];
    $this->attachImageValidation($service, $this->database([
      'dungeoncrawler_content_registry' => json_encode(['visual' => ['sprite_id' => '']]),
    ]), [
      'dungeoncrawler_content_rooms:room-one' => '/images/room-one.png',
      'dc_dungeon_sprites:item_item-rock' => '/images/item-rock.png',
    ]);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());

    $hierarchy = $this->hierarchy($service, $this->payload($flow, $objects));
    $task = $hierarchy['tasks'][0];
    $task_checks = array_column($task['validation_checks'], NULL, 'check_id');
    $task_image = $task_checks['image:task:task-rock'];
    $objective = $hierarchy['objectives'][0];
    $objective_checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $objective_image = $objective_checks['image:objective:objective-rock'];

    $this->assertSame('pass', $task_image['state']);
    $this->assertSame('image', $task_image['check_type']);
    $this->assertSame('creative', $task_image['resolution']);
    $this->assertSame('object_image_validation', $task_image['source']);
    $this->assertSame('image_editor', $task_image['route']);
    $this->assertFalse($task_image['blocks_publish']);
    $this->assertTrue($task_image['counts_toward_completion']);
    $this->assertNull($task_image['finding_code']);
    $this->assertSame(2, $task_image['evidence']['checked']);
    $this->assertSame(2, $task_image['evidence']['passed']);
    $this->assertSame(0, $task_image['evidence']['warned']);
    $this->assertSame([
      ['type' => 'room', 'id' => 'room-one', 'role' => 'scene_room', 'state' => 'pass'],
      ['type' => 'item', 'id' => 'item-rock', 'role' => 'target', 'state' => 'pass'],
    ], $this->targetSummary($task_image));
    $this->assertSame(100, $task['completion_percent']);
    $this->assertTrue($task['valid']);

    $this->assertSame('pass', $objective_image['state']);
    $this->assertSame(2, $objective_image['evidence']['checked']);
    $this->assertSame(100, $objective['completion_percent']);
    $this->assertTrue($objective['valid']);
    $this->assertSame([], $hierarchy['findings']);
    $this->assertTrue($hierarchy['valid']);
  }

  public function testTaskImageCheckWarnsWhenTargetImageIsMissing(): void {
    $service = $this->service();
    $flow = $this->taskObjectiveFlow();
    $flow['scenes'][0]['room_ids'] = ['room-one'];
    $flow['tasks'][0]['quest_metadata']['rewards']['items'] = [['item_id' => 'item-rock']];
    $objects = $this->taskObjectiveObjects() + [
      'rooms' => ['generation_specs' => [[
        'room_id' => 'room-one',
        'dungeon_id' => '',
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-one',
      ]]],
    ];
    $this->attachImageValidation($service, $this->database([
      'dungeoncrawler_content_registry' => json_encode(['visual' => ['sprite_id' => '']]),
    ]), [
      'dungeoncrawler_content_rooms:room-one' => '/images/room-one.png',
    ]);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());

    $hierarchy = $this->hierarchy($service, $this->payload($flow, $objects));
    $task = $hierarchy['tasks'][0];
    $task_checks = array_column($task['validation_checks'], NULL, 'check_id');
    $task_image = $task_checks['image:task:task-rock'];
    $objective = $hierarchy['objectives'][0];
    $objective_checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $objective_image = $objective_checks['image:objective:objective-rock'];

    $this->assertSame('warn', $task_image['state']);
    $this->assertFalse($task_image['blocks_publish']);
    $this->assertTrue($task_image['counts_toward_completion']);
    $this->assertSame('generated_image_missing', $task_image['finding_code']);
    $this->assertSame('creative', $task_image['resolution']);
    $this->assertSame(1, $task_image['evidence']['passed']);
    $this->assertSame(1, $task_image['evidence']['warned']);
    $this->assertStringContainsString('item:item-rock', $task_image['detail']);
    $this->assertSame(67, $task['completion_percent']);
    $this->assertTrue($task['valid']);
    $this->assertSame('warn', $objective_image['state']);
    $this->assertSame(67, $objective['completion_percent']);
    $this->assertTrue($objective['valid']);
    $this->assertSame([], $hierarchy['findings']);
    $this->assertTrue($hierarchy['valid']);
  }

  public function testTaskTargetWithMissingCanonicalDefinitionWarnsInsteadOfNa(): void {
    $service = $this->service();
    $flow = $this->taskObjectiveFlow();
    $flow['scenes'][0]['room_ids'] = ['room-one'];
    $flow['tasks'][0]['quest_metadata']['rewards']['items'] = [['item_id' => 'item-rock']];
    $objects = $this->taskObjectiveObjects() + [
      'rooms' => ['generation_specs' => [[
        'room_id' => 'room-one',
        'dungeon_id' => '',
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-one',
      ]]],
    ];
    $this->attachImageValidation($service, $this->database([]), [
      'dungeoncrawler_content_rooms:room-one' => '/images/room-one.png',
    ]);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());

    $hierarchy = $this->hierarchy($service, $this->payload($flow, $objects));
    $task = $hierarchy['tasks'][0];
    $checks = array_column($task['validation_checks'], NULL, 'check_id');
    $image = $checks['image:task:task-rock'];

    $this->assertSame('warn', $image['state']);
    $this->assertSame('warn', $this->targetSummary($image)[1]['state']);
    $this->assertSame(67, $task['completion_percent']);
    $this->assertTrue($task['valid']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testTaskAndObjectiveImageChecksAreNaWithoutVisualTargets(): void {
    $service = $this->service();
    $flow = [
      'chapters' => [['chapter_id' => 'chapter-one', 'title' => 'Chapter One', 'order' => 1]],
      'scenes' => [[
        'scene_id' => 'scene-one',
        'chapter_id' => 'chapter-one',
        'order' => 1,
        'title' => 'Scene One',
        'summary' => 'Opening scene.',
        'trigger' => ['type' => 'storyline_entry'],
      ]],
      'tasks' => [[
        'task_id' => 'task-talk',
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-one',
        'status' => 'available',
        'goal_text' => 'Talk it through.',
        'approaches' => [],
        'quest_metadata' => [],
      ]],
      'objectives' => [[
        'objective_id' => 'objective-talk',
        'task_id' => 'task-talk',
        'type' => 'interact',
        'description' => 'Talk.',
        'target' => '',
      ]],
      'branch_choices' => [],
      'conflicts' => [],
    ];
    $this->attachImageValidation($service, $this->database([]), []);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());

    $hierarchy = $this->hierarchy($service, $this->payload($flow));
    $task = $hierarchy['tasks'][0];
    $task_checks = array_column($task['validation_checks'], NULL, 'check_id');
    $task_image = $task_checks['image:task:task-talk'];
    $objective = $hierarchy['objectives'][0];
    $objective_checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $objective_image = $objective_checks['image:objective:objective-talk'];

    $this->assertSame('na', $task_image['state']);
    $this->assertFalse($task_image['counts_toward_completion']);
    $this->assertFalse($task_image['blocks_publish']);
    $this->assertNull($task_image['finding_code']);
    $this->assertSame([], $task_image['evidence']['targets']);
    $this->assertSame(100, $task['completion_percent']);
    $this->assertTrue($task['valid']);
    $this->assertSame('na', $objective_image['state']);
    $this->assertFalse($objective_image['counts_toward_completion']);
    $this->assertSame(100, $objective['completion_percent']);
    $this->assertTrue($objective['valid']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testObjectiveKillTargetsActorImageFromCanonicalPortrait(): void {
    $service = $this->service();
    $flow = $this->taskObjectiveFlow();
    $flow['objectives'][0] = [
      'objective_id' => 'objective-rock',
      'task_id' => 'task-rock',
      'type' => 'kill',
      'description' => 'Defeat the scout.',
      'target' => 'actor-first',
    ];
    $this->attachImageValidation($service, $this->database([
      'dc_campaign_characters' => '42',
    ]), [
      'dc_campaign_characters:42' => '/images/actor-first.png',
    ]);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());

    $hierarchy = $this->hierarchy($service, $this->payload($flow, $this->taskObjectiveObjects()));
    $objective = $hierarchy['objectives'][0];
    $checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $image = $checks['image:objective:objective-rock'];

    $this->assertSame('pass', $image['state']);
    $this->assertSame([
      ['type' => 'actor', 'id' => 'actor-first', 'role' => 'target', 'state' => 'pass'],
    ], $this->targetSummary($image));
    $this->assertSame(100, $objective['completion_percent']);
    $this->assertTrue($objective['valid']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testTaskImageTargetsInstitutionSeatAndDistrictRooms(): void {
    $service = $this->service();
    $flow = [
      'chapters' => [],
      'scenes' => [],
      'tasks' => [[
        'task_id' => 'task-seat',
        'chapter_id' => '',
        'scene_id' => '',
        'status' => 'available',
        'goal_text' => 'Meet the watch.',
        'approaches' => [],
        'quest_metadata' => [
          'story_impact' => [
            'faction_standing_changes' => [
              ['institution_id' => 'institution_organization_village-watch'],
            ],
          ],
        ],
      ]],
      'objectives' => [],
      'branch_choices' => [],
      'conflicts' => [],
    ];
    $objects = [
      'institutions' => [[
        'institution_id' => 'institution_organization_village-watch',
        'domain' => 'organization',
        'name' => 'Village Watch',
        'description' => 'Keeps the village roads safe.',
        'seat_id' => 'room-one',
      ]],
      'dungeons' => ['generation_specs' => [['dungeon_id' => 'dungeon-one']]],
      'rooms' => ['generation_specs' => [[
        'room_id' => 'room-one',
        'dungeon_id' => 'dungeon-one',
        'chapter_id' => '',
        'scene_id' => '',
      ]]],
    ];
    $this->attachImageValidation($service, $this->database([]), [
      'dungeoncrawler_content_rooms:room-one' => '/images/room-one.png',
      'dungeoncrawler_content_dungeons:dungeon-one' => '/images/dungeon-one.png',
    ]);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());

    $hierarchy = $this->hierarchy($service, $this->payload($flow, $objects));
    $task = $hierarchy['tasks'][0];
    $checks = array_column($task['validation_checks'], NULL, 'check_id');
    $image = $checks['image:task:task-seat'];

    $this->assertSame('pass', $image['state']);
    $this->assertSame([
      ['type' => 'room', 'id' => 'room-one', 'role' => 'institution_seat', 'state' => 'pass'],
      ['type' => 'dungeon', 'id' => 'dungeon-one', 'role' => 'district', 'state' => 'pass'],
    ], $this->targetSummary($image));
    $this->assertSame(100, $task['completion_percent']);
    $this->assertTrue($task['valid']);
  }

  public function testObjectiveExplicitLocationAddsDistrictImageTarget(): void {
    $service = $this->service();
    $flow = $this->taskObjectiveFlow();
    $flow['objectives'][0] = [
      'objective_id' => 'objective-rock',
      'task_id' => 'task-rock',
      'type' => 'interact',
      'description' => 'Scout the district.',
      'location_id' => 'dungeon-one',
    ];
    $objects = [
      'dungeons' => ['generation_specs' => [['dungeon_id' => 'dungeon-one']]],
    ];
    $this->attachImageValidation($service, $this->database([]), [
      'dungeoncrawler_content_dungeons:dungeon-one' => '/images/dungeon-one.png',
    ]);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());

    $hierarchy = $this->hierarchy($service, $this->payload($flow, $objects));
    $objective = $hierarchy['objectives'][0];
    $checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $image = $checks['image:objective:objective-rock'];

    $this->assertSame('pass', $image['state']);
    $this->assertSame([
      ['type' => 'dungeon', 'id' => 'dungeon-one', 'role' => 'district', 'state' => 'pass'],
    ], $this->targetSummary($image));
    $this->assertSame(100, $objective['completion_percent']);
    $this->assertTrue($objective['valid']);
  }

  public function testActorImageCheckPassesWithLibraryPortrait(): void {
    $service = $this->service();
    [$mirror, $definitions, $characters] = $this->canonicalActorMocks();
    $this->setProperty($service, 'actorMirror', $mirror);
    $this->setProperty($service, 'definitions', $definitions);
    $this->setProperty($service, 'characters', $characters);
    $this->attachImageValidation($service, $this->database([
      'dc_campaign_characters' => '42',
    ]), [
      'dc_campaign_characters:42' => '/images/portrait.png',
    ]);

    $hierarchy = $this->hierarchy($service, $this->payload([], [
      'actors' => [
        'generation_specs' => [$this->actorSpec()],
        'validation_criteria' => [],
        'relationships' => [],
      ],
    ]));
    $actor = $hierarchy['actors'][0];
    $checks = array_column($actor['validation_checks'], NULL, 'check_id');
    $image = $checks['image:actor:actor-first'];

    $this->assertSame('pass', $image['state']);
    $this->assertSame('image', $image['check_type']);
    $this->assertSame('creative', $image['resolution']);
    $this->assertSame('object_image_validation', $image['source']);
    $this->assertSame('image_editor', $image['route']);
    $this->assertFalse($image['blocks_publish']);
    $this->assertTrue($image['counts_toward_completion']);
    $this->assertNull($image['finding_code']);
    $this->assertSame(100, $actor['completion_percent']);
    $this->assertTrue($actor['valid']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testActorImageCheckWarnsWithoutPortraitImage(): void {
    $service = $this->service();
    [$mirror, $definitions, $characters] = $this->canonicalActorMocks();
    $this->setProperty($service, 'actorMirror', $mirror);
    $this->setProperty($service, 'definitions', $definitions);
    $this->setProperty($service, 'characters', $characters);
    $this->attachImageValidation($service, $this->database([
      'dc_campaign_characters' => '42',
    ]), []);

    $hierarchy = $this->hierarchy($service, $this->payload([], [
      'actors' => [
        'generation_specs' => [$this->actorSpec()],
        'validation_criteria' => [],
        'relationships' => [],
      ],
    ]));
    $actor = $hierarchy['actors'][0];
    $checks = array_column($actor['validation_checks'], NULL, 'check_id');
    $image = $checks['image:actor:actor-first'];

    $this->assertSame('warn', $image['state']);
    $this->assertFalse($image['blocks_publish']);
    $this->assertTrue($image['counts_toward_completion']);
    $this->assertSame('generated_image_missing', $image['finding_code']);
    $this->assertSame('creative', $image['resolution']);
    $this->assertSame(0, $actor['completion_percent']);
    $this->assertTrue($actor['valid']);
    $this->assertSame([], $hierarchy['findings']);
    $this->assertTrue($hierarchy['valid']);
  }

  public function testActorImageCheckIsNaWhenPortraitTargetMissing(): void {
    $service = $this->service();
    [$mirror, $definitions, $characters] = $this->canonicalActorMocks();
    $this->setProperty($service, 'actorMirror', $mirror);
    $this->setProperty($service, 'definitions', $definitions);
    $this->setProperty($service, 'characters', $characters);
    $this->attachImageValidation($service, $this->database([]), []);

    $hierarchy = $this->hierarchy($service, $this->payload([], [
      'actors' => [
        'generation_specs' => [$this->actorSpec()],
        'validation_criteria' => [],
        'relationships' => [],
      ],
    ]));
    $actor = $hierarchy['actors'][0];
    $checks = array_column($actor['validation_checks'], NULL, 'check_id');
    $image = $checks['image:actor:actor-first'];

    $this->assertSame('na', $image['state']);
    $this->assertFalse($image['counts_toward_completion']);
    $this->assertFalse($image['blocks_publish']);
    $this->assertNull($image['finding_code']);
    $this->assertSame('Actor has no resolvable portrait target.', $image['detail']);
    $this->assertSame(100, $actor['completion_percent']);
    $this->assertTrue($actor['valid']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testActorImageCheckResolvesCanonicalActorPortraitFallback(): void {
    $service = $this->service();
    [$mirror, $definitions, $characters] = $this->canonicalActorMocks();
    $this->setProperty($service, 'actorMirror', $mirror);
    $this->setProperty($service, 'definitions', $definitions);
    $this->setProperty($service, 'characters', $characters);
    $this->attachImageValidation($service, $this->database([
      'dc_canonical_actors' => 'actor-first',
    ]), [
      'dc_canonical_actors:actor-first' => '/images/canonical-actor.png',
    ]);

    $hierarchy = $this->hierarchy($service, $this->payload([], [
      'actors' => [
        'generation_specs' => [$this->actorSpec()],
        'validation_criteria' => [],
        'relationships' => [],
      ],
    ]));
    $actor = $hierarchy['actors'][0];
    $checks = array_column($actor['validation_checks'], NULL, 'check_id');

    $this->assertSame('pass', $checks['image:actor:actor-first']['state']);
    $this->assertSame(100, $actor['completion_percent']);
    $this->assertTrue($actor['valid']);
  }

  public function testActorImageCheckIsSkippedWithoutValidationService(): void {
    $service = $this->service();
    [$mirror, $definitions, $characters] = $this->canonicalActorMocks();
    $this->setProperty($service, 'actorMirror', $mirror);
    $this->setProperty($service, 'definitions', $definitions);
    $this->setProperty($service, 'characters', $characters);

    $hierarchy = $this->hierarchy($service, $this->payload([], [
      'actors' => [
        'generation_specs' => [$this->actorSpec()],
        'validation_criteria' => [],
        'relationships' => [],
      ],
    ]));
    $actor = $hierarchy['actors'][0];
    $checks = array_column($actor['validation_checks'], NULL, 'check_id');

    $this->assertArrayNotHasKey('image:actor:actor-first', $checks);
    $this->assertSame(100, $actor['completion_percent']);
    $this->assertTrue($actor['valid']);
  }

  public function testInstitutionImageCheckPassesForLibraryEmblemImage(): void {
    $service = $this->service();
    $institution_id = 'institution_organization_village-watch';
    $library = $this->normalizedInstitutionLibrary($institution_id);
    $this->setProperty($service, 'institutionLibrary', $library);
    $this->attachImageValidation($service, $this->database([]), [
      'dc_library_institution_manifest:7' => '/images/emblem.png',
    ], $library);

    $hierarchy = $this->institutionHierarchy($service, [$this->institutionRow()]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $image = $checks['image:institution:' . $institution_id];

    $this->assertSame('pass', $image['state']);
    $this->assertSame('image', $image['check_type']);
    $this->assertSame('creative', $image['resolution']);
    $this->assertSame('object_image_validation', $image['source']);
    $this->assertSame('image_editor', $image['route']);
    $this->assertFalse($image['blocks_publish']);
    $this->assertTrue($image['counts_toward_completion']);
    $this->assertNull($image['finding_code']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['valid']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testInstitutionImageCheckWarnsMissingLibraryEmblem(): void {
    $service = $this->service();
    $institution_id = 'institution_organization_village-watch';
    $library = $this->normalizedInstitutionLibrary($institution_id);
    $this->setProperty($service, 'institutionLibrary', $library);
    $this->attachImageValidation($service, $this->database([]), [], $library);

    $hierarchy = $this->institutionHierarchy($service, [$this->institutionRow()]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $image = $checks['image:institution:' . $institution_id];

    $this->assertSame('warn', $image['state']);
    $this->assertFalse($image['blocks_publish']);
    $this->assertTrue($image['counts_toward_completion']);
    $this->assertSame('generated_image_missing', $image['finding_code']);
    $this->assertSame('creative', $image['resolution']);
    $this->assertSame(67, $status['completion_percent']);
    $this->assertFalse($status['valid']);
    $this->assertSame('storyline_derived', $status['canonical_source']);
    $this->assertSame([], $hierarchy['findings']);
    $this->assertTrue($hierarchy['valid']);
  }

  public function testInstitutionImageCheckIsNaWhenLibraryRowMissing(): void {
    $service = $this->service();
    $institution_id = 'institution_organization_village-watch';
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->method('loadRow')->with('village-watch')->willReturn(NULL);
    $library->method('loadByReference')->with($institution_id)->willReturn(['canonicalSlug' => 'village-watch']);
    $this->setProperty($service, 'institutionLibrary', $library);
    $this->attachImageValidation($service, $this->database([]), [], $library);

    $hierarchy = $this->institutionHierarchy($service, [$this->institutionRow()]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $image = $checks['image:institution:' . $institution_id];

    $this->assertSame('na', $image['state']);
    $this->assertFalse($image['counts_toward_completion']);
    $this->assertFalse($image['blocks_publish']);
    $this->assertNull($image['finding_code']);
    $this->assertSame('Institution has no resolvable emblem target.', $image['detail']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['valid']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testInstitutionImageCheckIsNaWhenLibraryUnavailable(): void {
    $service = $this->service();
    $institution_id = 'institution_organization_village-watch';
    $this->attachImageValidation($service, $this->database([]), [], NULL);

    $hierarchy = $this->institutionHierarchy($service, [$this->institutionRow()]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $image = $checks['image:institution:' . $institution_id];

    $this->assertSame('na', $image['state']);
    $this->assertFalse($image['counts_toward_completion']);
    $this->assertFalse($image['blocks_publish']);
    $this->assertSame('Institution has no resolvable emblem target.', $image['detail']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['valid']);
    $this->assertSame([], $hierarchy['findings']);
  }

  /**
   * @return array<string, mixed>
   */
  private function service(): StorylineAuthoringDraftService {
    $service = $this->getMockBuilder(StorylineAuthoringDraftService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getDraft', 'dependencyGraphsForSubject', 'roomHierarchyStatus', 'dungeonHierarchyStatus'])
      ->getMock();
    foreach ([
      'draftValidator',
      'questTemplates',
      'objectiveTypes',
      'definitions',
      'institutionLibrary',
      'characters',
      'warningReview',
      'actorMirror',
      'state',
      'imageValidation',
      'idIntegrity',
      'questDependencies',
      'structureValidator',
    ] as $name) {
      $property = new \ReflectionProperty(StorylineAuthoringDraftService::class, $name);
      $property->setAccessible(TRUE);
      if ($property->isInitialized($service)) {
        $property->setValue($service, NULL);
      }
      else {
        $property->setValue($service, NULL);
      }
    }
    $service->method('getDraft')->with('draft-1')->willReturn([
      'draft_id' => 'draft-1',
      'revision' => 12,
      'status' => 'editing',
      'payload' => [],
    ]);
    $service->method('dependencyGraphsForSubject')->willReturn([]);
    $service->method('roomHierarchyStatus')->willReturnCallback(static fn(string $id): array => [
      'room_id' => $id,
      'name' => $id,
      'valid' => TRUE,
      'completion_percent' => 100,
      'validation_checks' => [],
      'findings' => [],
    ]);
    $service->method('dungeonHierarchyStatus')->willReturnCallback(static fn(string $id): array => [
      'dungeon_id' => $id,
      'name' => $id,
      'valid' => TRUE,
      'completion_percent' => 100,
      'validation_checks' => [],
      'findings' => [],
    ]);
    $this->setProperty($service, 'objectiveTypes', ObjectiveTypeTestFactory::service());
    $validator = $this->createMock(QuestStructureValidatorService::class);
    $validator->method('validateDraft')->willReturn([
      'profile' => 'editing',
      'valid' => TRUE,
      'errors' => [],
      'warnings' => [],
      'findings' => [],
      'error_count' => 0,
      'warning_count' => 0,
      'bindings' => [],
      'playable_tasks' => [],
      'task_playability' => [],
      'completeness_percent' => 100,
    ]);
    $this->setProperty($service, 'structureValidator', $validator);
    return $service;
  }

  /**
   * @param array<string, mixed> $fields
   */
  private function database(array $fields): Connection {
    $database = $this->createMock(Connection::class);
    $selects = [];
    $database->method('select')->willReturnCallback(function (string $table) use (&$selects, $fields): SelectInterface {
      if (!isset($selects[$table])) {
        $statement = $this->createMock(StatementInterface::class);
        $statement->method('fetchField')->willReturn($fields[$table] ?? FALSE);
        $select = $this->createMock(SelectInterface::class);
        $select->method('fields')->willReturnSelf();
        $select->method('condition')->willReturnSelf();
        $select->method('range')->willReturnSelf();
        $select->method('execute')->willReturn($statement);
        $selects[$table] = $select;
      }
      return $selects[$table];
    });
    return $database;
  }

  /**
   * @param array<string, string> $images
   */
  private function attachImageValidation(
    StorylineAuthoringDraftService $service,
    Connection $database,
    array $images,
    ?InstitutionLibraryService $library = NULL,
  ): ObjectImageValidationService {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->method('loadImagesForObject')->willReturnCallback(static function (string $table_name, string $object_id) use ($images): array {
      $key = $table_name . ':' . $object_id;
      return isset($images[$key]) ? [['path' => $images[$key]]] : [];
    });
    $repository->method('resolveClientUrl')->willReturnCallback(static fn(array $row): ?string => $row['path'] ?? NULL);
    $validation = new ObjectImageValidationService($repository, new ObjectImageTargetResolver($database, $library));
    $this->setProperty($service, 'imageValidation', $validation);
    return $validation;
  }

  private function setProperty(object $object, string $property, mixed $value): void {
    $reflection = new \ReflectionProperty(StorylineAuthoringDraftService::class, $property);
    $reflection->setAccessible(TRUE);
    $reflection->setValue($object, $value);
  }

  /**
   * @param array<string, mixed> $payload
   * @return array<string, mixed>
   */
  private function hierarchy(StorylineAuthoringDraftService $service, array $payload): array {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'draftHierarchyStatus');
    $method->setAccessible(TRUE);
    return $method->invoke($service, [
      'draft_id' => 'draft-1',
      'revision' => 12,
      'status' => 'editing',
      'payload' => $payload,
    ]);
  }

  /**
   * @param array<string, mixed> $objects
   * @return array<string, mixed>
   */
  private function institutionHierarchy(StorylineAuthoringDraftService $service, array $institutions): array {
    return $this->hierarchy($service, [
      'schema_version' => 'journal-model-v1',
      'objects' => [
        'institutions' => $institutions,
        'dungeons' => ['generation_specs' => []],
        'rooms' => ['generation_specs' => []],
        'items' => ['generation_specs' => []],
      ],
    ]);
  }

  /**
   * @param array<string, mixed> $process_flow
   * @param array<string, mixed> $objects
   * @return array<string, mixed>
   */
  private function payload(array $process_flow = [], array $objects = []): array {
    return [
      'schema_version' => 'journal-model-v1',
      'storyline_id' => 'original-story',
      'title' => 'Image fixture',
      'description' => 'An authored image fixture.',
      'process_flow' => $process_flow + [
        'chapters' => [],
        'scenes' => [],
        'tasks' => [],
        'objectives' => [],
        'conflicts' => [],
        'branch_choices' => [],
      ],
      'objects' => $objects + [
        'actors' => ['generation_specs' => [], 'validation_criteria' => [], 'relationships' => []],
        'institutions' => [],
        'dungeons' => ['generation_specs' => []],
        'rooms' => ['generation_specs' => []],
        'items' => ['generation_specs' => []],
      ],
      'orchestration' => [],
    ];
  }

  /**
   * @return array<string, mixed>
   */
  private function taskObjectiveFlow(): array {
    return [
      'chapters' => [
        ['chapter_id' => 'chapter-one', 'title' => 'Chapter One', 'order' => 1],
      ],
      'scenes' => [
        [
          'scene_id' => 'scene-one',
          'chapter_id' => 'chapter-one',
          'order' => 1,
          'title' => 'Scene One',
          'summary' => 'Opening scene.',
          'trigger' => ['type' => 'storyline_entry'],
        ],
      ],
      'tasks' => [
        [
          'task_id' => 'task-rock',
          'chapter_id' => 'chapter-one',
          'scene_id' => 'scene-one',
          'status' => 'available',
          'goal_text' => 'Collect all 7 rocks.',
          'approaches' => [
            [
              'approach_id' => 'approach-search',
              'label' => 'Search',
              'visibility' => 'known',
              'outcome_label' => 'Found them.',
              'objective_ids' => ['objective-rock'],
            ],
          ],
          'quest_metadata' => [
            'quest_type' => 'module_story',
            'level_min' => 1,
            'level_max' => 5,
            'estimated_duration_minutes' => 15,
            'tags' => ['rocks'],
            'rewards' => ['xp' => 10, 'gold' => 5],
            'story_impact' => ['world_state_changes' => []],
            'prerequisites' => ['level_min' => 1, 'level_max' => 5],
            'gm_notes' => '',
          ],
        ],
      ],
      'objectives' => [
        [
          'objective_id' => 'objective-rock',
          'task_id' => 'task-rock',
          'type' => 'collect',
          'description' => 'Collect the rocks.',
          'item' => 'item-rock',
          'required' => 7,
        ],
      ],
      'branch_choices' => [],
      'conflicts' => [],
    ];
  }

  /**
   * @return array<string, mixed>
   */
  private function taskObjectiveObjects(): array {
    return [
      'items' => [
        'generation_specs' => [
          ['item_id' => 'item-rock', 'quantity' => 10, 'purpose' => 'Quest item'],
        ],
      ],
    ];
  }

  private function activeTaskDefinitions(): CanonicalDefinitionService {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->willReturn(FALSE);
    $definitions->method('currentVersion')->willReturn('1.0.0');
    $definitions->method('definitionLifecycle')->willReturn([
      'family' => 'item',
      'definition_id' => 'item-rock',
      'definition_version' => '1.0.0',
      'status' => 'active',
    ]);
    return $definitions;
  }

  /**
   * @return array<string, mixed>
   */
  private function actorSpec(): array {
    return [
      'actor_id' => 'actor-first',
      'contact_id' => 'contact-first',
      'role' => 'scout',
      'display_name' => 'Scout',
      'character_id' => 42,
    ];
  }

  /**
   * @return array{ActorDefinitionMirror, CanonicalDefinitionService, CharacterCreationGmService}
   */
  private function canonicalActorMocks(): array {
    $hash = str_repeat('a', 64);
    $snapshot = ['actor' => ['actor_id' => 'actor-first', 'version' => '1.0.0']];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->with('actor', 'actor-first')->willReturn(FALSE);
    $definitions->method('currentVersion')->with('actor', 'actor-first')->willReturn('1.0.0');
    $definitions->method('definitionLifecycle')->with('actor', 'actor-first')->willReturn([
      'family' => 'actor',
      'definition_id' => 'actor-first',
      'definition_version' => '1.0.0',
      'status' => 'active',
    ]);
    $definitions->method('describeStorylineActorDefinition')->with('actor-first')->willReturn([
      'snapshot' => $snapshot,
      'snapshot_hash' => $hash,
    ]);
    $definitions->method('describeRecordedStorylineActorDefinition')->with('actor-first', $hash)->willReturn([
      'snapshot' => $snapshot,
      'snapshot_hash' => $hash,
    ]);
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->with('actor-first')->willReturn([
      'id' => 42,
      'version' => 3,
      'character_data' => '{}',
    ]);
    $mirror->method('definitionRecords')->with('actor-first')->willReturn([[
      'actor_id' => 'actor-first',
      'version' => '1.0.0',
    ]]);
    $characters = $this->createMock(CharacterCreationGmService::class);
    $characters->method('lastValidationStatus')->with(42)->willReturn([
      'valid' => TRUE,
      'completion_percent' => 100,
      'error_count' => 0,
      'warning_count' => 0,
      'validated_at' => 1700000000,
      'validation_revision' => 5,
    ]);
    return [$mirror, $definitions, $characters];
  }

  private function normalizedInstitutionLibrary(string $institution_id): InstitutionLibraryService {
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->method('loadRow')->with('village-watch')->willReturn([
      'id' => 7,
      'status' => InstitutionLibraryService::STATUS_NORMALIZED,
    ]);
    $library->method('loadByReference')->with($institution_id)->willReturn([
      'canonicalSlug' => 'village-watch',
      'librarySubjectId' => $institution_id,
    ]);
    $library->method('describeStorylineInstitutionSources')->with([$institution_id])->willReturn([
      'roots' => [$institution_id],
      'sources' => [
        $institution_id => [
          'snapshot' => [
            'source' => [
              'librarySubjectId' => $institution_id,
              'canonicalSlug' => 'village-watch',
              'canonicalLabel' => 'Village Watch',
              'domain' => 'organization',
              'requestContext' => ['request_source' => 'storyline_authoring'],
            ],
          ],
        ],
      ],
    ]);
    return $library;
  }

  /**
   * @return array<string, mixed>
   */
  private function institutionRow(): array {
    return [
      'institution_id' => 'institution_organization_village-watch',
      'domain' => 'organization',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
    ];
  }

  /**
   * @param array<string, mixed> $check
   * @return list<array{type: string, id: string, role: string, state: string}>
   */
  private function targetSummary(array $check): array {
    return array_map(
      static fn(array $target): array => [
        'type' => (string) $target['type'],
        'id' => (string) $target['id'],
        'role' => (string) $target['role'],
        'state' => (string) $target['state'],
      ],
      $check['evidence']['targets'] ?? [],
    );
  }

}
