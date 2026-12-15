<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\StorylineGenerationService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService;
use Drupal\dungeoncrawler_content\Service\TreasureByLevelService;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * R7 coverage for storyline generation routing through the canonical core.
 *
 * @group dungeoncrawler_content
 * @group storyline
 */
final class StorylineGenerationServiceTest extends UnitTestCase {

  public function testBootstrapQuestUsesExistingCampaignInstance(): void {
    $generator = $this->createMock(QuestGeneratorService::class);
    $generator->expects($this->never())->method('generateQuestFromTemplate');
    $lifecycle = $this->createMock(StorylineQuestLifecycleService::class);
    $lifecycle->expects($this->once())->method('ensureOfferedQuestFromTemplateAndLoad')
      ->with(65, 'quest', $this->isType('callable'))
      ->willReturn(['quest_id' => 'instance']);
    $lifecycle->method('loadQuestById')->willReturn(['quest_id' => 'instance']);
    $manager = $this->createMock(StorylineManagerService::class);
    $service = new class(
      $this->createMock(Connection::class), $this->loggerFactory(), NULL, $manager,
      $this->createMock(CampaignStateService::class), new TreasureByLevelService(),
      $this->createMock(UuidInterface::class), $lifecycle, NULL, $generator
    ) extends StorylineGenerationService {
      protected function buildGenerationContext(int $campaign_id, array $request): array {
        return ['party_level' => 1, 'location_id' => 'start'];
      }

      public function bootstrapQuest(int $campaign_id, array $storyline): ?array {
        return $this->materializeBootstrapQuest($campaign_id, $storyline, []);
      }
    };
    $storyline = [
      'storyline_id' => 'story-instance',
      'storyline_data' => [
        'questline' => ['primary_quest_id' => 'quest'],
      ],
    ];
    $this->assertSame(['quest_id' => 'instance'], $service->bootstrapQuest(65, $storyline));
  }

  public function testBootstrapQuestFailsWhenCampaignInstanceIsMissing(): void {
    $generator = $this->createMock(QuestGeneratorService::class);
    $generator->expects($this->never())->method('generateQuestFromTemplate');
    $lifecycle = $this->createMock(StorylineQuestLifecycleService::class);
    $lifecycle->method('ensureOfferedQuestFromTemplateAndLoad')
      ->willReturnCallback(static fn(int $campaign_id, string $template_id, callable $factory): array => $factory());
    $service = new class(
      $this->createMock(Connection::class), $this->loggerFactory(), NULL,
      $this->createMock(StorylineManagerService::class),
      $this->createMock(CampaignStateService::class), new TreasureByLevelService(),
      $this->createMock(UuidInterface::class), $lifecycle, NULL, $generator
    ) extends StorylineGenerationService {
      public function bootstrapQuest(int $campaign_id, array $storyline): ?array {
        return $this->materializeBootstrapQuest($campaign_id, $storyline, []);
      }
    };

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Generated campaign quest quest is missing from campaign 65.');
    $service->bootstrapQuest(65, [
      'storyline_id' => 'story-instance',
      'storyline_data' => ['questline' => ['primary_quest_id' => 'quest']],
    ]);
  }

  public function testStorylineGenerationHardFailsWhenCanonicalCoreMissing(): void {
    $service = $this->service();

    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('runtime_generation_failed');

    $service->generateStorylinePackage(65, [
      'prompt' => 'Stop a relic cult beneath the city.',
    ]);
  }

  public function testBootstrapGenerationHardFailsWhenCanonicalCoreMissing(): void {
    $service = $this->service();

    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('runtime_generation_failed');

    $service->generateStorylineBootstrapPackage(65, [
      'prompt' => 'Introduce a sewer informant quest lead.',
    ]);
  }

  public function testSummarizeBundleForDiagnosticsBuildsStableCompactIdentifiers(): void {
    $service = new class(
      $this->createMock(Connection::class),
      $this->loggerFactory(),
      NULL,
      $this->createMock(StorylineManagerService::class),
      $this->createMock(CampaignStateService::class),
      new TreasureByLevelService(),
      $this->createMock(UuidInterface::class),
      $this->createMock(StorylineQuestLifecycleService::class)
    ) extends StorylineGenerationService {
      public function exposeSummarizeBundleForDiagnostics(array $bundle): array {
        return $this->summarizeBundleForDiagnostics($bundle);
      }
    };

    $summary = $service->exposeSummarizeBundleForDiagnostics([
      'storyline_definition' => ['template_id' => 'r7-storyline'],
      'quest_templates' => [
        ['template_id' => 'quest-b'],
        ['template_id' => 'quest-a'],
      ],
    ]);

    $this->assertSame('r7-storyline', $summary['storyline_template_id']);
    $this->assertSame('quest-a,quest-b', $summary['quest_template_ids']);
  }

