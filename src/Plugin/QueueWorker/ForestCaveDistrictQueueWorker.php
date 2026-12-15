<?php

namespace Drupal\dungeoncrawler_content\Plugin\QueueWorker;

/**
 * Isolates generated campaign jobs while reusing the district worker.
 *
 * @QueueWorker(
 *   id = "dungeoncrawler_content.forest_cave_district",
 *   title = @Translation("Dungeoncrawler forest and cave districts"),
 *   cron = {"time" = 30}
 * )
 */
final class ForestCaveDistrictQueueWorker extends AdjacentDistrictCopyQueueWorker {}
