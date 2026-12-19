# ADR-0005 — Autenticação cliente-servidor por token de sessão opaco

- **Status:** Aceita
- **Data:** 2026-12-19
- **Decisores:** Leafole Labs (fundação da SPEC v0.1)
- **Relacionado:** `../AUTHENTICATION.md`, `../SECURITY.md`, `../ERRORS.md`

## Contexto

Os clientes (Tópicos K, Tópicos A e terceiros) precisam autenticar usuários na API do Sociverso. As opções principais eram token opaco de sessão e JWT.

## Decisão

Adotar **tokens de sessão opacos** para autenticação cliente-servidor no v0.1.

Regras:

1. O token é um valor aleatório de alta entropia (mínimo 256 bits de entropia).
2. O servidor armazena apenas o **hash** do token (ex.: SHA-256) associado à sessão; o valor bruto é mostrado apenas na criação.
3. O cliente envia o token em `Authorization: Bearer <token>`.
4. Sessões têm `created_at`, `expires_at`, `last_used_at`, `revoked_at` (opcional), e metadados mínimos de cliente.
5. Expiração padrão recomendada: 30 dias para sessão web normal; sessões "lembrar deste dispositivo" podem ter duração maior, mas DEVEM ser revogáveis.
6. Logout revoga a sessão atual; "revogar todas" revoga todas as sessões ativas da conta.
7. Senhas DEVEM ser armazenadas com Argon2id (preferencial) ou bcrypt (fallback documentado) com parâmetros seguros.

## Justificativa

- Token opaco permite revogação imediata (logout, comprometimento, troca de senha).
- Modelo simples para clientes web e implementação de referência.
- JWT exigiria estratégia de revogação/blacklist, aumentando complexidade sem benefício no MVP.

## Consequências

- Cada requisição autenticada exige consulta/validação de sessão no servidor.
- Clientes devem proteger o token em armazenamento local apropriado (risco XSS/roubo).
- CSRF precisa ser tratado conforme o modo de transporte do token (Q-010).
- MFA e refresh tokens podem ser adicionados no futuro sem quebrar o modelo base.
