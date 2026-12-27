<!-- REVIEWED: 2026-07-14 -->
# JavaScript Client Directory

## Overview

JavaScript files support the DungeonCrawler game runtime, character workflows,
content editors, world maps and read-only site navigation. Drupal library
declarations in `dungeoncrawler_content.libraries.yml` determine which assets
are attached to each page.

## Active subsystem map

- **Game runtime:** `hexmap-v2.js` is the Drupal entry point for the v2 shell;
  `v2/` coordinates map rendering, panels, navigation, combat and quest UI.
- **Shared ECS:** `ecs/` defines client entities, components and systems used
  by game rendering. See [the ECS guide](ecs/README.md).
- **Coordinator bridge:** `game-coordinator/` sends player intents to
  server-authoritative gameplay APIs and projects returned state.
- **World and district views:** `world-storyline-globe.js`,
  `district-world-map.js`, `world-management.js` and `world-game-flow.js`
  present world, district readiness and navigation surfaces.
- **GM and authoring tools:** `gm-storyline-builder.js`,
  `world-gm-agent.js`, `dungeon-editor.js`, `room-editor.js`,
  `definition-editor.js`, `editor-suite.js` and `storyline-management.js`.
- **Character workflows:** `character-creation*.js`, `character-step-*.js`,
  `character-sheet.js` and `character-setup-tabs.js`.
- **Supporting surfaces:** `site-guide.js`, `module-manager.js`,
  `module-explorer.js`, `item-explorer.js`, `institution-editor.js`,
  `object-image-panel.js` and `game-cards.js`.

`character-creation-schema.js` is included by the character-creation library,
but remains inactive: the current PHP form does not populate
`drupalSettings.characterCreation`.

## Character creation files

### character-creation-schema.js

**Status**: Included in the library, but not used to build the current form.

Schema-driven character creation form builder that dynamically generates form fields based on JSON schema loaded from `drupalSettings.characterCreation`.

**Why it's not active:**
- The file expects `drupalSettings.characterCreation` to be populated with schema data
- `CharacterCreationStepForm.php` currently builds forms directly in PHP
- No PHP code populates `drupalSettings.characterCreation` with schema data

**To activate:**
1. Update `CharacterCreationStepForm::buildForm()` to call `SchemaLoader::loadStepSchema()`
2. Attach schema data to `drupalSettings.characterCreation` before rendering
3. Ensure step schema files use patterns compatible with `extractSchemaValue()` helper

**Schema Conformance:**

The module uses a hybrid data model for performance:

- **Database hot columns** (high-frequency reads/writes):
  - `hp_current`, `hp_max` - Hit points
  - `armor_class` - AC calculation
  - `experience_points` - XP tracking
  - `position_h3`, `position_world_id`, `position_level_id` - Canonical placement tuple

- **JSON payloads** (flexible/nested data):
  - `character_data` - Full character sheet (character.schema.json structure)
  - `state_data` - Campaign runtime state

- **Schema structures**:
  - `character.schema.json` uses nested `hit_points.max`, `hit_points.current`
  - `dc_campaign_characters` table uses flat `hp_max`, `hp_current` columns
  - `CharacterManager::extractHotColumnsFromData()` converts nested → flat
  - `CharacterManager::resolveHotColumnsForRecord()` prefers DB columns over JSON

- **Step schemas** (`character_options_step*.json`):
  - Use `"default"` and `"enum"` patterns instead of `"const"`
  - Compatible with `extractSchemaValue()` helper in character-creation-schema.js

**References:**
- `dungeoncrawler_content.install` - Table schema (lines 1225-1450)
- `config/schemas/character.schema.json` - Master character schema
- `config/schemas/character_options_step*.json` - Step-specific field schemas
- `src/Service/SchemaLoader.php` - Schema loading service
- `src/Service/CharacterManager.php` - Hot-column extraction (lines 722-757)
- `src/Form/CharacterCreationStepForm.php` - Current PHP form builder

### character-step-1.js through character-step-8.js

Step-specific JavaScript for character creation wizard. Each file handles interactions for its corresponding step.

**Improvements (DCC-0055 - Step 1):**
- Configuration constants for magic values
- JSDoc documentation
- Helper functions (isValidName, updateSubmitButton, handleAjaxError)
- Defensive null checks
- Improved error handling
- Context-aware DOM selection

### character-sheet.js

JavaScript for interactive character sheet display and management.

### game-cards.js

Card-based UI component interactions for game content display.

## Library Dependencies

All character step JavaScript files depend on `character-step-base` library which provides:
- Shared CSS (`character-steps.css`)
- jQuery, Drupal, once.js

See `dungeoncrawler_content.libraries.yml` for complete library definitions.
The `hexmap-v2` library versions its entry point and the `js/v2/**` imports
carry their own `?v=` cache keys; update the relevant import version when
changing an imported module so browsers do not retain stale code.

## Testing

JavaScript files should be tested with:
1. Browser console for errors
2. Manual interaction testing in character creation workflow
3. Schema validation against `character_options_step*.json` files

## Related Documentation

- `../README.md` - Module overview
- `../config/schemas/` - JSON schemas
- `DCC-0042` - Libraries architecture refactor
- `DCC-0055` - character-step-1.js improvements
- `DCC-0225` - character-creation-schema.js review/refactor
