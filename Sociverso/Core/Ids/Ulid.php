<?php
declare(strict_types=1);

namespace Sociverso\Core\Ids;

use Sociverso\Core\Http\ApiException;

final class Ulid {
    private const ENCODING = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function generate(): string {
        $time = (int) floor(microtime(true) * 1000);
        $chars = [];
        // 10 chars for timestamp (48 bits)
        for ($i = 9; $i >= 0; $i--) {
            $mod = $time % 32;
            $chars[$i] = self::ENCODING[$mod];
            $time = intdiv($time, 32);
        }
        // 16 chars randomness (80 bits)
        $random = random_bytes(10);
        // encode 80 bits into 16 base32 chars (16*5=80)
        $bits = 0;
        $value = 0;
        $out = [];
        for ($i = 0; $i < 10; $i++) {
            $value = ($value << 8) | ord($random[$i]);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out[] = self::ENCODING[($value >> $bits) & 31];
            }
        }
        if ($bits > 0) {
            $out[] = self::ENCODING[($value << (5 - $bits)) & 31];
        }
        // ensure 16 chars
        $randChars = array_slice($out, 0, 16);
        while (count($randChars) < 16) $randChars[] = '0';
        return implode('', $chars) . implode('', $randChars);
    }

    public static function isValid(string $id): bool {
        $id = strtoupper($id);
        if (strlen($id) !== 26) return false;
        return (bool) preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id);
    }

    public static function normalize(string $id): string {
        $id = strtoupper(trim($id));
        if (!self::isValid($id)) {
            throw new ApiException('validation.invalid_field', 'ID inválido (ULID esperado).', 422);
        }
        return $id;
    }
}
