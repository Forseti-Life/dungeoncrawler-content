<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;

/**
 * Read-side persistence and projection access for character records.
 */
class CharacterRepository {

  public function __construct(
    private readonly Connection $database,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  public function getUserCharacters(?int $uid = NULL, ?int $campaign_id = NULL): array {
    $uid = $uid ?? (int) $this->currentUser->id();
    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('c.uid', $uid)
      ->condition('c.type', 'pc')
      // Archived characters are hidden from the roster and selection flows.
      ->condition('c.status', 2, '<>')
      // Actor definitions share this table but are not anyone's characters.
      ->condition('c.lifecycle_state', 'canonical_template', '<>')
      ->orderBy('c.changed', 'DESC');

    if ($campaign_id !== NULL) {
      $query->condition('c.campaign_id', $campaign_id);
    }

    return $query->execute()->fetchAll();
  }

  public function loadCharacter(int $id): ?object {
    $record = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('c.id', $id)
      ->execute()
      ->fetchObject();

    return $record ?: NULL;
  }

  public function loadByUuid(string $uuid): ?object {
    $record = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('c.uuid', $uuid)
      ->execute()
      ->fetchObject();

    return $record ?: NULL;
  }

  public function loadActorBySlugOrId(string|int $identifier, int $campaign_id = 0): ?object {
    $raw = trim((string) $identifier);
    if ($raw === '') {
      return NULL;
    }

    foreach (['campaign-character:', 'character:', 'runtime:', 'content:', 'actor:'] as $prefix) {
      if (str_starts_with(strtolower($raw), $prefix)) {
        $raw = trim(substr($raw, strlen($prefix)));
        break;
      }
    }
    if ($raw === '') {
      return NULL;
    }

    if (ctype_digit($raw)) {
      $numeric_id = (int) $raw;
      $direct = $this->loadCharacter($numeric_id);
      if ($direct) {
        return $direct;
      }
      if ($campaign_id > 0) {
        $by_source = $this->database->select('dc_campaign_characters', 'c')
          ->fields('c')
          ->condition('c.campaign_id', $campaign_id)
          ->condition(
            $this->database->condition('OR')
              ->condition('c.character_id', $numeric_id)
              ->condition('c.source_character_id', $numeric_id)
          )
          ->orderBy('c.updated', 'DESC')
          ->range(0, 1)
          ->execute()
          ->fetchObject();
        if ($by_source) {
          return $by_source;
        }
      }
      return NULL;
    }

    $candidates = [$raw];
    if (str_starts_with($raw, 'npc_')) {
      $unprefixed = substr($raw, 4);
      if ($unprefixed !== '') {
        $candidates[] = $unprefixed;
      }
    }
    else {
      $candidates[] = 'npc_' . $raw;
    }
    $candidates = array_values(array_unique(array_filter($candidates, static fn(string $v): bool => $v !== '')));

    if ($campaign_id > 0) {
      $campaign_row = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c')
        ->condition('c.campaign_id', $campaign_id)
        ->condition('c.instance_id', $candidates, 'IN')
        ->orderBy('c.updated', 'DESC')
        ->range(0, 1)
        ->execute()
        ->fetchObject();
      if ($campaign_row) {
        return $campaign_row;
      }

      if ($this->database->schema()->tableExists('dc_campaign_maps')) {
        $dungeon_row = $this->database->select('dc_campaign_maps', 'd')
          ->fields('d', ['dungeon_data'])
          ->condition('campaign_id', $campaign_id)
          ->orderBy('updated', 'DESC')
          ->orderBy('id', 'DESC')
          ->range(0, 1)
          ->execute()
          ->fetchAssoc();
        $dungeon_data = is_array($dungeon_row)
          ? json_decode((string) ($dungeon_row['dungeon_data'] ?? '{}'), TRUE)
          : [];
        foreach ((array) ($dungeon_data['entities'] ?? []) as $entity) {
          if (!is_array($entity)) {
            continue;
          }
          $metadata = is_array($entity['state']['metadata'] ?? NULL) ? $entity['state']['metadata'] : [];
          $runtime_id = trim((string) ($entity['entity_instance_id'] ?? $entity['instance_id'] ?? $entity['id'] ?? ''));
          $content_id = trim((string) ($entity['entity_ref']['content_id'] ?? ''));
          if (!in_array($runtime_id, $candidates, TRUE) && !in_array($content_id, $candidates, TRUE)) {
            continue;
          }
          $cc_id = (int) ($metadata['campaign_character_id'] ?? $metadata['character_id'] ?? $entity['character_id'] ?? 0);
          if ($cc_id > 0) {
            $linked = $this->loadCharacter($cc_id);
            if ($linked) {
              return $linked;
            }
          }
        }
      }
    }

    $library_row = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('c.campaign_id', 0)
      ->condition('c.instance_id', $candidates, 'IN')
      ->orderBy('c.changed', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchObject();

    return $library_row ?: NULL;
  }

  public function getCharacterData(object $record): array {
    return json_decode($record->character_data, TRUE) ?? [];
  }

  public function getCharacterSkills(int $characterId, $calculator = NULL): array {
    $record = $this->loadCharacter($characterId);
    if (!$record) {
      return ['error' => "Character {$characterId} not found."];
    }

    $data = $this->getCharacterData($record);
    $level = max(0, (int) ($record->level ?? $data['level'] ?? 1));
    $storedSkills = $data['skills'] ?? [];
    $abilities = $data['abilities'] ?? [];

    if ($calculator === NULL) {
      $calculator = new \Drupal\dungeoncrawler_content\Service\CharacterCalculator();
    }

    $skills = [];
    foreach (\Drupal\dungeoncrawler_content\Service\CharacterCalculator::SKILLS as $skillKey => $abilityKey) {
      $rankRaw = $storedSkills[$skillKey] ?? 'untrained';
      $rank = is_numeric($rankRaw)
        ? (\Drupal\dungeoncrawler_content\Service\CharacterCalculator::PROFICIENCY_RANKS[(int) $rankRaw] ?? 'untrained')
        : $rankRaw;

      $abilityScore = (int) ($abilities[$abilityKey] ?? $abilities[substr($abilityKey, 0, 3)] ?? 10);
      $abilityMod = $calculator->calculateAbilityModifier($abilityScore);
      $profBonus = $calculator->calculateProficiencyBonus($rank, $level);

      $skills[] = [
        'name'    => $skillKey,
        'rank'    => $rank,
        'ability' => $abilityKey,
        'bonus'   => $abilityMod + $profBonus,
        'is_lore' => FALSE,
      ];
    }

    // Add Lore specializations.
    if (!empty($data['lore_skills'])) {
      foreach ($data['lore_skills'] as $lore) {
        $spec   = $lore['specialization'] ?? $lore['name'] ?? 'Unknown Lore';
        $rank   = $lore['rank'] ?? 'trained';
        $abilityScore = (int) ($abilities['intelligence'] ?? $abilities['int'] ?? 10);
        $abilityMod   = $calculator->calculateAbilityModifier($abilityScore);
        $profBonus    = $calculator->calculateProficiencyBonus($rank, $level);

        $skills[] = [
          'name'            => strtolower($spec) . ' lore',
          'specialization'  => $spec,
          'rank'            => $rank,
          'ability'         => 'intelligence',
          'bonus'           => $abilityMod + $profBonus,
          'is_lore'         => TRUE,
        ];
      }
    }

    return $skills;
  }

  public function extractHotColumnsFromData(array $characterData): array {
    $resources = is_array($characterData['resources'] ?? NULL) ? $characterData['resources'] : [];
    $defenses = is_array($characterData['defenses'] ?? NULL) ? $characterData['defenses'] : [];
    $basicInfo = is_array($characterData['basicInfo'] ?? NULL) ? $characterData['basicInfo'] : [];
    $character = is_array($characterData['character'] ?? NULL) ? $characterData['character'] : $characterData;
    $hitPoints = is_array($resources['hitPoints'] ?? NULL)
      ? $resources['hitPoints']
      : (is_array($character['hit_points'] ?? NULL) ? $character['hit_points'] : []);

    $hpMax = (int) ($hitPoints['max'] ?? 0);
    $hpCurrent = (int) ($hitPoints['current'] ?? $hpMax);
    $armorClass = (int) ($defenses['armorClass'] ?? $character['armor_class'] ?? 10);
    $experiencePoints = (int) ($basicInfo['experiencePoints'] ?? $character['experience_points'] ?? 0);

    return [
      'hp_current' => $hpCurrent,
      'hp_max' => $hpMax,
      'armor_class' => $armorClass,
      'experience_points' => $experiencePoints,
    ];
  }

  public function resolveHotColumnsForRecord(object $record, array $characterData): array {
    $fromJson = $this->extractHotColumnsFromData($characterData);

    return [
      'hp_current' => (int) ($record->hp_current ?? $fromJson['hp_current']),
      'hp_max' => (int) ($record->hp_max ?? $fromJson['hp_max']),
      'armor_class' => (int) ($record->armor_class ?? $fromJson['armor_class']),
      'experience_points' => (int) ($record->experience_points ?? $fromJson['experience_points']),
    ];
  }

  public function isOwner(object $record): bool {
    return (int) $record->uid === (int) $this->currentUser->id();
  }
}
