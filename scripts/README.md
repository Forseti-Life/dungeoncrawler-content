# Script Tools

`scripts/` contains a mix of module maintenance, content generation, geographic
data refresh and QA entry points. Check each script's help and source before
running it; write behavior is not uniform.

## Geographic data refresh

- `refresh-koppen-h8-cache.py` samples the present-day Koppen-Geiger raster and
  writes the H8 cache on every run. It has no dry-run mode.
- `refresh-ecoregion-h8-cache.py` reads the Source Coop EPA and WWF parquet
  sources. It only writes the cache when invoked with `--apply`.

## Content generation and queues

- `generate-arthurian-prologue.php` defaults to a dry run. Applying changes
  requires `APPLY_ARTHURIAN_PROLOGUE=1`.
- District elevation requests are enqueued by the Drupal
  `DistrictElevationQueueWorker`. District generation jobs use the generation
  dispatcher and job ledger; do not assume they share the elevation queue.
  Follow the relevant tool/route workflow rather than invoking service
  internals directly.
- `run-forest-cave-queue.sh` drains the dedicated
  `dungeoncrawler_content.forest_cave_district` queue
  (`ForestCaveDistrictQueueWorker`). It holds a scheduler `flock`, then starts
  `DC_DISTRICT_CONSUMERS` one-item Drush consumers (default 6) so FIFO-admitted
  jobs may run in parallel without loading any model credential.
- `run-authored-copy-queue.sh` drains the dedicated
  `dungeoncrawler_content.authored_district_copy` queue
  (`AuthoredDistrictCopyQueueWorker`) for queued canonical district copies.
  It needs no provider credential, holds an `flock` overlap lock, and runs the
  same bounded Drush `queue:run` command.
- Both wrappers are installed in root cron at `*/5 * * * *` with `logger` tags
  (`dungeoncrawler_authored_copy_queue` and
  `dungeoncrawler_forest_cave_queue`). Drupal cron also drains pending
  authored-copy ledger rows via `NativeH3DistrictLoader::drainPendingAuthoredCopies()`
  as a safety net.

## QA and maintenance

- `langgraph-actor-harness-run.py` runs the Burasco LangGraph scenario for QA
  automation. It is not a production actor harness.
- Other scripts include targeted maintenance and QA checks. Their presence
  here does not make them part of the runtime API or establish that a change
  has been deployed.

For exact command options and side effects, use each script's own usage output
and implementation. This directory intentionally does not infer write safety
from filenames.
