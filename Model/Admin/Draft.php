<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Admin;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Query;
use KramKit\RequestQuote\Model\Status;
use Magento\Backend\Model\Session;

class Draft
{
    private const SESSION_KEY = 'kramkit_requestquote_review_draft';
    private const LIFETIME = 1800;

    public function __construct(
        private readonly Session $session,
        private readonly Access $access,
        private readonly Query $query
    ) {
    }

    /**
     * Save only safe form fields for a review that is still available to this administrator.
     */
    public function save(
        int $id,
        int $version,
        string $action,
        mixed $message,
        mixed $prices,
        mixed $days,
        array $context = []
    ): void {
        if ($id < 1 || $version < 1 || !in_array($action, ['offer', 'decline'], true)) {
            return;
        }
        try {
            $adminId = $this->access->seller(true);
            $request = $this->query->getForAdmin($id);
            $this->access->requireEnabled((int)$request['store_id']);
        } catch (\Exception) {
            return;
        }
        if ($adminId < 1 || (int)$request['version'] !== $version
            || !in_array($action, Status::sellerActions($request['status']), true)
        ) {
            return;
        }

        $fields = ['message' => ProposalFields::message($message)];
        if ($action === 'offer') {
            $fields['days'] = ProposalFields::days($days);
            $fields['prices'] = ProposalFields::prices($request['items'], $prices);
            $percent = $context['percent'] ?? null;
            if (is_string($percent) && strlen($percent) <= 16 && preg_match('/^[0-9.+ \-]*$/D', $percent)) {
                $fields['percent'] = $percent;
            }
            if (isset($context['before_preview'])) {
                $fields['before_preview'] = ProposalFields::prices($request['items'], $context['before_preview']);
            }
            if (($context['margin_adjusted'] ?? false) === true) {
                $fields['margin_adjusted'] = true;
            }
        }

        $this->session->setData(self::SESSION_KEY, [
            'admin_id' => $adminId,
            'request_id' => $id,
            'version' => $version,
            'draft_revision' => $context['draft_revision'] ?? null,
            'action' => $action,
            'expires' => time() + self::LIFETIME,
            'fields' => $fields
        ]);
    }

    /**
     * Consume a matching draft only while the administrator can still perform its action.
     */
    public function consume(array $request, ?int $draftRevision = null): array
    {
        $draft = $this->session->getData(self::SESSION_KEY);
        if (!is_array($draft)) {
            return [];
        }
        if (($draft['expires'] ?? 0) <= time()) {
            $this->clear();
            return [];
        }
        if (($draft['request_id'] ?? null) !== (int)$request['request_id']) {
            return [];
        }
        $this->clear();
        try {
            $adminId = $this->access->seller(true);
            $this->access->requireEnabled((int)$request['store_id']);
        } catch (\Exception) {
            return [];
        }
        $savedRevision = $draft['draft_revision'] ?? null;
        if (($draft['admin_id'] ?? null) !== $adminId || ($draft['version'] ?? null) !== (int)$request['version']
            || ($savedRevision !== null && $savedRevision !== $draftRevision)
            || !in_array($draft['action'] ?? '', Status::sellerActions($request['status']), true)
        ) {
            return [];
        }
        return ['action' => $draft['action']] + $draft['fields'];
    }

    public function clear(?int $requestId = null): void
    {
        if ($requestId === null
            || ($this->session->getData(self::SESSION_KEY)['request_id'] ?? null) === $requestId
        ) {
            $this->session->unsetData(self::SESSION_KEY);
        }
    }
}
