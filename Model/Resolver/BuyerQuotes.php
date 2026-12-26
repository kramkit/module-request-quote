<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Resolver;

use KramKit\RequestQuote\Api\BuyerRequestsInterface;
use KramKit\RequestQuote\Api\Data\CartPreviewInterface;
use KramKit\RequestQuote\Api\Data\CounterLineInterface;
use KramKit\RequestQuote\Model\Api\CounterLine;
use KramKit\RequestQuote\Api\Data\HistoryEntryInterface;
use KramKit\RequestQuote\Api\Data\LineInterface;
use KramKit\RequestQuote\Api\Data\RequestInterface;
use KramKit\RequestQuote\Api\Data\RequestPageInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\Phrase;

class BuyerQuotes implements ResolverInterface
{
    public function __construct(private readonly BuyerRequestsInterface $requests)
    {
    }

    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null
    ): array {
        $input = $args['input'] ?? [];
        try {
            return match ($field->getName()) {
                'kramkitQuoteRequests' => $this->page($this->requests->getList($args['page'] ?? 1)),
                'kramkitQuoteRequest' => $this->request($this->requests->get($args['request_id'])),
                'kramkitQuoteCartPreview' => $this->preview($this->requests->previewCart()),
                'kramkitSubmitQuoteRequest' => $this->request($this->requests->submit(
                    $input['fingerprint'],
                    $input['idempotency_key'],
                    $input['message'] ?? ''
                )),
                'kramkitRespondToQuoteRequest' => $this->request($this->requests->respond(
                    $input['request_id'],
                    $input['version'],
                    strtolower($input['action']),
                    $input['message'] ?? '',
                    array_map($this->counterLineInput(...), $input['counter_lines'] ?? [])
                )),
                default => throw new \LogicException('Unknown quote request GraphQL field.'),
            };
        } catch (AuthorizationException $exception) {
            throw new GraphQlAuthorizationException($this->phrase($exception), $exception);
        } catch (NoSuchEntityException $exception) {
            throw new GraphQlNoSuchEntityException($this->phrase($exception), $exception);
        } catch (LocalizedException $exception) {
            throw new GraphQlInputException($this->phrase($exception), $exception);
        }
    }

    private function page(RequestPageInterface $page): array
    {
        return [
            'items' => array_map($this->request(...), $page->getItems()),
            'total' => $page->getTotal(),
            'page' => $page->getPage(),
            'page_size' => $page->getPageSize(),
        ];
    }

    private function preview(CartPreviewInterface $preview): array
    {
        return [
            'currency' => $preview->getCurrency(),
            'fingerprint' => $preview->getFingerprint(),
            'items' => array_map($this->line(...), $preview->getItems()),
        ];
    }

    private function request(RequestInterface $request): array
    {
        return [
            'request_id' => $request->getRequestId(),
            'status' => $request->getStatus(),
            'origin' => $request->getOrigin(),
            'currency' => $request->getCurrency(),
            'version' => $request->getVersion(),
            'subtotal' => $request->getSubtotal(),
            'created_at' => $request->getCreatedAt(),
            'updated_at' => $request->getUpdatedAt(),
            'expires_at' => $request->getExpiresAt(),
            'items' => array_map($this->line(...), $request->getItems()),
            'history' => array_map($this->event(...), $request->getHistory()),
            'available_actions' => array_map('strtoupper', $request->getAvailableActions()),
        ];
    }

    private function line(LineInterface $line): array
    {
        return [
            'item_id' => $line->getItemId(),
            'product_id' => $line->getProductId(),
            'sku' => $line->getSku(),
            'name' => $line->getName(),
            'options' => $line->getOptions(),
            'qty' => $line->getQty(),
            'unit_price' => $line->getUnitPrice(),
            'row_total' => $line->getRowTotal(),
            'target_price' => $line->getTargetPrice(),
            'buyer_note' => $line->getBuyerNote(),
        ];
    }

    private function event(HistoryEntryInterface $event): array
    {
        return [
            'version' => $event->getVersion(),
            'action' => $event->getAction(),
            'message' => $event->getMessage(),
            'created_at' => $event->getCreatedAt(),
            'subtotal' => $event->getSubtotal(),
            'expires_at' => $event->getExpiresAt(),
            'counter_lines' => array_map($this->counterLine(...), $event->getCounterLines()),
        ];
    }

    private function counterLineInput(array $input): CounterLineInterface
    {
        $line = new CounterLine();
        $line->setItemId($input['item_id']);
        $line->setUnitPrice($input['unit_price'] ?? null);
        $line->setNote($input['note'] ?? null);
        return $line;
    }

    private function counterLine(CounterLineInterface $line): array
    {
        return [
            'item_id' => $line->getItemId(),
            'unit_price' => $line->getUnitPrice(),
            'note' => $line->getNote(),
        ];
    }

    private function phrase(LocalizedException $exception): Phrase
    {
        return new Phrase($exception->getRawMessage(), $exception->getParameters());
    }
}
