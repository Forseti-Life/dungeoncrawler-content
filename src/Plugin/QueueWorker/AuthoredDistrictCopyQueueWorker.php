<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException;
use Drupal\dungeoncrawler_content\Service\NativeH3DistrictLoader;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Processes queued canonical district copies for the H3 scope loader.
 *
 * @QueueWorker(
 *   id = "dungeoncrawler_content.authored_district_copy",
 *   title = @Translation("Authored district copy"),
 *   cron = {"time" = 30}
 * )
 */
final class AuthoredDistrictCopyQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public const ITEM_KIND = 'authored_district_copy_v1';
  public const QUEUE_ID = 'dungeoncrawler_content.authored_district_copy';

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly NativeH3DistrictLoader $loader,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('dungeoncrawler_content.native_h3_district_loader'),
    );
  }

  public function processItem($data): void {
    if (!is_array($data) || ($data['kind'] ?? NULL) !== self::ITEM_KIND || !is_array($data['request'] ?? NULL)) {
      throw new \InvalidArgumentException('authored_district_copy_item_invalid');
    }
    try {
      $this->loader->processQueuedJob($data['request']);
    }
    catch (\Throwable $exception) {
      if (DistrictJobBusyException::isBusy($exception)) {
        throw new DelayedRequeueException(5, DistrictJobBusyException::MESSAGE, 0, $exception);
      }
      throw $exception;
    }
  }

}
