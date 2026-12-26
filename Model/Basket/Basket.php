<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Basket;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\CartSnapshot;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Framework\Exception\LocalizedException;

class Basket
{
    public function __construct(
        private readonly Access $access,
        private readonly CartSnapshot $cart,
        private readonly Items $items,
        private readonly Products $products,
        private readonly Requests $requests,
        private readonly Storage $storage,
        private readonly Workflow $workflow,
        private readonly Eligibility $eligibility
    ) {
    }

    public function view(): array
    {
        $saved = $this->storage->read($this->access->buyer());
        foreach ($saved['items'] as &$item) {
            unset($item['selection']);
        }
        return $saved;
    }

    public function edit(string $action, int $revision, array $post): void
    {
        $scope = $this->access->buyer();
        $incoming = match ($action) {
            'update' => [],
            'cart' => $this->cart->preview()['items'],
            'repeat' => $this->previous($scope, $this->id($post['id'] ?? null)),
            'product' => [$this->products->fromProduct($this->id($post['product'] ?? null), $post)],
            'import' => $this->products->fromText(is_string($post['text'] ?? null) ? $post['text'] : ''),
            default => throw new LocalizedException(__('Choose a valid quote list action.')),
        };
        if ($action === 'cart' || $action === 'repeat') {
            $this->eligibility->assertAllowed(
                array_column($incoming, 'product_id'),
                $scope['store_id'],
                $scope['customer_id']
            );
        }
        $this->requests->transaction(function () use ($scope, $revision, $action, $post, $incoming): void {
            $this->requests->lockBuyer($scope['customer_id']);
            $saved = $this->storage->read($scope, true);
            if ($revision !== -1 || !in_array($action, ['cart', 'product', 'repeat'], true)) {
                $this->storage->assertCurrent($saved, $revision);
            }
            if ($action === 'update') {
                $items = $this->items->apply($saved['items'], $this->items->changes($post['lines'] ?? null));
                $message = $this->items->message($post['message'] ?? '');
            } else {
                $items = $this->items->append($saved['items'], $incoming);
                $message = $saved['message'];
            }
            if ($items) {
                $this->storage->assertCurrency($saved['currency']);
            }
            $this->storage->write($scope, $saved, $items, $message);
        });
    }

    public function send(int $revision, string $fingerprint, string $token, array $post): int
    {
        return $this->workflow->submit(
            $fingerprint,
            $token,
            $this->items->message($post['message'] ?? ''),
            $revision,
            $post['lines'] ?? null
        );
    }

    private function previous(array $scope, int $id): array
    {
        $row = $this->requests->get($this->requests->select($scope), $id);
        $this->storage->assertCurrency($row['currency']);
        return $this->requests->items($id);
    }

    private function id(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value)) {
            throw new LocalizedException(__('Select an available item or quote request.'));
        }
        return (int)$value;
    }
}
