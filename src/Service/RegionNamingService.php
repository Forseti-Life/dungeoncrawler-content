<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Deterministically names and creates canonical geographic-region R8 overlays.
 *
 * Output rows match the 10303 canonical geographic-region H8 overlay contract
 * (`dungeoncrawler_content_geographic_region_h8_overlay`). The service is pure:
 * it performs no database access and never consults randomness, clocks, or
 * mutable state, so the same H8 cell and seed always yield the same candidate.
 */
final class RegionNamingService {

  public const SOURCE_DATASET = 'canonical_geographic_region';
  public const SOURCE_RESOLUTION = 'h8';
  public const DEFAULT_SOURCE_PRIORITY = 0;
  public const DEFAULT_MAX_ATTEMPTS = 32;
  public const MAX_NAME_LENGTH = 255;
  public const ATTRIBUTES_SCHEMA_VERSION = 'region-naming-v1';

  private const H3_MAX_LENGTH = 16;
  private const MAX_SEED = 2147483647;
  private const MAX_ATTEMPTS_LIMIT = 1000;

  /**
   * Deterministic geography-inspired adjectives for generated region names.
   */
  private const ADJECTIVES = [
    'Amber', 'Ashen', 'Azure', 'Bitter', 'Black', 'Bleak', 'Bronze', 'Crimson',
    'Crystal', 'Dawn', 'Dusk', 'Emerald', 'Ember', 'Frost', 'Gale', 'Golden',
    'Granite', 'Hollow', 'Iron', 'Ivory', 'Jade', 'Mist', 'Moon', 'Moss',
    'Obsidian', 'Pale', 'Quiet', 'Sable', 'Shadow', 'Silver', 'Storm', 'Sun',
    'Thorn', 'Verdant', 'Wild', 'Winter',
  ];

  /**
   * Deterministic landform nouns for generated region names.
   */
  private const NOUNS = [
    'Basin', 'Bluff', 'Bough', 'Canyon', 'Cavern', 'Coast', 'Crest', 'Dale',
    'Delta', 'Fen', 'Fjord', 'Forest', 'Glade', 'Gorge', 'Grove', 'Harbor',
    'Heath', 'Highland', 'Hollow', 'Isle', 'Marsh', 'Meadow', 'Moor', 'Pass',
    'Peak', 'Plain', 'Reach', 'Ridge', 'Shoal', 'Shore', 'Sound', 'Steppe',
    'Summit', 'Thicket', 'Vale', 'Valley', 'Waste', 'Wilds', 'Wood',
  ];

  /**
   * Returns the deterministic region name for an H8 cell, seed, and attempt.
   *
   * Attempt zero is the base candidate. Higher attempts append a deterministic
   * roman-numeral suffix so callers can explicitly retry after a collision.
   */
  public function nameForCell(string $h3_index_h8, int $seed, int $attempt = 0): string {
    $cell = $this->normalizeCell($h3_index_h8);
    $this->validateSeed($seed);
    if ($attempt < 0) {
      throw new \InvalidArgumentException('region_attempt_invalid');
    }

    $hash = hash('sha256', $cell . ':' . $seed . ':name');
    $adjective = self::ADJECTIVES[hexdec(substr($hash, 0, 8)) % count(self::ADJECTIVES)];
    $noun = self::NOUNS[hexdec(substr($hash, 8, 8)) % count(self::NOUNS)];
    $name = $adjective . ' ' . $noun;
    if ($attempt > 0) {
      $name .= ' ' . $this->romanNumeral($attempt + 1);
    }
    return $name;
  }

  /**
   * Returns the deterministic canonical region code for an H8 cell.
   */
  public function regionCodeForCell(string $h3_index_h8): string {
    $cell = $this->normalizeCell($h3_index_h8);
    return 'R8-' . strtoupper($cell);
  }

