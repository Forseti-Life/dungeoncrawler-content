<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatEngine;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group combat
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\CombatEngine
 */
class CombatEngineTest extends UnitTestCase {

  public function testActiveArmorClassEffectIsConsumedByAttackResolution(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-inspire-defense-ac',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['armor_class'],
        'value' => 1,
        'modifier_type' => 'status',
        'against_entity_ref' => 'caster',
      ],
    ]]);
    $engine = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    (new \ReflectionProperty(
      CombatEngine::class,
      'combatEffectModifier'
    ))->setValue($engine, new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    ));
    $resolve = new \ReflectionMethod(
      $engine,
      'resolveActiveTargetArmorClassModifier'
    );
    $resolve->setAccessible(TRUE);

    $this->assertSame(
      1,
      $resolve->invoke(
        $engine,
        ['entity_id' => 'caster'],
        ['entity_id' => 'defender']
      )
    );
  }

  /**
   * Actor bindings prevent partial encounter-end writes.
   */
  public function testEncounterEndRollsBackWhenActorIsBoundOrMarked(): void {
    foreach (['bound', 'marked'] as $kind) {
      [$service, $db] = $this->encounterFateFixture($kind);
      try {
        $service->endEncounter(9, 'victory', 'defeated');
        $this->fail('A bound or marked actor fate must not be rewritten.');
      }
      catch (\DomainException $exception) {
        $this->assertSame('storyline_actor_encounter_fate_unavailable:43', $exception->getMessage());
      }
      $this->assertSame('active', $db->query('SELECT status FROM {encounters} WHERE id = 9')->fetchField());
      $this->assertSame('{}', $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
      $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_relationships}')->fetchField());
    }
  }

  /**
   * Legacy unbound actors retain encounter fate behavior.
   */
  public function testEncounterEndRecordsUnboundActorFates(): void {
    [$service, $db] = $this->encounterFateFixture('unbound');
    $result = $service->endEncounter(9, 'victory', 'defeated');
    $this->assertSame('victory', $result['outcome']);
    $this->assertSame('ended', $db->query('SELECT status FROM {encounters} WHERE id = 9')->fetchField());
    foreach ([42, 43] as $id) {
      $state = json_decode($db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = :id', [':id' => $id])->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame('dead', $state['fate']['state']);
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_relationships}')->fetchField());
  }

  /**
   * Trigger failures cannot leave the encounter partially ended.
   */
  public function testEncounterEndRollsBackWhenStorylineTriggersFail(): void {
    [$service, $db] = $this->encounterFateFixture('unbound');
    $storylines = $this->createMock(StorylineManagerService::class);
    $storylines->method('evaluateStoryStateTriggers')->willThrowException(new \RuntimeException('trigger failed'));
    (new \ReflectionProperty(CombatEngine::class, 'storylineManager'))->setValue($service, $storylines);
    try {
      $service->endEncounter(9, 'victory', 'defeated');
      $this->fail('Trigger failure must propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('trigger failed', $exception->getMessage());
    }
    $this->assertSame('active', $db->query('SELECT status FROM {encounters} WHERE id = 9')->fetchField());
    $this->assertSame('{}', $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_relationships}')->fetchField());
  }

  /**
   * Sets up a two-actor encounter with a transactional relationship cleanup.
   */
  private function encounterFateFixture(string $kind): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {encounters} (id INTEGER PRIMARY KEY, status TEXT)');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, uuid TEXT, campaign_id INTEGER, instance_id TEXT, source_character_id INTEGER, type TEXT, state_data TEXT, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY, actor_uuid TEXT, campaign_id INTEGER, instance_id TEXT, actor_id TEXT, source_character_id INTEGER, source_hash TEXT)');
    $db->query('CREATE TABLE {dc_campaign_relationships} (relationship_id TEXT, campaign_id INTEGER, relationship_type TEXT, relationship_state TEXT)');
    $db->insert('encounters')->fields(['id' => 9, 'status' => 'active'])->execute();
    foreach ([42, 43] as $id) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id,
        'uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        'campaign_id' => 1,
        'instance_id' => 'npc-' . $id,
        'source_character_id' => 10,
        'type' => 'npc',
        'state_data' => $id === 43 && $kind === 'marked' ? '{"storyline_actor_source_hash":"unverified"}' : '{}',
      ])->execute();
    }
    if ($kind === 'bound') {
      $db->insert('dc_storyline_actor_source_bindings')->fields([
        'campaign_character_id' => 43,
        'actor_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        'campaign_id' => 1,
        'instance_id' => 'npc-43',
        'actor_id' => 'source-actor',
        'source_character_id' => 10,
        'source_hash' => str_repeat('a', 64),
      ])->execute();
    }
    $db->insert('dc_campaign_relationships')->fields([
      'relationship_id' => 'combat-relationship',
      'campaign_id' => 1,
      'relationship_type' => 'combat',
      'relationship_state' => '{"trigger":"damage_application","encounter_id":9,"witness_institution_subject_id":"guild"}',
    ])->execute();
    $encounter = [
      'id' => 9,
      'campaign_id' => 1,
      'room_id' => 'room',
      'participants' => [
        ['entity_id' => 'npc-42', 'is_defeated' => TRUE],
        ['entity_id' => 'npc-43', 'is_defeated' => TRUE],
      ],
    ];
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('updateEncounter')->willReturnCallback(static function (int $id, array $fields) use ($db): bool {
      $db->update('encounters')->fields(['status' => $fields['status']])->condition('id', $id)->execute();
      return TRUE;
    });
    $store->method('loadEncounter')->willReturn($encounter);
    $service = (new \ReflectionClass(CombatEngine::class))->newInstanceWithoutConstructor();
    foreach ([
      'database' => $db,
      'store' => $store,
      'relationshipAttitudeService' => NULL,
      'institutionMembershipService' => NULL,
      'relationshipsActorIdentityResolver' => NULL,
      'storylineManager' => NULL,
    ] as $property => $value) {
      (new \ReflectionProperty(CombatEngine::class, $property))->setValue($service, $value);
    }
    return [$service, $db];
  }

  /**
   * @covers ::decodeParticipantEntityRef
   */
  public function testDecodeParticipantEntityRefDecodesValidJson(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'decodeParticipantEntityRef');
    $method->setAccessible(TRUE);

    $decoded = $method->invoke($service, [
      'entity_ref' => '{"entity_id":"pc-42","detection_states":{"npc-9":"hidden"}}',
    ]);

    $this->assertSame('pc-42', $decoded['entity_id']);
    $this->assertSame('hidden', $decoded['detection_states']['npc-9']);
  }

  /**
   * @covers ::decodeParticipantEntityRef
   */
  public function testDecodeParticipantEntityRefReturnsEmptyArrayWhenUnset(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'decodeParticipantEntityRef');
    $method->setAccessible(TRUE);

    $this->assertSame([], $method->invoke($service, []));
    $this->assertSame([], $method->invoke($service, ['entity_ref' => '']));
  }

  /**
   * @covers ::decodeParticipantEntityRef
   */
  public function testDecodeParticipantEntityRefReturnsNullOnInvalidJson(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'decodeParticipantEntityRef');
    $method->setAccessible(TRUE);

    $this->assertNull($method->invoke($service, ['entity_ref' => '{invalid-json']));
  }

  /**
   * @covers ::resolveStrikeFailureDamage
   */
  public function testResolveStrikeFailureDamageUsesSharedModes(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $number_generation = $this->createMock(NumberGenerationService::class);
    $number_generation->method('rollPathfinderDie')->with(8)->willReturn(6);
    $property = new \ReflectionProperty(CombatEngine::class, 'numberGeneration');
    $property->setValue($service, $number_generation);
    $method = new \ReflectionMethod($service, 'resolveStrikeFailureDamage');
    $method->setAccessible(TRUE);

    $this->assertSame(2, $method->invoke($service, '2d8+3', 'weapon_dice_count'));
    $this->assertSame(3, $method->invoke($service, '2d8+3', 'fixed_addends'));
    $this->assertSame(6, $method->invoke($service, '2d8+3', 'one_weapon_die'));
    $this->assertSame(0, $method->invoke($service, '2d8+3', ''));
  }

  /**
   * @covers ::consumeTemporaryAttackBonus
   */
  public function testConsumeTemporaryAttackBonusUsesHighestAndExpiresNextRound(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'consumeTemporaryAttackBonus');
    $method->setAccessible(TRUE);
    $state = [
      'temporary_attack_bonuses' => [
        ['bonus' => 1, 'bonus_type' => 'circumstance', 'created_round' => 4],
        ['bonus' => 2, 'bonus_type' => 'circumstance', 'created_round' => 4],
      ],
    ];

    $this->assertSame(2, $method->invokeArgs($service, [&$state, 4]));
    $this->assertSame([], $state['temporary_attack_bonuses']);

    $expired = ['temporary_attack_bonuses' => [
      ['bonus' => 2, 'created_round' => 4],
    ]];
    $this->assertSame(0, $method->invokeArgs($service, [&$expired, 5]));
  }

  public function testResolveRageArmorClassPenaltyUsesCanonicalState(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'resolveRageArmorClassPenalty');
    $method->setAccessible(TRUE);

    $this->assertSame(-1, $method->invoke($service, ['rage_state' => ['active' => TRUE]]));
    $this->assertSame(0, $method->invoke($service, ['rage_state' => ['active' => FALSE]]));
    $this->assertSame(-3, $method->invoke($service, [
      'rage_state' => [
        'active' => TRUE,
        'come_and_get_me' => TRUE,
        'come_and_get_me_ac_penalty' => -2,
      ],
    ]));
  }

  public function testResolveCriticalWeaponExtraDamageUsesWeaponDie(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $number_generation = $this->createMock(NumberGenerationService::class);
    $number_generation->method('rollPathfinderDie')->with(8)->willReturn(7);
    $property = new \ReflectionProperty(CombatEngine::class, 'numberGeneration');
    $property->setValue($service, $number_generation);
    $method = new \ReflectionMethod($service, 'resolveCriticalWeaponExtraDamage');
    $method->setAccessible(TRUE);

    $this->assertSame(14, $method->invoke($service, '1d8+4', 2));
  }

  public function testBrutalCriticalResolvesPersistentBleedMutation(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $number_generation = $this->createMock(NumberGenerationService::class);
    $number_generation->method('rollPathfinderDie')->with(8)->willReturn(5);
    $number_property = new \ReflectionProperty(CombatEngine::class, 'numberGeneration');
    $number_property->setValue($service, $number_generation);
    $condition_property = new \ReflectionProperty(
      CombatEngine::class,
      'conditionManager'
    );
    $condition_property->setValue(
      $service,
      $this->createMock(ConditionManager::class)
    );
    $method = new \ReflectionMethod($service, 'resolveCriticalPersistentDamage');
    $method->setAccessible(TRUE);

    $mutation = $method->invoke($service, 99, [
      'damage_dice' => '1d8+4',
      'critical_persistent_damage' => [
        'condition' => 'persistent_damage_bleed',
        'weapon_damage_dice_multiplier' => 2,
      ],
    ], 44);

    $this->assertSame('persistent_damage', $mutation['kind']);
    $this->assertSame(10, $mutation['amount']);
  }

  /**
   * @covers ::resolveActiveDefenseBonus
   */
  public function testResolveActiveDefenseBonusUsesHighestSameRoundBonus(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'resolveActiveDefenseBonus');
    $method->setAccessible(TRUE);
    $state = ['active_defense_bonuses' => [
      ['bonus' => 2, 'created_round' => 4],
      ['bonus' => 1, 'created_round' => 4],
      ['bonus' => 4, 'created_round' => 3],
    ]];

    $this->assertSame(2, $method->invoke($service, $state, 4));
    $this->assertSame(0, $method->invoke($service, $state, 5));
  }

}
