<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Resolves allocated rooms, reusing published rooms before generating missing ones.
 *
 * Published rooms always win. Only a clean runtime_selection_failed miss is
 * delegated to CanonicalRoomBuildService::generateForRuntime(). Selection or
 * generation failures hard-fail; this adapter never mutates a district and
 * never publishes canonical room versions.
 */
final class MissingRoomGenerationAdapter {

  public const SCHEMA_VERSION = 'missing-room-generation-v1';
  public const BASIS = 'missing_room_generation_adapter_v1';

  private const ROLE_ROOM_TYPES = [
    RoomRoleAllocator::ROLE_ENTRY => 'entrance',
    RoomRoleAllocator::ROLE_CONNECTOR => 'corridor',
    RoomRoleAllocator::ROLE_GOAL => 'exit',
    RoomRoleAllocator::ROLE_UTILITY => 'chamber',
    RoomRoleAllocator::ROLE_BOSS => 'boss_chamber',
    RoomRoleAllocator::ROLE_LOOT => 'vault',
    RoomRoleAllocator::ROLE_SERVICE => 'workshop',
  ];

  private const ROLE_SIZE_CATEGORIES = [
    RoomRoleAllocator::ROLE_ENTRY => 'medium',
    RoomRoleAllocator::ROLE_CONNECTOR => 'small',
    RoomRoleAllocator::ROLE_GOAL => 'medium',
    RoomRoleAllocator::ROLE_UTILITY => 'medium',
    RoomRoleAllocator::ROLE_BOSS => 'large',
    RoomRoleAllocator::ROLE_LOOT => 'small',
    RoomRoleAllocator::ROLE_SERVICE => 'medium',
  ];

  public function __construct(
    private readonly RuntimeCanonicalContentResolver $resolver,
    private readonly CanonicalRoomBuildService $roomBuild,
  ) {}

