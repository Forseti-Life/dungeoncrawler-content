<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\AfflictionManager;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\ParticipantEffectTargetAdapter;
use Drupal\dungeoncrawler_content\Service\RoomChatService;
use Drupal\dungeoncrawler_content\Service\UnifiedDamageEngine;
use Drupal\dungeoncrawler_content\Service\UnifiedStateEffectEngine;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class ParticipantEffectTargetAdapterCommunicationTest extends UnitTestCase {

  public function testValidatedJumpMovementUsesCanonicalGeometry(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 2,
        'entity_id' => 'jumper',
        'position_h3' => '8e754e64992d6df',
      ]],
    ]);
    $store->expects($this->once())
      ->method('updateParticipant')
      ->with(2, ['position_h3' => '8e754e64992d6df'])
      ->willReturn(TRUE);
    $movement = $this->createMock(MovementResolverService::class);
    $movement->method('buildMovementScope')->willReturn(['hexes' => []]);
    $movement->method('isPassable')->willReturn(TRUE);
    $movement->method('calculateMovementCost')->willReturn(['cost' => 25]);
    $adapter = new ParticipantEffectTargetAdapter(
      store: $store,
      damageEngine: $this->createMock(UnifiedDamageEngine::class),
      stateEngine: $this->createMock(UnifiedStateEffectEngine::class),
      movement: $movement
    );

    $result = $adapter->applyMutation(
      [
        'scope' => 'participant',
        'id' => 'jumper',
        'participant_id' => 2,
      ],
      [
        'kind' => 'movement',
        'to' => ['target_h3' => '8e754e64992d6df'],
        'max_distance_ft' => 30,
        'movement_type' => 'leap',
      ],
      [
        'encounter_id' => 9,
        'runtime_context' => [
          'dungeon_data' => [
            'rooms' => [['room_id' => 'room', 'hexes' => []]],
          ],
        ],
      ]
    );

    $this->assertSame('movement', $result['kind']);
    $this->assertSame(['q' => 5, 'r' => 0], $result['to']);
  }

  public function testRecordsResolvedAreaSaveAttemptByDefinition(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->with(9)->willReturn([
      'participants' => [[
        'id' => 2,
        'entity_ref' => '{"entity_id":"enemy"}',
      ]],
    ]);
    $store->expects($this->once())
      ->method('updateParticipant')
      ->with(
        2,
        $this->callback(
          static fn(array $fields): bool =>
            ($fields['entity_ref']['area_save_attempts']
              ['spell-bane-aura']['degree'] ?? '')
              === 'success'
        )
      )
      ->willReturn(TRUE);
    $adapter = new ParticipantEffectTargetAdapter(
      $store,
      $this->createMock(UnifiedDamageEngine::class),
      $this->createMock(UnifiedStateEffectEngine::class)
    );

    $result = $adapter->applyMutation(
      [
        'scope' => 'participant',
        'id' => 'enemy',
        'participant_id' => 2,
      ],
      [
        'kind' => 'area_save_attempt',
        'resolved_degree' => 'success',
        'value_payload' => [
          'aura_definition_id' => 'spell-bane-aura',
        ],
      ],
      ['encounter_id' => 9]
    );

    $this->assertSame('spell-bane-aura', $result['definition_id']);
    $this->assertSame('success', $result['degree']);
  }

  public function testAppliesResolvedAfflictionThroughParticipantAdapter(): void {
    $afflictions = $this->createMock(AfflictionManager::class);
    $afflictions->expects($this->once())
      ->method('applyResolvedAffliction')
      ->with(
        2,
        $this->callback(
          static fn(array $payload): bool =>
            ($payload['name'] ?? '') === 'Spider Venom'
        ),
        9,
        'failure'
      )
      ->willReturn([
        'affliction_id' => 14,
        'stage' => 1,
        'degree' => 'failure',
        'applied' => TRUE,
      ]);
    $adapter = new ParticipantEffectTargetAdapter(
      store: $this->createMock(CombatEncounterStore::class),
      damageEngine: $this->createMock(UnifiedDamageEngine::class),
      stateEngine: $this->createMock(UnifiedStateEffectEngine::class),
      afflictions: $afflictions
    );

    $result = $adapter->applyMutation(
      [
        'scope' => 'participant',
        'id' => 'target',
        'participant_id' => 2,
      ],
      [
        'kind' => 'affliction_apply',
        'degree' => 'failure',
        'value_payload' => [
          'name' => 'Spider Venom',
        ],
      ],
      ['encounter_id' => 9]
    );

    $this->assertSame(14, $result['result']['affliction_id']);
    $this->assertTrue($result['result']['applied']);
  }

  public function testAppliesTemporaryHpThroughUnifiedHpOwner(): void {
    $damage = $this->createMock(UnifiedDamageEngine::class);
    $damage->expects($this->once())
      ->method('applyTemporaryHpMutation')
      ->with(2, 6, ['action_id' => 'spell:hymn'], 9)
      ->willReturn([
        'temp_hp_before' => 0,
        'temp_hp_after' => 6,
        'applied' => TRUE,
      ]);
    $adapter = new ParticipantEffectTargetAdapter(
      $this->createMock(CombatEncounterStore::class),
      $damage,
      $this->createMock(UnifiedStateEffectEngine::class)
    );

    $result = $adapter->applyMutation(
      [
        'scope' => 'participant',
        'id' => 'target',
        'participant_id' => 2,
      ],
      [
        'kind' => 'temporary_hp',
        'amount' => 6,
        'source' => ['action_id' => 'spell:hymn'],
      ],
      ['encounter_id' => 9]
    );

    $this->assertTrue(
      $result['temporary_hp_result']['applied']
    );
  }

  public function testTransfersThoughtfulGiftToRecipient(): void {
    $inventory = $this->createMock(InventoryManagementService::class);
    $inventory->expects($this->once())
      ->method('transferItemTransaction')
      ->with(
        ['owner_id' => 'caster', 'owner_type' => 'character'],
        [
          'owner_id' => 'ally',
          'owner_type' => 'character',
          'location_type' => 'carried',
        ],
        'item-7',
        1,
        7
      )
      ->willReturn(['success' => TRUE]);
    $adapter = new ParticipantEffectTargetAdapter(
      $this->createMock(CombatEncounterStore::class),
      $this->createMock(UnifiedDamageEngine::class),
      $this->createMock(UnifiedStateEffectEngine::class),
      NULL,
      NULL,
      NULL,
      NULL,
      $inventory
    );

    $result = $adapter->applyMutation(
      [
        'scope' => 'participant',
        'id' => 'ally',
        'participant_id' => 2,
      ],
      [
        'kind' => 'item_transfer',
        'value_payload' => [
          'item_instance_id' => 'item-7',
          'recipient_has_free_hand' => 'no',
        ],
      ],
      [
        'campaign_id' => 7,
        'encounter_id' => 9,
        'source' => [
          'id' => 'caster',
        ],
      ]
    );
    $this->assertSame('at_feet', $result['recipient_placement']);
  }

  public function testOpensMessageChannelThroughCanonicalRoomChatPath(): void {
    $chat = $this->createMock(RoomChatService::class);
    $chat->expects($this->once())
      ->method('openChannel')
      ->with(
        7,
        'room-a',
        'spell:message:target',
        'caster',
        'target',
        'target',
        'message',
        ['range' => 500]
      )
      ->willReturn([
        'success' => TRUE,
        'channel' => [
          'key' => 'spell:message:target',
          'range' => 500,
        ],
        'error' => NULL,
      ]);
    $adapter = new ParticipantEffectTargetAdapter(
      $this->createMock(CombatEncounterStore::class),
      $this->createMock(UnifiedDamageEngine::class),
      $this->createMock(UnifiedStateEffectEngine::class),
      $chat
    );

    $result = $adapter->applyMutation(
      [
        'scope' => 'participant',
        'id' => 'target',
        'participant_id' => 2,
      ],
      [
        'kind' => 'communication_channel_open',
        'source_ability' => 'message',
        'channel_metadata' => ['range' => 500],
      ],
      [
        'campaign_id' => 7,
        'encounter_id' => 9,
        'room_id' => 'room-a',
        'source' => [
          'scope' => 'participant',
          'id' => 'caster',
        ],
      ]
    );

    $this->assertSame(
      'spell:message:target',
      $result['channel']['key']
    );
  }

}
