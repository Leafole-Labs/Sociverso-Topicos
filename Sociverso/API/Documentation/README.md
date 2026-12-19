# Sociverso API — Documentação

**Status:** Rascunho inicial

Esta pasta documentará o contrato HTTP da implementação de referência do Sociverso.

## Princípios

- A API é a fronteira entre clientes (Tópicos K, Tópicos A, terceiros) e o servidor Sociverso.
- O contrato deve ser estável, versionado e documentado.
- Endpoints de **cliente-servidor** e **servidor-servidor** (federação) devem ser separados.
- Erros devem ser JSON estruturado.

## Consumo pelos clientes Tópicos

Os dois clientes oficiais (K e A) consomem a **mesma API**:

- Mesmo host/servidor Sociverso.
- Mesmos endpoints e formatos.
- Mesma autenticação por sessão/token.
- Sem endpoints privilegiados exclusivos de K ou A.

O cliente é responsável por:

- resolver o servidor a partir do domínio da identidade (`#user#domain`);
- armazenar a credencial de sessão localmente (com cuidado);
- tratar erros e estados offline;
- renderizar a experiência própria.

O servidor é responsável por:

- autenticar, autorizar e validar;
- persistir dados canônicos;
- federar com outros servidores.

## Estado

Nenhum endpoint está implementado nesta etapa. O rascunho de superfície inicial está em [`../../../ARCHITECTURE.md`](../../../ARCHITECTURE.md) (seção 4.3).
