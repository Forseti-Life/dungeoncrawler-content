<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Map;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\ImageGenerationIntegrationService;
use Drupal\dungeoncrawler_content\Service\Map\MapAssetCatalog;
use Drupal\dungeoncrawler_content\Service\Map\MapSceneAssembler;
use Drupal\dungeoncrawler_content\Service\Map\MapSceneValidator;
use Drupal\dungeoncrawler_content\Service\ObjectImageService;
use Drupal\dungeoncrawler_content\Service\ObjectImageTargetResolver;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Shared builders for Map gate 1 unit tests.
 */
trait MapTestSupport {

  protected function validator(UnitTestCase $test): MapSceneValidator {
    $logger = $test->createMock(LoggerInterface::class);
    $factory = $test->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($logger);
    return new MapSceneValidator(new StateValidationService($factory));
  }

  protected function assembler(UnitTestCase $test): MapSceneAssembler {
    return new MapSceneAssembler($this->validator($test));
  }

  /**
   * Builds a real ObjectImageService with a mocked repository and resolver DB.
   *
   * @param callable $load_images
   *   Callback receiving (table, object_id, slot, variant) and returning rows.
   * @param callable|null $resolve_url
   *   Callback receiving a row and returning a URL or NULL.
   * @param array<string, mixed> $registry_payload
   *   Payload returned for registry lookups (definition families).
   */
  protected function objectImageService(
    UnitTestCase $test,
    callable $load_images,
    ?callable $resolve_url = NULL,
    array $registry_payload = [],
    array $db_fields = [],
  ): ObjectImageService {
    $repository = $test->createMock(GeneratedImageRepository::class);
    $repository->method('loadImagesForObject')->willReturnCallback(
      static fn(string $table, string|int $object_id, mixed $campaign = NULL, ?string $slot = NULL, ?string $variant = NULL): array => $load_images($table, (string) $object_id, $slot, $variant),
    );
    $repository->method('resolveClientUrl')->willReturnCallback(
      $resolve_url ?? static function (array $row): ?string {
        $uri = (string) ($row['public_url'] ?? $row['file_uri'] ?? '');
        return $uri === '' ? NULL : $uri;
      },
    );
    $database = $test->createMock(Connection::class);
    $database->method('select')->willReturnCallback(function (string $table) use ($test, $registry_payload, $db_fields): SelectInterface {
      $statement = $test->createMock(StatementInterface::class);
      if (array_key_exists($table, $db_fields)) {
        $value = $db_fields[$table];
      }
      elseif ($table === 'dungeoncrawler_content_registry' && $registry_payload !== []) {
        $value = json_encode($registry_payload);
      }
      else {
        $value = FALSE;
      }
      $statement->method('fetchField')->willReturn($value);
      $select = $test->createMock(SelectInterface::class);
      $select->method('fields')->willReturnSelf();
      $select->method('condition')->willReturnSelf();
      $select->method('range')->willReturnSelf();
      $select->method('execute')->willReturn($statement);
      return $select;
    });
    $resolver = new ObjectImageTargetResolver($database);
    $definitions = $test->createMock(CanonicalDefinitionService::class);
    $definitions->method('definitionPayload')->willReturn($registry_payload);
    return new ObjectImageService(
      $test->createMock(ImageGenerationIntegrationService::class),
      $repository,
      $definitions,
      targets: $resolver,
    );
  }

  protected function catalog(UnitTestCase $test, callable $load_images, ?callable $resolve_url = NULL, array $registry_payload = [], array $db_fields = []): MapAssetCatalog {
    return new MapAssetCatalog(
      $this->objectImageService($test, $load_images, $resolve_url, $registry_payload, $db_fields),
      $this->validator($test),
    );
  }

  protected function availableRows(): array {
    return [[
      'image_id' => 9,
      'image_uuid' => 'uuid-9',
      'version_number' => 2,
      'is_primary' => 1,
      'file_uri' => 'public://map/asset.png',
      'mime_type' => 'image/png',
      'width' => 64,
      'height' => 48,
      'sha256' => str_repeat('a', 64),
    ]];
  }

}
