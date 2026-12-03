<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\dungeoncrawler_content\Service\Actor\ActorDefinitionMirror;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CharacterManager;
use Drupal\dungeoncrawler_content\Service\CharacterCreationValidationService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use PHPUnit\Framework\TestCase;

/**
 * A creature is an actor definition whose class is `creature`.
 *
 * @group dungeoncrawler_content
 */
final class CanonicalDefinitionCreatureTest extends TestCase {

  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  public function testIsCreatureReadsTheActorDefinitionClass(): void {
    $definitions = $this->service([
      $this->actor('sump-beast', 'creature', 2),
      $this->actor('tavern-keeper', 'innkeeper', 3),
      // Only the exact class counts; species and role do not.
      $this->actor('beast-tamer', 'ranger', 3, ['species' => 'creature', 'role' => 'creature']),
    ]);

    $this->assertTrue($definitions->isCreature('sump-beast'));
    $this->assertFalse($definitions->isCreature('tavern-keeper'));
    $this->assertFalse($definitions->isCreature('beast-tamer'));
  }

  public function testIsCreatureHardFailsForAMissingDefinition(): void {
    $definitions = $this->service([$this->actor('sump-beast', 'creature', 2)]);

    $this->expectException(\OutOfBoundsException::class);
    $this->expectExceptionMessage('definition_missing:actor:no-such-actor');
    $definitions->isCreature('no-such-actor');
  }

  public function testCreatureIsNotADefinitionFamily(): void {
    $definitions = $this->service([]);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('definition_family_unsupported');
    $definitions->publishedDefinitions('creature', []);
  }

  public function testCreatureClassUsesCreatureAncestryAndSkipsPcAncestryRules(): void {
    $this->assertTrue(CharacterCreationValidationService::isCreatureCharacter([
      'class' => 'creature',
      'ancestry' => '',
    ]));
    $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Service/CharacterCreationValidationService.php');
    $this->assertStringContainsString("if (\$is_creature && \$step >= 2 && \$step <= 7)", $source);
    $this->assertStringContainsString("'skipped' => 'creature_ancestry'", $source);
    $form_source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Form/CharacterCreationStepForm.php');
    $this->assertStringContainsString('$next_step = 8;', $form_source);
    $mirror_source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Service/Actor/ActorDefinitionMirror.php');
    $this->assertStringContainsString("\$stored['step'] = 8;", $mirror_source);
    $controller_source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Controller/CharacterSetupController.php');
    $this->assertStringContainsString('$active_step = 8;', $controller_source);
  }

  public function testPublishedActorDefinitionsSelectByClassLevelAndTags(): void {
    $definitions = $this->service([
      $this->actor('drowned-dead', 'creature', 3, ['traits' => ['Undead'], 'max_hp' => 40]),
      $this->actor('sump-beast', 'creature', 2, ['spawn' => ['encounter_themes' => ['sewer']], 'rarity' => 'uncommon']),
      $this->actor('sewer-warden', 'guard', 2, ['traits' => ['sewer']]),
      $this->actor('ancient-ooze', 'creature', 9, ['traits' => ['sewer']]),
      $this->actor('retired-rat', 'creature', 2, ['traits' => ['sewer']]),
      // Fails the actor schema: a definition must record its hit points.
      ['state_data' => ['name' => 'Husk', 'class' => 'creature', 'level' => 2, 'traits' => ['sewer'], 'conditions' => []]] + $this->actor('husk', 'creature', 2),
    ], ['actor:retired-rat']);

    $selected = $definitions->publishedDefinitions('actor', [
      'class' => 'creature',
      'level_min' => 1,
      'level_max' => 4,
      'tags_any' => ['Sewer', 'undead'],
    ]);

    $this->assertSame(['sump-beast', 'drowned-dead'], array_column($selected, 'definition_id'));
    $this->assertSame(['actor', 'actor'], array_column($selected, 'family'));
    $this->assertSame([2, 3], array_column($selected, 'level'));
    $this->assertSame(['sewer'], $selected[0]['tags']);
    $this->assertSame('uncommon', $selected[0]['rarity']);
    $this->assertSame(40, $selected[1]['payload']['state_data']['max_hp']);
    $this->assertSame('npc', $selected[1]['payload']['actor_type']);
  }

