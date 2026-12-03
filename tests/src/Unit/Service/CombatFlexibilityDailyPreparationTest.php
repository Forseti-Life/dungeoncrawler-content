<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionSupportTrait;
use Drupal\dungeoncrawler_content\Service\FeatLibraryService;
use Drupal\dungeoncrawler_content\Service\CharacterCreationValidationService;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @group dungeoncrawler_content
 * @group fighter
 */
class CombatFlexibilityDailyPreparationTest extends UnitTestCase {

  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  public function testDailyPreparationReplacesTemporaryFighterFeat(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getClassFeats')->with('fighter')->willReturn([
      ['id' => 'power-attack', 'name' => 'Power Attack', 'level' => 1],
      ['id' => 'sudden-charge', 'name' => 'Sudden Charge', 'level' => 1],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    $validator = $this->createMock(CharacterCreationValidationService::class);
    $validator->method('evaluateFeatEligibilityAtLevel')->willReturn(['eligible' => TRUE, 'reasons' => []]);
    $container->set('dungeoncrawler_content.character_creation_validation', $validator);
    \Drupal::setContainer($container);
    $handler = new class {
      use EncounterPhaseHandlerRouteExecutionSupportTrait {
        applyCombatFlexibilityDailyPreparation as public prepare;
      }
    };
    $state = [
      'features' => [
        'classFeatures' => [['id' => 'combat-flexibility']],
        'feats' => [
          ['id' => 'reactive-shield'],
          [
            'id' => 'power-attack',
            'temporary_combat_flexibility' => TRUE,
          ],
        ],
        'featSelections' => [
          'combat-flexibility' => ['selected_feat' => 'power-attack'],
        ],
      ],
    ];

    $result = $handler->prepare($state, [
      'combat_flexibility_feat' => 'sudden-charge',
    ]);

    $this->assertTrue($result['changed']);
    $this->assertSame('sudden-charge', $result['selected_feat']);
    $this->assertSame(
      ['reactive-shield', 'sudden-charge'],
      array_column($state['features']['feats'], 'id')
    );
    $this->assertTrue($state['features']['feats'][1]['temporary_combat_flexibility']);
  }

  public function testDailyPreparationClearsPreviousTemporaryFeatWhenNoChoice(): void {
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $this->createMock(FeatLibraryService::class));
    $validator = $this->createMock(CharacterCreationValidationService::class);
    $container->set('dungeoncrawler_content.character_creation_validation', $validator);
    \Drupal::setContainer($container);
    $handler = new class {
      use EncounterPhaseHandlerRouteExecutionSupportTrait {
        applyCombatFlexibilityDailyPreparation as public prepare;
      }
    };
    $state = [
      'features' => [
        'classFeatures' => [['id' => 'combat-flexibility']],
        'feats' => [
          ['id' => 'reactive-shield'],
          ['id' => 'power-attack', 'temporary_combat_flexibility' => TRUE],
        ],
        'featSelections' => [
          'combat-flexibility' => ['selected_feat' => 'power-attack'],
        ],
      ],
    ];

    $handler->prepare($state, []);

    $this->assertSame(['reactive-shield'], array_column($state['features']['feats'], 'id'));
    $this->assertArrayNotHasKey('combat-flexibility', $state['features']['featSelections']);
  }

  public function testImprovedFlexibilityPersistsTwoTemporaryFighterFeats(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getClassFeats')->willReturn([
      ['id' => 'first-choice', 'name' => 'First Choice', 'level' => 8, 'prerequisites' => 'none'],
      ['id' => 'second-choice', 'name' => 'Second Choice', 'level' => 14, 'prerequisites' => 'First Choice'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    $validator = $this->createMock(CharacterCreationValidationService::class);
    $validator->method('evaluateFeatEligibilityAtLevel')->willReturn(['eligible' => TRUE, 'reasons' => []]);
    $container->set('dungeoncrawler_content.character_creation_validation', $validator);
    \Drupal::setContainer($container);
    $handler = new class {
      use EncounterPhaseHandlerRouteExecutionSupportTrait {
        applyCombatFlexibilityDailyPreparation as public prepare;
      }
    };
    $state = [
      'basicInfo' => ['level' => 15],
      'features' => [
        'classFeatures' => [
          ['id' => 'combat-flexibility'],
          ['id' => 'improved-flexibility'],
        ],
        'feats' => [],
        'featSelections' => [],
      ],
    ];

    $result = $handler->prepare($state, [
      'combat_flexibility_feats' => ['first-choice', 'second-choice'],
    ]);

    $this->assertSame(['first-choice', 'second-choice'], $result['selected_feats']);
    $this->assertSame(['first-choice', 'second-choice'], array_column($state['features']['feats'], 'id'));
    $this->assertSame(
      ['first-choice', 'second-choice'],
      $state['features']['featSelections']['combat-flexibility']['selected_feats']
    );
  }

}
