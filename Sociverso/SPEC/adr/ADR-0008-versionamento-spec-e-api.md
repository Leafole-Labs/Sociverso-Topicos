# ADR-0008 — Versionamento da SPEC e da API

- **Status:** Aceita (MVP)
- **Data:** 2026-12-19
- **Atualização:** 2026-12-19 — versão inicial `0.1.0-draft` adotada na SPEC/API; prefixo `/api/v1` implementado.
- **Decisores:** Leafole Labs (fundação da SPEC v0.1)
- **Relacionado:** `../OVERVIEW.md`, `../COMPATIBILITY.md`, `../../API/Documentation/README.md`

## Contexto

Clientes e servidores independentes precisam saber quando uma mudança é compatível. Sem política de versionamento, a interoperabilidade se degrada.

## Proposta

### SPEC

- Usar versão semântica de documento: `MAJOR.MINOR.PATCH`.
- `MAJOR`: quebra de compatibilidade de protocolo.
- `MINOR`: adição compatível (campos opcionais, novos tipos opcionais, novos endpoints opcionais).
- `PATCH`: esclarecimento textual sem mudança normativa.

### API HTTP

- Prefixo principal: `/api/v1`.
- Mudanças compatíveis permanecem em `v1`.
- Mudanças incompatíveis exigem `/api/v2`.
- Servidores DEVEM expor a versão da SPEC suportada no discovery.

### Regras de compatibilidade

- Adicionar campo opcional: compatível.
- Tornar campo opcional em obrigatório: incompatível.
- Remover campo/endpoint: incompatível.
- Restringir enum sem fallback: potencialmente incompatível.

## Justificativa

- SemVer é amplamente entendido.
- Prefixo de API simples para clientes web.

## Consequências

- Requer disciplina de changelog e processo de depreciação.
- Implementações devem declarar versão suportada.

## Notas residuais

- Definir política de depreciação (prazo mínimo).
- Definir cabeçalho/metadata de versão em respostas da API.
