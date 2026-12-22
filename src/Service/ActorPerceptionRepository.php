<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Canonical per-actor perception area, event delivery, and timeline authority.
 *
 * Identifier contract:
 * - campaign_character_id: dc_campaign_characters.id of the instantiated
 *   campaign actor. Durable owner id for perception areas and timelines.
 * - actor_ref / instance_id: dc_campaign_characters.instance_id runtime handle.
 * - source_character_id: source/library row id (provenance only).
 * - perception_area_id: "apa:{campaign_id}:{actor_ref}", owned by one actor.
 * Room ids, group ids, and location ids are authored map/edit metadata only
 * and never define chat audience or timeline scope.
 */
final class ActorPerceptionRepository {

  public const AREA_SCHEMA = 'actor-perception-area-v1';

  public const EVENT_SCHEMA = 'actor-perception-event-v1';

  public const EVENT_TYPES = ['chat', 'action', 'noise', 'system', 'state_change', 'narrative'];

  /**
   * @var array<int, array<int, array>>
   */
  private array $districtCache = [];

  public function __construct(
    private readonly Connection $database,
    private readonly SensoryPerceptionService $sensory,
    private readonly ?NativeRoomPositionResolver $positionResolver = NULL,
  ) {}

  /**
   * Normalize the unambiguous identity fields of an actor row or payload.
   */
  public function actorIdentity(array $actor): array {
    $campaign_character_id = (int) ($actor['campaign_character_id'] ?? $actor['id'] ?? 0);
    $instance_id = trim((string) ($actor['instance_id'] ?? $actor['actor_instance_id'] ?? $actor['entity_instance_id'] ?? ''));
    $actor_ref = $instance_id !== '' ? $instance_id : ($campaign_character_id > 0 ? 'actor-' . $campaign_character_id : '');
    $source_character_id = isset($actor['source_character_id']) && $actor['source_character_id'] !== NULL
      ? (int) $actor['source_character_id']
      : NULL;
    if ($source_character_id === NULL && !array_key_exists('source_character_id', $actor) && isset($actor['character_id'])) {
      // Legacy payloads use character_id for either internal or source row id.
      $source_character_id = (int) $actor['character_id'];
    }
    $campaign_id = (int) ($actor['campaign_id'] ?? 0);
    return [
      'campaign_id' => $campaign_id,
      'campaign_character_id' => $campaign_character_id > 0 ? $campaign_character_id : NULL,
      'actor_ref' => $actor_ref,
      'actor_instance_id' => $instance_id,
      'source_character_id' => $source_character_id,
      'actor_type' => strtolower(trim((string) ($actor['type'] ?? $actor['actor_type'] ?? 'pc'))),
      'role' => strtolower(trim((string) ($actor['role'] ?? 'player'))),
      'name' => (string) ($actor['name'] ?? ''),
      'perception_area_id' => $actor_ref !== '' && $campaign_id > 0
        ? sprintf('apa:%d:%s', $campaign_id, $actor_ref)
        : '',
    ];
  }

  /**
   * Resolve an instantiated campaign actor by internal id or runtime ref.
   */
  public function resolveActor(int $campaign_id, string $actor_ref_or_id): ?array {
    if ($campaign_id <= 0) {
      return NULL;
    }
    $needle = trim($actor_ref_or_id);
    if ($needle === '') {
      return NULL;
    }
    if (str_starts_with($needle, 'actor-') && ctype_digit(substr($needle, 6))) {
      $needle = substr($needle, 6);
    }
    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('campaign_id', $campaign_id)
      ->condition('is_active', 1);
    if (ctype_digit($needle)) {
      $query->condition('id', (int) $needle);
    }
    else {
      $query->condition('instance_id', $needle);
    }
    $row = $query->range(0, 1)->execute()->fetchAssoc();
    return is_array($row) ? $this->normalizeActorRow($row) : NULL;
  }

  /**
   * All active campaign actors, optionally only positioned actors.
   *
   * @return array<int, array>
   */
  public function listCampaignActors(int $campaign_id, bool $positioned_only = FALSE): array {
    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('campaign_id', $campaign_id)
      ->condition('is_active', 1)
      ->orderBy('id');
    if ($positioned_only) {
      $query->condition('position_h3', '', '<>');
    }
    $rows = [];
    foreach ($query->execute()->fetchAll(\PDO::FETCH_ASSOC) as $row) {
      $rows[] = $this->normalizeActorRow($row);
    }
    return $rows;
  }

  /**
   * Normalize database row metadata and identity fields.
   */
  public function normalizeActorRow(array $row): array {
    $state = $this->decodeJson($row['state_data'] ?? NULL);
    $metadata = is_array($state['metadata'] ?? NULL) ? $state['metadata'] : [];
    $row['state'] = is_array($row['state'] ?? NULL) ? $row['state'] : $state;
    $row['metadata'] = array_merge($metadata, is_array($row['metadata'] ?? NULL) ? $row['metadata'] : []);
    $row['campaign_character_id'] = (int) $row['id'];
    $row['actor_ref'] = trim((string) ($row['instance_id'] ?? '')) !== ''
      ? trim((string) $row['instance_id'])
      : 'actor-' . (int) $row['id'];
    return $row;
  }

