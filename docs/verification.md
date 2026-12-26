# Local verification

## 1.0.0 · 26 December 2026

This local package was exercised on Magento Open Source 2.4.9. The dependency ranges in Composer are broader than this test matrix. Live merchant acceptance and compatibility with other MSI builds remain open. Review the remaining gates before public distribution.

### Installation and recovery

- On MySQL 8.4.8 with prefixed tables, the upgrade from 0.9.0-alpha.1 preserved 1,000 watches, the saved Balanced profile, catalog scope, cursor, last scheduled evidence, source quantities and the 609,002-row reservation count. The upgrade test ran with scheduled checks paused.
- Restoring 0.9 files, regenerating module classes and cleaning caches on the test store left the schema current. Its operations check read all 1,000 watches. After the 1.0 package was reapplied, the ordered watch, schedule and source item hashes and reservation count still matched. Dependency injection compilation and Admin static deployment for en_US passed.
- A fresh installation on MariaDB 12.3.4 without a table prefix retained Magento two-factor authentication. The schema was current, the watch list empty, the profile Quiet and scheduling paused. The same synthetic stock and watch volumes were then populated and reindexed.
- The archive check included the KramKit package validator, rendered Markdown and relative links. The versioned package resolved offline with the Magento Open Source 2.4.9 lock metadata. This check used a local Composer package repository.

### Checks and limits

- PHP 8.4.18 and 8.5.3 each passed 660 unit tests with 8,066 assertions and syntax checks for 243 PHP files and templates. Magento coding standards passed on runtime PHP and templates. Composer validated the manifest.
- The [storefront check](../Test/Integration/storefront.php) found no newly loaded module classes or monitor queries during native salability checks. The default and regional store views executed 14 and 15 SQL statements respectively. The [decision check](../Test/Integration/decisions.php) compared manual and automatic evidence with full diagnoses on both complete and partial ledgers.
- Store and group restoration, routing, outage exclusions, allocation, import comparison, redacted evidence, read-only watch list preview, incident grouping, source status and change filters were exercised. A transaction with one order for three units and one canceled returned two units in the demand report.
- With 30 unreadable histories at the head of the queue, both databases preserved those rows and advanced to readable watches. The MySQL pass checked 20. A cold MariaDB pass under heavy host load checked one and stopped after 1,967 ms. The Quiet deadline is cooperative. A separate selection crossed 998 unreadable candidates to find a readable entry. Exact filters still rejected a monitor exceeding 1,000 entries.
- A signed-in Admin check followed the warning to the affected watch, verified that recheck and acknowledgment were hidden, and confirmed the removal option. The CLI reported the watch flag and returned exit 3 in strict mode. An immediate manual retry on MariaDB used three SQL statements with no probes, watch queries or data changes. Pause and a single recheck were still available. A batch became eligible at the ten-second boundary.
- The [load report](load-1.0.md) records the 0.9 comparison, a development run that exposed repeated manual work and the 969-response final traffic test. These measurements do not establish production performance. No payment or live order was submitted.

### Full single-website diagnosis

Each [benchmark](../Test/Integration/benchmark.php) made one initial call followed by 40 calls across eight SKUs with a partial 500-event sample. All 40 warm decisions in each run returned review status. Times are milliseconds inside the service after Magento bootstrap. The MySQL runs used compiled code and a local socket. MariaDB ran in a container over TCP with generated-on-demand classes while unrelated host workloads were high. The setups and contention differed, so these results cannot rank database engines.

| Database | PHP | First | Warm median | Warm p95 |
|---|---|---:|---:|---:|
| MySQL 8.4.8 | 8.4.18 | 68.57 | 6.09 | 6.44 |
| MySQL 8.4.8 | 8.5.3 | 80.38 | 5.48 | 5.80 |
| MariaDB 12.3.4 | 8.4.18 | 1950.77 | 143.28 | 993.09 |
| MariaDB 12.3.4 | 8.5.3 | 1536.40 | 194.61 | 756.98 |

## 0.9.0-alpha.1 · 26 December 2026

The [load report](load-test.md) records separate and simultaneous comparisons, warm-up problems, all response counts, SQL observations and tail latency. The final simultaneous comparison used twelve clients on the same six PHP workers. There were 390 responses with the module disabled and 389 enabled and idle. All passed. Scheduled work can still compete with checkout and Admin traffic. Keep it paused until a store-specific comparison meets the operator's thresholds.

### Application checks

