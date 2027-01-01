# Dungeon Crawler Content Module

**Module**: `dungeoncrawler_content`  
**Type**: Drupal custom module  
**Drupal**: 10.3+ / 11.x  
**PHP**: 8.1+

This module is the game runtime for DungeonCrawler: campaign orchestration, room/campaign state, encounter/combat flow, chat/narration, procedural generation, quest/storyline systems, and PF2e character/inventory services.

For the repository inventory, deployed stack, agent boundaries, gaps, and
cleanup candidates, see the [architecture review](ARCHITECTURE_REVIEW.md).
For a fast directory and subsystem lookup, use the
[README and subsystem finder](README_INDEX.md).

### Forest/cave greenfield generation

Fresh campaigns can opt into forest-first district generation through the
standard campaign initializer and creation form. Campaign-owned canonical
snapshots are projected through the district copy authority; existing campaigns
and published districts are not regenerated. Initial district readiness queues
two native R10 rings through the predictive prefetch planner. Forest/cave jobs
use a dedicated FIFO queue and six bounded consumers, so unrelated districts
can run concurrently without processing legacy district-copy jobs. Workers do
not recursively expand horizontal neighbors.
See [Forest/cave runtime](docs/FOREST_CAVE_RUNTIME.md) for the contract and operations.
On the deployed server, `scripts/run-forest-cave-queue.sh` serially admits queue
items to parallel one-item consumers under a scheduler lock. Procedural district
work has no model-provider credential dependency. Failed jobs retain canonical
findings and require an explicit retry, which preserves their saved request and
seed.

Missing canonical districts are never generated merely by viewing the map. The
hexmap HUD offers a `Generate Districts` button beside `Refocus on Player`;
pressing it selects the closest ungenerated district to the player that is
available for generation and queues it directly. The action log/chat surface
also offers `Generate` / `Cancel` when the player moves into range of a missing
district. Both paths post the district's representative R14 `targetH3` with
`acknowledge: true` to the idempotent generation endpoint. The Map Status strip
and Diagnostics panel remain in the template commented out, so their telemetry
internals keep running without adding player-facing controls.
Repeated clicks and transient ledger/queue lock contention return `202` with
`queued: true` and the message `District Generating — please wait.` rather than
surfacing an error. Canonical authored-district copies load through the
dedicated `dungeoncrawler_content.authored_district_copy` queue
(`AuthoredDistrictCopyQueueWorker`), drained on the same five-minute schedule
by `scripts/run-authored-copy-queue.sh`; `hook_cron()` also drains pending
authored-copy rows as a safety net. Busy-token failures
(`district_job_busy` / `forest_cave_district_busy`) are retryable in-progress
states, never `FAILED` or `BLOCKED`; queue workers re-deliver them after a
short delay. Moving into a district that is still loading or generating returns
a retryable `503` (`district_loading` / `district_generating`, with
`Retry-After`), which the map UI treats as loading and the chat/action log
surfaces as `District Generating — please wait.`.

`ForestCaveDistrictPlanner::plan()` is a pure, unpublished generation proposal
over a supplied connected native R14 footprint. It produces forest ground and
described obstacle proposals at level zero, or cave chambers and continuous
corridors at any nonzero signed level, above or below zero. Required
entrance/transition cells remain reachable; forest obstacles cannot disconnect
the remaining ground. Inputs are sorted and generation is deterministic for the
recorded seed.

`proposesDownward()` (the historical method name) makes a stable one-in-twenty
decision from campaign, world, R10 district identity and a signed upper level.
It does not create an adjacent district or stairs by itself. The runtime
provisioner materializes the proposal and creates the selected adjacent cave
above or below it with canonical paired stairs. It is independently authored; no
downloaded generator code is included.

`DistrictPopulationPlanner::target()` proposes an actor count from
`ceil(party_level * 1.5 * secondary_multiplier)`. The secondary multiplier is
a deterministic seeded draw from 0.75 through 5, recorded in the proposal.
The explicit party level is not a summed creature-level budget.
`plan()` places an explicitly requested count of eligible canonical actor
versions on supplied reachable, unoccupied R14 cells without duplication.
The caller must exclude protected paths and other occupied cells. Missing
descriptions, insufficient space and unsupported multi-cell footprints fail
explicitly. This pure planner does not spawn or publish actors.

`DistrictActorPopulationService::prepare()` resolves described, single-cell
creatures eligible for the forest/cave profile through the canonical actor
catalog. When that catalog has no usable content, it calls the existing
canonical runtime definition generator for original described creatures; it
does not publish those definitions. The result contains the full versioned
definition payloads and legal placement proposals for downstream campaign
materialization. Missing or invalid generated content fails explicitly.
The runtime population service persists the party-level snapshot, multiplier,
versioned definitions and placements, creates instances through actor authority,
and initializes their standard runtime states before district readiness. No
images are generated by this profile.

## 1. Current Architecture Snapshot

The current implementation is an **encounter-first runtime** with a unified coordinator entry point:

- Gameplay actions are orchestrated through `GameCoordinatorService`.
- Active runtime phase is `encounter`; `exploration` is not an active runtime phase. The exploration phase is deprecated and disabled for active runtime routing; room entry immediately uses the encounter framework.
- Room chat + canonical action execution are server-authoritative for state mutation.
- Campaign/runtime records are persisted to campaign tables (`dc_campaign_*`) and canonical content tables (`dungeoncrawler_content_*`).

Primary action entry point:

- `POST /api/game/{campaign_id}/action`

Legacy combat mutation endpoints under `/api/combat/*` are non-canonical support surfaces; player action flow is coordinator-driven.

### Level 1 Fighter rule reconciliation

Level 1 Fighter creation derives initial proficiencies, automatic class
features, and the Acrobatics/Athletics class skill through the canonical
character completion boundary. Existing level 1 Fighters can be inspected
without writes and reconciled through the actor command authority:

```bash
cd /var/www/html/dungeoncrawler
./vendor/bin/drush --root=web \
  --uri=https://dungeoncrawler.forseti.life \
  php:script web/modules/custom/dungeoncrawler_content/scripts/reconcile-level-one-fighters.php
```

Dry-run mode is the default. Apply mode requires an administrator and an
explicit JSON choice map for any row missing its class skill choice:

```bash
APPLY_LEVEL_ONE_FIGHTER_RECONCILIATION=1 \
FIGHTER_CLASS_SKILL_CHOICES='{"123":"athletics"}' \
./vendor/bin/drush --user=1 --root=web \
  --uri=https://dungeoncrawler.forseti.life \
  php:script web/modules/custom/dungeoncrawler_content/scripts/reconcile-level-one-fighters.php
```

The utility does not infer player choices and does not write directly to
`dc_campaign_characters`; each apply uses `actor.build.apply_choices`.

### Native H3 Location and Layer Edges

The public `/world` storyline globe aggregates published district origins
at H3 R5-R13. R14 switches the same layer to a placed-object anchor heatmap
from published compiled district placements. Each instance counts once per
district at its anchor, regardless of footprint size; positions are projected
through the canonical native H3 world-plane helper, not stale embedded indexes.
World/level filters, legend, hover, selection details and Highest density all
use object counts at R14. Details expose family totals, not object snapshots.
Zero-object cells stay gray. No extra control or overlay layer is added.
The R14 summary explicitly reports dataset-wide objects missing a geographic
origin; these are not assigned invented coordinates or silently counted as mapped.
The API supplies R0-R15 inventory; the coverage table shows only the currently
selected H3 resolution and replaces its row when that selection changes.
It lists global cell totals from native libh3, distinct
directly stored cells, represented cells and cell-count coverage percentage.
Represented cells include deduplicated parents of finer stored cells, never
invented children of coarser cells. Coverage is database-wide across worlds,
levels and campaign copies, independent of visualization filters. Invalid or
misclassified stored indexes are explicitly excluded and reported. A represented
coarse cell means some data exists within it, not full terrain or exact area coverage.
Its single polygon layer uses native H3 boundaries: the API
preserves counterclockwise GeoJSON rings, and the Globe.gl adapter reverses
them for D3's clockwise spherical convention. Gray means no storyline entry;
only positive selected-world/level counts are blue. No polar display markers
or globe-sized polygon extrusions are used. One noninteractive perimeter
layer draws the same boundaries at a scale-safe altitude, rather than using
Globe.gl's fixed-height strokes above the camera at fine zoom.

