<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Geometry;

use Drupal\dungeoncrawler_content\Support\H3ExactArithmetic;
use Drupal\dungeoncrawler_content\Support\H3PredicateBudget;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use PHPUnit\Framework\TestCase;

/**
 * Qualifies exact geometry arithmetic independently of live scope queries.
 *
 * @group dungeoncrawler_content
 */
final class H3ExactArithmeticTest extends TestCase {

  /**
   * Tests canonical serialization rejects unrepresentable source geometry.
   */
  public function testCanonicalBinary64RejectsNonfiniteAndNegativeZero(): void {
    foreach ([INF, -INF, NAN, -0.0] as $value) {
      try {
        H3ExactArithmetic::binary64Hex($value);
        $this->fail('Invalid canonical geometry must not be serialized.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString('finite binary64', $exception->getMessage());
      }
    }
    $this->assertSame('0000000000000000', H3ExactArithmetic::binary64Hex(0.0));
    $this->assertSame('3fb999999999999a', H3ExactArithmetic::binary64Hex(0.1));
  }

  /**
   * Tests public numeric entry points reject missing GMP explicitly.
   */
  public function testMissingGmpFailsWithoutFloatFallback(): void {
    if (extension_loaded('gmp')) {
      $this->markTestSkipped('Missing-extension contract is checked in the ordinary PHP process.');
    }
    foreach ([
      static fn() => H3ExactArithmetic::binary64Rational(0.1),
      static fn() => H3ExactArithmetic::piBounds(),
      static fn() => H3ExactArithmetic::metricEnvelope(['min_x' => 0.0, 'max_x' => 0.0, 'min_y' => 0.0, 'max_y' => 0.0]),
      static fn() => H3ExactArithmetic::metricSegmentRelation(
        ['x' => 0.0, 'y' => 0.0],
        ['x' => 1.0, 'y' => 1.0],
        ['x' => 0.0, 'y' => 1.0],
        ['x' => 1.0, 'y' => 0.0],
      ),
      static fn() => H3ExactArithmetic::metricPointInAddressRing(
        ['x' => 0.0, 'y' => 0.0],
        [['x' => 0.0, 'y' => 0.0], ['x' => 1.0, 'y' => 0.0], ['x' => 0.0, 'y' => 1.0]],
      ),
      static fn() => H3ExactArithmetic::validateSimpleAddressRing(
        [['x' => 0.0, 'y' => 0.0], ['x' => 1.0, 'y' => 0.0], ['x' => 0.0, 'y' => 1.0]],
        new H3PredicateBudget(3),
      ),
      static fn() => H3ExactArithmetic::metricSegmentInAddressRing(
        ['x' => 0.0, 'y' => 0.0], ['x' => 1.0, 'y' => 1.0],
        [['x' => 0.0, 'y' => 0.0], ['x' => 1.0, 'y' => 0.0], ['x' => 0.0, 'y' => 1.0]],
        new H3PredicateBudget(12),
      ),
    ] as $operation) {
      try {
        $operation();
        $this->fail('Missing GMP must not produce an approximate geometry result.');
      }
      catch (\RuntimeException $exception) {
        $this->assertStringContainsString('H3 exact geometry requires ext-gmp', $exception->getMessage());
      }
    }
  }

  /**
   * Tests exact dyadics across the binary64 exponent range.
   */
  public function testRationalsPreserveNormalSubnormalAndExtremeBinary64(): void {
    $this->requireGmp();
    foreach ([
      [0.0, '0', '1'],
      [0.5, '1', '2'],
      [-0.5, '-1', '2'],
      [0.1, '3602879701896397', '36028797018963968'],
      [1.0, '1', '1'],
    ] as [$value, $numerator, $denominator]) {
      $rational = H3ExactArithmetic::binary64Rational($value);
      $this->assertSame($numerator, gmp_strval($rational['numerator']));
      $this->assertSame($denominator, gmp_strval($rational['denominator']));
    }
    $smallest = unpack('Evalue', hex2bin('0000000000000001'))['value'];
    $rational = H3ExactArithmetic::binary64Rational($smallest);
    $this->assertSame('1', gmp_strval($rational['numerator']));
    $this->assertSame(0, gmp_cmp(gmp_pow(2, 1074), $rational['denominator']));
    $largest = H3ExactArithmetic::binary64Rational(PHP_FLOAT_MAX);
    $expected = gmp_mul(gmp_sub(gmp_pow(2, 53), 1), gmp_pow(2, 971));
    $this->assertSame(0, gmp_cmp($expected, $largest['numerator']));
    $this->assertSame('1', gmp_strval($largest['denominator']));
  }

  /**
   * Tests orientation where ordinary floating determinants lose information.
   */
  public function testOrientationDoesNotLoseUnderflowOverflowOrExactContact(): void {
    $this->requireGmp();
    $origin = ['x' => 0.0, 'y' => 0.0];
    $smallest = unpack('Evalue', hex2bin('0000000000000001'))['value'];
    foreach ([$smallest, 1.0, PHP_FLOAT_MAX] as $scale) {
      $x = ['x' => $scale, 'y' => 0.0];
      $y = ['x' => 0.0, 'y' => $scale];
      $this->assertSame(1, H3ExactArithmetic::orientation($origin, $x, $y));
      $this->assertSame(-1, H3ExactArithmetic::orientation($origin, $y, $x));
      $this->assertSame(0, H3ExactArithmetic::orientation($origin, $x, $x));
    }
    $this->assertSame(1, H3ExactArithmetic::orientation(
      $origin,
      ['x' => 1.0, 'y' => 1.0],
      ['x' => 1.0, 'y' => 1.0 + 2.0 ** -52],
    ));
    $this->assertSame(0, H3ExactArithmetic::orientation(
      ['x' => -1.0, 'y' => -1.0],
      $origin,
      ['x' => 1.0, 'y' => 1.0],
    ));
  }

  /**
   * Tests malformed vertex contracts fail before arithmetic.
   */
  public function testOrientationRejectsMalformedCoordinates(): void {
    $this->expectException(\InvalidArgumentException::class);
    H3ExactArithmetic::orientation(['x' => 0], [], []);
  }

  /**
   * Tests exact closed contact independent of segment order and direction.
   */
  public function testClosedSegmentsRetainContactAndRejectCollinearExtensions(): void {
    $this->requireGmp();
    $point = static fn(float $x, float $y): array => ['x' => $x, 'y' => $y];
    foreach ([
      [[0.0, 0.0], [2.0, 2.0], [0.0, 2.0], [2.0, 0.0], TRUE],
      [[0.0, 0.0], [1.0, 0.0], [1.0, 0.0], [1.0, 1.0], TRUE],
      [[0.0, 0.0], [2.0, 0.0], [1.0, 0.0], [3.0, 0.0], TRUE],
      [[0.0, 0.0], [1.0, 0.0], [2.0, 0.0], [3.0, 0.0], FALSE],
      [[0.0, 0.0], [1.0, 0.0], [2.0, 0.0], [2.0, 1.0], FALSE],
      [[0.0, 0.0], [2.0, 0.0], [0.0, 1.0], [2.0, 1.0], FALSE],
      [[1.0, 1.0], [1.0, 1.0], [0.0, 0.0], [2.0, 2.0], TRUE],
      [[1.0, 1.0], [1.0, 1.0], [1.0, 1.0], [1.0, 1.0], TRUE],
      [[1.0, 1.0], [1.0, 1.0], [2.0, 2.0], [2.0, 2.0], FALSE],
      [[0.0, 0.0], [1.0, 1.0], [1.0, 1.0 + 2.0 ** -52], [0.0, 1.0], FALSE],
    ] as [$a, $b, $c, $d, $expected]) {
      $a = $point(...$a);
      $b = $point(...$b);
      $c = $point(...$c);
      $d = $point(...$d);
      foreach ([[$a, $b], [$b, $a]] as [$start, $end]) {
        foreach ([[$c, $d], [$d, $c]] as [$other_start, $other_end]) {
          $this->assertSame($expected, H3ExactArithmetic::segmentsIntersect($start, $end, $other_start, $other_end));
          $this->assertSame($expected, H3ExactArithmetic::segmentsIntersect($other_start, $other_end, $start, $end));
        }
      }
    }
  }

  /**
   * Tests crossing decisions outside ordinary determinant precision.
   */
  public function testClosedSegmentPredicatesDoNotUnderflowOrOverflow(): void {
    $this->requireGmp();
    $smallest = unpack('Evalue', hex2bin('0000000000000001'))['value'];
    foreach ([$smallest, PHP_FLOAT_MAX] as $scale) {
      $this->assertTrue(H3ExactArithmetic::segmentsIntersect(
        ['x' => -$scale, 'y' => -$scale],
        ['x' => $scale, 'y' => $scale],
        ['x' => -$scale, 'y' => $scale],
        ['x' => $scale, 'y' => -$scale],
      ));
      $this->assertFalse(H3ExactArithmetic::segmentsIntersect(
        ['x' => -$scale, 'y' => -$scale],
        ['x' => 0.0, 'y' => -$scale],
        ['x' => -$scale, 'y' => $scale],
        ['x' => 0.0, 'y' => $scale],
      ));
    }
  }

  /**
   * Tests invalid vertices cannot hide behind an earlier contact result.
   */
  public function testClosedSegmentPredicateValidatesAllEndpoints(): void {
    $this->requireGmp();
    $origin = ['x' => 0.0, 'y' => 0.0];
    foreach ([['x' => 0], ['x' => NAN, 'y' => 0.0], ['x' => -0.0, 'y' => 0.0]] as $invalid) {
      try {
        H3ExactArithmetic::segmentsIntersect($origin, $origin, $origin, $invalid);
        $this->fail('A shared valid endpoint must not mask invalid geometry.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString('H3', $exception->getMessage());
      }
    }
  }

  /**
   * Tests simple topology, including exact contact and adjacent backtracking.
   */
  public function testAddressRingTopology(): void {
    $this->requireGmp();
    $point = static fn(float $x, float $y): array => ['x' => $x, 'y' => $y];
    $valid = [
      $point(0, 0), $point(1, 0), $point(2, 0),
      $point(2, 2), $point(1, 1), $point(0, 2),
    ];
    foreach ([$valid, array_reverse($valid)] as $ring) {
      H3ExactArithmetic::validateSimpleAddressRing($ring, new H3PredicateBudget(15));
      $this->addToAssertionCount(1);
    }
    foreach ([
      [$point(0, 0), $point(2, 2), $point(0, 2), $point(2, 0)],
      [$point(0, 0), $point(2, 0), $point(1, 0), $point(1, 1)],
      [$point(0, 0), $point(2, 0), $point(2, 2), $point(1, 0), $point(0, 2)],
      [$point(0, 0), $point(1, 0), $point(2, 0)],
      [$point(0, 0), $point(1, 0), $point(0, 1), $point(0, 0)],
    ] as $ring) {
      try {
        H3ExactArithmetic::validateSimpleAddressRing($ring, new H3PredicateBudget(20));
        $this->fail('Invalid ring topology must be rejected.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString('H3 address ring', $exception->getMessage());
      }
    }
    try {
      H3ExactArithmetic::validateSimpleAddressRing($valid, new H3PredicateBudget(14));
      $this->fail('A partial topology check must not be accepted.');
    }
    catch (\OutOfRangeException $exception) {
      $this->assertStringContainsString('operation budget', $exception->getMessage());
    }
    foreach ([-1, 262145] as $budget) {
      try {
        new H3PredicateBudget($budget);
        $this->fail('An invalid topology budget must be rejected.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString('predicate budget', $exception->getMessage());
      }
    }
  }

  /**
   * Tests malformed later vertices cannot be hidden by an earlier crossing.
   */
  public function testAddressRingTopologyValidatesAllVertices(): void {
    $this->requireGmp();
    $ring = [
      ['x' => 0.0, 'y' => 0.0], ['x' => 2.0, 'y' => 2.0],
      ['x' => 0.0, 'y' => 2.0], ['x' => 2.0, 'y' => 0.0],
      ['x' => NAN, 'y' => 1.0],
    ];
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('finite binary64');
    H3ExactArithmetic::validateSimpleAddressRing($ring, new H3PredicateBudget(10));
  }

  /**
   * Tests affine pi predicates retain symbolic contact and separate extents.
   */
  public function testMetricSegmentRelationsRetainExactClosedContact(): void {
    $this->requireGmp();
    $point = static fn(float $x, float $y): array => ['x' => $x, 'y' => $y];
    foreach ([
      [[-1.0, 0.0], [1.0, 0.0], [0.0, -0.0000001], [0.0, 0.0000001], 'intersects'],
      [[0.0, 0.0], [1.0, 1.0], [0.0, 0.00000015], [0.00000015, 0.0000002], 'disjoint'],
      [[0.0, 0.0], [1.0, 1.0], [-0.0000001, 0.0], [0.0, 0.0], 'intersects'],
      [[1.0, 1.0], [2.0, 2.0], [0.0000001, 0.0000001], [0.0000004, 0.0000004], 'intersects'],
      [[1.0, 1.0], [2.0, 2.0], [-0.0000001, -0.0000001], [0.0, 0.0], 'disjoint'],
      [[1.0, 1.0], [1.0, 1.0], [0.0000001, 0.0000001], [0.0000004, 0.0000004], 'intersects'],
      [[0.0, 0.0], [0.0, 0.0], [0.0, 0.0], [0.0, 0.0], 'intersects'],
      [[0.0, 0.0], [0.0, 0.0], [0.0, 0.0000001], [0.0, 0.0000001], 'disjoint'],
      [[-10000.0, -10000.0], [10000.0, 10000.0], [-1.0, 0.0], [1.0, 0.0], 'intersects'],
    ] as [$a, $b, $c, $d, $expected]) {
      $a = $point(...$a);
      $b = $point(...$b);
      $c = $point(...$c);
      $d = $point(...$d);
      foreach ([[$a, $b], [$b, $a]] as [$start, $end]) {
        foreach ([[$c, $d], [$d, $c]] as [$other_start, $other_end]) {
          $this->assertSame($expected, H3ExactArithmetic::metricSegmentRelation($start, $end, $other_start, $other_end));
        }
      }
    }
    $smallest = unpack('Evalue', hex2bin('0000000000000001'))['value'];
    $this->assertSame('intersects', H3ExactArithmetic::metricSegmentRelation(
      $point(0.0, -$smallest), $point(0.0, $smallest),
      $point(-$smallest, 0.0), $point($smallest, 0.0),
    ));
  }

  /**
   * Tests precision exhaustion is explicit and can never mean disjointness.
   */
  public function testMetricSegmentRelationRetainsUncertaintyAtItsPrecisionBudget(): void {
    $this->requireGmp();
    $a = ['x' => 1.0, 'y' => -1.0];
    $b = ['x' => 1.0, 'y' => 1.0];
    $c = ['x' => M_PI / (180 * 111320), 'y' => -0.0000001];
    $d = ['x' => $c['x'], 'y' => 0.0000001];
    $this->assertSame('uncertain', H3ExactArithmetic::metricSegmentRelation($a, $b, $c, $d, 1));
    $this->assertSame('disjoint', H3ExactArithmetic::metricSegmentRelation($a, $b, $c, $d));
    foreach ([0, 161] as $terms) {
      try {
        H3ExactArithmetic::metricSegmentRelation($a, $b, $c, $d, $terms);
        $this->fail('Invalid precision budget must not produce a classification.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString('between 1 and 160', $exception->getMessage());
      }
    }
  }

  /**
   * Tests precision changes and public GMP mutations cannot poison reuse.
   */
  public function testInternalPiReuseDoesNotLeakOrReuseWrongPrecision(): void {
    $this->requireGmp();
    $a = ['x' => 1.0, 'y' => -1.0];
    $b = ['x' => 1.0, 'y' => 1.0];
    $c = ['x' => M_PI / (180 * 111320), 'y' => -0.0000001];
    $d = ['x' => $c['x'], 'y' => 0.0000001];
    $bounds = ['min_x' => 1.0, 'max_x' => 1.0, 'min_y' => 1.0, 'max_y' => 1.0];
    $envelope = H3ExactArithmetic::metricEnvelope($bounds);
    $this->assertSame('uncertain', H3ExactArithmetic::metricSegmentRelation($a, $b, $c, $d, 1));
    $this->assertSame('disjoint', H3ExactArithmetic::metricSegmentRelation($a, $b, $c, $d, 160));
    $public = H3ExactArithmetic::piBounds(160, 160);
    gmp_setbit($public['lower']['numerator'], 6000);
    gmp_setbit($public['upper']['numerator'], 6000);
    $this->assertSame('disjoint', H3ExactArithmetic::metricSegmentRelation($a, $b, $c, $d, 160));
    $this->assertSame($envelope, H3ExactArithmetic::metricEnvelope($bounds));
    $this->assertSame('uncertain', H3ExactArithmetic::metricSegmentRelation($a, $b, $c, $d, 1));
    foreach ([0, 161] as $terms) {
      try {
        H3ExactArithmetic::metricSegmentRelation($a, $b, $c, $d, $terms);
        $this->fail('Invalid precision must fail even after caching.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString('between 1 and 160', $exception->getMessage());
      }
    }
  }

  /**
   * Tests native boundary edges against a complete metric transect.
   */
  public function testMetricSegmentCrossesNativeH3BoundaryWithoutFloatProjection(): void {
    $this->requireGmp();
    $vertices = H3SpatialHelper::h3CellBoundary(H3SpatialHelper::localFiveFootFrameH3Index(0, 0, 11));
    $crossings = 0;
    foreach ($vertices as $index => $vertex) {
      $next = $vertices[($index + 1) % count($vertices)];
      $relation = H3ExactArithmetic::metricSegmentRelation(
        ['x' => -10000.0, 'y' => 0.0],
        ['x' => 10000.0, 'y' => 0.0],
        ['x' => $vertex['longitude_radians'], 'y' => $vertex['latitude_radians']],
        ['x' => $next['longitude_radians'], 'y' => $next['latitude_radians']],
      );
      $this->assertNotSame('uncertain', $relation);
      $crossings += (int) ($relation === 'intersects');
    }
    $this->assertSame(2, $crossings);
  }

  /**
   * Tests projection rejects out-of-domain and noncanonical vertices.
   */
  public function testMetricSegmentRelationRejectsInvalidSourceOrAddressVertices(): void {
    $this->requireGmp();
    $origin = ['x' => 0.0, 'y' => 0.0];
    foreach ([
      [['x' => 10000.01, 'y' => 0.0], $origin, $origin, $origin, \OutOfRangeException::class],
      [$origin, ['x' => 0.0, 'y' => -10000.01], $origin, $origin, \OutOfRangeException::class],
      [$origin, $origin, ['x' => -0.0, 'y' => 0.0], $origin, \InvalidArgumentException::class],
      [$origin, $origin, $origin, ['x' => 0.0, 'y' => INF], \InvalidArgumentException::class],
      [$origin, $origin, $origin, ['x' => 0], \InvalidArgumentException::class],
    ] as [$a, $b, $c, $d, $exception_class]) {
      try {
        H3ExactArithmetic::metricSegmentRelation($a, $b, $c, $d);
        $this->fail('Invalid input must not become a disjoint or uncertain candidate.');
      }
      catch (\InvalidArgumentException | \OutOfRangeException $exception) {
        $this->assertInstanceOf($exception_class, $exception);
      }
    }
  }

  /**
   * Tests point containment, concavity and closed symbolic boundary contact.
   */
  public function testMetricPointInAddressRingPreservesClosedContainment(): void {
    $this->requireGmp();
    $point = static fn(float $x, float $y): array => ['x' => $x, 'y' => $y];
    $square = [
      $point(-0.000001, -0.000001), $point(0.000001, -0.000001),
      $point(0.000001, 0.000001), $point(-0.000001, 0.000001),
    ];
    $concave = [
      $point(0.0, 0.0), $point(0.000004, 0.0),
      $point(0.000004, 0.000004), $point(0.000002, 0.000002),
      $point(0.0, 0.000004),
    ];
    foreach ([$square, array_reverse($square)] as $ring) {
      $this->assertSame('inside', H3ExactArithmetic::metricPointInAddressRing($point(0.0, 0.0), $ring));
      $this->assertSame('inside', H3ExactArithmetic::metricPointInAddressRing($point(1.0, -1.0), $ring));
      $this->assertSame('outside', H3ExactArithmetic::metricPointInAddressRing($point(10.0, 0.0), $ring));
      $this->assertSame('outside', H3ExactArithmetic::metricPointInAddressRing($point(0.0, -10.0), $ring));
    }
    foreach ([$concave, array_reverse($concave)] as $ring) {
      $this->assertSame('inside', H3ExactArithmetic::metricPointInAddressRing($point(6.375, 6.375), $ring));
      $this->assertSame('outside', H3ExactArithmetic::metricPointInAddressRing($point(12.75, 19.125), $ring));
      $this->assertSame('boundary', H3ExactArithmetic::metricPointInAddressRing($point(0.0, 0.0), $ring));
      $this->assertSame('boundary', H3ExactArithmetic::metricPointInAddressRing($point(1.0, 0.0), $ring));
    }
  }

  /**
   * Tests native H3 ring containment without rounding the metric point.
   */
  public function testMetricPointInNativeH3Boundary(): void {
    $this->requireGmp();
    $cell = H3SpatialHelper::localFiveFootFrameH3Index(0, 0, 11);
    $vertices = H3SpatialHelper::h3CellBoundary($cell);
    $ring = array_map(static fn(array $vertex): array => [
      'x' => $vertex['longitude_radians'],
      'y' => $vertex['latitude_radians'],
    ], $vertices);
    H3ExactArithmetic::validateSimpleAddressRing($ring, new H3PredicateBudget(45));
    $this->assertSame('inside', H3ExactArithmetic::metricPointInAddressRing(['x' => 0.0, 'y' => 0.0], $ring));
    $this->assertSame('outside', H3ExactArithmetic::metricPointInAddressRing(['x' => 10000.0, 'y' => 10000.0], $ring));
    $this->assertSame('intersects', H3ExactArithmetic::metricSegmentInAddressRing(
      ['x' => -100.0, 'y' => 0.0], ['x' => 100.0, 'y' => 0.0], $ring, new H3PredicateBudget(100),
    ));
  }

  /**
   * Tests closed segment and ring composition, including contained segments.
   */
  public function testMetricSegmentInAddressRing(): void {
    $this->requireGmp();
    $point = static fn(float $x, float $y): array => ['x' => $x, 'y' => $y];
    $square = [
      $point(-0.000001, -0.000001), $point(0.000001, -0.000001),
      $point(0.000001, 0.000001), $point(-0.000001, 0.000001),
    ];
    foreach ([$square, array_reverse($square)] as $ring) {
      foreach ([
        [$point(-10, 0), $point(10, 0), 'intersects'],
        [$point(0, 0), $point(1, 1), 'intersects'],
        [$point(0, 0), $point(0, 0), 'intersects'],
        [$point(10, 10), $point(20, 20), 'disjoint'],
      ] as [$a, $b, $expected]) {
        $this->assertSame($expected, H3ExactArithmetic::metricSegmentInAddressRing($a, $b, $ring, new H3PredicateBudget(18)));
        $this->assertSame($expected, H3ExactArithmetic::metricSegmentInAddressRing($b, $a, $ring, new H3PredicateBudget(18)));
      }
    }
    $triangle = [$point(0, 0), $point(0.000001, 0), $point(0, 0.000001)];
    $this->assertSame('intersects', H3ExactArithmetic::metricSegmentInAddressRing($point(-1, -1), $point(0, 0), $triangle, new H3PredicateBudget(12)));
    $edge = M_PI / (180 * 111320);
    $near = [
      $point($edge, -0.000001), $point(0.000001, -0.000001),
      $point(0.000001, 0.000001), $point($edge, 0.000001),
    ];
    $this->assertSame('uncertain', H3ExactArithmetic::metricSegmentInAddressRing($point(1, 0), $point(1, 0), $near, new H3PredicateBudget(18), 1));
    $this->assertSame('intersects', H3ExactArithmetic::metricSegmentInAddressRing($point(1, 0), $point(1, 0), $near, new H3PredicateBudget(18)));
  }

  /**
   * Tests invalid data and inadequate work cannot produce an accepted result.
   */
  public function testMetricSegmentInAddressRingRejectsInvalidInputs(): void {
    $this->requireGmp();
    $origin = ['x' => 0.0, 'y' => 0.0];
    $ring = [
      ['x' => -1.0, 'y' => -1.0], ['x' => 1.0, 'y' => -1.0],
      ['x' => 1.0, 'y' => 1.0], ['x' => -1.0, 'y' => 1.0],
    ];
    foreach ([
      [$origin, ['x' => NAN, 'y' => 0.0], $ring, 18, 160, \InvalidArgumentException::class],
      [$origin, $origin, [$ring[0], $ring[2], $ring[1], $ring[3]], 18, 160, \InvalidArgumentException::class],
      [$origin, $origin, $ring, 17, 160, \OutOfRangeException::class],
      [$origin, $origin, $ring, 18, 0, \InvalidArgumentException::class],
    ] as [$a, $b, $vertices, $budget, $terms, $exception_class]) {
      try {
        H3ExactArithmetic::metricSegmentInAddressRing($a, $b, $vertices, new H3PredicateBudget($budget), $terms);
        $this->fail('Invalid input must not yield a segment/ring result.');
      }
      catch (\InvalidArgumentException | \OutOfRangeException $exception) {
        $this->assertInstanceOf($exception_class, $exception);
      }
    }
  }

  /**
   * Tests multiple predicates consume one shared operation allowance.
   */
  public function testRingPredicatesShareTheirOperationBudget(): void {
    $this->requireGmp();
    $origin = ['x' => 0.0, 'y' => 0.0];
    $ring = [
      ['x' => -1.0, 'y' => -1.0], ['x' => 1.0, 'y' => -1.0],
      ['x' => 1.0, 'y' => 1.0], ['x' => -1.0, 'y' => 1.0],
    ];
    $budget = new H3PredicateBudget(24);
    H3ExactArithmetic::validateSimpleAddressRing($ring, $budget);
    $this->assertSame(18, $budget->remaining());
    $this->assertSame('intersects', H3ExactArithmetic::metricSegmentInAddressRing($origin, $origin, $ring, $budget));
    $this->assertSame(0, $budget->remaining());
    try {
      H3ExactArithmetic::metricSegmentInAddressRing($origin, $origin, $ring, $budget);
      $this->fail('A later predicate must not exceed the aggregate budget.');
    }
    catch (\OutOfRangeException $exception) {
      $this->assertStringContainsString('operation budget', $exception->getMessage());
    }
    $this->assertSame(0, $budget->remaining());
  }

  /**
   * Tests failed or invalid work reservations do not consume allowance.
   */
  public function testPredicateBudgetRejectsInvalidReservations(): void {
    $budget = new H3PredicateBudget(3);
    foreach ([-1, 4, PHP_INT_MAX] as $pairs) {
      try {
        $budget->reserve($pairs);
        $this->fail('Invalid or over-budget work must be rejected.');
      }
      catch (\InvalidArgumentException | \OutOfRangeException $exception) {
        $this->assertStringContainsString('H3 predicate', $exception->getMessage());
        $this->assertSame(3, $budget->remaining());
      }
    }
    $budget->reserve(3);
    $this->assertSame(0, $budget->remaining());
  }

  /**
   * Tests ambiguous near-boundary cases are never discarded.
   */
  public function testMetricPointInAddressRingRetainsPrecisionUncertainty(): void {
    $this->requireGmp();
    $edge = M_PI / (180 * 111320);
    $ring = [
      ['x' => $edge, 'y' => -0.000001], ['x' => 0.000001, 'y' => -0.000001],
      ['x' => 0.000001, 'y' => 0.000001], ['x' => $edge, 'y' => 0.000001],
    ];
    $point = ['x' => 1.0, 'y' => 0.0];
    $this->assertSame('uncertain', H3ExactArithmetic::metricPointInAddressRing($point, $ring, 1));
    $this->assertSame('inside', H3ExactArithmetic::metricPointInAddressRing($point, $ring));
  }

  /**
   * Tests malformed rings and invalid budgets fail before classification.
   */
  public function testMetricPointInAddressRingRejectsInvalidInputs(): void {
    $this->requireGmp();
    $origin = ['x' => 0.0, 'y' => 0.0];
    $ring = [$origin, ['x' => 0.0, 'y' => 1.0], ['x' => 1.0, 'y' => 0.0]];
    foreach ([
      [$origin, [], 160],
      [$origin, array_fill(0, 4097, $origin), 160],
      [$origin, [1 => $ring[0], 2 => $ring[1], 3 => $ring[2]], 160],
      [$origin, [$origin, $origin, $ring[2]], 160],
      [$origin, [$ring[0], $ring[1], $ring[2], $ring[2]], 160],
      [$origin, [$ring[0], $ring[1], ['x' => INF, 'y' => 0.0]], 160],
      [$origin, $ring, 0],
      [$origin, $ring, 161],
    ] as [$point, $candidate, $terms]) {
      try {
        H3ExactArithmetic::metricPointInAddressRing($point, $candidate, $terms);
        $this->fail('Invalid ring or precision must not classify a point.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString('H3', $exception->getMessage());
      }
    }
    try {
      H3ExactArithmetic::metricPointInAddressRing(['x' => 10001.0, 'y' => 0.0], $ring);
      $this->fail('Out-of-frame point must fail.');
    }
    catch (\OutOfRangeException $exception) {
      $this->assertStringContainsString('H3', $exception->getMessage());
    }
  }

  /**
   * Tests alternating-series bounds against a separate decimal algorithm.
   */
  public function testMachinIntervalsEncloseIndependentPiReference(): void {
    $this->requireGmp();
    // Chudnovsky decimal oracle, truncated after 120 decimal places.
    $digits = '3141592653589793238462643383279502884197169399375105820974944592307816406286208998628034825342117067982148086513282306647';
    $reference = gmp_init($digits);
    $scale = gmp_pow(10, strlen($digits) - 1);
    foreach ([[1, 1], [2, 2], [79, 23], [80, 24]] as [$fifth, $other]) {
      $bounds = H3ExactArithmetic::piBounds($fifth, $other);
      $this->assertLessThan(0, gmp_cmp(
        gmp_mul($bounds['lower']['numerator'], $scale),
        gmp_mul($reference, $bounds['lower']['denominator']),
      ));
      $this->assertGreaterThan(0, gmp_cmp(
        gmp_mul($bounds['upper']['numerator'], $scale),
        gmp_mul(gmp_add($reference, 1), $bounds['upper']['denominator']),
      ));
    }
    $width_numerator = gmp_sub(
      gmp_mul($bounds['upper']['numerator'], $bounds['lower']['denominator']),
      gmp_mul($bounds['lower']['numerator'], $bounds['upper']['denominator']),
    );
    $width_denominator = gmp_mul($bounds['lower']['denominator'], $bounds['upper']['denominator']);
    $this->assertGreaterThan(0, gmp_cmp($width_numerator, 0));
    $this->assertLessThan(0, gmp_cmp(gmp_mul($width_numerator, gmp_pow(10, 110)), $width_denominator));
    foreach ([[0, 24], [80, 0], [161, 24], [80, 161]] as [$fifth, $other]) {
      try {
        H3ExactArithmetic::piBounds($fifth, $other);
        $this->fail('Unbounded arctangent work must be rejected.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString('between 1 and 160', $exception->getMessage());
      }
    }
  }

  /**
   * Tests directed rounding against independently generated bit patterns.
   */
  public function testStrictOutwardRoundingMatchesFractionOracle(): void {
    $this->requireGmp();
    // Fraction/nextafter vectors include exact and inexact subnormals.
    foreach ([
      [gmp_init(0), gmp_init(1), '8000000000000001', '0000000000000001'],
      [gmp_init(1), gmp_init(1), '3fefffffffffffff', '3ff0000000000001'],
      [gmp_init(-1), gmp_init(1), 'bff0000000000001', 'bfefffffffffffff'],
      [gmp_init(1), gmp_init(10), '3fb9999999999998', '3fb999999999999b'],
      [gmp_init(-1), gmp_init(10), 'bfb999999999999b', 'bfb9999999999998'],
      [gmp_init(1), gmp_pow(2, 1075), '8000000000000001', '0000000000000002'],
      [gmp_init(-1), gmp_pow(2, 1075), '8000000000000002', '0000000000000001'],
      [gmp_init(1), gmp_pow(2, 1074), '0000000000000000', '0000000000000002'],
      [gmp_init(-1), gmp_pow(2, 1074), '8000000000000002', '0000000000000000'],
    ] as [$numerator, $denominator, $lower, $upper]) {
      $this->assertSame($lower, H3ExactArithmetic::binary64Hex(H3ExactArithmetic::outwardFloat($numerator, $denominator, FALSE)));
      $this->assertSame($upper, H3ExactArithmetic::binary64Hex(H3ExactArithmetic::outwardFloat($numerator, $denominator, TRUE)));
    }
  }

  /**
   * Tests invalid rationals cannot produce valid-looking finite envelopes.
   */
  public function testOutwardRoundingRejectsInvalidDenominatorsAndInfiniteEndpoints(): void {
    $this->requireGmp();
    foreach ([0, -1] as $denominator) {
      try {
        H3ExactArithmetic::outwardFloat(gmp_init(1), gmp_init($denominator), TRUE);
        $this->fail('Non-positive denominator must be rejected.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString('denominators must be positive', $exception->getMessage());
      }
    }
    $maximum = H3ExactArithmetic::binary64Rational(PHP_FLOAT_MAX)['numerator'];
    foreach ([
      [$maximum, TRUE],
      [gmp_neg($maximum), FALSE],
      [gmp_mul($maximum, 2), FALSE],
      [gmp_mul($maximum, -2), TRUE],
    ] as [$numerator, $upper]) {
      try {
        H3ExactArithmetic::outwardFloat($numerator, gmp_init(1), $upper);
        $this->fail('Infinite envelope endpoints must be rejected.');
      }
      catch (\OutOfRangeException $exception) {
        $this->assertStringContainsString('finite binary64', $exception->getMessage());
      }
    }
    $this->assertSame('7feffffffffffffe', H3ExactArithmetic::binary64Hex(H3ExactArithmetic::outwardFloat($maximum, gmp_init(1), FALSE)));
    $this->assertSame('ffeffffffffffffe', H3ExactArithmetic::binary64Hex(H3ExactArithmetic::outwardFloat(gmp_neg($maximum), gmp_init(1), TRUE)));
  }

  /**
   * Tests projection signs, strict expansion and complete frame endpoints.
   */
  public function testMetricEnvelopesMatchIndependentFractionMachinOracle(): void {
    $this->requireGmp();
    foreach ([
      [0.0, '8000000000000001', '0000000000000001'],
      [0.000001, '3d4610c54058021d', '3d4610c540580220'],
      [-0.000001, 'bd4610c540580220', 'bd4610c54058021d'],
      [1.524, '3e9008f5e7af34a1', '3e9008f5e7af34a4'],
      [-1.524, 'be9008f5e7af34a4', 'be9008f5e7af34a1'],
      [10000.0, '3f59b008cc9b2b02', '3f59b008cc9b2b05'],
      [-10000.0, 'bf59b008cc9b2b05', 'bf59b008cc9b2b02'],
    ] as [$coordinate, $lower, $upper]) {
      $result = H3ExactArithmetic::metricEnvelope([
        'min_x' => $coordinate,
        'max_x' => $coordinate,
        'min_y' => $coordinate,
        'max_y' => $coordinate,
      ]);
      foreach (['min_lon', 'min_lat'] as $key) {
        $this->assertSame($lower, H3ExactArithmetic::binary64Hex($result[$key]));
      }
      foreach (['max_lon', 'max_lat'] as $key) {
        $this->assertSame($upper, H3ExactArithmetic::binary64Hex($result[$key]));
      }
    }
    $result = H3ExactArithmetic::metricEnvelope([
      'min_x' => -10000.0,
      'max_x' => 1.524,
      'min_y' => -1.524,
      'max_y' => 10000.0,
    ]);
    $this->assertSame([
      'min_lon' => 'bf59b008cc9b2b05',
      'max_lon' => '3e9008f5e7af34a4',
      'min_lat' => 'be9008f5e7af34a4',
      'max_lat' => '3f59b008cc9b2b05',
    ], array_map(H3ExactArithmetic::binary64Hex(...), $result));
  }

  /**
   * Tests malformed and out-of-domain boxes fail before projection.
   */
  public function testMetricEnvelopesRejectInvalidSourceBounds(): void {
    $valid = ['min_x' => 0.0, 'max_x' => 1.0, 'min_y' => 0.0, 'max_y' => 1.0];
    foreach ([
      [],
      ['min_x' => 0] + $valid,
      ['min_x' => 2.0] + $valid,
      ['min_y' => 2.0] + $valid,
      ['min_x' => -0.0] + $valid,
      ['max_x' => INF] + $valid,
      ['max_y' => NAN] + $valid,
      ['min_x' => -10000.001] + $valid,
      ['max_y' => 10000.001] + $valid,
    ] as $bounds) {
      try {
        H3ExactArithmetic::metricEnvelope($bounds);
        $this->fail('Invalid source bounds must not reach envelope arithmetic.');
      }
      catch (\InvalidArgumentException | \OutOfRangeException $exception) {
        $this->assertStringContainsString('H3', $exception->getMessage());
      }
    }
  }

  /**
   * Skips numeric qualification when the process lacks its exact dependency.
   */
  private function requireGmp(): void {
    if (!extension_loaded('gmp')) {
      $this->markTestSkipped('Run the exact numeric checks with an explicitly loaded GMP extension.');
    }
  }

}
