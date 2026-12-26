define(['jquery', 'Magento_Catalog/product/view/validation'], function ($) {
    'use strict';

    return function (config, button) {
        var form = document.getElementById('product_addtocart_form');

        if (!form) {
            return;
        }

        button.disabled = false;
        button.addEventListener('click', function () {
            var quoteAction = document.createElement('input'),
                cartAction = form.getAttribute('action');

            if (!$(form).validation().validation('isValid')) {
                return;
            }

            quoteAction.type = 'hidden';
            quoteAction.name = 'quote_action';
            quoteAction.value = 'product';
            form.appendChild(quoteAction);
            form.setAttribute('action', button.getAttribute('data-quote-url'));
            try {
                // Use the configured product fields without triggering Magento's AJAX cart handler.
                HTMLFormElement.prototype.submit.call(form);
            } finally {
                form.setAttribute('action', cartAction);
                quoteAction.remove();
            }
        });
    };
});
