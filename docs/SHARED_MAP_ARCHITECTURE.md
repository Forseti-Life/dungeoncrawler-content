# Shared Map Architecture

Status date: 2026-12-26. This document describes the shared map stack as it exists in the repository at HEAD `7f593c754ab` (Gates 0–6 implemented). It intentionally replaces the "implementation 0%" status in earlier planning notes.

## 1. Purpose and authority boundary

The shared map stack provides reusable presentation and control services for all map surfaces. It does **not** create a single shared write authority.

Domain owners remain authoritative for state:

| Domain | Source of truth | Notes |
|---|---|---|
| Gameplay runtime | Gameplay/room runtime state and backend assembleers | Read-only projected map surface in gameplay profile |
| Room editor | Room draft / room editor read model | Editing remains in the room editor surface |
| Dungeon editor | Dungeon draft / district read model | Editing remains in the dungeon editor surface |
| World / district | World and storyline/district data | Read-only world map projection |
| Dungeon analysis | Analysis page data | Canary integration with explicit dungeon asset context |

The map stack standardizes:

- A canonical read model (`map-scene-v1`) built by backend projectors and `MapSceneAssembler`.
- A validated, revisioned patch/event contract (`map-scene-patch-v1`) for frontend state changes.
- Shared frontend orchestration: scene store, viewport/camera control, interaction routing, asset loading, terrain texture state, and per-surface adapter lifecycle.
- Shared rendering through the current v2 PIXI renderer (`js/v2/canvas/HexCanvas.js`).

## 2. Backend map services

All classes live under `src/Service/Map/` and `src/Controller/`:

| Component | Responsibility |
|---|---|
| `src/Service/Map/MapSceneAssembler.php` | Builds a validated `map-scene-v1` scene from a projector spec. Defines default capabilities per profile (`gameplay_map`, `room_editor`, `dungeon_editor`, `world_map`), placement-kind-to-layer mapping, layer definitions, camera/selection/bounds normalization, and invokes the validator. |
| `src/Service/Map/MapSceneValidator.php` | Validates scene schema version `map-scene-v1` and patch schema version `map-scene-patch-v1`, layer order/z-index, and cross-field invariants on top of generic schema validation in `StateValidationService`. |
| `src/Service/Map/MapAssetCatalog.php` | Resolves terrain and object/token asset references. Target families include `room`, `dungeon`, `actor`, `item`, `obstacle`, `trap`, `hazard`, `terrain`, `institution`, and `storyline`. Asset keys use `terrain:...`, `object:...`/`token:...`, and source-map keys. Exposes `resolveQuery()` for batched asset resolution. |
| `src/Service/MapVisualStateProjector.php` | Projects legacy payloads into a visual-only map state. Presentation-only; does not become a write authority. |
| `src/Service/Map/Projector/RoomEditorMapSceneProjector.php` | Projects a room-editor room view to `room_editor` profile. Axial cells (`axial:q,r`), terrain assets, object placements; skips actor placements. |
| `src/Service/Map/Projector/DungeonEditorMapSceneProjector.php` | Projects dungeon/district editor read models to `dungeon_editor` profile. Uses `RoomPlacementTransformer::toLevel()` for transformed room cells, emits labels/objects/preview placements, skips actors, preview placements are non-interactive. |
| `src/Service/Map/Projector/GameplayMapSceneProjector.php` | Projects gameplay room stack (axial) or H3 district scenes for `gameplay_map` profile. |
| `src/Service/Map/Projector/WorldMapSceneProjector.php` | Projects world map data to `world_map` profile (H3 storyline-density cells and district markers). |
| `src/Controller/MapAssetController.php` | Exposes `GET /api/map/assets`. Supported contexts: `room`, `dungeon`, `district`, `world`. Query parameters: `terrain_types`, `object_refs`, `source_map`. Permission-gated per context (`administer dungeoncrawler content` or the corresponding canonical edit permission), then delegates to `MapAssetCatalog::resolveQuery()`. |

