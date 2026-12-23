<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\ImageGenerationIntegrationService;
use Drupal\dungeoncrawler_content\Service\InstitutionLibraryService;
use Drupal\dungeoncrawler_content\Service\ObjectImageService;
use Drupal\dungeoncrawler_content\Service\ObjectImageTargetResolver;
use Drupal\dungeoncrawler_content\Service\ObjectImageValidationService;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\Tests\UnitTestCase;

use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
class ObjectImageServiceTest extends UnitTestCase {

  public function testCanonicalDefinitionUsesAStableVersionedImageTarget(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('definitionPayload')->willReturn([
      'item_id' => 'healers_tools',
      'name' => 'Healer\'s Tools',
      'description' => 'A compact kit of bandages and herbs.',
    ]);
    $images = $this->createMock(ImageGenerationIntegrationService::class);
    $images->method('generateImage')->willReturn([
      'success' => TRUE,
      'payload' => ['requested_by_uid' => 1, 'prompt' => 'tools'],
      'output' => ['image_data_uri' => 'data:image/png;base64,eA==', 'mime_type' => 'image/png'],
    ]);
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->expects($this->once())
      ->method('persistGeneratedImage')
      ->with(
        $this->anything(),
        $this->callback(static fn(array $link): bool => $link['table_name'] === 'dc_dungeon_sprites'
          && $link['object_id'] === 'item_healers_tools'
          && $link['slot'] === 'sprite'
          && $link['is_primary'] === 1),
      )
      ->willReturn(['stored' => TRUE, 'image_id' => 10, 'version_number' => 1, 'url' => '/tools.png']);
    $repository->method('loadImagesForObject')->willReturn([]);
    $service = new ObjectImageService($images, $repository, $definitions, targets: $this->resolver());

    $result = $service->generate('item', 'healers_tools', '', 1);

    $this->assertTrue($result['stored']);
    $this->assertSame(1, $result['version_number']);
  }

  public function testOldDefinitionImagesRemainInHistory(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('definitionPayload')->willReturn([
      'obstacle_id' => 'column',
      'name' => 'Column',
    ]);
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->method('loadImagesForObject')->willReturn([
      ['image_id' => 2, 'image_uuid' => 'two', 'version_number' => 2, 'is_primary' => 1, 'file_uri' => '/two.png', 'created' => 2],
      ['image_id' => 1, 'image_uuid' => 'one', 'version_number' => 1, 'is_primary' => 0, 'file_uri' => '/one.png', 'created' => 1],
    ]);
    $repository->method('resolveClientUrl')->willReturnCallback(
      static fn(array $row): string => (string) $row['file_uri'],
    );
    $service = new ObjectImageService(
      $this->createMock(ImageGenerationIntegrationService::class),
      $repository,
      $definitions,
      targets: $this->resolver(),
    );

    $this->assertSame([2, 1], array_column($service->versions('obstacle', 'column'), 'version_number'));
  }

  public function testGeneratedDefinitionUsesRuntimeSpriteIdWithoutMutatingDefinition(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('definitionPayload')->willReturn([
      'trap_id' => 'darts',
      'name' => 'Poison Darts',
      'description' => 'Hidden darts.',
      'visual' => [],
    ]);
    $definitions->method('currentVersion')->willReturn('1.0.0');
    $definitions->expects($this->never())->method('saveDefinition');
    $images = $this->createMock(ImageGenerationIntegrationService::class);
    $images->method('generateImage')->willReturn([
      'success' => TRUE,
      'payload' => ['requested_by_uid' => 1, 'prompt' => 'darts'],
      'output' => ['image_data_uri' => 'data:image/png;base64,eA==', 'mime_type' => 'image/png'],
    ]);
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->method('persistGeneratedImage')->willReturn([
      'stored' => TRUE,
      'image_id' => 10,
      'version_number' => 1,
      'url' => '/darts.png',
    ]);
    $repository->method('loadImagesForObject')->willReturn([]);
    $service = new ObjectImageService($images, $repository, $definitions, targets: $this->resolver());

    $result = $service->generate('trap', 'darts', '', 1);

    $this->assertTrue($result['stored']);
  }

  public function testPromotingAnOldImageCreatesANewCurrentLinkVersion(): void {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->expects($this->once())
      ->method('promoteImageVersion')
      ->with(
        'dungeoncrawler_content_rooms',
        'storm-dais',
        NULL,
        'room_view',
        'establishing',
        'old-image-uuid',
        'global',
        'owner',
      )
      ->willReturn([
        'stored' => TRUE,
        'image_uuid' => 'old-image-uuid',
        'version_number' => 3,
        'url' => '/old-image-now-current.png',
      ]);
    $repository->method('loadImagesForObject')->willReturn([]);
    $service = new ObjectImageService(
      $this->createMock(ImageGenerationIntegrationService::class),
      $repository,
      $this->createMock(CanonicalDefinitionService::class),
      targets: $this->resolver(),
    );

    $result = $service->promote('room', 'storm-dais', 'old-image-uuid');

    $this->assertSame(3, $result['version_number']);
    $this->assertSame('old-image-uuid', $result['image_uuid']);
  }

