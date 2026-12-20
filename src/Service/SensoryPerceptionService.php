<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Geometry\DistrictSurfaceLocator;
use Drupal\dungeoncrawler_content\Geometry\PlacementRules;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Canonical actor speaking, sensing, and perception-range authority.
 */
final class SensoryPerceptionService {

  public const HEX_FEET = 5;

  public const INTERPERSONAL_ZONES = [
    'intimate' => ['min_ft' => 0, 'max_ft' => 0],
    'personal' => ['min_ft' => 5, 'max_ft' => 5],
    'social' => ['min_ft' => 10, 'max_ft' => 10],
    'public' => ['min_ft' => 15, 'max_ft' => 25],
    'beyond_public' => ['min_ft' => 30, 'max_ft' => NULL],
  ];

  public const DEFAULT_SPEAKING_RANGES = [
    'whisper' => 5,
    'relaxed' => 10,
    'projected' => 25,
  ];

  public const PERCEPTION_TRANSITIONS = [
    'hidden_target' => [
      'undetected' => [
        'success' => 'hidden',
        'critical_success' => 'observed',
      ],
      'hidden' => [
        'critical_success' => 'observed',
      ],
    ],
    'illusory_subject' => [
      'believed' => [
        'success' => 'disbelieved',
        'critical_success' => 'disbelieved',
      ],
    ],
  ];

  public function __construct(
    private readonly ?CombatEffectModifierService $effects = NULL,
    private readonly ?EffectLifecycleService $lifecycle = NULL,
  ) {}

  /**
   * Normalize the permanent sensory contract on one actor-shaped payload.
   */
  public function normalizeActorProfile(array $actor): array {
    $source = is_array($actor['sensory'] ?? NULL)
      ? $actor['sensory']
      : (is_array($actor['perception']['sensory'] ?? NULL)
        ? $actor['perception']['sensory']
        : []);
    $speaking = is_array($source['speaking_ranges_ft'] ?? NULL)
      ? $source['speaking_ranges_ft']
      : [];
    $ranges = self::DEFAULT_SPEAKING_RANGES;
    foreach ($ranges as $mode => $default) {
      $ranges[$mode] = $this->normalizeFeet(
        $speaking[$mode] ?? $default
      );
    }
    $vision = $this->normalizeSense(
      $source['vision'] ?? [],
      'precise'
    );
    $hearing = $this->normalizeSense(
      $source['hearing'] ?? [],
      'imprecise',
      25
    );
    $hearing['speaking_ranges_ft'] = $ranges;
    $touch = $this->normalizeSense(
      $source['touch'] ?? [],
      'precise',
      self::HEX_FEET
    );
    $magic = $this->normalizeSense(
      $source['magic']
        ?? $source['special_senses']['magic']
        ?? [],
      'presence',
      0
    );
    $scent_source = $source['scent'] ?? (
      isset($actor['scent_ft'])
        ? [
          'precision' => 'vague',
          'range_ft' => $actor['scent_ft'],
          'special' => TRUE,
        ]
        : [
          'precision' => 'vague',
          'range_ft' => 5,
          'special' => FALSE,
        ]
    );
    $scent = $this->normalizeSense($scent_source, 'vague');
    $scent['special'] = !empty($scent_source['special']);
    $special = is_array($source['special_senses'] ?? NULL)
      ? $source['special_senses']
      : [];
    if (isset($actor['tremorsense_ft']) && !isset($special['tremorsense'])) {
      $special['tremorsense'] = [
        'precision' => 'imprecise',
        'range_ft' => $actor['tremorsense_ft'],
        'requires_same_surface' => TRUE,
      ];
    }
    $emissions = is_array($source['emissions'] ?? NULL)
      ? $source['emissions']
      : [];
    $emissions['movement_sound_radius_ft'] = $this->normalizeFeet(
      $emissions['movement_sound_radius_ft']
      ?? $this->movementSoundRadius($actor)
    );
    $emissions['body_scent_radius_ft'] = $this->normalizeFeet(
      $emissions['body_scent_radius_ft'] ?? 5
    );
    $emissions['touch_radius_ft'] = $this->normalizeFeet(
      $emissions['touch_radius_ft'] ?? 5
    );

    return [
      'schema_version' => 'sensory-perception-v1',
      'speaking_ranges_ft' => $ranges,
      'vision' => $vision,
      'hearing' => $hearing,
      'touch' => $touch,
      'magic' => $magic,
      'scent' => $scent,
      'special_senses' => $special,
      'emissions' => $emissions,
      'interaction_zones' => self::INTERPERSONAL_ZONES,
    ];
  }

  public function actorProfile(string $actor_ref, array $actor): array {
    $profile = $this->normalizeActorProfile($actor);
    $profile['active_augmentations'] = [];
    if ($this->effects !== NULL && $actor_ref !== '') {
      foreach ($this->effects->activeTargetPayloads(
        $actor_ref,
        'sensory_reach'
      ) as $payload) {
        $profile['active_augmentations'][] = [
          'definition_id' => (string) (
            $payload['definition_id'] ?? ''
          ),
          'sense' => (string) ($payload['sense'] ?? ''),
          'max_ft' => $this->normalizeFeet(
            $payload['max_ft'] ?? 0
          ),
          'requires_explicit_use' => !empty(
            $payload['requires_explicit_use']
          ),
        ];
      }
    }
    return $profile;
  }

  /**
   * Resolve effective speech for one utterance/action.
   */
  public function resolveSpeaking(
    string $actor_ref,
    array $actor,
    array $parameters = []
  ): array {
    $profile = $this->normalizeActorProfile($actor);
    $mode = strtolower(trim((string) (
      $parameters['speech_volume'] ?? 'relaxed'
    )));
    if (!array_key_exists($mode, $profile['speaking_ranges_ft'])) {
      throw new \InvalidArgumentException(
        "Unsupported speaking volume '{$mode}'."
      );
    }
    $uses_bullhorn = !empty($parameters['uses_bullhorn'])
      || preg_match(
        '/\b(?:using|use|with|activate|activated)\s+(?:the\s+)?bullhorn\b/i',
        (string) ($parameters['utterance'] ?? '')
      ) === 1;
    $augmentation = $this->activeSensoryAugmentation(
      $actor_ref,
      'hearing'
    );
    $base_range = (int) $profile['speaking_ranges_ft'][$mode];
    $active_range = $uses_bullhorn && $augmentation !== NULL
      ? $this->normalizeFeet($augmentation['max_ft'] ?? 0)
      : 0;
    $restriction = $actor_ref !== '' && $this->effects !== NULL
      ? $this->effects->resolveSpeechRestriction($actor_ref)
      : [
        'active' => FALSE,
        'range_without_check_ft' => PHP_INT_MAX,
        'perception_dc' => 0,
      ];
    return [
      'volume' => $mode,
      'base_range_ft' => $base_range,
      'augmented_range_ft' => $active_range,
      'effective_range_ft' => max($base_range, $active_range),
      'augmentation_active' => $augmentation !== NULL,
      'augmentation_declared' => $uses_bullhorn,
      'augmentation_used' => $active_range > 0,
      'barrier_policy' => (string) (
        $augmentation['barrier_policy'] ?? 'normal'
      ),
      'source_definition' => (string) (
        $augmentation['definition_id'] ?? ''
      ),
      'restriction_active' => !empty($restriction['active']),
      'range_without_check_ft' => (int) (
        $restriction['range_without_check_ft'] ?? PHP_INT_MAX
      ),
      'perception_dc_beyond_range' => (int) (
        $restriction['perception_dc'] ?? 0
      ),
    ];
  }

