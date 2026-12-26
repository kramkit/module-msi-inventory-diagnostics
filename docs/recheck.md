# Recheck an inventory incident

Open **Stores → Inventory → Inventory Incidents**, choose a confirmed group, and select **Preview Group Recheck**. The preview lists the saved watches and each watch's website, store view, customer group and requested quantity. The current Website and Signal filters determine which watches qualify. The **Manage Inventory Monitoring** permission covers the preview and confirmation.

Review the selection, then choose **Confirm and recheck**. The confirmation is valid for one submission within ten minutes in the same Admin session. Monitor compares the current group membership and the selected observations with the preview before starting. If a scheduled check, another operator or a watch change invalidates the preview, open a new preview.

Each operation can check up to 25 watches. For larger groups, open the appropriate page of affected requests and choose **Preview this page** to review up to 24 displayed watches. Check the IDs after every batch because the order changes as watches recover. To select a different subset, copy the IDs you want from **Show member watch IDs** and enter them as a comma-separated selection. The group's request cards link to individual watches by ID. Submit a fresh preview for each additional subset.

Recheck runs one observation per selected watch using the regular Monitor lifecycle. A confirmed condition still follows the normal evidence and recovery requirements. Recheck saves the resulting observation and lifecycle state in Monitor. It leaves inventory, the scheduled-check setting, catalog discovery and the last batch timestamp unchanged. It can run while scheduled checks are paused. If another monitor operation owns the lock, wait for it to finish and preview again.

## Command line

Use the [incident report](incidents.md) to find a group ID in the JSON output, then preview the current membership. Add `--apply` to record observations. Repeat `--watch-id` to select specific members. Repeat the same filters and IDs in the apply command to run against the same scope. CLI apply resolves the current membership under the monitor lock at execution time.

```bash
bin/magento kramkit:msi:incidents --json
bin/magento kramkit:msi:recheck --group='stock:4:::source_stock_difference' --website=base --json
bin/magento kramkit:msi:recheck --group='stock:4:::source_stock_difference' --website=base \
    --watch-id=31 --watch-id=44 --apply --json
```

The JSON report includes `schema_version` `1`, the group and current filters, current member IDs and the selected request details. Admin and CLI apply show the outcome and the lifecycle state before and after each check. A null `after_state` means the resulting state is unavailable. Open the individual watch in Monitor for the full evidence.

| Outcome | Meaning |
| --- | --- |
| `recorded` | Monitor saved an observation from a completed probe. |
| `probe_failed` | The probe failed and Monitor saved the failure observation. |
| `record_failed` | Monitor could not complete the observation write. Review the watch before retrying. |
| `not_checked` | The batch time budget expired before this watch could run. |

Exit status `0` indicates a successful preview or all checks recorded. A preview of an oversized group returns `selection_required` and lists the current member IDs. Status `2` indicates input rejected before sampling, including a busy monitor or a missing subset for an oversized group. Status `1` indicates a failed or partial operation. If a probe or write fails, other selected watches can still complete within the batch budget. Review the per-watch outcomes before retrying a subset.