  public function testMissingDefinitionImageIsAWarning(): void {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->expects($this->once())
      ->method('loadImagesForObject')
      ->with('dc_dungeon_sprites', 'item_healers_tools', NULL, 'sprite', 'original')
      ->willReturn([]);
    $validation = $this->validationService($repository, [
      'item_id' => 'healers_tools',
      'name' => 'Healer\'s Tools',
    ]);

    $warnings = $validation->warnings('item', 'healers_tools', [
      'item_id' => 'healers_tools',
      'name' => 'Healer\'s Tools',
    ]);

    $this->assertCount(1, $warnings);
    $this->assertSame('warning', $warnings[0]['severity']);
    $this->assertSame('generated_image_missing', $warnings[0]['code']);
  }

  public function testMissingStorylineCoverUsesStorylineDraftTarget(): void {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->expects($this->once())
      ->method('loadImagesForObject')
      ->with('dungeoncrawler_content_storyline_authoring_drafts', 'draft-1', NULL, 'cover', 'original')
      ->willReturn([]);
    $validation = $this->validationService($repository, [], NULL, [
      'dungeoncrawler_content_storyline_authoring_drafts' => 'draft-1',
    ]);

    $warnings = $validation->warnings('storyline', 'draft-1');

    $this->assertSame('generated_image_missing', $warnings[0]['code']);
    $this->assertSame('storyline', $warnings[0]['context']['object_type']);
  }

  public function testLinkedDefinitionImageHasNoMissingImageWarning(): void {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->method('loadImagesForObject')->willReturn([['file_uri' => 'public://tools.png']]);
    $repository->method('resolveClientUrl')->willReturn('/sites/default/files/tools.png');
    $validation = $this->validationService($repository, [
      'item_id' => 'healers_tools',
      'name' => 'Healer\'s Tools',
    ]);

    $this->assertSame([], $validation->warnings('item', 'healers_tools', [
      'item_id' => 'healers_tools',
      'name' => 'Healer\'s Tools',
    ]));
  }


  private function validationService(
    GeneratedImageRepository $repository,
    array $payload = [],
    ?InstitutionLibraryService $institutions = NULL,
    array $fields = [],
  ): ObjectImageValidationService {
    return new ObjectImageValidationService(
      $repository,
      $this->resolver($fields, $institutions),
    );
  }

  /**
   * @param array<string, mixed> $fields
   *   Field value returned by each mocked table lookup.
   */
  private function resolver(array $fields = [], ?InstitutionLibraryService $institutions = NULL): ObjectImageTargetResolver {
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturnCallback(function (string $table) use ($fields): SelectInterface {
      $statement = $this->createMock(StatementInterface::class);
      $statement->method('fetchField')->willReturn($fields[$table] ?? FALSE);
      $select = $this->createMock(SelectInterface::class);
      $select->method('fields')->willReturnSelf();
      $select->method('condition')->willReturnSelf();
      $select->method('range')->willReturnSelf();
      $select->method('execute')->willReturn($statement);
      return $select;
    });
    return new ObjectImageTargetResolver($database, $institutions);
  }

  public function testInstitutionEmblemUsesLibraryTarget(): void {
    $institutions = $this->createMock(InstitutionLibraryService::class);
    $institutions->method('loadByReference')->with('def-1')->willReturn(['canonicalSlug' => 'harbor-watch']);
    $institutions->method('loadRow')->with('harbor-watch')->willReturn(['id' => 42]);
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->expects($this->once())
      ->method('loadImagesForObject')
      ->with(InstitutionLibraryService::TABLE, '42', NULL, 'emblem', 'original')
      ->willReturn([]);
    $validation = $this->validationService($repository, [], $institutions);

    $state = $validation->state('institution', 'def-1');

    $this->assertSame('warn', $state['state']);
    $this->assertSame('generated_image_missing', $state['reason']);
  }

  public function testInstitutionWithLinkedEmblemPasses(): void {
    $institutions = $this->createMock(InstitutionLibraryService::class);
    $institutions->method('loadByReference')->willReturn(['canonicalSlug' => 'harbor-watch']);
    $institutions->method('loadRow')->willReturn(['id' => 42]);
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->method('loadImagesForObject')->willReturn([['file_uri' => 'public://emblem.png']]);
    $repository->method('resolveClientUrl')->willReturn('/sites/default/files/emblem.png');
    $validation = $this->validationService($repository, [], $institutions);

    $state = $validation->state('institution', 'def-1');

    $this->assertSame('pass', $state['state']);
    $this->assertSame('', $state['reason']);
  }

