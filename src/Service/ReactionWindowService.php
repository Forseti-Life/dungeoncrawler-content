<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Owns reaction-window state and actor-specific choice transitions.
 */
final class ReactionWindowService {

  public function __construct(
    protected readonly ?ProcessFlowStateStoreService $processFlowStateStore = NULL,
    protected readonly ?ReactionHandler $reactionHandler = NULL,
  ) {}

  /**
   * Detect and open a window from the canonical reaction trigger matcher.
   *
   * @param array<string, mixed> $game_state
   * @param array<string, mixed> $action
   *
   * @return array<string, mixed>|null
   */
  public function detectAndOpen(
    array &$game_state,
    int $encounter_id,
    int $triggering_participant_id,
    array $action,
    ?int $campaign_id = NULL
  ): ?array {
    if (!$this->reactionHandler) {
      throw new \RuntimeException('Reaction eligibility handler is unavailable.');
    }
    $options = $this->reactionHandler->checkForReactions(
      $encounter_id,
      $action,
      $triggering_participant_id
    );
    $eligible_by_actor = [];
    foreach ($options as $option) {
      if (!is_array($option)) {
        continue;
      }
      $actor_id = trim((string) (
        $option['participant_entity_id']
        ?? $option['participant_id']
        ?? ''
      ));
      if ($actor_id === '') {
        continue;
      }
      $eligible_by_actor[$actor_id][] = [
        'id' => (string) ($option['reaction_type'] ?? ''),
        'reaction_type' => (string) ($option['reaction_type'] ?? ''),
        'label' => (string) (
          $option['label']
          ?? ucwords(str_replace(
            ['-', '_'],
            ' ',
            (string) ($option['reaction_type'] ?? '')
          ))
        ),
        'trigger_match' => (array) ($option['trigger_match'] ?? []),
        'participant_id' => (int) ($option['participant_id'] ?? 0),
        'required_parameters' => (array) (
          $option['required_parameters'] ?? []
        ),
      ];
    }
    if ($eligible_by_actor === []) {
      return NULL;
    }
    return $this->open(
      $game_state,
      [
        'encounter_id' => $encounter_id,
        'triggering_participant_id' => $triggering_participant_id,
        'campaign_id' => $campaign_id,
        'action' => $action,
        'resume' => is_array($action['resume'] ?? NULL) ? $action['resume'] : NULL,
      ],
      $eligible_by_actor,
      $campaign_id
    );
  }

  /**
   * Open one window from context-sensitive eligibility results.
   *
   * @param array<string, mixed> $game_state
   * @param array<string, mixed> $trigger
   * @param array<string, array<int, array<string, mixed>>> $eligible_by_actor
   *
   * @return array<string, mixed>|null
   */
  public function open(
    array &$game_state,
    array $trigger,
    array $eligible_by_actor,
    ?int $campaign_id = NULL
  ): ?array {
    $window_id = trim((string) ($trigger['window_id'] ?? ''));
    if ($window_id === '') {
      $window_id = 'reaction-' . substr(sha1(json_encode($trigger, JSON_UNESCAPED_SLASHES) ?: ''), 0, 20);
    }
    $active = is_array($game_state['reaction_window'] ?? NULL)
      ? $game_state['reaction_window']
      : [];
    if (($active['status'] ?? '') === 'open') {
      throw new \RuntimeException('Encounter already has an open reaction window.');
    }

    $actors = [];
    foreach ($eligible_by_actor as $actor_id => $options) {
      $actor_id = trim((string) $actor_id);
      $normalized_options = [];
      $participant_id = 0;
      foreach (is_array($options) ? $options : [] as $option) {
        if (!is_array($option) || trim((string) ($option['id'] ?? '')) === '') {
          continue;
        }
        $normalized_options[] = [
          'id' => strtolower(trim((string) $option['id'])),
          'reaction_type' => strtolower(trim((string) ($option['reaction_type'] ?? $option['id']))),
          'label' => trim((string) ($option['label'] ?? $option['name'] ?? $option['id'])),
          'trigger_match' => array_values((array) ($option['trigger_match'] ?? [])),
          'required_parameters' => array_values((array) (
            $option['required_parameters'] ?? []
          )),
          'priority' => (int) ($option['priority'] ?? 0),
        ];
        $participant_id = max($participant_id, (int) ($option['participant_id'] ?? 0));
      }
      if ($actor_id !== '' && $normalized_options !== []) {
        $actors[$actor_id] = [
          'status' => 'pending',
          'options' => $normalized_options,
          'participant_id' => $participant_id,
          'decision' => NULL,
          'result' => NULL,
        ];
      }
    }
    if ($actors === []) {
      return NULL;
    }

    $window = [
      'contract' => 'reaction_window',
      'window_id' => $window_id,
      'status' => 'open',
      'opened_at' => gmdate('c'),
      'trigger' => $trigger,
      'actors' => $actors,
      'idempotency_key' => 'reaction-window:' . $window_id,
    ];
    $game_state['reaction_window'] = $window;
    $this->persistActorOptions((int) ($campaign_id ?? $game_state['campaign_id'] ?? 0), $window);
    return $window;
  }

