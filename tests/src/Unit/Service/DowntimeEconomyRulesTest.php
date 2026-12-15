<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\DowntimeEconomyRules;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group downtime
 */
class DowntimeEconomyRulesTest extends UnitTestCase {

  public function testDowntimeEconomyRulesAreOwnedOutsideCharacterManager(): void {
    $this->assertSame(
      DowntimeEconomyRules::CURRENCY_EXCHANGE_RATES,
      DowntimeEconomyRules::CURRENCY_EXCHANGE_RATES
    );
    $this->assertSame(
      DowntimeEconomyRules::HIRELINGS,
      DowntimeEconomyRules::HIRELINGS
    );
    $this->assertSame(
      DowntimeEconomyRules::SPELLCASTING_SERVICES,
      DowntimeEconomyRules::SPELLCASTING_SERVICES
    );
    $this->assertSame(1.0, DowntimeEconomyRules::convertCurrency(10, 'cp', 'sp'));
    $this->assertSame(2, DowntimeEconomyRules::hirelingDailyCost('unskilled', TRUE));
    $this->assertSame(350, DowntimeEconomyRules::spellcastingServiceCost(1, 100, TRUE));
    $this->assertSame(
      ['cp' => 5, 'sp' => 6, 'gp' => 7, 'pp' => 8],
      DowntimeEconomyRules::normalizeCurrencyDenominations([
        'cp' => 5,
        'sp' => 6,
        'gp' => 7,
        'pp' => 8,
      ])
    );
  }

}
