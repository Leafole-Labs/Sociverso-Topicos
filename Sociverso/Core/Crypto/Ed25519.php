<?php
declare(strict_types=1);

namespace Sociverso\Core\Crypto;

use Sociverso\Core\Http\ApiException;

final class Ed25519 {
    private const SPKI_PREFIX_HEX = '302a300506032b6570032100';

    public static function generateKeyPair(): array {
        $tmp = self::tmp('priv');
        $pub = self::tmp('pub');
        self::run(['openssl', 'genpkey', '-algorithm', 'Ed25519', '-out', $tmp]);
        self::run(['openssl', 'pkey', '-in', $tmp, '-pubout', '-out', $pub]);
        $privPem = file_get_contents($tmp);
        $pubPem = file_get_contents($pub);
        @unlink($tmp); @unlink($pub);
        if (!$privPem || !$pubPem) throw new \RuntimeException('Falha ao gerar chave Ed25519.');
        $pubRaw = self::publicPemToRaw($pubPem);
        return [
            'private_pem' => $privPem,
            'public_pem' => $pubPem,
            'public_key_raw' => $pubRaw,
            'public_key_b64u' => self::b64uEncode($pubRaw),
        ];
    }

    public static function sign(string $message, string $privatePem): string {
        $keyFile = self::tmp('key');
        $msgFile = self::tmp('msg');
        $sigFile = self::tmp('sig');
        file_put_contents($keyFile, $privatePem);
        file_put_contents($msgFile, $message);
        self::run(['openssl', 'pkeyutl', '-sign', '-inkey', $keyFile, '-rawin', '-in', $msgFile, '-out', $sigFile]);
        $sig = file_get_contents($sigFile);
        @unlink($keyFile); @unlink($msgFile); @unlink($sigFile);
        if ($sig === false || strlen($sig) !== 64) throw new \RuntimeException('Falha ao assinar.');
        return $sig;
    }

    public static function verify(string $message, string $signatureRaw, string $publicPem): bool {
        $keyFile = self::tmp('pub');
        $msgFile = self::tmp('msg');
        $sigFile = self::tmp('sig');
        file_put_contents($keyFile, $publicPem);
        file_put_contents($msgFile, $message);
        file_put_contents($sigFile, $signatureRaw);
        [$code] = self::runAllowFail(['openssl', 'pkeyutl', '-verify', '-pubin', '-inkey', $keyFile, '-rawin', '-in', $msgFile, '-sigfile', $sigFile]);
        @unlink($keyFile); @unlink($msgFile); @unlink($sigFile);
        return $code === 0;
    }

    public static function publicPemToRaw(string $publicPem): string {
        $derFile = self::tmp('der');
        $pemFile = self::tmp('pem');
        file_put_contents($pemFile, $publicPem);
        self::run(['openssl', 'pkey', '-pubin', '-in', $pemFile, '-outform', 'DER', '-out', $derFile]);
        $der = file_get_contents($derFile);
        @unlink($derFile); @unlink($pemFile);
        if ($der === false || strlen($der) < 32) throw new \RuntimeException('Chave pública inválida.');
        return substr($der, -32);
    }

    public static function rawToPublicPem(string $raw32): string {
        if (strlen($raw32) !== 32) throw new ApiException('federation.unknown_key', 'Chave pública inválida.', 401);
        $der = hex2bin(self::SPKI_PREFIX_HEX) . $raw32;
        $b64 = chunk_split(base64_encode($der), 64, "\n");
        return "-----BEGIN PUBLIC KEY-----\n" . $b64 . "-----END PUBLIC KEY-----\n";
    }

    public static function b64uEncode(string $bin): string {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $s): string {
        $s = strtr($s, '-_', '+/');
        $pad = strlen($s) % 4;
        if ($pad) $s .= str_repeat('=', 4 - $pad);
        $bin = base64_decode($s, true);
        if ($bin === false) throw new ApiException('validation.invalid_field', 'Base64URL inválido.', 422);
        return $bin;
    }

    private static function tmp(string $name): string {
        return rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'socv_' . $name . '_' . bin2hex(random_bytes(6));
    }

    private static function run(array $cmd): string {
        [$code, $out, $err] = self::runAllowFail($cmd);
        if ($code !== 0) {
            throw new \RuntimeException('Comando crypto falhou: ' . implode(' ', $cmd) . ' :: ' . trim($err . $out));
        }
        return $out;
    }

    private static function runAllowFail(array $cmd): array {
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null);
        if (!is_resource($proc)) throw new \RuntimeException('Falha ao executar openssl.');
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        foreach ($pipes as $p) fclose($p);
        $code = proc_close($proc);
        return [$code, (string)$out, (string)$err];
    }
}
