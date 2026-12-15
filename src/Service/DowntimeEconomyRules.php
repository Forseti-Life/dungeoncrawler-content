<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical downtime currency, service, hireling, and subsistence rules.
 */
final class DowntimeEconomyRules {

  /**
   * PF2e currency denominations in copper-piece equivalents.
   * 10 cp = 1 sp, 10 sp = 1 gp, 10 gp = 1 pp.
   */
  public const CURRENCY_EXCHANGE_RATES = [
    'cp' => 1,
    'sp' => 10,
    'gp' => 100,
    'pp' => 1000,
  ];

  /**
   * Convert an amount from one currency denomination to another.
   *
   * Returns a float so callers can detect partial conversions.
   * E.g. convertCurrency(10, 'cp', 'sp') = 1.0
   *      convertCurrency(10, 'sp', 'gp') = 1.0
   *      convertCurrency(10, 'gp', 'pp') = 1.0
   */
  public static function convertCurrency(int $amount, string $from, string $to): float {
    $rates = self::CURRENCY_EXCHANGE_RATES;
    if (!isset($rates[$from], $rates[$to])) {
      throw new \InvalidArgumentException("Unknown denomination: from={$from} to={$to}");
    }
    return ($amount * $rates[$from]) / $rates[$to];
  }

  public static function currencyDenominationsToCopper(array $currency): int {
    return max(
      0,
      (int) round(
        ((float) ($currency['pp'] ?? 0) * 1000)
        + ((float) ($currency['gp'] ?? 0) * 100)
        + ((float) ($currency['sp'] ?? 0) * 10)
        + (float) ($currency['cp'] ?? 0)
      )
    );
  }

  public static function copperToCurrencyDenominations(int $total_cp): array {
    $remaining = max(0, $total_cp);
    $pp = intdiv($remaining, 1000);
    $remaining %= 1000;
    $gp = intdiv($remaining, 100);
    $remaining %= 100;
    $sp = intdiv($remaining, 10);
    $cp = $remaining % 10;

    return [
      'cp' => $cp,
      'sp' => $sp,
      'gp' => $gp,
      'pp' => $pp,
    ];
  }

  public static function normalizeCurrencyDenominations(array $currency, ?float $gold_fallback = NULL): array {
    $normalized_input = [];
    if ($currency !== []) {
      if (!isset($currency['cp'], $currency['sp'], $currency['gp'], $currency['pp'])
        && (isset($currency['gold']) || isset($currency['silver']) || isset($currency['copper']) || isset($currency['platinum']))) {
        $normalized_input = [
          'cp' => (float) ($currency['copper'] ?? 0),
          'sp' => (float) ($currency['silver'] ?? 0),
          'gp' => (float) ($currency['gold'] ?? 0),
          'pp' => (float) ($currency['platinum'] ?? 0),
        ];
      }
      else {
        $normalized_input = [
          'cp' => (float) ($currency['cp'] ?? 0),
          'sp' => (float) ($currency['sp'] ?? 0),
          'gp' => (float) ($currency['gp'] ?? 0),
          'pp' => (float) ($currency['pp'] ?? 0),
        ];
      }
    }

    $total_cp = self::currencyDenominationsToCopper($normalized_input);
    if ($total_cp <= 0 && $gold_fallback !== NULL) {
      $total_cp = max(0, (int) round($gold_fallback * 100));
    }

    return self::copperToCurrencyDenominations($total_cp);
  }

  public static function currencyDenominationsToGoldValue(array $currency): float {
    return round(self::currencyDenominationsToCopper($currency) / 100, 2);
  }

  /**
   * PF2e hireling catalog (CRB Table 6-6).
   * unskilled = +0 all skills; skilled = +4 specialty, +0 otherwise.
   * Rates in copper pieces per day (base). Double when in_danger = true.
   */
  public const HIRELINGS = [
    'unskilled' => [
      'id'            => 'hireling-unskilled',
      'name'          => 'Unskilled Hireling',
      'skill_bonus'   => 0,
      'specialty'     => NULL,
      'base_rate_cp'  => 1,   // 1 cp/day
      'danger_rate_cp' => 2,
    ],
    'skilled' => [
      'id'              => 'hireling-skilled',
      'name'            => 'Skilled Hireling',
      'specialty_bonus' => 4,
      'other_bonus'     => 0,
      'base_rate_cp'    => 100,  // 1 gp/day
      'danger_rate_cp'  => 200,
    ],
  ];

