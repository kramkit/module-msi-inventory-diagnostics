# Reservation discrepancy review

Open **Order Reservation Trace** in the Magento Admin Inventory menu and choose **Reservation Discrepancy Review**. The page requires both access to Order Reservation Trace and permission to view Magento sales orders.

Run Magento’s read-only reservation check for the intended installation and copy the relevant raw output lines.

```bash
php bin/magento inventory:reservation:list-inconsistencies -r
```

Paste the output in **Raw reservation discrepancy lines** and choose **Review discrepancies**. The four fields are the exact order number, exact SKU, signed quantity with six decimal places, and stock ID. Use the raw lines as printed, including leading zeros in the order number. IDs containing colons are ambiguous in this format. The review flags invalid lines and repeated order/SKU/stock combinations, including repeats with different quantities. It flags a reported zero separately because it shows no discrepancy at the displayed precision. You can paste up to 64 KiB, 100 lines and 10 distinct order numbers per review.

**Opposite quantity in the pasted report** links nonzero lines with equal magnitude and opposite signs for the same exact order number and SKU on different stocks. Duplicated or conflicting lines are excluded from these links. Inspect each stock separately even when the total is zero. The link describes the pasted report only. It cannot establish whether stock was transferred.

The preview independently traces each eligible order number once. It displays the reported quantity and, where the evidence supports comparison, the current expected balance minus the observed balance. Magento’s raw output uses the same direction.

- **Consistent with current evidence** means the signed quantities agree for an exact order, SKU and stock.
- **Different from current evidence** means the signed quantities differ. The pasted report may be stale.
- **Order unresolved** means the pasted order number could not identify a single exact order. The raw format has no store-view field. Open Order Reservation Trace and select the store view if the order number is shared.
- **No retained movements for this order** means the trace searched the SKU and found no attributable reservation history for the order. Cleanup may have removed earlier evidence. Keep the earlier report private and compare it with shipment sources and any stock mapping history. Absence of rows cannot confirm a repair.
- **SKU or stock unresolved** means the trace has no balance for that exact pair. **Comparison unsupported** means the pair exists in the trace, but the expected balance could not be established.
- **Incomplete evidence** means the sample was limited, changed during reading, or could not be verified. Use **Open order trace** to see available evidence and coverage warnings.
- **Review time limit reached** means the five-second investigation budget expired. The review stops starting new investigations and omits any trace that finishes after the deadline. Retry with fewer orders.

The preview is read-only and processes the paste in the current Admin request. A match describes the current evidence. Review the order’s fulfillment records and stock assignment history when investigating a discrepancy.
