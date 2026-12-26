# Redacted support evidence

In Admin run a product diagnosis and choose **Download redacted JSON**. The download repeats the diagnosis for the submitted SKU, scope and quantity. A concurrent inventory change can produce a different reading. The result is generated in memory as `inventory-evidence.json` under the same role permission as the product report.

For the equivalent CLI export, use the following command.

```bash
bin/magento kramkit:msi:diagnose 'EXAMPLE-SKU' --qty=2 --redacted
```

The `--redacted` option implies JSON. The report records website outcomes, observed quantities and flags, inventory limits, aggregate reservation metrics, and recognized findings and health checks. Website rows use their list position. Identical stocks and sources have matching aliases such as `stock-1` and `source-1` throughout the report. Aliases are assigned again on every export, so compare them within one report.

The export omits the SKU, names, original identifiers, product type, components, individual order data, and diagnostic messages. Quantities, limits, aggregate order counts, and the relative structure of your websites, stocks and sources can still be sensitive. Review the file before sharing it.

The support schema is versioned independently from the [ordinary diagnostic report](report.md). A successful export has `schema_version` set to `1` and includes `requested_qty`, `websites` and `health`. An unavailable numeric or boolean signal is `null`. A value of zero is an observation.

With `--strict`, the command exits with code `3` when any website has a `blocked`, `review`, or `unknown` result. The JSON is still printed. A report without a strict failure exits with code `0`. Invalid diagnostic input exits with code `2` and returns `invalid_diagnostic_input`. A diagnostic execution failure exits with code `1` and returns `diagnostic_failed`. Both diagnostic errors use the versioned JSON envelope with `schema_version` and `error`.

## Order evidence

In [Order Reservation Trace](orders.md) choose **Download redacted order evidence**. The Admin download requires permission to trace reservations and view sales orders. It reads the selected order again, samples fulfillment documents twice and rechecks the trace around that sample. A detected change during export produces HTTP 409. Run the trace again after fulfillment settles. Changes between viewing the original page and starting the download can appear in the file.

`order-inventory-evidence.json` uses `kind` set to `order_reservations` and `schema_version` set to `1`. Each file assigns its own SKU, stock and source aliases. Match aliases within one file only. An order number, document number, reservation ID, timestamp, raw metadata, address or customer field has no place in this format.

- Compare `movement_count` and `balance_count` with the exported list lengths to detect display limits. Check `coverage` and `unresolved_count` before interpreting a balance. Quantities are signed four-place decimal strings. An unavailable quantity is null. A supported difference equals observed minus expected.
- Check `fulfillment.status` separately. For a ready sample, inspect shipment source availability and the document and line truncation flags for each type. A credit memo cannot establish a warehouse return by itself.
- Quantities, lifecycle and the combination of document lines can identify an unusual order. Inspect the file before sending it to a trusted recipient. Order-level exports are available only in Admin.
