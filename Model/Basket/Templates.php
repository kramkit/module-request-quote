<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Basket;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class Templates
{
    public const LIMIT = 20;
    private const TABLE = 'kramkit_rfq_template';
    private const METADATA = ['template_id', 'name', 'currency', 'revision'];

    public function __construct(
        private readonly Access $access,
        private readonly Requests $requests,
        private readonly Storage $storage,
        private readonly Items $items,
        private readonly Products $products
    ) {
    }

    public function listing(): array
    {
        return $this->requests->connection()->fetchAll($this->select(
            $this->access->buyer(),
            self::METADATA
        )->order(['name ASC', 'template_id ASC'])->limit(self::LIMIT));
    }

    public function preview(int $templateId): array
    {
        $scope = $this->access->buyer();
        $template = $this->find($scope, $templateId, false);
        $data = json_decode($template['payload'], true, 24, JSON_THROW_ON_ERROR);
        unset($template['payload']);

        return [
            'list_template' => $template + $data,
            'basket_revision' => $this->storage->read($scope)['revision'],
        ];
    }

    /** @param array{int,int}|null $replacement Template ID and the revision reviewed by the buyer. */
    public function save(int $revision, string $fingerprint, array $post, ?array $replacement = null): void
    {
        $scope = $this->access->buyer();
        $name = $replacement === null ? $this->name($post['template_name'] ?? null) : null;
        $this->requests->transaction(function () use ($scope, $revision, $fingerprint, $post, $replacement, $name): void {
            $this->requests->lockBuyer($scope['customer_id']);
            $saved = $this->storage->read($scope, true);
            $this->storage->assertCurrent($saved, $revision);
            if (!hash_equals($saved['fingerprint'], $fingerprint)) {
                throw new LocalizedException(__('Open your quote list and review it before saving a template.'));
            }
            $this->storage->assertCurrency($saved['currency']);
            $db = $this->requests->connection();
            $table = $this->requests->table(self::TABLE);
            $current = $replacement === null ? null : $this->current($scope, ...$replacement);
            if ($current === null) {
                // The buyer lock serializes the name and limit checks with other template writes.
                $owned = $this->select($scope, ['template_id']);
                if ($db->fetchOne((clone $owned)->where('name = ?', $name))) {
                    throw new LocalizedException(__('A template with that name already exists. Choose a different name.'));
                }
                if (count($db->fetchCol($owned)) >= self::LIMIT) {
                    throw new LocalizedException(__('You can save up to %1 templates in this store view.', self::LIMIT));
                }
            }

            $items = $this->items->apply($saved['items'], $this->items->changes($post['lines'] ?? null));
            if (!$items) {
                throw new LocalizedException(__('Keep at least one item to save a template.'));
            }
            $message = $this->items->message($post['message'] ?? '');
            $payload = json_encode(compact('items', 'message'), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (strlen($payload) > 2097152) {
                throw new LocalizedException(__('This quote list is too large to save as a template.'));
            }
            $this->products->validate($items);
            $data = [
                'revision' => (int)($current['revision'] ?? 0) + 1,
                'currency' => $saved['currency'],
                'payload' => $payload,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ];
            if ($current === null) {
                $db->insert($table, $scope + ['name' => $name] + $data);
            } else {
                $db->update($table, $data, $this->conditions($scope, $current));
            }
        });
    }

    public function append(int $revision, int $templateId, int $templateRevision): void
    {
        $scope = $this->access->buyer();
        $this->requests->transaction(function () use ($scope, $revision, $templateId, $templateRevision): void {
            $this->requests->lockBuyer($scope['customer_id']);
            $saved = $this->storage->read($scope, true);
            $this->storage->assertCurrent($saved, $revision);
            $template = $this->current($scope, $templateId, $templateRevision);
            $this->storage->assertCurrency($template['currency']);
            $this->storage->assertCurrency($saved['currency']);
            $data = json_decode($template['payload'], true, 24, JSON_THROW_ON_ERROR);
            $items = $this->items->append($saved['items'], $data['items']);
            $this->products->validate($items);
            $message = !$saved['items'] && $saved['message'] === '' ? $data['message'] : $saved['message'];
            $this->storage->write($scope, $saved, $items, $message);
        });
    }

    public function delete(int $templateId, int $templateRevision): void
    {
        $scope = $this->access->buyer();
        $this->requests->transaction(function () use ($scope, $templateId, $templateRevision): void {
            $this->requests->lockBuyer($scope['customer_id']);
            $current = $this->current($scope, $templateId, $templateRevision);
            $this->requests->connection()->delete($this->requests->table(self::TABLE), $this->conditions($scope, $current));
        });
    }

    private function select(array $scope, array $columns): Select
    {
        return $this->requests->connection()->select()->from($this->requests->table(self::TABLE), $columns)
            ->where('customer_id = ?', $scope['customer_id'])->where('store_id = ?', $scope['store_id']);
    }

    private function current(array $scope, int $id, int $revision): array
    {
        $row = $this->find($scope, $id, true);
        if ((int)$row['revision'] !== $revision) {
            throw new LocalizedException(__('This template changed in another tab. Reload it before trying again.'));
        }
        return $row;
    }

    private function find(array $scope, int $id, bool $lock): array
    {
        $row = $this->requests->connection()->fetchRow(
            $this->select($scope, [...self::METADATA, 'payload'])->where('template_id = ?', $id)->forUpdate($lock)
        );
        if (!$row) {
            throw new NoSuchEntityException(__('Quote list template not found.'));
        }
        return $row;
    }

    private function conditions(array $scope, array $template): array
    {
        return [
            'customer_id = ?' => $scope['customer_id'],
            'store_id = ?' => $scope['store_id'],
            'template_id = ?' => (int)$template['template_id'],
            'revision = ?' => (int)$template['revision'],
        ];
    }

    private function name(mixed $value): string
    {
        if (is_string($value) && mb_check_encoding($value, 'UTF-8') && !preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value)) {
            $name = preg_replace('/^\p{Zs}+|\p{Zs}+$/u', '', $value);
            if ($name !== '' && mb_strlen($name, 'UTF-8') <= 80) {
                return $name;
            }
        }
        throw new LocalizedException(__('Enter a template name of 1 to 80 characters on one line.'));
    }
}
