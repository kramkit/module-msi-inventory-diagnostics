# Source Health

Open **Source Health** from a website result in the Magento Admin MSI Inventory Diagnostics report. The shortcut runs the check for the diagnosed SKU and website. You can change the SKU, website or active store view on the Source Health page. The report uses the existing permission to view MSI Inventory Diagnostics.

```bash
bin/magento kramkit:msi:source-health --sku='SKU-001' --website=base
bin/magento kramkit:msi:source-health --sku='SKU-001' --website=base --store=default --json --strict
```

The website selects its Magento MSI stock. The store view selects scoped product status and inherited inventory configuration. If omitted, the report uses the website's active default view. The SKU must exist, and an explicitly selected view must be active and belong to the selected website.

## Read the results

- **Below threshold** means that the on-hand quantity on a linked, enabled source with an in-stock item is strictly below its low-quantity notification threshold. Shortfall is the threshold minus the observed quantity. Equality passes.
- **Threshold origin** shows the saved source override, the legacy product override on the default source, or inherited store configuration. An explicit zero remains a threshold. An absent or blank effective threshold is shown as **No threshold configured**, with no comparison. The product override only applies to the default source. Other sources with no override inherit scoped configuration.
- **Source disabled**, **Source item missing** and **Source item out of stock** describe independent inventory facts. Source rows with these statuses do not generate a below-threshold finding. If no linked source has this SKU or every assigned source is disabled or marked out of stock, the report needs review. A partial source list cannot establish that all assignments are missing.
- The report only compares quantities when the product is assigned to the website, enabled for the store view and managed at source level, with effective **Manage Stock** enabled. Magento composite parents can be investigated by entering the component or variant SKU.
- The report inspects up to 250 links in stock priority order, with source code breaking ties. A larger stock produces a visible coverage finding. Missing, out-of-stock and disabled rows count toward this limit.

Use the findings to review source inventory and configured notification values. Use the main MSI Inventory Diagnostics report for salable quantity, out-of-stock thresholds, reservations and purchase quantity validation. This check reads current data on demand and performs no writes. It sends no alerts.

## Command output

JSON uses `schema_version: 1`. Quantities are exact decimal strings with four fractional digits. Unavailable quantities and comparisons that were skipped are `null`. Find the per-source state in `sources[*].status`, the boolean comparison in `sources[*].below_threshold`, and stock-level coverage findings in `issues`. The summary counts the linked sources inspected, the number evaluated and the number below threshold.

| Exit | Meaning |
| --- | --- |
| `0` | A report was generated. In strict mode there were no below-threshold findings or incomplete evidence. |
| `1` | The check could not be completed. |
| `2` | Input was invalid. |
| `3` | Strict mode found a below-threshold source, no eligible source or incomplete evidence. The report is included. |

In strict mode, valid inapplicable outcomes such as a disabled product or an intentionally unset threshold can return 0. Missing stock mappings, missing or fully excluded source assignments across the stock, invalid evidence and truncated coverage return 3 when reported.
