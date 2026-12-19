# Sociverso SPEC — Contrato de Erros da API

**Status:** Consolidado (Etapa 2)  
**Versão:** 0.1.0-draft

## 1. Objetivo

Definir um formato de erro consistente para a API cliente-servidor e para endpoints federados.

## 2. Formato de erro (normativo)

Toda resposta de erro DEVE ser JSON com o envelope:

```json
{
  "error": {
    "code": "validation.invalid_field",
    "message": "Campo inválido.",
    "details": [],
    "request_id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6E1"
  }
}
```

| Campo | Tipo | Obrigatório | Descrição |
|---|---|---:|---|
| `error.code` | string | sim | Código estável, legível por máquina |
| `error.message` | string | sim | Mensagem legível para humanos (pode ser localizada) |
| `error.details` | array | não | Detalhes estruturados (ex.: erros de campo) |
| `error.request_id` | string | não | ID de correlação (ULID) |

### Detalhe de campo (exemplo)

```json
{
  "error": {
    "code": "validation.invalid_payload",
    "message": "A requisição contém campos inválidos.",
    "details": [
      { "field": "username", "code": "format.invalid", "message": "Username inválido." },
      { "field": "password", "code": "length.min", "message": "Senha muito curta." }
    ],
    "request_id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6E2"
  }
}
```

## 3. Códigos HTTP

| HTTP | Uso |
|---:|---|
| 400 | JSON malformado, requisição inválida |
| 401 | Não autenticado / token inválido |
| 403 | Autenticado sem permissão / assinatura sem autorização |
| 404 | Recurso não encontrado (ou ocultado) |
| 409 | Conflito (duplicidade, estado conflitante) |
| 413 | Payload grande demais |
| 422 | Semântica inválida (formato OK, regra de negócio violada) |
| 429 | Rate limit |
| 500 | Erro interno |
| 503 | Indisponível temporariamente |

## 4. Catálogo de códigos (v0.1)

| Código | HTTP | Descrição |
|---|---:|---|
| `request.malformed_json` | 400 | JSON inválido |
| `request.too_large` | 413 | Corpo excede limite |
| `validation.invalid_payload` | 422 | Payload inválido |
| `validation.invalid_field` | 422 | Campo inválido |
| `auth.required` | 401 | Autenticação necessária |
| `auth.invalid_credentials` | 401 | Credenciais inválidas |
| `auth.invalid_token` | 401 | Token inválido/expirado/revogado |
| `auth.forbidden` | 403 | Sem permissão |
| `resource.not_found` | 404 | Recurso não encontrado |
| `resource.conflict` | 409 | Conflito |
| `identity.invalid` | 422 | Identidade fora da gramática |
| `identity.taken` | 409 | Username já em uso |
| `federation.invalid_signature` | 401/403 | Assinatura inválida |
| `federation.unknown_key` | 401 | Chave não encontrada |
| `federation.replay_detected` | 409 | Atividade duplicada/replay |
| `federation.invalid_envelope` | 422 | Envelope federado inválido |
| `rate_limit.exceeded` | 429 | Limite excedido |
| `server.internal_error` | 500 | Erro interno |

## 5. Regras

1. Códigos são estáveis; mensagens podem mudar.
2. Erros internos NÃO DEVEM vazar stack traces, SQL ou segredos.
3. `401` para login inválido NÃO DEVE distinguir "usuário não existe" de "senha errada".
4. Respostas `429` DEVERIAM incluir `Retry-After`.
5. Erros de validação DEVEM indicar campo quando aplicável.

## 6. Exemplo (login inválido)

```http
HTTP/1.1 401 Unauthorized
Content-Type: application/json
```

```json
{
  "error": {
    "code": "auth.invalid_credentials",
    "message": "Credenciais inválidas.",
    "request_id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6E3"
  }
}
```