  /**
   * Return hireling daily cost in copper pieces.
   * Doubles when adventuring into danger (CRB Chapter 6).
   */
  public static function hirelingDailyCost(string $type, bool $in_danger = FALSE): int {
    $entry = self::HIRELINGS[$type] ?? NULL;
    if ($entry === NULL) {
      throw new \InvalidArgumentException("Unknown hireling type: {$type}");
    }
    return $in_danger ? $entry['danger_rate_cp'] : $entry['base_rate_cp'];
  }

  /**
   * PF2e spellcasting services catalog (CRB Chapter 6).
   * Availability: uncommon.
   * Total cost = table_price_cp + material_component_cp + surcharge_cp.
   * Surcharge applies for uncommon spells and spells with casting time > 2 actions.
   */
  public const SPELLCASTING_SERVICES = [
    'availability' => 'uncommon',
    'surcharge_uncommon_cp' => 50,   // +5 sp for uncommon spell
    'surcharge_long_cast_cp' => 100, // +1 gp for casting time > 2 actions
    'levels' => [
      1 => ['table_price_cp' => 200,   'material_component_cp' => 0],   // 2 gp
      2 => ['table_price_cp' => 600,   'material_component_cp' => 0],   // 6 gp
      3 => ['table_price_cp' => 1200,  'material_component_cp' => 0],   // 12 gp
      4 => ['table_price_cp' => 2000,  'material_component_cp' => 0],   // 20 gp
      5 => ['table_price_cp' => 3000,  'material_component_cp' => 0],   // 30 gp
      6 => ['table_price_cp' => 6000,  'material_component_cp' => 0],   // 60 gp
      7 => ['table_price_cp' => 10000, 'material_component_cp' => 0],   // 100 gp
      8 => ['table_price_cp' => 20000, 'material_component_cp' => 0],   // 200 gp
      9 => ['table_price_cp' => 30000, 'material_component_cp' => 0],   // 300 gp
      10 => ['table_price_cp' => 60000, 'material_component_cp' => 0],  // 600 gp (uncommon-only)
    ],
  ];

  /**
   * Calculate total cost for a spellcasting service in copper pieces.
   *
   * @param int $spell_level Spell level (1-10).
   * @param int $material_cp Material component cost in cp (default 0).
   * @param bool $uncommon Whether the spell is uncommon (adds surcharge).
   * @param bool $long_cast Whether casting time > 2 actions (adds surcharge).
   */
  public static function spellcastingServiceCost(int $spell_level, int $material_cp = 0, bool $uncommon = FALSE, bool $long_cast = FALSE): int {
    $levels = self::SPELLCASTING_SERVICES['levels'];
    if (!isset($levels[$spell_level])) {
      throw new \InvalidArgumentException("Invalid spell level: {$spell_level}");
    }
    $total = $levels[$spell_level]['table_price_cp'] + $material_cp;
    if ($uncommon) {
      $total += self::SPELLCASTING_SERVICES['surcharge_uncommon_cp'];
    }
    if ($long_cast) {
      $total += self::SPELLCASTING_SERVICES['surcharge_long_cast_cp'];
    }
    return $total;
  }

  /**
   * Subsist action definition (CRB Chapter 9 — Downtime).
   * Survival or Society check; success means subsistence standard met at no coin cost.
   */
  public const SUBSIST_ACTION = [
    'id'           => 'subsist',
    'name'         => 'Subsist',
    'skills'       => ['Survival', 'Society'],
    'action_type'  => 'downtime',
    'dc'           => 15,
    'success'      => ['subsistence_met' => TRUE, 'cost_cp' => 0],
    'failure'      => ['subsistence_met' => FALSE, 'note' => 'Must pay normal subsistence cost or go hungry'],
    'note'         => 'Using Society represents finding charitable sources (urban); Survival means foraging.',
  ];
}
