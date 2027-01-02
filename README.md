# KramKit Request a Quote

**1.0.4 · Stable release · Magento Open Source · MIT**

A signed-in customer can request prices from the shopping cart or build a separate quote list from catalog products, pasted SKUs and past requests. Sales staff can share a draft, compare buyer targets and send an expiring offer. The buyer reviews the total including shipping and tax, then chooses **Accept and Place Order**. Magento creates one order at the agreed merchandise prices and keeps the customer's normal cart intact.

Order conversion requires a final confirmation from the customer. Publishing an offer, opening the review or upgrading the module never creates an order. A verified guest can request a price and negotiate from the cart, then claim the offer with a matching customer account. Choose an offline method or complete card payment on Stripe Checkout. Payment and order status are separate.

See the [100-client and Stripe recovery results](docs/LoadAndRecovery.md), [guest checkout and load results](docs/GuestCheckoutChecks.md) and [1.0 release checks](docs/ReleaseChecks.md) for the tested versions, observed performance and remaining deployment checks. Test the payment provider on staging before taking live payments.

## Release verification

A clean Magento Open Source 2.4.8-p5 installation used the applicable Adobe patches, `magento/magento-jwt-framework:2.0.3`, PHP 8.4, MySQL 8.4, OpenSearch 3.10.1 and Composer 2.11.4. Tests covered Magento Admin and Luma with seven KramKit modules installed. Overlapping checkouts for one unit produced one order and one reservation with either buyer winning. Parallel confirmations of one offer returned the same order and preserved the active cart.

Composer blocked fresh resolution of the Magento 2.4.9 platform under its policy for `predis/predis`. Keep the policy enabled. Verify any custom checkout, asynchronous reservation flow and live payment provider separately before rollout.

## Review settings with AI Assistant

The Assistant is optional. To test this integration on staging, install the matching packages together from the Magento root. Follow the upgrade and cache steps below. Grant only the required Assistant and native configuration permissions. You can review settings locally without an AI account.

```sh
composer require kramkit/module-request-quote:1.0.4 kramkit/module-ai-assistant:^0.1.3 kramkit/module-core:0.1.2 --with-dependencies
```

KramKit AI Assistant 0.1.3 can help you review where shoppers see the quote action. **Show Quote Actions on Product Listings** covers eligible products on category and search results where quoting is enabled. The setting supports default, website and store-view scope.

On staging, select a store view with the quote workflow enabled. In **Assistant → Settings**, select **Request a Quote**, then preview and apply a listing visibility change. Check category and search results and confirm the configured product-page action still works. Undo the plan and verify the previous listing display.

## Workflows

