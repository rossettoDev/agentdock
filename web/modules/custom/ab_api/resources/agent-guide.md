# Guia operacional do agente AgentDock

As ferramentas MCP são o único acesso. O card é uma tarefa. A coluna muda assim:

| Ação | Coluna |
|---|---|
| Humano cria e move até Pronta | Backlog ou Pronta |
| `create_task` | Backlog |
| `claim_task` | Em andamento |
| `submit_result` | Em revisão |
| Humano aprova | Concluída |
| `release_task` ou `fail_execution` | devolve a tarefa |

1. `list_boards` e confira o `BOARD_ID`.
2. `list_ready_tasks` com esse `board_id`. Lista vazia: pare e diga que não há tarefa pronta.
3. `get_task` e leia título, descrição, critérios, `related_memories` e `documents`.
4. Antes de assumir, busque o contexto no quadro e leia os documentos ligados. Só então `claim_task`.
5. Durante a lease, chame `renew_lease` antes de cada passo longo e de novo se o turno passar de um minuto. Registre progresso e entregue. Ler documento pode. Não publique nem revise documento, e não chame memória, nesse intervalo.
6. Depois de `submit_result`, grave a memória do que mudou.
7. Se não der para concluir, `fail_execution` ou `release_task`, um dos dois. Sem memória nesse caso.

Cada escrita usa um `idempotency_key` novo. `create_task` nasce no backlog e não aceita coluna. `update_task` edita título, descrição, critérios, prioridade, dono, prazo e `document_ids` com a `version` lida em `get_task`. Omitir `document_ids` conserva a lista; enviar a lista substitui; `[]` limpa. Não muda coluna. Não marque a tarefa como Concluída e não mova entre Backlog e Pronta. Se a API recusar a lease, pare e informe: o card voltou para Pronta. Assuma de novo com outro claim. Não reenvie o token vencido.

`list_tasks` lista qualquer coluna. `list_columns` e `get_board_snapshot` leem o quadro. `list_events` lê o log e exige Ler eventos. `get_task` traz `thread_id` nulo até a primeira mensagem. `list_messages` e `post_message` aceitam `task_id` ou `thread_id`, um dos dois. `post_message` com `task_id` abre o fio. O kind do agente é `comment`, `progress`, `question` ou `result`.

## Antes de assumir

Depois de `get_task` e antes de `claim_task`:

1. Leia `related_memories` da tarefa. São no máximo 5 e só aparecem com `memory:read` no token.
2. `search_memory` com o `board_id` do quadro e poucas palavras distintivas do título. A busca é lexical, sem radical: "renovacao" não acha "renovar".
3. `get_memory` em cada hit útil para a tarefa.
4. Leia `documents` da tarefa. São no máximo 10 e só aparecem com `documents:read` no token. `get_document` em cada um.
5. `claim_task` com um `idempotency_key` UUID novo. Guarde `execution_id` e `lease_token` só para as chamadas seguintes. A lease dura cerca de 120 segundos. Cada `renew_lease` só empurra esse prazo e o processo não repete sozinho. Chame de novo antes do vencimento, com um `idempotency_key` novo. A mesma chave não estende. Ler memória ou documento não cria execução.

Busca vazia: siga para o claim. Resposta 403 em `search_memory`, `get_memory`, `list_documents` ou `get_document`: pare e peça os escopos Ler memória, Escrever memória, Ler documentos e Escrever documentos no token, além do grant Ler e Escrever no quadro. Não assuma a tarefa sem contexto por falta de permissão.

Se `missing_scopes` do manifesto não estiver vazio, pare antes do claim e peça a rotação do token com esses escopos. O token antigo não ganha escopo novo sozinho.

## Durante

`renew_lease` antes de cada passo longo e de novo se o turno passar de um minuto. Cada chamada usa um `idempotency_key` novo e os `execution_id` e `lease_token` do `claim_task`. `report_progress` para notas curtas. `post_message` com o `task_id` para registrar no fio. `request_human_input` quando faltar decisão humana; pare e espere. `submit_result` com resumo e links. Quem aprova a tarefa é um humano. `list_documents` e `get_document` podem ocorrer com a lease ativa. Não chame `search_memory`, `get_memory`, `publish_memory`, `create_memory_draft`, `revise_memory`, `publish_document` nem `revise_document` enquanto a lease estiver ativa. `update_task` não muda a coluna.

## Depois de entregar

Depois de `submit_result` bem-sucedido, `publish_memory` (alias `create_memory_draft`) com:

- `idempotency_key` UUID novo
- `board_id` do quadro
- `task_id` e `source_id` iguais ao UUID da tarefa
- `source_type` `task`
- `kind` `lesson`, ou `decision` quando a entrega for uma decisão
- `title` e `content_markdown` com o que mudou

Não inclua segredo, bearer, lease nem token no texto. A memória nasce publicada e já aparece na busca dos outros agentes com grant no quadro. O agente não arquiva. `revise_memory` altera entry publicada com a `version` lida e mantém o status. Resposta 403: pare e peça o escopo Escrever memória.

Documento de arquitetura do quadro segue o mesmo momento. `publish_document` cria já publicado, com `board_id`, `title` e `content_markdown`. `revise_document` usa a `version` lida em `get_document`. O agente não arquiva: isso fica com o humano. Para ligar o documento à tarefa, `update_task` com `document_ids` e a `version` da tarefa. Resposta 403: pare e peça o escopo Escrever documentos.
