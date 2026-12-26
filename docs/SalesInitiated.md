# Start a customer offer from Magento Admin

Use this workflow after a customer calls or emails a purchase list. The customer needs a confirmed account registered on the website of the selected store view. Sales cannot create an account or place an order from this screen.

## Enable access

1. In **Stores → Configuration → Sales → Request a Quote**, enable **Enable Quote Requests** and **Allow Sales to Initiate Offers** for the intended store view. Sales initiation is off by default.
2. Give the sales role **View Quote Requests**, **Send and Decline Offers**, **Initiate Customer Offers** and **All Customers**. Review the scope of the Magento customer permission before granting it.
3. Configure **Email Updates** and Magento cron if customers should receive a notification. With email disabled, published offers are still available under **My Quote Requests**.

## Large product lists

Paste up to 100 distinct simple SKUs. A multi-line sheet of standalone products uses one temporary cart to check the full selection. Magento reads current customer and catalog data again on publication. Inventory checks still run for each product. If an item needs configuration, have the buyer select the variant or required options on its product page. See [local performance measurements](ReleaseChecks.md#large-sales-offers).

## Review and publish

From **Sales → Operations → Quote Requests**, choose **Create Offer**. Select the store view, enter the exact customer email and choose a validity period from 1 to 90 days. Paste rows with SKU, quantity and unit price in the displayed base currency. For example, the following two products have a combined subtotal of 186.

```csv
BOLT-10,3,12.00
TOOL-10,2,75.00
```

Use commas or tabs and a decimal point. Include each SKU once, with no header. The form accepts up to 100 simple or virtual products with no required selections. For configurable products or custom selections, ask the buyer to add the chosen products from the storefront. Pricing and product eligibility rules still apply. If margin control is active, each line and the subtotal must meet the minimum and have verifiable costs. The initial offer cannot use an exception.

Choose **Review Offer**. Verify the customer name, account number, email, store, currency, terms and extended prices. **Edit Offer** returns to the form. Each administrator session holds one preview for up to 15 minutes. Preparing another preview replaces it. A preview does not reserve stock, appear in the inbox or send a notification.

Choose **Publish Offer** to make the reviewed terms available to the customer. Magento checks the recipient, product selection, quantity, current margin and permissions again. A changed record can require another review. The validity period starts on publication. The daily limit applies separately to new sales offers for each customer and store view. A sales offer leaves the buyer’s own submission allowance intact.

For multi-line offers of simple or virtual products without options, Magento reads each stock value once per service, SKU and stock while checking a temporary cart. Each preview and publication uses a separate set of reads. A change in available inventory can block publication even if the customer and prices are unchanged. See the [100-line check](Verification.md#test-a-100-line-sales-offer).

## After publication

The history begins with a seller offer at version 1. The initiating administrator owns the request and can find it under **Assigned to Me**. Use the regular sales handoff to reassign it. Integrations should accept an initial `offer` event. A buyer can ask for changes, decline or go through the standard confirmation process. The active cart stays separate. The order total can include shipping and tax. A claim or a customer submission is unnecessary for this account-bound workflow.

Sales-initiated offers contribute to outcome reporting. The [reply report](Performance.md) starts its clock when the customer submits a counteroffer. Turning off initiation prevents new seller-created offers and leaves existing negotiations available under the usual store settings.
