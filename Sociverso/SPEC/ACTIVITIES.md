# Sociverso SPEC — Atividades

**Status:** Consolidado (Etapa 2)  
**Versão:** 0.1.0-draft  
**Referência:** ADR-0003, ADR-0004, ADR-0006

## 1. Objetivo

Definir como ações são representadas e processadas no Sociverso.

## 2. Conceito

Uma **atividade** é um evento que descreve uma ação realizada por um ator sobre um objeto.

## 3. Envelope de atividade (normativo)

```json
{
  "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6C1",
  "type": "Create",
  "actor": "#johndoe#example.com",
  "published": "2026-12-19T12:00:00Z",
  "to": ["public"],
  "cc": [],
  "object": {
    "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6J6",
    "type": "Note",
    "actor": "#johndoe#example.com",
    "created_at": "2026-12-19T12:00:00Z",
    "visibility": "public",
    "to": ["public"],
    "cc": [],
    "content": {
      "text": "Primeiro post no Sociverso.",
      "in_reply_to": null,
      "attachments": []
    }
  }
}
```

| Campo | Tipo | Obrigatório | Descrição |
|---|---|---:|---|
| `id` | ULID | sim | ID da atividade |
| `type` | string | sim | Tipo da atividade |
| `actor` | identity | sim | Ator que realizou a ação |
| `published` | RFC 3339 UTC | sim | Momento da atividade |
| `to` | array<string> | não | Destinatários primários |
| `cc` | array<string> | não | Destinatários secundários |
| `object` | object/string | sim | Objeto embutido ou referência por ID |
| `target` | string/object/null | não | Alvo opcional |

## 4. Tipos do v0.1

| Tipo | Descrição | Objeto |
|---|---|---|
| `Create` | Cria/publica objeto | Objeto embutido |
| `Update` | Atualiza objeto próprio | Objeto embutido |
| `Delete` | Remove/tomba objeto próprio | Referência por ID + tipo |
| `Follow` | Solicita acompanhamento | Objeto `Follow` ou alvo |
| `Accept` | Aceita solicitação (ex.: Follow) | Atividade/objeto referenciado |
| `Reject` | Rejeita solicitação | Atividade/objeto referenciado |
| `Undo` | Desfaz atividade anterior | Atividade referenciada |

## 5. Regras normativas

1. `actor` da atividade DEVE ser autenticado (local) ou verificado por assinatura (federado).
2. Para `Create`/`Update`, `object.actor` DEVE ser igual a `activity.actor` (salvo regra administrativa futura explicitada).
3. Para `Delete`/`Update`, o ator DEVE ser dono do objeto.
4. Servidor DEVE validar objeto e atividade antes de persistir/encaminhar.
5. **Idempotência:** receber atividade com mesmo `id` já processada NÃO DEVE causar efeito duplicado. O servidor PODE retornar sucesso idempotente.
6. **Ordenação:** usar `published` para semântica; tolerar skew de relógio pequeno (ver SECURITY/FEDERATION).
7. Atividades inválidas DEVEM ser rejeitadas com erro estruturado.

## 6. Exemplos

### Follow

```json
{
  "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6C2",
  "type": "Follow",
  "actor": "#johndoe#example.com",
  "published": "2026-12-19T12:01:00Z",
  "to": ["#alice#remote.example"],
  "object": {
    "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6F1",
    "type": "Follow",
    "actor": "#johndoe#example.com",
    "created_at": "2026-12-19T12:01:00Z",
    "visibility": "direct",
    "to": ["#alice#remote.example"],
    "content": { "target": "#alice#remote.example", "status": "pending" }
  }
}
```

### Accept (Follow)

```json
{
  "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6C3",
  "type": "Accept",
  "actor": "#alice#remote.example",
  "published": "2026-12-19T12:02:00Z",
  "to": ["#johndoe#example.com"],
  "object": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6C2"
}
```

### Undo (Follow)

```json
{
  "id": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6C4",
  "type": "Undo",
  "actor": "#johndoe#example.com",
  "published": "2026-12-19T12:03:00Z",
  "to": ["#alice#remote.example"],
  "object": "01J0Z8K9Q6Q8K7Z8Y9N8M7K6C2"
}
```

## 7. Processamento local (cliente -> servidor)

1. Cliente autenticado chama API.
2. Servidor autentica e autoriza.
3. Servidor valida payload.
4. Servidor persiste efeito + atividade.
5. Servidor enfileira entrega federada (se houver destinatários remotos).
6. Servidor retorna resultado.

## 8. Processamento federado

Ver [FEDERATION.md](FEDERATION.md). Toda atividade federada chega em envelope assinado (ADR-0004).

## 9. Questões pendentes

- Q-005: retry/backoff de entrega.
- Q-009: semântica de Delete (tombstone/hard delete).
- Reações, bloqueio, denúncia (tipos futuros).


## Intera??es sociais (MVP)
- `Create` com `object.type=Note` e `object.content.in_reply_to` = resposta.
- `Like` com `object` = ID do objeto curtido.
- `Announce` com `object` = ID do objeto repostado (refer?ncia, sem c?pia).
- `Undo` com `object` contendo atividade `Like` ou `Announce` desfaz a intera??o.
- `Delete` remove objeto pr?prio (inclui resposta).


## Nota de implementa??o (Fase 1, local)
- `Update` ? registrada localmente para edi??es de Note (com hist?rico/revis?o no armazenamento local).
- Cita??o (`quote_of`), pin, favoritos, cole??es, rascunhos, votos de enquete e notifica??es s?o recursos locais da API nesta fase.
- **Sem suporte federado declarado/validado** para essas extens?es nesta fase; atividades federadas novas/ajustes de interoperabilidade ficam para fase posterior.
