# Module Instructions: dungeoncrawler_content

## Purpose
`dungeoncrawler_content` is the primary gameplay module for Dungeoncrawler. It owns game runtime behavior, encounter flow, world/content generation, campaign state, and player-facing gameplay APIs/UI.

## Source of truth
- Canonical repository: `/home/ubuntu/forseti.life/dungeoncrawler-content`
- Site context: `org-chart/sites/dungeoncrawler/site.instructions.md`
- Architecture reference: `ARCHITECTURE.md`

## Request routing (intent -> subsystem)

| If request mentions... | Route first to subsystem | Start here first |
|---|---|---|
| Encounter, turns, initiative, action resolution, combat flow | Encounter and action engine | `src/Service/EncounterPhaseHandler.php`, `src/Service/GameplayActionProcessor.php` |
| Hexmap rendering, canvas behavior, map view state | Hexmap shell and rendering | `js/hexmap-v2.js`, `js/v2/canvas/`, `js/v2/GameShell.js` |
| Canonical room authoring, Room Editor, placeable catalog | Canonical Content Authoring | `src/Controller/RoomEditorController.php`, `src/Service/RoomEditorService.php`, `js/v2/editor/RoomEditorShell.js` |
| Action bar, panel interactions, button wiring | Action rail and panel interaction | `js/v2/panels/`, `js/v2/systems/EncounterSystem.js` |
| Client execution of server actions, coordinator flows | Coordinator client bridge | `js/game-coordinator/`, `js/v2/systems/` |
| Character creation, leveling, feats, sheet state | Character lifecycle | `src/Controller/Character*`, `src/Service/Character*` |
| Character creation validation, missing/invalid wizard choices, GM next steps | Shared state validation | `StateValidationService::validateCharacterDraft()`, `src/Service/CharacterCreationValidationService.php` |
| Any actor/character/NPC/creature write, new actor table access, actor schema or rules change | Actor authority reconciliation (writer set is frozen) | `docs/ACTOR_AUTHORITY.md`, `tools/actor-authority/writer-register.json`, `tests/src/Unit/Service/ActorWriteAuthorityGuardTest.php` |
| Campaign start/state, room transitions, dungeon state | Campaign and world state | `src/Service/Campaign*`, `src/Service/Room*`, `src/Service/Dungeon*` |
| District profiles, geographic context, elevation, generation readiness/jobs | Geographic district generation | `src/Service/Generation/DistrictGenerationCoordinator.php`, `src/Service/GeographicRegionResolver.php`, `src/Service/DistrictElevationService.php`, `src/Controller/WorldController.php` |
| Quest generation/progress/rewards/objectives | Generation pipeline | `src/Service/Quest*`, `src/Controller/QuestTrackerController.php` |
| NPC behavior, institution modeling, relationship state | NPC and institutions | `src/Service/Npc*`, `src/Service/Institution*`, `src/Service/RelationshipManagerService.php` |
| Encounter AI, narrator output, GM orchestration | AI and narration integration | `src/Service/EncounterAiIntegrationService.php`, `src/Service/NarrationEngine.php` |
| Foundry GM requests and tool selection | Foundry harness integration | `src/Service/AgentHarness/FoundryGmHarness.php`; native document operations remain in the `forseti-hello-tab` Foundry module |
| Merchant inventory, buying/selling, prices, vendor behavior | Merchant and economy integration (search-driven wares discovery) | `src/Service/MerchantBotService.php`, `src/Service/MerchantTransactionService.php`, `src/Controller/MerchantApiController.php` |
| Portrait/image generation, terrain images, TTS | Media generation | `src/Service/*Image*`, `src/Service/TextToSpeechIntegrationService.php` |
| Room chat logs, session hierarchy, turn logs | Chat and turn logging | `src/Controller/RoomChatController.php`, `src/Service/RoomChatService.php`, `src/Service/GameEventLogger.php` |
| Route/endpoint/form permission behavior | HTTP/API surface | `dungeoncrawler_content.routing.yml`, `src/Controller/`, `src/Form/` |

