# H3 source parity disposition

Historical note: repository layout and deployment are outside the H3 effort
by user direction on 2026-12-04. This document is not a prerequisite for H3
work and its former blocker is superseded.

Observed: 2026-12-03. Read-only. No file was copied, reset, or deployed.

This is the V18 comparison for P0.1. It selects the implementation baseline
and records why that selection is not yet a reconciliation.

## What is loaded

`/var/www/html/dungeoncrawler/web/modules/custom/dungeoncrawler_content` is a
symlink to `/home/ubuntu/forseti.life/dungeoncrawler-content`. That public
checkout is the module Apache loads. Its current HEAD is `4c0f14bc47f`.
The working tree also has unrelated uncommitted quest, character-sheet, and
storyline edits, plus the H3 planning documents. Those edits stay where they
are. This pass does not stage, reset, or publish them.

The tracked monorepo copy is
`copilot-hq/sites/dungeoncrawler/web/modules/custom/dungeoncrawler_content`.
Its last recorded change is `0b6bbc73d9`, an automatic checkpoint from
2026-04-21. It is not the loaded module.

## Comparison

| Set | Count | Meaning |
|---|---:|---|
| Same relative path and bytes | 462 | Not evidence the trees are interchangeable |
| Different bytes | 298 | 199 runtime, 50 tests, 26 content, 18 docs, 5 other |
| Public checkout only | 2,831 | 756 runtime, including the v2 map and H3 owners |
| Monorepo copy only | 22 | 5 runtime files, mostly older creature/dungeon controllers |

Runtime files present only in the loaded checkout include
`src/Support/H3SpatialHelper.php`, `H3ProjectionQueueService.php`,
`H3ProjectionLedgerService.php`, `MapVisualStateProjector.php`,
`CampaignAuthorizationService.php`, `EffectAreaTargetResolverService.php`,
`js/hexmap-v2.js`, `js/v2/GameShell.js`, `js/v2/canvas/HexCanvas.js`, and
`templates/hexmap-v2.html.twig`. The monorepo copy cannot build the current
map from its own tree.

Files that exist in both and differ include `HexMapController.php`
(200,404 vs 83,236 bytes), `RoomStateService.php`, `MapGeneratorService.php`,
`dungeoncrawler_content.install`, `dungeoncrawler_content.libraries.yml`,
`dungeoncrawler_content.routing.yml`, and `dungeoncrawler_content.services.yml`.

## Deploy hazard

`.github/workflows/deploy.yml` sparse-checkouts the monorepo and, when
`sites/dungeoncrawler/` changed or the changed-file list is empty, rsyncs
`sites/dungeoncrawler/web/modules/custom/` onto
`/var/www/html/dungeoncrawler/web/modules/custom/`. The module rsync has no
`--delete` or `--keep-dirlinks`. A dry run of its flags against the live
destination listed `cd+++++++++ dungeoncrawler_content/`. A separate
disposable fixture using `rsync -rv --ignore-times --itemize-changes`
confirmed that a destination directory symlink is replaced by a directory:
the original target file was unchanged. No production copy was performed.

The risk is therefore **replacing the live symlink with the incomplete
monorepo module**, not overwriting the 298 files in the public checkout
through that link. The live site would lose access to loaded-only v2 and H3
files and receive the older versions of differing files. The comparison
counts describe a 2026-12-03 working-tree snapshot, not an exact forecast
of files copied from a future GitHub checkout. Recheck before any integration.

`h3-geolocation/**` is also a workflow trigger. That tree is a Python
crime-mapping pipeline. The workflow rsyncs it to
`/var/www/html/forseti/h3-geolocation/`. It is not the DungeonCrawler H3
helper. A change there can still start this same production workflow.

## Accepted path

Until an owner-approved sync says otherwise:

1. Runtime H3 edits belong in the loaded public checkout, not in the stale
   monorepo module copy.
2. Do not deploy `sites/dungeoncrawler/web/modules/custom/` from the monorepo.
   That deploy is not a reconciliation.
3. Do not copy the dirty public tree into the monorepo as part of planning.
   It contains unrelated uncommitted work and would create a second editable
   copy.
4. A later integration must reconcile the monorepo module with an accepted
   public baseline, including loaded-only H3/map files. It must account for
   secrets, concurrent and unrelated dirty work, and destination symlink
   behavior. Do not copy or deploy during planning.
5. The 22 monorepo-only files need an explicit keep-or-drop decision during
   that sync. They are not authority for the map.

P0.1 stays blocked. The baseline is identified. The trees are not reconciled,
and no deployment is safe. V18 is evidence, not acceptance.
