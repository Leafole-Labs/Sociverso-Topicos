# ADR-0001 — Gramática e normalização da identidade `#username#domain`

- **Status:** Aceita
- **Data:** 2026-12-19
- **Decisores:** Leafole Labs (fundação da SPEC v0.1)
- **Relacionado:** `../IDENTITY.md`, ADR-0002

## Contexto

O Sociverso precisa de um identificador global de usuário que seja legível, federável e determinístico para comparação. O briefing definiu a sintaxe base `#username#domain`. Faltava formalizar gramática, normalização e regras de unicidade.

## Decisão

Adotar a seguinte forma normativa para identidade de usuário:

```abnf
identity       = "#" username "#" domain
username       = user-start *user-mid user-end
user-start     = ALPHA / DIGIT
user-mid       = ALPHA / DIGIT / "_" / "-" / "."
user-end       = ALPHA / DIGIT
domain         = dns-label *("." dns-label)
dns-label      = ALPHA / DIGIT *(ALPHA / DIGIT / "-") ; sem hífen no início/fim (regra DNS)
```

Regras normativas:

1. **Comprimento do username:** mínimo 3, máximo 32 caracteres.
2. **Comprimento total da identidade:** máximo 320 caracteres.
3. **Normalização:** username e domain são convertidos para minúsculas ASCII antes de comparação/armazenamento. A forma canônica é sempre minúscula.
4. **Unicidade:** o par (`username_normalizado`, `domain_normalizado`) é globalmente único.
5. **Caracteres proibidos no username:** `#`, espaço, controle, caracteres não-ASCII (no v0.1).
6. **Nomes reservados (local, recomendação normativa):** servidores DEVEM reservar pelo menos `admin`, `administrator`, `system`, `root`, `support`, `help`, `security`, `postmaster`, `abuse`, `api`, `www`, `sociverso`, `federation`. A lista pode ser estendida localmente.
7. **Domínio:** deve ser um nome DNS válido e publicamente resolvível para federação pública. Em desenvolvimento local, `localhost` pode ser aceito por implementação, mas não é federável.
8. **ID interno:** além do handle público, o servidor DEVE atribuir um ID interno opaco (ver ADR-0003) ao ator.

## Justificativa

- Gramática restrita reduz ambiguidade, spoofing visual e custos de validação.
- ASCII minúsculo no v0.1 evita problemas de homógrafos/confusables antes de definir política IDN.
- Limites de tamanho evitam abuso e simplificam indexação.
- Separar handle público de ID interno permite evolução (renomeação futura) sem quebrar referências internas.

## Consequências

- Implementações DEVEM rejeitar identidades fora da gramática.
- Clientes DEVEM normalizar antes de exibir/comparar.
- Renomeação de identidade e migração entre domínios ficam em aberto (Q-001).
- Suporte a IDN/punycode fica em aberto (Q-002).
- Domínios com porta não padrão não fazem parte da forma canônica federada (Q-003).
