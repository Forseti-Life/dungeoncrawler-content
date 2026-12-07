<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService;
use Drupal\dungeoncrawler_content\Service\CharacterManager;
use Drupal\dungeoncrawler_content\Service\CharacterWizardHardeningService;
use PHPUnit\Framework\TestCase;

/**
 * Tests progress and completion without writing character records.
 *
 * @group dungeoncrawler_content
 */
class CharacterWizardHardeningServiceTest extends TestCase {

  private function buildService(): CharacterWizardHardeningService {
    return new CharacterWizardHardeningService(
      $this->createMock(CharacterManager::class),
      $this->createMock(Connection::class),
      $this->createMock(CampaignCharacterRuntimeResolverService::class),
      $this->createMock(TimeInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(AccountProxyInterface::class),
    );
  }

  public function testReviewIsNotCompletion(): void {
    $result = $this->buildService()->advanceProgress(['step' => 7], 7, FALSE);
    $this->assertSame(8, $result['step']);
    $this->assertFalse($result['wizard_complete']);
  }

  public function testNativeEditsKeepCanonicalDefinitionInItsLibrary(): void {
    $data = ['actor_id' => 'original-scout', 'canonical_actor_version' => '1.0.0', 'canonical_definition' => ['metadata' => NULL]];
    $this->assertSame(['status' => 1, 'lifecycle_state' => 'canonical_template'], $this->buildService()->getCompletionFields($data, 0));
    $this->assertSame(['status' => 0, 'lifecycle_state' => 'campaign_runtime'], $this->buildService()->getCompletionFields($data, 1));
  }

  public function testEarlierEditsPreserveUnlockedProgressAndCompletion(): void {
    $service = $this->buildService();
    $draft = $service->advanceProgress(['step' => 6], 2, FALSE);
    $this->assertSame(6, $draft['step']);
    $this->assertFalse($draft['wizard_complete']);

    $complete = $service->advanceProgress(['step' => 8, 'wizard_complete' => TRUE], 2, FALSE);
    $this->assertSame(8, $complete['step']);
    $this->assertTrue($complete['wizard_complete']);
  }

  public function testFinalSubmissionRequiresResolvedSelectionsAndSyncsMirror(): void {
    $service = $this->buildService();
    $blocked = $service->advanceProgress(['step' => 8], 8, TRUE);
    $this->assertFalse($blocked['wizard_complete']);

    $complete = $service->advanceProgress($blocked, 8, FALSE);
    $this->assertTrue($complete['wizard_complete']);
    $complete = $service->syncWizardDraftFromCharacterData($complete);
    $this->assertTrue($complete['wizard']['wizard_complete']);
    $this->assertSame(8, $complete['wizard']['step']);

    $changed = $service->advanceProgress($complete, 4, TRUE);
    $this->assertFalse($changed['wizard_complete']);
  }

  public function testOutOfRangeSubmissionIsRejected(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->buildService()->advanceProgress(['step' => 1], 9, FALSE);
  }

  public function testEditedIdentityWinsOverCanonicalAndWizardMirrors(): void {
    $result = $this->buildService()->syncWizardDraftFromCharacterData([
      'name' => 'Current Hero', 'alignment' => 'N', 'backstory' => '',
      'basicInfo' => ['name' => 'Stale Hero', 'alignment' => 'LG', 'backstory' => 'Stale history'],
      'wizard' => ['name' => 'Older Hero'],
    ]);
    $this->assertSame('Current Hero', $result['basicInfo']['name']);
    $this->assertSame('N', $result['basicInfo']['alignment']);
    $this->assertSame('', $result['basicInfo']['backstory']);
    $this->assertSame($result['basicInfo'], $result['wizard']['basicInfo']);
    $this->assertSame('Current Hero', $result['wizard']['name']);
  }

  public function testCampaignCompletionMaterializesRuntimeStateThroughResolver(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->never())->method('insert');
    $user = $this->createMock(AccountProxyInterface::class);
    $resolver = $this->createMock(CampaignCharacterRuntimeResolverService::class);
    $resolver->expects($this->once())
      ->method('initializeCampaignCharacter')
      ->with(1168, 8204, $user)
      ->willReturn(['id' => 8204]);
    $resolver->expects($this->never())->method('ensureCanonicalLibraryFollowerDataset');
    $service = new CharacterWizardHardeningService(
      $this->createMock(CharacterManager::class),
      $database,
      $resolver,
      $this->createMock(TimeInterface::class),
      $this->createMock(UuidInterface::class),
      $user,
    );

    $service->initializeCampaignCharacter(8204, 1168);
  }

}
