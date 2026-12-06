<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Support;

/**
 * Exact binary64 arithmetic for H3 geometry normalization and predicates.
 */
final class H3ExactArithmetic {

  /**
   * Internal certified interval reused only by geometry operations.
   *
   * @var array{terms: int, lower: array{numerator: \GMP, denominator: \GMP}, upper: array{numerator: \GMP, denominator: \GMP}}|null
   */
  private static ?array $cachedPiBounds = NULL;

  /**
   * Preserve canonical finite binary64 geometry without decimal rounding.
   */
  public static function binary64Hex(float $value): string {
    $bits = bin2hex(pack('E', $value));
    if (!is_finite($value) || $bits === '8000000000000000') {
      throw new \InvalidArgumentException('H3 geometry requires finite binary64 values without negative zero.');
    }
    return $bits;
  }

  /**
   * Interpret a binary64 value as an exact reduced dyadic rational.
   *
   * @return array{numerator: \GMP, denominator: \GMP}
   *   Exact reduced rational value.
   */
  public static function binary64Rational(float $value): array {
    self::binary64Hex($value);
    if (!extension_loaded('gmp')) {
      throw new \RuntimeException('H3 exact geometry requires ext-gmp; no float-only predicate is supported.');
    }
    if (PHP_INT_SIZE !== 8) {
      throw new \RuntimeException('H3 exact binary64 decoding requires 64-bit PHP integers.');
    }
    $words = unpack('Nhigh/Nlow', pack('E', $value));
    $encoded_exponent = ($words['high'] >> 20) & 0x7ff;
    $mantissa = (($words['high'] & 0xfffff) << 32) | $words['low'];
    if ($encoded_exponent !== 0) {
      $mantissa |= 1 << 52;
    }
    $exponent = $encoded_exponent === 0 ? -1074 : $encoded_exponent - 1023 - 52;
    $numerator = gmp_init($mantissa);
    if (($words['high'] & 0x80000000) !== 0) {
      $numerator = gmp_neg($numerator);
    }
    $denominator = gmp_init(1);
    if ($exponent >= 0) {
      $numerator = gmp_mul($numerator, gmp_pow(2, $exponent));
    }
    else {
      $denominator = gmp_pow(2, -$exponent);
    }
    $gcd = gmp_gcd($numerator, $denominator);
    return [
      'numerator' => gmp_div_q($numerator, $gcd),
      'denominator' => gmp_div_q($denominator, $gcd),
    ];
  }

  /**
   * Return -1/0/1 for clockwise/closed contact/counterclockwise orientation.
   *
   * This is exact only for the supplied address-plane binary64 vertices;
   * interval-projected geometry requires its separate certified bounds.
   *
   * @param array{x: float, y: float} $a
   *   First address-plane vertex.
   * @param array{x: float, y: float} $b
   *   Second address-plane vertex.
   * @param array{x: float, y: float} $c
   *   Third address-plane vertex.
   */
  public static function orientation(array $a, array $b, array $c): int {
    $points = [];
    foreach ([$a, $b, $c] as $point) {
      $points[] = self::pointRationals($point);
    }
    $ab_x = self::subtract($points[1]['x'], $points[0]['x']);
    $ab_y = self::subtract($points[1]['y'], $points[0]['y']);
    $ac_x = self::subtract($points[2]['x'], $points[0]['x']);
    $ac_y = self::subtract($points[2]['y'], $points[0]['y']);
    $left = gmp_mul($ab_x['numerator'], $ac_y['numerator']);
    $right = gmp_mul($ab_y['numerator'], $ac_x['numerator']);
    $left_denominator = gmp_mul($ab_x['denominator'], $ac_y['denominator']);
    $right_denominator = gmp_mul($ab_y['denominator'], $ac_x['denominator']);
    return gmp_cmp(gmp_mul($left, $right_denominator), gmp_mul($right, $left_denominator)) <=> 0;
  }

