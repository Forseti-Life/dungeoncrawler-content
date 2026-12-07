<?php

namespace Drupal\dungeoncrawler_content\EventSubscriber;

use Drupal\dungeoncrawler_content\Event\RoomDiscoveredEvent;
use Drupal\dungeoncrawler_content\Service\LocationPresenceService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Routes room discovery into the location presence authority.
 *
 * Arrival (explore/investigate without Search) objectives are completed only
 * by LocationPresenceService, which also handles movement inside a district.
 */
class ExplorationQuestProgressSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected LocationPresenceService $locationPresence,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents() {
    return [
      RoomDiscoveredEvent::NAME => 'onRoomDiscovered',
    ];
  }

  /**
   * React to room discovery event.
   */
  public function onRoomDiscovered(RoomDiscoveredEvent $event): void {
    $campaign_id = $event->getCampaignId();
    if (!$campaign_id) {
      return;
    }
    $this->locationPresence->syncRoomDiscovery($campaign_id, $event->getRoomId(), [
      $event->getRoomId(),
      $event->getIdentifier(),
      $event->getRoomName(),
      $event->getDungeonId(),
    ]);
  }

}
