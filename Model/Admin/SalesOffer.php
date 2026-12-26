<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Admin;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Basket\Products;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Margin\Guard;
use KramKit\RequestQuote\Model\OfferCalculator;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class SalesOffer
{
    public function __construct(
        private readonly Access $access,
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly Products $products,
        private readonly OfferCalculator $calculator,
        private readonly Guard $margin,
        private readonly Handoff $handoff,
        private readonly Requests $requests
    ) {
    }

    public function storeOptions(): array
    {
        try {
            $this->access->initiator();
        } catch (AuthorizationException) {
            return [];
        }
        $options = [];
        foreach ($this->stores->getStores() as $store) {
            $id = (int)$store->getId();
            if ($id && $store->isActive() && $this->config->salesEnabled($id)) {
                $options[$id] = $store->getName() . ' (' . $store->getCode() . ') · ' . $store->getBaseCurrencyCode();
            }
        }
        return $options;
    }

    public function preview(array $fields): array
    {
        $this->access->initiator();
        $storeId = (int)$fields['store_id'];
        $this->requireStore($storeId);
        $buyer = $this->customer($storeId, $fields['email']);
        return $this->prepare($fields, $buyer, false);
    }

    /** The preview and token come exclusively from the seller's server-side session. */
    public function publish(array $fields, array $preview, string $token): int
    {
        $adminId = $this->access->initiator();
        $storeId = (int)$fields['store_id'];
        $this->requireStore($storeId);
        $digest = hash('sha256', json_encode([$adminId, $fields, $preview], JSON_THROW_ON_ERROR));

        return $this->requests->transaction(function (AdapterInterface $db) use (
            $storeId,
            $adminId,
            $fields,
            $preview,
            $token,
            $digest
        ): int {
            $buyer = $this->customer($storeId, $fields['email'], (int)$preview['buyer']['customer_id']);
            $scope = ['store_id' => $storeId, 'customer_id' => $buyer['customer_id']];
            $existing = $db->fetchRow($this->requests->select($scope)->columns('submission_hash')
                ->where('submission_key = ?', $token));
            if ($existing) {
                if ($existing['origin'] !== 'sales' || !hash_equals($existing['submission_hash'], $digest)) {
                    throw new LocalizedException(__('This preview is no longer current. Review the offer again.'));
                }
                return (int)$existing['request_id'];
            }
            $recent = $this->requests->select($scope)->reset(\Magento\Framework\DB\Select::COLUMNS)
                ->columns(new \Zend_Db_Expr('COUNT(*)'))->where('origin = ?', 'sales')
                ->where('created_at > ?', gmdate('Y-m-d H:i:s', time() - 86400));
            if ((int)$db->fetchOne($recent) >= $this->config->dailyLimit($storeId)) {
                throw new LocalizedException(__('This customer has reached the daily limit for sales offers.'));
            }
            $current = $this->prepare($fields, $buyer, true);
            if ($current !== $preview) {
                throw new LocalizedException(__('The recipient or products changed. Review the offer again.'));
            }
            return $this->insert($db, $scope, $adminId, $fields, $current, $token, $digest);
        });
    }

    private function requireStore(int $storeId): void
    {
        if (!isset($this->storeOptions()[$storeId])) {
            throw new LocalizedException(__('Select an active store view that allows sales offers.'));
        }
    }

    /** Bind to the original website and account even when customer accounts are shared globally. */
    private function customer(int $storeId, string $email, ?int $lockId = null): array
    {
        $db = $this->requests->connection();
        $select = $db->select()->from($this->requests->table('customer_entity'), [
            'customer_id' => 'entity_id', 'website_id', 'group_id', 'email', 'firstname', 'lastname', 'confirmation',
        ])->where('website_id = ?', (int)$this->stores->getStore($storeId)->getWebsiteId());
        if ($lockId === null) {
            $select->where('email = ?', $email);
        } else {
            $select->where('entity_id = ?', $lockId)->forUpdate(true);
        }
        $customer = $db->fetchRow($select);
        if (!$customer || $customer['confirmation'] || strcasecmp($customer['email'], $email) !== 0) {
            throw new LocalizedException(__('Enter the email of a confirmed customer registered on this website.'));
        }
        return [
            'customer_id' => (int)$customer['customer_id'],
            'group_id' => (int)$customer['group_id'],
            'website_id' => (int)$customer['website_id'],
            'email' => $customer['email'],
            'name' => trim($customer['firstname'] . ' ' . $customer['lastname']),
        ];
    }

    private function prepare(array $fields, array $buyer, bool $lock): array
    {
        $storeId = (int)$fields['store_id'];
        $store = $this->stores->getStore($storeId);
        $request = ['store_id' => $storeId, 'currency' => (string)$store->getBaseCurrencyCode()];
        $previous = $this->stores->getStore();
        try {
            $this->stores->setCurrentStore($store);
            $sale = $this->products->forSale($request + $buyer, $fields['lines']);
            $lines = [];
            $prices = [];
            foreach ($sale['items'] as $index => $item) {
                $lines[] = ['item_id' => $index + 1] + $item;
                $prices[$index + 1] = $sale['prices'][$item['product_id']];
            }
            $offer = $this->calculator->calculate($lines, $prices);
            if ($this->config->checkoutEnabled($storeId)) {
                $this->calculator->requireCheckoutPrecision($offer);
            }
            $this->margin->requireFloor($request, $lines, $offer, $lock);
            return $request + ['buyer' => $buyer, 'items' => $sale['items'], 'offer' => $offer];
        } finally {
            $this->stores->setCurrentStore($previous);
        }
    }

    private function insert(
        AdapterInterface $db,
        array $scope,
        int $adminId,
        array $fields,
        array $preview,
        string $token,
        string $digest
    ): int {
        $now = time();
        $created = gmdate('Y-m-d H:i:s', $now);
        $expires = gmdate('Y-m-d H:i:s', $now + (int)$fields['days'] * 86400);
        $table = $this->requests->table('kramkit_rfq');
        $db->insert($table, $scope + [
            'origin' => 'sales',
            'submission_key' => $token,
            'submission_hash' => $digest,
            'currency' => $preview['currency'],
            'status' => 'offered',
            'version' => 1,
            'subtotal' => $preview['offer']['subtotal'],
            'expires_at' => $expires,
            'created_at' => $created,
            'updated_at' => $created,
        ]);
        $id = (int)$db->lastInsertId($table);
        $prices = [];
        foreach ($preview['items'] as $index => $item) {
            $prices[$item['product_id']] = $preview['offer']['items'][$index + 1]['unit_price'];
        }
        $db->insertMultiple(
            $this->requests->table('kramkit_rfq_item'),
            array_map(static fn(array $line): array => ['request_id' => $id] + $line, $preview['items'])
        );
        $stored = $this->requests->items($id);
        $amounts = [];
        foreach ($stored as $line) {
            $amounts[$line['item_id']] = $prices[$line['product_id']];
        }
        $offer = $this->calculator->calculate($stored, $amounts);
        if ($offer['subtotal'] !== $preview['offer']['subtotal'] || count($prices) !== count($stored)) {
            throw new LocalizedException(__('The offer could not be verified. Review the products again.'));
        }
        $this->requests->record(
            $this->config->notificationsEnabled($scope['store_id']),
            $id,
            1,
            'seller',
            $adminId,
            'offer',
            $fields['message'],
            $created,
            $offer,
            $expires
        );
        $this->handoff->save($id, 1, 0, $adminId, '');
        return $id;
    }
}
