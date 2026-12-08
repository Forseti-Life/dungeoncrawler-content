<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Canonical effect-instance lifecycle persistence for actor-scoped effects.
 */
class EffectInstanceService {

  protected Connection $database;
  protected EffectDefinitionRegistryService $definitionRegistry;

  public function __construct(
    Connection $database,
    EffectDefinitionRegistryService $definition_registry
  ) {
    $this->database = $database;
    $this->definitionRegistry = $definition_registry;
  }

  /**
   * Returns true when canonical effect-instance storage exists.
   */
  public function hasStorage(): bool {
    return $this->database->schema()->tableExists('dc_effect_instances');
  }

  /**
   * Returns true when a canonical effect definition exists.
   */
  public function hasDefinition(string $definition_id): bool {
    return $this->definitionRegistry->hasDefinition($definition_id);
  }

  /**
   * Returns true when a definition is owned by effect-instance lifecycle rows.
   */
  public function isInstanceManagedDefinition(string $definition_id): bool {
    return $this->definitionRegistry->isInstanceManagedDefinition($definition_id);
  }

  /**
   * Creates or refreshes an actor-scoped canonical effect instance.
   */
  public function upsertPersistentActorEffectInstance(
    string $character_id,
    ?int $campaign_id,
    ?string $instance_id,
    string $definition_id,
    array $source = [],
    array $metadata = [],
  ): array {
    $character_id = trim($character_id);
    if ($character_id === '') {
      throw new \InvalidArgumentException('Effect instance upsert requires a non-empty character id.');
    }
    if (!$this->hasStorage()) {
      throw new \RuntimeException('Canonical effect instance storage missing: dc_effect_instances.');
    }

    $definition = $this->definitionRegistry->getDefinition($definition_id);
    if (!is_array($definition)) {
      throw new \InvalidArgumentException(sprintf('Unknown effect definition: %s', $definition_id));
    }

    $definition_id = strtolower(trim((string) ($definition['definition_id'] ?? $definition_id)));
    $scope_key = $this->buildActorScopeKey($character_id, $campaign_id, $instance_id, $definition_id);
    $now = time();

    $existing = $this->database->select('dc_effect_instances', 'ei')
      ->fields('ei', ['id', 'effect_instance_id'])
      ->condition('scope_key', $scope_key)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc() ?: NULL;

    $payload = [
      'scope_key' => $scope_key,
      'definition_id' => $definition_id,
      'character_id' => $character_id,
      'campaign_id' => $campaign_id,
      'instance_id' => $this->normalizeNullableString($instance_id),
      'source_type' => (string) ($source['type'] ?? 'system'),
      'source_id' => (string) ($source['id'] ?? $definition_id),
      'source_scope' => (string) ($source['scope'] ?? 'actor'),
      'target_scope_type' => 'actor',
      'target_scope_id' => $this->buildActorTargetScopeId($character_id, $instance_id),
      'target_subscope' => (string) ($definition['condition_code'] ?? $definition_id),
      'phase_scope' => (string) ($definition['phase_scope'] ?? 'persistent-sheet'),
      'stacking_type' => (string) ($definition['stacking_type'] ?? 'untyped'),
      'value_payload_json' => json_encode(
        ['impacts' => is_array($definition['impacts'] ?? NULL) ? $definition['impacts'] : []],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
      ),
      'application_policy_json' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'expiration_policy_json' => json_encode(
        is_array($definition['expiration_policy'] ?? NULL) ? $definition['expiration_policy'] : [],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
      ),
      'trigger_policy_json' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'is_active' => 1,
      'activated' => $now,
      'expires' => NULL,
      'expired' => NULL,
      'updated' => $now,
      'metadata_json' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ];

    if ($existing) {
      $this->database->update('dc_effect_instances')
        ->fields($payload)
        ->condition('id', (int) $existing['id'])
        ->execute();

      return $this->loadEffectInstanceById((int) $existing['id']) ?? [];
    }

    $payload['effect_instance_id'] = $this->generateEffectInstanceId();
    $payload['created'] = $now;

    $id = $this->database->insert('dc_effect_instances')
      ->fields($payload)
      ->execute();

    return $this->loadEffectInstanceById((int) $id) ?? [];
  }

