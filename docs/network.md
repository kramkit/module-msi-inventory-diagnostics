# Inventory Network

Open **Stores > Inventory > Inventory Network** in Magento Admin with the MSI Diagnostics view permission. Refresh the page to re-read the current configuration. The same report is available on the command line.

```sh
bin/magento kramkit:msi:network
bin/magento kramkit:msi:network --json --strict
```

Start with **Website assignments** and follow a stock ID to its linked sources. A smaller source priority value comes first. When priority values match, the report orders those source codes for display only. The source list shows disabled and unlinked sources, the stocks each source is linked to, and the websites for which it is the sole enabled source. A website with zero active store views still appears in the configured dependency list. The Admin website and store view are excluded.

Expand **Rehearse a source outage** on an assigned stock, select an active website and an enabled source, and choose **Enter basket items**. The [Fulfillment Check](fulfillment.md) form opens with both codes selected. Submit your quantities to check the current mapping and compare physical coverage without that source.

A stock is shared when more than one storefront website is assigned to it. A source is shared when it links to more than one existing stock. Multiple websites on a shared stock count as one stock link per source. Unassigned stocks have no storefront website links and may be intentionally staged or serve other channels. A disabled or unlinked source can also be intentional. Magento's Default Stock with its sole enabled Default Source is expected configuration.

The report treats missing website-to-stock routes and stocks with no enabled sources as critical when a website with active store views is affected. A missing route or zero enabled sources for an inactive website, dangling links, and one enabled source on a non-default arrangement serving active websites are warnings. Unassigned stocks and websites without active store views are informational. Review the suggested next step before changing configuration.

The report reads MSI and store metadata only. It does not check quantities, SKU assignments, reservations, indexes, salability or whether a source can fulfill any specific order. Third-party routing and channels other than Magento websites are outside its scope.

## Output and exit codes

JSON output is one object with `schema_version: 1`. The `status` field is `complete`, `read_failed`, or `limit_exceeded`. A complete report contains distinct entity counts and severity counts in `summary`, entity arrays in `websites`, `stocks`, and `sources`, and `findings` with `severity`, `code`, `stock_id`, and `subject`. Each website has a `stock_status` of `linked`, `missing_link`, or `missing_stock`. Each stock's `source_links` contains a code, priority and state of `enabled`, `disabled`, or `missing`. Website and stock `sole_source_code` is populated only when the linked stock has exactly one enabled source. Each source's `sole_website_codes` lists those configured websites.

If a database read fails or crosses a limit, `summary` is null and the entity and finding arrays are empty. `limits` lists the read bounds and `limited_datasets` lists any exceeded bounds. The bounds are 256 websites, 4,096 active store views, 512 stocks, 1,024 sources, 512 website links, and 4,096 stock-to-source links. A result within every bound is complete, including an exact match to a bound.

| Code | Meaning |
| --- | --- |
| 0 | Complete report. With `--strict`, no critical or warning findings were found. |
| 1 | Incomplete report in either mode. |
| 3 | Complete report with critical or warning findings in `--strict` mode. |
