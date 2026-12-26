<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Notification\Mailer;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\Mail\TransportInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NotificationMailerTest extends TestCase
{
    #[DataProvider('recipients')]
    public function testUsesOnlyScopedRecipientAndSafeVariables(
        string $actor,
        string $expectedRecipient,
        string $expectedTemplate,
        bool $throwOnSend
    ): void {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->expects($actor === 'buyer' ? self::once() : self::never())->method('getValue')
            ->with('trans_email/ident_sales/email', 'store', 4)->willReturn('merchant@example.test');

        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->expects(self::once())->method('getStore')->willReturn($store);
        $storeChanges = [];
        $storeManager->expects(self::exactly(2))->method('setCurrentStore')->willReturnCallback(
            static function (int $id) use (&$storeChanges): void {
                $storeChanges[] = $id;
            }
        );

        $transport = $this->createMock(TransportInterface::class);
        $send = $transport->expects(self::once())->method('sendMessage');
        if ($throwOnSend) {
            $send->willThrowException(new \RuntimeException('Send failed'));
        }

        $builder = $this->createMock(TransportBuilder::class);
        $builder->expects(self::once())->method('setTemplateIdentifier')->with($expectedTemplate)->willReturnSelf();
        $builder->expects(self::once())->method('setTemplateOptions')->with(['area' => 'frontend', 'store' => 4])
            ->willReturnSelf();
        $builder->expects(self::once())->method('setTemplateVars')->with(['request_id' => '17', 'revision' => '2'])
            ->willReturnSelf();
        $builder->expects(self::once())->method('setFromByScope')->with('sales', 4)->willReturnSelf();
        $builder->expects(self::once())->method('addTo')->with($expectedRecipient)->willReturnSelf();
        $builder->expects(self::once())->method('getTransport')->willReturn($transport);
        $factory = $this->createMock(TransportBuilderFactory::class);
        $factory->expects(self::once())->method('create')->willReturn($builder);

        $mailer = new Mailer($factory, $scopeConfig, $storeManager);
        try {
            $mailer->send([
                'request_id' => 17,
                'version' => 2,
                'store_id' => 4,
                'actor_type' => $actor,
                'customer_email' => 'buyer@example.test',
                'message' => 'Private negotiation text',
            ]);
            self::assertFalse($throwOnSend, 'Expected the simulated transport error.');
        } catch (\RuntimeException $exception) {
            self::assertTrue($throwOnSend);
            self::assertSame('Send failed', $exception->getMessage());
        }
        self::assertSame([4, 1], $storeChanges);
    }

    public static function recipients(): iterable
    {
        yield 'buyer notice' => ['seller', 'buyer@example.test', 'kramkit_requestquote_update_buyer', false];
        yield 'merchant notice' => ['buyer', 'merchant@example.test', 'kramkit_requestquote_update_merchant', false];
        yield 'cleanup on send error' => ['seller', 'buyer@example.test', 'kramkit_requestquote_update_buyer', true];
    }
}
