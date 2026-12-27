<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;

/**
 * Pure DG-031 canonical item candidate reuse/generation resolver.
 *
 * Resolves an existing published canonical item definition from canonical
 * profile, rarity, and tag criteria. When no published item satisfies the
 * criteria it returns an explicit fallback-generation request for the caller;
 * this service never invokes the model, places an item, or mutates storage.
 *
 * The DG-030 item loot policy is not present yet, so this service exposes the
 * minimal local request contract that a future policy can call:
 * - profile_id (or profile/theme, optional): canonical profile ID or alias.
 *   The canonical profile ID is treated as a required item tag.
 * - rarity (optional): one of GenerationVocabulary::ITEM_RARITIES.
 * - tags (optional): string or list of required item tag/trait strings.
 * - level (optional): target item level; without an explicit level range this
 *   searches the inclusive band level-1 .. level+1, clamped to item levels.
 * - level_min/level_max (optional): explicit inclusive level bounds.
 * - limit (optional): canonical candidate page limit, defaults to 100.
 * - prompt/item_type/seed (optional): fallback generation inputs.
 */
final class ItemCandidateResolver {

  public const SCHEMA_VERSION = 'item-candidate-resolution-v1';
  public const BASIS = 'item_candidate_resolver_v1';

  public const STATUS_CANONICAL = 'canonical';
  public const STATUS_FALLBACK_GENERATION = 'fallback_generation';

  public const FALLBACK_REASON_NO_MATCH = 'no_canonical_item_match';

  public const DEFAULT_LIMIT = 100;
  public const MAX_LIMIT = 250;
  public const MIN_ITEM_LEVEL = -1;
  public const MAX_ITEM_LEVEL = 25;
  public const DEFAULT_ITEM_TYPE = 'held_item';
  public const DEFAULT_RARITY = 'common';

  protected CanonicalDefinitionService $definitions;

  public function __construct(CanonicalDefinitionService $definitions) {
    $this->definitions = $definitions;
  }