- The 0.8.0-alpha.1 upgrade on Magento Open Source 2.4.9 with prefixed tables retained 1,000 watches and 601,002 reservation fixtures. The HTTP exercise added 8,000 offsetting synthetic events on the tested products. DI compilation, database status and en_US Admin deployment passed. All 16 deployed scripts and styles matched the package. The six protected services had generated interceptors.
- A clean installation without a table prefix kept Magento two-factor authentication enabled and had a current database schema. The monitor started paused on Quiet with no watches or saved runs. The first resume kept Quiet. Saving Balanced and pausing preserved that choice. The HTTP test installation omitted the two-factor modules. Interactive two-factor login remains untested.
- Both PHP 8.4.18 and 8.5.3 passed 633 unit tests and 6,832 assertions and syntax checks on 240 PHP and template files. Runtime code passed Magento coding standards. All JavaScript files passed syntax checks. The package passed Composer validation. The local Composer executable issued its own PHP deprecation notices.
- The [isolation test](../Test/Integration/storefront.php) found no newly loaded module class or monitor SQL on either website. The [comparison](../Test/Integration/compare.php), [operations](../Test/Integration/operations.php) and [source health](../Test/Integration/sources.php) checks passed on both PHP versions. The default stock's incomplete 1,000-event fixture correctly produced a reservation sample warning. It did not meet the [workflow test](../Test/Integration/workflows.php) requirement for an unconditional pass. The workflow passed with the regional stock and a separate default-stock SKU without the artificial ledger.
- A 40-call single-website service benchmark on eight SKUs with 500 sampled events each returned review status consistently. The first diagnosis took 101.11 ms. Warm median, p95 and maximum were 8.42, 9.06 and 9.77 ms. The process peak was 84.5 MiB. These are in-process timings for an explicit report.
- Authenticated Admin requests verified the load limit field, deferred state, report contention and recovery. The CLI configuration path accepted the test limits. After compilation, a second pause during a delayed check completed in 106 ms including the redirect. The worker stopped after the in-flight product, and three slow successful probes deferred the remaining queue. The host guard changed no inventory or catalog records and preserved the previous actual run time.
- Separate SQL tests covered capped demand, sparse and dense reservations, high source counts and native salability during source overflow. No production data was used. Stable release checks include merchant trials, compatibility and rollback exercises.

## 0.8.0-alpha.1 · 26 December 2026

The [performance report](performance.md) includes the HTTP comparison with the module disabled, separate concurrent worker exercise, report memory measurements and sample limits. All checks used synthetic data. These are local prerelease checks.

### Installation and isolation

- The upgrade from 0.7.0-alpha.1 on Magento Open Source 2.4.9 with MySQL 8.4.8, OpenSearch 2.12 and prefixed tables preserved 1,000 watches, the displayed entries, schedule state, last batch timestamp, cursor and catalog configuration. The workload defaulted to Balanced. The first independent scheduled reading was empty. Magento setup upgrade, DI compilation, en_US Admin static deployment and database status passed. All 16 deployed scripts and styles matched their sources.
- A clean installation without a database prefix kept Magento two-factor authentication enabled. Database status was current. The monitor started paused and empty. Profile changes and invalid input behaved as expected. A paused cron invocation made three monitor-table reads and no monitor-table writes. Interactive two-factor login remains untested. Only the disposable HTTP test installation omitted the two-factor modules. Both installations excluded three unrelated KramKit modules.
- The package passed 588 tests with 6,538 assertions and 235 PHP and template syntax checks on each of PHP 8.4.18 and 8.5.3. Runtime PHP and templates passed the Magento coding standard. The [storefront](../Test/Integration/storefront.php), [comparison](../Test/Integration/compare.php), [workflow](../Test/Integration/workflows.php), [operations](../Test/Integration/operations.php) and [source](../Test/Integration/sources.php) checks ran on both runtimes. The two store views executed 14 and 15 frontend SQL statements with no module table query or newly loaded diagnostics class.

### Management checks

- The Admin operator saved all three profiles and attempted an invalid value. Changes left scheduling, the last pass, cursor and cycles untouched. The CLI saved Quiet and rejected an invalid profile. The workload selector, comparison, last scheduled status and controls were readable on desktop and in a 390-pixel frame with deployed styles. The visual check used a sanitized copy of the rendered content.
- During a deliberately delayed first scheduled probe, another profile save could not take the monitor lock. Pause succeeded in 145 ms including redirect. The worker completed one catalog visit, retained the cursor, did not start a second probe and reported a paused outcome. A later manual batch preserved the earlier scheduled record.
- Two matching failures of a purchase request displayed the generic alert. Acknowledging it removed the banner. Ordinary Admin pages required no direct watch reads. Cache failure and unauthorized roles have separate unit checks.
- In a rolled-back fixture, three consecutive failed product lookups stopped the worker before the fourth. While paused, retention cleared an expired manual observation and removed expired automatic entries. Rollback restored the original 1,000 watches.
- At the demand caps the report counted exactly 10,000 orders and 50,000 units. The next line or order rejected the whole ranking. The database used its native order-item index for the line probe. The optimizer scanned the fixture item table for the final aggregation. A large installation should check its own query plan.
- A retained ledger with 500 events remained complete. With 502 events the newest 500 remained available. Two separate ledgers with 100,000 rows each exercised both the empty and full recent window. Both showed partial coverage. The order trace used the stock, SKU and quantity index with one and multiple SKUs in the fixture.

Independent merchant trials, production load tests, concurrent checkouts and sustained broker or import backlogs remain open. The time budget is cooperative. A running database statement or third-party inventory call can outlast it.