  /**
   * Upsert one runtime effect against any canonical target scope.
   *
   * @param array<string, mixed> $target
   * @param array<string, mixed> $source
   * @param array<string, mixed> $mutation
   * @param array<string, mixed> $context
   *
   * @return array<string, mixed>
   */
  public function upsertTargetEffectInstance(
    array $target,
    array $source,
    array $mutation,
    array $context
  ): array {
    if (!$this->hasStorage()) {
      throw new \RuntimeException(
        'Canonical target effect storage missing: dc_effect_instances.'
      );
    }
    $scope = strtolower(trim((string) ($target['scope'] ?? '')));
    $target_id = trim((string) ($target['id'] ?? ''));
    $definition_id = strtolower(trim((string) (
      $mutation['definition_id']
      ?? $mutation['effect_name']
      ?? $mutation['condition']
      ?? $mutation['kind']
      ?? ''
    )));
    if ($scope === '' || $target_id === '' || $definition_id === '') {
      throw new \InvalidArgumentException(
        'Target effect instance requires scope, target id, and definition id.'
      );
    }
    $source_id = trim((string) (
      $source['id']
      ?? $context['action_id']
      ?? 'system'
    ));
    $source_scope = strtolower(trim((string) (
      $source['scope'] ?? 'actor'
    )));
    $campaign_id = isset($context['campaign_id'])
      ? (int) $context['campaign_id']
      : NULL;
    $encounter_id = isset($context['encounter_id'])
      ? (int) $context['encounter_id']
      : NULL;
    $source_key = implode(':', [
      $source_scope,
      $source_id,
      (string) ($mutation['instance_key'] ?? $definition_id),
    ]);
    $scope_key = substr(hash('sha256', implode('|', [
      (string) ($campaign_id ?? 0),
      (string) ($encounter_id ?? 0),
      $scope,
      $target_id,
      $definition_id,
      $source_key,
    ])), 0, 255);
    $expiration_policy = is_array($mutation['duration'] ?? NULL)
      ? ['duration' => $mutation['duration']]
      : (is_array($mutation['expiration_policy'] ?? NULL)
        ? $mutation['expiration_policy']
        : []);
    $now = time();
    $expires = is_numeric($mutation['expires_at'] ?? NULL)
      ? (int) $mutation['expires_at']
      : NULL;
    $duration = is_array($expiration_policy['duration'] ?? NULL)
      ? $expiration_policy['duration']
      : [];
    if ($expires === NULL
      && strtolower((string) ($duration['type'] ?? ''))
        === 'fixed_seconds'
      && (int) ($duration['seconds'] ?? 0) > 0) {
      $expires = $now + (int) $duration['seconds'];
    }
    if ($expires !== NULL
      && strtolower((string) ($duration['type'] ?? ''))
        === 'fixed_seconds'
      && (int) ($duration['seconds'] ?? 0) > 0) {
      $maximum_expiry = $now + (int) $duration['seconds'];
      if ($expires <= $now || $expires > $maximum_expiry) {
        throw new \InvalidArgumentException(
          'Effect expiry must fall after creation and within its fixed duration.'
        );
      }
    }
    $metadata = array_replace(
      (array) ($mutation['metadata'] ?? []),
      array_filter([
        'target_scope' => $scope,
        'target_id' => $target_id,
        'participant_id' => $target['participant_id'] ?? NULL,
        'encounter_id' => $encounter_id,
      ], static fn(mixed $value): bool => $value !== NULL)
    );
    $application_policy = is_array(
      $mutation['application_policy'] ?? NULL
    ) ? $mutation['application_policy'] : [];
    $activation_delay = is_array(
      $application_policy['activation_delay'] ?? NULL
    ) ? $application_policy['activation_delay'] : [];
    if ((int) ($activation_delay['seconds'] ?? 0) > 0) {
      $metadata['activation_pending'] = TRUE;
      $metadata['activation_started_at'] = $now;
    }
    $payload = [
      'scope_key' => $scope_key,
      'definition_id' => $definition_id,
      'character_id' => $scope === 'actor'
        ? $target_id
        : (string) ($source['id'] ?? $target_id),
      'campaign_id' => $campaign_id,
      'instance_id' => $scope === 'actor'
        ? (string) ($target['instance_id'] ?? '')
        : NULL,
      'source_type' => (string) ($mutation['source_type'] ?? 'action'),
      'source_id' => $source_id,
      'source_scope' => $source_scope,
      'target_scope_type' => $scope,
      'target_scope_id' => $target_id,
      'target_subscope' => (string) (
        $mutation['target_subscope'] ?? $definition_id
      ),
      'phase_scope' => (string) (
        $mutation['phase_scope']
        ?? (($encounter_id ?? 0) > 0 ? 'encounter' : 'runtime')
      ),
      'stacking_type' => (string) (
        $mutation['stacking_type'] ?? 'untyped'
      ),
      'value_payload_json' => json_encode(
        $mutation['value_payload'] ?? $mutation,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
      ),
      'application_policy_json' => json_encode(
        $mutation['application_policy'] ?? [],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
      ),
      'expiration_policy_json' => json_encode(
        $expiration_policy,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
      ),
      'trigger_policy_json' => json_encode(
        $mutation['trigger_policy'] ?? [],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
      ),
      'is_active' => 1,
      'activated' => $now,
      'expires' => $expires,
      'expired' => NULL,
      'updated' => $now,
      'metadata_json' => json_encode(
        $metadata,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
      ),
    ];
    if (!empty($application_policy['replace_source_definition'])) {
      $replace_query = $this->database->update(
        'dc_effect_instances'
      )->fields([
        'is_active' => 0,
        'expired' => $now,
        'updated' => $now,
      ])
        ->condition('definition_id', $definition_id)
        ->condition('source_scope', $source_scope)
        ->condition('source_id', $source_id)
        ->condition('is_active', 1);
      if ($campaign_id !== NULL) {
        $replace_query->condition('campaign_id', $campaign_id);
      }
      $replace_query->execute();
    }
    if (!empty($application_policy['replace_target_definition'])) {
      $replace_query = $this->database->update(
        'dc_effect_instances'
      )->fields([
        'is_active' => 0,
        'expired' => $now,
        'updated' => $now,
      ])
        ->condition('definition_id', $definition_id)
        ->condition('target_scope_type', $scope)
        ->condition('target_scope_id', $target_id)
        ->condition('is_active', 1);
      $replace_query->execute();
    }
    $existing = $this->database->select('dc_effect_instances', 'ei')
      ->fields('ei', ['id'])
      ->condition('scope_key', $scope_key)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (is_array($existing)) {
      $this->database->update('dc_effect_instances')
        ->fields($payload)
        ->condition('id', (int) $existing['id'])
        ->execute();
      return $this->loadEffectInstanceById((int) $existing['id']) ?? [];
    }
    $payload['effect_instance_id'] = $this->generateEffectInstanceId();
    $payload['created'] = $now;
    $id = $this->database->insert('dc_effect_instances')
      ->fields($payload)
      ->execute();
    return $this->loadEffectInstanceById((int) $id) ?? [];
  }

