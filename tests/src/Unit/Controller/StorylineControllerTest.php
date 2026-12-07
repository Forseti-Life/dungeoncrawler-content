<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Database\Transaction\TransactionManagerInterface;
use Drupal\dungeoncrawler_content\Controller\StorylineController;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\dungeoncrawler_content\Service\StorylineGenerationService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Controller\StorylineController
 */
class StorylineControllerTest extends UnitTestCase {

  public function testInlineStorylineCopiesQuestsBeforeSeedingContacts(): void {
    $storyline_manager = $this->createMock(StorylineManagerService::class);
    $relationship_manager = $this->createMock(RelationshipManagerService::class);
    $generator = $this->createMock(StorylineGenerationService::class);
    $database = $this->createMock(Connection::class);
    $database->method('transactionManager')->willReturn($this->createMock(TransactionManagerInterface::class));
    $database->method('startTransaction')->willReturn(new Transaction($database, 'test', 'test'));
    $storyline = ['storyline_id' => 'inline'];
    $copied = FALSE;
    $storyline_manager->expects($this->once())->method('createCampaignStoryline')->willReturn($storyline);
    $realized_storyline = $storyline + ['contacts_realized' => TRUE];
    $storyline_manager->expects($this->once())->method('realizeCampaignStorylineActors')
      ->with(65, $storyline)->willReturn($realized_storyline);
    $storyline_manager->expects($this->once())->method('instantiatePublishedStorylineQuests')
      ->with(65, $realized_storyline)->willReturnCallback(static function () use (&$copied): void {
        $copied = TRUE;
      });
    $relationship_manager->expects($this->once())->method('seedLibraryRelationships')
      ->willReturnCallback(function () use (&$copied): int {
        $this->assertTrue($copied);
        return 0;
      });
    $controller = new StorylineController($storyline_manager, $relationship_manager, $generator, $database);
    $response = $controller->createCampaignStoryline(65, Request::create('/', 'POST', [], [], [], [], '{"name":"Inline"}'));
    $this->assertSame(201, $response->getStatusCode());
  }

  public function testInlineStorylineRollsBackWhenQuestCopyFails(): void {
    $storyline_manager = $this->createMock(StorylineManagerService::class);
    $relationship_manager = $this->createMock(RelationshipManagerService::class);
    $database = $this->createMock(Connection::class);
    $transaction_manager = $this->createMock(TransactionManagerInterface::class);
    $transaction_manager->expects($this->once())->method('rollback')->with('test', 'test');
    $database->method('transactionManager')->willReturn($transaction_manager);
    $database->method('startTransaction')->willReturn(new Transaction($database, 'test', 'test'));
    $storyline_manager->method('createCampaignStoryline')->willReturn(['storyline_id' => 'inline']);
    $storyline_manager->method('realizeCampaignStorylineActors')->willReturn(['storyline_id' => 'inline']);
    $storyline_manager->method('instantiatePublishedStorylineQuests')->willThrowException(new \RuntimeException('missing publication'));
    $relationship_manager->expects($this->never())->method('seedLibraryRelationships');
    $controller = new StorylineController($storyline_manager, $relationship_manager, $this->createMock(StorylineGenerationService::class), $database);
    $response = $controller->createCampaignStoryline(65, Request::create('/', 'POST', [], [], [], [], '{"name":"Inline"}'));
    $this->assertSame(500, $response->getStatusCode());
  }

