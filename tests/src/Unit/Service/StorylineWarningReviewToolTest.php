<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\KeyValueStore\KeyValueMemoryFactory;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmHarnessService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorWarningReview;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\StorylineWarningReviewTool;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class StorylineWarningReviewToolTest extends UnitTestCase {

  public function testInspectAcceptAndReopenCurrentWarning(): void {
    [$inspect, $decide, $context] = $this->fixture();
    $inspection = $inspect->execute([], $context);
    $id = array_key_first($inspection['warnings']);
    $this->assertSame(3, $inspection['revision']);
    $this->assertSame('A warning.', $inspection['warnings'][$id]['message']);
    $this->assertFalse($inspection['warnings'][$id]['accepted']);
    $this->assertSame(['An error.'], $inspection['errors']);

    $arguments = ['expected_revision' => 2, 'warning_id' => $id, 'decision' => 'accept'];
    $this->assertSame('accept', $decide->execute($arguments, $context)['decision']);
    $this->assertTrue($inspect->execute([], $context)['warnings'][$id]['accepted']);
    $arguments['decision'] = 'reopen';
    $this->assertSame('reopen', $decide->execute($arguments, $context)['decision']);
    $this->assertFalse($inspect->execute([], $context)['warnings'][$id]['accepted']);
  }

  public function testDecisionRefreshesAndStoresValidationBeforeReturningStatus(): void {
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('hasPermission')->willReturn(TRUE);
    $account->method('id')->willReturn(7);
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(['draft_id' => '11111111-1111-4111-8111-111111111111', 'revision' => 3, 'status' => 'editing']);
    $drafts->method('validateDraft')->willReturn(['warnings' => ['A warning.'], 'errors' => []]);
    $drafts->expects($this->once())
      ->method('validateAndStoreDraft')
      ->with('11111111-1111-4111-8111-111111111111', 'editing')
      ->willReturn(['warnings' => ['A warning.'], 'errors' => []]);
    $drafts->expects($this->once())
      ->method('persistedDraftStatus')
      ->with('11111111-1111-4111-8111-111111111111')
      ->willReturn(['completion_percent' => 75]);
    $drafts->expects($this->never())->method('persistCurrentStatus');
    $context = new StorylineBuilderGmToolContext(
      '11111111-1111-4111-8111-111111111111',
      'editing',
      $drafts,
      $this->createMock(CanonicalDefinitionService::class),
    );
    $tool = new StorylineWarningReviewTool(
      new EditorWarningReview(new KeyValueMemoryFactory()),
      $account,
      TRUE,
    );
    $warning_id = hash('sha256', json_encode(['message' => 'A warning.']));

    $result = $tool->execute([
      'expected_revision' => 3,
      'warning_id' => $warning_id,
      'decision' => 'accept',
    ], $context);

    $this->assertSame(['completion_percent' => 75], $result['current_state']);
  }

  public function testAcceptingInstitutionWarningDefersInstitutionChecklist(): void {
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('hasPermission')->willReturn(TRUE);
    $account->method('id')->willReturn(7);
    $finding = [
      'severity' => 'warning',
      'code' => 'institution_seat_missing',
      'message' => 'Institution Village Watch has no seat reference.',
    ];
    $draft = [
      'draft_id' => '11111111-1111-4111-8111-111111111111',
      'revision' => 3,
      'status' => 'editing',
      'payload' => [
        'process_flow' => [
          'narrative_architecture' => [
            'deferred_checks' => ['content_items'],
          ],
        ],
      ],
    ];
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn($draft);
    $drafts->method('validateDraft')->willReturn(['findings' => [$finding], 'errors' => []]);
    $drafts->method('persistedDraftStatus')->willReturn(['completion_percent' => 100]);
    $drafts->expects($this->once())
      ->method('saveDraft')
      ->with(
        '11111111-1111-4111-8111-111111111111',
        3,
        $this->callback(static function (array $payload): bool {
          $deferred = $payload['process_flow']['narrative_architecture']['deferred_checks'] ?? [];
          return $deferred === ['content_items', 'content_institution_seats'];
        }),
      );
    $drafts->expects($this->once())
      ->method('validateAndStoreDraft')
      ->with('11111111-1111-4111-8111-111111111111', 'editing')
      ->willReturn(['findings' => [$finding], 'errors' => []]);
    $context = new StorylineBuilderGmToolContext(
      '11111111-1111-4111-8111-111111111111',
      'editing',
      $drafts,
      $this->createMock(CanonicalDefinitionService::class),
    );
    $tool = new StorylineWarningReviewTool(
      new EditorWarningReview(new KeyValueMemoryFactory()),
      $account,
      TRUE,
    );
    $warning_id = $this->warningId($finding);

    $result = $tool->execute([
      'expected_revision' => 3,
      'warning_id' => $warning_id,
      'decision' => 'accept',
    ], $context);

    $this->assertSame('accept', $result['decision']);
    $this->assertSame(['completion_percent' => 100], $result['current_state']);
  }

  public function testAcceptingPrefixedCodeWarningDefersMappedChecklist(): void {
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('hasPermission')->willReturn(TRUE);
    $account->method('id')->willReturn(7);
    $finding = [
      'severity' => 'warning',
      'stage' => 'world_placement',
      'code' => '',
      'message' => '[DCV_NAV_ENTRY_DISTRICT_MISSING] Navigation entry must name an existing district.',
    ];
    $draft = [
      'draft_id' => '11111111-1111-4111-8111-111111111111',
      'revision' => 3,
      'status' => 'editing',
      'payload' => [
        'process_flow' => [
          'narrative_architecture' => [
            'deferred_checks' => ['content_items'],
          ],
        ],
      ],
    ];
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn($draft);
    $drafts->method('validateDraft')->willReturn(['findings' => [$finding], 'errors' => []]);
    $drafts->method('persistedDraftStatus')->willReturn(['completion_percent' => 100]);
    $drafts->expects($this->once())
      ->method('saveDraft')
      ->with(
        '11111111-1111-4111-8111-111111111111',
        3,
        $this->callback(static function (array $payload): bool {
          $deferred = $payload['process_flow']['narrative_architecture']['deferred_checks'] ?? [];
          return $deferred === ['content_items', 'flow_validation', 'world_district_placement', 'content_dungeons'];
        }),
      );
    $drafts->expects($this->once())
      ->method('validateAndStoreDraft')
      ->with('11111111-1111-4111-8111-111111111111', 'editing')
      ->willReturn(['findings' => [$finding], 'errors' => []]);
    $context = new StorylineBuilderGmToolContext(
      '11111111-1111-4111-8111-111111111111',
      'editing',
      $drafts,
      $this->createMock(CanonicalDefinitionService::class),
    );
    $tool = new StorylineWarningReviewTool(
      new EditorWarningReview(new KeyValueMemoryFactory()),
      $account,
      TRUE,
    );

    $result = $tool->execute([
      'expected_revision' => 3,
      'warning_id' => $this->warningId($finding),
      'decision' => 'accept',
    ], $context);

    $this->assertSame('accept', $result['decision']);
  }

  /**
   * @dataProvider rejectedDecisions
   */
  public function testInvalidDecisionsAreRejected(array $arguments, bool $allowed, string $status, string $error): void {
    [$inspect, $decide, $context] = $this->fixture($allowed, $status);
    $this->expectExceptionMessage($error);
    $decide->execute($arguments, $context);
  }

  public static function rejectedDecisions(): array {
    $valid = ['expected_revision' => 3, 'warning_id' => hash('sha256', json_encode(['message' => 'A warning.'])), 'decision' => 'accept'];
    return [
      'permission' => [$valid, FALSE, 'editing', 'storyline_warning_review_access_denied'],
      'published' => [$valid, TRUE, 'published', 'storyline_draft_not_editable'],
      'missing warning' => [array_replace($valid, ['warning_id' => '']), TRUE, 'editing', 'argument_required:warning_id'],
      'stale warning' => [array_replace($valid, ['warning_id' => str_repeat('a', 64)]), TRUE, 'editing', 'storyline_warning_changed_or_missing'],
      'error is not a warning' => [array_replace($valid, ['warning_id' => hash('sha256', json_encode(['message' => 'An error.']))]), TRUE, 'editing', 'storyline_warning_changed_or_missing'],
      'invalid decision' => [array_replace($valid, ['decision' => 'ignore']), TRUE, 'editing', 'storyline_warning_decision_invalid'],
    ];
  }

  public function testNaturalLanguageDecisionRequiresExactIdAndMatchingExplicitDecision(): void {
    $method = new \ReflectionMethod(EditorGmHarnessService::class, 'isExplicitWarningDecision');
    $id = str_repeat('a', 64);
    $this->assertTrue($method->invoke(NULL, "Accept warning $id", 'accept', $id));
    $this->assertTrue($method->invoke(NULL, "Reopen warning $id", 'reopen', $id));
    $this->assertTrue($method->invoke(NULL, 'No primary quest giver is needed because the quest is auto-assigned.', 'accept', $id));
    $this->assertFalse($method->invoke(NULL, 'Fix all warnings', 'accept', $id));
    $this->assertFalse($method->invoke(NULL, 'Accept the warning', 'accept', $id));
    $this->assertFalse($method->invoke(NULL, "Reopen warning $id", 'accept', $id));
    $this->assertFalse($method->invoke(NULL, "Accept warning $id if it is safe", 'accept', $id));
  }

  private function warningId(array $finding): string {
    unset($finding['stage'], $finding['path'], $finding['route'], $finding['actions'], $finding['object_ref'], $finding['entity_type'], $finding['entity_id']);
    return hash('sha256', json_encode($finding));
  }

  private function fixture(bool $allowed = TRUE, string $status = 'editing'): array {
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('hasPermission')->willReturn($allowed);
    $account->method('id')->willReturn(7);
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn(['draft_id' => '11111111-1111-4111-8111-111111111111', 'revision' => 3, 'status' => $status]);
    $drafts->method('validateDraft')->willReturn(['warnings' => ['A warning.'], 'errors' => ['An error.']]);
    $drafts->method('validateAndStoreDraft')->willReturn(['warnings' => ['A warning.'], 'errors' => ['An error.']]);
    $drafts->method('persistedDraftStatus')->willReturn(['completion_percent' => 50]);
    $drafts->method('summarizeDraftStatus')->willReturn(['completion_percent' => 50]);
    $review = new EditorWarningReview(new KeyValueMemoryFactory());
    $context = new StorylineBuilderGmToolContext('11111111-1111-4111-8111-111111111111', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));
    return [
      new StorylineWarningReviewTool($review, $account, FALSE),
      new StorylineWarningReviewTool($review, $account, TRUE),
      $context,
    ];
  }

}
