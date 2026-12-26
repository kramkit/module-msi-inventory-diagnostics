# Concurrent load test for 0.9.0-alpha.1

For the newer package, see the [1.0.0 load test](load-1.0.md).

Local prerelease check for Magento Open Source 2.4.9. The test used Nginx 1.29.5, a dedicated six-process PHP-FPM 8.4.18 pool with OPcache, MySQL 8.4.8 on its own socket, a separate OpenSearch 2.12 index and prefixed Magento tables. Magento ran in default mode before DI compilation. Two-factor modules were omitted only on this disposable HTTP test installation. The store had two websites, eight simple products, 1,000 watches and 609,002 reservations. Each storefront product had 1,000 offsetting events on default stock. No customer data was used.

Across all measured windows, 6,688 responses passed the status and content checks. Of these, 1,923 were on the final runtime or its matching disabled control. The separate-state tests include earlier development builds as described below. Warm-up failures are reported separately.

## How to read the results

Requests went through Magento over local HTTP. Each client issued another request after receiving its last response. Each client used its own session. Cart and checkout sessions added a product through the storefront. The Admin clients used separate accounts. A response required HTTP 200 and an expected page or product marker. The test included server-side page rendering, queueing and redirects. It excluded browser JavaScript, static assets, actual order submission, payment and third-party fulfillment. An unconfigured payment integration logged configuration messages on the test store.

The client measured elapsed time, including waiting for a PHP process. Each round ended after the last in-flight request finished. Percentiles use nearest ranks across requests from the same route and mode. A small sample can make p99 equal to the maximum. Throughput uses the total elapsed time of the measured windows. Overlap counts requests intersecting a scheduled pass, even if only part of the request overlapped.

Other workloads shared the host. Background pressure varied considerably during these tests. Separate rounds on this machine do not establish a causal change in page speed. Compare individual rounds as well as pooled percentiles. Repeat this test on merchant infrastructure before enabling monitoring.

## Simultaneous comparison

This is the closest comparison of ordinary page overhead. Both configurations ran at the same time on the final build with monitoring paused. A local test launcher passed separate configuration and cache directories to Magento, checked the active module state on each request and rejected the wrong state. Admin menu checks also matched. The two arms used the same six PHP workers, database and fixtures. Each arm had one independent client per route. The second round reversed the client start order. Two 25-second rounds after warm-up produced 390 responses with the extension disabled and 389 enabled, or 7.59 and 7.57 requests per second. All 779 responses passed.

The p95 differences for checkout, the dashboard and the Admin product list were +6.8, −5.1 and +20.1 ms respectively. The unique product URL had the largest observed increase of 40.3 ms. A shared queue can affect both arms. These figures describe an isolated store under contention and do not establish a zero-overhead guarantee.

| Page | Samples off / on | p50 off / on (ms) | p95 off / on (ms) | p99 off / on (ms) | Max off / on (ms) |
|---|---:|---:|---:|---:|---:|
| Repeated product URL | 95 / 92 | 527.6 / 520.3 | 860.4 / 852.8 | 1033.9 / 1016.9 | 1033.9 / 1016.9 |
| Unique product URL | 64 / 65 | 816.2 / 756.4 | 1118.1 / 1158.4 | 1303.6 / 1314.8 | 1303.6 / 1314.8 |
| Populated cart | 54 / 55 | 927.4 / 921.9 | 1443.7 / 1304.3 | 1515.8 / 1369.3 | 1515.8 / 1369.3 |
| Checkout | 47 / 49 | 1025.3 / 996.8 | 1526.9 / 1533.7 | 2049.7 / 1692.9 | 2049.7 / 1692.9 |
| Admin dashboard | 72 / 72 | 713.4 / 709.7 | 988.6 / 983.5 | 1168.8 / 1146.0 | 1168.8 / 1146.0 |
| Admin product list | 58 / 56 | 882.2 / 847.9 | 1346.6 / 1366.7 | 1423.7 / 1493.3 | 1423.7 / 1493.3 |

## Six concurrent sessions

Each of nine 16-second rounds used one client per route and three warm-up requests per route. The order was disabled, paused, repeated scans, then paused, repeated scans, disabled, then repeated scans, disabled, paused. Every round checked the expected Admin menu state before timing.

