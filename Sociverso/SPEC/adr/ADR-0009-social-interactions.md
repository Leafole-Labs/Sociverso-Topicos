# ADR-0009: Intera??es sociais (respostas, curtidas, reposts)

- Status: Accepted (MVP local + processamento federado b?sico; valida??o E2E entre 2 inst?ncias pendente nesta etapa)
- Data: 2026-12-19

## Contexto
O MVP precisava de respostas/coment?rios, curtidas e reposts reais, persistidos e expostos pela API, com representa??o feder?vel.

## Decis?o
- **Resposta**: objeto `Note` com `content.in_reply_to` apontando para o ID do objeto pai. Endpointos: `POST /api/v1/posts/:id/replies`, `GET /api/v1/posts/:id/replies`, `GET /api/v1/posts/:id/thread`.
- **Curtida**: atividade `Like` (actor -> object). Idempot?ncia por chave ?nica `(actor_handle, object_id)` em `likes`. Desfazer via `Undo Like`. Endpoints: `POST/DELETE /api/v1/posts/:id/like`.
- **Repost**: atividade `Announce` (actor -> object). Idempot?ncia por chave ?nica `(actor_handle, object_id)` em `reposts`. Desfazer via `Undo Announce`. Endpoints: `POST/DELETE /api/v1/posts/:id/repost`.
- **Contadores/estado**: API de leitura de posts inclui `counts.likes/reposts/replies` e `liked_by_me`/`reposted_by_me` para o viewer autenticado.
- **Visibilidade**: respostas/likes/reposts respeitam a visibilidade do objeto alvo (n?o exp?em objeto n?o autorizado).
- **Federa??o**: inbox processa `Create(Note com in_reply_to)`, `Like`, `Announce`, `Undo` (Like/Announce) e `Delete` com verifica??o de assinatura Ed25519/JCS e idempot?ncia por `activity_id`. Entrega remota ? best-effort.

## Consequ?ncias
- Sem feed de notifica??es dedicado.
- Sem pagina??o/cursor.
- Entrega federada best-effort sem fila/retry worker (limita??o j? conhecida).
- Valida??o real de 2 inst?ncias independentes deve ser executada manualmente (ver `RUNNING.md`).
