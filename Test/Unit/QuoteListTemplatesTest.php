<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Basket\Items;
use KramKit\RequestQuote\Model\Basket\Products;
use KramKit\RequestQuote\Model\Basket\Storage;
use KramKit\RequestQuote\Model\Basket\Templates;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class QuoteListTemplatesTest extends TestCase
{
    private const SCOPE = ['customer_id' => 5, 'store_id' => 2];
    private const LINE = [
        'product_id' => 37, 'sku' => 'HANDLE-4', 'name' => 'Handle', 'selection' => ['options' => ['8' => 'Black']],
        'qty' => '2', 'target_price' => '12.25', 'options' => 'Black', 'buyer_note' => 'Lyon',
    ];
    private const BASKET = ['revision' => 7, 'fingerprint' => 'fingerprint', 'currency' => 'EUR'];

    private Mysql&MockObject $db;
    private Storage&MockObject $storage;
    private Products&MockObject $products;

    public function testListingLoadsOnlyTemplateMetadata(): void
    {
        $service = $this->fixture([], write: false);
        $this->products->expects(self::never())->method('validate');
        $this->storage->expects(self::never())->method('read');
        $metadata = ['template_id' => '11', 'name' => 'Restock', 'currency' => 'EUR', 'revision' => '3'];
        $this->db->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (Select $select) use ($metadata): array {
                self::assertOwner($select);
                self::assertSame(array_keys($metadata), array_column($select->getPart(Select::COLUMNS), 1));
                return [$metadata];
            }
        );
        self::assertSame([$metadata], $service->listing());
    }

    public function testPreviewReadsOneScopedTemplateWithTheActiveListRevision(): void
    {
        $lines = $this->lines();
        $service = $this->fixture([], $this->stored($lines), write: false);
        $this->db->expects(self::never())->method('update');
        $this->products->expects(self::never())->method('validate');
        $this->storage->expects(self::never())->method('write');
        $data = $service->preview(11);
        self::assertSame(7, $data['basket_revision']);
        self::assertSame('Restock', $data['list_template']['name']);
        self::assertSame('3', $data['list_template']['revision']);
        self::assertSame($lines, $data['list_template']['items']);
        self::assertSame('Template message', $data['list_template']['message']);
        self::assertArrayNotHasKey('payload', $data['list_template']);
    }

    public function testPreviewRejectsMissingAndUnownedTemplatesBeforeReadingTheBasket(): void
    {
        $service = $this->fixture([], write: false);
        $this->db->expects(self::never())->method('update');
        $this->products->expects(self::never())->method('validate');
        $this->storage->expects(self::never())->method('read');
        $this->expectException(NoSuchEntityException::class);
        $service->preview(11);
    }

    public function testCreateSerializesCurrentlyEditedValuesAndTrustedSelections(): void
    {
        $line = $this->lines()[0];
        $service = $this->fixture([$line]);
        $post = [
            'template_name' => ' Réassort – 東京 ',
            'lines' => [$line['key'] => ['qty' => '4.25', 'target_price' => '10', 'buyer_note' => 'Porto', 'sku' => 'FORGED']],
            'message' => 'Send to Porto',
        ];
        $expected = ['qty' => '4.2500', 'target_price' => '10.0000', 'buyer_note' => 'Porto'] + $line;
        $this->products->expects(self::once())->method('validate')->with([$expected]);
        $this->storage->expects(self::never())->method('write');
        $this->db->expects(self::once())->method('fetchOne')->willReturn(false);
        $this->db->expects(self::once())->method('fetchCol')->willReturn([]);
        $this->db->expects(self::once())->method('insert')->willReturnCallback(
            static function (string $table, array $data) use ($expected): int {
                self::assertSame('kramkit_rfq_template', $table);
                self::assertSame(self::SCOPE, array_intersect_key($data, self::SCOPE));
                self::assertSame('Réassort – 東京', $data['name']);
                self::assertSame('EUR', $data['currency']);
                self::assertSame(1, $data['revision']);
                self::assertSame(['items' => [$expected], 'message' => 'Send to Porto'], json_decode($data['payload'], true));
                return 1;
            }
        );
        $service->save(7, 'fingerprint', $post);
    }

    public function testReplacePersistsNewContentsAtNextTemplateRevision(): void
    {
        $line = $this->lines()[0];
        $service = $this->fixture([$line], $this->stored([$line]));
        $this->products->expects(self::once())->method('validate');
        $this->storage->expects(self::never())->method('write');
        $this->db->expects(self::never())->method('insert');
        $this->db->expects(self::once())->method('update')->willReturnCallback(
            static function (string $table, array $data, array $where): int {
                self::assertSame('kramkit_rfq_template', $table);
                self::assertSame(4, $data['revision']);
                self::assertArrayNotHasKey('name', $data);
                self::assertSame('Send to Berlin', json_decode($data['payload'], true)['message']);
                self::assertSame(self::conditions(), $where);
                return 1;
            }
        );
        $service->save(7, 'fingerprint', [
            'lines' => [$line['key'] => ['qty' => '5']], 'message' => 'Send to Berlin',
        ], [11, 3]);
    }

    #[DataProvider('basketMessages')]
    public function testAppendChecksMergedLinesAndPreservesCurrentMessage(bool $hasItems, string $message, string $expected): void
    {
        $incoming = $this->lines();
        $active = $hasItems ? $this->lines(['qty' => '3'] + self::LINE) : [];
        $service = $this->fixture($active, $this->stored($incoming), $message);
        $merged = $hasItems ? [['qty' => '5.0000'] + $incoming[0]] : $incoming;
        $this->db->expects(self::never())->method('update');
        $this->products->expects(self::once())->method('validate')->with($merged);
        $this->storage->expects(self::once())->method('write')->with(
            self::SCOPE,
            $this->basket($active, $message),
            $merged,
            $expected
        );
        $service->append(7, 11, 3);
    }

    public static function basketMessages(): array
    {
        return [[false, '', 'Template message'], [false, 'Keep me', 'Keep me'], [true, '', ''], [true, 'Keep me', 'Keep me']];
    }

    #[DataProvider('invalidAppends')]
    public function testAppendRejectsStaleOrUnavailableTemplates(int $listRevision, int $templateRevision, string $currency): void
    {
        $service = $this->fixture([], ['currency' => $currency] + $this->stored($this->lines()));
        $this->db->expects(self::never())->method('update');
        $this->products->expects(self::never())->method('validate');
        $this->storage->expects(self::never())->method('write');
        $this->expectException(LocalizedException::class);
        $service->append($listRevision, 11, $templateRevision);
    }

    public static function invalidAppends(): array
    {
        return [[6, 3, 'EUR'], [7, 2, 'EUR'], [7, 3, 'USD']];
    }

    public function testFailedCatalogValidationLeavesTheBasketUntouched(): void
    {
        $service = $this->fixture([], $this->stored($this->lines()));
        $this->db->expects(self::never())->method('update');
        $this->products->expects(self::once())->method('validate')
            ->willThrowException(new LocalizedException(__('Product unavailable.')));
        $this->storage->expects(self::never())->method('write');
        $this->expectExceptionMessage('Product unavailable.');
        $service->append(7, 11, 3);
    }

    public function testDeleteUsesOwnerStoreAndReviewedRevision(): void
    {
        $service = $this->fixture([], $this->stored($this->lines()));
        $this->products->expects(self::never())->method('validate');
        $this->storage->expects(self::never())->method('write');
        $this->db->expects(self::once())->method('delete')->with('kramkit_rfq_template', self::conditions())->willReturn(1);
        $service->delete(11, 3);
    }

    public function testDeleteCannotReadOrMutateOutsideTheScopedLookup(): void
    {
        $service = $this->fixture([]);
        $this->products->expects(self::never())->method('validate');
        $this->storage->expects(self::never())->method('write');
        $this->db->expects(self::never())->method('delete');
        $this->expectException(NoSuchEntityException::class);
        $service->delete(11, 3);
    }

    public function testNewTemplateCannotExceedThePerStoreLimit(): void
    {
        $service = $this->fixture($this->lines());
        $this->products->expects(self::never())->method('validate');
        $this->storage->expects(self::never())->method('write');
        $this->db->expects(self::once())->method('fetchCol')->willReturnCallback(static function (Select $select): array {
            self::assertOwner($select);
            return range(1, Templates::LIMIT);
        });
        $this->db->expects(self::never())->method('insert');
        $this->expectException(LocalizedException::class);
        $service->save(7, 'fingerprint', ['template_name' => 'Inventory']);
    }

    private function fixture(array $lines, array|false $template = false, string $message = '', bool $write = true): Templates
    {
        $this->db = $db = $this->createMock(Mysql::class);
        $renderer = $this->createStub(SelectRenderer::class);
        $db->method('select')->willReturnCallback(static fn () => new Select($db, $renderer));
        $db->method('quoteInto')->willReturnCallback(
            static fn (string $condition, int|string $value): string => str_replace('?', (string)$value, $condition)
        );
        $db->method('fetchRow')->willReturnCallback(static function (Select $select) use ($template, $write): array|false {
            self::assertOwner($select);
            self::assertStringContainsString('template_id = 11', implode(' ', $select->getPart(Select::WHERE)));
            self::assertSame($write, (bool)$select->getPart(Select::FOR_UPDATE));
            return $template;
        });
        $requests = $this->createMock(Requests::class);
        $requests->method('connection')->willReturn($db);
        $requests->method('table')->willReturnArgument(0);
        $requests->method('transaction')->willReturnCallback(static fn ($write) => $write($db));
        $requests->expects(self::exactly($write ? 1 : 0))->method('lockBuyer')->with(self::SCOPE['customer_id']);
        $access = $this->createStub(Access::class);
        $access->method('buyer')->willReturn(self::SCOPE);
        $this->storage = $this->createPartialMock(Storage::class, ['read', 'currency', 'write']);
        $this->storage->method('read')->willReturn($this->basket($lines, $message));
        $this->storage->method('currency')->willReturn('EUR');
        $this->products = $this->createMock(Products::class);
        return new Templates($access, $requests, $this->storage, new Items(), $this->products);
    }

    private static function assertOwner(Select $select): void
    {
        $where = implode(' ', $select->getPart(Select::WHERE));
        self::assertStringContainsString('customer_id = 5', $where);
        self::assertStringContainsString('store_id = 2', $where);
    }

    private static function conditions(): array
    {
        return ['customer_id = ?' => 5, 'store_id = ?' => 2, 'template_id = ?' => 11, 'revision = ?' => 3];
    }

    private function basket(array $lines, string $message): array
    {
        return self::BASKET + ['items' => $lines, 'message' => $message];
    }

    private function stored(array $lines): array
    {
        return [
            'template_id' => '11', 'revision' => '3', 'currency' => 'EUR', 'name' => 'Restock',
            'payload' => json_encode(['items' => $lines, 'message' => 'Template message'], JSON_THROW_ON_ERROR),
        ];
    }

    private function lines(array $line = self::LINE): array
    {
        return (new Items())->append([], [$line]);
    }
}
