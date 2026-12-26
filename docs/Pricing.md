# Sales pricing and reply previews

Open a request under **Sales → Operations → Quote Requests**. Staff with permission to send offers can edit prices, expiry and the customer message. Review previewed values in the offer form, then choose **Save Staff Draft** or **Publish Offer**. Drafts are shared with authorized sales staff. Saving a draft and previewing a proposal both keep the offer private.

## Buyer prices and notes

**Preview Buyer Target Prices** copies the unit prices from the original request. **Preview Counter Prices** copies unit prices from the current buyer counteroffer. Both actions leave prices alone on lines without a value in the selected source. The current counteroffer appears beside the original buyer targets and notes. Negotiation History keeps the prices and notes from earlier counteroffers by revision.

**Preview Percentage Change** applies the entered increase or decrease to existing prices. Blank prices stay blank.

## Minimum gross margin prices

Enable [gross margin control](Margin.md) for the request's store view. Staff need **View Quote Requests**, **Send and Decline Offers**, and **View Quote Costs and Gross Margins** to use **Preview Minimum Margin Prices**. Every line must have a verifiable catalog cost in the store base currency.

The preview fills blank prices and raises lower prices to the smallest eligible unit prices that meet the configured floor. A higher price stays as entered when it meets the floor and the store's price precision. When the store converts quotes to orders, unit prices and rounded line totals must be in whole cents. The preview may raise prices further to satisfy both conditions, especially for fractional quantities. In manual agreement mode, prices and line totals can have four decimal places. The preview rejects offers when the floor and supported price range cannot both be met. A 100 percent floor requires a known zero cost on every line.

The **Before Preview** column shows the prior values. **Preview Gross Margin** shows the cost, gross profit and margin for review. Publishing checks the latest catalog costs and the store's rules again.

## Reusable sales replies

In **Stores → Configuration → Sales → Request a Quote → Sales Reply Templates**, enter up to three messages. Configure them at the default, website or store-view scope. A store view can inherit a message or leave its own field blank to remove it from the menu. The first line identifies each template in the offer form and is part of the message.

Select a **Reply Template** and choose **Preview Reply Template** to fill an empty **Message to Customer** field. To keep text already in the field, select **Append to message** before previewing. The message and template together can contain up to 2,000 characters. Templates are copied as plain text, with no substitution of customer or request details. Review and edit the message before publishing.
