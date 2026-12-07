<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\RoomChat\RoomNpcProfileGatherer;
use Drupal\dungeoncrawler_content\Service\RoomChatServiceConversationStateAndQuestActivationTrait;
use Drupal\Tests\UnitTestCase;

class RoomNpcProfileGathererTest extends UnitTestCase {

  public function testRuntimeIdentityWinsOverSharedSourceAndName(): void {
    $entities = [
      ['entity_instance_id' => 'placed-1', 'entity_ref' => ['content_id' => 'guard'], 'name' => 'Guard'],
      ['entity_instance_id' => 'placed-2', 'entity_ref' => ['content_id' => 'guard'], 'name' => 'Guard'],
    ];
    $this->assertSame($entities[1], RoomNpcProfileGatherer::findTargetEntity($entities, 'placed-2'));
    $this->expectExceptionMessage('room_chat_actor_reference_ambiguous:guard');
    RoomNpcProfileGatherer::findTargetEntity($entities, 'guard');
  }

  public function testGatherLoadsProfilesByRuntimeInstance(): void {
    $entities = [
      ['entity_instance_id' => 'placed-1', 'entity_ref' => ['content_id' => 'guard'], 'entity_type' => 'npc', 'placement' => ['room_id' => 'room']],
      ['entity_instance_id' => 'placed-2', 'entity_ref' => ['content_id' => 'guard'], 'entity_type' => 'npc', 'placement' => ['room_id' => 'room']],
      ['entity_instance_id' => 'creature-1', 'entity_ref' => ['content_type' => 'creature'], 'placement' => ['room_id' => 'room']],
      ['entity_instance_id' => 'pc-1', 'entity_type' => 'player_character', 'placement' => ['room_id' => 'room']],
      ['entity_instance_id' => 'creature-2', 'entity_type' => 'creature', 'placement' => ['room_id' => 'elsewhere']],
    ];
    $loaded = [];
    $result = RoomNpcProfileGatherer::gather(
      1, 'room', ['entities' => $entities],
      static function (string $ref) use (&$loaded): array {
        $loaded[] = $ref;
        return ['display_name' => 'Guard'];
      },
      static function (array &$result, array &$seen, array &$names, string $ref, array $entity, array $profile): void {
        $seen[$ref] = TRUE;
        $result[] = $ref;
      },
      static fn(): array => [],
      static fn(): array => [],
      static fn(): NULL => NULL
    );
    $this->assertSame(['placed-1', 'placed-2', 'creature-1'], $loaded);
    $this->assertSame($loaded, $result);
  }

  public function testGatherSurfacesActorResolutionFailures(): void {
    $this->expectExceptionMessage('ambiguous actor');
    RoomNpcProfileGatherer::gather(
      1, 'room', [], static fn(): NULL => NULL, static fn() => NULL,
      static function (): array { throw new \RuntimeException('ambiguous actor'); },
      static fn(): array => [], static fn(): NULL => NULL
    );
  }

  public function testDistinctInstancesWithSameNameRemainDistinct(): void {
    $register = new class {
      use RoomChatServiceConversationStateAndQuestActivationTrait;

      public function add(array &$result, array &$seen, array &$names, string $ref): void {
        $this->registerGatheredRoomNpc($result, $seen, $names, $ref, [], ['display_name' => 'Guard']);
      }
    };
    $result = $seen = $names = [];
    $register->add($result, $seen, $names, 'placed-1');
    $register->add($result, $seen, $names, 'placed-2');
    $this->assertSame(['placed-1', 'placed-2'], array_column($result, 'entity_ref'));
  }

}