  /**
   * Resolve the authoritative origin tuple for an actor row.
   *
   * @return array{world_id:string,level_id:int,h3:string,district_id:string,district_row_id:int,q:int,r:int,district:array,hex:array}|null
   */
  public function resolveOriginTuple(int $campaign_id, array $actor): ?array {
    $world_id = trim((string) ($actor['position_world_id'] ?? $actor['world_id'] ?? $actor['placement']['world_id'] ?? ''));
    $level_id = (int) ($actor['position_level_id'] ?? $actor['level_id'] ?? $actor['placement']['level_id'] ?? 0);
    $h3 = strtolower(trim((string) ($actor['position_h3'] ?? $actor['h3_index'] ?? $actor['placement']['h3_index'] ?? '')));
    if ($h3 === '') {
      return NULL;
    }
    if ($world_id === '') {
      $world_id = 'Forseti';
    }
    $districts = $this->loadCampaignDistricts($campaign_id);
    $room_hint = $this->resolveActorRoomHint($actor);
    $tuple_matches = [];
    foreach ($districts as $district) {
      $tuple = $this->resolveDistrictTuple($district);
      // A tactical H3 grid may be shared across levels/districts (e.g. level -1
      // elevation 0 and level 0 elevation -20). Only districts whose declared
      // tuple level/world matches the actor's current tuple are candidates.
      if ($tuple['world_id'] !== '' && strcasecmp($tuple['world_id'], $world_id) !== 0) {
        continue;
      }
      if ($tuple['level_id'] !== NULL && (int) $tuple['level_id'] !== (int) $level_id) {
        continue;
      }
      foreach ((array) ($district['layout']['hexes'] ?? []) as $hex) {
        $hex_h3 = strtolower(trim((string) ($hex['h3_index'] ?? $hex['h3_index_res14'] ?? '')));
        $hex_h3_res14 = strtolower(trim((string) ($hex['h3_index_res14'] ?? '')));
        if ($hex_h3 !== $h3 && $hex_h3_res14 !== $h3) {
          continue;
        }
        $tuple_matches[] = [
          'world_id' => $world_id,
          'level_id' => $level_id,
          'h3' => $h3,
          'district_id' => (string) $district['room_id'],
          'district_row_id' => (int) $district['id'],
          'q' => (int) $hex['q'],
          'r' => (int) $hex['r'],
          'district' => $district,
          'hex' => $hex,
        ];
        break;
      }
    }
    if ($tuple_matches !== []) {
      if ($room_hint !== '') {
        foreach ($tuple_matches as $match) {
          if ($match['district_id'] === $room_hint || (string) ($match['district']['source_room_id'] ?? '') === $room_hint) {
            return $match;
          }
        }
      }
      return $tuple_matches[0];
    }
    if ($this->positionResolver !== NULL) {
      $found = $this->positionResolver->findTuple($campaign_id, $world_id, $level_id, $h3);
      if (is_array($found)) {
        $district = $this->findDistrict($districts, (string) $found['room_id']);
        $hex = NULL;
        if ($district !== NULL) {
          foreach ((array) ($district['layout']['hexes'] ?? []) as $candidate) {
            if ((int) $candidate['q'] === (int) $found['q'] && (int) $candidate['r'] === (int) $found['r']) {
              $hex = $candidate;
              break;
            }
          }
        }
        if ($district !== NULL && is_array($hex)) {
          return [
            'world_id' => $world_id,
            'level_id' => $level_id,
            'h3' => $h3,
            'district_id' => (string) $district['room_id'],
            'district_row_id' => (int) $district['id'],
            'q' => (int) $found['q'],
            'r' => (int) $found['r'],
            'district' => $district,
            'hex' => $hex,
          ];
        }
      }
    }
    return NULL;
  }

  /**
   * Build a room-shaped payload for perception flood-fill from a district.
   */
  public function buildRoomPayload(array $district): array {
    $layout = $district['layout'];
    $contents = $this->decodeJson($district['contents_data'] ?? NULL);
    $metadata = is_array($layout['metadata'] ?? NULL) ? $layout['metadata'] : [];
    if (!is_array($metadata['district_surface'] ?? NULL) && is_array($contents['district_surface'] ?? NULL)) {
      $metadata['district_surface'] = $contents['district_surface'];
    }
    return [
      'room_id' => (string) $district['room_id'],
      'source_room_id' => (string) ($district['source_room_id'] ?? ''),
      'district_id' => (string) $district['room_id'],
      'name' => (string) ($district['name'] ?? ''),
      'description' => (string) ($district['description'] ?? ''),
      'environment_tags' => $this->decodeJson($district['environment_tags'] ?? NULL) ?: [],
      'hexes' => array_values((array) ($layout['hexes'] ?? [])),
      'obstacles' => array_values((array) ($layout['obstacles'] ?? [])),
      'metadata' => $metadata,
    ];
  }

  /**
   * Compute a fresh perception area for one actor via the perception subsystem.
   */
  public function computePerceptionArea(int $campaign_id, array $actor, ?array $campaign_actors = NULL, bool $persist = TRUE): array {
    $actor = $this->withCampaignId($actor, $campaign_id);
    $identity = $this->actorIdentity($actor);
    $origin = $this->resolveOriginTuple($campaign_id, $actor);
    $actor_ref = $identity['actor_ref'];
    $area_id = $identity['perception_area_id'] ?: sprintf('apa:%d:%s', $campaign_id, $actor_ref);
    if ($origin === NULL) {
      $empty = [
        'schema_version' => self::AREA_SCHEMA,
        'campaign_id' => $campaign_id,
        'area_id' => $area_id,
        'actor_ref' => $actor_ref,
        'campaign_character_id' => $identity['campaign_character_id'],
        'actor_type' => $identity['actor_type'],
        'positioned' => FALSE,
        'origin' => NULL,
        'world_id' => (string) ($actor['position_world_id'] ?? ''),
        'level_id' => (int) ($actor['position_level_id'] ?? 0),
        'h3_index' => strtolower(trim((string) ($actor['position_h3'] ?? ''))),
        'district_id' => '',
        'district_name' => '',
        'district_description' => '',
        'environment_tags' => [],
        'hex_keys' => [],
        'sight_hex_keys' => [],
        'hearing_hex_keys' => [],
        'barriers' => [],
        'sensory_config' => $this->sensory->normalizeActorProfile($actor),
        'sensed_actors' => [],
        'sensed_objects' => [],
        'perception_narrative' => '',
        'revision' => 1,
      ];
      if ($persist) {
        $empty = $this->persistArea($campaign_id, $empty);
      }
      return $empty;
    }
    $district = $origin['district'];
    $room = $this->buildRoomPayload($district);
    $pool = $campaign_actors ?? $this->listCampaignActors($campaign_id);
    $actors_with_origins = [];
    foreach ($pool as $other) {
      if (!is_array($other) || empty($other['id'])) {
        continue;
      }
      $other = $this->withCampaignId($other, $campaign_id);
      $other_origin = $this->resolveOriginTuple($campaign_id, $other);
      if ($other_origin === NULL) {
        continue;
      }
      $actors_with_origins[] = [
        'actor' => $other,
        'identity' => $this->actorIdentity($other),
        'origin' => $other_origin,
      ];
    }
    $area = $this->sensory->computeActorPerceptionArea(
      $campaign_id,
      $actor,
      $identity,
      $origin,
      $room,
      $district,
      $actors_with_origins
    );
    $area['campaign_id'] = $campaign_id;
    $area['schema_version'] = self::AREA_SCHEMA;
    if ($persist) {
      $area = $this->persistArea($campaign_id, $area);
    }
    return $area;
  }

