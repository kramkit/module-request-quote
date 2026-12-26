<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model;

use KramKit\RequestQuote\Model\Basket\Eligibility;
use KramKit\RequestQuote\Model\Basket\Items;
use KramKit\RequestQuote\Model\Basket\Storage;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;

class Workflow
{
    public function __construct(
        private readonly Access $access,
        private readonly Config $config,
        private readonly CartSnapshot $cart,
        private readonly OfferCalculator $calculator,
        private readonly Requests $requests,
        private readonly Eligibility $eligibility,
        private readonly Storage $storage,
        private readonly Items $items,
        private readonly Guest\Identity $guest,
        private readonly Guest\Cart $guestCart,
        private readonly Margin\Guard $margin,
        private readonly Margin\Approval $approval
    ) {
    }

    public function submit(
        string $fingerprint,
        string $token,
        string $message,
        ?int $listRevision = null,
        mixed $lines = null
    ): int {
        return $this->create($this->access->buyer(), $fingerprint, $token, $message, $listRevision, $lines);
    }

    public function submitGuest(string $fingerprint, string $token, string $message): int
    {
        return $this->create($this->guest->scope(), $fingerprint, $token, $message, null, null);
    }

    private function create(
        array $scope,
        string $fingerprint,
        string $token,
        string $message,
        ?int $listRevision,
        mixed $lines
    ): int {
        $message = $this->message($message);
        if (!preg_match('/^[a-f0-9]{32}$/D', $token) || !preg_match('/^[a-f0-9]{64}$/D', $fingerprint)) {
            throw new LocalizedException(__('Review your cart before requesting a quote.'));
        }
        $changes = $listRevision === null ? [] : $this->items->changes($lines);
        $digest = $listRevision === null
            ? hash('sha256', $fingerprint . $message)
            : hash('sha256', json_encode(['list', $listRevision, $fingerprint, $message, $changes], JSON_THROW_ON_ERROR));
        $previous = $this->replay($scope, $token, $digest);
        if ($previous !== null) {
            return $previous;
        }
        $preview = $listRevision === null
            ? (isset($scope['guest_id']) ? $this->guestCart : $this->cart)->preview()
            : null;
        return $this->requests->transaction(function (AdapterInterface $db) use (
            $scope,
            $token,
            $digest,
            $preview,
            $listRevision,
            $changes,
            $fingerprint,
            $message
        ): int {
            $guest = isset($scope['guest_id']);
            if ($guest) {
                $this->requests->lockGuest($scope);
                if ($scope !== $this->guest->scope()) {
                    throw new LocalizedException(__('Verify your email again to continue.'));
                }
            } else {
                $this->requests->lockBuyer($scope['customer_id']);
            }
            $previous = $this->replay($scope, $token, $digest);
            if ($previous !== null) {
                return $previous;
            }
            if ($preview !== null && !hash_equals($preview['fingerprint'], $fingerprint)) {
                throw new LocalizedException(__('Your cart changed. Review the current items and try again.'));
            }
            $now = time();
            $limit = $this->config->dailyLimit($scope['store_id']);
            // Account claiming must not reset the guest submission limit.
            $recent = $guest
                ? $db->select()->from($this->requests->table('kramkit_rfq'), [])
                    ->where('origin_guest_id = ?', $scope['guest_id'])->where('store_id = ?', $scope['store_id'])
                : $this->requests->select($scope)->reset(\Magento\Framework\DB\Select::COLUMNS)
                    ->where('r.origin <> ?', 'sales');
            $recent->columns(new \Zend_Db_Expr('COUNT(*)'))
                ->where('created_at > ?', gmdate('Y-m-d H:i:s', $now - 86400));
            if ((int)$db->fetchOne($recent) >= $limit) {
                throw new LocalizedException(
                    __('You can submit up to %1 quote requests in 24 hours. Try again later.', $limit)
                );
            }
            if ($listRevision !== null) {
                $preview = $this->storage->consume($scope, $listRevision, $fingerprint, $changes);
            } else {
                $this->eligibility->assertAllowed(
                    array_column($preview['items'], 'product_id'),
                    $scope['store_id'],
                    $scope['customer_id'] ?? 0
                );
            }
            $created = gmdate('Y-m-d H:i:s', $now);
            $table = $this->requests->table('kramkit_rfq');
            $db->insert($table, $scope + [
                'submission_key' => $token,
                'origin_guest_id' => $scope['guest_id'] ?? null,
                'origin' => $guest ? 'guest' : ($listRevision === null ? 'cart' : 'list'),
                'submission_hash' => $digest,
                'currency' => $preview['currency'],
                'status' => 'submitted',
                'version' => 1,
                'created_at' => $created,
                'updated_at' => $created,
            ]);
            $id = (int)$db->lastInsertId($table);
            $db->insertMultiple(
                $this->requests->table('kramkit_rfq_item'),
                array_map(static fn(array $item): array => ['request_id' => $id] + $item, $preview['items'])
            );
            $actor = $scope['customer_id'] ?? 0;
            $this->requests->record(
                $this->config->notificationsEnabled($scope['store_id']),
                $id,
                1,
                'buyer',
                $actor,
                'submit',
                $message,
                $created
            );
            return $id;
        });
    }