  /**
   * Test closed address-plane segments, retaining endpoints and degeneracies.
   *
   * @param array{x: float, y: float} $a
   *   First segment start.
   * @param array{x: float, y: float} $b
   *   First segment end.
   * @param array{x: float, y: float} $c
   *   Second segment start.
   * @param array{x: float, y: float} $d
   *   Second segment end.
   *
   * @return bool
   *   Whether the closed segments intersect exactly.
   */
  public static function segmentsIntersect(array $a, array $b, array $c, array $d): bool {
    $abc = self::orientation($a, $b, $c);
    $abd = self::orientation($a, $b, $d);
    $cda = self::orientation($c, $d, $a);
    $cdb = self::orientation($c, $d, $b);
    foreach ([
      [$abc, $a, $b, $c],
      [$abd, $a, $b, $d],
      [$cda, $c, $d, $a],
      [$cdb, $c, $d, $b],
    ] as [$sign, $start, $end, $point]) {
      if ($sign === 0
        && min($start['x'], $end['x']) <= $point['x']
        && $point['x'] <= max($start['x'], $end['x'])
        && min($start['y'], $end['y']) <= $point['y']
        && $point['y'] <= max($start['y'], $end['y'])) {
        return TRUE;
      }
    }
    return $abc * $abd < 0 && $cda * $cdb < 0;
  }

  /**
   * Validate a single simple, unclosed address-plane ring.
   *
   * Geographic seam handling and relationships between rings are the
   * caller's responsibility. The caller shares one budget across the
   * complete operation.
   *
   * @param list<array{x: float, y: float}> $ring
   *   Ordered address-plane vertices in radians.
   * @param \Drupal\dungeoncrawler_content\Support\H3PredicateBudget $budget
   *   Shared operation-wide pair allowance.
   *
   * @throws \InvalidArgumentException
   *   The ring or budget is malformed, or the ring is not simple.
   * @throws \OutOfRangeException
   *   Complete topology validation would exceed the supplied budget.
   */
  public static function validateSimpleAddressRing(array $ring, H3PredicateBudget $budget): void {
    $count = count($ring);
    if (!array_is_list($ring) || $count < 3 || $count > 4096) {
      throw new \InvalidArgumentException('H3 address ring requires 3 to 4096 ordered vertices.');
    }
    foreach ($ring as $vertex) {
      if (!is_array($vertex)) {
        throw new \InvalidArgumentException('H3 address ring requires binary64 vertices.');
      }
      self::pointRationals($vertex);
    }
    for ($i = 0; $i < $count; $i++) {
      $next = ($i + 1) % $count;
      if ($ring[$i]['x'] === $ring[$next]['x'] && $ring[$i]['y'] === $ring[$next]['y']) {
        throw new \InvalidArgumentException('H3 address ring contains a zero-length edge.');
      }
    }
    $budget->reserve(intdiv($count * ($count - 1), 2));
    for ($i = 0; $i < $count; $i++) {
      for ($j = $i + 1; $j < $count; $j++) {
        $adjacent = $j === $i + 1 || ($i === 0 && $j === $count - 1);
        if ($adjacent) {
          if ($j === $i + 1) {
            [$a, $b, $c] = [$ring[$i], $ring[$j], $ring[($j + 1) % $count]];
          }
          else {
            [$a, $b, $c] = [$ring[$j], $ring[0], $ring[1]];
          }
          if (self::orientation($a, $b, $c) === 0
            && ($b['x'] < min($a['x'], $c['x']) || $b['x'] > max($a['x'], $c['x'])
              || $b['y'] < min($a['y'], $c['y']) || $b['y'] > max($a['y'], $c['y']))) {
            throw new \InvalidArgumentException('H3 address ring has overlapping adjacent edges.');
          }
        }
        elseif (self::segmentsIntersect($ring[$i], $ring[($i + 1) % $count], $ring[$j], $ring[($j + 1) % $count])) {
          throw new \InvalidArgumentException('H3 address ring has intersecting nonadjacent edges.');
        }
      }
    }
  }