  /**
   * Resolve one sense-aware check between observer and target.
   */
  public function resolveCheckContext(
    array $observer,
    array $target,
    array $context
  ): array {
    $distance = $this->distanceFeet(
      $observer,
      $target,
      $context
    );
    $sense = strtolower(trim((string) (
      $context['sense'] ?? ''
    )));
    if ($sense === 'sight') {
      $sense = 'vision';
    }
    if ($sense === '') {
      throw new \InvalidArgumentException(
        'Sense-aware check requires a sense.'
      );
    }
    $profile = $this->normalizeActorProfile($observer);
    $barrier = !empty($context['barrier_between'])
      || !empty($target['barrier_between']);
    $available = TRUE;
    $precision = '';
    $effective_range = NULL;
    $sense_blocked = FALSE;

    if ($sense === 'vision') {
      $precision = (string) $profile['vision']['precision'];
      $available = !$barrier && $this->visionAvailable(
        $observer,
        $target,
        $context
      );
      $effective_range = $this->nullableFeet(
        $profile['vision']['range_ft'] ?? NULL
      );
      if (strtolower((string) ($context['light_level'] ?? 'bright')) === 'dim'
        && empty($observer['low_light_vision'])
        && empty($observer['darkvision'])
        && empty($observer['greater_darkvision'])
        && $available) {
        $precision = 'imprecise';
      }
    }
    elseif ($sense === 'hearing') {
      $precision = (string) $profile['hearing']['precision'];
      $speaker_ref = trim((string) (
        $context['speaker_ref'] ?? ''
      ));
      if (strtolower((string) (
        $context['sound_volume'] ?? 'speech'
      )) === 'movement') {
        $target_profile = $this->normalizeActorProfile($target);
        $effective_range = (int) ($profile['hearing']['range_ft'] ?? 0)
          + (int) $target_profile['emissions']
            ['movement_sound_radius_ft'];
      }
      else {
        $speech = $this->resolveSpeaking(
          $speaker_ref,
          $target,
          [
            'speech_volume' => $context['speech_volume'] ?? 'relaxed',
            'uses_bullhorn' => !empty($context['uses_bullhorn']),
            'utterance' => (string) ($context['utterance'] ?? ''),
          ]
        );
        $effective_range = (int) $speech['effective_range_ft'];
        if (!empty($speech['restriction_active'])
          && $distance > (int) $speech['range_without_check_ft']) {
          $required_dc = (int) (
            $speech['perception_dc_beyond_range'] ?? 0
          );
          $perception_total = (int) (
            $context['perception_total'] ?? 0
          );
          if ($required_dc > 0 && $perception_total >= $required_dc) {
            $effective_range = max(
              (int) ($effective_range ?? 0),
              $distance
            );
          }
          else {
            $available = FALSE;
            $sense_blocked = TRUE;
          }
        }
      }
      $available = !$barrier
        && empty($observer['deafened'])
        && empty($target['silenced']);
    }
    elseif ($sense === 'scent') {
      if (!empty($context['actor_detection'])
        && empty($profile['scent']['special'])) {
        return [
          'sense' => $sense,
          'available' => FALSE,
          'distance_ft' => $distance,
          'interaction_zone' => $this->interactionZone($distance),
          'denial_reason' => 'sense_unavailable',
        ];
      }

      $precision = (string) $profile['scent']['precision'];
      $observer_range = $this->windAdjustedScentRange(
        (int) ($profile['scent']['range_ft'] ?? 0),
        (string) ($context['wind_direction'] ?? 'neutral')
      );
      $target_profile = $this->normalizeActorProfile($target);
      $effective_range = $observer_range
        + (int) $target_profile['emissions']
          ['body_scent_radius_ft'];
      $scent_suppressed = $this->emissionSuppressed($target, 'scent');
      if ($scent_suppressed) {
        $effective_range = 0;
        $sense_blocked = TRUE;
      }
      $available = !$scent_suppressed;
    }
    elseif ($sense === 'touch') {
      $precision = (string) $profile['touch']['precision'];
      $effective_range = (int) $profile['touch']['range_ft'];
      $available = !$barrier;
    }
    elseif ($sense === 'magic') {
      $precision = (string) $profile['magic']['precision'];
      $base_range = (int) ($profile['magic']['range_ft'] ?? 0);
      $temporary_range = max(
        0,
        (int) ($context['temporary_sense_range_ft'] ?? 0)
      );
      $effective_range = $this->normalizeFeet(
        max($base_range, $temporary_range)
      );
      $available = $this->isMagicalTarget($target);
    }
    else {
      $special = (array) (
        $profile['special_senses'][$sense] ?? []
      );
      if ($special === []) {
        return [
          'sense' => $sense,
          'available' => FALSE,
          'distance_ft' => $distance,
          'interaction_zone' => $this->interactionZone($distance),
          'denial_reason' => 'sense_unavailable',
        ];
      }
      $precision = (string) ($special['precision'] ?? 'vague');
      $effective_range = $this->nullableFeet(
        $special['range_ft'] ?? NULL
      );
      $available = empty($special['requires_same_surface'])
        || !empty($context['same_surface']);
    }

    $in_range = $effective_range === NULL
      || $distance <= $effective_range;
    if (!$in_range) {
      $available = FALSE;
    }
    return [
      'sense' => $sense,
      'available' => $available,
      'precision' => $precision,
      'distance_ft' => $distance,
      'effective_range_ft' => $effective_range,
      'interaction_zone' => $this->interactionZone($distance),
      'barrier_between' => $barrier,
      'denial_reason' => !$available
        ? ($sense_blocked ? 'sense_blocked' : (
          !$in_range ? 'out_of_range' : 'sense_blocked'
        ))
        : NULL,
    ];
  }

