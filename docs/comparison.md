# Inventory Comparison

Use this check before and after an import, source reassignment or quantity rule change. Pick the quantities your customers buy. Include a request that should stay blocked as a control. The comparison records what changed between two reads. Concurrent orders, index updates or changes to the default store may also explain a difference.

## Run the check in Admin

1. Open **Stores → Inventory → Inventory Comparison**. Paste requests with the exact [batch CSV header](batch.md). Keep all five columns. A blank store follows the website default on each run. An explicit store stays fixed. A blank group uses Magento's current context and group `0` selects guests.
2. Choose **Download snapshot** and keep the file private. For one request, open the website section of a product diagnosis and use **Download snapshot** there. Both paths run fresh checks.
3. Wait for the import and its inventory updates to finish. Select the original file on the same installation and choose **Compare with live inventory**.
4. Review **Worse** and **Incomplete** first. Expand the changed fields and check source quantities alongside the total. Choose **Diagnose request** to rerun the full product report with that scope.

```csv
sku,website,qty,store,group
TRAIL-42,base,2,,0
TRAIL-42,regional,6,regionalview,0
"Café, medium",base,1.25,,
```

If the regional website initially has eight eligible units at North and one at South, a request for six may pass. If North later has two units and South still has one, a blocked result appears under **Worse**. If the same six units instead move from North to South, the total stays at nine and the source differences remain visible under **Same decision, new evidence** when the decision stays the same.

Operators with **Manage Inventory Monitoring** can choose **Preview watches for worse decisions** when a comparison has regressions. The [watch list preview](watchlist.md) receives only those rows. It preserves explicit store selections, blank defaults and guest group zero. Check the CSV before confirming. Existing watches keep their observations.

## Automate a check

Run from the Magento root. Keep files in an access-controlled working directory outside the web root. Use a new file name for each baseline. Only use a capture that exited successfully. Failed captures can also write a JSON error to standard output.

```sh
umask 077
php bin/magento kramkit:msi:compare --capture < "$HOME/requests.csv" > "$HOME/before.json"
```

After the change, choose one policy for the saved file.

```sh
php bin/magento kramkit:msi:compare --strict --json < "$HOME/before.json"
php bin/magento kramkit:msi:compare --fail-on-change < "$HOME/before.json"
```

| Exit | Meaning |
|---|---|
| 0 | Capture succeeded or the comparison completed without violating the selected policy. |
| 1 | Execution failed or at least one comparison was incomplete. This takes precedence over policy failures. |
| 2 | Invalid input, an exceeded limit or a comparison policy supplied during capture. |
| 3 | A worse decision with `--strict`, or any difference including improvements with `--fail-on-change`. |

**Unchanged can include blocked requests.** Use [batch checks](batch.md) to test current availability independently. A baseline records evidence for later comparison. Capturing it does not certify that every request is available or conclusive.

## Read the results

The version 1 snapshot stores `schema_version`, UTC `captured_at` and `requests`. Each request contains the catalog SKU, website, normalized quantity, selected store, customer group and `facts`. The facts include decision status, effective store, stock ID, catalog and salability flags, stock settings, quantities rounded to four decimal places, sorted finding codes and linked source details.

Version 1 JSON results contain `schema_version`, `captured_at`, UTC `checked_at`, `totals` and `items`. Each item repeats the request scope and contains `verdict`, the `before` and `after` statuses, a nullable `error` and `changes`. Each change gives the field, previous value, current value and source code when applicable. Source codes match exactly. A missing value and zero remain distinct. Text output omits individual unchanged rows.

| Verdict | Meaning |
|---|---|
| `regressed` | Pass became Review or Blocked, or Review became Blocked. |
| `improved` | The decision moved in the opposite direction. |
| `changed` | The decision stayed the same and at least one recorded fact changed. |
| `unchanged` | The decision and recorded facts stayed the same. |
| `incomplete` | The request is unavailable, its catalog SKU changed, a probe failed or either reading lacks conclusive evidence. Field differences are withheld. |

## Limits and handling

Admin accepts up to 50 requests per file. The CLI accepts up to 500. CSV input is limited to 1 MiB, snapshots to 2 MiB, linked sources to 200 per request and field changes to 12,000 per comparison. Split larger checks. A malformed document or duplicate canonical request invalidates the file. An individual failed recheck leaves other results visible.

Snapshots contain real SKUs, website, store, stock and group identifiers, source codes, quantities and commercial settings. They omit raw extension messages, customer details and order records. The module does not persist uploaded files. The format has no signature or installation binding. Use a trusted original from the same installation. For an external handoff, review a separate [redacted product report](support.md).
