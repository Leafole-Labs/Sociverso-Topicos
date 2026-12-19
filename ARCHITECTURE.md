# Arquitetura Inicial — Leafole Social

Este documento registra a arquitetura inicial do Leafole Social, as decisões técnicas adotadas na fundação e os pontos que permanecem em aberto. Ele deve evoluir junto com a especificação e a implementação.

> **Regra de ouro:** Sociverso, Tópicos K e Tópicos A são partes distintas do mesmo ecossistema. O protocolo não depende dos clientes; os clientes não dependem um do outro.

## 1. Visão geral do ecossistema

```text
┌───────────────────────────────┐     ┌───────────────────────────────┐
│          Tópicos K            │     │          Tópicos A            │
│  (cliente web independente)   │     │  (cliente web independente)   │
│  Frontend/  →  Aplicação final│     │  Frontend/  →  Aplicação final│
└───────────────┬───────────────┘     └───────────────┬───────────────┘
                │           HTTP/JSON                 │
                └──────────────┬──────────────────────┘
                               │
                    ┌──────────▼──────────┐
                    │      Sociverso      │
                    │  API HTTP (PHP)     │
                    │  Core (protocolo)   │
                    │  Database (SQLite)  │
                    └──────────┬──────────┘
                               │ Federação (server-to-server)
                    ┌──────────▼──────────┐
                    │  Outro servidor     │
                    │  compatível com     │
                    │  Sociverso          │
                    └─────────────────────┘
```

- **Tópicos K e Tópicos A** são clientes. Eles renderizam interface, coletam entrada do usuário e chamam a API do Sociverso.
- **Sociverso** é a fonte de verdade: identidade, autenticação, autorização, armazenamento, objetos, atividades e federação.
- **Federação** acontece entre servidores Sociverso. Clientes não participam diretamente da federação.

## 2. Princípios arquiteturais

1. **Protocolo primeiro.** A especificação (`Sociverso/SPEC/`) define o comportamento interoperável. A implementação de referência deve seguir a especificação, não o contrário.
2. **Fonte de verdade no servidor.** Publicações, conversas, relações e estado de conta vivem no servidor Sociverso. Clientes mantêm apenas estado local de sessão/cache de interface.
3. **Clientes independentes.** K e A têm árvores de código, builds e artefatos separados. Nenhum importa o outro. Um pode evoluir, quebrar ou ser substituído sem afetar o outro.
4. **Mesma API, experiências diferentes.** K e A consomem a mesma API do Sociverso. Diferenças entre clientes são de interface/experiência, não de contrato de dados privado.
5. **Sem compatibilidade legada.** Nenhum formato, endpoint ou comportamento é herdado dos projetos antigos.
6. **Mínimo de dependências.** Dependências externas só entram com justificativa clara (segurança, manutenção, custo de implementar do zero).
7. **Segurança verificável.** Entradas validadas, ações autenticadas, ações federadas verificadas quanto a origem/integridade.

## 3. Sociverso (protocolo)

### 3.1. Responsabilidades

O Sociverso é responsável por:

- **Identidade:** formato, resolução e unicidade de identidades (`#username#domain`).
- **Autenticação:** prova de identidade do usuário/cliente e emissão de credenciais de sessão.
- **Autorização:** quem pode ler/criar/alterar/remover cada recurso.
- **Objetos:** representação canônica de entidades sociais (perfil, publicação, mídia, etc., a definir na SPEC).
- **Atividades:** ações sobre objetos (criar, curtir, seguir, etc., a definir na SPEC).
- **Federação:** entrega e recebimento de atividades entre servidores compatíveis.
- **Armazenamento:** persistência confiável e validada dos dados.

### 3.2. Separação SPEC x implementação

| Camada | Papel | Depende de |
|---|---|---|
| `SPEC/` | Norma pública do protocolo | Nada |
| `Core/` | Lógica de domínio da implementação de referência | SPEC |
| `API/` | Exposição HTTP da implementação de referência | Core |
| `Database/` | Persistência da implementação de referência | Core (modelos) |
| `tests/` | Verificação do comportamento | Core/API/Database |

A SPEC deve ser legível sem conhecer o código PHP. A implementação de referência deve ser substituível por outra implementação compatível com a SPEC.

### 3.3. Identidade (decisão base)

A sintaxe de identidade definida no briefing do projeto é:

