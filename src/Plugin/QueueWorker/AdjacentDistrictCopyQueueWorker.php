<?php

namespace Drupal\dungeoncrawler_content\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Copies connected districts into a campaign in the background.
 *
 * @QueueWorker(
 *   id = "dungeoncrawler_content.adjacent_district_copy",
 *   title = @Translation("Dungeoncrawler adjacent district copy"),
 *   cron = {"time" = 30}
 * )
 */
class AdjacentDistrictCopyQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly PublishedDistrictCopyService $districtCopies,
    private readonly ?ForestCaveDistrictQueue $generatedDistricts = NULL,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): self {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('dungeoncrawler_content.published_district_copy'),
      $container->has('dungeoncrawler_content.forest_cave_district_queue')
        ? $container->get('dungeoncrawler_content.forest_cave_district_queue')
        : NULL,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (!is_array($data)) {
      throw new \InvalidArgumentException('Adjacent district copy requires an array payload.');
    }
    try {
      if (($data['kind'] ?? NULL) === ForestCaveDistrictQueue::ITEM_KIND) {
        if ($this->generatedDistricts === NULL) {
          throw new \RuntimeException('forest_cave_district_provisioner_unavailable');
        }
        $this->generatedDistricts->process($data);
        return;
      }
      $this->districtCopies->processAdjacentDistrictCopy($data);
    }
    catch (\Throwable $exception) {
      if (DistrictJobBusyException::isBusy($exception)) {
        throw new DelayedRequeueException(5, DistrictJobBusyException::MESSAGE, 0, $exception);
      }
      throw $exception;
    }
  }

}