## Subsystems by runtime side

### Server-side subsystems

| Subsystem | Responsibility | Primary entry points |
|---|---|---|
| HTTP/API surface | Define route contracts, controllers, forms, and access boundaries for web/API/admin traffic | `dungeoncrawler_content.routing.yml`, `src/Controller/*Controller.php`, `src/Form/*Form.php` |
| Encounter and action engine | Run authoritative encounter phases and resolve player/NPC action outcomes | `src/Service/EncounterPhaseHandler.php`, `src/Service/GameplayActionProcessor.php`, `src/Service/GameCoordinatorService.php` |
| Character lifecycle | Own canonical character creation, progression, resources, and runtime state | `src/Controller/Character*Controller.php`, `src/Form/Character*Form.php`, `src/Service/Character*Service.php` |
| Shared state validation | Own character creation rules and findings independently of the editor; manual forms and GM tools delegate to the same core | `src/Service/StateValidationService.php`, `src/Service/CharacterCreationValidationService.php`, `src/Service/Validation/CharacterCreationInput.php` |
| Campaign and world state | Maintain campaign clocks/state plus room/dungeon progression and transitions | `src/Service/Campaign*Service.php`, `src/Service/Room*Service.php`, `src/Service/Dungeon*Service.php` |
| Generation pipeline | Generate dungeons, rooms, maps, quests, storylines, and seeded content contracts | `src/Service/DungeonGeneratorService.php`, `src/Service/RoomGeneratorService.php`, `src/Service/MapGeneratorService.php`, `src/Service/Quest*Service.php`, `src/Service/Storyline*Service.php` |
| NPC and institutions | Manage NPC behavior and institution/relationship social-model state | `src/Service/Npc*Service.php`, `src/Service/Institution*Service.php`, `src/Service/RelationshipManagerService.php` |
| AI and narration integration | Bridge encounter state into AI providers and narration/GM orchestration services | `src/Service/EncounterAiIntegrationService.php`, `src/Service/AiConversationEncounterAiProvider.php`, `src/Service/NarrationEngine.php`, `src/Service/GmOrchestrationBrokerService.php` |
| Merchant and economy integration | Manage merchant behavior and transaction execution with profile-backed stock previews plus search-driven wares discovery | `src/Service/MerchantBotService.php`, `src/Service/MerchantTransactionService.php`, `src/Controller/MerchantApiController.php` |
| Media generation | Handle portrait/terrain generation plus generated-image persistence and TTS integration | `src/Service/GeminiImageGenerationService.php`, `src/Service/VertexImageGenerationService.php`, `src/Service/GeneratedImageRepository.php`, `src/Service/TextToSpeechIntegrationService.php` |
| Chat and turn logging | Persist chat sessions, room chat events, and explicit round/turn logging contracts | `src/Controller/RoomChatController.php`, `src/Service/ChatSessionManager.php`, `src/Service/RoomChatService.php`, `src/Service/GameEventLogger.php` |
| Canonical Content Authoring | Own canonical room drafts, commands, validation, immutable publication, and normalized placeable catalog reads without mutating campaign state | `src/Controller/RoomEditorController.php`, `src/Service/RoomEditorService.php`, `config/schemas/*room_editor*` |
| Geographic district generation | Coordinate district profiles, generation receipts/jobs and publication through the canonical dungeon editor | `src/Service/Generation/DistrictGenerationCoordinator.php`, `src/Service/Generation/`, `src/Controller/WorldController.php` |
| Geographic regions and elevation | Resolve H8 geographic context and provide cached R14 elevation inputs/jobs | `src/Service/GeographicRegionResolver.php`, `src/Service/DistrictElevationService.php`, `src/Service/Elevation/` |

### Client-side subsystems

