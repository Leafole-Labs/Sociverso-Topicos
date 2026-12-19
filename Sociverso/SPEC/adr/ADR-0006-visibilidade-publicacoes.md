# ADR-0006 — Níveis de visibilidade de publicações

- **Status:** Aceita
- **Data:** 2026-12-19
- **Decisores:** Leafole Labs (fundação da SPEC v0.1)
- **Relacionado:** `../OBJECTS.md`, `../ACTIVITIES.md`, `../FEDERATION.md`, `../SECURITY.md`

## Contexto

O Sociverso precisa de um modelo de visibilidade claro para que servidores apliquem autorização de forma consistente e para que clientes exibam o alcance correto do conteúdo.

## Decisão

Adotar quatro níveis de visibilidade no v0.1:

| Valor | Nome | Quem pode ver | Federável |
|---|---|---|---|
| `public` | Público | Qualquer pessoa (local/remota/autenticada ou não, conforme endpoint) | Sim |
| `unlisted` | Não listado | Qualquer pessoa com referência direta ao objeto; não deve aparecer em listagens públicas | Sim |
| `followers` | Seguidores | Ator autor e seguidores aceitos | Sim (para servidores dos seguidores) |
| `direct` | Direto | Apenas atores explicitamente endereçados (`to`) e o autor | Sim (somente para destinatários) |

Regras:

1. O campo `visibility` é obrigatório em objetos publicáveis (ex.: Note).
2. O servidor DEVE aplicar a visibilidade na leitura, listagem, busca local e entrega federada.
3. `to` e `cc` podem complementar a visibilidade (endereçamento explícito), mas NÃO podem ampliar acesso além do que o servidor destinatário deve conceder.
4. Objetos `direct` NÃO DEVEM ser entregues a inbox de quem não seja destinatário.
5. O padrão seguro para novos tipos publicáveis deve ser `followers` ou `direct` quando a visibilidade não for explicitamente definida (a definir por tipo na SPEC do tipo). Para `Note` no v0.1, a ausência de `visibility` DEVE ser rejeitada (sem default implícito).

## Justificativa

- Quatro níveis cobrem os casos sociais básicos sem complexidade excessiva.
- Modelo simples facilita implementação consistente entre servidores independentes.
- Rejeitar ausência de visibilidade evita exposição acidental.

## Consequências

- A matriz de autorização deve considerar ator, relação (follow aceito), endereçamento e visibilidade.
- "Unlisted" exige disciplina de produto nos clientes (não listar em timelines públicas).
- Listas personalizadas/ACL avançada ficam para evolução futura (Q-012).
