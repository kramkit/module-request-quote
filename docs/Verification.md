# Verification guide

Use a disposable Magento installation with the module enabled in one store view and outbound mail captured locally. Run the commands below from the Magento root after following the [installation steps](../README.md).

## Automated checks

The unit suite requires Magento development dependencies and PHPUnit with attribute support. It covers the transition matrix, expiry boundaries, cart scope and options, amount precision, revisions, SKU parsing, list edits, eligibility, target comparisons, proposal previews, staff drafts, handoffs, report metrics, printable versions, notification policy, product reconstruction, price guards, confirmation lifetime, order totals checkout forms, guest verification, claiming, reminder preferences, margin checks, customer API access, payment status, hosted redirects and order safeguards.

```sh
vendor/bin/phpunit --no-configuration --do-not-cache-result \
  --bootstrap dev/tests/unit/framework/bootstrap.php \
  app/code/KramKit/RequestQuote/Test/Unit
```

The database check uses a synthetic buyer and two fixed cart lines inside a transaction. It stubs the identity and cart boundaries, uses the installed schema and query services, and rolls back its changes. Set the expected database name and enabled store view ID to match your disposable installation. Auto-increment sequences may advance.

```sh
RFQ_TEST_DB=example_test_db php app/code/KramKit/RequestQuote/Test/Integration/negotiation.php "$PWD" 1
```

### Test a saved quote list

Create an eligible customer with an email address ending in `@example.test`, an empty quote list and room under the daily limit. Supply an enabled, visible simple SKU with no options and at least three units available. Use the exact catalog spelling. This check uses the installed frontend services, catalog and database inside a transaction. It tests quantity merging, target prices, Unicode notes, submission, repeat, retry after repeat, stale edits and rollback. It does not place an order.

```sh
RFQ_TEST_DB=example_test_db php app/code/KramKit/RequestQuote/Test/Integration/basket.php \
  "$PWD" 1 buyer@example.test BOLT-10
```

### Test guest access and account claiming

Enable guest requests and use a confirmed test customer who has never claimed guest requests. The test uses an in-memory code transport, the real verification and rate-limit services, a new guest cart and a separate account claim. It rolls back the test records. Keep third-party integrations disconnected.

~~~sh
RFQ_TEST_DB=example_test_db RFQ_GUEST_TEST=1 php app/code/KramKit/RequestQuote/Test/Integration/guest.php "$PWD" 1 guest@example.test BOLT-10
~~~

### Test a 100-line sales offer

Create a plain CSV or TSV with 100 distinct, eligible simple SKUs in the store. Enter SKU, quantity and positive unit price without a header. Use an active test seller with permission to initiate offers. Set both email addresses under example.test and enable sales offers. The fixture rejects a changed preview, verifies replay and rolls back the records. Auto-increment sequences advance. Use an isolated database with InnoDB tables, stop competing writes and capture host load before comparing results.

~~~sh
RFQ_TEST_DB=example_test_db RFQ_VOLUME_TEST=1 RFQ_MAX_PUBLISH_P95_MS=1000 php app/code/KramKit/RequestQuote/Test/Integration/volume.php "$PWD" 1 buyer@example.test seller /path/to/lines.csv
~~~

Set `RFQ_TEST_RESERVATION=1` to reserve the last SKU’s available quantity between review and publication in a rolled-back transaction. This requires an isolated store with managed stock, no backorders, and InnoDB reservations. Publication must reject the changed availability. The test never submits an order.

The optional `RFQ_MAX_PUBLISH_P95_MS` threshold checks the unrounded publication p95. The script exits with a failure after rollback if the result exceeds the limit. Omit the variable for measurement only. Each service has a warm-up and 20 timed samples with SQL profiling. The timing includes a fresh product and inventory check for every publish. It excludes page rendering and network time.

### Test seller publication and reply timing

Use a disposable database with transactional tables. Enable [sales initiation](SalesInitiated.md) and create a test administrator and a confirmed customer using addresses ending in `@example.test`. Supply the administrator username, a visible simple SKU and a unit price that satisfies the store's gross margin floor. Ensure that at least two units are available and the recipient has room under the daily limit. The script exercises the service under the test administrator’s role. It verifies the recipient's version 1 offer, owner assignment and retry safety, then rolls back.