  public function testMissingCanonicalActorTargetFailsLoudly(): void {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $validation = $this->validationService($repository);

    $state = $validation->state('actor', 'missing');

    $this->assertSame('fail', $state['state']);
    $this->assertSame('canonical_target_missing', $state['reason']);
    $this->assertSame([], $validation->warnings('actor', 'missing'));
  }

  public function testTargetResolverCoversEveryObjectType(): void {
    $registry = json_encode(['visual' => ['sprite_id' => 'custom_item_sprite']]);
    $resolver = $this->resolver([
      'dungeoncrawler_content_registry' => $registry,
      'dc_campaign_characters' => 17,
      'dungeoncrawler_content_storyline_authoring_drafts' => 'draft-1',
    ]);
    $institutions = $this->createMock(InstitutionLibraryService::class);
    $institutions->method('loadByReference')->willReturn(['canonicalSlug' => 'harbor-watch']);
    $institutions->method('loadRow')->willReturn(['id' => 42]);
    $resolver = $this->resolver([
      'dungeoncrawler_content_registry' => $registry,
      'dc_campaign_characters' => 17,
      'dungeoncrawler_content_storyline_authoring_drafts' => 'draft-1',
    ], $institutions);

    $this->assertSame(['dungeoncrawler_content_rooms', 'room-1', 'room_view', 'establishing'], $resolver->resolve('room', 'room-1'));
    $this->assertSame(['dungeoncrawler_content_dungeons', 'dungeon-1', 'preview', 'original'], $resolver->resolve('dungeon', 'dungeon-1'));
    $this->assertSame(['dungeoncrawler_content_terrain_images', 'grass', 'tile', 'original'], $resolver->resolve('terrain', 'grass'));
    $this->assertSame(['dc_dungeon_sprites', 'custom_item_sprite', 'sprite', 'original'], $resolver->resolve('item', 'healers_tools'));
    $this->assertSame(['dc_dungeon_sprites', 'custom_item_sprite', 'sprite', 'original'], $resolver->resolve('obstacle', 'column'));
    $this->assertSame(['dc_dungeon_sprites', 'trap_darts', 'sprite', 'original'], $resolver->resolve('trap', 'darts', ['visual' => []]));
    $this->assertSame(['dc_dungeon_sprites', 'hazard_fire', 'sprite', 'original'], $resolver->resolve('hazard', 'fire', ['visual' => []]));
    $this->assertSame(['dc_campaign_characters', '17', 'portrait', 'original'], $resolver->resolve('actor', 'goblin'));
    $this->assertSame([InstitutionLibraryService::TABLE, '42', 'emblem', 'original'], $resolver->resolve('institution', 'def-1'));
    $this->assertSame(['dungeoncrawler_content_storyline_authoring_drafts', 'draft-1', 'cover', 'original'], $resolver->resolve('storyline', 'draft-1'));
  }

  public function testActorFallsBackToCanonicalActorTarget(): void {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->expects($this->once())
      ->method('loadImagesForObject')
      ->with('dc_canonical_actors', 'goblin', NULL, 'portrait', 'original')
      ->willReturn([['file_uri' => 'public://goblin.png']]);
    $repository->method('resolveClientUrl')->willReturn('/sites/default/files/goblin.png');
    $validation = $this->validationService($repository, [], NULL, [
      'dc_campaign_characters' => FALSE,
      'dc_canonical_actors' => 'goblin',
    ]);

    $state = $validation->state('actor', 'goblin');

    $this->assertSame('pass', $state['state']);
  }

  public function testRoomImageMissingIsAWarningAndLinkedImagePasses(): void {
    $missing = $this->createMock(GeneratedImageRepository::class);
    $missing->expects($this->once())
      ->method('loadImagesForObject')
      ->with('dungeoncrawler_content_rooms', 'storm-dais', NULL, 'room_view', 'establishing')
      ->willReturn([]);
    $missingValidation = $this->validationService($missing);
    $this->assertSame('warn', $missingValidation->state('room', 'storm-dais')['state']);

    $linked = $this->createMock(GeneratedImageRepository::class);
    $linked->method('loadImagesForObject')->willReturn([['file_uri' => 'public://room.png']]);
    $linked->method('resolveClientUrl')->willReturn('/sites/default/files/room.png');
    $linkedValidation = $this->validationService($linked);
    $this->assertSame('pass', $linkedValidation->state('room', 'storm-dais')['state']);
  }

  public function testMissingDefinitionTargetFailsLoudly(): void {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $validation = $this->validationService($repository);

    $state = $validation->state('item', 'missing_item');

    $this->assertSame('fail', $state['state']);
    $this->assertSame('canonical_target_missing', $state['reason']);
  }


}
