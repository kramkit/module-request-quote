# Guest checkout and load checks for 1.0.2

26 December 2026 · Magento Open Source 2.4.9 · PHP 8.4.18 · Luma · EUR

## Test boundaries

The isolated store used synthetic products, identities, addresses and orders on a single website. The storefront and Admin were only accessible over loopback. A local SMTP sink received Magento verification messages. No email went to external recipients. Stripe test Checkout used a public HTTPS route limited to the webhook POST. Public Admin requests returned 404. An unsigned webhook returned 400.

## Guest to paid order

The shopper added two units of one SKU at EUR 12 each. They verified a guest mailbox with an eight-digit code, reviewed their Magento cart and submitted the request. The seller published a seven-day offer through the module's Admin workflow service with an authorized test seller. The customer signed in with the same address and verified a new, account-bound code. The request retained its original offer and history.

The customer selected the card method, updated the checkout and reviewed EUR 24 merchandise, EUR 7 delivery and EUR 0 tax. Confirming the offer created one pending order. Before authentication the monitor found no payment, invoice or capture. The shopper completed a simulated Stripe 3D Secure challenge. The provider reported an authenticated challenge and a captured EUR 31 payment. The signed event reached Magento over HTTPS and returned 200. The original browser session returned to the buyer's request with the message **Payment received**, the status **Ordered** and a link to the correct Magento order. No second login was needed on return.

The paid invoice matched the order total. The original active cart retained its own ID and both units with EUR 24 merchandise. The negotiated order used a separate inactive quote. Resending the same Stripe event returned 200 and left one capture and one paid invoice.

The first shopper reopened the claim page manually after a stale login redirect. A second shopper repeated the entire journey after the correction, starting with an earlier login target for a protected request. This time sign-in led straight to the claim page. Both separate test payments used the 3D Secure 2.1.0 challenge flow. Both orders reached processing with EUR 0 due. Each event was delivered twice with HTTP 200 on both attempts. Each original cart retained its two units. Neither test used a live card.

A separate HTTP check opened a paid return link after sign-out and removal of the test credentials. Magento requested a new login, then displayed the correct paid request and order without another payment action. The other test buyer's return link returned 404.

After verification, all sandbox sessions were complete. The temporary Stripe webhook destination, local signing secret, test API key, HTTPS tunnel and mail sink were removed. Stripe and outgoing mail were disabled on staging.

### Problems found and corrected

- The first login attempt after an earlier protected request redirected to a stale request and returned 404. The unrelated request remained inaccessible. This was reproduced with a separate synthetic shopper. The claim link now selects the current store's verification page before the Magento sign-in redirect.
- A fast return could present an unpaid checkout action before the webhook committed. A success return now checks the buyer-scoped local status with at most two timed refreshes. A manual status check stays in the store. A query parameter cannot mark an order paid or create an invoice. The cancel link retains the normal continuation action for an open session. The delayed confirmation path was covered by controller tests. The browser tests did not simulate a provider outage.
- Some repeated confirmations of an already settled card order displayed an offline order success message. They now use the persisted payment record to choose the destination.
- The test installation also attempted to obtain an Apple Pay token on uncached product pages while the wallet was disabled. A separate local staging extension skips that lookup for the inactive wallet. It is outside this package. No Braintree transaction was performed.

## Reproduce the comparison

Use a disposable store with a matching test catalog. The [loopback probe](../Test/Integration/load.py) requires Python 3. It makes unauthenticated GET requests to the home page, a 24-item category, one product and a 24-result keyword search. The route constants describe the fixture. Match them to the test catalog when running on another local installation.

Compile dependency injection separately for each state. Deploy static content, flush caches, restart the dedicated PHP pool and warm each route. Keep the catalog, PHP worker settings and page cache configuration identical. Do not perform a schema upgrade while Request Quote is disabled. Ensure there are no unsettled payments before suspending the module.

Run these commands after preparing each state. Use a fresh output directory for every comparison.

```sh
out=$(mktemp -d)
probe=app/code/KramKit/RequestQuote/Test/Integration/load.py
state=enabled
python3 -B "$probe" --state "$state" --port 18741 --clients 8 16 24 --requests 600 --output "$out/$state-first.json"
python3 -B "$probe" --state "$state" --port 18741 --clients 24 8 16 --requests 600 --output "$out/$state-second.json"
```

For the control switch to the matching disabled installation and use `state=disabled`. The probe requires status 200, complete HTML, the page type, expected product counts and expected quote actions. It records the time to response headers, the duration through reading the body, the cache status and fixed failure codes. It saves no page content or shopper cookies. A failed warm-up stops the run. An error in a measured response produces a nonzero exit status.

## Results

### Choosing a worker limit

The two runs contributed 1,200 responses per client count in each state. Percentiles use the nearest rank across all matching observations. Throughput is the total request count divided by the combined elapsed seconds. The timings include the uncompressed HTTP response body. They exclude browser rendering, asset execution and public network latency.

The first comparison used the existing five-worker PHP-FPM pool, two runs of 600 requests at each of 8, 16 and 24 clients, and 403 enabled Magento modules in the control. Enabling Request Quote brought the count to 404, including 26 other KramKit modules and the local wallet guard. Both states had the same product catalog, built-in full-page cache and search service.

| Clients | p95 off, ms | p95 on, ms | Change, ms | Requests/s off | Requests/s on |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 8 | 238.55 | 250.00 | +11.45 | 75.56 | 74.12 |
| 16 | 349.50 | 343.27 | −6.23 | 77.29 | 77.91 |
| 24 | 447.53 | 449.08 | +1.55 | 77.20 | 76.80 |

