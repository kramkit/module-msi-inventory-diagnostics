# Fulfillment History

Run Order Reservation Trace for the exact order number and select a store view if the number is shared across stores. Expand an invoice, shipment, or credit memo under **Fulfillment History** to see the document number, UTC creation time, and item quantities. Access requires permission for both Order Reservation Trace and Magento's native order view.

## Interpreting sales evidence

- Each quantity comes from one sales document line and is displayed to four decimal places. A missing quantity is unavailable. Compare repeated SKUs by order item ID, and review composite parent and child lines separately. The panel shows the persisted order SKU when it differs from the document SKU. An unresolved reference has no confirmed matching item on the selected order.
- Invoice and credit memo states come from Magento. Canceled documents remain visible as historical records. Review the state before using a document as evidence of completed fulfillment or refund.
- Shipment source codes come from MSI's saved shipment-to-source associations. A blank association is shown as missing. If the association table is unavailable, the remaining shipment evidence can still be read. Historical associations can include source assignments from an upgrade or import.
- Use shipment documents to identify what the order recorded as shipped, and inventory evidence to verify deductions and reservation changes. A credit memo records a sales refund document. Verify returned inventory and its destination independently.

## Coverage and privacy

Fulfillment History uses the confirmed sales order entity ID. It reads up to 25 documents and 150 document lines per document type. It samples recent document IDs first and orders the lines by their internal ID within each document. Sample warnings identify when documents or lines were left out. Run the trace after active fulfillment settles if the two reads disagree.

The panel reads only document identifiers, dates, states, quantities, order item references, SKUs, and persisted shipment source codes. No Magento fulfillment or inventory records are written.
