# Sales inbox

Open **Sales → Operations → Quote Requests**. The queue links keep the current store view, status, assignment, exact request ID and sort filters. The request number opens its details with the actions your Magento role allows.

| Queue | Includes | Default order |
| --- | --- | --- |
| All Requests | All matching quote requests | Most recently updated requests first |
| Overdue Sales Replies | Submitted requests and buyer counters whose sales reply deadline has arrived | Earliest reply deadline first |
| Offers Expiring in 48 Hours | Active offers with an expiry later than now and no more than 48 hours away | Earliest expiry first |
| Pending Margin Reviews | Current staff submissions in enabled stores with independent review | Oldest submission first |
| Unresolved Stripe Payments | Stripe payments that are pending, awaiting payment, being checked or marked for review | Review first, then oldest payment update first |

The review queue is visible only to staff with offer management and margin access when at least one store uses [independent review](Margin.md#independent-review). It includes their own submissions for tracking. A different administrator with exception publishing permission must decide them.

The sales reply deadline is the most recent submission or buyer counter time plus **Hours Waiting for Sales** in the request's store view. The default is 24 hours. Automatic Reminders and Email Updates can both be off. Changes to the store setting apply to requests already waiting for a reply.

The list shows the store view, request status, owner, sales response and offer deadlines, Stripe status and the next scheduled reconciliation when available. Dates are in UTC. **Deadline** shows the next reply, payment check or offer expiry. Overdue replies have a text label. On narrow screens, focus the results region and scroll horizontally to see all seven columns. Use the request details to follow up, and investigate payments marked **Needs Review** before fulfillment.

Choose **Sort By** to override a queue's default order with the last request update, newest or oldest first. Filters are combined, so a status that never occurs in the current queue produces an empty list. **Clear Filters** resets the fields for the current queue.

Use **Next Page**, **Previous Page** and **First Page** to browse results. These links keep your filters and sort selection. Each page shows up to 20 requests. The inbox uses the visible page boundaries to continue and avoids an exact total for ordinary browsing. Requests with the same sort time and queue priority are ordered by request ID.

The queue reflects current activity as you browse. If a saved page position no longer has results, the inbox opens the first page with the same filters. Existing inbox links with `p=<page number>` still open the numbered page and show its total.
