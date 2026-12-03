"""Original offline H3/envelope qualification; supply an isolated library path.

Run without -O: assertions enforce the qualification obligations. This does not
bootstrap Drupal, access its database, or establish global H3 correctness.
"""

import ctypes as C
from fractions import Fraction as F
import hashlib
import json
import math
from pathlib import Path
import sqlite3
import sys


class LatLng(C.Structure):
    _fields_ = [("lat", C.c_double), ("lng", C.c_double)]


class Boundary(C.Structure):
    _fields_ = [("numVerts", C.c_int), ("verts", LatLng * 10)]


class Loop(C.Structure):
    _fields_ = [("numVerts", C.c_int), ("verts", C.POINTER(LatLng))]


class Polygon(C.Structure):
    _fields_ = [("geoloop", Loop), ("numHoles", C.c_int),
                ("holes", C.POINTER(Loop))]


library = Path(sys.argv[1]).resolve(strict=True)
h3 = C.CDLL(str(library))
u64 = C.c_uint64
i64 = C.c_int64
pointer = C.POINTER
signatures = {
    "latLngToCell": [pointer(LatLng), C.c_int, pointer(u64)],
    "cellToLatLng": [u64, pointer(LatLng)],
    "cellToBoundary": [u64, pointer(Boundary)],
    "maxGridDiskSize": [C.c_int, pointer(i64)],
    "gridDisk": [u64, C.c_int, pointer(u64)],
    "maxPolygonToCellsSizeExperimental":
        [pointer(Polygon), C.c_int, C.c_uint32, pointer(i64)],
    "polygonToCellsExperimental":
        [pointer(Polygon), C.c_int, C.c_uint32, i64, pointer(u64)],
    "getPentagons": [C.c_int, pointer(u64)],
}
for name, arguments in signatures.items():
    function = getattr(h3, name)
    function.argtypes = arguments
    function.restype = C.c_uint32


def checked(name, *arguments):
    error = getattr(h3, name)(*arguments)
    if error:
        raise RuntimeError(f"{name}: H3 error {error}")


def index(lat, lng, resolution):
    result = u64()
    checked("latLngToCell", C.byref(LatLng(lat, lng)), resolution,
            C.byref(result))
    return result.value


def center(cell):
    result = LatLng()
    checked("cellToLatLng", cell, C.byref(result))
    return (F(result.lat), F(result.lng))


boundary_cache = {}


def boundary(cell):
    if cell not in boundary_cache:
        result = Boundary()
        checked("cellToBoundary", cell, C.byref(result))
        assert 5 <= result.numVerts <= 10
        boundary_cache[cell] = [
            (F(point.lat), F(point.lng))
            for point in result.verts[:result.numVerts]
        ]
    return boundary_cache[cell]


def oracle_boundary(cell, reference):
    longitude = center(cell)[1]
    pi, tau = F(math.pi), 2 * F(math.pi)
    shift = round((reference - longitude) / tau) * tau
    result = []
    for lat, lng in boundary(cell):
        while lng - longitude > pi:
            lng -= tau
        while lng - longitude < -pi:
            lng += tau
        result.append((lat, lng + shift))
    return result


def disk(cell, radius):
    size = i64()
    checked("maxGridDiskSize", radius, C.byref(size))
    assert 0 < size.value <= 4096
    output = (u64 * size.value)()
    checked("gridDisk", cell, radius, output)
    return {value for value in output if value}


def bbox(vertices):
    return (min(p[0] for p in vertices), max(p[0] for p in vertices),
            min(p[1] for p in vertices), max(p[1] for p in vertices))


def boxes_intersect(a, b):
    return a[0] <= b[1] and b[0] <= a[1] and a[2] <= b[3] and b[2] <= a[3]


def orientation(a, b, p):
    return ((b[0] - a[0]) * (p[1] - a[1])
            - (b[1] - a[1]) * (p[0] - a[0]))


def edges(vertices):
    return zip(vertices, vertices[1:] + vertices[:1])


def on_segment(a, b, p):
    return orientation(a, b, p) == 0 and (
        min(a[0], b[0]) <= p[0] <= max(a[0], b[0])
        and min(a[1], b[1]) <= p[1] <= max(a[1], b[1])
    )