  private function withCampaignId(array $actor, int $campaign_id): array {
    if ((int) ($actor['campaign_id'] ?? 0) <= 0) {
      $actor['campaign_id'] = $campaign_id;
    }
    return $actor;
  }

  /**
   * Recompute and persist all active campaign actor perception areas.
   *
   * @return array<string, array> keyed by actor_ref
   */
  public function refreshCampaignPerceptionAreas(int $campaign_id): array {
    $actors = $this->listCampaignActors($campaign_id);
    $areas = [];
    foreach ($actors as $actor) {
      $area = $this->computePerceptionArea($campaign_id, $actor, $actors, TRUE);
      $areas[$area['actor_ref']] = $area;
    }
    return $areas;
  }

  /**
   * Recompute perception areas after an origin change.
   *
   * Persists changed areas, emits per-actor state_change events to the actor
   * whose area actually changed, and reports mutual-sensing activations.
   *
   * @return array{changed:array<int,array>,areas:array<string,array>,activations:array<int,array>}
   */
  public function synchronizeCampaignPerception(int $campaign_id): array {
    $before_areas = $this->loadStoredPerceptionAreas($campaign_id);
    $before_revisions = [];
    foreach ($before_areas as $ref => $area) {
      $before_revisions[$ref] = (int) ($area['revision'] ?? 0);
    }
    $after_areas = $this->refreshCampaignPerceptionAreas($campaign_id);
    $changed = [];
    foreach ($after_areas as $ref => $area) {
      $before_revision = $before_revisions[$ref] ?? 0;
      $after_revision = (int) ($area['revision'] ?? 0);
      $created = !isset($before_areas[$ref]);
      if (!$created && $after_revision <= $before_revision && !$this->hasSensedSnapshotChanged($before_areas[$ref], $area)) {
        continue;
      }
      $changed[$ref] = [
        'actor_ref' => (string) $ref,
        'campaign_character_id' => $area['campaign_character_id'] ?? NULL,
        'revision' => $after_revision,
        'previous_revision' => $before_revision,
        'sensed_actors' => $this->sensedActorRefs($area),
        'sensed_objects' => count((array) ($area['sensed_objects'] ?? [])),
        'perception_narrative' => (string) ($area['perception_narrative'] ?? ''),
      ];
    }
    $actors_by_ref = [];
    foreach ($this->listCampaignActors($campaign_id) as $actor) {
      $actor = $this->withCampaignId($actor, $campaign_id);
      $actors_by_ref[$this->actorIdentity($actor)['actor_ref']] = $actor;
    }
    foreach ($changed as $ref => $change) {
      $actor = $actors_by_ref[$ref] ?? NULL;
      if (!is_array($actor)) {
        continue;
      }
      $this->emitEvent($campaign_id, [
        'event_id' => sprintf('area-change:%d:%s:%d', $campaign_id, $ref, $change['revision']),
        'dedupe' => TRUE,
        'perception_type' => 'state_change',
        'source_type' => 'perception_area',
        'source_id' => $ref,
        'emitter_actor' => $actor,
        'channel' => 'perception',
        'delivery_scope' => 'direct',
        'explicit_targets' => [$ref],
        'payload' => [
          'type' => 'perception_area_changed',
          'message' => $change['perception_narrative'],
          'perception_area_id' => (string) ($after_areas[$ref]['area_id'] ?? ''),
          'revision' => $change['revision'],
          'previous_revision' => $change['previous_revision'],
          'sensed_actors' => $change['sensed_actors'],
        ],
        'precomputed_areas' => $after_areas,
      ]);
    }
    return [
      'changed' => array_values($changed),
      'areas' => $after_areas,
      'activations' => $this->detectPerceptionActivations($campaign_id, $after_areas, $actors_by_ref),
    ];
  }

  /**
   * Load a persisted activation by its idempotency key.
   */
  public function getActivationEvent(int $campaign_id, string $event_id): ?array {
    $row = $this->database->select('dc_actor_perception_events', 'e')
      ->fields('e')
      ->condition('campaign_id', $campaign_id)
      ->condition('event_id', substr(trim($event_id), 0, 64))
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    return is_array($row) ? $row : NULL;
  }

  /**
   * Resolve a campaign district row by room/district id.
   */
  public function getDistrict(int $campaign_id, string $room_id): ?array {
    return $this->findDistrict($this->loadCampaignDistricts($campaign_id), $room_id);
  }

  /**
   * Drop cached district layouts for a campaign (or all campaigns).
   */
  public function invalidateCampaignCache(?int $campaign_id = NULL): void {
    if ($campaign_id === NULL) {
      $this->districtCache = [];
      return;
    }
    unset($this->districtCache[$campaign_id]);
  }

