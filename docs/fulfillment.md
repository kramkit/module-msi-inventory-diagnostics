# Fulfillment Check

Open **Stores → Inventory → Fulfillment Check** in Magento Admin. Select a website, optionally select one of its active store views and a customer group for sales quantity limits, and paste up to 20 lines of `sku,qty` CSV. The first row may contain the header. Double quotes enclose comma-containing SKUs, and doubled double quotes represent literal quotes inside a quoted field. Use a decimal point and one to four decimal places for fractional quantities. Each quantity and each combined SKU total must be between 0.0001 and 99999999.9999 inclusive. Repeated rows and aliases resolving to the same catalog SKU are combined before the checks run.

```csv
sku,qty
CABLE-1M,2
"CABLE, RED",0.75
CABLE-1M,1
```

Physical coverage uses the positive item quantities reported at linked, enabled sources where the item is in stock. Each source must cover the full combined quantity of every physical line to qualify as a common source. Split coverage means that eligible stock can cover every physical line across the stock's sources and no single source covers the basket. Unknown observations can prevent a conclusive result. Composite products require the specific variants or physical component SKUs. Virtual and downloadable SKUs remain in the sales checks. A missing or unsupported product leaves the basket's physical coverage unconfirmed.

The sales checks report catalog restrictions and Magento's native quantity decision, salable quantity and stock-level reservations. Source evidence represents a read-only snapshot and does not allocate inventory, choose a shipment source, or estimate shipping. Use the displayed source and sales evidence to review the request in your fulfillment workflow.

## Illustrative allocation

When Magento accepts every requested line and the physical inventory evidence is complete, the report can show quantities per source for each physical SKU. It first chooses a common source when available. With up to 10 eligible sources it finds the smallest combination that covers all physical lines. With larger pools a bounded heuristic favors covering entire lines, then larger quantities. The heuristic can use more sources than necessary. Ties use source-code order. Within the selected set, the largest usable quantity for each SKU is used first to avoid unnecessary splits. A SKU can span sources when needed. Whole-unit products can use only whole units at each source. A fractional balance remains visible in physical coverage even when it cannot support a whole-unit allocation.

Use the illustration to review sourcing options. It does not run Magento's Source Selection Algorithm, assign inventory, create shipments, or promise delivery. The report omits an allocation when sales are blocked or unconfirmed, a physical line has a warning, source quantities are incomplete, a shortage exists, observations conflict, there are no physical lines, or the heuristic cannot cover the basket within 64 selections.

## Warehouse outage rehearsal

Start with **Rehearse a source outage** in [Inventory Network](network.md) to preselect the website and source. Alternatively, enter one exact source code in **Source to rehearse offline**, then run the check. Find source codes under **Stores → Inventory → Sources**. The source must exist and be linked to the stock assigned to the selected website. A linked source that is already disabled can be selected and contributes no eligible stock to either result.

The report compares live physical coverage with the same inventory snapshot after excluding the selected source. It lists the lost and remaining sources that can cover the complete physical basket and the confirmed short SKUs with their individual quantities. Short lines include any shortages already present before the exclusion. A confirmed short line requires complete quantity evidence for that SKU. When the stock or source links change during the check, rerun the report before using the scenario. An illustrative outage allocation uses the same allocation rules as the live check and can only use the remaining sources with complete evidence. Magento sales results reflect live conditions only. The rehearsal leaves stock assignments, item quantities, reservations and orders untouched.

## CLI

```sh
bin/magento kramkit:msi:fulfillment --website=base --json < items.csv
bin/magento kramkit:msi:fulfillment --website=base --exclude-source=warehouse-east --strict --json < items.csv
```

The CLI accepts the same CSV on standard input. Use `--store=default` for a specific active store view and `--group=0` to check guest quantity rules. Add `--json` for one JSON object with schema version, scope, physical coverage, native decisions and per-line source evidence. Source quantities and requested quantities are exact decimal strings. Magento's stock-level quantities use the numeric values returned by its APIs. By default the command exits with code 0 when it produces a report, 2 for invalid input, and 1 for a command failure. Inspect the report for physical shortages, unresolved observations and sales blockers. The `allocation` field is null when an illustration is unavailable. An allocation contains `method` (`single_source`, `minimum_sources`, or `greedy`), `source_count`, selected `sources`, and `lines` with a canonical `sku` and `assignments`. Each assignment contains a `source` code and `qty` as a decimal string.

Use `--strict` in an automated check to return 3 when Magento sales are blocked or unconfirmed, or a physical basket lacks an allocation. An accepted virtual-only basket can pass. Use `--require-single-source` to return 3 unless an allocation uses exactly one source. This stricter option also rejects virtual-only baskets. Both options preserve the report, including JSON output.

Use `--exclude-source` once to add the rehearsal. An empty value, an unknown code or a code outside the website's stock returns 2. With an exclusion, `--strict` requires an allocation for the physical basket under both scenarios and still checks live Magento sales. With `--require-single-source`, both scenarios must have a one-source allocation. The two scenarios can use different sources.

In JSON, the optional `outage` object contains `excluded_source`, `physical` with the same structure as live coverage, `lost_common_sources`, `short_line_count`, `short_lines` and `allocation`. Each short line contains the canonical `sku` and exact decimal `shortage_qty`. The existing top-level fields continue to describe the live snapshot.
