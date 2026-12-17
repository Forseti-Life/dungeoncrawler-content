<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Covers immutable canonical catalog publication and active reads.
 *
 * @group dungeoncrawler_content
 * @group catalog
 */
class CanonicalCatalogServiceTest extends UnitTestCase {

  private SqliteConnection $database;

  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $options = ['database' => ':memory:'];
    $this->database = new SqliteConnection(SqliteConnection::open($options), $options);
    $schema = _dungeoncrawler_content_canonical_catalog_schema();
    $this->database->schema()->createTable('dc_canonical_catalog_sets', $schema['dc_canonical_catalog_sets']);
    $this->database->schema()->createTable('dc_canonical_catalog_entries', $schema['dc_canonical_catalog_entries']);
  }

  private function service(): CanonicalCatalogService {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(1700000000);
    return new CanonicalCatalogService($this->database, $time);
  }

  private function account(): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('getAccountName')->willReturn('gm-admin');
    return $account;
  }

  private function seedEntries(): array {
    $seed = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/config/catalog/objective_types.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    return $seed['entries'];
  }

  private function publish(array $entries): array {
    return $this->service()->publishSet('objective_types', $entries, $this->account(), [
      'schema_version' => 'objective-type-options-v1',
      'label' => 'Objective Types',
      'description' => 'Objective type catalog.',
    ]);
  }

  public function testImportSeedPublishesActiveAndDeprecatedEntries(): void {
    $service = $this->service();
    $receipt = $service->importSeed('objective_types', $this->account());
    $this->assertTrue($receipt['changed']);
    $this->assertSame('1.0.0', $receipt['set_version']);
    $this->assertSame(64, strlen($receipt['source_hash']));
    $set = $service->set('objective_types');
    $this->assertSame('1.0.0', $set['set_version']);
    $this->assertSame('objective-type-options-v1', $set['schema_version']);
    $active = $service->entries('objective_types');
    $this->assertCount(6, $active);
    $this->assertNotContains('composite', array_column($active, 'entry_key'));
    $all = $service->entries('objective_types', TRUE);
    $this->assertCount(7, $all);
    $this->assertContains('composite', array_column($all, 'entry_key'));
    $this->assertSame('deprecated', $service->entry('objective_types', 'composite', TRUE)['status']);
    $this->assertNull($service->entry('objective_types', 'composite'));
    $this->assertSame('count', $service->assertEntry('objective_types', 'collect')['payload']['handler']);
    $this->assertSame(7, (int) $this->database->query('SELECT COUNT(*) FROM {dc_canonical_catalog_entries}')->fetchField());
  }

  public function testReservedIdsSeedImportsSharedReservedWords(): void {
    $service = $this->service();
    $receipt = $service->importSeed('reserved_ids', $this->account());
    $this->assertTrue($receipt['changed']);
    $this->assertSame('reserved-ids-v1', $service->set('reserved_ids')['schema_version']);
    $reserved = $service->entries('reserved_ids');
    $this->assertCount(20, $reserved);
    $this->assertContains('available', array_column($reserved, 'entry_key'));
    $this->assertSame('reserved_identifier', $service->assertEntry('reserved_ids', 'available')['payload']['handler']);
    foreach ($reserved as $entry) {
      $this->assertSame($entry['entry_key'], $entry['payload']['word']);
    }
  }

  public function testUnchangedSeedImportIsNoOp(): void {
    $service = $this->service();
    $service->importSeed('objective_types', $this->account());
    $receipt = $service->importSeed('objective_types', $this->account());
    $this->assertFalse($receipt['changed']);
    $this->assertSame('1.0.0', $receipt['set_version']);
    $this->assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM {dc_canonical_catalog_sets}')->fetchField());
    $this->assertSame(7, (int) $this->database->query('SELECT COUNT(*) FROM {dc_canonical_catalog_entries}')->fetchField());
  }

  public function testChangedEntriesBumpPatchVersionAndPreserveHistory(): void {
    $service = $this->service();
    $service->importSeed('objective_types', $this->account());
    $entries = $this->seedEntries();
    $entries[0]['label'] = 'Gather';
    $receipt = $this->publish($entries);
    $this->assertTrue($receipt['changed']);
    $this->assertSame('1.0.1', $receipt['set_version']);
    $this->assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM {dc_canonical_catalog_sets} WHERE {is_current} = 1')->fetchField());
    $this->assertSame(2, (int) $this->database->query('SELECT COUNT(*) FROM {dc_canonical_catalog_sets}')->fetchField());
    $this->assertSame(14, (int) $this->database->query('SELECT COUNT(*) FROM {dc_canonical_catalog_entries}')->fetchField());
    $this->assertSame('Gather', $service->entry('objective_types', 'collect')['label']);
    $this->assertSame('1.0.0', $this->database->query('SELECT {set_version} FROM {dc_canonical_catalog_entries} WHERE {entry_key} = :key AND {label} = :label', [
      ':key' => 'collect',
      ':label' => 'Collect',
    ])->fetchField());
  }

  public function testHandlerlessEntryIsRejectedBeforePublication(): void {
    $entries = $this->seedEntries();
    unset($entries[0]['payload']['handler']);
    try {
      $this->publish($entries);
      $this->fail('Handlerless entry was published.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('canonical_catalog_entry_handler_unknown:objective_types:collect:', $exception->getMessage());
    }
    $this->assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM {dc_canonical_catalog_sets}')->fetchField());
    $this->assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM {dc_canonical_catalog_entries}')->fetchField());
  }

  public function testPublicationFailureRollsBackCurrentSetSwitch(): void {
    $service = $this->service();
    $service->importSeed('objective_types', $this->account());
    $this->database->schema()->dropTable('dc_canonical_catalog_entries');
    $entries = $this->seedEntries();
    $entries[0]['label'] = 'Gather';
    try {
      $this->publish($entries);
      $this->fail('Publication succeeded without entry storage.');
    }
    catch (\Throwable) {
    }
    $this->assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM {dc_canonical_catalog_sets}')->fetchField());
    $this->assertSame('1.0.0', $this->database->query('SELECT {set_version} FROM {dc_canonical_catalog_sets} WHERE {is_current} = 1')->fetchField());
  }

  public function testDiffReportsAddedChangedAndRemovedEntries(): void {
    $service = $this->service();
    $service->importSeed('objective_types', $this->account());
    $entries = $this->seedEntries();
    $entries[0]['label'] = 'Gather';
    unset($entries[1]);
    $entries[] = [
      'entry_key' => 'inspect',
      'label' => 'Inspect',
      'description' => 'Examine a target.',
      'sort_order' => 99,
      'status' => 'active',
      'payload' => ['type' => 'inspect', 'label' => 'Inspect', 'handler' => 'count'],
    ];
    $diff = $service->diff('objective_types', array_values($entries));
    $this->assertTrue($diff['changed_any']);
    $this->assertSame(['inspect'], $diff['added']);
    $this->assertSame(['collect'], $diff['changed']);
    $this->assertSame(['kill'], $diff['removed']);
  }

}
