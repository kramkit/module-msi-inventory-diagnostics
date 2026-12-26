# Batch inventory diagnostics

Use `kramkit:msi:batch` to check a list of SKUs for specific websites. The command reads CSV from standard input and reports one JSON object per line as it processes the list. It uses the same read-only MSI checks as the single-SKU diagnosis and skips infrastructure checks, component discovery and alternative quantity probes.

```bash
bin/magento kramkit:msi:batch --strict <<'CSV'
sku,website,qty,store,group
TRAIL-SHOE-42,base,2,,
"Café, medium roast",europe,1.25,fr,0
CSV
```

The first line must be exactly `sku,website,qty,store,group`. Supply all five columns on each data line. Enter a SKU and an exact storefront website code. An empty `qty` requests one unit. An empty `store` uses the website's default store view. An empty `group` uses Magento's current group context, and `0` selects the guest group. An explicit store view must be active and belong to the selected website. Codes and SKU whitespace are kept as supplied.

Use UTF-8 with an optional BOM and LF or CRLF line endings. Put fields containing commas or double quotes in double quotes. Escape a literal double quote by doubling it. Keep each record on a single line. A blank line in the data is an invalid record.

One batch accepts up to 1,000 data records and 1 MiB total input, including the header and line endings. Each line may contain up to 4,096 bytes, including its line ending. An oversized data line is reported and skipped if the batch remains within the total limits. An invalid header or a batch limit stops processing. The command reads only standard input. Use your shell's redirection or pipelines to supply data.

## JSON results

Every object contains `schema_version` (`1`), the physical input `line` (header is line 1), and `status`. Completed diagnoses use `pass`, `blocked`, `review`, or `unknown`. They include the catalog `sku`, resolved `website` and `store`, `customer_group_id`, `requested_qty`, `stock_id`, `stock_qty`, `source_qty`, `reservation_qty`, `salable_qty`, and a sorted list of unique `finding_codes`. Unavailable evidence is `null`. A quantity of zero is an observed value.

Errors use `status` of `invalid` or `error` and contain a stable `error` code. Check the corresponding input line to correct a record or rerun the single-SKU diagnosis for more detail.

| Code | Meaning |
| --- | --- |
| `invalid_header` | The input is empty or the first line is not the expected header. |
| `invalid_csv` | The data line has incorrect columns, malformed quoting, invalid UTF-8, or control characters. |
| `missing_sku_or_website` | A required field is blank. |
| `invalid_diagnostic_input` | Magento rejected a row's SKU, scope, or quantity. |
| `line_size_limit` | The line exceeds 4,096 bytes. |
| `row_limit` | Input continues after 1,000 data records. |
| `input_size_limit` | Input exceeds 1 MiB. |
| `input_read_failed` | Reading standard input failed. |
| `diagnostic_failed` | The diagnostic or its JSON output could not be completed. |

The command returns the first applicable exit code in this order.

| Code | Meaning |
| --- | --- |
| `1` | At least one execution or input read failed. |
| `2` | At least one input error occurred. |
| `3` | `--strict` was supplied and at least one diagnosis returned `blocked`, `review`, or `unknown`. |
| `0` | The command completed without errors and met any `--strict` requirement. |
