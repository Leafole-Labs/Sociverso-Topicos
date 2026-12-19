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


## 11. Extens?es sociais da Fase 1 (implementadas localmente, draft)

Estas extens?es est?o implementadas na API/local storage da vers?o de refer?ncia. **N?o declarar interoperabilidade federada completa** para elas sem valida??o E2E entre inst?ncias.

### 11.1 Note (campos adicionais)
- `content.quote_of` (string ULID, opcional): ID da publica??o citada. Diferente de repost; a cita??o ? uma Note pr?pria com refer?ncia.
- `edited_at` (datetime UTC, opcional): data da ?ltima edi??o local.
- `poll` (objeto, opcional, no conte?do/objeto de enquete): `{ options: string[2..6], closes_at?: datetime UTC, results_public: boolean }`.

Leitura de posts pela API inclui tamb?m: `edited_at`, `quote` (resumo embutido da nota citada, quando resolvida), `poll` (estado da enquete com `options`, `counts` quando vis?vel, `total_votes`, `closes_at`, `results_public`, `closed`, `my_vote`), `favorited_by_me`.

### 11.2 Revis?es de publica??o
- Tabela/recurso local `object_revisions`: hist?rico de revis?es (`object_id`, `revision_no`, `editor_handle`, `content_json`, `visibility`, `created_at`).
- Endpoint: `GET /api/v1/posts/:id/revisions`.

### 11.3 Publica??es fixadas
- Recurso local por usu?rio (`pinned_posts`), limite padr?o 3.
- Endpoints: `POST/DELETE /api/v1/posts/:id/pin`, `GET /api/v1/profiles/:handle/pins`.

### 11.4 Favoritos (privados)
- Recurso privado por usu?rio (`favorites`), sem confundir com Like.
- Endpoints: `POST/DELETE /api/v1/posts/:id/favorite`, `GET /api/v1/favorites`.

### 11.5 Cole??es/marcadores (privados)
- Cole??es privadas (`bookmark_collections`) e itens (`bookmark_items`).
- Endpoints: `POST/GET /api/v1/collections`, `PATCH/DELETE /api/v1/collections/:id`, `POST/GET /api/v1/collections/:id/items`, `DELETE /api/v1/collections/:id/items/:postId`.

### 11.6 Rascunhos (privados)
- `drafts`: conte?do n?o publicado; nenhuma atividade federada antes da publica??o efetiva.
- Endpoints: `POST/GET /api/v1/drafts`, `PATCH/DELETE /api/v1/drafts/:id`.

### 11.7 Men??es e hashtags
- Men??es detectadas pela sintaxe can?nica de identidade Sociverso (`#user#domain[:port]`); hashtags por `#tag` (texto).
- Indexa??o local (`post_mentions`, `post_hashtags`) para busca/notifica??o.
- Endpoint de busca: `GET /api/v1/search/hashtag?tag=`.
- Notifica??es locais podem ser geradas para men??es (sem garantia de entrega federada nesta fase).

### 11.8 Enquetes
- Cria??o junto ao post (`poll.options`, `poll.closes_at`, `poll.results_public`).
- Voto: `POST /api/v1/posts/:id/vote` `{option_index}`; 1 voto por usu?rio (restri??o ?nica).
- Encerramento pelo autor: `POST /api/v1/posts/:id/poll/close`.
- Consulta: `GET /api/v1/posts/:id/poll` (ou campo `poll` no post).
- Resultados podem ser ocultos at? fechamento/voto conforme `results_public`.

### 11.9 Notifica??es (locais)
- Tipos m?nimos locais: `mention`, `like`, `repost` (e extens?veis). Privadas por usu?rio.
- Endpoints: `GET /api/v1/notifications`, `POST /api/v1/notifications/read-all`, `POST /api/v1/notifications/:id/read`, `DELETE /api/v1/notifications/:id`.

### 11.10 Privacidade/autoriza??o
- Favoritos, rascunhos, cole??es, itens e notifica??es s?o privados do dono.
- Voto em enquete exige usu?rio autenticado e respeito ? visibilidade do post.
- Edi??o/pin/close poll restritos ao autor local do post.
