<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Routes context-dependent spell resolutions through the canonical GM chat.
 */
final class GmSpellAdjudicationService {

  public function __construct(
    private readonly RoomChatService $roomChat,
    private readonly ?EffectLifecycleService $effects = NULL,
  ) {}

  /**
   * Request and return one GM adjudication without mutating campaign state.
   */
  public function adjudicate(
    array $target,
    array $mutation,
    array $context
  ): array {
    $campaign_id = (int) ($context['campaign_id'] ?? 0);
    $runtime = is_array($context['runtime_context'] ?? NULL)
      ? $context['runtime_context']
      : [];
    $room_id = trim((string) (
      $context['room_id'] ?? $runtime['room_id'] ?? ''
    ));
    $payload = is_array($mutation['value_payload'] ?? NULL)
      ? $mutation['value_payload']
      : [];
    $type = strtolower(trim((string) (
      $payload['adjudication_type'] ?? ''
    )));
    if ($campaign_id <= 0 || $room_id === '' || $type === '') {
      throw new \InvalidArgumentException(
        'GM spell adjudication requires campaign, room, and adjudication type.'
      );
    }
    $spell_id = strtolower(trim((string) (
      $context['spell_id'] ?? ''
    )));
    $spell_name = trim((string) (
      $context['spell_name'] ?? ''
    ));
    if ($spell_name === '') {
      $spell_name = $spell_id !== '' ? $spell_id : 'Spell';
    }
    $inputs = [];
    foreach ((array) ($payload['runtime_inputs'] ?? []) as $input) {
      if (!is_array($input)) {
        throw new \UnexpectedValueException(
          "GM spell adjudication '{$type}' has an invalid runtime input."
        );
      }
      $key = trim((string) ($input['key'] ?? ''));
      $minimum_rank = max(
        0,
        (int) ($input['minimum_rank'] ?? 0)
      );
      if ($minimum_rank > (int) ($context['cast_rank'] ?? 1)) {
        continue;
      }
      $required = $input['required'] ?? TRUE;
      if ($key === '' || (
        !array_key_exists($key, $runtime)
        && $required
      )) {
        throw new \InvalidArgumentException(
          "GM spell adjudication '{$type}' requires runtime input '{$key}'."
        );
      }
      if (!array_key_exists($key, $runtime)) {
        continue;
      }
      if (!is_scalar($runtime[$key])) {
        throw new \InvalidArgumentException(
          "GM spell adjudication '{$type}' runtime input '{$key}' must be scalar."
        );
      }
      $value = $runtime[$key];
      if (is_string($value)) {
        $value = trim($value);
      }
      $options = is_array($input['options'] ?? NULL)
        ? array_values(array_map(
          'strval',
          array_filter(
            $input['options'],
            'is_scalar'
          )
        ))
        : [];
      if ($options !== []
        && !in_array((string) $value, $options, TRUE)) {
        throw new \InvalidArgumentException(
          "GM spell adjudication '{$type}' runtime input '{$key}' must be one of: "
          . implode(', ', $options)
          . '.'
        );
      }
      if ($required && (is_string($value) && $value === '')) {
        throw new \InvalidArgumentException(
          "GM spell adjudication '{$type}' requires runtime input '{$key}'."
        );
      }
      $inputs[$key] = $value;
    }
    $actor_id = trim((string) (
      $context['source']['id']
      ?? $runtime['actor_id']
      ?? $target['id']
      ?? ''
    ));
    $actor_name = trim((string) (
      $runtime['actor_name'] ?? $actor_id
    ));
    $character_id = (int) (
      $runtime['character_id'] ?? 0
    );
    if ($actor_id === '' || $actor_name === '' || $character_id <= 0) {
      throw new \InvalidArgumentException(
        "GM spell adjudication '{$type}' requires canonical actor identity."
      );
    }
    $room = $this->activeRoomContext(
      is_array($runtime['dungeon_data'] ?? NULL)
        ? $runtime['dungeon_data']
        : [],
      $room_id
    );
    $target_hex = is_array($runtime['target_hex'] ?? NULL)
      ? $runtime['target_hex']
      : NULL;
    $prompt = trim((string) ($payload['gm_prompt'] ?? ''));
    if ($prompt === '') {
      throw new \InvalidArgumentException(
        "GM spell adjudication '{$type}' requires a GM prompt contract."
      );
    }
    $chat_template = trim((string) (
      $payload['chat_message_template'] ?? ''
    ));
    if ($chat_template === '') {
      $chat_template = '{actor} uses {spell}.';
    }
    $chat_message = $this->renderTemplate($chat_template, [
      'actor' => $actor_name,
      'spell' => $spell_name,
      'object_kind' => (string) ($inputs['object_kind'] ?? ''),
      'prestidigitation_mode' => (string) (
        $inputs['prestidigitation_mode'] ?? ''
      ),
      'effect_detail' => (string) (
        $inputs['effect_detail'] ?? ''
      ),
      'hex' => $this->formatHex($target_hex),
    ]);
    $gm_context = [
      'schema_version' => 'gm-spell-adjudication-v1',
      'spell' => [
        'id' => $spell_id,
        'name' => $spell_name,
        'adjudication_type' => $type,
        'prompt' => $prompt,
        'cast_rank' => (int) ($context['cast_rank'] ?? 1),
      ],
      'actor' => [
        'actor_id' => $actor_id,
        'character_id' => $character_id,
        'name' => $actor_name,
      ],
      'campaign' => [
        'campaign_id' => $campaign_id,
        'room_id' => $room_id,
        'phase' => (string) (
          $runtime['dungeon_data']['game_state']['phase'] ?? ''
        ),
        'round' => $runtime['dungeon_data']['game_state']['round'] ?? NULL,
        'encounter_id' => $runtime['dungeon_data']['game_state']['encounter_id'] ?? NULL,
      ],
      'room' => $room,
      'target_hex' => $target_hex,
      'target_actor' => $this->spellTargetContext($target),
      'target_object' => $this->spellObjectContext($target, $runtime),
      'runtime_inputs' => $inputs,
      'mutation_policy' => [
        'response_channel' => 'room_chat',
        'automatic_object_creation' => FALSE,
        'create_item_only_after_explicit_player_followup' => TRUE,
      ],
    ];
    if ($type === 'detect_magic') {
      $gm_context['magic_detection'] = $this->magicDetectionContext(
        $campaign_id,
        $room_id,
        $actor_id,
        $runtime,
        (int) ($context['cast_rank'] ?? 1),
        !empty($inputs['ignore_known_magic'])
      );
    }

    $result = $this->roomChat->postMessage(
      $campaign_id,
      $room_id,
      $actor_name,
      $chat_message,
      'player',
      $character_id,
      'room',
      TRUE,
      FALSE,
      NULL,
      [
        '_validated_encounter_talk' => TRUE,
        '_gm_spell_adjudication' => TRUE,
      ],
      [
        'response_mode' => 'actor_scoped',
        'include_legacy_overlay' => FALSE,
        'gm_context' => $gm_context,
      ]
    );
    $gm_response = $result['gm_response'] ?? NULL;
    if (!is_array($gm_response)) {
      throw new \RuntimeException(
        "GM spell adjudication '{$type}' produced no room-chat response."
      );
    }
    return [
      'kind' => 'gm_adjudication',
      'adjudication_type' => $type,
      'chat_message' => $result['message'] ?? NULL,
      'gm_response' => $gm_response,
      'narration' => (string) (
        $gm_response['message'] ?? $gm_response['text'] ?? ''
      ),
    ];
  }

