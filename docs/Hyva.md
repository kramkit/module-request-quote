# Hyvä storefront

The module includes layouts for Hyvä's product page and shared catalog item renderer. They use standard POST submit buttons and the existing quote-list endpoint. These controls work without jQuery, RequireJS, inline script or an Alpine component. Product selections and quantity remain part of the native product form, and browser form validation applies. Magento also validates products and options on the server.

For a simple or virtual product without custom options, the category or search result button submits its existing product form to the quote list. Configurable products and products with options link to their product page so the buyer can select options. The shopping cart and customer account use the module's standard links and forms. The customer and guest forms combine Magento action classes with Hyvä's `btn`, `btn-primary` and `btn-secondary` classes. Keep those button styles in custom theme builds. Feature availability and sign-in requirements are the same as on other storefront themes.

Hyvä renders `catalog_list_item` on category, search, and advanced search pages. Themes that replace its item template must render the `addto` child container inside the product form for these buttons to appear. Custom product templates must retain `product.info.addtocart`, `product_addtocart_form`, and the form-associated product option inputs. Unsaleable product cards link to the product page because those cards have no product form.

Version 1.0 was tested with Hyvä Default and Default CSP 1.5.7. The module uses its own quote review and payment pages. Hyvä Checkout integration is outside the tested scope. After choosing options, activate **Add to Quote List** explicitly. Pressing Enter in a product form can activate its primary **Add to Cart** button.

Before launch, test the active theme and CSP configuration with a signed-in customer. Add a simple product from category and search, choose a configurable variant and custom options on its product page, confirm invalid required selections are rejected, copy a cart to the quote list, and open both customer account links. Confirm the cart remains unchanged after quote actions. Check any theme-specific product renderer overrides and guest behavior separately.

The buyer and verified guest history templates use version-specific links for [proposal PDFs](ProposalPdf.md) and printable HTML. On customized themes retain the request history, the buyer stylesheet, ordinary links and visible keyboard focus. Verify both portals with a large order and check the guest's access again after signing out.