Rendering order is World -> available Level -> H3 feature projection ->
replace the polygon and perimeter layers -> update counts, legend and details.
Defaults are Forseti, Level 0 and R7; initial highest-density framing selects
numeric zoom 8 for the current R7 hotspot. World/Level/H3 changes redraw from
the one fetched payload without page reloads or moving the camera. Zoom 1-16
changes only camera altitude; wheel zoom synchronizes its nearest number.
Highest density uses the current filters and fits the native hex, updating
zoom without changing H3 resolution. The console prints the version on every
initialization and logs both layer counts and the current render state.

North Pole and Absalom published districts have gold pin/label annotations
at their stored origins, filtered by world and level. Districts of the same
family within one selected-resolution H3 cell share a badge; hover the badge
for the individual names. This noninteractive annotation layer does not change
storyline counts or geographic placement.

Focused globe checks:
`./vendor/bin/phpunit tests/src/Unit/Controller/WorldControllerDensityTest.php`
and `WORLD_GLOBE_URL=https://dungeoncrawler.forseti.life/world node --test tests/browser/world-storyline-globe.test.cjs`.
The opt-in browser test checks rendered pixels, native-cell picking, resolution
replacement, level filtering, numeric zoom, polar coverage and console errors.

Every map-placed campaign object is keyed by campaign/world, signed level, and
H3 R14 cell. Room IDs and local q/r values are projections used for content and
rendering, not movement identity. Runtime streaming remains an actor-centered
R11 chunk plus its actual neighboring chunks.

Cross-layer stairs are explicit connector edges. A connector maps one
level-qualified H3 endpoint to another, so source A and destination B may be
the same H3 cell or native neighbors on adjacent signed levels. Horizontal
travel between districts uses native H3 adjacency on the same world/level:
no special connector or shared map context is required. Terrain and occupancy
still govern passability. On the horizontal route planner, adjacent cells whose
elevation differs by more than 5 ft form a blocked elevation border; movement
cost is base `hex_distance * 5` ft plus terrain surcharge. Inter-district
connectors authorize level changes only.
The connector owner checks both endpoints belong to the declared districts
and world/level before saving or copying the edge. Campaign copying never
shifts a district to conceal an invalid connector. Elevation identifies when
a stair threshold is crossed;
the connector supplies the exact target world, level, H3, direction, state, and
passability. The destination chunk neighborhood is then loaded around B.
Neither transition nor occupancy may be authorized from a destination room.

Published district copies use a bounded, deterministic storage namespace
containing the native R10 prefix and a digest of campaign/world/signed-level/
source identity. The digest names the copy; it is not a payload checksum or
publication-validation gate. Surface and cave copies may share exactly the
same native H3 cells without sharing mutable campaign rows or H3 storage.
All callers use `PublishedDistrictCopyService::runtimeDistrictId()`; native
movement remains authoritative on `(campaign, world, level, H3)`.
Client perception is equally level-qualified: sight, hearing, and scent keys
from one signed level are never projected onto another viewed level. An actor
whose H14 is canonically shared across levels remains visible in the matching
cell on each active level, while only that shared cell receives current sight
on the actor's off-level projection.
Gameplay LOS is client-owned and limited to 100 feet (20 H14 steps). Movement
animates each contiguous level path in one continuous token motion while the
camera follows the token's rendered position; authoritative LOS is recalculated
once after movement instead of during intermediate animation frames.
LOS origins and exploration history are strictly level-qualified. Shared H14
tokens can remain visible while another level is viewed, but that projection
does not become a LOS origin or discover cells on the viewed level. The
browser exploration store is split directly by viewer and signed level
(`dc:explored-h14:<viewer>:level:<level>`), with no shared cross-level keyspace.
Manual upper/lower-level viewing swaps only the rendered scene. It preserves
the current camera transform, actor entity, token instance, and logical
placement. This avoids both a new `fit_bounds` viewport and actor rehydration,
so a shared H14 view change cannot move the player on screen.
The copy also initializes published room items through the existing inventory
owner, including adjacent districts, before play can consume the room.

`tests/district_connector_h3_adjacency_test.php` audits live inter-district
edges and their copy packages. Use `REPAIR_DISTRICT_H3=1` for a rollback-only
rebuild of their derived cells from the published district origins through
`DungeonEditorService`; add `APPLY_DISTRICT_H3=1` to persist a verified repair.
Horizontal room-link records do not confer H3 adjacency or permit jumping
across empty space. This repair does not reposition authored rooms.
`tests/native_district_boundary_movement_test.php` verifies connector-free
movement across district/context boundaries, world/level isolation, and terrain
passability using rollback-only native cells.

Client/server resynchronization is visible in the shared map/chat waiting
status and shell sync banner, including action retries and delayed actor/event
updates. Sync notices take priority over ordinary loading, remain until the
owning state/read recovers, and name the server dependency without treating
transient recovery as a gameplay error. Authoritative state failures still
retain their normal degraded/read-only protections; event-stream recovery does
not falsely clear a state-sync failure.

Actor dialogue projects authored identity and biography from the canonical
campaign actor, while psychology retains attitude, personality and memory.
Role-scoped quest context matches nested objective identities independently of
broker ownership or quest-row location, uses tracked phase/visibility, and
remembers completed handoffs without making them offerable again. Current
canonical facts follow fallible transcript history in both room and private
NPC prompts. Linked assignments do not receive generic hiring/lead grounding;
reading this context never restarts quests or grants rewards.

### Marching and Camping

Actor Roster links to the campaign's setup-only **Playersetup** dungeon at
`/campaign/{campaign_id}/player-setup?room=camping` (or `room=marching`).
Players select party and eligible escort actors, choose hexes and facing, and
assign sleeping/watch duties in the campsite. Both rooms must be saved with
the same participants before resting. Required party changes invalidate old
layouts until corrected. These planning pages do not move live actors,
advance time, or spend resources.

`PlayerSetupService` owns validation and revision-checked, campaign-scoped
persistence. Encounter producers explicitly opt in with the runtime room's
`gameplay_state.player_setup_mode` set to `camping` or `marching`. Both hostile
combat and room-scene bootstrap use the same saved-position consumer and the
existing canonical placement helper, retaining the setup revision, duties and
marching order in encounter context. The destination must contain every saved
hex and participant without collisions; incompatible setups fail explicitly,
never auto-fit or silently drop actors. Ordinary rooms are not repositioned.

### Character Setup Assistant

`/charactersetup` uses a left-hand step/quicklink sidebar and a larger right
workspace, with the Character Creation GM above the structured editor. Native
Drupal AJAX refreshes only the editor, preserving the conversation, composer,
and viewport. Unsaved fields still protect manual navigation, but the GM can
overwrite them without a save/discard or conflict-resolution prompt. It waits
for an in-flight native form request before taking over and refreshes the form
after saving while preserving conversation, composer, and current step.

