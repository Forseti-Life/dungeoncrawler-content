<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Resolves situational/positional modifiers for one strike attack instance.
 *
 * This service computes tactical context (flanking, cover, aquatic effects)
 * without rolling dice or mutating encounter state.
 */
class AttackModifierResolverService {

  protected ?MovementResolverService $movementResolver;
  protected ?ConditionManager $conditionManager;
  protected ?CombatEffectModifierService $combatEffectModifier;

  public function __construct(
    ?MovementResolverService $movement_resolver = NULL,
    ?ConditionManager $condition_manager = NULL,
    ?CombatEffectModifierService $combat_effect_modifier = NULL
  ) {
    $this->movementResolver = $movement_resolver;
    $this->conditionManager = $condition_manager;
    $this->combatEffectModifier = $combat_effect_modifier;
  }

  /**
   * Resolve strike-time situational modifiers.
   *
   * @param array $attacker
   * @param array $target
   * @param array $weapon
   * @param int $encounter_id
   * @param array<int, array<string, mixed>> $allies
   * @param array $dungeon_data
   *
   * @return array<string, mixed>
   */
  public function resolveStrikeContext(
    array $attacker,
    array $target,
    array $weapon,
    int $encounter_id,
    array $allies = [],
    array $dungeon_data = []
  ): array {
    $attacker_hex = $this->resolvePresentationHex($attacker, $dungeon_data);
    $target_hex = $this->resolvePresentationHex($target, $dungeon_data);
    $weapon_type = strtolower((string) ($weapon['type'] ?? 'melee'));
    $damage_type = strtolower((string) ($weapon['damage_type'] ?? ''));
    $is_melee_attack = $weapon_type === 'melee';

    $cover = ['tier' => 'none', 'ac_bonus' => 0];
    if ($this->movementResolver && !empty($dungeon_data)) {
      $cover = $this->movementResolver->calculateCover($attacker_hex, $target_hex, $dungeon_data);
    }

    $attacker_aquatic = $this->movementResolver
      ? $this->movementResolver->getAquaticModifiers($attacker, $dungeon_data)
      : ['is_underwater' => FALSE, 'flat_footed' => FALSE, 'slashing_penalty' => 0];
    $target_aquatic = $this->movementResolver
      ? $this->movementResolver->getAquaticModifiers($target, $dungeon_data)
      : ['is_underwater' => FALSE, 'flat_footed' => FALSE];

    $flanking = FALSE;
    $flanking_ally_id = NULL;
    if ($is_melee_attack && $this->movementResolver) {
      $attacker_reach_ft = $this->movementResolver->resolveCreatureReachFeet($attacker, $weapon);
      if ($this->combatEffectModifier !== NULL
        && $this->isUnarmedStrike($weapon)) {
        $attacker_reach_ft = max(
          $attacker_reach_ft,
          $this->combatEffectModifier->resolveReachPolicy(
            (string) ($attacker['entity_id'] ?? $attacker['id'] ?? '')
          )['unarmed_reach_ft']
        );
      }
      elseif ($this->combatEffectModifier !== NULL) {
        $traits = array_map(
          'strtolower',
          array_map('strval', (array) ($weapon['traits'] ?? []))
        );
        if (in_array('reach', $traits, TRUE)) {
          $attacker_reach_ft = max(
            $attacker_reach_ft,
            $this->combatEffectModifier->resolveReachPolicy(
              (string) ($attacker['entity_id'] ?? $attacker['id'] ?? '')
            )['weapon_reach_ft']
          );
        }
      }
      if ($this->canParticipantThreatenMelee($attacker, $encounter_id, $attacker_hex, $target_hex, $attacker_reach_ft)) {
        foreach ($allies as $ally) {
          if (!is_array($ally) || (int) ($ally['is_defeated'] ?? 0) === 1) {
            continue;
          }
          if (($ally['team'] ?? '') !== ($attacker['team'] ?? '')) {
            continue;
          }
          $ally_hex = $this->resolvePresentationHex($ally, $dungeon_data);
          $ally_reach_ft = $this->movementResolver->resolveCreatureReachFeet($ally, []);
          if ($this->combatEffectModifier !== NULL) {
            $ally_reach_ft = max(
              $ally_reach_ft,
              $this->combatEffectModifier->resolveReachPolicy(
                (string) ($ally['entity_id'] ?? $ally['id'] ?? '')
              )['unarmed_reach_ft']
            );
          }
          if (!$this->canParticipantThreatenMelee($ally, $encounter_id, $ally_hex, $target_hex, $ally_reach_ft)) {
            continue;
          }
          if ($this->movementResolver->isFlankingWithReach($attacker_hex, $target_hex, $ally_hex, $attacker_reach_ft, $ally_reach_ft)) {
            $flanking = TRUE;
            $flanking_ally_id = (int) ($ally['id'] ?? 0) ?: NULL;
            break;
          }
        }
      }
    }

    $attack_bonus_adjustment = 0;
    if (!empty($attacker_aquatic['is_underwater']) && $damage_type === 'slashing') {
      $attack_bonus_adjustment += (int) ($attacker_aquatic['slashing_penalty'] ?? -2);
    }
    if ($this->combatEffectModifier !== NULL) {
      $entity_ref = (string) (
        $attacker['entity_id'] ?? $attacker['id'] ?? ''
      );
      $active = $this->combatEffectModifier->resolve(
        $entity_ref,
        'attack',
        [
          'against_entity_ref' => (string) (
            $target['entity_id'] ?? $target['id'] ?? ''
          ),
          'weapon_type' => $weapon_type,
          'encounter_id' => $encounter_id,
          'traits' => (array) ($weapon['traits'] ?? []),
        ]
      );
      $attack_bonus_adjustment += (int) $active['value'];
    }

    $target_ac_adjustment = (int) ($cover['ac_bonus'] ?? 0);
    if (!empty($target_aquatic['flat_footed'])) {
      $target_ac_adjustment -= 2;
    }
    if ($flanking) {
      $target_ac_adjustment -= 2;
    }
    $attacker_ref = json_decode((string) ($attacker['entity_ref'] ?? '{}'), TRUE);
    $attacker_ref = is_array($attacker_ref) ? $attacker_ref : [];
    $target_ref = (string) ($target['entity_id'] ?? $target['id'] ?? '');
    $natural_difficult = $this->movementResolver
      && $this->movementResolver->isDifficultTerrain($target_hex, $dungeon_data);
    $natures_edge = !empty(
      $attacker_ref['features']['featEffects']['feat_overrides']['nature-s-edge']
    );
    $is_prey = in_array(
      $target_ref,
      array_map('strval', (array) (
        $attacker_ref['ranger_state']['prey'] ?? []
      )),
      TRUE
    );
    if ($natural_difficult && $natures_edge) {
      $target_ac_adjustment -= 2;
    }
    if (!$flanking && $is_prey && !empty(
      $attacker_ref['features']['featEffects']['feat_overrides']['side-by-side']
    )) {
      foreach ($allies as $ally) {
        $ally_ref = json_decode((string) ($ally['entity_ref'] ?? '{}'), TRUE);
        if (strtolower((string) (
          is_array($ally_ref) ? ($ally_ref['role'] ?? '') : ''
        )) === 'animal_companion'
          && $this->movementResolver
          && $this->movementResolver->isWithinReach(
            $this->resolvePresentationHex($ally, $dungeon_data),
            $target_hex,
            5
          )
          && $this->movementResolver->isWithinReach(
            $attacker_hex,
            $target_hex,
            5
          )) {
          $target_ac_adjustment -= 2;
          $flanking = TRUE;
          break;
        }
      }
    }

    $is_ranged = !$is_melee_attack;
    $aquatic_blocked = FALSE;
    if ($is_ranged && (!empty($attacker_aquatic['is_underwater']) || !empty($target_aquatic['is_underwater']))) {
      if (in_array($damage_type, ['bludgeoning', 'slashing'], TRUE)) {
        $aquatic_blocked = TRUE;
      }
    }

    return [
      'attack_bonus_adjustment' => $attack_bonus_adjustment,
      'target_ac_adjustment' => $target_ac_adjustment,
      'flanking' => $flanking,
      'flanking_ally_participant_id' => $flanking_ally_id,
      'cover' => $cover,
      'aquatic' => [
        'attack_blocked' => $aquatic_blocked,
        'attacker_underwater' => !empty($attacker_aquatic['is_underwater']),
        'target_underwater' => !empty($target_aquatic['is_underwater']),
      ],
    ];
  }

