# F2-US-39/T02 — Exportação Markdown

O formato aberto escolhido é `agentdock-memory-markdown-v1`: um manifesto JSON e um arquivo Markdown por entry. OKF não entra enquanto a especificação concreta não for validada.

O pacote traz só memória `published` que o ator pode ler. Arquivada fica de fora. Outro quadro sem grant não aparece. O manifesto guarda id, revisão, título, kind, origem, hash e caminho. O arquivo é o Markdown. O hash é SHA-256 desse texto.

Não há `lease_token`, bearer nem chave de idempotência. A rota é `GET /workspaces/{workspace_id}/memory/export`.
