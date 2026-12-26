# Negotiating individual items

Open the current offer in **My Quote Requests** or the verified guest portal. Under **Suggest prices or changes by item**, enter a proposed unit price, a note, or both on any item. Check the SKU, variant and options before entering the price. Leave unchanged items blank. A message alone still works.

- Use a decimal point and up to eight whole digits and four decimal places. Proposed prices must be positive. The seller checks checkout precision when preparing a revised offer.
- A note can contain up to 500 characters. The general message can contain up to 2,000. Each of the request's 100 possible items can appear once.
- Select **Send Counteroffer**. This returns the request to sales. The previous offer remains visible in history and cannot be accepted after the response. Asking for a new amount never changes the cart, requested quantity, original target or seller price.
- After a validation error, the next matching page can restore bounded inputs in the same session for up to 15 minutes. Changing accounts or offer revisions prevents recovery. The form clears after one recovery.
- Staff can [preview counter prices](Pricing.md) and check margin before publishing. Previous feedback stays with its original revision. The buyer reviews and confirms the new offer before checkout.

For example, a seller offers three packs at EUR 12 and two tools at EUR 75. The buyer proposes EUR 9 and EUR 70. With respective unit costs of EUR 8 and EUR 52 and a 20% minimum gross margin, the seller previews EUR 10 and EUR 70. The revised merchandise subtotal is EUR 170. With EUR 7 shipping and no tax, the reviewed order total is EUR 177.

The [customer REST API](Api.md) and [GraphQL API](GraphQl.md) use the request item ID to identify each line. Separate selections of the same SKU have different IDs.
