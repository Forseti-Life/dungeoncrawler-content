# H3 map scope

Updated: 2026-12-04. This is the simple map-loading contract for the H3 MVP.

## Load

- The server resolves the controlled actor and its current r11 H3 chunk.
- The server returns the room cells in that chunk and its actual r11 neighbors.
- The same authorized map data is projected as r14 Tactical or r9 District.
- The response uses the existing `map_visual_state` shape. `h3_scope` identifies
  the actor's current chunk, the returned chunk IDs, and the selected display
  resolution.
- The client does not choose the actor position or expand the server scope.

The current `/api/map/visual-state` request already provides this whole-group
behavior through `NativeH3ScopeService`. Keep this endpoint as the single map
scope path; do not add a per-chunk receipt or a parallel loading API.

## Movement and unload

When the actor moves into another r11 chunk, request the complete new
current-plus-neighbors group and replace the old map. Replacing the response
unloads chunks and objects no longer present. Do not retain, merge, or reconcile
individual chunks.

## Resolution and data

- r14 is the tactical view; r9 is a district overview of the same map.
- Objects keep their existing placement anchors. Resolution changes how the
  map is grouped and displayed; it does not create per-resolution copies.
- Skills and actions keep their existing game rules and targeting behavior.
- No historical map state is required.
- Districts come from existing published canonical content, instantiated into
  the campaign through the existing dungeon owner and reused on later visits.
  Where no canonical district exists, stop at the map edge; do not generate it.
- Cross-district instantiation, composition and movement are not yet wired
  into this map-scope request. The current request is scoped to one campaign
  dungeon.

Keep the existing campaign authorization and data ownership rules. Do not add
snapshot IDs, revision tokens, delta responses, chunk receipts, or a new
client-side validation framework.
