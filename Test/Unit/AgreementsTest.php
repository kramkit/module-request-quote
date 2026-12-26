<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\Agreements;
use Magento\CheckoutAgreements\Api\CheckoutAgreementsListInterface;
use Magento\CheckoutAgreements\Api\Data\AgreementInterface;
use Magento\CheckoutAgreements\Model\AgreementModeOptions;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\ObjectFactory;
use Magento\Framework\Api\Search\FilterGroupBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AgreementsTest extends TestCase
{
    public function testLoadsActiveStoreTermsAndConvertsHtmlToReadableText(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())->method('isSetFlag')
            ->with('checkout/options/enable_agreements', ScopeInterface::SCOPE_STORE, 3)->willReturn(true);
        $list = $this->createMock(CheckoutAgreementsListInterface::class);
        $list->expects(self::once())->method('getList')->with(self::callback(
            static function (SearchCriteriaInterface $criteria): bool {
                $groups = $criteria->getFilterGroups();
                self::assertCount(2, $groups);
                $store = $groups[0]->getFilters()[0];
                $active = $groups[1]->getFilters()[0];
                return $store->getField() === 'store_id' && $store->getValue() === 3
                    && $active->getField() === 'is_active' && $active->getValue() === 1;
            }
        ))->willReturn([
            $this->agreement(7, true, AgreementModeOptions::MODE_MANUAL, '<p>Read &amp; accept</p><p>Policy</p>'),
            $this->agreement(2, false, AgreementModeOptions::MODE_AUTO, 'Plain text &amp; <example>'),
        ]);
        $agreementService = new Agreements($config, $this->criteriaBuilder(), $list);

        $agreements = $agreementService->getForStore(3);

        self::assertSame([
            2 => ['label' => 'Action', 'content' => 'Plain text &amp; <example>', 'required' => false],
            7 => ['label' => 'Action', 'content' => "Read & accept\nPolicy", 'required' => true],
        ], $agreements);
        $agreementService->validate($agreements, ['7']);
    }

    #[DataProvider('invalidIds')]
    public function testRejectsMissingOrTamperedAgreementSelections(array $selected): void
    {
        $service = new Agreements(
            $this->createStub(ScopeConfigInterface::class),
            $this->criteriaBuilder(),
            $this->createStub(CheckoutAgreementsListInterface::class)
        );
        $this->expectException(LocalizedException::class);
        $service->validate([7 => ['required' => true], 8 => ['required' => false]], $selected);
    }

    public static function invalidIds(): array
    {
        return [[[]], [[8]], [[7, 9]], [['07']], [['7.0']], [[7.0]], [[[7]]]];
    }

    private function criteriaBuilder(): SearchCriteriaBuilder
    {
        $factory = $this->createStub(ObjectFactory::class);
        $factory->method('create')->willReturnCallback(
            static fn (string $class, array $arguments = []) => new $class(...$arguments)
        );
        $filterBuilder = new FilterBuilder($factory);
        return new SearchCriteriaBuilder($factory, new FilterGroupBuilder($factory, $filterBuilder), $filterBuilder);
    }

    private function agreement(int $id, bool $html, int $mode, string $content): AgreementInterface
    {
        $agreement = $this->createStub(AgreementInterface::class);
        $agreement->method('getAgreementId')->willReturn($id);
        $agreement->method('getIsHtml')->willReturn($html);
        $agreement->method('getMode')->willReturn($mode);
        $agreement->method('getCheckboxText')->willReturn('Action');
        $agreement->method('getContent')->willReturn($content);
        return $agreement;
    }
}