  /**
   * Return one actor's open-window projection.
   *
   * @param array<string, mixed> $game_state
   *
   * @return array<string, mixed>|null
   */
  public function actorContext(array $game_state, string $actor_id): ?array {
    $window = $this->window($game_state);
    if ($window === NULL || ($window['status'] ?? '') !== 'open') {
      return NULL;
    }
    $actor = $window['actors'][$actor_id] ?? NULL;
    if (!is_array($actor) || ($actor['status'] ?? '') !== 'pending') {
      return NULL;
    }
    return [
      'window_id' => (string) $window['window_id'],
      'trigger' => is_array($window['trigger'] ?? NULL) ? $window['trigger'] : [],
      'status' => 'pending',
      'reaction_options' => array_values((array) ($actor['options'] ?? [])),
      'decline_available' => TRUE,
    ];
  }

  /**
   * Record react/decline for one actor without finalizing the trigger.
   *
   * @param array<string, mixed> $game_state
   *
   * @return array<string, mixed>
   */
  public function submitDecision(
    array &$game_state,
    string $window_id,
    string $actor_id,
    array $decision
  ): array {
    $window = $this->window($game_state);
    if ($window === NULL || (string) ($window['window_id'] ?? '') !== $window_id) {
      throw new \RuntimeException('Reaction window not found or stale.');
    }
    if (($window['status'] ?? '') !== 'open') {
      throw new \RuntimeException('Reaction window is closed.');
    }
    if (!isset($window['actors'][$actor_id])
      || ($window['actors'][$actor_id]['status'] ?? '') !== 'pending') {
      throw new \RuntimeException('Actor has no pending reaction decision in this window.');
    }

    $decline = !empty($decision['decline']);
    $choice_id = strtolower(trim((string) ($decision['choice_id'] ?? $decision['reaction_id'] ?? '')));
    if (!$decline) {
      $allowed = array_column((array) ($window['actors'][$actor_id]['options'] ?? []), 'id');
      if (!in_array($choice_id, $allowed, TRUE)) {
        throw new \RuntimeException('Reaction choice is not eligible for this actor and trigger.');
      }
    }

    $window['actors'][$actor_id]['decision'] = [
      'type' => $decline ? 'decline' : 'react',
      'choice_id' => $decline ? NULL : $choice_id,
      'parameters' => is_array($decision['parameters'] ?? NULL)
        ? $decision['parameters']
        : [],
      'recorded_at' => gmdate('c'),
    ];
    $window['actors'][$actor_id]['status'] = $decline ? 'declined' : 'reacted';
    if ($this->allActorsResolved($window)) {
      $window['status'] = 'ready_to_finalize';
    }
    $game_state['reaction_window'] = $window;
    $this->persistActorOptions((int) ($window['trigger']['campaign_id'] ?? 0), $window);
    return $window['actors'][$actor_id];
  }

  /**
   * Close a fully finalized window.
   *
   * @param array<string, mixed> $game_state
   */
  public function close(array &$game_state, string $window_id): void {
    $window = $this->window($game_state);
    if ($window === NULL || (string) ($window['window_id'] ?? '') !== $window_id) {
      throw new \RuntimeException('Reaction window not found or stale.');
    }
    if (($window['status'] ?? '') !== 'ready_to_finalize') {
      throw new \RuntimeException('Reaction window cannot close before all eligible actors resolve.');
    }
    $window['status'] = 'closed';
    $window['closed_at'] = gmdate('c');
    $game_state['reaction_window'] = $window;
    $this->persistActorOptions((int) ($window['trigger']['campaign_id'] ?? 0), $window);
  }