The character-specific `character_creation` surface runs on the shared Editor
GM harness. Registered tools inspect the canonical draft/reference, validate,
explain findings, plan patches, and apply authoritative patches. Valid changes
requested in conversation are saved immediately, including serial task queues;
there is no separate approval button. Choices appear as a vertical numbered
list, and players can revise saved choices later. Direct planning/reference
calls and dry runs remain read-only. GM tools never finalize characters or
modify campaign runtime characters.

GM writes lock the canonical character, validate the requested patch against
its latest state, and save through the same atomic native authority. An older
inspected revision is retained for audit rather than presented as a conflict;
requested fields win and unrelated newer saved fields remain intact.

Every creation save, manual or by the GM, is committed by the actor command
authority, which validates the result against the actor contract and records
revision history. The GM also has `inspect_actor`, `plan_actor_changes` and
`apply_actor_changes` for typed actor commands.

Catalog lookups are owned by the shared `ActorCatalogService`, which actor
validation also uses to resolve exact local references (see
`docs/ACTOR_AUTHORITY.md`).

`search_character_catalog` provides bounded, paginated local discovery, and
`get_character_catalog_entry` reads complete stored ancestry, heritage,
background, class, feat, spell, equipment, and familiar-ability records. These
tools reuse the wizard's catalogs and existing feat/spell services, never web
lookups or a separate dataset. `get_character_creation_reference` can include
the native option-card descriptions/facts with `include_descriptions=true`,
optionally restricted to one `step`, including candidate conditional choices.
Catalog membership is not eligibility; native validation still decides what
can be selected. Missing or partial descriptions remain explicit.

The GM follows the native wizard's step order and conditional decision points.
Its revision-bound `process_flow` is projected from the same eight-step native
validation report on every inspection and save, so manual edits, revisits, and
reloads cannot leave a separate agent cursor behind. Existing campaign-runtime
process-flow stores and the LangGraph actor-testing runner do not own creation
state; no campaign or second character object is created for this conversation.

Character validation is owned by the existing validation subsystem:
`StateValidationService::validateCharacterDraft()` delegates to
`CharacterCreationValidationService`. The eight-step rules, conditional catalog
choices, required values, lengths, and selection constraints were moved out of
the form into this single core. Inspection uses an independent
`CharacterCreationInput`, without building or processing Drupal forms or relying
on their session/error state. The manual editor delegates its findings to this
same validator; it owns access/revision transport checks, not character rules.
Missing choices remain visible; invalid populated choices block their proposed
changes. Explicit final submission checks every step.

Manual saves and GM patches still share the existing pure step projection and
canonical form save authority for spell, feat, familiar, skill, equipment,
identity, ability/combat, and wizard mirrors. Writes use an atomic version
condition. After every GM save, the persisted character is revalidated and the
response includes actionable next steps, or final-review guidance when ready.
All choices remain editable.

The actor and character are the same canonical object. The shared
`validate_draft` and `explain_validation_findings` tools expose creation-profile
findings and a player-review checklist derived from those findings, not a
separate completeness model. Native choices include exact/distinct boost
constraints. `get_character_creation_reference` accepts a read-only candidate
patch to inspect ancestry/background/class-dependent choices before proposing
them; no actor copy or approval is created by that inspection.

New conversations use shared Editor GM chat sessions keyed by character ID.
Existing `wizard.gm_chat` history remains visible and available as legacy
context; no duplicate transcript writes are made. Legacy step URLs redirect to
the workspace. The old custom `/api/character/gm-chat` transport is retired;
the shared endpoint is `/api/character/creation/{draft_id}/gm`.

Ability boost validation uses only the interactive selector, not compact score
previews. Selection and submission share the server-provided boost limit, and
submission waits for any in-flight selection validation. Revisiting an earlier
step preserves unlocked progress. Reaching Step 8 opens review; only submitting
Step 8 finalizes creation, with pending feature selections still blocking it.

### Campaign Creation Sources

`/campaigns/create` supports two distinct starting sources:

- **Theme** procedurally generates a new campaign from the selected setting style.
- **Published dungeon** instantiates the selected current canonical dungeon version with its authored rooms, objects, and connections.

Published districts use a dedicated trusted-copy path. District publication
creates a `dungeoncrawler_content_district_copy_packages` row containing the
launch-ready room, H3, object, and map payload. Campaign initialization copies
that trusted payload without recompiling, revalidating, regenerating assets, or
rebuilding a graph. The selected player actor and mutable campaign/storyline
state are added separately.

## 1A. Hexmap UI API Ownership Contract

Hexmap V2 panels must map directly to authoritative read/write API families.

| UI surface | Read authority | Mutation authority |
|---|---|---|
| Map canvas / token positions | `/api/map/visual-state` bootstrap + `/api/game/{campaign_id}/state` snapshot + `/api/game/{campaign_id}/events` movement stream | canonical room/combat movement routes |
| Action Rail | `/api/map/visual-state`, `/api/game/{campaign_id}/state`, `/api/character/{character_id}/actions` | `/api/game/{campaign_id}/action`, `/api/character/{character_id}/cast-spell` |
| Combat HUD / initiative | `/api/game/{campaign_id}/state`, `/api/game/{campaign_id}/events` | `/api/game/{campaign_id}/action` |
| Character sheet | `/api/character/{character_id}/state`, `/api/campaign/{campaign_id}/relationships/matrix` | character-specific mutation endpoints |
| Inventory | `/api/inventory/{owner_type}/{owner_id}` | `/api/inventory/{owner_type}/{owner_id}/item/{item_instance_id}/location` and inventory mutation routes |
| Room chat / channels | `/api/campaign/{campaign_id}/room/{room_id}/chat`, `/channels...`, session chat APIs | same family |
| Room view | `/api/campaign/{campaign_id}/room/{room_id}/view-image` | none |
| Merchant | `/api/campaign/{campaign_id}/room/{room_id}/merchant/{merchant_ref}` and `/search` | `/transaction` |
| Quest journal | `/api/campaign/{campaign_id}/character/{character_id}/quest-journal` or `/api/campaign/{campaign_id}/quest-journal` | quest lifecycle routes |

Rules:

- No panel may null out or replace API-owned actor identity with panel-local shell state.
- Local selection/highlight state may refine presentation, but not canonical legality, turn owner, or actor identity.
- If a panel cannot name its read authority and mutation authority, its state ownership is incomplete.

## 2. Subsystem Map (Current)