  private function emissionSuppressed(array $actor, string $sense): bool {
    if ($this->effects === NULL) {
      return FALSE;
    }
    $actor_ref = trim((string) (
      $actor['entity_instance_id']
      ?? $actor['instance_id']
      ?? $actor['entity_id']
      ?? $actor['id']
      ?? ''
    ));
    if ($actor_ref === '') {
      return FALSE;
    }
    $sense = strtolower($sense);
    foreach ($this->effects->activeTargetPayloads(
      $actor_ref,
      'sensory_emission_suppression'
    ) as $payload) {
      $senses = array_map(
        'strtolower',
        array_map('strval', (array) ($payload['senses'] ?? []))
      );
      if (in_array($sense, $senses, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Resolve the best combat detection cap from canonical senses.
   */
  public function resolveDetectionState(
    array $observer,
    array $target,
    array $context
  ): string {
    $visual = $this->resolveCheckContext(
      $observer,
      $target,
      $context + ['sense' => 'vision']
    );
    $state = !empty($visual['available']) ? 'observed' : 'undetected';

    $hearing = $this->resolveCheckContext(
      $observer,
      $target,
      $context + [
        'sense' => 'hearing',
        'sound_volume' => 'movement',
        'speaker_ref' => (string) ($context['target_ref'] ?? ''),
      ]
    );
    if ($state === 'undetected'
      && !empty($hearing['available'])) {
      $state = $hearing['precision'] === 'precise'
        ? 'observed'
        : 'hidden';
    }

    foreach (['scent', 'tremorsense'] as $sense) {
      $special = $this->resolveCheckContext(
        $observer,
        $target,
        $context + [
          'sense' => $sense,
          'actor_detection' => TRUE,
        ]
      );
      if (empty($special['available'])) {
        continue;
      }
      $cap = match ((string) ($special['precision'] ?? 'vague')) {
        'precise' => 'observed',
        'imprecise' => 'hidden',
        default => 'undetected',
      };
      $state_order = [
        'observed' => 0,
        'hidden' => 1,
        'undetected' => 2,
        'unnoticed' => 3,
      ];
      if (($state_order[$cap] ?? 3) < ($state_order[$state] ?? 3)) {
        $state = $cap;
      }
    }
    return $state;
  }

  /**
   * Apply one shared actor-specific perception check transition.
   *
   * Hidden subjects move toward observed; illusory subjects move from
   * believed to disbelieved. Failure preserves the observer's prior state.
   *
   * @return array{state:string,changed:bool,perception_subject_type:string}
   */
  public function resolvePerceptionTransition(
    string $perception_subject_type,
    string $current_state,
    string $degree,
    string $precision = 'precise'
  ): array {
    $perception_subject_type = strtolower(trim($perception_subject_type));
    $current_state = strtolower(trim($current_state));
    $degree = strtolower(trim($degree));
    $transitions = self::PERCEPTION_TRANSITIONS[
      $perception_subject_type
    ] ?? NULL;
    if (!is_array($transitions)) {
      throw new \InvalidArgumentException(
        "Unknown perception subject type '{$perception_subject_type}'."
      );
    }
    $next_state = (string) (
      $transitions[$current_state][$degree] ?? $current_state
    );
    if ($perception_subject_type === 'hidden_target'
      && strtolower(trim($precision)) === 'imprecise'
      && $next_state === 'observed') {
      $next_state = 'hidden';
    }
    return [
      'state' => $next_state,
      'changed' => $next_state !== $current_state,
      'perception_subject_type' => $perception_subject_type,
    ];
  }

  public function ambientSenseContext(
    array $actor,
    string $tier,
    array $context = []
  ): array {
    $sense = match (strtolower(trim($tier))) {
      'smell' => 'scent',
      'sound', 'hearing' => 'hearing',
      'touch', 'touch_texture', 'air_current', 'temperature' => 'touch',
      'taste' => 'scent',
      default => 'vision',
    };
    $position = $this->entityHex($actor);
    if ($position === NULL) {
      throw new \RuntimeException('Speech sensory context requires an H3 or placement hex.');
    }
    return $this->resolveCheckContext(
      $actor,
      $actor,
      array_replace(
        $context,
        [
          'sense' => $sense,
          'distance_ft' => 0,
          'sound_volume' => 'relaxed',
        ]
      )
    );
  }

  /**
   * Project canonical ranges and positioned actors for Search/GM consumers.
   */
  public function projectRoom(
    string $actor_ref,
    array $actor,
    array $dungeon_data,
    array $parameters = []
  ): array {
    $speaking = $this->resolveSpeaking(
      $actor_ref,
      $actor,
      $parameters
    );
    $targets = [];
    foreach ((array) ($dungeon_data['entities'] ?? []) as $entity) {
      if (!is_array($entity)
        || $this->entityRef($entity) === $actor_ref) {
        continue;
      }
      if ($this->entityHex($actor) === NULL
        || $this->entityHex($entity) === NULL) {
        continue;
      }
      $distance = $this->distanceFeet(
        $actor,
        $entity,
        []
      );
      $movement_sound = $this->resolveCheckContext(
        $actor,
        $entity,
        [
          'sense' => 'hearing',
          'sound_volume' => 'movement',
        ]
      );
      $targets[] = [
        'entity_ref' => $this->entityRef($entity),
        'name' => (string) (
          $entity['name']
          ?? $entity['display_name']
          ?? $entity['entity_instance_id']
          ?? ''
        ),
        'distance_ft' => $distance,
        'interaction_zone' => $this->interactionZone($distance),
        'audible' => empty($entity['barrier_between'])
          && $distance <= (int) $speaking['effective_range_ft'],
        'movement_sound_alert' => !empty(
          $movement_sound['available']
        ),
        'movement_sound_reach_ft' => (int) (
          $movement_sound['effective_range_ft'] ?? 0
        ),
      ];
    }
    return [
      'schema_version' => 'sensory-perception-v1',
      'actor_profile' => $this->normalizeActorProfile($actor),
      'speaking' => $speaking,
      'targets' => $targets,
      'illusions' => $this->activeIllusions($dungeon_data),
    ];
  }

  public function promptContext(
    string $actor_ref,
    array $actor,
    array $dungeon_data,
    array $parameters = []
  ): string {
    $projection = $this->projectRoom(
      $actor_ref,
      $actor,
      $dungeon_data,
      $parameters
    );
    $speaking = $projection['speaking'];
    $lines = [
      'SENSORY INTERACTION CONTRACT:',
      '- Zones use 5-ft hexes: same hex intimate; 1 hex personal; 2 hexes social; 3–5 hexes public; 6+ hexes beyond public.',
      '- Normal speech: whisper 5 ft, relaxed 10 ft, projected 25 ft. Touch is 5 ft.',
      sprintf(
        '- Current speech is %s with %d-ft effective reach. Amplification declared: %s.',
        (string) $speaking['volume'],
        (int) $speaking['effective_range_ft'],
        !empty($speaking['augmentation_used']) ? 'yes' : 'no'
      ),
      '- Ordinary walls, doors, silence, deafness, and concealment still apply.',
    ];
    foreach ((array) $projection['targets'] as $target) {
      $lines[] = sprintf(
        '- %s is %d ft away in the %s zone; speech audible now: %s; movement audible/alerting: %s.',
        (string) $target['name'],
        (int) $target['distance_ft'],
        (string) $target['interaction_zone'],
        !empty($target['audible']) ? 'yes' : 'no',
        !empty($target['movement_sound_alert']) ? 'yes' : 'no'
      );
    }
    foreach ((array) $projection['illusions'] as $illusion) {
      $lines[] = sprintf(
        '- Active %s sensory illusion at %s: %s; emission radius %d ft; disbelief DC %s.',
        (string) $illusion['sense'],
        (string) $illusion['hex_id'],
        (string) $illusion['description'],
        (int) $illusion['emission_radius_ft'],
        is_numeric($illusion['disbelief_dc'] ?? NULL)
          ? (string) $illusion['disbelief_dc']
          : 'not supplied'
      );
    }
    return implode("\n", $lines);
  }

  /**
   * Capture the immutable audience and visible entity set for one chat utterance.
   *
   * @param array<int, array<string, mixed>> $entities
   *   Runtime entities that may hear or be seen by the speaker.
   */
  public function captureRoomChatScope(
    string $speaker_ref,
    array $speaker,
    array $room,
    array $entities,
    array $parameters = []
  ): array {
    $speaker_ref = trim($speaker_ref);
    if ($speaker_ref === '' || $this->entityHex($speaker) === NULL) {
      throw new \InvalidArgumentException('Room chat scope requires a positioned speaker.');
    }
    $speaker = $this->normalizeRuntimeEntity($speaker);
    $volume = strtolower(trim((string) (
      $parameters['speech_volume'] ?? 'relaxed'
    )));
    $delivery = strtolower(trim((string) (
      $parameters['delivery'] ?? 'physical'
    )));
    $requires_direct_sensory = !empty(
      $parameters['requires_direct_sensory']
    );
    $utterance = (string) ($parameters['utterance'] ?? '');
    $speech = $this->resolveSpeaking($speaker_ref, $speaker, [
      'speech_volume' => $volume,
      'utterance' => $utterance,
      'uses_bullhorn' => !empty($parameters['uses_bullhorn']),
      'perception_total' => (int) (
        $parameters['perception_totals'][$speaker_ref] ?? 0
      ),
    ]);
    $audience_refs = [];
    $audience_character_ids = [];
    $visible_entity_ids = [];
    $visible_actor_ids = [];
    $addAudience = function (string $ref, array $entity) use (
      &$audience_refs,
      &$audience_character_ids
    ): void {
      if ($ref !== '') {
        $audience_refs[$ref] = TRUE;
      }
      $character_id = $this->entityCharacterId($entity);
      if ($character_id !== NULL) {
        $audience_character_ids[(string) $character_id] = TRUE;
      }
    };
    $addVisible = function (string $ref, array $entity) use (
      &$visible_entity_ids,
      &$visible_actor_ids
    ): void {
      if ($ref !== '') {
        $visible_entity_ids[$ref] = TRUE;
        if ($this->isRuntimeActor($entity)) {
          $visible_actor_ids[$ref] = TRUE;
        }
      }
    };

    $addAudience($speaker_ref, $speaker);
    $addVisible($speaker_ref, $speaker);
    $location_scope_id = trim((string) (
      $room['location_scope_id']
      ?? $room['district_id']
      ?? $room['room_id']
      ?? $room['id']
      ?? ''
    ));
    $direct_refs = array_fill_keys(
      array_values(array_filter(array_map('strval', (array) (
        $parameters['direct_actor_refs'] ?? []
      )))),
      TRUE
    );
    $visual_radius = 1000000;
    $visual_scope = $this->perceptionScope(
      $speaker,
      $room,
      $visual_radius
    );
    $visual_hexes = array_fill_keys($visual_scope['hex_keys'], TRUE);
    $speech_hexes = [];
    if ($delivery === 'physical' || $requires_direct_sensory) {
      $speech_scope = $this->perceptionScope(
        $speaker,
        $room,
        (int) $speech['effective_range_ft']
      );
      $speech_hex_keys = $speech_scope['hearing_hex_keys_unblocked']
        ?? $speech_scope['hex_keys'];
      $speech_hexes = array_fill_keys($speech_hex_keys, TRUE);
    }

    foreach ($entities as $entity) {
      if (!is_array($entity)) {
        continue;
      }
      $entity = $this->normalizeRuntimeEntity($entity);
      $ref = $this->entityRef($entity);
      if ($ref === '') {
        throw new \UnexpectedValueException('Room chat entity has no runtime identity.');
      }
      $speaker_h3 = (string) (
        $speaker['placement']['h3_index_res14'] ?? $speaker['position_h3'] ?? ''
      );
      $entity_h3 = (string) (
        $entity['placement']['h3_index_res14'] ?? $entity['position_h3'] ?? ''
      );
      $speaker_world = trim((string) (
        $speaker['placement']['world_id'] ?? $speaker['position_world_id'] ?? ''
      ));
      $speaker_level = (int) (
        $speaker['placement']['level_id'] ?? $speaker['position_level_id'] ?? 0
      );
      $entity_world = trim((string) (
        $entity['placement']['world_id'] ?? $entity['position_world_id'] ?? ''
      ));
      $entity_level_raw = $entity['placement']['level_id']
        ?? $entity['position_level_id']
        ?? NULL;
      $same_level = ($entity_world === '' || $entity_world === $speaker_world)
        && ($entity_level_raw === NULL || (int) $entity_level_raw === $speaker_level);
      $native_distance_ft = $same_level && $speaker_h3 !== '' && $entity_h3 !== ''
        ? H3SpatialHelper::h3GridDistance($speaker_h3, $entity_h3) * self::HEX_FEET
        : NULL;
      $hex = $this->entityHex($entity);
      if ($hex === NULL) {
        if ($this->isRuntimeActor($entity)) {
          throw new \UnexpectedValueException(sprintf(
            'Room chat actor %s has no runtime position.',
            $ref
          ));
        }
        continue;
      }
      $hex_key = $hex['q'] . ':' . $hex['r'];

      $hidden = !empty($entity['hidden'])
        || !empty($entity['state']['hidden'])
        || !empty($entity['state']['metadata']['hidden']);
      $detected = !empty($entity['detected'])
        || !empty($entity['state']['detected'])
        || !empty($entity['state']['metadata']['detected']);
      if ($same_level
        && isset($visual_hexes[$hex_key])
        && (!$hidden || $detected)) {
        $vision = $this->resolveCheckContext(
          $speaker,
          $entity,
          [
            'sense' => 'vision',
            'light_level' => $parameters['light_level'] ?? 'bright',
            'distance_ft' => $native_distance_ft,
          ]
        );
        if (!empty($vision['available'])) {
          $addVisible($ref, $entity);
        }
      }

      if (!$this->isRuntimeActor($entity)) {
        continue;
      }
      $audible = FALSE;
      if ($delivery === 'physical') {
        if ($same_level
          && (isset($speech_hexes[$hex_key])
            || ($native_distance_ft !== NULL
              && $native_distance_ft <= (int) $speech['effective_range_ft']))) {
          $hearing = $this->resolveCheckContext(
            $entity,
            $speaker,
            [
              'sense' => 'hearing',
              'speaker_ref' => $speaker_ref,
              'speech_volume' => $volume,
              'utterance' => $utterance,
              'perception_total' => (int) (
                $parameters['perception_totals'][$ref] ?? 0
              ),
              'uses_bullhorn' => !empty($parameters['uses_bullhorn']),
              'distance_ft' => $native_distance_ft,
            ]
          );
          $audible = !empty($hearing['available']);
        }
      }
      elseif ($delivery === 'direct') {
        $explicit_target = isset($direct_refs[$ref])
          || in_array(
            (string) ($this->entityCharacterId($entity) ?? ''),
            array_map('strval', (array) (
              $parameters['direct_character_ids'] ?? []
            )),
            TRUE
          );
        if ($explicit_target && $requires_direct_sensory) {
          $hearing = NULL;
          if ($same_level && isset($speech_hexes[$hex_key])) {
            $hearing = $this->resolveCheckContext(
              $entity,
              $speaker,
              [
                'sense' => 'hearing',
                'speaker_ref' => $speaker_ref,
                'speech_volume' => $volume,
                'utterance' => $utterance,
              ]
            );
          }
          $audible = is_array($hearing)
            && !empty($hearing['available']);
        }
        else {
          $audible = $explicit_target;
        }
      }
      elseif ($delivery === 'broadcast') {
        $audible = $same_level;
      }
      else {
        throw new \InvalidArgumentException(sprintf(
          'Unsupported room chat delivery mode %s.',
          $delivery
        ));
      }
      if ($audible) {
        $addAudience($ref, $entity);
      }
    }

    if ($direct_refs !== [] && $delivery === 'direct') {
      foreach (array_keys($direct_refs) as $required_ref) {
        if (!isset($audience_refs[$required_ref])) {
          throw new \OutOfBoundsException(sprintf(
            'Room chat target %s is not present in the active room.',
            $required_ref
          ));
        }
      }
    }

    $origin_hex = $this->entityHex($speaker);
    $speaker_world = trim((string) (
      $speaker['placement']['world_id']
      ?? $speaker['position_world_id']
      ?? $speaker['world_id']
      ?? ''
    ));
    $speaker_level_raw = $speaker['placement']['level_id']
      ?? $speaker['position_level_id']
      ?? $speaker['level_id']
      ?? NULL;
    $speaker_level = is_numeric($speaker_level_raw)
      ? (int) $speaker_level_raw
      : NULL;
    $speaker_district = trim((string) (
      $speaker['placement']['district_id']
      ?? $speaker['placement']['room_id']
      ?? $speaker['district_id']
      ?? ''
    ));
    if ($speaker_district === '') {
      $speaker_district = $location_scope_id;
    }
    return [
      'schema_version' => 'room-chat-sensory-scope-v1',
      'delivery' => $delivery,
      'speaker_ref' => $speaker_ref,
      'speaker_character_id' => $this->entityCharacterId($speaker),
      'speech_volume' => (string) $speech['volume'],
      'speech_range_ft' => (int) $speech['effective_range_ft'],
      'origin_hex' => $origin_hex,
      'origin_world_id' => $speaker_world,
      'origin_level_id' => $speaker_level,
      'origin_district_id' => $speaker_district,
      'origin_q' => is_array($origin_hex) && isset($origin_hex['q'])
        ? (int) $origin_hex['q']
        : NULL,
      'origin_r' => is_array($origin_hex) && isset($origin_hex['r'])
        ? (int) $origin_hex['r']
        : NULL,
      'location_scope_id' => $location_scope_id,
      'audience_actor_ids' => array_keys($audience_refs),
      'audience_character_ids' => array_values(array_map(
        'intval',
        array_keys($audience_character_ids)
      )),
      'visible_actor_ids' => array_keys($visible_actor_ids),
      'visible_entity_ids' => array_keys($visible_entity_ids),
    ];
  }

  /**
   * Require a stored chat scope to admit one actor.
   */
  public function canReadRoomChat(
    array $message,
    string $actor_ref = '',
    ?int $character_id = NULL
  ): bool {
    $scope = $message['sensory_scope'] ?? NULL;
    if (!is_array($scope)
      || ($scope['schema_version'] ?? '') !== 'room-chat-sensory-scope-v1') {
      throw new \UnexpectedValueException(
        'room_chat_sensory_scope_missing'
      );
    }
    if (($scope['delivery'] ?? '') === 'broadcast') {
      return TRUE;
    }
    $actor_ref = trim($actor_ref);
    if ($actor_ref !== ''
      && in_array(
        $actor_ref,
        (array) ($scope['audience_actor_ids'] ?? []),
        TRUE
      )) {
      return TRUE;
    }
    return $character_id !== NULL
      && in_array(
        $character_id,
        array_map(
          'intval',
          (array) ($scope['audience_character_ids'] ?? [])
        ),
        TRUE
      );
  }

  /**
   * Resolve active sensory illusions available to one observer's Search.
   */
  public function resolveIllusionDisbelief(
    array $actor,
    array $dungeon_data,
    int $perception_total
  ): array {
    $actor_hex = $this->entityHex($actor);
    if ($actor_hex === NULL) {
      return [];
    }
    $profile = $this->normalizeActorProfile($actor);
    $hearing_range = (int) (
      $profile['hearing']['speaking_ranges_ft']['projected']
      ?? 25
    );
    $resolved = [];
    foreach ($this->activeIllusions($dungeon_data) as $illusion) {
      $hex = $this->parseHexId((string) ($illusion['hex_id'] ?? ''));
      if ($hex === NULL) {
        continue;
      }
      $distance = $this->hexSteps($actor_hex, $hex)
        * self::HEX_FEET;
      $effective_range = strtolower((string) (
        $illusion['sense'] ?? ''
      )) === 'sight'
        ? max(25, (int) ($profile['vision']['range_ft'] ?? 60))
        : $hearing_range
          + (int) ($illusion['emission_radius_ft'] ?? 0);
      if ($distance > $effective_range) {
        continue;
      }
      $dc = (int) ($illusion['disbelief_dc'] ?? 0);
      $actor_ref = trim((string) (
        $actor['entity_instance_id']
        ?? $actor['instance_id']
        ?? $actor['entity_id']
        ?? ''
      ));
      $effect_id = trim((string) (
        $illusion['effect_instance_id'] ?? ''
      ));
      $previously_disbelieved = $actor_ref !== ''
        && $effect_id !== ''
        && isset(
          $dungeon_data['game_state']['disbelieved_illusions']
            [$actor_ref][$effect_id]
        );
      $check_succeeded = $dc > 0 && $perception_total >= $dc;
      $degree = $check_succeeded ? 'success' : 'failure';
      $transition = $this->resolvePerceptionTransition(
        'illusory_subject',
        $previously_disbelieved ? 'disbelieved' : 'believed',
        $degree,
        (string) ($illusion['sense_precision'] ?? 'precise')
      );
      $resolved[] = $illusion + [
        'distance_ft' => $distance,
        'effective_range_ft' => $effective_range,
        'perception_subject_type' => 'illusory_subject',
        'illusion_state_before' => $previously_disbelieved
          ? 'disbelieved'
          : 'believed',
        'illusion_state' => $transition['state'],
        'disbelieved' => $transition['state'] === 'disbelieved',
        'state_changed' => $transition['changed'],
      ];
    }
    return $resolved;
  }

  private function activeIllusions(array $dungeon_data): array {
    if ($this->lifecycle === NULL) {
      return [];
    }
    $illusions = [];
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      foreach ((array) (
        $room['hexes']
        ?? $room['_layout_data']['hexes']
        ?? []
      ) as $hex) {
        if (!is_numeric($hex['q'] ?? NULL)
          || !is_numeric($hex['r'] ?? NULL)) {
          continue;
        }
        $hex_id = (int) $hex['q'] . ':' . (int) $hex['r'];
        foreach ($this->lifecycle->activeTargetEffects(
          'hex',
          $hex_id
        ) as $effect) {
          $payload = is_array($effect['value_payload'] ?? NULL)
            ? $effect['value_payload']
            : [];
          if (!in_array(
            strtolower((string) ($payload['kind'] ?? '')),
            ['sensory_illusion', 'terrain_illusion'],
            TRUE
          )) {
            continue;
          }
          $illusions[] = [
            'effect_instance_id' => (string) (
              $effect['effect_instance_id'] ?? $effect['id'] ?? ''
            ),
            'definition_id' => (string) (
              $effect['definition_id'] ?? ''
            ),
            'hex_id' => $hex_id,
            'sense' => (string) ($payload['sense'] ?? 'sight'),
            'description' => (string) (
              $payload['visual_description']
              ?? $payload['sound_description']
              ?? 'an indistinct illusion'
            ),
            'emission_radius_ft' => $this->normalizeFeet(
              $payload['sound_radius_ft'] ?? 0
            ),
            'disbelief_dc' => is_numeric(
              $payload['disbelief_dc'] ?? NULL
            ) ? (int) $payload['disbelief_dc'] : NULL,
          ];
        }
      }
    }
    return $illusions;
  }

  private function activeSensoryAugmentation(
    string $actor_ref,
    string $sense
  ): ?array {
    if ($this->effects === NULL || $actor_ref === '') {
      return NULL;
    }
    foreach ($this->effects->activeTargetPayloads(
      $actor_ref,
      'sensory_reach'
    ) as $payload) {
      if (strtolower((string) ($payload['sense'] ?? '')) === $sense) {
        return $payload;
      }
    }
    return NULL;
  }

  private function normalizeSense(
    mixed $sense,
    string $default_precision,
    ?int $range_ft = NULL
  ): array {
    $sense = is_array($sense) ? $sense : [];
    $normalized = [
      'precision' => strtolower(trim((string) (
        $sense['precision'] ?? $default_precision
      ))),
    ];
    $configured_range = $sense['range_ft'] ?? $range_ft;
    if ($configured_range !== NULL) {
      $normalized['range_ft'] = $this->normalizeFeet($configured_range);
    }
    if (!empty($sense['blocked_by_deafness'])) {
      $normalized['blocked_by_deafness'] = TRUE;
    }
    if (!empty($sense['blocked_by_barriers'])) {
      $normalized['blocked_by_barriers'] = TRUE;
    }
    return $normalized;
  }

  private function visionAvailable(
    array $observer,
    array $target,
    array $context
  ): bool {
    if (!empty($target['invisible'])) {
      return !empty($observer['see_invisible']);
    }

    $light = strtolower(trim((string) (
      $context['light_level'] ?? 'bright'
    )));
    if ($light !== 'dark') {
      return TRUE;
    }
    $observer_ref = trim((string) (
      $observer['entity_instance_id']
      ?? $observer['instance_id']
      ?? $observer['entity_id']
      ?? $observer['id']
      ?? ''
    ));
    if ($observer_ref !== ''
      && $this->effects !== NULL
      && $this->effects->adaptsToEnvironment(
        $observer_ref,
        'darkvision'
      )) {
      return TRUE;
    }
    return !empty($observer['darkvision'])
      || !empty($observer['greater_darkvision'])
      || !empty($observer['special']['greater_darkvision']);
  }

  private function isMagicalTarget(array $target): bool {
    if (!empty($target['is_magical'])
      || !empty($target['magical'])) {
      return TRUE;
    }
    $traits = array_map(
      'strtolower',
      array_map('strval', (array) (
        $target['traits'] ?? $target['state']['traits'] ?? []
      ))
    );
    return in_array('magical', $traits, TRUE)
      || in_array('magic', $traits, TRUE);
  }

  /**
   * Hexes an actor can sense within a radius, stopped by sight barriers.
   *
   * Flood-fills outward from the actor's hex over room hexes. Fixed obstacles
   * that block movement (walls, counters) and closed hex objects (doors) are
   * sensed but not seen past. Returns the sensed hex keys and the authored
   * location ids (district surface groups) they belong to.
   *
   * @return array{origin: array{q: int, r: int}, hex_keys: array<int, string>, location_ids: array<int, string>}
   */
  public function perceptionScope(array $actor, array $room, int $radius_ft): array {
    $origin = $this->entityHex($actor);
    if ($origin === NULL) {
      throw new \InvalidArgumentException(sprintf('Perception scope requires a positioned actor (%s).', $this->entityRef($actor)));
    }
    if ($radius_ft < 0) {
      throw new \InvalidArgumentException('Perception scope radius must be non-negative.');
    }
    $room_hexes = [];
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      $key = ((int) $hex['q']) . ':' . ((int) $hex['r']);
      $room_hexes[$key] = TRUE;
    }
    $origin_key = $origin['q'] . ':' . $origin['r'];
    if (!isset($room_hexes[$origin_key])) {
      $origin_h3 = trim((string) ($actor['h3_index'] ?? $actor['position_h3'] ?? ''));
      if ($origin_h3 === '' && is_array($actor['position'] ?? NULL)) {
        $origin_h3 = trim((string) ($actor['position']['h3_index'] ?? $actor['position']['h3'] ?? ''));
      }
      if ($origin_h3 !== '') {
        foreach ((array) ($room['hexes'] ?? []) as $hex) {
          if (strtolower((string) ($hex['h3_index'] ?? $hex['h3_index_res14'] ?? '')) !== strtolower($origin_h3)) {
            continue;
          }
          $origin = ['q' => (int) $hex['q'], 'r' => (int) $hex['r']];
          $origin_key = $origin['q'] . ':' . $origin['r'];
          break;
        }
      }
    }
    $barriers = [];
    foreach ((array) ($room['obstacles'] ?? []) as $obstacle) {
      try {
        $covered = PlacementRules::runtimeObstacleHexes($obstacle);
        if (!PlacementRules::blocksSight($covered['definition'])) {
          continue;
        }
        foreach ($covered['hexes'] as $hex) {
          $barriers[RoomPlacementTransformer::hexKey($hex)] = TRUE;
        }
      }
      catch (\Throwable $e) {
        // Runtime objects with incomplete legacy definitions do not block sight.
      }
    }
    $sight_barriers = $barriers;
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      $key = ((int) $hex['q']) . ':' . ((int) $hex['r']);
      if (in_array(strtolower((string) ($hex['terrain_type'] ?? '')), ['wall', 'void'], TRUE)) {
        $sight_barriers[$key] = TRUE;
      }
      foreach ((array) ($hex['objects'] ?? []) as $object) {
        $placement = (string) ($object['definition_snapshot']['placeable']['placement_constraints']['occupancy'] ?? '');
        $payload = (array) ($object['definition_snapshot']['payload'] ?? []);
        $blocks = (bool) ($payload['blocks_sight'] ?? $payload['movement']['blocks_sight'] ?? FALSE);
        if ($blocks || ($placement === 'solid' && ($payload['category'] ?? '') === 'wall')) {
          $sight_barriers[$key] = TRUE;
        }
      }
    }
    $max_steps = intdiv($radius_ft, self::HEX_FEET);
    $directions = [[1, 0], [1, -1], [0, -1], [-1, 0], [-1, 1], [0, 1]];
    $flood = function (array $blocked, bool $limit_to_room) use ($origin, $origin_key, $max_steps, $directions, $room_hexes): array {
      $seen = [$origin_key => 0];
      $frontier = [$origin];
      while ($frontier !== []) {
        $next_frontier = [];
        foreach ($frontier as $hex) {
          $key = $hex['q'] . ':' . $hex['r'];
          $steps = $seen[$key];
          if ($steps >= $max_steps || ($key !== $origin_key && isset($blocked[$key]))) {
            continue;
          }
          foreach ($directions as [$dq, $dr]) {
            $neighbor = ['q' => $hex['q'] + $dq, 'r' => $hex['r'] + $dr];
            $neighbor_key = $neighbor['q'] . ':' . $neighbor['r'];
            if (isset($seen[$neighbor_key])) {
              continue;
            }
            if ($limit_to_room && $room_hexes !== [] && !isset($room_hexes[$neighbor_key])) {
              continue;
            }
            $seen[$neighbor_key] = $steps + 1;
            $next_frontier[] = $neighbor;
          }
        }
        $frontier = $next_frontier;
      }
      return array_keys($seen);
    };
    $hex_keys = $flood($sight_barriers, $room_hexes !== []);
    $hearing_hex_keys = $flood([], $room_hexes !== []);
    $location_ids = [];
    try {
      $location_ids = DistrictSurfaceLocator::locationIdsForHexKeys($room, array_values(array_intersect($hex_keys, array_keys($room_hexes))));
    }
    catch (\Throwable $e) {
      try {
        $location_ids = DistrictSurfaceLocator::roomLocationIds($room);
      }
      catch (\Throwable $e) {
        $location_ids = [];
      }
    }
    $profile = $this->normalizeActorProfile($actor);
    $area_id = '';
    $actor_ref = $this->entityRef($actor);
    $campaign_id = (int) ($actor['campaign_id'] ?? $actor['metadata']['campaign_id'] ?? 0);
    if ($actor_ref !== '') {
      $area_id = sprintf('apa:%d:%s', $campaign_id, $actor_ref);
    }
    return [
      'schema_version' => 'actor-perception-area-v1',
      'area_id' => $area_id,
      'actor_ref' => $actor_ref,
      'origin' => $origin,
      'hex_keys' => $hex_keys,
      'sight_hex_keys' => $hex_keys,
      'hearing_hex_keys' => $hearing_hex_keys,
      'hearing_hex_keys_unblocked' => $hearing_hex_keys,
      'barriers' => array_keys($sight_barriers),
      'sight_barriers' => array_keys($sight_barriers),
      'sensory_config' => $profile,
      'radius_ft' => $radius_ft,
      'location_ids' => $location_ids,
    ];
  }

  /**
   * Authored location ids of the hex an actor stands on.
   *
   * @return array<int, string>
   */
  public function standingLocationIds(array $actor, array $room): array {
    return $this->perceptionScope($actor, $room, 0)['location_ids'];
  }

  private function windAdjustedScentRange(
    int $range_ft,
    string $wind_direction
  ): int {
    return match (strtolower(trim($wind_direction))) {
      'downwind' => $this->normalizeFeet($range_ft * 2),
      'upwind' => max(0, $this->normalizeFeet($range_ft / 2)),
      default => $range_ft,
    };
  }

  private function distanceFeet(
    array $observer,
    array $target,
    array $context
  ): int {
    if (is_numeric($context['distance_ft'] ?? NULL)) {
      return $this->normalizeFeet($context['distance_ft']);
    }
    $observer_hex = $this->entityHex($observer);
    $target_hex = $this->entityHex($target);
    if ($observer_hex === NULL || $target_hex === NULL) {
      throw new \InvalidArgumentException(
        'Sensory check requires explicit positions or distance_ft.'
      );
    }
    $dq = $target_hex['q'] - $observer_hex['q'];
    $dr = $target_hex['r'] - $observer_hex['r'];
    return max(abs($dq), abs($dr), abs($dq + $dr))
      * self::HEX_FEET;
  }

  private function entityHex(array $entity): ?array {
    $position = is_array($entity['position'] ?? NULL)
      ? $entity['position']
      : (is_array($entity['placement']['hex'] ?? NULL)
        ? $entity['placement']['hex']
        : (is_array($entity['placement'] ?? NULL)
          ? $entity['placement']
          : []));
    $q = $position['q']
      ?? $position['target_q']
      ?? $entity['q']
      ?? NULL;
    $r = $position['r']
      ?? $position['target_r']
      ?? $entity['r']
      ?? NULL;
    return is_numeric($q) && is_numeric($r)
      ? ['q' => (int) $q, 'r' => (int) $r]
      : NULL;
  }

  private function entityRef(array $entity): string {
    foreach ([
      'entity_instance_id',
      'instance_id',
      'entity_id',
      'actor_id',
      'id',
      'content_id',
      'object_id',
    ] as $key) {
      if (is_scalar($entity[$key] ?? NULL)
        && trim((string) $entity[$key]) !== '') {
        return trim((string) $entity[$key]);
      }
    }
    return '';
  }

  private function normalizeRuntimeEntity(array $entity): array {
    $metadata = is_array($entity['state']['metadata'] ?? NULL)
      ? $entity['state']['metadata']
      : (is_array($entity['metadata'] ?? NULL) ? $entity['metadata'] : []);
    $normalized = array_replace($metadata, $entity);
    $state = is_array($entity['state'] ?? NULL) ? $entity['state'] : [];
    $conditions = is_array($state['conditions'] ?? NULL)
      ? $state['conditions']
      : (is_array($state['character_data']['conditions'] ?? NULL)
        ? $state['character_data']['conditions']
        : []);
    foreach ($conditions as $condition) {
      if (!is_array($condition)) {
        continue;
      }
      $name = strtolower(trim((string) (
        $condition['condition_type']
        ?? $condition['name']
        ?? ''
      )));
      if ($name === 'invisible') {
        $normalized['invisible'] = TRUE;
      }
      elseif ($name === 'hidden') {
        $normalized['hidden'] = TRUE;
      }
    }
    return $normalized;
  }

  private function entityCharacterId(array $entity): ?int {
    $value = $entity['character_id']
      ?? $entity['state']['metadata']['character_id']
      ?? $entity['metadata']['character_id']
      ?? NULL;
    return is_numeric($value) ? (int) $value : NULL;
  }

  private function isRuntimeActor(array $entity): bool {
    $type = strtolower(trim((string) (
      $entity['entity_type']
      ?? $entity['type']
      ?? $entity['entity_ref']['content_type']
      ?? ''
    )));
    return in_array($type, [
      'actor',
      'character',
      'pc',
      'player',
      'npc',
      'creature',
    ], TRUE) || $this->entityCharacterId($entity) !== NULL;
  }

  private function interactionZone(int $distance_ft): string {
    return match ($distance_ft) {
      0 => 'intimate',
      5 => 'personal',
      10 => 'social',
      15, 20, 25 => 'public',
      default => 'beyond_public',
    };
  }

  private function hexSteps(array $left, array $right): int {
    $dq = $right['q'] - $left['q'];
    $dr = $right['r'] - $left['r'];
    return max(abs($dq), abs($dr), abs($dq + $dr));
  }

  private function parseHexId(string $hex_id): ?array {
    if (preg_match(
      '/^\s*(-?\d+):(-?\d+)\s*$/',
      $hex_id,
      $matches
    ) !== 1) {
      return NULL;
    }
    return [
      'q' => (int) $matches[1],
      'r' => (int) $matches[2],
    ];
  }

  private function movementSoundRadius(array $actor): int {
    $armor = $actor['armor_category']
      ?? $actor['armor']['category']
      ?? $actor['equipment']['armor']['category']
      ?? $actor['inventory']['worn']['armor']['category']
      ?? $actor['state']['armor_category']
      ?? $actor['state']['equipment']['armor']['category']
      ?? $actor['state']['inventory']['worn']['armor']['category']
      ?? '';
    return match (strtolower(trim((string) $armor))) {
      'light' => 20,
      'medium' => 25,
      'heavy' => 30,
      default => 15,
    };
  }

  private function normalizeFeet(mixed $feet): int {
    if (!is_numeric($feet) || (float) $feet < 0) {
      throw new \InvalidArgumentException(
        'Sensory ranges require a non-negative numeric feet value.'
      );
    }
    return (int) (
      round((float) $feet / self::HEX_FEET)
      * self::HEX_FEET
    );
  }

  private function nullableFeet(mixed $feet): ?int {
    return $feet === NULL || $feet === ''
      ? NULL
      : $this->normalizeFeet($feet);
  }

  /**
   * Compute one actor's perception area from an authoritative origin tuple.
   *
   * Pure computation: callers resolve actors/origins and persist the result.
   *
   * @param array $actor
   *   Runtime actor row.
   * @param array $identity
   *   Normalized actor identity (actor_ref, campaign_character_id, actor_type).
   * @param array $origin
   *   Origin tuple: world_id, level_id, h3, q, r, district_id, room_id, district.
   * @param array $room
   *   Room/district payload with hexes/obstacles for perceptionScope().
   * @param array $campaign_actors_with_origins
   *   List of ['actor' => array, 'identity' => array, 'origin' => array].
   *
   * @return array
   *   Actor perception area (actor-perception-area-v1).
   */
  public function computeActorPerceptionArea(
    int $campaign_id,
    array $actor,
    array $identity,
    array $origin,
    array $room,
    array $district,
    array $campaign_actors_with_origins = []
  ): array {
    $actor_ref = (string) ($identity['actor_ref'] ?? '');
    $area_id = (string) ($identity['perception_area_id'] ?? '')
      ?: sprintf('apa:%d:%s', $campaign_id, $actor_ref);
    $perception_actor = $actor + [
      'campaign_id' => $campaign_id,
      'position_world_id' => $origin['world_id'],
      'position_level_id' => $origin['level_id'],
      'position_h3' => $origin['h3'],
      'position' => ['q' => $origin['q'], 'r' => $origin['r'], 'h3_index' => $origin['h3']],
    ];
    $profile = $this->normalizeActorProfile($perception_actor);
    $vision = (array) ($profile['vision'] ?? []);
    $sight_radius = isset($vision['range_ft']) ? max(0, (int) $vision['range_ft']) : 1000000;
    $sight = $this->perceptionScope($perception_actor, $room, $sight_radius);
    $hearing_range = max(0, (int) ($profile['hearing']['range_ft'] ?? 25));
    $hearing = $this->perceptionScope($perception_actor, $room, $hearing_range);
    $scent_range = max(0, (int) ($profile['scent']['range_ft'] ?? 5));
    $scent = $this->perceptionScope($perception_actor, $room, $scent_range);
    $sight_keys = array_fill_keys($sight['hex_keys'], TRUE);
    $hearing_keys = array_fill_keys($hearing['hearing_hex_keys'] ?? $hearing['hex_keys'], TRUE);
    $scent_keys = array_fill_keys($scent['hearing_hex_keys'] ?? $scent['hex_keys'], TRUE);
    $sensed_actors = [];
    foreach ($campaign_actors_with_origins as $entry) {
      $other = (array) ($entry['actor'] ?? []);
      $other_identity = (array) ($entry['identity'] ?? []);
      $other_origin = $entry['origin'] ?? NULL;
      if ($other_origin === NULL || ($other_identity['actor_ref'] ?? '') === $actor_ref) {
        continue;
      }
      if (($other_origin['world_id'] ?? '') !== $origin['world_id'] || (int) ($other_origin['level_id'] ?? 0) !== (int) $origin['level_id']) {
        continue;
      }
      $other_key = ((int) $other_origin['q']) . ':' . ((int) $other_origin['r']);
      $distance_ft = $this->hexDistanceFeet(
        (int) $origin['q'],
        (int) $origin['r'],
        (int) $other_origin['q'],
        (int) $other_origin['r']
      );
      $visible = isset($sight_keys[$other_key])
        && ($other_origin['district_id'] ?? '') === ($origin['district_id'] ?? '')
        && !$this->isHiddenActor($other);
      $audible = isset($hearing_keys[$other_key]) && $distance_ft <= $hearing_range;
      $scented = isset($scent_keys[$other_key]) && $distance_ft <= $scent_range;
      if (!$visible && !$audible && !$scented) {
        continue;
      }
      $via = [];
      if ($visible) {
        $via[] = 'sight';
      }
      if ($audible) {
        $via[] = 'hearing';
      }
      if ($scented) {
        $via[] = 'scent';
      }
      $sensed_actors[] = [
        'actor_ref' => (string) ($other_identity['actor_ref'] ?? ''),
        'campaign_character_id' => $other_identity['campaign_character_id'] ?? NULL,
        'instance_id' => (string) ($other_identity['actor_instance_id'] ?? ''),
        'name' => (string) ($other_identity['name'] ?? ''),
        'actor_type' => (string) ($other_identity['actor_type'] ?? ''),
        'world_id' => $other_origin['world_id'],
        'level_id' => (int) $other_origin['level_id'],
        'h3_index' => (string) ($other_origin['h3'] ?? ''),
        'q' => (int) $other_origin['q'],
        'r' => (int) $other_origin['r'],
        'distance_ft' => $distance_ft,
        'visible' => $visible,
        'audible' => $audible,
        'detected' => TRUE,
        'perceived_via' => $via,
      ];
    }
    $layout_hexes = (array) ($district['layout']['hexes'] ?? $origin['district']['layout']['hexes'] ?? []);
    $sensed_objects = $this->collectSensedObjects($origin, $sight_keys, $layout_hexes);
    $terrain_counts = $this->visibleTerrainCounts($room, $sight_keys);
    $origin_for_narrative = $origin + ['terrain_counts' => $terrain_counts];
    $district_name = (string) ($district['name'] ?? '');
    $district_description = (string) ($district['description'] ?? '');
    $environment_tags = $this->decodeJsonArray($district['environment_tags'] ?? NULL)
      ?: (array) ($room['environment_tags'] ?? []);
    $narrative = $this->buildPerceptionNarrative(
      $district_name,
      $district_description,
      $environment_tags,
      $sensed_actors,
      $sensed_objects,
      $origin_for_narrative
    );
    return [
      'schema_version' => 'actor-perception-area-v1',
      'area_id' => $area_id,
      'actor_ref' => $actor_ref,
      'campaign_character_id' => $identity['campaign_character_id'] ?? NULL,
      'actor_type' => (string) ($identity['actor_type'] ?? ''),
      'positioned' => TRUE,
      'origin' => [
        'world_id' => $origin['world_id'],
        'level_id' => (int) $origin['level_id'],
        'h3_index' => $origin['h3'],
        'q' => (int) $origin['q'],
        'r' => (int) $origin['r'],
        'district_id' => $origin['district_id'],
        'room_id' => $origin['room_id'] ?? $origin['district_id'],
      ],
      'world_id' => $origin['world_id'],
      'level_id' => (int) $origin['level_id'],
      'h3_index' => $origin['h3'],
      'origin_q' => (int) $origin['q'],
      'origin_r' => (int) $origin['r'],
      'district_id' => $origin['district_id'],
      'district_name' => $district_name,
      'district_description' => $district_description,
      'environment_tags' => $environment_tags,
      'hex_keys' => $sight['hex_keys'],
      'sight_hex_keys' => $sight['hex_keys'],
      'hearing_hex_keys' => array_keys($hearing_keys),
      'barriers' => $sight['barriers'],
      'sensory_config' => $profile,
      'sensed_actors' => $sensed_actors,
      'sensed_objects' => $sensed_objects,
      'perception_narrative' => $narrative,
      'revision' => 1,
    ];
  }

  /**
   * Determine whether a recipient perceives an emitted perception event.
   *
   * @return array{deliver: bool, via: string, distance_ft: ?int}
   */
  public function perceptionDeliveryGate(
    array $recipient_identity,
    ?array $area,
    array $emitter_identity,
    ?array $origin,
    array $event
  ): array {
    $ref = (string) ($recipient_identity['actor_ref'] ?? '');
    $scope = (string) ($event['scope'] ?? 'physical');
    $type = (string) ($event['type'] ?? 'chat');
    $radius = (int) ($event['radius'] ?? 0);
    $targets = array_values(array_map('strval', (array) ($event['targets'] ?? [])));
    $is_self = $ref !== '' && $ref === ($emitter_identity['actor_ref'] ?? '');
    if ($is_self) {
      return ['deliver' => TRUE, 'via' => 'self', 'distance_ft' => 0];
    }
    if (($recipient_identity['actor_type'] ?? '') === 'gm' || in_array($scope, ['broadcast', 'all', 'global', 'gm_all'], TRUE)) {
      return ['deliver' => TRUE, 'via' => 'broadcast', 'distance_ft' => NULL];
    }
    $character_id = $recipient_identity['campaign_character_id'] ?? NULL;
    $is_target = in_array($ref, $targets, TRUE)
      || ($character_id !== NULL && in_array((string) $character_id, $targets, TRUE));
    if ($scope === 'direct') {
      return $is_target
        ? ['deliver' => TRUE, 'via' => 'direct', 'distance_ft' => NULL]
        : ['deliver' => FALSE, 'via' => '', 'distance_ft' => NULL];
    }
    if (in_array($scope, ['party', 'encounter', 'area_change', 'area_description'], TRUE)) {
      if (($recipient_identity['role'] ?? '') === 'player' || ($recipient_identity['actor_type'] ?? '') === 'pc') {
        return ['deliver' => TRUE, 'via' => 'scope', 'distance_ft' => NULL];
      }
      if ($scope === 'area_change' && $area !== NULL && $origin !== NULL && ($area['h3_index'] ?? '') === ($origin['h3'] ?? '')) {
        return ['deliver' => TRUE, 'via' => 'scope', 'distance_ft' => 0];
      }
      return ['deliver' => FALSE, 'via' => '', 'distance_ft' => NULL];
    }
    if ($is_target) {
      return ['deliver' => TRUE, 'via' => 'direct', 'distance_ft' => NULL];
    }
    if ($origin === NULL || $area === NULL || empty($area['positioned'])) {
      return ['deliver' => FALSE, 'via' => '', 'distance_ft' => NULL];
    }
    if (($origin['world_id'] ?? '') !== ($area['world_id'] ?? '') || (int) ($origin['level_id'] ?? 0) !== (int) ($area['level_id'] ?? 0)) {
      return ['deliver' => FALSE, 'via' => '', 'distance_ft' => NULL];
    }
    $origin_key = ((int) ($origin['q'] ?? 0)) . ':' . ((int) ($origin['r'] ?? 0));
    $distance_ft = $this->hexDistanceFeet(
      (int) ($area['origin_q'] ?? 0),
      (int) ($area['origin_r'] ?? 0),
      (int) ($origin['q'] ?? 0),
      (int) ($origin['r'] ?? 0)
    );
    $sight_keys = array_fill_keys((array) ($area['sight_hex_keys'] ?? $area['hex_keys'] ?? []), TRUE);
    $hearing_keys = array_fill_keys((array) ($area['hearing_hex_keys'] ?? []), TRUE);
    $sight_delivers = in_array($type, ['chat', 'action', 'noise', 'state_change', 'narrative'], TRUE)
      && ($origin['district_id'] ?? '') === ($area['district_id'] ?? '')
      && isset($sight_keys[$origin_key]);
    $hearing_reach = $radius > 0 ? min($radius, 30) : 30;
    $hearing_delivers = in_array($type, ['chat', 'noise', 'action'], TRUE)
      && $distance_ft <= $hearing_reach
      && ($hearing_keys === [] || isset($hearing_keys[$origin_key]));
    if ($sight_delivers) {
      return ['deliver' => TRUE, 'via' => 'sight', 'distance_ft' => $distance_ft];
    }
    if ($hearing_delivers) {
      return ['deliver' => TRUE, 'via' => 'hearing', 'distance_ft' => $distance_ft];
    }
    return ['deliver' => FALSE, 'via' => '', 'distance_ft' => $distance_ft];
  }

  /**
   * Build a sensory-grounded narrative for an actor perception area.
   */
  public function buildPerceptionNarrative(
    string $district_name,
    string $district_description,
    array $environment_tags,
    array $sensed_actors,
    array $sensed_objects,
    ?array $origin = NULL
  ): string {
    $parts = [];
    $label = trim($district_name) !== '' ? trim($district_name) : 'this area';
    $tags = array_values(array_filter(array_map(static fn ($tag): string => trim((string) $tag), $environment_tags)));
    $parts[] = sprintf('You perceive %s%s.', $label, $tags !== [] ? ' (' . implode(', ', $tags) . ')' : '');
    $description = trim($district_description);
    if ($description !== '') {
      $parts[] = $description;
    }
    if ($origin !== NULL && isset($origin['q'], $origin['r'])) {
      $parts[] = sprintf('You are standing at hex %d:%d.', (int) $origin['q'], (int) $origin['r']);
    }
    $visible_actors = [];
    $heard_actors = [];
    foreach ($sensed_actors as $actor) {
      $name = trim((string) ($actor['name'] ?? $actor['actor_ref'] ?? 'someone'));
      if (!empty($actor['visible'])) {
        $visible_actors[] = sprintf('%s (%d ft)', $name, (int) ($actor['distance_ft'] ?? 0));
      }
      elseif (!empty($actor['audible'])) {
        $heard_actors[] = $name;
      }
    }
    $parts[] = $visible_actors !== []
      ? 'You can see ' . implode(', ', $visible_actors) . '.'
      : 'You see no other creatures within sight.';
    if ($heard_actors !== []) {
      $parts[] = 'You can hear ' . implode(', ', array_unique($heard_actors)) . '.';
    }
    $visible_objects = [];
    foreach ($sensed_objects as $object) {
      $label = trim((string) ($object['name'] ?? $object['definition_id'] ?? $object['instance_id'] ?? 'object'));
      $visible_objects[] = $label;
    }
    if ($visible_objects !== []) {
      $parts[] = 'You can see nearby objects: ' . implode(', ', array_values(array_unique($visible_objects))) . '.';
    }
    $terrain_counts = $origin['terrain_counts'] ?? [];
    if (is_array($terrain_counts) && $terrain_counts !== []) {
      arsort($terrain_counts);
      $top = [];
      foreach (array_slice($terrain_counts, 0, 3, TRUE) as $terrain => $count) {
        if ($terrain === '') {
          continue;
        }
        $top[] = sprintf('%s (%d hexes)', $terrain, (int) $count);
      }
      if ($top !== []) {
        $parts[] = 'The visible terrain includes ' . implode(', ', $top) . '.';
      }
    }
    return implode(' ', $parts);
  }

  /**
   * @return array<int, array>
   */
  private function collectSensedObjects(array $origin, array $sight_keys, array $layout_hexes): array {
    $objects = [];
    foreach ($layout_hexes as $hex) {
      $key = ((int) ($hex['q'] ?? 0)) . ':' . ((int) ($hex['r'] ?? 0));
      if (!isset($sight_keys[$key]) || empty($hex['objects'])) {
        continue;
      }
      foreach ((array) $hex['objects'] as $object) {
        $snapshot = (array) ($object['definition_snapshot'] ?? []);
        $payload = (array) ($snapshot['payload'] ?? []);
        $objects[] = [
          'instance_id' => (string) ($object['instance_id'] ?? ''),
          'name' => (string) ($payload['name'] ?? $object['name'] ?? $object['definition_ref']['definition_id'] ?? $object['instance_id'] ?? 'object'),
          'family' => (string) ($object['definition_ref']['family'] ?? ''),
          'definition_id' => (string) ($object['definition_ref']['definition_id'] ?? ''),
          'occupancy' => (string) ($snapshot['placeable']['placement_constraints']['occupancy'] ?? ''),
          'q' => (int) ($hex['q'] ?? 0),
          'r' => (int) ($hex['r'] ?? 0),
          'h3_index' => strtolower((string) ($hex['h3_index'] ?? $hex['h3_index_res14'] ?? '')),
          'distance_ft' => $this->hexDistanceFeet((int) $origin['q'], (int) $origin['r'], (int) ($hex['q'] ?? 0), (int) ($hex['r'] ?? 0)),
          'visible' => TRUE,
        ];
      }
    }
    return $objects;
  }

  /**
   * @return array<string, int>
   */
  private function visibleTerrainCounts(array $room, array $sight_keys): array {
    $counts = [];
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      $key = ((int) ($hex['q'] ?? 0)) . ':' . ((int) ($hex['r'] ?? 0));
      if (!isset($sight_keys[$key])) {
        continue;
      }
      $terrain = strtolower(trim((string) ($hex['terrain_type'] ?? '')));
      if ($terrain === '') {
        continue;
      }
      $counts[$terrain] = ($counts[$terrain] ?? 0) + 1;
    }
    return $counts;
  }

