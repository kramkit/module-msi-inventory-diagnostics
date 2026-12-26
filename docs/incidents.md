# Inventory incidents

Open **Stores → Inventory → Inventory Incidents** to triage confirmed findings across all pages of the [Inventory Monitor](monitor-admin.md). The workspace reads stored observations. Use the **Manage Inventory Monitoring** permission to open the workspace.

Start with unacknowledged requests. Groups with open alerts appear first, followed by acknowledged and recovering groups. Within those priorities the oldest active incident appears first. The cards show when the oldest request was confirmed, how recent the checks are, how many distinct SKUs and websites are involved, and a suggested next check.

- **Confirmed groups** collect requests that share a confirmed signal and evidence such as an MSI stock ID or a website scope. A website fallback is used when the original stock evidence is unavailable. Quantity rejections also retain their store view and customer group. A shared signal helps prioritize investigation. Verify the cause before changing inventory.
- **Affected requests** are individual watches, including their saved quantity and scope. A SKU can have several requests. One watch can appear in several groups if several signals were confirmed together. The summary counts each matching watch once. Requested quantities are never added together.
- **Recovering** means a confirmed watch has recorded one clear check and is waiting for a second. **Verifying** means a watch is waiting for repeat evidence and has no confirmed incident. Choose **Review verifying requests** to see that queue. A confirmed watch with changed evidence stays with the confirmed signal until Monitor records another confirmation or resolves the incident.
- **Website coverage** includes clear, pending and resolved watches alongside active watches on the selected website. It tracks checks up to 60 minutes old independently of the signal filter. Failed checks are also counted as failed even if they are recent. When checks are stale or missing, review the schedule and last run in Inventory Monitor before drawing conclusions.

Use the **Website** and **Signal** filters to narrow the report. Filter values match exactly. Open a group to view its saved requests, latest evidence and individual Monitor links. If your role also has the **MSI Inventory Diagnostics** permission, use **Diagnose** to run a separate on-demand check with the request's SKU, website, quantity, store view and customer group. Catalog discovery rows show the results of integrity checks.

Choose **Preview Group Recheck** to review the watches that match the current filters. Confirm the [group recheck](recheck.md) to record a fresh Monitor observation for each selected watch.

## Command line

```bash
bin/magento kramkit:msi:incidents
bin/magento kramkit:msi:incidents --website=base --signal=source_stock_difference --json --strict
```

`--json` returns a timestamped report with `schema_version` `1`, exact filters, available filter values, lifecycle counts, website coverage, incident groups and matching requests. Group `watch_ids` and `verification_watch_ids` refer to the `watch_id` of the corresponding request. Timestamps are UTC, quantities are decimal strings, and a null stock ID means its evidence is unavailable. The CLI returns the whole matching report.

Exit status `0` indicates a complete read. With `--strict`, exit status `3` indicates at least one matching unacknowledged confirmed alert. Acknowledged, recovering and verifying watches and stale checks remain visible without triggering that exit status. Status `2` indicates invalid input. Status `1` indicates a failed read. A data error with `--json` returns `schema_version` and `error` in place of the report. The workspace and command fail visibly if the stored observations cannot be read or there are more than 1,000 watches to aggregate.
