# Load measurements for 1.0.0

These local measurements cover Magento Open Source 2.4.9 with PHP 8.4.18, MySQL 8.4.8 on a separate socket, prefixed tables and an isolated OpenSearch index. The store contained two websites, two stocks, nine simple products, 1,000 watches and 609,002 reservation rows. Eight storefront SKUs had 1,000 offsetting events each on the default stock. Tests used synthetic data.

## Decision cost

Four pairs of CLI runs alternated the 0.9 implementation and the new services in ABBA order twice on the same database. Each run warmed the service, checked eight SKUs over 80 decisions per website and measured six Quiet passes on 20 watches each with discovery disabled. The harness cleared the scheduled timestamp between simulated passes and rolled the transaction back. Compare the median of the four run percentiles and the median across 24 passes per version. Timing includes service work after bootstrap. Query counts come from an additional profiled decision.

| Default stock, 1,000 events per SKU | 0.9 | 1.0 |
|---|---:|---:|
| Decision median, ms | 18.50 | 13.08 |
| Decision p95, ms | 32.56 | 25.22 |
| SQL statements | 21 | 19 |
| Metadata and sales order queries | 2 | 0 |
| Median 20-watch pass, ms | 379.60 | 292.26 |

Captured watch evidence matched across versions on both websites. The full diagnostic still showed a partial 500-event sample. A SKU with no reservations passed. Native quantity services still run and their database work depends on the store. Use the [decision check](../Test/Integration/decisions.php) to repeat the comparison of the two modes.

## Source history

Each of 1,000 watches received 15,647 bytes of synthetic history with 24 changes. The report used one bounded snapshot per request. Measurements show median elapsed time in four runs and incremental PHP peak memory above the starting allocation. Peak memory is not total process memory.

| Selection | 0.9 ms | 1.0 ms | 0.9 MiB | 1.0 MiB |
|---|---:|---:|---:|---:|
| First page, 24,000 changes | 343.59 | 270.80 | 40.52 | 15.91 |
| Exact SKU, 24 changes | 62.20 | 5.99 | 15.79 | 0.20 |
| Page past the end, clamped to 960 | 250.94 | 280.96 | 40.52 | 40.52 |

Summary, coverage and ordered page contents matched, including case and accent variations. Deep pages retain more data and the last page was slower in this sample. Use exact filters for large histories. A broad report can still buffer the full result from the database driver.

## Concurrent storefront and Admin traffic

Twelve clients shared a dedicated Nginx and six-process PHP-FPM pool with OPcache before DI compilation. Each client made the next request as soon as its previous request finished. Each cart and checkout session added the test product. Separate accounts opened the Admin dashboard and product grid. Only the disposable HTTP installation omitted two-factor modules. After warm-up the clients ran four 18-second windows, allowing in-flight requests to finish. The first and last windows had monitoring paused. In the middle two a separate CLI process requested a Quiet batch 200 ms after each result, with an initial scheduled handler call in the first busy window. The process used a transaction per window and rolled back its writes. This deliberately stresses repeated manual submissions. The normal cron interval is five minutes.

The initial development build allowed 77 manual batches in the two busy windows. All 1,055 responses passed, but p95 rose from 1,338 to 1,628 ms for checkout and from 1,083 to 1,393 ms for the product grid. This motivated the manual retry interval.

On the final runtime, three of 165 manual attempts ran and checked 60 watches. The other 162 returned a retry message before selecting work. Median rejection time was 0.9 ms, p95 was 6.7 ms and the maximum was 19.8 ms in the running process. The scheduled handler completed five checks with no failures before stopping at 1,081 ms. A running check can overrun the one-second Quiet budget.

All 969 measured responses returned HTTP 200 and the expected content marker. Times include redirects and server queueing. The table pools the two windows for each condition and uses nearest-rank percentiles in milliseconds.

| Page | Paused count | Paused median | Paused p95 | Busy count | Busy median | Busy p95 |
|---|---:|---:|---:|---:|---:|---:|
| Repeated product URL | 98 | 757.6 | 988.7 | 135 | 490.1 | 896.5 |
| Unique product URL | 108 | 1043.9 | 1391.8 | 135 | 736.0 | 1272.3 |
| Populated cart | 84 | 1288.5 | 1669.4 | 117 | 860.0 | 1543.3 |
| Checkout entry | 52 | 1436.6 | 1832.2 | 72 | 934.6 | 1614.6 |
| Admin dashboard | 40 | 938.9 | 1215.2 | 52 | 655.7 | 1045.1 |
| Product grid page | 33 | 1116.8 | 1582.1 | 43 | 782.5 | 1415.3 |

The host ran unrelated workloads with large changes in CPU pressure. Lower times in the busy windows do not demonstrate a speedup. The test measured HTML responses, excluding JavaScript, asynchronous grid data, payment, order submission and third-party integrations. It does not establish production latency or cover the impact of a sustained import. Repeat the [operator checks](performance.md) with a representative store, session backend, job mix and capacity targets. See the separate [0.9 experiments](load-test.md) for earlier disabled controls and overload scenarios.
