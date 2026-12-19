<?php
declare(strict_types=1);

namespace Sociverso\Core\Crypto;

final class Jcs {
    public static function canonicalize(mixed $value): string {
        return self::serialize($value);
    }

    private static function serialize(mixed $value): string {
        if ($value === null) return 'null';
        if ($value === true) return 'true';
        if ($value === false) return 'false';
        if (is_int($value)) return (string)$value;
        if (is_float($value)) {
            if (!is_finite($value)) throw new \InvalidArgumentException('NaN/Infinity not allowed');
            if (fmod($value, 1.0) === 0.0 && abs($value) < 1e21) return (string)(int)$value;
            // For signed Sociverso payloads floats should not appear.
            // Fallback: use json_encode which is close for simple cases.
            $s = json_encode($value);
            if ($s === false) throw new \InvalidArgumentException('Invalid float');
            return strtolower($s);
        }
        if (is_string($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return '[' . implode(',', array_map(fn($v) => self::serialize($v), $value)) . ']';
            }
            $keys = array_keys($value);
            usort($keys, fn($a, $b) => self::utf16Cmp((string)$a, (string)$b));
            $parts = [];
            foreach ($keys as $k) {
                $parts[] = self::serialize((string)$k) . ':' . self::serialize($value[$k]);
            }
            return '{' . implode(',', $parts) . '}';
        }
        throw new \InvalidArgumentException('Unsupported type: ' . gettype($value));
    }

    private static function utf16Cmp(string $a, string $b): int {
        $aa = self::utf16Units($a);
        $bb = self::utf16Units($b);
        $len = min(count($aa), count($bb));
        for ($i = 0; $i < $len; $i++) {
            if ($aa[$i] !== $bb[$i]) return $aa[$i] <=> $bb[$i];
        }
        return count($aa) <=> count($bb);
    }

    private static function utf16Units(string $s): array {
        $units = [];
        $len = mb_strlen($s, 'UTF-8');
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($s, $i, 1, 'UTF-8');
            $cp = self::ordUtf8($ch);
            if ($cp <= 0xFFFF) {
                $units[] = $cp;
            } else {
                $cp -= 0x10000;
                $units[] = 0xD800 + ($cp >> 10);
                $units[] = 0xDC00 + ($cp & 0x3FF);
            }
        }
        return $units;
    }

    private static function ordUtf8(string $ch): int {
        $code = mb_ord($ch, 'UTF-8');
        if ($code === false) return 0xFFFD;
        return $code;
    }
}