The repeated-scan experiment deliberately ran the Balanced handler in a separate CLI process with only 60 ms between completions and the next attempt. This was the build **before** adding the 60-second duplicate guard. The worker checked 1,850 watches, visited 192 catalog products and recorded zero probe failures in 24 passes. Twenty-three passes reached the cooperative time budget and one reached the item cap. Work took 1,914 to 2,030 ms per pass. The final implementation limits repeated invocations, as tested below.

| Mode | Responses | Failed | Requests/s | Requests/s by round |
|---|---:|---:|---:|---|
| Disabled | 1078 | 0 | 22.01 | 35.6, 16.2, 14.3 |
| Paused | 846 | 0 | 17.05 | 28.4, 12.5, 10.3 |
| Repeated scans | 1126 | 0 | 22.9 | 17.7, 31.1, 19.9 |

| Page | Mode | Responses | p50 ms | p95 ms | p99 ms | Max ms | Overlapped a pass |
|---|---|---:|---:|---:|---:|---:|---:|
| Repeated product URL | Disabled | 485 | 69.5 | 233.2 | 331.3 | 376.2 | 0 |
| Repeated product URL | Paused | 372 | 105.2 | 281.1 | 429.0 | 559.4 | 0 |
| Repeated product URL | Repeated scans | 498 | 84.9 | 180.0 | 222.4 | 242.7 | 498 |
| Unique product URL | Disabled | 117 | 351.0 | 797.7 | 1041.4 | 1114.9 | 0 |
| Unique product URL | Paused | 96 | 513.7 | 992.2 | 1096.5 | 1096.5 | 0 |
| Unique product URL | Repeated scans | 125 | 372.0 | 605.1 | 652.0 | 676.0 | 125 |
| Populated cart | Disabled | 99 | 410.8 | 895.9 | 1536.3 | 1536.3 | 0 |
| Populated cart | Paused | 79 | 644.2 | 1263.9 | 1710.6 | 1710.6 | 0 |
| Populated cart | Repeated scans | 106 | 471.7 | 707.2 | 822.1 | 859.3 | 106 |
| Checkout | Disabled | 87 | 500.8 | 1034.5 | 1620.8 | 1620.8 | 0 |
| Checkout | Paused | 68 | 764.2 | 1360.8 | 1556.1 | 1556.1 | 0 |
| Checkout | Repeated scans | 92 | 528.6 | 809.5 | 994.7 | 994.7 | 92 |
| Admin dashboard | Disabled | 168 | 269.0 | 543.6 | 650.1 | 891.6 | 0 |
| Admin dashboard | Paused | 133 | 370.3 | 675.1 | 810.5 | 1052.7 | 0 |
| Admin dashboard | Repeated scans | 176 | 260.5 | 450.5 | 525.5 | 553.4 | 176 |
| Admin product list | Disabled | 122 | 338.1 | 727.6 | 866.8 | 1208.3 | 0 |
| Admin product list | Paused | 98 | 483.3 | 962.8 | 1333.4 | 1333.4 | 0 |
| Admin product list | Repeated scans | 129 | 361.4 | 581.4 | 722.4 | 731.9 | 129 |

## Twelve concurrent sessions

In this intermediate build, the worker had duplicate protection. Six PHP processes served twelve clients. Two clients repeatedly viewed one product URL, three opened unique product URLs, three read populated carts, two opened checkout and one each used the Admin dashboard and catalog. Each window ran for 18 seconds after warming the first six clients twice and the other six once. The order was off, idle, scheduled, off, scheduled. The scheduled runs invoked the handler every 350 ms after it returned, starting each test window with no recent scheduled record. Magento normally schedules the handler once every five minutes.

One disabled-store warm-up returned an empty response and stopped the harness. A later warm-up stopped on a stale Admin menu after a configuration switch. Both attempts failed before timing. The repeat used fresh local cache directories and verified the menu state. No requests from those warm-ups enter the percentile tables.

With Balanced selected, scheduled work overlapped 91 of 629 requests. Two passes checked 55 watches and visited nine products. One pass spent its budget on a single cold catalog visit and ran for 2,137 ms. The other took 2,003 ms. The 91 additional handler calls skipped scanning. No probes failed.

