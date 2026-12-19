<?php
declare(strict_types=1);

namespace Sociverso\Core\Identity;

use Sociverso\Core\Http\ApiException;

final class Identity {
    public string $username;
    public string $domain;
    public string $usernameNorm;
    public string $domainNorm;
    public string $canonical;

    private const RESERVED = [
        'admin','administrator','system','root','support','help','security','postmaster','abuse','api','www','sociverso','federation'
    ];

    private function __construct(string $username, string $domain) {
        $this->username = $username;
        $this->domain = $domain;
        $this->usernameNorm = strtolower($username);
        $this->domainNorm = strtolower($domain);
        $this->canonical = '#' . $this->usernameNorm . '#' . $this->domainNorm;
    }

    public static function parse(string $input): self {
        $input = trim($input);
        if ($input === '' || $input[0] !== '#') {
            throw new ApiException('identity.invalid', 'Identidade inválida.', 422);
        }
        $parts = explode('#', $input);
        // expected ['', username, domain]
        if (count($parts) !== 3) {
            throw new ApiException('identity.invalid', 'Identidade inválida.', 422);
        }
        $username = $parts[1];
        $domain = $parts[2];
        self::assertUsername($username);
        self::assertDomain($domain);
        $id = new self($username, $domain);
        if (strlen($id->canonical) > 320) {
            throw new ApiException('identity.invalid', 'Identidade muito longa.', 422);
        }
        return $id;
    }

    public static function fromParts(string $username, string $domain): self {
        return self::parse('#' . $username . '#' . $domain);
    }

    public static function assertUsername(string $username): void {
        $len = strlen($username);
        if ($len < 3 || $len > 32) {
            throw new ApiException('identity.invalid', 'Username deve ter entre 3 e 32 caracteres.', 422);
        }
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{1,30}[A-Za-z0-9]$/', $username)) {
            throw new ApiException('identity.invalid', 'Username contém formato inválido.', 422);
        }
        $norm = strtolower($username);
        if (in_array($norm, self::RESERVED, true)) {
            throw new ApiException('identity.invalid', 'Username reservado.', 422);
        }
    }

    public static function assertDomain(string $domain): void {
        $domain = strtolower(trim($domain));
        if ($domain === 'localhost' || preg_match('/^localhost:\d+$/', $domain)) {
            return; // allowed for local dev (not federable)
        }
        if (strlen($domain) > 253 || strlen($domain) < 1) {
            throw new ApiException('identity.invalid', 'Domínio inválido.', 422);
        }
        // Basic DNS hostname validation
        if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $domain)) {
            // allow single-label? no; but allow localhost already handled
            throw new ApiException('identity.invalid', 'Domínio inválido.', 422);
        }
    }

    public static function isReserved(string $username): bool {
        return in_array(strtolower($username), self::RESERVED, true);
    }

    public function __toString(): string {
        return $this->canonical;
    }
}
