<?php
declare(strict_types=1);

namespace Sociverso\Core;

spl_autoload_register(function (string $class): void {
    $prefix = 'Sociverso\\Core\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

function config(): array {
    static $config = null;
    if ($config !== null) return $config;
    $path = getenv('SOCIVERSO_CONFIG') ?: (dirname(__DIR__) . '/config.php');
    if (!is_file($path)) {
        $path = dirname(__DIR__) . '/config.example.php';
    }
    $config = require $path;
    foreach (['instance_domain','instance_name','base_url','db_path','cors_origins'] as $k) {
        $env = getenv('SOCIVERSO_' . strtoupper($k));
        if ($env !== false && $env !== '') {
            $config[$k] = ($k === 'cors_origins') ? array_map('trim', explode(',', $env)) : $env;
        }
    }
    return $config;
}

function now_utc(): string {
    return gmdate('Y-m-d\TH:i:s\Z');
}

function json_input(): array {
    $raw = $GLOBALS['__TEST_BODY__'] ?? file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') return [];
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new Http\ApiException('request.malformed_json', 'JSON inválido.', 400);
    }
    return $data;
}