  private function resolvePresentationHex(array $actor, array $dungeon_data): array {
    $h3 = strtolower(trim((string) (
      $actor['position_h3']
      ?? $actor['placement']['h3_index_res14']
      ?? ''
    )));
    if ($h3 !== '') {
      foreach ((array) ($dungeon_data['rooms'] ?? []) as $room) {
        if (!is_array($room)) {
          continue;
        }
        foreach ((array) ($room['hexes'] ?? []) as $hex) {
          if (!is_array($hex)) {
            continue;
          }
          if (strtolower(trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? ''))) === $h3) {
            $q = $hex['q'] ?? NULL;
            $r = $hex['r'] ?? NULL;
            if (is_numeric($q) && is_numeric($r)) {
              return ['q' => (int) $q, 'r' => (int) $r];
            }
          }
        }
      }
    }
    throw new \RuntimeException(sprintf('Actor %s has no resolvable H3 presentation hex.', (string) ($actor['entity_id'] ?? $actor['id'] ?? 'unknown')));
  }

  private function isUnarmedStrike(array $weapon): bool {
    if ($weapon === []) {
      return TRUE;
    }
    $candidates = array_merge(
      array_map('strval', (array) ($weapon['traits'] ?? [])),
      [(string) (
        $weapon['category']
        ?? $weapon['weapon_category']
        ?? $weapon['name']
        ?? ''
      )]
    );
    foreach ($candidates as $candidate) {
      if (str_contains(strtolower($candidate), 'unarmed')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Build ally candidates for flanking/tactical checks.
   *
   * @param array<int, array<string, mixed>> $participants
   * @param int $attacker_id
   * @param int $target_id
   * @param string|null $attacker_team
   *
   * @return array<int, array<string, mixed>>
   */
  public function buildEligibleAllies(
    array $participants,
    int $attacker_id,
    int $target_id,
    ?string $attacker_team
  ): array {
    $allies = [];
    foreach ($participants as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      $participant_id = (int) ($participant['id'] ?? 0);
      if ($participant_id <= 0 || $participant_id === $attacker_id || $participant_id === $target_id || !empty($participant['is_defeated'])) {
        continue;
      }
      if (($participant['team'] ?? '') !== (string) $attacker_team) {
        continue;
      }
      $allies[] = $participant;
    }
    return $allies;
  }

  /**
   * Determine whether a participant can currently contribute melee threat.
   */
  protected function canParticipantThreatenMelee(
    array $participant,
    int $encounter_id,
    array $participant_hex,
    array $target_hex,
    int $reach_ft
  ): bool {
    if ((int) ($participant['is_defeated'] ?? 0) === 1) {
      return FALSE;
    }
    if ($reach_ft <= 0) {
      return FALSE;
    }
    if (!$this->canParticipantAct((int) ($participant['id'] ?? 0), $encounter_id)) {
      return FALSE;
    }
    return $this->movementResolver
      ? $this->movementResolver->isWithinReach($participant_hex, $target_hex, $reach_ft)
      : FALSE;
  }

  /**
   * Basic action-capability gate for flanking contribution.
   */
  protected function canParticipantAct(int $participant_id, int $encounter_id): bool {
    if ($participant_id <= 0 || !$this->conditionManager) {
      return TRUE;
    }
    foreach (['paralyzed', 'unconscious', 'petrified', 'dying', 'controlled', 'stunned'] as $condition) {
      if ($this->conditionManager->hasCondition($participant_id, $condition, $encounter_id)) {
        return FALSE;
      }
    }
    return TRUE;
  }

}
