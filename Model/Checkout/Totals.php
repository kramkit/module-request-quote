<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;

/** Compare decimal amounts at each boundary where Magento or a totals collector can change them. */
class Totals
{
    public function quote(Quote $quote, array $request): array
    {
        $this->identity($quote, $request, (string)$quote->getQuoteCurrencyCode());
        $items = array_column($request['items'], null, 'item_id');
        foreach ($quote->getAllVisibleItems() as $line) {
            $lineId = (int)$line->getData('kramkit_rfq_item_id');
            $item = $items[$lineId] ?? null;
            if (!$item || $line->getHasError() || !$line->getNoDiscount()
                || (int)$line->getProductId() !== (int)$item['product_id'] || $line->getSku() !== $item['sku']
                || $this->amount($line->getQty()) !== $item['qty']
                || $this->amount($line->getCalculationPrice()) !== $item['unit_price']
                || $this->amount($line->getBaseCalculationPrice()) !== $item['unit_price']
                || $this->amount($line->getRowTotal()) !== $item['row_total']
                || $this->amount($line->getBaseRowTotal()) !== $item['row_total']
                || $this->amount($line->getDiscountAmount()) !== '0.0000'
                || $this->amount($line->getBaseDiscountAmount()) !== '0.0000'
            ) {
                throw $this->changed();
            }
            unset($items[$lineId]);
        }
        $address = $quote->isVirtual() ? $quote->getBillingAddress() : $quote->getShippingAddress();
        if ($items || $quote->getHasError() || $this->amount($address->getDiscountAmount()) !== '0.0000'
            || $this->amount($address->getBaseDiscountAmount()) !== '0.0000'
            || $this->amount($address->getShippingDiscountAmount()) !== '0.0000'
            || $this->amount($address->getBaseShippingDiscountAmount()) !== '0.0000'
        ) {
            throw $this->changed();
        }
        $totals = [
            'subtotal' => $this->amount($quote->getSubtotal()),
            'shipping' => $this->amount($address->getShippingAmount()),
            'tax' => $this->amount($address->getTaxAmount()),
            'grand_total' => $this->amount($quote->getGrandTotal()),
        ];
        $expected = bcadd(bcadd($request['subtotal'], $totals['shipping'], 4), $totals['tax'], 4);
        if ($totals['subtotal'] !== $request['subtotal'] || $totals['grand_total'] !== $expected
            || $this->amount($quote->getBaseGrandTotal()) !== $expected
            || $this->amount($quote->getBaseSubtotal()) !== $request['subtotal']
            || $this->amount($address->getBaseShippingAmount()) !== $totals['shipping']
            || $this->amount($address->getBaseTaxAmount()) !== $totals['tax']
            || bccomp($totals['tax'], '0', 4) < 0 || bccomp($totals['shipping'], '0', 4) < 0
        ) {
            throw $this->changed();
        }
        return $totals;
    }

    public function order(Order $order, Quote $quote, array $review): void
    {
        $request = $review['request'];
        $this->identity($order, $request, (string)$order->getOrderCurrencyCode());
        $choices = $review['choices'];
        $amounts = $review['totals'];
        if ((int)$order->getQuoteId() !== (int)$quote->getId()
            || (string)$order->getShippingMethod() !== $choices['shipping_method']
            || $order->getPayment()->getMethod() !== $choices['payment_method']
            || $this->amount($order->getDiscountAmount()) !== '0.0000'
            || $this->amount($order->getBaseDiscountAmount()) !== '0.0000'
            || $this->amount($order->getShippingDiscountAmount()) !== '0.0000'
            || $this->amount($order->getBaseShippingDiscountAmount()) !== '0.0000'
            || $this->amount($order->getSubtotal()) !== $amounts['subtotal']
            || $this->amount($order->getBaseSubtotal()) !== $amounts['subtotal']
            || $this->amount($order->getShippingAmount()) !== $amounts['shipping']
            || $this->amount($order->getBaseShippingAmount()) !== $amounts['shipping']
            || $this->amount($order->getTaxAmount()) !== $amounts['tax']
            || $this->amount($order->getBaseTaxAmount()) !== $amounts['tax']
            || $this->amount($order->getGrandTotal()) !== $amounts['grand_total']
            || $this->amount($order->getBaseGrandTotal()) !== $amounts['grand_total']
        ) {
            throw $this->changed();
        }
        $this->orderItems($order, $quote);
    }