def segments_intersect(a, b, c, d):
    signs = [orientation(a, b, c), orientation(a, b, d),
             orientation(c, d, a), orientation(c, d, b)]
    if any(value == 0 and on_segment(x, y, p) for value, x, y, p in [
        (signs[0], a, b, c), (signs[1], a, b, d),
        (signs[2], c, d, a), (signs[3], c, d, b),
    ]):
        return True
    return ((signs[0] > 0) != (signs[1] > 0)
            and (signs[2] > 0) != (signs[3] > 0)
            and all(value != 0 for value in signs))


def in_loop(point, vertices):
    if any(on_segment(a, b, point) for a, b in edges(vertices)):
        return 0
    inside = False
    for a, b in edges(vertices):
        if (a[1] > point[1]) != (b[1] > point[1]):
            crossing = a[0] + (
                (point[1] - a[1]) * (b[0] - a[0]) / (b[1] - a[1])
            )
            if point[0] < crossing:
                inside = not inside
    return 1 if inside else -1


def in_polygon(point, polygon):
    outer, holes = polygon
    return in_loop(point, outer) >= 0 and not any(
        in_loop(point, hole) > 0 for hole in holes
    )


def intersects(cell_vertices, polygon):
    outer, holes = polygon
    if not boxes_intersect(bbox(cell_vertices), bbox(outer)):
        return False
    if any(segments_intersect(a, b, c, d)
           for ring in [outer] + holes for a, b in edges(ring)
           for c, d in edges(cell_vertices)):
        return True
    return (any(in_loop(p, cell_vertices) >= 0 for p in outer)
            or any(in_polygon(p, polygon) for p in cell_vertices))


def rectangle(low_lat, high_lat, low_lng, high_lng):
    return [(low_lat, low_lng), (low_lat, high_lng),
            (high_lat, high_lng), (high_lat, low_lng)]


def strict_outward(value, direction):
    result = float(value)
    if (direction < 0 and F(result) > value
            or direction > 0 and F(result) < value):
        result = math.nextafter(result, direction)
    result = math.nextafter(result, direction)
    assert F(result) < value if direction < 0 else F(result) > value
    return F(result)


def enclosure(polygons):
    bounds = bbox([p for outer, _ in polygons for p in outer])
    return rectangle(*(strict_outward(value, direction)
                       for value, direction in zip(
                           bounds, [-math.inf, math.inf, -math.inf, math.inf])))


storage = sqlite3.connect(":memory:")
storage.execute("CREATE TABLE geometry (min_lat REAL, max_lat REAL, "
                "min_lng REAL, max_lng REAL)")
storage_queries = 0
storage_round_trips = 0


def query_envelope_candidates(polygons, patch, reference):
    global storage_queries, storage_round_trips
    bounds = tuple(float(value) for value in bbox(enclosure(polygons)))
    storage.execute("DELETE FROM geometry")
    storage.execute("INSERT INTO geometry VALUES (?, ?, ?, ?)", bounds)
    restored = storage.execute("SELECT * FROM geometry").fetchone()
    assert tuple(value.hex() for value in restored) == tuple(
        value.hex() for value in bounds)
    storage_round_trips += 1
    result = set()
    for candidate in patch:
        scope = bbox(enclosure([(oracle_boundary(candidate, reference), [])]))
        low_lat, high_lat, low_lng, high_lng = map(float, scope)
        row = storage.execute(
            "SELECT 1 FROM geometry WHERE min_lat <= ? AND max_lat >= ? "
            "AND min_lng <= ? AND max_lng >= ?",
            (high_lat, low_lat, high_lng, low_lng)).fetchone()
        storage_queries += 1
        if row is not None:
            result.add(candidate)
    return result


def make_polygon(outer, holes):
    buffers = [(LatLng * len(ring))(
        *(LatLng(float(p[0]), float(p[1])) for p in ring))
        for ring in [outer] + holes]
    hole_loops = (Loop * len(holes))(
        *(Loop(len(ring), buffer)
          for ring, buffer in zip(holes, buffers[1:])))
    return Polygon(Loop(len(outer), buffers[0]), len(holes), hole_loops), (
        buffers, hole_loops)


allocations = []


def fill(outer, holes, resolution, flags):
    polygon, keepalive = make_polygon(outer, holes)
    size = i64()
    checked("maxPolygonToCellsSizeExperimental", C.byref(polygon), resolution,
            flags, C.byref(size))
    if not 0 <= size.value <= 65536:
        raise RuntimeError(f"qualification allocation budget: {size.value}")
    output = (u64 * size.value)()
    checked("polygonToCellsExperimental", C.byref(polygon), resolution, flags,
            size.value, output)
    values = [value for value in output if value]
    assert len(values) == len(set(values))
    allocations.append(size.value)
    return set(values)


