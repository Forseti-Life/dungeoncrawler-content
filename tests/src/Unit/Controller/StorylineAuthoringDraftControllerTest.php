<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\dungeoncrawler_content\Controller\StorylineAuthoringDraftController;
use Drupal\dungeoncrawler_content\Exception\StorylineDraftValidationException;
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
      ->willReturn($view);
    $drafts->expects($this->never())->method('getDraftForViewing');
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

  public function testSaveDefersChecksWithoutAcceptingAFullPayload(): void {
    $view = [
      'draft_id' => 'story',
      'revision' => 2,
      'payload' => ['process_flow' => ['narrative_architecture' => [
        'deferred_checks' => ['content_conflicts'],
      ]]],
    ];
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->expects($this->once())->method('deferProgressChecks')
      ->with('story', 1, ['content_conflicts'])
      ->willReturn($view);
    $drafts->expects($this->never())->method('saveDraft');
    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->method('validate')->willReturn(TRUE);
    $controller = new StorylineAuthoringDraftController($drafts, $csrf);
    $request = Request::create('/save', 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_X_CSRF_TOKEN' => 'token',
    ], json_encode([
      'expected_revision' => 1,
      'deferred_check_ids' => ['content_conflicts'],
    ]));

    $response = $controller->saveDraft('story', $request);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['data' => $view], json_decode($response->getContent(), TRUE));
  }

  public function testRenameIdentityReturnsServiceResult(): void {
    $result = [
      'draft' => ['draft_id' => 'story', 'revision' => 3],
      'renamed' => ['kind' => 'task', 'old_id' => 'task-rock', 'new_id' => 'task-boulder'],
      'referrers' => 2,
      'references_rewritten' => 3,
    ];
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->expects($this->once())->method('renameDraftIdentifier')
      ->with('story', 2, 'task', 'task-rock', 'task-boulder')
      ->willReturn($result);
    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->expects($this->once())->method('validate')->willReturn(TRUE);
    $controller = new StorylineAuthoringDraftController($drafts, $csrf);
    $request = Request::create('/rename', 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_X_CSRF_TOKEN' => 'token',
    ], json_encode([
      'expected_revision' => 2,
      'kind' => 'task',
      'old_id' => 'task-rock',
      'new_id' => 'task-boulder',
    ]));

    $response = $controller->renameIdentity('story', $request);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['data' => $result], json_decode($response->getContent(), TRUE));
  }

  public function testRenameIdentityMapsValidationExceptionTo422WithFindings(): void {
    $findings = [[
      'severity' => 'error',
      'code' => 'draft_id_reserved_word',
      'entity_type' => 'task',
      'entity_id' => 'available',
      'message' => 'Identifier uses a reserved word.',
    ]];
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->expects($this->once())->method('renameDraftIdentifier')
      ->willThrowException(new StorylineDraftValidationException('storyline_draft_identifier_invalid', $findings));
    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->expects($this->once())->method('validate')->willReturn(TRUE);
    $controller = new StorylineAuthoringDraftController($drafts, $csrf);
    $request = Request::create('/rename', 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_X_CSRF_TOKEN' => 'token',
    ], json_encode([
      'expected_revision' => 2,
      'kind' => 'task',
      'old_id' => 'task-rock',
      'new_id' => 'available',
    ]));

    $response = $controller->renameIdentity('story', $request);

    $this->assertSame(422, $response->getStatusCode());
    $body = json_decode($response->getContent(), TRUE);
    $this->assertSame('storyline_draft_identifier_invalid', $body['error']['code']);
    $this->assertSame($findings, $body['error']['findings']);
  }

  public function testResolveIdentityRemovalRequiresIdentityFieldsAndMode(): void {
    $result = [
      'draft' => ['draft_id' => 'story', 'revision' => 4],
      'removed' => ['kind' => 'task', 'id' => 'task-rock', 'mode' => 'unlink_and_delete'],
      'referrers_unlinked' => 2,
      'tombstones' => [['kind' => 'task', 'id' => 'task-rock']],
      'findings' => [],
    ];
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->expects($this->once())->method('resolveDraftIdentityRemoval')
      ->with('story', 3, 'task', 'task-rock', 'unlink_and_delete')
      ->willReturn($result);
    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->method('validate')->willReturn(TRUE);
    $controller = new StorylineAuthoringDraftController($drafts, $csrf);
    $request = Request::create('/remove', 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_X_CSRF_TOKEN' => 'token',
    ], json_encode([
      'expected_revision' => 3,
      'kind' => 'task',
      'id' => 'task-rock',
      'mode' => 'unlink_and_delete',
    ]));
    $response = $controller->resolveIdentityRemoval('story', $request);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['data' => $result], json_decode($response->getContent(), TRUE));

    $empty_drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $empty_drafts->expects($this->never())->method('resolveDraftIdentityRemoval');
    $controller = new StorylineAuthoringDraftController($empty_drafts, $csrf);
    $invalid = Request::create('/remove', 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_X_CSRF_TOKEN' => 'token',
    ], json_encode(['expected_revision' => 3, 'kind' => 'task']));
    $invalid_response = $controller->resolveIdentityRemoval('story', $invalid);
    $this->assertSame(400, $invalid_response->getStatusCode());
    $this->assertSame('storyline_draft_identity_removal_required', json_decode($invalid_response->getContent(), TRUE)['error']['code']);
  }

}