  /**
   * Load the current stored area or compute it.
   */
  public function getPerceptionArea(int $campaign_id, array $actor): array {
    $identity = $this->actorIdentity($actor);
    $stored = $this->database->select('dc_actor_perception_areas', 'a')
      ->fields('a')
      ->condition('campaign_id', $campaign_id)
      ->condition('actor_ref', $identity['actor_ref'])
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (is_array($stored)) {
      $decoded = [
        'schema_version' => self::AREA_SCHEMA,
        'area_id' => (string) $stored['perception_area_id'],
        'actor_ref' => (string) $stored['actor_ref'],
        'campaign_character_id' => $stored['campaign_character_id'] !== NULL ? (int) $stored['campaign_character_id'] : NULL,
        'actor_type' => (string) $stored['actor_type'],
        'positioned' => (string) $stored['h3_index'] !== '',
        'origin' => (string) $stored['h3_index'] !== '' ? [
          'world_id' => (string) $stored['world_id'],
          'level_id' => (int) $stored['level_id'],
          'h3_index' => (string) $stored['h3_index'],
          'q' => $stored['origin_q'] !== NULL ? (int) $stored['origin_q'] : NULL,
          'r' => $stored['origin_r'] !== NULL ? (int) $stored['origin_r'] : NULL,
          'district_id' => (string) $stored['district_id'],
          'room_id' => (string) $stored['district_id'],
        ] : NULL,
        'world_id' => (string) $stored['world_id'],
        'level_id' => (int) $stored['level_id'],
        'h3_index' => (string) $stored['h3_index'],
        'origin_q' => $stored['origin_q'] !== NULL ? (int) $stored['origin_q'] : NULL,
        'origin_r' => $stored['origin_r'] !== NULL ? (int) $stored['origin_r'] : NULL,
        'district_id' => (string) $stored['district_id'],
        'district_name' => (string) $stored['district_name'],
        'district_description' => (string) ($stored['district_description'] ?? ''),
        'environment_tags' => [],
        'hex_keys' => $this->decodeJson($stored['hex_keys'] ?? NULL) ?: [],
        'sight_hex_keys' => array_key_exists('sight_hex_keys', $stored)
          ? ($this->decodeJson($stored['sight_hex_keys'] ?? NULL) ?: [])
          : ($this->decodeJson($stored['hex_keys'] ?? NULL) ?: []),
        'hearing_hex_keys' => array_key_exists('hearing_hex_keys', $stored)
          ? ($this->decodeJson($stored['hearing_hex_keys'] ?? NULL) ?: [])
          : [],
        'scent_hex_keys' => array_key_exists('scent_hex_keys', $stored)
          ? ($this->decodeJson($stored['scent_hex_keys'] ?? NULL) ?: [])
          : [],
        'barrier_hex_keys' => array_key_exists('barrier_hex_keys', $stored)
          ? ($this->decodeJson($stored['barrier_hex_keys'] ?? NULL) ?: [])
          : [],
        'barriers' => array_key_exists('barrier_hex_keys', $stored)
          ? ($this->decodeJson($stored['barrier_hex_keys'] ?? NULL) ?: [])
          : [],
        'sensed_actors' => $this->decodeJson($stored['sensed_actors'] ?? NULL) ?: [],
        'sensed_objects' => $this->decodeJson($stored['sensed_objects'] ?? NULL) ?: [],
        'perception_narrative' => (string) ($stored['perception_narrative'] ?? ''),
        'sensory_config' => $this->decodeJson($stored['sensory_config'] ?? NULL) ?: [],
        'revision' => (int) $stored['revision'],
      ];
      $state = $this->decodeJson($stored['state_data'] ?? NULL);
      if ($state !== []) {
        unset($state['signature']);
        $decoded = array_merge($decoded, $state);
      }
      $decoded['revision'] = (int) $stored['revision'];
      return $decoded;
    }
    return $this->computePerceptionArea($campaign_id, $actor, NULL, TRUE);
  }

  /**
   * Emit a canonical perception event and deliver it to current recipients.
   *
   * @param array $event
   *   Keys: perception_type, source_type, source_id, emitter_actor (row|ref|id),
   *   channel, emission_radius_ft, delivery_scope, payload, explicit_targets,
   *   visibility, world_time, storyline fields, event_id optional.
   *
   * @return array{event_id:string,deliveries:array<int,array>}
   */
  public function emitEvent(int $campaign_id, array $event): array {
    $type = strtolower(trim((string) ($event['perception_type'] ?? 'chat')));
    if (!in_array($type, self::EVENT_TYPES, TRUE)) {
      $type = 'chat';
    }
    $emitter = $event['emitter_actor'] ?? NULL;
    if (is_string($emitter) || is_int($emitter)) {
      $emitter = $this->resolveActor($campaign_id, (string) $emitter);
    }
    if (is_array($emitter) && !isset($emitter['id'])) {
      $emitter = $this->resolveActor($campaign_id, (string) ($emitter['actor_ref'] ?? $emitter['instance_id'] ?? $emitter['campaign_character_id'] ?? ''));
    }
    $emitter_identity = is_array($emitter) ? $this->actorIdentity($this->withCampaignId($emitter, $campaign_id)) : [
      'campaign_id' => $campaign_id,
      'campaign_character_id' => NULL,
      'actor_ref' => '',
      'actor_instance_id' => '',
      'source_character_id' => NULL,
      'actor_type' => 'system',
      'role' => 'system',
      'name' => '',
      'perception_area_id' => '',
    ];
    $origin = NULL;
    if (is_array($emitter)) {
      $origin = $this->resolveOriginTuple($campaign_id, $emitter);
    }
    if (is_array($event['origin'] ?? NULL)) {
      $origin = array_merge($origin ?? [], $event['origin']);
    }
    $source_event_id = trim((string) ($event['event_id'] ?? ''));
    if ($source_event_id === '') {
      $seed = [
        $campaign_id,
        $type,
        $emitter_identity['actor_ref'],
        (string) ($event['source_id'] ?? ''),
        (string) ($origin['h3'] ?? ''),
        $event['payload'] ?? [],
        microtime(TRUE),
        bin2hex(random_bytes(4)),
      ];
      $source_event_id = hash('sha256', json_encode($seed));
    }
    $source_event_id = substr($source_event_id, 0, 64);
    $scope = strtolower(trim((string) ($event['delivery_scope'] ?? $this->defaultDeliveryScope($type))));
    $channel = trim((string) ($event['channel'] ?? 'room')) ?: 'room';
    $radius = max(0, (int) ($event['emission_radius_ft'] ?? $this->defaultEmissionRadius($type, $event)));
    $payload = is_array($event['payload'] ?? NULL) ? $event['payload'] : ['message' => (string) ($event['payload'] ?? '')];
    $actors = $this->listCampaignActors($campaign_id);
    $areas_by_ref = [];
    if (isset($event['precomputed_areas']) && is_array($event['precomputed_areas'])) {
      $areas_by_ref = $event['precomputed_areas'];
    }
    else {
      foreach ($actors as $actor) {
        $actor = $this->withCampaignId($actor, $campaign_id);
        $area = $this->computePerceptionArea($campaign_id, $actor, $actors, TRUE);
        $areas_by_ref[$area['actor_ref']] = $area;
      }
    }
    $targets = array_map('strval', (array) ($event['explicit_targets'] ?? []));
    if (isset($payload['sensory_scope']['audience_actor_ids'])) {
      $targets = array_values(array_unique(array_merge($targets, array_map('strval', (array) $payload['sensory_scope']['audience_actor_ids']))));
    }
    $recipients = [];
    foreach ($actors as $actor) {
      $actor = $this->withCampaignId($actor, $campaign_id);
      $identity = $this->actorIdentity($actor);
      $ref = $identity['actor_ref'];
      $is_self = $ref === $emitter_identity['actor_ref'];
      $gate = $this->sensory->perceptionDeliveryGate(
        $identity,
        $areas_by_ref[$ref] ?? NULL,
        $emitter_identity,
        $origin,
        [
          'scope' => $scope,
          'type' => $type,
          'radius' => $radius,
          'targets' => $targets,
        ]
      );
      if (!$gate['deliver']) {
        continue;
      }
      $recipients[] = [
        'actor' => $actor,
        'identity' => $identity,
        'area' => $areas_by_ref[$ref] ?? $this->getPerceptionArea($campaign_id, $actor),
        'perceived_via' => $is_self ? 'self' : $gate['via'],
        'distance_ft' => $gate['distance_ft'],
      ];
    }
    $deliveries = [];
    foreach ($recipients as $recipient) {
      $delivery = $this->persistDelivery(
        $campaign_id,
        $source_event_id,
        $type,
        $emitter_identity,
        $origin,
        $channel,
        $radius,
        $scope,
        $payload,
        $recipient,
        $event
      );
      if ($delivery !== NULL) {
        $deliveries[] = $delivery;
      }
    }
    return [
      'event_id' => $source_event_id,
      'deliveries' => $deliveries,
    ];
  }

