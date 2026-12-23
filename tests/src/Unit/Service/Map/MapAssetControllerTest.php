<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Map;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Controller\MapAssetController;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

#[Group('dungeoncrawler_content')]
#[Group('map_scene')]
class MapAssetControllerTest extends UnitTestCase {

  use MapTestSupport;

  private function controller(bool $allowed): MapAssetController {
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('hasPermission')->willReturn($allowed);
    return new MapAssetController(
      $this->catalog(
        $this,
        fn() => $this->availableRows(),
        NULL,
        ['visual' => ['sprite_id' => 'rope_sprite']],
      ),
      $account,
    );
  }

  public function testResolvesRequestedAssets(): void {
    $request = Request::create('/api/map/assets', 'GET', [
      'context' => 'room',
      'terrain_types' => 'grass, snow, grass',
      'object_refs' => 'item:rope',
      'source_map' => 'room:room-1',
    ]);

    $response = $this->controller(TRUE)->assets($request);

    $this->assertSame(200, $response->getStatusCode());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame([
      'object:item:rope',
      'source_map:room:room-1',
      'terrain:grass',
      'terrain:snow',
    ], array_column($payload['assets'], 'asset_key'));
    foreach ($payload['assets'] as $asset) {
      $this->assertSame('available', $asset['status']);
      $this->assertSame('public://map/asset.png', $asset['url']);
    }
  }

  public function testInvalidContextReturns400(): void {
    $request = Request::create('/api/map/assets', 'GET', ['context' => 'bogus']);

    $response = $this->controller(TRUE)->assets($request);

    $this->assertSame(400, $response->getStatusCode());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame('map_asset_context_invalid', $payload['error']['code']);
  }

  public function testPermissionDeniedReturnsExplicitMissingRecords(): void {
    $request = Request::create('/api/map/assets', 'GET', [
      'context' => 'room',
      'terrain_types' => 'grass',
    ]);

    $response = $this->controller(FALSE)->assets($request);

    $this->assertSame(200, $response->getStatusCode());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertCount(1, $payload['assets']);
    $this->assertSame('missing', $payload['assets'][0]['status']);
    $this->assertSame('permission_denied', $payload['assets'][0]['missing_reason']);
    $this->assertSame('map_asset_catalog', $payload['assets'][0]['source']);
  }

  public function testNonStringListQueryReturns400(): void {
    $request = Request::create('/api/map/assets', 'GET', [
      'context' => 'room',
      'terrain_types' => ['grass'],
    ]);

    $response = $this->controller(TRUE)->assets($request);

    $this->assertSame(400, $response->getStatusCode());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame('map_asset_query_invalid:terrain_types', $payload['error']['code']);
  }

  public function testNonStringSourceMapReturns400(): void {
    $request = Request::create('/api/map/assets', 'GET', [
      'context' => 'room',
      'source_map' => ['room:room-1'],
    ]);

    $response = $this->controller(TRUE)->assets($request);

    $this->assertSame(400, $response->getStatusCode());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame('map_asset_source_map_invalid', $payload['error']['code']);
  }

  public function testInvalidObjectRefReturns400(): void {
    $request = Request::create('/api/map/assets', 'GET', [
      'context' => 'room',
      'object_refs' => 'nonsense',
    ]);

    $response = $this->controller(TRUE)->assets($request);

    $this->assertSame(400, $response->getStatusCode());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame('map_asset_ref_invalid:nonsense', $payload['error']['code']);
  }

}
