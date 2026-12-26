<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Api\BuyerRequestsInterface;
use KramKit\RequestQuote\Api\Data\CartPreviewInterface;
use KramKit\RequestQuote\Api\Data\LineInterface;
use KramKit\RequestQuote\Api\Data\RequestInterface;
use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Api\TokenAccess;
use KramKit\RequestQuote\Model\Api\HistoryEntry;
use KramKit\RequestQuote\Model\Resolver\BuyerQuotes;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Webapi\Model\Authorization\TokenUserContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GraphQlBuyerQuotesTest extends TestCase
{
    public function testGraphQlUsesBearerTokenContextWithoutSessionFallback(): void
    {
        $config = simplexml_load_file(dirname(__DIR__, 2) . '/etc/graphql/di.xml');
        self::assertNotFalse($config);
        $preference = $config->xpath(sprintf('/config/preference[@for="%s"]/@type', Access::class));
        self::assertSame(TokenAccess::class, (string)$preference[0]);
        $context = $config->xpath(sprintf(
            '/config/type[@name="%s"]/arguments/argument[@name="users"]',
            TokenAccess::class
        ));
        self::assertSame(TokenUserContext::class, (string)$context[0]);
    }

    public function testGraphQlUsesTheSameResponseOperationAndPreservesDecimalStrings(): void
    {
        $response = $this->createStub(RequestInterface::class);
        $response->method('getRequestId')->willReturn(21);
        $response->method('getVersion')->willReturn(4);
        $response->method('getSubtotal')->willReturn('128.9000');
        $response->method('getAvailableActions')->willReturn(['cancel']);

        $service = $this->createMock(BuyerRequestsInterface::class);
        $service->expects(self::once())->method('respond')->with(21, 3, 'counter', 'Earlier dispatch?', self::callback(static function (array $lines): bool {
                return count($lines) === 2 && $lines[0]->getItemId() === 15
                    && $lines[0]->getUnitPrice() === '9.2500' && $lines[1]->getItemId() === 15
                    && $lines[1]->getNote() === 'Earlier?';
            }))
            ->willReturn($response);

        $result = $this->resolve($service, 'kramkitRespondToQuoteRequest', ['input' => [
            'request_id' => 21,
            'version' => 3,
            'action' => 'COUNTER',
            'message' => 'Earlier dispatch?',
            'counter_lines' => [
                ['item_id' => 15, 'unit_price' => '9.2500'],
                ['item_id' => 15, 'note' => 'Earlier?'],
            ],
        ]]);
        self::assertSame(21, $result['request_id']);
        self::assertSame(4, $result['version']);
        self::assertSame('128.9000', $result['subtotal']);
        self::assertSame(['CANCEL'], $result['available_actions']);
    }

    public function testHistoryExposesOnlyBuyerCounterLineFields(): void
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getHistory')->willReturn([new HistoryEntry([
            'version' => 4, 'action' => 'counter', 'message' => '', 'created_at' => '2026-01-01',
            'subtotal' => null, 'expires_at' => null,
            'counter_lines' => [15 => ['unit_price' => '9.2500', 'note' => 'Earlier?', 'private' => 'secret']],
        ])]);
        $service = $this->createStub(BuyerRequestsInterface::class);
        $service->method('get')->willReturn($request);
        $result = $this->resolve($service, 'kramkitQuoteRequest', ['request_id' => 21]);
        self::assertSame([['item_id' => 15, 'unit_price' => '9.2500', 'note' => 'Earlier?']],
            $result['history'][0]['counter_lines']);
    }

    public function testPreviewExposesOnlyTheDocumentedFields(): void
    {
        $line = $this->createStub(LineInterface::class);
        $line->method('getSku')->willReturn('BOLT-10');
        $line->method('getName')->willReturn('Bolt');
        $line->method('getOptions')->willReturn('Engraving: André');
        $line->method('getQty')->willReturn('1.7500');

        $preview = $this->createStub(CartPreviewInterface::class);
        $preview->method('getCurrency')->willReturn('EUR');
        $preview->method('getFingerprint')->willReturn('fingerprint');
        $preview->method('getItems')->willReturn([$line]);

        $service = $this->createStub(BuyerRequestsInterface::class);
        $service->method('previewCart')->willReturn($preview);

        $result = $this->resolve($service, 'kramkitQuoteCartPreview');
        self::assertSame(['currency', 'fingerprint', 'items'], array_keys($result));
        self::assertSame('Engraving: André', $result['items'][0]['options']);
        self::assertSame('1.7500', $result['items'][0]['qty']);
        self::assertArrayNotHasKey('selection', $result['items'][0]);
    }

    #[DataProvider('serviceErrors')]
    public function testServiceErrorsUseGraphQlCategories(string $source, string $target): void
    {
        $service = $this->createStub(BuyerRequestsInterface::class);
        $service->method('get')->willThrowException(new $source(__('Diagnostic message.')));
        $this->expectException($target);
        $this->expectExceptionMessage('Diagnostic message.');
        $this->resolve($service, 'kramkitQuoteRequest', ['request_id' => 21]);
    }

    public static function serviceErrors(): array
    {
        return [
            [AuthorizationException::class, GraphQlAuthorizationException::class],
            [NoSuchEntityException::class, GraphQlNoSuchEntityException::class],
            [InputException::class, GraphQlInputException::class],
        ];
    }

    private function resolve(BuyerRequestsInterface $service, string $name, ?array $args = null): array
    {
        $field = new Field($name, 'KramKitQuoteRequest', false, false);
        return (new BuyerQuotes($service))->resolve($field, null, $this->createStub(ResolveInfo::class), null, $args);
    }
}