  /**
   * Load delivered timeline records for one actor.
   */
  public function getTimeline(int $campaign_id, array $actor, array $filters = []): array {
    $identity = $this->actorIdentity($actor);
    $query = $this->database->select('dc_actor_perception_events', 'e')
      ->fields('e')
      ->condition('campaign_id', $campaign_id)
      ->orderBy('id', 'DESC');
    if (!empty($filters['all_scope']) && $identity['actor_type'] === 'gm') {
      // GM has all scope: do not restrict by recipient.
    }
    else {
      $query->condition('recipient_perception_area_id', $identity['perception_area_id']);
    }
    if (!empty($filters['perception_type'])) {
      $query->condition('perception_type', (string) $filters['perception_type']);
    }
    if (!empty($filters['channel']) && (string) $filters['channel'] !== 'actor' && (string) $filters['channel'] !== 'all') {
      $query->condition('channel', (string) $filters['channel']);
    }
    if (!empty($filters['before_sequence'])) {
      $query->condition('id', (int) $filters['before_sequence'], '<');
    }
    $limit = max(1, min(200, (int) ($filters['limit'] ?? 100)));
    $rows = $query->range(0, $limit)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $rows = array_reverse($rows);
    $messages = [];
    foreach ($rows as $row) {
      $messages[] = $this->formatTimelineMessage($row);
    }
    return $messages;
  }

  /**
   * Convert one delivery row to the chat timeline message contract.
   */
  public function formatTimelineMessage(array $row): array {
    $payload = $this->decodeJson($row['payload'] ?? NULL) ?: [];
    $type = (string) ($payload['type'] ?? $payload['message_type'] ?? '');
    if ($type === '') {
      $type = in_array($row['perception_type'], ['system', 'narrative'], TRUE) ? 'narrator' : 'chat';
    }
    $message = (string) ($payload['message'] ?? $payload['text'] ?? $payload['content'] ?? '');
    $sequence = (int) $row['id'];
    if ($sequence <= 0) {
      $sequence = 1;
    }
    return [
      'sequence_index' => $sequence,
      'event_id' => (string) $row['event_id'],
      'perception_type' => (string) $row['perception_type'],
      'perception_area_id' => (string) $row['recipient_perception_area_id'],
      'actor_ref' => (string) $row['recipient_actor_ref'],
      'emitter_actor_ref' => (string) $row['emitter_actor_ref'],
      'perceived_via' => (string) $row['perceived_via'],
      'speaker' => (string) ($payload['speaker'] ?? $payload['speaker_name'] ?? $this->speakerForRow($row)),
      'message' => $message,
      'type' => $type,
      'message_class' => (string) ($payload['message_class'] ?? $row['perception_type']),
      'channel' => (string) ($row['channel'] ?? 'actor'),
      'timestamp' => (int) $row['created_at'],
      'character_id' => $row['emitter_campaign_character_id'] !== NULL ? (int) $row['emitter_campaign_character_id'] : 0,
      'user_id' => (int) ($payload['user_id'] ?? 0),
      'internal_log' => (bool) ($payload['internal_log'] ?? FALSE),
      'sensory_scope' => is_array($payload['sensory_scope'] ?? NULL) ? $payload['sensory_scope'] : NULL,
      'origin' => [
        'world_id' => $row['origin_world_id'],
        'level_id' => $row['origin_level_id'] !== NULL ? (int) $row['origin_level_id'] : NULL,
        'h3_index' => $row['origin_h3'],
        'q' => $row['origin_q'] !== NULL ? (int) $row['origin_q'] : NULL,
        'r' => $row['origin_r'] !== NULL ? (int) $row['origin_r'] : NULL,
        'district_id' => $row['origin_district_id'],
      ],
      'delivery_scope' => (string) $row['delivery_scope'],
    ];
  }