  /**
   * Expire all active runtime instances matching a target and definition.
   */
  public function expireTargetEffectDefinition(
    string $scope,
    string $target_id,
    string $definition_id
  ): int {
    $expired = 0;
    foreach ($this->listActiveTargetEffectInstances(
      $scope,
      $target_id
    ) as $instance) {
      if (strtolower((string) ($instance['definition_id'] ?? ''))
        !== strtolower(trim($definition_id))) {
        continue;
      }
      $result = $this->expireTargetEffectInstance(
        (int) ($instance['id'] ?? 0),
        'expire'
      );
      $expired += (int) ($result['expired'] ?? 0);
    }
    return $expired;
  }

  /**
   * List active instances for one target scope and id.
   *
   * @return array<int, array<string, mixed>>
   */
  public function listActiveTargetEffectInstances(
    string $scope,
    string $target_id
  ): array {
    if (!$this->hasStorage()) {
      return [];
    }
    $rows = $this->database->select('dc_effect_instances', 'ei')
      ->fields('ei')
      ->condition('target_scope_type', strtolower(trim($scope)))
      ->condition('target_scope_id', trim($target_id))
      ->condition('is_active', 1)
      ->orderBy('activated')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    return array_values(array_filter(array_map(
      fn(array $row): array => $this->normalizeStoredRow($row),
      $rows ?: []
    ), static function (array $instance): bool {
      $expires = $instance['expires'] ?? NULL;
      return $expires === NULL || (int) $expires > time();
    }));
  }

  /**
   * Increment one numeric field in an active target-effect payload.
   *
   * @return array<string,mixed>
   */
  public function incrementTargetEffectPayloadNumber(
    string $scope,
    string $target_id,
    string $definition_id,
    string $payload_key,
    float $increment,
    ?float $maximum = NULL
  ): array {
    $effects = array_values(array_filter(
      $this->listActiveTargetEffectInstances($scope, $target_id),
      static fn(array $instance): bool =>
        strtolower((string) ($instance['definition_id'] ?? ''))
          === strtolower(trim($definition_id))
    ));
    if (count($effects) !== 1) {
      throw new \RuntimeException(sprintf(
        "Target %s:%s must have exactly one active '%s' effect.",
        $scope,
        $target_id,
        $definition_id
      ));
    }
    $effect = $effects[0];
    $payload = is_array($effect['value_payload'] ?? NULL)
      ? $effect['value_payload']
      : [];
    if (!is_numeric($payload[$payload_key] ?? NULL)) {
      throw new \UnexpectedValueException(
        "Effect '{$definition_id}' payload '{$payload_key}' is not numeric."
      );
    }
    $new_value = (float) $payload[$payload_key] + $increment;
    if ($maximum !== NULL) {
      $new_value = min($new_value, $maximum);
    }
    $payload[$payload_key] = fmod($new_value, 1.0) === 0.0
      ? (int) $new_value
      : $new_value;
    $this->database->update('dc_effect_instances')
      ->fields([
        'value_payload_json' => json_encode(
          $payload,
          JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_THROW_ON_ERROR
        ),
        'updated' => time(),
      ])
      ->condition('id', (int) ($effect['id'] ?? 0))
      ->execute();
    $updated = $this->loadEffectInstanceById(
      (int) ($effect['id'] ?? 0)
    );
    if (!is_array($updated)) {
      throw new \RuntimeException(
        "Active effect '{$definition_id}' could not be reloaded."
      );
    }
    return $updated;
  }

