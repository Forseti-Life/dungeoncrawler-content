<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Form;

use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Form\FormState;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\dungeoncrawler_content\Form\SchemaDrivenDefinitionForm;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionFormMapper;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests district links in the storyline item editor placement block.
 *
 * @group dungeoncrawler_content
 */
class SchemaDrivenDefinitionFormDistrictLinksTest extends UnitTestCase {

  private const DRAFT_ID = '314f4eb7-ff1a-46be-a213-463a1b3b335f';
  private const DISTRICT_ID = 'new-dungeon-9b4d2fdc';
  private const STORYLINE_ID = 'r7-evidence-sluice-warnings';

  /**
   * Lists attached districts with editor links and an add-district link.
   */
  public function testAttachedDistrictsRenderLinkedListAndAddAnotherLink(): void {
    $draft = [
      'draft_id' => self::DRAFT_ID,
      'payload' => [
        'objects' => [
          'dungeons' => [
            'generation_specs' => [
              ['dungeon_id' => self::DISTRICT_ID],
            ],
          ],
          'rooms' => [
            'generation_specs' => [],
          ],
        ],
      ],
    ];
    $html = $this->buildPlacementBlock($draft, [
      'storyline_id' => self::STORYLINE_ID,
      'quest_association' => 'r7-first-quest',
    ]);

    $this->assertStringContainsString('Districts attached to this storyline:', $html);
    $this->assertStringContainsString('Sumpward Drainworks (published)', $html);
    $this->assertStringContainsString('/r/dungeoncrawler_content.dungeon_editor_edit/' . self::DISTRICT_ID, $html);
    $this->assertStringContainsString('storyline_draft_id=' . self::DRAFT_ID, $html);
    $this->assertStringContainsString('item_id=r7-sealed-ledger', $html);
    $this->assertStringContainsString('placement_mode=storyline_location_h3', $html);
    $this->assertStringContainsString('/r/dungeoncrawler_content.world_management?storyline_draft_id=' . self::DRAFT_ID, $html);
    $this->assertStringContainsString('>Add another district</a>', $html);
    $this->assertStringNotContainsString('No districts attached to this storyline.', $html);
  }

  /**
   * Shows the empty state and the initial add link when none are attached.
   */
  public function testNoAttachedDistrictsShowEmptyStateAndAddLink(): void {
    $draft = [
      'draft_id' => self::DRAFT_ID,
      'payload' => [
        'objects' => [
          'dungeons' => ['generation_specs' => []],
          'rooms' => ['generation_specs' => []],
        ],
      ],
    ];
    $html = $this->buildPlacementBlock($draft, [
      'storyline_id' => self::STORYLINE_ID,
    ]);

    $this->assertStringContainsString('No districts attached to this storyline.', $html);
    $this->assertStringContainsString('/r/dungeoncrawler_content.world_management?storyline_draft_id=' . self::DRAFT_ID, $html);
    $this->assertStringContainsString('>Add a district</a>', $html);
    $this->assertStringNotContainsString('Add another district', $html);
    $this->assertStringNotContainsString('dungeon_editor_edit', $html);
  }

  /**
   * Finds districts from room specs, outline metadata, and asset references.
   */
  public function testAttachedDistrictsCollectAllDraftSources(): void {
    $draft = [
      'draft_id' => self::DRAFT_ID,
      'payload' => [
        'objects' => [
          'dungeons' => ['generation_specs' => []],
          'rooms' => [
            'generation_specs' => [
              ['dungeon_id' => 'district-room'],
            ],
          ],
        ],
        'metadata' => [
          'generated_outline' => [
            'entry_point' => ['primary_district_id' => 'district-entry'],
            'dungeons' => [
              ['district_id' => 'district-outline'],
            ],
          ],
        ],
        'chapters' => [
          [
            'scenes' => [
              [
                'asset_references' => [
                  ['asset_type' => 'district', 'asset_id' => 'district-scene'],
                ],
              ],
            ],
          ],
        ],
      ],
    ];
    $html = $this->buildPlacementBlock($draft, [
      'storyline_id' => self::STORYLINE_ID,
    ]);

    foreach ([
      'district-room',
      'district-entry',
      'district-outline',
      'district-scene',
    ] as $district_id) {
      $this->assertStringContainsString(
        '/r/dungeoncrawler_content.dungeon_editor_edit/' . $district_id,
        $html,
      );
    }
    $this->assertStringNotContainsString('No districts attached to this storyline.', $html);
  }