  /**
   * Classify a metric edge against a canonical address-plane edge.
   *
   * Both source endpoints share the same exact positive pi projection.
   * Factoring that common scale leaves orientations affine in pi, preserving
   * symbolic zero instead of losing correlation between interval vertices.
   *
   * @param array{x: float, y: float} $metric_a
   *   Metric segment start, within the shared local domain.
   * @param array{x: float, y: float} $metric_b
   *   Metric segment end, within the shared local domain.
   * @param array{x: float, y: float} $address_c
   *   Address-plane segment start, in radians.
   * @param array{x: float, y: float} $address_d
   *   Address-plane segment end, in radians.
   * @param int $max_terms
   *   Certified arctangent precision, bounded by MX06's 160-term cap.
   *
   * @return 'disjoint'|'intersects'|'uncertain'
   *   Loading-only classification; uncertainty must retain the candidate.
   */
  public static function metricSegmentRelation(array $metric_a, array $metric_b, array $address_c, array $address_d, int $max_terms = 160): string {
    $a = self::pointRationals($metric_a, TRUE);
    $b = self::pointRationals($metric_b, TRUE);
    $c = self::pointRationals($address_c);
    $d = self::pointRationals($address_d);
    $pi = self::internalPiBounds($max_terms);
    $ab = $cd = [];
    $contacts = [[], [], [], []];
    foreach (['x', 'y'] as $axis) {
      $a[$axis]['denominator'] = gmp_mul($a[$axis]['denominator'], 180 * 111320);
      $b[$axis]['denominator'] = gmp_mul($b[$axis]['denominator'], 180 * 111320);
      $ab[$axis] = self::subtract($b[$axis], $a[$axis]);
      $cd[$axis] = self::subtract($d[$axis], $c[$axis]);
      [$metric_min, $metric_max] = $metric_a[$axis] <= $metric_b[$axis]
        ? [$a[$axis], $b[$axis]] : [$b[$axis], $a[$axis]];
      [$address_min, $address_max] = $address_c[$axis] <= $address_d[$axis]
        ? [$c[$axis], $d[$axis]] : [$d[$axis], $c[$axis]];
      foreach ([
        [$metric_max, self::scale($address_min, -1)],
        [self::scale($metric_min, -1), $address_max],
      ] as [$coefficient, $constant]) {
        if (self::linearPiSign($coefficient, $constant, $pi) === -1) {
          return 'disjoint';
        }
      }
      foreach ([$c, $d] as $index => $point) {
        $contacts[$index][] = [self::scale($metric_min, -1), $point[$axis]];
        $contacts[$index][] = [$metric_max, self::scale($point[$axis], -1)];
      }
      foreach ([$a, $b] as $index => $point) {
        $contacts[$index + 2][] = [$point[$axis], self::scale($address_min, -1)];
        $contacts[$index + 2][] = [self::scale($point[$axis], -1), $address_max];
      }
    }
    $metric_coefficient = self::scale(self::cross($ab, $a), -1);
    $address_constant = self::scale(self::cross($cd, $c), -1);
    $signs = [];
    foreach ([
      [$metric_coefficient, self::cross($ab, $c)],
      [$metric_coefficient, self::cross($ab, $d)],
      [self::cross($cd, $a), $address_constant],
      [self::cross($cd, $b), $address_constant],
    ] as [$coefficient, $constant]) {
      $signs[] = self::linearPiSign($coefficient, $constant, $pi);
    }
    foreach ([[0, 1], [2, 3]] as [$first, $second]) {
      if ($signs[$first] !== NULL && $signs[$second] !== NULL && $signs[$first] * $signs[$second] > 0) {
        return 'disjoint';
      }
    }
    if (!in_array(NULL, $signs, TRUE) && $signs[0] * $signs[1] < 0 && $signs[2] * $signs[3] < 0) {
      return 'intersects';
    }
    $uncertain = in_array(NULL, $signs, TRUE);
    foreach ($signs as $index => $sign) {
      if ($sign !== 0) {
        continue;
      }
      $contact = self::nonnegativePiConstraints($contacts[$index], $pi);
      if ($contact === TRUE) {
        return 'intersects';
      }
      $uncertain = $uncertain || $contact === NULL;
    }
    return $uncertain ? 'uncertain' : 'disjoint';
  }

