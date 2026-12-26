# Stripe Checkout for quote orders

The optional card method is available only on the separate quote checkout after account authentication. The module uses a hosted card page. Magento creates the order before requesting a Checkout Session. The buyer enters card details on Stripe.

## Set up a test store

1. The module uses the [card allowlist for Stripe Checkout](https://docs.stripe.com/changelog/endive/2026-09-30/remove-payment-method-types-checkout-sessions). From the Magento root run `composer require 'stripe/stripe-php:^24.0'`. Deploy the reviewed Composer lock file with the installation. Recompile Magento after installing the package. Stores using offline payments can omit the SDK.
2. Enable quote requests and conversion in **Stores → Configuration → Sales → Request a Quote**. Configure a secure storefront base URL, saved buyer addresses, shipping for physical products and Magento cron. Keep an offline payment option available while testing.
3. Create a test webhook endpoint for the store view. Append `requestquote/payment/webhook/` to the store's secure base URL, including its store code if applicable. Subscribe to `checkout.session.completed` and `checkout.session.expired`. Route each endpoint to the correct store without a redirect. Preserve the raw POST body and the `Stripe-Signature` header. Synchronize the server clock.
4. In **Stripe Checkout for Quote Orders**, keep **Test Mode** set to **Yes**. Enter the test account secret key and that endpoint's signing secret in their respective encrypted fields. Enable **Hosted Card Payments**. Save and clean the configuration cache. Keep secrets, raw webhook bodies and payment URLs out of logs and version control.
5. Confirm the store can retrieve the configured account with charges enabled. Submit a new offer as a synthetic customer. Choose **Card via Stripe Checkout**, update the checkout and confirm the total. Test success, cancellation of the redirect, authentication challenges, decline, retries and session expiry before using live credentials.

The [Checkout Session API](https://docs.stripe.com/api/checkout/sessions/create), [webhook signature guide](https://docs.stripe.com/webhooks/signature) and [idempotency reference](https://docs.stripe.com/api/idempotent_requests) describe the provider contracts. Use the [local integration tests](Verification.md) for repeatable fault scenarios. They simulate Stripe transport and cannot validate your Stripe account, public endpoint or card authentication.

## Buyer return

New Checkout Sessions send successful payments to the authenticated request page with a refresh marker. Cancellation uses the ordinary request URL. The marker is a display hint only. It contains no payment credential or session ID. The page checks request ownership and reads Magento's payment record. It never accepts a payment result from the URL.

If confirmation is still pending, the browser can refresh after two seconds and once more after four seconds. **Check Payment Status** submits the normal protected buyer action without redirecting to Stripe. A separate **Check or Continue Payment** action can resume an open session. A settled payment displays **Payment received**. Returning to an expired or reviewed payment displays its recorded state. Existing Stripe sessions retain their original return URLs.

## Verify a real Stripe sandbox

Use a disposable Magento installation and database with Magento Inventory Management, local mail capture and disconnected fulfillment integrations. Prepare two fresh offers for a buyer at `example.test`, each for one stocked simple physical SKU with a whole quantity. Stop Magento cron while running the checks. Configure a Stripe test secret key for the store and confirm its account ID in Stripe. A claimable Stripe CLI sandbox uses its dedicated test key. Enter keys and signing secrets only in the encrypted store configuration.

From the disposable Magento root, replace the account ID, database name and request IDs with your test values. These commands commit test orders and reserve stock.

```sh
export RFQ_TEST_DB=example_test_db RFQ_PLACE_TEST_ORDER=1 RFQ_TEST_STRIPE_ACCOUNT=acct_example
probe=app/code/KramKit/RequestQuote/Test/Integration/stripe-sandbox.php
php "$probe" "$PWD" 43 expire
php "$probe" "$PWD" 44 start-paid
```

1. Run `expire` with webhook delivery paused to exercise the operator recheck. It creates and resumes a real Stripe test Checkout Session, expires it through Stripe, and verifies Magento cancellation, zero invoices and the compensating inventory reservation. To test delivery instead, run `expire-webhook` on a fresh offer with `checkout.session.expired` forwarding enabled. The check waits up to 20 seconds for Magento to record the expiration. Confirm the HTTP response in Stripe. If the check fails, the script attempts separate cleanup.
2. Before `start-paid`, enable the test webhook endpoint or use a Stripe CLI listener from the same sandbox to forward `checkout.session.completed` to the store's webhook URL. Use the signing secret issued for that destination. Open **Check or Continue Payment** as the test buyer and complete Stripe Checkout using a [Stripe test card](https://docs.stripe.com/testing#cards). Keep the hosted payment link private. Wait for the event before using **Check or Continue Payment** again or running an operator recheck.
3. Confirm a successful delivery of the same `checkout.session.completed` event in the test Dashboard or the CLI forwarder's HTTP status. Run `php "$probe" "$PWD" 44 verify-paid` to verify that Magento already recorded a matching payment, one capture and one paid invoice. Redeliver the genuine event if supported and repeat `verify-paid` to check that the invoice and capture counts stay at one.

### Verify a decline and a delivery outage

Use a disposable Stripe sandbox, a synthetic buyer and a fresh offer for each scenario. Prepare the test environment as above. Only simulate service failure on the dedicated test destination. Preserve the signing secret and keep the rest of the storefront private.

1. Start the paid check and open Checkout. Use Stripe's [generic decline test card](https://docs.stripe.com/testing#declined-payments). Record the visible decline and verify the failed PaymentIntent in the sandbox before retrying. Run the following read-only check with the request ID of the new offer.

   ```sh
   php "$probe" "$PWD" 45 verify-open
   ```

   The session must be open and unpaid. Magento must have one original stock reservation, a pending order and no invoice or capture. This command checks the state. A provider failure event is also required to prove the decline.

2. Make the dedicated test gateway respond with HTTP 503 on signed test completion events. Retry a successful test card in the same Checkout. Verify the pending status on return. Leave the buyer status button untouched and keep scheduled reconciliation paused during this observation.

   ```sh
   php "$probe" "$PWD" 45 verify-undelivered
   ```

   This checks that Stripe reports paid while Magento retains the original unpaid order and reservation. Check the delivery log for a failed attempt. An eventual successful delivery can close this observation window.

3. For payment recovery during an outage, keep the destination unavailable. At the recorded due time run the isolated payment reconciliation job. Verify the result with `verify-paid`. Restore delivery and redeliver the same event. Check for a successful HTTP response and rerun `verify-paid`. Capture and invoice counts must remain at one.
4. For automatic redelivery, repeat with another offer. Restore delivery after the first failed attempt and leave the job paused. Wait for a successful retry of the same event before running `verify-paid`. Record the delay. A manual resend cannot establish an automatic retry.

### Check public delivery and 3D Secure

Use a separate HTTPS webhook destination in the test account. Allow only the webhook POST route through the staging gateway. Preserve the exact body and Stripe signature header. Verify that the public destination points at the correct store and uses its own signing secret. Run these checks without a CLI forwarder or a concurrent reconciliation job.

- Start a fresh paid test and select a [Stripe challenge test card](https://docs.stripe.com/testing#regulatory-cards). While authentication is pending, verify that the order has no paid amount, invoice or capture. Complete the simulated challenge. Match the provider authentication result, currency, amount and event ID with the delivery record and run the paid check.
- Resend that same event from the provider. Confirm another HTTP 200 and rerun the paid check. There must still be exactly one paid invoice and one capture.
- On a new test order, fail authentication. Verify that no funds were received and no invoice was created. Expire the still-open unpaid session and allow the expiration webhook to cancel the order. Confirm the stock adjustment. A failed authentication alone leaves the session available for retry.
- After all test sessions settle, remove a temporary destination and its test credentials. Check the [staging evidence](StagingChecks.md#stripe-sandbox) for the measured scope.

If webhook delivery is unavailable, run `php "$probe" "$PWD" 44 reconcile-paid` after completing payment in Stripe Checkout. It verifies settlement via an operator recheck. Record webhook delivery as unverified.

For an interrupted or abandoned unpaid attempt, run `php "$probe" "$PWD" REQUEST_ID cleanup` against the same database and test account. Keep the database until the provider state and local settlement are verified. If the session is missing and Magento has flagged it for review, recover it through the genuine signed event before attempting cleanup again. Dispose of the isolated installation after verification.

## What is eligible

- Card payment supports EUR, USD, GBP, CAD, AUD, NZD, CHF, PLN, SEK, DKK and NOK in the store base currency. The module accepts totals from 1.00 to 999999.99 representable in whole cents. The account and card must also support the transaction.
- Use whole quantities for physical items. Magento 2.4.9 uses integer quantities in its order completion check. The module hides card payment for fractional physical quantities to avoid premature completion after invoicing.
- Stripe receives a single line for the reviewed Magento grand total, including shipping and tax. A random reference binds it to the order. No product options, negotiation notes, buyer targets or margin data are sent as line details. Use the standard Stripe Checkout domain. New Checkout Sessions request card payments in the agreed order currency and disable Stripe Adaptive Pricing for that session. Existing sessions keep their original settings.

## Payment recovery

| Situation | Expected behavior and response |
| --- | --- |
| Buyer closes the page or returns without paying | The order remains pending. Open **My Quote Requests** and choose **Check or Continue Payment**. The original order and session are reused. |
| Valid notification or scheduled check | Magento retrieves the current session from Stripe. It checks mode, reference, session identity, currency, amount and payment status. A signed event triggers this check. A return URL never settles the order. |
| Confirmed paid session | Magento records one capture and paid invoice. Verify the payment intent and invoice before shipping. A repeated event leaves the paid order unchanged. |
| Confirmed expired and unpaid session | Magento cancels the order and releases the reservation. The offer stays linked to that order. A new purchase needs a new request. |
| Missing delivery or temporary connection error | The default cron group runs `kramkit_rfq_reconcile_payments` every five minutes for up to 20 due orders. The job stops starting checks after 45 seconds. A provider call in progress can take longer. Remaining orders stay due for the next run. An open session is rechecked after five minutes. A transient error postpones the next scheduled attempt by 15 minutes. |
| Uncertain amount, configuration or state | The Admin request shows a review warning. Check the provider account, mode, session, reference, amount and payment intent. Leave fulfillment on hold. After correcting configuration, use the operator recheck or allow a signed event or scheduled recheck to reconcile. Review cases with a recorded session are scheduled again after six hours. |

If initial session creation has no recorded response, the module can repeat creation with the original idempotency key and credentials for up to 23 hours after registration. A payment in review with a missing session ID waits for a signed Stripe event. Magento retrieves the session and verifies its identity, mode, order reference, currency and amount before proceeding. Never place a replacement order until the original payment status is known. If reconciliation cannot establish a match, escalate to the payment operator with the order and session references.

### Operator recheck

From the Magento root, use exactly one selector. `--order-id` takes the Magento order entity ID. `--request-id` takes the quote request ID. By default, the command displays the local payment state and whether Magento has recorded a Stripe session ID.

```bash
bin/magento kramkit:request-quote:payment:recheck --order-id=123
bin/magento kramkit:request-quote:payment:recheck --request-id=456 --reconcile
```

With `--reconcile`, Magento retrieves the recorded session using the order's store configuration and runs the same checks used for scheduled and webhook reconciliation. Verified payment can issue an invoice. Verified unpaid expiration can cancel the order and release its stock. An open session remains payable. A checking session stays protected while Magento waits for a definitive result. If a session is missing, check signed webhook delivery. If a recheck is already running, inspect the payment again after it finishes.

If a customer account is deleted, Magento retains the order and its original request and revision identifiers. The operator command can still find the payment using either identifier above. It checks the order and store against the payment, and accepts a missing negotiation only when the order has also lost its customer link. This does not restore buyer access to the deleted request. Resolve payments before retiring a store view.

| Exit code | Meaning |
| --- | --- |
| `0` | Local inspection succeeded, the payment was already settled, or Stripe verified an open, checking, paid or expired state. |
| `1` | The payment was missing, reconciliation was busy or could not complete, or the payment still requires follow-up. |
| `2` | The selector is missing or invalid, or more than one ID was supplied. |

Read the [order safeguards](HostedOrderSafety.md). Keep the SDK, account, keys, secure base URL, mode, webhook and cron available for existing orders until reconciliation finishes. Reconcile test orders before switching environments. Refunds and disputes require separate provider and Magento procedures. This build does not automate them.
