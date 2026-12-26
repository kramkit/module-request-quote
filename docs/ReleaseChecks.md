# Request a Quote 1.0.3

## Deployment scope

This local distribution targets Magento Open Source 2.4.9 with Inventory Sales 1.3.4 and synchronous order placement. Installed tests used PHP 8.4.18, MySQL 8.4, OpenSearch, EUR, a single website, saved customer addresses and synthetic accounts. Luma and Hyvä Default and Default CSP 1.5.7 were exercised. PHP 8.5.3 coverage is limited to unit tests. Check the required extensions and packages in [composer.json](../composer.json).

See [1.0.3 load and recovery checks](LoadAndRecovery.md) for concurrent clients, card refusal and payment recovery. See [1.0.2 guest checkout and load checks](GuestCheckoutChecks.md) for the complete shopper journey and stress test. See the [1.0.1 staging checks](StagingChecks.md) for the combined installation, checkout fixes, direct public Stripe delivery, 3D Secure and comparative HTTP measurements. Results below describe the earlier 1.0.0 checks unless otherwise specified.

The initial combined setup reported a missing default website. The successful staged installation created the Magento website first, then enabled the other KramKit modules before installing Request Quote. A separate first-order failure in 1.0.0 was reproduced on a fresh database. A saved billing ID collided with the shipping address collection offset. Version 1.0.1 reindexes persisted addresses and passed the fresh-order case.

The quote feature, guest access, sales initiation, event export, email updates, reminders, margin controls and card payments start disabled. Enable only the features required in each store view. Offer conversion defaults to on when requests are enabled. It requires the buyer's final confirmation. Staff approval and email delivery do not place an order.

With the optional Stripe SDK installed the 1.0.0 unit suite passed 614 tests with 3,182 assertions on each PHP version. All 46 Magento XML files passed schema validation. The installed dependency versions met all 32 direct requirements. The read-only lifecycle checker returned success on matching records, detected a missing current revision, skipped it outside the selected range and returned success after fixture cleanup.

## Upgrade and support

