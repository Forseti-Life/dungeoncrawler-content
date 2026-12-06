# Isolated H3 and independent envelope qualification

Observed: 2026-12-03. P3.1 design evidence, not deployment approval.

The [matrix contract](H3_PLACEMENT_MATRIX_CONTRACT.md) selects certified
all-geometry envelopes for complete discovery. Experimental native filling
is **not** the correctness boundary, despite passing the bounded tests here.
No live library, dependency manifest, deployment configuration or database
was changed. Only original generated geometry fixtures were exercised.

## N01 - Provenance and isolated build

- Official release: [uber/h3 v4.6.0](https://github.com/uber/h3/releases/tag/v4.6.0),
  published 2026-11-18T22:26:49Z; Apache-2.0 licensed upstream dependency.
- Tag resolves to commit `33ec62807261311a26eb59f8a1c95163c988efff`.
- Tag archive SHA-256:
  `071be536307b9d6c84e3c024ed9aa4b35f8af5a1eff7f1238c04831fa4a77e68`.
- Ubuntu cc 13.3.0; CMake 3.28.3; Release, shared build, two compiler jobs.
- Observed isolated library SHA-256:
  `27169b3e454a60021b07db192955b49924d49801b6e75e319ba34aa2501583d4`.
  This is this compiler/build's artifact hash, not a cross-platform binary
  reproducibility claim. Deployment must record its own build provenance.
- Live `/lib/x86_64-linux-gnu/libh3.so.1` SHA-256 before and after:
  `8ec387882926914152862a4d264dd605be71d49d8694234de13ae638a119b6c7`.

Reproduce in an explicitly chosen private scratch directory, **not** the
module, system library paths or a deployment tree:

```bash
mkdir source
curl --fail --silent --show-error --location \
  https://codeload.github.com/uber/h3/tar.gz/refs/tags/v4.6.0 \
  --output h3-v4.6.0.tar.gz
printf '%s  %s\n' \
  071be536307b9d6c84e3c024ed9aa4b35f8af5a1eff7f1238c04831fa4a77e68 \
  h3-v4.6.0.tar.gz | sha256sum --check
tar -xzf h3-v4.6.0.tar.gz --strip-components=1 -C source
cmake -S source -B build -DCMAKE_BUILD_TYPE=Release \
  -DBUILD_SHARED_LIBS=ON -DBUILD_TESTING=OFF \
  -DBUILD_BENCHMARKS=OFF -DBUILD_FUZZERS=OFF -DBUILD_FILTERS=OFF \
  -DBUILD_GENERATORS=OFF -DENABLE_DOCS=OFF
cmake --build build --target h3 --parallel 2
nm -D build/lib/libh3.so |
  grep -E ' (cellToBoundary|gridDisk|polygonToCellsExperimental|maxPolygonToCellsSizeExperimental)$'
```

Do not run `cmake --install`, change loader paths/symlinks or replace the
live library. Upstream tests/benchmarks/fuzzers were not run; this is a
functional, isolated qualification, not a full upstream regression.
CMake noted missing optional clang-format/clang-tidy; neither is required
for this native library build.

## N02 - ABI and errors

The pinned header `src/h3lib/include/h3api.h.in` declares:

```c
typedef uint64_t H3Index;
typedef uint32_t H3Error;
typedef struct { double lat; double lng; } LatLng;
typedef struct { int numVerts; LatLng verts[10]; } CellBoundary;
typedef struct { int numVerts; LatLng *verts; } GeoLoop;
typedef struct {
  GeoLoop geoloop; int numHoles; GeoLoop *holes;
} GeoPolygon;

H3Error polygonToCellsExperimental(
  const GeoPolygon *, int, uint32_t, int64_t, H3Index *);
H3Error maxPolygonToCellsSizeExperimental(
  const GeoPolygon *, int, uint32_t, int64_t *);
```

On this x86-64 build, compiled C and Python ctypes agreed on byte sizes:
LatLng 16, CellBoundary 168, GeoLoop 16, GeoPolygon 32.
C `offsetof(GeoLoop, verts)=8`, `offsetof(GeoPolygon, holes)=24`.
The original C check included the generated `h3api.h`, not duplicated ABI
declarations. Future PHP FFI must validate the actually selected ABI.

All arrays were zero-initialized, successful output zero slots removed and
nonzero outputs checked for duplicates. Native errors observed:

- Invalid resolutions -1/16: `E_RES_DOMAIN=4`.
- Invalid containment flags 4: `E_OPTION_INVALID=15`.
- Insufficient one-slot output: `E_MEMORY_BOUNDS=14`.
  **Native output was partially written before the error.** Discard all
  output on failure; never serialize a truncated buffer or mark readiness.
- Empty polygon: native success with no cells; application owners must still
  distinguish a valid unplaced/nonspatial state from invalid required support.
- A roughly 1.27 km wide local rectangle at r15 required an estimated
  5,411,854 output slots. Only sizing was called, never that allocation/fill.
  The selected extent representation needs no such descendant allocation.

Experimental flag 3 passed the bounded sample, with a maximum allocated
output of 17 slots. This is not a useful upper bound for real geometry.
The initial runtime design does not add either experimental FFI function.
The existing single helper instead gains validated resolution/parent/
boundary/bounded-disk operations under MX-E02.

### PHP arithmetic foundation check, 2026-12-04

`H3ExactArithmetic` now implements canonical big-endian binary64 encoding,
exact reduced dyadic conversion and exact orientation for supplied
address-plane vertices. Focused cases include the smallest subnormal,
maximum finite double, near-collinearity, exact contact and determinants
that would underflow or overflow ordinary floating multiplication.
Negative zero, nonfinite vertices and malformed coordinates are rejected.
It also supplies certified rational Machin pi intervals, strict directed
binary64 rounding and metric-box-to-radian envelopes. Source boxes must be
complete bounds supplied by the existing geometry owner; this does not
derive a footprint, decide an effect hit or activate scope queries.

The shared PHP 8.3.36 process has no GMP extension enabled. For qualification
only, Ubuntu/PPA package
`php8.3-gmp_8.3.37-2+ubuntu24.04.1+deb.sury.org+1_amd64.deb` was downloaded
and extracted beneath the session artifact directory, without installation.
Its `20230831/gmp.so` was loaded into a separate PHP command with
`php -d extension=/absolute/private/path/gmp.so`; GMP reported 6.3.0.
No shared PHP configuration, system extension or service was changed.

- Package SHA-256:
  `aef26a930c032056ed08cf5f4e2d4e3cce5025d0fdd874e60218d4c07d256861`.
- Extension SHA-256:
  `b75b4a9441773cf126fc64ef12f6e52ecd22d0233ab3fee11c9a04934ad3e14c`.
- `tests/src/Unit/Geometry/H3ExactArithmeticTest.php` passes numeric cases
  when GMP is explicitly loaded; ordinary PHP verifies explicit
  missing-extension rejection instead of float fallback.

Focused interval/envelope qualification compares exact output bits against
the independent Python `Fraction`/`math.nextafter` oracle. Cases cover positive,
negative, crossing-zero and degenerate boxes, the +/-10,000 m domain endpoints,
exact/inexact rounding, subnormal/zero crossings and finite-endpoint overflow.
Odd/even Machin partial sums bracket a separate Chudnovsky decimal reference;
the default rational interval has positive width below `1e-110`. Invalid
term counts, denominators, source bounds and noncanonical values fail explicitly.

The combined arithmetic/native-neighborhood run passed 28 tests and 456
assertions with one expected missing-GMP skip. Ordinary PHP passed the
dependency/input checks (10 tests, 19 assertions, six expected numeric skips).
Existing PHPUnit metadata deprecations remain. No shared configuration changed.
This is bounded functional evidence for these primitives, not deployment
acceptance of the patch-version-mismatched package or completion of V19.
Certified predicate refinement, work budgets and integration remain required.

The same core now tests closed address-plane segment intersection, including
endpoint contact, collinear overlap/extensions and point-degenerate segments.
Segment reversal/swap, nearly collinear separation and extreme subnormal/
maximum-finite crossings are covered. All four endpoints are validated even
when earlier valid endpoints touch. The combined arithmetic/native run now
passes 31 tests and 543 assertions (one expected missing-GMP skip); ordinary
PHP passes 13 tests and 19 assertions (nine numeric skips). The existing
Drupal/DrupalPractice coding standards pass for both numeric files. This is
not yet a predicate for pi-projected metric vertices or a gameplay hit test.

`metricSegmentRelation` additionally classifies a complete owner metric
segment against a native address-plane segment. With `u = metric/(180*111320)`,
projected points are `pi*u`. Factoring the positive common pi from
`orient(pi*a, pi*b, c)` leaves
`cross(b-a,c) - pi*cross(b-a,a)`; the reverse orientation is
`pi*cross(d-c,a) - cross(d-c,c)`. These expressions and closed coordinate
bounds are affine in pi with exact rational coefficients. Certified pi
endpoints therefore suffice to prove each sign without independently
rounding projected vertices or losing symbolic collinearity.

The method returns `disjoint`, `intersects`, or explicitly `uncertain`.
It uses at most 160 terms in each arctangent series; a caller can request a
smaller certified precision but cannot exceed the cap. A one-term case
remains uncertain and is proved disjoint at the default precision. Symbolic
zero, closed origin contact, collinear overlap, point-degenerate edges,
reversed endpoints, underflow-scale metric support, invalid inputs and
actual r11 native boundary crossings are covered. The new combined run
passes 35 tests and 596 assertions (one expected missing-GMP skip).
An isolated comparison of 512 original seeded edge pairs against the
independent exact `Fraction` oracle matched all 106 intersecting and 406
disjoint outcomes; all oracle signs were stable across its certified pi
interval (seed `20261204`). Drupal/DrupalPractice also passes.

This qualifies bounded straight-edge primitives, not arbitrary owner curves,
whole-polygon/hole filtering, aggregate per-query edge accounting or live
scope acceptance. `intersects` is geometric loading evidence only, never
authorization or a gameplay effect hit. No query path or shared PHP
configuration was activated by this work.

The arithmetic core reuses one private certified pi interval at a time,
keyed by both term counts. Publicly returned GMP values are independent of
that cache; changing precision, mutating public results, and invalid budgets
are tested. On the shared host, 500 identical 160-term intersecting edge
comparisons took 2,084 ms before reuse and 114 ms after reuse. This single
microbenchmark excludes geometry normalization, native boundaries, SQL,
other objects and browser work; it neither proves query latency nor removes
the need to enforce the predicate-pair cap. The current combined run passes
36 tests and 603 assertions with one expected missing-GMP skip; ordinary PHP
passes 18 tests and 20 assertions with 14 expected numeric skips.

The same core now classifies a metric point against an ordered, validated
simple address-plane ring using exact rational/interval ray crossings.
It distinguishes inside, boundary, outside and uncertain; boundary is
closed and uncertainty is retained for loading. Validation rejects malformed,
noncanonical or oversized rings, zero-length edges, invalid precision and
out-of-domain metric points. The existing geometry owner must validate simple
topology and unsupported geographic seams; the primitive does not infer holes,
authorize a result or decide gameplay hits. Tests cover reversed and concave
rings, symbolic boundary contact, actual native r11 boundaries and precision
exhaustion. A 512-case seeded comparison against the independent Fraction
ring oracle matched 68 inside and 444 outside cases. Arithmetic/native tests
passed 40 tests and 630 assertions, with one expected missing-GMP skip;
ordinary PHP passed 22 tests and 21 assertions with 18 expected numeric skips.
Whole polygon/hole composition, predicate budgets and runtime integration remain
open.

The core also provides a separate exact simple-ring topology validator. It
rejects nonadjacent intersections or contact, adjacent backtracking, malformed
vertices and zero-length edges. A caller supplies one shared operation
budget within the 262,144 pair ceiling; an insufficient allowance fails
rather than accepting partial validation. The caller must use that same
budget for every participating predicate and separately validate seams and
relationships among outer rings and holes. This validator is not yet wired
to the point predicate or a live query. A seeded independent Fraction comparison of 512 original
rings matched all 127 simple and 385 nonsimple cases. The latest focused
arithmetic/native run passed 42 tests and 644 assertions, with one expected
missing-GMP skip.

A bounded segment-versus-simple-ring composition now validates the ring,
tests both segment endpoints and tests all ring edges, retaining closed
contact and uncertainty. It reserves a caller-supplied pair budget for
topology and all three traversals before accepting a result. The shared
budget accounts for repeated calls; low-level predicates and future query
callers must also participate before aggregate accounting is complete. It
does not handle holes, multipart composition, geographic seams or authorization,
and is not wired into a live query. A seeded independent Fraction comparison
using the midpoint of a certified pi bracket matched 512 segment/concave-ring
cases: 248 intersecting and 264 disjoint. This finite comparison is evidence,
not proof for points arbitrarily close to a boundary. On this host 100
identical crossing-segment checks against one six-vertex native r11 ring
took 187.5 ms, including repeated topology validation, with a 2 MiB process
peak. This is not end-to-end query evidence or a safe throughput estimate;
real per-query budgets and reuse must still be measured. The latest focused
arithmetic/native/scope-budget run passed 49 tests and 689 assertions, with
one expected missing-GMP skip; ordinary PHP passed 31 tests and 39 assertions
with 23 expected numeric skips.

`H3ScopeBudget` now accumulates geometry rows, resolved bindings, canonical
geometry input bytes and encoded output bytes for one chunk query, and owns
one shared predicate-pair allowance. Failed or negative multi-category
reservations do not consume other categories. `NativeH3ScopeService` now
uses limit-plus-one row retrieval and accounts for indexed room-cell rows,
and metadata bytes. The controller accounts for the complete native client
payload with the same request budget and JsonResponse's encoding options.
Completeness, bounded database scan work, polygon candidate discovery,
exact-predicate integration and measured runtime acceptance remain open.

## N03 - Why empirical overlap bounds are not our proof

Pinned source:
[polyfill.c at the exact commit](https://github.com/uber/h3/blob/33ec62807261311a26eb59f8a1c95163c988efff/src/h3lib/lib/polyfill.c).
Lines 32-40 describe `CELL_SCALE_FACTOR=1.1` and
`CHILD_SCALE_FACTOR=1.4` as empirically determined by finding the smallest
factors that passed exhaustive tests. Lines 43-49 describe edge bounds
sampled at base-cell centers. `cellToBBox` and hierarchical iterator pruning
use those bounds before testing target-resolution intersections.

This is not evidence that the library is defective. It is evidence that
our finite tests cannot turn these constants into the required analytic
numerical-enclosure proof. We do not invent a larger epsilon/ring count.
G04/G05 were explicitly reopened during P3.1 and respecified:
certified support envelopes for **all** geometry; H3 defines scope, not
the sole exhaustive membership list. There is one derived indexing core.

## N04 - Original functional qualification

Durable stdlib-only test:
[`tests/scripts/h3_scope_geometry_qualification.py`](../tests/scripts/h3_scope_geometry_qualification.py).
Supply the isolated library's absolute path:

```bash
python3 tests/scripts/h3_scope_geometry_qualification.py \
  /absolute/private/scratch/build/lib/libh3.so > /private/scratch/result.json
```

This opt-in script is not auto-discovered by an ordinary test run. Run
from this module; do not use Python `-O` because assertions enforce
the obligations. It bootstraps neither Drupal nor any application store.
No package installation, network access, third-party content or production
write is needed to execute the test against the built library. SQLite is
strictly in-memory, not an application/database connection.

The independent intersection oracle uses exact `fractions.Fraction`
orientations, closed segment contact, ray containment and hole exclusion.
H3 provides cell boundaries and bounded disk enumeration, not oracle
intersection results. Eight original supports per context exercise tiny
non-center areas, vertices, full edges, zero-length segments, long thin
rectangles, rotations, holes and multipart geometry.

Contexts: r0-r15 at the origin's owning cells, twelve r1 pentagons and one
discovered face-crossing cell. The oracle normalizes each cell around its
own longitude center and chooses the nearby longitude branch, rather than
mistaking an antimeridian-wrapped cell for a polygon spanning longitude 0.
An initial unnormalized oracle produced four false reported misses; after
diagnosing the wrapped boundaries, normalization removed them. They were
oracle defects, **not** demonstrated H3 coverage failures.
These exploratory global examples do not qualify geographic/world frames.

Observed deterministic result:

```text
contexts:                         29
geometry fixtures:               232
local +/-10 km/zero cases:         35
oracle cell/support pairs:       9223
misses from native flag-3 sample:   0
misses from envelope candidates:    0
center-fill counterexamples:       29
signed projection interval cases:   7
observed boundary vertex counts:    5, 6, 7, 8, 10
in-memory SQL envelope queries:   9223
bit-exact SQLite round trips:      267
```

The 35 local cases cover r9-r15 at zero and all four +/-10 km corners,
including positive-area outward expansion for zero-size support.
Envelope candidate construction does not call native fill and is checked
separately. An empty/absent experimental candidate set cannot invalidate it.
Pi bounds use exact rational Machin alternating-series bounds.
The four inclusive comparisons also run against a fresh in-memory SQLite
table, and all stored envelope bounds round-trip bit-exactly, including
strict expansion near zero. This does not qualify the deployed database.
MX03 supplies the general enclosure/candidate argument; fixtures alone do
not prove all continuous inputs, PHP/GMP parity or native correctness.

Persisted script SHA-256:
`1273843966a275fccb09442d1b291f25bc576546c1050bed050cac1319f18a9a`.
Result JSON SHA-256:
`ea39fb1dbd1d97e1a0cae7c025b3d598927ad7e61038c53f6195911691293046`.
The persisted test includes the original prototype plus in-memory SQL checks.
Future edits must update evidence/hashes and rerun these focused cases.

## N05 - Remaining implementation/release obligations

The design gates are resolved by removing experimental fill from the
completeness dependency, not pretending its empirical bounds are proved.
P8.1 must plan the exact native/GMP dependency mechanism and ABI rollout;
no existing native deployment mechanism was identified in the bounded
module config/script search. Do not infer the host's current H3 release
solely from its SONAME or new build's version.

PHP implementation, certified curved-owner enclosures, persisted-double
round trips, database predicates/isolation, complete owner publication,
readiness/role validation and workload budgets remain MX-E01-MX-E06,
P3.2/P4/P5/P8 acceptance work. Missing dependencies/unsupported geometry
hard-fail. Finite qualification does not authorize deployment, data repair,
unbounded city-scale loads or a second H3 bridge.