| Subsystem | Responsibility | Primary entry points |
|---|---|---|
| Hexmap shell and rendering | Render map/room/actor visual state and handle map-level interactions | `js/hexmap-v2.js`, `js/v2/GameShell.js`, `js/v2/canvas/` |
| Action rail and panel interaction | Drive action bar tabs/buttons/panels and context-sensitive action UX | `js/v2/panels/`, `js/v2/systems/EncounterSystem.js`, `js/v2/contracts/` |
| Coordinator client bridge | Translate UI actions into server-authoritative coordinator/action API calls | `js/game-coordinator/GameCoordinator.js`, `js/game-coordinator/GameCoordinatorApi.js`, `js/v2/systems/` |
| Client state and event bus | Maintain client runtime state and propagate game UI events consistently | `js/v2/GameEventBus.js`, `js/StateManager.js`, `js/v2/services/`, `js/v2/utils/` |
| Chat/panel UX and sync | Render chat/combat panel state and keep UI synchronized with encounter updates | `js/v2/panels/ChatPanel.js`, `js/v2/panels/`, `js/game-coordinator/NarrationOverlay.js` |
| Room Editor shell | Compose shared Hexmap canvas primitives with canonical content-authoring tools, catalog, inspector, and validation UI | `js/room-editor.js`, `js/v2/editor/RoomEditorShell.js`, `templates/room-editor.html.twig` |
| World and district views | Render world/storyline and district maps and expose district readiness surfaces | `js/world-storyline-globe.js`, `js/district-world-map.js`, `js/world-management.js` |

## Update rule
When subsystem boundaries change, update this file in the same change set so routing remains accurate.

## Foundry combat boundary
`FoundryGmHarness` selects one `control_combat` action (`start`,
`next_turn`, or `previous_turn`) for an existing active scene-linked encounter.
The model supplies only the grounded combat ID and action. The harness binds
`worldId`/`sceneId` and copies `expectedState` from the originating snapshot:
`round`, nullable zero-based `turn`, ordered `{id, defeated}` entries in
`turnOrder`, and `skipDefeated`. The installed Foundry module validates that
precondition before calling native Combat methods; it reports verified
`from`/`to` state and never automatically retries an unknown outcome.
There are no encounter creation/deletion, initiative, or end-combat tools.
Native turn hooks and time changes apply; reversing a turn is not gameplay undo.

## Foundry token appearance and light boundary
`set_token_opacity` changes only native Token `alpha` (0 to 1), not `hidden`,
vision permissions, or conditions. `set_token_light` changes only
`light.bright`, `light.dim` and Foundry 14's boolean `light.negative` flag
(native darkness source). Radii use the snapshot's `distanceUnits`, are bounded
to 0-100000, and accept at most two decimal places. Both zero disables emission.
Other source settings are preserved, so configuration is not proof of rendered
illumination or spell mechanics. Local adapters verify document state before
narrating results; failed or uncertain writes are not retried automatically.

## Foundry independent light-area lifecycle
`create_light_area`, `configure_light_area`, and `delete_light_area` use native
scene `AmbientLight` documents, never renderer overlays or metadata substitutes.
The harness binds the viewed `levelId`; edits/deletion also carry `expectedState`
copied from the originating `lightAreas` snapshot. State fields are `name`,
integer-pixel `x`/`y`, scene-unit `bright`/`dim`, boolean `negative` and `enabled`.
The module rechecks current level, permissions, source state and its
`flags.forseti-hello-tab.lightArea` ownership marker before writing.
Only module-owned, single-level sources can be edited/deleted; pre-existing
scene lights are excluded. Creation uses native wall-clipped circular sources
at the viewed level's base elevation. Configuration preserves unrelated light
settings. Areas persist until disabled/deleted: no timed expiry, spell
conditions, fog or saving-throw mechanics are implied.

## Foundry difficult-terrain area lifecycle
`create_terrain_area`, `configure_terrain_area` and `delete_terrain_area` own
single-level, unattached rectangular native Regions with exactly one registered
`dnd5e.difficultTerrain` behavior. All geometry is in integer scene pixels.
The harness copies the originating `expectedState` and `behaviorId` for edits
and removal; the model cannot supply these or the bound `levelId`.
`flags.forseti-hello-tab.terrainArea` marks ownership only: actual movement
cost comes from D&D 5e's native behavior, respecting system immunities.
The module reuses the shared area authority, ownership and serialized native
operation path used by light areas. Existing regions are never adopted or
deleted. Native behavior enable/disable remains the same registered behavior
path. No slip saves, prone-on-entry rules or automatic expiry are implemented.