  /**
   * Resolves a DG-021 room role allocation in room order.
   *
   * @param array<string, mixed> $allocation
   *   RoomRoleAllocator output: profile_id (or profile/theme), seed, rooms.
   * @param array<string, mixed> $options
   *   Optional request constraints: level, size_category, room_type, prompt,
   *   terrain_type, tags, required_tags, min_entry_ports, min_exit_ports,
   *   exit_ports.
   *
   * @return array<string, mixed>
   *   Canonical room versions plus reuse/generation evidence.
   */
  public function resolveRooms(array $allocation, array $options = []): array {
    $profile_id = $this->profileId($allocation);
    $seed = $this->seed($allocation['seed'] ?? NULL);
    if (!isset($allocation['rooms']) || !is_array($allocation['rooms']) || $allocation['rooms'] === []) {
      throw new \InvalidArgumentException('missing_room_generation_rooms_invalid');
    }
    $seen = [];
    $rooms = [];
    $reused = 0;
    $generated = 0;
    foreach ($allocation['rooms'] as $position => $room) {
      if (!is_array($room)) {
        throw new \InvalidArgumentException('missing_room_generation_room_invalid:' . (string) $position);
      }
      $index = $room['index'] ?? NULL;
      if (!is_int($index) || $index < 0) {
        throw new \InvalidArgumentException('missing_room_generation_room_index_invalid:' . (string) $position);
      }
      if (isset($seen[$index])) {
        throw new \InvalidArgumentException('missing_room_generation_room_index_duplicate:' . (string) $index);
      }
      $seen[$index] = TRUE;
      $role = $room['role'] ?? NULL;
      if (!is_string($role) || !in_array($role, RoomRoleAllocator::ROLES, TRUE)) {
        throw new \InvalidArgumentException('missing_room_generation_role_invalid:' . (string) $index);
      }
      $request = [
        'profile_id' => $profile_id,
        'index' => $index,
        'role' => $role,
        'seed' => $this->deriveRoomSeed($seed, $index, $role, $profile_id),
      ] + $options;
      unset($request['theme'], $request['profile']);
      $resolved = $this->resolveRoom($request);
      $rooms[] = [
        'index' => $index,
        'role' => $role,
        'seed' => $request['seed'],
        'reused' => $resolved['reused'],
        'generated' => $resolved['generated'],
        'room_version' => $resolved,
      ];
      if ($resolved['reused']) {
        $reused++;
      }
      if ($resolved['generated']) {
        $generated++;
      }
    }
    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'profile_id' => $profile_id,
      'seed' => $seed,
      'room_count' => count($rooms),
      'rooms' => $rooms,
      'reused_count' => $reused,
      'generated_count' => $generated,
      'evidence' => [
        'published_rooms_reused_first' => TRUE,
        'profile_constrained' => TRUE,
        'seed_constrained' => TRUE,
        'district_mutated' => FALSE,
      ],
    ];
  }

  /**
   * Resolves one room: reuse a published room first, otherwise generate it.
   *
   * @param array<string, mixed> $request
   *   profile_id, role, seed, index; optional level, size_category, room_type,
   *   prompt, terrain_type, tags, required_tags, min_entry_ports,
   *   min_exit_ports, exit_ports.
   *
   * @return array<string, mixed>
   *   Canonical room version in RuntimeCanonicalContentResolver shape with
   *   reused/generated flags.
   */
  public function resolveRoom(array $request): array {
    $profile_id = $this->profileId($request);
    $role = $request['role'] ?? NULL;
    if (!is_string($role) || !in_array($role, RoomRoleAllocator::ROLES, TRUE)) {
      throw new \InvalidArgumentException('missing_room_generation_role_invalid');
    }
    $index = $request['index'] ?? 0;
    if (!is_int($index) || $index < 0) {
      throw new \InvalidArgumentException('missing_room_generation_room_index_invalid');
    }
    $seed = $this->seed($request['seed'] ?? NULL);
    $level = $request['level'] ?? 1;
    if (!is_int($level) || $level < -1 || $level > 25) {
      throw new \InvalidArgumentException('missing_room_generation_level_invalid');
    }
    $room_type = $request['room_type'] ?? self::ROLE_ROOM_TYPES[$role];
    if (!is_string($room_type) || !in_array($room_type, GenerationVocabulary::ROOM_TYPES, TRUE)) {
      throw new \InvalidArgumentException('missing_room_generation_room_type_invalid');
    }
    $size_category = $request['size_category'] ?? self::ROLE_SIZE_CATEGORIES[$role];
    if (!is_string($size_category) || !in_array($size_category, GenerationVocabulary::SIZE_CATEGORIES, TRUE)) {
      throw new \InvalidArgumentException('missing_room_generation_size_category_invalid');
    }
    $terrain_type = $request['terrain_type'] ?? $this->defaultTerrain($profile_id);
    if (!is_string($terrain_type) || $terrain_type === '') {
      throw new \InvalidArgumentException('missing_room_generation_terrain_type_invalid');
    }
    $tags = $this->stringList($request['tags'] ?? [], 'tags');
    $required_tags = $this->stringList($request['required_tags'] ?? [], 'required_tags');
    $prompt = $this->prompt($request, $profile_id, $role, $index, $seed, $room_type, $size_category, $terrain_type, $level);
    $criteria = [
      'tags' => array_values(array_unique(array_filter(array_merge(
        $tags,
        [$profile_id, $role, $room_type, $size_category, $terrain_type]
      )))),
      'required_tags' => array_values(array_unique($required_tags)),
      'size_category' => $size_category,
      'room_type' => $room_type,
      'terrain_type' => $terrain_type,
      'min_entry_ports' => $this->portMinimum($request['min_entry_ports'] ?? 1, 'min_entry_ports'),
      'min_exit_ports' => $this->portMinimum($request['min_exit_ports'] ?? 1, 'min_exit_ports'),
      'seed' => $seed,
    ];

    try {
      $selected = $this->resolver->selectPublishedRoom($criteria);
    }
    catch (RuntimeGenerationException $e) {
      if ($e->getMessage() !== 'runtime_selection_failed') {
        throw $e;
      }
      return $this->generateMissingRoom($request, $criteria, $prompt, $profile_id, $role, $index, $seed, $room_type, $size_category, $level);
    }
    if (!is_array($selected['room_payload'] ?? NULL) || !is_string($selected['room_version_id'] ?? NULL) || !is_string($selected['room_id'] ?? NULL)) {
      throw new RuntimeGenerationException('missing_room_generation_failed', [[
        'code' => 'missing_room_generation_failed',
        'pointer' => '/published_room',
        'message' => 'Published room selection returned an incomplete canonical room version.',
        'severity' => 'error',
      ]], 500);
    }
    $selected['reused'] = TRUE;
    $selected['generated'] = FALSE;
    $selected['selection'] = (array) ($selected['selection'] ?? []) + ['criteria' => $criteria];
    $selected['selection']['reused'] = TRUE;
    $selected['selection']['generated'] = FALSE;
    $selected['selection']['role'] = $role;
    $selected['selection']['index'] = $index;
    return $selected;
  }

  /**
   * Generates a missing room through the canonical build authority.
   *
   * @param array<string, mixed> $request
   * @param array<string, mixed> $criteria
   */
  private function generateMissingRoom(
    array $request,
    array $criteria,
    string $prompt,
    string $profile_id,
    string $role,
    int $index,
    int $seed,
    string $room_type,
    string $size_category,
    int $level,
  ): array {
    $exit_ports = NULL;
    if (array_key_exists('exit_ports', $request) && $request['exit_ports'] !== NULL) {
      $exit_ports = $this->portMinimum($request['exit_ports'], 'exit_ports');
    }
    try {
      $built = $this->roomBuild->generateForRuntime(
        [
          'prompt' => $prompt,
          'theme' => $profile_id,
          'size_category' => $size_category,
          'room_type' => $room_type,
          'level' => $level,
          'seed' => $seed,
        ],
        NULL,
        $exit_ports,
        static function (array $room) use ($profile_id, $role, $index, $seed, $criteria): array {
          $metadata = is_array($room['metadata'] ?? NULL) ? $room['metadata'] : [];
          $generated_by = (is_array($metadata['generated_by'] ?? NULL) ? $metadata['generated_by'] : []) + [
            'source' => 'missing_room_generation_adapter',
            'service' => 'canonical_room_build',
            'profile_id' => $profile_id,
            'role' => $role,
            'room_index' => $index,
            'seed' => $seed,
          ];
          $metadata['generated_by'] = $generated_by;
          $metadata['runtime_generated'] = TRUE;
          $metadata['tags'] = array_values(array_unique(array_filter(array_map(
            'strval',
            array_merge((array) ($metadata['tags'] ?? []), (array) ($criteria['tags'] ?? []), ['missing_room_generated'])
          ))));
          return ['metadata' => $metadata];
        },
      );
    }
    catch (CanonicalGenerationException $e) {
      throw new RuntimeGenerationException('missing_room_generation_failed', $e->getFindings(), $e->httpStatus(), $e);
    }
    catch (RuntimeGenerationException $e) {
      throw $e;
    }
    catch (\Throwable $e) {
      throw new RuntimeGenerationException('missing_room_generation_failed', [[
        'code' => 'missing_room_generation_failed',
        'pointer' => '/generation',
        'message' => $e->getMessage(),
        'severity' => 'error',
      ]], 500, $e);
    }
    $room = $built['room'] ?? NULL;
    $room_id = $built['runtime_room_id'] ?? NULL;
    $version = $built['version'] ?? NULL;
    if (!is_array($room) || !is_string($room_id) || $room_id === '' || !is_string($version) || $version === '') {
      throw new RuntimeGenerationException('missing_room_generation_failed', [[
        'code' => 'missing_room_generation_failed',
        'pointer' => '/generation',
        'message' => 'Canonical room build returned an incomplete runtime room.',
        'severity' => 'error',
      ]], 500);
    }
    return [
      'room_version_id' => 'runtime-' . $room_id,
      'room_payload' => $room,
      'room_id' => $room_id,
      'version' => $version,
      'row' => [
        'version_id' => 'runtime-' . $room_id,
        'room_id' => $room_id,
        'version' => $version,
      ],
      'selection' => [
        'criteria' => $criteria,
        'reused' => FALSE,
        'generated' => TRUE,
        'role' => $role,
        'index' => $index,
      ],
      'reused' => FALSE,
      'generated' => TRUE,
    ];
  }

  /**
   * @param array<string, mixed> $input
   */
  private function profileId(array $input): string {
    $profile = $input['profile_id'] ?? $input['profile'] ?? $input['theme'] ?? NULL;
    if (!is_string($profile) || trim($profile) === '' || !DistrictProfileRegistry::has($profile)) {
      throw new \InvalidArgumentException('missing_room_generation_profile_invalid');
    }
    return DistrictProfileRegistry::canonicalize($profile);
  }

  private function seed(mixed $seed): int {
    if (!is_int($seed) || $seed < RoomRoleAllocator::MIN_SEED || $seed > RoomRoleAllocator::MAX_SEED) {
      throw new \InvalidArgumentException('missing_room_generation_seed_invalid');
    }
    return $seed;
  }

  private function deriveRoomSeed(int $base_seed, int $index, string $role, string $profile_id): int {
    $hash = hash('sha256', sprintf('%d:%d:%s:%s', $base_seed, $index, $role, $profile_id));
    return (int) (hexdec(substr($hash, 0, 8)) & 0x7FFFFFFF);
  }

  private function defaultTerrain(string $profile_id): string {
    $options = DistrictProfileRegistry::terrainOptionsForProfile($profile_id);
    return (string) ($options[0] ?? 'stone_floor');
  }

  /**
   * @return list<string>
   */
  private function stringList(mixed $values, string $field): array {
    if (!is_array($values)) {
      throw new \InvalidArgumentException('missing_room_generation_' . $field . '_invalid');
    }
    $list = [];
    foreach ($values as $value) {
      if (!is_string($value) || trim($value) === '') {
        throw new \InvalidArgumentException('missing_room_generation_' . $field . '_invalid');
      }
      $list[] = trim($value);
    }
    return array_values(array_unique($list));
  }

  private function portMinimum(mixed $value, string $field): int {
    if (!is_int($value) || $value < 0) {
      throw new \InvalidArgumentException('missing_room_generation_' . $field . '_invalid');
    }
    return $value;
  }

  /**
   * @param array<string, mixed> $request
   */
  private function prompt(
    array $request,
    string $profile_id,
    string $role,
    int $index,
    int $seed,
    string $room_type,
    string $size_category,
    string $terrain_type,
    int $level,
  ): string {
    if (array_key_exists('prompt', $request) && $request['prompt'] !== NULL) {
      if (!is_string($request['prompt']) || trim($request['prompt']) === '' || mb_strlen(trim($request['prompt'])) > 2000) {
        throw new \InvalidArgumentException('missing_room_generation_prompt_invalid');
      }
      return trim($request['prompt']);
    }
    return sprintf(
      'Generate a %s %s canonical room for the %s profile (role %s, index %d, seed %d, level %d) using %s terrain.',
      $size_category,
      $room_type,
      $profile_id,
      $role,
      $index,
      $seed,
      $level,
      $terrain_type
    );
  }

}