  /**
   * Resolve one reacted/declined decision and close a fully resolved window.
   *
   * @param array<string, mixed> $game_state
   *
   * @return array<string, mixed>|null
   */
  public function resolveDecision(
    array &$game_state,
    string $window_id,
    string $actor_id
  ): ?array {
    $window = $this->window($game_state);
    if ($window === NULL || (string) ($window['window_id'] ?? '') !== $window_id) {
      throw new \RuntimeException('Reaction window not found or stale.');
    }
    $actor = $window['actors'][$actor_id] ?? NULL;
    if (!is_array($actor)) {
      throw new \RuntimeException('Actor is not eligible for this reaction window.');
    }
    if (($actor['result'] ?? NULL) !== NULL) {
      return is_array($actor['result']) ? $actor['result'] : [];
    }
    $decision = is_array($actor['decision'] ?? NULL) ? $actor['decision'] : [];
    $result = [
      'type' => (string) ($decision['type'] ?? 'decline'),
      'choice_id' => $decision['choice_id'] ?? NULL,
    ];
    if (($decision['type'] ?? '') === 'react') {
      if (!$this->reactionHandler) {
        throw new \RuntimeException('Reaction execution handler is unavailable.');
      }
      $trigger_action = is_array($window['trigger']['action'] ?? NULL)
        ? $window['trigger']['action']
        : [];
      $reaction_parameters = is_array(
        $decision['parameters'] ?? NULL
      ) ? $decision['parameters'] : [];
      if ($reaction_parameters !== []) {
        $trigger_action['reaction_parameters'] = $reaction_parameters;
      }
      $result = $this->reactionHandler->executeReaction(
        (int) ($actor['participant_id'] ?? 0),
        (string) ($decision['choice_id'] ?? ''),
        $trigger_action,
        (int) ($window['trigger']['encounter_id'] ?? 0)
      );
    }
    $window['actors'][$actor_id]['result'] = $result;
    if ($this->allActorsResolved($window)) {
      $window['status'] = 'ready_to_finalize';
    }
    $game_state['reaction_window'] = $window;
    $this->persistActorOptions((int) ($window['trigger']['campaign_id'] ?? 0), $window);
    if (($window['status'] ?? '') === 'ready_to_finalize') {
      $this->close($game_state, $window_id);
    }
    return $result;
  }

  /**
   * Execute a canonical reaction outside a projected reaction window.
   */
  public function executeReaction(
    int $participant_id,
    string $reaction_type,
    array $trigger_action,
    int $encounter_id
  ): array {
    if (!$this->reactionHandler) {
      throw new \RuntimeException('Reaction execution handler is unavailable.');
    }
    return $this->reactionHandler->executeReaction(
      $participant_id,
      $reaction_type,
      $trigger_action,
      $encounter_id
    );
  }

  /**
   * @param array<string, mixed> $game_state
   *
   * @return array<string, mixed>|null
   */
  protected function window(array $game_state): ?array {
    return is_array($game_state['reaction_window'] ?? NULL)
      ? $game_state['reaction_window']
      : NULL;
  }

  protected function allActorsResolved(array $window): bool {
    foreach ((array) ($window['actors'] ?? []) as $actor) {
      if (($actor['status'] ?? '') === 'pending') {
        return FALSE;
      }
    }
    return TRUE;
  }

  protected function persistActorOptions(int $campaign_id, array $window): void {
    if ($campaign_id <= 0 || !$this->processFlowStateStore) {
      return;
    }
    foreach ((array) ($window['actors'] ?? []) as $actor_id => $actor) {
      $this->processFlowStateStore->storeLatestState(
        $campaign_id,
        (string) $actor_id,
        [
          'mode' => 'reaction_window',
          'window_id' => (string) ($window['window_id'] ?? ''),
          'status' => (string) ($actor['status'] ?? 'pending'),
          'eligible_reaction_ids' => array_column((array) ($actor['options'] ?? []), 'id'),
          'decline_available' => TRUE,
          'trigger' => (array) ($window['trigger'] ?? []),
        ],
        ['source_type' => 'reaction_window', 'source_id' => (string) ($window['window_id'] ?? '')]
      );
    }
  }

}
