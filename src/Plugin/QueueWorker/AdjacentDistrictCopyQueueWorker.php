<?php

namespace Drupal\dungeoncrawler_content\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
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
final class AdjacentDistrictCopyQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly PublishedDistrictCopyService $districtCopies,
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
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('dungeoncrawler_content.published_district_copy'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (!is_array($data)) {
      throw new \InvalidArgumentException('Adjacent district copy requires an array payload.');
    }
    $this->districtCopies->processAdjacentDistrictCopy($data);
  }

}