| Subsystem | Core services/controllers | Responsibility |
|---|---|---|
| Gameplay Orchestration | `GameCoordinatorService`, `EncounterPhaseHandler`, `GameCoordinatorController` | Canonical action routing, turn/phase flow, room transition handling |
| Combat & Encounter Engine | `CombatEngine`, `ActionProcessor`, `RulesEngine`, `HPManager`, `ConditionManager`, `ReactionHandler`, `CombatApiController` | PF2e encounter lifecycle, action resolution, conditions, initiative, combat state |
| Chat, Session & Narration | `RoomChatService`, `ChatSessionManager`, `ChatChannelManager`, `NarrationEngine`, `AiGmService`, `RoomChatController`, `ChatSessionController` | Room dialogue, session hierarchy, narration/event feed |
| Content Generation | `CampaignInitializationService`, `DungeonGeneratorService`, `RoomGeneratorService`, `MapGeneratorService`, `EntityPlacerService`, `EncounterGeneratorService` | Dungeon/room/entity generation and campaign materialization |
| Geographic District Generation | `DistrictGenerationCoordinator`, `DistrictProfileRegistry`, `DistrictJobLedger`, `DistrictSurfaceCompiler`, `DistrictGenerationPublishAdapter` | Read-only generation preview/readiness, durable job receipts, profile-scoped district compilation and publication through the dungeon editor authority |
| Geographic Region and Elevation | `GeographicRegionResolver`, `DistrictElevationService`, `ElevationJobProcessor`, `DistrictElevationQueueWorker` | H8 region metadata resolution; cached R14 elevation sampling, jobs and readiness inputs for district generation |
| Quest & Storyline | `StorylineQuestLifecycleService`, `QuestGeneratorService`, `QuestTrackerService`, `QuestValidatorService`, `QuestTouchpointService`, `StorylineGenerationService`, `StorylineRealizationService`, `StorylineManagerService` | Quest lifecycle, storyline creation/activation/journals, contract validation |
| Character & Progression | `CharacterManager`, `CharacterStateService`, `CharacterLevelingService`, `CharacterCreationGmService`, character controllers/forms | Character creation, progression, runtime character state |
| Inventory & Equipment | `InventoryManagementService`, `ContainerManagementService`, `GameObjectInventoryService`, `EquipmentCatalogService`, inventory APIs | Item/container management and equipment interactions |
| NPC / Institutions / Psychology | `NpcService`, `NpcSheetGenerationService`, `NpcPsychologyService`, institution services | NPC generation/runtime data, psychology, campaign institutions/factions |
| Validation & Contract Enforcement | `StateValidationService`, `ImpactContractService`, validator/report controllers | Hard validation of canonical content contracts and runtime consistency |
| Generated Assets & Media | image generation services + generated image controllers | Portraits, room/terrain/sprite image generation and retrieval |

## 2A. Generator-to-Validator Mapping (Authoritative)

Use this as the canonical pairing when touching generation code.

| Generator / generation policy | Validator equivalent | Notes |
|---|---|---|
| `StorylineGenerationService` | `StorylineManagerService::validateStorylineEndToEndContract()` + generated-bundle contract stages | Also enforces objective/task/entity/generated-outline checks before persistence. |
| `QuestGeneratorService` | `QuestDestinationValidatorService` + `ObjectiveTypeService::assertObjectivePhases()` + `StateValidationService::validateQuestSummary()` | Quest template/runtime contract enforcement. |
| District surface generation | `DistrictSurfaceCompiler` checks plus `DistrictGenerationCoordinator` readiness/preview | `DistrictCompileValidationService` exists in this checkout but is not registered or referenced by callers; do not treat it as an active generation gate. Publication remains delegated through `DistrictGenerationPublishAdapter`. |
| `DungeonGeneratorService` | Internal `validateContext()` + `DungeonLayoutProfileResolver::validateContext()` + downstream room/schema validations | Delegates room-level structural validation to `RoomGeneratorService`. |
| `RoomGeneratorService` | `SchemaLoader::validate('room', ...)` | Room payload schema validation (warning-path today). |
| `MapGeneratorService` | `StateValidationService::validateNavigationReceipt()` + connector parity assertions | Navigation persistence contract enforcement. |
| `NpcSheetGenerationService` | `StateValidationService::validateNpcSheet()` | Hard contract gate before sheet persistence. |
| `GmRealityCheckGenerationService` | `GmRealityCheckPolicyAdapter` (`validateRoleBoundary`, `validateActionResources`) | GM output/action safety validation boundary. |
| `ConnectorGenerationPolicy` | Canonical connector contract enforced by `ConnectorDefinitionService` | Normalizes raw generation edges to canonical connector shape. |
| `GmGenerationPolicy` | GM cache-first orchestration contract via `GmTurnCoordinatorService` | Controls cache-hit/miss/generation handoff semantics. |
| `EncounterGeneratorService` | No dedicated validator service (budget/threat logic is internal) | Consider adding explicit contract validator if behavior expands. |
| `FactionGenerationService` | No dedicated validator service (institution normalization/registry guards) | Uses normalization + manifest persistence contracts. |
| `CharacterPortraitGenerationService` / `SpriteGenerationService` / `TerrainImageGenerationService` | No dedicated validator service (provider/repository contract checks) | Runtime correctness is currently integration + persistence based. |
| `ImageGenerationIntegrationService` / `GeminiImageGenerationService` / `VertexImageGenerationService` | No dedicated validator service (provider readiness + API contract checks) | Effective provider is chosen by integration status. |
| `NameGeneratorService` / `CampaignNameGeneratorService` / `NumberGenerationService` / `TerrainGeneratorService` | No dedicated validator service | Deterministic utility generators without schema validators. |
| Encounter content selection | `CanonicalDefinitionService` + `EncounterGeneratorService` | R6 removed `ContentGenerator`; encounter population consumes published canonical creature/item definitions only. |
| `DungeonGenerationEngine` | Deprecated legacy service | Replaced by `DungeonGeneratorService`. |

### Actor Psychology Invocation Summary

The actor psychology subsystem is invoked in two canonical gameplay lanes:

- **Dialogue lane** (room chat + NPC replies): `ExplorationPhaseHandler` (room entry) and `MapGeneratorService` bootstrap room NPC profiles, while `RoomChatService` builds NPC prompt context from `NpcPsychologyService::buildUnifiedActorContext()` (via `buildNpcContextForPrompt()`), injects canonical actor action-availability envelope context, and records post-dialogue state shifts via `recordInnerMonologue()`.
- **Next-action lane** (encounter AI decisions): `EncounterActorContextBuilder` consumes the same `NpcPsychologyService::buildUnifiedActorContext()` path to inject `current_actor_profile` + `npc_psychology` into action context, with `EncounterPhaseHandler` retaining compatibility wrappers.
- **Unified decision envelope convergence (2026-07-23):** action decisions now emit `actor_decision_v1` (`tool=action`) from `EncounterAiIntegrationService` using `ActorDecisionContractService`, and chat dialogue payloads emit `actor_decision_v1` (`tool=chat`) through `RoomChatService` contract assembly.
- **Conformance refresh (2026-07-08):** recent RoomChatController facade decomposition and stream/result boundary extraction did not change actor-psychology invocation authority; invocation remains service-owned (`RoomChatService`, `EncounterActorContextBuilder` via `EncounterPhaseHandler`) and server-authoritative.

### Actor Psychology Subsystem Component Breakdown (2026-07-20)

| Component | Primary responsibility | Key implementation surface |
|---|---|---|
| Room-entry bootstrap | Ensure active-room NPCs have runtime psychology profiles before first dialogue turn (Hexmap launch itself does not bootstrap; `ensure_npc_psychology_ms` stays 0) | `ExplorationPhaseHandler` room entry → `RoomChatService::ensureNpcProfiles()` |
| Generation-time bootstrap | Ensure newly generated room NPCs are psychology-backed at creation time | `MapGeneratorService` Step 10b (`ensureRoomNpcProfiles`) |
| Profile authority + persistence | Own canonical profile lifecycle, attitude history, and inner-monologue persistence | `NpcPsychologyService`, `dc_psychology` |
| Dialogue context assembly | Build bounded prompt-ready NPC psychology + sheet context from the canonical unified actor context envelope plus canonical action-availability envelope | `NpcPsychologyService::buildUnifiedActorContext()` / `buildNpcContextForPrompt()`, `ActorActionAvailabilityService::resolveEncounterAvailability()` |
| Dialogue orchestration | Invoke psychology context for direct reply/interjection flows and persist post-response thought updates | `RoomChatService*Trait` methods (`buildNpcContextForPrompt`, `recordInnerMonologue`) |
| Encounter decision context | Build structured + narrative psychology payloads for NPC next-action recommendations from the same canonical actor context envelope | `NpcPsychologyService::buildUnifiedActorContext()` consumed by `EncounterActorContextBuilder` (via `EncounterPhaseHandler` wrappers) |
| Encounter AI boundary | Enforce handoff of psychology fields into model/provider payload contract | `AiConversationEncounterAiProvider` (`current_actor_profile`, `npc_psychology`) |
| Unified actor decision contract | Canonical action/chat decision envelope mapping + shared action-contract hash normalization | `ActorDecisionContractService`, `ActorDecisionValidatorService` |

