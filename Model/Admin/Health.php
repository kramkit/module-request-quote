<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Admin;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Payment\Method;
use KramKit\RequestQuote\Model\Payment\Settings as CardSettings;
use KramKit\RequestQuote\Model\Reminder\Settings as ReminderSettings;
use Magento\Cron\Model\Schedule;
use Magento\Email\Model\Template;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Tax\Model\Config as TaxConfig;

class Health
{
    private const PREFIX = 'kramkit_requestquote/';
    private const UTC_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly ScopeConfigInterface $scope,
        private readonly Config $config,
        private readonly ReminderSettings $reminders,
        private readonly CardSettings $cards,
        private readonly ResourceConnection $resource,
        private readonly DateTime $clock
    ) {
    }

    /** @return list<array{0: Phrase, 1: Phrase, 2: Phrase|null}> */
    public function features(Store $store): array
    {
        $id = (int)$store->getId();
        $enabled = $this->config->isEnabled($id);
        $checkout = $this->config->checkoutEnabled($id);
        $margin = $enabled && $this->config->marginEnabled($id);
        $notifications = $this->config->notificationsEnabled($id);
        $reminders = $enabled && $this->reminders->enabled($id);
        $guest = $this->config->guestEnabled($id);

        return [
            [__('Quote requests'), $this->state($enabled),
                $enabled ? null : __('Enable Quote Requests for this store view to start accepting requests.')],
            [__('Product-listing actions'), $this->state($enabled && $this->flag(self::PREFIX . 'general/listing', $id)),
                __('The listing setting applies to category and search cards. Product pages and the cart use the main switch.')],
            [__('Verified guest requests'), $this->state($guest), null],
            [__('Sales-initiated offers'), $this->state($this->config->salesEnabled($id)), null],
            [__('Quote event export'), $this->state($enabled && $this->flag(self::PREFIX . 'general/event_feed', $id)), null],
            $this->checkout($store, $checkout),
            [__('Margin controls'), $this->state($margin), $margin
                ? ($this->config->independentApproval($id)
                    ? __('Independent approval is required for exceptions.')
                    : __('Authorized sellers can publish exceptions.'))
                : null],
            [__('Email updates'), $this->state($notifications), null],
            [__('Automatic reminders'), $this->state($reminders), null],
            $this->mail($id, $notifications || $reminders, $guest),
            $this->offline($id, $checkout),
            $this->stripe($id, $checkout),
        ];
    }

    /** @return list<array{0: Phrase, 1: Phrase, 2: string|null, 3: Phrase}>|null */
    public function cron(): ?array
    {
        $jobs = [
            'kramkit_requestquote_send_notifications' => [__('Email updates'), 10],
            'kramkit_requestquote_send_reminders' => [__('Automatic reminders'), 10],
            'kramkit_rfq_guest_verification_cleanup' => [__('Guest verification cleanup'), 20],
            'kramkit_rfq_reconcile_payments' => [__('Payment reconciliation'), 20],
        ];
        $now = $this->clock->gmtTimestamp();
        $until = gmdate(self::UTC_FORMAT, $now);
        $since = gmdate(self::UTC_FORMAT, $now - 86400);
        try {
            $latest = $this->latestResults(array_keys($jobs), $since, $until);
        } catch (\Exception) {
            return null;
        }

        $rows = [];
        foreach ($jobs as $job => [$label, $minutes]) {
            $success = $latest[$job][Schedule::STATUS_SUCCESS] ?? null;
            $error = $latest[$job][Schedule::STATUS_ERROR] ?? null;
            $missed = $latest[$job][Schedule::STATUS_MISSED] ?? null;
            $threshold = gmdate(self::UTC_FORMAT, $now - $minutes * 60);

            if (max($error, $missed) > $success) {
                $status = $error >= $missed ? __('Last result failed') : __('Last run missed');
                $detail = __('Review this job in the Magento cron records and verify that the default cron group runs.');
            } elseif ($success === null || $success < $threshold) {
                $status = __('No recent success');
                $detail = __('Look for a successful run within %1 minutes and check the default cron group.', $minutes);
            } else {
                $status = __('Recent success');
                $detail = __('A successful run was scheduled within %1 minutes.', $minutes);
            }
            $rows[] = [$label, $status, $success, $detail];
        }
        return $rows;
    }

    /** @return array{0: Phrase, 1: Phrase, 2: Phrase|null} */
    private function checkout(Store $store, bool $enabled): array
    {
        $label = __('Convert offers to orders');
        if (!$enabled) {
            return [$label, __('Off'), __('Arrange orders manually when this setting is off.')];
        }
        $id = (int)$store->getId();
        if ($this->flag(TaxConfig::CONFIG_XML_PATH_PRICE_INCLUDES_TAX, $id)) {
            return [$label, __('Needs review'), __('Offer checkout requires tax-exclusive catalog prices.')];
        }
        if ($store->getBaseCurrencyCode() !== $store->getDefaultCurrencyCode()) {
            return [$label, __('Needs review'), __('Buyers must use the store base currency to convert an offer into an order.')];
        }
        return [$label, __('On'), __('Check supported payment and delivery options with an eligible offer before launch.')];
    }

    /** @return array{0: Phrase, 1: Phrase, 2: Phrase|null} */
    private function mail(int $id, bool $sales, bool $guest): array
    {
        $label = __('Email delivery setup');
        if (!$sales && !$guest) {
            return [$label, __('Not required'), null];
        }
        if ($this->flag(Template::XML_PATH_SYSTEM_SMTP_DISABLE, $id)) {
            return [$label, __('Disabled'), __('Allow outgoing email in Magento to send updates, reminders and verification codes.')];
        }
        if ($sales && !$this->validEmail('trans_email/ident_sales/email', $id)) {
            return [$label, __('Needs review'), __('Set a valid Sales Representative address under Store Email Addresses.')];
        }
        if ($guest && !$this->validEmail('trans_email/ident_general/email', $id)) {
            return [$label, __('Needs review'), __('Set a valid General Contact address under Store Email Addresses for verification emails.')];
        }
        return [$label, __('Configured locally'), __('Verify delivery with a test message from the selected store view.')];
    }

    private function validEmail(string $path, int $id): bool
    {
        return filter_var($this->scope->getValue($path, ScopeInterface::SCOPE_STORE, $id), FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return array{0: Phrase, 1: Phrase, 2: Phrase|null} */
    private function offline(int $id, bool $checkout): array
    {
        $label = __('Offline payments');
        if (!$checkout) {
            return [$label, __('Not required'), null];
        }
        $methods = [];
        foreach (['checkmo' => __('Check / Money Order'), 'banktransfer' => __('Bank Transfer'),
                     'cashondelivery' => __('Cash on Delivery')] as $code => $title) {
            if ($this->flag("payment/$code/active", $id)) {
                $methods[] = (string)$title;
            }
        }
        return $methods
            ? [$label, __('Enabled in Magento'), __('Magento has enabled %1. Offer and address restrictions still apply.', implode(', ', $methods))]
            : [$label, __('None enabled'), __('Enable a supported offline method or set up hosted Stripe for offer checkout.')];
    }

    /** @return array{0: Phrase, 1: Phrase, 2: Phrase|null} */
    private function stripe(int $id, bool $checkout): array
    {
        $label = __('Hosted Stripe');
        if (!$checkout || !$this->flag(self::PREFIX . 'stripe/enabled', $id)) {
            return [$label, __('Off'), null];
        }
        if (!$this->flag('payment/' . Method::CODE . '/active', $id) || !$this->cards->enabled($id)) {
            return [$label, __('Needs review'), __('Review the Stripe method, PHP SDK, mode, API key and webhook signing secret in configuration.')];
        }
        return [
            $label,
            $this->cards->live($id) ? __('Live configuration present') : __('Test configuration present'),
            __('Verify a controlled hosted payment and webhook before relying on this setup.'),
        ];
    }

    private function flag(string $path, int $id): bool
    {
        return $this->scope->isSetFlag($path, ScopeInterface::SCOPE_STORE, $id);
    }

    private function state(bool $flag): Phrase
    {
        return $flag ? __('On') : __('Off');
    }

    /**
     * @param list<string> $jobs
     * @return array<string, array<string, string>>
     */
    private function latestResults(array $jobs, string $since, string $until): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('cron_schedule');
        $columns = ['job_code', 'status', 'scheduled_at'];
        $slices = [];
        foreach ($jobs as $job) {
            foreach ([Schedule::STATUS_SUCCESS, Schedule::STATUS_ERROR, Schedule::STATUS_MISSED] as $status) {
                $slice = $db->select()->from($table, $columns)
                    ->where('job_code = ?', $job)
                    ->where('status = ?', $status)
                    ->where('scheduled_at >= ?', $since)
                    ->where('scheduled_at <= ?', $until)
                    ->order('scheduled_at DESC')
                    ->limit(1);
                // Keep each ORDER BY and LIMIT inside its own derived table.
                $slices[] = $db->select()->from(['latest' => $slice], $columns);
            }
        }

        $latest = [];
        $query = $db->select()->union($slices, Select::SQL_UNION_ALL);
        foreach ($db->fetchAll($query) as $row) {
            $latest[$row['job_code']][$row['status']] = $row['scheduled_at'];
        }
        return $latest;
    }
}
