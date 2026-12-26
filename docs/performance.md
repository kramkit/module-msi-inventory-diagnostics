# Performance and workload

## Start safely

Install on a test store with scheduled checks paused. On the Inventory Monitor page, choose Quiet, add the handful of requests that matter most and run one batch. Check the storefront and the Admin pages operators use during fulfillment. Enable the schedule only after reviewing response times, database activity, the oldest check and the unacknowledged incident count. If checks fall behind, review the list and [workload ceilings](monitor-admin.md#scope-and-load) before increasing them.

To stop scheduled probes, choose **Pause scheduled checks** in Admin or run `php bin/magento kramkit:msi:monitor pause`. The pause path bypasses the worker lock. A running item can finish. Pausing leaves retention and explicitly requested work available. A second worker cannot take over an active batch.

The extension registers no storefront route, frontend assets or checkout and product-save observers. Native product and order shortcuts open reports on request. The restricted Admin alert reads one expiring cache flag. Only the monitor checks the watch table for that signal. Monitor pages show current data even if the banner is absent. No full-page or product cache invalidation is needed to publish an alert.

## Protect shared capacity

The [1.0.0 load test](load-1.0.md) covers product pages, a populated cart, checkout, the dashboard and the product grid. A busy store should start with scheduling paused. New settings default to Quiet. On a shared host, consider the [optional host load limit](monitor-admin.md#host-load-limit). After enabling it, check the oldest watch and the recorded stop reason. The monitor defers work after three consecutive scheduled items of at least 100 ms each. The next normal cron run can pick up the queue. A 60-second gap after a recorded pass prevents back-to-back scans from duplicate or delayed cron entries. The regular cron interval remains five minutes.

Inventory Demand, Inventory Comparison, Fulfillment Check, Order Hold Queue, Reservation Discrepancy Review and Warehouse Reconciliation share two concurrent report slots in Admin. A third report returns a retry message without waiting for a slot. A slot covers the service call, excluding rendering and Magento session handling. The controls use Magento's configured lock provider. To share the cap across nodes, use shared locks. Local file locks protect one filesystem. The monitor, Pause, single-product diagnosis and ordinary store and Admin requests do not acquire report slots. Schedule separate CLI work with care. Web-server and database queues can still delay requests.

## Repeatable checks

Use the [decision check](../Test/Integration/decisions.php) on a quiet store with stable inventory. It compares the evidence a manual watch and an automatic watch would record under both service modes. Use `--expect-partial` on a fixture with more than 500 retained reservation rows for that stock and SKU. The compact SQL trace must omit event metadata and order lookups in that case. Repeat without the flag on a small complete ledger. Other extensions can add queries to the same connection.

Run the [storefront isolation check](../Test/Integration/storefront.php) from a Magento test root. It loads the frontend area, selects an active store view and calls the native salable quantity and requested quantity services. It fails on a newly loaded diagnostics class, any watch or schedule table query observed on the default connection, or a missing SQL trace. It does not exercise HTTP rendering or prove that unrelated extensions add no work.

```sh
module=app/code/KramKit/MsiInventoryDiagnostics
php "$module/Test/Integration/storefront.php" default EXAMPLE-SKU
php "$module/Test/Integration/decisions.php" base EXAMPLE-SKU
php "$module/Test/Integration/decisions.php" base HIGH-VOLUME-SKU --expect-partial
php "$module/Test/Integration/benchmark.php" base EXAMPLE-SKU
php bin/magento kramkit:msi:monitor list --json --max-age=60
```

The benchmark runs an explicit product diagnosis. Its warm service time is separate from shopper page latency. Compare the same catalog, data, cache state, PHP mode and database on two disposable installations. Alternate test order. Check successful responses and query counts separately from timing. Include cached and unique product URLs, a real test cart, checkout, the Admin dashboard, catalog editing and order fulfillment. Test cold starts separately. Keep query logs private and never enable global SQL logging on a merchant server for this check.

## Historical HTTP measurements for 0.8.0-alpha.1

Magento Open Source 2.4.9, PHP 8.4.18, MySQL 8.4.8, OpenSearch 2.12, prefixed tables, two websites and eight simple products. One local PHP development server used OPcache. All data was synthetic. The test alternated enabled, disabled, disabled and enabled with the same 1,000 stored watches and 201,002 retained reservation fixtures. Automatic scans were idle. Each round used warm-up requests and twenty measured requests to each page. The table combines forty measurements per state and page, 320 total. Data was captured before final DI compilation. An additional query trace for each page was excluded from timings.

| Page | Median off / on (ms) | p95 off / on (ms) | SQL statements off / on |
|---|---:|---:|---:|
| Repeated product URL | 34.05 / 34.30 | 42.31 / 36.34 | 8 / 8 |
| Empty cart | 97.27 / 96.73 | 125.13 / 104.54 | 15 / 15 |
| Admin dashboard | 89.58 / 90.99 | 114.32 / 98.06 | 79 / 79 |
| Admin product list | 117.44 / 118.93 | 181.88 / 130.37 | 187 / 187 |

No measured route queried the monitoring tables in this build. The previous build made one such read on each of the two Admin pages. The product grid still made 16 native reservation reads with the module enabled or disabled. An earlier standalone pass in the new build was slower on every page, including a 142 ms cart median. Round-to-round variability was substantial. These figures cannot establish a speedup or guarantee zero overhead.

### Background activity

A separate compiled-code run compared sixteen idle and sixteen busy requests per route. The busy window ran 21 sequential Quiet passes with short gaps, far more frequent than normal cron. The worker checked 420 watches and visited 85 products with no failed probes. Recorded pass times ranged from 79 to 397 ms. The test used unique product query strings. It checked each response for HTTP success and expected content. Overlap counts record requests whose measured interval intersected a handler execution.

| Page | Median idle / busy (ms) | Requests overlapping the worker |
|---|---:|---:|
| Product | 107.63 / 102.48 | 12 of 16 |
| Empty cart | 97.44 / 90.93 | 11 of 16 |
| Admin dashboard | 83.09 / 77.85 | 13 of 16 |
| Admin product list | 108.22 / 107.17 | 13 of 16 |

The scheduled worker ran in a separate PHP process. This small local check has one HTTP client. Real traffic, shared databases, external caches, queue backlogs, payment providers and concurrent product imports require a store-specific test.

## Historical report costs for 0.8.0-alpha.1

- An idle paused handler issued three monitoring reads and no monitoring writes on the 1,000-watch fixture when no retention was due. The previous code issued two deletes and one update even on an empty installation. With 100 checks and eight catalog visits, schedule progress writes fell from ten to one. Each completed watch still saves its own observation.
- A PHP-only test generated 1,000 distinct observation payloads of about 39.5 KB with 24 source changes apiece. Three fresh processes per case returned matching report digests across versions. Peak allocation fell from 46 to 6 MiB for incidents, 58 to 54 MiB for all source changes and 44 to 4 MiB for an exact SKU. Driver buffering, database work and rendering are excluded. Broad reports still hold matching payloads for consistent pagination.
- A [demand](demand.md#workload-limits) test with 10,000 orders and 50,000 lines returned the expected totals in about 427 ms. The ranking statement in that test was about 520 KB. The extra order stopped after one candidate read. The extra line stopped after two. Database optimizers may still scan additional rows to find the matching candidates. Reduce the time window for a large or slow database.
- The [reservation sample](holds.md) limits the detailed evidence on very busy SKUs. A 100,000-row history followed by 100,000 unrelated rows changed from about 19.45 to 5.58 ms median over twenty warm service calls. The bounded check correctly returned an empty **partial** sample in that case. A 502-row sparse history still returned the newest 500 but took 2.41 ms versus 1.50 ms before. The native MSI total is independent of the sample. A complete order trace and Magento’s own salability calls can still be expensive.

See [verification and acceptance limits](verification.md) for installation checks and remaining release requirements.
