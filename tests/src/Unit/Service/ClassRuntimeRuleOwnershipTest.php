<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\BardRuntimeService;
use Drupal\dungeoncrawler_content\Service\FocusSpellMetadata;
use Drupal\dungeoncrawler_content\Service\MagusRuntimeService;
use Drupal\dungeoncrawler_content\Service\OracleRuntimeService;
use Drupal\dungeoncrawler_content\Service\RangerRuntimeService;
use Drupal\dungeoncrawler_content\Service\SummonerRuntimeService;
use Drupal\dungeoncrawler_content\Service\WitchRuntimeService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group class_runtime
 */
class ClassRuntimeRuleOwnershipTest extends UnitTestCase {

  public function testOracleRulesAreOwnedByOracleRuntimeService(): void {
    $this->assertArrayHasKey('ancestors', OracleRuntimeService::ORACLE_MYSTERIES);
  }

  public function testWitchHexesAreOwnedByWitchRuntimeService(): void {
    $this->assertArrayHasKey('hex_cantrips', WitchRuntimeService::WITCH_HEXES);
  }

  public function testClassFocusRulesAreOwnedByTheirRuntimeServices(): void {
    $this->assertNotEmpty(BardRuntimeService::BARD_FOCUS_SPELLS);
    $this->assertNotEmpty(RangerRuntimeService::RANGER_WARDEN_SPELLS);
    $this->assertNotEmpty(MagusRuntimeService::MAGUS_FOCUS_SPELLS);
    $this->assertNotEmpty(SummonerRuntimeService::SUMMONER_FOCUS_SPELLS);
  }

  public function testEidolonsAreOwnedBySummonerRuntimeService(): void {
    $this->assertArrayHasKey(
      'angel',
      SummonerRuntimeService::EIDOLONS['types']
    );
  }

  public function testFocusPoolMetadataHasOneOwner(): void {
    $this->assertSame(
      FocusSpellMetadata::FOCUS_POOLS['oracle'],
      FocusSpellMetadata::getPoolConfig('oracle')
    );
  }

}
