# GraphQL for buyer quote requests

Send requests to Magento's `/graphql` endpoint with a valid Magento customer token in the `Authorization: Bearer <customer-token>` header. Every quote query and mutation requires this header, including requests from a browser with an active Magento storefront session. Select the storefront with the `Store: <store-view-code>` header. Magento provides the verified customer and store scope. Each request belongs to the store view where it was submitted.

The `origin` field can be `cart`, `list`, `guest` or `sales`. A sales-initiated quote starts with an `offer` at version 1. Use the returned version and available actions. A customer app can read and respond to these offers but cannot publish them. The [Admin workflow](SalesInitiated.md) requires separate staff permissions.

## List and read

Use `kramkitQuoteRequests` to list current quote statuses. The first page is returned when `page` is omitted. Read an individual request with `kramkitQuoteRequest` for its lines and negotiation history. Missing requests and requests outside the current buyer's store scope return the same error.

```graphql
query MyQuoteRequests($id: Int!) {
  kramkitQuoteRequests(page: 1) {
    total
    page
    page_size
    items { request_id status updated_at }
  }
  kramkitQuoteRequest(request_id: $id) {
    request_id origin status version currency subtotal expires_at available_actions
    items { item_id sku name options qty unit_price row_total }
    history { version action message created_at subtotal expires_at counter_lines { item_id unit_price note } }
  }
}
```

Amounts and quantities are decimal strings. Timestamps are in UTC.

## Preview and submit the current cart

Create or update the customer's Magento cart through the normal Magento cart API. Read `kramkitQuoteCartPreview { currency fingerprint items { sku name options qty } }` and display the result to the buyer. When they submit the request, provide the fingerprint and a newly generated lowercase hexadecimal idempotency key of 32 characters. Preserve the key for retries of the same submission. If the cart changed, request a fresh preview and confirm the revised cart before submitting it.

```graphql
mutation SubmitQuote($input: KramKitQuoteSubmissionInput!) {
  kramkitSubmitQuoteRequest(input: $input) {
    request_id
    status
    version
  }
}
```

Supply the fingerprint and a new key in the mutation variables.

```json
{
  "input": {
    "fingerprint": "<fingerprint from kramkitQuoteCartPreview>",
    "idempotency_key": "1c8c2de22ce14b6284a332756817530c",
    "message": "Please share lead times for these quantities."
  }
}
```

## Negotiate

Call `kramkitRespondToQuoteRequest` with the current `request_id` and `version`. Choose `COUNTER`, `DECLINE`, or `CANCEL` from the returned `available_actions`. A counteroffer requires a message or line feedback. Only `COUNTER` accepts `counter_lines`. Supply each request `item_id` once, with a decimal-string `unit_price`, a `note`, or both. A response can contain up to 100 lines, with notes limited to 500 characters. Refresh the quote after a stale version error. Use the Magento storefront to accept an offer, claim guest requests or review quote checkout.

```graphql
mutation CounterOffer($id: Int!, $version: Int!) {
  kramkitRespondToQuoteRequest(input: {
    request_id: $id
    version: $version
    action: COUNTER
    counter_lines: [
      { item_id: 15, unit_price: "9.2500", note: "For the requested quantity" }
      { item_id: 16, note: "Could this ship earlier?" }
    ]
  }) {
    request_id
    status
    version
  }
}
```

The returned history includes `counter_lines { item_id unit_price note }` for each revision. Request item IDs are available in details. Cart preview items do not yet have them.