Checkout p95 rose from 1,163.7 to 1,661.4 ms and product-list p95 from 982.2 to 1,447.8 ms between the off and scheduled windows. The timing spread warrants caution even though no requests failed. As a result, new settings start with Quiet. A waiting watch now goes first after a scheduled pass spends its time budget on discovery alone. The next test exercises the additional host load guard.

| Mode | Responses | Failed | Requests/s | Requests/s by round |
|---|---:|---:|---:|---|
| Off | 637 | 0 | 17.03 | 15.3, 18.8 |
| Idle | 449 | 0 | 24.39 | 24.4 |
| Scheduled | 629 | 0 | 16.76 | 19.7, 13.9 |

| Page | Mode | Responses | p50 ms | p95 ms | p99 ms | Max ms | Overlapped a pass |
|---|---|---:|---:|---:|---:|---:|---:|
| Repeated product URL | Off | 156 | 469.0 | 678.6 | 783.8 | 812.0 | 0 |
| Repeated product URL | Idle | 109 | 331.6 | 447.1 | 595.6 | 643.3 | 0 |
| Repeated product URL | Scheduled | 152 | 415.2 | 1008.5 | 1282.1 | 1565.9 | 22 |
| Unique product URL | Off | 156 | 693.9 | 918.5 | 1060.5 | 1116.6 | 0 |
| Unique product URL | Idle | 111 | 477.6 | 662.4 | 681.0 | 781.4 | 0 |
| Unique product URL | Scheduled | 155 | 617.8 | 1385.6 | 1847.1 | 1890.9 | 22 |
| Populated cart | Off | 133 | 810.3 | 1110.9 | 1202.8 | 1266.9 | 0 |
| Populated cart | Idle | 95 | 563.6 | 721.5 | 775.2 | 775.2 | 0 |
| Populated cart | Scheduled | 132 | 733.2 | 1574.3 | 2094.9 | 2380.7 | 19 |
| Checkout | Off | 82 | 870.4 | 1163.7 | 1257.4 | 1257.4 | 0 |
| Checkout | Idle | 59 | 606.8 | 816.2 | 885.1 | 885.1 | 0 |
| Checkout | Scheduled | 82 | 785.2 | 1661.4 | 1936.8 | 1936.8 | 12 |
| Admin dashboard | Off | 59 | 620.5 | 861.4 | 906.1 | 906.1 | 0 |
| Admin dashboard | Idle | 40 | 449.3 | 596.5 | 620.3 | 620.3 | 0 |
| Admin dashboard | Scheduled | 59 | 544.8 | 1267.7 | 1361.2 | 1361.2 | 8 |
| Admin product list | Off | 51 | 715.4 | 982.2 | 1088.9 | 1088.9 | 0 |
| Admin product list | Idle | 35 | 514.6 | 672.5 | 682.9 | 682.9 | 0 |
| Admin product list | Scheduled | 49 | 628.0 | 1447.8 | 1709.2 | 1709.2 | 8 |

## Deferral under load

