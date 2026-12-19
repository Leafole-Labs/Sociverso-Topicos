# Tópicos K

Cliente web oficial do **Sociverso**, desenvolvido pela **Leafole Labs**.

## Status

Fundação. Nenhuma interface implementada nesta etapa.

## Princípios

- Cliente independente (não compartilha código-fonte com o Tópicos A).
- Frontend próprio em `Frontend/`.
- Saída de build própria em `Aplicação final/`.
- Consome a mesma API do Sociverso que o Tópicos A e clientes de terceiros.
- Não contém lógica canônica de dados; o servidor Sociverso é a fonte de verdade.

## Estrutura

```text
Tópicos K/
├── Frontend/          # Código-fonte (HTML/CSS/JS)
└── Aplicação final/   # Artefato de build (gerado)
```
