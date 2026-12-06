<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Shared damage-mutation seam for strike/spell onboarding.
 */
class UnifiedDamageEngine {

  protected CombatEncounterStore $encounterStore;
  protected NumberGenerationService $numberGenerationService;
  protected CombatResolutionContractService $combatResolutionContractService;
  protected ?HPManager $hpManager;

  public function __construct(
    CombatEncounterStore $encounter_store,
    NumberGenerationService $number_generation_service,
    CombatResolutionContractService $combat_resolution_contract_service,
    ?HPManager $hp_manager = NULL
  ) {
    $this->encounterStore = $encounter_store;
    $this->numberGenerationService = $number_generation_service;
    $this->combatResolutionContractService = $combat_resolution_contract_service;
    $this->hpManager = $hp_manager;
  }

  /**
   * Apply one already-resolved damage component through the HP domain owner.
   *
   * @param array<string, mixed> $source
   *
   * @return array<string, mixed>
   */
  public function applyDamageMutation(
    int $participant_id,
    int $amount,
    string $damage_type,
    array $source,
    int $encounter_id,
    bool $is_nonlethal = FALSE,
    bool $is_critical = FALSE
  ): array {
    if ($this->hpManager === NULL) {
      throw new \RuntimeException(
        'Unified damage application requires HPManager.'
      );
    }
    return $this->hpManager->applyDamage(
      $participant_id,
      $amount,
      $damage_type,
      $source,
      $encounter_id,
      $is_nonlethal,
      $is_critical
    );
  }

  /**
   * Apply one already-resolved healing amount through the HP domain owner.
   *
   * @param array<string, mixed>|string $source
   *
   * @return array<string, mixed>
   */
  public function applyHealingMutation(
    int $participant_id,
    int $amount,
    array|string $source,
    int $encounter_id
  ): array {
    if ($this->hpManager === NULL) {
      throw new \RuntimeException(
        'Unified healing application requires HPManager.'
      );
    }

    return $this->hpManager->applyHealing(
      $participant_id,
      $amount,
      $source,
      $encounter_id
    );
  }

  public function applyTemporaryHpMutation(
    int $participant_id,
    int $amount,
    array|string $source,
    int $encounter_id
  ): array {
    if ($this->hpManager === NULL) {
      throw new \RuntimeException(
        'Unified HP service cannot apply temporary Hit Points.'
      );
    }
    return $this->hpManager->applyTemporaryHP(
      $participant_id,
      $amount,
      $source,
      $encounter_id
    );
  }

  public function canRevive(): bool {
    return $this->hpManager !== NULL;
  }

  /**
   * Apply one resolved revival through HPManager.
   */
  public function applyReviveMutation(
    int $participant_id,
    int $hp,
    int $dying_value,
    string $source,
    int $encounter_id
  ): array {
    if ($this->hpManager === NULL) {
      throw new \RuntimeException(
        'Unified revival application requires HPManager.'
      );
    }
    return $this->hpManager->reviveAtHp(
      $participant_id,
      $hp,
      $dying_value,
      $source,
      $encounter_id
    );
  }

  /**
   * Generic canonical damage packet builder for converged mutation lanes.
   *
   * @param array<int, string> $tags
   * @param array<string, mixed> $metadata
   *
   * @return array<string, mixed>
   */
  public function buildDamageApplicationPacket(
    string $source_entity_ref,
    string $target_entity_ref,
    string $delivery_mode,
    int $amount,
    string $damage_type,
    array $tags = [],
    array $metadata = []
  ): array {
    return $this->combatResolutionContractService->buildDamageApplicationPacket(
      $source_entity_ref,
      $target_entity_ref,
      $delivery_mode,
      $amount,
      $damage_type,
      $tags,
      $metadata
    );
  }

  /**
   * Build canonical strike damage packet + mutation projection.
   *
   * @param array<string, mixed> $weapon
   * @param array<string, mixed> $attack_result
   * @param array<string, mixed> $target_participant
   * @param array<string, mixed> $updated_target
   *
   * @return array{damage_packet: ?array<string, mixed>, mutations: array<int, array<string, mixed>>}
   */
  public function resolveStrikeDamage(
    string $actor_id,
    string $target_id,
    int $encounter_id,
    array $weapon,
    array $attack_result,
    array $target_participant,
    array $updated_target
  ): array {
    if (empty($attack_result['damage_dealt'])) {
      return ['damage_packet' => NULL, 'mutations' => []];
    }

    $damage_amount = (int) ($attack_result['damage_dealt'] ?? 0);
    $damage_type = (string) ($weapon['damage_type'] ?? 'physical');
    $damage_packet = $this->combatResolutionContractService->buildDamageApplicationPacket(
      $actor_id,
      $target_id,
      'attack',
      $damage_amount,
      $damage_type,
      [$weapon['weapon_category'] ?? 'strike'],
      [
        'encounter_id' => $encounter_id,
        'weapon_name' => (string) ($weapon['name'] ?? $weapon['weapon_name'] ?? 'strike'),
        'degree' => (string) ($attack_result['degree'] ?? ''),
        'roll' => $attack_result['roll'] ?? NULL,
        'total' => $attack_result['total'] ?? NULL,
        'target_ac' => $attack_result['target_ac'] ?? NULL,
      ]
    );

    return [
      'damage_packet' => $damage_packet,
      'mutations' => [[
        'entity' => $target_id,
        'field' => 'hp',
        'from' => $target_participant['hp'] ?? NULL,
        'to' => $updated_target['hp'] ?? ($attack_result['damage_result']['new_hp'] ?? NULL),
      ]],
    ];
  }

}
