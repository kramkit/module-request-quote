<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Margin;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Admin\ProposalFields;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\OfferCalculator;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\Exception\LocalizedException;

/** Decisions bind to both the buyer request and a single shared sales draft revision. */
class Approval
{
    private const TABLE = 'kramkit_rfq_approval';

    public function __construct(
        private readonly Requests $requests,
        private readonly Guard $guard,
        private readonly Access $access,
        private readonly Config $config,
        private readonly OfferCalculator $offers
    ) {
    }

    public function enabled(int $storeId): bool
    {
        return $this->config->independentApproval($storeId);
    }

    /** The caller holds the request and draft locks and saves the draft in the same transaction. */
    public function submitLocked(
        array $request,
        array $items,
        array $fields,
        int $revision,
        int $adminId,
        mixed $reason
    ): void {
        $store = (int)$request['store_id'];
        if (!$this->config->independentApproval($store) || !$this->guard->canView()
            || $adminId < 1 || $this->access->seller(true) !== $adminId
        ) {
            throw new LocalizedException(__('Independent margin review is unavailable.'));
        }
        $days = (int)$fields['days'];
        if ($days < 1 || $days > 90) {
            throw new LocalizedException(__('Enter an expiry between 1 and 90 days.'));
        }
        $reason = $this->note($reason, true);
        $offer = $this->offers->calculate($items, $fields['prices']);
        if ($this->config->checkoutEnabled($store)) {
            $this->offers->requireCheckoutPrecision($offer);
        }
        $snapshot = $this->guard->evaluateLocked($request, $items, $offer);
        if (!$snapshot['below_floor']) {
            throw new LocalizedException(__('These prices meet the margin requirement. Use Publish Offer.'));
        }
        $proposal = [
            'days' => $days,
            'message' => trim(str_replace(["\r\n", "\r"], "\n", $fields['message'])),
            'prices' => $fields['prices'],
            'subtotal' => $offer['subtotal'],
        ];
        $this->requests->connection()->insert($this->requests->table(self::TABLE), [
            'request_id' => (int)$request['request_id'],
            'request_version' => (int)$request['version'],
            'draft_revision' => $revision,
            'submitted_by' => $adminId,
            'submitted_at' => gmdate('Y-m-d H:i:s'),
            'reason' => $reason,
            'proposal' => json_encode($proposal, JSON_THROW_ON_ERROR),
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        ]);
    }

    /** The request version and current draft revision are already checked under lock by Workflow. */
    public function decideLocked(
        array $request,
        int $revision,
        int $adminId,
        string $decision,
        string $note
    ): ?array {
        $store = (int)$request['store_id'];
        if (!$this->config->independentApproval($store) || !$this->guard->canOverride($store)
            || $adminId < 1 || $this->access->seller(true) !== $adminId
            || !in_array($decision, ['approve', 'reject'], true)
        ) {
            throw new LocalizedException(__('You cannot decide this margin exception.'));
        }
        $db = $this->requests->connection();
        $table = $this->requests->table(self::TABLE);
        $where = [
            'request_id = ?' => (int)$request['request_id'],
            'request_version = ?' => (int)$request['version'],
            'draft_revision = ?' => $revision,
            'decision = ?' => 'pending',
        ];
        $select = $db->select()->from($table);
        foreach ($where as $clause => $value) {
            $select->where($clause, $value);
        }
        $row = $db->fetchRow($select->forUpdate(true));
        if (!$row) {
            throw new LocalizedException(__('This proposal is no longer pending. Refresh the request.'));
        }
        if ((int)$row['submitted_by'] === $adminId) {
            throw new LocalizedException(__('A different administrator must review your proposal.'));
        }
        $note = $this->note($note, $decision === 'reject');
        $result = null;
        if ($decision === 'approve') {
            $proposal = json_decode($row['proposal'], true, 16, JSON_THROW_ON_ERROR);
            $items = $this->requests->items((int)$request['request_id']);
            $offer = $this->offers->calculate($items, $proposal['prices']);
            $snapshot = $this->guard->evaluateLocked($request, $items, $offer);
            if (!$snapshot['below_floor'] || $offer['subtotal'] !== $proposal['subtotal']
                || $snapshot !== json_decode($row['snapshot'], true, 16, JSON_THROW_ON_ERROR)
            ) {
                throw new LocalizedException(
                    __('Costs, prices or margin settings changed. Review the draft and submit it again.')
                );
            }
            $this->guard->auditLocked($request, $adminId, $row['reason'], $snapshot);
            $result = ['offer' => $offer, 'message' => $proposal['message'], 'days' => $proposal['days']];
        }
        $updated = $db->update($table, [
            'decision' => $decision === 'approve' ? 'approved' : 'rejected',
            'decided_by' => $adminId,
            'decided_at' => gmdate('Y-m-d H:i:s'),
            'decision_note' => $note,
        ], $where);
        if ($updated !== 1) {
            throw new LocalizedException(__('This proposal is no longer pending. Refresh the request.'));
        }
        return $result;
    }

    /** Prior pending versions become historical when either the request or its draft changes. */
    public function history(array $request): array
    {
        if (!$this->guard->canView()) {
            return [];
        }
        $adminId = $this->access->seller();
        $store = (int)$request['store_id'];
        $db = $this->requests->connection();
        $rows = $db->fetchAll($db->select()->from(['a' => $this->requests->table(self::TABLE)])
            ->joinLeft(
                ['d' => $this->requests->table('kramkit_rfq_draft')],
                'd.request_id = a.request_id AND d.request_version = a.request_version',
                ['current_revision' => 'revision']
            )->where('a.request_id = ?', (int)$request['request_id'])
            ->where('a.request_version <= ?', (int)$request['version'])
            ->order(['a.request_version DESC', 'a.draft_revision DESC'])->limit(20));
        foreach ($rows as &$row) {
            $current = (int)$row['request_version'] === (int)$request['version']
                && (int)$row['draft_revision'] === (int)$row['current_revision'];
            if ($row['decision'] === 'pending' && !$current) {
                $row['decision'] = 'superseded';
            }
            $row['can_decide'] = $row['decision'] === 'pending'
                && (int)$row['submitted_by'] !== $adminId && $this->config->isEnabled($store)
                && $this->config->independentApproval($store) && $this->guard->canOverride($store);
            $row['proposal'] = json_decode($row['proposal'], true, 16, JSON_THROW_ON_ERROR);
            $row['snapshot'] = json_decode($row['snapshot'], true, 16, JSON_THROW_ON_ERROR);
        }
        return $rows;
    }

    private function note(mixed $value, bool $required): string
    {
        $text = ProposalFields::message($value);
        if ($text === null || ($required && !preg_match('/[^\s\p{Cf}]/u', $text))) {
            throw new LocalizedException(__('Enter a private reason of up to 2,000 characters.'));
        }
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }
}