  /**
   * Persist one delivery row idempotently.
   */
  private function persistDelivery(
    int $campaign_id,
    string $event_id,
    string $type,
    array $emitter_identity,
    ?array $origin,
    string $channel,
    int $radius,
    string $scope,
    array $payload,
    array $recipient,
    array $event
  ): ?array {
    $identity = $recipient['identity'];
    $area = $recipient['area'];
    $now = time();
    // Per-recipient idempotency for caller-supplied event ids.
    if (!empty($event['dedupe'])) {
      $existing = $this->database->select('dc_actor_perception_events', 'e')
        ->fields('e')
        ->condition('campaign_id', $campaign_id)
        ->condition('event_id', $event_id)
        ->condition('recipient_perception_area_id', $identity['perception_area_id'])
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if (is_array($existing)) {
        return ['id' => (int) $existing['id'], 'event_id' => $event_id, 'actor_ref' => (string) $existing['recipient_actor_ref'], 'perception_area_id' => (string) $existing['recipient_perception_area_id'], 'duplicate' => TRUE];
      }
    }
    $sensed_snapshot = [
      'area_revision' => (int) ($area['revision'] ?? 1),
      'sensed_actors' => $area['sensed_actors'] ?? [],
      'sensed_objects' => $area['sensed_objects'] ?? [],
    ];
    $fields = [
      'event_id' => $event_id,
      'campaign_id' => $campaign_id,
      'perception_type' => $type,
      'source_type' => (string) ($event['source_type'] ?? 'actor'),
      'source_id' => (string) ($event['source_id'] ?? ''),
      'emitter_actor_ref' => (string) ($emitter_identity['actor_ref'] ?? ''),
      'emitter_campaign_character_id' => $emitter_identity['campaign_character_id'] ?? NULL,
      'origin_world_id' => $origin['world_id'] ?? NULL,
      'origin_level_id' => $origin['level_id'] ?? NULL,
      'origin_h3' => $origin['h3'] ?? $origin['h3_index'] ?? NULL,
      'origin_q' => $origin['q'] ?? $origin['origin_q'] ?? NULL,
      'origin_r' => $origin['r'] ?? $origin['origin_r'] ?? NULL,
      'origin_district_id' => $origin['district_id'] ?? NULL,
      'origin_room_id' => $origin['district_id'] ?? $origin['room_id'] ?? NULL,
      'channel' => $channel,
      'emission_radius_ft' => $radius,
      'delivery_scope' => $scope,
      'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      'recipient_actor_ref' => $identity['actor_ref'],
      'recipient_campaign_character_id' => $identity['campaign_character_id'],
      'recipient_perception_area_id' => $identity['perception_area_id'],
      'perceived_via' => (string) ($recipient['perceived_via'] ?? 'self'),
      'distance_ft' => $recipient['distance_ft'] ?? NULL,
      'sensed_snapshot' => json_encode($sensed_snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      'delivery_status' => 'delivered',
      'visibility' => (string) ($event['visibility'] ?? 'actor_private'),
      'world_time' => (string) ($event['world_time'] ?? ''),
      'storyline_id' => (string) ($event['storyline_id'] ?? ''),
      'template_id' => (string) ($event['template_id'] ?? ''),
      'template_version' => (string) ($event['template_version'] ?? ''),
      'template_contract_hash' => (string) ($event['template_contract_hash'] ?? ''),
      'contact_id' => (string) ($event['contact_id'] ?? ''),
      'created_at' => $now,
    ];
    try {
      $id = (int) $this->database->insert('dc_actor_perception_events')
        ->fields($fields)
        ->execute();
    }
    catch (\Throwable $e) {
      return NULL;
    }
    return [
      'id' => $id,
      'event_id' => $event_id,
      'actor_ref' => $identity['actor_ref'],
      'perception_area_id' => $identity['perception_area_id'],
      'perceived_via' => (string) ($recipient['perceived_via'] ?? 'self'),
    ];
  }

  /**
   * Upsert one actor perception area, bumping revision on meaningful change.
   */
  private function persistArea(int $campaign_id, array $area): array {
    $now = time();
    $signature = $this->areaSignature($area);
    $existing = $this->database->select('dc_actor_perception_areas', 'a')
      ->fields('a')
      ->condition('campaign_id', $campaign_id)
      ->condition('actor_ref', $area['actor_ref'])
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    $revision = 1;
    if (is_array($existing)) {
      $state = $this->decodeJson($existing['state_data'] ?? NULL);
      $previous_signature = is_array($state) ? (string) ($state['signature'] ?? '') : '';
      $revision = (int) $existing['revision'];
      if ($previous_signature !== '' && $previous_signature !== $signature) {
        $revision++;
      }
      elseif ($previous_signature === '') {
        $revision = max(1, $revision);
      }
    }
    $area['revision'] = $revision;
    $state = $area;
    $state['signature'] = $signature;
    $fields = [
      'campaign_id' => $campaign_id,
      'actor_ref' => $area['actor_ref'],
      'campaign_character_id' => $area['campaign_character_id'] ?? NULL,
      'actor_instance_id' => (string) ($area['actor_ref'] ?? ''),
      'actor_type' => (string) ($area['actor_type'] ?? 'pc'),
      'perception_area_id' => (string) $area['area_id'],
      'world_id' => (string) ($area['world_id'] ?? ''),
      'level_id' => (int) ($area['level_id'] ?? 0),
      'h3_index' => (string) ($area['h3_index'] ?? ''),
      'origin_q' => $area['origin_q'] ?? NULL,
      'origin_r' => $area['origin_r'] ?? NULL,
      'district_id' => (string) ($area['district_id'] ?? ''),
      'district_name' => (string) ($area['district_name'] ?? ''),
      'district_description' => (string) ($area['district_description'] ?? ''),
      'sensory_config' => json_encode($area['sensory_config'] ?? [], JSON_UNESCAPED_SLASHES),
      'hex_keys' => json_encode($area['hex_keys'] ?? [], JSON_UNESCAPED_SLASHES),
      'sensed_actors' => json_encode($area['sensed_actors'] ?? [], JSON_UNESCAPED_SLASHES),
      'sensed_objects' => json_encode($area['sensed_objects'] ?? [], JSON_UNESCAPED_SLASHES),
      'perception_narrative' => (string) ($area['perception_narrative'] ?? ''),
      'revision' => $revision,
      'state_data' => json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      'updated_at' => $now,
    ];
    if ($this->database->schema()->fieldExists('dc_actor_perception_areas', 'sight_hex_keys')) {
      $fields['sight_hex_keys'] = json_encode($area['sight_hex_keys'] ?? $area['hex_keys'] ?? [], JSON_UNESCAPED_SLASHES);
      $fields['hearing_hex_keys'] = json_encode($area['hearing_hex_keys'] ?? [], JSON_UNESCAPED_SLASHES);
      $fields['scent_hex_keys'] = json_encode($area['scent_hex_keys'] ?? [], JSON_UNESCAPED_SLASHES);
      $fields['barrier_hex_keys'] = json_encode($area['barrier_hex_keys'] ?? $area['barriers'] ?? $area['sight_barriers'] ?? [], JSON_UNESCAPED_SLASHES);
    }
    if (is_array($existing)) {
      $this->database->update('dc_actor_perception_areas')
        ->fields($fields)
        ->condition('id', (int) $existing['id'])
        ->execute();
    }
    else {
      $fields['created_at'] = $now;
      $this->database->insert('dc_actor_perception_areas')
        ->fields($fields)
        ->execute();
    }
    return $area;
  }

  /**
   * Load all campaign districts with decoded layouts.
   *
   * @return array<int, array>
   */
  private function loadCampaignDistricts(int $campaign_id): array {
    if (isset($this->districtCache[$campaign_id])) {
      return $this->districtCache[$campaign_id];
    }
    $districts = [];
    $rows = $this->database->select('dc_campaign_districts', 'd')
      ->fields('d')
      ->condition('campaign_id', $campaign_id)
      ->orderBy('id')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
      $row['layout'] = $this->decodeJson($row['layout_data'] ?? NULL) ?: [];
      $districts[] = $row;
    }
    return $this->districtCache[$campaign_id] = $districts;
  }