def fixtures(cell):
    point = center(cell)
    vertices = boundary(cell)
    height = (max(p[0] for p in vertices) - min(p[0] for p in vertices)) / 2
    width = (max(p[1] for p in vertices) - min(p[1] for p in vertices)) / 2

    def box(dlat, dlng, scale):
        lat, lng = point[0] + dlat * height, point[1] + dlng * width
        return rectangle(lat - scale * height, lat + scale * height,
                         lng - scale * width, lng + scale * width)

    tiny = box(F(1, 3), F(1, 3), F(1, 100000))
    edge = [vertices[0], vertices[1]]
    rotated = [
        (point[0] + height * a, point[1] + width * b)
        for a, b in [(F(-3, 5), F(-1, 5)), (F(1, 5), F(-3, 5)),
                     (F(3, 5), F(1, 5)), (F(-1, 5), F(3, 5))]
    ]
    return {
        "tiny": [(tiny, [])],
        "vertex": [([vertices[0]], [])],
        "edge": [(edge, [])],
        "zero_length": [([vertices[0], vertices[0]], [])],
        "thin": [(rectangle(point[0] - height, point[0] + height,
                            point[1] - width / 100000,
                            point[1] + width / 100000), [])],
        "rotated": [(rotated, [])],
        "hole": [(box(F(0), F(0), F(6, 5)),
                  [box(F(0), F(0), F(4, 5))])],
        "multipart": [(tiny, []), (box(F(-1, 3), F(-1, 3),
                                    F(1, 100000)), [])],
    }


cases = []
contexts = [(f"origin-r{r}", index(0, 0, r), r) for r in range(16)]
pentagons = (u64 * 12)()
checked("getPentagons", 1, pentagons)
contexts.extend((f"pentagon-{n}", cell, 1)
                for n, cell in enumerate(pentagons))
face_cells = sorted(cell for _, cell, _ in contexts
                    for cell in disk(cell, 2) if len(boundary(cell)) > 6)
assert face_cells, "no face-crossing fixture discovered"
face_cell = face_cells[0]
face_resolution = (face_cell >> 52) & 15
contexts.append(("face-crossing", face_cell, face_resolution))
misses = []
envelope_misses = []
center_fill_counterexamples = 0
oracle_pairs = 0
for label, cell, resolution in contexts:
    patch = disk(cell, 3)
    for name, polygons in fixtures(cell).items():
        bounds = bbox([p for outer, _ in polygons for p in outer])
        reference = (bounds[2] + bounds[3]) / 2
        expected = {candidate for candidate in patch
                    if any(intersects(oracle_boundary(candidate, reference), polygon)
                           for polygon in polygons)}
        actual = fill(enclosure(polygons), [], resolution, 3)
        envelope_candidates = query_envelope_candidates(polygons, patch, reference)
        if not expected <= envelope_candidates:
            envelope_misses.append((label, name))
        missing = expected - actual
        if missing:
            misses.append({"context": label, "fixture": name,
                           "cells": sorted(f"{value:x}" for value in missing),
                           "support_bbox": [float(x) for x in bbox(
                               [p for outer, _ in polygons for p in outer])],
                           "missing_bboxes": {
                               f"{value:x}": [float(x) for x in bbox(boundary(value))]
                               for value in missing}})
        if name == "tiny":
            raw = fill(polygons[0][0], [], resolution, 0)
            center_fill_counterexamples += bool(expected - raw)
        oracle_pairs += len(patch)
        cases.append({
            "context": label, "fixture": name, "oracle": len(expected),
            "candidates": len(actual), "missing": len(missing),
        })


def atan_bounds(inverse, terms):
    value = sum((F(1 if n % 2 == 0 else -1,
                   (2 * n + 1) * inverse ** (2 * n + 1))
                 for n in range(terms)), F(0))
    next_term = F(1 if terms % 2 == 0 else -1,
                  (2 * terms + 1) * inverse ** (2 * terms + 1))
    return min(value, value + next_term), max(value, value + next_term)