    private function replay(array $scope, string $token, string $digest): ?int
    {
        $row = $this->requests->connection()->fetchRow(
            $this->requests->select($scope)->columns('submission_hash')->where('submission_key = ?', $token)
        );
        if (!$row) {
            return null;
        }
        if (!hash_equals($row['submission_hash'], $digest)) {
            throw new LocalizedException(__('This form was already submitted. Start a new request.'));
        }
        return (int)$row['request_id'];
    }

    public function respond(
        int $id,
        int $version,
        string $action,
        string $message,
        array $counterLines = []
    ): void {
        $scope = $this->access->buyer();
        if ($action === 'accept' && $this->config->checkoutEnabled($scope['store_id'])) {
            throw new LocalizedException(__('Review delivery, payment and totals before accepting this offer.'));
        }
        $this->change($id, $version, $scope, $scope['customer_id'], $action, $message, counterLines: $counterLines);
    }

    public function respondGuest(
        int $id,
        int $version,
        string $action,
        string $message,
        array $counterLines = []
    ): void {
        if (!in_array($action, ['counter', 'decline', 'cancel'], true)) {
            throw new LocalizedException(__('Claim the request with a verified account to accept an offer.'));
        }
        $this->change($id, $version, $this->guest->scope(), 0, $action, $message, counterLines: $counterLines);
    }

    public function review(
        int $id,
        int $version,
        string $action,
        array $prices,
        int $days,
        string $message,
        ?int $draftRevision = null,
        mixed $marginExceptionReason = null
    ): void {
        $this->change(
            $id,
            $version,
            null,
            $this->access->seller(true),
            $action,
            $message,
            $prices,
            $days,
            $draftRevision,
            $marginExceptionReason
        );
    }

    /** A decision accepts no editable prices, expiry or customer message. */
    public function decide(int $id, int $version, int $revision, string $decision, string $note): void
    {
        $this->change(
            $id,
            $version,
            null,
            $this->access->seller(true),
            'offer',
            '',
            draftRevision: $revision,
            decision: $decision,
            decisionNote: $note
        );
    }

