# Diagnostic report v2

Admin and the single-SKU CLI use the same service. This contract describes the full result. A [redacted export](support.md) has its own schema and omits the original identifiers.

```php
$report = $diagnose->execute($sku, $website, $qty, $store, $group);
```

All arguments are strings. Only the SKU is required. Quantity defaults to `1` and optional scope values default to the empty string. With neither website nor store, the report selects all storefront websites, up to 20. Otherwise supply an exact website code or an active store code. A store selects its parent website. When both codes are supplied, they must agree. The group is a customer group ID, including `0` for guests. Leave it empty to retain Magento's current context.

Invalid input, unknown products or websites and excessive fan-out raise a localized input error. An unavailable signal stays null. A zero is a measured quantity. An execution or input error in JSON mode returns an object with a single `error` string.

For internal batch decisions, a sixth argument of `false` skips contextual checks. If the indexed probe finds more than 500 reservation IDs, or cannot safely establish a complete ledger, the compact `reservations` value is `{"truncated":true,"sample_skipped":true}`. A partial ledger keeps the `reservation_sample` finding. No order counts or totals are inferred from the missing detail. Native reservation and salability checks still run. Request the full report for event counts and grouped evidence.

The returned array has these keys (JSON types, ? means nullable).

```
schema_version: 2
store: string (requested store code, empty for website defaults)
customer_group_id: ?int (explicit simulation only)
generated_at: UTC ISO 8601 string
sku: string
product_type: string
requested_qty: number
health: {status: "ok" | "unknown" | "review", checks: list of
  {code: string, label: string, status: string, evidence: string, action: string}}
components: present for configurable, bundle and grouped products, null on read failure or
  {type: string, truncated: bool, items: list of
    {sku: string, name: string, options: string, group: string}}
websites: list of
  website: string (code)
  website_name: string
  assigned: bool (product on website)
  store: ?string (effective active store code)
  enabled: ?bool (product status at that store)
  stock_id: ?int
  stock_name: ?string
  default_stock: ?bool
  status: "pass" | "blocked" | "review" | "unknown"
  salable: ?bool (general MSI result)
  requested_salable: ?bool (native requested quantity result)
  alternative_qty: ?number (an optional separate native acceptance)
  salable_qty: ?number
  stock_qty: ?number (Magento stock data)
  stock_salable: ?bool (Magento stock data flag)
  source_qty: ?number (linked, enabled, in-stock items)
  reservation_qty: ?number (signed, across all events)
  threshold: ?number (out-of-stock threshold)
  calculated_qty: ?number (stock_qty + reservation_qty - threshold, before stock flag)
  manage_stock: ?bool
  backorders: ?int (0 disabled, 1 allowed, 2 allowed with notification)
  min_sale_qty: ?number
  max_sale_qty: ?number
  qty_increment: ?number
  decimal_qty: ?bool
  sources: list of
    code: string
    linked: bool
    enabled: ?bool
    in_stock: ?bool (null if no item)
    qty: ?number
  reservations: null or object
    events, orders, final_count, unknown_events: int
    truncated: bool
    open_qty, final_qty, unknown_qty: number
  errors: list of {code: string, message: string} (native requested quantity errors)
  findings: list of {severity: "blocker" | "warning" | "info", code: string, message: string, action: string}
```

The website result is an inventory and catalog check. A pass does not guarantee checkout. A blocked result identifies an explicit blocker. Unknown indicates missing decision evidence, including unsupported parent quantities. Review indicates a successful decision with warnings. Each website is independent. Several websites can share a stock, so never sum website rows.

Reservation details are a bounded sample of up to 500 events per SKU and stock. The net reservation quantity uses the full Magento service result. On a truncated sample, group totals are partial and cannot establish a final-order imbalance. No raw event metadata, order IDs or customer details are part of this contract.

## Changes from version 1

The new top-level fields are `store`, `customer_group_id`, `health` and, for supported parents, `components`. Each website records its effective `store` and an optional `alternative_qty`. Existing quantity and decision fields retain their meaning. Always inspect the schema version before parsing a report. The [batch](batch.md) and [monitor](monitor-cli.md) commands have separate schema versions.

A rejected request can have a confirmed alternative. The service checks up to three candidates derived from minimum, maximum, permitted step and observed balances in the same store and group. The original decision stays blocked. A null result means there is no confirmed suggestion in this check. Other quantities may work. The suggested value is neither a guaranteed maximum nor a reservation.

Internal batch, fulfillment and monitor probes pass a sixth argument of `false` to omit infrastructure checks, component discovery and alternative probes. Their outputs use independent, smaller field sets.

## Interpretation

Source evidence reads the persisted MSI item, link and source tables. The breakdown covers up to 500 links per stock and 500 items per SKU. Both limits apply before matching items to links. A 501st row on either side leaves `sources` empty, `source_qty` null and both fields listed in `unavailable`. A source outage rehearsal cannot use an incomplete stock link list. Magento's native salability and quantity services remain authoritative. Custom extensions that change only source-item repository results or extension attributes may show different values. Verify those stores against their external source of truth.

`orders` counts distinct resolved orders in the sample. `final_count` counts complete, closed or canceled orders with a nonzero net balance individually, even if their totals offset. `open_qty`, `final_qty` and `unknown_qty` are signed sums. Truncation limits only the event breakdown. A covering read checks at most 2,001 matching reservation IDs. For up to 2,000 matches, it selects the newest 500 by ID or all available events if fewer exist. Above that, it selects up to 500 events from the newest IDs across up to 16 distinct signed quantities. If the reservation index is unavailable, it searches the latest 20,000 reservation ID values across the installation and marks the sample incomplete. A truncated sample may be empty. A change between reads can also make the sample sum differ from the full native quantity. See [holding orders](holds.md) for sampling coverage.

Blockers take precedence over unavailable signals. If no blocker is known, a missing product status, unsupported quantity check, unavailable stock resolution or missing native decision yields `unknown`. A warning with otherwise positive decisions yields `review`. Informational findings alone allow `pass`.

The add-to-cart quantity service in the tested MSI version uses eligible source amounts for its balance check. Magento’s separately displayed salable quantity can use stock index data instead. A discrepancy is evidence to review. This module does not infer index age or automatically repair it.
