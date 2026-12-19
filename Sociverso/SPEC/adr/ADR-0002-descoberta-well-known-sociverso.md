# ADR-0002 — Descoberta de servidor via `/.well-known/sociverso`

- **Status:** Aceita
- **Data:** 2026-12-19
- **Decisores:** Leafole Labs (fundação da SPEC v0.1)
- **Relacionado:** `../FEDERATION.md`, `../SECURITY.md`, ADR-0001, ADR-0004

## Contexto

Dado `#user#example.com`, clientes e servidores precisam descobrir endpoints, chaves e capacidades do servidor autoritativo. Sem um mecanismo padrão, a federação não é interoperável.

## Decisão

Todo servidor Sociverso federável DEVE publicar um documento JSON de descoberta em:

```text
GET https://<domain>/.well-known/sociverso
```

Regras:

1. **HTTPS obrigatório** para federação pública.
2. **Content-Type:** `application/json; charset=utf-8`.
3. O documento DEVE incluir: `protocol`, `version`, `server.domain`, `server.api_base`, `server.inbox`, `public_keys`.
4. O `server.domain` do documento DEVE corresponder ao domínio canônico servido.
5. O documento PODE incluir `capabilities`, `profile_base`, `docs`, `policy`.
6. Clientes/servidores DEVEM usar os endpoints declarados no documento (não hardcode por convenção).
7. Cache: resposta PODE incluir `Cache-Control`; consumidores DEVEM respeitar um TTL máximo conservador (recomendação: 1 hora) e permitir refresh em falha de verificação de chave.

Exemplo mínimo:

```json
{
  "protocol": "sociverso",
  "version": "0.1",
  "server": {
    "domain": "example.com",
    "api_base": "https://example.com/api/v1",
    "inbox": "https://example.com/federation/inbox"
  },
  "public_keys": [
    {
      "key_id": "ed25519-2026-01",
      "algorithm": "Ed25519",
      "public_key": "base64url-encoded-public-key",
      "status": "active"
    }
  ]
}
```

## Justificativa

- `/.well-known/` é padrão estabelecido para descoberta baseada em domínio.
- Documento único reduz round-trips e ambiguidade.
- Declarar endpoints permite evolução de paths sem quebrar clientes.

## Consequências

- Servidores sem `/.well-known/sociverso` válido não são descobríveis/federáveis.
- Mudança de domínio/endpoint requer política de migração (em aberto).
- Ambientes de desenvolvimento com porta não padrão precisam convenção adicional (Q-003).
- O formato do documento passa a ser parte normativa da SPEC.