1. Review the [installation instructions](../README.md#install-in-an-isolated-store) and [data lifecycle](Lifecycle.md). Rehearse the update on a restricted copy and preserve the matching code and database backup.
2. Check the selected store in **Sales → Operations → Quote Health**. Confirm appropriate permissions and available payment methods, and verify cron and actual delivery using a test inbox.
3. Review an existing proposal, check a changed selection and retry confirmation. Reconcile the order total, reservations, receipt flag, invoice and shopping cart.
4. Use the [read-only checker](Lifecycle.md#read-only-lifecycle-check) before and after the change. Investigate missing revisions, inconsistent order links or unsettled payments before retirement. Use the feature switch for a temporary suspension.

## Using the Admin tables

In Quote Performance, Quote Health and quote details, focus a wide table's labeled region to scroll it with the keyboard. A visible focus ring marks the selected region. Margin reviewers must use the explicit approval or rejection action. Approval publishes the reviewed terms immediately.

## Local acceptance evidence

| Workflow | Observed result |
| --- | --- |
| Upgrade from 0.8.0-alpha.1 | Existing request, line and event rows matched byte for byte after the upgrade. |
| Concurrent confirmation | Two Magento CLI processes used the same review. Both received one order ID. A EUR 186 offer plus EUR 7 shipping produced a EUR 193 order. The buyer's existing five-unit cart remained at EUR 212. |
| Configurable product | Two units of the selected variant were ordered at EUR 12 each. The child row matched the selected SKU and carried no second charge. Inventory recorded one reservation for two units. The asynchronous receipt flag was set. |
| Payment fault tests | Stripe PHP SDK 24.0.0 used a local HTTP double. The paid case produced one invoice. Expiry canceled the order and released stock. Retries, incorrect totals, a missing session and concurrent reconciliation were exercised. |
| Customer removal | A transaction temporarily deleted a synthetic buyer. The original order still identified its payment after cascading removal of the negotiation. A mismatched revision was rejected. Rolling back restored buyer access. |
| Guest access | In-memory mail delivery, single-use verification, a cart submission and its replay, sign-out, fresh account verification and reminder opt-out transfer passed with rollback. |
| Buyer APIs | The owning customer read the ordered request through REST and GraphQL. Anonymous and unrelated-customer access failed. The REST preview reflected the active cart. |
| Admin | An authenticated HTTP check confirmed the selected SKU, two named keyboard-focusable table regions on the quote detail page and the page-specific styles. Keyboard focus was also checked in the browser for Quote Health and Quote Performance. In the browser, Requested Items showed a visible focus ring and two units at EUR 12 each for a EUR 24 line total. A second detail displayed all 100 items, EUR 1,263 subtotal, ownership, activity and history. The inbox, performance and health views rendered successfully. |
| Storefront | The category, product, search and empty cart probes queried no request tables. The 24-product category produced a cache hit on the second visit on all three themes. Each hit had three SQL statements in the CLI profiling interval. After the Admin inventory change, a compiled product-page check still showed three queries on a cache hit and no request-table queries on a miss, a hit or an empty cart. |

At a 700 px viewport, the tested Magento Admin layout kept its 1,024 px minimum page width. The table itself fit its region. With only the table region constrained to 300 px for a keyboard test, the 457 px table scrolled 40 px to the right on ArrowRight and retained a visible outline. The temporary width constraint is absent from the distributed CSS.

## Stripe sandbox results

A temporary Stripe sandbox, Stripe PHP 24.0.0 and the Stripe CLI exercised [hosted checkout](Stripe.md#verify-a-real-stripe-sandbox) using synthetic data. Only test credentials were used. An initial request with the old payment method parameter failed. The revised request uses the card allowlist. The hosted URL used the standard Stripe domain and the `/g/pay/` route. Both supported paths must refer to the validated session. An earlier attempt showed local currency conversion and did not complete. New sessions disable adaptive pricing to keep the agreed currency.

- Checkout displayed EUR 31.00 for a EUR 24.00 offer with EUR 7.00 delivery. The sandbox card payment succeeded. Its recorded billing country was AE. The Stripe CLI forwarded a signed `checkout.session.completed` event and Magento responded with HTTP 200. Provider lookup matched the order, one capture and one paid invoice. A later command-line recheck left the counts unchanged.
- A signed expiration event recovered a session whose redirect had been refused. Separate expiration checks confirmed HTTP 200, cancellation without an invoice and release of two units. When an operator recheck ran simultaneously, the busy webhook returned HTTP 503 for retry and the operator completed cancellation. The dedicated event check avoids this race by waiting for delivery. No test sessions remained open.
- Separate Stripe API checks with test PaymentMethods verified a decline with zero captured, a EUR 31.00 payment and its full test refund. These earlier API checks did not exercise a hosted decline or a Magento refund. See the [1.0.3 hosted decline](LoadAndRecovery.md#retry-after-a-declined-card) for the browser test.

## Inbox and reporting

The installed 1.0.0 test added 100,000 synthetic requests and 260,000 history events alongside four existing requests. First-page warm service p95 was 2.01 ms for all requests, 3.79 ms for overdue replies and 2.98 ms for expiring offers. Each series had ten timed samples. The initial 90-day calculation took 1.54 seconds. Subsequent reads with cached totals and two live queues measured 3.58 ms at p95. The fixture verified revision timing, ordering across tied timestamps, forward and backward navigation, the live queues and rollback. These service timings exclude browser rendering.

## Large sales offers

For a sheet of standalone SKUs, the module reads website assignments, categories and options in batches. It reconstructs one temporary Magento cart for stock, salability and quantity validation. Publishing reloads the products and customer and compares the new result to the reviewed terms. Existing quotes and checkout always revalidate against the current catalog. Products with options retain the selection workflow.

The [100-line check](Verification.md#test-a-100-line-sales-offer) used 100 distinct simple products. The local test prices were EUR 12 on 99 products and EUR 75 on one product. Each row requested one unit. A stale preview was refused. Tests also rejected changes to product status, website assignment, name, required options, customer details or terms, as well as missing or duplicate SKUs.

Magento asks for source quantity, reservation totals and indexed stock more than once when checking each line. The Admin implementation reuses each result for the same SKU, stock and inventory service only while building one temporary standalone cart. It discards the values even if validation throws. An intervening reservation for the last SKU blocked publication. After rollback the original offer could be published.

| Service | Before, SQL | After, SQL | Before, warm p95 | After, warm p95 |
| --- | ---: | ---: | ---: | ---: |
| Preview | 1,408 | 308 | 407 ms | 196 ms |
| Publish | 1,418 | 318 | 421 ms | 196 ms |

Each series used 20 warm samples with SQL profiling, one discarded warm-up and rollback after each offer. The one-second p95 threshold passed. A repeat after dependency compilation measured 150 ms for publication at p95 and the same 318 SQL statements. A deliberately low one-millisecond limit returned a failure. A separate test submitted 20 offers from separate PHP processes using a previously reviewed list and committed each transaction. All 20 stored 100 lines each. Publication took 479 ms at the median, 517 ms at p95 and 521 ms at the maximum. Timings cover the publication service including validation and writes. They exclude PHP bootstrap, page rendering, network latency and external integrations.

Earlier builds on a heavily loaded host had publication p95 of 1.66 and 2.12 seconds. Those timings are unsuitable as a direct speed comparison with the quieter test above. The initial 0.8 baseline used 6,512 SQL statements for publication. Repeat the [threshold check](Verification.md#test-a-100-line-sales-offer) with actual catalog rules and representative concurrent load before rollout. See also the [storefront and reporting measurements](PerformanceChecks.md).

## Remaining rollout checks

Repeat [the acceptance checklist](Verification.md#acceptance-checklist) with representative data, store scopes, roles, extensions, tax, promotions, themes and concurrent traffic. Test the merchant's own public HTTPS endpoint, hosted issuer declines and automatic redelivery after an outage. Verify mail delivery, PDF fonts, fulfillment and ERP mapping. No live payment or outbound email was used. Public release and production acceptance remain pending.
