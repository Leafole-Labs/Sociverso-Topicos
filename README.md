# Leafole Social

**Leafole Social** é um ecossistema de rede social federada desenvolvido do zero pela **Leafole Labs**.

O projeto é composto por três partes principais:

- **Sociverso** — um protocolo próprio e independente para redes sociais federadas.
- **Tópicos K** — cliente web oficial do Sociverso, com frontend e experiência próprios.
- **Tópicos A** — cliente web oficial do Sociverso, com frontend e experiência próprios.

> **Status:** Etapa 2 (especificação inicial) concluída em nível documental. Nenhuma funcionalidade de rede social está implementada ainda.

## Princípios

- **Independência de protocolo:** o Sociverso não depende de ActivityPub, AT Protocol ou de qualquer outro protocolo social existente.
- **Recomeço limpo:** esta base é nova. Código, estruturas e decisões de projetos anteriores de Sociverso/Tópicos são depreciados e não fazem parte deste repositório.
- **Separação de responsabilidades:** o protocolo (Sociverso) é independente dos clientes (Tópicos K e Tópicos A). Os clientes são independentes entre si.
- **Interoperabilidade por especificação:** qualquer servidor ou cliente compatível com a especificação do Sociverso deve poder interoperar, sem depender do código dos Tópicos.
- **Segurança e privacidade por padrão:** validação, autenticação e controle de acesso são requisitos de projeto, não complementos tardios.

## Estrutura do repositório

```text
Leafole Social/
├── Sociverso/              # Protocolo: especificação, núcleo, API, banco e testes
│   ├── SPEC/               # Especificação pública do protocolo (independente da implementação)
│   ├── Core/               # Implementação de referência do núcleo do protocolo
│   ├── API/                # Interfaces HTTP e documentação de API
│   ├── Database/           # Esquema e migrações (SQLite)
│   └── tests/              # Testes do protocolo/núcleo/API
├── Tópicos K/              # Cliente web oficial K
│   ├── Frontend/           # Código-fonte do frontend do K
│   └── Aplicação final/    # Saída de build do K (gerada)
├── Tópicos A/              # Cliente web oficial A
│   ├── Frontend/           # Código-fonte do frontend do A
│   └── Aplicação final/    # Saída de build do A (gerada)
├── Shared/                 # Recursos compartilhados entre clientes (apenas quando justificável)
├── ARCHITECTURE.md         # Arquitetura inicial e decisões técnicas
├── README.md
├── LICENSE
├── build.bat               # Entrada de build (Windows)
└── build.sh                # Entrada de build (Linux/Unix)
```

## Os três componentes

### Sociverso (protocolo)

O Sociverso define como identidades, objetos, atividades e federação funcionam na rede. Ele será documentado em `Sociverso/SPEC/` e terá uma implementação de referência em `Sociverso/Core/` e `Sociverso/API/`.

Características planejadas:

- Identidade federada com sintaxe `#username#domain` (ex.: `#johndoe#example.com`).
- Mecanismos próprios de autenticação e autorização.
- Objetos e atividades definidos pelo próprio protocolo.
- Federação servidor-a-servidor com validação de origem e integridade.
- Especificação pública, independente da implementação de referência.

### Tópicos K

Cliente web oficial do Sociverso. Possui frontend, organização de código, identidade visual e experiência de navegação próprios. Consome a API do Sociverso e pode ser construído/distribuído de forma independente.

### Tópicos A

Cliente web oficial do Sociverso. Possui frontend, organização de código, identidade visual e experiência de navegação próprios. Consome a mesma API do Sociverso e pode ser construído/distribuído de forma independente.

K e A são aplicações distintas (não são o mesmo app com um seletor de tema). Ambas acessam os mesmos servidores Sociverso e a mesma conta do usuário.

## Tecnologias planejadas

| Tecnologia | Responsabilidade |
|---|---|
| PHP | Backend / implementação HTTP do Sociverso |
| Python | Ferramentas auxiliares, build e testes |
| SQLite | Armazenamento de dados |
| HTML | Estrutura dos frontends |
| CSS | Estilização |
| JavaScript | Interatividade |

Mudanças relevantes na stack devem ser documentadas e justificadas em `ARCHITECTURE.md`.

## Build (planejado)

O build será centralizado com lógica em Python:

- `build.bat` — entrada para Windows.
- `build.sh` — entrada para Linux/Unix.

Objetivos previstos:

```text
build Tópicos K
build Tópicos A
build all
```

Cada cliente será gerado separadamente em sua própria pasta `Aplicação final/`, sem misturar artefatos de K e A.

## Documentação

- [`ARCHITECTURE.md`](ARCHITECTURE.md) — arquitetura inicial, separação K/A, decisões técnicas e pontos em aberto.
- [`Sociverso/SPEC/OVERVIEW.md`](Sociverso/SPEC/OVERVIEW.md) — visão geral da especificação do protocolo.
- [`Sociverso/SPEC/ERRORS.md`](Sociverso/SPEC/ERRORS.md) — contrato de erros da API.
- [`Sociverso/SPEC/COMPATIBILITY.md`](Sociverso/SPEC/COMPATIBILITY.md) — requisitos de compatibilidade entre implementações.
- [`Sociverso/SPEC/adr/README.md`](Sociverso/SPEC/adr/README.md) — decisões arquiteturais (ADRs) e questões pendentes.
- Demais documentos de especificação em [`Sociverso/SPEC/`](Sociverso/SPEC/).

## Desenvolvimento

O desenvolvimento segue etapas progressivas:

1. Fundação (estrutura e arquitetura) — **concluída**
2. Especificação do Sociverso — **concluída (rascunho consolidado v0.1)**
3. Núcleo (Core)
4. API HTTP
5. Federação
6. Tópicos K
7. Tópicos A
8. Sistema de build
9. Testes e validação de compatibilidade

## Licença

A definir. Ver [`LICENSE`](LICENSE).
