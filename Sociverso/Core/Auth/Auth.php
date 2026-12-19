<?php
declare(strict_types=1);

namespace Sociverso\Core\Auth;

use Sociverso\Core\Http\ApiException;
use Sociverso\Core\Ids\Ulid;
use Sociverso\Core\Storage\Database;
use function Sociverso\Core\config;
use function Sociverso\Core\now_utc;

final class Auth {
    public static function hashPassword(string $password): string {
        if (strlen($password) < 8) {
            throw new ApiException('validation.invalid_field', 'Senha deve ter pelo menos 8 caracteres.', 422, [
                ['field' => 'password', 'code' => 'length.min', 'message' => 'Senha muito curta.']
            ]);
        }
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($password, PASSWORD_ARGON2ID);
        }
        return password_hash($password, PASSWORD_BCRYPT);
    }

    public static function verifyPassword(string $password, string $hash): bool {
        return password_verify($password, $hash);
    }

    public static function issueSession(string $userId, ?string $clientName = null, ?string $clientVersion = null): array {
        return self::createSession($userId, $clientName, $clientVersion);
    }

    public static function createSession(string $userId, ?string $clientName = null, ?string $clientVersion = null): array {
        $cfg = config();
        $token = 'sctok_' . bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $id = Ulid::generate();
        $now = now_utc();
        $ttlDays = (int)($cfg['token_ttl_days'] ?? 30);
        $expires = gmdate('Y-m-d\TH:i:s\Z', time() + $ttlDays * 86400);
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('INSERT INTO sessions(id,user_id,token_hash,client_name,client_version,created_at,last_used_at,expires_at,revoked_at) VALUES(?,?,?,?,?,?,?,?,NULL)');
        $stmt->execute([$id, $userId, $tokenHash, $clientName, $clientVersion, $now, $now, $expires]);
        return [
            'id' => $id,
            'token' => $token,
            'token_type' => 'Bearer',
            'created_at' => $now,
            'expires_at' => $expires,
        ];
    }

    public static function bearerToken(): ?string {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (is_string($h) && preg_match('/^Bearer\s+(.+)$/i', trim($h), $m)) return trim($m[1]);
        return null;
    }

    public static function requireUser(): array {
        $token = self::bearerToken();
        if (!$token) throw new ApiException('auth.required', 'Autenticação necessária.', 401);
        $hash = hash('sha256', $token);
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT s.*, u.id as uid, u.username_norm, u.domain_norm, u.display_name, u.summary, u.avatar_url, u.status as status, u.suspended_at, u.suspension_reason, u.created_at as user_created_at, u.updated_at as user_updated_at
            FROM sessions s JOIN users u ON u.id = s.user_id WHERE s.token_hash = ? LIMIT 1');
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        if (!$row) throw new ApiException('auth.invalid_token', 'Token inválido.', 401);
        if ($row['revoked_at'] !== null) throw new ApiException('auth.invalid_token', 'Sessão revogada.', 401);
        if (strtotime($row['expires_at']) < time()) throw new ApiException('auth.invalid_token', 'Sessão expirada.', 401);
        if (($row['status'] ?? 'active') !== 'active') throw new ApiException('auth.forbidden', 'Conta suspensa.', 403);
        $pdo->prepare('UPDATE sessions SET last_used_at = ? WHERE id = ?')->execute([now_utc(), $row['id']]);
        return $row;
    }

    public static function revokeCurrentSession(string $token): void {
        $hash = hash('sha256', $token);
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('UPDATE sessions SET revoked_at = ? WHERE token_hash = ? AND revoked_at IS NULL');
        $stmt->execute([now_utc(), $hash]);
    }
}
