<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\dungeoncrawler_content\Controller\LocationGenerationController;
use Drupal\Tests\UnitTestCase;

/**
 * Tests remote destination theme inference.
 *
 * @group dungeoncrawler_content
 */
final class LocationGenerationControllerTest extends UnitTestCase {

  /**
   * @dataProvider destinationThemes
   */
  public function testInfersThemeForDestination(string $destination, string $expected): void {
    $this->assertSame($expected, $this->inferTheme($destination, []));
  }

  public static function destinationThemes(): array {
    return [
      'dungeon' => ['Sunken Lair', 'dungeon'],
      'cave' => ['Cavern Mouth', 'cave'],
      'underground' => ['Depths Below', 'underground'],
      'crypt' => ['Old Cemetery', 'crypt'],
      'underdark' => ['Deep Road', 'underdark'],
      'demonic' => ['Infernal Gate', 'demonic'],
      'ruins' => ['Ancient Tower', 'ruins'],
      'castle' => ['Black Castle', 'ruins'],
      'mine' => ['Abandoned Quarry', 'mine'],
      'sewer' => ['Undercity Drain', 'sewer'],
      'city' => ['Market Square', 'city'],
      'fortress' => ['Iron Keep', 'fortress'],
      'outpost' => ['Border Encampment', 'outpost'],
      'forest' => ['Whispering Grove', 'forest'],
    ];
  }

  public function testFallsBackToNormalizedCurrentDungeonTheme(): void {
    $this->assertSame('crypt', $this->inferTheme('Unmapped Location', ['theme' => ' Crypt ']));
    $this->assertSame('dungeon', $this->inferTheme('Unmapped Location', ['theme' => 'not-a-theme']));
  }

  private function inferTheme(string $destination, array $current): string {
    $controller = (new \ReflectionClass(LocationGenerationController::class))
      ->newInstanceWithoutConstructor();
    $method = (new \ReflectionClass(LocationGenerationController::class))
      ->getMethod('inferRemoteDungeonTheme');
    return (string) $method->invoke($controller, $destination, $current);
  }

}