  /**
   * Classify a metric point against one validated simple address-plane ring.
   *
   * The caller supplies ordered, unclosed vertices in the selected local
   * address plane. It must validate simple topology and reject unsupported
   * geographic seams before using this primitive. Ring and hole composition,
   * authorization and gameplay rules remain with their respective owners.
   *
   * @param array{x: float, y: float} $point
   *   Metric point in the shared local domain.
   * @param list<array{x: float, y: float}> $ring
   *   Ordered simple address-plane vertices in radians.
   * @param int $max_terms
   *   Maximum certified arctangent precision.
   *
   * @return 'inside'|'boundary'|'outside'|'uncertain'
   *   Exact point classification, or uncertainty retained for loading.
   */
  public static function metricPointInAddressRing(array $point, array $ring, int $max_terms = 160): string {
    $metric = self::pointRationals($point, TRUE);
    if (!array_is_list($ring) || count($ring) < 3 || count($ring) > 4096) {
      throw new \InvalidArgumentException('H3 address ring requires 3 to 4096 ordered vertices.');
    }
    $vertices = [];
    foreach ($ring as $vertex) {
      if (!is_array($vertex)) {
        throw new \InvalidArgumentException('H3 address ring requires binary64 vertices.');
      }
      $vertices[] = self::pointRationals($vertex);
    }
    $count = count($ring);
    for ($index = 0; $index < $count; $index++) {
      $next = ($index + 1) % $count;
      if ($ring[$index]['x'] === $ring[$next]['x'] && $ring[$index]['y'] === $ring[$next]['y']) {
        throw new \InvalidArgumentException('H3 address ring contains a zero-length edge.');
      }
    }
    $pi = self::internalPiBounds($max_terms);
    foreach (['x', 'y'] as $axis) {
      $metric[$axis]['denominator'] = gmp_mul($metric[$axis]['denominator'], 180 * 111320);
    }
    $inside = FALSE;
    $uncertain = FALSE;
    for ($index = 0; $index < $count; $index++) {
      $next = ($index + 1) % $count;
      $a = $vertices[$index];
      $b = $vertices[$next];
      $direction = [
        'x' => self::subtract($b['x'], $a['x']),
        'y' => self::subtract($b['y'], $a['y']),
      ];
      $orientation = self::linearPiSign(
        self::cross($direction, $metric),
        self::scale(self::cross($direction, $a), -1),
        $pi,
      );
      if ($orientation === 0) {
        $constraints = [];
        foreach (['x', 'y'] as $axis) {
          [$low, $high] = $ring[$index][$axis] <= $ring[$next][$axis]
            ? [$a[$axis], $b[$axis]] : [$b[$axis], $a[$axis]];
          $constraints[] = [$metric[$axis], self::scale($low, -1)];
          $constraints[] = [self::scale($metric[$axis], -1), $high];
        }
        $contact = self::nonnegativePiConstraints($constraints, $pi);
        if ($contact === TRUE) {
          return 'boundary';
        }
        $uncertain = $uncertain || $contact === NULL;
      }
      $a_y = self::linearPiSign(self::scale($metric['y'], -1), $a['y'], $pi);
      $b_y = self::linearPiSign(self::scale($metric['y'], -1), $b['y'], $pi);
      if ($a_y === NULL || $b_y === NULL) {
        $uncertain = TRUE;
        continue;
      }
      if (($a_y > 0) !== ($b_y > 0)) {
        if ($orientation === NULL) {
          $uncertain = TRUE;
        }
        elseif ($orientation !== 0 && ($orientation > 0) === ($b_y > $a_y)) {
          $inside = !$inside;
        }
      }
    }
    return $uncertain ? 'uncertain' : ($inside ? 'inside' : 'outside');
  }

