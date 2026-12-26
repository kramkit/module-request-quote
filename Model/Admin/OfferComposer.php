<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Admin;

use KramKit\RequestQuote\Model\Access;
use Magento\Backend\Model\Session;
use Magento\Framework\Exception\LocalizedException;

class OfferComposer
{
    private const KEY = 'kramkit_rfq_composer';
    private const LIFETIME = 900;

    public function __construct(
        private readonly Session $session,
        private readonly Access $access,
        private readonly SalesOffer $offers
    ) {
    }

    public function current(): array
    {
        $adminId = $this->access->initiator();
        $state = $this->session->getData(self::KEY);
        if (!is_array($state) || $state['admin_id'] !== $adminId || time() >= $state['until']) {
            $this->session->unsetData(self::KEY);
            return [];
        }
        return $state;
    }

    public function preview(array $post): void
    {
        $adminId = $this->access->initiator();
        $this->session->unsetData(self::KEY);
        $fields = [];
        foreach (['store_id' => 5, 'email' => 255, 'lines' => 131072, 'days' => 3, 'message' => 8000] as $key => $max) {
            $value = $post[$key] ?? '';
            if (!is_string($value) || strlen($value) > $max || !mb_check_encoding($value, 'UTF-8')
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
            ) {
                throw new LocalizedException(__('Check the form fields and their length limits.'));
            }
            $fields[$key] = str_replace(["\r\n", "\r"], "\n", $value);
        }
        $fields['email'] = trim($fields['email']);
        $fields['message'] = trim($fields['message']);
        $state = ['admin_id' => $adminId, 'until' => time() + self::LIFETIME, 'fields' => $fields];
        $this->session->setData(self::KEY, $state);
        if (!preg_match('/^[1-9][0-9]{0,4}$/D', $fields['store_id'])) {
            throw new LocalizedException(__('Select a store view for this offer.'));
        }
        if (!filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) {
            throw new LocalizedException(__('Enter a valid customer email address.'));
        }
        if (!preg_match('/^[1-9][0-9]?$/D', $fields['days']) || (int)$fields['days'] > 90) {
            throw new LocalizedException(__('Enter an expiry between 1 and 90 days.'));
        }
        if (ProposalFields::message($fields['message']) === null) {
            throw new LocalizedException(__('Enter a plain-text message of up to 2,000 characters.'));
        }
        $state['preview'] = $this->offers->preview($fields);
        $state['token'] = bin2hex(random_bytes(16));
        $this->session->setData(self::KEY, $state);
    }

    public function confirm(string $action, mixed $token): ?int
    {
        $state = $this->current();
        if (!isset($state['token'], $state['preview']) || !is_string($token)
            || !hash_equals($state['token'], $token) || !in_array($action, ['edit', 'publish'], true)
        ) {
            throw new LocalizedException(__('The preview expired or was replaced. Review the current offer again.'));
        }
        $this->session->setData(self::KEY, array_diff_key($state, ['token' => true, 'preview' => true]));
        if ($action === 'edit') {
            return null;
        }
        $id = $this->offers->publish($state['fields'], $state['preview'], $token);
        $this->session->unsetData(self::KEY);
        return $id;
    }
}