  /**
   * Project one adjudication target's canonical actor context.
   *
   * @return array<string,mixed>
   */
  private function spellTargetContext(array $target): array {
    $entity = is_array($target['actor_entity'] ?? NULL)
      ? $target['actor_entity']
      : [];
    $name = trim((string) (
      $entity['name']
      ?? $entity['basicInfo']['name']
      ?? $entity['state']['metadata']['name']
      ?? $target['entity_id']
      ?? $target['id']
      ?? ''
    ));
    $ancestry = trim((string) (
      $entity['ancestry']
      ?? $entity['species']
      ?? $entity['state']['metadata']['ancestry']
      ?? $entity['state']['character_data']['ancestry']
      ?? ''
    ));
    return [
      'entity_id' => (string) (
        $target['entity_id'] ?? $target['id'] ?? ''
      ),
      'participant_id' => (int) (
        $target['participant_id'] ?? 0
      ),
      'name' => $name,
      'ancestry' => $ancestry,
      'skill_modifiers' => $this->normalizeSkillModifiers($entity),
    ];
  }

  /**
   * Project canonical target object effects for GM adjudication.
   *
   * @return array<string,mixed>
   */
  private function spellObjectContext(
    array $target,
    array $runtime
  ): array {
    $scope = strtolower(trim((string) (
      $target['scope'] ?? ''
    )));
    $id = trim((string) ($target['id'] ?? ''));
    $imprints = [];
    if ($this->effects !== NULL
      && in_array($scope, ['item', 'object'], TRUE)
      && $id !== '') {
      foreach ($this->effects->activeTargetEffects(
        $scope,
        $id
      ) as $effect) {
        $payload = is_array($effect['value_payload'] ?? NULL)
          ? $effect['value_payload']
          : [];
        if (strtolower((string) ($payload['kind'] ?? ''))
          === 'psychic_object_imprint') {
          $imprints[] = [
            'definition_id' => (string) (
              $effect['definition_id'] ?? ''
            ),
            'message' => trim((string) (
              $payload['imprinted_message']
              ?? $payload['message']
              ?? ''
            )),
          ];
        }
      }
    }
    $dungeon = is_array($runtime['dungeon_data'] ?? NULL)
      ? $runtime['dungeon_data']
      : [];
    $ownership = $this->findItemOwnership($id, $dungeon);
    return [
      'scope' => $scope,
      'id' => $id,
      'owner_type' => (string) ($ownership['owner_type'] ?? ''),
      'owner_ref' => (string) ($ownership['owner_ref'] ?? ''),
      'location_type' => (string) (
        $ownership['location_type'] ?? ''
      ),
      'item' => is_array($ownership['item'] ?? NULL)
        ? $ownership['item']
        : NULL,
      'imprints' => array_values(array_filter(
        $imprints,
        static fn(array $imprint): bool =>
          $imprint['message'] !== ''
      )),
    ];
  }

