# Quote reminders

In **Stores → Configuration → Sales → Request a Quote → Automatic Reminders**, enable reminders for the intended store view. This setting starts disabled and is independent of **Email Updates**. Configure the Sales Representative email address, cron and outgoing mail. Use local mail capture for evaluation.

| Setting | When a reminder becomes eligible |
| --- | --- |
| Hours Before Offer Expiry | An active offer enters its final reminder window. Expired offers are excluded. |
| Hours Waiting for Sales | A request or buyer counter has been waiting for the seller for the selected duration. |

Both values accept 1–720 hours and default to 24. The job `kramkit_requestquote_send_reminders` runs every minute. Each run checks up to 100 candidates and starts up to 20 deliveries across store views. It rotates through store views, quote statuses and retries. It stops starting new work after 45 seconds. An ongoing mail transport call uses its configured timeout. Sales follow-ups go to the store's sales email address. Messages include the request number and revision. Buyer links require an account or guest verification.

Buyers can change their reminder preference in **My Quote Requests** or the verified guest portal. Guest reminders require guest access to remain enabled. When a guest who opted out claims requests, the opt-out carries over to the account in that store view. A claim never enables reminders. The buyer can turn them on again explicitly.

Each revision has at most one reminder record per audience. Cron records the reservation and verifies the current revision, status, settings, preference and deadline before dispatch. Request edits and preference changes can complete during an ongoing dispatch and apply to later sends. Failed attempts become eligible for retry after five and fifteen minutes, up to three attempts in total while still eligible. An interruption can leave a record in `sending`. Check the mail transport before manual recovery. An external transport can accept a message and then report an error, so a retry can still deliver a duplicate.

When upgrading, cron recognizes reminder records already present for current revisions as it works through eligible requests. Historical sends remain deduplicated during this pass.
