<?php
declare(strict_types=1);

// This example is a CLI program; keep the source and database outside the webroot.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class QuoteImporter
{
    private PDO $db;

    public function __construct(
        string $path,
        private string $installation,
        private int $store,
        private int $from,
        private int $until
    )
    {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,80}$/D', $installation) || $store < 1 || $from < 1
            || $until <= $from || $until - $from > 2678400 || $until > time()
        ) {
            throw new RuntimeException('Invalid installation, store, or fixed window.');
        }
        $this->db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout=5000; PRAGMA journal_mode=DELETE; PRAGMA synchronous=FULL');
        $this->createSchema();
    }

    private function createSchema(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS checkpoints (
                installation TEXT NOT NULL, store_id INTEGER NOT NULL,
                window_from INTEGER NOT NULL, window_until INTEGER NOT NULL,
                cursor TEXT, complete INTEGER NOT NULL DEFAULT 0, generation INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (installation, store_id, window_from, window_until)
            );
            CREATE TABLE IF NOT EXISTS events (
                installation TEXT NOT NULL, event_id TEXT NOT NULL, store_id INTEGER NOT NULL,
                request_id INTEGER NOT NULL, version INTEGER NOT NULL, occurred_at TEXT NOT NULL,
                actor_type TEXT NOT NULL, action TEXT NOT NULL, currency TEXT NOT NULL, subtotal TEXT,
                expires_at TEXT, order_id INTEGER, order_increment_id TEXT, accepted_version INTEGER,
                PRIMARY KEY (installation, event_id)
            );
            CREATE INDEX IF NOT EXISTS events_chronological
                ON events (installation, store_id, occurred_at, request_id, version);
            CREATE TABLE IF NOT EXISTS requests (
                installation TEXT NOT NULL, store_id INTEGER NOT NULL, request_id INTEGER NOT NULL,
                latest_version INTEGER NOT NULL, latest_action TEXT NOT NULL, latest_occurred_at TEXT NOT NULL,
                currency TEXT NOT NULL, subtotal TEXT, order_version INTEGER, order_id INTEGER,
                order_increment_id TEXT, accepted_version INTEGER,
                PRIMARY KEY (installation, store_id, request_id)
            );
            SQL);
        // Serialize the migration when two workers open an older database at once.
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $columns = $this->db->query('PRAGMA table_info(checkpoints)')->fetchAll(PDO::FETCH_COLUMN, 1);
            if (!in_array('generation', $columns, true)) {
                $this->db->exec('ALTER TABLE checkpoints ADD COLUMN generation INTEGER NOT NULL DEFAULT 0');
            }
            $this->db->exec('COMMIT');
        } catch (Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    private function key(): array
    {
        return [$this->installation, $this->store, $this->from, $this->until];
    }

    private function checkpoint(): array
    {
        $query = $this->db->prepare(
            'SELECT cursor, complete, generation FROM checkpoints '
            . 'WHERE installation=? AND store_id=? AND window_from=? AND window_until=?'
        );
        $query->execute($this->key());
        return $query->fetch(PDO::FETCH_ASSOC);
    }

    public function run(callable $fetch, bool $replay = false): void
    {
        $query = $this->db->prepare(
            'INSERT OR IGNORE INTO checkpoints (installation, store_id, window_from, window_until) VALUES (?,?,?,?)'
        );
        $query->execute($this->key());
        if ($replay) {
            $query = $this->db->prepare(
                'UPDATE checkpoints SET cursor=NULL, complete=0, generation=generation+1 '
                . 'WHERE installation=? AND store_id=? AND window_from=? AND window_until=? AND complete=1'
            );
            $query->execute($this->key());
        }
        while (true) {
            $checkpoint = $this->checkpoint();
            if ((int)$checkpoint['complete'] === 1) {
                return;
            }
            $cursor = $checkpoint['cursor'];
            [$items, $next] = $this->validatePage($fetch($cursor), $cursor);
            $this->commitPage($items, $cursor, (int)$checkpoint['generation'], $next);
        }
    }

    private function commitPage(array $items, ?string $cursor, int $generation, ?string $next): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $current = $this->checkpoint();
            if ($current['cursor'] !== $cursor || (int)$current['complete'] !== 0
                || (int)$current['generation'] !== $generation
            ) {
                throw new RuntimeException('Checkpoint changed during import; retry the window.');
            }
            $insert = $this->db->prepare(<<<'SQL'
                INSERT INTO events VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ON CONFLICT(installation, event_id) DO UPDATE SET
                    occurred_at=excluded.occurred_at, actor_type=excluded.actor_type,
                    action=excluded.action, currency=excluded.currency, subtotal=excluded.subtotal,
                    expires_at=excluded.expires_at, order_id=excluded.order_id,
                    order_increment_id=excluded.order_increment_id, accepted_version=excluded.accepted_version
                SQL);
            $state = $this->db->prepare(<<<'SQL'
                INSERT INTO requests VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
                ON CONFLICT(installation, store_id, request_id) DO UPDATE SET
                    latest_action=CASE WHEN excluded.latest_version >= latest_version
                        THEN excluded.latest_action ELSE latest_action END,
                    latest_occurred_at=CASE WHEN excluded.latest_version >= latest_version
                        THEN excluded.latest_occurred_at ELSE latest_occurred_at END,
                    currency=CASE WHEN excluded.latest_version >= latest_version THEN excluded.currency ELSE currency END,
                    subtotal=CASE WHEN excluded.latest_version >= latest_version THEN excluded.subtotal ELSE subtotal END,
                    latest_version=MAX(latest_version, excluded.latest_version),
                    order_id=CASE WHEN excluded.order_version IS NOT NULL
                        AND (order_version IS NULL OR excluded.order_version >= order_version)
                        THEN excluded.order_id ELSE order_id END,
                    order_increment_id=CASE WHEN excluded.order_version IS NOT NULL
                        AND (order_version IS NULL OR excluded.order_version >= order_version)
                        THEN excluded.order_increment_id ELSE order_increment_id END,
                    accepted_version=CASE WHEN excluded.order_version IS NOT NULL
                        AND (order_version IS NULL OR excluded.order_version >= order_version)
                        THEN excluded.accepted_version ELSE accepted_version END,
                    order_version=CASE WHEN excluded.order_version IS NOT NULL
                        AND (order_version IS NULL OR excluded.order_version >= order_version)
                        THEN excluded.order_version ELSE order_version END
                SQL);
            foreach ($items as $event) {
                $insert->execute([
                    $this->installation, $event['event_id'], $event['store_id'], $event['request_id'],
                    $event['version'], $event['occurred_at'], $event['actor_type'], $event['action'],
                    $event['currency'], $event['subtotal'], $event['expires_at'], $event['order_id'],
                    $event['order_increment_id'], $event['accepted_version'],
                ]);
                $state->execute([
                    $this->installation, $event['store_id'], $event['request_id'], $event['version'],
                    $event['action'], $event['occurred_at'], $event['currency'], $event['subtotal'],
                    $event['action'] === 'order' ? $event['version'] : null, $event['order_id'],
                    $event['order_increment_id'], $event['accepted_version'],
                ]);
            }
            $query = $this->db->prepare(
                'UPDATE checkpoints SET cursor=?, complete=?, generation=generation+1 '
                . 'WHERE installation=? AND store_id=? AND window_from=? AND window_until=?'
            );
            $query->execute(array_merge([$next, $next === null ? 1 : 0], $this->key()));
            $this->db->exec('COMMIT');
        } catch (Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    private function validatePage(mixed $page, ?string $cursor): array
    {
        if (!is_array($page) || !isset($page['items']) || !is_array($page['items'])
            || !array_is_list($page['items']) || count($page['items']) > 200
        ) {
            throw new RuntimeException('Invalid feed page: expected an items array of at most 200 events.');
        }
        $next = $page['next_after'] ?? null;
        $position = $cursor === null ? null : $this->cursorPosition($cursor);
        foreach ($page['items'] as &$event) {
            if (!is_array($event)) {
                throw new RuntimeException('Invalid event in feed page.');
            }
            $position = $this->validateEvent($event, $position);
        }
        unset($event);
        if ($next !== null && (!is_string($next) || !$page['items'] || $this->cursorPosition($next) !== $position)) {
            throw new RuntimeException('Invalid continuation in feed page.');
        }
        return [$page['items'], $next];
    }

    private function validateEvent(array &$event, ?array $position): array
    {
        foreach (['subtotal', 'expires_at', 'order_id', 'order_increment_id', 'accepted_version'] as $field) {
            $event[$field] = $event[$field] ?? null;
        }
        foreach (['store_id', 'request_id', 'version'] as $field) {
            if (!isset($event[$field]) || !is_int($event[$field]) || $event[$field] < 1
                || $event[$field] > 4294967295
            ) {
                throw new RuntimeException('Invalid event identifiers.');
            }
        }
        $id = $event['store_id'] . '-' . $event['request_id'] . '-' . $event['version'];
        if ($event['store_id'] !== $this->store || ($event['event_id'] ?? null) !== $id) {
            throw new RuntimeException('Invalid event scope or identity.');
        }
        $time = $this->date($event['occurred_at'] ?? null);
        if ($time < $this->from || $time >= $this->until
            || !in_array($event['action'] ?? null, ['submit', 'offer', 'counter', 'decline', 'cancel', 'accept', 'order'], true)
            || !in_array($event['actor_type'] ?? null, ['buyer', 'seller', 'system'], true)
            || !is_string($event['currency'] ?? null) || !preg_match('/^[A-Z]{3}$/D', $event['currency'])
        ) {
            throw new RuntimeException('Invalid event window, action, actor, or currency.');
        }
        if ($event['subtotal'] !== null && (!is_string($event['subtotal'])
            || !preg_match('/^(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,4})?$/D', $event['subtotal']))
        ) {
            throw new RuntimeException('Invalid event subtotal.');
        }
        if ($event['expires_at'] !== null) {
            $this->date($event['expires_at']);
        }
        $this->validateOrder($event);
        $nextPosition = [$time, $event['request_id'], $event['version']];
        if ($position !== null && $nextPosition <= $position) {
            throw new RuntimeException('Feed is not strictly chronological.');
        }
        return $nextPosition;
    }

    private function validateOrder(array $event): void
    {
        foreach (['order_id', 'accepted_version'] as $field) {
            if ($event[$field] !== null && (!is_int($event[$field])
                || $event[$field] < 1 || $event[$field] > 4294967295)
            ) {
                throw new RuntimeException('Invalid order reference.');
            }
        }
        $increment = $event['order_increment_id'];
        if ($increment !== null && (!is_string($increment) || strlen($increment) < 1 || strlen($increment) > 50
            || !preg_match('//u', $increment) || preg_match('/[\x00-\x1f\x7f]/', $increment))
        ) {
            throw new RuntimeException('Invalid order reference.');
        }
        if ($event['action'] === 'order' && ($event['order_id'] === null || $increment === null
            || $event['accepted_version'] === null || $event['accepted_version'] >= $event['version'])
        ) {
            throw new RuntimeException('Incomplete order reference.');
        }
        if ($event['action'] !== 'order' && ($event['order_id'] !== null || $increment !== null
            || $event['accepted_version'] !== null)
        ) {
            throw new RuntimeException('Unexpected order reference.');
        }
    }

    private function date(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) {
            throw new RuntimeException('Invalid UTC date.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d H:i:s') !== $value) {
            throw new RuntimeException('Invalid UTC date.');
        }
        return $date->getTimestamp();
    }

    private function cursorPosition(string $cursor): array
    {
        if (!preg_match('/^[1-9][0-9]{0,9}(?:-[1-9][0-9]{0,9}){5}$/D', $cursor)) {
            throw new RuntimeException('Invalid continuation.');
        }
        [$store, $from, $until, $time, $id, $version] = array_map('intval', explode('-', $cursor));
        if ($store !== $this->store || $from !== $this->from || $until !== $this->until
            || $time < $from || $time >= $until || $id > 4294967295 || $version > 4294967295
        ) {
            throw new RuntimeException('Invalid continuation scope.');
        }
        return [$time, $id, $version];
    }
}