```sh
RFQ_TEST_DB=example_test_db RFQ_SALES_TEST=1 \
  php app/code/KramKit/RequestQuote/Test/Integration/sales-offer.php "$PWD" 1 buyer@example.test BOLT-10 12 seller
RFQ_TEST_DB=example_test_db RFQ_TIMING_TEST=1 \
  php app/code/KramKit/RequestQuote/Test/Integration/report-timing.php "$PWD" 1
```

The second command inserts a temporary reporting cohort. It covers replies at the deadline, overdue work, late declines, buyer cancellation, sales-initiated offers and all three reporting windows. It uses an in-process two-hour reply target and rolls back the fixtures.

### Place an order in a disposable installation

This check **commits a real test order and reserves stock**. Use only an isolated database, synthetic products, local mail capture and no external fulfillment or payment integrations. Enable conversion. Create a buyer with an email ending in `@example.test`, a valid saved address and an active cart. Enable a matching offline payment method and carrier. Submit an RFQ and publish an offer. Supply its numeric request ID as the last argument.

```sh
RFQ_TEST_DB=example_test_db RFQ_PLACE_TEST_ORDER=1 \
  php app/code/KramKit/RequestQuote/Test/Integration/conversion.php "$PWD" 42
```

The script sets the synthetic customer identity in a CLI session, confirms the default choices and test terms, repeats the confirmation and verifies the order, accepted revision, totals and active cart. Create a fresh request for each run. Dispose of the installation after testing.

To run two concurrent confirmations, add RFQ_PARALLEL_CONFIRMATION=1 to the command for a fresh offer. Select an offline payment method and disable outgoing email in Magento. The test uses two independent PHP processes and passes one test confirmation through a local pipe. Both must return the same order. Repeat with a configurable product and verify the child SKU and quantity, parent price, and a single stock reservation per purchased SKU.

### Compete for the last unit

This CLI check creates synthetic customers, addresses, catalog items, carts, offers and committed orders. Use a fresh loopback database named with the `magento_test_` prefix, synchronous checkout, en_US, default stock, realtime stock and price indexing, US addresses and an active Admin user with an email ending in `@example.test`. Disable outbound mail, quote notifications and external order integrations. Enable sales offers, order conversion and Check / Money Order. Dispose of the entire fixture afterwards.

```sh
export RFQ_TEST_DB=magento_test_checkout RFQ_PLACE_TEST_ORDER=1
test_file=app/code/KramKit/RequestQuote/Test/Integration/competition.php
php "$test_file" "$PWD" 1 race seller
RFQ_DELAY=0.16 php "$test_file" "$PWD" 1 race seller
```

The workers start from a common clock. The optional delay gives regular checkout a head start in seconds. Confirm both winning paths in the output. Each run must have overlapping operations, one order, one reservation, zero remaining salable units and an availability rejection for the other buyer. An overlap failure is inconclusive. Adjust the delay and repeat on a fresh product. Use `parallel-fixture` in place of `race` to prepare a separate offer and active cart for the confirmation replay check above.

### Exercise both card outcomes in isolation

These checks also **commit real Magento orders and change inventory**. Use the same disposable environment and synthetic customer requirements as the offline test. Install the optional Stripe SDK and configure [card payments](Stripe.md) in test mode. For this isolated CLI check use dummy values starting with `sk_test_` and `whsec_`. Keep cron, external mail and downstream integrations disconnected. The script replaces the SDK HTTP client for its own process. Do not use dummy keys on a shared installation.

Prepare two fresh unconverted offers with whole physical quantities. Replace 43 and 44 with their IDs.

```sh
RFQ_TEST_DB=example_test_db RFQ_PLACE_TEST_ORDER=1 \
  php app/code/KramKit/RequestQuote/Test/Integration/hosted.php "$PWD" 43 paid
RFQ_TEST_DB=example_test_db RFQ_PLACE_TEST_ORDER=1 \
  php app/code/KramKit/RequestQuote/Test/Integration/hosted.php "$PWD" 44 expired
```

For account deletion coverage, add RFQ_TEST_RETENTION=1. Use a disposable installation with only transactional InnoDB tables and a synthetic buyer. Inside a transaction the test breaks the accepted revision link, verifies rejection, deletes the synthetic account, confirms that the original order remains available for operator inspection and rolls back. It then verifies that buyer access has been restored.

