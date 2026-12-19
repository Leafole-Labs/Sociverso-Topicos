# Sociverso SPEC — Objetos

**Status:** Consolidado (Etapa 2)  
**Versão:** 0.1.0-draft  
**Referência:** ADR-0003, ADR-0006

## 1. Objetivo

Definir os tipos de objetos sociais que o Sociverso representa, seus envelopes e regras mínimas de validação.

## 2. Princípios

- Todo objeto tem `id`, `type`, `created_at`.
- IDs são ULID (ADR-0003).
- Objetos são serializados em JSON.
- Campos desconhecidos: implementação DEVE rejeitar campos desconhecidos no v0.1 (modo estrito), salvo extensões explicitamente versionadas no futuro (Q-012).
- Servidor é autoritativo.

## 3. Envelope base (normativo)

```json
{
  "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6J6",
  "type": "Note",
  "actor": "#johndoe#example.com",
  "created_at": "2026-12-19T12:00:00Z",
  "updated_at": null,
  "visibility": "public",
  "to": ["public"],
  "cc": [],
  "content": {
    "text": "Olá, Sociverso."
  }
}
```

| Campo | Tipo | Obrigatório | Descrição |
|---|---|---:|---|
| `id` | ULID string | sim | Identificador global único |
| `type` | string | sim | Tipo do objeto |
| `actor` | identity | conforme tipo | Autor/dono |
| `created_at` | RFC 3339 UTC | sim | Criação |
| `updated_at` | RFC 3339 UTC/null | não | Última atualização |
| `visibility` | enum | conforme tipo | `public`, `unlisted`, `followers`, `direct` |
| `to` | array<string> | não | Endereçamento primário |
| `cc` | array<string> | não | Endereçamento secundário |
| `content` | object | conforme tipo | Carga específica |

## 4. Visibilidade

Valores normativos (ADR-0006):

| Valor | Significado |
|---|---|
| `public` | Visível publicamente |
| `unlisted` | Acessível por referência direta; não listado publicamente |
| `followers` | Apenas autor e seguidores aceitos |
| `direct` | Apenas autor e destinatários explícitos |

Regras:

- Objetos publicáveis (`Note`) DEVEM declarar `visibility`.
- Servidor DEVE aplicar visibilidade em leitura, listagem e federação.
- `direct` DEVE ter `to` com ao menos um destinatário válido.

## 5. Tipos do v0.1 (mínimo)

| Tipo | Status no v0.1 | Descrição |
|---|---|---|
| `Profile` | Normativo (mínimo) | Perfil de ator |
| `Note` | Normativo (mínimo) | Publicação textual |
| `Follow` | Normativo (mínimo) | Relação de acompanhamento (objeto de estado) |

Tipos candidatos pós-v0.1: `Media`, `Reaction`, `Reply` (pode ser `Note` com `in_reply_to`), `Block`.

## 6. Profile

```json
{
  "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6A1",
  "type": "Profile",
  "actor": "#johndoe#example.com",
  "created_at": "2026-12-19T12:00:00Z",
  "updated_at": "2026-12-19T12:10:00Z",
  "visibility": "public",
  "content": {
    "handle": "#johndoe#example.com",
    "display_name": "John Doe",
    "summary": "Olá, eu sou o John.",
    "avatar_url": null
  }
}
```

Regras:

- `content.handle` DEVE corresponder ao ator.
- `display_name`: máximo 64 caracteres (recomendação).
- `summary`: máximo 500 caracteres (recomendação).
- `avatar_url`, quando presente, DEVE ser HTTPS público.

## 7. Note

```json
{
  "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6J6",
  "type": "Note",
  "actor": "#johndoe#example.com",
  "created_at": "2026-12-19T12:00:00Z",
  "visibility": "public",
  "to": ["public"],
  "cc": [],
  "content": {
    "text": "Primeiro post no Sociverso.",
    "in_reply_to": null,
    "attachments": []
  }
}
```

Regras:

- `content.text` obrigatório, máximo 5000 caracteres (v0.1).
- `text` é texto puro no v0.1 (rich text/Markdown pendente: Q-007).
- `in_reply_to` pode referenciar ULID de Note.
- `attachments` no v0.1 DEVE ser vazio (mídia pendente: Q-008).

## 8. Follow (objeto de relação)

```json
{
  "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6F1",
  "type": "Follow",
  "actor": "#johndoe#example.com",
  "created_at": "2026-12-19T12:00:00Z",
  "visibility": "direct",
  "to": ["#alice#remote.example"],
  "content": {
    "target": "#alice#remote.example",
    "status": "pending"
  }
}
```

Status permitidos: `pending`, `accepted`, `rejected`, `cancelled`.

## 9. Validação

Implementações DEVEM validar:

- formato do ULID;
- tipo conhecido;
- campos obrigatórios;
- tipos de dados;
- limites de tamanho;
- identidade canônica válida;
- visibilidade válida;
- consistência (`actor` = dono autorizado).

## 10. Questões pendentes

- Q-007: rich text/Markdown.
- Q-008: mídia/anexos.
- Q-009: edição/exclusão/tombstones.
- Q-012: extensibilidade de tipos/campos.


## Intera??es (MVP)
- `Note.content.in_reply_to`: ID do objeto pai quando a nota ? uma resposta.
- Leitura de posts pela API inclui `in_reply_to`, `counts` (`likes`, `reposts`, `replies`) e flags do viewer (`liked_by_me`, `reposted_by_me`).
