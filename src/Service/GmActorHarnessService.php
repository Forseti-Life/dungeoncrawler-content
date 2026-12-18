<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessInterface;
use Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService;

/**
 * Entry harness for privileged GM actor orchestration.
 */
class GmActorHarnessService implements AgentHarnessInterface {

  protected const HARNESS_CONTRACT_VERSION = 'gm-actor-harness-v1';

  protected GmActorRuntimeService $runtime;
  protected GmToolExecutionService $toolExecution;
  protected AgentHarnessManagementService $harnessManagement;

  public function __construct(
    GmActorRuntimeService $runtime,
    GmToolExecutionService $tool_execution,
    ?AgentHarnessManagementService $harness_management = NULL,
  ) {
    $this->runtime = $runtime;
    $this->toolExecution = $tool_execution;
    $this->harnessManagement = $harness_management ?? new AgentHarnessManagementService();
  }

  /**
   * {@inheritdoc}
   */
  public function agentId(): string {
    return 'runtime_gm_actor';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Runtime GM Actor Harness';
  }

  /**
   * {@inheritdoc}
   */
  public function scope(): string {
    return AgentHarnessInterface::SCOPE_CAMPAIGN_ROOM;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultExecutionProfile(): string {
    return AgentHarnessManagementService::PROFILE_RUNTIME_DIALOGUE;
  }

  /**
   * {@inheritdoc}
   */
  public function listAgentTools(string $profile = 'default'): array {
    return $this->listTools();
  }

  /**
   * {@inheritdoc}
   */
  public function describeToolCall(string $tool_name, array $arguments = []): array {
    return $this->harnessManagement->describeToolCall($tool_name, $arguments);
  }

  /**
   * Execute one player-room-chat turn routed through the GM actor runtime.
   */
  public function handlePlayerRoomChat(
    int $campaign_id,
    string $room_id,
    string $actor_id,
    int $character_id,
    string $message,
    bool $suppress_gm = FALSE,
    string $speaker = '',
    array $route = [],
    array $options = []
  ): array {
    $overall_started_at = hrtime(true);
    $result = $this->runtime->handlePlayerRoomChat(
      $campaign_id,
      $room_id,
      $actor_id,
      $character_id,
      $message,
      $suppress_gm,
      $speaker,
      $route,
      $options
    );
    $result['gm_actor_harness'] = [
      'contract_version' => self::HARNESS_CONTRACT_VERSION,
      'runtime_contract_version' => 'gm-actor-runtime-v1',
    ];
    $timing = is_array($result['invocation_timing'] ?? NULL) ? $result['invocation_timing'] : [];
    $timing['gm_actor_harness'] = [
      'total_ms' => round((hrtime(true) - $overall_started_at) / 1000000, 2),
      'stages_ms' => [
        'runtime_handle_player_room_chat_ms' => round((hrtime(true) - $overall_started_at) / 1000000, 2),
      ],
    ];
    $result['invocation_timing'] = $timing;

    return $result;
  }

  /**
   * Execute one privileged GM tool call.
   */
  public function runTool(string $tool, array $payload, array $context = []): array {
    $tool_call_status = $this->describeToolCall($tool, $payload);
    if ($tool === AgentHarnessManagementService::TOOL_SUBMIT_BACKLOG_SUGGESTION) {
      $result = $this->harnessManagement->submitBacklogSuggestion($payload, [
        'agent_id' => $this->agentId(),
        'campaign_id' => (int) ($payload['campaign_id'] ?? $context['campaign_id'] ?? 0),
        'room_id' => (string) ($payload['room_id'] ?? $context['room_id'] ?? ''),
      ]);
      $result['contract_version'] = GmToolExecutionService::TOOL_CONTRACT_VERSION;
      $result['harness_contract_version'] = self::HARNESS_CONTRACT_VERSION;
      $result['tool_calls'] = [$tool_call_status];
      return $result;
    }

    $result = $this->toolExecution->execute($tool, $payload, $context);
    if (!is_array($result)) {
      throw new \RuntimeException('GM tool execution returned invalid result payload.');
    }
    $result['harness_contract_version'] = self::HARNESS_CONTRACT_VERSION;
    $result['tool_calls'] = [$tool_call_status];

    return $result;
  }

  /**
   * List canonical GM tool capabilities.
   */
  public function listTools(): array {
    return [
      'contract_version' => GmToolExecutionService::TOOL_CONTRACT_VERSION,
      'tools' => $this->toolExecution->listTools(),
    ];
  }

  /**
   * Replay one or more GM actor room-chat turns using a stable payload.
   */
  public function replayRoomChat(array $payload, int $iterations = 1): array {
    $iterations = max(1, $iterations);
    if ($iterations > AgentHarnessManagementService::MAX_PROCESSED_LOOP_COUNT) {
      throw new \InvalidArgumentException('gm_actor_replay_iteration_limit_exceeded');
    }
    $required = ['campaign_id', 'room_id', 'actor_id', 'character_id', 'message'];
    foreach ($required as $key) {
      if (!array_key_exists($key, $payload)) {
        throw new \InvalidArgumentException(sprintf('Replay payload missing required key: %s', $key), 400);
      }
    }

    $results = [];
    for ($index = 0; $index < $iterations; $index++) {
      $results[] = $this->handlePlayerRoomChat(
        (int) $payload['campaign_id'],
        (string) $payload['room_id'],
        (string) $payload['actor_id'],
        (int) $payload['character_id'],
        (string) $payload['message'],
        !empty($payload['suppress_gm']),
        (string) ($payload['speaker'] ?? ''),
        is_array($payload['route'] ?? NULL) ? $payload['route'] : [],
        is_array($payload['options'] ?? NULL) ? $payload['options'] : []
      );
    }

    return [
      'contract_version' => self::HARNESS_CONTRACT_VERSION,
      'iterations' => $iterations,
      'results' => $results,
    ];
  }

}