## Foundry selection context
Every tool shares one requesting-GM selection snapshot captured at turn start.
`selection` binds `userId`, `sceneId`, `levelId` and `activeLayer`, with separate
`controlled`, `targeted` and `hovered` lists. References carry native document
type, ID, UUID, name, optional token actor UUID and optional pixel bounds.
Controlled placeables across canvas layers support "this token/object/area";
explicit targets use the targeted list. Hover alone never authorizes mutation.
Ambiguous or absent compatible selections require clarification. Unsupported
selected documents are context, not new tool capabilities. Bounding boxes are
not exact shapes, distance units or permission grants. Native permissions,
grounded discovery and area snapshot checks remain authoritative.
For deictic target requests, the harness independently verifies a unique
compatible controlled (or explicitly targeted) document before issuing a
targeted command. Actor-target status changes require an explicit actor
identity rather than guessing from a selected token.
GM chat runs in the requesting GM's originating browser, bound by a transient
pre-create operation marker (not a document flag). Other GMs and other tabs
cannot substitute their own selections or duplicate execution.

## Foundry door control
`control_door` discovers existing native Wall doors on the viewed level.
Commands bind the viewed level and the originating door type, state, coordinates
and sorted level IDs. The module checks permissions and the snapshot before
updating only native Wall `ds`, with the same sound option as the Foundry door
control. Open/close/lock/unlock are one native transition each; a locked door
must be unlocked before opening, and an open door closed before locking.
Selection uses the Wall ID. No wall creation, deletion, unlocking checks,
forced entry, inventory keys, automatic retries or multi-door actions are implied.

## Foundry tile visibility
`set_tile_visibility` discovers existing native Tiles on the viewed level.
Commands bind the viewed level and originating name, hidden/locked flags,
geometry, elevation, rotation and level IDs. The module checks permissions and
the snapshot before updating only native Tile `hidden`; it does not alter tile
locks, opacity, walls, lighting or fog. A revealed tile may remain invisible
under other scene and tile settings. Tiles without a level set apply to all
levels under Foundry's native rules. Door and tile mutations share one
document-operation timeout and pending-lock implementation; uncertain writes
are not retried. Selection uses the Tile ID.

## Foundry region geometry prerequisite
The read-only `regionGeometry.containsPoint(region, point)` delegates to native
Region `testPoint`, accepting finite fractional scene pixels and elevation in
scene grid units. It returns point membership only; it is not a sight or fog
decision and does not check level, permissions, activity, or render visibility.
The `forseti-hello-tab` module API exposes `regionGeometry.samplePath(region,
origin, destination)` as a read-only wrapper over native Region `testPoint`
and `segmentizeMovementPath`. Inputs are exact `{x,y,elevation}` points:
integer scene pixels for x/y and finite scene grid units for elevation.
It returns endpoint membership and native enter/inside/exit segments, using
one zero-offset point and no tolerance or teleport. It does not fire movement
events or update documents. The native segments describe movement within or
across the Region, not a complete path including its outside portions.
Geometry reflects Foundry's native rounding and
boundary semantics and the supplied Region's current document shape, not
animated geometry, level membership, permissions or detection rules.
It is a prerequisite only: it is not fog, does not alter detection or rendered
vision, and must not be used as evidence that an area obscures vision. A future
integration must separately address light-provided vision, special senses, all
vision sources, cross-level visibility, map rendering and fog exploration.
Foundry builds render masks for light-provided vision, normal sight and shared
exploration separately and can return visibility from a light before testing
token senses. A detection-mode hook alone cannot enforce obscuration. Native
visibility test points may have fractional pixel coordinates; the integer-only
movement-path wrapper must not silently round them into sight decisions.
In an isolated native geometry fixture, a 0.6-pixel-wide Region contained a
fractional point but a movement path across it returned no segments. An empty
movement-path result therefore cannot establish that a sight ray misses a Region.

