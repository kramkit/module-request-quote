# Change log

## 1.0.4 · 2027-01-02

Install alongside Inventory Sales 1.3.3-p3 on Magento Open Source 2.4.8-p5. Shared inventory locks now coordinate standard checkout and quoted orders. Both paths refresh reservation quantities after waiting for a lock. Installations with native inventory locks keep the platform checkout plugin.

Review quote action visibility on category and search results with AI Assistant 0.1.2. See [release verification](README.md#release-verification) and the [concurrent checkout test](docs/Verification.md#compete-for-the-last-unit).

## 1.0.4-rc.1 · 2027-01-02

Review quote action visibility on category and search results from KramKit AI Assistant 0.1.2-rc.2. The listing setting supports default, website and store-view scope and applies where quoting is enabled.

Install this prerelease on staging and follow the [Assistant verification steps](README.md#review-settings-with-ai-assistant).

## 1.0.3-rc.1 — 2026-12-26

Public release candidate for staging and merchant acceptance. The runtime files match the locally tested 1.0.3 build.

Local performance and verification update for Magento Open Source 2.4.9. See [load and recovery results](docs/LoadAndRecovery.md).

- Reduce product card HTML on Luma. Encode the Magento POST payload for a single-quoted attribute in one pass. Resolve the active listing template and button label once per list. Skip the listing template for unsupported product types and avoid unnecessary Hyvä salability checks.
- Support up to 100 simultaneous clients in the loopback probe. Start the first batch together and fail the run if measured concurrency falls short.
- Check an open unpaid Stripe session and a paid session awaiting delivery without reconciling either payment. Verify order state, reservation, invoice and capture counts.

## 1.0.2 — 2026-12-26

Local patch for Magento Open Source 2.4.9. See [guest checkout and load checks](docs/GuestCheckoutChecks.md).

- Start guest claim sign-in with the current store's verification page as the destination. Prevent a stale login destination from opening an unrelated quote after authentication.
- Distinguish a hosted checkout return from a cancellation. If a signed webhook is still pending, refresh the local payment status at most twice and provide an explicit status check. Only provider verification can settle an order.
- Send repeated confirmations of a hosted order to its payment details when there is no redirect to Stripe. Preserve the normal offline order result.
- Add a loopback-only load probe with response validation, cache outcomes, timing percentiles and per-request JSON records.

## 1.0.1 — 2026-12-26

Local compatibility update for Magento Open Source 2.4.9. The schema and Stripe configuration are unchanged.

- Reindex newly saved quote addresses by their database IDs so the first billing address cannot replace the shipping address during submission.
- Exclude KramKit Free Gift campaign lines from customer and guest snapshots. Prevent new campaigns from changing a negotiated order while preserving the original cart.
- Filter KramKit Delivery Date rates that require a booking at preview and confirmation. Show a notice before confirmation when no unscheduled option remains.
- Document [staging checks](docs/StagingChecks.md) for public Stripe event delivery, card authentication, checkout interoperability and storefront timings.

## 1.0.0 — 2026-12-26

Local package for Magento Open Source. See the [upgrade procedure](README.md#install-in-an-isolated-store), [supported scope and measurements](docs/ReleaseChecks.md) and [deployment checks](docs/Verification.md).

- Reuse inventory reads only while validating a standalone sales list in Admin. Add a publication p95 threshold and verify that new reservations between preview and publication stop a sale.
- Use the Stripe 24 Checkout card allowlist and preserve the agreed currency. Accept both hosted URL formats with a matching session ID. Support claimable sandbox keys in test mode and add provider-backed payment and expiration checks.
- Build multi-line sales offers for plain SKUs from a fresh store-scoped product collection and one temporary Magento cart. Revalidate availability, requested quantities, catalog selection and negotiated terms on publish.
- Resolve exact confirmation retries against the linked order before taking stock locks. Verify configurable child items and base-currency amounts, and avoid sending a second receipt after a successful handoff.
- Preserve operator payment inspection by the original order and request identifiers after account deletion. Keep the customer access checks and provider verification in place.
- Improve keyboard access to wide Admin tables and associate private decision notes with their corresponding review. Prevent implicit approval submission.
- Add a read-only schema and record checker and installed tests for concurrent confirmation, guest claims, retained payment references and 100-SKU offers.

## 0.8.0-alpha.1 — 2026-12-26

Local evaluation build for Magento Open Source 2.4.9. See the [upgrade notes](README.md#install-in-an-isolated-store) and [performance checks](docs/PerformanceChecks.md).

- Allow merchants to hide product-list actions per store view. Reuse the current catalog item and quote URL, and defer loading services used only by specific actions.
- Browse the inbox with page boundaries. Keep filters and previous links without running a total count on each visit.
- Show the calculation time, share short-lived report totals and support manual refresh. Keep both work queues live.
- Inspect store settings and cron results in **Quote Health**. Limit reminder discovery and delivery, batch guest cleanup and cap new payment checks per run.
- Add isolated storefront, maintenance, pagination and report regression checks.

## 0.7.0-alpha.1 — 2026-12-26

Local evaluation build for Magento Open Source 2.4.9. See the [upgrade notes](README.md#install-in-an-isolated-store).

- Let authorized staff initiate a reviewed offer for an existing customer in a selected store view. Recheck account details, catalog eligibility and gross margin at publication. Assign the offer to its creator and preserve the buyer’s order confirmation.
- Save, inspect, replace, append and delete private quote list templates with revision checks.
- Compare two seller revisions as a signed-in customer or verified guest. Show the merchandise delta and optionally limit results to changed item prices.
- Report first replies and counteroffer follow-ups separately, including on-time, waiting, overdue and canceled work. Add rollback-based sales and timing tests and extend the inbox load test.

## 0.6.0-alpha.1 — 2026-12-26

Local approval and operations pilot for Magento Open Source 2.4.9. See the [upgrade notes](README.md#install-in-an-isolated-store).

- Add optional independent review for below-minimum proposals, a permission-aware review queue and private submission and decision history. Recheck the terms and costs before publishing.
- Download private PDFs of specific revisions as a signed-in buyer or verified guest with optional mPDF. Retain printable HTML as a fallback.
- Add read-only hosted payment inspection and explicit session rechecks to the Magento CLI. Coordinate cron, webhook, buyer and operator recovery with an order lock. Require a verified session reference to recover a payment under review.
- Include a standalone REST-to-SQLite importer with transactional checkpoints, replay and isolated tests. The importer never initiates fulfillment.

## 0.5.0-alpha.1 — 2026-12-26

Local sales workflow and integration pilot for Magento Open Source 2.4.9. See the [upgrade notes](README.md#install-in-an-isolated-store).

- Offer item-specific prices and notes through the customer account, verified guest portal, REST and GraphQL. Preserve the original seller amounts and return rejected form data once to the same session and revision.
- Preview the buyer's current counter prices. Calculate the minimum eligible unit prices for the configured gross margin while preserving higher eligible prices. Add up to three reusable store-scoped sales replies.
- Add filterable queues for overdue sales replies, offers expiring in 48 hours and unresolved Stripe payments. Limit enrichment to the visible page. Add an isolated 100,000-request performance check.
- Report canceled and uncanceled orders, open offer value, payments after refunds, pending payments and reconciliation reviews by store view, source and currency.
- Use Hyvä button styles for guest and customer actions, including the offer review and checkout controls.
- Provide an opt-in REST event feed with its own permission, bounded time windows, pagination and stable event identifiers for ERP synchronization.

## 0.4.0-alpha.1 — 2026-12-26

Local evaluation build for Magento Open Source 2.4.9. See the [upgrade notes](README.md#install-in-an-isolated-store).

- Receive cart requests from verified guests. Support email codes, rate limits, private replies and a fresh proof of account ownership before transfer.
- Schedule buyer expiry reminders and sales follow-ups per store. Recheck eligibility before sending and respect the buyer's preference.
- Preview gross margin and check every line and the full offer at publication. Require separate permissions and record the reason for an exception.
- Add optional Stripe Checkout after order confirmation, verified payment updates, invoice creation, unpaid expiry cancellation and recovery by cron. Block conflicting order changes during settlement.
- Add Hyvä Default and CSP product and catalog layouts with native form controls.
- Expose customer-token REST and GraphQL operations for cart preview, retry-safe submission, history and responses. Keep checkout and acceptance on the storefront.
- Require Magento GraphQl and Webapi. The optional card integration uses stripe/stripe-php 24.x. Provider traffic was simulated locally.

## 0.3.0-alpha.1 — 2026-12-26

Local wholesale and sales operations pilot for Magento Open Source 2.4.9.

- Build a separate saved quote list from the catalog, shopping cart, pasted SKUs or earlier requests. Merge matching selections, verify catalog details and preserve the ordinary cart.
- Add optional target unit prices and buyer line notes. Compare the proposed amount with the targeted lines and print individual offer versions from the buyer account.
- Restrict products and customer groups by store view. Recheck eligibility at submission and checkout.
- Assign requests to sales staff, keep a private handoff note and resume a shared draft. Preview target prices and percentage changes before sending.
- Report first response, offer revisions, orders and conversion by store view, currency and source. Surface the oldest open requests and offers expiring within 48 hours.
- Add list and draft version checks, transaction tests and upgrade instructions. Require Intl, Magento Authorization and Magento User.

## 0.2.0-alpha.1 — 2026-12-26

Local order conversion pilot for Magento Open Source 2.4.9 with Inventory Sales 1.3.4.

- Place a single Magento order from an expiring offer after the buyer reviews saved addresses, delivery, offline payment, tax and terms.
- Record acceptance and order placement together. Link the seller and buyer views to the order and show the accepted revision in Admin.
- Rebuild selected products and options in an inactive quote. Keep the active shopping cart intact and exclude cart promotions from the offer.
- Check saleable quantities under native inventory locks, compare order lines and totals, and reject duplicate or stale confirmations.
- Preserve optional manual acceptance. Review already fulfilled agreements before upgrading. See the [upgrade notes](README.md#install-in-an-isolated-store).
- Add checkout unit coverage and a guarded order conversion check for disposable stores.

## 0.1.0-alpha.1 — 2026-12-26

First local evaluation build for the negotiation stage.

- Capture authenticated cart requests independently of Magento checkout and limit new requests per store view.
- Review and filter requests under Sales. Send expiring line offers and recover input after validation errors.
- Compare offer revisions in the buyer account, request changes, decline, cancel or record an acceptance.
- Guard state changes with scope checks, form keys, permissions, row locks, revisions and UTC deadlines.
- Send optional asynchronous notices through Magento mail and cron.
- Include unit and transactional integration checks. Automatic order conversion remains outside this build.