### Hostility, Aggression, and Combat Entry Framework (2026-08-20)

The runtime uses **three separate layers**. They should not be conflated:

| Layer | What it decides | Canonical surfaces | How to tune it |
|---|---|---|---|
| **1. Baseline actor disposition / psychology** | Who this actor generally is: attitude, personality axes, goals, fears, motivation, memory | `NpcPsychologyService`, `ActorDispositionService`, `DispositionAuthorityContract`, `dc_psychology`, disposition state/event stores | Adjust canonical attitude labels/scores in `DispositionAuthorityContract`; adjust personality/profile generation and update behavior in `NpcPsychologyService`; adjust durable trigger deltas in `DispositionTriggerCatalog` / `DispositionTriggerService` |
| **2. Effective source→target disposition resolver** | How actor A currently feels about actor B in context | `DispositionResolverService`, `DispositionSceneContextService`, relationship-attitude service, institution score assembler | Adjust factor set and factor weights in `DispositionResolverService`; adjust situational inputs such as `threat_level`, coercion, recent harm/help in `DispositionSceneContextService`; adjust relationship/institution inputs in their respective services |
| **3. Aggression / combat-entry policy** | Whether hostility escalates into combat right now | `AggressionPolicyService`, `CombatEntryService`, `GmOrchestrationBrokerService` | Adjust combat-entry thresholds and hostility-pressure formula in `AggressionPolicyService`; adjust policy input sourcing/defaults in `GmOrchestrationBrokerService`; adjust final blocking/persistence behavior in `CombatEntryService` |

#### Layer 1 — Baseline actor disposition / psychology

- **Canonical hostility label:** `DispositionAuthorityContract::LABEL_HOSTILE`
- **Canonical hostile score mapping:** `DispositionAuthorityContract::attitudeToScore('hostile') => -100`
- **Canonical hostile threshold helper:** `DispositionAuthorityContract::HOSTILE_SCORE_THRESHOLD` (`<= -70`)

This layer is where the actor's **long-lived social baseline** lives:

- personality axes (`boldness`, `honesty`, `empathy`, `discipline`, `cunning`, `motivation`)
- motivations / fears / bonds / goals
- attitude history
- inner monologue memory
- durable disposition shifts from domain events

**Primary adjustment points**

- `src/Service/DispositionAuthorityContract.php`
  - change label-to-score mapping
  - change hostile threshold
- `src/Service/NpcPsychologyService.php`
  - change default axes, profile generation, monologue-based attitude updates
  - change room bootstrap/default role behavior
- `src/Service/DispositionTriggerCatalog.php` and `src/Service/DispositionTriggerService.php`
  - add/remove event types that mutate disposition
  - adjust actor/relationship deltas
  - adjust repeat-window damping / idempotency policy

#### Layer 2 — Effective source→target disposition resolver

This layer answers: **"Given the actor's baseline, relationships, and scene context, how hostile is actor A toward target B right now?"**

`DispositionResolverService` currently combines:

- actor baseline score
- relationship edge score
- situational score
- institution score
- recent harm score
- recent help score
- coercion score
- recent impulse score

It also emits policy-facing fields such as:

- `effective_disposition_score`
- `effective_disposition_label`
- `policy_flags.hostile`
- `policy_flags.attack_authorized_candidate`

**Primary adjustment points**

- `src/Service/DispositionResolverService.php`
  - add/remove factors in the resolver equation
  - adjust factor weights
  - adjust confidence logic
- `src/Service/DispositionSceneContextService.php`
  - change how `threat_level` maps to situational pressure
  - change how recent harm/help/coercion/impulse are normalized
- relationship / institution services
  - change upstream edge scores or institution adjustments that feed the resolver

**Important boundary:** `policy_flags.hostile` and `attack_authorized_candidate` are **not combat entry authority**. They are inputs/signals for the combat-entry layer.

#### Layer 3 — Aggression / combat-entry policy

This layer answers: **"Even if hostility exists, are we authorized to start combat now?"**

`GmOrchestrationBrokerService::buildCombatPolicyInput()` assembles the canonical policy input from:

- actor attitude / actor score
- most hostile relationship edge toward the selected targets
- fear score
- aggression bias score
- recent harm score
- recent help score
- aggression signal
- threat level
- explicit attack declaration
- valid target ids
- prior aggression state

`AggressionPolicyService::evaluateAggressionState()` then computes **hostility pressure**:

```text
(0.35 * actor_score)
+ (0.35 * relationship_score)
+ (0.15 * aggression_bias_score)
+ (0.25 * recent_harm_score)
- (0.20 * recent_help_score)
- (0.10 * fear_score)
+ (0.20 * threat_score)
```

Combat entry is currently authorized only when one of these gates passes:

1. `hostility_pressure <= -65`
2. `hostility_pressure <= -40` **and** (`explicit_attack_declared` **or** current state is `threatened|hostile|engaged`)
3. `explicit_attack_declared` **and** `hostility_pressure <= -20` **and** `threat_score >= 25`

Then `CombatEntryService` applies final blockers, especially:

- `no_valid_targets`
- no resolved enemy entities
- encounter start failure from runtime coordinator

**Primary adjustment points**

- `src/Service/AggressionPolicyService.php`
  - adjust hostility-pressure weights
  - add/remove input variables
  - change escalation-state defaults
  - change authorization thresholds
  - change `threat_level -> threat_score`
- `src/Service/GmOrchestrationBrokerService.php`
  - change how policy inputs are inferred/defaulted
  - change how explicit attack and aggression signals are derived from canonical actions
  - change which relationship edge becomes canonical input
- `src/Service/CombatEntryService.php`
  - change final block/enter behavior, summary persistence, and state transitions

#### Is the framework clear enough to adjust?

**Mostly yes, with one caveat.**

The framework is reasonably clear for tuning because each layer has a dominant service:

- baseline disposition / psychology → `NpcPsychologyService` + disposition stores/contracts
- target-specific hostility resolution → `DispositionResolverService`
- combat authorization → `AggressionPolicyService`

The main caveat is that **some inputs are assembled outside the policy service**, especially in `GmOrchestrationBrokerService`. So if combat behavior feels wrong, the fix may belong in:

1. the **source data** (baseline disposition / relationship / scene context),
2. the **resolver weights**, or
3. the **combat-entry policy thresholds**.

Use this rule of thumb:

- **Actor is too hateful in all contexts** → adjust **Layer 1**
- **Actor is only too hateful toward specific targets or scenes** → adjust **Layer 2**
- **Actor feels hateful but starts combat too easily / too rarely** → adjust **Layer 3**

#### Recommended maintenance rule

When changing this subsystem, preserve the separation:

- **Layer 1** may decide who an actor is.
- **Layer 2** may decide how that actor currently feels about a target.
- **Layer 3** alone should decide whether that hostility becomes combat.

See subsystem docs for full invocation points and context payload details:

- `CHAT_AND_NARRATION_ARCHITECTURE.md`
- `COMBAT_ENGINE_ARCHITECTURE.md`

## 3. Runtime Data Authority