  public function setTargetEffectPayloadNumber(
    string $scope,
    string $target_id,
    string $definition_id,
    string $payload_key,
    float $value
  ): array {
    $effects = array_values(array_filter(
      $this->listActiveTargetEffectInstances($scope, $target_id),
      static fn(array $instance): bool =>
        strtolower((string) ($instance['definition_id'] ?? ''))
          === strtolower(trim($definition_id))
    ));
    if (count($effects) !== 1) {
      throw new \RuntimeException(sprintf(
        "Target %s:%s must have exactly one active '%s' effect.",
        $scope,
        $target_id,
        $definition_id
      ));
    }
    $effect = $effects[0];
    $payload = is_array($effect['value_payload'] ?? NULL)
      ? $effect['value_payload']
      : [];
    $payload[$payload_key] = fmod($value, 1.0) === 0.0
      ? (int) $value
      : $value;
    $this->database->update('dc_effect_instances')
      ->fields([
        'value_payload_json' => json_encode(
          $payload,
          JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_THROW_ON_ERROR
        ),
        'updated' => time(),
      ])
      ->condition('id', (int) ($effect['id'] ?? 0))
      ->execute();
    $updated = $this->loadEffectInstanceById(
      (int) ($effect['id'] ?? 0)
    );
    if (!is_array($updated)) {
      throw new \RuntimeException(
        "Active effect '{$definition_id}' could not be reloaded."
      );
    }
    return $updated;
  }

  public function appendTargetEffectPayloadListValue(
    int $instance_id,
    string $payload_key,
    string $value
  ): array {
    $effect = $this->loadEffectInstanceById($instance_id);
    if (!is_array($effect)) {
      throw new \RuntimeException(
        "Active effect instance {$instance_id} is unavailable."
      );
    }
    $payload = is_array($effect['value_payload'] ?? NULL)
      ? $effect['value_payload']
      : [];
    $values = array_values(array_unique(array_map(
      'strval',
      (array) ($payload[$payload_key] ?? [])
    )));
    if (!in_array($value, $values, TRUE)) {
      $values[] = $value;
    }
    $payload[$payload_key] = $values;
    $this->database->update('dc_effect_instances')
      ->fields([
        'value_payload_json' => json_encode(
          $payload,
          JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_THROW_ON_ERROR
        ),
        'updated' => time(),
      ])
      ->condition('id', $instance_id)
      ->execute();
    $updated = $this->loadEffectInstanceById($instance_id);
    if (!is_array($updated)) {
      throw new \RuntimeException(
        "Active effect instance {$instance_id} could not be reloaded."
      );
    }
    return $updated;
  }

  /**
   * Expire target effects matching one lifecycle trigger.
   *
   * @return array{expired_count:int,effect_instance_ids:array<int,string>,definition_ids:array<int,string>}
   */
  public function expireTargetEffectsByTrigger(
    string $scope,
    string $target_id,
    string $trigger
  ): array {
    $expired_instance_ids = [];
    $definition_ids = [];
    foreach ($this->listActiveTargetEffectInstances(
      $scope,
      $target_id
    ) as $instance) {
      $policy = is_array($instance['expiration_policy'] ?? NULL)
        ? $instance['expiration_policy']
        : [];
      $duration = is_array($policy['duration'] ?? NULL)
        ? $policy['duration']
        : $policy;
      $configured = array_values(array_filter(array_map(
        'strtolower',
        array_map('strval', array_merge(
          [(string) (
            $duration['trigger'] ?? $policy['trigger'] ?? ''
          )],
          (array) (
            $duration['triggers']
            ?? $duration['additional_triggers']
            ?? []
          )
        ))
      )));
      if (!in_array(strtolower(trim($trigger)), $configured, TRUE)) {
        continue;
      }

      $expired = $this->expireTargetEffectInstance(
        (int) ($instance['id'] ?? 0),
        'expire'
      );
      if (!empty($expired['expired'])) {
        $expired_instance_ids[] = (string) (
          $instance['effect_instance_id'] ?? ''
        );
        $definition_ids[] = (string) ($instance['definition_id'] ?? '');
      }
    }
    return [
      'expired_count' => count($expired_instance_ids),
      'effect_instance_ids' => array_values(array_unique(
        array_filter($expired_instance_ids)
      )),
      'definition_ids' => array_values(array_unique(
        array_filter($definition_ids)
      )),
    ];
  }

  /**
   * Expire active effects sourced by one actor when its lifecycle trigger fires.
   *
   * @return array<int,string>
   */
  public function expireSourceTargetEffectsByTrigger(
    string $source_id,
    string $trigger
  ): array {
    $rows = $this->database->select('dc_effect_instances', 'ei')
      ->fields('ei')
      ->condition('source_id', trim($source_id))
      ->condition('is_active', 1)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $expired = [];
    foreach ($rows as $row) {
      $instance = $this->normalizeStoredRow($row);
      $policy = is_array($instance['expiration_policy'] ?? NULL)
        ? $instance['expiration_policy']
        : [];
      $duration = is_array($policy['duration'] ?? NULL)
        ? $policy['duration']
        : $policy;
      if (strtolower((string) (
        $duration['trigger_owner'] ?? ''
      )) !== 'source'
        || strtolower((string) ($duration['trigger'] ?? ''))
          !== strtolower(trim($trigger))) {
        continue;
      }
      $result = $this->expireTargetEffectInstance(
        (int) ($instance['id'] ?? 0),
        'expire'
      );
      if (!empty($result['expired'])) {
        $expired[] = (string) (
          $instance['effect_instance_id'] ?? ''
        );
      }
    }
    return $expired;
  }

