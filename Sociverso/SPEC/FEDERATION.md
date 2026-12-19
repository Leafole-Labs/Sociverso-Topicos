# Sociverso SPEC — Federação

**Status:** Consolidado (Etapa 2)  
**Versão:** 0.1.0-draft  
**Referência:** ADR-0002, ADR-0004, ADR-0007

## 1. Objetivo

Definir como servidores Sociverso independentes descobrem uns aos outros e trocam atividades de forma verificável.

## 2. Princípios

- Federação é **servidor-servidor** sobre HTTPS.
- Nenhum servidor confia cegamente em outro.
- Toda mensagem federada DEVE ser assinada e verificada.
- Entrega é idempotente e eventualmente consistente.

## 3. Descoberta

### 3.1. Endpoint

```http
GET https://example.com/.well-known/sociverso
Accept: application/json
```

### 3.2. Resposta (exemplo)

```json
{
  "protocol": "sociverso",
  "version": "0.1",
  "server": {
    "domain": "example.com",
    "name": "Example Sociverso",
    "api_base": "https://example.com/api/v1",
    "inbox": "https://example.com/federation/inbox"
  },
  "public_keys": [
    {
      "key_id": "ed25519-2026-01",
      "algorithm": "Ed25519",
      "public_key": "BASE64URL_ED25519_PUBLIC_KEY",
      "status": "active",
      "created_at": "2026-12-19T00:00:00Z"
    }
  ],
  "capabilities": {
    "activities": ["Create", "Update", "Delete", "Follow", "Accept", "Reject", "Undo"],
    "objects": ["Profile", "Note", "Follow"]
  }
}
```

### 3.3. Regras

- Documento DEVE ser servido por HTTPS.
- `server.domain` DEVE corresponder ao domínio canônico.
- `public_keys` DEVE conter ao menos uma chave ativa.
- Consumidores DEVEM usar URLs declaradas no documento.
- Consumidores PODEM cachear o documento (recomendação: TTL máximo 1 hora; refresh forçado em falha de `key_id`).

## 4. Formato de mensagem federada

### 4.1. Envelope assinado

Toda atividade enviada entre servidores DEVE usar envelope `SignedActivity`.

```json
{
  "type": "SignedActivity",
  "key_id": "ed25519-2026-01",
  "algorithm": "Ed25519",
  "signed_at": "2026-12-19T12:00:00Z",
  "actor": "#alice#example.com",
  "payload": {
    "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6C1",
    "type": "Create",
    "actor": "#alice#example.com",
    "published": "2026-12-19T12:00:00Z",
    "to": ["public"],
    "cc": [],
    "object": {
      "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6J6",
      "type": "Note",
      "actor": "#alice#example.com",
      "created_at": "2026-12-19T12:00:00Z",
      "visibility": "public",
      "to": ["public"],
      "cc": [],
      "content": { "text": "Olá, federação.", "in_reply_to": null, "attachments": [] }
    }
  },
  "signature": "BASE64URL_ED25519_SIGNATURE"
}
```

### 4.2. Regras do envelope

- `algorithm` DEVE ser `Ed25519` no v0.1.
- `signature` é Base64URL sem padding.
- `actor` do envelope DEVE ser igual a `payload.actor`.
- `key_id` DEVE existir no discovery do domínio do ator.
- O payload assinado é o objeto canônico definido na ADR-0007 (proposta de canonicalização JCS).

## 5. Entrega

### 5.1. Requisição

```http
POST /federation/inbox HTTP/1.1
Host: remote.example
Content-Type: application/json
Accept: application/json

{ ...SignedActivity... }
```

### 5.2. Fluxo do remetente

1. Validar e persistir atividade localmente.
2. Resolver destinatários remotos.
3. Descobrir `inbox` e chaves do domínio remoto.
4. Montar envelope assinado.
5. Enviar `POST` ao inbox remoto.
6. Tratar resposta:
   - `2xx`: aceito.
   - `4xx`: rejeição permanente (não retry cego).
   - `5xx`/timeout/rede: retry com backoff.

### 5.3. Retry (proposta)

- Backoff exponencial com jitter.
- Limite máximo de tentativas/janela (Q-005).
- Duplicatas devem ser seguras (idempotência).

## 6. Recebimento

O servidor receptor DEVE:

1. Validar JSON e tamanho máximo.
2. Validar estrutura do envelope.
3. Resolver domínio do `actor`.
4. Buscar discovery e chave pública pelo `key_id`.
5. Verificar assinatura.
6. Verificar que domínio da chave/descoberta corresponde ao domínio do ator.
7. Validar atividade (`id`, tipo, actor, objeto, autorização, visibilidade).
8. Aplicar idempotência por `activity.id`.
9. Persistir/ aplicar efeito.
10. Responder com JSON estruturado.

Respostas recomendadas:

- `202 Accepted` — aceita para processamento (assíncrono) ou já processada idempotentemente.
- `200 OK` — processada sincronamente.
- `400` — formato inválido.
- `401/403` — assinatura/autorização inválida.
- `409` — conflito (opcional).
- `422` — validação semântica.

## 7. Idempotência e replay

- Chave de deduplicação: `activity.id` (escopo global).
- Receptor DEVE ignorar efeito duplicado.
- Receptor DEVE rejeitar `signed_at` fora da janela aceitável (recomendação inicial: ±5 minutos; Q pendente de norma final).
- Receptor PODE manter cache de IDs vistos por janela maior que a de replay.

## 8. Autorização federada

- Apenas o servidor do domínio do ator pode emitir atividades assinadas por esse ator (modelo v0.1: assinatura por chave de servidor/instância declarada no discovery do domínio).
- O receptor DEVE negar atividade cujo ator não pertença ao domínio remetente autenticado pela chave.
- A visibilidade do objeto DEVE ser respeitada na entrega e no armazenamento.

## 9. Questões pendentes

- Q-003: descoberta local com porta.
- Q-004: prova de posse de domínio/rotação de chaves.
- Q-005: retry/backoff/dead-letter normativo.
- Q-009: tombstones.
- Assinatura por ator (além de servidor) em versão futura.


## Intera??es federadas (MVP)
- Inbox aceita `Create` (Note, inclusive resposta com `in_reply_to`), `Like`, `Announce`, `Undo` (Like/Announce/Follow) e `Delete`.
- Assinatura Ed25519 + JCS + verifica??o de `key_id`/dom?nio do ator ? obrigat?ria.
- Idempot?ncia por `activity_id` no inbox log; likes/reposts tamb?m t?m unicidade por `(actor_handle, object_id)`.
- Entrega ? best-effort (sem fila de retry). Valida??o E2E entre duas inst?ncias independentes permanece pendente nesta etapa.
