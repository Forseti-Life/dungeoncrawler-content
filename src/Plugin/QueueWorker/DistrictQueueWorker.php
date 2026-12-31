<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Dispatches district queue items to their existing execution handlers.
 *
 * @QueueWorker(
 *   id = "dungeoncrawler_content.district",
 *   title = @Translation("Dungeoncrawler district jobs")
 * )
 */
final class DistrictQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    private readonly QueueWorkerManagerInterface $workers,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self($configuration, $plugin_id, $plugin_definition, $container->get('plugin.manager.queue_worker'));
  }

  public function processItem($data): void {
    if (!is_array($data)) {
      throw new \InvalidArgumentException('district_queue_item_invalid');
    }
    $worker_id = match ($data['kind'] ?? NULL) {
      AuthoredDistrictCopyQueueWorker::ITEM_KIND => 'dungeoncrawler_content.authored_district_copy',
      ForestCaveDistrictQueue::ITEM_KIND => 'dungeoncrawler_content.forest_cave_district',
      ForestCaveCampaignInitializationQueueWorker::ITEM_KIND => 'dungeoncrawler_content.forest_cave_campaign_init',
      NULL => 'dungeoncrawler_content.adjacent_district_copy',
      default => throw new \InvalidArgumentException('district_queue_item_kind_invalid'),
    };
    $this->workers->createInstance($worker_id)->processItem($data);
  }

}
