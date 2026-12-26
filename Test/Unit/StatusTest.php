<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Status;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class StatusTest extends TestCase
{
    public function testOnlyThePartyWhoseTurnItIsMayChangeAnOffer(): void
    {
        $matrix = [
            'submitted' => ['buyer' => ['cancel' => 'cancelled'], 'seller' => ['offer' => 'offered', 'decline' => 'declined']],
            'countered' => ['buyer' => ['cancel' => 'cancelled'], 'seller' => ['offer' => 'offered', 'decline' => 'declined']],
            'expired' => ['buyer' => ['cancel' => 'cancelled'], 'seller' => ['offer' => 'offered', 'decline' => 'declined']],
            'offered' => ['buyer' => ['accept' => 'accepted', 'counter' => 'countered', 'decline' => 'declined']],
        ];
        foreach (array_merge(Status::all(), ['unrecognized']) as $state) {
            self::assertSame(array_keys($matrix[$state]['seller'] ?? []), Status::sellerActions($state));
            self::assertSame(array_keys($matrix[$state]['buyer'] ?? []), Status::buyerActions($state));
            foreach (['buyer', 'seller', 'guest'] as $actor) {
                foreach (['submit', 'offer', 'accept', 'counter', 'cancel', 'decline', 'invalid'] as $action) {
                    $expected = $matrix[$state][$actor][$action] ?? null;
                    try {
                        self::assertSame($expected, Status::next($state, $actor, $action));
                    } catch (LocalizedException) {
                        self::assertNull($expected, "$actor should be able to $action in $state");
                    }
                }
            }
        }
    }

    public function testExpiryUsesTheDeadlineAndPreservesTerminalStates(): void
    {
        $deadline = '2027-01-01 00:00:00';
        self::assertSame('offered', Status::effective('offered', $deadline, '2026-12-31 23:59:59'));
        self::assertSame('expired', Status::effective('offered', $deadline, $deadline));
        self::assertSame('expired', Status::effective('offered', null, $deadline));
        self::assertSame('expired', Status::effective('offered', $deadline, '2027-01-01 00:00:01'));
        foreach (['accepted', 'cancelled', 'declined', 'submitted', 'countered'] as $state) {
            self::assertSame($state, Status::effective($state, $deadline, '2027-01-01 00:00:01'));
        }
    }
}