  /**
   * Test a closed metric segment against one closed simple address ring.
   *
   * This loading predicate includes the ring interior. The caller must
   * reject unsupported geographic seams and account for work across the
   * entire operation. It does not compose holes or authorize gameplay.
   *
   * @param array{x: float, y: float} $a
   *   First metric endpoint in the shared local domain.
   * @param array{x: float, y: float} $b
   *   Second metric endpoint in the shared local domain.
   * @param list<array{x: float, y: float}> $ring
   *   Ordered, unclosed address-plane vertices in radians.
   * @param \Drupal\dungeoncrawler_content\Support\H3PredicateBudget $budget
   *   Shared operation-wide pair allowance. A partial computation is never
   *   accepted as complete.
   * @param int $max_terms
   *   Maximum certified arctangent precision.
   *
   * @return 'intersects'|'disjoint'|'uncertain'
   *   Uncertainty must retain the candidate for loading.
   */
  public static function metricSegmentInAddressRing(array $a, array $b, array $ring, H3PredicateBudget $budget, int $max_terms = 160): string {
    self::pointRationals($a, TRUE);
    self::pointRationals($b, TRUE);
    self::internalPiBounds($max_terms);
    $count = count($ring);
    if ($count < 3 || $count > 4096 || !array_is_list($ring)) {
      throw new \InvalidArgumentException('H3 address ring requires 3 to 4096 ordered vertices.');
    }
    $topology_pairs = intdiv($count * ($count - 1), 2);
    $budget->require($topology_pairs + 3 * $count);
    self::validateSimpleAddressRing($ring, $budget);
    $budget->reserve(3 * $count);
    $uncertain = FALSE;
    foreach ([$a, $b] as $point) {
      $classification = self::metricPointInAddressRing($point, $ring, $max_terms);
      if ($classification === 'inside' || $classification === 'boundary') {
        return 'intersects';
      }
      $uncertain = $uncertain || $classification === 'uncertain';
    }
    for ($i = 0; $i < $count; $i++) {
      $relation = self::metricSegmentRelation($a, $b, $ring[$i], $ring[($i + 1) % $count], $max_terms);
      if ($relation === 'intersects') {
        return 'intersects';
      }
      $uncertain = $uncertain || $relation === 'uncertain';
    }
    return $uncertain ? 'uncertain' : 'disjoint';
  }

  /**
   * Bracket pi using alternating arctangent series and Machin's identity.
   *
   * @return array{lower: array{numerator: \GMP, denominator: \GMP}, upper: array{numerator: \GMP, denominator: \GMP}}
   *   Certified rational endpoints.
   */
  public static function piBounds(int $fifth_terms = 80, int $two_thirty_ninth_terms = 24): array {
    self::binary64Rational(1.0);
    foreach ([$fifth_terms, $two_thirty_ninth_terms] as $terms) {
      if ($terms < 1 || $terms > 160) {
        throw new \InvalidArgumentException('H3 arctangent terms must be between 1 and 160.');
      }
    }
    $fifth = self::arctangentBounds(5, $fifth_terms);
    $other = self::arctangentBounds(239, $two_thirty_ninth_terms);
    return [
      'lower' => self::subtract(self::scale($fifth['lower'], 16), self::scale($other['upper'], 4)),
      'upper' => self::subtract(self::scale($fifth['upper'], 16), self::scale($other['lower'], 4)),
    ];
  }

