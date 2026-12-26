# Hosted card order safeguards

A quote order paid through Stripe Checkout stays pending until Magento confirms payment or expiration with Stripe. While payment is pending or under review, Magento blocks order edits, invoicing, shipping, holds and cancellation. These checks also apply to the corresponding Sales API operations. Ordinary orders and quote orders using offline payment methods use Magento's usual controls.

Use the quote request page to continue or check an active payment. Stripe confirmation lets Magento record the payment and invoice it. Once payment is recorded, physical items can be shipped using the normal sales workflow. Confirmed unpaid expiration lets Magento cancel the order and release the order's reserved stock. If the payment requires manual review, check the Stripe session and transaction before taking any fulfillment or financial action.

An operator with Magento CLI access can [inspect a hosted payment and recheck its recorded Stripe session](Stripe.md#operator-recheck). Magento serializes reconciliation for each order across operator requests, shoppers, webhooks and cron. An order in review without a recorded session can recover through a signed Stripe event and a matching response from Stripe.
