# Performance checks for 0.8

## What to monitor

Use **Sales → Operations → Quote Health** to check the selected store's configuration and recent cron results. Open the [inbox](Inbox.md) for current work. Use [Quote Performance](Performance.md) for historical totals. The first visit to a reporting period, a cache expiry or a manual refresh can require a full calculation.

The storefront regression script can enforce a query limit with RFQ_MAX_SQL. On the local Luma category the CLI probe saw 188 SQL statements on the first request after cleaning configuration, layout, block and page caches with both switch positions. With other caches warm it saw 72 statements on a full-page miss and three on a hit. The HTTP run below recorded two additional statements in each of those warmed scenarios. Compare samples from the same harness and cache state.

These are local measurements with synthetic data on Magento Open Source 2.4.9, PHP 8.4.18 and MySQL 8.4.8 with a 128 MiB InnoDB buffer pool. They describe individual operations. Shared host load, store configuration, installed extensions, traffic, cold caches and external services can materially change the results.

## Storefront

Three local Luma installations used the same catalog and database, with separate application caches. One had no Request Quote registration, one used 0.7 and one used 0.8. Anonymous requests went to separate loopback PHP workers with OPcache and SQL profiling enabled in developer mode. Each round rotated the order of the three installations. We discarded three warm-up rounds and measured 21 rounds. The table shows median local timings and total SQL counts observed for each scenario. Render and full-page cache hit requests are separate. No measured request queried the module's tables.

| Page | Without module | 0.7 | 0.8 | SQL in each installation |
| --- | ---: | ---: | ---: | ---: |
| Category, 24 products | 182.01 ms | 179.85 ms | 181.52 ms | 74 |
| Category, cache hit | 44.26 ms | 44.47 ms | 43.56 ms | 5 |
| Product | 147.88 ms | 152.84 ms | 149.31 ms | 53 |
| Product, cache hit | 43.74 ms | 44.62 ms | 43.77 ms | 5 |
| Search, 24 products | 190.20 ms | 195.57 ms | 188.32 ms | 86 |
| Empty cart | 117.24 ms | 118.06 ms | 116.54 ms | 12 |
| Home | 97.85 ms | 99.54 ms | 99.95 ms | 16 |
| Home, cache hit | 42.98 ms | 43.83 ms | 42.51 ms | 5 |

The medians differ in both directions. The slowest search responses varied considerably. Search p95 was 322.72 ms without the module, 431.31 ms on 0.7 and 426.15 ms on 0.8 in the first comparison. In a second run of 51 measured searches per installation the corresponding p95 values were 368.41, 303.33 and 376.46 ms. All three again used 86 SQL statements and reached a peak PHP allocation of 24 MiB. The samples are too small to guarantee unchanged tail latency.

This test excludes browser layout, JavaScript execution, production network transfer and concurrent load. The category buttons added 13,562 bytes of uncompressed HTML for 24 products. [Disable listing actions](CatalogPerformance.md) if these buttons add little value or the catalog uses large grids. The product page and cart can remain enabled.

### Theme and switch checks

Luma, Hyvä Default and Hyvä Default CSP each passed 11 CLI checks covering a category miss and hit, product, search, empty cart, listing actions off and the master switch off. The first render of a newly enabled theme can include extra setup work. After that warm-up, repeating the same configuration, layout, block and page cache clean gave the following SQL counts with listing actions on and off. Each category had 24 products. The subsequent product page and search retained the same sequence for both settings.

| Theme | Category on / off | Product on / off | Search on / off |
| --- | ---: | ---: | ---: |
| Luma | 188 / 188 | 56 / 56 | 85 / 85 |
| Hyvä Default | 231 / 231 | 55 / 55 | 82 / 82 |
| Hyvä Default CSP | 231 / 231 | 55 / 55 | 130 / 130 |

The switch removed 13,562 bytes from the Luma category and 8,219 bytes from each Hyvä category before compression. These checks cover the HTML response. Also verify [interactive actions](CatalogPerformance.md#verify-storefront-behavior) in the merchant's theme.

## Sales operations

The [load fixture](Verification.md#measure-the-inbox-on-an-isolated-host) added 100,000 requests and 260,000 events to one existing offer. Both versions used the same store and the same distribution. The first pass warmed each queue. Each p95 is the slowest of ten service calls. These results exclude the HTTP and Admin rendering layers.

| First 20 requests | Matching requests | 0.7 p95 | 0.8 p95 |
| --- | ---: | ---: | ---: |
| All | 100,001 | 10.03 ms | 0.67 ms |
| Overdue | 39,530 | 13.98 ms | 0.88 ms |
| Expiring | 10,279 | 20.67 ms | 0.78 ms |

The 0.7 service counted all matches. The new navigation reads up to 21 rows and uses the last visible sort key and request ID to continue. Explicit numbered links still incur the old counting and offset costs. Changes to active requests can move them while a seller browses.

In this run, opening a 90-day report took 1.46 seconds on 0.7 and 1.63 seconds on 0.8 including cache fill. Subsequent 0.8 views with both live queues had a median of 0.94 ms and p95 of 1.16 ms. The final query also limits next-revision lookups to buyer counteroffers. Two paired SQL trials reduced the aggregate step from 983 and 977 ms to 861 and 817 ms. This measures only that SQL statement.

A repeat of the full fixture under increased host load took 5.78 seconds to generate the report, with warm report p95 of 4.52 ms and inbox p95 values of 2.22, 39.40 and 17.77 ms. Both runs verified the queues and negotiation metrics against independent results. Allow for cold calculations when sizing the database. The cache is filled on demand in Admin. It does no reporting work on ordinary storefront requests.

## Before deployment

Repeat the [storefront and maintenance checks](Verification.md#check-storefront-database-access) in an isolated copy with representative products, theme overrides and extensions. Measure server timings, rendered size, full-page cache hits, database load and cron lag during a realistic mix of requests. Verify concurrent quote submission and checkout, active carts, actual payment and mail timeouts and the cost of adding the reminder indexes. Monitor cold and warm reports separately. Apply the store's own latency budget before enabling the module for real customers.
