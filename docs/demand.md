# Inventory Demand

Open **Stores → Inventory → Inventory Demand** with both **Manage Inventory Monitoring** and Magento **Sales → Operations → Orders → Actions → View** permissions. Select a storefront website and run the report. The default lookback is seven 24-hour periods and the default result limit is 20 SKUs. The available ranges are 1 to 30 days and 1 to 50 SKUs.

The ranking uses the number of distinct orders for each SKU. Ties are resolved by the most recent order and then by SKU. The units column adds ordered quantities after cancellation adjustments. Repeated eligible lines for the same SKU in one order contribute their units and count as one order.

The report uses order creation time in UTC and the selected website’s current store views, including inactive views. Orders whose store has been deleted or detached from the selected website are outside its scope. Orders in the canceled state and fully canceled lines are excluded. For configurable variants, the greater of the recorded parent and child canceled quantities is deducted once. Refunded units and orders still count as historical demand. Treat the result as observed order activity.

Eligible records are standalone simple product lines and simple child lines of configurable products. The query requires the exact order SKU and product ID to match a current simple product assigned to that website. Configurable parents, bundle components, other unsupported product types and historical lines for deleted, renamed or unassigned products are excluded. A custom option that changes the historical line SKU also excludes that line.

## Workload limits

The report checks both budgets and ranks eligible demand in a single read-only SQL statement. The order probe selects up to 10,001 non-canceled orders for the selected website and UTC window. The creation-time filter can use Magento's `sales_order.created_at` index. The line probe starts only when there are 1 to 10,000 candidate orders. It looks up lines by `sales_order_item.order_id` and selects up to 50,001. This count includes parent lines and lines that will later be excluded from demand. The line budget also protects against a single order containing excessive line counts.

Each probe allows one extra row to detect overflow and counts only the rows retained by its limit. The grouped ranking starts from the accepted candidate lines once both counts are within budget. Monitor watches join after ranking and the SKU result limit. Candidate IDs stay in the database, and the probes, ranking and watch lookups share the statement's database snapshot. Table names use Magento's resource and prefix resolution.

Exceeding either budget rejects the entire report as invalid input. Reduce **Days** and retry. Reducing the SKU result limit does not reduce the source workload. Within both budgets, the ranking and quantities use every eligible line in the window. A window with no eligible lines returns an empty completed report.

For a large-store acceptance check, capture the SQL and inspect `EXPLAIN`. Look for the creation-time or store index on orders, the `order_id` index on the line probe and primary-key line lookups in the ranking. The optimizer may choose a different plan depending on data distribution. With runtime plan measurements, verify that order overflow produces no line lookups and that line overflow sends no rows to the grouping stage. Check exactly 10,000 orders and 50,000 lines, then one over each threshold, including a single order with 50,001 lines. Each overflow should produce the narrow-window input error. Compare an accepted small window with a direct complete aggregation using the same UTC bounds and eligibility rules.

## Preview watches

The recommended request uses the website’s default store view, quantity 1 and customer group 0 (guests). An existing watch must have that SKU, website, quantity and group, with an empty store field. Manual watches and automatic watches are identified separately. A monitor discovery entry with no explicit group appears as a default-context watch and can coexist with a guest watch.

Select individual missing guest watches or **Select all missing guest watches**, then choose **Preview selected watches**. Inventory Watchlist validates the selected requests and shows them for review. Use its confirmation step to add watches. Every refresh of the demand report reads current monitor coverage.

## Command line

```sh
php bin/magento kramkit:msi:demand --website=base --days=7 --limit=20 --json
```

Supply the exact storefront website code. A completed report, including an empty result, returns exit code 0. Invalid input returns 2. A read failure returns 1.

JSON reports use `schema_version: 1`. A `complete` report includes the selected `website`, `days`, `limit`, inclusive `from_utc` and `to_utc` bounds and the recommended `scope`. Each object in `items` includes the exact `sku`, integer `order_count`, decimal string `ordered_qty`, `latest_order_at_utc` and boolean `watched`. The `watch_origin` and `default_context_watch_origin` fields each contain `manual`, `automatic` or null. On failure, `status` is `error` and `error` contains the message.