    private function change(
        int $id,
        int $version,
        ?array $scope,
        int $actorId,
        string $action,
        string $message,
        array $prices = [],
        int $days = 0,
        ?int $draftRevision = null,
        mixed $marginExceptionReason = null,
        array $counterLines = [],
        ?string $decision = null,
        string $decisionNote = ''
    ): void {
        $actor = $scope === null ? 'seller' : 'buyer';
        if ($counterLines && ($actor !== 'buyer' || $action !== 'counter')) {
            throw new LocalizedException(__('Item feedback is available only for a counteroffer.'));
        }
        $message = $this->message(
            $message,
            ($action === 'counter' && !$counterLines) || ($actor === 'seller' && $action === 'decline')
        );
        $this->requests->transaction(function (AdapterInterface $db) use (
            $id,
            $version,
            $scope,
            $actor,
            $actorId,
            $action,
            $message,
            $prices,
            $days,
            $draftRevision,
            $marginExceptionReason,
            $counterLines,
            $decision,
            $decisionNote
        ): void {
            $row = $this->requests->get($this->requests->select($scope)->forUpdate(true), $id);
            $this->access->requireEnabled((int)$row['store_id']);
            if ((int)$row['version'] !== $version) {
                throw new LocalizedException(__('This request has changed. Review the latest version and try again.'));
            }

            $draftTable = $this->requests->table('kramkit_rfq_draft');
            if ($actor === 'seller') {
                $current = $db->fetchOne(
                    $db->select()->from($draftTable, 'revision')->where('request_id = ?', $id)
                        ->where('request_version = ?', $version)->forUpdate(true)
                );
                if ((int)$current !== ($draftRevision ?? 0)) {
                    throw new LocalizedException(__('The sales draft changed. Reload the request before responding.'));
                }
            }
            // Check validity after obtaining the lock, even if the page was rendered before expiry.
            $now = time();
            $created = gmdate('Y-m-d H:i:s', $now);
            $status = Status::effective($row['status'], $row['expires_at'], $created);
            $changes = [
                'status' => Status::next($status, $actor, $action),
                'version' => $version + 1,
                'updated_at' => $created,
                'reminder_pending' => 1,
            ];
            $feedback = $counterLines ? CounterLines::validate($counterLines, $this->requests->items($id)) : [];
            $offer = [];
            if ($action === 'offer') {
                if ($decision !== null) {
                    $approved = $this->approval->decideLocked(
                        $row,
                        (int)$draftRevision,
                        $actorId,
                        $decision,
                        $decisionNote
                    );
                    if ($approved === null) {
                        return;
                    }
                    $message = $approved['message'];
                    $days = $approved['days'];
                    $offer = $approved['offer'];
                } else {
                    $items = $this->requests->items($id);
                    $offer = $this->calculator->calculate($items, $prices);
                    $this->margin->assertOffer($row, $items, $offer, $actorId, $marginExceptionReason);
                }
                if ($days < 1 || $days > 90) {
                    throw new LocalizedException(__('Enter an expiry between 1 and 90 days.'));
                }
                if ($this->config->checkoutEnabled((int)$row['store_id'])) {
                    $this->calculator->requireCheckoutPrecision($offer);
                }
                $changes['subtotal'] = $offer['subtotal'];
                $changes['expires_at'] = gmdate('Y-m-d H:i:s', $now + $days * 86400);
            } elseif ($action !== 'accept') {
                $changes['expires_at'] = null;
            }

            $db->delete($draftTable, ['request_id = ?' => $id]);
            $db->update($this->requests->table('kramkit_rfq'), $changes, ['request_id = ?' => $id]);
            $this->requests->record(
                $this->config->notificationsEnabled((int)$row['store_id']),
                $id,
                $version + 1,
                $actor,
                $actorId,
                $action,
                $message,
                $created,
                $offer,
                $changes['expires_at'] ?? null,
                $feedback
            );
        });
    }

    private function message(string $message, bool $required = false): string
    {
        if (!mb_check_encoding($message, 'UTF-8') || mb_strlen($message, 'UTF-8') > 2000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $message)
        ) {
            throw new LocalizedException(__('Enter a plain-text message of up to 2,000 characters.'));
        }
        $message = trim(str_replace(["\r\n", "\r"], "\n", $message));
        if ($required && !preg_match('/[^\s\p{Cf}]/u', $message)) {
            throw new LocalizedException(__('Add a message explaining the requested changes or decision.'));
        }
        return $message;
    }
}
