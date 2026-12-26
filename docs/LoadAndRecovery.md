# Load and payment recovery checks for 1.0.3

26 December 2026 · Magento Open Source 2.4.9 · PHP 8.4 · MySQL 8.4 · OpenSearch · Luma · EUR

## Hosted payment decline and recovery

The test used a synthetic buyer, two separate offers and a temporary Stripe sandbox. Each offer contained two units at EUR 12 plus EUR 7 delivery. Only the signed webhook POST could reach Magento through the temporary HTTPS gateway. Requests to the storefront and Admin on that gateway returned 404 and an unsigned POST returned 400. Outbound email and fulfillment were disabled. See the [sandbox procedure](Stripe.md#verify-a-decline-and-a-delivery-outage).

### Retry after a declined card

The buyer attempted a [generic decline](https://docs.stripe.com/testing#declined-payments) in hosted Stripe Checkout. Stripe displayed a decline and kept the session open. The provider's failure event reported `card_declined`, `generic_decline`, an amount received of zero and an intent requiring another payment method. The [sandbox check](../Test/Integration/stripe-sandbox.php) found the original pending Magento order and inventory reservation, no capture and no invoice.

The buyer then used a successful test card in the same session. The same PaymentIntent succeeded for EUR 31. The test gateway returned 503 for the genuine completion event and again on an automatic retry 17 seconds later. Stripe recorded the payment while Magento still reported zero paid. The shopper returned to the correct request, saw the pending confirmation message and reached the end of the two timed status refreshes without triggering another checkout.

### Reconciliation while the endpoint remained unavailable

The only payment due for reconciliation was the affected order. At its scheduled eligibility time, the test invoked the module's `ReconcilePayments::execute()` in the Magento crontab area. The rest of the Magento scheduler remained off. The handler retrieved the provider state and recorded the matching capture and one paid invoice before the endpoint was restored. Reloading the request displayed **Payment received**. Manually resending the original signed event after recovery returned 200 and preserved exactly one invoice and capture.

### Automatic redelivery after recovery

On a separate EUR 31 test order the gateway acknowledged the initial signed delivery with HTTP 503, then restored forwarding two seconds later. Stripe already showed a paid Checkout Session. Magento still showed a pending order, no paid amount, no invoice or capture and the original stock reservation. An early paid-state check failed as expected. No buyer check, operator recheck, manual resend or payment job ran for this order while it awaited the retry.

Stripe automatically delivered the same completion event 3,530 seconds after the failed attempt. Magento returned HTTP 200. The order entered processing with zero due, one matching capture and one paid invoice. A plain reload showed **Payment received**, **Ordered** and the correct order number. The page had already completed its two short refreshes. The buyer needed a reload to see the later change. A subsequent manual replay left the totals and counts intact. A late automatic retry on the first order also returned 200 without a duplicate payment.

Both signed events ended with zero pending deliveries. The temporary destination, tunnel and test credentials were removed. Stripe and outbound mail were disabled again. No production orders or live payments were involved. The retry delay is one observation. Keep the [payment reconciliation job](Stripe.md) active on a merchant store.

## Storefront changes

On Luma, the listing button now serializes its native Magento POST data once with JSON escaping for a single-quoted HTML attribute. The final version also reuses the template path and translated label within a single listing block. It renders the product name, action and ID separately on each card. Unsupported product types skip template rendering. Configurable products and items with options retain their product links. The store keeps the original quote actions enabled. Tests cover punctuation, entity-like text, markup, Unicode, product IDs, options and Hyvä form behavior.

The 24-item category and keyword search each contained 24 controls whose product IDs matched the product forms in order. The signed-in browser test added the selected SKU at quantity one, then removed the test line and confirmed an empty list. No quote request was submitted. The uncompressed listing responses each decreased by about 6.3 KB compared with [1.0.2](GuestCheckoutChecks.md).

## Measurement method

The [loopback probe](../Test/Integration/load.py) uses fresh HTTP connections. Each tier synchronizes the initial workers and records peak requests in flight from dispatch through body consumption. A mismatch between measured and requested concurrency fails the check. Each response must pass the HTTP status, page, product count and action count checks. The probe does not store response bodies or session cookies.

The mixed workload uses equal shares of the home page, category, product and keyword search. The first three routes use the built-in full-page cache. The installed KramKit ElasticSearch extension keeps search uncached for scheduled rules and impression tracking. Both states keep that behavior. Durations include the uncompressed body. They exclude browser rendering, network travel outside loopback and static asset loading.

### Worker and cache selection

The control and candidate were local copies of the staging application with independent compiled code and file caches, sharing the same staging catalog, search service and machine. The control kept the other 403 modules. Enabling Request Quote made 404. Both local listeners accepted only GET on the four test routes. The main storefront and payment destination stayed available while the comparison ran.

The first commissioning run exhausted the shared 128 MiB OPcache after loading two compiled applications. That run produced a large order-dependent slowdown and was rejected. The original staging pool was also full, with less than 20 KiB left. For the comparison the shared pool had 384 MiB, of which about 191 MiB was used across both trees. After warming, the PHP script miss count remained at 8,257 through each comparison. No OPcache restarts occurred.

Before the final template path change, each setting below used 3,200 measured responses per module state per client count. The initial six-worker comparison used four passes of 800 responses per tier. The other comparisons used eight passes of 400. Each pair reversed either the module order or the order of the client counts. Every combination ran equally often. All tiers reached their specified concurrency. The 38,400 responses passed HTTP and page content validation. Three quarters were full-page cache hits. The table shows nearest-rank percentiles over each combined sample and aggregate throughput.

| Settings | Clients | Disabled p95, ms | Enabled p95, ms | Disabled requests/s | Enabled requests/s |
| --- | ---: | ---: | ---: | ---: | ---: |
| 6 workers, original timing | 32 | 532.68 | 537.56 | 84.99 | 83.93 |
| 6 workers, original timing | 100 | 1327.45 | 1389.04 | 85.48 | 83.80 |
| 6 workers, adjusted timing | 32 | 429.98 | 441.98 | 104.64 | 102.67 |
| 6 workers, adjusted timing | 100 | 1051.19 | 1086.88 | 106.55 | 103.95 |
| 8 workers, adjusted timing | 32 | 431.59 | 441.28 | 115.49 | 113.62 |
| 8 workers, adjusted timing | 100 | 1026.75 | 1025.57 | 114.87 | 115.22 |

The original PHP pool checked script timestamps on every request and recycled workers after 350 requests. The adjusted configuration checks timestamps every two seconds and recycles workers after 1,000 requests. Eight workers gave the highest throughput and the lowest mixed p95 with the module enabled in these trials. The settings apply only to the dedicated staging pool. The Magento module changes no PHP configuration. Keep timestamp validation enabled and restart the appropriate pool after a release. Size shared code memory and worker limits for the actual host.

### Final comparison

Each state ran eight passes of 800 requests per tier, totaling 6,400 responses per client count and state. For each pair the same client order was used on both installations. Four pairs started on the control and four on the candidate. Half tested 32 clients first and half tested 100 first. The load process counted concurrent requests in flight. It did not infer concurrency from a worker limit.

All 25,600 responses passed the content and status checks. Each 6,400-response sample registered 4,800 hits, with uncached searches accounting for the remaining 1,600. With both applications warm, 9,774 scripts occupied about 210 MiB of OPcache. The miss count did not change throughout the final runs.

| Clients | State | p50, ms | p95, ms | p99, ms | Search p95, ms | Requests/s |
| ---: | --- | ---: | ---: | ---: | ---: | ---: |
| 32 | Disabled | 232.05 | 441.94 | 476.10 | 471.13 | 114.45 |
| 32 | Enabled | 234.79 | 443.98 | 476.32 | 471.89 | 113.38 |
| 100 | Disabled | 819.04 | 1035.51 | 1082.09 | 1076.78 | 114.80 |
| 100 | Enabled | 828.13 | 1047.01 | 1090.03 | 1085.80 | 113.90 |

The enabled sample added 2.04 ms at 32 clients (+0.46%) and 11.50 ms at 100 clients (+1.11%). The previous 3% difference at 32 clients did not recur. Across the eight pairs, the change in p95 ranged from −25.73 to +14.52 ms at 32 clients and from −38.67 to +59.46 ms at 100. Resampling the eight matched pairs with replacement 5,000 times and recomputing the pooled p95 ratio gave approximate 95% intervals of −1.12% to +1.99% and −0.74% to +2.79%, respectively. The small number of independent runs limits precision. These data cannot establish exactly zero overhead.

To reproduce one pair, prepare two isolated installations with equivalent cache settings and catalog data. Use the appropriate loopback ports and a different output filename for each run. Reverse the state and tier order across pairs. Do not disable payment processing on a shop with outstanding payments.

~~~sh
probe=app/code/KramKit/RequestQuote/Test/Integration/load.py
out=$(mktemp -d)
python3 -B "$probe" --port 18746 --state disabled --clients 32 100 --requests 800 --output "$out/control-1.json"
python3 -B "$probe" --port 18747 --state enabled --clients 32 100 --requests 800 --output "$out/candidate-1.json"
~~~

## Installed staging store

With the template changes installed, the staging pool now allows eight workers, 1,000 requests per worker, 256 MiB of shared code memory and a two-second timestamp check interval. The full comparison used more shared memory because it served two copies. The single application retained about 149 MiB free after the standalone storefront runs, with zero OPcache restarts. Only this local PHP-FPM pool was changed.

On the original staging listener, two passes of 800 responses per tier before and after the changes gave these combined results. Both the module and pool settings changed between those runs. Use the paired measurements above to isolate the module effect.

| Clients | Earlier p95, ms | Updated p95, ms | Earlier requests/s | Updated requests/s |
| ---: | ---: | ---: | ---: | ---: |
| 32 | 527.83 | 445.68 | 84.31 | 111.34 |
| 100 | 1345.42 | 1145.08 | 83.45 | 99.23 |

Both the earlier and updated store returned 3,200 valid responses each. The two updated 100-client runs varied from 85.32 to 118.55 requests/s. The combined p99 at 100 clients was 1,818.51 ms. The worker pool reached its configured limit during saturation. Measure the intended production environment separately.

A separate 2,400-request run with 100 clients overlapped the [100-product sales test](Verification.md#test-a-100-line-sales-offer). The storefront served 108.72 requests/s at p95 1,138.35 ms without failures. Across 20 warm samples, publication p50 was 308.74 ms and p95 was 327.98 ms, below the 1,000 ms service target. Preview p95 was 328.37 ms. The test also rejected stale pricing and an intervening stock reservation, verified replay and rolled back the offers. This measured one seller publishing during anonymous traffic. The card payments ran separately.

## Additional verification

The module passed 649 unit tests and 3,461 assertions per runtime on PHP 8.4 and 8.5. Magento XML validation covered 46 files. All 32 direct dependency constraints, strict Composer validation and Magento coding-standard error checks passed.