  public function testGeneratedOutlineUsesDistrictAssetsWithoutRoomTopology(): void {
    $method = new \ReflectionMethod(StorylineGenerationService::class, 'validateGeneratedOutlineContracts');
    $service = $this->service();
    $storyline = [
      'asset_references' => [
        ['asset_type' => 'district', 'asset_id' => 'district-a'],
        ['asset_type' => 'npc', 'asset_id' => 'keeper'],
      ],
      'metadata' => ['generated_outline' => [
        'generation_phase' => 'bootstrap',
        'entry_dungeon' => ['district_id' => 'district-a'],
      ]],
    ];
    $this->assertSame([], $method->invoke($service, $storyline));
    $storyline['metadata']['generated_outline'] = [
      'generation_phase' => 'expanded',
      'dungeons' => [[
        'district_id' => 'district-a',
        'location_targets' => [['npc_ids' => ['keeper']]],
      ]],
    ];
    $this->assertSame([], $method->invoke($service, $storyline));
    unset($storyline['asset_references'][0]);
    $this->assertContains(
      "generated district 'district-a' must be declared in asset_references as asset_type=district.",
      $method->invoke($service, $storyline),
    );
    $storyline['metadata']['generated_outline']['dungeons'][0]['rooms'] = [];
    $this->assertContains(
      "outline.dungeons[0] 'district-a' must not contain room topology.",
      $method->invoke($service, $storyline),
    );
  }

  public function testBootstrapExpansionReceivesGeneratedDistrictIdentity(): void {
    $database = $this->createMock(Connection::class);
    $database->method('startTransaction')->willReturn(new \stdClass());
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('createCampaignStoryline')->willReturn(['storyline_id' => 'story']);
    $service = new class(
      $database, $this->loggerFactory(), NULL, $manager,
      $this->createMock(CampaignStateService::class), new TreasureByLevelService(),
      $this->createMock(UuidInterface::class), $this->createMock(StorylineQuestLifecycleService::class)
    ) extends StorylineGenerationService {
      public array $queuedRequest = [];

      public function generateStorylineBootstrapPackage(int $campaign_id, array $request): array {
        return [
          'storyline_definition' => ['metadata' => ['goal' => 'Explore'], 'questline' => ['primary_quest_id' => 'quest']],
          'campaign_outline' => ['entry_dungeon' => ['district_id' => 'district-a']],
          'quest_templates' => [],
        ];
      }

      protected function assertValidGenerationBundle(array $bundle): void {}

      public function persistGeneratedCampaignQuests(int $campaign_id, array $storyline, array $quest_templates, array $request = []): array {
        return [];
      }

      public function enqueueStorylineExpansion(int $campaign_id, string $storyline_id, array $request, bool $auto_start = TRUE): bool {
        $this->queuedRequest = $request;
        return TRUE;
      }
    };

    $service->bootstrapCampaignStoryline(65, ['prompt' => 'Explore', 'activate' => FALSE]);
    $this->assertSame('district-a', $service->queuedRequest['entry_district_id']);
    $this->assertArrayNotHasKey('entry_room_id', $service->queuedRequest);
    $this->assertArrayNotHasKey('entry_dungeon_id', $service->queuedRequest);
  }

  public function testStoredExpansionRejectsLegacyRoomContract(): void {
    $method = new \ReflectionMethod(StorylineGenerationService::class, 'normalizeExpansionJobPayload');
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('district-based request contract');
    $method->invoke($this->service(), ['request' => [
      'prompt' => 'Explore',
      'entry_dungeon_id' => 'old-dungeon',
      'entry_room_id' => 'old-room',
    ]]);
  }

  public function testExpansionRejectsMissingDistrictBeforeQueueing(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Storyline expansion requires an entry_district_id.');
    $this->service()->enqueueStorylineExpansion(65, 'story', ['prompt' => 'Explore'], FALSE);
  }

  public function testGenerationRejectsLegacyRoomEntryRequest(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('requires entry_district_id');
    $this->service()->generateStorylinePackage(65, [
      'prompt' => 'Explore',
      'entry_room_id' => 'old-room',
    ]);
  }

  private function service(): StorylineGenerationService {
    return new StorylineGenerationService(
      $this->createMock(Connection::class),
      $this->loggerFactory(),
      NULL,
      $this->createMock(StorylineManagerService::class),
      $this->createMock(CampaignStateService::class),
      new TreasureByLevelService(),
      $this->createMock(UuidInterface::class),
      $this->createMock(StorylineQuestLifecycleService::class),
      NULL,
      NULL,
      NULL
    );
  }

  private function loggerFactory(): LoggerChannelFactoryInterface {
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    return $factory;
  }

}