  private function areaSignature(array $area): string {
    return hash('sha256', json_encode([
      $area['origin'] ?? NULL,
      $area['sensed_actors'] ?? [],
      $area['sensed_objects'] ?? [],
      $area['district_description'] ?? '',
      $area['hex_keys'] ?? [],
      $area['sight_hex_keys'] ?? [],
      $area['hearing_hex_keys'] ?? [],
      $area['scent_hex_keys'] ?? [],
      $area['barriers'] ?? [],
      $area['perception_narrative'] ?? '',
    ]));
  }

  /**
   * @return array<string, array{revision:int,sensed_actors:array,sensed_objects:array}>
   */
  private function loadStoredPerceptionAreas(int $campaign_id): array {
    $areas = [];
    $rows = $this->database->select('dc_actor_perception_areas', 'a')
      ->fields('a', ['actor_ref', 'revision', 'sensed_actors', 'sensed_objects', 'state_data'])
      ->condition('campaign_id', $campaign_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
      $sensed_actors = $this->decodeJson($row['sensed_actors'] ?? NULL);
      $sensed_objects = $this->decodeJson($row['sensed_objects'] ?? NULL);
      $state = $this->decodeJson($row['state_data'] ?? NULL);
      if (isset($state['sensed_actors']) && is_array($state['sensed_actors'])) {
        $sensed_actors = $state['sensed_actors'];
      }
      if (isset($state['sensed_objects']) && is_array($state['sensed_objects'])) {
        $sensed_objects = $state['sensed_objects'];
      }
      $areas[(string) $row['actor_ref']] = [
        'revision' => (int) $row['revision'],
        'sensed_actors' => is_array($sensed_actors) ? $sensed_actors : [],
        'sensed_objects' => is_array($sensed_objects) ? $sensed_objects : [],
      ];
    }
    return $areas;
  }

  private function hasSensedSnapshotChanged(array $before, array $after): bool {
    return $this->sensedActorRefs($before) !== $this->sensedActorRefs($after)
      || $this->sensedObjectKeys($before) !== $this->sensedObjectKeys($after);
  }

  /**
   * @return array<int, string>
   */
  private function sensedActorRefs(array $area): array {
    $refs = [];
    foreach ((array) ($area['sensed_actors'] ?? []) as $actor) {
      if (is_array($actor)) {
        $ref = trim((string) ($actor['actor_ref'] ?? $actor['instance_id'] ?? $actor['campaign_character_id'] ?? ''));
        if ($ref !== '') {
          $refs[] = $ref;
        }
      }
      elseif (is_string($actor) && trim($actor) !== '') {
        $refs[] = trim($actor);
      }
    }
    $refs = array_values(array_unique($refs));
    sort($refs);
    return $refs;
  }

  /**
   * @return array<int, string>
   */
  private function sensedObjectKeys(array $area): array {
    $keys = [];
    foreach ((array) ($area['sensed_objects'] ?? []) as $object) {
      if (is_array($object)) {
        $key = trim((string) ($object['object_ref'] ?? $object['entity_ref'] ?? $object['id'] ?? $object['name'] ?? ''));
        if ($key !== '') {
          $keys[] = $key;
          continue;
        }
        $keys[] = (string) json_encode($object);
      }
      elseif (is_scalar($object)) {
        $keys[] = (string) $object;
      }
    }
    $keys = array_values(array_unique($keys));
    sort($keys);
    return $keys;
  }

  /**
   * Detect positioned encounter-capable NPCs that mutually sense a player actor.
   *
   * @return array<int, array<string, mixed>>
   */
  private function detectPerceptionActivations(int $campaign_id, array $areas, array $actors_by_ref): array {
    $activations = [];
    foreach ($areas as $ref => $area) {
      if (empty($area['positioned'])) {
        continue;
      }
      $npc = $actors_by_ref[$ref] ?? NULL;
      if (!is_array($npc) || !$this->isActivationCapableActor($npc)) {
        continue;
      }
      $district_id = trim((string) ($area['district_id'] ?? ''));
      if ($district_id === '') {
        continue;
      }
      foreach ((array) ($area['sensed_actors'] ?? []) as $sensed) {
        if (!is_array($sensed) || empty($sensed['detected'])) {
          continue;
        }
        $player_ref = trim((string) ($sensed['actor_ref'] ?? $sensed['instance_id'] ?? ''));
        if ($player_ref === '') {
          continue;
        }
        $player = $actors_by_ref[$player_ref] ?? NULL;
        if (!is_array($player) || !$this->isPlayerActor($player)) {
          continue;
        }
        $activations[] = [
          'activation_key' => sprintf('npc-perception-activation:%d:%s:%s:%s', $campaign_id, (string) $ref, $player_ref, $district_id),
          'campaign_id' => $campaign_id,
          'district_id' => $district_id,
          'room_id' => $district_id,
          'npc_actor_ref' => (string) $ref,
          'npc_campaign_character_id' => isset($npc['id']) ? (int) $npc['id'] : NULL,
          'npc_name' => (string) ($npc['name'] ?? ''),
          'npc_role' => $this->actorRole($npc),
          'player_actor_ref' => $player_ref,
          'player_campaign_character_id' => isset($player['id']) ? (int) $player['id'] : NULL,
          'origin' => [
            'world_id' => (string) ($area['world_id'] ?? ''),
            'level_id' => (int) ($area['level_id'] ?? 0),
            'h3_index' => (string) ($area['h3_index'] ?? ''),
            'q' => $area['origin_q'] ?? NULL,
            'r' => $area['origin_r'] ?? NULL,
          ],
          'activation_scope' => 'immediate',
          'dedupe' => TRUE,
        ];
      }
    }
    return $activations;
  }