  /**
   * Resolve one canonical item candidate or return a generation request.
   *
   * @param array<string, mixed> $request
   *   Request inputs documented on the class.
   *
   * @return array<string, mixed>
   *   Resolution receipt with status canonical or fallback_generation.
   */
  public function resolve(array $request): array {
    $profile_id = $this->resolveProfileId($request);
    $rarity = $this->resolveRarity($request);
    $tags = $this->normalizeTags($request['tags'] ?? []);
    $required_tags = array_values(array_unique(array_filter(
      array_merge($profile_id === NULL ? [] : [$profile_id], $tags),
      static fn(string $tag): bool => $tag !== ''
    )));
    $target_level = $this->optionalInt($request, 'level');
    $level_min = $this->optionalInt($request, 'level_min');
    $level_max = $this->optionalInt($request, 'level_max');
    if ($level_min === NULL && $level_max === NULL && $target_level !== NULL) {
      $level_min = max(self::MIN_ITEM_LEVEL, $target_level - 1);
      $level_max = min(self::MAX_ITEM_LEVEL, $target_level + 1);
    }
    if ($level_min !== NULL && $level_max !== NULL && $level_min > $level_max) {
      throw new \InvalidArgumentException('item_candidate_invalid_level_band');
    }
    $limit = $this->resolveLimit($request);

    $criteria = ['limit' => $limit];
    if ($level_min !== NULL) {
      $criteria['level_min'] = $level_min;
    }
    if ($level_max !== NULL) {
      $criteria['level_max'] = $level_max;
    }
    if ($rarity !== NULL) {
      $criteria['rarity'] = $rarity;
    }
    if ($required_tags !== []) {
      $criteria['tags_any'] = $required_tags;
    }

    $published = $this->definitions->publishedDefinitions('item', $criteria);
    $matches = [];
    foreach ($published as $candidate) {
      if (!is_array($candidate)) {
        continue;
      }
      $normalized = $this->normalizeCandidate($candidate);
      if ($normalized === NULL) {
        continue;
      }
      if ($level_min !== NULL && $normalized['level'] < $level_min) {
        continue;
      }
      if ($level_max !== NULL && $normalized['level'] > $level_max) {
        continue;
      }
      if ($rarity !== NULL && strtolower($normalized['rarity']) !== $rarity) {
        continue;
      }
      $missing = array_diff($required_tags, $normalized['tags']);
      if ($missing !== []) {
        continue;
      }
      $matched_tags = array_values(array_intersect($required_tags, $normalized['tags']));
      $level_distance = $target_level === NULL ? 0 : abs($normalized['level'] - $target_level);
      $matches[] = [
        'candidate' => $normalized,
        'matched_tags' => $matched_tags,
        'level_distance' => $level_distance,
      ];
    }

    usort($matches, static function (array $a, array $b): int {
      return [$a['level_distance'], $a['candidate']['level'], $a['candidate']['definition_id']]
        <=> [$b['level_distance'], $b['candidate']['level'], $b['candidate']['definition_id']];
    });

    $criteria_receipt = [
      'profile_id' => $profile_id,
      'rarity' => $rarity,
      'tags' => $tags,
      'required_tags' => $required_tags,
      'level' => $target_level,
      'level_min' => $level_min,
      'level_max' => $level_max,
      'limit' => $limit,
    ];

    if ($matches !== []) {
      $selected_match = $matches[0];
      return [
        'schema_version' => self::SCHEMA_VERSION,
        'basis' => self::BASIS,
        'status' => self::STATUS_CANONICAL,
        'profile_id' => $profile_id,
        'criteria' => $criteria_receipt,
        'selected' => $selected_match['candidate'],
        'candidates' => array_map(
          static fn(array $match): array => $match['candidate'] + [
            'matched_tags' => $match['matched_tags'],
            'level_distance' => $match['level_distance'],
          ],
          $matches
        ),
        'fallback_generation' => NULL,
        'evidence' => [
          'canonical_candidates_considered' => count($published),
          'canonical_matches' => count($matches),
          'canonical_source' => 'publishedDefinitions:item',
          'model_prompt_used' => FALSE,
          'mutation_performed' => FALSE,
          'placement_performed' => FALSE,
        ],
      ];
    }

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'status' => self::STATUS_FALLBACK_GENERATION,
      'profile_id' => $profile_id,
      'criteria' => $criteria_receipt,
      'selected' => NULL,
      'candidates' => [],
      'fallback_generation' => $this->buildFallbackGeneration($request, $criteria_receipt),
      'evidence' => [
        'canonical_candidates_considered' => count($published),
        'canonical_matches' => 0,
        'canonical_source' => 'publishedDefinitions:item',
        'model_prompt_used' => FALSE,
        'mutation_performed' => FALSE,
        'placement_performed' => FALSE,
      ],
    ];
  }

  /**
   * Build the explicit fallback-generation request for canonical generation.
   *
   * @param array<string, mixed> $request
   *   Original resolver request.
   * @param array<string, mixed> $criteria
   *   Normalized search criteria.
   *
   * @return array<string, mixed>
   *   Request for CanonicalDefinitionGenerationService item generation.
   */
  private function buildFallbackGeneration(array $request, array $criteria): array {
    $rarity = $criteria['rarity'] ?? self::DEFAULT_RARITY;
    $item_type = is_string($request['item_type'] ?? NULL) && trim($request['item_type']) !== ''
      ? strtolower(trim($request['item_type']))
      : self::DEFAULT_ITEM_TYPE;
    if (!in_array($item_type, GenerationVocabulary::ITEM_TYPES, TRUE)) {
      throw new \InvalidArgumentException('item_candidate_unsupported_item_type:' . $item_type);
    }

    if ($criteria['level'] !== NULL) {
      $level = $criteria['level'];
    }
    elseif ($criteria['level_min'] !== NULL && $criteria['level_max'] !== NULL) {
      $level = (int) floor(($criteria['level_min'] + $criteria['level_max']) / 2);
    }
    elseif ($criteria['level_min'] !== NULL) {
      $level = (int) $criteria['level_min'];
    }
    elseif ($criteria['level_max'] !== NULL) {
      $level = (int) $criteria['level_max'];
    }
    else {
      $level = 1;
    }
    $minimum_level = $item_type === 'vehicle' ? self::MIN_ITEM_LEVEL : 0;
    $level = max($minimum_level, min(self::MAX_ITEM_LEVEL, $level));

    $prompt = trim((string) ($request['prompt'] ?? ''));
    if ($prompt === '') {
      $profile = $criteria['profile_id'] ?? 'generic';
      $tag_list = $criteria['required_tags'] === []
        ? 'no specific traits'
        : implode(', ', $criteria['required_tags']);
      $prompt = sprintf(
        'Create a level %d %s %s for the %s profile with required traits: %s.',
        $level,
        $rarity,
        $item_type,
        $profile,
        $tag_list
      );
    }
    $prompt = substr($prompt, 0, 2000);

    $arguments = [
      'prompt' => $prompt,
      'level' => $level,
      'rarity' => $rarity,
      'item_type' => $item_type,
    ];
    if (isset($request['seed']) && is_int($request['seed'])) {
      $arguments['seed'] = $request['seed'];
    }

    return [
      'required' => TRUE,
      'family' => 'item',
      'reason' => self::FALLBACK_REASON_NO_MATCH,
      'arguments' => $arguments,
      'criteria' => $criteria,
    ];
  }

  /**
   * Normalize a published canonical item row.
   *
   * @param array<string, mixed> $candidate
   *   Row from CanonicalDefinitionService::publishedDefinitions().
   *
   * @return array<string, mixed>|null
   *   Normalized canonical item row or NULL when unusable.
   */
  private function normalizeCandidate(array $candidate): ?array {
    $definition_id = trim((string) ($candidate['definition_id'] ?? ''));
    if ($definition_id === '') {
      return NULL;
    }
    $payload = is_array($candidate['payload'] ?? NULL) ? $candidate['payload'] : [];
    $tags = $this->normalizeTags($candidate['tags'] ?? []);
    if ($tags === [] && is_array($payload['traits'] ?? NULL)) {
      $tags = $this->normalizeTags($payload['traits']);
    }
    $level = isset($candidate['level']) && is_numeric($candidate['level']) ? (int) $candidate['level'] : (int) ($payload['level'] ?? 0);

    return [
      'family' => 'item',
      'definition_id' => $definition_id,
      'version' => (string) ($candidate['version'] ?? $payload['schema_version'] ?? '1.0.0'),
      'label' => (string) ($candidate['label'] ?? $payload['name'] ?? $definition_id),
      'level' => $level,
      'rarity' => strtolower(trim((string) ($candidate['rarity'] ?? $payload['rarity'] ?? self::DEFAULT_RARITY))),
      'tags' => $tags,
      'payload' => $payload,
    ];
  }

  /**
   * Resolve and canonicalize an optional profile identifier.
   */
  private function resolveProfileId(array $request): ?string {
    $identifier = $request['profile_id'] ?? $request['profile'] ?? $request['theme'] ?? NULL;
    if ($identifier === NULL) {
      return NULL;
    }
    if (!is_string($identifier)) {
      throw new \InvalidArgumentException('item_candidate_invalid_profile');
    }
    $identifier = trim($identifier);
    if ($identifier === '') {
      return NULL;
    }
    return DistrictProfileRegistry::canonicalize($identifier);
  }

  /**
   * Resolve and validate an optional item rarity.
   */
  private function resolveRarity(array $request): ?string {
    $rarity = $request['rarity'] ?? NULL;
    if ($rarity === NULL || $rarity === '') {
      return NULL;
    }
    if (!is_string($rarity)) {
      throw new \InvalidArgumentException('item_candidate_invalid_rarity');
    }
    $rarity = strtolower(trim($rarity));
    if (!in_array($rarity, GenerationVocabulary::ITEM_RARITIES, TRUE)) {
      throw new \InvalidArgumentException('item_candidate_unsupported_rarity:' . $rarity);
    }
    return $rarity;
  }

  /**
   * Normalize a string or list of tag/trait strings.
   *
   * @return array<int, string>
   *   Lowercased, trimmed, unique, non-empty tags.
   */
  private function normalizeTags(mixed $tags): array {
    if (is_string($tags)) {
      $tags = [$tags];
    }
    if (!is_array($tags)) {
      return [];
    }
    return array_values(array_unique(array_filter(array_map(
      static fn(mixed $tag): string => is_scalar($tag) ? strtolower(trim((string) $tag)) : '',
      $tags
    ), static fn(string $tag): bool => $tag !== '')));
  }

  private function resolveLimit(array $request): int {
    $limit = $this->optionalInt($request, 'limit') ?? self::DEFAULT_LIMIT;
    return max(1, min(self::MAX_LIMIT, $limit));
  }

  private function optionalInt(array $request, string $key): ?int {
    if (!array_key_exists($key, $request) || $request[$key] === NULL || $request[$key] === '') {
      return NULL;
    }
    if (is_int($request[$key])) {
      return $request[$key];
    }
    if (is_numeric($request[$key]) && (string) (int) $request[$key] === trim((string) $request[$key])) {
      return (int) $request[$key];
    }
    throw new \InvalidArgumentException('item_candidate_invalid_' . $key);
  }

}
