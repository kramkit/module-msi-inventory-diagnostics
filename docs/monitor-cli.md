# Monitor CLI

```sh
bin/magento kramkit:msi:monitor
bin/magento kramkit:msi:monitor list --filter open --page 1 --json --strict
bin/magento kramkit:msi:monitor list --max-age=60 --strict --json
bin/magento kramkit:msi:monitor list --id=12 --json
bin/magento kramkit:msi:monitor list --require-schedule --max-age=60 --strict --json
bin/magento kramkit:msi:monitor watch --sku TRAIL-42 --website base --qty 2.75
bin/magento kramkit:msi:monitor watch --sku TRAIL-42 --website base --store default --group 0 --qty 2
bin/magento kramkit:msi:monitor recheck --id 12
bin/magento kramkit:msi:monitor ack --id 12
bin/magento kramkit:msi:monitor remove --id 12
bin/magento kramkit:msi:monitor workload --profile=quiet
bin/magento kramkit:msi:monitor run
bin/magento kramkit:msi:monitor pause
bin/magento kramkit:msi:monitor resume
bin/magento kramkit:msi:monitor catalog --website base --catalog-limit 100
bin/magento kramkit:msi:monitor catalog --disable-catalog
```

The default action is `list`. It shows the global monitor state, recent observations, and changes for the selected page. Filter by one exact entry state using `--filter`. The states are `pending`, `clear`, `verifying`, `open`, `acknowledged`, `recovering`, and `resolved`. Use `--page` to change pages. Each entry's numeric ID appears next to its SKU.

Use [source changes](source-history.md) to inspect retained changes across watches. A focused watch also includes a private `source_history` object. For a coordinated check, [preview a group](recheck.md) and apply a selected subset.

Use `list --id=12` to follow one watch regardless of page or state. A missing entry returns 2. Omit `--filter` and `--page` with this option. The global alert and age policies still cover every watch. Use [Watch List Import](watchlist.md) for a CSV preview and [Inventory Incidents](incidents.md) for the affected requests behind a group.

Use `watch` to monitor a specific SKU and website. Supply `--store` for a particular active store view on that website and `--group` for a customer group. Group `0` is explicit guest scope. Omit these options for the default scope. The check uses these selections again on every recheck. The requested quantity defaults to `1`. Use `recheck` to inspect an existing entry, `ack` to acknowledge an alert, and `remove` to delete a watch. Use `run` to request an immediate bounded batch, including while scheduled monitoring is paused. `pause` and `resume` control scheduled monitoring. `catalog --website` selects a website for catalog discovery, and `catalog --disable-catalog` explicitly disables discovery.

Use `--catalog-limit` with a website to set a persistent cap of 1 to 500 catalog products per batch. The initial cap is 10. Changing this cap alone preserves the cursor. Use `workload --profile=quiet`, `balanced` or `extended` to save limits without starting a run. Quiet is the initial profile for a new setup. It allows 20 watches and 5 products in one second. Balanced allows 100 and 25 in two seconds. Extended allows 100 and 500 in twelve seconds. The lower of the catalog and profile limits applies. The worker checks elapsed time between items and stops after three consecutive failed probes. Read the [scope, timing and retention guide](monitor-admin.md) before increasing the cap.

After a completed manual or scheduled batch, wait 10 seconds before another manual `run`. An early attempt exits with 2 and reports the remaining wait. It performs no probes and leaves the cursor, timestamps and saved evidence intact.

Every action supports `--json`, `--strict`, and `--max-age=MINUTES`. The age accepts whole minutes from 1 to 43200. The default display uses 60 minutes. A check is stale once it is older than the threshold. With `--strict` and an explicit `--max-age`, stale watches and watches with no retained check affect the exit code. The command evaluates all tracked watches and all unacknowledged alerts regardless of the page and filter.

With `--strict`, unreadable history on a visible item or skipped in the current manual batch also triggers exit 3. This check covers the returned page or focused watch and the current batch. Use the scheduled summary for evidence from the previous scheduled selection. The age and alert checks remain global.