  /**
   * Round a rational outward, then step once more strictly outward.
   *
   * A binary search over ordered positive binary64 encodings avoids an
   * approximate decimal conversion, including at subnormal/zero boundaries.
   */
  public static function outwardFloat(\GMP $numerator, \GMP $denominator, bool $upper): float {
    if (gmp_cmp($denominator, 0) <= 0) {
      throw new \InvalidArgumentException('H3 rational denominators must be positive.');
    }
    $negative = gmp_cmp($numerator, 0) < 0;
    $absolute = gmp_abs($numerator);
    $maximum_bits = 0x7fefffffffffffff;
    $maximum = self::binary64Rational(PHP_FLOAT_MAX);
    if (gmp_cmp(gmp_mul($absolute, $maximum['denominator']), gmp_mul($maximum['numerator'], $denominator)) > 0) {
      throw new \OutOfRangeException('H3 outward rounding exceeds finite binary64.');
    }
    $low = 0;
    $high = $maximum_bits;
    $floor = 0;
    $exact = FALSE;
    while ($low <= $high) {
      $middle = $low + intdiv($high - $low, 2);
      $candidate = self::binary64Rational(self::positiveFloatFromBits($middle));
      $comparison = gmp_cmp(
        gmp_mul($candidate['numerator'], $denominator),
        gmp_mul($absolute, $candidate['denominator']),
      );
      if ($comparison === 0) {
        $floor = $middle;
        $exact = TRUE;
        break;
      }
      if ($comparison < 0) {
        $floor = $middle;
        $low = $middle + 1;
      }
      else {
        $high = $middle - 1;
      }
    }
    $ceil_magnitude = $negative ? !$upper : $upper;
    $bits = $floor + ($ceil_magnitude && !$exact ? 1 : 0);
    if ($bits === 0) {
      $minimum = self::positiveFloatFromBits(1);
      return $upper ? $minimum : -$minimum;
    }
    $bits += $negative === $upper ? -1 : 1;
    if ($bits > $maximum_bits) {
      throw new \OutOfRangeException('H3 strict outward step exceeds finite binary64.');
    }
    if ($bits === 0) {
      return 0.0;
    }
    $value = self::positiveFloatFromBits($bits);
    return $negative ? -$value : $value;
  }

  /**
   * Project a complete metric box into a certified radian envelope.
   *
   * Source geometry bounds must already be supplied by its existing owner.
   *
   * @param array{min_x: float, max_x: float, min_y: float, max_y: float} $bounds
   *   Complete owner-supplied metric bounds.
   *
   * @return array{min_lat: float, max_lat: float, min_lon: float, max_lon: float}
   *   Strictly outward radian bounds.
   */
  public static function metricEnvelope(array $bounds): array {
    foreach (['min_x', 'max_x', 'min_y', 'max_y'] as $key) {
      if (!isset($bounds[$key]) || !is_float($bounds[$key])) {
        throw new \InvalidArgumentException('H3 metric envelopes require binary64 min/max x/y bounds.');
      }
      self::binary64Hex($bounds[$key]);
      if (abs($bounds[$key]) > H3SpatialHelper::LOCAL_FRAME_LIMIT_METERS) {
        throw new \OutOfRangeException('H3 source bounds exceed the shared local frame domain.');
      }
    }
    if ($bounds['min_x'] > $bounds['max_x'] || $bounds['min_y'] > $bounds['max_y']) {
      throw new \InvalidArgumentException('H3 metric envelope bounds are reversed.');
    }
    $pi = self::internalPiBounds(80, 24);
    $result = [];
    foreach (['min_lon' => 'min_x', 'max_lon' => 'max_x', 'min_lat' => 'min_y', 'max_lat' => 'max_y'] as $key => $axis) {
      $upper = str_starts_with($key, 'max_');
      $bound = $pi[($bounds[$axis] < 0.0) !== $upper ? 'upper' : 'lower'];
      $coordinate = self::binary64Rational($bounds[$axis]);
      $numerator = gmp_mul($coordinate['numerator'], $bound['numerator']);
      $denominator = gmp_mul(gmp_mul($coordinate['denominator'], $bound['denominator']), 180 * 111320);
      $result[$key] = self::outwardFloat($numerator, $denominator, $upper);
    }
    return $result;
  }

