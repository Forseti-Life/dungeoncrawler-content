<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmHarnessService;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\GenerateStorylineRoomImageTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\RevalidateStorylineRoomsTool;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\ImageGenerationIntegrationService;
use Drupal\dungeoncrawler_content\Service\ObjectImageService;
use Drupal\dungeoncrawler_content\Service\ObjectImageTargetResolver;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
class StorylineRoomImageToolTest extends UnitTestCase {

  public function testRequestedLinkedRoomUsesNativeImageAuthorityAndRefreshesStatus(): void {
    [$tool, $context] = $this->fixture(TRUE);
    $result = $tool->execute([
      'expected_revision' => 3,
      'room_id' => 'lantern-room',
      'prompt' => 'An original stone room lit by lanterns.',
    ], $context);
    $this->assertSame('lantern-room', $result['room_id']);
    $this->assertSame(100, $result['current_state']['completion_percent']);
  }

  /**
   * @dataProvider rejectedRequests
   */
  public function testInvalidRequestsNeverGenerateImages(array $arguments, bool $allowed, bool $existing, string $error): void {
    [$tool, $context] = $this->fixture(FALSE, $allowed, $existing);
    $this->expectExceptionMessage($error);
    $tool->execute($arguments, $context);
  }

  public static function rejectedRequests(): array {
    $valid = ['expected_revision' => 3, 'room_id' => 'lantern-room', 'prompt' => 'An original room'];
    return [
      'permission' => [$valid, FALSE, FALSE, 'room_image_access_denied'],
      'revision' => [array_replace($valid, ['expected_revision' => 2]), TRUE, FALSE, 'storyline_draft_revision_conflict'],
      'unlinked room' => [array_replace($valid, ['room_id' => 'other-room']), TRUE, FALSE, 'room_not_in_storyline'],
      'already has image' => [$valid, TRUE, TRUE, 'room_image_already_exists'],
      'empty prompt' => [array_replace($valid, ['prompt' => ' ']), TRUE, FALSE, 'argument_required:prompt'],
    ];
  }

  public function testRoomValidationIsScopedToLinkedRooms(): void {
    [, $context] = $this->fixture(FALSE);
    $tool = new RevalidateStorylineRoomsTool();
    $this->assertSame(['profile' => 'publication', 'room_ids' => ['lantern-room']], $tool->execute([], $context));
    $this->assertSame(['profile' => 'editing', 'room_ids' => ['lantern-room']], $tool->execute([
      'room_id' => 'lantern-room',
      'profile' => 'editing',
    ], $context));
    $this->expectExceptionMessage('room_not_in_storyline');
    $tool->execute(['room_id' => 'other-room'], $context);
  }

  public function testImageGenerationRequiresAnExplicitImageRequest(): void {
    $method = new \ReflectionMethod(EditorGmHarnessService::class, 'isExplicitImageRequest');
    $this->assertTrue($method->invoke(NULL, 'Get the room images generated.'));
    $this->assertTrue($method->invoke(NULL, 'Create an image for this room.'));
    $this->assertFalse($method->invoke(NULL, 'Fix all warnings.'));
    $this->assertFalse($method->invoke(NULL, 'Inspect the existing image.'));
    $this->assertFalse($method->invoke(NULL, "Don't generate an image."));
    $this->assertFalse($method->invoke(NULL, 'Can you generate an image?'));
  }

  private function fixture(bool $generate, bool $allowed = TRUE, bool $existing = FALSE): array {
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('hasPermission')->willReturn($allowed);
    $account->method('id')->willReturn(7);
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn([
      'draft_id' => 'draft-1',
      'revision' => 3,
      'status' => 'editing',
      'payload' => ['objects' => ['rooms' => ['generation_specs' => [['room_id' => 'lantern-room']]]]],
    ]);
    $drafts->expects($generate ? $this->once() : $this->never())->method('persistedDraftStatus')
      ->willReturn(['completion_percent' => 100]);
    $provider = $this->createMock(ImageGenerationIntegrationService::class);
    $provider->expects($generate ? $this->once() : $this->never())->method('generateImage')->willReturn([
      'success' => TRUE,
      'payload' => ['requested_by_uid' => 7],
      'output' => ['image_data_uri' => 'data:image/png;base64,eA==', 'mime_type' => 'image/png'],
    ]);
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->method('loadImagesForObject')->willReturn($existing ? [['image_id' => 1, 'file_uri' => '/existing.png']] : []);
    $repository->method('resolveClientUrl')->willReturn('/existing.png');
    $repository->expects($generate ? $this->once() : $this->never())->method('persistGeneratedImage')
      ->with($this->anything(), $this->callback(static fn(array $link): bool =>
        $link['object_id'] === 'lantern-room' && $link['slot'] === 'room_view' && $link['is_primary'] === 1
      ))->willReturn(['stored' => TRUE]);
    $targets = new ObjectImageTargetResolver($this->createMock(Connection::class));
    $images = new ObjectImageService($provider, $repository, $definitions, targets: $targets);
    return [
      new GenerateStorylineRoomImageTool($images, $account),
      new StorylineBuilderGmToolContext('draft-1', 'editing', $drafts, $definitions),
    ];
  }

}
