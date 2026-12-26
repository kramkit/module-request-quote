# Gross margin control

Open **Stores → Configuration → Sales → Request a Quote → Gross Margin Control**. Set **Check Gross Margin** to **Yes** for the intended store view and enter a minimum from 0 to 100 percent with up to four decimal places. The feature starts disabled. The store view of the request determines which setting applies.

Assign **View Quote Requests** and **View Quote Costs and Gross Margins** to staff who should see costs and margins. Publishing an offer also requires **Send and Decline Offers**. Grant **Publish Gross Margin Exceptions** separately to staff who can authorize an offer below the store minimum.

Edit the offer prices and select **Preview Gross Margin**. The preview reads current catalog costs and shows unit cost, extended cost, offer amount, gross profit and margin for each line and for the whole offer. Saving and previewing a draft keeps it private, including when its prices fall below the minimum. Publishing recalculates the results with the latest costs. An offer at the minimum passes. Gross margin is gross profit divided by offer revenue, expressed as a percentage. The check uses the published line totals and full catalog cost precision. Revenue and costs exclude tax, shipping and payment fees.

Supply the Magento **Cost** value for each product. On configurable products, set it on the selected simple or virtual variant. A saved zero is a known cost. Missing, negative or invalid costs block publication. The offer currency must be the store base currency. A website with a different base currency requires costs explicitly set in its scope. Lines with selected custom product options are unavailable for margin control because Magento does not store a cost for those options.

With independent review off, an authorized staff member can enter a **Private Margin Exception Reason** and select **Publish with Margin Exception** to publish a below-minimum offer. An exception requires verifiable costs for every line. The request retains the administrator, offer version, UTC timestamp, reason, minimum and calculated margin details from the time it was published. Staff with margin viewing permission can see the exception history on the Admin request page. Costs, margin details and exception reasons stay in Admin and the private audit data.

## Independent review

Use this optional policy when a second employee must authorize an exception before a buyer sees it.

1. In **Gross Margin Control**, enable **Check Gross Margin**, set the minimum, then set **Require a Second Person for Margin Exceptions** to **Yes** for the intended store view.
2. Grant the submitting role **View Quote Requests**, **Send and Decline Offers** and **View Quote Costs and Gross Margins**. Grant the reviewing role those permissions plus **Publish Gross Margin Exceptions**. Use separate administrator accounts. The submitter cannot decide their submission even with all permissions.
3. Prepare complete prices, an expiry of 1–90 days and the customer message. Enter a **Private Margin Exception Reason** and select **Submit for Margin Review**. Prices meeting the floor can be published directly. Missing costs always block submission.
4. A different administrator opens **Sales → Operations → Quote Requests → Pending Margin Reviews** and selects the request. Read the submitted prices, quantities, costs, margins, message and private reason in **Private Margin Reviews**. The editable form elsewhere on the page is separate.
5. **Approve and Publish Offer** immediately sends the reviewed proposal into buyer history. Its validity starts at publication. **Reject Exception** requires a private note, keeps the draft editable and leaves the buyer's request open. Neither choice places an order.

A submission saves a new staff draft revision. Any subsequent save, discard, resubmission or request version change invalidates that review. The queue joins pending reviews to the current request and draft. Older pending records remain in the audit and appear as superseded. A preview alone does not replace a submission.

The server reads the submitted terms from storage, rechecks permissions, locks the request and draft, and recalculates catalog costs, line amounts and the minimum. If the evidence has changed, review the draft again and submit new terms. Rejection remains possible without valid cost data. The decision, approved margin audit and buyer-visible offer are committed together.

The request page shows up to 20 recent review records to users with margin visibility. Reasons and reviewer notes stay private. The store retains submitted proposals and margin snapshots until their request is deleted. Include these records in the store's retention review. Disabling the policy restores direct overrides for authorized roles. Review pending submissions and role assignments before changing the policy.
