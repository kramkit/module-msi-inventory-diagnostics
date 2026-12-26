# Order Hold Queue

Open **Stores → Inventory → Order Reservation Trace**, then **Order Hold Queue**. Select a storefront website, a minimum order age in hours, and open orders, final orders, or both. The queue uses the order's creation time in UTC. MSI reservation rows have no creation timestamp.

Use **Exact order item SKU** to look for the case-sensitive SKU stored on the order item. The current catalog SKU can differ after a rename. When a SKU is selected, the queue displays signed balances only for that exact SKU. Use **Trace reservations** on an order to inspect its stock changes, SKU differences, and retained events.

| Result | Interpretation |
| --- | --- |
| Final order with a nonzero balance | Exact retained movements leave a nonzero signed balance for one SKU on one stock. Complete, closed, and canceled orders have a zero target. |
| Open order with an unexplained positive balance | Exact retained movements add quantity for the displayed SKU and stock. The trace does not corroborate this as a pending hold. |
| Expected open hold was not observed | With complete trace coverage, a supported pending-fulfillment calculation expects a negative balance for a SKU and stock that has zero retained balance or no matching events. Check fulfillment before drawing conclusions. |
| Open order with a negative balance requiring review | The retained negative balance differs from the available expected quantity, or fulfillment and stock evidence cannot establish an expectation for that group. |
| Open hold corroborated by pending fulfillment | The negative balance for each displayed SKU and stock agrees with the trace's supported remaining-fulfillment calculation. |
| Partial or unavailable evidence | Coverage, mapping, the order lifecycle, or the queue's item budget prevented an assessment. Open the order trace for available details. |
| No nonzero retained balance observed | The trace found no attributable nonzero balance in scope. Magento can clean up balanced reservation history, so zero and missing retained data are inconclusive. |

The queue keeps signed quantities separate for each SKU and stock. On each page it puts final nonzero balances, unexplained positives, missing expected holds, and negative balances requiring review first. Age is fixed at the start of the search. **Next older orders** continues from the last examined creation timestamp and order ID. New and updated order state or inventory changes can affect the results as you browse.

The queue examines up to four orders per page. With an exact SKU filter, one bounded lookup checks a window of up to 1,024 older orders, plus one lookahead, against the native index on order item order ID. The page shows the number of orders skipped for SKU mismatches. A page can contain only skips and still offer **Next older orders**. Orders over 20 item rows are marked partial in the queue and can be inspected individually in the order trace. Other evidence limits follow [Order Reservation Trace](orders.md). Website scope is based on current store views and excludes orders whose store views have been deleted.

The Admin role requires both the module's Order Reservation Trace permission and Magento's native order-view permission. Searches, pagination, and opening specific traces use validated POST forms and private, non-cacheable responses. The queue only reads order and reservation data.
