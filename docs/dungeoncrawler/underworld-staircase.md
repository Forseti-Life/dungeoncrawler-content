# Underworld staircase demonstration

See [../../H3_VERTICAL_STACK_CONTRACT.md](../../H3_VERTICAL_STACK_CONTRACT.md)
for the normative shared-H14, support, canopy, tower, bridge, and drop
contract. This document remains the underworld implementation example.

The North Pole staircase demonstrates district identity across H3 layers:
both districts use the same world and H3 cell, while their signed `level_id`
values differ. Each layer owns its terrain and its own room data.
Adjacent levels are separated by 20 feet by default.

District ceiling height is level metadata: level 0 defaults to 1,000 ft and
allows 2 ft or more with no theoretical upper bound; positive levels default
to 15 ft and allow 2–20 ft; levels below zero default to 15 ft and allow
1–20 ft.

Movement is derived from floor surfaces, neighboring cells, terrain, and
physical elevation gradient; hexes do not store separate `movement_edges`.
Same-level membership or H3 adjacency alone does not guarantee that movement
is possible. The resolver must check that both cells have floors, terrain is
passable, and the elevation change is allowed by the movement rules. Use
`20 * level_id + local_elevation_ft` to compare physical heights across levels.
For district generation, candidate terrain decides whether a boundary is
smoothed: passable-to-passable ground is reconciled to a traversable surface,
while a cliff, wall, or chasm with an impassable endpoint keeps its elevation.
The generator never guesses a cliff from a large DEM delta and never rewrites
an already-materialized neighboring district. Authored stair cells remain
locked transition values and fail explicitly if a candidate cannot satisfy
them.

A shared H3 cell on two levels is not itself a vertical connection: crossing
levels requires authored stair/slope geometry or an existing navigation
connector. The campaign connector uses separate source and destination map
IDs, room IDs, local hexes, and R14 H3 endpoints; reciprocal one-way stair
connectors can therefore land on the corresponding H3 cell despite different
local coordinates.

The native H3 scope loads the current layer and any published districts on the
immediate `level_id - 1` and `level_id + 1` layers that intersect the same
neighboring chunks. Movement remains scoped to the current layer. A stair cell
at or beyond the elevation threshold (`<= -10` ft on the current layer, or
`>= +10` ft) is eligible to cross levels, but only through an authored,
passable canonical stair connector for that H3 cell. Exactly ±10 ft is included
in the threshold. When a player clicks an elevated stair cell that is not
itself a connector, movement routes along the current layer to the nearest
valid connector and continues on the adjacent layer toward the clicked cell. If
no valid connector exists, the move is rejected; movement does not create an
implicit level transition. The destination layer must contain a passable floor
record for the destination H3 cell.

Use generic `stairs` terrain. Its uphill arrow is derived from the hex's six
same-level neighbors: the closest higher and closest lower elevations define
the slope, and the arrow points toward the higher neighbor. A tie or missing
higher/lower neighbor leaves the direction undetermined; direction is not
stored as a separate field. The editor retains the old `stairs_up` and
`stairs_down` values for existing content, but does not offer them for new
terrain. The North Pole canonical stair run was moved 20 ft east in room
versions `1.1.10` and `1.0.6`; the districts were republished as `1.2.11`
and `1.0.5`. The upper room's rope item was moved 20 ft west to `(-4,0)`.

The North Pole uses five adjacent, passable stair hexes on each layer. From
west to east, the level `0` elevations are `0, -5, -10, -15, -20` ft; the
matching level `-1` elevations are `+20, +15, +10, +5, 0` ft. Each step changes
by 5 ft, and `20 * level_id + local_elevation_ft` gives the same physical
height for each shared H3 cell. Every stair hex has a floor, and adjacent
coordinates form a continuous path on both layers.

The map's derived arrow points uphill toward the higher neighbor; on this
east-descending run, it points west. The arrow is shown where the adjacent
elevations identify one unambiguous slope.

Procedurally generated forest/cave districts use a generalized paired-transition
metadata model. Level zero is forest, and negative levels are caves. Generated
paths contain 5–20 contiguous H14 cells: the upper layer descends from `0` to
`-20` ft and the lower layer ascends from `+20` to `0` ft. Whole-foot values
are interpolated across the actual path length; the adjacent delta remains
within the movement slope limit. The cells retain normal profile terrain instead of being
rewritten as `stairs`. Their transition ID, path, terminal transfer H3,
elevations, and allowed movement modes are stored in `vertical_transitions`.
Both directions are projected as reciprocal canonical one-way
`elevation_transition` connectors at the terminal H3. Movement enforces those
connector capabilities before changing layers.

## District level transition validation and remediation

District validation treats every vertical transition defect as an error, not
a warning, so it blocks publication. Generated metadata transitions are
validated independently of authored legacy stairs: their 5–20 cells must be
unique, contiguous, indexed consistently, have the exact variable-length
elevation profile, and identify the terminal transfer H3. For authored legacy
stair pairs, validation checks that:

