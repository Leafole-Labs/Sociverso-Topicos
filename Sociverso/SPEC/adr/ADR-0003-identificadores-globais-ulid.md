# ADR-0003 — Identificadores globais (ULID)

- **Status:** Aceita
- **Data:** 2026-12-19
- **Decisores:** Leafole Labs (fundação da SPEC v0.1)
- **Relacionado:** `../OBJECTS.md`, `../ACTIVITIES.md`, `../FEDERATION.md`

## Contexto

Objetos e atividades federados precisam de IDs globalmente únicos, seguros para URL, e úteis para ordenação/depuração. Opções consideradas: UUIDv4, UUIDv7, ULID.

## Decisão

Adotar **ULID** (Crockford Base32, 26 caracteres) como formato canônico de ID para:

- objetos (`id` de Profile, Note, etc.);
- atividades (`id` de Create, Follow, etc.);
- sessões e outros registros internos que precisem de ID opaco público.

Regras:

1. IDs DEVEM ser gerados com entropia suficiente (80 bits aleatórios conforme ULID).
2. IDs DEVEM ser representados como string canônica ULID (maiúsculas Crockford Base32).
3. Comparação de ID é case-insensitive na entrada, mas a forma canônica armazenada/transmitida é maiúscula.
4. IDs são opacos: consumidores NÃO DEVEM inferir semântica além de unicidade/ordem aproximada.
5. Implementações DEVEM rejeitar IDs inválidos.

Exemplo:

```text
01J0Z8K9Q6Q8K7Z8Y9N8M7K6J5
```

## Justificativa

- **ULID vs UUIDv4:** ULID é ordenável por tempo (melhor para índices/logs) e mais compacto em texto.
- **ULID vs UUIDv7:** ambos ordenáveis; ULID tem representação canônica única e URL-safe sem hífens, amplamente conhecida.
- String opaca evita vazamento de contagem sequencial.

## Consequências

- Implementações precisam de gerador ULID (PHP/Python/JS têm bibliotecas; implementação mínima também é viável).
- Ordenação por ULID não substitui `created_at`/`published` para semântica de negócio.
- Relógios incorretos afetam ordenação aproximada, não unicidade.
