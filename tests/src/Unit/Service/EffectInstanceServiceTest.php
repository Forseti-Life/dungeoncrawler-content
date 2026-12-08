<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EffectDefinitionRegistryService;
use Drupal\dungeoncrawler_content\Service\EffectInstanceService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class EffectInstanceServiceTest extends UnitTestCase {

  public function testIncrementTargetEffectPayloadNumberGrowsAuraRadius(): void {
    $database = $this->fixture();
    $service = new EffectInstanceService(
      $database,
      new EffectDefinitionRegistryService()
    );
    $service->upsertTargetEffectInstance(
      ['scope' => 'participant', 'id' => 'caster'],
      ['scope' => 'participant', 'id' => 'caster'],
      [
        'kind' => 'effect_instance_upsert',
        'definition_id' => 'spell-bane-aura',
        'value_payload' => [
          'kind' => 'modifier_aura',
          'radius_ft' => 5,
        ],
      ],
      ['encounter_id' => 9]
    );

    $updated = $service->incrementTargetEffectPayloadNumber(
      'participant',
      'caster',
      'spell-bane-aura',
      'radius_ft',
      5
    );

    $this->assertSame(10, $updated['value_payload']['radius_ft']);
    $this->assertSame(
      1,
      count($service->listActiveTargetEffectInstances(
        'participant',
        'caster'
      ))
    );
  }

  public function testTargetEffectExpiresFromAdditionalTrigger(): void {
    $database = $this->fixture();
    $service = new EffectInstanceService(
      $database,
      new EffectDefinitionRegistryService()
    );
    $service->upsertTargetEffectInstance(
      ['scope' => 'participant', 'id' => 'target'],
      ['scope' => 'participant', 'id' => 'caster'],
      [
        'kind' => 'effect_instance_upsert',
        'definition_id' => 'spell-charm-attitude',
        'duration' => [
          'type' => 'fixed_seconds',
          'seconds' => 3600,
          'triggers' => ['hostile_action'],
        ],
        'value_payload' => [
          'kind' => 'relationship_attitude_override',
        ],
      ],
      ['encounter_id' => 9]
    );

    $expired = $service->expireTargetEffectsByTrigger(
      'participant',
      'target',
      'hostile_action'
    );

    $this->assertSame(1, $expired['expired_count']);
  }

  public function testTargetDefinitionReplacementEndsOtherCasterSight(): void {
    $database = $this->fixture();
    $service = new EffectInstanceService(
      $database,
      new EffectDefinitionRegistryService()
    );
    $mutation = [
      'kind' => 'effect_instance_upsert',
      'definition_id' => 'spell-diviners-sight',
      'application_policy' => [
        'replace_target_definition' => TRUE,
      ],
      'value_payload' => [
        'kind' => 'roll_fortune_effect',
      ],
    ];
    $service->upsertTargetEffectInstance(
      ['scope' => 'participant', 'id' => 'target'],
      ['scope' => 'participant', 'id' => 'caster-one'],
      $mutation,
      ['encounter_id' => 9]
    );
    $service->upsertTargetEffectInstance(
      ['scope' => 'participant', 'id' => 'target'],
      ['scope' => 'participant', 'id' => 'caster-two'],
      $mutation,
      ['encounter_id' => 9]
    );

    $active = $service->listActiveTargetEffectInstances(
      'participant',
      'target'
    );
    $this->assertCount(1, $active);
    $this->assertSame('caster-two', $active[0]['source_id']);
  }

  public function testSourceDefinitionReplacementAndDailyTrigger(): void {
    $database = $this->fixture();
    $service = new EffectInstanceService(
      $database,
      new EffectDefinitionRegistryService()
    );
    $source = [
      'scope' => 'participant',
      'id' => 'caster',
    ];
    $mutation = [
      'kind' => 'effect_instance_upsert',
      'definition_id' => 'spell-light',
      'duration' => [
        'type' => 'until_trigger',
        'trigger' => 'next_daily_preparations',
      ],
      'application_policy' => [
        'replace_source_definition' => TRUE,
      ],
      'value_payload' => [
        'effect' => 'light',
        'bright_light_radius_ft' => 20,
        'dim_light_radius_ft' => 20,
      ],
    ];
    $context = [
      'campaign_id' => 1173,
      'action_id' => 'spell:light',
    ];

    $service->upsertTargetEffectInstance(
      ['scope' => 'item', 'id' => 'item-one'],
      $source,
      $mutation,
      $context
    );
    $service->upsertTargetEffectInstance(
      ['scope' => 'item', 'id' => 'item-two'],
      $source,
      $mutation,
      $context
    );

    $active = $database->query(
      'SELECT target_scope_id, definition_id FROM '
      . '{dc_effect_instances} WHERE is_active = 1'
    )->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertSame([[
      'target_scope_id' => 'item-two',
      'definition_id' => 'spell-light',
    ]], $active);

    $expired = $service->expireTargetEffectsByTrigger(
      'item',
      'item-two',
      'next_daily_preparations'
    );
    $this->assertSame(1, $expired['expired_count']);
    $this->assertSame(
      0,
      (int) $database->query(
        'SELECT COUNT(*) FROM {dc_effect_instances} '
        . 'WHERE is_active = 1'
      )->fetchField()
    );
  }

  public function testSourceOwnedStartOfTurnEffectsExpireAcrossTargets(): void {
    $database = $this->fixture();
    $service = new EffectInstanceService(
      $database,
      new EffectDefinitionRegistryService()
    );
    $source = [
      'scope' => 'participant',
      'id' => 'caster',
    ];
    $context = [
      'campaign_id' => 1173,
      'action_id' => 'spell:infectious_enthusiasm',
    ];
    foreach (['caster', 'ally-a', 'ally-b'] as $target_id) {
      $service->upsertTargetEffectInstance(
        ['scope' => 'participant', 'id' => $target_id],
        $source,
        [
          'kind' => 'modifier_effect',
          'definition_id' => 'spell-infectious-enthusiasm',
          'duration' => [
            'type' => 'rounds',
            'trigger' => 'start_of_turn',
            'trigger_owner' => 'source',
            'remaining' => 1,
          ],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['attack'],
            'value' => 1,
          ],
        ],
        $context
      );
    }

    $expired = $service->expireSourceTargetEffectsByTrigger(
      'caster',
      'start_of_turn'
    );

    $this->assertCount(3, $expired);
    $this->assertSame(
      0,
      (int) $database->query(
        'SELECT COUNT(*) FROM {dc_effect_instances} '
        . 'WHERE is_active = 1'
      )->fetchField()
    );
  }

  public function testFixedSecondsDurationPersistsAbsoluteExpiry(): void {
    $database = $this->fixture();
    $service = new EffectInstanceService(
      $database,
      new EffectDefinitionRegistryService()
    );
    $before = time();
    $instance = $service->upsertTargetEffectInstance(
      ['scope' => 'participant', 'id' => 'target-creature'],
      ['scope' => 'participant', 'id' => 'caster'],
      [
        'kind' => 'effect_instance_upsert',
        'definition_id' => 'spell-sigil',
        'duration' => [
          'type' => 'fixed_seconds',
          'seconds' => 604800,
        ],
        'value_payload' => ['effect' => 'sigil'],
      ],
      ['campaign_id' => 1173]
    );
    $expected_minimum = $before + 604800;
    $this->assertGreaterThanOrEqual(
      $expected_minimum,
      (int) $instance['expires']
    );
    $this->assertLessThanOrEqual(
      time() + 604800,
      (int) $instance['expires']
    );
  }

  public function testDelayedEffectPersistsPendingActivationState(): void {
    $database = $this->fixture();
    $service = new EffectInstanceService(
      $database,
      new EffectDefinitionRegistryService()
    );
    $instance = $service->upsertTargetEffectInstance(
      [
        'scope' => 'participant',
        'id' => 'target-creature',
        'participant_id' => 22,
      ],
      ['scope' => 'participant', 'id' => 'caster'],
      [
        'kind' => 'effect_instance_upsert',
        'definition_id' => 'spell-delayed-benefit',
        'duration' => [
          'type' => 'fixed_seconds',
          'seconds' => 600,
        ],
        'application_policy' => [
          'activation_delay' => [
            'seconds' => 60,
            'requires_target_conditions' => ['unconscious'],
          ],
        ],
        'value_payload' => ['kind' => 'modifier_effect'],
      ],
      ['encounter_id' => 9]
    );

    $this->assertTrue(
      $instance['metadata']['activation_pending']
    );
    $started = (int) (
      $instance['metadata']['activation_started_at'] ?? 0
    );
    $this->assertGreaterThan(0, $started);

    $activated = $service->activateTargetEffectInstance(
      (int) $instance['id'],
      $started + 60
    );
    $this->assertFalse(
      $activated['metadata']['activation_pending']
    );
    $this->assertSame(
      $started + 60,
      $activated['metadata']['activated_at']
    );
  }

  public function testFixedDurationRejectsExpiryOutsideItsWindow(): void {
    $database = $this->fixture();
    $service = new EffectInstanceService(
      $database,
      new EffectDefinitionRegistryService()
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage(
      'Effect expiry must fall after creation and within its fixed duration.'
    );
    $service->upsertTargetEffectInstance(
      ['scope' => 'participant', 'id' => 'target-creature'],
      ['scope' => 'participant', 'id' => 'caster'],
      [
        'kind' => 'effect_instance_upsert',
        'definition_id' => 'spell-synchronize-sigil',
        'duration' => [
          'type' => 'fixed_seconds',
          'seconds' => 86400,
        ],
        'expires_at' => time() + 86401,
        'value_payload' => ['kind' => 'timed_marker'],
      ],
      []
    );
  }

  public function testConsumeExpiresUseEffectAndCreatesImmunity(): void {
    $database = $this->fixture();
    $service = new EffectInstanceService(
      $database,
      new EffectDefinitionRegistryService()
    );
    $instance = $service->upsertTargetEffectInstance(
      [
        'scope' => 'participant',
        'id' => 'target-creature',
        'participant_id' => 22,
      ],
      ['scope' => 'participant', 'id' => 'caster'],
      [
        'kind' => 'modifier_effect',
        'definition_id' => 'spell-guidance-bonus',
        'application_policy' => [
          'consume_on_use' => TRUE,
        ],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['skill'],
          'value' => 1,
          'modifier_type' => 'status',
        ],
        'trigger_policy' => [
          'on_consume' => [[
            'kind' => 'effect_instance_upsert',
            'definition_id' => 'spell-guidance-immunity',
            'effect_name' => 'guidance temporary immunity',
            'duration' => [
              'type' => 'fixed_seconds',
              'seconds' => 3600,
            ],
            'value_payload' => [
              'kind' => 'immunity',
              'immunity_to' => 'guidance',
            ],
          ]],
        ],
      ],
      [
        'campaign_id' => 1173,
        'encounter_id' => 44,
      ]
    );

    $result = $service->consumeTargetEffectInstance(
      (int) $instance['id']
    );
    $active = $service->listActiveTargetEffectInstances(
      'participant',
      'target-creature'
    );

    $this->assertSame(1, $result['expired']);
    $this->assertCount(1, $result['follow_ups']);
    $this->assertCount(1, $active);
    $this->assertSame(
      'spell-guidance-immunity',
      $active[0]['definition_id']
    );
  }

  public function testTriggerExpiryCreatesDeclarativeFollowUp(): void {
    $database = $this->fixture();
    $service = new EffectInstanceService(
      $database,
      new EffectDefinitionRegistryService()
    );
    $service->upsertTargetEffectInstance(
      ['scope' => 'participant', 'id' => 'target-creature'],
      ['scope' => 'participant', 'id' => 'caster'],
      [
        'kind' => 'modifier_effect',
        'definition_id' => 'spell-guidance-bonus',
        'duration' => [
          'type' => 'until_trigger',
          'trigger' => 'start_of_turn',
        ],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['skill'],
          'value' => 1,
          'modifier_type' => 'status',
        ],
        'trigger_policy' => [
          'on_expire' => [[
            'kind' => 'effect_instance_upsert',
            'definition_id' => 'spell-guidance-immunity',
            'duration' => [
              'type' => 'fixed_seconds',
              'seconds' => 3600,
            ],
            'value_payload' => [
              'kind' => 'immunity',
              'immunity_to' => 'guidance',
            ],
          ]],
        ],
      ],
      ['campaign_id' => 1173]
    );

    $service->expireTargetEffectsByTrigger(
      'participant',
      'target-creature',
      'start_of_turn'
    );
    $active = $service->listActiveTargetEffectInstances(
      'participant',
      'target-creature'
    );

    $this->assertCount(1, $active);
    $this->assertSame(
      'spell-guidance-immunity',
      $active[0]['definition_id']
    );
  }

  private function fixture(): Connection {
    $options = ['database' => ':memory:'];
    $database = new Connection(
      Connection::open($options),
      $options
    );
    $database->query(
      'CREATE TABLE {dc_effect_instances} ('
      . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
      . 'effect_instance_id TEXT NOT NULL, '
      . 'scope_key TEXT NOT NULL UNIQUE, '
      . 'definition_id TEXT NOT NULL, '
      . 'character_id TEXT NOT NULL, '
      . 'campaign_id INTEGER, '
      . 'instance_id TEXT, '
      . 'source_type TEXT NOT NULL, '
      . 'source_id TEXT NOT NULL, '
      . 'source_scope TEXT NOT NULL, '
      . 'target_scope_type TEXT NOT NULL, '
      . 'target_scope_id TEXT NOT NULL, '
      . 'target_subscope TEXT NOT NULL, '
      . 'phase_scope TEXT NOT NULL, '
      . 'stacking_type TEXT NOT NULL, '
      . 'value_payload_json TEXT NOT NULL, '
      . 'application_policy_json TEXT NOT NULL, '
      . 'expiration_policy_json TEXT NOT NULL, '
      . 'trigger_policy_json TEXT NOT NULL, '
      . 'metadata_json TEXT NOT NULL, '
      . 'is_active INTEGER NOT NULL, '
      . 'created INTEGER NOT NULL, '
      . 'activated INTEGER NOT NULL, '
      . 'expires INTEGER, '
      . 'expired INTEGER, '
      . 'updated INTEGER NOT NULL)'
    );
    return $database;
  }

}