| Concern | Authoritative surface |
|---|---|
| Campaign runtime state | `dc_campaigns`, `dc_campaign_dungeons`, `dc_campaign_rooms`, `dc_campaign_characters`, `dc_campaign_quests` |
| Canonical content library | `dungeoncrawler_content_registry`, `dungeoncrawler_content_rooms`, `dungeoncrawler_content_dungeons`, quest template/content tables |
| Storyline templates/contracts | `dungeoncrawler_content_quest_templates` and related storyline tables |
| Encounter persistence | combat encounter tables used by `CombatEncounterStore` |

Reference JSON/template files are input/reconciliation artifacts. Runtime contracts are enforced from database-backed canonical surfaces.

## 3A. Placement Resolution Contract (Humanoids)

- **Active placement resolution:** H3 **resolution 14**.
- **Authoritative actor field:** `dc_campaign_characters.position_h3` (stores res14 H3 index).
- **Authoritative runtime payload field:** `placement.h3_index_res14`.
- presentation q/r in `placement.hex` is derived from canonical H3 for canvas rendering, never placement authority.
- **Deterministic startup default:** if a humanoid (PC/NPC/follower) has no valid placement, assign an unused canonical res14 cell in `tavern_entrance`.

## 3B. Validation Subsystems (Do Not Conflate)

The module has two separate validation subsystems with different responsibilities:

| Subsystem | Scope | Core entry points | What it validates | What it must NOT do |
|---|---|---|---|---|
| Campaign Runtime Quest-State Validation | Live campaign progression in `dc_campaign_*` | `POST /api/campaign/{campaign_id}/quest-touchpoints` → `QuestTrackerController::ingestTouchpoint()` → `QuestTouchpointService` / `QuestTrackerService` | Touchpoint-to-objective mapping, ambiguity confirmation flow, objective progress mutation, runtime quest state transitions | Validate canonical template/storyline structure |
| Canonical Library Validator | Canonical storyline/quest library structure and contracts | `StorylineManagerService::validateStorylineEndToEndContract()` and Storyline Explorer diagnostics | Storyline schema/cross-reference integrity, objective control-chain contract, canonical entity linkage contracts, narrative chronology, conflict lifecycles, foreshadowing targets, and relationship continuity | Mutate or advance live campaign quest state |

Rule: runtime campaign issues are diagnosed in the runtime touchpoint/tracker path; canonical template integrity issues are diagnosed in the storyline/canonical validator path.
Runtime quest lifecycle contract: touchpoints never auto-start offered quests; explicit `/api/campaign/{campaign_id}/quests/{quest_id}/start` is required before objective progress can mutate that quest.

### Storyline narrative analysis

`StorylineManagerService::analyzeStorylineNarrative()` is the single analysis
core. The end-to-end validator always invokes it as the `narrative_analysis`
stage; the Storyline Builder and GM context consume that returned result rather
than reimplementing graph or conflict rules in the browser. Optional authored
annotations live in `metadata.storyline_analysis` using
`storyline-narrative-authoring-v1`:

- `scene_annotations[scene_id]` stores central conflict, dramatic function,
  themes, actor appearances, forward foreshadowing, and ordered relationship
  score changes.
- `conflicts[]` stores stable conflict IDs, actors, introduction/escalation/
  resolution scene references, and active/resolved/intentional-open status.
- Analysis returns `storyline-narrative-analysis-v1` timeline, graph, metrics,
  relationship state, and field-linked findings. Errors block canonical
  publication; warnings expose unresolved or incomplete dramatic structure.
- Draft create/read/save/validate and GM-assistant routes require
  `edit canonical dungeoncrawler storylines`; publication separately requires
  `publish canonical dungeoncrawler storylines`.
- Draft saves use expected-revision CAS. Publication validates the exact saved
  revision, rejects repeated publication, server-stamps authorship, and stores
  a receipt containing draft/canonical hashes and canonical template identity.
- `/storylines` distinguishes working drafts from published stories. Published
  authoring snapshots remain available in history, not as duplicate draft cards.
  All users with storyline-edit permission share working drafts and their full
  revision history, with the saving editor attributed on each revision. The
  legacy revision table's `owner_uid` column records that revision's updater;
  the draft row's `owner_uid` remains its original creator. Create Draft reuses
  an existing shared working draft for that published storyline. Historical
  revisions can be restored as a new revision with optimistic conflict checks.
  Publishing remains separately permissioned; archiving and deleting drafts
  retain creator-only restrictions. Explicit duplication still produces a new
  identity, but ordinary collaborative saves never create personal copies.
- Natural-language GM reviews remain read-only. Explicitly requested draft
  edits run through the native revision-safe plan/apply flow; canonical
  publication remains a separate, permissioned action.
- `storyline_authoring_draft.schema.json` is the shared UI/GM authoring
  contract. The GM uses revision-bound `set`, `append`, `replace`, `patch`,
  `remove`, and `move` operations. ID-matched patches edit only supplied row
  fields, preserving the rest and validating the merged draft. Approved
  batches are idempotent through durable
  operation receipts and still persist only through
  `StorylineAuthoringDraftService::saveDraft()`.
- Storyline ID generation and assignment are system responsibilities:
  inspect the current revision, reuse grounded existing identities, allocate
  identities only for newly appended objects, resolve references, validate,
  then save with CAS and an idempotency receipt. Renames keep their existing
  IDs. Allocating a draft ID does not create a canonical asset or runtime
  placement. A new standalone storyline receives its ID from its native
  draft UUID immediately; title changes do not change that ID.
- New append rows may omit the `server_generated_fields` in the collection
  contract. The draft authority allocates deterministic, draft-scoped IDs,
  avoids collisions with existing and same-batch IDs, and returns
  `allocated_ids` with the plan and saved receipt. To connect new objects in
  one batch, the GM gives appends internal `key` values and uses
  `{"$draft_ref":"guide.actor_id"}` in reference fields; forward links are
  resolved before schema validation. Unknown, cyclic, or non-identity
  references fail explicitly. Batch keys are not persisted.
- The same identity workflow and evidence-backed room/site binding plan
  reach both intent selection and final response synthesis. Questions may
  request genuine creative choices using names, never internal IDs, slugs,
  UUIDs, or batch keys. Such technical prompts are rejected before intent
  execution and at the final response boundary, not rewritten or retried.
- The Storyline GM directly reuses the canonical catalog, room/dungeon
  discovery, editor-routing, draft-validation, and finding-explanation tools.
  Linked actors, items, rooms, and dungeons remain owned by their existing
  editors; the storyline surface discovers and routes to those authorities
  rather than duplicating their creation or publication functions.
- Storyline conversations use the draft's existing `missing_content`,
  validation errors, and validation warnings as one ordered question-response
  session. Premise comes first, then description, followed by the remaining
  minimum-content items, errors, and warnings. The agent asks one current
  question while the UI keeps the complete worklist and exact findings in a
  collapsed summary. One question may apply up to ten compact operations per
  checkpoint; a plan can contain up to 64 checkpoints. Larger generated work continues automatically in additional
  checkpoints instead of asking another question. A plain-language answer to an
  active title, premise, description, player-hook, or ending question is saved
  immediately; users do not need to repeat it with "save" or "apply".
  The latest 20 interactive messages remain in conversation context, while
  generated multi-step work is checkpointed and applied back to the same draft
  after each unit. "Apply as you go", "continue", and similar requests resume
  that checkpoint rather than creating or reviewing a separate draft.
- Storyline spatial authoring is district-based. A district groups reusable
  hex/room placements; storyline scenes reference rooms only after those rooms
  are placed in a declared district. Validation and GM guidance must not ask
  for a dungeon or treat a scene ID as a room location.
