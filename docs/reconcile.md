# Warehouse reconciliation

Compare an external warehouse CSV feed with Magento MSI source items. Use **Stores > Inventory > Warehouse Reconciliation** in Admin and paste the CSV into the form. The Admin screen requires the **Warehouse Reconciliation** role permission and accepts up to 200 data rows. A review row with an existing SKU offers **Diagnose SKU** to roles with the **MSI Inventory Diagnostics** permission.

Use the CLI for up to 1,000 data rows or for automated checks. The command reads standard input.

```bash
bin/magento kramkit:msi:reconcile --json --strict <<'CSV'
source_code,sku,quantity,status
warehouse-east,TRAIL-SHOE-42,12.2500,1
warehouse-west,"Café, medium roast",0,0
CSV
```

Each feed accepts up to 1 MiB. Start with the exact header shown above. Use UTF-8, optionally with a BOM, and LF or CRLF line endings. Each data record occupies one physical line of up to 4,096 bytes, excluding the line ending. Enclose fields containing commas or quotes in double quotes and double any literal quote inside a quoted field. A blank data line is invalid.

Use exact Magento source codes and SKUs, including case, accents, and spaces. Quantity must be a decimal in the range `-99999999.9999` to `99999999.9999`, with a decimal point for fractional values and a maximum of four decimal places. Enter native MSI item status `1` for in stock or `0` for out of stock. Every occurrence of a duplicate source and SKU pair is invalid and excluded from comparison.

## Interpret the results

The report shows the feed and persisted Magento quantity and status for each comparable item. The signed quantity delta is **feed minus Magento**. A positive delta means the warehouse feed reports more units. A disabled source is flagged even when its item matches. Check source or product identity for missing codes, source assignment for a missing item, and the warehouse export or stored item for quantity and status differences.

Reconciliation is read-only and covers the submitted rows. It compares persisted source item quantities before Magento considers website stocks, reservations, or salability. Reads use the inventory available during the comparison. Run **Diagnose SKU** for website availability.

In Admin, expand **Source breakdown** for per-source counts. In a mixed result, use **Show only rows that need review or correction** to hide matched rows. The counts still cover the entire feed.

The JSON output contains `schema_version` (`1`), the report `status`, and, when a comparison runs, `totals` and `rows`. Totals count rows, matched rows, rows that need review, and invalid rows. Each row has a physical `line` number, a `matched`, `different`, or `invalid` status, and a list of stable `finding_codes`. Feed and Magento quantities are four-place decimal strings. Quantities, flags, or identifiers without usable evidence are `null`. Feed and Magento statuses are integers when present.

The JSON `sources` list follows the input order of first appearance. Each exact `source_code` has a `source_status` of `enabled`, `disabled`, `missing`, or `unverified` (only invalid rows supplied that code). Rows without a valid source code appear under a `null` code and an `invalid` source status. The `matched`, `review`, and `invalid` counts partition a group's rows. The `warehouse_lower` and `warehouse_higher` counts compare feed quantity to Magento per SKU. A row can also contribute to `status_differences`. The `comparison_unavailable` count covers rows without persisted source item quantity and status evidence, including invalid rows.

The overall status is `pass` when every row matched, `differences` when any compared row needs review, `invalid` when an input error occurred, and `error` on an execution or standard input read failure. Header and feed limit errors identify the affected line when available in `error_line` and stop the comparison. Correct row input errors before rerunning.

| Exit code | Meaning |
| --- | --- |
| `0` | The comparison completed and met any `--strict` requirement. |
| `1` | A read or execution failure prevented comparison. |
| `2` | The feed or at least one row was invalid. Valid rows in a structurally accepted feed are compared. |
| `3` | `--strict` was set and at least one valid row needs review. |