  /**
   * Resolve canonical item ownership from the current runtime projection.
   *
   * @return array<string,mixed>
   */
  private function findItemOwnership(string $item_id, array $dungeon): array {
    $normalized = strtolower(trim($item_id));
    foreach ((array) ($dungeon['items'] ?? []) as $item) {
      if (!is_array($item)) {
        continue;
      }
      $candidate = strtolower(trim((string) (
        $item['item_instance_id']
        ?? $item['instance_id']
        ?? $item['id']
        ?? ''
      )));
      if ($candidate === $normalized) {
        return [
          'owner_type' => (string) (
            $item['owner_type'] ?? $item['location_type'] ?? ''
          ),
          'owner_ref' => (string) (
            $item['owner_id'] ?? $item['location_ref'] ?? ''
          ),
          'location_type' => (string) (
            $item['location_type'] ?? ''
          ),
          'item' => $item,
        ];
      }
    }
    foreach ((array) ($dungeon['entities'] ?? []) as $entity) {
      if (!is_array($entity)) {
        continue;
      }
      $entity_id = trim((string) (
        $entity['entity_instance_id']
        ?? $entity['instance_id']
        ?? $entity['id']
        ?? ''
      ));
      $inventories = [
        $entity['inventory'] ?? NULL,
        $entity['state']['inventory'] ?? NULL,
        $entity['state']['character_data']['inventory'] ?? NULL,
      ];
      foreach ($inventories as $inventory) {
        if (!is_array($inventory)) {
          continue;
        }
        foreach ($inventory as $bucket) {
          foreach (is_array($bucket) ? $bucket : [] as $item) {
            if (!is_array($item)) {
              continue;
            }
            $candidate = strtolower(trim((string) (
              $item['item_instance_id']
              ?? $item['instance_id']
              ?? $item['id']
              ?? $item['item_id']
              ?? ''
            )));
            if ($candidate === $normalized) {
              return [
                'owner_type' => 'character',
                'owner_ref' => $entity_id,
                'location_type' => 'carried',
                'item' => $item,
              ];
            }
          }
        }
      }
    }
    return [];
  }