a_low, a_high = atan_bounds(5, 80)
b_low, b_high = atan_bounds(239, 24)
pi_low, pi_high = 16 * a_low - 4 * b_high, 16 * a_high - 4 * b_low
assert pi_high - pi_low < F(1, 10**110)
denominator = 180 * 111320
projection_cases = 0
for metric in [F(0), F(1, 1000000), F(-1, 1000000), F(1524, 1000),
               F(-1524, 1000), F(10000), F(-10000)]:
    first, second = metric * pi_low / denominator, metric * pi_high / denominator
    low, high = min(first, second), max(first, second)
    assert strict_outward(low, -math.inf) < low <= high
    assert strict_outward(high, math.inf) > high >= low
    projection_cases += 1

local_cases = 0
for resolution in range(9, 16):
    for x, y in [(0, 0), (-10000, -10000), (-10000, 10000),
                 (10000, -10000), (10000, 10000)]:
        lat_bounds = sorted([F(y) * pi_low / denominator,
                             F(y) * pi_high / denominator])
        lng_bounds = sorted([F(x) * pi_low / denominator,
                             F(x) * pi_high / denominator])
        support = rectangle(lat_bounds[0], lat_bounds[1],
                            lng_bounds[0], lng_bounds[1])
        polygons = [(support, [])]
        cell = index(float(sum(lat_bounds) / 2),
                     float(sum(lng_bounds) / 2), resolution)
        patch = disk(cell, 3)
        expected = {candidate for candidate in patch
                    if intersects(boundary(candidate), polygons[0])}
        actual = fill(enclosure(polygons), [], resolution, 3)
        assert expected <= actual, (resolution, x, y)
        envelope_candidates = query_envelope_candidates(
            polygons, patch, sum(lng_bounds) / 2)
        assert expected <= envelope_candidates, (resolution, x, y, "envelope")
        local_cases += 1
        oracle_pairs += len(patch)

polygon, keepalive = make_polygon(fixtures(contexts[14][1])["rotated"][0][0], [])
errors = {}
for label, resolution, flags in [("resolution_low", -1, 3),
                                  ("resolution_high", 16, 3),
                                  ("invalid_flags", 14, 4)]:
    size = i64()
    error = h3.maxPolygonToCellsSizeExperimental(
        C.byref(polygon), resolution, flags, C.byref(size))
    assert error, label
    errors[label] = error
small = (u64 * 1)()
error = h3.polygonToCellsExperimental(C.byref(polygon), 14, 3, 1, small)
assert error
errors["undersized_output"] = error
partial_output = any(small)
empty, keepalive = make_polygon([], [])
size = i64()
checked("maxPolygonToCellsSizeExperimental", C.byref(empty), 14, 3, C.byref(size))
assert fill([], [], 14, 3) == set()
large, keepalive = make_polygon(rectangle(
    F(-1, 10000), F(1, 10000), F(-1, 10000), F(1, 10000)), [])
large_size = i64()
checked("maxPolygonToCellsSizeExperimental", C.byref(large), 15, 3,
        C.byref(large_size))
assert large_size.value > 2048

result = {
    "library_sha256": hashlib.sha256(library.read_bytes()).hexdigest(),
    "abi_sizes": {name: C.sizeof(value) for name, value in [
        ("LatLng", LatLng), ("CellBoundary", Boundary), ("GeoLoop", Loop),
        ("GeoPolygon", Polygon)]},
    "contexts": len(contexts), "geometry_cases": len(cases),
    "oracle_cell_pairs": oracle_pairs, "missing_cases": misses,
    "envelope_missing_cases": envelope_misses,
    "completeness_requires_native_fill": False,
    "center_fill_counterexamples": center_fill_counterexamples,
    "maximum_output_allocation": max(allocations),
    "projection_interval_cases": projection_cases,
    "local_domain_cases": local_cases,
    "sqlite_envelope_queries": storage_queries,
    "sqlite_bit_exact_round_trips": storage_round_trips,
    "pi_interval_width_below": "1e-110",
    "native_errors": errors,
    "undersized_output_wrote_partial_data": partial_output,
    "large_extent_estimate_without_output_allocation": large_size.value,
    "boundary_vertex_counts": sorted({len(v) for v in boundary_cache.values()}),
    "cases": cases,
}
storage.close()
print(json.dumps(result, indent=2))
assert not misses, "overlap qualification failed"
assert not envelope_misses, "envelope qualification failed"
assert center_fill_counterexamples > 0