  private function isHiddenActor(array $actor): bool {
    $normalized = $this->normalizeRuntimeEntity($actor);
    $state = is_array($actor['state'] ?? NULL) ? $actor['state'] : [];
    $metadata = is_array($actor['metadata'] ?? NULL) ? $actor['metadata'] : [];
    $character_data = is_array($actor['character_data'] ?? NULL) ? $actor['character_data'] : [];
    $hidden = !empty($normalized['hidden'])
      || !empty($normalized['invisible'])
      || !empty($state['hidden'])
      || !empty($state['invisible'])
      || !empty($metadata['hidden'])
      || !empty($metadata['invisible']);
    $condition_sources = [
      $actor['conditions'] ?? NULL,
      $character_data['conditions'] ?? NULL,
      $state['conditions'] ?? NULL,
      $state['character_data']['conditions'] ?? NULL,
    ];
    foreach ($condition_sources as $conditions) {
      if (!is_array($conditions)) {
        continue;
      }
      foreach ($conditions as $condition) {
        if (!is_array($condition)) {
          continue;
        }
        $name = strtolower(trim((string) ($condition['condition_type'] ?? $condition['name'] ?? '')));
        if (in_array($name, ['hidden', 'invisible'], TRUE)) {
          $hidden = TRUE;
          break 2;
        }
      }
    }
    if (!$hidden) {
      return FALSE;
    }
    $detected = !empty($normalized['detected'])
      || !empty($state['detected'])
      || !empty($metadata['detected']);
    return !$detected;
  }

  private function hexDistanceFeet(int $q1, int $r1, int $q2, int $r2): int {
    $dq = $q2 - $q1;
    $dr = $r2 - $r1;
    return max(abs($dq), abs($dr), abs($dq + $dr)) * self::HEX_FEET;
  }

  private function decodeJsonArray(mixed $value): array {
    if (is_array($value)) {
      return $value;
    }
    if (!is_string($value) || trim($value) === '') {
      return [];
    }
    $decoded = json_decode($value, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

}
