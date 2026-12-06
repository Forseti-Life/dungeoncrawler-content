<?php

namespace Drupal\dungeoncrawler_content\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\dungeoncrawler_content\Service\H3ProjectionQueueService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Retired worker retained for cached plugin definitions.
 */
final class H3ProjectionHydrationQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly H3ProjectionQueueService $projectionQueueService,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('dungeoncrawler_content.h3_projection_queue'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    throw new \RuntimeException('H3 projection hydration queue worker is retired; queued items must not be processed.');
  }

}