  /**
   * Decode an ordered nonnegative finite binary64 encoding.
   */
  private static function positiveFloatFromBits(int $bits): float {
    return unpack('Evalue', pack('J', $bits))['value'];
  }

  /**
   * Reuse one interval internally without exposing cached mutable GMP values.
   *
   * @return array{lower: array{numerator: \GMP, denominator: \GMP}, upper: array{numerator: \GMP, denominator: \GMP}}
   *   Internal certified endpoints.
   */
  private static function internalPiBounds(int $fifth_terms, ?int $other_terms = NULL): array {
    $other_terms ??= $fifth_terms;
    $key = $fifth_terms * 1000 + $other_terms;
    if (self::$cachedPiBounds === NULL || self::$cachedPiBounds['terms'] !== $key) {
      self::$cachedPiBounds = ['terms' => $key] + self::piBounds($fifth_terms, $other_terms);
    }
    return self::$cachedPiBounds;
  }

  /**
   * Validate a canonical vertex and preserve its exact dyadic coordinates.
   *
   * @param array{x: float, y: float} $point
   *   Input vertex.
   * @param bool $metric
   *   Whether the vertex must satisfy the shared metric frame domain.
   *
   * @return array<string, array{numerator: \GMP, denominator: \GMP}>
   *   Exact x/y coordinates.
   */
  private static function pointRationals(array $point, bool $metric = FALSE): array {
    $result = [];
    foreach (['x', 'y'] as $axis) {
      if (!isset($point[$axis]) || !is_float($point[$axis])) {
        throw new \InvalidArgumentException('H3 exact geometry requires binary64 x and y coordinates.');
      }
      $result[$axis] = self::binary64Rational($point[$axis]);
      if ($metric && abs($point[$axis]) > H3SpatialHelper::LOCAL_FRAME_LIMIT_METERS) {
        throw new \OutOfRangeException('H3 source vertex exceeds the shared local frame domain.');
      }
    }
    return $result;
  }

  /**
   * Compute the exact planar cross product of two rational vectors.
   *
   * @param array<string, array{numerator: \GMP, denominator: \GMP}> $a
   *   First vector.
   * @param array<string, array{numerator: \GMP, denominator: \GMP}> $b
   *   Second vector.
   *
   * @return array{numerator: \GMP, denominator: \GMP}
   *   Exact signed cross product.
   */
  private static function cross(array $a, array $b): array {
    return self::subtract(self::multiply($a['x'], $b['y']), self::multiply($a['y'], $b['x']));
  }

  /**
   * Determine a*pi+b's sign, or retain an unresolved certified interval.
   *
   * @param array{numerator: \GMP, denominator: \GMP} $coefficient
   *   Pi coefficient.
   * @param array{numerator: \GMP, denominator: \GMP} $constant
   *   Rational constant.
   * @param array<string, array{numerator: \GMP, denominator: \GMP}> $pi
   *   Certified pi endpoints.
   *
   * @return int|null
   *   Exact sign, or NULL when these bounds cannot decide it.
   */
  private static function linearPiSign(array $coefficient, array $constant, array $pi): ?int {
    $coefficient_sign = gmp_cmp($coefficient['numerator'], 0);
    if ($coefficient_sign === 0) {
      return gmp_cmp($constant['numerator'], 0) <=> 0;
    }
    $lower = self::subtract(
      self::multiply($coefficient, $pi[$coefficient_sign < 0 ? 'upper' : 'lower']),
      self::scale($constant, -1),
    );
    $upper = self::subtract(
      self::multiply($coefficient, $pi[$coefficient_sign < 0 ? 'lower' : 'upper']),
      self::scale($constant, -1),
    );
    if (gmp_cmp($lower['numerator'], 0) > 0) {
      return 1;
    }
    if (gmp_cmp($upper['numerator'], 0) < 0) {
      return -1;
    }
    return NULL;
  }

