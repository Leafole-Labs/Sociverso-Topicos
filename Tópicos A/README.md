# Tópicos A

Cliente web oficial do **Sociverso**, desenvolvido pela **Leafole Labs**.

## Status

Fundação. Nenhuma interface implementada nesta etapa.

## Princípios

- Cliente independente (não compartilha código-fonte com o Tópicos K).
- Frontend próprio em `Frontend/`.
- Saída de build própria em `Aplicação final/`.
- Consome a mesma API do Sociverso que o Tópicos K e clientes de terceiros.
- Não contém lógica canônica de dados; o servidor Sociverso é a fonte de verdade.

## Estrutura

```text
Tópicos A/
├── Frontend/          # Código-fonte (HTML/CSS/JS)
└── Aplicação final/   # Artefato de build (gerado)
```