There is no `MapSceneService` or `TerrainAssetCatalog` class in the current tree.

### Schemas

- `config/schemas/map_scene.schema.json` — canonical `map-scene-v1` scene schema.
- `config/schemas/map_scene_patch.schema.json` — `map-scene-patch-v1` patch envelope schema.
- `config/schemas/hexmap.schema.json` — legacy hexmap schema, retained for existing consumers.

## 3. Frontend shared map modules (`js/v2/map/`)

There are 15 modules in `js/v2/map/`:

| Module | Responsibility |
|---|---|
| `MapController.js` | Per-mounted-surface orchestrator. Owns the mounted `MapSurfaceAdapter`, `MapSceneStore`, `MapAssetClient`, `TerrainTextureStore`, `MapViewportController`, and `MapInteractionRouter`. Maps profile to asset context via `ASSET_CONTEXT_BY_PROFILE` (`room_editor`→`room`, `dungeon_editor`→`dungeon`, `world_map`→`world`; gameplay requires explicit context or resolver). `init(host, settings)` mounts the adapter, loads the scene, creates the store/viewport/router, syncs terrain state from the scene, subscribes to `STORE_EVENTS.ASSET_CHANGED`, and tears down on failure. `refreshAssets()` queries `{context, terrain_types, object_refs, source_map?}`, validates terrain binding, marks loading, fetches the catalog, applies existing asset keys via `MapPatchBuilder` with source `asset_loader`, reports unmatched/duplicate assets, marks failed loads `load_failed`, and guards stale responses by sequence. `applyTerrainTextures(hexCanvas)` pushes `textureStore.getTextureMap()` into `hexCanvas.setTerrainTextures()`. `dispose()` releases subscriptions/adapters. |
| `MapScene.js` | Defines the scene contract: `MAP_SCENE_SCHEMA_VERSION = 'map-scene-v1'`, profiles `gameplay_map`, `room_editor`, `dungeon_editor`, `world_map`; capability keys `edit`, `overlays`, `fog_of_war`, `tokens`, `labels`, `source_art`, `measure`, `pan`, `zoom`; asset kinds `terrain`, `object`, `token`, `source_map`, `overlay`; asset statuses `available`, `missing`, `not_applicable`; missing reasons `unset`, `file_missing`, `permission_denied`, `load_failed`, `unsupported_type`; layer order `source_art`, `terrain`, `district_cells`, `objects`, `grid`, `labels`, `fog`, `tokens`, `overlays`, `hud` (z 5–50); placement kinds `object`, `token`, `label`, `marker`; cell keys `axial:q,r` or `h3:<15-hex>`; required scene keys `schema_version`, `scene_id`, `revision`, `profile`, `surface_binding`, `coordinate_system`, `capabilities`, `bounds`, `camera`, `layers`, `cells`, `placements`, `assets`, `selection`; and validators. |
| `MapSceneStore.js` | Holds the canonical scene and emits typed events: `STORE_EVENTS.change`, `selection:changed`, `camera:changed`, `layer:visibility:changed`, `capabilities:changed`, `asset:changed`. `applyPatch()` validates the `map-scene-patch-v1` envelope (`schema_version`, `scene_id`, `base_revision`, `source`, `operations`), rejects revision/scene mismatch, duplicate targets, more than 500 operations, and non-serializable values; applies atomically, increments revision, emits typed and global events, and returns `{scene, revision, events}`. |
| `MapPatchBuilder.js` | Builds patch envelopes. `PATCH_SCHEMA_VERSION = 'map-scene-patch-v1'`; allowed sources are `interaction`, `viewport`, `asset_loader`, and `surface`. |
| `MapSurfaceAdapter.js` | Abstract lifecycle contract: `mount`, `loadScene`, `dispatchIntent`, `teardown`. Defines surface profiles `gameplay`, `room_editor`, `dungeon_editor`, `world`, with explicit failures when unimplemented. |
| `MapViewportController.js` | Pure transforms `worldToScreen` and `screenToWorld`; computes pan/zoom/rotation/fit-bounds/fit-cells/fit-active-cell cameras; actions `applyCamera`, `panBy`, `zoomBy`, `setRotation`, `setPadding`, `fitBounds`, `fitCells`, `fitActiveCell`, `fit`, `handleResize`; emits patches with source `viewport`. Zoom is clamped 0.01–100; padding 0–512. |
| `MapInteractionRouter.js` | Hit testing, selection/hover state, and pointer/wheel wiring. Surface editing commands are intentionally not owned by the router. |
| `TerrainTextureStore.js` | Tracks terrain textures keyed by terrain type with statuses `available`, `missing`, `loading`. Provides `subscribe`, `syncFromScene`, `updateAsset`, `beginLoading`, `reportLoadFailure`, `getState(s)`, `getMissingStates`, `getTextureUrl`, and `getTextureMap`. |
| `MapAssetClient.js` | Calls `GET /api/map/assets` (`DEFAULT_ASSET_ENDPOINT`). Asset contexts: `room`, `dungeon`, `district`, `world`. Query keys: `context`, `terrain_types`, `object_refs`, `source_map`. Exposes `buildUrl`, `fetchAssets`, and `getTerrainAssets`. |
| `RoomSurfaceAdapter.js` | `room_editor`, hex 32, 800×600. Capabilities: edit/overlays/labels/measure/pan/zoom enabled; tokens/fog_of_war/source_art disabled. Skips actor placements. |
| `DungeonEditorSurfaceAdapter.js` | `dungeon_editor`, hex 32, 800×600. Mirrors the PHP dungeon projector/assembler. Capabilities: edit/overlays/fog_of_war/labels enabled; tokens/source_art disabled. Skips actors; preview placements are non-interactive. |
| `GameplaySurfaceAdapter.js` | `gameplay_map`, hex 30, 800×600. Read-only. Mirrors `GameplayMapSceneProjector` and `MapSceneAssembler`. Supports axial room stack or H3 district. |
| `AnalysisMapSurfaceAdapter.js` | `gameplay_map`, hex 22, 800×600. Read-only canary for the dungeon analysis page with an explicit dungeon asset context. Capabilities: edit false; overlays/tokens/labels/measure/pan/zoom true; fog_of_war/source_art false. |
| `WorldSurfaceAdapter.js` | `world_map`, hex 32, 800×600. Read-only. Capabilities: tokens/labels/overlays true. Projects H3 storyline-density cells and district markers. |

