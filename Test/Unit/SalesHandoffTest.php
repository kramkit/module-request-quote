<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Admin\Handoff;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\Authorization\PolicyInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SalesHandoffTest extends TestCase
{
    private const REQUEST = ['request_id' => 22, 'store_id' => 2, 'version' => 5];

    private ?array $stored = null;

    private function fixture(int $editor = 10, bool $enabled = true): Handoff
    {
        $db = $this->createStub(Mysql::class);
        $renderer = $this->createStub(SelectRenderer::class);
        $db->method('select')->willReturnCallback(static fn () => new Select($db, $renderer));
        $db->method('quoteInto')->willReturnCallback(
            static fn (string $condition, int|string $value): string => str_replace('?', (string)$value, $condition)
        );
        $db->method('fetchRow')->willReturnCallback(function (Select $select): array|false {
            self::assertStringContainsString('h.request_id = 22', implode(' ', $select->getPart(Select::WHERE)));
            if ($this->stored === null) {
                return false;
            }
            return $this->stored + [
                'owner_username' => $this->stored['owner_id'] === 11 ? 'sales' : null,
                'editor_username' => $this->stored['admin_id'] === 10 ? 'manager' : 'colleague',
            ];
        });
        $db->method('fetchAll')->willReturnCallback(static function (Select $select): array {
            $where = implode(' ', $select->getPart(Select::WHERE));
            self::assertStringContainsString('u.is_active = 1', $where);
            self::assertStringContainsString('ur.user_type = 2', $where);
            self::assertStringContainsString('ur.role_type = U', $where);
            self::assertStringContainsString('g.role_type = G', $where);
            $roles = [
                11 => ['user_id' => 11, 'acl_role_id' => 40, 'username' => 'sales'],
                12 => ['user_id' => 12, 'acl_role_id' => 41, 'username' => 'reader'],
                14 => ['user_id' => 14, 'acl_role_id' => 42, 'username' => 'seller-without-view'],
            ];
            if (preg_match('/u.user_id = ([0-9]+)/', $where, $match)) {
                self::assertTrue($select->getPart(Select::FOR_UPDATE));
                return isset($roles[$match[1]]) ? [$roles[$match[1]]] : [];
            }
            return array_values($roles);
        });
        $db->method('insertOnDuplicate')->willReturnCallback(function (string $table, array $row): int {
            self::assertSame('kramkit_rfq_handoff', $table);
            $this->stored = $row;
            return 1;
        });

        $requests = $this->createStub(Requests::class);
        $requests->method('connection')->willReturn($db);
        $requests->method('select')->willReturnCallback(static fn () => $db->select());
        $requests->method('transaction')->willReturnCallback(static fn ($write) => $write($db));
        $requests->method('get')->willReturnCallback(static function (Select $select, int $id): array {
            self::assertSame(self::REQUEST['request_id'], $id);
            self::assertTrue($select->getPart(Select::FOR_UPDATE));
            return self::REQUEST;
        });
        $requests->method('table')->willReturnArgument(0);

        $access = $this->createStub(Access::class);
        $access->method('seller')->willReturnCallback(static function (bool $manage) use ($editor): int {
            self::assertTrue($manage);
            if ($editor === 0) {
                throw new AuthorizationException(__('Permission denied.'));
            }
            return $editor;
        });
        if (!$enabled) {
            $access->method('requireEnabled')->willThrowException(new LocalizedException(__('Store disabled.')));
        }
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn($enabled);
        $policy = $this->createStub(PolicyInterface::class);
        $policy->method('isAllowed')->willReturnCallback(static function (string $role, string $permission): bool {
            return match ($role) {
                '40' => true,
                '41' => $permission === 'KramKit_RequestQuote::view',
                '42' => $permission === 'KramKit_RequestQuote::manage',
                default => false,
            };
        });
        return new Handoff($requests, $access, $config, $policy);
    }

    public function testPersistsOwnershipAndPrivateNoteWithEditorAndTime(): void
    {
        $handoff = $this->fixture();
        self::assertSame([11 => 'sales'], $handoff->load(self::REQUEST)['assignees']);
        $handoff->save(22, 5, 0, 11, "Réviser le prix\r\n価格");
        $loaded = $this->fixture(21)->load(self::REQUEST);
        self::assertSame(1, $loaded['revision']);
        self::assertSame(11, $loaded['owner_id']);
        self::assertSame('sales', $loaded['owner_username']);
        self::assertSame("Réviser le prix\n価格", $loaded['note']);
        self::assertSame(10, $loaded['editor_id']);
        self::assertSame('manager', $loaded['editor_username']);
        self::assertMatchesRegularExpression('/^[0-9-]{10} [0-9:]{8}$/', $loaded['updated_at']);
    }

    public function testReleasingOwnerAndClearingNoteRejectsAStaleEdit(): void
    {
        $handoff = $this->fixture();
        $handoff->save(22, 5, 0, 11, 'Please review');
        $this->fixture(21)->save(22, 5, 1, null, '');
        self::assertSame(2, $this->stored['revision']);
        self::assertSame(21, $this->stored['admin_id']);
        self::assertSame('', $this->stored['note']);
        self::assertNull($this->stored['owner_id']);

        $this->expectExceptionMessage('The sales handoff has changed.');
        $handoff->save(22, 5, 1, 11, 'Stale edits');
    }

    public function testRejectsAStaleQuoteVersion(): void
    {
        $this->expectExceptionMessage('This request has changed.');
        $this->fixture()->save(22, 4, 0, 11, 'Needs review');
    }

    #[DataProvider('ineligibleOwners')]
    public function testCannotAssignToAnIneligibleAdministrator(int $owner): void
    {
        $this->expectExceptionMessage('Choose an active administrator who can manage quote requests.');
        $this->fixture()->save(22, 5, 0, $owner, '');
    }

    public static function ineligibleOwners(): array
    {
        return [[12], [13], [14], [999]];
    }

    public function testStaffWithoutManageCannotReadTheNoteOrAssignOwnership(): void
    {
        $this->fixture()->save(22, 5, 0, 11, 'Private note');
        $readOnly = $this->fixture(0);
        self::assertNull($readOnly->load(self::REQUEST));
        $this->expectException(AuthorizationException::class);
        $readOnly->save(22, 5, 1, null, '');
    }

    public function testDisabledStoreKeepsNotesReadableToManagersAndRejectsWrites(): void
    {
        $this->fixture()->save(22, 5, 0, 11, 'Private note');
        $readOnly = $this->fixture(21, false);
        $loaded = $readOnly->load(self::REQUEST);
        self::assertSame('Private note', $loaded['note']);
        self::assertFalse($loaded['editable']);
        self::assertSame([], $loaded['assignees']);
        $this->expectExceptionMessage('Store disabled.');
        $readOnly->save(22, 5, 1, null, '');
    }

    public function testDoesNotWriteARevisionIfTheHandoffIsUnchanged(): void
    {
        $handoff = $this->fixture();
        $handoff->save(22, 5, 0, null, '');
        self::assertNull($this->stored);
        $handoff->save(22, 5, 0, 11, "Private\r\nnote");
        $this->fixture(21)->save(22, 5, 1, 11, "Private\nnote");
        self::assertSame(1, $this->stored['revision']);
        self::assertSame(10, $this->stored['admin_id']);
    }

    public function testRejectsAnOversizedInternalNote(): void
    {
        $this->expectExceptionMessage('Enter a plain-text internal note of up to 2,000 characters.');
        $this->fixture()->save(22, 5, 0, null, str_repeat('界', 2001));
    }
}
