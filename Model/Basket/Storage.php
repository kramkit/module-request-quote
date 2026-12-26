<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Basket;

use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Storage
{
    public function __construct(
        private readonly Requests $requests,
        private readonly StoreManagerInterface $stores,
        private readonly Items $items,
        private readonly Products $products
    ) {
    }

    public function currency(): string
    {
        return (string)$this->stores->getStore()->getCurrentCurrencyCode();
    }

    public function read(array $scope, bool $lock = false): array
    {
        $db = $this->requests->connection();
        $query = $db->select()->from($this->requests->table('kramkit_rfq_basket'))
            ->where('customer_id = ?', $scope['customer_id'])->where('store_id = ?', $scope['store_id']);
        $row = $db->fetchRow($query->forUpdate($lock));
        $data = $row ? json_decode($row['payload'], true, 24, JSON_THROW_ON_ERROR) : ['items' => [], 'message' => ''];
        $data['revision'] = (int)($row['revision'] ?? 0);
        $data['currency'] = $data['items'] ? $row['currency'] : $this->currency();
        $data['fingerprint'] = hash('sha256', json_encode([$scope, $data], JSON_THROW_ON_ERROR));
        return $data;
    }

    public function assertCurrent(array $saved, int $revision): void
    {
        if ($saved['revision'] !== $revision) {
            throw new LocalizedException(__('Your quote list changed in another tab. Reload it before saving.'));
        }
    }

    public function assertCurrency(string $currency): void
    {
        if ($currency !== $this->currency()) {
            throw new LocalizedException(
                __('Switch to %1 to use these items. Target prices are never converted automatically.', $currency)
            );
        }
    }

    /** Called only while holding the customer and basket locks, including on the first insert. */
    public function write(array $scope, array $saved, array $items, string $message): void
    {
        $payload = json_encode(compact('items', 'message'), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($payload) > 2097152) {
            throw new LocalizedException(__('This quote list is too large. Split it into smaller requests.'));
        }
        $this->requests->connection()->insertOnDuplicate(
            $this->requests->table('kramkit_rfq_basket'),
            $scope + [
                'revision' => $saved['revision'] + 1,
                'currency' => $items ? $saved['currency'] : $this->currency(),
                'payload' => $payload,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['revision', 'currency', 'payload', 'updated_at']
        );
    }

    /** Clearing the list and creating its request are part of the same transaction. */
    public function consume(array $scope, int $revision, string $fingerprint, array $changes): array
    {
        $saved = $this->read($scope, true);
        $this->assertCurrent($saved, $revision);
        $this->assertCurrency($saved['currency']);
        if (!hash_equals($saved['fingerprint'], $fingerprint)) {
            throw new LocalizedException(__('Review the current quote list before submitting.'));
        }
        $items = $this->items->apply($saved['items'], $changes);
        if (!$items) {
            throw new LocalizedException(__('Keep at least one item to request a quote.'));
        }
        $this->products->validate($items);
        foreach ($items as &$item) {
            unset($item['key']);
        }
        unset($item);
        $this->write($scope, $saved, [], '');
        return ['items' => $items, 'currency' => $saved['currency'], 'fingerprint' => $fingerprint];
    }
}
