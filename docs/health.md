# Inventory infrastructure health

Inventory infrastructure health shows installation-wide context for the product diagnosis. Expand the Admin panel to see each check's evidence and follow-up. The CLI and JSON report expose the same checks. In JSON, the `health` object contains its overall `status` and a `checks` list. Each check has a stable `code`, a `label`, a `status`, an `evidence` string and an `action` string.

The overall status is **Review** when any check shows evidence worth investigating, **Unknown** when evidence is incomplete and no check reports Review, and **OK** when all checks provide the expected available evidence. These checks are independent of the per-website salability decision and do not affect the CLI result for that decision. Follow-up items are instructions for your team. Generating the report uses only read operations.

## Indexers and changelogs

The report reads Magento's current state for both the MSI `inventory` indexer and the legacy `cataloginventory_stock` indexer. The legacy indexer remains relevant to the default stock.

For each indexer in scheduled mode, the report compares the materialized view's last applied version with the latest retained changelog version. A newer version or an active update merits a recheck after the next index cron run. Normal inventory updates can create a temporary gap. Version differences are useful for identifying pending work and should not be interpreted as a count of affected products or changelog rows. A cleared changelog can have a latest available version of zero. For an indexer that runs on save, the scheduled changelog check is inapplicable and marked OK. A missing or unreadable scheduled changelog is marked Unknown.

## Index cron

The report reads the latest retained terminal entry for `indexer_update_all_views` and `indexer_reindex_all_invalid`. A successful completion recorded in the last 15 minutes is OK. Older success, a failed run or a missed run merits review. A missing entry or unusable completion time is Unknown. A pending or currently running entry has yet to provide completion evidence. Times are displayed in UTC.

## Reservation salability consumer

The check resolves the configured transport for `inventory.reservations.updateSalabilityStatus`. With Magento's database transport, it reads status timestamps for that topic in the consumer's configured queue. It checks for messages awaiting processing, completion or retry for more than 15 minutes, recent errors within 15 minutes and, when neither review condition applies, an acknowledgment within 15 minutes.

An acknowledgment is evidence of recent queue activity. Use worker monitoring to confirm the consumer process currently runs and review consumer logs to verify the handler's behavior. An empty or missing queue, a consumer declaration, or an interval without observed events leaves the current state Unknown. For a broker or custom transport, check the consumer and queue in the messaging platform. The report reads neither message bodies nor log text and omits transport names, connection details and exception text.
