<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Controller\CharacterStateController;
use Drupal\dungeoncrawler_content\Service\ActorStateService;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @group dungeoncrawler_content
 */
class CharacterStateControllerTest extends TestCase {

  public function testRetiredLibraryConversionDoesNotWrite(): void {
    $resolver = $this->createMock(CampaignCharacterRuntimeResolverService::class);
    $database = $this->createMock(Connection::class);
    $database->expects($this->never())->method('insert');
    $controller = new class(
      $this->createMock(ActorStateService::class),
      $this->createMock(CharacterStateService::class),
      $database,
      $resolver,
    ) extends CharacterStateController {
      protected function hasCharacterAccess(string $character_id): bool {
        return TRUE;
      }
    };

    $response = $controller->convertToLibrary('77', new Request());
    $this->assertSame(410, $response->getStatusCode());
    $this->assertFalse(json_decode($response->getContent(), TRUE)['success']);
  }

}
