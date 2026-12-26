# Customer REST API

Send requests over HTTPS with `Authorization: Bearer <customer-token>`. Use a Magento customer token for a customer registered on the requested store's website. Include the store view code in `/rest/<store-code>/V1`. Quote requests must be enabled in that view, and a request is available through the store view where it was created.

| Method | Path after `/rest/<store-code>/V1` | Result |
| --- | --- | --- |
| `GET` | `/kramkit/quote-requests/mine?page=1` | Current customer's request summaries and pagination fields |
| `GET` | `/kramkit/quote-requests/mine/{requestId}` | Request, current offer amounts, lines, history and available API actions |
| `GET` | `/kramkit/quote-requests/cart-preview` | Active cart's eligible line types, currency and fingerprint |
| `POST` | `/kramkit/quote-requests/mine` | Submit a request for the previewed cart and return its details |
| `POST` | `/kramkit/quote-requests/mine/{requestId}/respond` | Counter, decline or cancel and return the current request |

The `origin` field can be `cart`, `list`, `guest` or `sales`. A sales-initiated quote starts with an `offer` at version 1. Use the returned version and available actions. A customer app can read and respond to these offers but cannot publish them. The [Admin workflow](SalesInitiated.md) requires separate staff permissions.

To submit, first fetch the cart preview. Send its `fingerprint`, a new `idempotencyKey` made from 16 random bytes encoded as 32 lowercase hexadecimal characters, and an optional plain-text `message`. Magento reads item selections and quantities from the customer's active cart. A changed cart requires a new preview. Retry a lost response with the original key and identical body to retrieve the existing request. To submit a different request, generate a fresh key.

To respond, use the current `version` from the request and the appropriate action from `available_actions`. Send `version`, `action`, an optional `message` and optional `counter_lines` as JSON. A `counter` needs a message or at least one line with feedback. Line feedback is allowed only for `counter`. Use the `item_id` from the request details, and provide a decimal-string `unit_price`, a `note`, or both. At most 100 lines are allowed, each item may appear only once, and notes are limited to 500 characters. A version from an older response is rejected. Buyers accept offers and complete delivery, payment and order review through the storefront.

Amounts and quantities use decimal strings. Dates use UTC. The collection endpoint returns summary records in newest-update order, with 20 records per page. The details endpoint supplies the request lines and public negotiation history. Customer, guest and staff identity fields, unpublished proposals, internal notes, cost and margin records, and payment data stay outside the API contract.

Send this example body to `POST /rest/default/V1/kramkit/quote-requests/mine/12/respond`, using the IDs from the actual request.

```json
{
  "version": 3,
  "action": "counter",
  "counter_lines": [
    {"item_id": 15, "unit_price": "9.2500", "note": "For the requested quantity"},
    {"item_id": 16, "note": "Could this ship earlier?"}
  ]
}
```

The detail response exposes `item_id` on request items and a `counter_lines` list on each history entry. Each history line contains `item_id` and the supplied `unit_price` and/or `note`. Feedback belongs to that history revision. Cart preview lines do not yet have request item IDs.
