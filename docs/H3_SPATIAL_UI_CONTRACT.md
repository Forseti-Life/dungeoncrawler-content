# H3 resolution UI and placement workflow contract

Updated: 2026-12-04. The r14 and r9 controls and whole-neighborhood
replacement are implemented for the current campaign dungeon. The chunk
unit is r11, independent of the selected display layer. Cross-district
loading is not yet wired; missing canonical content is a map edge, not a
generation request.

Depends on P2.1, P2.2, P3.1 and P4.1 in the
[delivery plan](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md). Read with
[policy](H3_SPATIAL_POLICY_CONTRACT.md),
[coordinates](H3_SPATIAL_COORDINATE_CONTRACT.md),
[the matrix](H3_PLACEMENT_MATRIX_CONTRACT.md), and
[the scope protocol](H3_SPATIAL_SCOPE_PROTOCOL.md).

## Direct answers

These are planning decisions; additional grouping views are not yet selected.

1. The player selects among the explicitly designated grouping views, not
   every H3 resolution. r14 tactical and r9 district are designated; the
   initial display selection is r14. For the first implementation, expose
   these two views only; add intermediate views only after their
   representation and acceptance are specified. Pixel zoom remains a
   camera scale.
2. Load the actor's current r11 chunk and all actual neighbors in one request.
   On a chunk crossing, replace the whole map; that unloads chunks outside the
   new scope.
3. The canonical dungeon grid is five-foot axial; existing placement records
   may also carry r14 H3 indexes. Those grids are not interchangeable. O01-O12
   keep one placement authority. A display level changes representation after
   authorization, using PL03. Omission is not deletion.
4. Switching levels reloads the authorized presentation for the loaded
   districts, without changing their boundaries.
   An owner-authored extent stays an extent. A finer view does not invent a
   point inside it. A coarser view may collapse or hide detail by policy.
5. Skills, targeting, movement and effects use the existing standard
   tactical grid. The game does not need separate rules for each display
   resolution. A legal target outside rendered coverage remains legal.
6. Every placeable family in the object register is covered. Carried or
   contained items are not map tokens. Bulk/area authoring stays on the GM
   agent; no new manual bulk controls are added.

## UI01 - Resolution is not zoom or combat resolution

`HexCanvas.setWorldScale` and `canvas:zoom-changed` change only the shared
world-layer scale (`js/v2/canvas/HexCanvas.js:241`). The HUD zoom span in
`templates/hexmap-v2.html.twig:104` is hidden and is not the resolution
control. Combat `resolution_envelope.v1` in `GameShell.js:3338` belongs to
movement resolution and must not be reused as a map-level selector.

The resolution control lists only designated grouping views, with stable
accessible names and their actual H3 resolutions. r14 tactical and r9
district are designated. r12 local is a candidate, not an approved layer or
evidence that its authoring capability already exists.
The final list must define how each view represents the existing object
families. An indexed resolution alone does not enable a view. Objects retain
their existing authoritative point or extent, regardless of selected view;
other H3 resolutions group that geometry and do not create independent
placements. Display summaries must not duplicate an object or invent finer
positions.

Selecting a level requests that resolution through the scope protocol. Apply
the returned map at that level and replace the previous display.

Pixel zoom, pan and reset-view stay available at every level. They do not
change the actor binding or display layer. Panning alone does not expand the
actor-based district load scope or change placement authority.

## UI02 - District coverage

Loading uses the current r11 chunk and its actual neighbors; selected display
resolution does not set the loading radius. Byte limits remain P9.1 work,
not the previous r14/k8 rule. There is no player
ring-size control in the current district design, nor a control promising
constant physical coverage across layers.

The status line names the selected display layer and the loaded r11 coverage,
and, if physical coverage is shown, an explicit "approximate" note from
the matrix size reference. It must not turn district geometry into
movement speed, spell range, or line of effect.

GM mode does not unlock a wider scope or a hidden resolution. Player/GM mode is
a UI preference. A wider oversight view would require an existing owner
capability and a separate accepted scope, not a mode string.

## UI03 - What appears, for every placeable family

The control legend states that a level changes presentation, not existence.
It summarizes PL03 rather than defining a second representation table:

- O01 terrain and O02 rooms/regions: detail, merged classes, or known extents.
- O03 actors: authorized player-controlled actors remain individual and
  topmost; other actors follow visibility and disclosure policy.
