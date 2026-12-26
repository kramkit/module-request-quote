# Reference ERP event import

The standalone CLI example in `examples/erp/import.php` reads the [quote event feed](EventFeed.md) into SQLite. Use this as a starting point for an ERP connector. It requires PHP 8.2 or later with PDO SQLite and cURL. The importer runs independently of Magento and Composer. Run it as a dedicated, least-privileged OS account. Copy the example outside any web-served directory. Keep the SQLite file, its journal, credentials and backups in a private directory outside every webroot, with access limited to that account. The source and fixture test refuse web execution, but web-server rules must also prevent disclosure of source, data and backups.

Enable and authorize the feed as described in the linked guide. Provision the Magento token through a protected environment or secret manager, never through command arguments, shell history, source control or logs. Do not enable verbose cURL or log response bodies. Configure the process environment using the following table.

| Variable | Meaning |
| --- | --- |
| `ERP_BASE_URL` | Magento base URL, including any installation path. HTTPS with a valid certificate is required. Redirects are refused. |
| `ERP_STORE_CODE` | Explicit Magento store code used in the REST path. |
| `ERP_STORE_ID` | Positive numeric ID of that store view. Every returned event and cursor is checked against it. |
| `ERP_INSTALLATION` | Stable, non-secret identifier for this Magento installation, unique within the database. |
| `ERP_FROM`, `ERP_UNTIL` | Inclusive start and exclusive end as Unix seconds. Use a fixed window in the past of at most 31 days. |
| `ERP_DB` | Absolute path to the SQLite file in an existing private directory. |
| `ERP_TOKEN` | Authorized Magento bearer token supplied securely in the environment. |
| `ERP_REPLAY` | Optional `1` to reread an already completed window. An incomplete window resumes instead. |

For an isolated local lab only, `ERP_ALLOW_LOOPBACK_HTTP=1` permits HTTP to the literal loopback addresses `127.0.0.1` or `[::1]`. Do not use a production token for a lab. The importer bypasses proxies for loopback HTTP. It does not follow redirects and checks TLS certificates and hostnames. It limits each response to 2 MiB and fails closed on malformed pages, invalid values, unexpected scope or ordering, or an invalid continuation.

Run the importer with the environment prepared above.

```sh
php /private/path/erp/import.php
```

A nonzero exit means the window is incomplete. Fix the cause and rerun with the same installation, store, window and database. The importer resumes from the last committed page. A completed window is skipped unless replay is explicitly requested. Each validated page, including its cursor or completion flag, commits as one SQLite transaction. Concurrent runs of the same window detect checkpoint changes, including intervening replay, and should be retried. Serialize scheduling for the same window, particularly replay. Keep database permissions restrictive, back up SQLite consistently, and manage retention and token rotation according to your policy.

`events` stores one row per installation and event ID, with decimal amounts retained as strings. Query chronologically by `occurred_at, request_id, version` within an installation and store. `requests` holds the highest observed revision per request and the highest observed order event's references. Older windows and repeated pages do not regress those projections. This table describes the latest observed event. Retrieve the current order and payment status separately. Before any downstream fulfillment, check the Magento order, payment and fulfillment state through the appropriate sales integration. The example never initiates fulfillment.

To reconcile a completed window, compare the number of distinct event IDs in that window to the source and verify specific order references. This read-only query shows the projection for linked orders.

~~~sql
SELECT installation, store_id, request_id, latest_version,
       order_id, order_increment_id, accepted_version, subtotal, currency
FROM requests
WHERE order_id IS NOT NULL
ORDER BY installation, store_id, request_id
~~~

Use overlapping recent windows to catch late commits and periodically reconcile older periods. Resume alone cannot discover events committed behind a saved cursor. Explicitly replay completed windows or schedule overlapping ones. The feed contains retained negotiation history only, and excludes deletion, refund and payment updates. See the feed guide for the full limitations.

For offline fixture checks, create an empty private temporary directory and run `php examples/erp/test.php /absolute/path/to/temp-directory`. Remove that directory afterward. The test does not contact Magento. It covers interrupted pagination and resume, replay, older windows, invalid scope and responses, duplicate ordering, store and installation isolation, and concurrent replay.
