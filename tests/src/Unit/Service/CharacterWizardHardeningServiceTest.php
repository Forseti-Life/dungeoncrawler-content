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
    $this->assertSame(['status' => 0, 'lifecycle_state' => 'campaign_draft'], $this->buildService()->getCompletionFields($data, 1));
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
    $runtime = (object) [
      'id' => 8204,
      'campaign_id' => 1168,
      'uid' => 1,
      'name' => 'Pipkin Thistledown',
      'character_data' => json_encode(['name' => 'Pipkin Thistledown', 'class' => 'wizard']),
    ];
    $library = (object) ['id' => 8205, 'campaign_id' => 0];
    $canonical = [
      'name' => 'Pipkin Thistledown',
      'level' => 1,
      'experience_points' => 0,
      'ancestry' => 'halfling',
      'class' => 'wizard',
    ];

    $characters = $this->createMock(CharacterManager::class);
    $characters->expects($this->exactly(2))
      ->method('loadCharacter')
      ->willReturnOnConsecutiveCalls($runtime, $library);
    $characters->expects($this->once())
      ->method('canonicalizeCharacterData')
      ->willReturn($canonical);
    $characters->expects($this->once())
      ->method('extractHotColumnsFromData')
      ->with($canonical)
      ->willReturn(['hp_current' => 7, 'hp_max' => 7, 'armor_class' => 13, 'experience_points' => 0]);

    $insert = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fields', 'execute'])
      ->getMock();
    $insert->method('fields')->willReturnSelf();
    $insert->method('execute')->willReturn(8205);
    $database = $this->createMock(Connection::class);
    $database->expects($this->once())
      ->method('insert')
      ->with('dc_campaign_characters')
      ->willReturn($insert);
    $database->expects($this->never())->method('update');

    $resolver = $this->createMock(CampaignCharacterRuntimeResolverService::class);
    $resolver->expects($this->once())
      ->method('upsertRuntimeRecord')
      ->with(1168, $runtime, $library)
      ->willReturn(['id' => 8204, 'state_data' => '{"campaignId":"1168","instanceId":"pc-1168-8205"}']);
    $resolver->expects($this->once())
      ->method('ensureCanonicalLibraryFollowerDataset')
      ->with(8205);

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1234);
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('library-uuid');
    $service = new CharacterWizardHardeningService(
      $characters,
      $database,
      $resolver,
      $time,
      $uuid,
      $this->createMock(AccountProxyInterface::class),
    );

    $service->ensureCampaignCharacterHasCanonicalSource(8204, 1168);
  }

}
