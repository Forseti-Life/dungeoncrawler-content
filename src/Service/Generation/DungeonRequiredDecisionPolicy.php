<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Pure DG-020 dungeon-required decision policy.
 *
 * Accepts a region, district profile, signed level, and story/quest demand
 * inputs and returns a deterministic required/optional/none decision with a
 * reason and evidence. This layer never calls a model and never mutates state.
 *
 * Input contract:
 * - profile_id (or profile/theme): canonical profile ID or registry alias.
 * - region (optional): region array or region code string.
 * - level_id (or level, optional): signed integer level, defaults to 0.
 * - story_demand (optional): null, a decision string, one demand array, or a
 *   list of demand arrays. A demand may declare decision (required, optional,
 *   or none), requires_dungeon/dungeon_required, allows_dungeon/
 *   dungeon_allowed=false, or optional_dungeon/dungeon_optional=true, plus
 *   storyline_id/quest_id identifiers for evidence.
 */
final class DungeonRequiredDecisionPolicy {

  public const SCHEMA_VERSION = 'dungeon-required-decision-v1';
  public const BASIS = 'dungeon_required_decision_policy_v1';

  public const DECISION_REQUIRED = 'required';
  public const DECISION_OPTIONAL = 'optional';
  public const DECISION_NONE = 'none';

  public const MIN_LEVEL_ID = -1000;
  public const MAX_LEVEL_ID = 1000;

  public const REASON_STORY_DEMAND_REQUIRED = 'story_demand_required';
  public const REASON_STORY_DEMAND_EXCLUDED = 'story_demand_excluded';
  public const REASON_NONZERO_LEVEL = 'nonzero_level_requires_dungeon';
  public const REASON_PROFILE_REQUIRED = 'profile_requires_dungeon';
  public const REASON_PROFILE_OPTIONAL = 'profile_supports_optional_dungeon';
  public const REASON_STORY_DEMAND_OPTIONAL = 'story_demand_optional';
  public const REASON_SURFACE_PROFILE_NONE = 'surface_profile_no_dungeon_demand';

  /**
   * Profiles whose district is inherently a dungeon/subterranean layout.
   */
  public const REQUIRED_PROFILE_IDS = [
    'dungeon',
    'cave',
    'underground',
    'crypt',
    'underdark',
    'demonic',
    'ruins',
    'mine',
    'sewer',
  ];

  /**
   * Surface/built profiles that may carry a dungeon but do not require one.
   */
  public const OPTIONAL_PROFILE_IDS = [
    'city',
    'fortress',
    'outpost',
  ];

  /**
   * Surface-only profiles with no dungeon by default at level zero.
   */
  public const SURFACE_PROFILE_IDS = [
    'forest',
  ];

