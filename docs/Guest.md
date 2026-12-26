# Verified guest quote requests

Enable guest requests for the intended store view with **Allow Verified Guest Requests** under **Stores → Configuration → Sales → Request a Quote**. Allow the **NOT LOGGED IN** customer group if the eligible-groups filter is enabled. Product and category eligibility and the daily request limit apply. Set the Magento General Contact sender for that view and enable storefront mail delivery before testing.

A shopper adds items to the regular Magento cart and opens **Guest Quote Requests** from the cart. After verifying the code sent to their email, they can preview and submit the cart as a quote request. Submission preserves the cart. The same page allows returning shoppers to verify and review existing requests with an empty cart. A guest can read offers and messages, send a counteroffer, decline an offer or cancel a request when its current status allows the action.

To accept an offer or review an order, sign in to a Magento account with the same email address. Open **Guest Quote Requests**, send a fresh code to the current account email and choose **Verify and Claim Requests**. This moves all matching unclaimed requests in the current store view into **My Quote Requests**, preserving prices, statuses and history. Confirm the offer and use the normal account quote checkout or the seller's manual follow-up. Claim requests separately in each store view where they were created. If the guest turned off [reminders](Reminders.md), claiming requests turns them off for the account in that store view.

Choose **Sign In to Claim and Accept the Offer** from the offered request. The sign-in action sets the current store's claim page as the login destination. A previous sign-in attempt for a different request should not redirect the buyer away from the claim form. Connecting the request still requires a fresh account verification code.

## Verification and privacy

- Email comparison uses a lowercased mailbox and an ASCII domain after international domain conversion. The mailbox must pass PHP email validation.
- Codes contain eight digits, expire after 10 minutes and are single-use. A challenge allows five attempts. A successfully delivered replacement code supersedes the previous code from that browser and store.
- The storefront limits sending to five attempts per normalized email and 20 attempts per IP in one-hour windows shared across store views and signed-in claim attempts. The response for any valid email is the same whether mail can be sent. Configure the trusted reverse proxy chain so Magento sees the shopper's actual IP.
- Guest access lasts 30 minutes in the verified browser session and store view. Use **Sign Out of Guest Requests** on a shared device. Account claim proof is bound separately to the active account, browser session and store view.
- Codes are sent only in storefront verification email. The database stores a keyed code hash and the short-lived challenge. Configure mail infrastructure and request logging to keep verification mail and POST bodies private. The scheduled verification cleanup removes expired challenges and rate buckets.
- Request review captures the store's cart items with their current options and currency. The supported product and option types match the signed-in cart request. A changed cart must be reviewed again. An unclaimed guest offer cannot be placed through the account checkout.

## Acceptance checks

Use a disposable Magento storefront and capture outbound email locally.

| Scenario | Expected result |
| --- | --- |
| Guest quote availability | Verify cart links and direct portal access with guest quoting enabled and disabled. Test a store with a restricted group and category. |
| Verification | Request a code without a cart, in a second browser, and in a second store. The code works only in the original browser and store. An expired, superseded or previously accepted code fails. After five wrong entries, request a new code. |
| Abuse limits | Request codes using a known account email and an unregistered address. Compare the storefront responses. Test independent email and IP limits across store views, including requests made simultaneously. |
| Cart snapshot | Capture simple, configurable and virtual lines with a neutral multilingual custom value. Check the currency, SKU, quantity and selections, then modify the native cart and make sure the previous preview is rejected. Resubmit the same accepted form and verify that it returns the original request. |
| Access | Verify a different email and try a known request ID. Attempt guest responses with a stale request revision and a missing form key. Refresh a cached or backed-up portal page after signing out and confirm no quote details can be fetched. |
| Claim | Sign in with another email, with the right email without a new code, and with a code from another account session. Only a fresh challenge for the matching account can transfer unclaimed requests. Change the account email before submitting its code and confirm no transfer. Verify another store, negotiation history, guest access after claim and ordinary customer checkout. |
