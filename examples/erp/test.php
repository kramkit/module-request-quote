<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/import.php';

if ($argc !== 2 || !is_dir($argv[1])) {
    fwrite(STDERR, "Pass an empty temporary directory.\n");
    exit(1);
}

function fixtureEvent(int $version, string $action, int $timestamp, int $store = 1): array
{
    return [
        'event_id' => "$store-42-$version", 'store_id' => $store, 'request_id' => 42,
        'version' => $version, 'occurred_at' => gmdate('Y-m-d H:i:s', $timestamp),
        'actor_type' => 'buyer', 'action' => $action, 'currency' => 'EUR',
        'subtotal' => '170.0000', 'expires_at' => null,
        'order_id' => $action === 'order' ? 84 : null,
        'order_increment_id' => $action === 'order' ? '000000084' : null,
        'accepted_version' => $action === 'order' ? 2 : null,
    ];
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Fixture assertion failed: ' . $message);
    }
}

function expectFailure(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        return;
    }
    throw new RuntimeException('Expected failure: ' . $message);
}

$path = $argv[1] . '/events.sqlite';
$from = 1767225600;
$until = 1767312000;
$first = [
    'items' => [fixtureEvent(1, 'submit', $from + 100), fixtureEvent(2, 'accept', $from + 200)],
    'next_after' => '1-' . $from . '-' . $until . '-' . ($from + 200) . '-42-2',
];
$second = ['items' => [fixtureEvent(3, 'order', $from + 200)], 'next_after' => null];
$importer = new QuoteImporter($path, 'shop', 1, $from, $until);
expectFailure(function () use ($importer, $first): void {
    $importer->run(function ($after) use ($first) {
        if ($after === null) {
            return $first;
        }
        throw new RuntimeException('Simulated outage');
    });
}, 'interrupted page');

$db = new PDO('sqlite:' . $path);
check((int)$db->query('SELECT COUNT(*) FROM events')->fetchColumn() === 2, 'first page committed');
check($db->query('SELECT cursor FROM checkpoints')->fetchColumn() === $first['next_after'], 'cursor committed');
$importer->run(function ($after) use ($first, $second) {
    check($after === $first['next_after'], 'resume at saved cursor');
    return $second;
});
check((int)$db->query('SELECT COUNT(*) FROM events')->fetchColumn() === 3, 'resume adds final event');
check((int)$db->query('SELECT complete FROM checkpoints')->fetchColumn() === 1, 'window complete');
$importer->run(fn($after) => $after === null ? $first : $second, true);
check((int)$db->query('SELECT COUNT(*) FROM events')->fetchColumn() === 3, 'replay is idempotent');
$state = $db->query('SELECT * FROM requests')->fetch(PDO::FETCH_ASSOC);
check((int)$state['latest_version'] === 3 && $state['order_increment_id'] === '000000084', 'order projection');

$oldFrom = $from - 86400;
$older = new QuoteImporter($path, 'shop', 1, $oldFrom, $from);
$older->run(fn($after) => ['items' => [fixtureEvent(1, 'submit', $oldFrom + 10)]]);
$state = $db->query('SELECT * FROM requests')->fetch(PDO::FETCH_ASSOC);
check((int)$state['latest_version'] === 3 && $state['order_increment_id'] === '000000084', 'older window');

$storeTwo = new QuoteImporter($path, 'shop', 2, $from, $until);
$storeTwo->run(fn($after) => ['items' => [fixtureEvent(1, 'submit', $from + 100, 2)]]);
check((int)$db->query('SELECT COUNT(*) FROM requests')->fetchColumn() === 2, 'separate store projection');
check((int)$db->query('SELECT COUNT(*) FROM events')->fetchColumn() === 4, 'separate store event');
$otherInstallation = new QuoteImporter($path, 'other-shop', 1, $from, $until);
$otherInstallation->run(fn($after) => ['items' => [fixtureEvent(1, 'submit', $from + 100)]]);
check((int)$db->query('SELECT COUNT(*) FROM requests')->fetchColumn() === 3, 'separate installation projection');

$invalidFrom = $until;
$invalidUntil = $until + 86400;
$invalid = fixtureEvent(4, 'cancel', $invalidFrom + 10);
$invalid['store_id'] = 2;
$bad = new QuoteImporter($path, 'shop', 1, $invalidFrom, $invalidUntil);
$badPages = [
    ['items' => [$invalid]],
    ['items' => 'bad'],
    ['items' => [fixtureEvent(4, 'cancel', $invalidFrom + 10)], 'next_after' => 'bad'],
    ['items' => [fixtureEvent(4, 'cancel', $invalidFrom + 10), fixtureEvent(4, 'cancel', $invalidFrom + 10)]],
];
foreach ($badPages as $page) {
    expectFailure(fn() => $bad->run(fn($after) => $page), 'invalid page');
}
check((int)$db->query('SELECT COUNT(*) FROM events')->fetchColumn() === 5, 'invalid pages do not write');

// A second worker completes and replays the same window before the first worker commits.
// Cursor alone returns to null; the generation still reveals the intervening work.
$raceFrom = $invalidUntil;
$raceUntil = $raceFrom + 86400;
$workerA = new QuoteImporter($path, 'shop', 1, $raceFrom, $raceUntil);
$workerB = new QuoteImporter($path, 'shop', 1, $raceFrom, $raceUntil);
$racePage = ['items' => [fixtureEvent(5, 'cancel', $raceFrom + 10)]];
expectFailure(function () use ($workerA, $workerB, $racePage): void {
    $workerA->run(function ($after) use ($workerB, $racePage) {
        $workerB->run(fn($cursor) => $racePage);
        // Reset the completed window, then simulate a fetch interruption after reset.
        expectFailure(fn() => $workerB->run(function () {
            throw new RuntimeException('Simulated replay interruption');
        }, true), 'replay interruption');
        return $racePage;
    });
}, 'checkpoint generation detects concurrent replay');
$workerA->run(fn($after) => $racePage);
check((int)$db->query("SELECT complete FROM checkpoints WHERE window_from=$raceFrom AND store_id=1")->fetchColumn() === 1,
    'retry completes after concurrent change');

echo "Offline importer checks passed.\n";
