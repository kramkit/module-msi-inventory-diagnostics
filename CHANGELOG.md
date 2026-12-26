# Release notes

## 1.0.0-rc.1 — 2026-12-26

Public release candidate for staging and merchant acceptance. The runtime files match the locally tested 1.0.0 build.

The [upgrade from 0.9](README.md#install-on-a-test-store) preserves the existing tables and saved profile. Scheduled scans remain opt-in.

- Monitor and batch decisions skip event metadata and order lookups when the indexed reservation probe already proves that the ledger is partial. Full reports retain the sample and the native quantity checks.
- Exact source history filters transfer matching evidence only. Early pages retain a smaller sorting window while preserving coverage, order and final-page behavior.
- The monitor shows the shortest scheduled rotation and warns when the selected workload cannot meet the age target. A manual batch requested within 10 seconds of the last batch returns a retry message immediately.
- An unreadable watch is flagged and skipped. The scheduled summary and manual result identify the first affected ID. Review [strict mode](docs/monitor-cli.md) and [retention](docs/monitor-admin.md) before enabling automation.
- Added a [decision parity check](Test/Integration/decisions.php) and [load measurements](docs/load-1.0.md). See [local verification](docs/verification.md) for the supported test scope.

## 0.9.0-alpha.1 — 2026-12-26

Local prerelease for Magento Open Source. The [upgrade](README.md#install-on-a-test-store) keeps both monitor tables unchanged.

- Start new monitor settings on Quiet. Preserve saved workload choices. Set an optional [host load limit](docs/monitor-admin.md#host-load-limit) to skip scans on busy cron hosts. Prioritize a waiting watch when the previous catalog visit consumed the time budget.
- Defer remaining scheduled work after three consecutive items taking at least 100 ms. Show the reason in Admin and CLI. Skip duplicate scheduled scans for 60 seconds after a recorded pass.
- Share two non-waiting slots across six expensive Admin reports. Review the [controls](docs/performance.md#protect-shared-capacity) and [parallel HTTP tests](docs/load-test.md).
- Read [source evidence](docs/report.md#interpretation) from bounded MSI projections. Mark totals unavailable beyond 500 stock links or 500 items per SKU. Keep native sales decisions independent.
- Preserve [reservation evidence](docs/holds.md) on large ledgers by looking up bounded groups of signed quantities. Mark partial samples explicitly.
- Rank [inventory demand](docs/demand.md) using one database statement with the existing order and item caps. Avoid transferring large ID lists to PHP.

## 0.8.0-alpha.1 — 2026-12-26

Local Magento Open Source prerelease. Review the [upgrade steps](README.md#install-on-a-test-store) for two new columns on the module's schedule table.

- Choose **Quiet**, **Balanced** or **Extended** in [Inventory Monitor](docs/monitor-admin.md#scope-and-load) or the [CLI](docs/monitor-cli.md). Review the latest scheduled pass independently of manual runs. Progress is saved once per batch. Three consecutive failed probes stop the pass.
- Keep routine Admin pages off the watch table. The authorized banner uses a short-lived cache flag. The dashboard still reads live data. Idle retention skips write statements when nothing is due.
- Limit [reservation samples](docs/holds.md) on busy systems and reject [demand windows](docs/demand.md#workload-limits) beyond 10,000 orders or 50,000 lines before ranking.
- Stream saved watches for incidents and source changes. Inspect [performance evidence](docs/performance.md) and run the new read-only [storefront check](Test/Integration/storefront.php) on a test installation.

## 0.7.0-alpha.1 — 2026-12-26

Local Magento Open Source prerelease. No schema changes from 0.6. Review the existing order and Sales view grants before upgrade.

- Open [Order Reservation Trace](docs/orders.md) directly from a sales order. Compare the retained balance to [invoices, shipment sources and credit memos](docs/fulfillment-history.md).
- Find aging holds, missing expected reservations and nonzero final balances in the [Order Hold Queue](docs/hold-queue.md). Filter by website, age, lifecycle and exact order item SKU.
- Verify Magento’s raw inconsistency output with [Reservation Discrepancy Review](docs/reservation-review.md). Spot opposite signed quantities across stocks and distinguish missing history from a changed quantity.
- Inspect up to 10,000 candidate rows on one busy stock within the existing 32,000-row sample limit. Incomplete coverage suppresses inferred differences.
- Download [order evidence](docs/support.md#order-evidence) with report-local aliases and independent coverage flags. Orders, documents and reservations remain read-only.


## 0.6.0-alpha.1 — 2026-12-26

Local Magento Open Source prerelease. Existing tables and monitoring settings are preserved. The package requires Magento_InventoryLowQuantityNotification.

- Check source-level notification thresholds, their provenance and exact shortfalls in Admin or CLI. See [Source Health](docs/source-health.md).
- Inspect [source changes](docs/source-history.md) across saved requests or within one watch, including changes that leave the total unchanged. Existing watches need a fresh baseline.
- [Recheck an incident](docs/recheck.md) with one explicit operation for up to 25 requests. Admin checks the reviewed membership and observations again under the monitor lock. Each result reports the earlier and resulting state.
- Review [upgrade and role guidance](README.md#install-on-a-test-store) and [local verification](docs/verification.md) before testing.

## 0.5.0-alpha.1 — 2026-12-26

Local Magento Open Source prerelease. The module schema is unchanged from 0.4. Refresh generated code, Admin static assets and caches. Review existing monitoring and order view grants.

- Rank recent website demand by distinct order count. Identify simple SKUs missing a one-unit guest watch and review a selection in Admin.
- Preview a CSV watch list in Admin or CLI. Recheck the proposed additions and save their first observations together. Repeated requests preserve existing history.
- Send only deteriorated purchase requests from Inventory Comparison to a watch list preview.
- Group saved incidents across monitor pages, identify affected SKUs and websites and inspect one watch by ID. New confirmations preserve the original stock ID separately from later observations.
- Inspect the native monitor cron record and latest batch separately. Require schedule evidence and check ages from the CLI.

## 0.4.0-alpha.1 — 2026-12-26

Local prerelease for Magento Open Source. Upgrading from 0.3.0-alpha.1 keeps the existing tables and diagnostic schema. Refresh generated code, caches and Admin assets. Review access to stock mappings and private snapshots under the existing diagnostics view permission.

- Save scoped requests in Admin or CLI and repeat them after an import. Inspect changes in purchase decisions, source quantities and inventory settings. Flag regressions or all differences in automation.
- Follow website assignments to stocks and sources. Identify missing routes, shared stocks and websites relying on one enabled source.
- Rehearse a warehouse outage from the network report or fulfillment command. See lost options, remaining physical allocations and shortages by SKU without changing inventory.
- Review check age across all watch states and pages. Use an explicit maximum age to detect gaps in monitoring. Batches can check up to 100 watches while reserving time for catalog discovery.

## 0.3.0-alpha.1 — 2026-12-26

Local prerelease for Magento Open Source. Apply the declarative schema upgrade before using the monitor. Existing watches retain their original default scope. Refresh generated code, static assets and caches. Review role grants for Warehouse Reconciliation. The regular diagnostic report remains at schema 2.

- Follow a SKU to holding orders and trace a specific order under separate inventory and sales permissions. Compare order-time and current SKUs and flag changes observed during the trace.
- Check the physical coverage of a basket separately from Magento's quantity decisions. See an illustrative allocation for eligible requests. Automate acceptance or require one source with the CLI.
- Reconcile a warehouse export with source items in Admin or CLI. Inspect per-source differences and filter matched rows in Admin.
- Save independent store and customer group watches. Review recent changes and acknowledgments next to the earlier and latest observations.
- Download a fresh redacted diagnosis in Admin or use `kramkit:msi:diagnose --redacted`. Review the retained quantities before sharing.

## 0.2.0-alpha.1 — 2026-12-26

Local prerelease for Magento Open Source. Run the schema upgrade before using the monitor. Update JSON consumers for [diagnostic schema 2](docs/report.md). Review the new permissions with existing roles, especially roles that inherit all inventory permissions.

- Select an active store and a customer group for inventory quantity limits. See a Magento-verified alternative when one is available, then rerun the complete check for that quantity.
- Start on the product edit page or choose a specific configurable, grouped or bundle component. Keep the original request scope.
- Inspect indexers, changelogs, index cron and reservation consumer evidence separately from product decisions.
- Trace a single order across retained stocks under two permissions. See uncovered evidence, individual signed movements and per-stock balances.
- Run bounded, opt-in catalog discovery and manual watches. Confirm repeating signals, inspect changes, acknowledge incidents, stop further scheduled checks and verify recovery in Admin or CLI.
- Check CSV input through a separate read-only command with line-by-line JSON output.
- Reduce source lookups and limit reservation metadata reads. Show validation feedback on the same request that failed.


## 0.1.0-alpha.1 — 2026-12-26

Initial local pilot for Magento Open Source with Multi-Source Inventory.

- Compare the same SKU and requested quantity across storefront websites in Admin or through the CLI.
- Separate catalog assignment and product status from native MSI decisions, stock flags, source eligibility, thresholds, backorders and cart limits.
- Review signed reservation balances with a bounded order-state summary that omits order and customer identifiers.
- Export a versioned JSON result and use strict exit codes for repeat checks.

The pilot has no inventory write actions. Production acceptance, authenticated role testing and broader version compatibility remain open.
