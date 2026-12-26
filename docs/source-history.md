# Warehouse changes in Inventory Monitor

Open a focused watch to see its source change history. The history shows when a source quantity or stock flag changed between two checks, even when the aggregate inventory stayed the same. For example, if east loses two units and west gains two, the next check can record both changes while the stock total stays constant.

Each change shows the check time in UTC, the Magento stock ID, the source code and the previous and latest source values. The source values include its link to the inspected stock, its enabled flag, its item stock status and its item quantity. Zero is a measured quantity. A missing value means the field was unavailable for comparison.

The first reading establishes a baseline. Each subsequent reading compares source codes present in both consecutive samples for the same Magento stock. A failed or unavailable read and a website stock reassignment break the comparison. Previously recorded changes remain visible for their retention period. When a source appears or disappears between checks, the history compares the remaining shared rows with known evidence. A source can still show an explicit link change when both readings include the row. Changes reflect the values measured at check time. Intermediate movements and their causes require other evidence.

## Retention and coverage

Manual and automatic watch checks use the same comparison. Source evidence is separate from the aggregate comparison and incident history. A source change alone leaves the incident state unchanged. Watches saved before this feature establish their baseline on their next eligible check.

Each watch stores one recent source baseline with up to 24 source rows and up to 24 observed changes. Encoded byte limits can reduce these counts for long source codes. Changes are visible for up to 30 days and the next check removes expired changes. Normal watch expiration and removal also clear this history.

## Focused monitor JSON

Run `bin/magento kramkit:msi:monitor list --id=12 --json` to read `items[0].source_history`.

| Field | Meaning |
| --- | --- |
| `status` | `unavailable` when there is no recent source sample, `baseline` after an initial sample, `tracking` after a comparable pair, or `limited` when inputs are incomplete, their source sets differ or the baseline reaches a storage cap. |
| `sampled_at` | UTC timestamp of the latest retained source sample, or `null` when unavailable. |
| `changes` | Observed changes in chronological order. Each contains `at`, `stock_id`, `source_code`, `before`, `after` and `fields`. The two value objects contain `linked`, `enabled`, `in_stock` and `qty`. The `fields` array lists changed fields with values observed in both samples. |

## Review changes across watches

Choose **Source changes** in Inventory Monitor. The **Manage Inventory Monitoring** permission covers this report. Filter by an exact source code, website code or SKU. Use the last 24 hours, 7 days or 30 days. Follow the watch ID to review the purchase decision, incident history and source evidence. Users with diagnosis access can also check [live thresholds](source-health.md).

```sh
bin/magento kramkit:msi:source-changes --days=1
bin/magento kramkit:msi:source-changes --source=north --website=base --sku=TRAIL-42 --days=7 --page=1 --json
bin/magento kramkit:msi:source-changes --source=north --days=30 --strict
```

The report reads a single snapshot, including resolved incidents. The 1,000-watch limit applies to the entire monitor, even with exact filters. Exact SKU or website filters match case and restrict which saved histories the report loads. Each page contains up to 25 changes, newest first. Page numbers past the last page return the last page. Repeated requests for the same SKU, or websites sharing a stock, can observe the same source change. Count distinct SKUs or watches to measure scope. Adding the displayed changes together would double-count warehouse activity.

The version 1 JSON summary counts matching changes, distinct SKUs, watches and sources across all pages. Coverage describes the most recent source sample of all watches matching the SKU and website filters before applying the time range and source filter. A stale sample is more than 60 minutes old and is also counted in its coverage category. The event time is the observation time. A limited or unavailable reading can coexist with an older retained change. A watch with unreadable saved observations counts as unavailable and contributes no changes.

The command reads saved data only. Exit 0 means the report ran, 1 means the read failed and 2 means a filter is invalid. With `--strict`, a matching observation anywhere in the filtered result returns 3. An empty result leaves open the possibility of changes between readings.
