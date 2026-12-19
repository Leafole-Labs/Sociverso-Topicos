# ADR-0007 — Canonicalização e envelope de assinatura federada

- **Status:** Aceita (MVP)
- **Data:** 2026-12-19
- **Atualização:** 2026-12-19 — implementação de referência usa JCS (RFC 8785) para canonicalização e Ed25519 via OpenSSL CLI para assinatura/verificação; testes automatizados validam sign/verify e canonicalização básica.
- **Decisores:** Leafole Labs (fundação da SPEC v0.1)
- **Relacionado:** ADR-0004, `../FEDERATION.md`, `../SECURITY.md`

## Contexto

A ADR-0004 aprovou JSON assinado com Ed25519, mas a canonicalização exata do payload assinado ainda não foi fechada. Sem canonicalização determinística, duas implementações podem assinar/verificar bytes diferentes para o mesmo JSON.

## Proposta

Adotar um envelope com assinatura detached sobre **JSON canônico**.

### Envelope

```json
{
  "type": "SignedActivity",
  "key_id": "ed25519-2026-01",
  "algorithm": "Ed25519",
  "signed_at": "2026-12-19T12:00:00Z",
  "actor": "#alice#example.com",
  "payload": { "...atividade..." },
  "signature": "BASE64URL"
}
```

### Construção da assinatura (proposta)

1. Validar que `payload` é uma atividade válida.
2. Construir o objeto de assinatura:

```json
{
  "actor": "#alice#example.com",
  "algorithm": "Ed25519",
  "key_id": "ed25519-2026-01",
  "payload": { "...atividade..." },
  "signed_at": "2026-12-19T12:00:00Z",
  "type": "SignedActivity"
}
```

3. Canonicalizar com **JCS (RFC 8785 - JSON Canonicalization Scheme)**.
4. Assinar os bytes UTF-8 do JSON canônico com Ed25519.
5. Codificar assinatura em Base64URL sem padding.

### Verificação

1. Rejeitar se `algorithm` != `Ed25519`.
2. Resolver chave pública por `actor`/domínio + `key_id` via discovery.
3. Rejeitar se chave não existe/está revogada.
4. Rejeitar se `signed_at` estiver fora da janela aceita (recomendação: ±5 minutos, com tolerância de clock configurável).
5. Recalcular bytes canônicos e verificar assinatura.
6. Rejeitar se `payload.actor` divergir do `actor` do envelope.

## Justificativa

- JCS é padrão RFC, determinístico e implementável em várias linguagens.
- Detached signature preserva o payload original.
- Vincular `actor`, `signed_at` e `key_id` ao corpo assinado reduz replay/confusão de contexto.

## Consequências

- Implementações precisam de biblioteca JCS (ou implementação testável compatível).
- A SPEC deverá publicar vetores de teste (canonical JSON + assinatura) antes da implementação federada.
- Se JCS se mostrar custoso na stack PHP, a decisão pode ser revisada por ADR substituta (com vetores de migração).

## Notas residuais

- Publicar vetores de teste oficiais.
- Confirmar disponibilidade de JCS confiável no PHP de referência.
- Definir janela de clock skew normativa.