  /**
   * @return array<string,int>
   */
  private function normalizeSkillModifiers(array $entity): array {
    $sources = array_values(array_filter([
      is_array($entity['skills'] ?? NULL)
        ? $entity['skills']
        : NULL,
      is_array($entity['state']['skills'] ?? NULL)
        ? $entity['state']['skills']
        : NULL,
      is_array($entity['state']['character_data']['skills'] ?? NULL)
        ? $entity['state']['character_data']['skills']
        : NULL,
    ], 'is_array'));
    $modifiers = [];
    foreach ($sources as $skills) {
      foreach ($skills as $key => $value) {
        if (is_array($value)) {
          $name = trim((string) (
            $value['name'] ?? $value['skill'] ?? $key
          ));
          $modifier = $value['modifier']
            ?? $value['bonus']
            ?? $value['total']
            ?? NULL;
        }
        else {
          $name = is_string($key) ? $key : '';
          $modifier = $value;
        }
        if ($name === '' || !is_numeric($modifier)) {
          continue;
        }
        $name = strtolower(trim((string) preg_replace(
          '/[^a-z0-9]+/',
          '_',
          strtolower($name)
        )));
        $modifiers[$name] = (int) $modifier;
      }
    }
    return $modifiers;
  }

  private function activeRoomContext(array $dungeon, string $room_id): array {
    foreach ((array) ($dungeon['rooms'] ?? []) as $room) {
      if (!is_array($room)
        || (string) ($room['room_id'] ?? $room['id'] ?? '') !== $room_id) {
        continue;
      }
      return [
        'room_id' => $room_id,
        'name' => (string) (
          $room['name'] ?? $room['room_name'] ?? $room_id
        ),
        'description' => (string) (
          $room['description'] ?? ''
        ),
        'environment' => (array) (
          $room['environment_tags']
          ?? $room['environment']
          ?? []
        ),
        'visible_contents' => (array) (
          $room['contents'] ?? []
        ),
        'entities' => (array) ($room['entities'] ?? []),
      ];
    }
    return ['room_id' => $room_id];
  }

  private function magicDetectionContext(
    int $campaign_id,
    string $room_id,
    string $actor_id,
    array $runtime,
    int $cast_rank,
    bool $ignore_known_magic
  ): array {
    $dungeon = is_array($runtime['dungeon_data'] ?? NULL)
      ? $runtime['dungeon_data']
      : [];
    $origin = $this->actorHex($actor_id, $dungeon);
    $entities = array_values(array_filter(
      (array) ($dungeon['entities'] ?? []),
      'is_array'
    ));
    $actor_team = $this->entityTeam(
      $this->findEntity($actor_id, $entities) ?? []
    );
    $candidates = [];

    foreach ((array) ($dungeon['items'] ?? []) as $item) {
      $this->appendMagicItemCandidates(
        $item,
        NULL,
        '',
        $origin,
        $candidates
      );
    }
    foreach ($entities as $entity) {
      $entity_id = $this->entityId($entity);
      $entity_hex = $this->entryHex($entity);
      $team = $this->entityTeam($entity);
      $known = $entity_id === $actor_id
        || ($actor_team !== '' && $team !== '' && $team === $actor_team);
      $inventory = $entity['inventory']
        ?? $entity['state']['inventory']
        ?? [];
      $this->appendMagicItemCandidates(
        $inventory,
        $entity_hex,
        $entity_id,
        $origin,
        $candidates,
        $known
      );
      if ($this->effects !== NULL && $entity_id !== '') {
        foreach ($this->effects->activeTargetEffects(
          'participant',
          $entity_id
        ) as $effect) {
          $candidate = $this->magicEffectCandidate(
            $effect,
            $entity_id,
            $entity_hex,
            $origin,
            $known
          );
          if ($candidate !== NULL) {
            $candidates[] = $candidate;
          }
        }
      }
    }
    $room = $this->activeRoomContext($dungeon, $room_id);
    $room_contents = is_array($room['visible_contents'] ?? NULL)
      ? $room['visible_contents']
      : [];
    $this->appendMagicItemCandidates(
      $room_contents,
      NULL,
      '',
      $origin,
      $candidates
    );
    if ($this->effects !== NULL) {
      foreach ($this->effects->activeTargetEffects(
        'room',
        $room_id
      ) as $effect) {
        $candidate = $this->magicEffectCandidate(
          $effect,
          $room_id,
          NULL,
          $origin,
          FALSE
        );
        if ($candidate !== NULL) {
          $candidates[] = $candidate;
        }
      }
    }

    $unique = [];
    foreach ($candidates as $candidate) {
      $key = (string) (
        $candidate['source_type'] ?? ''
      ) . ':' . (string) (
        $candidate['source_id'] ?? ''
      );
      $unique[$key] = $candidate;
    }
    $candidates = array_values($unique);
    $eligible_candidates = array_values(array_filter(
      $candidates,
      static fn(array $candidate): bool =>
        $candidate['within_pulse_range'] === TRUE
        && (!$ignore_known_magic
          || empty($candidate['known_to_caster']))
    ));
    usort($candidates, static fn(array $left, array $right): int =>
      (int) ($right['rank'] ?? 0)
      <=> (int) ($left['rank'] ?? 0)
    );
    usort($eligible_candidates, static fn(array $left, array $right): int =>
      (int) ($right['rank'] ?? 0)
      <=> (int) ($left['rank'] ?? 0)
    );

    return [
      'schema_version' => 'detect-magic-sense-v1',
      'campaign_id' => $campaign_id,
      'room_id' => $room_id,
      'actor_ref' => $actor_id,
      'base_sense_range_ft' => 0,
      'pulse_sense_range_ft' => 30,
      'origin_hex' => $origin,
      'cast_rank' => $cast_rank,
      'ignore_known_magic' => $ignore_known_magic,
      'reveal_school' => $cast_rank >= 3,
      'pinpoint_source' => $cast_rank >= 4,
      'candidates' => $candidates,
      'eligible_candidates' => $eligible_candidates,
      'highest_rank_candidate' => $eligible_candidates[0] ?? NULL,
    ];
  }