  public function testPublishedActorDefinitionsRequireAClass(): void {
    $definitions = $this->service([$this->actor('sump-beast', 'creature', 2)]);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('published_definition_class_required');
    $definitions->publishedDefinitions('actor', ['level_min' => 1]);
  }

  /**
   * An unambiguous exact actor can be frozen.
   */
  public function testSnapshotCapturesOneExactActorSource(): void {
    $snapshot = $this->service([$this->actor('guide', 'guard', 2)])->placementSnapshot('actor', 'guide');

    $this->assertTrue(CanonicalDefinitionService::placementSnapshotMatches($snapshot, 'actor', 'guide', '1.0.0'));
  }

  /**
   * Database collation must not substitute a different actor identity.
   */
  public function testSnapshotRejectsDifferentlySpelledActorSource(): void {
    $definitions = $this->service([$this->actor('Guide', 'guard', 2)]);

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('definition_snapshot_source_identity_mismatch:actor:guide');
    $definitions->placementSnapshot('actor', 'guide');
  }

  /**
   * Multiple actor versions must not be resolved by arbitrary row order.
   */
  public function testSnapshotRejectsMultipleActorSources(): void {
    $older = $this->actor('guide', 'guard', 2);
    $older['version'] = '0.9.0';
    $definitions = $this->service([$older, $this->actor('guide', 'guard', 2)]);

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('definition_snapshot_source_ambiguous:actor:guide');
    $definitions->placementSnapshot('actor', 'guide');
  }

  /**
   * Database collation must not substitute a different registry identity.
   */
  public function testSnapshotRejectsDifferentlySpelledRegistrySource(): void {
    $definitions = $this->service([], [], [
      [
        'content_id' => 'Key',
        'content_type' => 'item',
        'name' => 'Key',
        'version' => '1.0.0',
        'schema_data' => '{}',
      ],
    ]);

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('definition_snapshot_source_identity_mismatch:item:key');
    $definitions->placementSnapshot('item', 'key');
  }

  /**
   * An unambiguous exact registry entry can be frozen.
   */
  public function testSnapshotCapturesOneExactRegistrySource(): void {
    $snapshot = $this->service([], [], [
      [
        'content_id' => 'key',
        'content_type' => 'item',
        'name' => 'Key',
        'version' => '1.0.0',
        'schema_data' => '{}',
      ],
    ])->placementSnapshot('item', 'key');

    $this->assertTrue(CanonicalDefinitionService::placementSnapshotMatches($snapshot, 'item', 'key', '1.0.0'));
  }

  /**
   * Registry content type must also match exactly.
   */
  public function testSnapshotRejectsDifferentlySpelledRegistryFamily(): void {
    $definitions = $this->service([], [], [
      [
        'content_id' => 'key',
        'content_type' => 'Item',
        'name' => 'Key',
        'version' => '1.0.0',
        'schema_data' => '{}',
      ],
    ]);

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('definition_snapshot_source_identity_mismatch:item:key');
    $definitions->placementSnapshot('item', 'key');
  }

  /**
   * Ambiguous registry rows cannot be frozen.
   */
  public function testSnapshotRejectsAmbiguousRegistrySources(): void {
    $row = [
      'content_id' => 'key',
      'content_type' => 'item',
      'name' => 'Key',
      'version' => '1.0.0',
      'schema_data' => '{}',
    ];
    $definitions = $this->service([], [], [$row, $row]);

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('definition_snapshot_source_ambiguous:item:key');
    $definitions->placementSnapshot('item', 'key');
  }

  /**
   * Snapshot identity must be canonical before any lookup.
   */
  public function testSnapshotRejectsWhitespaceInRequestedIdentity(): void {
    $definitions = $this->service([$this->actor('guide', 'guard', 2)]);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('definition_snapshot_identity_invalid:actor: guide');
    $definitions->placementSnapshot('actor', ' guide');
  }