- New districts are selected on the World Editor as unused H3 R10 cells.
  Creating one links the selected storyline draft and opens the District
  Editor immediately. The fixed district footprint starts entirely as existing
  `wall` terrain; no stairs or elevation changes are created automatically.
- Linked-quest storyline mismatches use the existing remediation tools with
  `scope: quest_storyline_references`. Plans carry an exact quest version and
  row fingerprint; the canonical quest authority locks and checks the row
  before changing only its storyline references and contract metadata.
  Objectives, rewards, narrative, draft revisions, and campaign snapshots
  are preserved. A grounded follow-up such as "Apply it" executes that
  correction, not another review or an unrelated asset-generation pass.
- Canonical review uses `check_storyline_creation_readiness`. There is no
  separate writable review-completed flag. "Review and create" executes
  `publish_storyline_draft`; its persisted publication receipt is the final
  signoff. Publication checks the locked revision atomically, and retries
  replay its receipt instead of creating another publication.
- The storyline flowchart reuses the shared Mermaid and SVG pan/zoom
  framework library. It fits within the editor pane, supports zoom controls,
  wheel zoom, drag/keyboard panning, and refits when the pane changes size.

The authoring draft produces one `storyline-definition-v1` object before any
canonical write:

- chapter and scene IDs are authored independently from dungeon and room IDs;
  room bindings are explicit scene references, never positional matches;
- quest rows produce the canonical ordered quest list and explicit
  `unlocks_after`/`unlocks_to` graph (a linear graph is derived only when no
  graph edges were authored);
- actors become canonical contacts plus NPC asset references with explicit
  chapter, scene, location, dialogue, and knowledge metadata;
- dungeon, room, and item references retain their own canonical IDs and
  explicit chapter/scene/quest/actor/prerequisite associations;
- `prepareStorylineDefinition()` performs canonical normalization for preview
  and validation, while `saveTemplate()` remains the sole creation/update
  authority.

The Storyline Builder presents the grounded Game Master Agent as its primary
interface. Draft controls and the seven structured authoring, validation,
analysis, and canonical-object review stages remain directly below the GM
conversation for inspection and precise manual edits. Clear Storyline requests
apply immediately through the revision-safe draft authority; stage completion
is advisory and all stages remain editable.

The immediate authoring workflow, three-option clarification rule, revision
safety, and object ownership are defined in
[`STORYLINE_AUTHORING_PROCESS.md`](STORYLINE_AUTHORING_PROCESS.md).

Editor-embedded GM assistants share `EditorGmChatClient.js` for tool parsing
and rendering, request envelopes, transcripts, approval controls, and
Enter-to-send behavior. Their server requests still resolve through the
existing Editor GM harness and each surface's registered domain tools.
Character Creation uses the same harness and browser contracts, with its own
registered tools and the canonical wizard form as validation/save authority.

### Storyline roster character sheets

The Storyline GM exposes `inspect_storyline_actor_sheets` and
`build_storyline_actor_sheets`. An explicit whole-roster, role-driven selection
executes the build without asking for classes or pre-existing character drafts.
Omitting `actor_ids` builds the entire roster; explicit IDs restrict the scope.
Optional per-actor preferences use native class, ancestry and background IDs.
The shared canonical generation service plans those choices from authored roles,
clan context and relationships; the native character wizard fills the remaining
choices and owns level and statistics.

`StorylineActorSheetService` creates through `CharacterCreationGmService`, binds
the same library row as the canonical actor definition, and saves its
`character_id`, revision, source hash and native build summary in the actor spec.
There is no second character store or combat engine. Existing canonical actor
IDs remain unchanged for storyline publication and runtime lookup. Native
character edits and definition narrative edits preserve the full shared sheet.

Build and linkage commit together per actor. Retries reuse linked sheets and
preserve later native edits. A failed actor is rolled back; the error names that
actor, the native cause and any earlier completed actors. Draft revision conflicts,
invalid catalog choices, archived actors and campaign-runtime targets fail
explicitly. Other storyline asset/readiness findings do not block this workflow.

## 4. API Surface (Grouped from Routing)

The routing surface is organized around these domains:

- Admin + architecture/analysis pages
- Public pages and game UI routes
- Character management and character APIs
- NPC APIs
- Campaign/dungeon/room state APIs
- Room chat, chat channels, and chat session hierarchy APIs
- Inventory management APIs
- Game coordinator APIs (canonical gameplay loop)
- Combat support APIs (encounter-scoped support + legacy endpoints)
- Dungeon/room generation APIs
- World/district readiness and job recovery APIs, including `/api/world/district-jobs/inspect` and `/api/world/district-jobs/retry`
- Quest/storyline/reward/touchpoint APIs
- Spell/feat/content catalog APIs
- Play session and subsystem management APIs

See `dungeoncrawler_content.routing.yml` for route-level details.

## 5. Codebase Structure (Module Core)

Top-level module code lives in:

- `src/Controller/` — route handlers and API/page controllers
- `src/Service/` — core game/runtime services
- `src/Service/Generation/` — canonical generation plus district planning, compilation, job dispatch, receipts and publication adapters
- `src/Service/Elevation/` — elevation provider, cache and job state components
- `src/Form/` — Drupal forms and admin workflows
- `src/Access/` — access checkers
- `src/Commands/` — Drush command surfaces
- `src/EventSubscriber/` — event-driven quest/runtime hooks
- `data/` — environmental reference inputs used to populate geographic lookup tables
- `scripts/` — module maintenance, content-generation, data-refresh and QA entry points; see `scripts/README.md`

### RoomChat source-of-truth policy

- **Canonical authoring path:** `src/` at the module root.
- The legacy `sites/dungeoncrawler/web/modules/custom/dungeoncrawler_content/src/` mirror path is retired and must not be reintroduced.
- Use `scripts/check-roomchat-tree-drift.sh` to enforce single-tree canonical RoomChat ownership and block legacy mirror-path drift.

Wiring and route registration:

- `dungeoncrawler_content.services.yml`
- `dungeoncrawler_content.routing.yml`

## 6. Architecture Docs Index

Canonical architecture references in this repository:

- `ARCHITECTURE.md` — module architecture baseline
- `GAMEPLAY_ORCHESTRATION_ARCHITECTURE.md` — gameplay/runtime orchestration
- `CHAT_AND_NARRATION_ARCHITECTURE.md` — chat/session/narration model
- `COMBAT_ENGINE_ARCHITECTURE.md` — encounter/combat subsystem coverage
- `TAB_RUNTIME_CONSISTENCY_ARCHITECTURE.md` — current-state and target-state tab/runtime consistency architecture
- `TAB_RUNTIME_CONSISTENCY_IMPLEMENTATION_PLAN.md` — implementation plan for single-store tab/runtime convergence
- `HEXMAP_ARCHITECTURE.md` — map/runtime model
- `HEXMAP_UI_API_FRAMEWORK.md` — authoritative query/post framework for Hexmap UI surfaces
- `HEXMAP_UI_API_CONFORMANCE_IMPLEMENTATION_PLAN.md` — validation and remediation plan for Hexmap UI/API conformance
- `DETERMINISTIC_GM_ORCHESTRATION_ARCHITECTURE.md` — deterministic GM orchestration direction
- `docs/README.md` — docs index for implementation/contract documents
- `README_INDEX.md` — directory README and subsystem finder
- `src/Service/Generation/README.md` — district/content generation boundaries
- `src/Service/Elevation/README.md` — elevation provider, cache and queue contracts
- `data/README.md` — geographic dataset provenance and scope
- `scripts/README.md` — module-specific operational and QA scripts