  private function appendMagicItemCandidates(
    mixed $value,
    ?array $owner_hex,
    string $owner_id,
    ?array $origin,
    array &$candidates,
    bool $known = FALSE
  ): void {
    if (!is_array($value)) {
      return;
    }
    if (isset($value['item_id'])
      || isset($value['item_instance_id'])
      || isset($value['object_id'])
      || (isset($value['name']) && $this->isMagical($value))) {
      if (!$this->isMagical($value)) {
        return;
      }
      $hex = $this->entryHex($value) ?? $owner_hex;
      $id = (string) (
        $value['item_instance_id']
        ?? $value['instance_id']
        ?? $value['object_id']
        ?? $value['item_id']
        ?? $value['id']
        ?? ''
      );
      $candidates[] = [
        'source_type' => $owner_id !== '' ? 'held_item' : 'room_item',
        'source_id' => $id,
        'owner_id' => $owner_id,
        'label' => (string) (
          $value['name'] ?? $value['label'] ?? $id
        ),
        'school' => $this->magicSchool($value),
        'rank' => (int) (
          $value['rank']
          ?? $value['spell_rank']
          ?? $value['item_level']
          ?? $value['level']
          ?? 0
        ),
        'known_to_caster' => $known,
        'position' => $hex,
        'distance_ft' => $origin !== NULL && $hex !== NULL
          ? $this->hexDistance($origin, $hex) * SensoryPerceptionService::HEX_FEET
          : NULL,
        'within_pulse_range' => $origin !== NULL && $hex !== NULL
          ? $this->hexDistance($origin, $hex) * SensoryPerceptionService::HEX_FEET <= 30
          : NULL,
      ];
      return;
    }
    foreach ($value as $child) {
      $this->appendMagicItemCandidates(
        $child,
        $owner_hex,
        $owner_id,
        $origin,
        $candidates,
        $known
      );
    }
  }

  private function magicEffectCandidate(
    array $effect,
    string $source_id,
    ?array $source_hex,
    ?array $origin,
    bool $known
  ): ?array {
    $metadata = is_array($effect['metadata'] ?? NULL)
      ? $effect['metadata']
      : [];
    $payload = is_array($effect['value_payload'] ?? NULL)
      ? $effect['value_payload']
      : [];
    $definition = strtolower(trim((string) (
      $effect['definition_id'] ?? ''
    )));
    $source_type = strtolower(trim((string) (
      $effect['source_type'] ?? ''
    )));
    $merged = array_replace($effect, $metadata, $payload);
    if (!str_contains($definition, 'spell')
      && !str_contains($definition, 'magic')
      && $source_type !== 'spell'
      && !$this->isMagical($merged)) {
      return NULL;
    }
    $hex = $this->entryHex($merged) ?? $source_hex;
    $distance = $origin !== NULL && $hex !== NULL
      ? $this->hexDistance($origin, $hex) * SensoryPerceptionService::HEX_FEET
      : NULL;
    return [
      'source_type' => 'ongoing_effect',
      'source_id' => $source_id,
      'label' => $definition !== '' ? $definition : $source_id,
      'school' => $this->magicSchool($merged),
      'rank' => (int) (
        $metadata['cast_rank']
        ?? $merged['spell_rank']
        ?? $merged['rank']
        ?? 0
      ),
      'known_to_caster' => $known,
      'position' => $hex,
      'distance_ft' => $distance,
      'within_pulse_range' => $distance !== NULL
        ? $distance <= 30
        : NULL,
    ];
  }

