<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Cleric deity, doctrine, font, domain, and channel state.
 */
final class ClericRuntimeService {

  public const DOCTRINES = ['cloistered_cleric', 'warpriest'];
  public const FONTS = ['heal', 'harm'];

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $doctrine = strtolower(trim((string) (
      $character_data['cleric_state']['doctrine']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($doctrine !== '' && !in_array($doctrine, self::DOCTRINES, TRUE)) {
      throw new \RuntimeException(
        "Unsupported Cleric doctrine '{$doctrine}'."
      );
    }
    $character_data['cleric_state'] = array_replace_recursive([
      'doctrine' => $doctrine,
      'deity' => '',
      'divine_font' => '',
      'font_slots' => ['current' => 0, 'maximum' => 0],
      'domains' => [],
      'focus_spells' => [],
      'anathema_suspended' => FALSE,
      'channel_pending' => [],
    ], is_array($character_data['cleric_state'] ?? NULL)
      ? $character_data['cleric_state']
      : []);
    return $character_data;
  }

  /**
   * Select permanent Cleric doctrine.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectDoctrine(
    array $character_data,
    string $doctrine
  ): array {
    $doctrine = strtolower(trim($doctrine));
    if (!in_array($doctrine, self::DOCTRINES, TRUE)) {
      throw new \RuntimeException(
        "Unsupported Cleric doctrine '{$doctrine}'."
      );
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['cleric_state']['doctrine'];
    if ($existing !== '' && $existing !== $doctrine) {
      throw new \RuntimeException(
        "Cleric doctrine '{$existing}' cannot be changed to '{$doctrine}'."
      );
    }
    $character_data['cleric_state']['doctrine'] = $doctrine;
    $character_data['subclass'] = $doctrine;
    $character_data['basicInfo']['subclass'] = $doctrine;
    $character_data['class_proficiencies'] = is_array(
      $character_data['class_proficiencies'] ?? NULL
    ) ? $character_data['class_proficiencies'] : [];
    $character_data['class_proficiencies'] += [
      'simple_weapons' => 'trained',
      'unarmed' => 'trained',
      'unarmored' => 'trained',
      'spell_attack' => 'trained',
      'spell_dc' => 'trained',
    ];
    if ($doctrine === 'warpriest') {
      $character_data['class_proficiencies']['fortitude'] = 'expert';
      $character_data['class_proficiencies']['light_armor'] = 'trained';
      $character_data['class_proficiencies']['medium_armor'] = 'trained';
    }
    return $character_data;
  }

  /**
   * Bind deity, alignment, and legal divine font.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectDeity(
    array $character_data,
    string $deity,
    string $alignment,
    string $font,
    array $allowed_fonts
  ): array {
    $character_data = $this->initialize($character_data);
    $deity = trim($deity);
    $font = strtolower(trim($font));
    $allowed_fonts = array_values(array_unique(array_map(
      'strtolower',
      array_map('strval', $allowed_fonts)
    )));
    if ($deity === '') {
      throw new \InvalidArgumentException('Cleric requires a deity.');
    }
    if (!in_array($font, self::FONTS, TRUE)
      || !in_array($font, $allowed_fonts, TRUE)) {
      throw new \RuntimeException(
        "Divine font '{$font}' is not available for deity '{$deity}'."
      );
    }
    $character_data['cleric_state']['deity'] = $deity;
    $character_data['cleric_state']['divine_font'] = $font;
    $character_data['deity'] = $deity;
    $character_data['basicInfo']['deity'] = $deity;
    $character_data['basicInfo']['alignment'] = $alignment;
    $slots = max(
      1,
      1 + (int) floor(((int) (
        $character_data['abilities']['charisma']
        ?? $character_data['abilities']['cha']
        ?? 10
      ) - 10) / 2)
    );
    $character_data['cleric_state']['font_slots'] = [
      'current' => $slots,
      'maximum' => $slots,
      'spell' => $font,
    ];
    return $character_data;
  }

  /**
   * Grant a domain spell and its focus point.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function grantDomain(
    array $character_data,
    string $domain,
    string $initial_spell_id,
    ?string $advanced_spell_id = NULL
  ): array {
    $character_data = $this->initialize($character_data);
    $domain = strtolower(trim($domain));
    $initial_spell_id = strtolower(trim($initial_spell_id));
    if ($domain === '' || $initial_spell_id === '') {
      throw new \InvalidArgumentException(
        'Domain grant requires a domain and initial spell.'
      );
    }
    $domains = (array) $character_data['cleric_state']['domains'];
    $domains[$domain] = [
      'domain' => $domain,
      'initial_spell' => $initial_spell_id,
      'advanced_spell' => strtolower(trim((string) $advanced_spell_id)),
    ];
    $character_data['cleric_state']['domains'] = $domains;
    $spells = (array) $character_data['cleric_state']['focus_spells'];
    $spells[] = $initial_spell_id;
    if ($advanced_spell_id !== NULL && trim($advanced_spell_id) !== '') {
      $spells[] = strtolower(trim($advanced_spell_id));
    }
    $character_data['cleric_state']['focus_spells'] =
      array_values(array_unique($spells));
    $focus = is_array($character_data['resources']['focusPoints'] ?? NULL)
      ? $character_data['resources']['focusPoints']
      : ['current' => 0, 'max' => 0];
    $focus['max'] = min(3, (int) ($focus['max'] ?? 0) + 1);
    $focus['current'] = $focus['max'];
    $character_data['resources'] = is_array(
      $character_data['resources'] ?? NULL
    ) ? $character_data['resources'] : [];
    $character_data['resources']['focusPoints'] = $focus;
    return $character_data;
  }

  /**
   * Spend a divine font slot and record font spell data.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function spendFont(
    array $character_data,
    string $spell,
    int $rank
  ): array {
    $character_data = $this->initialize($character_data);
    $spell = strtolower(trim($spell));
    if (!in_array($spell, ['heal', 'harm'], TRUE)) {
      throw new \InvalidArgumentException(
        'Divine font can only spend heal or harm.'
      );
    }
    $font_slots = (array) $character_data['cleric_state']['font_slots'];
    if ((int) ($font_slots['current'] ?? 0) <= 0) {
      throw new \RuntimeException('No Divine Font slot remains.');
    }
    $font_slots['current']--;
    $character_data['cleric_state']['font_slots'] = $font_slots;
    $character_data['cleric_state']['channel_pending'] = [
      'spell' => $spell,
      'rank' => max(1, $rank),
    ];
    return $character_data;
  }

  /**
   * Resolve doctrine-specific proficiency deltas for a level.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<int, array{key:string,rank:string}>
   */
  public function doctrineDeltas(
    array $character_data,
    int $level
  ): array {
    $character_data = $this->initialize($character_data);
    $doctrine = (string) $character_data['cleric_state']['doctrine'];
    if ($doctrine === 'cloistered_cleric') {
      return match ($level) {
        3 => [['key' => 'spell_attack', 'rank' => 'expert'], ['key' => 'spell_dc', 'rank' => 'expert']],
        7 => [['key' => 'will', 'rank' => 'master']],
        11 => [['key' => 'simple_weapons', 'rank' => 'expert'], ['key' => 'unarmed', 'rank' => 'expert'], ['key' => 'spell_attack', 'rank' => 'master'], ['key' => 'spell_dc', 'rank' => 'master']],
        15 => [['key' => 'spell_attack', 'rank' => 'legendary'], ['key' => 'spell_dc', 'rank' => 'legendary']],
        default => [],
      };
    }
    if ($doctrine === 'warpriest') {
      return match ($level) {
        3 => [['key' => 'martial_weapons', 'rank' => 'trained']],
        7 => [['key' => 'simple_weapons', 'rank' => 'expert'], ['key' => 'unarmed', 'rank' => 'expert'], ['key' => 'favored_weapon', 'rank' => 'expert']],
        11 => [['key' => 'spell_attack', 'rank' => 'expert'], ['key' => 'spell_dc', 'rank' => 'expert']],
        15 => [['key' => 'fortitude', 'rank' => 'master'], ['key' => 'spell_attack', 'rank' => 'master'], ['key' => 'spell_dc', 'rank' => 'master']],
        default => [],
      };
    }
    return [];
  }

  /**
   * Suspend or restore deity abilities after anathema state changes.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function setAnathemaSuspended(
    array $character_data,
    bool $suspended
  ): array {
    $character_data = $this->initialize($character_data);
    $character_data['cleric_state']['anathema_suspended'] = $suspended;
    return $character_data;
  }

}
