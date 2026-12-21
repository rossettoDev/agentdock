---
name: agentdock-agente
description: >-
  Opera o quadro AgentDock pelo servidor MCP agentdock (listar quadros,
  assumir tarefa pronta, consultar memoria antes do claim, registrar
  progresso, entregar resultado e gravar o rascunho do que mudou) e
  cadastra um Cursor externo no mesmo quadro. Use quando o usuario pedir
  para conectar um agente ou outro Cursor, operar o board, assumir uma
  tarefa, ou quando as ferramentas MCP agentdock estiverem disponiveis.
---

# Agente no quadro AgentDock

Quem altera o codigo deste repositorio segue o `AGENTS.md`. Este fluxo vale para operar o quadro ou conectar outro Cursor.

A credencial fica em `.cursor/agentdock.env`. Nao abra esse arquivo, nao copie o bearer, a lease nem a chave de idempotencia para o chat, para commits ou para arquivos versionados.

## Conectar outro Cursor

No AgentDock, com o workspace selecionado na sessao:

1. Crie o quadro em `/boards/add`. O UUID esta em `/boards/{uuid}`.
2. Crie o agente em `/agents/add`, habilitado, limite 1.
3. Na ficha, conceda nesse quadro **Ler** e **Escrever**.
4. Crie o token com: Ler boards, Ler tarefas, Escrever tarefas, Assumir tarefas, Escrever execucao, Ler mensagens, Escrever mensagens, Ler eventos, Ler memoria, Escrever memoria, Ler documentos e Escrever documentos. Copie o segredo uma vez. Sem Ler eventos, a caixa de entrada responde 403. Sem os dois de memoria e os dois de documentos, o agente para antes do claim.
5. O UUID do workspace esta em `/workspaces/{uuid}`.

Neste clone:

1. Copie `.cursor/agentdock.env.example` para `.cursor/agentdock.env` e preencha URL, token e workspace.
2. Copie `.cursor/agentdock.board.example` para `.cursor/agentdock.board` e preencha `BOARD_ID`.
3. Recarregue o MCP. O servidor `agentdock` usa `php tools/mcp-adapter/cursor.php`. E preciso de PHP com curl.

O outro projeto nao recebe a pasta `tools`. Extraia o pacote numa pasta fixa, fora desse projeto. Copie so `.cursor/skills/agentdock-agente` para `~/.cursor/skills/` (no Windows, `%USERPROFILE%\.cursor\skills\`). No MCP do usuario, o `args` aponta para o caminho absoluto de `tools/mcp-adapter/cursor.php` dentro da pasta extraida. O modelo esta em `.cursor/mcp.outro-projeto.example.json`. O arquivo `.cursor/agentdock.env` fica na pasta extraida: o `cursor.php` acha ele sozinho. Copie apenas `.cursor/agentdock.board` para o `.cursor/` do outro projeto.

Depois dessa copia, o guia de operacao vem do servidor. Uma regra nova de memoria, documento ou lease nao pede recopiar este arquivo. Atualize o pacote do adaptador so quando `get_operating_guide` nao existir ou o MCP recusar a versao.

## Operar o quadro

Leia `BOARD_ID` em `.cursor/agentdock.board` do projeto aberto. Se esse arquivo nao existir, peca o UUID do quadro uma vez. Nao procure nem abra `agentdock.env`.

As ferramentas MCP sao o unico acesso. Antes de listar tarefas ou assumir um card:

1. Chame `get_operating_guide`.
2. Siga o `guide_markdown` devolvido. Ele e a regra atual de claim, lease, memoria e documentos.
3. Se `missing_scopes` nao estiver vazio, pare e peca a rotacao do token com esses escopos. O token antigo nao ganha escopo novo sozinho.
4. Se a ferramenta nao existir, o adaptador esta velho. Pare e peca para extrair o pacote novo e recarregar o MCP.

Nao use um fluxo antigo gravado nesta skill. Nao imprima bearer, lease, token nem chave de idempotencia.
