<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Admin;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Margin\Approval;
use KramKit\RequestQuote\Model\Query;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use KramKit\RequestQuote\Model\Status;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;

class ProposalDraft
{
    private const TABLE = 'kramkit_rfq_draft';
    private const MAX_PAYLOAD_BYTES = 65535;

    public function __construct(
        private readonly Requests $requests,
        private readonly Access $access,
        private readonly Config $config,
        private readonly ProposalPricing $pricing,
        private readonly Query $query,
        private readonly MarginPricePreview $marginPrices,
        private readonly ReplyTemplates $replyTemplates,
        private readonly Approval $approval
    ) {
    }

    /** @return array{revision: int, proposal: ?array} */
    public function load(array $request): array
    {
        $empty = ['revision' => 0, 'proposal' => null];
        if (!in_array('offer', Status::sellerActions($request['status']), true)) {
            return $empty;
        }
        try {
            $this->access->seller(true);
            $this->access->requireEnabled((int)$request['store_id']);
        } catch (LocalizedException) {
            return $empty;
        }

        $db = $this->requests->connection();
        $select = $this->select($db, (int)$request['request_id'], (int)$request['version'])->joinLeft(
            ['author' => $this->requests->table('admin_user')],
            'author.user_id = d.admin_id',
            ['username']
        );
        $row = $db->fetchRow($select);
        if (!$row) {
            return $empty;
        }
        $payload = json_decode($row['payload'], true, 16, JSON_THROW_ON_ERROR);
        return [
            'revision' => (int)$row['revision'],
            'proposal' => $payload === null ? null : $payload + [
                'admin_id' => (int)$row['admin_id'],
                'username' => $row['username'],
                'updated_at' => $row['updated_at'],
            ],
        ];
    }

    /**
     * Return editable preview fields or persist an explicit save or discard for this revision.
     *
     * @return array{prices: array, days: string, message: string, before_preview?: array, margin_adjusted?: bool}|array{}
     */
    public function apply(int $id, int $version, int $revision, string $action, array $input): array
    {
        $adminId = $this->access->seller(true);
        return $this->requests->transaction(function (AdapterInterface $db) use (
            $id,
            $version,
            $revision,
            $action,
            $input,
            $adminId
        ): array {
            $request = $this->requests->get($this->requests->select(null)->forUpdate(true), $id);
            $storeId = (int)$request['store_id'];
            $this->access->requireEnabled($storeId);
            if ((int)$request['version'] !== $version) {
                throw new LocalizedException(__('This request has changed. Review the latest version and try again.'));
            }
            $status = Status::effective($request['status'], $request['expires_at'], gmdate('Y-m-d H:i:s'));
            Status::next($status, 'seller', 'offer');

            $draft = $db->fetchRow($this->select($db, $id, $version)->forUpdate(true));
            if ((int)($draft['revision'] ?? 0) !== $revision) {
                throw new LocalizedException(
                    __('The staff draft has changed. Review the current offer fields and try again.')
                );
            }

            if ($action === 'discard_draft') {
                if (!$draft || $draft['payload'] === 'null') {
                    throw new LocalizedException(__('There is no saved staff draft to discard.'));
                }
                // Retain the revision after erasing the proposal so an old tab can never reuse it.
                $this->write($db, $id, $version, $revision + 1, $adminId, null);
                return [];
            }

            $items = $this->requests->items($id);
            $fields = $this->fields($items, $input);
            if ($action === 'request_approval') {
                $this->approval->submitLocked(
                    $request,
                    $items,
                    $fields,
                    $revision + 1,
                    $adminId,
                    $input['margin_exception_reason'] ?? null
                );
            }
            if ($action === 'save_draft' || $action === 'request_approval') {
                $this->write($db, $id, $version, $revision + 1, $adminId, $fields);
                return [];
            }

            if ($action === 'preview_margin') {
                return $fields;
            }
            if ($action === 'preview_reply_template') {
                $fields['message'] = $this->replyTemplates->preview(
                    $storeId,
                    $fields['message'],
                    $input['reply_template'] ?? null,
                    $input['append_reply_template'] ?? null
                );
                return $fields;
            }
            if ($action === 'apply_margin_floor') {
                $fields['margin_adjusted'] = true;
            }
            $fields['before_preview'] = $fields['prices'];
            $fields['prices'] = match ($action) {
                'copy_targets' => $this->pricing->copyTargets($items, $fields['prices']),
                'copy_counter_prices' => $this->pricing->copyCounterPrices(
                    $this->query->getForAdmin($id)['items'],
                    $fields['prices']
                ),
                'apply_margin_floor' => $this->marginPrices->prices($request, $items, $fields['prices']),
                'adjust_prices' => $this->pricing->adjust(
                    $fields['prices'],
                    $input['percent'] ?? null,
                    $this->config->checkoutEnabled($storeId)
                ),
                default => throw new LocalizedException(__('Choose a valid proposal action.')),
            };
            return $fields;
        });
    }

    private function fields(array $items, array $input): array
    {
        $rawPrices = $input['prices'] ?? null;
        $prices = ProposalFields::prices($items, $rawPrices);
        if (!is_array($rawPrices) || count($prices) !== count($items) || count($prices) !== count($rawPrices)) {
            throw new LocalizedException(__('Enter a valid unit price or leave the price blank for each item.'));
        }
        $days = ProposalFields::days($input['days'] ?? null);
        if ($days === null) {
            throw new LocalizedException(__('Enter expiry in days as a whole number or leave it blank.'));
        }
        $message = ProposalFields::message($input['message'] ?? null);
        if ($message === null) {
            throw new LocalizedException(__('Enter a plain-text message of up to 2,000 characters.'));
        }
        return ['prices' => $prices, 'days' => $days, 'message' => $message];
    }

    private function select(AdapterInterface $db, int $id, int $version): Select
    {
        return $db->select()
            ->from(['d' => $this->requests->table(self::TABLE)], ['revision', 'payload', 'admin_id', 'updated_at'])
            ->where('d.request_id = ?', $id)
            ->where('d.request_version = ?', $version);
    }

    private function write(
        AdapterInterface $db,
        int $id,
        int $version,
        int $revision,
        int $adminId,
        ?array $fields
    ): void {
        $payload = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($payload) > self::MAX_PAYLOAD_BYTES) {
            throw new LocalizedException(__('The staff draft exceeds the maximum size.'));
        }
        $db->insertOnDuplicate($this->requests->table(self::TABLE), [
            'request_id' => $id,
            'request_version' => $version,
            'revision' => $revision,
            'admin_id' => $adminId,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'payload' => $payload,
        ], ['request_version', 'revision', 'admin_id', 'updated_at', 'payload']);
    }
}
