<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Resolves mind-control effects into canonical actor-harness actions.
 */
class MindControlSubsystemService {

  public const COMMANDS = [
    'approach' => ['stride'],
    'flee' => ['stride'],
    'release' => ['release'],
    'drop_prone' => ['drop_prone'],
    'stand' => ['hold_position'],
  ];

  public function __construct(
    private readonly EffectLifecycleService $effects,
    private readonly ?EncounterStateService $encounterState = NULL
  ) {}

  /**
   * @return array<string,mixed>|null
   */
  public function activeDirective(string $actor_id): ?array {
    $directives = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $actor_id
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      $directive = match (strtolower((string) ($payload['kind'] ?? ''))) {
        'mind_control_action' => $this->normalizeCommandDirective(
          $instance,
          $payload
        ),
        'inventory_gift_compulsion' => [
          'definition_id' => (string) (
            $instance['definition_id'] ?? 'spell-charitable-urge'
          ),
          'allowed_actions' => ['gift_item'],
          'required_actions' => max(1, (int) (
            $payload['required_actions'] ?? 1
          )),
          'remaining_actions' => max(1, (int) (
            $payload['remaining_actions']
            ?? $payload['required_actions']
            ?? 1
          )),
          'forced_parameters' => [],
          'repeat_each_turn' => !empty(
            $payload['repeat_each_turn']
          ),
          'blocks_delay' => TRUE,
          'blocks_reactions' => TRUE,
          'instance_id' => (int) ($instance['id'] ?? 0),
        ],
        'treasure_focus_compulsion' => [
          'definition_id' => (string) (
            $instance['definition_id'] ?? 'spell-treasure-focus'
          ),
          'allowed_actions' => ['stride', 'interact', 'talk'],
          'required_actions' => 0,
          'remaining_actions' => 0,
          'forced_parameters' => [
            'required_target_hex' => (array) (
              $payload['treasure_hex'] ?? []
            ),
          ],
          'blocks_delay' => TRUE,
          'blocks_reactions' => TRUE,
          'instance_id' => (int) ($instance['id'] ?? 0),
        ],
        default => NULL,
      };
      if (is_array($directive)) {
        $directives[] = $directive;
      }
    }
    if (count($directives) > 1) {
      throw new \RuntimeException(
        "Actor '{$actor_id}' has multiple active mind-control directives."
      );
    }
    return $directives[0] ?? NULL;
  }

  /**
   * @return array{valid:bool,error:?string,directive:?array}
   */
  public function validateIntent(
    string $actor_id,
    string $action_type,
    array $params,
    array $context = []
  ): array {
    $directive = $this->activeDirective($actor_id);
    if ($directive === NULL) {
      return ['valid' => TRUE, 'error' => NULL, 'directive' => NULL];
    }
    $action_type = strtolower(trim($action_type));
    if (!in_array(
      $action_type,
      (array) ($directive['allowed_actions'] ?? []),
      TRUE
    )) {
      return [
        'valid' => FALSE,
        'error' => 'Mind control requires one of: ' . implode(
          ', ',
          (array) ($directive['allowed_actions'] ?? [])
        ) . '.',
        'directive' => $directive,
      ];
    }
    foreach ((array) ($directive['forced_parameters'] ?? []) as $key => $value) {
      if (str_starts_with((string) $key, 'required_')) {
        continue;
      }
      if (array_key_exists($key, $params)
        && $params[$key] !== $value) {
        return [
          'valid' => FALSE,
          'error' => "Mind control requires {$key}={$value}.",
          'directive' => $directive,
        ];
      }
    }
    $required_hex = $directive['forced_parameters']['required_target_hex']
      ?? NULL;
    if (is_array($required_hex)) {
      $actual_hex = $params['to_hex'] ?? $params['target_hex'] ?? NULL;
      if (!is_array($actual_hex)
        || (int) ($actual_hex['q'] ?? PHP_INT_MIN)
          !== (int) ($required_hex['q'] ?? PHP_INT_MIN)
        || (int) ($actual_hex['r'] ?? PHP_INT_MIN)
          !== (int) ($required_hex['r'] ?? PHP_INT_MIN)) {
        return [
          'valid' => FALSE,
          'error' => 'Mind control requires movement or interaction at the commanded hex.',
          'directive' => $directive,
        ];
      }
    }
    $relation = (string) (
      $directive['forced_parameters']['movement_relation'] ?? ''
    );
    $movement_target_ref = (string) (
      $directive['forced_parameters']['movement_target_ref'] ?? ''
    );
    if ($action_type === 'stride'
      && $relation !== ''
      && is_numeric($context['encounter_id'] ?? NULL)
      && $this->encounterState !== NULL) {
      $encounter = $this->encounterState->tryGetState(
        (int) $context['encounter_id']
      );
      $by_ref = [];
      foreach ((array) ($encounter['participants'] ?? []) as $participant) {
        if (is_array($participant)) {
          $by_ref[(string) (
            $participant['entity_id'] ?? $participant['id'] ?? ''
          )] = $participant;
        }
      }
      $actor = $by_ref[$actor_id] ?? NULL;
      $movement_target = $by_ref[$movement_target_ref] ?? NULL;
      $to_hex = $params['to_hex'] ?? NULL;
      if (!is_array($actor)
        || !is_array($movement_target)
        || !is_array($to_hex)) {
        return [
          'valid' => FALSE,
          'error' => 'Commanded movement requires a canonical destination.',
          'directive' => $directive,
        ];
      }
      $source_h3 = strtolower(trim((string) ($actor['position_h3'] ?? '')));
      $target_h3 = strtolower(trim((string) ($movement_target['position_h3'] ?? '')));
      $to_h3 = strtolower(trim((string) (
        $to_hex['h3_index_res14']
        ?? $to_hex['h3_index']
        ?? $to_hex['target_h3']
        ?? ''
      )));
      if ($source_h3 === '' || $target_h3 === '' || $to_h3 === '') {
        throw new \RuntimeException('Mind-control movement requires source, target, and destination H3 positions.');
      }
      $old_distance = H3SpatialHelper::h3GridDistance($source_h3, $target_h3);
      $new_distance = H3SpatialHelper::h3GridDistance($to_h3, $target_h3);
      if (($relation === 'toward_source'
          && $new_distance >= $old_distance)
        || ($relation === 'away_from_source'
          && $new_distance <= $old_distance)) {
        return [
          'valid' => FALSE,
          'error' => 'Movement does not obey the commanded direction.',
          'directive' => $directive,
        ];
      }
    }
    return ['valid' => TRUE, 'error' => NULL, 'directive' => $directive];
  }

  public function completeAction(string $actor_id): ?array {
    $directive = $this->activeDirective($actor_id);
    if ($directive === NULL
      || (int) ($directive['required_actions'] ?? 0) === 0) {
      return $directive;
    }
    $instance_id = (int) ($directive['instance_id'] ?? 0);
    $remaining = max(
      0,
      (int) ($directive['remaining_actions'] ?? 0) - 1
    );
    if ($instance_id <= 0) {
      throw new \RuntimeException(
        "Mind-control directive for '{$actor_id}' has no effect instance."
      );
    }
    if ($remaining === 0 && empty($directive['repeat_each_turn'])) {
      $this->effects->consumeTargetEffect($instance_id);
      $directive['remaining_actions'] = 0;
      $directive['completed'] = TRUE;
      return $directive;
    }
    if ($remaining === 0) {
      $updated = $this->effects->setTargetEffectPayloadNumber(
        'participant',
        $actor_id,
        (string) $directive['definition_id'],
        'remaining_actions',
        0
      );
      $directive['remaining_actions'] = 0;
      $directive['completed'] = TRUE;
      $directive['next_turn_repeat'] = TRUE;
      return $directive;
    }
    $updated = $this->effects->incrementTargetEffectPayloadNumber(
      'participant',
      $actor_id,
      (string) $directive['definition_id'],
      'remaining_actions',
      -1
    );
    $directive['remaining_actions'] = (int) (
      $updated['value_payload']['remaining_actions'] ?? $remaining
    );
    $directive['completed'] = FALSE;
    return $directive;
  }

  public function startTurn(string $actor_id): ?array {
    $directive = $this->activeDirective($actor_id);
    if ($directive === NULL
      || empty($directive['repeat_each_turn'])
      || (int) ($directive['remaining_actions'] ?? 0) > 0) {
      return $directive;
    }
    return $this->effects->setTargetEffectPayloadNumber(
      'participant',
      $actor_id,
      (string) $directive['definition_id'],
      'remaining_actions',
      max(1, (int) ($directive['required_actions'] ?? 1))
    );
  }

  private function normalizeCommandDirective(
    array $instance,
    array $payload
  ): array {
    $command = strtolower(trim((string) ($payload['command'] ?? '')));
    $allowed_actions = array_values(array_filter(array_map(
      'strval',
      (array) ($payload['allowed_actions'] ?? [])
    )));
    if ($command === '' && $allowed_actions === []) {
      throw new \UnexpectedValueException(
        'Mind-control directive requires a command or allowed actions.'
      );
    }
    if ($command !== '' && !isset(self::COMMANDS[$command])) {
      throw new \UnexpectedValueException(
        "Unsupported mind-control command '{$command}'."
      );
    }
    $required = max(0, (int) ($payload['required_actions'] ?? 1));
    return [
      'definition_id' => (string) (
        $instance['definition_id'] ?? 'spell-command'
      ),
      'command' => $command,
      'allowed_actions' => $command !== ''
        ? self::COMMANDS[$command]
        : $allowed_actions,
      'required_actions' => $required,
      'remaining_actions' => max(
        0,
        (int) ($payload['remaining_actions'] ?? $required)
      ),
      'forced_parameters' => array_replace(
        (array) ($payload['forced_parameters'] ?? []),
        array_filter([
          'required_target_hex' => $payload['required_target_hex']
            ?? NULL,
        ], static fn(mixed $value): bool => $value !== NULL),
        in_array($command, ['approach', 'flee'], TRUE)
          ? ['movement_relation' => $command === 'approach'
            ? 'toward_source'
            : 'away_from_source',
            'movement_target_ref' => (string) (
              $instance['source_id'] ?? ''
            )]
          : []
      ),
      'blocks_delay' => (bool) (
        $payload['blocks_delay'] ?? TRUE
      ),
      'blocks_reactions' => (bool) (
        $payload['blocks_reactions'] ?? TRUE
      ),
      'repeat_each_turn' => !empty($payload['repeat_each_turn']),
      'instance_id' => (int) ($instance['id'] ?? 0),
    ];
  }

  private function hexDistance(array $a, array $b): int {
    $dq = (int) $a['q'] - (int) $b['q'];
    $dr = (int) $a['r'] - (int) $b['r'];
    return (int) max(
      abs($dq),
      abs($dr),
      abs($dq + $dr)
    );
  }

}
