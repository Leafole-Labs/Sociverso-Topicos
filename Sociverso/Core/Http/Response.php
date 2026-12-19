<?php
declare(strict_types=1);

namespace Sociverso\Core\Http;

use Sociverso\Core\Ids\Ulid;

final class Response {
    public static function json(mixed $data, int $status = 200): never {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }

    public static function error(string $code, string $message, int $status = 400, array $details = []): never {
        $body = [
            'error' => [
                'code' => $code,
                'message' => $message,
                'details' => $details,
                'request_id' => Ulid::generate(),
            ]
        ];
        self::json($body, $status);
    }

    public static function fromException(\Throwable $e): never {
        if ($e instanceof ApiException) {
            self::error($e->errorCode, $e->getMessage(), $e->statusCode, $e->details);
        }
        error_log('[sociverso] ' . $e->getMessage() . "\n" . $e->getTraceAsString());
        self::error('server.internal_error', 'Erro interno do servidor.', 500);
    }
}
