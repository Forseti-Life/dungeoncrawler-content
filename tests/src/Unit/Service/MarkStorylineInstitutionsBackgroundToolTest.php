<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\MarkStorylineInstitutionsBackgroundTool;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class MarkStorylineInstitutionsBackgroundToolTest extends UnitTestCase {

  public function testDefaultTargetsOnlyPromptingInstitutionsAndSavesListPayload(): void {
    $draft = $this->draft(3, [
      ['institution_id' => 'watch', 'name' => 'Watch', 'purpose' => 'Protect the roads.'],
      ['institution_id' => 'guild', 'name' => 'Guild', 'purpose' => 'Trade.', 'background' => TRUE],
      ['institution_id' => 'clan', 'name' => 'Clan', 'purpose' => 'Feud.'],
    ]);
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->expects($this->exactly(2))->method('getDraft')->willReturnOnConsecutiveCalls($draft, $draft);
    $drafts->method('latestDraftValidation')->willReturn(['errors' => [], 'warnings' => []]);
    $drafts->method('summarizeDraftState')->willReturn(['hierarchy' => ['creative_findings' => [
      ['entity_type' => 'institution', 'entity_id' => 'watch', 'finding_code' => 'storyline_institution_flow_unlinked'],
      ['entity_type' => 'institution', 'entity_id' => 'clan', 'finding_code' => 'storyline_institution_flow_unlinked'],
      ['entity_type' => 'institution', 'entity_id' => 'guild', 'finding_code' => 'storyline_institution_flow_unlinked'],
      ['entity_type' => 'actor', 'entity_id' => 'hero', 'finding_code' => 'storyline_institution_flow_unlinked'],
    ]]]);
    $drafts->expects($this->once())
      ->method('saveDraft')
      ->with('draft-1', 3, $this->callback(static function (array $payload): bool {
        $institutions = $payload['objects']['institutions'];
        return count($institutions) === 3
          && $institutions[0]['background'] === TRUE
          && $institutions[1]['background'] === TRUE
          && $institutions[2]['background'] === TRUE
          && $institutions[0]['name'] === 'Watch';
      }))
      ->willReturn(['revision' => 4]);
    $drafts->expects($this->once())->method('validateAndStoreDraft')->with('draft-1', 'editing');
    $drafts->expects($this->once())->method('persistedDraftStatus')->with('draft-1')->willReturn(['completion_percent' => 80]);
    $context = new StorylineBuilderGmToolContext('draft-1', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));
    $tool = $this->tool();

    $result = $tool->execute(['expected_revision' => 3], $context);

    $this->assertTrue($result['changed']);
    $this->assertSame(4, $result['revision']);
    $this->assertSame(['watch', 'clan'], $result['institution_ids']);
    $this->assertSame(['completion_percent' => 80], $result['current_state']);
    $this->assertStringContainsString('marked as background worldbuilding', $result['assistant_response']);
  }

  public function testExplicitInstitutionIdsCanReturnInstitutionsToStoryFlow(): void {
    $draft = $this->draft(5, [
      ['institution_id' => 'watch', 'background' => TRUE],
      ['institution_id' => 'guild'],
    ]);
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->expects($this->exactly(2))->method('getDraft')->willReturn($draft);
    $drafts->method('latestDraftValidation')->willReturn(['errors' => [], 'warnings' => []]);
    $drafts->expects($this->once())
      ->method('saveDraft')
      ->with('draft-1', 5, $this->callback(static function (array $payload): bool {
        return $payload['objects']['institutions'][0]['background'] === FALSE
          && !isset($payload['objects']['institutions'][1]['background']);
      }))
      ->willReturn(['revision' => 6]);
    $drafts->expects($this->once())->method('validateAndStoreDraft')->with('draft-1', 'editing');
    $drafts->expects($this->once())->method('persistedDraftStatus')->willReturn(['completion_percent' => 90]);
    $context = new StorylineBuilderGmToolContext('draft-1', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));

    $result = $this->tool()->execute([
      'institution_ids' => ['watch', 'guild'],
      'background' => FALSE,
    ], $context);

    $this->assertTrue($result['changed']);
    $this->assertFalse($result['background']);
    $this->assertSame(['watch'], $result['institution_ids']);
  }

  public function testNoChangeDoesNotSaveOrValidate(): void {
    $draft = $this->draft(2, [
      ['institution_id' => 'watch', 'background' => TRUE],
    ]);
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn($draft);
    $drafts->method('latestDraftValidation')->willReturn(['errors' => [], 'warnings' => []]);
    $drafts->method('summarizeDraftState')->willReturn(['hierarchy' => ['creative_findings' => []]]);
    $drafts->expects($this->never())->method('saveDraft');
    $drafts->expects($this->never())->method('validateAndStoreDraft');
    $context = new StorylineBuilderGmToolContext('draft-1', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));

    $result = $this->tool()->execute(['institution_ids' => ['watch']], $context);

    $this->assertFalse($result['changed']);
    $this->assertSame(2, $result['revision']);
  }

  /**
   * @dataProvider rejectedArguments
   */
  public function testRejectedArguments(array $arguments, bool $allowed, string $status, string $error): void {
    $draft = $this->draft(1, [['institution_id' => 'watch']], $status);
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn($draft);
    $drafts->method('latestDraftValidation')->willReturn(['errors' => [], 'warnings' => []]);
    $context = new StorylineBuilderGmToolContext('draft-1', 'editing', $drafts, $this->createMock(CanonicalDefinitionService::class));

    $this->expectExceptionMessage($error);
    $this->tool($allowed)->execute($arguments, $context);
  }

  public static function rejectedArguments(): array {
    return [
      'permission' => [[], FALSE, 'editing', 'storyline_institution_background_access_denied'],
      'published' => [[], TRUE, 'published', 'storyline_draft_not_editable'],
      'non-boolean background' => [['background' => 'yes'], TRUE, 'editing', 'argument_invalid:background'],
      'non-list ids' => [['institution_ids' => ['key' => 'watch']], TRUE, 'editing', 'argument_invalid:institution_ids'],
      'empty id' => [['institution_ids' => ['']], TRUE, 'editing', 'argument_invalid:institution_ids'],
      'unknown id' => [['institution_ids' => ['missing']], TRUE, 'editing', 'storyline_institution_unknown:missing'],
    ];
  }

  private function tool(bool $allowed = TRUE): MarkStorylineInstitutionsBackgroundTool {
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('hasPermission')->willReturn($allowed);
    $account->method('id')->willReturn(7);
    return new MarkStorylineInstitutionsBackgroundTool($account);
  }

  private function draft(int $revision, array $institutions, string $status = 'editing'): array {
    return [
      'draft_id' => 'draft-1',
      'revision' => $revision,
      'status' => $status,
      'payload' => [
        'objects' => [
          'institutions' => $institutions,
        ],
      ],
    ];
  }

}
