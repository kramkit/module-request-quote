<?php
declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Http;
use Magento\Framework\App\ResourceConnection;

if (PHP_SAPI !== 'cli' || $argc !== 5 || !getenv('RFQ_TEST_DB') || getenv('RFQ_STOREFRONT_TEST') !== '1'
    || !preg_match('/^(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?$/D', $argv[2])
    || !preg_match('#^/(?:[a-z0-9_-]+\.html|checkout/cart/|catalogsearch/result/\?q=[a-z0-9_-]+)?$#iD', $argv[3])
    || !preg_match('/^[0-9]{1,4}$/D', $argv[4])) {
    fwrite(STDERR, "Set RFQ_TEST_DB and RFQ_STOREFRONT_TEST=1 and supply root, loopback host, path and expected action count.\n");
    exit(1);
}
$root = realpath($argv[1]);
if (!$root || !is_file($root . '/app/bootstrap.php')) {
    throw new RuntimeException('The Magento installation was not found.');
}
[, , $host, $path, $expected] = $argv;
$query = (string)parse_url($path, PHP_URL_QUERY);
parse_str($query, $_GET);
$_REQUEST = $_GET;
$_SERVER = [
    'HTTP_HOST' => $host,
    'SERVER_NAME' => explode(':', $host)[0],
    'SERVER_PORT' => (int)(explode(':', $host)[1] ?? 80),
    'SERVER_PROTOCOL' => 'HTTP/1.1',
    'REMOTE_ADDR' => '127.0.0.1',
    'REQUEST_METHOD' => 'GET',
    'REQUEST_URI' => $path,
    'QUERY_STRING' => $query,
    'SCRIPT_NAME' => '/index.php',
    'SCRIPT_FILENAME' => $root . '/pub/index.php',
    'DOCUMENT_ROOT' => $root . '/pub',
] + $_SERVER;
require $root . '/app/bootstrap.php';
$bootstrap = Bootstrap::create(BP, $_SERVER);
$app = $bootstrap->createApplication(Http::class);
$resource = $bootstrap->getObjectManager()->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('RFQ_TEST_DB')) {
    throw new RuntimeException('The test database does not match.');
}

$profiler = $db->getProfiler();
$profiler->setEnabled(true);
$profiler->clear();
$start = hrtime(true);
$response = $app->launch();
$elapsed = (hrtime(true) - $start) / 1e6;
$queries = $profiler->getQueryProfiles() ?: [];
$profiler->setEnabled(false);
$html = (string)$response->getBody();
if ($response->getHttpResponseCode() !== 200 || !str_contains($html, '</html>')) {
    throw new RuntimeException('Expected a rendered storefront page, received HTTP ' . $response->getHttpResponseCode());
}
$prefix = preg_quote($resource->getTableName('kramkit_rfq'), '/');
foreach ($queries as $profile) {
    if (preg_match('/\b(?:FROM|JOIN|UPDATE|INTO)\s+\x60?' . $prefix . '(?:_|\x60|\s|$)/i', $profile->getQuery())) {
        throw new RuntimeException('A storefront page queried a quote request table.');
    }
}
$limit = getenv('RFQ_MAX_SQL');
if ($limit !== false && (!ctype_digit($limit) || count($queries) > (int)$limit)) {
    throw new RuntimeException(sprintf('Expected at most %s SQL statements, observed %d.', $limit, count($queries)));
}
$count = substr_count($html, 'Add to Quote List');
if ($count !== (int)$expected) {
    throw new RuntimeException("Expected $expected quote actions, found $count.");
}
$cache = $response->getHeader('X-Magento-Cache-Debug');
$state = $cache ? $cache->getFieldValue() : 'unknown';
if (getenv('RFQ_EXPECT_CACHE') && $state !== getenv('RFQ_EXPECT_CACHE')) {
    throw new RuntimeException('Unexpected full-page cache state ' . $state);
}
printf(
    "PASS %s %s %d actions, %d SQL, 0 RFQ SQL, %d bytes, %.2f ms\n",
    $path,
    $state,
    $count,
    count($queries),
    strlen($html),
    $elapsed
);
