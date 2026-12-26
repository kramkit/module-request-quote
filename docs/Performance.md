# Quote performance

Open **Sales → Operations → Quote Performance** and select 7, 30 or 90 days. The period starts at the displayed UTC timestamp and selects requests by creation date. The report groups them by store view, source and quote currency. Payments, refunds, order states and offer expiry reflect records at the displayed calculation time.

## Summary freshness

The default Magento cache holds aggregate figures for 120 seconds per period and reply deadline configuration. It contains no request-level records, customer details or assignment notes. To recalculate after a change, choose **Refresh Summary**. Another administrator can keep working in the live queues during the calculation. A busy notice appears if the same period is already being calculated.

In **Stores → Configuration → Sales → Request a Quote → Quote Negotiation**, select **Default Config** and set **Performance Report Cache Lifetime (seconds)** to a value from 0 to 900. At 0, every report visit recalculates the selected period. This can be expensive for long histories. The [local measurements](PerformanceChecks.md) separate the cost of a first calculation from repeated views. The two work queues always load current records. Order placement, payment checks and pricing decisions never read this summary.

## Sales reply performance

Each buyer-initiated request opens one first-reply turn at submission. Each buyer counteroffer opens one follow-up turn, including counteroffers on sales-initiated quotes. A seller's offer or decline completes the turn. Drafts and approval activity leave the turn open until the seller publishes an offer or declines. Buyer cancellation before a reply closes the turn and counts separately.

| Metric | Definition |
| --- | --- |
| Turns | Buyer submissions for the first-reply stage and buyer counteroffers for the follow-up stage. A request can contribute multiple follow-up turns. |
| Replied and average reply time | Completed turns and their average elapsed time from buyer submission or counteroffer to seller reply. The average uses completed turns only. |
| On-time replies | Replies sent at or before the deadline, shown as a count and percentage of completed replies. When no turns have been answered, the cell shows a dash. |
| Waiting and overdue | Open turns still awaiting a seller reply, with the overdue subset counted separately. A turn becomes overdue when it reaches its deadline. |
| Cancelled without reply | Turns the buyer cancelled before the seller answered. |

The deadline uses the current store view's **Hours Waiting for Sales** setting in **Stores → Configuration → Sales → Request a Quote → Automatic Reminders**. It uses elapsed hours and applies even if reminders are disabled. Changes to the setting apply to all turns in the report, including past replies.

## Requests, orders and payments

| Metric | Definition |
| --- | --- |
| Orders and conversion | All requests with a linked order ID and their share of created requests. Includes orders that were later canceled or refunded. |
| Ordered subtotal | The negotiated subtotal before shipping and tax for those linked orders. |
| Canceled orders | Linked Magento orders in the Canceled state. |
| Kept orders and kept order subtotal | Linked Magento orders in any state other than Canceled and their negotiated subtotal before shipping and tax. A fully refunded order still counts when it remains uncanceled. |
| Net paid | Magento's order-currency total paid minus total refunded, including shipping and tax, for kept orders whose order currency matches the quote currency. The report uses Magento records for both online and offline payment methods. A pending payment with no recorded payment or refund contributes zero. |
| Open offer subtotal | The combined negotiated subtotal before shipping and tax of offers awaiting the customer's decision with a future expiration. Accepted and expired offers are excluded. |
| Pending payments | Kept orders with a pending, open or checking Stripe session, plus kept orders without a Stripe record whose Magento order state is Pending Payment. |
| Payments requiring review | Kept orders whose Stripe session needs reconciliation review. These count separately from pending payments. |

Currency mismatches exclude the payment amount from net paid and preserve the negotiated subtotal in the quote currency. A missing Magento order remains in the gross linked order count while the current order outcomes require a matching order record. **Waiting for Sales** and **Offers Expiring Within 48 Hours** each show up to 20 matching requests across all periods.
