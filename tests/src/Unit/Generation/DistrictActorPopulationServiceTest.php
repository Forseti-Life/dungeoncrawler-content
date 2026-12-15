<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalDefinitionGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictActorPopulationService;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictPlanner;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('generation')]
final class DistrictActorPopulationServiceTest extends TestCase {

  public function testCatalogActorsUseOnlyLegalUnprotectedCells(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('publishedDefinitions')->willReturn([['payload' => $this->payload(), 'definition_id' => 'woodland-creature']]);
    $core = $this->createMock(CanonicalGenerationService::class);
    $core->expects($this->never())->method('completeJson');
    $service = new DistrictActorPopulationService($definitions, new CanonicalDefinitionGenerationService($core, $definitions));
    $layout = $this->layout();
    $occupied = [$layout['cells'][5]['h3_index']];
    $result = $service->prepare(1, $layout, 'seed', $occupied);
    $this->assertCount($result['target']['actor_count'], $result['population']['placements']);
    $blocked = [...$occupied, ...$layout['protected_cells'], ...array_column($layout['obstacles'], 'h3_index')];
    foreach ($result['population']['placements'] as $placement) {
      $this->assertNotContains($placement['h3_index'], $blocked);
      $this->assertSame('woodland-creature', $placement['actor_id']);
      $this->assertSame('A small original woodland creature.', $placement['description']);
    }
    $this->assertSame($this->payload(), $result['definition_payloads']['woodland-creature:1.0.0']);
  }

  public function testMissingCatalogContentUsesCanonicalRuntimeGenerationWithoutSaving(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $bad = $this->payload();
    unset($bad['state_data']['description']);
    $definitions->method('publishedDefinitions')->willReturn([['payload' => $bad, 'definition_id' => 'woodland-creature']]);
    $definitions->method('validateDefinition')->willReturn([]);
    $definitions->expects($this->never())->method('saveDefinition');
    $core = $this->createMock(CanonicalGenerationService::class);
    $core->expects($this->once())->method('completeJson')->willReturn(['payload' => $this->payload()]);
    $service = new DistrictActorPopulationService($definitions, new CanonicalDefinitionGenerationService($core, $definitions));
    $result = $service->prepare(1, $this->layout(), 'seed');
    $this->assertNotEmpty($result['population']['placements']);
    $this->assertSame('description_or_single_cell_footprint_missing', $result['rejected_definitions'][0]['reason']);
  }

  public function testGeneratedDescriptionIsRequired(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('publishedDefinitions')->willReturn([]);
    $definitions->method('validateDefinition')->willReturn([]);
    $payload = $this->payload();
    $payload['state_data']['description'] = '';
    $core = $this->createMock(CanonicalGenerationService::class);
    $core->method('completeJson')->willReturn(['payload' => $payload]);
    $service = new DistrictActorPopulationService($definitions, new CanonicalDefinitionGenerationService($core, $definitions));
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('district_population_definition_description_or_footprint_invalid');
    $service->prepare(1, $this->layout(), 'seed');
  }

  #[DataProvider('invalidGeneratedContent')]
  public function testInvalidGeneratedContentFails(string $failure): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('publishedDefinitions')->willReturn([]);
    $definitions->method('validateDefinition')->willReturn($failure === 'statblock' ? ['missing executable statblock'] : []);
    $payload = $this->payload();
    if ($failure === 'class') {
      $payload['state_data']['class'] = 'player';
    }
    elseif ($failure === 'profile') {
      $payload['state_data']['spawn']['encounter_themes'] = ['town'];
    }
    $core = $this->createMock(CanonicalGenerationService::class);
    $core->method('completeJson')->willReturn(['payload' => $payload]);
    $service = new DistrictActorPopulationService($definitions, new CanonicalDefinitionGenerationService($core, $definitions));
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('district_population_generated_definition_invalid');
    $service->prepare(1, $this->layout(), 'seed');
  }

  public static function invalidGeneratedContent(): array {
    return [['class'], ['profile'], ['statblock']];
  }

  public function testInsufficientSpaceFailsBeforeCatalogOrGeneration(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->expects($this->never())->method('publishedDefinitions');
    $core = $this->createMock(CanonicalGenerationService::class);
    $core->expects($this->never())->method('completeJson');
    $service = new DistrictActorPopulationService($definitions, new CanonicalDefinitionGenerationService($core, $definitions));
    $layout = $this->layout();
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('district_population_insufficient_legal_cells');
    $service->prepare(1, $layout, 'seed', array_column($layout['cells'], 'h3_index'));
  }

  private function payload(): array {
    return [
      'actor_id' => 'woodland-creature', 'version' => '1.0.0', 'display_name' => 'Woodland creature', 'actor_type' => 'npc',
      'state_data' => ['name' => 'Woodland creature', 'class' => 'creature', 'level' => 1, 'hex_footprint' => 1,
        'description' => 'A small original woodland creature.', 'spawn' => ['encounter_themes' => ['forest']]],
    ];
  }

  private function layout(): array {
    $anchor = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    return ForestCaveDistrictPlanner::plan(H3SpatialHelper::h3GridDisk($anchor, 5), $anchor, [], 'layout', 0);
  }

}