## 4. Contract summary

### `map-scene-v1`

A scene is a self-contained, validated read model containing:

- `schema_version` (`map-scene-v1`), `scene_id`, `revision`, `profile`, `surface_binding`, `coordinate_system`.
- `capabilities` — feature flags that gate interactions/UI.
- `bounds`, `camera`, `selection`.
- Ordered `layers` using the canonical layer order and z-index range.
- `cells` keyed by `axial:q,r` or `h3:<index>`.
- `placements` of kinds `object`, `token`, `label`, `marker`, mapped to layers.
- `assets` with kinds, statuses, and explicit missing reasons. Missing assets are represented explicitly; there is no silent fallback.

### `map-scene-patch-v1`

Patches are envelopes with `schema_version`, `scene_id`, `base_revision`, `source`, and `operations`. `MapSceneStore` enforces:

- scene id and base revision must match the current scene;
- duplicate operation targets are rejected;
- at most 500 operations per patch;
- all payload values must be JSON-serializable;
- application is atomic and increments `revision`;
- typed events and the global change event are emitted after success.

## 5. Current surface wiring

| Surface | Wiring |
|---|---|
| Room editor | `js/v2/editor/RoomEditorShell.js` uses `RoomSurfaceAdapter` + `MapController` + v2 `HexCanvas`. |
| Dungeon editor | `js/v2/editor/DungeonEditorShell.js` uses `DungeonEditorSurfaceAdapter` + `MapController` + v2 `HexCanvas`. |
| Gameplay map | `js/v2/GameShell.js` uses `GameplaySurfaceAdapter` + `MapController` + v2 `HexCanvas`. |
| Dungeon analysis | `js/dungeon-analysis-v2-bridge.js` (`DungeonAnalysisHexCanvasBridge`) uses `AnalysisMapSurfaceAdapter` with v2 `HexCanvas`; the legacy page controller `js/dungeon-analysis.js` still runs the page. |
| World map / district map | `js/district-world-map.js` uses `WorldSurfaceAdapter` + `MapController` and also retains a direct legacy `HexCanvas` path. |