  /**
   * Check inclusive segment bounds without treating uncertainty as contact.
   *
   * @param array<array<array{numerator: \GMP, denominator: \GMP}>> $constraints
   *   Affine-in-pi expressions that must all be nonnegative.
   * @param array<string, array{numerator: \GMP, denominator: \GMP}> $pi
   *   Certified pi endpoints.
   *
   * @return bool|null
   *   Proven containment/disjointness, or unresolved containment.
   */
  private static function nonnegativePiConstraints(array $constraints, array $pi): ?bool {
    $uncertain = FALSE;
    foreach ($constraints as [$coefficient, $constant]) {
      $sign = self::linearPiSign($coefficient, $constant, $pi);
      if ($sign === -1) {
        return FALSE;
      }
      $uncertain = $uncertain || $sign === NULL;
    }
    return $uncertain ? NULL : TRUE;
  }

  /**
   * Multiply exact rationals without floating conversion.
   *
   * @param array{numerator: \GMP, denominator: \GMP} $a
   *   First factor.
   * @param array{numerator: \GMP, denominator: \GMP} $b
   *   Second factor.
   *
   * @return array{numerator: \GMP, denominator: \GMP}
   *   Exact product.
   */
  private static function multiply(array $a, array $b): array {
    return [
      'numerator' => gmp_mul($a['numerator'], $b['numerator']),
      'denominator' => gmp_mul($a['denominator'], $b['denominator']),
    ];
  }

  /**
   * Bracket atan(1 / reciprocal) with a partial sum and its next term.
   *
   * @return array{lower: array{numerator: \GMP, denominator: \GMP}, upper: array{numerator: \GMP, denominator: \GMP}}
   *   Certified rational endpoints.
   */
  private static function arctangentBounds(int $reciprocal, int $terms): array {
    $sum = ['numerator' => gmp_init(0), 'denominator' => gmp_init(1)];
    $power = gmp_init($reciprocal);
    $square = $reciprocal * $reciprocal;
    for ($index = 0; $index < $terms; $index++) {
      $sum = self::subtract($sum, [
        'numerator' => gmp_init($index % 2 === 0 ? -1 : 1),
        'denominator' => gmp_mul(2 * $index + 1, $power),
      ]);
      $power = gmp_mul($power, $square);
    }
    $next = self::subtract($sum, [
      'numerator' => gmp_init($terms % 2 === 0 ? -1 : 1),
      'denominator' => gmp_mul(2 * $terms + 1, $power),
    ]);
    return $terms % 2 === 0
      ? ['lower' => $sum, 'upper' => $next]
      : ['lower' => $next, 'upper' => $sum];
  }

  /**
   * Multiply a rational by an integer factor.
   *
   * @param array{numerator: \GMP, denominator: \GMP} $value
   *   Input rational.
   * @param int $factor
   *   Integer multiplier.
   *
   * @return array{numerator: \GMP, denominator: \GMP}
   *   Scaled rational.
   */
  private static function scale(array $value, int $factor): array {
    return ['numerator' => gmp_mul($value['numerator'], $factor), 'denominator' => $value['denominator']];
  }

  /**
   * Subtract and reduce exact rational operands.
   *
   * @param array{numerator: \GMP, denominator: \GMP} $a
   *   Minuend.
   * @param array{numerator: \GMP, denominator: \GMP} $b
   *   Subtrahend.
   *
   * @return array{numerator: \GMP, denominator: \GMP}
   *   Reduced difference.
   */
  private static function subtract(array $a, array $b): array {
    $numerator = gmp_sub(
      gmp_mul($a['numerator'], $b['denominator']),
      gmp_mul($b['numerator'], $a['denominator']),
    );
    $denominator = gmp_mul($a['denominator'], $b['denominator']);
    $gcd = gmp_gcd($numerator, $denominator);
    return [
      'numerator' => gmp_div_q($numerator, $gcd),
      'denominator' => gmp_div_q($denominator, $gcd),
    ];
  }

}