  /**
   * Decides whether a district requires, optionally allows, or has no dungeon.
   *
   * @param array<string, mixed> $input
   *   Decision inputs documented on the class.
   *
   * @return array<string, mixed>
   *   Decision receipt with decision, required flag, reason, profile identity,
   *   and evidence.
   */
  public function decide(array $input): array {
    $identifier = $this->resolveProfileIdentifier($input);
    $profile = DistrictProfileRegistry::resolve($identifier);
    $profile_id = (string) $profile['profile_id'];
    $level_id = $this->resolveLevelId($input);
    $region = $this->normalizeRegion($input['region'] ?? NULL);
    $story_demand = $this->resolveStoryDemand($input);

    $profile_requires = in_array($profile_id, self::REQUIRED_PROFILE_IDS, TRUE);
    $profile_optional = in_array($profile_id, self::OPTIONAL_PROFILE_IDS, TRUE);
    $profile_surface = in_array($profile_id, self::SURFACE_PROFILE_IDS, TRUE);

    $story_decision = $story_demand['decision'];
    if ($story_decision === self::DECISION_REQUIRED) {
      $decision = self::DECISION_REQUIRED;
      $reason = self::REASON_STORY_DEMAND_REQUIRED;
      $decision_source = 'story_demand';
    }
    elseif ($story_decision === self::DECISION_NONE) {
      $decision = self::DECISION_NONE;
      $reason = self::REASON_STORY_DEMAND_EXCLUDED;
      $decision_source = 'story_demand';
    }
    elseif ($level_id !== 0) {
      $decision = self::DECISION_REQUIRED;
      $reason = self::REASON_NONZERO_LEVEL;
      $decision_source = 'level';
    }
    elseif ($profile_requires) {
      $decision = self::DECISION_REQUIRED;
      $reason = self::REASON_PROFILE_REQUIRED;
      $decision_source = 'profile';
    }
    elseif ($story_decision === self::DECISION_OPTIONAL) {
      $decision = self::DECISION_OPTIONAL;
      $reason = self::REASON_STORY_DEMAND_OPTIONAL;
      $decision_source = 'story_demand';
    }
    elseif ($profile_optional) {
      $decision = self::DECISION_OPTIONAL;
      $reason = self::REASON_PROFILE_OPTIONAL;
      $decision_source = 'profile';
    }
    elseif ($profile_surface) {
      $decision = self::DECISION_NONE;
      $reason = self::REASON_SURFACE_PROFILE_NONE;
      $decision_source = 'profile';
    }
    else {
      throw new \LogicException(sprintf('Profile %s has no dungeon decision policy classification.', $profile_id));
    }

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'decision' => $decision,
      'required' => $decision === self::DECISION_REQUIRED,
      'reason' => $reason,
      'basis' => self::BASIS,
      'profile_id' => $profile_id,
      'dungeon_type' => (string) $profile['dungeon_type'],
      'layout_algorithm' => (string) $profile['layout_algorithm'],
      'evidence' => [
        'profile_id' => $profile_id,
        'requested_profile' => $identifier,
        'canonical_theme' => (string) $profile['canonical_theme'],
        'dungeon_type' => (string) $profile['dungeon_type'],
        'layout_algorithm' => (string) $profile['layout_algorithm'],
        'profile_requires_dungeon' => $profile_requires,
        'profile_supports_optional_dungeon' => $profile_optional,
        'profile_supports_optional_dungeon_at_surface' => $profile_surface,
        'level_id' => $level_id,
        'level_is_surface' => $level_id === 0,
        'region_present' => $region['present'],
        'region_code' => $region['region_code'],
        'region_name' => $region['region_name'],
        'biome_name' => $region['biome_name'],
        'environment_type' => $region['environment_type'],
        'realm_name' => $region['realm_name'],
        'story_demand' => [
          'requested' => $story_demand['requested'],
          'decision' => $story_decision,
          'demand_count' => $story_demand['demand_count'],
          'storyline_ids' => $story_demand['storyline_ids'],
          'quest_ids' => $story_demand['quest_ids'],
        ],
        'decision_source' => $decision_source,
        'model_prompt_used' => FALSE,
        'mutation_performed' => FALSE,
      ],
    ];
  }

  /**
   * Resolves the profile identifier from accepted request aliases.
   *
   * @param array<string, mixed> $input
   *   Decision input.
   */
  private function resolveProfileIdentifier(array $input): string {
    foreach (['profile_id', 'theme', 'profile'] as $key) {
      $value = $input[$key] ?? NULL;
      if (is_string($value) && trim($value) !== '') {
        return $value;
      }
      if ($key === 'profile' && is_array($value)) {
        foreach (['profile_id', 'canonical_theme', 'theme'] as $profile_key) {
          if (is_string($value[$profile_key] ?? NULL) && trim($value[$profile_key]) !== '') {
            return $value[$profile_key];
          }
        }
      }
    }
    throw new \InvalidArgumentException('Dungeon decision requires a non-empty profile_id, theme, or profile identifier.');
  }

  /**
   * Resolves and validates the signed level input.
   *
   * @param array<string, mixed> $input
   *   Decision input.
   */
  private function resolveLevelId(array $input): int {
    $raw = array_key_exists('level_id', $input)
      ? $input['level_id']
      : (array_key_exists('level', $input) ? $input['level'] : 0);
    if (is_int($raw)) {
      $level_id = $raw;
    }
    elseif (is_string($raw) && preg_match('/^[+-]?\d+$/D', trim($raw)) === 1) {
      $level_id = (int) trim($raw);
    }
    else {
      throw new \InvalidArgumentException('Dungeon decision level_id must be an integer.');
    }
    if ($level_id < self::MIN_LEVEL_ID || $level_id > self::MAX_LEVEL_ID) {
      throw new \InvalidArgumentException(sprintf(
        'Dungeon decision level_id %d is outside the allowed range %d..%d.',
        $level_id,
        self::MIN_LEVEL_ID,
        self::MAX_LEVEL_ID
      ));
    }
    return $level_id;
  }

  /**
   * Normalizes region input into an explicit evidence shape.
   *
   * @param mixed $region
   *   Region array, region code string, or NULL.
   *
   * @return array<string, mixed>
   *   Normalized region evidence.
   */
  private function normalizeRegion(mixed $region): array {
    $normalized = [
      'present' => FALSE,
      'region_code' => NULL,
      'region_name' => NULL,
      'biome_name' => NULL,
      'environment_type' => NULL,
      'realm_name' => NULL,
    ];
    if ($region === NULL) {
      return $normalized;
    }
    if (is_string($region)) {
      if (trim($region) === '') {
        throw new \InvalidArgumentException('Dungeon decision region code must be non-empty.');
      }
      $normalized['present'] = TRUE;
      $normalized['region_code'] = trim($region);
      return $normalized;
    }
    if (!is_array($region)) {
      throw new \InvalidArgumentException('Dungeon decision region must be an array, region code string, or NULL.');
    }

    $map = [
      'region_code' => ['region_code', 'code', 'h3_index_h8'],
      'region_name' => ['region_name', 'name'],
      'biome_name' => ['biome_name', 'biome'],
      'environment_type' => ['environment_type', 'environment'],
      'realm_name' => ['realm_name', 'realm'],
    ];
    foreach ($map as $target => $keys) {
      foreach ($keys as $key) {
        if (!array_key_exists($key, $region) || $region[$key] === NULL) {
          continue;
        }
        if (!is_string($region[$key]) && !is_int($region[$key])) {
          throw new \InvalidArgumentException(sprintf('Dungeon decision region field %s must be a string.', $key));
        }
        $value = trim((string) $region[$key]);
        if ($value !== '') {
          $normalized[$target] = $value;
          $normalized['present'] = TRUE;
          break;
        }
      }
    }
    if (!$normalized['present']) {
      throw new \InvalidArgumentException('Dungeon decision region array must contain a non-empty region identifier or descriptor.');
    }
    return $normalized;
  }

  /**
   * Normalizes story/quest demand input and aggregates explicit outcomes.
   *
   * Required wins over excluded, which wins over optional.
   *
   * @param array<string, mixed> $input
   *   Decision input.
   *
   * @return array<string, mixed>
   *   Normalized story demand evidence and aggregate decision.
   */
  private function resolveStoryDemand(array $input): array {
    $result = [
      'requested' => FALSE,
      'decision' => NULL,
      'demand_count' => 0,
      'storyline_ids' => [],
      'quest_ids' => [],
    ];
    $raw = array_key_exists('story_demand', $input)
      ? $input['story_demand']
      : ($input['storyline_demand'] ?? NULL);
    if ($raw === NULL || $raw === [] || $raw === '') {
      return $result;
    }

    $entries = is_array($raw) && array_is_list($raw) ? $raw : [$raw];
    $outcomes = [];
    $storyline_ids = [];
    $quest_ids = [];
    foreach ($entries as $index => $entry) {
      if (is_string($entry)) {
        $outcomes[] = $this->normalizeDecision($entry);
        $result['demand_count']++;
        continue;
      }
      if (!is_array($entry)) {
        throw new \InvalidArgumentException(sprintf('Dungeon decision story demand entry %s must be an array or decision string.', (string) $index));
      }
      $entry_outcome = $this->normalizeDemandEntry($entry);
      if ($entry_outcome['decision'] !== NULL) {
        $outcomes[] = $entry_outcome['decision'];
      }
      $storyline_ids = array_merge($storyline_ids, $entry_outcome['storyline_ids']);
      $quest_ids = array_merge($quest_ids, $entry_outcome['quest_ids']);
      $result['demand_count']++;
    }

    $result['requested'] = TRUE;
    $result['storyline_ids'] = array_values(array_unique($storyline_ids));
    $result['quest_ids'] = array_values(array_unique($quest_ids));
    if (in_array(self::DECISION_REQUIRED, $outcomes, TRUE)) {
      $result['decision'] = self::DECISION_REQUIRED;
    }
    elseif (in_array(self::DECISION_NONE, $outcomes, TRUE)) {
      $result['decision'] = self::DECISION_NONE;
    }
    elseif (in_array(self::DECISION_OPTIONAL, $outcomes, TRUE)) {
      $result['decision'] = self::DECISION_OPTIONAL;
    }
    return $result;
  }

  /**
   * Normalizes one associative story demand entry.
   *
   * @param array<string, mixed> $entry
   *   Story demand entry.
   *
   * @return array<string, mixed>
   *   Entry decision, storyline IDs, and quest IDs.
   */
  private function normalizeDemandEntry(array $entry): array {
    $outcome = NULL;
    $set_outcome = static function (?string $candidate) use (&$outcome): void {
      if ($candidate === NULL) {
        return;
      }
      if ($outcome !== NULL && $outcome !== $candidate) {
        throw new \InvalidArgumentException(sprintf(
          "Conflicting dungeon story demand outcomes '%s' and '%s'.",
          $outcome,
          $candidate
        ));
      }
      $outcome = $candidate;
    };

    foreach (['decision', 'requirement', 'dungeon_decision'] as $key) {
      if (array_key_exists($key, $entry) && $entry[$key] !== NULL) {
        if (!is_string($entry[$key])) {
          throw new \InvalidArgumentException(sprintf('Dungeon decision story demand %s must be a string.', $key));
        }
        $set_outcome($this->normalizeDecision($entry[$key]));
      }
    }
    foreach (['requires_dungeon', 'dungeon_required', 'require_dungeon'] as $key) {
      if (array_key_exists($key, $entry) && $entry[$key] !== NULL) {
        if (!is_bool($entry[$key])) {
          throw new \InvalidArgumentException(sprintf('Dungeon decision story demand %s must be a boolean.', $key));
        }
        if ($entry[$key]) {
          $set_outcome(self::DECISION_REQUIRED);
        }
      }
    }
    foreach (['allows_dungeon', 'dungeon_allowed', 'allow_dungeon'] as $key) {
      if (array_key_exists($key, $entry) && $entry[$key] !== NULL) {
        if (!is_bool($entry[$key])) {
          throw new \InvalidArgumentException(sprintf('Dungeon decision story demand %s must be a boolean.', $key));
        }
        if (!$entry[$key]) {
          $set_outcome(self::DECISION_NONE);
        }
      }
    }
    foreach (['optional_dungeon', 'dungeon_optional', 'optional'] as $key) {
      if (array_key_exists($key, $entry) && $entry[$key] !== NULL) {
        if (!is_bool($entry[$key])) {
          throw new \InvalidArgumentException(sprintf('Dungeon decision story demand %s must be a boolean.', $key));
        }
        if ($entry[$key]) {
          $set_outcome(self::DECISION_OPTIONAL);
        }
      }
    }

    $storyline_ids = [];
    foreach (['storyline_id', 'storyline'] as $key) {
      if (is_string($entry[$key] ?? NULL) && trim($entry[$key]) !== '') {
        $storyline_ids[] = trim($entry[$key]);
      }
    }
    $quest_ids = [];
    foreach (['quest_id', 'quest'] as $key) {
      if (is_string($entry[$key] ?? NULL) && trim($entry[$key]) !== '') {
        $quest_ids[] = trim($entry[$key]);
      }
    }

    return [
      'decision' => $outcome,
      'storyline_ids' => $storyline_ids,
      'quest_ids' => $quest_ids,
    ];
  }

  /**
   * Normalizes a decision string to required, optional, or none.
   */
  private function normalizeDecision(string $decision): string {
    $normalized = strtolower(trim($decision));
    return match ($normalized) {
      'required', 'require', 'dungeon_required', 'requires_dungeon' => self::DECISION_REQUIRED,
      'optional', 'maybe', 'dungeon_optional' => self::DECISION_OPTIONAL,
      'none', 'excluded', 'exclude', 'forbidden', 'no_dungeon', 'dungeon_none' => self::DECISION_NONE,
      default => throw new \InvalidArgumentException(sprintf(
        "Unknown dungeon story demand decision '%s'; allowed values: required, optional, none.",
        $decision
      )),
    };
  }

}