  private function isMagical(array $entry): bool {
    if (!empty($entry['magical'])
      || !empty($entry['is_magical'])
      || !empty($entry['magic_item'])) {
      return TRUE;
    }
    $traits = array_map(
      'strtolower',
      array_map('strval', (array) ($entry['traits'] ?? []))
    );
    return in_array('magical', $traits, TRUE)
      || in_array('magic', $traits, TRUE);
  }

  private function magicSchool(array $entry): string {
    $school = strtolower(trim((string) (
      $entry['school']
      ?? $entry['magic_school']
      ?? ''
    )));
    if ($school !== '') {
      return $school;
    }
    foreach ([
      'abjuration',
      'conjuration',
      'divination',
      'enchantment',
      'evocation',
      'illusion',
      'necromancy',
      'transmutation',
    ] as $candidate) {
      $traits = array_map(
        'strtolower',
        array_map('strval', (array) ($entry['traits'] ?? []))
      );
      if (in_array($candidate, $traits, TRUE)) {
        return $candidate;
      }
    }
    return 'unknown';
  }

  private function actorHex(string $actor_id, array $dungeon): ?array {
    return $this->entryHex(
      $this->findEntity($actor_id, (array) (
        $dungeon['entities'] ?? []
      )) ?? []
    );
  }

  private function findEntity(
    string $actor_id,
    array $entities
  ): ?array {
    foreach ($entities as $entity) {
      if (is_array($entity)
        && $this->entityId($entity) === $actor_id) {
        return $entity;
      }
    }
    return NULL;
  }

  private function entityId(array $entity): string {
    foreach ([
      'entity_instance_id',
      'instance_id',
      'entity_id',
      'actor_id',
      'id',
    ] as $key) {
      if (is_scalar($entity[$key] ?? NULL)
        && trim((string) $entity[$key]) !== '') {
        return trim((string) $entity[$key]);
      }
    }
    return '';
  }

  private function entityTeam(array $entity): string {
    return strtolower(trim((string) (
      $entity['team']
      ?? $entity['state']['team']
      ?? ''
    )));
  }

  private function entryHex(array $entry): ?array {
    $position = is_array($entry['position'] ?? NULL)
      ? $entry['position']
      : (is_array($entry['placement']['hex'] ?? NULL)
        ? $entry['placement']['hex']
        : (is_array($entry['placement'] ?? NULL)
          ? $entry['placement']
          : []));
    $q = $entry['position_q'] ?? $position['q'] ?? $entry['q'];
    $r = $entry['position_r'] ?? $position['r'] ?? $entry['r'];
    return is_numeric($q) && is_numeric($r)
      ? ['q' => (int) $q, 'r' => (int) $r]
      : NULL;
  }

  private function hexDistance(array $left, array $right): int {
    $dq = $right['q'] - $left['q'];
    $dr = $right['r'] - $left['r'];
    return max(abs($dq), abs($dr), abs($dq + $dr));
  }

  private function renderTemplate(string $template, array $values): string {
    return preg_replace_callback(
      '/\{([a-z_]+)\}/',
      static fn(array $matches): string => (string) (
        $values[$matches[1]] ?? $matches[0]
      ),
      $template
    ) ?? $template;
  }

  private function formatHex(?array $hex): string {
    return is_array($hex)
      && is_numeric($hex['q'] ?? NULL)
      && is_numeric($hex['r'] ?? NULL)
      ? ((int) $hex['q']) . ':' . ((int) $hex['r'])
      : 'the selected area';
  }

}