## 0.7.0-alpha.1 · 26 December 2026

The order workflows ran against isolated Magento Open Source 2.4.9 stores with MySQL 8.4.8 and OpenSearch 2.12. All orders, reservation discrepancies, inventory and accounts were synthetic. Only the test harness created or modified fixtures. Admin investigations left the native raw discrepancy listing unchanged.

### Installation and access

- The prefixed database upgrade from 0.6.0-alpha.1 preserved the existing watch. Magento setup upgrade, dependency injection compilation, en_US Admin static deployment and database status passed. All 16 deployed stylesheets and scripts matched the source.
- A clean unprefixed installation kept Magento two-factor authentication enabled. Database status, a disabled monitor, empty history, missing product and missing incident checks passed. Three unrelated KramKit modules were excluded from both installations. For the local HTTP workflow only, the separate disposable Admin installation excluded the two-factor modules. Interactive second-factor sign-in remains untested.
- The packaged suite passed 551 tests and 4,153 assertions on each of PHP 8.4.18 and PHP 8.5.3. The same runtimes passed syntax checks on 231 PHP files and templates and the four [comparison](../Test/Integration/compare.php), [workflow](../Test/Integration/workflows.php), [operation](../Test/Integration/operations.php) and [source](../Test/Integration/sources.php) integration checks. Runtime PHP and templates passed Magento coding standards.
- An operator with order trace and native Sales view grants could use the native sales order shortcut, queue, review and download. Roles with only one of those grants or only product diagnostics each received HTTP 403 on all four direct routes. Review, queue and JSON responses carried private no-store headers.
- Sanitized copies of rendered Admin content with deployed Magento styles were reviewed on desktop and in a 390-pixel frame. The order trace, shipment tables, queue filters and cards, discrepancy lines and the missing-history warning were readable in the inspected areas. This visual check excluded the global Admin navigation and scripted interactions.
- The JSON retained distinct aliases for two stocks and two shipment sources. The checks rejected any fixture order number, SKU, source code, website code, date, buyer email, injected request marker, raw metadata or reservation ID in the export. Quantities remain sensitive.

### Order scenarios

| Scenario | Observed behavior |
|---|---|
| Split fulfillment | One guest order contained four and three units of two products. After invoicing and shipping two and one units respectively from the first warehouse, four movements left exactly two held units per SKU. A second shipment from another source cleared both holds. The trace showed six movements and both shipment sources. |
| Selective return | Magento rejected a direct invoice refund with the offline checkmo method. That attempt created no credit memo. A native offline order refund for one unit of each SKU then created one memo. Only the first item was selected for return. Its first-source quantity rose from 10 to 11. The second stayed at 11. Both second-source quantities stayed at 6. An automated refund through a supported online payment method remains unverified. |
| Concurrent placements | Two separate quote processes placed orders for two and one units of the same SKU. Each subsequent trace attributed a single distinct movement with the correct amount and zero difference. This checks the completed orders. It does not establish atomic reads during a concurrent update. |
| Older orders | A fixed 72-hour search across open and final orders found the nonzero canceled balance and continued to older orders without repeating the first page. Exact filtering isolated a single SKU, including a separate accented SKU test. A pending order with a zero observed balance produced a missing-hold warning. |
| Native listing | The raw listing contained −0.500000 and −1.000000 on two open orders, plus opposing +2.000000 and −2.000000 for one canceled order on different stocks. The review independently matched all four and linked the opposite quantities. A stale line was distinguished from a matching line. Explicit plus signs, decimal commas, duplicates, conflicts, a zero quantity and ambiguous fields were exercised in Admin. |
| Native cleanup | Magento’s reservation cleanup job removed the fulfilled order’s six rows and both opposing rows of the canceled order. The native listing then contained two lines. On resubmitting the earlier four, the review matched two and reported missing retained history on two, while keeping the cross-stock links. The fulfilled order still showed both shipment documents and the credit memo. This fixture demonstrates why disappearance alone cannot confirm a repair. |
| Shared order number | Two store views temporarily shared an exact order number. The unscoped trace required a store view. The raw review could not resolve the order. Both scoped traces left the increment-only reference unresolved and suppressed inferred differences. |
| High-volume SKU | Synthetic unrelated rows increased the single-stock candidate count to 10,000. The full read still attributed the correct remaining unit. At 10,001 the report and download marked coverage incomplete and omitted the calculated difference. Production throughput remains unmeasured. |

### Repeat a store acceptance check

