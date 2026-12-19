# ADR-0004 — Mensagens federadas em JSON assinado com Ed25519

- **Status:** Aceita
- **Data:** 2026-12-19
- **Decisores:** Leafole Labs (fundação da SPEC v0.1)
- **Relacionado:** `../FEDERATION.md`, `../SECURITY.md`, ADR-0002, ADR-0007

## Contexto

A federação precisa garantir que uma atividade recebida foi emitida por um ator/servidor autorizado e não foi adulterada. Era necessário avaliar o uso de JSON assinado com Ed25519.

## Avaliação

| Opção | Prós | Contras |
|---|---|---|
| **JSON assinado com Ed25519** (envelope + assinatura detached) | Chaves pequenas; assinatura rápida; JSON nativo; simples de inspecionar; bom suporte em libs | Exige definir canonicalização do payload assinado |
| HTTP Signatures (estilo draft/cavage ou RFC 9421) | Assina contexto HTTP; maduro em alguns ecossistemas | Mais complexo; acoplado a headers HTTP; difícil de reproduzir fora do transporte |
| JWS (RFC 7515) | Padrão IETF; formato conhecido | Verboso; múltiplos modos (compact/JSON) geram ambiguidade; overhead |
| RSA + JSON | Amplamente disponível | Chaves/assinaturas grandes; mais lento |

## Decisão

Adotar **JSON assinado com Ed25519** para mensagens federadas.

Modelo normativo:

1. Toda atividade federada DEVE ser transportada em um **envelope assinado**.
2. O algoritmo de assinatura é **Ed25519**.
3. A chave pública do remetente é publicada no documento `/.well-known/sociverso` (ADR-0002).
4. A assinatura cobre um payload canônico (definição detalhada em ADR-0007, proposta).
5. O envelope inclui metadados de assinatura (`key_id`, `algorithm`, `signed_at`, `signature`).
6. O receptor DEVE rejeitar mensagens com assinatura inválida, chave desconhecida, algoritmo não permitido ou ator incompatível com o domínio remetente.

Exemplo (envelope):

```json
{
  "type": "SignedActivity",
  "key_id": "ed25519-2026-01",
  "algorithm": "Ed25519",
  "signed_at": "2026-12-19T12:00:00Z",
  "actor": "#alice#example.com",
  "payload": {
    "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6J5",
    "type": "Create",
    "actor": "#alice#example.com",
    "published": "2026-12-19T12:00:00Z",
    "object": {
      "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6J6",
      "type": "Note",
      "actor": "#alice#example.com",
      "created_at": "2026-12-19T12:00:00Z",
      "visibility": "public",
      "content": { "text": "Olá, Sociverso." }
    }
  },
  "signature": "base64url(signature-bytes)"
}
```

## Justificativa

- Ed25519 oferece segurança forte com chaves/assinaturas pequenas e boa performance.
- JSON mantém o protocolo legível e coerente com o restante da stack.
- Envelope detached permite transportar/armazenar o payload original sem ambiguidade.

## Consequências

- A canonicalização exata do payload assinado precisa ser fechada (ADR-0007, proposta) antes da implementação federada.
- Implementações precisam de suporte a Ed25519 (libsodium/ext-sodium no PHP; `cryptography`/PyNaCl no Python; WebCrypto não é necessário para servidor).
- Rotação de chaves deve ser suportada (múltiplas chaves ativas no discovery).
- Replays devem ser mitigados por `id` + `signed_at` + janela de aceitação.
