# Sociverso SPEC — Autenticação e Autorização

**Status:** Consolidado (Etapa 2)  
**Versão:** 0.1.0-draft  
**Referência:** ADR-0005, ADR-0006

## 1. Objetivo

Definir como usuários/clientes provam identidade perante um servidor Sociverso (cliente-servidor) e como as ações são autorizadas.

Autenticação servidor-servidor (federação) é tratada em [FEDERATION.md](FEDERATION.md) e [SECURITY.md](SECURITY.md).

## 2. Autenticação (cliente-servidor)

### 2.1. Credencial primária

- A credencial primária no v0.1 é **senha**.
- Senhas NÃO DEVEM ser armazenadas em texto puro.
- O servidor DEVE usar hash forte: **Argon2id** (preferencial) ou **bcrypt** (fallback documentado). Parâmetros DEVEM seguir recomendação atual segura da implementação.
- O servidor PODE impor política mínima de senha (comprimento mínimo recomendado: 8; melhor: 12+).

### 2.2. Registro

Requisição (exemplo):

```json
{
  "username": "johndoe",
  "password": "senha-forte-exemplo",
  "display_name": "John Doe"
}
```

Regras:

1. `username` DEVE seguir a gramática de [IDENTITY.md](IDENTITY.md).
2. Username normalizado DEVE estar disponível.
3. O servidor cria ator local + perfil inicial.
4. A resposta NÃO DEVE incluir hash de senha.

Resposta (exemplo):

```json
{
  "actor": {
    "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6J5",
    "handle": "#johndoe#example.com",
    "display_name": "John Doe"
  }
}
```

### 2.3. Login

Requisição (exemplo):

```json
{
  "account": "#johndoe#example.com",
  "password": "senha-forte-exemplo",
  "client": {
    "name": "Topicos K",
    "version": "0.1.0"
  }
}
```

Notas:

- `account` PODE ser o handle completo (`#user#domain`) ou o username local quando o cliente já está vinculado ao servidor.
- O servidor DEVE aceitar o handle completo.

Resposta (exemplo):

```json
{
  "session": {
    "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K700",
    "token": "sctok_...valor-opaco-aleatorio...",
    "token_type": "Bearer",
    "created_at": "2026-12-19T12:00:00Z",
    "expires_at": "2027-01-18T12:00:00Z"
  },
  "actor": {
    "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6J5",
    "handle": "#johndoe#example.com"
  }
}
```

### 2.4. Token de sessão

- Token opaco, alta entropia (mínimo 256 bits).
- Valor bruto retornado apenas na criação.
- Servidor armazena apenas hash do token (ex.: SHA-256) + metadados.
- Uso:

```http
GET /api/v1/session
Authorization: Bearer sctok_...valor-opaco-aleatorio...
```

### 2.5. Validação de sessão

Para cada requisição autenticada, o servidor DEVE validar:

1. token presente e bem formado;
2. hash do token existe;
3. sessão não expirada;
4. sessão não revogada;
5. conta/ator ativo e autorizado.

### 2.6. Logout e revogação

- `logout`: revoga a sessão atual.
- `logout-all`: revoga todas as sessões ativas da conta.
- Troca de senha DEVERIA revogar sessões existentes (comportamento exato a definir; recomendação: revogar todas exceto a atual, mediante confirmação).

### 2.7. Metadados de sessão

Campos recomendados:

| Campo | Descrição |
|---|---|
| `id` | ULID da sessão |
| `actor_id` | Ator dono |
| `token_hash` | Hash do token |
| `client_name` | Nome do cliente |
| `client_version` | Versão |
| `created_at` | Criação |
| `last_used_at` | Último uso |
| `expires_at` | Expiração |
| `revoked_at` | Revogação (nulo se ativa) |
| `ip` / `user_agent` | Opcional; sujeito a política de privacidade |

## 3. Autorização

### 3.1. Princípios

- Negar por padrão.
- Autorização é avaliada no servidor.
- Cliente nunca é autoridade de permissão.

### 3.2. Modelo v0.1 (ACL por recurso)

O v0.1 usa um modelo simples baseado em:

- **ator autenticado** (quem faz a ação);
- **dono do recurso** (actor/owner);
- **visibilidade** do objeto (`public`, `unlisted`, `followers`, `direct`) — ver [OBJECTS.md](OBJECTS.md);
- **relação** (ex.: seguidor aceito);
- **endereçamento** (`to`/`cc`).

### 3.3. Matriz mínima

| Ação | Regra mínima |
|---|---|
| Criar objeto próprio | Requer sessão válida; `actor` do objeto DEVE ser o ator autenticado |
| Ler objeto público | Permitido |
| Ler objeto `unlisted` | Permitido com referência direta (não listado) |
| Ler objeto `followers` | Autor ou seguidor aceito |
| Ler objeto `direct` | Autor ou destinatário explícito em `to`/`cc` |
| Atualizar objeto | Somente autor (ou regra administrativa local explícita) |
| Remover objeto | Somente autor (ou regra administrativa local explícita) |
| Criar Follow | Ator autenticado; não seguir a si mesmo |
| Aceitar/Reject Follow | Somente alvo do follow |
| Revogar sessão | Dono da sessão |

Casos não listados: negar por padrão.

### 3.4. Erros de autorização

- Não autenticado: `401` (`auth.required` / `auth.invalid_token`).
- Autenticado sem permissão: `403` (`auth.forbidden`).
- Recurso inexistente com necessidade de não vazar existência: PODE retornar `404` (`resource.not_found`) conforme política.

## 4. Ameaças e controles

| Ameaça | Controle |
|---|---|
| Brute force | Rate limit, backoff, auditoria |
| Credential stuffing | Rate limit, hash forte, possibilidade de bloqueio adaptativo |
| Roubo de token | HTTPS, expiração, hash no banco, revogação |
| CSRF | Mitigação conforme transporte (ver Q-010) |
| Enumeração de contas | Mensagens/tempos consistentes onde aplicável |

## 5. Questões pendentes

- Q-006: recuperação de conta.
- Q-010: proteção CSRF (modelo final para clientes web).
- MFA/2FA (futuro).
- Confirmação de e-mail/telefone (fora do briefing).
- Política de lockout.
