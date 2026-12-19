<?php
declare(strict_types=1);
// Harness for deterministic tests (no HTTP server).
// Args: METHOD URI [TOKEN]
// STDIN: JSON body
// Env: SOCIVERSO_DB_PATH, SOCIVERSO_INSTANCE_DOMAIN, SOCIVERSO_BASE_URL

$_SERVER['REQUEST_METHOD'] = $argv[1] ?? 'GET';
$uri = $argv[2] ?? '/';
$_SERVER['REQUEST_URI'] = $uri;
$_SERVER['HTTP_HOST'] = parse_url(getenv('SOCIVERSO_BASE_URL') ?: 'http://localhost:8000', PHP_URL_HOST) ?: 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_ORIGIN'] = '';
$parsed = parse_url($uri);
$_SERVER['QUERY_STRING'] = $parsed['query'] ?? '';
$_GET = [];
if (!empty($parsed['query'])) parse_str($parsed['query'], $_GET);
$token = $argv[3] ?? '';
if ($token !== '' && $token !== '-') {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
}
$body = stream_get_contents(STDIN);
if ($body === false) $body = '';
$GLOBALS['__TEST_BODY__'] = $body;

ob_start();
register_shutdown_function(function () {
    $out = ob_get_clean();
    $status = http_response_code();
    if ($status === false) $status = 200;
    echo json_encode(['_status' => $status, '_body' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
});

define('SOCIVERSO_NO_AUTO_HANDLE', true);
require dirname(__DIR__) . '/API/HTTP/index.php';

try {
    handle();
} catch (Throwable $e) {
    $msg = $e->getMessage();
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if (($uri === '/api/v1/setup/complete') && (stripos($msg,'locked') !== false || stripos($msg,'busy') !== false)) {
        \Sociverso\Core\Http\Response::error('setup.locked', 'Setup em andamento ou inst?ncia j? configurada.', 409);
    }
    \Sociverso\Core\Http\Response::fromException($e);
}
