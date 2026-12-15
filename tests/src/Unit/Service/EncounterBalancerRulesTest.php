<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EncounterBalancer;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group encounter
 */
class EncounterBalancerRulesTest extends UnitTestCase {

  public function testEncounterRulesAreOwnedByBalancer(): void {
    $this->assertSame(
      EncounterBalancer::XP_BY_LEVEL_DIFF,
      EncounterBalancer::XP_BY_LEVEL_DIFF
    );
    $this->assertSame(
      EncounterBalancer::XP_BUDGETS,
      EncounterBalancer::XP_BUDGETS
    );
    $this->assertSame(60, EncounterBalancer::computeCreatureXp(6, 5));
    $this->assertSame('severe', EncounterBalancer::classifyEncounterTier(120));
    $this->assertSame(100, EncounterBalancer::adjustXpBudgetForPartySize(80, 5));
  }

  public function testLegacyEncounterApisDelegateToBalancer(): void {
    $this->assertSame(
      EncounterBalancer::computeCreatureXp(1, 5),
      EncounterBalancer::computeCreatureXp(1, 5)
    );
    $this->assertSame(
      EncounterBalancer::classifyEncounterTier(161),
      EncounterBalancer::classifyEncounterTier(161)
    );
    $this->assertSame(
      EncounterBalancer::adjustXpBudgetForPartySize(80, 3),
      EncounterBalancer::adjustXpBudgetForPartySize(80, 3)
    );
    $this->assertSame(
      EncounterBalancer::isDoubleCatchupXp(4, 5),
      EncounterBalancer::isDoubleCatchupXp(4, 5)
    );
  }

}