The opt-in `tests/native-region-contract.test.mjs` runs the installed Foundry
Region methods, PolygonTree, Pixi and Clipper against original rectangle fixtures
with a stub document base and canvas mixin. Run from the installed module with
`FOUNDRY_APP_ROOT=/opt/foundryvtt/resources/app node --experimental-default-type=module --loader ./tests/native-region-loader.mjs --test tests/native-region-contract.test.mjs`.
This isolated geometry check is not a running Foundry client, does not verify
rendering or permissions, and makes no campaign document writes.

## Foundry saving throws
`roll_saving_throw` routes one explicitly requested D&D 5e token save through
the shared GM harness. The request must specify one token, ability, DC and
normal, advantage or disadvantage. The harness binds selection, scene, level,
actor UUID and actor scope; the module revalidates the live target and delegates
to its native actor. The roll uses the native roll mode and skips the
configuration dialog. Native roll hooks and modifiers still apply.

The adapter confirms the native roll and chat message, but sends only a receipt
to the gateway; the assistant reply directs the user to the native message and
never repeats the roll total or success, preserving native roll privacy. It
never applies a condition or automatically retries an uncertain roll. It shares
the local actor-UUID operation lock with native status changes, including across
viewed scenes. Different synthetic actor UUIDs do not block each other. The lock
is per browser client and does not cover all Foundry action paths. This is not a
Region behavior: automatic slip saves,
prone, cross-client deduplication and movement-trigger authority are not
implemented. Live campaign rolls remain unverified.

Native status changes verify the actor's current embedded effects as well as
the native return value, matching Foundry's static effect ID or single-status
lookup. A cancelled or unconfirmed creation/removal is reported as unknown,
not success. The shared local document lock remains held through confirmation.
This confirms the relevant effect document state, not whether another system
rule suppresses the effect or grants immunity.

## Foundry Region movement events
The read-only `regionEvents.inspectTokenEvent(event)` reports the Region,
token, initiating user, movement IDs and chain, changed position properties,
and each passed waypoint's registered action, native teleport flag and
displacement action. Enter and exit may have no movement. The result is a
snapshot of event data, not proof of walking, authority, uniqueness, a save,
or a condition; it does not subscribe to events or change documents.

Foundry dispatches Region behavior events on clients receiving updates, with
`event.user` identifying the initiating user. A token can enter without moving
when created inside a Region or when its boundary or behavior changes.
Move-in requires a movement operation with passed waypoints, but can include
teleportation, displacement, resizing, elevation or level changes. Region
checkpoints split a route into separate movement operations; a later segment
may carry prior IDs in its chain. Neither an event nor a chain ID alone is a
cross-client exactly-once guarantee.

Foundry's `user.isSelf` compares user IDs, not browser-tab identities; the
active-GM designation is also user-based. Neither by itself guarantees that
only one browser handles an event. The existing gateway authenticates GM
sessions only and its turn correlation is process-local, so it is not a
restart-safe cross-client movement claim service or player authorization.
The installed module directory has not been identified as a tracked source
checkout; preserve it and resolve source ownership before assuming redeployment
can reproduce it.

Only the initiating client can pause movement. Native keyed continuations may
be resumed by a token owner, and all registered continuations must finish;
stopped movements invalidate continuations. An automatic effect needs an
explicit authority and deduplication design, roll privacy, cancellation,
disconnect and failure handling, and safe movement continuation. The existing
GM-only saving-throw adapter cannot authorize player movement by itself.
No automatic Region behavior or cross-client handoff is installed.

The existing GM adapter separates authorization and token/actor binding from
one private native roll-and-confirmation core. The core is not an exposed tool
or an authorization mechanism. A future movement caller must supply its own
explicitly designed authorization before reusing that core; extracting it does
not authorize player-originated automatic rolls.