  /**
   * Builds one deterministic canonical overlay payload without collision checks.
   *
   * @param string $h3_index_h8
   *   H3 resolution 8 cell index.
   * @param int $seed
   *   Deterministic generation seed.
   * @param int $attempt
   *   Candidate attempt used for deterministic collision retries.
   * @param array<string, mixed> $options
   *   Optional `context` (resolved region row), `region_code`,
   *   `source_dataset`, `source_resolution`, `source_priority`, `biome_name`,
   *   `realm_name`, `environment_type`, `provider_proposal`, and
   *   `manual_override`.
   *
   * @return array<string, mixed>
   *   Canonical overlay row payload matching the 10303 overlay columns.
   */
  public function buildCandidate(string $h3_index_h8, int $seed, int $attempt = 0, array $options = []): array {
    $cell = $this->normalizeCell($h3_index_h8);
    $this->validateSeed($seed);
    if ($attempt < 0) {
      throw new \InvalidArgumentException('region_attempt_invalid');
    }

    $context = $this->validateContext($options['context'] ?? []);
    $manual = array_key_exists('manual_override', $options) && $options['manual_override'] !== NULL
      ? $this->validateManualOverride($options['manual_override'])
      : NULL;
    $provider = $manual === NULL && array_key_exists('provider_proposal', $options) && $options['provider_proposal'] !== NULL
      ? $this->validateProviderProposal($options['provider_proposal'])
      : NULL;

    if ($manual !== NULL) {
      $strategy = 'manual';
      $source = $manual;
    }
    elseif ($provider !== NULL) {
      $strategy = 'provider';
      $source = $provider;
    }
    else {
      $strategy = 'deterministic';
      $source = [];
    }

    $name = match ($strategy) {
      'manual' => $this->proposalName($manual),
      'provider' => $this->proposalName($provider),
      default => $this->nameForCell($cell, $seed, $attempt),
    };

    $code = $this->resolveOptionalText($options, $source, 'region_code', '');
    if ($code === '') {
      $code = $this->regionCodeForCell($cell);
    }
    $this->validateRegionCode($code, 'region_option_invalid');

    $source_dataset = $this->resolveOptionalText($options, $source, 'source_dataset', self::SOURCE_DATASET);
    if ($source_dataset === '') {
      $source_dataset = self::SOURCE_DATASET;
    }
    $this->validateShortText($source_dataset, 64, 'source_dataset', 'region_option_invalid');

    $source_resolution = $this->resolveOptionalText($options, $source, 'source_resolution', self::SOURCE_RESOLUTION);
    if ($source_resolution === '') {
      $source_resolution = self::SOURCE_RESOLUTION;
    }
    $this->validateShortText($source_resolution, 16, 'source_resolution', 'region_option_invalid');

    $priority_source = array_key_exists('source_priority', $options)
      ? $options['source_priority']
      : ($source['source_priority'] ?? ($context['source_priority'] ?? self::DEFAULT_SOURCE_PRIORITY));
    $source_priority = $this->validatePriority($priority_source, 'region_option_invalid');

    $biome_name = $this->resolveOptionalText($options, $source, 'biome_name', (string) ($context['biome_name'] ?? ''));
    $this->validateShortText($biome_name, self::MAX_NAME_LENGTH, 'biome_name', 'region_option_invalid');
    $realm_name = $this->resolveOptionalText($options, $source, 'realm_name', (string) ($context['realm_name'] ?? ''));
    $this->validateShortText($realm_name, self::MAX_NAME_LENGTH, 'realm_name', 'region_option_invalid');
    $environment_type = $this->resolveOptionalText($options, $source, 'environment_type', (string) ($context['environment_type'] ?? ''));
    if ($environment_type === '') {
      $environment_type = $name;
    }
    $this->validateShortText($environment_type, self::MAX_NAME_LENGTH, 'environment_type', 'region_option_invalid');

    $attributes = [
      'schema_version' => self::ATTRIBUTES_SCHEMA_VERSION,
      'strategy' => $strategy,
      'seed' => $seed,
      'attempt' => $attempt,
      'h3_index_h8' => $cell,
      'generated_by' => self::class,
    ];
    if ($provider !== NULL) {
      $attributes['provenance'] = $provider;
    }
    if ($manual !== NULL) {
      $attributes['manual_override'] = $manual;
    }
    if ($context !== []) {
      $attributes['resolved_context'] = array_intersect_key($context, array_flip([
        'source_dataset', 'source_resolution', 'source_priority', 'region_code',
        'region_name', 'biome_name', 'realm_name', 'environment_type', 'color_rgb',
      ]));
    }

    return [
      'h3_index_h8' => $cell,
      'source_dataset' => $source_dataset,
      'source_resolution' => $source_resolution,
      'source_priority' => $source_priority,
      'region_code' => $code,
      'region_name' => $name,
      'biome_name' => $biome_name,
      'realm_name' => $realm_name,
      'environment_type' => $environment_type,
      'attributes_json' => json_encode($attributes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ];
  }

  /**
   * Creates a canonical overlay payload, retrying deterministically on collision.
   *
   * Provider and manual names are never silently renamed; collisions with those
   * explicit names raise a collision error for an explicit caller retry.
   *
   * @param string $h3_index_h8
   *   H3 resolution 8 cell index.
   * @param int $seed
   *   Deterministic generation seed.
   * @param array<int, mixed> $occupied_names
   *   Existing region names, either strings or rows containing `region_name`.
   * @param array<string, mixed> $options
   *   Same options as buildCandidate(), plus `attempt` start offset and
   *   `max_attempts`.
   *
   * @return array<string, mixed>
   *   Canonical overlay row payload.
   */
  public function createRegion(string $h3_index_h8, int $seed, array $occupied_names = [], array $options = []): array {
    $cell = $this->normalizeCell($h3_index_h8);
    $this->validateSeed($seed);
    $occupied = $this->normalizeOccupiedNames($occupied_names);

    $start_attempt = $options['attempt'] ?? 0;
    if (!is_int($start_attempt) || $start_attempt < 0) {
      throw new \InvalidArgumentException('region_attempt_invalid');
    }
    $max_attempts = $options['max_attempts'] ?? self::DEFAULT_MAX_ATTEMPTS;
    if (!is_int($max_attempts) || $max_attempts < 1 || $max_attempts > self::MAX_ATTEMPTS_LIMIT) {
      throw new \InvalidArgumentException('region_max_attempts_invalid');
    }

    $has_manual = array_key_exists('manual_override', $options) && $options['manual_override'] !== NULL;
    $has_provider = array_key_exists('provider_proposal', $options) && $options['provider_proposal'] !== NULL;
    if ($has_manual || $has_provider) {
      $candidate = $this->buildCandidate($cell, $seed, $start_attempt, $options);
      if (isset($occupied[mb_strtolower($candidate['region_name'])])) {
        throw new \RuntimeException('region_name_collision');
      }
      return $candidate;
    }

    for ($offset = 0; $offset < $max_attempts; $offset++) {
      $attempt = $start_attempt + $offset;
      $candidate = $this->buildCandidate($cell, $seed, $attempt, $options);
      if (!isset($occupied[mb_strtolower($candidate['region_name'])])) {
        return $candidate;
      }
    }
    throw new \RuntimeException('region_name_collision');
  }

  private function normalizeCell(string $h3_index_h8): string {
    $cell = strtolower(trim($h3_index_h8));
    if ($cell === '' || strlen($cell) > self::H3_MAX_LENGTH || !preg_match('/^[0-9a-f]+$/', $cell)) {
      throw new \InvalidArgumentException('region_h3_invalid');
    }
    return $cell;
  }

  private function validateSeed(int $seed): void {
    if ($seed < 0 || $seed > self::MAX_SEED) {
      throw new \InvalidArgumentException('region_seed_invalid');
    }
  }

  /**
   * @return array<string, mixed>
   */
  private function validateContext(mixed $context): array {
    if ($context === NULL) {
      return [];
    }
    if (!is_array($context) || ($context !== [] && array_is_list($context))) {
      throw new \InvalidArgumentException('region_option_invalid: context');
    }
    return $context;
  }

  /**
   * @return array<string, mixed>
   */
  private function validateProviderProposal(mixed $proposal): array {
    if (!is_array($proposal) || ($proposal !== [] && array_is_list($proposal))) {
      throw new \InvalidArgumentException('region_provider_invalid: proposal');
    }
    $name = $proposal['region_name'] ?? $proposal['name'] ?? NULL;
    $this->validateName($name, 'region_provider_invalid');
    foreach (['region_code', 'biome_name', 'realm_name', 'environment_type'] as $field) {
      if (!array_key_exists($field, $proposal) || $proposal[$field] === NULL) {
        continue;
      }
      if (!is_string($proposal[$field])) {
        throw new \InvalidArgumentException('region_provider_invalid: ' . $field);
      }
      $value = trim($proposal[$field]);
      if ($field === 'region_code' && $value !== '') {
        $this->validateRegionCode($value, 'region_provider_invalid');
      }
      elseif ($field !== 'region_code') {
        $this->validateShortText($value, self::MAX_NAME_LENGTH, $field, 'region_provider_invalid');
      }
    }
    if (array_key_exists('source_priority', $proposal) && $proposal['source_priority'] !== NULL) {
      $this->validatePriority($proposal['source_priority'], 'region_provider_invalid');
    }
    return $proposal;
  }

  /**
   * @return array<string, mixed>|string
   */
  private function validateManualOverride(mixed $override): array|string {
    if (is_string($override)) {
      $this->validateName(trim($override), 'region_manual_invalid');
      return trim($override);
    }
    if (!is_array($override) || ($override !== [] && array_is_list($override))) {
      throw new \InvalidArgumentException('region_manual_invalid: override');
    }
    $name = $override['region_name'] ?? $override['name'] ?? NULL;
    $this->validateName($name, 'region_manual_invalid');
    if (array_key_exists('region_code', $override) && $override['region_code'] !== NULL) {
      if (!is_string($override['region_code'])) {
        throw new \InvalidArgumentException('region_manual_invalid: region_code');
      }
      $this->validateRegionCode(trim($override['region_code']), 'region_manual_invalid');
    }
    return $override;
  }

  /**
   * @param array<string, mixed>|string $source
   */
  private function proposalName(array|string $source): string {
    if (is_string($source)) {
      return $source;
    }
    $name = $source['region_name'] ?? $source['name'] ?? '';
    return trim((string) $name);
  }

  private function validateName(mixed $name, string $error_prefix): void {
    if (!is_string($name)) {
      throw new \InvalidArgumentException($error_prefix . ': name');
    }
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $name)) {
      throw new \InvalidArgumentException($error_prefix . ': name');
    }
  }

  private function validateRegionCode(string $code, string $error_prefix): void {
    if ($code === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/', $code)) {
      throw new \InvalidArgumentException($error_prefix . ': region_code');
    }
  }

  private function validateShortText(string $value, int $max_length, string $field, string $error_prefix): void {
    if (mb_strlen($value) > $max_length || preg_match('/[\x00-\x1F\x7F]/', $value)) {
      throw new \InvalidArgumentException($error_prefix . ': ' . $field);
    }
  }

  private function validatePriority(mixed $value, string $error_prefix): int {
    if (is_bool($value) || filter_var($value, FILTER_VALIDATE_INT) === FALSE) {
      throw new \InvalidArgumentException($error_prefix . ': source_priority');
    }
    $priority = (int) $value;
    if ($priority < 0 || $priority > 255) {
      throw new \InvalidArgumentException($error_prefix . ': source_priority');
    }
    return $priority;
  }

  /**
   * @param array<string, mixed> $options
   * @param array<string, mixed>|string $source
   */
  private function resolveOptionalText(array $options, array|string $source, string $field, string $fallback): string {
    if (array_key_exists($field, $options) && $options[$field] !== NULL) {
      if (!is_string($options[$field])) {
        throw new \InvalidArgumentException('region_option_invalid: ' . $field);
      }
      return trim($options[$field]);
    }
    if (is_array($source) && array_key_exists($field, $source) && $source[$field] !== NULL) {
      if (!is_string($source[$field])) {
        throw new \InvalidArgumentException('region_option_invalid: ' . $field);
      }
      return trim($source[$field]);
    }
    return trim($fallback);
  }

  /**
   * @param array<int, mixed> $occupied_names
   *
   * @return array<string, true>
   */
  private function normalizeOccupiedNames(array $occupied_names): array {
    $normalized = [];
    foreach ($occupied_names as $occupant) {
      if (is_array($occupant)) {
        $occupant = $occupant['region_name'] ?? $occupant['name'] ?? NULL;
      }
      if (!is_string($occupant)) {
        continue;
      }
      $name = mb_strtolower(trim($occupant));
      if ($name !== '') {
        $normalized[$name] = TRUE;
      }
    }
    return $normalized;
  }

  private function romanNumeral(int $number): string {
    $map = [
      1000 => 'M', 900 => 'CM', 500 => 'D', 400 => 'CD',
      100 => 'C', 90 => 'XC', 50 => 'L', 40 => 'XL',
      10 => 'X', 9 => 'IX', 5 => 'V', 4 => 'IV', 1 => 'I',
    ];
    $result = '';
    foreach ($map as $value => $symbol) {
      while ($number >= $value) {
        $result .= $symbol;
        $number -= $value;
      }
    }
    return $result;
  }

}
