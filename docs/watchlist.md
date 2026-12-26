# Watch List Import

Open **Stores → Inventory → Watch List Import** with the **Manage Inventory Monitoring** permission. Paste CSV and choose **Preview watch list**. Review the line numbers and outcomes, correct any invalid or conflicting requests, then choose **Confirm watch list import**. Preview the CSV again after editing it.

## CSV format

Use the same inputs as the diagnostic batch command. The first line must be `sku,website,qty,store,group`. Use UTF-8 and one request per physical line. Double any literal quote within a quoted CSV field.

```csv
sku,website,qty,store,group
"Outdoor, blue",base,1.25,,
TEA-01,europe,,eu_en,0
```

Use a source-managed product SKU and a storefront website code. A blank quantity uses 1, and explicit quantities support up to four decimal places. Leave the store or group empty to use Magento defaults. An explicit store view must be active and belong to the selected website. Customer group `0` selects the guest group.

The Admin accepts up to 50 data rows and the CLI up to 500. The input limits are 1 MiB per submission and 4,096 bytes per line. The monitor supports up to 500 manual watches across imports and individual additions.

## Review and apply

| Outcome | Effect |
| --- | --- |
| New watches | Confirmation adds one watch per distinct SKU, website, quantity, store and group. |
| Already monitored | The existing manual watch is used. |
| Duplicate requests | The first matching line represents the watch. The preview shows its line number. |
| Invalid requests | Correct the line before applying. |
| Catalog watch conflicts | An automatic watch covers the same request. Remove the conflicting row from the CSV to proceed. |
| Could not check | Retry after the reported validation or monitoring issue is resolved. |

The preview checks current catalog and watch data. Apply revalidates the list under the inventory monitor lock. If an Admin request would add a watch outside the reviewed set, preview the list again. A valid import saves each new watch with its first observation in one transaction. Reapplying the same file recognizes the saved watches. If any row fails validation or the required inserts fail, the batch is blocked or rolled back.

## Command line

```sh
bin/magento kramkit:msi:watchlist --json < watchlist.csv
bin/magento kramkit:msi:watchlist --apply --json < watchlist.csv
```

Omit `--json` for a plain-text report. The JSON report has `schema_version`, `mode`, `status`, `error`, `counts`, and `rows` fields. Each row has its physical `line` and a `status`. Rows can include the canonical request, a stable error code, a validation message, or a `duplicate_of` line. The overall status is `ready`, `unchanged`, `applied`, `blocked`, or `error`.

Exit code `0` indicates a valid preview, a successful apply, or requests already covered by manual watches. Exit code `2` indicates invalid input, a catalog conflict, or insufficient manual watch capacity. Exit code `1` indicates a read, validation, monitor lock, diagnostic, or storage failure.