`HexCanvas` remains the PIXI renderer for all live surfaces. Shells still call legacy camera/scale/pan helpers and `setTerrainTextures`; `MapController.applyTerrainTextures()` is the bridge from `TerrainTextureStore` to `HexCanvas`. The migration is in progress, not complete.

## 6. Asset pipeline

1. A surface scene lists terrain/object assets with keys and statuses.
2. `MapController.refreshAssets()` builds the query from the scene (`context`, `terrain_types`, `object_refs`, optional `source_map`).
3. `MapAssetClient.fetchAssets()` calls `GET /api/map/assets`.
4. `MapAssetController` checks the context permission and calls `MapAssetCatalog.resolveQuery()`.
5. `MapController` applies asset results through `MapPatchBuilder` (`asset_loader`), updates `TerrainTextureStore`, and reports unmatched/duplicate/failed loads.
6. `MapController.applyTerrainTextures(hexCanvas)` forwards the resolved terrain texture map to `HexCanvas.setTerrainTextures()`.

## 7. Camera and interaction

- `MapViewportController` is pure for coordinate transforms and camera computation, and emits viewport patches into the store.
- `MapInteractionRouter` handles hit testing, hover/selection, and pointer/wheel routing.
- Editing commands remain surface-owned; the router does not perform domain edits.
- `MapSurfaceAdapter.dispatchIntent()` is the surface boundary for intents.

## 8. Legacy status and known discrepancies

### Legacy hexmap chain

The active renderer is `js/v2/canvas/HexCanvas.js`, not the legacy `js/hexmap*.js` chain. The legacy chain is:

`js/hexmap-entry.js` → `js/hexmap.deprecated.js` → `js/hexmap-api.js`, `js/HexmapStateSync.js`, `js/HexmapNavigation.js`.

The unattached `hexmap` library block in `dungeoncrawler_content.libraries.yml` is the only module declaration that lists `js/hexmap-entry.js`. No module code attaches `dungeoncrawler_content/hexmap`. See the audit summary below for file-level deletion recommendations.

### Live legacy dependencies on the analysis page

- `js/dungeon-analysis.js` is still the live page controller for the dungeon analysis page and requires `window.DCHexmapRenderContract`; it throws if the contract is absent.
- `js/hexmap-render-contract.js` defines the global `window.DCHexmapRenderContract` (`ENTITY_TYPE_COLORS`, `summarizeHexObjects`, `resolveRoomHexStyle`, `buildHexTooltipLines`, `summarizeRoomContract`), used by `dungeon-analysis.js`, optionally by `dungeon-analysis-v2-bridge.js`, and asserted in `tests/map/analysis_v2_bridge_test.mjs`.
- `dungeon-analysis-v2-bridge.js` exports `DungeonAnalysisHexCanvasBridge`, sets `window.DCAnalysisV2Bridge` and `window.DCAnalysisV2BridgeReady`, and is already attached by the `dungeon-analysis` library.

### Known contradictions and risks

