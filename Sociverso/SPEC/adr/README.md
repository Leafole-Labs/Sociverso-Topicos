# ADRs — Architecture Decision Records (Sociverso)

Este diretório registra decisões arquiteturais da especificação e da implementação de referência do Sociverso.

## Como usar

- Cada ADR tem um ID sequencial (`ADR-0001`, ...), título, status, data, contexto, decisão, justificativa e consequências.
- ADRs **não são apagados**. Se uma decisão mudar, cria-se um novo ADR que a substitui e marca o anterior como `Substituída`.
- Uma ADR só pode ser marcada como `Aceita` quando a decisão estiver documentada com justificativa e consequências.

## Status possíveis

| Status | Significado |
|---|---|
| **Aceita** | Decisão aprovada para a SPEC v0.1 (pode ser revisada por ADR futura). |
| **Proposta** | Direção recomendada, ainda não consolidada; precisa de validação antes de implementação normativa. |
| **Pendente** | Questão aberta sem decisão recomendada suficiente. |
| **Substituída** | Substituída por outra ADR. |

## Índice

| ADR | Título | Status | Data |
|---|---|---|---|
| [ADR-0001](ADR-0001-identidade-gramatica-e-normalizacao.md) | Gramática e normalização da identidade `#username#domain` | Aceita | 2026-12-19 |
| [ADR-0002](ADR-0002-descoberta-well-known-sociverso.md) | Descoberta de servidor via `/.well-known/sociverso` | Aceita | 2026-12-19 |
| [ADR-0003](ADR-0003-identificadores-globais-ulid.md) | Identificadores globais (ULID) | Aceita | 2026-12-19 |
| [ADR-0004](ADR-0004-mensagens-federadas-json-assinado-ed25519.md) | Mensagens federadas em JSON assinado com Ed25519 | Aceita | 2026-12-19 |
| [ADR-0005](ADR-0005-autenticacao-token-sessao-opaco.md) | Autenticação cliente-servidor por token de sessão opaco | Aceita | 2026-12-19 |
| [ADR-0006](ADR-0006-visibilidade-publicacoes.md) | Níveis de visibilidade de publicações | Aceita | 2026-12-19 |
| [ADR-0007](ADR-0007-canonicalizacao-assinatura-federada.md) | Canonicalização e envelope de assinatura federada | Aceita (MVP) | 2026-12-19 |
| [ADR-0008](ADR-0008-versionamento-spec-e-api.md) | Versionamento da SPEC e da API | Aceita (MVP) | 2026-12-19 |

## Questões não resolvidas (pendentes)

| ID | Questão | Impacto | Documento relacionado |
|---|---|---|---|
| Q-001 | Política de renomeação/migração de identidade | Federação, histórico, links | IDENTITY.md |
| Q-002 | Suporte a IDN/punycode para domínios | Interoperabilidade internacional | IDENTITY.md |
| Q-003 | Descoberta em ambiente de desenvolvimento com porta não padrão | DX local | FEDERATION.md |
| Q-004 | Prova de posse de domínio para rotação de chaves | Segurança da federação | SECURITY.md / FEDERATION.md |
| Q-005 | Política de retry/backoff e dead-letter para federação | Confiabilidade | FEDERATION.md |
| Q-006 | Mecanismo de recuperação de conta (sem e-mail definido) | UX/segurança | AUTHENTICATION.md |
| Q-007 | Formato de rich text (texto puro vs Markdown subset) | Renderização em K/A e terceiros | OBJECTS.md |
| Q-008 | Endereçamento/armazenamento de mídia (objeto Media) | Storage, federação | OBJECTS.md |
| Q-009 | Política de edição/exclusão e tombstones | Consistência federada | OBJECTS.md / ACTIVITIES.md |
| Q-010 | Proteção CSRF específica para clientes web (cookie vs header) | Segurança web | AUTHENTICATION.md / SECURITY.md |
| Q-011 | Rate limits normativos (valores mínimos/recomendados) | Abuso/interop | SECURITY.md / ERRORS.md |
| Q-012 | Extensibilidade de tipos/campos (namespace/custom fields) | Evolução do protocolo | OBJECTS.md / COMPATIBILITY.md |

- ADR-0009: Intera??es sociais (respostas/curtidas/reposts) ? **Accepted (MVP local, E2E federa??o pendente)**