The same traffic mix with Request Quote enabled was repeated with six, seven and eight workers. Across these trials and the first comparison, all 18,000 measured responses passed validation. Three quarters of the requests were page cache hits. The search route was uncached. The PHP pool reached its worker limit during each saturated test.

| Worker limit | p95 at 8 clients, ms | p95 at 16, ms | p95 at 24, ms | Search p95 at 24, ms | Requests/s at 24 |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 5 | 250.00 | 343.27 | 449.08 | 467.54 | 76.80 |
| 6 | 249.78 | 337.25 | 420.98 | 439.39 | 86.05 |
| 7 | 249.78 | 348.14 | 444.14 | 474.60 | 86.36 |
| 8 | 264.60 | 367.93 | 457.89 | 505.43 | 90.27 |

Six workers gave the lowest p95 at 16 and 24 clients. Eight gave the highest throughput but increased search p95. Only this staging pool was set to six. The module makes no PHP-FPM changes. Size a merchant pool against its own memory budget, processor capacity, search service and traffic mix.

### Final six-worker comparison

After restoring the default mail and payment settings, each compiled state served another 4,800 requests. Each tier ran twice, first in ascending order and then in descending order. To reproduce this pass use `--clients 8 16 24 32` and `--clients 32 24 16 8` with 600 requests per tier. All 9,600 responses passed the HTTP and content checks. The paired values below show the disabled result followed by the enabled result.

| Clients | p50, ms | p95, ms | p99, ms | Search p95, ms | Requests/s |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 8 | 49.26 → 49.04 | 240.32 → 243.73 | 254.35 → 255.12 | 253.09 → 254.03 | 84.57 → 83.92 |
| 16 | 142.40 → 146.59 | 334.24 → 343.40 | 353.23 → 363.45 | 351.53 → 359.78 | 85.20 → 83.57 |
| 24 | 238.12 → 242.69 | 433.19 → 441.07 | 453.68 → 467.92 | 451.36 → 459.49 | 84.46 → 81.96 |
| 32 | 329.81 → 339.08 | 522.74 → 538.50 | 552.34 → 560.70 | 547.70 → 558.63 | 84.83 → 82.53 |

At 32 clients the measured p95 increased by 15.76 ms (3.0%) and throughput fell by 2.30 requests/s (2.7%). These are sequential samples on one machine. Small changes include host variability and the extra HTML for product actions. The results do not establish a production capacity limit or a guarantee of zero overhead.

After cleaning the full-page cache, the [storefront database checks](Verification.md#check-storefront-database-access) recorded 16 SQL statements on the home page, 74 on the category, 53 on the product, 91 on search and 12 on the empty cart. None queried the quote request tables. The category and search each included 24 quote actions and the product page included one. The inactive wallet no longer logged a merchant configuration error on the cold product request.

### Publishing during storefront traffic

The [100-line publication test](Verification.md#test-a-100-line-sales-offer) used 100 distinct simple products, one warm-up and 20 timed samples in each condition. The loaded pass started the volume test four seconds into a 2,000-request run with 32 storefront clients. Its entire 14.35-second execution fell within that run. The storefront served 81.42 requests/s, p95 556.31 ms and p99 577.31 ms. All 2,000 responses passed content validation. In total, the pool comparison, final comparison and concurrent publication test covered 29,600 measured storefront requests with no failures.

| Condition | Preview p95, ms | Publication p50, ms | Publication p95, ms | SQL per publication |
| --- | ---: | ---: | ---: | ---: |
| No simulated traffic | 135.21 | 134.82 | 149.05 | 318 |
| 32 concurrent clients | 307.31 | 294.40 | 321.03 | 318 |

Both passed the 1,000 ms publication p95 threshold. These service timings include SQL profiling and exclude PHP bootstrap, rendering, network latency and the enclosing test transaction rollback. Stale previews and a stock change after preview blocked publication. Repeating the same publication returned its original ID. The fixture verified all lines and removed the temporary records by rollback.

### Admin queues and reporting

The [inbox load fixture](Verification.md#measure-the-inbox-on-an-isolated-host) added 100,000 requests and 260,000 negotiation events inside a separate test transaction. A fresh 90-day report took 765.50 ms. Each warm measurement used ten service calls including the live queue reads for the report.

| Operation | p50, ms | p95, ms |
| --- | ---: | ---: |
| All requests | 0.69 | 0.79 |
| Overdue requests | 0.94 | 1.31 |
| Expiring offers | 0.62 | 0.74 |
| Cached report with live queues | 1.26 | 1.50 |

Independent queries confirmed queue ordering and navigation across equal timestamps. The report matched the expected counts and negotiation times. The test verified rollback of the synthetic customer, requests and history. The two paid sandbox orders were retained in the isolated store.

### Regression coverage and limits

The installed suite passed 646 tests with 3,436 assertions on each of PHP 8.4 and 8.5. Composer validation, all 32 direct dependency checks, all 46 Magento XML schema checks and the Magento coding-standard error check passed. Magento reported an up-to-date schema. The lifecycle checker found no integrity issues or unsettled payments.

The load generator exercised storefront reads and the volume fixture exercised one seller. The two authenticated card checkouts ran separately from the load tests. The result does not cover mass concurrent payment attempts, merchant SMTP delivery, live cards, an external issuer outage or real production traffic. Repeat the checks on the target store with its theme, catalog, cache, integrations and latency budget.
