<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Elevation;

use Drupal\dungeoncrawler_content\Service\Elevation\OpenTopoDataElevationProvider;
use Drupal\dungeoncrawler_content\Service\Elevation\OpenTopoDataRequestPacer;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * @group dungeoncrawler_content
 */
final class OpenTopoDataElevationProviderTest extends UnitTestCase {

  private function cell(int $offset = 0): string {
    $base = H3SpatialHelper::latLngToH3Index(39.95, -75.16, H3SpatialHelper::TACTICAL_RESOLUTION);
    return $offset === 0 ? $base : H3SpatialHelper::h3CellAtOffset($base, $offset, 0);
  }

  private function pacer(float &$now, array &$sleeps): OpenTopoDataRequestPacer {
    return new OpenTopoDataRequestPacer(
      static function () use (&$now): float {
        return $now;
      },
      static function (float $seconds) use (&$now, &$sleeps): void {
        $sleeps[] = $seconds;
        $now += $seconds;
      },
    );
  }

  private function okResponse(int $count = 1): Response {
    return new Response(200, [], json_encode([
      'results' => array_fill(0, $count, ['elevation' => 12.5]),
    ], JSON_THROW_ON_ERROR));
  }

  public function testRejectsBatchOverMaximumWithoutIo(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->never())->method('request');
    $now = 0.0;
    $sleeps = [];
    $provider = new OpenTopoDataElevationProvider($http, $this->pacer($now, $sleeps));

    try {
      $provider->fetchElevations(array_fill(0, 101, 'cell'), 'ned10m');
      $this->fail('Expected oversized batch rejection.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('district_elevation_provider_batch_too_large', $exception->getMessage());
    }
  }

  public function testEmptyBatchReturnsWithoutRequest(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->never())->method('request');
    $now = 0.0;
    $sleeps = [];
    $provider = new OpenTopoDataElevationProvider($http, $this->pacer($now, $sleeps));

    $this->assertSame([], $provider->fetchElevations([], 'ned10m'));
  }

  public function testAcceptsMaximumBatchSize(): void {
    $cells = [];
    for ($i = 0; $i < 100; $i++) {
      $cells[] = $this->cell($i);
    }
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->once())->method('request')->willReturn($this->okResponse(100));
    $now = 0.0;
    $sleeps = [];
    $provider = new OpenTopoDataElevationProvider($http, $this->pacer($now, $sleeps));

    $this->assertCount(100, $provider->fetchElevations($cells, 'ned10m'));
  }

  public function testPacesConsecutiveRequestsToOnePerSecond(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->exactly(2))->method('request')->willReturnOnConsecutiveCalls(
      $this->okResponse(),
      $this->okResponse(),
    );
    $now = 0.0;
    $sleeps = [];
    $provider = new OpenTopoDataElevationProvider($http, $this->pacer($now, $sleeps));

    $provider->fetchElevations([$this->cell()], 'ned10m');
    $provider->fetchElevations([$this->cell()], 'ned10m');

    $this->assertEqualsWithDelta([1.0], $sleeps, 1e-6);
  }

  public function testRetriesTransient503WithExponentialBackoff(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->exactly(3))->method('request')->willReturnOnConsecutiveCalls(
      new Response(503, [], 'unavailable'),
      new Response(502, [], 'bad gateway'),
      $this->okResponse(),
    );
    $now = 0.0;
    $sleeps = [];
    $provider = new OpenTopoDataElevationProvider($http, $this->pacer($now, $sleeps));

    $results = $provider->fetchElevations([$this->cell()], 'ned10m');

    $this->assertSame(12.5, $results[$this->cell()]->elevationMeters);
    $this->assertEqualsWithDelta([1.0, 2.0], $sleeps, 1e-6);
  }

  public function testRetries429HonoringRetryAfter(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->exactly(2))->method('request')->willReturnOnConsecutiveCalls(
      new Response(429, ['Retry-After' => '3'], 'slow down'),
      $this->okResponse(),
    );
    $now = 0.0;
    $sleeps = [];
    $provider = new OpenTopoDataElevationProvider($http, $this->pacer($now, $sleeps));

    $provider->fetchElevations([$this->cell()], 'ned10m');

    $this->assertEqualsWithDelta([3.0], $sleeps, 1e-6);
  }

  public function testRetriesTransientNetworkFailure(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->exactly(2))->method('request')->willReturnOnConsecutiveCalls(
      $this->throwException(new ConnectException('Connection timed out', new Request('GET', 'https://api.opentopodata.org/v1/ned10m'))),
      $this->okResponse(),
    );
    $now = 0.0;
    $sleeps = [];
    $provider = new OpenTopoDataElevationProvider($http, $this->pacer($now, $sleeps));

    $results = $provider->fetchElevations([$this->cell()], 'ned10m');

    $this->assertSame(12.5, $results[$this->cell()]->elevationMeters);
    $this->assertEqualsWithDelta([1.0], $sleeps, 1e-6);
  }

  public function testHardFailsAfterBoundedAttempts(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->exactly(OpenTopoDataElevationProvider::MAX_ATTEMPTS))
      ->method('request')
      ->willReturn(new Response(503, [], 'unavailable'));
    $now = 0.0;
    $sleeps = [];
    $provider = new OpenTopoDataElevationProvider($http, $this->pacer($now, $sleeps));

    try {
      $provider->fetchElevations([$this->cell()], 'ned10m');
      $this->fail('Expected bounded HTTP failure.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_elevation_provider_http_503', $exception->getMessage());
      $this->assertEqualsWithDelta([1.0, 2.0, 4.0], $sleeps, 1e-6);
    }
  }

  public function testDoesNotRetryNonTransientHttpError(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->once())->method('request')->willReturn(new Response(400, [], 'bad request'));
    $now = 0.0;
    $sleeps = [];
    $provider = new OpenTopoDataElevationProvider($http, $this->pacer($now, $sleeps));

    try {
      $provider->fetchElevations([$this->cell()], 'ned10m');
      $this->fail('Expected non-transient HTTP failure.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_elevation_provider_http_400', $exception->getMessage());
      $this->assertSame([], $sleeps);
    }
  }

}
