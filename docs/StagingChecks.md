# Request a Quote 1.0.1 staging checks

26 December 2026 · Magento Open Source 2.4.9 · PHP 8.4.18 · MySQL 8.4 · OpenSearch · Luma · EUR

## Scope

A dedicated local staging store used a separate schema and search prefix, a 100-product synthetic catalog and a single website. Only the Stripe POST route was exposed through a temporary public HTTPS destination. The storefront and Admin stayed on loopback. Cron and outbound email were off. This run does not qualify an external merchant installation, individual third-party configurations, production traffic or live payments.

The initial combined setup of an empty database failed before a default website existed. The successful sequence installed the base store first, enabled the other extensions and then installed 1.0.0 and upgraded to 1.0.1. All 403 modules were enabled, including Request Quote, 26 other KramKit modules, Magento Inventory, Hyvä Checkout and Mollie compatibility modules. A module count establishes coexistence only. The payment UI exercised here was Stripe Checkout.

## Checkout compatibility

| Check | Observed result |
| --- | --- |
| First physical order | Reproduced an address index collision on an empty order database. After the fix, the first saved billing and shipping addresses remained distinct and the order retained EUR 24 plus EUR 7 shipping. The fresh-database test used a local payment double. |
| KramKit Free Gift | An active campaign added a free product to the regular three-unit cart. Its quote preview contained one paid line. The separate order had only the two negotiated units at EUR 12 each. The ordinary cart retained both items and its EUR 43 total. Normal free and 50%-off gift orders passed with rollback. |
| KramKit Delivery Date | When the only service required scheduling, checkout returned a notice with no confirmation token. With a second, unrestricted service it offered only that service and placed the order at EUR 24. Offer checkout cannot book delivery slots. |
| Shipping and Payment Restrictions | Active SKU rules removed flat-rate shipping and check payment respectively. Rolling back restored both choices. |
| Optional dependencies | A disposable copy with Free Gift and Delivery Date disabled and their source directories removed placed an offline offer order and compiled dependency injection. |
| Inventory and retry | Concurrent confirmation of one review returned the same order. The separate customer cart stayed intact. A new inventory reservation after a 100-line preview stopped publication. |

Focused configuration changes used a second disposable database. Keep the ordinary checkout, scheduled delivery and promotion tests in the acceptance plan for each merchant.

## Stripe sandbox

The Stripe PHP SDK was 24.0.0. Test-mode Checkout sessions used EUR 31.00 and the original order currency. A public HTTPS endpoint received signed `checkout.session.completed` and `checkout.session.expired` payloads directly from Stripe. A path-restricted gateway forwarded the original body and signature to Magento. No CLI listener was used. Unsigned and modified requests returned HTTP 400. Requests for the Admin route returned HTTP 404 at the gateway.

- While the 3D Secure challenge was open, Magento showed pending payment with no capture or invoice. Completing the challenge produced an authenticated 3D Secure 2.1.0 result and a captured EUR 31 payment. Magento returned HTTP 200. Stripe reported no pending deliveries. The paid order contained one capture and one paid invoice.
- Resending the same completed event through Stripe returned HTTP 200 again. A second check against the provider still found one capture and one paid invoice.
- Failing a separate challenge produced an authentication error with zero received. No capture or invoice was created. The session stayed open for a retry. Expiring it produced HTTP 200, canceled the order and returned two units to stock.
- A separate expiration event on the upgraded build also canceled the unpaid order and released stock. The test covered an explicit provider resend. Automatic retry after a prolonged outage and an issuer decline in hosted checkout remain merchant acceptance items.

The successful challenge ran once on 1.0.0 and again on 1.0.1, with a separate EUR 31 test order each time. A completed event from the first order also passed a provider resend after the upgrade. The final provider check found two completed sessions, three expired sessions and zero open sessions. The temporary destination was removed, the public tunnel closed, the payment method disabled and the test credentials deleted from the store.

