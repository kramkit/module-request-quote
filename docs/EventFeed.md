# Quote events for ERP integrations

A seller can initiate an offer for a registered customer. In that case the first event is a seller `offer` at version 1. Consumers must accept both this sequence and a buyer `submit` at version 1.

Use this optional read-only REST feed to synchronize the negotiation timeline and pick up Magento order references. An external connector polls Magento. The module makes no outbound ERP calls and keeps no ERP credentials.

See the [reference importer](ErpImport.md) for durable page checkpoints, replay and a SQLite copy of current request and order references. Submitting or rejecting a private margin review emits no event. Approval creates a normal seller offer.

## Access

1. Enable quote requests for the store view. In **Stores → Configuration → Sales → Request a Quote → Quote Negotiation**, turn on **Allow Quote Event Export via REST** for that view. Export starts disabled. Check inherited values for other store views.
2. Grant **Sales → Operations → Read Quote Events via REST** to the intended Magento integration. Use an authorized Magento integration or administrator over HTTPS. A buyer token and the storefront session cannot read this feed. This permission covers all active store views where export and quote requests are enabled.
3. Request `GET /rest/<store-code>/V1/kramkit/quote-events`. Use the explicit store code. A response contains `items` and, when more records exist, `next_after`.

## Read one window

Choose a fixed interval in the past. Use integer Unix seconds for the inclusive `from` and exclusive `until` values. A window must span at most 31 days. The `limit` is 1–200 and defaults to 100. For example, the following request reads one day.

```http
GET /rest/default/V1/kramkit/quote-events?from=1767225600&until=1767312000&limit=100
```

For each subsequent page pass the returned `next_after` as the `after` parameter with the same store, start and end. Stop on a missing or null continuation. The order is ascending by UTC time, request ID and revision. The service checks permissions and store scope on every call.

An order event in the returned array can look like this.

```json
{
  "event_id": "1-42-6",
  "store_id": 1,
  "request_id": 42,
  "version": 6,
  "occurred_at": "2026-01-01 11:45:50",
  "actor_type": "buyer",
  "action": "order",
  "currency": "EUR",
  "subtotal": "170.0000",
  "order_id": 84,
  "order_increment_id": "000000084",
  "accepted_version": 5
}
```

An `offer` includes the proposed merchandise subtotal and UTC expiry. An `order` includes the negotiated merchandise subtotal and the order references. Treat amounts as decimal strings. The accepted revision identifies the acceptance event. A buyer confirming a live offer can produce both `accept` and `order` in the same second. Trigger fulfillment only after checking the Magento order, payment and fulfillment state through the appropriate sales integration. A manual acceptance has no automatic order.

## Retry and reconciliation

- Upsert events using the Magento installation identity and `event_id`. The same event has the same ID when a page or window is replayed. Keep the last successfully persisted cursor and window together.
- Allow time for in-flight transactions to commit. Re-read overlapping recent windows and periodically reconcile older intervals. A late commit can appear behind a previous cursor. Advance the checkpoint after durable processing of the entire window.
- The feed reflects retained request history. It includes submission, offer, counter, decline, cancellation, acceptance and order events. Expiry is derived from the offer deadline. Payment updates, refunds, deletion records, handoffs and private drafts are outside this feed.
- Messages, contact details, line feedback, costs, full payment data and actor IDs are excluded. Restrict access to exported commercial amounts and identifiers. Define retention in the destination system separately.