  /**
   * Expire effects whose absolute timestamp has elapsed.
   */
  public function expireElapsedTargetEffects(int $now): int {
    $rows = $this->database->select('dc_effect_instances', 'ei')
      ->fields('ei')
      ->condition('is_active', 1)
      ->condition('expires', $now, '<=')
      ->condition('expires', NULL, 'IS NOT NULL')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $expired = 0;
    foreach ($rows as $row) {
      $result = $this->expireTargetEffectInstance(
        (int) ($row['id'] ?? 0),
        'expire'
      );
      $expired += (int) ($result['expired'] ?? 0);
    }
    return $expired;
  }

  /**
   * Advance round/turn duration policies for one target.
   *
   * @return array{
   *   advanced:int,
   *   expired:int,
   *   expired_definition_ids:array<int,string>,
   *   expired_participant_ids:array<int,int>
   * }
   */
  public function advanceTargetEffectDurations(
    string $scope,
    string $target_id,
    string $event
  ): array {
    $advanced = 0;
    $expired = 0;
    $expired_definitions = [];
    $expired_participants = [];
    $event = strtolower(trim($event));
    foreach ($this->listActiveTargetEffectInstances(
      $scope,
      $target_id
    ) as $instance) {
      if (!empty($instance['metadata']['activation_pending'])) {
        continue;
      }
      $policy = is_array($instance['expiration_policy'] ?? NULL)
        ? $instance['expiration_policy']
        : [];
      $duration = is_array($policy['duration'] ?? NULL)
        ? $policy['duration']
        : [];
      $type = strtolower((string) ($duration['type'] ?? ''));
      $ticks_on = in_array($event, ['end_of_turn', 'end_of_round'], TRUE);
      if (!$ticks_on
        || !in_array($type, ['rounds', 'turns'], TRUE)) {
        continue;
      }
      $remaining = max(0, (int) ($duration['remaining'] ?? 1));
      if ($remaining <= 1) {
        $result = $this->expireTargetEffectInstance(
          (int) ($instance['id'] ?? 0),
          'expire'
        );
        if (empty($result['expired'])) {
          continue;
        }
        $expired++;
        $expired_definitions[] = (string) (
          $instance['definition_id'] ?? ''
        );
        $metadata = is_array($instance['metadata'] ?? NULL)
          ? $instance['metadata']
          : [];
        if (isset($metadata['participant_id'])) {
          $expired_participants[] = (int) $metadata['participant_id'];
        }
        continue;
      }
      $policy['duration']['remaining'] = $remaining - 1;
      $this->database->update('dc_effect_instances')
        ->fields([
          'expiration_policy_json' => json_encode(
            $policy,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
          ),
          'updated' => time(),
        ])
        ->condition('id', (int) $instance['id'])
        ->execute();
      $advanced++;
    }
    return [
      'advanced' => $advanced,
      'expired' => $expired,
      'expired_definition_ids' => array_values(array_unique(
        array_filter($expired_definitions)
      )),
      'expired_participant_ids' => array_values(array_unique(
        array_filter($expired_participants)
      )),
    ];
  }

  /**
   * Consume one active target effect and apply its declarative follow-ups.
   *
   * @return array{expired:int,follow_ups:array<int,array<string,mixed>>}
   */
  public function consumeTargetEffectInstance(int $instance_id): array {
    return $this->expireTargetEffectInstance(
      $instance_id,
      'consume'
    );
  }

  /**
   * Mark a delayed target effect ready for canonical consumers.
   *
   * @return array<string, mixed>
   */
  public function activateTargetEffectInstance(
    int $instance_id,
    ?int $now = NULL
  ): array {
    $instance = $this->loadEffectInstanceById($instance_id);
    if (!is_array($instance) || empty($instance['is_active'])) {
      throw new \RuntimeException(
        "Cannot activate inactive or missing effect instance {$instance_id}."
      );
    }
    $metadata = is_array($instance['metadata'] ?? NULL)
      ? $instance['metadata']
      : [];
    if (empty($metadata['activation_pending'])) {
      return $instance;
    }
    $now ??= time();
    $metadata['activation_pending'] = FALSE;
    $metadata['activated_at'] = $now;
    $updated = $this->database->update('dc_effect_instances')
      ->fields([
        'metadata_json' => json_encode(
          $metadata,
          JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_THROW_ON_ERROR
        ),
        'updated' => $now,
      ])
      ->condition('id', $instance_id)
      ->condition('is_active', 1)
      ->execute();
    if ((int) $updated !== 1) {
      throw new \RuntimeException(
        "Effect instance {$instance_id} was not active at activation time."
      );
    }
    return $this->loadEffectInstanceById($instance_id) ?? [];
  }