  /**
   * @covers ::generateCampaignStoryline
   */
  public function testGenerateCampaignStorylineCreatesStorylineFromGeneratedPackage(): void {
    $storyline_manager = $this->createMock(StorylineManagerService::class);
    $relationship_manager = $this->createMock(RelationshipManagerService::class);
    $generator = $this->createMock(StorylineGenerationService::class);
    $database = $this->createMock(Connection::class);
    $database->method('transactionManager')->willReturn($this->createMock(TransactionManagerInterface::class));
    $transaction = new Transaction($database, 'test', 'test');
    $database->method('startTransaction')->willReturn($transaction);

    $package = [
      'storyline_definition' => [
        'name' => 'Generated Arc',
        'template_id' => 'generated-arc',
      ],
      'quest_templates' => [
        ['template_id' => 'generated-room-1-quest', 'name' => 'Generated Room 1'],
      ],
      'generation_source' => 'fallback',
      'campaign_outline' => [
        'goal' => 'Stop the tyrant.',
      ],
    ];
    $created_storyline = ['storyline_id' => 'generated-arc-65', 'name' => 'Generated Arc'];

    $generator->expects($this->once())
      ->method('generateStorylinePackage')
      ->with(65, $this->callback(static fn(array $payload): bool => ($payload['prompt'] ?? '') === 'Stop the tyrant'))
      ->willReturn($package);
    $generator->expects($this->once())
      ->method('persistGeneratedCampaignQuests')
      ->with(65, $created_storyline, $package['quest_templates'], $this->isType('array'))
      ->willReturn($package['quest_templates']);

    $storyline_manager->expects($this->once())
      ->method('createCampaignStoryline')
      ->with(65, $package['storyline_definition'], $this->callback(static fn(array $payload): bool => ($payload['prompt'] ?? '') === 'Stop the tyrant'))
      ->willReturn($created_storyline);

    $relationship_manager->expects($this->once())->method('seedLibraryRelationships')->with(65);
    $relationship_manager->expects($this->once())->method('seedStorylineContacts')->with(65, $created_storyline);
    $relationship_manager->expects($this->once())->method('refreshCampaignStorylineContacts')->with(65, 'npc_tavern_keeper');

    $controller = new StorylineController($storyline_manager, $relationship_manager, $generator, $database);
    $response = $controller->generateCampaignStoryline(65, Request::create(
      '/api/campaign/65/storylines/generate',
      'POST',
      [],
      [],
      [],
      [],
      json_encode(['prompt' => 'Stop the tyrant'])
    ));
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(201, $response->getStatusCode());
    $this->assertTrue($data['success']);
    $this->assertSame('fallback', $data['generation_source']);
    $this->assertSame('generated-arc-65', $data['storyline']['storyline_id']);
  }

  /**
   * @covers ::bootstrapCampaignStoryline
   */
  public function testBootstrapCampaignStorylineQueuesExpansion(): void {
    $storyline_manager = $this->createMock(StorylineManagerService::class);
    $relationship_manager = $this->createMock(RelationshipManagerService::class);
    $generator = $this->createMock(StorylineGenerationService::class);
    $database = $this->createMock(Connection::class);

    $generator->expects($this->once())
      ->method('bootstrapCampaignStoryline')
      ->with(65, $this->callback(static fn(array $payload): bool => ($payload['prompt'] ?? '') === 'Find me a relic storyline'))
      ->willReturn([
        'storyline' => ['storyline_id' => 'bootstrap-arc-65', 'name' => 'Bootstrap Arc'],
        'generation_source' => 'fallback',
        'campaign_outline' => ['generation_phase' => 'bootstrap'],
        'quest_templates' => [['template_id' => 'bootstrap-room-1-quest']],
        'expansion_queued' => TRUE,
      ]);

    $controller = new StorylineController($storyline_manager, $relationship_manager, $generator, $database);
    $response = $controller->bootstrapCampaignStoryline(65, Request::create(
      '/api/campaign/65/storylines/bootstrap',
      'POST',
      [],
      [],
      [],
      [],
      json_encode(['prompt' => 'Find me a relic storyline'])
    ));
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(201, $response->getStatusCode());
    $this->assertTrue($data['success']);
    $this->assertTrue($data['expansion_queued']);
    $this->assertSame('bootstrap-arc-65', $data['storyline']['storyline_id']);
  }

}