Use a disposable store with two linked sources and synthetic orders. Keep the native listing private. Capture the initial quantity on each source, compare a partially shipped order to the [order trace](orders.md), complete it from the second source and check the [shipment lines](fulfillment-history.md). Verify selected returns against actual source readings. Review known raw lines in [Reservation Discrepancy Review](reservation-review.md) and confirm each sign independently. Open the [hold queue](hold-queue.md) and test website, age, lifecycle, exact SKU and pagination under each planned role. Inspect a [redacted export](support.md#order-evidence) for business identifiers before sharing it. Recheck after normal cleanup. Never create a compensation from a pasted line alone.

## 0.6.0-alpha.1 · 26 December 2026

The release candidate was tested on isolated Magento Open Source 2.4.9 installations with MySQL 8.4.8 and OpenSearch 2.12. The test catalog, administrative users, source changes and monitor entries were synthetic. The tests used no production inventory or customer data.

### Installation and access

- The upgrade from 0.5.0-alpha.1 with prefixed tables preserved four watch records and their displayed observations. A prior watch showed no source baseline until its next check. Magento setup upgrade, dependency injection compilation, en_US Admin deployment and database status passed. Thirteen deployed stylesheets and scripts matched the package. A development build originally changed a public method signature and required clearing an old generated proxy. The delivered implementation keeps that signature intact. The tested upgrade started with generated 0.5 classes present.
- The clean installation used no table prefix, kept two-factor authentication enabled and verified database status, an empty history, a paused monitor and errors for a missing SKU and missing incident group. The disposable Admin workflow installation excluded the two-factor modules. Both installations excluded three unrelated KramKit modules. Interactive second-factor sign-in remains untested.
- The archive passed 461 unit tests and 3,578 assertions on each of PHP 8.4.18 and PHP 8.5.3, plus PHP syntax checks on 202 files. The [comparison](../Test/Integration/compare.php), [fulfillment](../Test/Integration/workflows.php), [operations](../Test/Integration/operations.php) and [source](../Test/Integration/sources.php) checks passed on both runtimes. Magento coding standards passed for runtime PHP and templates.
- Authenticated Admin checks used separate diagnosis-only and monitor-only roles. The diagnosis role received HTTP 403 on source history and group apply. The monitoring role received HTTP 403 on live source health. A full operator followed the product shortcut into the threshold report. Rendered Admin content with Magento styles was checked in desktop and 390-pixel previews. The threshold and recheck grids initially fragmented on narrow screens. Both now use labeled cards and passed a second visual check.

### Source evidence and recovery

| Scenario | Observed result |
|---|---|
| Two websites, two stocks | The default source used a product threshold of 4. The regional stock used a source override of 5.5 and a scoped fallback of 1. A store view from another website returned exit 2. |
| Offsetting changes | Three watched SKUs moved from 12 and 8 units to 3 and 17. The total remained 20. The report showed six changes, two source codes and three distinct SKUs. An exact source filter returned three observations. The shortage on the first source was 2.5 units. |
| Precision and coverage | Equality passed. A 0.0001 shortage, a zero override, a missing item, a disabled source and an out-of-stock item were distinguished. When every assignment was excluded the report requested review without inventing a shortage. |
| Verification controls | An altered confirmation, changed watch evidence, a replayed confirmation and an occupied monitor lock all prevented a new batch. A 27-watch group required an explicit selection. The two Admin page previews selected 24 and 3 disjoint IDs. A 25-watch apply succeeded. |
| Recovery | After the fixture changed to 5.5 and 24.5 units, one Admin confirmation moved two requests to recovery, including an acknowledged watch. A later CLI check resolved both. A separately scoped incident stayed open. Source items, notification settings, reservation rows and schedule state matched before and after these checks. |

### Local measurements

- An isolated Magento import created 1,000 distinct simple products across two websites with three source assignments each. Two passes through the scheduled handler used 500 manual and 500 automatic test entries and ten batches per pass. The first pass captured 1,000 baselines. A transaction changed two warehouse quantities per SKU from 10 and 7 to 8 and 9. The second pass observed 2,000 changes across all 1,000 SKUs. All watches remained clear. Each batch of 100 took 251–418 ms. Peak process memory was 89 MiB. The transaction rolled back and the original settings and watches were restored.
- A separate synthetic snapshot held 24,000 retained changes on 1,000 watches. The final page contained 25 rows and the report counted all observations. Expanding only the requested page reduced extra peak PHP memory from about 69.2 MiB to 22.5 MiB. Four local reads of the optimized report took 64–65 ms.
- The single-website [benchmark](../Test/Integration/benchmark.php) had 40 successful warm calls over three SKUs with no reservation events. The first call took 139.93 ms, warm p50 was 3.11 ms and warm p95 was 3.31 ms.

The scheduled handler ran directly in one process with synthetic watch rows and adjusted check times. The timings exclude web requests, queue backlogs and real cron intervals. They do not establish production throughput, merchant acceptance or superiority over other products.

## 0.5.0-alpha.1 · 26 December 2026

The upgrade fixture started from 0.4.0-alpha.1 on Magento Open Source 2.4.9, PHP 8.4.18 and MySQL 8.4.8 with prefixed tables. It used two storefront websites sharing one stock. Three unrelated KramKit extensions and the two-factor authentication modules were excluded from this disposable Admin installation. All order, stock and schedule changes below were test fixtures. No customer orders or production systems were involved.

The unit suite passed on PHP 8.4.18 and PHP 8.5.3 with 403 tests and 3,091 assertions on each runtime. The read-only [operations check](../Test/Integration/operations.php) and [fulfillment workflow](../Test/Integration/workflows.php) ran on both PHP versions. Magento coding standards passed for runtime PHP and templates.

### Package and permissions

The installed 0.5 archive passed Magento setup upgrade, dependency injection compilation, en_US Admin static deployment and database status checks. Deployed CSS and JavaScript matched the package. The original 0.4 guest watch, a later acknowledgment and the resulting recovery history were preserved. In a separate clean installation without a table prefix, two-factor authentication remained enabled. The empty demand and incident reports, paused monitor, schema status and missing SKU response passed. This installation check excluded the same three unrelated modules. Interactive second-factor sign-in was outside the test.

The development installation was refreshed separately. The preview and reports ran without adding watches. No broad schema changes were applied to that installation.

### From recent orders to a verified recovery

| Exercise | Observed result |
|---|---|
| [Demand](demand.md) | Eight guest orders were placed through Magento quote and order services. One was canceled and one used a second website. The leading SKU on the first website had four distinct orders and six units. The canceled order was excluded. The second website showed its two purchased SKUs. |
| Counting rules | A rolled-back database fixture covered repeated lines, a configurable child with parent and child cancellation counts, a bundle component, a refunded line, an older order, a case-only SKU change and a different product ID. A canceled unit on both parent and child was deducted once. Duplicate lines counted once per order. Refunded units remained in historical demand. |
| [Watch list](watchlist.md) | A selected guest list including a quoted Unicode SKU was previewed in Admin. Editing it after preview prevented confirmation. A new submission added two watches and repeating it left their evidence unchanged. The 50-row Admin preview passed and 51 rows were rejected. |
| Import capacity | Starting with six watches, an invalid list, 501 input rows and 495 new watches were rejected without additions. A 500-row import added 494 distinct synthetic SKUs, retained one manual watch and skipped five duplicates. Repeating the import preserved the saved history. The resulting 500 entries spanned 20 pages. |
| [Incident groups](incidents.md) | Three requests for 90 units initially entered verification. A second reading confirmed them in two storefront scopes. After two source items went out of stock, two new requests were affected. Five confirmed watches shared a stock signal across two websites. The group counts also reflected other simultaneous signals. |
| [Comparison](comparison.md) | The stock change made two of three saved decisions worse. The handoff preserved the two affected requests, an explicit store view and guest group zero. The unchanged row stayed out of the preview. A diagnosis-only role had no import shortcut. |
| Resolution | One alert was acknowledged. After both source quantities were restored to cover the requests, all five watches entered recovery and then resolved on the next pass. The focused watch retained the confirmation, acknowledgment and recovery transitions. |
| Scheduling | A rollback-only cron history fixture exercised missing history, a recorded success without a batch, a successful handler invocation, a missed job and a paused schedule. A paused list returned 3 with `--require-schedule`. This check exercised the handler and stored evidence, without waiting for a production scheduler. |

After compilation, a watch that had been present during preview was removed before confirmation. The import rejected the newly required addition. A fresh preview and confirmation created the two reviewed watches. The retry added none.

### Partial refund and order trace

Two physical items on one test order were invoiced and shipped. Magento rejected a direct partial refund through `RefundInvoiceInterface` with the offline `checkmo` payment method. No credit memo was created by that attempt. The offline Admin credit memo service then refunded one unit of the first SKU with return to stock and two units of the second SKU without a return. Only the first source quantity increased, from 119 to 120. The second remained 74. Demand counts retained the originally ordered six and seven units across orders. The authenticated order trace attributed four movements with zero net balance per SKU. Magento's reservation inconsistency check returned no issues. Direct invoice refunds with a supported payment integration remain unverified.

### Admin checks

Four synthetic Admin roles exercised menu and direct route permissions. A monitor-only operator could review incidents, open a watch and recheck it. Viewing demand also required order view access. A diagnostic reader could compare snapshots but could not import or view incidents. The full operator could rerun the product diagnosis from a focused watch. Restricted requests returned HTTP 403.

Sanitized copies of the five rendered views were inspected at desktop width and 390 pixels. Individual and select-all demand controls enabled the preview, and clearing the selection disabled it. A second inspection verified the adjusted quantity heading and stacked previous and latest evidence on the focused watch. Authenticated submissions were tested separately. Full assistive technology testing, production cron reliability and operator trials remain open.

## 0.4.0-alpha.1 · 26 December 2026

The isolated Magento Open Source 2.4.9 installation used MySQL 8.4.8 with prefixed tables, two websites and two stocks. The starting package was 0.3.0-alpha.1 with a saved guest watch and the schedule paused. Unrelated custom modules and the two-factor authentication modules were excluded. The results do not establish production sign-in compatibility.

The unit suite passed on PHP 8.4.18 and 8.5.3 with 335 tests and 2,541 assertions on each. Both runtimes passed the read-only workflow check for default and custom stock. Magento coding standards passed for runtime PHP and templates. Admin requests used PHP 8.4. After installing the package over 0.3, the Magento upgrade, dependency injection compilation, en_US Admin asset deployment and database status checks passed. The generated Admin styles matched the package. The saved watch kept its store, guest group and quantity, and scheduling stayed paused.

| Exercise | Observed outcome |
|---|---|
| [Request replay](comparison.md) | Five requests, including an already blocked item and a quoted Unicode SKU, were unchanged on immediate replay. Source updates through MSI then produced one worse decision, one improvement, one changed request and two unchanged requests. Strict comparison returned 3. |
| Incomplete and invalid input | Replaying a missing SKU returned 1. An invalid document returned 2. A quantity change with an unchanged decision passed the regression policy and returned 3 under the all-changes policy. Unit checks also distinguished zero from missing evidence and detected transfers with a constant total. |
| [Network](network.md) | The report distinguished disabled and unlinked sources. In a rolled-back scenario, removing one active source produced a warning and removing the last one produced a critical finding. Reassigning a website produced one shared stock and one unassigned stock. |
| [Source exclusion](fulfillment.md#warehouse-outage-rehearsal) | Excluding a warehouse removed one common option and retained the other on a small basket. A larger request still had live coverage and a one-unit simulated shortage. An unlinked source and a mismatched code were rejected. |
| Admin | A viewer downloaded and compared inventory evidence under the diagnostics permission. The restricted monitor, reconciliation, holding order and order trace requests returned HTTP 403. Operator checks covered multipart upload, malformed files, private response headers, scoped diagnosis, recapture and the network shortcut to the fulfillment form. |
| Layout | Sanitized copies of rendered Admin pages with Admin styles were inspected at desktop width and 390 pixels. The network table overflow found at narrow width was corrected and the layout was checked again. Authenticated form submissions were exercised separately. |

### Installation and rollback

A separate clean installation of 0.4.0-alpha.1 used unprefixed tables and kept Magento two-factor authentication enabled. Three other KramKit extensions bundled with the local environment were excluded. The schema was current, the default stock had one enabled source, the network had no warnings and the monitor was paused with no watches. No interactive second-factor sign-in was exercised.

An installation attempt that included all three additional extensions stopped because the default website was undefined. A control installation without MSI Inventory Diagnostics failed with the same message. The individual cause and compatibility of that combination remain open.

On the upgraded database, switching the application files back to 0.3 and then restoring 0.4 preserved the saved watch and its guest scope. The command list and the corresponding fulfillment workflow passed on both versions. This was a local application rollback with matching generated code and caches. It did not exercise a production deployment switch.

### Request limits

The CLI captured and replayed 500 quantities for one SKU without changes and rejected a 501st request. A viewer captured and compared 50 requests in Admin. Admin rejected both a 51-row CSV and the 500-request CLI snapshot. A separate test called the comparison service with 500 distinct synthetic products in a transaction. Immediate replay returned 500 unchanged items. Lowering one source item from 30 to 29.9999 without a corresponding stock update identified that single SKU with a source discrepancy and a change from Pass to Review. The other 499 remained unchanged. Rollback removed all fixture products.

### Monitor capacity check

A rollback-only fixture contained 500 watches, initially one fresh, 100 stale and 399 never checked. Counts included entries outside the selected filter. Five manual runs while scheduling was paused each checked 100 watches and visited ten catalog products. All 500 were clear after the last pass. The catalog cursor advanced by 50. A one-minute maximum age with strict mode detected a stale entry even when the selected page showed no open incidents.

Measured batch times ranged from 416 to 861 ms in one local transaction on a quiet database. A second run with 500 manual and 500 automatic watches started with one fresh, 100 stale and 899 never checked. Ten passes each checked 100 watches and visited ten catalog products. All 1,000 watches were clear and fresh at the end. The rollback left one original watch and zero synthetic products.

A separate run invoked the cron handler directly with the 1,000-watch fixture. The handler left unchecked entries alone while paused, refreshed the full set over ten enabled invocations, and stopped advancing the catalog cursor on pause. The test verifies rotation under these conditions. It excludes process startup, production traffic, durable commit costs, slow external integrations and cron delays. The [monitor guide](monitor-admin.md) describes the shared time budget. Recheck the limits under store-specific workloads.

## 0.3.0-alpha.1 · 26 December 2026

Magento Open Source 2.4.9 ran on MySQL 8.4.8 in an isolated test installation with a table prefix, two websites, two stocks and offline test payments. The starting package was 0.2.0-alpha.1. An unrelated extension attempted to read a website before installation had created it. The isolated install was repeated with unrelated custom modules and two-factor authentication modules excluded. The application checks therefore do not establish compatibility with those integrations or a production sign-in configuration.

The unit suite passed on PHP 8.4.18 and PHP 8.5.3 with 250 tests and 1,947 assertions per runtime. Both runtimes also passed scope isolation and the read-only warehouse workflow check. Magento coding standards for the module runtime and templates, Composer validation, dependency injection compilation, en_US Admin static deployment and the isolated database status check passed. Authenticated Admin and sales workflows used PHP 8.4.

### Sales and reservations

The test used Magento quote placement and sales services. The module inspected the results through authenticated Admin requests. Each action that changes stock or order state was performed by the test fixtures outside the diagnostic module.

| Scenario | Observed result |
|---|---|
| Four-unit physical order | The SKU report led to its holding order and the exact store-scoped trace. The initial signed balance was −4. Shipping two units left −2. After invoicing and shipping the remainder, the balance was zero. |
| Cancellation and virtual fulfillment | Canceling a three-unit order cleared its reservation. Invoicing a two-unit virtual order cleared its reservation without a shipment. |
| Offline refunds | A full credit memo without return to stock closed the first order. On another order, one shipment reduced on-hand quantity from five to four. A credit memo with return to stock restored five. Both closed orders balanced to zero. Magento's reservation inconsistency listing was clear. |
| Cleanup | Native cleanup removed seven balanced reservation rows from the first three orders. The traces reported no retained evidence. |
| Website reassignment | On an open order, moving the website to another stock produced a mapping warning and withheld the expected per-stock balance. The original assignment was restored. |
| Catalog SKU change | Renaming the product on the open order left the reservation under its original SKU. The trace displayed both identifiers, found the original event and withheld an unsupported difference. The SKU was restored before fulfillment. |

**Refund limitation.** The direct `RefundInvoiceInterface` path raised a type error in Magento's `QuantityValidator::isValidDecimalRefundQty()` when it received a string quantity. Retrying with a floating-point request quantity did not resolve it. Neither attempt produced a credit memo. The successful offline checks used the Admin credit memo path through `CreditmemoFactory::createByInvoice` and `CreditmemoManagementInterface::refund`. Direct invoice-refund integration remains unverified.

### Warehouse and support workflows

| Scenario | Observed result |
|---|---|
| Multi-source coverage | Two active sources had A/B balances of 8/1 and 1/8. A disabled source held 15 of each. Six of each required two sources and kept each SKU together. Nine of A split 8 + 1. Ten of A produced a shortage and no allocation. A repeated SKU alias combined with the original request before checking availability. |
| Automation | The split basket passed `--strict` and exited 3 under `--require-single-source`. A common-source basket passed both. An accepted virtual-only request passed strict mode and failed the one-source requirement. Zero quantity exited 2. |
| Feed comparison | A single transaction introduced 1,000 distinct test products and source items. The exact feed matched all 1,000. A second feed isolated one quantity difference of −0.0001 and one status change on the same row. Row 1,001 exceeded the limit. The transaction was rolled back and fixture removal verified. |
| Alert scope and history | Upgrade retained an existing watch with default scope. At quantity two, a guest minimum of one passed and a group minimum of five blocked. The group watch progressed through verifying, open, acknowledged, recovering and resolved after the minimum changed. The same SKU, website and quantity coexisted in three scopes. A 500-entry test returned 20 pages and rejected a 501st manual watch. |
| Authenticated forms | A warehouse mismatch led to the SKU report. The report created a watch for an explicit store and customer group. Returning to the report and downloading redacted evidence preserved the correct group minimum. A restricted role could view product and basket results and download redacted JSON. Direct holding-order, order-trace, reconciliation and monitor requests returned HTTP 403. |
| Responsive layouts | Sanitized previews used actual Admin response markup and styles. Desktop checks included the source breakdown, review-only filter and incident history. At 390 pixels the order and holding-order cards displayed field labels and the trace action without horizontal scrolling. Separate HTTP checks exercised the real forms. Full mobile navigation and assistive technology acceptance remain open. |

These observations cover a quiet test installation. Merchant trials, simultaneous fulfillment and imports, sustained monitoring at capacity and wider deployment compatibility remain open. The older benchmark below applies to its stated version.

## 0.2.0-alpha.1 · 26 December 2026

### Application checks

The main installation under test used Magento Open Source 2.4.9 and MySQL 8.4.8 on an Apple M2. The isolated test database contained sample products and synthetic orders and reservations. The primary runtime was PHP 8.4.18. The same 168 unit tests and 1,266 assertions passed under PHP 8.4.18 and PHP 8.5.3. The store isolation check and a scoped CLI lookup also ran under PHP 8.5.3. The authenticated Admin, quote and compilation checks used PHP 8.4.

| Exercise | Observed outcome |
|---|---|
| Installation | A schema upgrade created the module tables. Later upgrades preserved observations. Module disable and re-enable, dependency injection compilation, Admin static asset deployment for en_US and the isolated database status check succeeded. |
| Authorization | An operator opened all three pages. A second role with product and trace permissions but without native order view or monitor access saw only the product entry. Direct order and monitor requests returned HTTP 403. An invalid form key left an acknowledged watch in place. |
| Catalog | The product edit action carried the product ID to the report. The product form resolved the SKU. Configurable selections returned the expected size and color. Grouped and bundle lookups returned their linked SKUs and the bundle store-view label. |
| Cart rules | On the same product and store, an unsaved guest quote accepted one unit. An unsaved wholesale quote rejected it with minimum five. The two diagnoses agreed. Magento accepted the suggested five and the Admin retry passed with the selected group intact. A separate 101-unit request returned a verified alternative of 100. |
| Order investigation | For a completed order with a four-unit hold and two two-unit releases on different stocks, the trace showed separate signed movements. Balancing each stock in the fixture cleared the discrepancy. A second order with the same number on another store required a store choice. The scoped lookup recovered the original trace. Missing-order and invalid product inputs returned same-request feedback. |
| Monitoring | Scheduling began paused. Checks covered duplicate watch submission, discovery, alerts, acknowledgment, recovery after two clean observations, removal, expiration and preserved manual watches. The restricted role lacked the alert. The unacknowledged filter returned five incidents out of 31 entries across two pages. Strict mode exited 3. |
| Import checks | A mixed stream returned pass, input error and blocked results in input order, exiting 2. A separate 1,000-row stream of distinct source-managed SKUs produced 1,000 expected pass results with matching line numbers. Strict mode exited 0. |
| Scope restoration | A combined check matched individual lookups in reverse website order for three websites. An explicit store and guest group preserved the original store, cached stock item and subsequent default decision. |

Desktop and 390-pixel visual checks used sanitized HTML from authenticated Admin responses with Magento and module styles. Narrow preview checks covered field widths, the stacked comparison, suggested quantity and incident actions. The previews omitted navigation and live submissions. Authorized HTTP tests covered the actual Admin form actions separately. Full mobile browser and assistive-technology acceptance remain open.

### Scale measurements

The isolated database had 102,061 products, 20 stock definitions, 100 sources, 102,167 source items and 110,005 reservation events. The added simple products had just the fields needed for the checks. The measured website used the default stock. The high-history SKU had one linked source, 99 source items outside that stock, and 10,000 retained events for the relevant stock. Other stock definitions provided background data. This was a single-worker test against a local database with no checkout traffic.

The [benchmark script](../Test/Integration/benchmark.php) measures the full single-website PHP service with health evidence and a requested quantity of two. It records the first call after application bootstrap, then 40 sequential warm calls in the same process. Percentiles use nearest ranks. Each row below used a separate PHP process after DI compilation. Peak memory is the PHP allocator peak for that process.

| Input | First call | Warm p50 | Warm p95 | Slowest warm call | Peak |
|---|---:|---:|---:|---:|---:|
| 40 distinct SKUs with one source and no matching reservations | 154.80 ms | 9.90 ms | 23.14 ms | 32.35 ms | 88.5 MiB |
| One repeated SKU with 100 source items and 10,000 matching reservations | 419.17 ms | 29.12 ms | 47.87 ms | 68.22 ms | 90.5 MiB |

All ordinary requests passed. The high-history SKU consistently returned review with 500 displayed events and an incomplete sample. Its signed full reservation sum was zero. The timings exclude application boot, HTTP handling and page rendering. They do not represent a cold database.

In a separate development-mode profile, fetching only source codes and flags reduced the observed warm statement count for the high-history case from 129 to 30. This removed 99 carrier lookups. The measured warm p95 after that change was 67.58 ms before DI compilation. MySQL execution plans showed a covering stock and SKU lookup that still inspected 10,000 index entries to select the latest 501 IDs. Only those IDs required a metadata lookup. The order sample used a range scan capped at 1,001 rows per stock. Catalog discovery resumed from the product primary key. No inventory index was added.

One local monitor batch rechecked six entries and visited 500 additional products in 1.87 seconds. The 1,000-line CLI test took 8.58 seconds including command startup. These are individual timings. Measure under representative load before changing scheduled limits.

## Repeat on a quiet test store

Run from the Magento root. Substitute a real storefront website code and source-managed SKUs. Use one SKU to measure repeated reads or supply up to 40 SKUs to rotate the input. The script performs no setup and creates no fixtures.

```sh
module=app/code/KramKit/MsiInventoryDiagnostics
php "$module/Test/Integration/compare.php" TRAIL-42
php "$module/Test/Integration/workflows.php" base TRAIL-42
php "$module/Test/Integration/benchmark.php" base TRAIL-42
php "$module/Test/Integration/benchmark.php" base TRAIL-42 TRAIL-43 TRAIL-44
```

The [workflow check](../Test/Integration/workflows.php) expects a simple SKU with two guest units available from eligible sources. It verifies the current website route, excludes a source in a simulated basket, checks a snapshot replay, changes a prior value in memory and verifies the resulting field difference. It combines repeated SKU requests, verifies assignments against native source items, compares an exact feed, then simulates a quantity delta of −0.0001 and an out-of-stock item in memory. It verifies that the final diagnosis still matches the first one. Perform it when other writers are idle.

For a cart comparison, configure two test groups with minimum quantities of one and five on the same active product. Use the same website, store and requested quantity on both sides. Compare the native add-to-cart result with each diagnosis and verify a proposed alternative in a separate quote. Keep automated order fixtures on a disposable installation.

Stable release checks cover remaining merchant trials, competing workflows, concurrent fulfillment, other deployment environments and production acceptance.