  /**
   * Cancel a delayed target effect whose continuity requirement was broken.
   *
   * @return array{expired:int,follow_ups:array<int,array<string,mixed>>}
   */
  public function cancelTargetEffectInstance(int $instance_id): array {
    return $this->expireTargetEffectInstance(
      $instance_id,
      'cancel'
    );
  }

  /**
   * Expire one target effect and materialize its lifecycle follow-ups.
   *
   * @return array{expired:int,follow_ups:array<int,array<string,mixed>>}
   */
  private function expireTargetEffectInstance(
    int $instance_id,
    string $reason
  ): array {
    $instance = $this->loadEffectInstanceById($instance_id);
    if (!is_array($instance) || empty($instance['is_active'])) {
      throw new \RuntimeException(sprintf(
        'Cannot %s inactive or missing effect instance %d.',
        $reason,
        $instance_id
      ));
    }
    $now = time();
    $transaction = $this->database->startTransaction();
    try {
      $updated = $this->database->update('dc_effect_instances')
        ->fields([
          'is_active' => 0,
          'expired' => $now,
          'updated' => $now,
        ])
        ->condition('id', $instance_id)
        ->condition('is_active', 1)
        ->execute();
      if ((int) $updated !== 1) {
        throw new \RuntimeException(sprintf(
          'Effect instance %d was not active at %s time.',
          $instance_id,
          $reason
        ));
      }
      $trigger_policy = is_array($instance['trigger_policy'] ?? NULL)
        ? $instance['trigger_policy']
        : [];
      $follow_ups = (array) (
        $trigger_policy['on_' . $reason] ?? []
      );
      if ($follow_ups !== []
        && !array_is_list($follow_ups)) {
        $follow_ups = [$follow_ups];
      }
      $created = [];
      foreach ($follow_ups as $mutation) {
        if (!is_array($mutation)) {
          throw new \UnexpectedValueException(sprintf(
            'Effect instance %d has an invalid on_%s follow-up.',
            $instance_id,
            $reason
          ));
        }
        $target = [
          'scope' => (string) ($instance['target_scope_type'] ?? ''),
          'id' => (string) ($instance['target_scope_id'] ?? ''),
        ];
        $participant_id = (int) (
          $instance['metadata']['participant_id'] ?? 0
        );
        if ($participant_id > 0) {
          $target['participant_id'] = $participant_id;
        }
        $source = [
          'scope' => (string) ($instance['source_scope'] ?? 'participant'),
          'id' => (string) ($instance['source_id'] ?? 'effect'),
          'type' => (string) ($instance['source_type'] ?? 'action'),
        ];
        $context = [
          'campaign_id' => $instance['campaign_id'] ?? NULL,
          'encounter_id' => $instance['metadata']['encounter_id'] ?? NULL,
          'action_id' => $source['id'],
          'source' => $source,
        ];
        $created[] = $this->upsertTargetEffectInstance(
          $target,
          $source,
          $mutation,
          $context
        );
      }
      return [
        'expired' => 1,
        'follow_ups' => $created,
      ];
    }
    catch (\Throwable $exception) {
      if (is_object($transaction)
        && method_exists($transaction, 'rollBack')) {
        $transaction->rollBack();
      }
      throw $exception;
    }
  }

  /**
   * Lists active actor-scoped effect instances.
   */
  public function listActivePersistentActorEffectInstances(
    string $character_id,
    ?int $campaign_id = NULL,
    ?string $instance_id = NULL,
  ): array {
    $character_id = trim($character_id);
    if ($character_id === '' || !$this->hasStorage()) {
      return [];
    }

    $query = $this->database->select('dc_effect_instances', 'ei')
      ->fields('ei')
      ->condition('character_id', $character_id)
      ->condition('is_active', 1);

    if ($campaign_id === NULL) {
      $query->isNull('campaign_id');
    }
    else {
      $query->condition('campaign_id', $campaign_id);
    }

    $instance_id = $this->normalizeNullableString($instance_id);
    if ($instance_id === NULL) {
      $query->isNull('instance_id');
    }
    else {
      $query->condition('instance_id', $instance_id);
    }

    $rows = $query
      ->orderBy('definition_id')
      ->orderBy('created')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    return array_map(fn (array $row): array => $this->normalizeStoredRow($row), $rows);
  }

