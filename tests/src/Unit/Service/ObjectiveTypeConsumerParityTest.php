<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\DescribeStorylineAuthoringContractTool;
use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Verifies every objective-type consumer matches catalog-supported inventory.
 *
 * @group dungeoncrawler_content
 * @group quest
 */
class ObjectiveTypeConsumerParityTest extends UnitTestCase {

  private function catalog(): CanonicalCatalogService {
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $schema = _dungeoncrawler_content_canonical_catalog_schema();
    $database->schema()->createTable('dc_canonical_catalog_sets', $schema['dc_canonical_catalog_sets']);
    $database->schema()->createTable('dc_canonical_catalog_entries', $schema['dc_canonical_catalog_entries']);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(1);
    $account = $this->createMock(AccountInterface::class);
    $account->method('getAccountName')->willReturn('fixture');
    $catalog = new CanonicalCatalogService($database, $time);
    $catalog->importSeed('objective_types', $account);
    return $catalog;
  }

  private function account(): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('getAccountName')->willReturn('fixture');
    return $account;
  }

  private function validation(): StateValidationService {
    $validation = $this->createMock(StateValidationService::class);
    $validation->method('validateObjectiveTypeOptions')->willReturnCallback(function (array $registry): array {
      return ['valid' => is_array($registry['objective_options'] ?? NULL) && !empty($registry['objective_options'])];
    });
    return $validation;
  }

  private function seedEntries(CanonicalCatalogService $catalog): array {
    $entries = [];
    foreach ($catalog->entries(CanonicalCatalogService::SET_OBJECTIVE_TYPES, TRUE) as $entry) {
      $entries[] = [
        'entry_key' => $entry['entry_key'],
        'label' => $entry['label'],
        'description' => $entry['description'],
        'sort_order' => $entry['sort_order'],
        'status' => $entry['status'],
        'payload' => $entry['payload'],
      ];
    }
    return $entries;
  }

  public function testCatalogInventoryMatchesServiceAndSchemaConsumers(): void {
    $catalog = $this->catalog();
    $service = new ObjectiveTypeService($catalog);
    $entries = $catalog->entries(CanonicalCatalogService::SET_OBJECTIVE_TYPES, TRUE);
    $active_types = [];
    $deprecated_types = [];
    $expected_handlers = [];
    $expected_supports_children = [];
    $expected_completion_kinds = [];
    foreach ($entries as $entry) {
      $type = strtolower(trim((string) ($entry['payload']['type'] ?? $entry['entry_key'])));
      if ($entry['status'] === 'active') {
        $active_types[] = $type;
      }
      elseif ($entry['status'] === 'deprecated') {
        $deprecated_types[] = $type;
      }
      $expected_handlers[$type] = (string) ($entry['payload']['handler'] ?? '');
      if (($entry['payload']['supports_children'] ?? FALSE) === TRUE) {
        $expected_supports_children[] = $type;
      }
      $kind = (string) ($entry['payload']['status_check']['mode'] ?? '');
      if ($kind !== '' && !in_array($kind, $expected_completion_kinds, TRUE)) {
        $expected_completion_kinds[] = $kind;
      }
    }

    $this->assertSame(array_values(array_diff($active_types, ['composite'])), $service->getPlayerInteractionTypes());
    $this->assertSame($deprecated_types, $service->getDeprecatedObjectiveTypes());
    $this->assertSame($expected_handlers, $service->getObjectiveTypeHandlerMap());
    $this->assertSame($expected_completion_kinds, $service->getCompletionKinds());
    $this->assertEqualsCanonicalizing($expected_supports_children, $service->getSupportsChildrenTypes(TRUE));

    $options_by_type = [];
    foreach ($service->getObjectiveTypeOptions() as $option) {
      $options_by_type[strtolower((string) $option['type'])] = $option;
    }
    foreach ($entries as $entry) {
      $type = strtolower((string) ($entry['payload']['type'] ?? $entry['entry_key']));
      $this->assertArrayHasKey($type, $options_by_type, "Catalog type {$type} must not be hidden from options.");
    }
    $metadata_by_type = [];
    foreach ($service->getObjectiveTypeOptionsWithMetadata(TRUE) as $option) {
      $metadata_by_type[strtolower((string) $option['type'])] = $option;
    }
    $this->assertFalse($metadata_by_type['composite']['deprecated']);
    $this->assertSame('active', $service->getObjectiveTypeStatus('composite'));
    $this->assertFalse($service->isObjectiveTypeDeprecated('objective'));
    $this->assertTrue($service->isAuthoringObjectiveType('composite'));

    $authoring = $service->getAuthoringObjectiveTypeSlugs();
    $this->assertEqualsCanonicalizing($active_types, $authoring);
    $this->assertContains('composite', $authoring);
    $expected_order = array_values(array_intersect(ObjectiveTypeService::AUTHORING_TYPE_ORDER, $active_types));
    $this->assertSame($expected_order, $authoring);

    $strict = $service->getStrictActorTargetTypes();
    $anchored = $service->getAnchoredTargetTypes();
    $this->assertSame(['kill', 'escort'], array_values(array_intersect($strict, ['kill', 'escort'])));
    $this->assertEqualsCanonicalizing(['interact', 'investigate'], array_values(array_intersect($anchored, ['interact', 'investigate'])));
    $this->assertEqualsCanonicalizing($service->getObjectiveTargetTypes(), array_merge($strict, $anchored));

    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/config/schemas/storyline_authoring_draft.schema.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $schema_types = $schema['$defs']['objective']['properties']['type']['enum'];
    $this->assertEqualsCanonicalizing($active_types, $schema_types);
    $this->assertContains('composite', $schema_types);
    $this->assertSame(
      ['type' => 'array', 'minItems' => 1, 'items' => ['$ref' => '#/$defs/objective']],
      $schema['$defs']['objective']['properties']['children']['type'] === 'array'
        ? array_intersect_key($schema['$defs']['objective']['properties']['children'], ['type' => TRUE, 'minItems' => TRUE, 'items' => TRUE])
        : []
    );

    $legacy = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/config/objective_type_options.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $legacy_types = array_map(fn(array $option): string => strtolower((string) $option['type']), $legacy['objective_options']);
    $this->assertEqualsCanonicalizing(array_keys($options_by_type), $legacy_types);
  }

  public function testStaleCatalogVersionsAndDeprecatedValuesAreExplicit(): void {
    $catalog = $this->catalog();
    $service = new ObjectiveTypeService($catalog);
    $original_set = $catalog->set(CanonicalCatalogService::SET_OBJECTIVE_TYPES);
    $original_entries = $this->seedEntries($catalog);

    $updated = $original_entries;
    foreach ($updated as &$entry) {
      if ($entry['entry_key'] === 'interact') {
        $entry['label'] = 'Interact (updated)';
      }
    }
    unset($entry);
    $published = $catalog->publishSet(CanonicalCatalogService::SET_OBJECTIVE_TYPES, $updated, $this->account(), [
      'schema_version' => $original_set['schema_version'],
      'label' => $original_set['label'],
      'description' => $original_set['description'],
    ]);
    $this->assertTrue($published['changed']);
    $this->assertNotSame($original_set['set_version'], $published['set_version']);

    $stale = $service->describeObjectiveTypeCatalogStaleness($original_set['set_version'], $original_set['schema_version'], $original_set['source_hash']);
    $this->assertTrue($stale['stale']);
    $this->assertFalse($stale['remapped']);
    $this->assertContains('set_version_mismatch', $stale['reasons']);
    $this->assertContains('source_hash_mismatch', $stale['reasons']);

    $current = $catalog->set(CanonicalCatalogService::SET_OBJECTIVE_TYPES);
    $fresh = $service->describeObjectiveTypeCatalogStaleness($current['set_version'], $current['schema_version'], $current['source_hash']);
    $this->assertFalse($fresh['stale']);
    $this->assertFalse($fresh['remapped']);
    $this->assertSame('current', $fresh['status']);

    $historical = $service->readObjectiveTypeCatalogVersion($original_set['set_version'], $this->validation());
    $this->assertSame($original_set['set_version'], $historical['set_version']);
    $this->assertSame($original_set['source_hash'], $historical['source_hash']);
    $historical_types = array_map(fn(array $option): string => strtolower((string) $option['type']), $historical['registry']['objective_options']);
    $this->assertEqualsCanonicalizing(['collect', 'kill', 'investigate', 'explore', 'escort', 'interact', 'composite'], $historical_types);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('canonical_catalog_set_version_missing:objective_types:9.9.9');
    $service->readObjectiveTypeCatalogVersion('9.9.9', $this->validation());
  }

  public function testBuilderAndGmToolAdvertiseCatalogAuthoringTypesExplicitly(): void {
    $catalog = $this->catalog();
    $service = new ObjectiveTypeService($catalog);
    $builder = new StorylineQuestRecordBuilder($service);
    $expected = implode(', ', $service->getAuthoringObjectiveTypeSlugs());

    $missing = $builder->rowErrors(['objective_id' => 'o1', 'type' => '']);
    $this->assertSame("Objective 'o1' has no type. Set type to one of: {$expected}.", $missing[0]);

    $composite = $builder->rowErrors(['objective_id' => 'o2', 'type' => 'composite', 'children' => []]);
    $this->assertSame("Objective 'o2' has type 'composite' and requires at least one child objective.", $composite[0]);
    $this->assertStringNotContainsString('deprecated', $composite[0]);

    $unknown = $builder->rowErrors(['objective_id' => 'o3', 'type' => 'teleport']);
    $this->assertStringContainsString('cannot express', $unknown[0]);
    $this->assertStringNotContainsString('deprecated', $unknown[0]);

    $context = $this->getMockBuilder(EditorGmToolContext::class)->disableOriginalConstructor()->getMock();
    $result = (new DescribeStorylineAuthoringContractTool($service))->execute([], $context);
    $this->assertArrayHasKey('objective_type_options', $result);
    $tool_types = array_map(fn(array $option): string => strtolower((string) $option['type']), $result['objective_type_options']);
    $this->assertEqualsCanonicalizing($service->getAuthoringObjectiveTypeSlugs(), $tool_types);
    $this->assertSame($service->getAuthoringObjectiveTypeSlugs(), $result['objective_type_authoring_allowed']);
    $this->assertSame($service->getDeprecatedObjectiveTypes(), $result['objective_type_deprecated']);
    $this->assertSame($service->getObjectiveTypeHandlerMap(), $result['objective_type_handlers']);
    $this->assertSame($service->getCompletionKinds(), $result['objective_type_completion_kinds']);
    $this->assertSame($catalog->set(CanonicalCatalogService::SET_OBJECTIVE_TYPES)['set_version'], $result['objective_type_catalog']['set_version']);
    $this->assertArrayHasKey('items', $result['objective_type_catalog']);
    $this->assertFalse($result['objective_type_catalog']['stale']);
  }

}