The script checks unavailable-account handling, protected pending orders, session resumption, signature rejection, an amount mismatch, recovery and duplicate notifications. Verify one paid invoice for the first order and a canceled order with no invoice for the second. Confirm stock reservations and the active buyer cart separately.

### Check storefront database access

Use an isolated en_US storefront with the built-in Magento full-page cache in developer mode. Match the host and port to the configured base URL. Use a real category URL and count the simple products without options on its first page. The final argument is the expected number of visible **Add to Quote List** labels. Run each URL in its own PHP process. The test launches Magento locally, requires an HTML response and fails on a query to a request table on the default database connection.

~~~sh
export RFQ_TEST_DB=example_test_db RFQ_STOREFRONT_TEST=1
probe=app/code/KramKit/RequestQuote/Test/Integration/storefront.php
bin/magento cache:clean full_page block_html
RFQ_EXPECT_CACHE=MISS php "$probe" "$PWD" 127.0.0.1:8080 /workshop.html 24
RFQ_EXPECT_CACHE=HIT php "$probe" "$PWD" 127.0.0.1:8080 /workshop.html 24
php "$probe" "$PWD" 127.0.0.1:8080 /bolt-10.html 1
php "$probe" "$PWD" 127.0.0.1:8080 '/catalogsearch/result/?q=workshop' 24
php "$probe" "$PWD" 127.0.0.1:8080 /checkout/cart/ 0
~~~

To detect additional queries to other tables, set RFQ_MAX_SQL to the measured SQL count for the same route, cache state, extensions and theme in a warmed reference installation. Choose a separate limit for cache hits. A full configuration or block cache clean can add metadata queries. Prime those caches and then clean only full_page when comparing warm renders. Repeat with [listing actions](CatalogPerformance.md) off and expect zero on category and search pages. The product page should retain its action. Turn the whole feature off and verify zero on every page. Check actual cart links and configured product options separately. CLI timings include application work with SQL profiling and exclude browser and network time.

### Exercise scheduled maintenance

Use an isolated test database with no guest challenges, throttles or due deliveries. Stop unrelated test writes and cron. The fixture uses a fixed clock, a local mail double and test records. It checks delivery outside a transaction, replay after upgrade, revision and recipient changes, retry timing, cleanup limits, preservation of live data and cleanup of its own fixtures.

~~~sh
RFQ_TEST_DB=example_test_db RFQ_MAINTENANCE_TEST=1 php app/code/KramKit/RequestQuote/Test/Integration/maintenance.php "$PWD" 1
~~~

### Measure the inbox on an isolated host

Run this test separately from checkout, builds, cron and other writes. It inserts 100,000 synthetic requests and 260,000 negotiation events under one transaction. It verifies InnoDB before writing, compares page counts and IDs with independent queries and rolls back the fixtures. Plan for database log and temporary storage. Auto-increment counters advance. Never use a production database.

```sh
RFQ_TEST_DB=example_test_db RFQ_LOAD_TEST=1 \
  php -dmemory_limit=2G app/code/KramKit/RequestQuote/Test/Integration/inbox-load.php "$PWD" 1
```

Record the database version, cache size, store settings and host load when comparing runs. The measured operation is the first 20-row page of the inbox service, including enrichment and the extra row used to detect a following page. Numbered page counts, forward and backward cursor results and timestamp ties are checked separately. Each queue runs once before ten timed reads. The median averages the two middle samples. The reported nearest-rank p95 is the slowest of ten samples. The 90-day report is timed separately on the first calculation and with shared totals and live queues. Both queues are checked against independent SQL. The script excludes HTTP, browser rendering, concurrency and cold application startup.

## Acceptance checklist

