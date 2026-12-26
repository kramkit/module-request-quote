<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Margin;

use KramKit\RequestQuote\Model\Admin\ProposalFields;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\OfferCalculator;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;

class Guard
{
    private const TABLE = 'kramkit_rfq_margin_exception';

    public function __construct(
        private readonly Config $config,
        private readonly AuthorizationInterface $authorization,
        private readonly Requests $requests,
        private readonly CatalogCosts $costs,
        private readonly Calculator $calculator,
        private readonly OfferCalculator $offers
    ) {
    }

    public function canView(): bool
    {
        return $this->authorization->isAllowed('KramKit_RequestQuote::view')
            && $this->authorization->isAllowed('KramKit_RequestQuote::view_margin');
    }

    public function canOverride(int $storeId): bool
    {
        return $this->config->marginEnabled($storeId) && $this->canView()
            && $this->authorization->isAllowed('KramKit_RequestQuote::manage')
            && $this->authorization->isAllowed('KramKit_RequestQuote::override_margin');
    }

    /** Call under the request lock in the same transaction that will publish the offer. */
    public function assertOffer(
        array $request,
        array $items,
        array $offer,
        int $adminId,
        mixed $exceptionReason = null
    ): void {
        $storeId = (int)$request['store_id'];
        if (!$this->config->marginEnabled($storeId)) {
            return;
        }

        $result = $this->evaluateLocked($request, $items, $offer);
        if (!$result['below_floor']) {
            return;
        }
        if ($this->config->independentApproval($storeId)) {
            throw new LocalizedException(__('Submit the margin exception for independent review before publishing.'));
        }
        if (!$this->canOverride($storeId)) {
            throw new LocalizedException(__('The offer is below the minimum gross margin. Revise the offer prices.'));
        }

        $reason = ProposalFields::message($exceptionReason);
        $reason = $reason === null ? '' : trim(str_replace(["\r\n", "\r"], "\n", $reason));
        if (!preg_match('/[^\s\p{Cf}]/u', $reason)) {
            throw new LocalizedException(__('To publish a margin exception, add a private reason of up to 2,000 characters.'));
        }

        $this->auditLocked($request, $adminId, $reason, $result);
    }

    /** Re-read catalog costs inside the request transaction, including when deciding an exception. */
    public function evaluateLocked(array $request, array $items, array $offer): array
    {
        return $this->evaluate($request, $items, $offer, true);
    }

    /** Initial offers have no buyer request against which to approve an exception. */
    public function requireFloor(array $request, array $items, array $offer, bool $lock): void
    {
        if ($this->config->marginEnabled((int)$request['store_id'])
            && $this->evaluate($request, $items, $offer, $lock)['below_floor']
        ) {
            throw new LocalizedException(__('The offer is below the minimum gross margin. Revise the offer prices.'));
        }
    }

    private function evaluate(array $request, array $items, array $offer, bool $lock): array
    {
        $storeId = (int)$request['store_id'];
        $floor = $this->floor($storeId);
        $costs = $this->costs->forRequest($request, $items, $lock);
        $result = $this->calculator->summarize($items, $costs, $offer, $floor, $request['currency']);
        if ($result['missing_costs']) {
            throw new LocalizedException(__('An offer cannot be published until every line has a verifiable catalog cost.'));
        }
        return $result;
    }

    public function auditLocked(array $request, int $adminId, string $reason, array $result): void
    {
        $this->requests->connection()->insert($this->requests->table(self::TABLE), [
            'request_id' => (int)$request['request_id'],
            'version' => (int)$request['version'] + 1,
            'admin_id' => $adminId,
            'reason' => $reason,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'snapshot' => json_encode($result, JSON_THROW_ON_ERROR),
        ]);
    }

    /** Prices come from the current staff form, saved proposal or latest offer. */
    public function preview(array $request, array $prices): ?array
    {
        $storeId = (int)$request['store_id'];
        if (!$this->canView() || !$this->config->marginEnabled($storeId)) {
            return null;
        }

        $floor = $this->floor($storeId);
        $items = $this->requests->items((int)$request['request_id']);
        $costs = $this->costs->forRequest($request, $items);
        $priceError = null;
        try {
            $offer = $this->offers->calculate($items, $prices);
            if ($this->config->checkoutEnabled($storeId)) {
                try {
                    $this->offers->requireCheckoutPrecision($offer);
                } catch (LocalizedException $exception) {
                    $priceError = $exception->getMessage();
                }
            }
        } catch (LocalizedException $exception) {
            $offer = ['items' => []];
            foreach ($items as $item) {
                $id = (int)$item['item_id'];
                $price = $prices[$id] ?? '';
                if ($price === '') {
                    continue;
                }
                try {
                    $offer['items'] += $this->offers->calculate([$item], [$id => $price])['items'];
                } catch (LocalizedException $lineException) {
                    $priceError = $lineException->getMessage();
                }
            }
            if (count($offer['items']) === count($items)) {
                $priceError = $exception->getMessage();
            }
        }
        return $this->calculator->summarize($items, $costs, $offer, $floor, $request['currency'])
            + ['price_error' => $priceError];
    }

    public function history(array $request): array
    {
        if (!$this->canView()) {
            return [];
        }

        $db = $this->requests->connection();
        $rows = $db->fetchAll($db->select()->from($this->requests->table(self::TABLE))
            ->where('request_id = ?', (int)$request['request_id'])
            ->where('version <= ?', (int)$request['version'])
            ->order('version ASC'));
        foreach ($rows as &$row) {
            $row['snapshot'] = json_decode($row['snapshot'], true, 16, JSON_THROW_ON_ERROR);
        }
        return $rows;
    }

    private function floor(int $storeId): string
    {
        $floor = $this->config->minimumGrossMargin($storeId);
        if (!preg_match('/^[0-9]{1,3}(?:\.[0-9]{1,4})?$/D', $floor) || bccomp($floor, '100', 4) > 0) {
            throw new LocalizedException(__('Configure a minimum gross margin from 0 to 100 percent for this store view.'));
        }
        return $floor;
    }
}
