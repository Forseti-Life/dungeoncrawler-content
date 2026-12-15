<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Emits actor-runtime LangGraph requests from authoritative game events.
 */
class ActorLangGraphRuntimeRequestService {

  private const LANGGRAPH_REQUIRED_ACTOR_ID = 'northpole_invisible_imp';
  private const LANGGRAPH_REQUIRED_PARTNER_ID = 'northpole_snow_elf_north';

  public function __construct(
    protected readonly Connection $database,
    protected readonly ?object $controlPlaneArtifacts = NULL,
    protected readonly ?object $processFlowRegistry = NULL,
  ) {}

  /**
   * Queue one observer request for a completed player/NPC chat exchange.
   *
   * @return array<int, array<string, mixed>>
   *   Submitted request records.
   */
  public function enqueueCompletedRoomExchange(
    int $campaign_id,
    string $room_id,
    string $speaker_actor_id,
    ?string $target_actor_id,
    array $event
  ): array {
    if ($campaign_id <= 0 || trim($room_id) === '' || trim($speaker_actor_id) === '') {
      throw new \InvalidArgumentException('actor_runtime_room_exchange_context_invalid');
    }
    $event_id = trim((string) ($event['event_id'] ?? ''));
    if ($event_id === '') {
      $event_id = 'room-exchange-' . sha1((string) json_encode([
        'campaign_id' => $campaign_id,
        'room_id' => $room_id,
        'speaker_actor_id' => $speaker_actor_id,
        'target_actor_id' => $target_actor_id,
        'event' => $event,
      ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    $actor_rows = $this->loadActorPayloadRows($campaign_id, $room_id);
    $runtime_available = $this->runtimeControlPlaneAvailable();
    $speaker_refs = [strtolower(trim($speaker_actor_id))];
    foreach ($actor_rows as $actor_row) {
      $actor_row = is_object($actor_row) ? get_object_vars($actor_row) : $actor_row;
      if (
        is_array($actor_row)
        && trim((string) ($actor_row['actor_instance_id'] ?? '')) === trim($speaker_actor_id)
      ) {
        $speaker_payload = json_decode((string) ($actor_row['entity_payload'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
        if (!is_array($speaker_payload)) {
          throw new \RuntimeException('actor_runtime_speaker_row_invalid:' . $speaker_actor_id);
        }
        $speaker_refs = array_merge($speaker_refs, $this->extractActorRefs($speaker_payload));
      }
    }
    $speaker_refs = array_values(array_unique(array_filter($speaker_refs)));
    if (!$runtime_available) {
      foreach ($actor_rows as $actor_row) {
        $actor_row = is_object($actor_row) ? get_object_vars($actor_row) : $actor_row;
        $payload = is_array($actor_row)
          ? json_decode((string) ($actor_row['entity_payload'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR)
          : [];
        if (
          in_array(self::LANGGRAPH_REQUIRED_PARTNER_ID, $speaker_refs, TRUE)
          && is_array($payload)
          && $this->containsActorRef($payload, self::LANGGRAPH_REQUIRED_ACTOR_ID)
        ) {
          throw new \RuntimeException('actor_runtime_control_plane_unavailable:northpole_invisible_imp');
        }
      }
      return [];
    }
    $flow = $this->processFlowRegistry->getFlow('actor_runtime_flow');
    if (!is_array($flow)) {
      throw new \RuntimeException('actor_runtime_flow_not_registered');
    }
    $requests = [];
    foreach ($this->observerBindings($speaker_refs) as $binding) {
      $observer_id = trim((string) ($binding['scope_id'] ?? ''));
      if ($observer_id === '') {
        continue;
      }
      foreach ($actor_rows as $row) {
        $row = is_object($row) ? get_object_vars($row) : $row;
        if (!is_array($row)) {
          throw new \RuntimeException('actor_runtime_observer_row_invalid:' . $observer_id);
        }
        $payload = json_decode((string) ($row['entity_payload'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload) || !$this->containsActorRef($payload, $observer_id)) {
          continue;
        }
        $actor_instance_id = trim((string) ($row['actor_instance_id'] ?? ''));
        if ($actor_instance_id === '') {
          throw new \RuntimeException('actor_runtime_observer_instance_missing:' . $observer_id);
        }
        $sensory_scope = is_array($event['sensory_scope'] ?? NULL)
          ? $event['sensory_scope']
          : [];
        $audience = is_array($sensory_scope['audience_actor_ids'] ?? NULL)
          ? array_map('strval', $sensory_scope['audience_actor_ids'])
          : [];
        if ($audience !== [] && !in_array($actor_instance_id, $audience, TRUE)) {
          continue;
        }
        $requests[] = $this->controlPlaneArtifacts->submitRuntimeRequest(
          $flow,
          'actor-room-exchange',
          'actor-runtime',
          [
            'campaign_id' => $campaign_id,
            'actor_id' => $actor_instance_id,
            'room_id' => $room_id,
            'event_id' => $event_id,
            'event_type' => 'room_chat_completed_exchange',
            'event_cursor' => (int) ($event['event_cursor'] ?? 0),
            'reason' => 'completed room chat exchange observed by bound actor',
            'parameters' => [
              'event_id' => $event_id,
              'actor_id' => (string) (
                (is_array($binding['parameters'] ?? NULL)
                  ? ($binding['parameters']['partner_actor_id'] ?? $speaker_actor_id)
                  : $speaker_actor_id)
              ),
              'target_actor_id' => $target_actor_id,
              'completed' => TRUE,
              'message_type' => (string) ($event['message_type'] ?? 'room'),
            ],
          ]
        );
      }
    }
    return $requests;
  }

  /**
   * Queue one bound actor workflow evaluation for an initiative turn.
   *
   * @return array<int, array<string, mixed>>
   *   Submitted request records.
   */
  public function enqueueEncounterTurn(
    int $campaign_id,
    int $encounter_id,
    string $room_id,
    string $actor_instance_id,
    int $round,
    int $turn_index
  ): array {
    if ($campaign_id <= 0 || $encounter_id <= 0 || trim($actor_instance_id) === '') {
      throw new \InvalidArgumentException('actor_runtime_encounter_turn_context_invalid');
    }
    $rows = $this->loadActorPayloadRows($campaign_id, NULL, $actor_instance_id);
    $row = $rows[0] ?? NULL;
    if (!is_array($row)) {
      throw new \RuntimeException('actor_runtime_actor_not_found:' . $actor_instance_id);
    }
    $payload = json_decode((string) ($row['entity_payload'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) {
      throw new \RuntimeException('actor_runtime_actor_payload_invalid:' . $actor_instance_id);
    }
    if (!$this->runtimeControlPlaneAvailable()) {
      if ($this->containsActorRef($payload, self::LANGGRAPH_REQUIRED_ACTOR_ID)) {
        throw new \RuntimeException('actor_runtime_control_plane_unavailable:northpole_invisible_imp');
      }
      return [];
    }
    $flow = $this->processFlowRegistry->getFlow('actor_runtime_flow');
    if (!is_array($flow)) {
      throw new \RuntimeException('actor_runtime_flow_not_registered');
    }
    if (!$this->hasActorBinding($payload)) {
      return [];
    }

    $event_id = 'encounter-turn-' . sha1((string) json_encode([
      'campaign_id' => $campaign_id,
      'encounter_id' => $encounter_id,
      'round' => $round,
      'turn_index' => $turn_index,
      'actor_instance_id' => $actor_instance_id,
    ], JSON_UNESCAPED_SLASHES));
    return [
      $this->controlPlaneArtifacts->submitRuntimeRequest(
        $flow,
        'actor-initiative-turn',
        'actor-runtime',
        [
          'campaign_id' => $campaign_id,
          'actor_id' => $actor_instance_id,
          'room_id' => $room_id,
          'event_id' => $event_id,
          'event_type' => 'encounter_initiative_turn',
          'event_cursor' => max(0, $turn_index),
          'reason' => 'bound actor reached its initiative turn',
          'parameters' => [
            'event_id' => $event_id,
            'encounter_id' => $encounter_id,
            'round' => $round,
            'turn_index' => $turn_index,
            'actor_id' => $actor_instance_id,
            'completed' => TRUE,
          ],
        ]
      ),
    ];
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  private function loadActorPayloadRows(
    int $campaign_id,
    ?string $room_id,
    ?string $actor_instance_id = NULL,
  ): array {
    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', [
        'instance_id', 'position_h3', 'position_world_id',
        'position_level_id', 'state_data',
      ])
      ->condition('campaign_id', $campaign_id)
      ->condition('is_active', 1);
    if ($actor_instance_id !== NULL) {
      $query->condition('instance_id', $actor_instance_id);
    }
    $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $resolver = new NativeRoomPositionResolver($this->database);
    $payloads = [];
    foreach ($rows as $row) {
      $h3 = trim((string) ($row['position_h3'] ?? ''));
      $world_id = trim((string) ($row['position_world_id'] ?? ''));
      if ($room_id !== NULL) {
        if ($h3 === '' || $world_id === '') {
          continue;
        }
        $position = $resolver->findTuple(
          $campaign_id,
          $world_id,
          (int) ($row['position_level_id'] ?? 0),
          $h3,
        );
        if (!is_array($position) || (string) $position['room_id'] !== $room_id) {
          continue;
        }
      }
      $payloads[] = [
        'actor_instance_id' => (string) ($row['instance_id'] ?? ''),
        'entity_payload' => (string) ($row['state_data'] ?? '{}'),
      ];
    }
    return $payloads;
  }

  /**
   * @return array<int, array<string, mixed>>
   *   Actor bindings observing the completed speaker exchange.
   */
  protected function observerBindings(array $speaker_refs): array {
    $matches = [];
    foreach ($this->processFlowRegistry->allFlows() as $flow) {
      foreach ((array) ($flow['workflow_bindings'] ?? []) as $binding) {
        if (!is_array($binding) || ($binding['scope'] ?? '') !== 'actor' || empty($binding['enabled'])) {
          continue;
        }
        $parameters = is_array($binding['parameters'] ?? NULL) ? $binding['parameters'] : [];
        if (in_array(
          strtolower(trim((string) ($parameters['partner_actor_id'] ?? ''))),
          $speaker_refs,
          TRUE
        )) {
          $matches[] = $binding;
        }
      }
    }
    return $matches;
  }

  /**
   * Verify that the canonical LangGraph control-plane services are available.
   */
  protected function runtimeControlPlaneAvailable(): bool {
    return is_object($this->controlPlaneArtifacts)
      && method_exists($this->controlPlaneArtifacts, 'submitRuntimeRequest')
      && is_object($this->processFlowRegistry)
      && method_exists($this->processFlowRegistry, 'getFlow')
      && method_exists($this->processFlowRegistry, 'allFlows');
  }

  /**
   * Determine whether an actor payload has a registered actor binding.
   */
  protected function hasActorBinding(array $payload): bool {
    foreach ($this->processFlowRegistry->allFlows() as $flow) {
      foreach ((array) ($flow['workflow_bindings'] ?? []) as $binding) {
        if (
          is_array($binding)
          && ($binding['scope'] ?? '') === 'actor'
          && !empty($binding['enabled'])
          && $this->containsActorRef($payload, (string) ($binding['scope_id'] ?? ''))
        ) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Extract stable canonical and runtime actor refs from one payload.
   *
   * @return array<int, string>
   */
  protected function extractActorRefs(array $payload): array {
    $refs = [];
    foreach ($payload as $key => $value) {
      $normalized_key = strtolower(trim((string) $key));
      if (
        in_array($normalized_key, [
          'content_id',
          'canonical_actor_id',
          'source_canonical_actor_id',
          'actor_id',
          'entity_instance_id',
          'actor_instance_id',
        ], TRUE)
        && is_scalar($value)
      ) {
        $ref = strtolower(trim((string) $value));
        if ($ref !== '') {
          $refs[] = $ref;
        }
      }
      if (is_array($value)) {
        $refs = array_merge($refs, $this->extractActorRefs($value));
      }
    }
    return array_values(array_unique($refs));
  }

  /**
   * Detect an actor canonical reference in a runtime payload.
   */
  protected function containsActorRef(array $payload, string $expected): bool {
    $expected = strtolower(trim($expected));
    foreach ($payload as $key => $value) {
      $normalized_key = strtolower(trim((string) $key));
      if (
        in_array($normalized_key, [
          'content_id',
          'canonical_actor_id',
          'source_canonical_actor_id',
          'actor_id',
          'entity_ref',
        ], TRUE)
        && is_scalar($value)
        && strtolower(trim((string) $value)) === $expected
      ) {
        return TRUE;
      }
      if (is_array($value) && $this->containsActorRef($value, $expected)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