The last separate-state check used the same twelve-client mix for four 14-second windows in guarded, control, control, guarded order. Control had the module disabled. Guarded used Quiet with the [one-minute load limit](monitor-admin.md#host-load-limit) deliberately set to 1 on a busy shared host. Both handler invocations returned `host_busy` and 83 duplicate attempts skipped further work. No inventory checks ran. The table counts intersections with the handler call, including the guard decision.

The guarded windows were slower despite deferring inventory work. Throughput ranged from 11.3 to 20.0 requests per second in those windows. The later simultaneous comparison above helped separate timing variation from the cost of enabling the module. Do not attribute these separate-window differences to the guard alone. A separate SQL profile captured six statements and zero native stock, reservation or product reads during a deferral. A later eligible tick below the configured limit checked 20 watches and visited five products with no failures.

| Mode | Responses | Failed | Requests/s | Requests/s by round |
|---|---:|---:|---:|---|
| Control | 680 | 0 | 23.39 | 24.8, 22.0 |
| Guarded | 464 | 0 | 15.58 | 11.3, 20.0 |

| Page | Mode | Responses | p50 ms | p95 ms | p99 ms | Max ms | Overlapped a pass |
|---|---|---:|---:|---:|---:|---:|---:|
| Repeated product URL | Control | 161 | 349.9 | 453.4 | 513.6 | 632.4 | 0 |
| Repeated product URL | Guarded | 114 | 442.8 | 862.3 | 1133.5 | 1217.1 | 0 |
| Unique product URL | Control | 171 | 501.3 | 650.8 | 734.5 | 754.3 | 0 |
| Unique product URL | Guarded | 117 | 659.2 | 1226.7 | 1410.0 | 1763.1 | 0 |
| Populated cart | Control | 143 | 593.7 | 753.0 | 926.9 | 938.9 | 0 |
| Populated cart | Guarded | 94 | 766.3 | 1401.7 | 1885.4 | 1885.4 | 0 |
| Checkout | Control | 87 | 659.0 | 794.0 | 955.8 | 955.8 | 0 |
| Checkout | Guarded | 59 | 792.4 | 1458.6 | 2214.3 | 2214.3 | 0 |
| Admin dashboard | Control | 66 | 441.3 | 551.6 | 615.5 | 615.5 | 0 |
| Admin dashboard | Guarded | 44 | 578.8 | 1137.1 | 1332.0 | 1332.0 | 0 |
| Admin product list | Control | 52 | 551.5 | 691.6 | 804.7 | 804.7 | 0 |
| Admin product list | Guarded | 36 | 694.5 | 1362.6 | 1902.8 | 1902.8 | 0 |

## Database work

For the separate-state experiments, a trace before timing counted SQL statements on the disposable server, excluding the instruction to stop the trace. The repeated product URL issued 7, the unique product URL 54, cart 51, checkout 53, dashboard 78 and product list 186. The counts matched with the extension disabled and enabled. No route queried the module's watch or schedule tables or acquired a report slot. The product list read native reservations 16 times in both states. These are samples of six routes on this fixture. The authorized Admin alert still reads a cache flag.

- With 10,000 orders and 50,000 lines, the [demand report](demand.md) returned 10,000 orders and 50,000 units. One further line and then a further order each refused the entire result. The previous three SQL texts totaled 599,363 bytes. The new single statement used 3,141 bytes before parameter binding. On six local calls, elapsed times ranged from 249 to 306 ms before the change and from 267 to 399 ms afterward. Smaller SQL and fewer round trips did not establish a speed improvement. MySQL used primary key lookups for each accepted line.
- For 100,000 reservations with two signed quantities buried under 500,000 newer unrelated rows, the old breakdown returned zero events. The indexed sample returned 500, correctly marked partial. Median time over 20 warm reads changed from 5.97 to 3.31 ms. On another 100,000 rows with 200 distinct quantities it changed from 5.98 to 6.67 ms. On the latest 400,000-row ledger it changed from 1.53 to 3.93 ms. More bounded lookups can cost more. Only the explanation uses this [partial sample](holds.md). The sales decision still uses native services.
- With 500 links and 500 items, the source check returned the expected linked quantity of 598. The 501st item and 501st link each suppressed incomplete totals. With 1,201 links and 1,202 items, MySQL's actual plans stopped the two indexed reads at 501 each. The native service still reported 100 salable units and accepted a request for one.
- With both reporting slots occupied, an authenticated demand report returned the busy message in 147 ms. After release the same page completed again. During a delayed scheduled item the second worker skipped in 0.2 ms, a competing setting change was rejected, and an authenticated pause completed in 265 ms including its redirect. Exactly one catalog visit completed. Three artificially delayed successful items triggered `slow_checks`. Twenty immediate duplicate ticks made zero inventory probes or data writes.

## Store acceptance

Start with scheduling paused. Use representative carts, sites and operator roles on a private staging replica. Check the module state and isolate sessions and caches before each run. Compare at the same traffic mix with the module disabled, enabled and idle, then enabled during a real pass. Track response errors, checkout and order processing, queue delays, database waits, PHP process occupancy and the oldest watch. Set latency and coverage thresholds for that store before enabling the schedule. Keep raw SQL, session data and response bodies private. On an unacceptable regression pause scheduled checks and repeat the paired measurement. See [workload and pause controls](performance.md).

This local test did not establish production capacity, MariaDB plans, live broker behavior, actual checkout submission, or performance during large merchant imports. The sample catalog is small. A large reservations table tests a different bottleneck from a large product catalog.
