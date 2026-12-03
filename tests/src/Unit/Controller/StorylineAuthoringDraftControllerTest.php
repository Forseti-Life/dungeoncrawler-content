<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\dungeoncrawler_content\Controller\StorylineAuthoringDraftController;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @group dungeoncrawler_content
 */
class StorylineAuthoringDraftControllerTest extends UnitTestCase {

  public function testSaveReturnsOwnershipProjectionSoEditingCanContinue(): void {
    $payload = ['objects' => ['actors' => ['generation_specs' => []]]];
    $view = [
      'draft_id' => 'story', 'revision' => 2, 'payload' => $payload,
      'can_edit' => TRUE, 'is_owner' => TRUE,
    ];
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->expects($this->once())->method('saveDraft')
      ->with('story', 1, $payload)
      ->willReturn(['draft_id' => 'story', 'revision' => 2, 'payload' => $payload]);
    $drafts->expects($this->once())->method('getDraftForViewing')
      ->with('story')->willReturn($view);
    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->expects($this->once())->method('validate')
      ->with('token', CsrfRequestHeaderAccessCheck::TOKEN_KEY)->willReturn(TRUE);
    $controller = new StorylineAuthoringDraftController($drafts, $csrf);
    $request = Request::create('/save', 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_X_CSRF_TOKEN' => 'token',
    ], json_encode(['expected_revision' => 1, 'payload' => $payload]));

    $response = $controller->saveDraft('story', $request);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['data' => $view], json_decode($response->getContent(), TRUE));
  }

}
