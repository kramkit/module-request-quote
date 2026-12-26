<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Api;

use KramKit\RequestQuote\Api\BuyerRequestsInterface;
use KramKit\RequestQuote\Api\Data\CartPreviewInterface;
use KramKit\RequestQuote\Api\Data\CounterLineInterface;
use KramKit\RequestQuote\Api\Data\RequestInterface;
use KramKit\RequestQuote\Api\Data\RequestPageInterface;
use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\CartSnapshot;
use KramKit\RequestQuote\Model\Query;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;

class BuyerRequests implements BuyerRequestsInterface
{
    public const RESPONSE_ACTIONS = ['counter', 'decline', 'cancel'];

    public function __construct(
        private readonly Access $access,
        private readonly Query $query,
        private readonly CartSnapshot $cart,
        private readonly Workflow $workflow
    ) {
    }

    public function getList(int $page = 1): RequestPageInterface
    {
        $this->requireTokenContext();
        if ($page < 1) {
            throw new InputException(__('Enter a positive page number.'));
        }
        $result = $this->query->forBuyer($page);
        return new RequestPage($result['rows'], $result['total'], $page, $result['page_size']);
    }

    public function get(int $requestId): RequestInterface
    {
        $this->requireTokenContext();
        if ($requestId < 1) {
            throw new InputException(__('Enter a positive quote request ID.'));
        }
        return new QuoteRequest($this->query->getForBuyer($requestId));
    }

    public function previewCart(): CartPreviewInterface
    {
        $this->requireTokenContext();
        $preview = $this->cart->preview();
        return new CartPreview($preview['currency'], $preview['fingerprint'], $preview['items']);
    }

    public function submit(string $fingerprint, string $idempotencyKey, string $message = ''): RequestInterface
    {
        $this->requireTokenContext();
        return $this->get($this->workflow->submit($fingerprint, $idempotencyKey, $message));
    }

    public function respond(
        int $requestId,
        int $version,
        string $action,
        string $message = '',
        array $counterLines = []
    ): RequestInterface
    {
        $this->requireTokenContext();
        if ($requestId < 1 || $version < 1) {
            throw new InputException(__('Provide a valid quote request ID and revision.'));
        }
        if (!in_array($action, self::RESPONSE_ACTIONS, true)) {
            throw new InputException(__('Choose counter, decline or cancel.'));
        }

        $lines = array_map(static function (CounterLineInterface $line): array {
            $row = ['item_id' => $line->getItemId()];
            if ($line->getUnitPrice() !== null) {
                $row['unit_price'] = $line->getUnitPrice();
            }
            if ($line->getNote() !== null) {
                $row['note'] = $line->getNote();
            }
            return $row;
        }, $counterLines);
        $this->workflow->respond($requestId, $version, $action, $message, $lines);
        return $this->get($requestId);
    }

    private function requireTokenContext(): void
    {
        if (!$this->access instanceof TokenAccess) {
            throw new AuthorizationException(__('Sign in with a customer token to manage quote requests.'));
        }
    }
}
