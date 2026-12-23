<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Schema;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\Map\MapSceneValidator;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Verifies the canonical MapScene and MapScenePatch contracts.
 *
 * @group dungeoncrawler_content
 * @group map_scene
 */
class MapSceneContractTest extends UnitTestCase {

  private MapSceneValidator $validator;

  protected function setUp(): void {
    parent::setUp();
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);
    $this->validator = new MapSceneValidator(new StateValidationService($logger_factory));
  }

  /**
   * Builds a minimal valid editor scene fixture.
   */
  private function validScene(): array {
    $layers = [];
    $visibility = [
      'source_art' => TRUE,
      'terrain' => TRUE,
      'district_cells' => FALSE,
      'objects' => TRUE,
      'grid' => TRUE,
      'labels' => TRUE,
      'fog' => FALSE,
      'tokens' => FALSE,
      'overlays' => FALSE,
      'hud' => TRUE,
    ];
    foreach (MapSceneValidator::LAYER_ORDER as $id) {
      $layers[] = [
        'id' => $id,
        'label' => ucfirst(str_replace('_', ' ', $id)),
        'z_index' => MapSceneValidator::LAYER_Z_INDEX[$id],
        'surface_scope' => MapSceneValidator::LAYER_SCOPE[$id],
        'visible' => $visibility[$id],
        'interactive' => FALSE,
        'asset_key' => $id === 'source_art' ? 'source_map:room-1' : NULL,
      ];
    }

    return [
      'schema_version' => 'map-scene-v1',
      'scene_id' => 'room_editor:room-1',
      'revision' => 3,
      'profile' => 'room_editor',
      'surface_binding' => [
        'surface' => 'room_editor',
        'context_id' => 'room-1',
        'campaign_id' => 0,
      ],
      'coordinate_system' => [
        'domain' => 'axial',
        'orientation' => 'pointy_top',
        'hex_size' => 32,
        'width' => 800,
        'height' => 600,
      ],
      'capabilities' => [
        'edit' => TRUE,
        'overlays' => FALSE,
        'fog_of_war' => FALSE,
        'tokens' => FALSE,
        'labels' => TRUE,
        'source_art' => TRUE,
        'measure' => TRUE,
        'pan' => TRUE,
        'zoom' => TRUE,
      ],
      'bounds' => [
        'min_x' => 0,
        'min_y' => 0,
        'max_x' => 100,
        'max_y' => 100,
      ],
      'camera' => $this->camera(),
      'layers' => $layers,
      'cells' => [[
        'cell_key' => 'axial:0,0',
        'cell_ref' => [
          'domain' => 'axial',
          'axial' => ['q' => 0, 'r' => 0],
        ],
        'terrain_type' => 'grass',
        'terrain_asset_key' => 'terrain:grass',
        'source_asset_key' => 'source_map:room-1',
        'label' => NULL,
        'visible' => TRUE,
        'tags' => [],
      ]],
      'placements' => [[
        'placement_id' => 'object-chair-1',
        'kind' => 'object',
        'object_ref' => 'furniture:chair',
        'cell_key' => 'axial:0,0',
        'position' => NULL,
        'layer_id' => 'objects',
        'asset_key' => 'object:chair',
        'label' => NULL,
        'rotation_degrees' => 0,
        'scale' => 1,
        'z_order' => 0,
        'visible' => TRUE,
        'interactive' => TRUE,
        'hit_area' => ['shape' => 'circle', 'width' => 20, 'height' => 20],
      ]],
      'assets' => [
        $this->availableAsset('terrain:grass', 'terrain'),
        $this->availableAsset('object:chair', 'object'),
        $this->availableAsset('source_map:room-1', 'source_map'),
      ],
      'selection' => [
        'selected_cell_keys' => [],
        'selected_placement_ids' => [],
        'hovered_cell_key' => NULL,
        'hovered_placement_id' => NULL,
      ],
    ];
  }

  private function camera(): array {
    return [
      'focus' => 'axial:0,0',
      'center' => ['x' => 50, 'y' => 50],
      'zoom' => 1,
      'rotation_degrees' => 0,
      'fit_mode' => 'manual',
      'padding' => 16,
      'viewport_size' => ['width' => 800, 'height' => 600],
    ];
  }

  private function availableAsset(string $key, string $kind): array {
    return [
      'asset_key' => $key,
      'kind' => $kind,
      'variant' => NULL,
      'status' => 'available',
      'url' => '/sites/default/files/' . str_replace(':', '-', $key) . '.png',
      'missing_reason' => NULL,
      'source' => 'generated',
      'hash' => str_repeat('a', 64),
      'width' => 64,
      'height' => 64,
      'mime_type' => 'image/png',
    ];
  }

  public function testValidSceneAndPatchPass(): void {
    $scene = $this->validScene();
    $result = $this->validator->validateScene($scene);
    $this->assertTrue($result['valid'], implode("\n", $result['errors']));

    $patch = [
      'schema_version' => 'map-scene-patch-v1',
      'scene_id' => 'room_editor:room-1',
      'base_revision' => 3,
      'source' => 'viewport',
      'operations' => [[
        'op' => 'set_camera',
        'camera' => array_merge($this->camera(), ['zoom' => 1.5, 'fit_mode' => 'fit_bounds']),
      ]],
    ];
    $patch_result = $this->validator->validatePatch($patch, $scene);
    $this->assertTrue($patch_result['valid'], implode("\n", $patch_result['errors']));

    $asset = $this->availableAsset('terrain:grass', 'terrain');
    $asset['status'] = 'missing';
    $asset['url'] = NULL;
    $asset['missing_reason'] = 'file_missing';
    $asset['width'] = NULL;
    $asset['height'] = NULL;
    $asset['mime_type'] = NULL;
    $asset['hash'] = NULL;
    $asset_patch = [
      'schema_version' => 'map-scene-patch-v1',
      'scene_id' => 'room_editor:room-1',
      'base_revision' => 3,
      'source' => 'asset_loader',
      'operations' => [['op' => 'set_asset', 'asset' => $asset]],
    ];
    $asset_result = $this->validator->validatePatch($asset_patch, $scene);
    $this->assertTrue($asset_result['valid'], implode("\n", $asset_result['errors']));
  }

  public function testSchemaRejectsUndeclaredFieldsAndBadTypes(): void {
    $scene = $this->validScene();
    $scene['unexpected'] = TRUE;
    $scene['camera']['zoom'] = 'not-a-number';
    $result = $this->validator->validateScene($scene);
    $this->assertFalse($result['valid']);
    $this->assertNotEmpty($result['errors']);
  }

  public function testLayerOrderAndScopeInvariants(): void {
    $scene = $this->validScene();
    $scene['layers'][0]['surface_scope'] = 'screen';
    $scene['layers'][1]['z_index'] = 99;
    $scene['layers'] = array_reverse($scene['layers']);
    $result = $this->validator->validateScene($scene);
    $this->assertFalse($result['valid']);
    $errors = implode("\n", $result['errors']);
    $this->assertStringContainsString('canonical layer order', $errors);
    $this->assertStringContainsString('surface_scope', $errors);
    $this->assertStringContainsString('z_index', $errors);
  }

  public function testAssetStateRulesAreExplicit(): void {
    $scene = $this->validScene();
    $scene['assets'][0]['url'] = NULL;
    $scene['assets'][1]['status'] = 'missing';
    $scene['assets'][1]['missing_reason'] = NULL;
    $scene['assets'][1]['url'] = '/still-there.png';
    $result = $this->validator->validateScene($scene);
    $this->assertFalse($result['valid']);
    $errors = implode("\n", $result['errors']);
    $this->assertStringContainsString('available assets require a non-empty URL', $errors);
    $this->assertStringContainsString('missing assets require an explicit missing_reason', $errors);
    $this->assertStringContainsString('missing assets must have null url', $errors);
  }

  public function testReferenceIntegrityAndAssetKinds(): void {
    $scene = $this->validScene();
    $scene['placements'][0]['cell_key'] = 'axial:9,9';
    $scene['placements'][0]['asset_key'] = 'terrain:grass';
    $scene['cells'][0]['terrain_asset_key'] = 'object:chair';
    $result = $this->validator->validateScene($scene);
    $this->assertFalse($result['valid']);
    $errors = implode("\n", $result['errors']);
    $this->assertStringContainsString('unknown cell', $errors);
    $this->assertStringContainsString('must have kind "object"', $errors);
    $this->assertStringContainsString('must have kind "terrain"', $errors);
  }

  public function testProfileCapabilityAndPlacementRules(): void {
    $scene = $this->validScene();
    $scene['capabilities']['edit'] = FALSE;
    $scene['capabilities']['tokens'] = TRUE;
    $scene['capabilities']['labels'] = FALSE;
    $scene['placements'][0]['interactive'] = FALSE;
    $result = $this->validator->validateScene($scene);
    $this->assertFalse($result['valid']);
    $errors = implode("\n", $result['errors']);
    $this->assertStringContainsString('editor profiles require edit capability', $errors);
    $this->assertStringContainsString('editor profiles must not advertise token layer capability', $errors);
    $this->assertStringContainsString('cannot be visible when capability "labels" is false', $errors);
    $this->assertStringContainsString('non-interactive placements must have null hit_area', $errors);
  }

  public function testPatchOperationLegalityRevisionGuardAndDuplicates(): void {
    $scene = $this->validScene();
    $patch = [
      'schema_version' => 'map-scene-patch-v1',
      'scene_id' => 'room_editor:room-1',
      'base_revision' => 2,
      'source' => 'asset_loader',
      'operations' => [
        ['op' => 'set_camera', 'camera' => $this->camera()],
        ['op' => 'set_layer_visibility', 'layer_id' => 'labels', 'visible' => FALSE, 'camera' => $this->camera()],
        ['op' => 'set_layer_visibility', 'layer_id' => 'labels', 'visible' => TRUE],
      ],
    ];
    $result = $this->validator->validatePatch($patch, $scene);
    $this->assertFalse($result['valid']);
    $errors = implode("\n", $result['errors']);
    $this->assertStringContainsString('base_revision: must equal current scene revision 3', $errors);
    $this->assertStringContainsString('not allowed from source "asset_loader"', $errors);
    $this->assertStringContainsString('.camera: not allowed for operation "set_layer_visibility"', $errors);
    $this->assertStringContainsString('duplicate operation targeting "set_layer_visibility:labels"', $errors);
  }

  public function testPatchRejectsUnknownAssetAndIdentityChanges(): void {
    $scene = $this->validScene();
    $asset = $this->availableAsset('terrain:grass', 'terrain');
    $asset['kind'] = 'object';
    $asset['asset_key'] = 'terrain:grass';
    $patch = [
      'schema_version' => 'map-scene-patch-v1',
      'scene_id' => 'room_editor:room-1',
      'base_revision' => 3,
      'source' => 'asset_loader',
      'operations' => [['op' => 'set_asset', 'asset' => $asset]],
    ];
    $result = $this->validator->validatePatch($patch, $scene);
    $this->assertFalse($result['valid']);
    $errors = implode("\n", $result['errors']);
    $this->assertStringContainsString('asset_key: must be prefixed with "object:"', $errors);
    $this->assertStringContainsString('cannot change asset kind', $errors);

    $patch['operations'][0]['asset'] = array_merge($this->availableAsset('terrain:unknown', 'terrain'));
    $unknown = $this->validator->validatePatch($patch, $scene);
    $this->assertFalse($unknown['valid']);
    $this->assertStringContainsString('unknown asset "terrain:unknown"', implode("\n", $unknown['errors']));

    $missing_key = [
      'schema_version' => 'map-scene-patch-v1',
      'scene_id' => 'room_editor:room-1',
      'base_revision' => 3,
      'source' => 'interaction',
      'operations' => [['op' => 'set_layer_visibility', 'layer_id' => 'labels']],
    ];
    $missing_result = $this->validator->validatePatch($missing_key, $scene);
    $this->assertFalse($missing_result['valid']);
    $this->assertStringContainsString('.visible: required for operation "set_layer_visibility"', implode("\n", $missing_result['errors']));
  }

  public function testPatchCapabilityAndLayerVisibilityParity(): void {
    $scene = $this->validScene();

    $show_overlays = [
      'schema_version' => 'map-scene-patch-v1',
      'scene_id' => 'room_editor:room-1',
      'base_revision' => 3,
      'source' => 'surface',
      'operations' => [[
        'op' => 'set_layer_visibility',
        'layer_id' => 'overlays',
        'visible' => TRUE,
      ]],
    ];
    $result = $this->validator->validatePatch($show_overlays, $scene);
    $this->assertFalse($result['valid']);
    $this->assertStringContainsString(
      'cannot be visible when capability "overlays" is false',
      implode("\n", $result['errors'])
    );

    $disable_overlays = [
      'schema_version' => 'map-scene-patch-v1',
      'scene_id' => 'room_editor:room-1',
      'base_revision' => 3,
      'source' => 'surface',
      'operations' => [[
        'op' => 'set_capabilities',
        'capabilities' => array_merge($scene['capabilities'], ['labels' => FALSE]),
      ]],
    ];
    $result = $this->validator->validatePatch($disable_overlays, $scene);
    $this->assertFalse($result['valid']);
    $this->assertStringContainsString(
      'disables "labels" while layer "labels" is visible',
      implode("\n", $result['errors'])
    );

    $drop_source_capability = [
      'schema_version' => 'map-scene-patch-v1',
      'scene_id' => 'room_editor:room-1',
      'base_revision' => 3,
      'source' => 'surface',
      'operations' => [[
        'op' => 'set_capabilities',
        'capabilities' => array_merge($scene['capabilities'], [
          'source_art' => FALSE,
          'labels' => FALSE,
        ]),
      ]],
    ];
    $result = $this->validator->validatePatch($drop_source_capability, $scene);
    $this->assertFalse($result['valid']);
    $this->assertStringContainsString(
      'source_art layer must not reference an asset when capability is false',
      implode("\n", $result['errors'])
    );
  }

  public function testMapSceneContractsAreRegisteredAndStrict(): void {
    $root = dirname(__DIR__, 4);
    $registry = json_decode((string) file_get_contents($root . '/config/schemas/contract_registry.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    foreach (['map_scene', 'map_scene_patch'] as $contract) {
      $this->assertArrayHasKey($contract, $registry['contracts']);
      $path = $root . '/config/schemas/' . $registry['contracts'][$contract]['schema'];
      $schema = json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame('http://json-schema.org/draft-07/schema#', $schema['$schema']);
      $this->assertFalse($schema['additionalProperties']);
    }
  }

}