  /**
   * Resolves the draft id from the referring destination and reuses it in links.
   */
  public function testResolvedDraftIdFromDestinationDrivesLinks(): void {
    $draft = [
      'draft_id' => 'returned-draft-id',
      'payload' => [
        'objects' => [
          'dungeons' => [
            'generation_specs' => [
              ['dungeon_id' => self::DISTRICT_ID],
            ],
          ],
          'rooms' => ['generation_specs' => []],
        ],
      ],
    ];
    $html = $this->buildPlacementBlock($draft, [
      'storyline_id' => self::STORYLINE_ID,
      'destination' => '/game-master/storyline-builder?draft_id=requested-draft-id&task_id=r7-first-quest',
    ], TRUE);

    $this->assertStringContainsString('storyline_draft_id=returned-draft-id', $html);
    $this->assertStringContainsString('item_id=r7-sealed-ledger', $html);
    $this->assertStringNotContainsString('requested-draft-id', $html);
  }

  /**
   * Builds the item editor and returns the rendered placement block markup.
   */
  private function buildPlacementBlock(array $draft, array $query, bool $use_direct_draft = FALSE): string {
    $schema = json_decode(
      (string) file_get_contents(dirname(__DIR__, 4) . '/config/schemas/item.schema.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('schemaForFamily')->with('item')->willReturn($schema);
    $definitions->method('definitionPayload')->with('item', 'r7-sealed-ledger')->willReturn([
      'item_id' => 'r7-sealed-ledger',
      'name' => 'R7 Sealed Ledger',
      'schema_version' => '1.0.0',
      'item_type' => 'quest_item',
      'level' => 1,
      'rarity' => 'common',
    ]);
    $definitions->method('currentVersion')->willReturn('1.0.0');
    $definitions->method('validateDefinition')->willReturn([]);
    $definitions->method('publishedRoomsReferencing')->willReturn([]);

    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    if ($use_direct_draft) {
      $drafts->expects($this->once())
        ->method('getDraftForViewing')
        ->with('requested-draft-id')
        ->willReturn($draft);
      $drafts->expects($this->never())->method('findLatestDraftForTemplate');
    }
    else {
      $drafts->method('findLatestDraftForTemplate')
        ->with(self::STORYLINE_ID)
        ->willReturn($draft);
    }

    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('districtLocationCatalog')->willReturn([
      [
        'dungeon_id' => self::DISTRICT_ID,
        'name' => 'Sumpward Drainworks',
        'status' => 'published',
      ],
      [
        'dungeon_id' => 'district-room',
        'name' => 'Room District',
        'status' => 'published',
      ],
      [
        'dungeon_id' => 'district-entry',
        'name' => 'Entry District',
        'status' => 'published',
      ],
      [
        'dungeon_id' => 'district-outline',
        'name' => 'Outline District',
        'status' => 'published',
      ],
      [
        'dungeon_id' => 'district-scene',
        'name' => 'Scene District',
        'status' => 'published',
      ],
    ]);

    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->method('get')->willReturn('csrf-token');
    $urls = $this->createMock(UrlGeneratorInterface::class);
    $urls->method('generateFromRoute')->willReturnCallback(
      static function (string $route, array $parameters = [], array $options = []): string {
        $url = '/r/' . $route . ($parameters === [] ? '' : '/' . implode('/', $parameters));
        $query = $options['query'] ?? [];
        if ($query !== []) {
          $url .= '?' . http_build_query($query);
        }
        return $url;
      },
    );

    $request = Request::create('/game-master/storyline-builder/item/r7-sealed-ledger/edit', 'GET', $query);
    $request->attributes->set('_route', 'dungeoncrawler_content.gm_storyline_item_editor');
    $stack = new RequestStack();
    $stack->push($request);
    $previous_container = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('request_stack', $stack);
    $container->set('url_generator', $urls);
    \Drupal::setContainer($container);

    try {
      $form = new SchemaDrivenDefinitionForm(
        $definitions,
        new DefinitionFormMapper(new DefinitionSchemaValidator()),
        $csrf,
        $drafts,
        $editor,
      );
      $form->setStringTranslation($this->getStringTranslationStub());
      $built = $form->buildForm([], new FormState(), 'item', 'r7-sealed-ledger');
      $element = $built['definition']['storyline_location_h3'] ?? NULL;
      $this->assertIsArray($element);
      $this->assertSame('div', $element['#tag']);
      return (string) $element['#value'];
    }
    finally {
      if ($previous_container !== NULL) {
        \Drupal::setContainer($previous_container);
      }
      else {
        \Drupal::unsetContainer();
      }
    }
  }

}