  /**
   * List active target effects by one value-payload kind across scopes.
   *
   * @return array<int, array<string,mixed>>
   */
  public function listActiveTargetEffectsByPayloadKind(
    string $payload_kind
  ): array {
    $payload_kind = strtolower(trim($payload_kind));
    if ($payload_kind === '' || !$this->hasStorage()) {
      return [];
    }
    $rows = $this->database->select('dc_effect_instances', 'ei')
      ->fields('ei')
      ->condition('is_active', 1)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    $matches = [];
    foreach ($rows as $row) {
      $instance = $this->normalizeStoredRow($row);
      if (strtolower((string) (
        $instance['value_payload']['kind'] ?? ''
      )) !== $payload_kind) {
        continue;
      }
      $matches[] = $instance;
    }
    return $matches;
  }

  /**
   * Expires active actor effect instances whose definition matches a trigger.
   *
   * @return array{expired_count:int,expired_definition_ids:array<int,string>,expired_condition_codes:array<int,string>}
   */
  public function expirePersistentActorEffectsByTrigger(
    string $character_id,
    ?int $campaign_id,
    ?string $instance_id,
    string $trigger,
  ): array {
    $trigger = strtolower(trim($trigger));
    if ($trigger === '') {
      throw new \InvalidArgumentException('Effect expiration trigger is required.');
    }

    $active = $this->listActivePersistentActorEffectInstances($character_id, $campaign_id, $instance_id);
    if ($active === []) {
      return [
        'expired_count' => 0,
        'expired_definition_ids' => [],
        'expired_condition_codes' => [],
      ];
    }

    $expired_ids = [];
    $expired_definitions = [];
    $expired_condition_codes = [];
    $now = time();
    foreach ($active as $instance) {
      $policy = is_array($instance['expiration_policy'] ?? NULL) ? $instance['expiration_policy'] : [];
      $configured = strtolower(trim((string) ($policy['trigger'] ?? '')));
      if ($configured === '' || $configured !== $trigger) {
        continue;
      }
      $row_id = (int) ($instance['id'] ?? 0);
      if ($row_id <= 0) {
        continue;
      }

      $this->database->update('dc_effect_instances')
        ->fields([
          'is_active' => 0,
          'expired' => $now,
          'updated' => $now,
        ])
        ->condition('id', $row_id)
        ->execute();

      $definition_id = (string) ($instance['definition_id'] ?? '');
      if ($definition_id !== '') {
        $expired_definitions[] = $definition_id;
      }
      $condition_code = (string) ($instance['target_subscope'] ?? '');
      if ($condition_code !== '') {
        $expired_condition_codes[] = $condition_code;
      }
      $expired_ids[] = $row_id;
    }

    return [
      'expired_count' => count($expired_ids),
      'expired_definition_ids' => array_values(array_unique($expired_definitions)),
      'expired_condition_codes' => array_values(array_unique($expired_condition_codes)),
    ];
  }

  /**
   * Expires active actor effect instances by definition id.
   */
  public function expirePersistentActorEffectDefinition(
    string $character_id,
    ?int $campaign_id,
    ?string $instance_id,
    string $definition_id,
  ): int {
    $character_id = trim($character_id);
    $definition_id = strtolower(trim($definition_id));
    if ($character_id === '' || $definition_id === '' || !$this->hasStorage()) {
      return 0;
    }

    $update = $this->database->update('dc_effect_instances')
      ->fields([
        'is_active' => 0,
        'expired' => time(),
        'updated' => time(),
      ])
      ->condition('character_id', $character_id)
      ->condition('definition_id', $definition_id)
      ->condition('is_active', 1);

    if ($campaign_id === NULL) {
      $update->isNull('campaign_id');
    }
    else {
      $update->condition('campaign_id', $campaign_id);
    }

    $instance_id = $this->normalizeNullableString($instance_id);
    if ($instance_id === NULL) {
      $update->isNull('instance_id');
    }
    else {
      $update->condition('instance_id', $instance_id);
    }

    return (int) $update->execute();
  }

  /**
   * Builds aggregate adjustments from active effect-instance payloads.
   */
  public function buildPersistentAdjustmentProjection(array $instances): array {
    $projection = [
      'armor_class' => 0,
      'speed' => 0,
      'saving_throw' => 0,
    ];

    foreach ($instances as $instance) {
      if (!is_array($instance)) {
        continue;
      }
      $payload = is_array($instance['value_payload'] ?? NULL) ? $instance['value_payload'] : [];
      $impacts = is_array($payload['impacts'] ?? NULL) ? $payload['impacts'] : [];
      foreach ($impacts as $impact) {
        if (!is_array($impact)) {
          continue;
        }
        $target = (string) ($impact['target'] ?? '');
        $operation = strtolower(trim((string) ($impact['operation'] ?? '')));
        $value = (int) ($impact['value'] ?? 0);
        if ($operation !== ImpactContractService::OPERATION_ADD || $value === 0) {
          continue;
        }

        if ($target === ImpactContractService::TARGET_AC_OTHER_BONUSES) {
          $projection['armor_class'] += $value;
          continue;
        }
        if ($target === ImpactContractService::TARGET_SPEED_TOTAL) {
          $projection['speed'] += $value;
          continue;
        }
        if ($target === ImpactContractService::TARGET_SAVING_THROWS_ALL) {
          $projection['saving_throw'] += $value;
        }
      }
    }

    return $projection;
  }

