<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Controller\CharacterViewController;
use Drupal\dungeoncrawler_content\Service\CharacterCanonicalizer;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\ActorStateService;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\FeatLibraryService;
use Drupal\dungeoncrawler_content\Service\FollowerSubsystemService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\NpcPsychologyService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\Tests\UnitTestCase;

/**
 * Unit tests for CharacterViewController state-slice normalization.
 *
 * @group dungeoncrawler_content
 * @group character
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Controller\CharacterViewController
 */
class CharacterViewControllerStateSliceTest extends UnitTestCase {

  protected function buildController(
    ?QuestTrackerService $quest_tracker = NULL,
    ?QuestGeneratorService $quest_generator = NULL
  ): CharacterViewController {
    return new CharacterViewController(
      $this->createMock(CharacterRepository::class),
      $this->createMock(CharacterCanonicalizer::class),
      $this->createMock(ActorStateService::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(FeatLibraryService::class),
      $this->createMock(RelationshipManagerService::class),
      $this->createMock(NpcPsychologyService::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(FollowerSubsystemService::class),
      $this->createMock(Connection::class),
      $this->createMock(TimeInterface::class),
      $quest_tracker,
      $quest_generator,
    );
  }

  /**
   * @covers ::buildCampaignQuestPayload
   * @covers ::resolveQuestSheetObjectives
   */
  public function testCampaignQuestPayloadUsesResolvedRuntimeCharacter(): void {
    $active = ['quest_id' => 'active-quest', 'status' => 'active'];
    $offered = ['quest_id' => 'offered-quest', 'status' => 'offered'];
    $lead = ['quest_id' => 'lead-quest', 'status' => 'lead'];
    $completed = [
      'quest_id' => 'completed-quest',
      'status' => 'completed',
      'completed_at' => 123,
    ];
    $tracker = $this->createMock(QuestTrackerService::class);
    $tracker->expects($this->once())
      ->method('getCharacterQuestTracking')
      ->with(1171, 8500)
      ->willReturn([$active, $offered, $lead, $completed]);
    $generator = $this->createMock(QuestGeneratorService::class);
    $generator->expects($this->once())
      ->method('buildQuestSummaryPayload')
      ->with(
        'room-1',
        [$active],
        [$offered],
        [$lead],
        1171,
        [$completed]
      )
      ->willReturn([
        'active' => [[
          'quest_id' => 'active-quest',
          'current_phase' => 2,
          'objective_states' => [
            ['phase' => 1, 'objectives' => [['objective_id' => 'old']]],
            ['phase' => 2, 'objectives' => [['objective_id' => 'current']]],
          ],
          'quest_data' => ['description' => 'Runtime quest'],
        ]],
        'offers' => [],
        'leads' => [],
        'completed' => [],
      ]);

    $controller = $this->buildController($tracker, $generator);
    $method = new \ReflectionMethod($controller, 'buildCampaignQuestPayload');
    $method->setAccessible(TRUE);

    $payload = $method->invoke($controller, 1171, 8500, 'room-1');

    $this->assertCount(1, $payload);
    $this->assertSame('Runtime quest', $payload[0]['description']);
    $this->assertSame(
      [['objective_id' => 'current']],
      $payload[0]['objectives']
    );
  }

  /**
   * @covers ::buildCampaignQuestPayload
   */
  public function testCampaignQuestPayloadRequiresQuestServices(): void {
    $controller = $this->buildController();
    $method = new \ReflectionMethod($controller, 'buildCampaignQuestPayload');
    $method->setAccessible(TRUE);

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('Quest services are required');
    $method->invoke($controller, 1171, 8500, NULL);
  }

}
