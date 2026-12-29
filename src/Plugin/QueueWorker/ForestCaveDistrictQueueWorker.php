<?php

namespace Drupal\dungeoncrawler_content\Plugin\QueueWorker;

/**
 * Isolates generated campaign jobs while reusing the district worker.
 *
 * @QueueWorker(
 *   id = "dungeoncrawler_content.forest_cave_district",
 *   title = @Translation("Dungeoncrawler forest and cave districts")
 * )
 */
final class ForestCaveDistrictQueueWorker extends AdjacentDistrictCopyQueueWorker {}
