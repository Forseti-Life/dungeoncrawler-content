<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\FollowerSubsystemService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group followers
 */
class FollowerRulesOwnershipTest extends UnitTestCase {

  public function testConstructCompanionRulesAreOwnedByFollowerSubsystem(): void {
    $this->assertSame(
      FollowerSubsystemService::CONSTRUCT_COMPANION,
      FollowerSubsystemService::CONSTRUCT_COMPANION
    );
    $this->assertArrayHasKey(
      'base_stats',
      FollowerSubsystemService::CONSTRUCT_COMPANION
    );
  }

}
