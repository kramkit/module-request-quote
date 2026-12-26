<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Plugin\SkipQuoteGifts;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SkipQuoteGiftsTest extends TestCase
{
    #[DataProvider('quotes')]
    public function testOnlyAnInactiveRequestQuoteSkipsGiftCampaigns(bool $active, ?int $requestId, bool $skip): void
    {
        $quote = $this->createStub(Quote::class);
        $quote->method('getIsActive')->willReturn($active);
        $quote->method('getData')->willReturnCallback(
            static fn (string $key): ?int => $key === 'kramkit_rfq_id' ? $requestId : null
        );
        $campaigns = [['id' => 12]];
        $proceed = static function (Quote $cart) use ($quote, $campaigns, $skip): array {
            self::assertFalse($skip);
            self::assertSame($quote, $cart);
            return $campaigns;
        };

        self::assertSame($skip ? [] : $campaigns, (new SkipQuoteGifts())->aroundActive(new \stdClass(), $proceed, $quote));
    }

    public static function quotes(): array
    {
        return [
            'ordinary cart' => [true, null, false],
            'inactive ordinary quote' => [false, null, false],
            'active marked quote' => [true, 42, false],
            'detached request quote' => [false, 42, true],
        ];
    }
}
