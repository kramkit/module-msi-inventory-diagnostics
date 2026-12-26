# KramKit MSI Inventory Diagnostics

Investigate why a particular quantity of a product is available on one website and rejected on another. Magento Admin and the CLI use the same inventory checks. This release candidate targets Magento Open Source. See the [tested environments and release limits](docs/verification.md) before deployment. Inventory, catalog and order records remain read-only. The optional monitor stores its own settings and observations locally.

| Operator question | Start here |
|---|---|
| What happened during concurrent storefront and Admin traffic? | [1.0.0 load tests](docs/load-1.0.md) |
| How do I limit scheduled load and check storefront isolation? | [Performance and workload](docs/performance.md) |
| Why did Magento reject this quantity? | [Single product report](#try-a-diagnosis) |
| Which variant or kit item is affected? | [Product components](docs/products.md) |
| Which orders still hold this SKU? | [Holding orders](docs/holds.md) |
| Which older orders need attention? | [Order Hold Queue](docs/hold-queue.md) |
| Which source shipped each item, and what was refunded? | [Fulfillment History](docs/fulfillment-history.md) |
| Does a native reservation warning still match the order? | [Reservation Discrepancy Review](docs/reservation-review.md) |
| Which source is below its notification threshold? | [Source Health](docs/source-health.md) |
| Which warehouses changed even though the total stayed the same? | [Source Changes](docs/source-history.md) |
| Which websites depend on a single source? | [Inventory Network](docs/network.md) |
| Would the remaining sources cover this basket during an outage? | [Outage rehearsal](docs/fulfillment.md#warehouse-outage-rehearsal) |
| Can one source cover these items? | [Fulfillment Check](docs/fulfillment.md) |
| Which warehouse records differ from Magento? | [Warehouse Reconciliation](docs/reconcile.md) |
| What can I share with support? | [Redacted JSON](docs/support.md) |
| Did fulfillment release the hold on the right stock? | [Order Reservation Trace](docs/orders.md) |
| Are index updates and the reservation queue keeping up? | [Infrastructure evidence](docs/health.md) |
| Which purchase requests got worse after an import? | [Inventory Comparison](docs/comparison.md) |
| Can I check a list of requests now? | [CSV batch checks](docs/batch.md) |
| Which frequently ordered items have no guest watch? | [Inventory Demand](docs/demand.md) |
| How do I monitor many purchase requests at once? | [Watch List Import](docs/watchlist.md) |
| Which requests are affected by the same signal? | [Inventory Incidents](docs/incidents.md) |
| Can I verify the affected requests together? | [Group recheck](docs/recheck.md) |
| Has this failure persisted or recovered? | [Inventory Monitor](docs/monitor-admin.md) and [monitor CLI](docs/monitor-cli.md) |

## Try a diagnosis

Open **Stores → Inventory → MSI Inventory Diagnostics**. Enter a SKU, choose a website or compare all storefront websites, and enter the quantity a shopper tried to buy. Select **Run diagnosis**. Follow a website link in the comparison table to inspect the first blocker, suggested action and original Magento messages. Expand the stock, source and configuration sections to check the evidence.

Choose **Store view and customer group** to reproduce a specific quantity rule. A store narrows the report to its own website. Group 0 represents guests. If a quantity fails and Magento accepts a different amount in the same scope, choose **Run diagnosis for this quantity** to inspect it. The retry leaves stock unchanged.

For example, suppose the stock data shows 10 and the net reservation balance is −1.25. With a zero threshold the displayed salable quantity can be 8.75. If eligible sources have only 7, their balance after reservations is 5.75. Magento can reject a request for 6. Check the source import and stock index before adjusting any quantities. Repeat the same request once processing finishes.

- **Pass** means the website assignment, scoped product status and both native salability checks passed without a warning.
- **Blocked** means at least one check established a blocker. A website can have a positive stock result for a product outside its catalog.
- **Review** means the decisions passed but an observation needs attention.
- **Unknown** means a decision could not be established. For a configurable parent, run the check on the selected child SKU.

A zero is an observed value. Unavailable fields mean the check was unsupported, data was absent or a read failed. Multiple websites can share a stock. Adding their results together would double count inventory.

## Investigate an order

From a Magento sales order select **Trace reservations and shipments**. Check each SKU on each stock and expand the shipment lines. For example, if four units were ordered and two shipped, a remaining balance of −2 can be correct. If the order is final, investigate any retained nonzero balance on either stock even when the two balances cancel each other out.

Start without an order number in **Stores → Inventory → Order Reservation Trace**. Choose **Order Hold Queue** for an age and website search or **Reservation Discrepancy Review** to verify raw output from Magento’s read-only listing. Before sharing an investigation, check the [order evidence export](docs/support.md#order-evidence) for sensitive quantities.

## Command line

Run from the Magento root, substituting a catalog SKU and website code.

```sh
php bin/magento kramkit:msi:diagnose TRAIL-42 --qty=6
php bin/magento kramkit:msi:diagnose TRAIL-42 --website=base --qty=2.5 --json
php bin/magento kramkit:msi:diagnose TRAIL-42 --store=default --group=0 --qty=1 --strict --json
php bin/magento kramkit:msi:diagnose TRAIL-42 --qty=2 --redacted
php bin/magento kramkit:msi:batch --strict < requests.csv
printf 'sku,qty\nTRAIL-42,2\nTRAIL-43,1\n' | php bin/magento kramkit:msi:fulfillment --website=base --strict --json
php bin/magento kramkit:msi:reconcile --strict --json < warehouse.csv
php bin/magento kramkit:msi:monitor list --filter=open --json --strict
```

Omit both website and store to compare up to 20 websites. Larger installations must select one code. Use a positive quantity from 0.0001 through 99999999.9999 with a decimal point and at most four fractional digits. The default is 1. Input SKUs may contain up to 64 Unicode characters. Reports use the SKU casing stored by Magento.

For a single diagnosis, a completed command returns 0. With `--strict`, any website outside Pass returns 3. An execution failure returns 1 and a diagnostic input error returns 2. The [JSON contract](docs/report.md) defines the fields. Use status and finding codes for automation, since translated messages can change.

## What the evidence means

- Each website uses its default active store view unless a different active view is selected. The product’s website assignment and enabled status are checked separately from the website-to-stock link.
- The source total includes only linked, enabled, in-stock source items. The [evidence limits](docs/report.md#interpretation) are 500 links per stock and 500 source items per SKU. Larger sets leave the breakdown and total unavailable. Details also show unlinked items and linked sources without this SKU. Stock data comes from Magento and can include legacy fallback data on default stock.
- The arithmetic uses the stock data quantity plus the signed reservation sum minus the out-of-stock threshold. A disabled stock flag, backorders, unmanaged stock and quantity rules can change the outcome. The native quantity-specific result takes precedence over any arithmetic prediction. Native errors can describe several conditions in the same chain.
- The full reservation total comes from MSI. The order summary uses a [bounded sample](docs/holds.md) of up to 500 events per SKU and stock. Open holds can be expected. A finished-order balance, a positive total or an unresolved event is a reason to investigate. Ambiguous increment numbers, unrecognized events and missing orders remain unresolved. When the sample is incomplete or the totals changed during the read, the report suppresses conclusions about individual finished orders.
- Before considering a repair, verify the order history with Magento’s read-only `php bin/magento inventory:reservation:list-inconsistencies` command. The module never creates compensations, deletes reservation events, edits stock or runs an indexer.

A selected customer group changes the inventory minimum for the request. The service does not sign in as a shopper or reproduce a particular quote, custom options, catalog permissions, payment, shipping or third-party checkout rules. A component check uses the requested quantity for that SKU. Concurrent order activity can change the data between service calls.

## Verify an inventory change

Before an import, save a snapshot of the affected requests in **Stores → Inventory → Inventory Comparison**. Include a guest checkout quantity and an important wholesale minimum. After indexing, upload the snapshot to see changed decisions, stock flags, reservations and individual source quantities. Open a changed request to investigate. Keep the snapshot private. It contains business identifiers and quantities.

For a planned warehouse closure, open **Inventory Network**, locate the stock serving the affected websites and expand **Rehearse a source outage**. Select the website and source, then enter basket quantities. Compare the live physical coverage with the remaining sources and review shortages. Magento's purchase decisions always describe the live setup.

## Investigate a warehouse discrepancy

1. Paste the warehouse CSV into **Warehouse Reconciliation**. Check the source code, SKU, quantity and item status. A negative delta means the feed has fewer units than the Magento source item. Compare only rows from the same inventory snapshot.
2. Choose **Diagnose SKU** to inspect website assignment, the stock link, excluded sources and the salable balance. If the reservation balance explains the gap, select **View orders behind reservations** and **Trace order**. Check the order's shipments and invoices before proposing a correction.
3. In **Fulfillment Check**, paste the actual item quantities. Inspect physical coverage and the Magento purchase decision separately. A source can have stock while a reservation or minimum quantity rule blocks a sale. Illustrative allocations never reserve units or select a carrier.
4. After the next import, rerun the same feed and product request. Use **Download redacted JSON** on the product report if another team needs evidence. Review the remaining commercial data before sharing.

## Protect frequently ordered items

1. Open **Stores → Inventory → Inventory Demand**. Choose a website and a recent sales period. The report ranks eligible SKUs by distinct order count. Select items missing a one-unit guest check and choose **Preview selected watches**. Adjust the quantities or scope in the CSV and preview again if necessary.
2. In **Watch List Import**, check the proposed additions and confirm the import. Each new watch gets an initial reading. Existing manual watches retain their history. Scheduling stays in its current state.
3. Open **Inventory Monitor**. Run a batch manually or enable scheduling. Check the latest batch, **Schedule evidence** and the ages of the observations. A successful cron invocation can skip an inventory batch.
4. Open **Inventory Incidents** to review confirmed groups. A common stock warning can span websites. A rejected quantity can depend on the selected store view and customer group. Open the affected watch to inspect its evidence and recheck after the issue is addressed. Two clear checks confirm recovery.

For regression checks, open **Inventory Comparison** after an import and choose **Preview watches for worse decisions**. This transfers the affected requests, including quantity and scope, to the same review step. No watches are added until confirmation.

## Investigate a warehouse change

A website still shows 20 units after a warehouse update. Open **Inventory Monitor → Source changes** to see whether one source fell from 12 to 3 while another rose from 8 to 17. Open the watch to inspect its decision and select **Check low quantity thresholds**. A threshold of 5.5 gives a shortfall of 2.5 units on the first source. Use the same action under **Source assignments** in a product report for a live check without a watch.

After the underlying issue is addressed, choose **Preview Group Recheck** on the incident. Review the affected requests and explicitly confirm one new check per watch. The results show the state before and after each check. One clear observation starts recovery. A later clear check confirms it.

```sh
php bin/magento kramkit:msi:source-health --sku=TRAIL-42 --website=base --strict --json
php bin/magento kramkit:msi:source-changes --source=north --days=7 --json
php bin/magento kramkit:msi:incidents --json
php bin/magento kramkit:msi:recheck --group='website:base:::quantity_rejected' --json
```

Use the actual group ID from the incident report. CLI recheck previews by default. Source history is sampled and bounded. Several watches can record the same change. An observed change alone does not trigger a new incident.

## Set up monitoring

Choose **Monitor this request** on a source-managed product report, or open **Stores → Inventory → Inventory Monitor** and add a watch. Each watch preserves the selected website, store view, group and quantity. A guest watch and a wholesale watch can run side by side. Save a catalog website separately if you want discovery. Choose **Run batch** for one pass through a bounded set of items. **Enable scheduled checks** opts in to periodic checks. Pausing does not prevent manual rechecks or housekeeping.

Two consecutive checks with the same warning or blocker codes confirm an incident. Two consecutive clear readings resolve it. Operators can acknowledge an incident, compare the latest reading to the prior distinct one and review up to 12 recent state or finding changes. Monitor results stay in Magento. New settings start with Quiet for a one-second batch budget and up to 20 watches. Balanced allows two seconds and up to 100 watches. Set an optional [cron host load limit](docs/monitor-admin.md#host-load-limit) to defer scans during peak load. Extended allows twelve seconds. [Workload limits](docs/monitor-admin.md#scope-and-load) apply between items. Check the freshness counts across all states and pages. Use `php bin/magento kramkit:msi:monitor list --strict --max-age=60 --json` to flag open alerts, stale checks and watches that have never been checked.

## Install on a test store

Install the exact prerelease from the Magento project root on staging. Configure Adobe Commerce Marketplace repository access if the project still needs to resolve Magento dependencies.

```sh
composer require kramkit/module-msi-inventory-diagnostics:1.0.0-rc.1
```

Then follow the setup and validation steps below. Keep one module installation per store.

Use a Magento Open Source test installation with MSI, its Admin UI, sales, reservations and configuration modules enabled. The verified local environment uses Magento Open Source 2.4.9 with PHP 8.4 and 8.5. Follow the PHP and extension requirements of the installed Magento release. The module uses Magento’s request-local legacy item cache to isolate per-store settings. Recheck that adapter and the native add-to-cart quantity service before supporting another MSI version.

Copy this directory to `app/code/KramKit/MsiInventoryDiagnostics` on a test installation. Use the normal deployment workflow for that installation. Review any pending schema changes before running the platform-wide upgrade.

```sh
php bin/magento module:enable KramKit_MsiInventoryDiagnostics
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
php bin/magento cache:clean
```

For **0.9.0-alpha.1 → 1.0.0**, back up both monitor tables, record the active profile and pause scheduled checks. Replace the complete package and run the deployment steps above. No new table, permission or cron entry is required. Verify the watch count, cursor, last scheduled activity and a guest diagnosis. Run the [decision and isolation checks](docs/performance.md#repeatable-checks). Review the expected rotation time before restoring the prior schedule. Allow 10 seconds after any completed batch before a manual batch. Review [monitor exit codes](docs/monitor-cli.md) if you automate checks.

To roll back to 0.9, keep checks paused, restore the previous files and rebuild generated code, Admin assets and caches. Verify the same watch IDs and schedule settings before resuming. Retain the backup until acceptance. Restoring the database backup would discard observations recorded since the backup. Diagnose any unreadable history before reverting to a version without the per-watch safeguard.

For upgrades from 0.8.0-alpha.1, pause the schedule, replace the files and rebuild generated code, configuration caches and Admin assets using the installation steps above. No schema migration or new permissions are required. Check a diagnosis, a demand report and the monitor before restoring your schedule. Test any custom source providers against the [persisted source evidence](docs/report.md#interpretation). The scheduled status can report `slow_checks`, `host_busy` and `load_unavailable`. Roll back by restoring the prior package, generated code and caches together.

For upgrades from 0.7.0-alpha.1, back up both module tables and note whether scheduling is enabled. Pause it during deployment and follow the steps above. The declarative upgrade adds `profile` and `last_scheduled` to `kramkit_msi_schedule`. No core tables or indexes are changed. Verify watch counts, select a workload, then restore the intended scheduling state. Existing schedules start with Balanced limits. `--require-schedule` requires a real scheduled batch after upgrade. For rollback, preserve a current backup, restore the earlier package and rebuild code and assets. Check the planned schema changes before reverting any columns. Earlier versions do not use the two new fields.

For upgrades from 0.6.0-alpha.1, replace the package, regenerate dependency injection code, deploy fresh Admin assets and clean caches. The schema and watch format are unchanged. Review grants for the order queue, fulfillment documents, discrepancy review and order evidence download. Sign in again after changing permissions. To roll back, restore the previous package and rebuild generated code and assets.

For upgrades from 0.5.0-alpha.1, verify that Magento_InventoryLowQuantityNotification is installed and enabled. Replace the package, regenerate dependency injection code, deploy clean Admin assets and refresh caches. The module tables are unchanged. Existing watches start source history at their next eligible reading. Monitoring access includes retained source codes and grouped rechecks. Review these grants before rollout. Preserve the watch tables before rolling back because an older release can discard the new source history on its next observation.

For upgrades from 0.4.0-alpha.1, replace the files, regenerate dependency injection code, deploy the updated Admin styles and JavaScript to a clean static output directory and refresh caches. No module table changes are required. Existing monitor operators can import watches and review grouped incidents. Operators who also have native order view access can read aggregate demand. Review both grants before deployment. Earlier incident history uses retained evidence when the original stock ID is unavailable. Preserve the monitor tables before rolling back the application files, generated code and assets.

For upgrades from 0.3.0-alpha.1, replace the files, refresh generated code and caches, and deploy Admin assets to a clean output directory for this module. The module has no schema changes in this version. Existing diagnostic readers gain access to Inventory Network, Inventory Comparison and private snapshots. Review role grants and monitor batch load before enabling scheduled checks. To roll back, restore the previous package and rebuild generated code and assets. Retain snapshots separately for a compatible release.

For upgrades from 0.2.0-alpha.1, replace the files and run the deployment steps above. The watch key gains store and group columns. Existing watches keep their default context. Refresh generated code, static assets and the action list cache. Start with a clean static output directory for this module in the new release. An incremental static deployment can retain older CSS. Review the new warehouse permission. Before rollback, preserve the watch tables and reconcile any entries that share the old key.

On upgrade from 0.1.0-alpha.1, replace the module files, run the deployment steps above and update consumers for [JSON schema 2](docs/report.md). Review inherited roles and sign in again after changing permissions.

| Permission under Stores → Inventory | Access |
|---|---|
| MSI Inventory Diagnostics | Product reports, Source Health, source quantities, health evidence, redacted export, Inventory Comparison, private snapshots, Inventory Network and Fulfillment Check |
| Warehouse Reconciliation | Compare a CSV feed with source items. Opening a product report also requires MSI Inventory Diagnostics. |
| Trace Inventory Reservations by Order | Order trace, sales order shortcut, fulfillment documents, hold queue, discrepancy review and redacted order download. All require Magento Sales → Operations → Orders → Actions → View. Opening holding orders from a product report additionally requires MSI Inventory Diagnostics. |
| Manage Inventory Monitoring | Read and change all watches and catalog scan settings, import requests, read source changes and recheck grouped incidents. Inventory Demand additionally requires Sales → Operations → Orders → Actions → View. |

Use trusted administrative roles. CLI access follows local OS permissions. Treat SKUs, stock levels and extension-supplied messages as business data. Order numbers stay out of normal product reports and monitor snapshots. There is no public endpoint, storefront asset or external telemetry.

The declarative schema creates `kramkit_msi_watch` and `kramkit_msi_schedule`. Both are empty on installation. A cron job checks for opt-in and performs [retention](docs/monitor-admin.md) every five minutes. Pause monitoring before removal. Back up the two tables if needed. Review Magento's pending declarative schema changes before an upgrade with the module disabled, as that operation can remove its data.

## Verification

With Magento development dependencies installed and generated factories available after DI compilation, run the following from the Magento root. For the integration check select a quiet test catalog with at least two websites and a source-managed SKU on the first website.

```sh
module=app/code/KramKit/MsiInventoryDiagnostics
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap "$module/Test/bootstrap.php" "$module/Test/Unit"
php "$module/Test/Integration/storefront.php" default TRAIL-42
php "$module/Test/Integration/compare.php" TRAIL-42
php "$module/Test/Integration/workflows.php" base TRAIL-42
php "$module/Test/Integration/operations.php" base TRAIL-42
php "$module/Test/Integration/sources.php" base TRAIL-42
```

The integration check compares combined results with separate website checks in reverse order. It verifies that a store and guest group simulation restores the calling store and cached SKU. The workflow check needs a simple product with two units available to guests. It verifies network routing, source exclusion, snapshot replay and change detection, combined requests, illustrative allocation, simulated warehouse discrepancies and redacted output without writing inventory. The operations check reads recent aggregate demand, previews a duplicate request and validates monitor counts, schedule evidence and incident membership without saving watches. The source check validates live threshold calculations, compares saved changes to focused watches and previews the first available incident group without applying it. See [local verification](docs/verification.md), the product plan for the remaining release gates and [release notes](CHANGELOG.md) for the pilot scope.
