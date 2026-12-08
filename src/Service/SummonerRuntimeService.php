<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Summoner Eidolon, manifestation, evolution, and Act Together state.
 */
final class SummonerRuntimeService {

  public function __construct(
    private readonly FocusSpellRuntimeService $focus =
      new FocusSpellRuntimeService()
  ) {}

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $type = strtolower(trim((string) (
      $character_data['som_state']['eidolon']['type']
      ?? $character_data['eidolon_type']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($type !== '' && !isset(CharacterManager::EIDOLONS['types'][$type])) {
      throw new \RuntimeException("Unsupported Summoner eidolon '{$type}'.");
    }
    $character_data['som_state'] = is_array(
      $character_data['som_state'] ?? NULL
    ) ? $character_data['som_state'] : [];
    $existing = is_array($character_data['som_state']['eidolon'] ?? NULL)
      ? $character_data['som_state']['eidolon']
      : [];
    $character_data['som_state']['eidolon'] = array_replace_recursive([
      'type' => $type,
      'name' => $type !== ''
        ? (string) CharacterManager::EIDOLONS['types'][$type]['name']
        : 'Eidolon',
      'manifested' => TRUE,
      'dismissed' => FALSE,
      'melded' => FALSE,
      'unfettered_round' => NULL,
      'unfetter_expires_round' => 0,
      'evolutions' => [],
      'level' => $this->level($character_data),
    ], $existing);
    $character_data['som_state']['eidolon']['level'] = $this->level(
      $character_data
    );
    return $this->focus->initialize($character_data);
  }

  /**
   * Select the permanent eidolon type.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectEidolon(array $character_data, string $type): array {
    $type = strtolower(trim($type));
    $template = CharacterManager::EIDOLONS['types'][$type] ?? NULL;
    if (!is_array($template)) {
      throw new \RuntimeException("Unsupported Summoner eidolon '{$type}'.");
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) (
      $character_data['som_state']['eidolon']['type'] ?? ''
    );
    if ($existing !== '' && $existing !== $type) {
      throw new \RuntimeException(
        "Summoner eidolon '{$existing}' is permanent and cannot be changed to '{$type}'."
      );
    }
    $alignment = strtolower(trim((string) (
      $character_data['basicInfo']['alignment']
      ?? $character_data['alignment']
      ?? ''
    )));
    $restriction = strtolower((string) (
      $template['alignment_restriction'] ?? ''
    ));
    if ($restriction !== '' && $alignment !== ''
      && !str_contains($alignment, $restriction)) {
      throw new \RuntimeException(
        "Eidolon '{$type}' requires a {$restriction} alignment."
      );
    }
    $character_data['som_state']['eidolon'] = array_replace_recursive(
      $character_data['som_state']['eidolon'],
      [
        'type' => $type,
        'name' => (string) $template['name'],
        'base_stats' => (array) ($template['base_stats'] ?? []),
        'movement' => (array) ($template['movement'] ?? []),
        'attacks' => (array) ($template['attacks'] ?? []),
        'senses' => (array) ($template['senses'] ?? []),
        'skills' => (array) ($template['skills'] ?? []),
        'tradition' => (string) ($template['tradition'] ?? ''),
      ]
    );
    $character_data['eidolon_type'] = $type;
    $character_data['subclass'] = $type;
    $character_data['basicInfo']['subclass'] = $type;
    $character_data['som_state']['tradition'] =
      (string) $template['tradition'];
    return $character_data;
  }

  /**
   * Manifest, dismiss, or merge with the eidolon.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function manifest(
    array $character_data,
    bool $melded = FALSE
  ): array {
    $character_data = $this->initialize($character_data);
    $character_data['som_state']['eidolon']['manifested'] = TRUE;
    $character_data['som_state']['eidolon']['dismissed'] = FALSE;
    $character_data['som_state']['eidolon']['melded'] = $melded;
    return $character_data;
  }

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function dismiss(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $character_data['som_state']['eidolon']['manifested'] = FALSE;
    $character_data['som_state']['eidolon']['dismissed'] = TRUE;
    $character_data['som_state']['eidolon']['melded'] = FALSE;
    return $character_data;
  }

  /**
   * Grant a valid evolution from the selected eidolon template.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function addEvolution(
    array $character_data,
    string $evolution_id
  ): array {
    $character_data = $this->initialize($character_data);
    $type = (string) $character_data['som_state']['eidolon']['type'];
    $available = CharacterManager::EIDOLONS['types'][$type]['evolutions'] ?? [];
    $evolution = NULL;
    foreach ($available as $candidate) {
      if (($candidate['id'] ?? '') === $evolution_id) {
        $evolution = $candidate;
        break;
      }
    }
    if (!is_array($evolution)
      || (int) ($evolution['level_req'] ?? 1) > $this->level($character_data)) {
      throw new \RuntimeException(
        "Evolution '{$evolution_id}' is not available for this eidolon and level."
      );
    }
    $ids = array_column(
      (array) $character_data['som_state']['eidolon']['evolutions'],
      'id'
    );
    if (!in_array($evolution_id, $ids, TRUE)) {
      $character_data['som_state']['eidolon']['evolutions'][] = $evolution;
    }
    return $character_data;
  }

  /**
   * Build the canonical Act Together action packet.
   *
   * @param array<string, mixed> $summoner_action
   * @param array<string, mixed> $eidolon_action
   *
   * @return array<string, mixed>
   */
  public function actTogether(
    array $summoner_action,
    array $eidolon_action
  ): array {
    return [
      'action_cost' => 1,
      'execution_order' => ['eidolon', 'summoner'],
      'eidolon_action' => $eidolon_action,
      'summoner_action' => $summoner_action,
    ];
  }

  /**
   * Let the eidolon travel beyond the Summoner for one minute.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function unfetter(array $character_data, int $round): array {
    $character_data = $this->initialize($character_data);
    $character_data['som_state']['eidolon']['unfettered_round'] = $round;
    $character_data['som_state']['eidolon']['unfetter_expires_round'] =
      max(0, $round) + 10;
    return $character_data;
  }

  /**
   * Resolve the eidolon distance limit at movement or expiry time.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array{
   *   state:array<string,mixed>,
   *   allowed:bool,
   *   unfetter_active:bool,
   *   expired:bool,
   *   unmanifested:bool
   * }
   */
  public function resolveEidolonDistance(
    array $character_data,
    int $round,
    int $distance_ft
  ): array {
    $character_data = $this->initialize($character_data);
    $expires_round = max(0, (int) (
      $character_data['som_state']['eidolon']['unfetter_expires_round']
      ?? 0
    ));
    $active = $expires_round > $round;
    $expired = $expires_round > 0 && !$active;
    $distance_ft = max(0, $distance_ft);
    $unmanifested = FALSE;
    if ($expired) {
      $character_data['som_state']['eidolon']['unfettered_round'] = NULL;
      $character_data['som_state']['eidolon']['unfetter_expires_round'] = 0;
      if ($distance_ft > 100
        && !empty(
          $character_data['som_state']['eidolon']['manifested']
        )) {
        $character_data = $this->dismiss($character_data);
        $unmanifested = TRUE;
      }
    }
    return [
      'state' => $character_data,
      'allowed' => $active
        || (!$unmanifested && $distance_ft <= 100),
      'unfetter_active' => $active,
      'expired' => $expired,
      'unmanifested' => $unmanifested,
    ];
  }

  /**
   * Expand eidolon senses from the approved feat.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function expandSenses(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $senses = (array) $character_data['som_state']['eidolon']['senses'];
    foreach (['low-light-vision', 'darkvision', 'scent'] as $sense) {
      if (!in_array($sense, $senses, TRUE)) {
        $senses[] = $sense;
      }
    }
    $character_data['som_state']['eidolon']['senses'] = $senses;
    return $character_data;
  }

  /**
   * @param array<string, mixed> $character_data
   */
  private function level(array $character_data): int {
    return max(1, (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    ));
  }

}
