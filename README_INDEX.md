# README and Subsystem Finder

Use this page to find the module's directory guides and authoritative
subsystem/agent references. It inventories the 36 files named `README.md`;
README variants with other filenames are listed separately below.

## Start here

- [Module README](README.md) — runtime overview, subsystem map, API groups and
  architecture links.
- [Module instructions](module.instructions.md) — request-to-subsystem routing
  and primary code entry points.
- [Architecture review](ARCHITECTURE_REVIEW.md) — repository, subsystem,
  agent/harness, tooling and cleanup inventory. Read its snapshot notes before
  treating checkout-only observations as committed or deployed behavior.
- [Implementation docs index](docs/README.md) — active contract and subsystem
  documents.

## Find a subsystem, agent or tool

- **Subsystem map and API groups:** [Module README, sections 2-6](README.md#2-subsystem-map-current).
- **Code ownership and runtime boundaries:** [Architecture review, sections
  3-5](ARCHITECTURE_REVIEW.md#3-root-and-directory-inventory).
- **Route a task to its first code entry point:** [Module instructions](module.instructions.md).
- **Registered harnesses:** check `dungeoncrawler_content.agent_harness_registry`
  in `dungeoncrawler_content.services.yml` and the
  [AgentHarnessRegistry](src/Service/AgentHarness/AgentHarnessRegistry.php).
  Harness implementations include the editor GM, runtime GM actor, player
  automation, Site Guide and Foundry GM. The service wiring is the source of
  truth for which implementations are registered.
- **Editor GM tool inventory:** `src/Service/EditorGm/EditorGmToolRegistry.php`
  and `src/Service/EditorGm/Tool/`.
- **Runtime GM tools:** `src/Service/GmToolExecutionService.php` and
  `src/Service/GmActorHarnessService.php`.
- **Player actor runtime:** `src/Service/PlayerAgentHarnessService.php`.
- **Burasco automation:** `scripts/langgraph-actor-harness-run.py` and
  `src/Commands/ActorHarnessLangGraphCommands.php` are a QA scenario runner
  over existing runtime surfaces, not a separate production actor harness.

## Directory README files

### Gameplay and implementation documentation

- [Implementation and contract docs](docs/README.md)
- [DungeonCrawler player and system docs](docs/dungeoncrawler/README.md)
- [Issue/design references](docs/dungeoncrawler/issues/README.md)
- [Reference-document outlines](<docs/dungeoncrawler/reference documentation/outlines/README.md>)
- [Testing guide](docs/dungeoncrawler/testing/README.md)

### Runtime, UI and content data

- [JavaScript overview](js/README.md)
- [JavaScript ECS](js/ecs/README.md)
- [Stylesheets](css/README.md)
- [Character data](characters/README.md)
- [JSON schemas](config/schemas/README.md)
- [Geographic reference data](data/README.md)
- [Configuration examples](config/examples/README.md)
- [Template examples](config/examples/templates/README.md)
- [Item content](content/items/README.md)
- [Script tools](scripts/README.md)
- [Elevation services](src/Service/Elevation/README.md)
- [Generation services](src/Service/Generation/README.md)

### Tests and contributor guidance

- [Module tests](tests/README.md)
- [Quest subsystem test fixtures](tests/fixtures/quest_subsystem/README.md)
- [AI/contributor instructions](.github/instructions/README.md)
- [Release templates](templates/release/README.md)
- [Open-source Drupal AI Conversation overlay](<templates/open-source/drupal-ai-conversation/overlay/README.md>)

### Adjacent product documentation

These guides are present in this repository but are not the runtime authority
for `dungeoncrawler_content`. Several are dated planning material; check their
owning product and review date before treating them as current.

- [Job Hunter requirements](docs/jobhunter/requirements/README.md)
- [Market documentation](docs/market/README.md)
- [Product documentation](docs/product/README.md)
- [Customer development](docs/product/customer-development/README.md)
- [Product design](docs/product/design/README.md)
- [Experiments](docs/product/experiments/README.md)
- [Institutional management](docs/product/institutional-management/README.md)
- [Institutional workflows](docs/product/institutional-management/workflows/README.md)
- [Lean canvas](docs/product/lean-canvas/README.md)
- [Metrics](docs/product/metrics/README.md)
- [MVP](docs/product/mvp/README.md)
- [User journeys](docs/product/user-journey/README.md)
- [Technical documentation](docs/technical/README.md)

## README-named documents

These are useful guides but are not named exactly `README.md`:

- `DESIGN_STUBS_README.md`
- `README-PUBLICATION.md`
- `src/Service/CONTENT_SYSTEM_README.md`
- `tests/TESTING_MODULE_README.md`