| Scenario | Expected result |
| --- | --- |
| Sales offer | Check the off-by-default setting and required permissions. Try a different recipient in the publish POST, change a catalog cost after preview, reuse an old token and retry the same publish. Only the reviewed offer may appear once. |
| Repeat procurement | Save a template with edited quantities, inspect its details, add its items and attempt replacement and removal from stale tabs. Other customers cannot read or change it. |
| Admin navigation | Verify the first, next and previous pages with matching timestamps and active filters. Open an existing numbered link and check the total. |
| Operational checks | Test **Quote Health** with and without the required permissions. Switch store views and inspect recent job results. Open **Quote Performance** twice and refresh the displayed calculation time. |
| Buyer comparison | Select two seller offers in reverse order. Verify signed price changes, the unchanged-item filter and the link back to the current request. Check guest expiry and cross-account access. |
| Signed-out visitor and disabled store | Saved lists require sign-in. Only an enabled guest portal accepts email verification for cart requests. A disabled store has no request actions or direct access. |
| Item counter | Send one price and one note without a general message. Reject a duplicate item, an item from another request, a blank counter and feedback on a decline. Inspect draft recovery, prior seller prices, customer and guest history, and seller preview after another revision. |
| Pricing assistance | Preview minimum margin prices with an empty line, a price below the floor and a higher eligible price. Reject unverifiable costs. Preview a reply template with typed text and verify explicit append. No preview should publish. |
| Inbox and results | Check deadlines with reminder delivery off. Review unresolved card payments first. Compare gross, uncanceled and net paid totals after canceling an unpaid order and after partial and full refunds. |
| ERP polling | Follow the [event feed guide](EventFeed.md). Deny a disabled store, customer and anonymous caller. Page across two events in the same second, replay a window, verify unique IDs, reject a different store or time window for the same cursor, and inspect the order revision. |
| Guest identity | Run the [guest checks](Guest.md). Verify a fresh code before transfer. Decline access from a different mailbox and revoke access to the claimed request from the previous portal. |
| Reminder delivery | Make an expiry and a sales follow-up due. Run cron twice, inspect the two messages, and repeat with an opted-out buyer and a superseded revision. Check an opt-out after account claiming. |
| Independent approval | Submit an exception. Try a direct override, a self-decision and a decision from a role without override permission. Change a draft or product cost after submission. Recheck the private [review queue](Margin.md#independent-review) and the exact published amounts. |
| PDF download | Use the [proposal PDF checklist](ProposalPdf.md). Download current, superseded and ordered revisions. Check owner and guest isolation and the fallback when mPDF is unavailable. |
| External consumer | Run the [reference import](ErpImport.md) for a closed window spanning several pages. Interrupt after one page, resume and then replay it. Reconcile counts and order IDs. |
| Margin | Publish at the exact floor. Lower one line below it while keeping the total above it. Refuse publication without permission and a reason. Verify the private audit and deny exceptions for missing costs. |
| Hosted payment | Test the paid and expired cases above. Check interrupted redirects, a missed webhook and order changes during settlement. Run the separate provider sandbox tests before enabling live payments. |
| Customer API | Submit through REST and GraphQL, retry the same input, respond, then replay a stale response. Reject other buyers, absent bearer headers and direct acceptance. Inspect returned fields for private data. |
| Hyvä | Follow the [theme checks](Hyva.md) in both standard and CSP themes. Compare cart and list quantities after each action. |
| Signed-in buyer | Request three units of one SKU and two of another. Confirm the currency, exact SKU, quantities and private history. Resubmitting the same form must yield one request. |
| Catalog and SKU entry | Add a plain product from a category and search. Select an option on a product page. Paste a mixed batch with a bad SKU, remove the bad row and retry. The first attempt must change nothing. Matching selections merge. Conflicting targets fail. Verify 100 distinct lines and reject a 101st. |
| Saved list | Edit a note, target and message. Refresh, sign out and sign back in. Submit from one tab and try saving the older copy from a second tab. Repeat into the new list, then resend the original form. The repeated items must remain intact. |
| Eligibility | Restrict a category and a customer group independently. Confirm direct assignment and test a child category. Revoke eligibility between submission and review. No order should be possible. |
| Sales handoff | Assign an active manager from a different eligible role. Reject an ineligible assignee and a stale note update. Confirm that a buyer and a read-only account cannot retrieve the private note. Check the assignment filters. |
| Staff draft | Copy targets, preview a 5% reduction and check half-up rounding. Confirm the preview makes no persistent change. Save, sign in again, discard and recreate. Reject publication from a stale draft tab. The buyer must see only published offers. |
| Target comparison | Set targets on a subset of lines. Check that the comparison uses the same quantities and lines on both sides. Confirm a posted target cannot change a seller price. |
| Printable versions | Publish two offers. Open both printable pages. Verify the older version is marked superseded and retains the original prices. Check that unrelated buyers cannot open either version. Verify paper output with the intended browser. |
| Performance report | Create three requests, revise one twice and convert that request once. Check 33.3% conversion for the group, one ordered subtotal and no duplicated requests. Check expiring and unanswered lists independently of the selected reporting window. |
| Changed or forged submission | Reject a changed cart fingerprint or invalid form key. Ignore posted prices, customer identity and currency. An unrelated buyer cannot view or change the record. |
| Sales permissions | A reader sees history without offer controls. A direct review POST from that role must fail. A manager can recover valid fields after a partial price submission. |
| Negotiation | Offer 12 and 75 EUR per unit, then request a revision and offer 10 and 70. Confirm totals 186 and 170, a decrease of 16, and both revisions. Reject the first acceptance form and accept only the new version. |
| Concurrency | Submit the same token twice in parallel. Publish two offers against one revision, then accept and decline in parallel. Require one request, one offer and one final action. |
| Deadline | Let an offer expire without running cron. Confirm the expired filter, rejection of an already-open acceptance form and successful renewal. |
| Store scope | Use a second view on the same website and currency. Check that the cart is shared, each request is private to its own view, and rate and delivery settings are independent. |
| Mail | Capture negotiation notices locally. Verify recipients, no price or message content, suppression of older revisions and bounded retries. Verify the separate Magento order confirmation or async queue flag. |
| Manual mode | Disable conversion. Accept the current offer. The agreement is final for manual follow-up. No order or inventory reservation is created. |
| Order conversion | Enable conversion. Review the price, saved addresses, delivery, tax and payment. Confirm the required terms and place the order. Confirm exactly one Magento order, the accepted revision, the buyer and Admin links, and the Admin order link back to the request. |
| Cart integrity | Compare active cart ID, quantities, SKU, prices, discounts and coupon before and after conversion. Run a separate regular purchase with a shipping discount rule enabled. Only the ordinary checkout should apply that rule. |
| Unsupported precision | Submit 1.235 per unit or a quantity of 0.5 at 1.23. Reject these offers in conversion mode. Accept 0.5 at 1.24 for a decimal-enabled product and verify a line total of 0.62. |
| Review drift | Change a saved address, tax rate, method, shipping rate or agreement text after preview. Reject placement until a new review is confirmed. Reject a different customer’s address and missing manual terms. |
| Product reconstruction | Compare parent and child product IDs, options and quantities. Prevent silent substitution when a variant is no longer available. Virtual-only orders have no delivery selection or charge. |
| Order contention | Run two separate processes with the same confirmation and verify one sale, one reservation per managed SKU and one acceptance event. Then race two separate offers for the last available units with backorders disabled. Only one order should succeed. |
| Recovery | Simulate a database failure writing the final request link in an isolated fixture. Verify rollback of sale, reservation, fulfillment cart and events, and absence of an order receipt. Restore the fixture and retry the original confirmation. |
| Upgrade | Reconcile manually handled orders first. Reopen an unexpired, accepted legacy offer without options. Confirm that placement records one new order event and preserves the original acceptance. |
| Presentation | Inspect the account list, preview, current terms and history at narrow and wide widths. Check translated labels, keyboard access, readable quantities and long option values. |

## Local verification history

Local verification used Magento Open Source 2.4.9, Inventory Sales 1.3.4, PHP 8.4.18, Luma, Hyvä Default and Default CSP 1.5.7 and EUR with synthetic accounts and local mail capture.

**0.8 installed checks.** Magento dependency injection compilation and database status checks passed. The unit suite passed 561 tests with 2,870 assertions. All 45 Magento XML files passed schema validation. Luma, Hyvä Default and Hyvä Default CSP passed the store switch, full-page cache and database checks. After compilation, the original offer plus EUR 7 shipping converted to one EUR 193 order. Confirmation replay preserved the same order and the EUR 212 active cart. The Stripe PHP SDK 24.0.0 ran with a local HTTP double. A paid checkout produced one invoice and an expired checkout canceled its order without an invoice. Both cases exercised operator rechecks, locking and duplicate events.

**1.0.3.** See [load and recovery checks](LoadAndRecovery.md) and the [decline and outage procedure](Stripe.md#verify-a-decline-and-a-delivery-outage).

**1.0.2.** See [guest checkout and load checks](GuestCheckoutChecks.md), [earlier staging evidence](StagingChecks.md) and [release checks](ReleaseChecks.md) for the installed upgrade, supported scope, concurrent checkout, payment, storefront and performance results. Run the [lifecycle checker](Lifecycle.md#read-only-lifecycle-check) before and after upgrading a copy.

**0.8 operations.** An installed 0.7 offer for EUR 186 and its revision history survived upgrade. The [local comparison](PerformanceChecks.md) covers storefront renders and cache hits, inbox navigation, a 90-day report, live queues and measurements under increased host load. A browser check on 24 requests verified the remaining four records on the next page, navigation back to the first page and the selected store and job statuses in **Quote Health**. Refreshing **Quote Performance** advanced its calculation time and retained all 24 requests. The maintenance fixture checked current recipients, opt-outs, deduplication, retries and bounded cleanup.

**0.7 automated checks.** The module unit suite passed 533 tests and 2,426 assertions. Magento validated 44 XML files against their schemas. Dependency injection compilation passed with the Hyvä modules enabled. The database status command reported current schema and data. Magento coding-standard checks reported no errors in production PHP and templates.

**0.7 upgrade and buyer experience.** The 0.6 request and negotiation event rows matched before and after upgrade. A EUR 186 offer at version 2 received a buyer counteroffer and a EUR 170 revision at version 4. The comparison showed a EUR 16 reduction (8.60%) from line changes of EUR 6 and EUR 10. Browser checks covered the comparison at 390 px and the final signed line differences on Hyvä Default CSP. The private template page at 390 px kept the quantities, target, message and navigation visible. The return link preserved the buyer session. The final HTTP checks covered both item deltas, reverse selection, a rejected non-offer revision, cross-account denial and a verified guest filtering out an unchanged item. An unverified guest could not view the comparison.

**0.7 list templates.** Storefront checks saved current form edits without changing the active list, rejected duplicate names and unconfirmed replacement, advanced the template revision, refused stale template and basket updates, combined quantities and required confirmation before deletion. Deleting a template left the active list intact. Luma, Hyvä Default and Default CSP served the private review page with Unicode text and accepted an append from that page. An unrelated customer received a 404. The comparison and guest filter passed on all three themes.

**0.7 seller workflow.** A browser check confirmed recipient, store, amounts and retained inputs after editing. HTTP checks rejected missing accounts, a changed email, a cost increase that broke the gross margin floor, repeated products, incomplete rows, invalid precision, a replaced preview and invalid expiry. A publish POST with unrelated email and prices retained the reviewed recipient and terms. The seller became the owner. Only one seller event appeared at version 1 and a repeated POST created no duplicate. No order existed until buyer confirmation. A separate one-day offer generated one notification and one eligible buyer reminder in the local capture. Repeating cron produced no additional mail. With a one-offer daily cap the second sales offer was refused and the same customer could still submit their own list. After compilation another customer countered the first seller offer and compared versions 1 and 3. The EUR 35 to EUR 32 change displayed as −8.57%.

**0.7 integration and payment.** REST and GraphQL returned the seller-originated offer to the customer. Offline confirmation created one linked order for EUR 186 plus EUR 7 shipping. Replaying the confirmation returned that order and the active EUR 212 cart still contained both lines. Two additional offers exercised paid and expired Stripe Checkout sessions with a simulated SDK transport. The local REST-to-SQLite consumer imported and replayed 17 committed events including three seller-first negotiations and their order references. No live gateway or external ERP participated.

**0.7 report load.** The isolated MySQL 8.4.8 instance used a 128 MiB InnoDB buffer pool. With 100,000 added requests and 260,000 events, the 90-day report took 866.21 ms in a single run. Counts and average reply intervals matched the fixture. The timing checks distinguished an exact deadline, late reply, cancellation and open waiting time. All load fixtures rolled back.

| First page, 10 warm reads | Rows in queue | Median | p95 |
| --- | ---: | ---: | ---: |
| All | 100,003 | 9.79 ms | 12.37 ms |
| Overdue | 39,530 | 12.08 ms | 12.50 ms |
| Expiring | 10,279 | 3.97 ms | 5.56 ms |

**0.6 upgrade and review.** The isolated 0.5 installation had a two-line EUR 186 offer. The upgrade preserved its version, expiry, subtotal and prior event data. With independent approval enabled, a proposed unit price of EUR 9 on a product costing EUR 8 failed the per-line 20% floor despite 23.3532% overall margin. A seller could neither publish by direct override nor decide their own submission. The server required a rejection note, invalidated an old draft and refused publication after a cost change. A reviewer sent the unchanged EUR 167 proposal, and the server ignored substituted price, message and expiry fields. Replay produced no additional event. The buyer confirmed one EUR 174 order with shipping. The EUR 212 cart stayed intact.

Separate Magento roles exercised queue visibility, submission without override permission, a refused direct decision and read-only access without margin details. A browser check submitted one approval for a different staff member's proposal, confirmed the success message and read back the private decision note. In a separate test two administrator processes attempted to approve the same submission concurrently. Only one offer event and one margin audit were committed. After confirmation the order contained EUR 167 merchandise, EUR 9 shipping and EUR 33.40 tax.

**0.6 documents.** Local HTTP checks downloaded a revision from 0.5, its replacement, the ordered revision and a verified guest offer. Different buyers, unverified guests and requests across guest and customer scopes could not access the files. On Hyvä Default and Default CSP 1.5.7, HTTP checks counted the correct seller revisions in each portal and followed their links to private PDF downloads. The private HTML fallback worked for both portals with the mPDF class unavailable. With mPDF 8.3.2, visual checks included an older proposal and a seven-page 100-line sample with repeated column headings and the final subtotal.

**0.6 checkout and recovery.** A synthetic tax rule and shipping fee initially produced EUR 228.34 on EUR 186 of merchandise. Changing the rate and fee caused the old confirmation to return to review without an order. Confirming the revised EUR 232.20 total recorded EUR 37.20 tax and EUR 9 shipping once. The isolated SDK transport exercised operator inspection, a concurrent lock, a mismatched amount, a missing session, signed recovery, a paid invoice, expired cancellation and replay. Both hosted outcomes were repeated after dependency injection compilation. No live payment was attempted.

**0.6 import.** An isolated consumer read 105 committed events over two HTTP pages with an authorized Magento administrator token. A second invocation and explicit replay retained 105 event rows, with all four order links at that point matching Magento. After further checkout tests, the consumer matched all 118 retained events and seven linked orders. Separate offline checks covered interrupted pagination, concurrent replay and isolation by installation and store. The destination was SQLite. A merchant ERP and a public provider endpoint remain untested.

**0.5 evaluation.** On an isolated installation a buyer requested a two-line cart and received a EUR 186 offer with 0.4 installed. After the upgrade, invalid feedback left the seller prices unchanged and restored the buyer's form once. The buyer countered at EUR 9 and EUR 70. With a 20% floor, the minimum price preview raised EUR 9 to EUR 10 and kept EUR 70. The seller appended a store reply template and published EUR 170. Confirmation produced one EUR 177 offline order including EUR 7 shipping, retained the EUR 212 cart and returned the same order on retry. A browser check on Luma submitted one item suggestion with a blank overall message and retained the earlier offer in history. A desktop browser check at about 1470 px confirmed the counter and note in the Admin request, the pricing and reply controls, and the corresponding sales queue. The inbox showed all seven columns with readable dates and grouped filters.

Verified guest line feedback, private history, REST object hydration, GraphQL replies, cross-API visibility, duplicate and stale responses, and isolation from other buyers were tested over local HTTP. Two further revised offers went through the isolated Stripe SDK fixture. One was invoiced and one expired. The report separated three linked orders with EUR 516 in ordered merchandise, two uncanceled orders with EUR 343 in merchandise, and EUR 180 paid including shipping. Transactional fixtures verified partial and full refunds, deadlines, open offer value, pending and review queues. ERP polling returned all 24 committed revisions in pages of three, with stable replay and no messages or cost data. A second store could not reuse a cursor or read the events.

The local MySQL 8.4.8 run with a 128 MiB InnoDB buffer pool, five existing requests and one selected store returned p95 values of 11.25 ms for all requests, 14.52 ms for overdue responses and 20.80 ms for expiring offers. The expanded 90-day report took 521 ms in one sample. The test confirmed removal of all seeded rows. These are local measurements for the dataset above. Test production-like traffic independently.

A separate run after dependency injection compilation repeated the REST and GraphQL counteroffers, seller revisions, simulated paid and expired checkout, offline conversion, report reconciliation and event export. The offline order, paid order and canceled order each had one reference. The customer cart remained EUR 212.

On both Hyvä Default and Default CSP the store rendered item fields for both products. A signed-in customer submitted a unit price and a Unicode note over HTTP without a general message. Replaying the same form did not create a second counteroffer. The seller's EUR 186 version and the active EUR 212 cart remained intact. A browser submission on Default CSP then countered the EUR 173 revision with a unit price of EUR 10.50 and a different item note. Both sets of buyer feedback remained attached to their own versions.

**0.4 upgrade.** An isolated store using the 0.3 package accepted a new cart request and published an offer. Upgrading to 0.4 preserved all prior column values across nine requests, 16 lines, 37 events and two saved lists. Magento compiled without the optional Stripe SDK. The offer from 0.3 converted once through offline checkout, including a confirmation replay, with unchanged prices and ordinary cart.

**0.4 evaluation.** Local HTTP tests verified a wrong email code, repeat guest submission, guest isolation, a counteroffer, transfer to a verified account, preserved history, revoked guest access and opt-out after transfer. Two cron passes delivered one buyer reminder and one sales follow-up to local capture. The opt-out check skipped delivery. An offer at 11.11% margin needed an authorized, recorded exception under a 20% minimum. A restricted seller could publish exactly at the minimum without seeing costs or private justifications. Both buyer APIs passed preview, submission, replay, history, counteroffer, stale version and bearer-token checks.

On Hyvä Default a signed-in buyer added two units from the product page, then added one unit to the ordinary cart. Independent category and search clicks raised the quote list from two to four while the cart stayed at two. A populated OpenSearch index served both listings. On Default CSP a guest used the regular add button, then reached login through the product quote action with the cart unchanged.

The local payment run used stripe/stripe-php 24.0.0 with an isolated HTTP fixture. A redirect alone and a signed event for a still-unpaid session left the order pending. The paid case produced a single capture and invoice after repeated notifications. An expired unpaid session canceled its order. A scheduled refresh recovered a missed notification. A mismatched amount stopped settlement until a matching session was returned. The ordinary EUR 212 cart and offline confirmation remained functional.

**0.3 evaluation.** An installed 0.2 module was upgraded. Compilation, schema status, XML schema validation and the two rollback scripts passed. HTTP checks covered product submission, list editing, buyer isolation, conflicting inputs, stale forms, copy and repeat, group and category restrictions, staff drafts, assignment across roles, read-only access and printable versions. On a live local Luma product page, the quote button enabled after JavaScript loaded. Quantity zero showed a validation error. A valid quantity for a signed-out visitor led to sign-in with a retry notice and left the carts unchanged. A batch of 100 distinct SKUs retained all 5,050 units and targets. A 101st line was refused. A revised EUR 161.50 offer plus EUR 7 delivery produced one EUR 168.50 order. Confirmation replay returned the same order. The regular EUR 212 cart remained intact. The report counted one conversion in three requests. Static storefront and sales previews were inspected at desktop and narrow widths, including a 390 px buyer view.

**Earlier conversion coverage.** The 0.2 evaluation upgraded a 0.1 installation and exercised physical, virtual and configurable purchases, personalized text, saved addresses, tax, offline payment, mandatory terms and order links. Separate PHP processes exercised order contention. A simulated failure linking the order verified database rollback and retry.

**Open checks.** Review the [load and recovery results](LoadAndRecovery.md), [direct webhook and card challenge results](StagingChecks.md#stripe-sandbox) and [earlier Stripe results](ReleaseChecks.md#stripe-sandbox-results). Repeat in the merchant sandbox. Exercise hosted issuer declines, interrupted payment and automatic retries after downtime. Verify custom themes, interactive variant selection on Hyvä, PDF font coverage for merchant catalogs, physical print output, other Magento versions, tax configurations, external mail, fulfillment extensions and performance under load. Production acceptance is pending.