```text
#username#domain
```

Exemplo: `#johndoe#example.com`.

**Status:** decisão base aceita (vem do briefing). Os detalhes normativos (caracteres permitidos, normalização, case folding, comprimento, resolução de domínio, unicidade global/local) serão definidos em `Sociverso/SPEC/IDENTITY.md`.

**Consequência importante:** o `domain` vincula a identidade à autoridade do servidor. A resolução e a federação precisarão de um mecanismo de descoberta baseado no domínio (detalhe em aberto na SPEC).

### 3.4. Decisões técnicas iniciais (Sociverso)

| # | Decisão | Status | Justificativa | Consequência |
|---|---|---|---|---|
| S1 | Protocolo próprio, independente de ActivityPub/AT Protocol | **Decidido** (briefing) | Requisito fundamental do projeto | Exige especificação completa própria; sem herança de semântica externa |
| S2 | Identidade `#username#domain` | **Decidido** (briefing) | Requisito fundamental do projeto | SPEC deve formalizar parsing, normalização e resolução |
| S3 | Implementação de referência em PHP | **Decidido** (briefing) | Stack planejada; ampla disponibilidade em hospedagem | Core deve ser modular para não acoplar lógica de domínio a detalhes HTTP |
| S4 | SQLite como armazenamento da implementação de referência | **Decidido** (briefing) | Simples, local, reproduzível, sem serviço externo | Bom para referência/desenvolvimento; exige decidir estratégia para concorrência/escalabilidade no futuro |
| S5 | API HTTP com JSON como formato de troca | **Proposto** | Simples, legível, suportado nativamente pelos clientes web | Contrato deve ser versionado; tipos e erros precisam ser estáveis |
| S6 | Versionamento de API por prefixo (`/api/v1`) | **Proposto** | Permite evolução sem quebrar clientes | Requer política de depreciação quando houver v2 |
| S7 | Autenticação por sessão/token emitido pelo servidor | **Proposto** | Clientes web precisam de credencial portátil e revogável | Requer definição de fluxo de login, escopo, expiração, revogação e proteção CSRF/roubo de token |
| S8 | Assinatura de mensagens federadas | **Proposto** | Federação sem confiança cega exige prova de origem e integridade | Requer decisão sobre algoritmo, gestão de chaves e rotação (ver pontos em aberto) |
| S9 | IDs de objetos globalmente únicos e opacos (ULID/UUID) | **Proposto** | Evita colisão entre servidores e vazamento de contagem | Formato exato a definir na SPEC |
| S10 | Validação estrita de entrada em toda borda (cliente→API, servidor→servidor) | **Decidido** | Requisito de segurança do projeto | Aumenta trabalho inicial, reduz classe inteira de bugs/abuso |

### 3.5. Pontos em aberto (Sociverso)

Estes pontos precisam de decisão antes da implementação correspondente:

| Ponto | Opções | Recomendação inicial | Impacto |
|---|---|---|---|
| Formato de assinatura federada | Assinatura HTTP (estilo detached) vs envelope assinado (JWS-like próprio) | **Envelope assinado** com payload canônico JSON + assinatura destacada; mais fácil de testar/armazenar | Define formato de verificação e bibliotecas necessárias |
| Algoritmo de chave | Ed25519 vs RSA | **Ed25519** (chaves pequenas, rápido, moderno) | Requer suporte na stack PHP/Python escolhida |
| Descoberta de servidor | `/.well-known/sociverso` vs endpoint dedicado + DNS | **`/.well-known/sociverso`** servindo documento JSON de descoberta | Define como resolver `#user#domain` para endpoints |
| Formato de ID | UUIDv4, UUIDv7, ULID | **ULID** (ordenável, URL-safe) | Afeta indexação e legibilidade de logs |
| Modelo de autorização | ACL simples por tipo de objeto vs política por capacidade | **ACL simples** no início (público, seguidores, direto) | Deve ser extensível sem quebrar SPEC |
| Senha/credencial | senha + hash local vs suporte futuro a múltiplos métodos | **Senha com hash forte (Argon2id/bcrypt conforme disponibilidade)** no início | Define tabela de credenciais e fluxo de recuperação |
| Transporte de tempo real | polling vs SSE vs WebSocket | **Polling** no MVP, SSE como evolução | Impacta complexidade de infra e experiência dos clientes |
| Mídia/arquivos | fora do MVP vs objeto de mídia desde o início | **Definir objeto de mídia na SPEC, implementar depois** | Evita retrabalho no modelo de objetos |