  private function actorRole(array $actor): string {
    $role = strtolower(trim((string) ($actor['role'] ?? '')));
    $state = is_array($actor['state'] ?? NULL) ? $actor['state'] : $this->decodeJson($actor['state_data'] ?? NULL);
    $state_role = strtolower(trim((string) ($state['role'] ?? '')));
    if ($state_role !== '' && ($role === '' || $role === 'npc')) {
      return $state_role;
    }
    return $role;
  }

  private function isActivationCapableActor(array $actor): bool {
    $type = strtolower(trim((string) ($actor['type'] ?? $actor['actor_type'] ?? 'pc')));
    if ($type !== 'npc') {
      return FALSE;
    }
    $role = $this->actorRole($actor);
    if (in_array($role, ['encounter', 'hostile', 'enemy', 'combatant', 'monster'], TRUE)) {
      return TRUE;
    }
    if (in_array($role, ['quest_giver', 'player', 'ally', 'friendly', 'merchant', 'vendor'], TRUE)) {
      return FALSE;
    }
    $state = is_array($actor['state'] ?? NULL) ? $actor['state'] : $this->decodeJson($actor['state_data'] ?? NULL);
    $attitude = strtolower(trim((string) ($state['attitude'] ?? $state['disposition'] ?? $actor['attitude'] ?? '')));
    return in_array($attitude, [DispositionAuthorityContract::LABEL_HOSTILE, 'enemy', 'aggressive'], TRUE);
  }

  private function isPlayerActor(array $actor): bool {
    $type = strtolower(trim((string) ($actor['type'] ?? $actor['actor_type'] ?? 'pc')));
    if ($type === 'pc' || $type === 'player') {
      return TRUE;
    }
    $role = $this->actorRole($actor);
    return $role === 'player';
  }

  private function resolveActorRoomHint(array $actor): string {
    $state = $actor['state'] ?? NULL;
    if (!is_array($state)) {
      $state = $this->decodeJson($actor['state_data'] ?? NULL);
    }
    $placement = is_array($state['placement'] ?? NULL) ? $state['placement'] : [];
    $spawn = is_array($state['_spawn'] ?? NULL) ? $state['_spawn'] : [];
    foreach ([
      $spawn['room_id'] ?? NULL,
      $placement['room_id'] ?? NULL,
      $placement['district_id'] ?? NULL,
      $actor['room_id'] ?? NULL,
      $actor['district_id'] ?? NULL,
    ] as $hint) {
      $hint = trim((string) $hint);
      if ($hint !== '') {
        return $hint;
      }
    }
    return '';
  }

  private function resolveDistrictTuple(array $district): array {
    $layout = is_array($district['layout'] ?? NULL) ? $district['layout'] : [];
    $metadata = is_array($layout['metadata'] ?? NULL) ? $layout['metadata'] : [];
    $world = trim((string) ($layout['world_id'] ?? $metadata['world_id'] ?? ''));
    if ($world === '') {
      $contents = $this->decodeJson($district['contents_data'] ?? NULL);
      $world = trim((string) ($contents['world_id'] ?? $contents['district']['world_id'] ?? ''));
    }
    $level = $layout['level_id'] ?? $metadata['level_id'] ?? NULL;
    if ($level === NULL) {
      $contents = $this->decodeJson($district['contents_data'] ?? NULL);
      $level = $contents['level_id'] ?? $contents['district']['level_id'] ?? NULL;
    }
    if ($level !== NULL) {
      if (is_int($level)) {
        $level = $level;
      }
      elseif (is_numeric($level)) {
        $level = (int) $level;
      }
      else {
        $level = NULL;
      }
    }
    return [
      'world_id' => $world,
      'level_id' => $level,
    ];
  }

  private function findDistrict(array $districts, string $room_id): ?array {
    foreach ($districts as $district) {
      if ((string) $district['room_id'] === $room_id || (string) ($district['source_room_id'] ?? '') === $room_id) {
        return $district;
      }
    }
    return NULL;
  }

  private function defaultDeliveryScope(string $type): string {
    return match ($type) {
      'system', 'state_change' => 'actor',
      'narrative' => 'encounter',
      default => 'physical',
    };
  }

  private function defaultEmissionRadius(string $type, array $event): int {
    if (isset($event['emission_radius_ft'])) {
      return (int) $event['emission_radius_ft'];
    }
    if (isset($event['speech_range_ft'])) {
      return (int) $event['speech_range_ft'];
    }
    return match ($type) {
      'noise' => 25,
      'action' => 30,
      'chat' => 10,
      default => 0,
    };
  }

  private function speakerForRow(array $row): string {
    $payload = $this->decodeJson($row['payload'] ?? NULL) ?: [];
    if (!empty($payload['speaker'])) {
      return (string) $payload['speaker'];
    }
    if (($row['perception_type'] ?? '') === 'narrative') {
      return 'Narrator';
    }
    if (($row['perception_type'] ?? '') === 'system') {
      return 'System';
    }
    return (string) ($row['emitter_actor_ref'] ?? '');
  }

  private function decodeJson(mixed $value): array {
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
