<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Completes a forest/cave campaign bootstrap outside the initiating request.
 *
 * @QueueWorker(
 *   id = "dungeoncrawler_content.forest_cave_campaign_init",
 *   title = @Translation("Forest/cave campaign initialization")
 * )
 */
final class ForestCaveCampaignInitializationQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public const ITEM_KIND = 'forest_cave_campaign_init_v1';

  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    private readonly CampaignInitializationService $campaignInitialization,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('dungeoncrawler_content.campaign_initialization'),
    );
  }

  public function processItem($data): void {
    if (!is_array($data)) {
      throw new \InvalidArgumentException('forest_cave_campaign_init_item_invalid');
    }
    try {
      $this->campaignInitialization->processForestCaveCampaignInitialization($data);
    }
    catch (\Throwable $exception) {
      if (DistrictJobBusyException::isBusy($exception)) {
        throw new DelayedRequeueException(5, DistrictJobBusyException::MESSAGE, 0, $exception);
      }
      throw $exception;
    }
  }

}
