# Sociverso — Visão Geral da Especificação

**Status:** Rascunho consolidado (Etapa 2)  
**Versão:** 0.1.0-draft  
**Última atualização:** 2026-12-19

## 1. O que é o Sociverso

O Sociverso é um protocolo próprio para redes sociais federadas. Ele define como servidores e clientes identificam usuários, autenticam ações, representam conteúdo social e trocam atividades entre servidores independentes.

O Sociverso é **independente** de ActivityPub, AT Protocol e de qualquer outro protocolo social existente. Ele não reutiliza semântica, formatos ou mecanismos desses protocolos.

## 2. Objetivos

- **Interoperabilidade:** servidores e clientes diferentes podem se comunicar se implementarem a SPEC.
- **Federação:** usuários de servidores diferentes podem interagir.
- **Independência de cliente:** o protocolo não assume Tópicos K nem Tópicos A.
- **Independência de implementação:** a implementação de referência (PHP/SQLite) não é o protocolo.
- **Segurança:** origem, integridade e autorização são verificadas.
- **Privacidade:** exposição de dados segue regras explícitas de visibilidade/autorização.
- **Evolução versionada:** mudanças incompatíveis exigem versionamento claro.

## 3. Fora de escopo (nesta fase)

- Compatibilidade com ActivityPub, AT Protocol, Mastodon, Bluesky ou similares.
- Importação de dados de projetos antigos de Sociverso/Tópicos.
- Definição completa de mídia binária, busca global, recomendação, moderação avançada ou mensagens em tempo real.
- Aplicativos móveis nativos.

## 4. Modelo de camadas

```text
┌─────────────────────────────────────────────┐
│                Clientes                     │
│   Tópicos K / Tópicos A / terceiros         │
└─────────────────────┬───────────────────────┘
                      │ API cliente-servidor (HTTPS/JSON)
┌─────────────────────▼───────────────────────┐
│             Servidor Sociverso              │
│  Identidade · Auth · Objetos · Atividades  │
│  Autorização · Armazenamento · Validação    │
└─────────────────────┬───────────────────────┘
                      │ Federação servidor-servidor (HTTPS/JSON assinado)
┌─────────────────────▼───────────────────────┐
│        Outros servidores Sociverso          │
└─────────────────────────────────────────────┘
```

## 5. Convenções normativas

Os termos **DEVE** (MUST), **NÃO DEVE** (MUST NOT), **DEVERIA** (SHOULD), **PODE** (MAY) são usados com intenção normativa nesta SPEC. Itens marcados como **Proposta** ou **Pendente** não são normativos até serem aceitos.

## 6. Documentos da SPEC

| Documento | Conteúdo |
|---|---|
| [OVERVIEW.md](OVERVIEW.md) | Visão geral, objetivos, camadas e convenções |
| [IDENTITY.md](IDENTITY.md) | Formato, gramática e resolução de identidades |
| [AUTHENTICATION.md](AUTHENTICATION.md) | Autenticação de usuários/clientes e sessões |
| [OBJECTS.md](OBJECTS.md) | Objetos sociais e visibilidade |
| [ACTIVITIES.md](ACTIVITIES.md) | Ações e envelope de atividade |
| [FEDERATION.md](FEDERATION.md) | Comunicação servidor-servidor e descoberta |
| [SECURITY.md](SECURITY.md) | Requisitos de segurança, privacidade e validação |
| [ERRORS.md](ERRORS.md) | Contrato de erros da API |
| [COMPATIBILITY.md](COMPATIBILITY.md) | Requisitos de compatibilidade entre implementações |
| [adr/README.md](adr/README.md) | Registro de decisões arquiteturais (ADRs) |

## 7. Decisões fundamentais (Etapa 2)

| Área | Decisão | Status | Referência |
|---|---|---|---|
| Identidade | Gramática formal de `#username#domain`, normalização ASCII minúscula | Aceita | ADR-0001 |
| Descoberta | `GET /.well-known/sociverso` (JSON) | Aceita | ADR-0002 |
| IDs globais | ULID (26 chars, Crockford Base32) | Aceita | ADR-0003 |
| Federação | Mensagens JSON assinadas com Ed25519 | Aceita | ADR-0004 |
| Auth cliente-servidor | Token de sessão opaco, Bearer | Aceita | ADR-0005 |
| Visibilidade | `public`, `unlisted`, `followers`, `direct` | Aceita | ADR-0006 |
| Canonicalização de assinatura | JCS (RFC 8785) para bytes assinados | Proposta | ADR-0007 |
| Versionamento | SemVer da SPEC + `/api/v1` | Proposta | ADR-0008 |

## 8. Questões pendentes

As questões pendentes são rastreadas em [adr/README.md](adr/README.md) (Q-001 a Q-012). Nenhuma implementação funcional deve assumir resolução de item pendente sem ADR correspondente.