As recomendações acima são propostas técnicas iniciais; devem ser confirmadas antes de virar norma na SPEC/implementação.

## 4. API do Sociverso (contrato cliente-servidor)

### 4.1. Papel da API

A API HTTP é a fronteira entre clientes (Tópicos K, Tópicos A, clientes de terceiros) e o servidor Sociverso. Ela:

- expõe operações de conta, sessão, perfil, conteúdo e interação;
- aplica autenticação e autorização;
- valida entrada;
- retorna dados no formato definido pela SPEC/contrato de API;
- não contém lógica de interface.

### 4.2. Forma de consumo pelos clientes (K e A)

Ambos os clientes consomem a **mesma API** do mesmo servidor. O fluxo é:

```text
[Usuário] → [Tópicos K ou A] → HTTPS/JSON → [API Sociverso] → [Core/DB]
                                                        ↘
                                                  [Federação]
```

Regras de consumo:

1. **Mesmo contrato.** K e A usam os mesmos endpoints, mesmos formatos de requisição/resposta e mesmos códigos de erro.
2. **Sem backdoors.** Nenhum cliente recebe endpoint privilegiado que não esteja definido na API. Diferenças de experiência são resolvidas no cliente.
3. **Autenticação explícita.** Cada requisição autenticada envia credencial de sessão (por exemplo, `Authorization: Bearer <token>` — formato exato a definir).
4. **Servidor configurável.** O cliente deve permitir informar o servidor/domínio do usuário (pois a conta é `#user#domain`). O cliente resolve o endpoint da API do servidor a partir da descoberta do domínio (mecanismo a definir na SPEC).
5. **Sem estado canônico no cliente.** Cache local é permitido para desempenho/UX, mas o servidor é autoritativo.
6. **Tratamento uniforme de erros.** A API deve retornar erros JSON estruturados (código, mensagem, detalhes) para que K e A apresentem feedback consistente.

### 4.3. Superfície inicial prevista (rascunho)

> Rascunho de orientação, não contrato final. Os nomes/formatos serão consolidados na SPEC e na documentação de API.

- `GET /.well-known/sociverso` — descoberta do servidor.
- `POST /api/v1/auth/register` — criação de conta.
- `POST /api/v1/auth/login` — autenticação.
- `POST /api/v1/auth/logout` — encerramento de sessão.
- `GET /api/v1/session` — sessão atual.
- `GET /api/v1/profiles/:handle` — perfil público.
- `PATCH /api/v1/profile` — atualização do próprio perfil.
- `POST /api/v1/posts` — criar publicação.
- `GET /api/v1/posts/:id` — obter publicação.
- `GET /api/v1/timeline` — linha do tempo (definição depende da SPEC).
- Endpoints de federação (server-to-server) — separados dos endpoints de cliente.

A separação entre rotas **cliente-servidor** e **servidor-servidor** deve ser explícita desde o início.

## 5. Tópicos K e Tópicos A

### 5.1. Independência

K e A são dois produtos cliente distintos:

| Aspecto | Tópicos K | Tópicos A |
|---|---|---|
| Código-fonte | `Tópicos K/Frontend/` | `Tópicos A/Frontend/` |
| Build | `Tópicos K/Aplicação final/` | `Tópicos A/Aplicação final/` |
| Identidade visual | Própria | Própria |
| Navegação/UX | Própria | Própria |
| API consumida | Mesma API Sociverso | Mesma API Sociverso |
| Conta/dados | Mesma conta no servidor | Mesma conta no servidor |

Consequências práticas:

- Não existe "modo K/A" dentro do mesmo app.
- Não existe import de código do K pelo A (nem o inverso).
- Cada cliente tem seu próprio `index.html`/entrypoint, assets e organização interna.
- Um bug visual no K não implica alteração no A.
- Funcionalidades podem ser entregues em momentos diferentes, desde que não violem o contrato do protocolo.

### 5.2. O que pode ser compartilhado

`Shared/` existe apenas para artefatos **realmente neutros** e **opt-in**, por exemplo:

- especificações de contrato exportadas (OpenAPI/JSON schema) geradas a partir da SPEC;
- ícones/marca do projeto (não da UI de um cliente específico);
- fixtures de teste de contrato.