| Goal | How to start |
| --- | --- |
| Plan an [upgrade or retirement](docs/Lifecycle.md) | Check schema, order links, revisions and outstanding work without changing business data. Preserve payment processing during a suspension. |
| Check [store configuration and cron](docs/Health.md) | Select a store view in **Quote Health** to inspect effective settings and recent job results. |
| Keep [catalog actions lightweight](docs/CatalogPerformance.md) | Hide product-listing buttons per store view and keep product-page and cart actions. See [local measurements](docs/PerformanceChecks.md). |
| Initiate a [customer offer](docs/SalesInitiated.md) | Choose an existing account and store view in Admin. Review the SKU list and prices, then publish the offer for customer confirmation. |
| Reuse a [purchase list](docs/ListTemplates.md) | Save named templates with requested terms, review saved items and add them to a new or active quote list. |
| Compare [offer revisions](docs/Comparison.md) | Choose two seller versions and see what changed in the merchandise total and individual item prices. |
| Measure [sales reply time](docs/Performance.md#sales-reply-performance) | Separate first replies from follow-ups to buyer counteroffers. Review overdue work and cancellations by store, currency and request source. |
| Review a [margin exception](docs/Margin.md#independent-review) | Require a different administrator to approve the exact prices, expiry and buyer message. Keep private reasons and decisions out of customer history. |
| Download a [proposal PDF](docs/ProposalPdf.md) | Open any seller revision as its owner or a verified guest. Install optional mPDF for direct downloads. |
| Recover a [hosted payment](docs/Stripe.md#operator-recheck) | Inspect a single payment from the command line and explicitly recheck its recorded Stripe session. |
| Import [events into SQLite](docs/ErpImport.md) | Run the reference consumer outside Magento. Resume interrupted windows and verify the latest revision and order references. |
| Negotiate [individual lines](docs/Counteroffers.md) | Propose unit prices and notes on selected items. Compare prior versions without replacing the seller’s prices. |
| Prioritize [sales work](docs/Inbox.md) | Open overdue replies, expiring offers and unresolved Stripe payments by store, owner and status. |
| Prepare a [revised proposal](docs/Pricing.md) | Copy the current buyer prices, preview minimum prices that meet margin and append a store-specific reply template. |
| Track [commercial outcomes](docs/Performance.md) | Compare gross and uncanceled orders, open offer value, payments under review and recorded payments after refunds. |
| Synchronize [ERP events](docs/EventFeed.md) | Grant a separate permission and enable REST export by store. Poll fixed time windows and deduplicate by event ID. |
| Receive a [guest request](docs/Guest.md) | Enable email verification. Open **Guest Quote Requests** from the cart. A fresh code authorizes account claiming before acceptance. |
| Follow up with [reminders](docs/Reminders.md) | Choose when to remind buyers of expiring offers and sales staff of unanswered requests. Buyers can opt out by store view. |
| Protect [gross margin](docs/Margin.md) | Set a minimum for every line and the whole offer. Grant separate permissions for cost visibility and documented exceptions. |
| Take [card payments](docs/Stripe.md) | Install the optional Stripe SDK. Configure test mode, a signed webhook and cron. Review the [order safeguards](docs/HostedOrderSafety.md) before use. |
| Run [Hyvä](docs/Hyva.md) | Use the included product and listing layouts with Hyvä Default or Default CSP. No additional compatibility package is needed for the standard templates. |
| Integrate a buyer app | Use [REST](docs/Api.md) or [GraphQL](docs/GraphQl.md) with a customer token for cart preview, submission, history and negotiation. Acceptance and checkout use the storefront. |

## Install in an isolated store

Install the release from the Magento project root on staging. Configure Adobe Commerce Marketplace repository access if the project still needs to resolve Magento dependencies.

```sh
composer require kramkit/module-request-quote:1.0.4
```

Then follow the setup and validation steps below. Keep one module installation per store.

The package is `kramkit/module-request-quote` and the Magento module is `KramKit_RequestQuote`. The 1.0.3 staging checks used Magento Open Source 2.4.9, PHP 8.4 and Luma. The 1.0.0 checks also covered Hyvä 1.5.7. Use synchronous checkout with Inventory Sales 1.3.3-p3 or later and Inventory Reservations 1.2.4 or later within the supported 1.x versions. Earlier platforms use shared database locks across store views when quote checkout is enabled. Inventory Sales 1.3.4 supplies its own checkout locks. Enable Inventory Reservations API alongside Inventory Sales. Enable the core Checkout Agreements, Offline Payments, Sales Rule, GraphQl and Webapi modules. The request, checkout and sales tables must use the same transactional database connection. Verify the installed packages against [composer.json](composer.json). Enable BCMath, Intl, JSON and mbstring. Keep the Magento Authorization and User modules enabled for sales assignments. No KramKit service or additional KramKit module is required.

For manual installation only, extract the archive contents under `app/code/KramKit/RequestQuote/`. Confirm that `registration.php`, `composer.json` and `etc/module.xml` are directly inside this directory. From the Magento root run the following.

```sh
php bin/magento module:enable KramKit_RequestQuote
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
php bin/magento cache:clean config layout block_html full_page
php bin/magento setup:db:status
```

For an upgrade, back up both code and database and replace the module directory with the complete new version. Repeat the setup, compilation, static content and cache steps. Test the upgrade against a copy before using real data. The upgrade extends Magento's quote and sales order tables and adds nullable selection and order fields to request storage.

**Upgrading from 1.0.2.** There are no schema or payment configuration changes. Refresh generated code, templates and static content. Clear Magento and upstream page caches. Test the product list buttons in each theme, especially if you override the listing block or templates.

**Upgrading from 1.0.1.** No schema changes are required. Reconcile outstanding payments first, especially a Checkout Session creation attempt with no saved response. New sessions have a distinct success URL. Rebuild dependency injection, deploy static content and clear caches. Test the [guest claim and payment return](docs/GuestCheckoutChecks.md) in the original store view.

**Upgrading from 1.0.0.** No schema or payment configuration changes are required. Rebuild dependency injection and clear caches. Check shipping choices on existing offers before confirming them. See the [staging results](docs/StagingChecks.md).

**Upgrading from 0.8.** This version keeps the existing schema. Run the [read-only checks](docs/Lifecycle.md#read-only-lifecycle-check) on a copy, replace all files, compile dependency injection and refresh static content and caches. Rebuild the interception configuration with a full Magento cache refresh for this installation. Check the [100-line publication target](docs/Verification.md#test-a-100-line-sales-offer) and [test payment delivery](docs/Stripe.md#verify-a-real-stripe-sandbox) where applicable. Review overrides of the Admin detail, margin approval, health and performance templates. Buyers with an open checkout review should refresh it before confirmation. The confirmation now includes additional address fields. Existing offers, order links and payment sessions remain in place. Integrations can keep their current REST and GraphQL operations.

**Upgrading from 0.7.** Schedule schema work on the request table for the reminder flag and its two indexes. Allow for index creation time and temporary disk use on large tables. Existing reminder records still prevent rescheduling. Review custom inbox and report templates, clean page caches and check **Sales → Operations → Quote Health**. Existing numbered inbox links continue to work.

**Upgrading from 0.6.** The new template table is private to each customer and store view. Existing requests and events stay in place. Sales initiation is disabled by default. Before switching it on, review the [permissions](docs/SalesInitiated.md#enable-access) and make sure event consumers support a seller offer as the first event and customer apps accept `origin = sales`. Refresh generated classes, static assets and caches as described above.

**Upgrading from 0.5.** Run the installation commands above. The new private approval table follows the request deletion lifecycle. Independent approval is off by default. Existing direct override permissions keep their former behavior unless you enable the new policy. Verify the role split before enabling it. Test historical downloads and commission the [payment command](docs/Stripe.md#operator-recheck) in inspection mode first. The optional PDF renderer and ERP importer have separate requirements.

**Upgrading from 0.4.** The upgrade adds nullable line feedback to negotiation history and indexes for sales queues and event pagination. Existing offers and checkout links remain usable. Allow for schema work on large tables. Refresh static content and update custom overrides of the request view, response, history and sales templates. Existing text-only counteroffers remain supported. The three optional sales reply templates start empty. Event export is off by default and requires a separate permission. Check inherited configuration and integration permissions before enabling it.

**Upgrading from 0.3.** The request owner can now be a verified guest. Update integrations that assume a non-null customer ID. The schema adds guest identities, verification and throttling, reminder preferences and deliveries, margin exceptions and hosted payments. Guest access, reminders, gross margin checks and cards start disabled. Customer API operations follow the existing quote feature setting. Review access to costs and exceptions before enabling controls. Check cron, mail delivery, API authentication and custom theme overrides after deployment.

**Upgrading from 0.2.** The schema adds saved lists, staff drafts, sales handoffs and optional line targets and notes. Existing requests are classified as cart submissions. Group and category restrictions start empty. Review the permissions of existing managers before entering private notes. Rebuild static content so the product button and responsive list styles are available.

**Upgrading from 0.1.** Conversion defaults to Yes when requests are enabled. Reconcile existing agreements against any orders handled manually before enabling storefront access. Turn conversion off for a store view if manual handling is still needed. The module cannot identify orders placed independently. An unexpired acceptance can proceed through **Review & Order** and **Place Order**. Old simple or virtual lines without options can be restored when the catalog product has no options. Request a fresh proposal for older configurable lines, customizations or incompatible amounts.

## Configure

Open **Stores → Configuration → Sales → Request a Quote**. Select the intended store view. The defaults keep the feature and notifications off.

| Setting | Behavior |
| --- | --- |
| Show Quote Actions on Product Listings | On by default when quote requests are enabled. Turn off per store view to remove product-card actions. |
| Performance Report Cache Lifetime (seconds) | Default Config only. Share report totals for 120 seconds by default. Set 0 for live calculations or choose up to 900 seconds. [Work queues](docs/Inbox.md) always query current records. |
| Enable Quote Requests | Shows the catalog and cart actions and customer navigation. Disabling hides those controls and stops submissions and responses. Staff retain read access to existing records. |
| Allow Sales to Initiate Offers | Enables **Create Offer** for authorized administrators. Published offers start with a seller event. Each customer and store has a separate daily allowance for sales offers. |
| Convert Offers to Orders | Defaults to Yes. Enables order review and confirmation. Set to No to record an agreement for manual follow-up. |
| Requests per Buyer in 24 Hours | A rolling per-buyer, per-store limit. Guest submissions count against the original guest limit after a claim. Default 20, range 1–1,000. Replies and repeats of a successful submission do not consume a new slot. |
| Eligible Customer Groups | An empty selection allows all groups. Include **NOT LOGGED IN** when filtering groups for verified guests. |
| Eligible Categories | An empty selection allows all supported products. Each visible product must belong directly to a selected category. Select subcategories individually. |
| Allow Quote Event Export via REST | Off by default. Require **Read Quote Events via REST** and an authorized integration or administrator. |
| Email Updates | Optional Magento cron delivery. Set the Sales Representative address under General → Store Email Addresses. Verify outgoing email and cron using a local mail capture service first. |

Under **System → Permissions → User Roles**, grant **View Quote Requests** under Sales → Operations for inbox access. Add **Send and Decline Offers** for sales staff who can change negotiations. The configuration permission is **Configure Quote Requests**. Administrative access covers all store views. Buyer access is limited to the owning account or verified guest in the store view of submission.

The server checks eligibility when adding products, copying a cart or past request, submitting and converting. A cached product page can still show a button for an ineligible product. Restricting a group does not hide its existing negotiations.

## Build a request

Start with an active cart, add products to **My Quote List** or review a [saved template](docs/ListTemplates.md). A seller can also [start the offer](docs/SalesInitiated.md) from an agreed purchase list.

Guests start with the regular cart. Open **Guest Quote Requests** or visit `requestquote/guest/index/` in the original store. Request an email code, verify it, review the items and send the request. Return there to read and reply to offers. To accept, sign in with the same email, request a fresh code and choose **Verify and Claim Requests**.

Signed-in buyers can choose **Request a Quote** in the cart for a one-time request. A changed cart must be reviewed again. To negotiate separately, open **My Quote List** in the customer account. Each customer has a saved list per store view.

- Choose **Add to Quote List** on a product or in a listing. Choose configurable variants and custom options on the product page. The product form uses Magento storefront JavaScript.
- Choose **Copy Cart to Quote List** to keep shopping with the original cart, or **Copy Items to Quote List** on a past request to negotiate again. Copied items retain buyer targets and line notes. Seller prices and approvals do not transfer.
- Paste up to 100 rows without headings. Use tabs or commas between an exact SKU, quantity and optional target unit price. Quantity defaults to one. Use a decimal point. Choose products with required options on their product pages.

```text
BOLT-10,3,10.00
BRACKET-20,2,70.00
WASHER-8,12
```

Identical product selections combine quantities. A missing product, conflicting targets or notes, or a list over 100 distinct lines rejects the addition as a whole. A list with items keeps its currency. Switch back to that currency to edit it or submit it.

Enter optional targets and line notes of up to 500 characters per item. Notes are shared with the seller. The general message allows 2,000 characters. Use **Save Changes** before switching pages or adding another batch. **Send Quote Request** includes the current edits, checks the saved version and product selections, and clears the list only when the request is created. Replaying the same submission leaves any new list intact.

## Negotiate and place the order

1. In **Sales → Operations → Quote Requests**, choose an inbox queue and filter by store view, status, assignment or request number. Managers can assign an active colleague with both request permissions and save a private handoff note. Assignment helps route work. Other managers retain access. The handoff shows the latest note and editor without a full edit history.
2. Enter unit prices, or use **Preview Buyer Target Prices** and **Preview Percentage Change**. A negative percentage reduces filled prices. Review the before and after values. Target comparisons cover only the lines with targets. After a counteroffer, choose **Preview Counter Prices** to apply buyer suggestions to the form. A preview does not publish or save an offer. With margin checks enabled, use **Preview Gross Margin** to identify lines below the minimum. Publishing rechecks the latest costs.
3. Choose **Save Staff Draft** to resume across sessions or hand work to a colleague. The shared draft belongs to the current request version. Conflicting changes require a reload. Complete all prices, select 1–90 days of validity and send the offer. A decline requires a buyer-visible reason.
4. As the buyer, open **My Quote Requests** in the original store view. Compare offers, request changes, decline or choose **Review & Order**. A buyer can cancel while awaiting a response or after expiry. A seller can renew an expired offer.
5. Choose **Download Proposal PDF** on a seller revision, or open the printable page to print from the browser. The private page shows that version’s prices, seller message, expiry and current standing. It excludes other revisions, buyer targets, buyer notes and staff-only fields. It is a merchandise proposal. Checkout calculates delivery and tax.
6. Select saved addresses, delivery and payment. Virtual orders need only billing and payment. Choose **Update Checkout** after changes. Review the total and accept the required terms.
7. Choose **Accept and Place Order**. Magento opens the order for offline payment. A card order starts in **Pending Payment** and redirects to Stripe Checkout. Reopen the request to check or continue payment. The request changes to **Ordered**. Staff with sales access can follow the order link. The Admin order links back to the accepted revision for staff with request access.

## Monitor sales activity

Open **Sales → Operations → Quote Performance** with **View Quote Requests**. Choose a rolling 7, 30 or 90 days in UTC. Each request created in the window counts once, grouped by store view, currency and source. The first reply includes a seller decline. The report times each subsequent counteroffer separately. Sales-initiated quotes enter follow-up timing once a buyer counters. Average reply time excludes unanswered requests. Revised requests have more than one seller offer. Conversion divides requests linked to an order by all requests in that group. Ordered merchandise is the negotiated subtotal before shipping and tax. It includes orders later canceled or refunded and is unsuitable for net revenue reporting.

The [outcomes table](docs/Performance.md) separates canceled and kept orders and reports Magento payments after refunds in each order currency. Pending or review payments need follow-up in the [sales inbox](docs/Inbox.md).

The waiting and expiring lists cover all request dates. They show up to 20 requests awaiting a seller, oldest first, and up to 20 offers due within 48 hours, earliest first.

## How conversion works

- A review lasts up to 15 minutes in the current session. Only the ten newest reviews are retained. The original offer deadline still applies. Recheck the review after changes to the quote, account, address, tax, delivery method, payment or terms. Dates are in UTC.
- The module reconstructs a separate, inactive Magento quote using saved catalog selections. It rechecks the product, selected variant, quantities, salability and negotiated amounts. Cart price rules, coupons and shipping discounts from those rules are excluded. Available carrier rates and sales tax come from Magento. The ordinary cart keeps its original prices and promotions.
- The confirmation locks the inventory and request, verifies the review, and submits through Magento's quote management service. Acceptance, the order, inventory reservations and the order link are written in one transaction on the supported stack. A failed conversion can be reviewed again while the offer is valid. Repeating the same successful confirmation returns the existing order. Another confirmation cannot create a second order for that request.
- The order stores the request ID and accepted revision. The request holds the order ID, number and revision. Later cancellation or refund belongs to the Magento order lifecycle. A repeat purchase requires a new request. Magento order emails are independent of **Email Updates**. Check the order before retrying if a transport issue occurs.

## Rules and operational limits

- Each request can include 1–100 visible lines. Simple, virtual and configurable products are supported with selected native text, choice, date and time options. File options and unrecognized product configurations are rejected. Customer file attachments are outside this build. Server-generated proposals use optional mPDF.
- For conversion, the selected currency and offer must match the store base currency. Catalog prices must exclude tax. Enter positive unit prices using a decimal point and up to eight whole digits. Unit prices and extended line totals must be representable to two decimal places for native checkout. Quantities and manual offers allow up to four decimal places. Each extended amount rounds half-up to four places before summing.
- Choose a supported payment method. Offline options include **Check / Money order**, **Bank Transfer** or **Cash On Delivery**. Magento restrictions still apply. For physical goods enable a carrier for the destination. Checkout agreements display as plain text. Review any terms that rely on linked or embedded content before use.
- KramKit Free Gift promotional lines stay in the original shopping cart, including gifts with a contribution. A separate offer order uses only the negotiated lines. Check the cart preview before submitting.
- Offer checkout has no date or slot selector. Rates that require a date in KramKit Delivery Date are excluded. If all rates require a booking, the buyer must contact the seller to arrange delivery. Optional and unscheduled rates remain available.
- Additional gateways, automated refunds, asynchronous order placement, split databases, extra fees, custom price collectors and multi-address checkout are outside the supported 1.0 workflow. Qualify third-party checkout observers and external integrations separately. A database rollback cannot recall an external action.
- An invalid offer can recover bounded fields on the next matching review page for that administrator and revision, for up to 30 minutes. This session convenience is separate from saved proposals. A saved quote list retains its message. Rejected storefront counteroffers can restore bounded input once in the same session for up to 15 minutes.
- The database stores saved lists, named list templates, request snapshots, targets, notes, staff drafts, handoff details, actor IDs, shared messages, item counteroffers, revision amounts and delivery state. Administrators see the current customer email. Snapshots include validated option values and selected variant identifiers. They exclude arbitrary cart form fields. Review privacy and retention requirements for personalized products. Deleting a customer or store view cascades to the related requests, lines and history. Magento orders retain their own order data and request references. Guest identity records include the verified email and remain after a claim or subsequent customer deletion. Cron removes expired challenges and throttling records. Payment references, credential fingerprints and session status have their own lifecycle. Define retention and deletion procedures for these records and for the private margin audit, review submissions and any external event copies before using real data.
- The cron job `kramkit_requestquote_send_notifications` checks up to 20 due events each minute. A buyer action targets the Sales Representative. A seller action targets the buyer’s current address. Emails contain a request and revision number, without message text or prices. Superseded events, expired offers and disabled delivery are skipped. Errors retry after 5 and 15 minutes, then stop. An interruption after mail transport accepts a message can cause a duplicate on retry. Verify current status in the account or Admin.
- To suspend new activity, turn off the setting in every relevant scope. Keep payment credentials, webhooks and cron available until every pending payment has settled or expired. Retain the installed code and tables for historical access. Before removing code or disabling the Magento module itself, back up the database and assess the impact of declarative schema removal.

See the [verification guide](docs/Verification.md), [change log](CHANGELOG.md) and [license](LICENSE).