  /**
   * Actor source and placeable definition must represent the same edit.
   */
  public function testActorSnapshotMustMatchCapturedRuntimeSource(): void {
    $actor = $this->actor('guide', 'guard', 2);
    $definitions = $this->service([$actor]);
    $snapshot = $definitions->placementSnapshot('actor', 'guide');
    $mirror = new ActorDefinitionMirror(
      $this->createMock(Connection::class),
      $this->createMock(CharacterManager::class),
      $definitions,
    );
    \Drupal::getContainer()->set('dungeoncrawler_content.actor_definition_mirror', $mirror);
    $stored = $actor['state_data'] + [
      'canonical_actor_version' => '1.0.0',
      'canonical_definition' => ['source_module' => NULL, 'metadata' => NULL],
    ];
    $source = [
      'name' => 'Guide',
      'character_data' => json_encode($stored, JSON_THROW_ON_ERROR),
    ];
    $definitions->assertActorSnapshotMatchesSource('guide', $snapshot, $source);
    $this->addToAssertionCount(1);

    foreach ([
      ['name' => 'Changed'] + $source,
      ['character_data' => json_encode(['canonical_actor_version' => '1.0.1'] + $stored, JSON_THROW_ON_ERROR)] + $source,
      ['character_data' => json_encode(['class' => 'wizard'] + $stored, JSON_THROW_ON_ERROR)] + $source,
    ] as $changed_source) {
      try {
        $definitions->assertActorSnapshotMatchesSource('guide', $snapshot, $changed_source);
        $this->fail('Differing actor inputs must be rejected.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_actor_definition_source_conflict:guide', $exception->getMessage());
      }
    }
  }

  /**
   * One library actor record, as ActorDefinitionMirror reports it.
   */
  private function actor(string $id, string $class, int $level, array $state = []): array {
    return [
      'actor_id' => $id,
      'version' => '1.0.0',
      'display_name' => ucwords(str_replace('-', ' ', $id)),
      'actor_type' => 'npc',
      'source_module' => NULL,
      'metadata' => NULL,
      'state_data' => $state + [
        'name' => ucwords(str_replace('-', ' ', $id)),
        'class' => $class,
        'level' => $level,
        'hp_current' => 20,
        'conditions' => [],
      ],
      'updated_at' => 0,
      'source_table' => 'dc_campaign_characters',
    ];
  }

  /**
   * The real service over a library of actor records and no registry rows.
   *
   * @param array<int, array<string, mixed>> $records
   *   Library actor records.
   * @param string[] $retired
   *   `family:definition_id` keys of retired definitions.
   * @param array<int, array<string, mixed>> $registry
   *   Registry rows returned by the database.
   */
  private function service(array $records, array $retired = [], array $registry = []): CanonicalDefinitionService {
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('definitionRecords')->willReturnCallback(
      static fn(?string $id = NULL): array => array_values(array_filter(
        $records,
        static fn(array $record): bool => $id === NULL || strcasecmp($record['actor_id'], $id) === 0,
      ))
    );
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_definition_mirror', $mirror);
    \Drupal::setContainer($container);

    $rows = [
      'dc_canonical_actors' => [],
      'dungeoncrawler_content_registry' => $registry,
      'dungeoncrawler_content_definition_lifecycle' => array_map(static function (string $key): array {
        [$family, $definition_id] = explode(':', $key, 2);
        return ['family' => $family, 'definition_id' => $definition_id];
      }, $retired),
    ];
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturnCallback(function (string $table) use ($rows): SelectInterface {
      $statement = new class($rows[$table]) {

        public function __construct(private readonly array $rows) {}

        public function fetchAll(int $mode): array {
          return $this->rows;
        }

      };
      $query = $this->createMock(SelectInterface::class);
      $query->method('fields')->willReturnSelf();
      $query->method('condition')->willReturnSelf();
      $query->method('execute')->willReturn($statement);
      return $query;
    });

    return new CanonicalDefinitionService($database, new DefinitionSchemaValidator());
  }

}
