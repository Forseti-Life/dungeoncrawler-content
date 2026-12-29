<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Routes district ledger jobs to the single queue owned by their source.
 */
final class DistrictGenerationQueueDispatcher implements DistrictGenerationQueueDispatcherInterface {

  public function __construct(
    private readonly ForestCaveDistrictQueue $forestCaveQueue,
  ) {}

  public function enqueue(array $job): bool {
    if (($job['source_kind'] ?? NULL) === DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE
      && ($job['profile_id'] ?? NULL) === ForestCaveDistrictQueue::PROFILE_ID) {
      return $this->forestCaveQueue->enqueuePlanned($job);
    }
    throw new \DomainException('district_generation_queue_unsupported:' . implode(':', [
      (string) ($job['source_kind'] ?? ''),
      (string) ($job['profile_id'] ?? ''),
    ]));
  }

}
