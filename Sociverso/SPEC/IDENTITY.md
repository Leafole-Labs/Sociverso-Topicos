# Sociverso SPEC — Identidade

**Status:** Consolidado (Etapa 2)  
**Versão:** 0.1.0-draft  
**Referência:** ADR-0001

## 1. Objetivo

Definir como usuários são identificados de forma única na rede federada Sociverso.

## 2. Forma canônica

```text
#username#domain
```

Exemplo:

```text
#johndoe#example.com
```

A forma canônica é sempre minúscula.

## 3. Gramática (normativa)

```abnf
identity    = "#" username "#" domain
username    = user-start *user-mid user-end
user-start  = ALPHA / DIGIT          ; a-z 0-9
user-mid    = ALPHA / DIGIT / "_" / "-" / "."
user-end    = ALPHA / DIGIT
domain      = dns-label *("." dns-label)
dns-label   = let-dig [ *(let-dig-hyp) let-dig ]
let-dig     = ALPHA / DIGIT
let-dig-hyp = ALPHA / DIGIT / "-"
```

Notas:

- `ALPHA` é ASCII (`a-z`, `A-Z`); a forma normalizada é `a-z`.
- O `domain` segue a forma de hostname DNS (LDH). IDN/punycode está pendente (Q-002).

## 4. Regras normativas

1. **Comprimento do username:** mínimo 3, máximo 32 caracteres.
2. **Comprimento total da identidade:** máximo 320 caracteres.
3. **Normalização:** antes de comparar, armazenar ou transportar, implementar DEVE normalizar username e domain para minúsculas ASCII.
4. **Unicidade:** o par (`username_normalizado`, `domain_normalizado`) é globalmente único.
5. **Caracteres proibidos:** espaço, `#`, caracteres de controle, não-ASCII no username (v0.1).
6. **Separador:** o caractere `#` é reservado como delimitador da identidade.
7. **Nomes reservados:** o servidor DEVE reservar pelo menos: `admin`, `administrator`, `system`, `root`, `support`, `help`, `security`, `postmaster`, `abuse`, `api`, `www`, `sociverso`, `federation`. Lista local pode ser maior.
8. **Domínio federável:** para federação pública, o domínio DEVE ser publicamente resolvível e servir `/.well-known/sociverso` por HTTPS.
9. **Desenvolvimento local:** `localhost` PODE ser aceito localmente, mas NÃO é identidade federável.

## 5. Exemplos

Válidos:

| Entrada | Forma canônica |
|---|---|
| `#johndoe#example.com` | `#johndoe#example.com` |
| `#John_Doe#Example.COM` | `#john_doe#example.com` |
| `#a1b#social.example.org` | `#a1b#social.example.org` |
| `#user.name-2#node.example` | `#user.name-2#node.example` |

Inválidos:

| Valor | Motivo |
|---|---|
| `johndoe#example.com` | falta `#` inicial |
| `#ab#example.com` | username com menos de 3 caracteres |
| `#-john#example.com` | começa com hífen |
| `#john.#example.com` | termina com ponto |
| `#jo hn#example.com` | espaço |
| `#joão#example.com` | não-ASCII (v0.1) |
| `#john#doe#example.com` | `#` extra no username/domínio |

## 6. Resolução de identidade

Dada `#johndoe#example.com`:

1. Normalizar para `#johndoe#example.com`.
2. Extrair `domain` = `example.com`.
3. Obter descoberta: `GET https://example.com/.well-known/sociverso`.
4. Usar `server.api_base` para API cliente-servidor e `server.inbox` para federação.

Formato de descoberta: ver [FEDERATION.md](FEDERATION.md) e ADR-0002.

## 7. Identificador interno

Além do handle público, o servidor DEVE atribuir um ID interno opaco (ULID, ADR-0003) ao ator. O ID interno é estável; o handle é o identificador humano/federado. A estratégia de renomeação/migração é pendente (Q-001).

## 8. Compatibilidade

- Implementações DEVEM rejeitar identidades fora desta gramática.
- Implementações DEVEM comparar pela forma canônica.
- Implementações NÃO DEVEM criar usernames que colidam após normalização.

## 9. Questões pendentes

- Q-001: renomeação/migração de identidade.
- Q-002: IDN/punycode.
- Q-003: domínio com porta em desenvolvimento.
