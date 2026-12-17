# Quest subsystem baseline fixtures (Q01)

Captured 2026-12-16 for gate Q01. These files are read-only baseline
evidence; no runtime, schema, DB, or live storyline data was modified.

## Provenance and safety

- `objective_type_snapshot.json` and `canonical_quest_rows.json` are
  read-only copies from the live site DB via the site Drush
  (`/var/www/html/dungeoncrawler/vendor/bin/drush`).
- `canonical_quest_rows.json` contains representative published quest
  rows only. No credentials, secrets, or live player data are included.
- `rocks-shaped.json` is an original synthetic fixture shaped like the
  reported Rocks draft. It is not a live export.
- The live Rocks draft
  `b67acd49-5283-48a5-886d-61f047140c79` was not written.

## Fixture hashes

| File | SHA-256 |
| --- | --- |
| `objective_type_snapshot.json` | `d9ce59ae8d75dab5dba8d7525aee5ba2ee1637d752b737aa3ff14c3076358b7d` |
| `canonical_quest_rows.json` | `2f19ef074361f5ab3df6a37daf594f825840fe8c65b679d2723fd4411a99a706` |
| `rocks-shaped.json` | `408518edfa61e618b804c76148cd25740df37483e3e8ae19c5e2a7c124926749` |

## Objective-type source snapshot

- Source: `dungeoncrawler_content.objective_type` service,
  `ObjectiveTypeService::describeStorylineObjectiveTypeSource()`.
- Snapshot schema: `storyline-objective-type-source-v1`.
- Source registry schema: `objective-type-options-v1`.
- `snapshot_hash`:
  `460a12e681d01a9e921f8e6a61d33ad4adbcc63f4aa3cba7a1a1c01a19bd35a8`.
- Hash algorithm: SHA-256 over the snapshot array encoded with
  `json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)`.

Read-only capture pattern:

```php
<?php
$service = \Drupal::service('dungeoncrawler_content.objective_type');
echo json_encode($service->describeStorylineObjectiveTypeSource(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
```

Called with `./vendor/bin/drush php:script` from
`/var/www/html/dungeoncrawler`. The captured file was re-verified by
recomputing the hash and comparing it against the live service output.

## Canonical quest rows

`captured_rows`: 3 rows from `dc_canonical_quests`:

- id `257` — `clear_goblin_den` v`1.0.0` (`bounty`)
- id `256` — `collect_spellbooks` v`1.0.0` (`side_quest`)
- id `258` — `deliver_package` v`1.0.0` (`delivery`)

Read-only capture pattern:

```php
<?php
$db = \Drupal::database();
$rows = $db->select('dc_canonical_quests', 'q')
  ->fields('q')
  ->condition('id', [256, 257, 258], 'IN')
  ->orderBy('id')
  ->execute()
  ->fetchAll(\PDO::FETCH_ASSOC);
echo json_encode(['captured_rows' => count($rows), 'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
```

Re-verified against the live site DB after capture; file hash matches
the recorded value.

## Rocks-shaped synthetic fixture

- Draft id: `draft-11111111-1111-4111-8111-111111111111`
- Revision: `1`, status: `editing`
- Payload schema: `storyline-authoring-draft-v1`
- Contains one journal entry, one task (`task_id: "available"`), one
  goal ("Collect all 7 rocks"), one legacy `collect` objective
  requiring 7, one approach-less objective set, one item
  generation-spec token with no quantity/stackability, and no
  `canonical_template` pin.
- Validated against
  `config/schemas/storyline_authoring_draft.schema.json` with Python
  `jsonschema`: valid.

## Baseline focused test results

Run from `/var/www/html/dungeoncrawler` using the module PHPUnit config.
Test files were run unchanged.

Initial run (before the bootstrap fix below):

```text
ObjectiveTypeServiceTest: OK (6 tests, 20 assertions; 1 deprecation)
ObjectiveContractAuditTest: ERRORS! Tests: 4, Assertions: 238, Errors: 1
StorylineQuestRecordBuilderTest: ERRORS! Tests: 66, Assertions: 72, Errors: 36
StorylineQuestGateTest: OK (5 tests, 12 assertions; 1 deprecation)
```

The 36 errors in `StorylineQuestRecordBuilderTest` split into:

- **33 `TypeError`s** (`Cannot unset offset of type array on array`)
  from `Drupal\sqlite\Driver\Database\sqlite\Upsert::__toString()`.
  Cause: core's PHPUnit bootstrap scans the symlinked custom module
  recursively and registers extension namespaces found under the
  module checkout's `vendor/drupal/core` (older core copy), shadowing
  the live site's `web/core/modules/sqlite` driver. The live site's
  newer `Query\Upsert::key()` stores `$this->key` as an array while
  the vendored sqlite driver expects a string.
- **3 `JsonException`s** at `QuestValidatorService.php:83` from
  stale prerequisite tests that insert no `quest_data` JSON.

`tests/bootstrap.php` now pre-populates `$GLOBALS['namespaces']`
from the site extension roots while skipping `vendor` and
`node_modules` directories, so PHPUnit resolves core module classes
from the live site core.

Results after the bootstrap fix:

```text
Combined run:
Tests: 81, Assertions: 452, Errors: 5; PHPUnit Deprecations: 10

StorylineQuestRecordBuilderTest: 4 errors, all JsonException at
src/Service/QuestValidatorService.php:83
(testQuestPrerequisitesSelectCampaignTemplateVersion:157,
testQuestPrerequisitesUseCapturedSource:197,
testQuestPrerequisitesRejectQuarantinedTemplate:304,
testPublishedQuestPrerequisitesStayVersioned:434)

ObjectiveContractAuditTest: 1 error, ArgumentCountError at
tests/src/Unit/Service/ObjectiveContractAuditTest.php:91 —
StorylineGenerationService::__construct() expects at least 8
arguments, 7 passed.
```

Historical note: the failure block above reflects an earlier baseline
checkpoint before the quest-contract repair landed.

Current rerun (2026-12-17) of the same four unchanged baseline files:

```text
ObjectiveTypeServiceTest: OK (7 tests, 22 assertions; deprecations only)
ObjectiveContractAuditTest: OK (4 tests, 243 assertions; deprecations only)
StorylineQuestRecordBuilderTest: OK (75 tests, 303 assertions; deprecations only)
StorylineQuestGateTest: OK (5 tests, 12 assertions; deprecations only)
```

With D1–D5 now recorded approved, Q01 closeout criteria are satisfied.
