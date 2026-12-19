# Sociverso SPEC — Segurança

**Status:** Consolidado (Etapa 2)  
**Versão:** 0.1.0-draft  
**Referência:** ADR-0004, ADR-0005, ADR-0007

## 1. Objetivo

Definir requisitos mínimos de segurança, privacidade e validação para implementações compatíveis com o Sociverso.

## 2. Princípios

- **Negar por padrão.**
- **Validar em toda borda** (cliente->servidor e servidor->servidor).
- **Defesa em profundidade.**
- **Mínimo privilégio.**
- **Privacidade por padrão.**

## 3. Transporte

- HTTPS/TLS é obrigatório para federação pública e recomendado para toda API pública.
- HTTP só pode ser usado em desenvolvimento local isolado.
- Implementações NÃO DEVEM federar para endpoints HTTP públicos.

## 4. Credenciais e sessões

- Senhas: hash forte (Argon2id preferencial; bcrypt fallback documentado).
- Tokens de sessão: aleatórios (>= 256 bits de entropia), opacos, hash no armazenamento.
- Sessões: expiração + revogação.
- Proteger login/registro contra brute force (rate limit/backoff).

## 5. Assinaturas federadas (Ed25519)

### 5.1. Decisão

A federação usa JSON assinado com Ed25519 (ADR-0004).

### 5.2. Regras

- Algoritmo permitido no v0.1: `Ed25519`.
- Chaves públicas publicadas em `/.well-known/sociverso`.
- Cada chave tem `key_id` estável.
- Mensagens federadas DEVEM incluir assinatura válida.
- Receptor DEVE rejeitar:
  - algoritmo desconhecido;
  - `key_id` desconhecido;
  - assinatura inválida;
  - ator fora do domínio da chave;
  - `signed_at` fora da janela permitida.

### 5.3. Envelope (resumo)

```json
{
  "type": "SignedActivity",
  "key_id": "ed25519-2026-01",
  "algorithm": "Ed25519",
  "signed_at": "2026-12-19T12:00:00Z",
  "actor": "#alice#example.com",
  "payload": { },
  "signature": "BASE64URL"
}
```

Canonicalização dos bytes assinados: ADR-0007 (proposta JCS/RFC 8785).

### 5.4. Gestão de chaves

- Servidor DEVE possuir ao menos uma chave ativa de assinatura.
- Chave privada NUNCA sai do servidor.
- Rotação: publicar nova chave como `active` antes de retirar a antiga; manter antiga por janela de transição.
- Revogação: marcar chave como `revoked` no discovery e rejeitar novas assinaturas.
- Q-004: prova de posse de domínio/rotação segura.

## 6. Autorização

- Toda mutação requer autenticação/autorização.
- Leitura de recurso não público requer autorização.
- Visibilidade aplicada no servidor (ADR-0006).
- Operações administrativas locais devem ser explícitas e auditáveis.

## 7. Validação de entrada

Implementações DEVEM validar:

- JSON bem-formado;
- tamanho máximo do corpo;
- tipos e campos obrigatórios;
- formato de identidade (ADR-0001);
- formato de ULID (ADR-0003);
- enums conhecidos (`type`, `visibility`, `status`);
- limites de texto/coleções.

Recomendações iniciais:

| Item | Limite recomendado |
|---|---:|
| Corpo HTTP API | 1 MiB |
| Corpo inbox federado | 1 MiB |
| `Note.content.text` | 5000 chars |
| `display_name` | 64 chars |
| `summary` | 500 chars |
| Itens em arrays (`to`/`cc`) | 100 |

## 8. Anti-abuso e disponibilidade

- Rate limit em login, registro, criação de conteúdo e inbox federado.
- Backoff em falhas de autenticação.
- Limite de tamanho e timeout em requisições federadas.
- Proteção contra replay (idempotência por ID + janela de `signed_at`).

## 9. Privacidade

- Não expor hashes de senha, tokens, chaves privadas.
- Logs sem segredos.
- Minimizar metadados pessoais.
- Respeitar visibilidade em todas as interfaces.

## 10. Armazenamento

- Consultas parametrizadas (sem SQL string concatenada com entrada).
- Banco fora da raiz web pública.
- Backups tratados como sensíveis.

## 11. Auditoria mínima

Registrar (sem segredos):

- falhas de login;
- revogações de sessão;
- assinaturas federadas inválidas;
- replays detectados;
- rejeições de autorização.

## 12. Questões pendentes

- Q-004: prova de posse de domínio / rotação.
- Q-010: CSRF.
- Q-011: rate limits normativos.
- Threat model formal v0.1.
- Política de retenção de logs.