O que **não** deve ir para `Shared/` por padrão:

- componentes de UI de K ou A;
- lógica de estado/routing de um cliente;
- "framework interno" criado só para unir K e A artificialmente.

Regra: duplicação pequena é preferível a acoplamento ruim entre clientes.

### 5.3. Estratégia de frontend (em aberto)

A stack de frontend (HTML/CSS/JS) está definida, mas a organização interna de cada cliente está em aberto:

| Opção | Prós | Contras |
|---|---|---|
| HTML/CSS/JS vanilla por cliente | Zero dependência, máximo controle, alinhado ao briefing | Exige disciplina para não virar espaguete; mais código manual |
| Vanilla + módulos ES simples | Organização sem bundler pesado | Requer convenção clara de módulos |
| Micro-build por cliente (ex.: empacotamento mínimo via Python) | Permite separar arquivos em dev e gerar saída limpa | Adiciona etapa de build no frontend |

**Recomendação inicial:** começar com **HTML/CSS/JS vanilla modular (ES modules)**, sem framework, com build simples de cópia/empacotamento por cliente. Isso respeita a stack do briefing, mantém independência e evita dependência desnecessária. A decisão final deve ser registrada quando o Tópicos K iniciar.

## 6. Banco de dados (implementação de referência)

- SQLite, arquivo local gerenciado pelo Sociverso.
- Esquema versionado em `Sociverso/Database/schema.sql` (estado atual) e migrações em `Sociverso/Database/migrations/`.
- Toda escrita passa por validação do Core.
- Tabelas/colunas serão modeladas a partir da SPEC (objetos, atividades, identidades, sessões, chaves).

## 7. Build

- `build.bat` (Windows) e `build.sh` (Linux/Unix) são pontos de entrada finos.
- A lógica real do build fica em Python (compartilhada entre OS).
- O build deve aceitar alvo (`topicos-k`, `topicos-a`, `all` — nomes finais a definir).
- Cada build:
  - lê de `Tópicos K/Frontend/` ou `Tópicos A/Frontend/`;
  - produz saída em `Tópicos K/Aplicação final/` ou `Tópicos A/Aplicação final/`;
  - não modifica o frontend-fonte;
  - não lê nem escreve no diretório do outro cliente.

## 8. Segurança (diretrizes iniciais)

- Hash de senha com algoritmo forte (Argon2id preferencial; fallback documentado).
- Tokens de sessão aleatórios, armazenados com hash no servidor.
- Validação de formato e tamanho em toda entrada.
- Proteção contra enumeração de contas onde aplicável.
- CSRF considerado no desenho da autenticação web.
- Assinatura/verificação em toda atividade federada.
- Rate limiting previsto na API (mecanismo a definir).
- Nenhum segredo em arquivo versionado.

## 9. Estado após Etapa 2 (especificação)

As decisões fundamentais da Etapa 2 foram formalizadas na SPEC e registradas em `Sociverso/SPEC/adr/`:

- Identidade (gramática/normalização): **Aceita** (ADR-0001).
- Descoberta `/.well-known/sociverso`: **Aceita** (ADR-0002).
- IDs globais ULID: **Aceita** (ADR-0003).
- Federação com JSON assinado + Ed25519: **Aceita** (ADR-0004).
- Autenticação por token de sessão opaco: **Aceita** (ADR-0005).
- Visibilidade (`public`, `unlisted`, `followers`, `direct`): **Aceita** (ADR-0006).
- Canonicalização JCS para assinatura: **Proposta** (ADR-0007).
- Versionamento SPEC/API: **Proposta** (ADR-0008).

### Pendências que devem ser fechadas antes da implementação federada

- ADR-0007: vetores de teste de canonicalização/assinatura e confirmação de biblioteca JCS na stack PHP.
- Q-004: prova de posse de domínio e rotação de chaves.
- Q-005: política de retry/backoff/dead-letter.
- Q-010: política CSRF para clientes web.

### Pendências que podem ser fechadas durante o Core/API (sem quebrar a SPEC)

- Q-006: recuperação de conta.
- Q-007: rich text.
- Q-008: mídia/anexos.
- Q-009: edição/exclusão/tombstones.
- Q-011: rate limits normativos.
- Q-012: extensibilidade de tipos/campos.

Nenhuma implementação funcional foi iniciada nesta etapa.