Use the [sandbox procedure](Stripe.md#verify-a-real-stripe-sandbox) with the merchant's own endpoint, tax settings and customer session. The test browser used a direct session handoff. The return to Magento requested customer login.

## Storefront timings

The first comparison used the same staging store before installation and with 1.0.1 enabled. Developer mode, nginx, PHP-FPM, built-in full-page caching and anonymous HTTP requests were used. Each sequential route had two warm-ups and 30 measured responses. The mixed series had 100 requests across four concurrent clients, evenly split between home, category, product and search. Both phases returned HTTP 200 for every measured request.

| Route | Before p95 TTFB | With 1.0.1 p95 TTFB | SQL before and after |
| --- | ---: | ---: | ---: |
| Home | 46.89 ms | 43.02 ms | Unprofiled |
| Category, 24 items | 48.80 ms | 43.01 ms | 5 |
| Product | 46.41 ms | 44.05 ms | 5 |
| Search, 24 items | 261.38 ms | 248.48 ms | 91 |
| Empty cart | 178.64 ms | 153.26 ms | 12 |
| Four concurrent clients | 248.12 ms | 263.74 ms | Unprofiled |

All 30 home, category and product requests hit the page cache in both runs. Search and cart were uncached. The separate [SQL probe](Verification.md) found zero request-table queries for each profiled route. Category and search showed 24 quote actions each, and the product showed one. The category gained 13,717 uncompressed HTML bytes. Merchants can [turn off listing actions](CatalogPerformance.md) independently of the product action.

### Extended concurrency comparison

A second test used the upgraded database after payment testing, removed the test credentials, and toggled only the Magento module. No schema upgrade ran while the module was disabled. The four phases used enabled, disabled, disabled and enabled in that order. Each phase warmed the routes and then sent 500 requests across four clients. Each state therefore had 250 requests per route. The 2,000 measured responses all returned HTTP 200. The 750 cacheable responses in each state were hits.

| Developer mode | Disabled p95 | Enabled p95 |
| --- | ---: | ---: |
| Home | 46.95 ms | 48.88 ms |
| Category | 47.98 ms | 48.92 ms |
| Product | 46.94 ms | 47.91 ms |
| Search | 246.72 ms | 267.52 ms |
| Mixed traffic | 234.73 ms | 251.40 ms |

Mixed p99 went from 248.18 ms to 268.30 ms and throughput went from 43.66 to 41.86 requests per second. Search was the largest difference. A separate 500-request enabled run before this comparison had a mixed p95 of 241.11 ms.

### Compiled installation

For the final comparison, each state was compiled separately with `setup:di:compile`. Caches were flushed and the dedicated PHP-FPM pool was restarted between states. Magento remained in developer mode with generated dependency injection metadata. Static files were deployed for Luma and Admin in en_US. Two 500-request runs per state used the same warmed route mix, four clients, fresh HTTP connections, no cookies and uncompressed responses. The disabled state ran first.

| Compiled TTFB | Disabled p95 | Enabled p95 |
| --- | ---: | ---: |
| Home | 23.97 ms | 24.01 ms |
| Category | 24.03 ms | 23.80 ms |
| Product | 23.99 ms | 24.10 ms |
| Search | 185.88 ms | 183.81 ms |
| Mixed traffic | 176.12 ms | 176.10 ms |

Mixed p50 was 22.05 vs 22.01 ms and p99 was 186.95 vs 184.32 ms. Throughput was 66.10 vs 66.19 requests per second. All 2,000 responses returned HTTP 200, with 750 full-page cache hits per state. The enabled SQL probe repeated the same counts and again found zero request-table SQL. The differences in compiled p95 do not show a material slowdown under this workload. They do not predict browser rendering time, large-catalog search latency or saturation at higher concurrency.

For repeatability, prepare two identical staging copies with the same database snapshot and module configuration except for Request Quote. Never run a schema upgrade while the module is disabled. Follow the [installation instructions](../README.md#install-in-an-isolated-store). Warm every route three times, then send 20 warm-up requests across four clients before each measured series. Cycle through home, category, product and search. Validate product counts and quote actions, record time to first byte and cache hit status, and compute nearest-rank percentiles on the combined observations for each state.

The initial run logged an unavailable static file for subresource integrity. After deploying static content, the referenced script, storefront and Admin login assets loaded successfully. Braintree logged a missing merchant ID on cold requests in both states. No Braintree account was configured or tested.

## Publication and regression checks

The [volume test](Verification.md#test-a-100-line-sales-offer) used 100 distinct simple products, one warm-up and 20 timed samples with SQL profiling and transaction rollback. Publication p50 was 190.71 ms and p95 was 204.81 ms with 318 SQL statements. After compilation, preview p95 was 140.89 ms. Publication p50 was 135.19 ms and p95 was 149.11 ms with the same 318 statements. Both runs passed the 1,000 ms p95 limit. A final compiled checkout repeated the concurrent confirmation test and preserved the three-unit EUR 43 cart. These are service times excluding the browser, network and PHP bootstrap.

The 1.0.1 suite passed 625 unit tests and 3,221 assertions on each of PHP 8.4 and 8.5. All 46 Magento XML files validated against their schemas. All 32 direct dependency constraints, Composer validation and Magento coding-standard error checks passed. Installed tests covered guest verification and claim, saved lists, negotiation, sales offers, report timing and maintenance. Lifecycle checks before and after upgrade found no broken links or missing revisions.
