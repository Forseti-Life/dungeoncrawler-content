<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Druid order, focus, anathema, companion, and Wild Shape state.
 */
final class DruidRuntimeService {

  public const ORDERS = ['animal', 'leaf', 'storm', 'wild'];

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $order = strtolower(trim((string) (
      $character_data['druid_state']['order']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($order !== '' && !in_array($order, self::ORDERS, TRUE)) {
      throw new \RuntimeException("Unsupported Druid order '{$order}'.");
    }
    $character_data['druid_state'] = array_replace_recursive([
      'order' => $order,
      'explored_orders' => [],
      'anathema_suspended' => FALSE,
      'wild_shape' => [
        'active' => FALSE,
        'form' => NULL,
        'expires_at' => 0,
        'free_cast_available_at' => 0,
        'forms' => ['animal'],
      ],
      'order_spells' => [],
    ], is_array($character_data['druid_state'] ?? NULL)
      ? $character_data['druid_state']
      : []);
    return $character_data;
  }

  /**
   * Select the permanent primary Druid order.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectOrder(array $character_data, string $order): array {
    $order = strtolower(trim($order));
    $options = (array) CharacterRulesCatalog::CLASSES['druid']['order']['orders'];
    if (!isset($options[$order])) {
      throw new \RuntimeException("Unsupported Druid order '{$order}'.");
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['druid_state']['order'];
    if ($existing !== '' && $existing !== $order) {
      throw new \RuntimeException(
        "Druid order '{$existing}' cannot be changed to '{$order}'."
      );
    }
    $character_data['druid_state']['order'] = $order;
    $character_data['subclass'] = $order;
    $character_data['basicInfo']['subclass'] = $order;
    $character_data['druid_state']['order_spells'] = array_values(
      array_unique(array_merge(
        (array) $character_data['druid_state']['order_spells'],
        [(string) $options[$order]['order_spell']]
      ))
    );
    $focus_count = (int) (
      CharacterRulesCatalog::CLASSES['druid']['order']['focus_pool_start'][$order]
      ?? 1
    );
    $character_data['resources'] = is_array(
      $character_data['resources'] ?? NULL
    ) ? $character_data['resources'] : [];
    $character_data['resources']['focusPoints'] = [
      'current' => $focus_count,
      'max' => min(
        3,
        $focus_count
      ),
    ];
    $grants = (array) ($options[$order]['granted_feats'] ?? []);
    if ($grants !== []) {
      $character_data['features']['feats'] = is_array(
        $character_data['features']['feats'] ?? NULL
      ) ? $character_data['features']['feats'] : [];
      $ids = array_column($character_data['features']['feats'], 'id');
      foreach ($grants as $feat_id) {
        if (!in_array($feat_id, $ids, TRUE)) {
          $character_data['features']['feats'][] = [
            'id' => $feat_id,
            'name' => ucwords(str_replace('-', ' ', $feat_id)),
            'slot_type' => 'order',
            'gained_at_level' => 1,
          ];
          $ids[] = $feat_id;
        }
      }
    }
    return $character_data;
  }

  /**
   * Explore a second Druid order without replacing the primary order.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function exploreOrder(
    array $character_data,
    string $order
  ): array {
    $order = strtolower(trim($order));
    $character_data = $this->initialize($character_data);
    $primary = (string) $character_data['druid_state']['order'];
    if ($order === $primary || !in_array($order, self::ORDERS, TRUE)) {
      throw new \RuntimeException(
        "Order Explorer requires a different valid order than '{$primary}'."
      );
    }
    $explored = (array) (
      $character_data['druid_state']['explored_orders'] ?? []
    );
    if (!in_array($order, $explored, TRUE)) {
      $explored[] = $order;
    }
    $character_data['druid_state']['explored_orders'] = array_values(
      $explored
    );
    return $character_data;
  }

  /**
   * Enter a declared Wild Shape form.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function enterWildShape(
    array $character_data,
    string $form,
    int $now
  ): array {
    $character_data = $this->initialize($character_data);
    $form = strtolower(trim($form));
    $forms = array_map(
      'strtolower',
      (array) $character_data['druid_state']['wild_shape']['forms']
    );
    if (!in_array($form, $forms, TRUE)) {
      throw new \RuntimeException(
        "Wild Shape form '{$form}' is not unlocked."
      );
    }
    $wild_order_free = (
      $character_data['druid_state']['order'] ?? ''
    ) === 'wild'
      && (int) ($character_data['druid_state']['wild_shape']['free_cast_available_at'] ?? 0)
        <= $now;
    if ($wild_order_free) {
      $character_data['druid_state']['wild_shape']['free_cast_available_at']
        = $now + 3600;
    }
    else {
      $focus = (array) (
        $character_data['resources']['focusPoints']
        ?? ['current' => 0, 'max' => 0]
      );
      if ((int) ($focus['current'] ?? 0) <= 0) {
        throw new \RuntimeException(
          'Wild Shape requires 1 Focus Point.'
        );
      }
      $focus['current']--;
      $character_data['resources']['focusPoints'] = $focus;
    }
    $character_data['druid_state']['wild_shape'] = array_replace(
      (array) $character_data['druid_state']['wild_shape'],
      [
        'active' => TRUE,
        'form' => $form,
        'expires_at' => $now + 60,
      ]
    );
    return $character_data;
  }

  /**
   * End Wild Shape.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function exitWildShape(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $character_data['druid_state']['wild_shape']['active'] = FALSE;
    $character_data['druid_state']['wild_shape']['form'] = NULL;
    $character_data['druid_state']['wild_shape']['expires_at'] = 0;
    return $character_data;
  }

  /**
   * Unlock a form family from a shape feat.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function unlockForm(
    array $character_data,
    string $form
  ): array {
    $character_data = $this->initialize($character_data);
    $form = strtolower(trim($form));
    if ($form === '') {
      throw new \InvalidArgumentException('Wild Shape form is required.');
    }
    $forms = (array) (
      $character_data['druid_state']['wild_shape']['forms'] ?? []
    );
    if (!in_array($form, $forms, TRUE)) {
      $forms[] = $form;
    }
    $character_data['druid_state']['wild_shape']['forms'] =
      array_values(array_unique($forms));
    return $character_data;
  }

  /**
   * Suspend or restore primal/order state after anathema.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function setAnathemaSuspended(
    array $character_data,
    bool $suspended
  ): array {
    $character_data = $this->initialize($character_data);
    $character_data['druid_state']['anathema_suspended'] = $suspended;
    return $character_data;
  }

}
