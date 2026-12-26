# Upgrade, suspension and retirement

The Magento module is `KramKit_RequestQuote` and its Composer package is `kramkit/module-request-quote`. Keep the code registered and the Magento module enabled when you want Magento to retain its declarative tables, checkout fields and sales order links during routine deployments.

## Upgrade an existing installation

1. Record the installed package version and affected store views. Retain the previous application release, Composer lock file, deployment configuration and encryption key through your rollback window. Take a consistent, encrypted database backup and verify that you can restore it. Include quote request tables, Magento quote and sales data, and their related records in the same backup.
2. Restore a restricted copy to an isolated Magento environment with outgoing email, live webhooks and access to live payment credentials blocked. Run the [lifecycle check](#read-only-lifecycle-check) from the currently installed release if available. Record any existing findings. Test the target package and inspect the Magento declarative schema plan on the copy with `php bin/magento setup:upgrade --dry-run=1`. Review `var/log/dry-run-installation.log` for destructive DDL. Run this command on a copy because the wider upgrade workflow also performs application setup steps.
3. Confirm `KramKit_RequestQuote` remains enabled in the deployment's effective module configuration before running `php bin/magento setup:upgrade`. Complete dependency injection compilation, static content deployment with your installed locales, and cache handling according to the Magento deployment process. Coordinate the maintenance window with quote checkout, cron, consumers, integrations and Stripe webhook delivery. Let in-progress work reach a safe checkpoint before replacing the running release.
4. Run `php bin/magento setup:db:status` and the lifecycle check from the new package. Compare findings with the baseline. Open an existing request, its revision history, a saved draft or offer, and an associated order. Verify the supported offline or sandbox payment flow and [Quote Health](Health.md) before reopening activity. Restore the coordinated jobs and webhook delivery and verify reconciliation where Stripe is configured.
5. If the schema or behavior fails verification, keep the affected workflows closed. Restore a matching application release and database state using the site's rollback procedure. Compare any external payment or email events that arrived during the window with the restored state before resuming. Preserve orders and other writes that occurred after the backup through the site's recovery process.

## Suspend and reenable the feature

- To stop new quote activity while preserving the schema and payment protections, leave the Magento module enabled. Review active negotiations with sales staff and coordinate payment follow-up first. In **Stores → Configuration → Sales → Request a Quote**, set **Enable Quote Requests** to **No** at each applicable scope. Check the effective value on every store view, including explicit website and store overrides. Clean the Magento configuration cache and check a storefront scope and the Admin workflow. The feature switch can close buyer access to existing quote pages and payment resumption. Coordinate with buyers who need to finish a payment.
- Keep the Stripe SDK, credentials, account, test or live mode, secure store URL, webhook and reconciliation cron available until every hosted order is verified paid or expired. Review orders in `pending`, `checking`, `open` or `review` through the [hosted payment procedure](Stripe.md#operator-recheck). The Magento module enforces unsettled-order safeguards. Keep it enabled throughout reconciliation.
- Before reenabling, run the lifecycle check, review [Quote Health](Health.md) for the relevant store views and confirm the configured payment and mail settings. Review existing requests, queued notifications and reminders before enabling delivery again. Check the feature and the expected buyer, seller and checkout access in a test store view, then restore the intended configuration by scope.

## Disable the Magento module or retire it

A deployment that runs `setup:upgrade` with `KramKit_RequestQuote` disabled can drop the module's whitelisted tables and remove its declared columns and constraints from Magento's shared `quote` and `sales_order` tables. Reenabling the module and running setup can recreate empty structures. This can affect every store view in the installation. For a reversible suspension, use the feature switch and keep the code installed and the Magento module enabled through later upgrades.

For an approved retirement, review the lifecycle counts in every affected store view and across the installation. Resolve hosted payments and pending review work before removing safeguards or credentials. Agree how to resolve open negotiations and any notification backlog, and stop integrations that write or export quote data. Verify a restorable database and configuration backup and any required archival export before changing module registration or package dependencies. Rehearse removal and recovery on a restored copy. Plan retention for RFQ-owned tables and the RFQ provenance columns on Magento quote and order records as a set. Preserve Magento's core checkout, orders, payments, invoices and other sales records according to the store's retention policy.

Magento's declarative `--safe-mode=1` can write CSV dumps for destructive operations under `var/declarative_dumps_csv`. It still executes the DDL. Treat those files as sensitive recovery artifacts. Use a verified backup for database recovery and rehearse any `--data-restore=1` procedure with the matching declaration on a copy. If the module was disabled without a schema upgrade, reenable it before a future upgrade. If schema changes already ran, verify what survived, restore records and shared-table links from a consistent backup, then rerun the integrity and workflow checks before reopening sales activity.

## Data retention

Configure the retention period and access controls for requests, revision history, saved lists and templates, guest identities, messages, staff drafts, handoffs, private margin reviews, reminders and payment records. Include PDFs or event copies exported to external systems in the applicable retention process. Backups and retirement exports may contain personal information and payment linkage. Limit access, encrypt stored copies and apply the agreed expiry and deletion procedures.

Deleting a customer or store view can cascade through RFQ requests and dependent rows. A verified guest identity can survive a customer claim or later account deletion. Scheduled guest verification cleanup removes expired challenges and throttle records. Magento orders and payment records have their own lifecycle and can retain quote provenance after the source request is deleted. Preserve order and settlement history under the store's policy. Review data deletion on a restored copy and verify the expected cascades and surviving records before applying the procedure to the installation.

## Read-only lifecycle check

Run the check as a Magento CLI operator on an installed Magento database. Use the path from the package in Composer's `vendor` directory or an equivalent module checkout. Use the script from the schema version you are verifying.

```bash
RFQ_LIFECYCLE_CHECK=1 php vendor/kramkit/module-request-quote/Test/Integration/lifecycle.php "$PWD" all
RFQ_LIFECYCLE_CHECK=1 php vendor/kramkit/module-request-quote/Test/Integration/lifecycle.php "$PWD" 2
RFQ_LIFECYCLE_CHECK=1 php vendor/kramkit/module-request-quote/Test/Integration/lifecycle.php "$PWD" all 1 100000
```

Use `all` before retirement or schema restoration. A numeric store view only includes records with that store recorded on the source or on their surviving request. Rows with no recoverable store attribution can appear only in the all-store run. The optional inclusive ID bounds apply to each query's source entity key, which is the request, order or Magento cart ID. Use adjacent ranges when a data check reaches its query limit on a large installation. Schema coverage applies to the entire installation on every run. The check supports Magento table prefixes and the module's required shared default, checkout and sales database connection.

The script compares installed table engines, column definitions, declared keys and foreign key deletion rules against the module schema. It checks revision gaps and references, notification and reminder schedules, reciprocal order links, Stripe payment linkage and active RFQ checkout carts. `ISSUE` counts require investigation. `RETAIN` counts show work or history to account for during a change, including orders that retain a quote reference after the request was deleted. Historical reminder and approval records can refer to earlier request revisions. Counts above 1,000 appear as `1000+`.

The database checks use one read-only consistent snapshot with a five-second execution limit per query on MySQL or MariaDB. Output contains aggregate counts and schema objects only. It never sends mail, contacts Stripe or changes data. The check covers the installed structure and local links. Use Magento's schema status, operational checks and controlled workflow tests to confirm the completed deployment.

| Exit | Meaning |
| --- | --- |
| `0` | Schema and data checks completed with no integrity findings. Review any `RETAIN` counts before retirement. |
| `1` | Schema or data findings require investigation. An incompatible schema prevents the data checks from starting. |
| `2` | The check could not finish or the invocation was invalid. Check the Magento root, opt-in, database access and selected scope. If a record check timed out, retry with a smaller inclusive ID range. |