## Site Guide and MCP boundary

The current checkout wires these agent IDs into
`dungeoncrawler_content.agent_harness_registry`: `editor_gm`,
`runtime_gm_actor`, `player_automation_actor`, `site_guide`, and `foundry_gm`.
`AgentHarnessRegistry::agentIds()` and the service wiring are the source of
truth; this working-tree list is not a claim about deployed registration.

`site_guide` supplies the homepage navigator and permission-filtered MCP
discovery endpoint at `/api/site-guide/mcp`. It may describe routes, resources,
personas, agent scopes and handoff receipts; it does not publish or mutate
product objects. Runtime and editor targets must receive an explicit
authorized scope and revalidate mutation authority. The Burasco LangGraph
runner is QA automation outside this registry, not a production actor harness.

## 7. Development Notes

- Module dependencies: `drupal/ai_conversation` and `mcp/sdk` (see `composer.json` and `dungeoncrawler_content.info.yml`).
- Drupal project installations must include the module package through Composer;
  for the live root project, install `mcp/sdk` in that root with
  `composer require mcp/sdk:^0.10 --with-all-dependencies` and commit its
  `composer.lock`.
- Use targeted PHPUnit/Node contract tests for changed subsystem surfaces.
- Prefer updating subsystem-specific architecture docs together with behavior changes.

## 8. Burasco QA Actor-Harness Runner

The LangGraph runner is a QA scenario driver over existing Drupal runtime
surfaces. Burasco is its test character; this runner is not a separate
production actor harness. Normal gameplay continues through the registered
runtime harnesses and canonical game-action path. See the
[README and subsystem finder](README_INDEX.md#find-a-subsystem-an-agent-or-tool)
for the harness and tool sources of truth.

### Drush commands used by the QA runner

- `dc:actor-harness-bootstrap`
  - Creates a campaign, attaches a ready character by name, starts a starter quest, and returns bootstrap JSON:
    - `campaign_id`, `character_id`, `actor_id`, `room_id`, `started_quest_id`
- `dc:actor-harness-snapshot <campaign_id> <actor_id> --character-id=<id>`
  - Returns runtime snapshot + quest tracking context.
  - Also emits portable deterministic actor-process-flow context when a shared server-side flow can decide without an LLM:
    - `actor_process_flow_archetypes`
    - `deterministic_actor_process_flow`
    - `deterministic_actor_decision`
- `dc:actor-harness-action <campaign_id> --payload='<json>'`
  - Submits one canonical gameplay intent to `GameCoordinatorService::processAction()`.

### LangGraph runner

- Script: `scripts/langgraph-actor-harness-run.py`
- Flow:
  1. bootstrap (optional if campaign context not pre-supplied)
  2. snapshot
  3. graph-local deterministic checks (scripted testing, storyline seed, wayfinding)
  4. shared server-side deterministic actor process-flow decision when a reusable flow can decide
  5. LLM decision (`action` or `chat` or `stop`) only when deterministic routing is still unresolved
  6. strict action-intent contract validation (`available_actions` + `action_contract`) before execution
  7. execute action/chat
  8. assess completion vs block after every turn
  9. on block: notify GM and log enhancement issue

Deterministic waypoint contract:

- `dc:actor-harness-snapshot` now emits `deterministic_wayfinding` when an active objective references a destination.
- Snapshot includes actor tool availability context (`available_actions`) plus structured action contract (`action_contract`) for explicit decision constraints.
- Snapshot also exposes reusable server-side deterministic actor-process-flow output for obvious encounter lanes such as default fighter/commoner decisions, so LangGraph can reuse the same no-LLM decision framework as the in-process player harness.
- If that objective destination exists but no canonical navigation capability can resolve it, the graph hard-fails with `objective_wayfinding_unresolved` and escalates (no silent fallback path).
- If the decider emits an action intent outside the current actor contract, the harness hard-stops with `invalid_action_intent_contract:*` and escalates.
- If no open quest objectives are present but Eldric is visible, the harness seeds a default storyline objective and deterministically interacts with Eldric (or chats if interact is unavailable) to request a new lead.
- If that deterministic Eldric seed turn does not produce a new open objective after one post-seed snapshot refresh, the run hard-stops with `default_storyline_seed_unresolved` (no silent looping).
- Runner command parsing tolerates Drush warning prelude lines and still requires a valid JSON object payload (hard-fail if absent).

### Required runtime configuration

- Shared HQ GenAI wrapper available at `COPILOT_HQ_ROOT/llm/genai_wrapper.py` (defaults to `/home/ubuntu/forseti.life/copilot-hq`)
- `HQ_AGENTIC_BACKEND=local-server` (or `HARNESS_LLM_BACKEND=local-server`) for org-standard local-server routing
- Optional: `HARNESS_LLM_MODEL_ID` to pin a local-server model ID
- Optional: `HARNESS_DECIDER_TIMEOUT_SEC` (default `120`)
- Optional: `HARNESS_DECIDER_MAX_TOKENS` (default `800`) to bound local-model decision output cost

Decider prompt contract notes:

- Decision context is compacted to objective-first fields (`active_objective`, room/NPC summaries, allowed actions, compact action contract).
- `mode=action` must include `action_intent.type` from allowed actions and `action_intent.params` as an object.
- Action-specific required params are hard-enforced (`transition.target_room_id`, talk payload presence), and violations hard-stop with `invalid_action_intent_contract:*`.

### Run example

```bash
python3 scripts/langgraph-actor-harness-run.py --character-name Burasco --uid 1 --max-turns 12
```

`--uid` (or `HARNESS_OWNER_UID`) is required when bootstrapping a new campaign.

### Raw module explorer

Open `/admin/content/dungeoncrawler/module-explorer` (requires **access
dungeoncrawler module manager**) to browse downloaded ZIPs in
`private://module-archives`. Select a ZIP to inspect its full file listing,
filter by folder or name, preview text and raster maps with native pixel
dimensions, or download an individual file or the original ZIP. This is a
read-only source review surface; it does not convert, alter, or publish maps.
Only server-staged archives in that private directory appear; they are not
served from the public files directory. Entry listing uses the conversion
inspector's ZIP size, path, symlink, and compression safety checks.

### Island Burasco scenario

Use the same actor-harness bootstrap, snapshot, and action commands to test a
fresh campaign pinned to a published Island original-story release:

```bash
python3 scripts/langgraph-actor-harness-run.py --scenario island \
  --uid 1 --module-release-id=<published-island-release-uuid> --max-turns 80
```

The scenario starts `island-original-story-v1`, walks a valid hex in each
room, traverses all ten journal locations through canonical exits, talks
to placed non-companion NPCs, interacts with each waymark instance, and
requires the full quest journal to finish. It writes a trace under
`tmp/langgraph-actor-harness/traces/` and exits nonzero with explicit
failures if actors, waymarks, traversal, or journal completion are missing.
It creates a **persistent test campaign**, not a rollback-only audit. The
actor-runtime secret boundary still applies; remove forbidden credentials
from the runner environment before invoking it.

To exercise a known test campaign after a blocked run, supply its
`--campaign-id`, `--character-id`, `--actor-id` and `--room-id` together with
the same `--module-release-id`. A fresh campaign is needed for a clean
end-to-end pass after quest completion.

### Contract test

```bash
node tests/langgraph_actor_harness_contract_test.js
python3 -m unittest -q tests/test_island_burasco_scenario.py
```

---

This README is now architecture-first and intended as the top-level entry point. Deep implementation details should live in subsystem docs, not in this file.