  /**
   * Builds a tooltip model for a concrete effect instance.
   */
  public function buildTooltipModelForInstance(array $instance): ?array {
    $definition_id = strtolower(trim((string) ($instance['definition_id'] ?? '')));
    if ($definition_id === '') {
      return NULL;
    }
    return $this->definitionRegistry->buildTooltipModel($definition_id, $instance, []);
  }

  /**
   * Builds a tooltip model for a definition id.
   */
  public function buildTooltipModelForDefinition(string $definition_id, array $context = []): ?array {
    return $this->definitionRegistry->buildTooltipModel($definition_id, [], $context);
  }

  /**
   * Loads one effect instance row by numeric id.
   */
  private function loadEffectInstanceById(int $id): ?array {
    if ($id <= 0) {
      return NULL;
    }

    $row = $this->database->select('dc_effect_instances', 'ei')
      ->fields('ei')
      ->condition('id', $id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    return is_array($row) ? $this->normalizeStoredRow($row) : NULL;
  }

  /**
   * Builds a stable scope key for actor-scoped effect instances.
   */
  private function buildActorScopeKey(
    string $character_id,
    ?int $campaign_id,
    ?string $instance_id,
    string $definition_id,
  ): string {
    return implode(':', [
      'actor',
      $character_id,
      (string) ($campaign_id ?? 0),
      trim((string) ($instance_id ?? '')),
      $definition_id,
    ]);
  }

  /**
   * Builds actor target scope reference.
   */
  private function buildActorTargetScopeId(string $character_id, ?string $instance_id): string {
    $instance_id = trim((string) ($instance_id ?? ''));
    if ($instance_id !== '') {
      return 'actor:' . $instance_id;
    }
    return 'actor:character:' . $character_id;
  }

  /**
   * Normalizes a stored effect-instance row.
   */
  private function normalizeStoredRow(array $row): array {
    $value_payload = json_decode((string) ($row['value_payload_json'] ?? ''), TRUE);
    $application_policy = json_decode((string) ($row['application_policy_json'] ?? ''), TRUE);
    $expiration_policy = json_decode((string) ($row['expiration_policy_json'] ?? ''), TRUE);
    $trigger_policy = json_decode((string) ($row['trigger_policy_json'] ?? ''), TRUE);
    $metadata = json_decode((string) ($row['metadata_json'] ?? ''), TRUE);

    return [
      'id' => (int) ($row['id'] ?? 0),
      'effect_instance_id' => (string) ($row['effect_instance_id'] ?? ''),
      'scope_key' => (string) ($row['scope_key'] ?? ''),
      'definition_id' => (string) ($row['definition_id'] ?? ''),
      'character_id' => (string) ($row['character_id'] ?? ''),
      'campaign_id' => isset($row['campaign_id']) ? (int) $row['campaign_id'] : NULL,
      'instance_id' => $this->normalizeNullableString($row['instance_id'] ?? NULL),
      'source_type' => (string) ($row['source_type'] ?? ''),
      'source_id' => (string) ($row['source_id'] ?? ''),
      'source_scope' => (string) ($row['source_scope'] ?? ''),
      'target_scope_type' => (string) ($row['target_scope_type'] ?? ''),
      'target_scope_id' => (string) ($row['target_scope_id'] ?? ''),
      'target_subscope' => (string) ($row['target_subscope'] ?? ''),
      'phase_scope' => (string) ($row['phase_scope'] ?? ''),
      'stacking_type' => (string) ($row['stacking_type'] ?? ''),
      'value_payload' => is_array($value_payload) ? $value_payload : [],
      'application_policy' => is_array($application_policy) ? $application_policy : [],
      'expiration_policy' => is_array($expiration_policy) ? $expiration_policy : [],
      'trigger_policy' => is_array($trigger_policy) ? $trigger_policy : [],
      'is_active' => (int) ($row['is_active'] ?? 0) === 1,
      'created' => (int) ($row['created'] ?? 0),
      'activated' => (int) ($row['activated'] ?? 0),
      'expires' => isset($row['expires']) ? (int) $row['expires'] : NULL,
      'expired' => isset($row['expired']) ? (int) $row['expired'] : NULL,
      'updated' => (int) ($row['updated'] ?? 0),
      'metadata' => is_array($metadata) ? $metadata : [],
    ];
  }

  /**
   * Generates a stable effect-instance identifier.
   */
  private function generateEffectInstanceId(): string {
    try {
      return 'eff_' . bin2hex(random_bytes(8));
    }
    catch (\Throwable $e) {
      return 'eff_' . str_replace('.', '', uniqid('', TRUE));
    }
  }

  /**
   * Normalizes nullable string inputs.
   */
  private function normalizeNullableString(mixed $value): ?string {
    if (!is_string($value)) {
      return NULL;
    }
    $trimmed = trim($value);
    return $trimmed === '' ? NULL : $trimmed;
  }

}
