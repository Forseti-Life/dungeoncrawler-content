# Generated forest campaign runtime

The campaign creation form offers an opt-in generated forest. It requires an
explicit world ID, lowercase H3 resolution 10 starting cell, seed, and party
level (1–30). The equivalent `CampaignInitializationService::initializeCampaign`
source is:

```php
[
  'kind' => 'forest_cave',
  'world_id' => $world_id,
  'district_h3' => $district_h3,
  'seed' => $seed,
  'party_level' => $party_level,
  'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE,
]
```

The source snapshot is campaign-owned; it is not published to the shared
authored dungeon library. The existing district copy service projects the
compiled surface into campaign tables. Confirmed player placement and
movement schedule one native R10 ring in the same world and level. The
existing adjacent-district worker processes each item without further expansion.
Job status is available through `ForestCaveDistrictQueue::status()`. Cron
recovers stale pending queue insertions; failed jobs remain explicitly failed.
Canonical failures retain bounded JSON `{code, findings}` in `last_error`.
After resolving the cause, explicitly call
`ForestCaveDistrictQueue::retryFailed($campaign_id, $world_id, $level_id, $district_r10)`.
Only failed jobs are eligible; the saved request, seed and population policy
remain unchanged and the retry is enqueued on the dedicated core worker.

The registered `dungeoncrawler_content.forest_cave_population` service implements
`ForestCavePopulationInterface::populate(array $request, string $runtime_district_id,
array $proposal): void`. It requires an active transaction and creates actors
through `ActorCommandProcessor::createPrepared('actor.campaign.instantiate', ...)`.
It stores the seeded target, multiplier, selected canonical definition payloads,
and placement identities in `dc_forest_cave_population` before returning.
Missing or invalid creature content fails generation rather than creating an
empty population. Update hooks 10287 and 10288 install the required tables.

The deployed queue wrapper loads the provider credential from the encrypted
`/root/.config/forseti/secrets/deepseek.token.gpg` vault using batch GPG,
exports `DEEPSEEK_API_KEY`, and invokes the bounded core queue consumer under
`flock`. The scheduling account must be able to decrypt that vault; a clean
cron environment does not inherit an interactive shell's provider credential.
Never place plaintext credentials in source files or crontab.

```sh
/bin/bash /home/ubuntu/forseti.life/dungeoncrawler-content/scripts/run-forest-cave-queue.sh
```

The managed minute schedule is:

```cron
* * * * * /bin/bash /home/ubuntu/forseti.life/dungeoncrawler-content/scripts/run-forest-cave-queue.sh
```

The wrapper supplies authentication and executes Drush only; generation,
readiness, diagnostics, and retry remain owned by the existing core worker.
The underlying consumer is
`drush queue:run dungeoncrawler_content.forest_cave_district --time-limit=50`.

Selected vertical transitions materialize both adjacent signed levels and
their populations in the same transaction. Level zero is forest and any nonzero
signed level is cave, so a district can open upward to `level_id + 1` or
downward to `level_id - 1`; a vertical component may span both directions across
zero. Each opening uses the same five-cell profile on both layers, protected in
both campaign-private source snapshots: the upper layer descends `0` to `-20` ft
and the matching lower layer ascends `+20` to `0` ft in 5-ft steps.
`ConnectorDefinitionService` checks both snapshots and runtime mappings before
projecting the directional stair pair. Native movement requires the matching
passable connector at the 10-foot elevation threshold in either direction;
horizontal district movement needs no connector. Generated vertical components
are bounded to 32 districts and provisioned in descending level order.

Automatic prompt processing uses the managed minute wrapper schedule above,
preserving all other cron entries. The plugin reuses
the existing district worker implementation. Generated enqueue and stale-job
recovery use only the dedicated queue; the legacy adjacent-copy queue remains
unchanged. Drupal cron also recognizes the dedicated plugin, but site cron's
three-hour schedule alone does not provide prompt background generation.
