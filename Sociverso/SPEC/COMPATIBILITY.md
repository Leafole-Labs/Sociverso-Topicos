# Sociverso SPEC — Compatibilidade entre Implementações

**Status:** Consolidado (Etapa 2)  
**Versão:** 0.1.0-draft  
**Referência:** ADR-0008 (proposta), OVERVIEW

## 1. Objetivo

Definir requisitos mínimos para que servidores e clientes implementados independentemente sejam compatíveis com o Sociverso.

## 2. Níveis de conformidade

| Nível | Quem | Requisitos mínimos |
|---|---|---|
| **Servidor Sociverso compatível** | Implementação de servidor | Identity + discovery + auth + objetos/atividades + validação + segurança |
| **Servidor federável** | Servidor compatível com federação | Tudo acima + inbox federado + assinatura/verificação Ed25519 |
| **Cliente Sociverso compatível** | App/web cliente | Descoberta + consumo da API + tratamento de erros + autenticação por sessão |

## 3. Requisitos de interoperabilidade (servidor)

Um servidor compatível DEVE:

1. **Identidade:** aceitar/normalizar identidades conforme [IDENTITY.md](IDENTITY.md).
2. **Discovery:** servir `/.well-known/sociverso` válido (ADR-0002).
3. **IDs:** gerar e aceitar ULIDs válidos (ADR-0003).
4. **Objetos/Atividades:** suportar os tipos mínimos v0.1 (`Profile`, `Note`, `Follow`; `Create`, `Update?`/`Delete?`/`Follow`, `Accept`, `Reject`, `Undo`) conforme definido na SPEC.
5. **Validação:** rejeitar payload inválido com erro estruturado.
6. **Autorização:** aplicar visibilidade/ownership.
7. **Erros:** retornar envelope de erro conforme [ERRORS.md](ERRORS.md).
8. **Segurança:** HTTPS público, hashes seguros, tokens opacos.

Para ser **federável**, DEVE também:

9. Publicar chaves Ed25519 no discovery.
10. Assinar atividades federadas enviadas.
11. Verificar assinaturas recebidas.
12. Aplicar idempotência por `activity.id`.
13. Rejeitar ator/domínio inconsistente.

## 4. Requisitos de interoperabilidade (cliente)

Um cliente compatível DEVE:

1. Permitir configurar/descobrir servidor pelo domínio da identidade.
2. Consumir a mesma API versionada (`/api/v1`).
3. Enviar token por `Authorization: Bearer`.
4. Tratar erros estruturados.
5. Não assumir comportamento fora da SPEC.
6. Não depender de endpoints privados específicos de Tópicos K/A.

## 5. Compatibilidade de versão

- Implementações DEVEM declarar versão da SPEC suportada.
- Mudanças incompatíveis exigem nova versão major/prefixo de API (ADR-0008 proposta).
- Campos desconhecidos: v0.1 recomenda rejeição estrita em bordas de validação para evitar ambiguidade; extensões futuras devem ser nomeadas/versionadas.

## 6. Testes de compatibilidade (futuros)

A implementação de referência deverá fornecer (etapa 9):

- vetores de assinatura Ed25519;
- exemplos canônicos de objetos/atividades;
- casos de validação (válido/inválido);
- testes de federação entre duas instâncias.

## 7. Proibições para conformidade

- NÃO DEVE depender de formato legado de projetos antigos.
- NÃO DEVE exigir ActivityPub/AT Protocol.
- NÃO DEVE usar endpoint privado não documentado para interoperabilidade básica.
- NÃO DEVE aceitar assinatura inválida.

## 8. Questões pendentes

- Perfil mínimo exato por tipo (MUST/SHOULD por campo) para certificação.
- Conjunto de vetores de teste oficiais.
- Política de depreciação (ADR-0008).
