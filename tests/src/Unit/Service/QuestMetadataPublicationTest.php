<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\QuestRewardContract;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\Tests\UnitTestCase;

/**
 * Verifies authored quest metadata schema, publication, and R4 legacy evidence.
 *
 * @group dungeoncrawler_content
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder
 */
class QuestMetadataPublicationTest extends UnitTestCase {

  private const ITEM_ID = 'draft-11111111-1111-4111-8111-111111111111-item-a-collectible-rock';

  private function fixturePath(string $name): string {
    return dirname(__DIR__, 3) . '/fixtures/quest_subsystem/' . $name;
  }

  private function schema(): array {
    $path = dirname(__DIR__, 4) . '/config/schemas/storyline_authoring_draft.schema.json';
    return json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  private function migratedRocksPayload(): array {
    $fixture = json_decode((string) file_get_contents($this->fixturePath('rocks-shaped.json')), TRUE, 512, JSON_THROW_ON_ERROR);
    $service = (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
    return (new \ReflectionMethod(StorylineAuthoringDraftService::class, 'migrateQuestModelPayload'))
      ->invoke($service, $fixture['payload']);
  }

  private function authoredPayload(): array {
    $payload = $this->migratedRocksPayload();
    $payload['process_flow']['quest_defaults'] = [
      'quest_type' => 'module_story',
      'level_min' => 2,
      'level_max' => 6,
      'estimated_duration_minutes' => 45,
      'rewards' => [
        'xp' => 120,
        'gold' => 15,
        'items' => [['item_id' => self::ITEM_ID, 'quantity' => 2]],
        'reputation' => [['institution' => 'institution-order-of-seal', 'amount' => 5]],
      ],
      'story_impact' => [
        'world_state_changes' => [['note' => 'Default world change']],
      ],
    ];
    $payload['process_flow']['tasks'][0]['gm_notes'] = 'Only the GM sees this task note.';
    $payload['process_flow']['tasks'][0]['quest_metadata'] = [
      'quest_type' => 'module_story',
      'level_min' => 3,
      'level_max' => 8,
      'estimated_duration_minutes' => 55,
      'tags' => ['urgent', 'rocks'],
      'prerequisites' => [
        'level_min' => 1,
        'level_max' => 8,
        'completed_quests' => ['previous-story-quest'],
        'reputation' => [['institution' => 'institution-order-of-seal', 'minimum' => 2]],
        'items' => [['item_id' => self::ITEM_ID, 'quantity' => 2]],
      ],
      'rewards' => [
        'xp' => 140,
        'gold' => 10,
        'items' => [['item_id' => self::ITEM_ID, 'quantity' => 3]],
        'reputation' => [['institution' => 'institution-order-of-seal', 'amount' => -2]],
      ],
      'story_impact' => [
        'faction_standing_changes' => [['note' => 'Metadata faction change']],
      ],
      'gm_notes' => 'Metadata note loses to task gm_notes.',
    ];
    return $payload;
  }

  private function findFindings(array $payload): array {
    return (new DefinitionSchemaValidator())->validate($this->schema(), $payload);
  }

  private function assertFindings(array $expected, array $findings, string $message = ''): void {
    $sort = static fn (array $rows): array => (usort($rows, static fn (array $a, array $b): int => strcmp($a[1], $b[1]))) ? $rows : $rows;
    $actual = $sort(array_map(static fn (array $finding): array => [$finding['code'], $finding['pointer']], $findings));
    $expected = $sort($expected);
    $this->assertSame($expected, $actual, $message ?: json_encode($findings, JSON_PRETTY_PRINT));
  }

  /**
   * @covers ::questRecord
   */
  public function testAuthoredMetadataValidatesAndPublishesThroughRewardContract(): void {
    $payload = $this->authoredPayload();
    $this->assertFindings([], $this->findFindings($payload));

    $builder = new StorylineQuestRecordBuilder(ObjectiveTypeTestFactory::service());
    $record = $builder->questRecord(
      $payload['process_flow']['tasks'][0],
      $payload['process_flow']['objectives'],
      $payload,
      'rocks-shaped-story',
    );

    $this->assertSame([], $builder->warnings());
    $this->assertSame('module_story', $record['quest_type']);
    $this->assertSame(3, $record['level_min']);
    $this->assertSame(8, $record['level_max']);
    $this->assertSame(55, $record['estimated_duration_minutes']);
    $this->assertSame('Only the GM sees this task note.', $record['gm_notes']);
    $this->assertSame(['xp' => 140, 'gold' => 10, 'items' => [['item_id' => self::ITEM_ID, 'quantity' => 3]], 'reputation' => [['institution' => 'institution-order-of-seal', 'amount' => -2]]], $record['rewards_schema']);
    $validated = QuestRewardContract::validate($record['rewards_schema'], $record['template_id']);
    $this->assertSame(140, $validated['xp']);
    $this->assertSame(10, $validated['gold']);
    $this->assertSame([['institution' => 'institution-order-of-seal', 'amount' => -2]], $validated['reputation']);
    $this->assertSame([['item_id' => self::ITEM_ID, 'quantity' => 3]], array_map(static fn (array $item): array => ['item_id' => $item['item_id'], 'quantity' => $item['quantity']], $validated['items']));
  }

  public function testDraftSchemaRejectsNonModuleStoryQuestType(): void {
    $defaults = $this->authoredPayload();
    $defaults['process_flow']['quest_defaults']['quest_type'] = 'side_quest';
    $this->assertFindings([['enum_violation', '/process_flow/quest_defaults/quest_type']], $this->findFindings($defaults));

    $metadata = $this->authoredPayload();
    $metadata['process_flow']['tasks'][0]['quest_metadata']['quest_type'] = 'bounty';
    $this->assertFindings([['enum_violation', '/process_flow/tasks/0/quest_metadata/quest_type']], $this->findFindings($metadata));
  }

  public function testDraftSchemaRejectsUnknownMetadataKeysAndOpenResolution(): void {
    $payload = $this->authoredPayload();
    $payload['process_flow']['quest_defaults']['gm_notes'] = 'Defaults cannot hold GM notes.';
    $payload['process_flow']['quest_defaults']['open_resolution'] = TRUE;
    $payload['process_flow']['tasks'][0]['quest_metadata']['open_resolution'] = TRUE;
    $payload['process_flow']['tasks'][0]['quest_metadata']['unknown_key'] = 'nope';
    $this->assertFindings([
      ['additional_property', '/process_flow/quest_defaults/gm_notes'],
      ['additional_property', '/process_flow/quest_defaults/open_resolution'],
      ['additional_property', '/process_flow/tasks/0/quest_metadata/open_resolution'],
      ['additional_property', '/process_flow/tasks/0/quest_metadata/unknown_key'],
    ], $this->findFindings($payload));
  }

  public function testDraftSchemaEnforcesMetadataBoundsAndNestedShapes(): void {
    $payload = $this->authoredPayload();
    $metadata = &$payload['process_flow']['tasks'][0]['quest_metadata'];
    $metadata['level_min'] = 0;
    $metadata['level_max'] = 21;
    $metadata['estimated_duration_minutes'] = 0;
    $metadata['rewards']['items'][0]['quantity'] = 0;
    $metadata['prerequisites']['items'][0]['quantity'] = 0;
    $metadata['prerequisites']['reputation'][0]['minimum'] = 'high';
    $metadata['story_impact']['world_state_changes'] = ['not-an-object'];
    unset($metadata);
    $this->assertFindings([
      ['minimum', '/process_flow/tasks/0/quest_metadata/level_min'],
      ['maximum', '/process_flow/tasks/0/quest_metadata/level_max'],
      ['minimum', '/process_flow/tasks/0/quest_metadata/estimated_duration_minutes'],
      ['minimum', '/process_flow/tasks/0/quest_metadata/rewards/items/0/quantity'],
      ['minimum', '/process_flow/tasks/0/quest_metadata/prerequisites/items/0/quantity'],
      ['type_mismatch', '/process_flow/tasks/0/quest_metadata/prerequisites/reputation/0/minimum'],
      ['type_mismatch', '/process_flow/tasks/0/quest_metadata/story_impact/world_state_changes/0'],
    ], $this->findFindings($payload));
  }

  public function testLegacyFixturesRemainUnchangedAndPublishSeededDefaults(): void {
    $this->assertSame('408518edfa61e618b804c76148cd25740df37483e3e8ae19c5e2a7c124926749', hash_file('sha256', $this->fixturePath('rocks-shaped.json')));
    $this->assertSame('2f19ef074361f5ab3df6a37daf594f825840fe8c65b679d2723fd4411a99a706', hash_file('sha256', $this->fixturePath('canonical_quest_rows.json')));

    $fixture = json_decode((string) file_get_contents($this->fixturePath('rocks-shaped.json')), TRUE, 512, JSON_THROW_ON_ERROR);
    $payload = $fixture['payload'];
    $this->assertSame('storyline-authoring-draft-v1', $payload['schema_version']);
    $this->assertArrayNotHasKey('quest_defaults', $payload['process_flow']);
    $this->assertArrayNotHasKey('quest_metadata', $payload['process_flow']['tasks'][0]);
    $this->assertArrayNotHasKey('gm_notes', $payload['process_flow']['tasks'][0]);

    $builder = new StorylineQuestRecordBuilder(ObjectiveTypeTestFactory::service());
    $record = $builder->questRecord($payload['process_flow']['tasks'][0], $payload['process_flow']['objective_completion_criteria'], $payload, 'rocks-shaped-story');
    $this->assertSame('module_story', $record['quest_type']);
    $this->assertSame(1, $record['level_min']);
    $this->assertSame(1, $record['level_max']);
    $this->assertSame(20, $record['estimated_duration_minutes']);
    $this->assertSame(['xp' => 60, 'gold' => 0, 'items' => []], $record['rewards_schema']);
    $this->assertSame('', $record['gm_notes']);
    $this->assertSame('quest_metadata_default_used', $builder->warnings()[0]['code']);
    $this->assertSame('error', $builder->warnings()[0]['severity']);

    $rows = json_decode((string) file_get_contents($this->fixturePath('canonical_quest_rows.json')), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(3, $rows['captured_rows']);
    $this->assertSame(['bounty', 'side_quest', 'delivery'], array_column($rows['rows'], 'quest_type'));
    foreach ($rows['rows'] as $row) {
      $this->assertArrayNotHasKey('gm_notes', $row);
    }
  }

}
