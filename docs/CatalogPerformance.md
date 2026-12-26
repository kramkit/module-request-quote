# Storefront quote actions

Use **Stores → Configuration → Sales → Request a Quote → Quote Negotiation** to manage quote actions at the store view scope. **Show Quote Actions on Product Listings** defaults to **Yes**. Set it to **No** to hide the listing actions on category pages, search and advanced-search results, and Hyvä product cards. The product page and shopping cart still offer their own quote actions when **Enable Quote Requests** is set to **Yes**.

After changing configuration from the CLI, clean the relevant caches before checking the storefront. For example, to turn off listing actions in a store view with code `en_us`:

```sh
bin/magento config:set --scope=stores --scope-code=en_us kramkit_requestquote/general/listing 0
bin/magento cache:clean config layout block_html full_page
```

Use `1` to re-enable the listing actions. If a CDN or reverse proxy caches the storefront, invalidate the affected store pages there as well.

Catalog quote actions use the current product or the item already supplied by Magento's list renderer. They render without loading a quote list, opening a customer session, or requesting another product. Listing buttons reuse the secure quote URL for the page. Turning off listing actions skips the quote templates and their per-product work. Turning off Request Quote removes its action blocks from the layout.

The listing block returns early for unsupported product types. On Luma the native data-post attribute uses single quotes and JSON with encoded HTML delimiters. Keep that attribute quoting when overriding the template. Magento still adds the current form key at submission. See [load and recovery results](LoadAndRecovery.md) for the 100-client measurements.

## Verify storefront behavior

1. In each supported theme, visit a category, keyword search, and advanced search where available. Include a simple product and a configurable product. With listing actions enabled, check that the simple product adds the correct item and the configurable product opens its product page for option selection.
2. Turn off listing actions in one store view and leave them enabled in a second store view. With warm full-page caches, verify that each store view shows its own setting. Open a product page and a nonempty cart in the first store view. Check that the product quote action and Copy Cart to Quote List both work. Check that the empty cart still offers access to the saved quote list.
3. Disable Request Quote and check that category, search, product and cart quote actions are hidden. Enable Request Quote again and toggle the guest option. Confirm that both the empty and nonempty cart show the guest portal link only when the guest option is enabled.
4. On the same catalog pages, check that subsequent anonymous requests still produce full-page cache hits. When measuring server render time, record cache misses and hits separately and compare the same store view, theme, products, search terms, and cart contents across runs.
