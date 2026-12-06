<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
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