- O04 props/buildings and O07 interactables: individuals or eligible
  coarse summaries, including non-landmark placed objects.
- O05 ground items: individuals or eligible coarse item/cache summaries.
  Carried and contained items never become independent map tokens. A
  room-only item may appear in an authorized room-level description, not
  as a token or marker at an invented tactical position.
- O06 connectors: known endpoints, simplified links, or named connections.
  Secret or unknown links are never revealed by zooming out or in.
- O08 hazards and O09 effects: disclosed individuals or warning areas only.
  Undetected hazards do not appear at any level.
- O10 lights/environment: eligible illumination, not a hidden emitter.
- O11 markers: known positions or merged labels without private quest detail.
- O12 imagery: only an authorized asset whose extent covers the accepted scope.

An aggregate has no hidden count, centroid, or identity leak; no count is
displayed by default. Selecting a summary explains that it represents a
group, not an actionable individual. Name its representative only if that
identity is authorized. Remembered markers are labeled non-actionable and
cannot be used as live targets.

Below resolution 14 the draw order is terrain, then eligible object/item
summaries, then each authorized player-controlled actor on top. An
appropriate eligible placed object or item can represent a summary without
changing its placement or making the summary an actionable individual.
Player-controlled actors are not replaced by the summary or drawn under
terrain.

A hex the party has not explored, and for which no map was granted, paints
as fog grey. Do not draw its terrain, objects, or a count. A map grant or
exploration reveals only the authorized known portion and fields; it does
not reveal every object in the hex. Out-of-sight known areas use permitted
map or remembered information, not a fresh live view. Grey is not a failed
load; outside accepted coverage is unloaded, not fog.

At r9, a displayed grouping may extend beyond the ready r11 chunks. Label
its summary as covering the loaded area rather than the whole r9 cell.
Show known terrain and eligible summaries only within authorized known
coverage, retain grey for loaded unexplored portions, and distinguish
unloaded portions. Adding or removing a chunk updates the affected summary
without duplicating a cross-border object.

## UI04 - Selection, drill-in, and context changes

Scope center is always the server-resolved actor. Clicking the map selects or
highlights; it does not recenter the load scope. Panning may move the camera
outside loaded coverage. Terrain outside the loaded map is not drawn
as if it were loaded, and the edge is labeled as the scope boundary.

Drill-in asks for the next finer designated grouping view while retaining
the district load policy. The finest enabled layer has no finer
drill-in. Drill-in does not assign a finer position to a coarse extent. If
the selected object is omitted or aggregated, UI03's selection rule applies.

Floor, dungeon and world changes are navigation actions. They are not items
in the resolution control. The synthetic tactical frame is not presented
as a world map.

## UI05 - Placement uses one validated core

Precise placement requires a room-owned cell at the object's authoring
precision. The selected display resolution is not a placement key. If only a
coarse extent is known, the UI offers area placement and refuses to drop a
point inside it.

Area placement keeps the authored polygon, including rotation. The preview is
a pending server validation result, not a local success. Rejection names the
producer/consumer reason and leaves the prior accepted placement unchanged.

Editor preview uses the source-preview namespace. It may show the authored
room at authoring precision, but it is not a campaign scope and its pins are
not copied into runtime context. Publish uses the same validation core as
play. RoomEditorShell keeps its existing single-object tools. Bulk and area
operations remain GM-agent controls; do not add manual bulk-placement UI.

## UI06 - Loading, stale, error, and disabled actions

While the whole map request is pending, show a simple loading message and
pause map actions. On failure, show an error and keep actions paused. Keep
loading and authorized fog-grey areas visually distinct. Resolution controls
remain keyboard accessible.

## Terminal edit requirements

- **UI-E01:** Keep r14/r9 selection separate from pixel zoom and combat
  resolution.
- **UI-E02:** Load the actor-centered whole scope through the existing
  endpoint; panning does not expand it.
- **UI-E03:** Keep all placeable families on their existing placement and
  visibility rules at both views.
- **UI-E04:** Show a simple loading or error message while replacing the map.

## V14 and V15 acceptance

Focused checks cover resolution selection, whole-scope refresh, object
visibility at r14/r9, and placement through existing owner rules.
