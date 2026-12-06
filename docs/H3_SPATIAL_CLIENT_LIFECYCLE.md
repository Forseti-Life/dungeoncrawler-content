# H3 map loading lifecycle

Updated: 2026-12-04. The MVP uses whole-scope refresh and replacement.

## Initial load

The existing `/api/map/visual-state` request returns the actor's current r11
chunk and its actual neighbors. The client renders the returned map at the
selected resolution: r14 Tactical or r9 District.

## Movement

When the actor crosses an r11 boundary, the client pauses map actions and
requests a new whole scope. Once the server response arrives, the client
replaces the displayed map. The old map is unloaded by replacement; objects
outside the new response are no longer rendered.

No client chunk cache, per-chunk prefetch queue, partial composition, or
revision-based retention is needed for this flow.

## Resolution changes

Changing between r14 and r9 requests the same actor-centered scope at the
selected display resolution. Placement anchors and game rules do not change.

## Failure behavior

If the request fails, keep actions paused and show the existing map status.
Do not treat a failed request as an empty successful map.

Keep the existing server authorization and actor-position resolution. This
lifecycle does not introduce snapshot IDs, revision matching, delta merging,
or a separate client-side validation layer.
