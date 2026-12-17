<?php

namespace Drupal\dungeoncrawler_content\Commands;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for canonical catalog administration.
 */
class CatalogCommands extends DrushCommands {

  public function __construct(
    protected CanonicalCatalogService $catalog,
    protected AccountProxyInterface $currentUser,
    LoggerChannelFactoryInterface $logger_factory,
  ) {
    parent::__construct();
    $logger_factory->get('dungeoncrawler_content');
  }

  /**
   * Imports a seed catalog set into the canonical database.
   *
   * @param string $set_key
   *   Catalog set key, for example objective_types.
   *
   * @command dungeoncrawler_content:catalog:import
   * @aliases dc:catalog:import
   * @usage dungeoncrawler_content:catalog:import objective_types
   *   Publish the objective_types seed when content changed.
   */
  public function import(string $set_key): int {
    try {
      $result = $this->catalog->importSeed($set_key, $this->currentUser);
    }
    catch (\Throwable $exception) {
      $this->io()->error($exception->getMessage());
      return self::EXIT_FAILURE;
    }
    $state = $result['changed'] ? 'published' : 'unchanged';
    $this->io()->success(sprintf(
      '%s %s version %s (%s)',
      $result['set_key'],
      $state,
      $result['set_version'],
      $result['source_hash'],
    ));
    return self::EXIT_SUCCESS;
  }

}