Use `list --require-schedule` to exit with 3 when automatic monitoring is paused or idle, when cron evidence needs review or is unavailable, when the last scheduled pass stopped after consecutive probe failures or slow items, when the scheduled selection skipped unreadable history, when the host load check deferred work, or when its timestamp is missing, older than 15 minutes or in the future. This option works independently of `--strict`. Combine both with `--max-age` to check schedule evidence, alerts and coverage together. A successful manual run can refresh `last_run`. Only a scheduled batch refreshes the scheduled evidence. Use [schedule evidence](monitor-admin.md#check-the-schedule) together with watch ages.

When `slow_checks` appears, three consecutive scheduled items took at least 100 ms each. The worker left remaining items for a later batch. Review workload and database latency. A new scheduled scan cannot start within 60 seconds of a recorded pass. The regular interval is five minutes. Manual runs still use their existing budgets.

The [optional host load limit](monitor-admin.md#host-load-limit) uses the configuration path `cataloginventory/kramkit_msi_monitor/max_load`. Run `php bin/magento config:show cataloginventory/kramkit_msi_monitor/max_load` at default scope. An empty value or 0 disables the limit. A deferred pass reports `host_busy` or `load_unavailable`, with zero counts and an unchanged `last_run`. The elapsed time for a deferral measures the guard decision. The recorded check ages still show actual coverage.

Successful JSON output keeps `schema_version` at `1` and adds the following fields.

| Field | Meaning |
| --- | --- |
| `profile` | Current full-batch workload. |
| `last_scheduled` | Null until a scheduled pass is recorded. Otherwise includes UTC `at`, `profile`, `elapsed_ms`, `checked`, `discovered`, `failed` and `stop`. Stop values are `completed`, `item_limit`, `time_limit`, `paused`, `host_busy`, `load_unavailable`, `slow_checks` or `probe_failures`. |
| `capacity` | `minimum_passes`, `interval_minutes`, `minimum_rotation_minutes` and `within_age_limit` describe the best possible scheduled rotation at the bundled cadence. This projection alone does not affect exit codes. |
| `items[].history_unavailable` | Present and true for unreadable saved observations. Affected watches cannot be rechecked or acknowledged until repaired or replaced. |
| `history_skipped`, `history_watch_id` | Optional pair within `last_scheduled` or `batch`. Count encountered during selection and first affected watch ID. The stop reason is recorded independently. |
| `schedule.status` | `paused`, `idle`, `cron_unknown`, `cron_review`, `batch_overdue`, `host_busy`, `load_unavailable`, `slow_checks`, `probe_failures`, `history_unavailable` or `ok`. |
| `schedule.cron` | Latest retained finished or missed job evidence with status, explanation and suggested action. |
| `schedule.batch_recent` | Whether a scheduled batch completed within the last 15 minutes. |
| `watch_id` | Requested ID when viewing a single saved watch. |
| `freshness.max_age_minutes` | Threshold used for the report. |
| `freshness.fresh`, `freshness.stale`, `freshness.never_checked` | Watch counts across all pages and states. Watches with no retained check are counted separately from stale watches. A recent failed probe counts as a check and is reported in its observation. |
| `freshness.oldest_checked_at`, `freshness.oldest_age_seconds` | The oldest recorded check in UTC and its age in seconds. Both are null when no check timestamp is retained. |
| `items[].freshness` | One of `fresh`, `stale`, or `never_checked` for the visible entry. |
| `batch.checked`, `batch.discovered` | Watch checks and catalog products visited by a successful `run`. |

The existing `last_run` reports the latest recorded manual or scheduled batch. It is null when no value is recorded. Each item also includes `store` (empty for website default), `customer_group_id` (null for the current Magento context), and `timeline`. The timeline holds up to 12 recent state or finding changes in chronological order, with each event containing `at` in UTC, `state`, `codes`, `stock_id`, and `salable_qty`. Earlier watches begin with an empty timeline after upgrade. Write actions include a confirmation message.

| Exit code | Meaning |
| --- | --- |
| `0` | The command completed. |
| `1` | The operation or the follow-up status read failed. |
| `2` | The input was invalid, another worker owns the lock or a manual batch was requested too soon. |
| `3` | A required schedule check failed, or `--strict` found an unacknowledged alert, unreadable evidence in this view or batch, or a gap under an explicitly requested maximum age. |