function fetchPage(string $base, string $storeCode, string $token, int $from, int $until, ?string $cursor): array
{
    $parameters = array_filter(
        ['from' => $from, 'until' => $until, 'limit' => 100, 'after' => $cursor],
        static fn($value) => $value !== null
    );
    $url = $base . '/rest/' . rawurlencode($storeCode) . '/V1/kramkit/quote-events?'
        . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    $body = '';
    $handle = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
            $body .= $chunk;
            return strlen($body) <= 2097152 ? strlen($chunk) : 0;
        },
    ];
    // A proxy must never receive a lab token sent over plaintext loopback HTTP.
    if (parse_url($base, PHP_URL_SCHEME) === 'http') {
        $options[CURLOPT_PROXY] = '';
    }
    curl_setopt_array($handle, $options);
    $ok = curl_exec($handle);
    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if ($ok === false || $status !== 200) {
        throw new RuntimeException('Feed request failed or returned a non-200 status; check access and transport.');
    }
    try {
        $page = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new RuntimeException('Feed returned invalid JSON.');
    }
    if (!is_array($page)) {
        throw new RuntimeException('Invalid feed page.');
    }
    return $page;
}

function environment(): array
{
    $values = [];
    foreach (['ERP_BASE_URL', 'ERP_STORE_CODE', 'ERP_STORE_ID', 'ERP_INSTALLATION',
        'ERP_FROM', 'ERP_UNTIL', 'ERP_DB', 'ERP_TOKEN'] as $key
    ) {
        $value = getenv($key);
        if ($value === false || $value === '') {
            throw new RuntimeException('Missing required environment configuration: ' . $key);
        }
        $values[$key] = $value;
    }
    $base = rtrim($values['ERP_BASE_URL'], '/');
    $parts = parse_url($base);
    if (!$parts || !isset($parts['scheme'], $parts['host']) || isset($parts['user'])
        || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || !in_array($parts['scheme'], ['https', 'http'], true)
        || ($parts['scheme'] === 'http' && (!in_array($parts['host'], ['127.0.0.1', '[::1]'], true)
            || getenv('ERP_ALLOW_LOOPBACK_HTTP') !== '1'))
    ) {
        throw new RuntimeException('Use an HTTPS base URL; HTTP requires explicit loopback opt-in.');
    }
    foreach (['ERP_STORE_ID', 'ERP_FROM', 'ERP_UNTIL'] as $key) {
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $values[$key])) {
            throw new RuntimeException('Invalid numeric configuration: ' . $key);
        }
    }
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $values['ERP_STORE_CODE'])
        || preg_match('/[\x00-\x20\x7f]/', $values['ERP_TOKEN'])
    ) {
        throw new RuntimeException('Invalid store code or token format.');
    }
    $path = $values['ERP_DB'];
    if (!str_starts_with($path, '/') || !is_dir(dirname($path)) || is_link($path)
        || (file_exists($path) && !is_file($path))
    ) {
        throw new RuntimeException('Database must be an absolute regular-file path in a private directory.');
    }
    $values['ERP_BASE_URL'] = $base;
    return $values;
}

function main(): void
{
    $values = environment();
    umask(0077);
    $from = (int)$values['ERP_FROM'];
    $until = (int)$values['ERP_UNTIL'];
    $importer = new QuoteImporter(
        $values['ERP_DB'], $values['ERP_INSTALLATION'], (int)$values['ERP_STORE_ID'], $from, $until
    );
    $importer->run(
        fn($cursor) => fetchPage(
            $values['ERP_BASE_URL'], $values['ERP_STORE_CODE'], $values['ERP_TOKEN'], $from, $until, $cursor
        ),
        getenv('ERP_REPLAY') === '1'
    );
    fwrite(STDOUT, "Window import complete.\n");
}

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        main();
    } catch (Throwable $error) {
        $message = get_class($error) === RuntimeException::class
            ? $error->getMessage() : 'Check configuration and storage.';
        fwrite(STDERR, 'Import failed: ' . $message . "\n");
        exit(1);
    }
}
