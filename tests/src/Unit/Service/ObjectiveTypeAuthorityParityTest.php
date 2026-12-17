<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;
use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Verifies canonical catalog objective authority matches frozen source pins.
 *
 * @group dungeoncrawler_content
 * @group quest
 */
class ObjectiveTypeAuthorityParityTest extends UnitTestCase {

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

  private function validation(): StateValidationService {
    $validation = $this->createMock(StateValidationService::class);
    $validation->method('validateObjectiveTypeOptions')->willReturn(['valid' => TRUE]);
    return $validation;
  }

  public function testCatalogSourceSnapshotMatchesFrozenParityFixture(): void {
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/tests/fixtures/quest_subsystem/objective_type_snapshot.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $pin = (new ObjectiveTypeService($this->catalog()))->describeStorylineObjectiveTypeSource($this->validation());
    $this->assertSame($fixture['snapshot'], $pin['snapshot']);
    $this->assertSame($fixture['snapshot_hash'], $pin['snapshot_hash']);
    $this->assertSame('460a12e681d01a9e921f8e6a61d33ad4adbcc63f4aa3cba7a1a1c01a19bd35a8', $pin['snapshot_hash']);
  }

  public function testAuthoringOptionsMatchLegacyObjectiveSeed(): void {
    $legacy = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/config/objective_type_options.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $service = new ObjectiveTypeService($this->catalog());
    $options = $service->getObjectiveTypeOptions();
    $this->assertSame($legacy['objective_options'], $options);
    $this->assertCount(7, $options);
    $this->assertNotSame([], $service->getObjectiveTypeDefinition('composite'));
  }

  public function testCapturedPinReplayResolvesCompositeWithoutCatalog(): void {
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/tests/fixtures/quest_subsystem/objective_type_snapshot.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $replay = (new ObjectiveTypeService())->withStorylineObjectiveTypeSource($fixture, $this->validation());
    $this->assertNotSame([], $replay->getObjectiveTypeDefinition('composite'));
    $this->assertSame('composite', $replay->getObjectiveTypeOptions()[6]['type']);
  }

  public function testMissingCatalogFailsLoudly(): void {
    $this->expectExceptionMessage('objective_type_canonical_catalog_missing');
    (new ObjectiveTypeService())->getObjectiveTypeOptions();
  }

}
