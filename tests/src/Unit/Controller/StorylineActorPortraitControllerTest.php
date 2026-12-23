<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Controller\StorylineActorPortraitController;
use Drupal\dungeoncrawler_content\Service\CharacterPortraitGenerationService;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
class StorylineActorPortraitControllerTest extends UnitTestCase {

  private function draft(): array {
    return [
      'draft_id' => 'draft-1',
      'revision' => 4,
      'status' => 'editing',
      'payload' => [
        'objects' => [
          'actors' => [
            'generation_specs' => [
              ['actor_id' => 'actor-first', 'character_id' => 42],
            ],
          ],
        ],
      ],
    ];
  }

  public function testGeneratePersistsPortraitIntoEditableDraft(): void {
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraftForViewing')->with('draft-1')->willReturn($this->draft());
    $drafts->expects($this->once())->method('setStorylineActorPortrait')
      ->with('draft-1', 4, 'actor-first', '/files/portrait.webp')
      ->willReturn(['draft' => ['revision' => 5, 'status' => 'editing']]);
    $characters = $this->createMock(CharacterRepository::class);
    $characters->method('loadCharacter')->with(42)->willReturn((object) ['id' => 42]);
    $characters->method('isOwner')->willReturn(TRUE);
    $characters->method('getCharacterData')->willReturn(['portrait_prompt' => 'A weathered scout.']);
    $portraits = $this->createMock(CharacterPortraitGenerationService::class);
    $portraits->expects($this->once())->method('generatePortrait')
      ->willReturn(['storage' => ['stored' => TRUE, 'url' => '/files/portrait.webp']]);
    $controller = new StorylineActorPortraitController(
      $drafts,
      $characters,
      $portraits,
      $this->createMock(AccountProxyInterface::class),
    );

    $response = $controller->generate('draft-1', 'actor-first');

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([
      'data' => [
        'actor_id' => 'actor-first',
        'character_id' => 42,
        'portrait_url' => '/files/portrait.webp',
        'draft_revision' => 5,
        'draft_status' => 'editing',
      ],
    ], json_decode($response->getContent(), TRUE));
  }

  public function testGenerateRejectsNonEditableDraftBeforeCallingProvider(): void {
    $draft = $this->draft();
    $draft['status'] = 'published';
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraftForViewing')->with('draft-1')->willReturn($draft);
    $drafts->expects($this->never())->method('setStorylineActorPortrait');
    $portraits = $this->createMock(CharacterPortraitGenerationService::class);
    $portraits->expects($this->never())->method('generatePortrait');
    $controller = new StorylineActorPortraitController(
      $drafts,
      $this->createMock(CharacterRepository::class),
      $portraits,
      $this->createMock(AccountProxyInterface::class),
    );

    $response = $controller->generate('draft-1', 'actor-first');

    $this->assertSame(409, $response->getStatusCode());
    $body = json_decode($response->getContent(), TRUE);
    $this->assertSame('storyline_draft_not_editable', $body['error']['code']);
  }

  public function testGenerateRejectsStoredPortraitWithoutUrl(): void {
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraftForViewing')->with('draft-1')->willReturn($this->draft());
    $drafts->expects($this->never())->method('setStorylineActorPortrait');
    $characters = $this->createMock(CharacterRepository::class);
    $characters->method('loadCharacter')->with(42)->willReturn((object) ['id' => 42]);
    $characters->method('isOwner')->willReturn(TRUE);
    $characters->method('getCharacterData')->willReturn([]);
    $portraits = $this->createMock(CharacterPortraitGenerationService::class);
    $portraits->method('generatePortrait')->willReturn(['storage' => ['stored' => TRUE, 'url' => '']]);
    $controller = new StorylineActorPortraitController(
      $drafts,
      $characters,
      $portraits,
      $this->createMock(AccountProxyInterface::class),
    );

    $response = $controller->generate('draft-1', 'actor-first');

    $this->assertSame(503, $response->getStatusCode());
    $body = json_decode($response->getContent(), TRUE);
    $this->assertSame('portrait_url_missing', $body['error']['code']);
  }

  public function testGenerateReturnsConflictWhenDraftStopsBeingEditable(): void {
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraftForViewing')->with('draft-1')->willReturn($this->draft());
    $drafts->method('setStorylineActorPortrait')
      ->willThrowException(new \DomainException('storyline_draft_not_editable'));
    $characters = $this->createMock(CharacterRepository::class);
    $characters->method('loadCharacter')->with(42)->willReturn((object) ['id' => 42]);
    $characters->method('isOwner')->willReturn(TRUE);
    $characters->method('getCharacterData')->willReturn([]);
    $portraits = $this->createMock(CharacterPortraitGenerationService::class);
    $portraits->method('generatePortrait')
      ->willReturn(['storage' => ['stored' => TRUE, 'url' => '/files/portrait.webp']]);
    $controller = new StorylineActorPortraitController(
      $drafts,
      $characters,
      $portraits,
      $this->createMock(AccountProxyInterface::class),
    );

    $response = $controller->generate('draft-1', 'actor-first');

    $this->assertSame(409, $response->getStatusCode());
    $body = json_decode($response->getContent(), TRUE);
    $this->assertSame('storyline_draft_not_editable', $body['error']['code']);
  }

}
