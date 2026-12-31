<?php

declare(strict_types=1);

$processed = \Drupal::service('dungeoncrawler_content.district_queue_drainer')->drain();
echo 'Processed ', $processed, " district queue items.\n";