    private function orderItems(Order $order, Quote $quote): void
    {
        $quotedItems = [];
        foreach ($quote->getAllItems() as $line) {
            $quotedItems[(int)$line->getId()] = $line;
        }
        $orderItems = $order->getItems();
        $persistedIds = [];
        foreach ($orderItems as $line) {
            if ($line->getItemId()) {
                $persistedIds[(int)$line->getItemId()] = (int)$line->getQuoteItemId();
            }
        }
        $seen = [];
        foreach ($orderItems as $line) {
            $id = (int)$line->getQuoteItemId();
            $quoted = $quotedItems[$id] ?? null;
            if (!$quoted || isset($seen[$id]) || $line->getSku() !== $quoted->getSku()
                || (int)$line->getProductId() !== (int)$quoted->getProductId()
                || $line->getProductType() !== $quoted->getProductType()
                || $this->amount($line->getDiscountAmount()) !== '0.0000'
                || $this->amount($line->getBaseDiscountAmount()) !== '0.0000'
            ) {
                throw $this->changed();
            }
            $seen[$id] = true;

            // Native conversion supplies a parent object before the database assigns an order item ID.
            $parentQuoteId = (int)$line->getParentItem()?->getQuoteItemId();
            if ($line->getParentItemId()) {
                $persistedParent = $persistedIds[(int)$line->getParentItemId()] ?? null;
                if (!$persistedParent || ($parentQuoteId && $parentQuoteId !== $persistedParent)) {
                    throw $this->changed();
                }
                $parentQuoteId = $persistedParent;
            }
            $parent = $quotedItems[$parentQuoteId] ?? null;
            if ($parentQuoteId !== (int)$quoted->getParentItemId() || ($parentQuoteId && !$parent)) {
                throw $this->changed();
            }
            $quantity = $parent ? (float)$parent->getQty() * (float)$quoted->getQty() : $quoted->getQty();
            if ($this->amount($line->getQtyOrdered()) !== $this->amount($quantity)) {
                throw $this->changed();
            }
            if (!$parent && ($this->amount($line->getPrice()) !== $this->amount($quoted->getCalculationPrice())
                || $this->amount($line->getBasePrice()) !== $this->amount($quoted->getBaseCalculationPrice())
                || $this->amount($line->getRowTotal()) !== $this->amount($quoted->getRowTotal())
                || $this->amount($line->getBaseRowTotal()) !== $this->amount($quoted->getBaseRowTotal()))
            ) {
                throw $this->changed();
            }
        }
        if (count($seen) !== count($quotedItems)) {
            throw $this->changed();
        }
    }

    private function identity(Quote|Order $entity, array $request, string $currency): void
    {
        if ((int)$entity->getStoreId() !== (int)$request['store_id']
            || (int)$entity->getCustomerId() !== (int)$request['customer_id']
            || $entity->getCustomerIsGuest() || $entity->getCouponCode()
            || $entity->getBaseCurrencyCode() !== $request['currency'] || $currency !== $request['currency']
        ) {
            throw $this->changed();
        }
    }

    private function amount(mixed $value): string
    {
        // Magento totals expose both floats and decimal strings. Compare at the scale of its order tables.
        if ($value !== null && (!is_numeric($value) || !is_finite((float)$value))) {
            throw $this->changed();
        }
        return number_format((float)$value, 4, '.', '');
    }

    private function changed(): LocalizedException
    {
        return new LocalizedException(
            __('Magento could not match the agreed prices and totals. Ask the seller to review the offer.')
        );
    }
}
