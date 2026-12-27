# Generation Services

This directory contains generation coordination and district-generation
building blocks. The top-level generation services for campaigns, dungeons,
rooms and quests remain in `src/Service/`; this guide focuses on the
district-oriented pipeline and its boundaries.

## District pipeline

- `DistrictGenerationCoordinator` provides read-only preview/readiness and
  creates or resumes persisted generation receipts.
- `DistrictJobLedger` and the job executor/dispatcher track durable job state
  and route work to the appropriate executor.
- `DistrictProfileRegistry` resolves validated profile options from the
  `district_profile` schema.
- `DistrictSurfaceCompiler` combines profile and geographic/elevation inputs
  into district generation artifacts.
- `DistrictGenerationPublishAdapter` delegates publication to
  `DungeonEditorService`, preserving the canonical editor publication boundary.

The geographic input contracts are documented in `config/schemas/README.md`.
H8 region lookup and R14 elevation sampling are separate inputs; see
`data/README.md` and `src/Service/Elevation/README.md`.

## Authority and persistence

Preview/readiness methods are read-only. Receipt creation/resumption and job
execution persist state, so they must not be presented as previews. Generated
artifacts are not published merely because compilation succeeded: publication
must pass through the editor adapter and its validation/authority checks.

Use the current service wiring, route definitions and schemas as the source of
truth for enabled executors and external entry points. A class in this
directory is not by itself evidence that a route or worker is deployed.

Focused generation tests are under `tests/src/Unit/Generation/`.