- Both layers have exactly five contiguous `stairs` terrain cells (no ladder,
  rope, port, or object placement may substitute for the canonical path).
- The cells form a connected five-cell path with unique coordinates, ordered
  uphill to downhill, at elevations `0, -5, -10, -15, -20` ft on the upper
  layer and `+20, +15, +10, +5, 0` ft on the lower layer.
- The path's anchor cell (index 2, the shared threshold) projects to the same
  R14 H3 cell on both layers.
- A layer with stair geometry has its adjacent-level district present and
  published. A pair where only one layer has stair geometry reports a missing
  path error on the other layer.
- Each direction has exactly one canonical `one_way` connector between the
  shared threshold cells, with matching connection id, world, districts,
  levels, rooms, local hexes, endpoint H3 cells, `stairs` kind, and open state.
  Legacy `bidirectional` connector rows, duplicate directed connectors, and
  malformed endpoints are errors.

Automatic remediation runs for active district drafts when validation is stored
and again before publication. When a valid five-cell footprint and matching
projected anchors exist, it applies canonical `stairs` terrain and elevation
overrides to the current draft and, when available, the adjacent district's
active draft, resets outlying stair terrain to wall, and replaces non-canonical
connectors with the two reciprocal canonical `one_way` rows. If the footprint
cannot be resolved or the projected anchors disagree, remediation makes no
destructive edits; validation reports the remaining error for the author to
resolve with `inspect_vertical_district_overlap` and the explicitly confirmed
`sync_vertical_district_transitions`, or with
`ensure_adjacent_district_transition` / `create_paired_district_stairs` when a
new opening or adjacent district is needed.

The District Editor GM can author a slope set with `create_district_slope_set`.
It takes 3–100 ordered, adjacent ground hexes with explicitly supplied
elevations, requires a strictly monotonic profile, and publishes the terrain
and elevations together through the existing Room Editor pipeline. The editor
does not guess elevation values. Apply the returned command plan to repin the
street room. This authors slope geometry only; it does not create a
cross-district connector.

`open_air` marks a hex with no walking surface and a fall of 20 feet or more.
It is not the same as `noplatform`: open air represents a fall hazard, while
`noplatform` marks a shared gap that is unavailable on either layer. Open air
blocks ordinary movement and displays a red downward marker. Automatic fall
damage and open-air landing resolution are not implemented.

The two district rooms have different R14 anchors, so equal axial coordinates
would not identify equal tactical cells. The level-0 stair run at `(3,0)`
through `(7,0)` corresponds, in order, to H3 cells `8e0326233ab004f`,
`8e0326233ab006f`, `8e0326233ab0a97`, `8e0326233ab0ab7`, and
`8e0326233ab0b9f`. In level `-1`, those exact H3 cells are at `(-3,4)` through
`(1,4)`. Both district origins remain in the same R10 parent cell.

The terrain is authored through the existing Room Editor and movement resolver.
The existing campaign connector/navigation path remains responsible for
changing districts; this does not add a separate vertical movement subsystem.
The isolated connector test uses the level-0 endpoint `(2,0)` and level-`-1`
endpoint `(-4,4)`, both H3 `8e0326233ab03a7`, and checks navigation in both
directions. The connector is not yet attached to a live North Pole campaign.

Ladders and rope are placeable objects, not terrain. They use canonical item
definitions and the existing `placements[]` / `place_object` path. The moved
rope at `(-4,0)` is currently only an item: it has no transition action, and
there is no way to invoke a level change from it. Layer switching is automatic
when movement reaches any cell beyond the elevation threshold.

## Test case

Use the North Pole districts at levels `0` and `-1`, with `world_id=Forseti`
and the same H3 cell. Verify that:

- All five stair positions above resolve to matching R14 H3 identities across
  layers; each layer has a continuous, passable path across those cells.
- Threshold stair cells at `-10`, `-15`, and `-20` ft on level 0 are eligible
  to switch down; cells at `+10`, `+15`, and `+20` ft on level `-1` are
  eligible to switch up. The switch requires a canonical connector at the
  crossed cell; an elevated non-connector click routes to the nearest connector.
- A stair hex with one closest higher and one closest lower neighbor shows an
  uphill arrow; tied or missing height neighbors do not produce a guessed
  direction.
- Crossing a connected stair cell at or beyond ±10 ft switches to the matching
  passable H3 floor on the adjacent lower or upper layer, if that layer is
  loaded and a valid connector exists.
- A bidirectional `stairs` campaign connector from level 0 `(2,0)` to level
  `-1` `(-4,4)` preserves H3 `8e0326233ab03a7` in the map-switch payload in
  either direction.
- The runtime campaign must contain both district instances before the
  campaign connector can be saved; the North Pole canonical districts are not
  automatically attached to a live campaign.
- A rope or ladder can be placed using the regular object placement path; it
  has no independent level-transition behavior.