1. `js/v2/canvas/HexCanvas.js` header states Room Editor never emits `map:changed`, but `js/v2/editor/RoomEditorShell.js` emits `map:changed`, and `tests/src/Unit/Schema/DungeonEditorShellContractTest.php` asserts `HexCanvas` does not know that token. The code and tests must be reconciled.
2. `dungeoncrawler_content.libraries.yml` comment for `hexmap-v2` says it is not attached, but `src/Controller/HexMapController.php` attaches it.
3. Backend `MapSceneAssembler::DEFAULT_CAPABILITIES` differs from some frontend adapter capability sets (for example, backend `room_editor` enables `fog_of_war` and `source_art`, while `RoomSurfaceAdapter` disables them). The projector/spec or adapter must remain the effective contract per surface; align these deliberately during migration.
4. The `dungeon-analysis` library still mixes a legacy global page controller, the global render contract, and the ES-module v2 bridge. Removing legacy analysis files requires migrating the page behavior, not just deleting assets.

## 9. Legacy audit (read-only)

Reference locations:

- `js/hexmap-entry.js` → imported only by `dungeoncrawler_content.libraries.yml` (`hexmap` library); mentioned in `templates/architecture-overview.html.twig` and `ARCHITECTURE_REVIEW.md`.
- `js/hexmap.deprecated.js` → imported only by `js/hexmap-entry.js`; imports `js/ecs/index.js`, `js/hexmap-api.js`, `js/HexmapStateSync.js`, `js/game-coordinator/GameCoordinator.js`, `js/ChatSessionApi.js`, `js/SpriteService.js`.
- `js/hexmap-api.js` → imported only by `js/hexmap.deprecated.js` and `js/HexmapStateSync.js`.
- `js/HexmapStateSync.js` → imported only by `js/hexmap.deprecated.js`; otherwise referenced only by a comment in `js/v2/systems/QuestSystem.js`.
- `js/HexmapNavigation.js` → no imports or references anywhere in the repository.
- `js/hexmap-render-contract.js` → listed in the `dungeon-analysis` library; required by live `js/dungeon-analysis.js`, optionally consumed by `js/dungeon-analysis-v2-bridge.js`, and referenced by `tests/map/analysis_v2_bridge_test.mjs`.
- `js/dungeon-analysis.js` → listed in the `dungeon-analysis` library; still the live analysis page controller.
- `dungeon-analysis-v2-bridge.js` → listed in the `dungeon-analysis` library, imported by `tests/map/analysis_v2_bridge_test.mjs`, sets `window.DCAnalysisV2Bridge`.

Repository-local references outside the legacy docs (for example `ARCHITECTURE_REVIEW.md`, `module.instructions.md`, `docs/H3_SPATIAL_OBJECT_REGISTER.md`, `js/ecs/README.md`, `CONDITIONS_EFFECTS_TARGET_ARCHITECTURE.md`, `config/schemas/REVIEW_SUMMARY_DCC-0021.md`, `docs/security/*`) do not load these files at runtime.

Before deleting the unattached chain, confirm no custom theme or external module attaches `dungeoncrawler_content/hexmap`. Shared files imported by other libraries (`GameShellTabs.js`, `js/ecs/index.js`, `SpriteService.js`, etc.) must not be removed with the chain.

## 10. Tests

- `tests/map/` contains 17 map test files covering scene/store/patch, viewport, adapters, asset client, texture store, and the analysis v2 bridge.
- `tests/map/analysis_v2_bridge_test.mjs` asserts `DCHexmapRenderContract.summarizeHexObjects` consumption.
- `tests/src/Unit/Schema/DungeonEditorShellContractTest.php` covers editor shell contracts, including the `map:changed` assertion noted above.

## 11. Deliberate migration direction

1. Keep the domain authority boundary intact: map stack projects and presents; domains write.
2. Finish moving shells off legacy `HexCanvas` camera/scale/pan calls onto `MapViewportController` and adapter intents.
3. Migrate the dungeon analysis page controller into the v2 bridge/module path, then relocate or modularize `js/hexmap-render-contract.js` helpers and delete the legacy contract global.
4. Remove the unattached `hexmap` library and the dead `hexmap-entry.js` chain after confirming no external consumers.
5. Reconcile capability defaults and the stale library/comment/contract-test contradictions.

