# AgentDock — status vivo

O que fazer agora. O histórico com transcrições está congelado em `docs/implementation-status.md`. Evidência nova é uma linha aqui, sem colar a saída do PHPUnit.

**Atualizado:** 2026-12-21
**Marco:** Handoff de sessão
**Próxima história:** F2-US-39 fechada. Isolamento, recuperação e restauração estão cobertos por teste.

## Feito no M9

US-29, US-30, US-31, US-32, US-33, US-34, US-35, US-36, US-37 e US-38 estão concluídas. M0–M8 estão concluídos no arquivo histórico.

## Última evidência

Guia operacional no servidor, 2026-12-21: `ApiAgentManifestTest`, `McpAdapterTest`, `OpenApiContractTest`, `McpAdapterHttpTest` e `McpMemoryAdapterHttpTest` OK (11 testes, 362 asserções). Manifesto autenticado com guia, piso do adaptador e escopos faltantes. A leitura não concede escopo. MCP `get_operating_guide`.

Documentos de arquitetura por quadro, 2026-12-17: `DocumentServiceKernelTest`, `ApiDocumentTest`, `McpAdapterTest`, `OpenApiContractTest` e `DocumentUiTest` OK (11 testes, 348 asserções). Revisão imutável, arquivo só humano, vínculo no mesmo quadro. API e MCP com `documents:read` e `documents:write`. Telas do quadro e da ficha da tarefa.

Isolamento e restauração, 2026-12-15: `MemoryHandoffKernelTest::testHandoffIsolationAndExportRestore` e `MemorySchemaKernelTest` OK (4 testes, 102 asserções, com `MemoryExportKernelTest`). Um handoff aberto por sessão, aceite exclusivo, memória de outro quadro fica de fora. Restaurar recria o Markdown publicado; a segunda vez conserva. Quadro sem grant não grava. Tabela `ab_memory_handoff` via `ab_memory_update_11005`.

Exportação Markdown, 2026-12-15: `MemoryExportKernelTest::testExportMatchesManifestAndHidesOtherBoards` e `OpenApiContractTest` OK (3 testes, 109 asserções). Formato `agentdock-memory-markdown-v1`. Arquivada e quadro sem grant ficam de fora. Arquivo alterado não passa na validação. Rota `GET .../memory/export`.

Handoff de sessão, 2026-12-15: especificação em `docs/phase2/F2-US-39-T01-handoff.md`. Um handoff aberto por sessão, aceite exclusivo, sem token de lease e sem contexto privado do executor. A lease continua a única reserva da tarefa. Sem tabela, rota nem teste novo.

Retirada da captura, 2026-12-15: `MemoryCaptureKernelTest::testArchiveDropsSearchAndLeavesNoDraft` OK (arquivo com 2 testes, 105 asserções). Arquivar tira da busca padrão, conserva a revisão e não deixa rascunho. O agente não arquiva. Capturar de novo a mesma entrega não republica.

Captura assistida, 2026-12-15: `MemoryCaptureKernelTest::testCapturePublishesOnceAndSkipsDuplicates` OK (60 asserções). Entrega submetida e evento nascem published e entram na busca lexical; a mesma origem ou o mesmo texto devolve a entry já gravada; execução em andamento e segredo não gravam. Rota `POST .../memory/capture`.

Decisão da busca híbrida, 2026-12-15: a opção não liga. A prova `local-hash-v1` recupera acento e flexão e deixa o sinônimo `pulsação`. A listagem segue lexical. Registro em `docs/phase2/F2-US-38-T03-decisao.md`.

Prova de embedding local, 2026-12-15: `MemorySearchKernelTest::testLocalEmbeddingRecoversMorphologyAndFallsBack` e a suíte kernel de `ab_memory` (15 testes, 334 asserções) OK. Vetor `local-hash-v1` nasce na publicação; acento e flexão passam a acertar; `pulsação` continua falha; embedder indisponível devolve a busca lexical. A listagem do produto segue lexical. Tabela `ab_memory_embedding` via `ab_memory_update_11004`.

Baseline lexical, 2026-12-15: `MemorySearchKernelTest::testLexicalBaselineDataset` OK (26 asserções). Corpus sintético, 11 de 16 alvos em primeiro lugar; falhas de acento e flexão em `docs/phase2/F2-US-38-T01-baseline.md`. Custo zero de provedor. Texto não sai do workspace.

Ordem das mensagens, 2026-12-04: `MessageKernelTest` (created monotônico, ordem por id, webhook após commit) OK. Causa: `getRequestTime()` (início do request) em posts longos de agente; não era skew de relógio. `created` passa a `getCurrentTime()` com clamp; listagem por `id`; webhooks após commit; `drush updb` (`ab_communication_update_11004`).

Memória publicação direta, 2026-12-04: kernel/API/MCP/UI (`MemoryServiceKernelTest`, `MemoryIsolationKernelTest`, `MemorySearchKernelTest`, `ApiMemoryTest`, `ApiTaskMemoryPilotTest`, `McpMemoryAdapterHttpTest`, `McpAdapterHttpTest`, `MemoryUiTest`, `TaskDetailUiTest`, `McpAdapterTest`, `OpenApiContractTest`) OK. Agente com `memory:write` publica na hora; estados `published`/`archived`; `POST .../publish` removido; MCP `publish_memory` (+ alias `create_memory_draft`); `drush updb` (`ab_memory_update_11003`).

Lease lifecycle, 2026-12-04: `LeaseKernelTest`, `ApiKernelTest::testCommittedFailureDoesNotRollBack`, `ApiCycleTest`, `MentionKernelTest`, `OpenApiContractTest`, `McpAdapterTest` OK. Heartbeat/renew com lease vencida deixa de ser desfeito pelo rollback da idempotência; recovery lazy no claim/leitura; `active_execution` só ao vivo + `last_execution`; erros `lease_expired` / `lease_token_stale` / `execution_not_active`; claim/renew expõem TTL e heartbeat; `drush updb` (`ab_agent_update_11006`).

Correções webhook/mensagens, 2026-12-02: `WebhookDeliveryServiceTest` (6 testes), `MessageKernelTest::testBudgetEnforcementScopedToOwner` OK. Cinco correções: (1) Budget exceeded retorna `422/execution_budget_exceeded` em vez de `422/invalid` genérico; (2) `guardBudget` só aplica ao agente dono da execução, não bloqueia nem interrompe outro agente postando na tarefa; (3) Menções deduplicas e sempre UUIDs, nunca IDs numéricos; (4) Loop prevention funciona com `@handle` textual; (5) Payload webhook e API de mensagens incluem `author` (type/id/name). Docs e OpenAPI atualizados.

Correção PostgreSQL webhooks, 2026-12-02: `WebhookDeliveryServiceTest` e `MessageKernelTest::testWebhookDeliveryWithMention` OK. Substitui `FIND_IN_SET` MySQL-específico por filtro PHP portável; corrige `board->get('title')` para `board->label()` (ab_board usa 'name', não 'title'). Webhook delivery funciona no PostgreSQL.

Webhooks outbound, 2026-12-02: `WebhookDeliveryServiceTest` e `AgentWebhookUiTest` criados. Agentes recebem notificações HTTPS com assinatura HMAC quando mencionados via `@handle` ou campo `mentions`. Prevenção de loop, controle de acesso por grant, UI pt-br para configurar URL/segredo, entrega fire-and-forget sem bloquear mensagem.

MCP, 2026-12-01: `McpAdapterTest` e `McpAdapterHttpTest` OK. O adaptador passa a criar e editar tarefa, listar tarefas, colunas, snapshot e eventos, ler e abrir o fio pelo `task_id`, renovar a lease uma vez e revisar rascunho de memória.

US-38, 2026-11-04: `ColumnManagerKernelTest`, `TaskTransitionKernelTest`, `BoardColumnsUiTest`, `TaskScreensUiTest`, `TaskKanbanUiTest`, `TaskKanbanMoveUiTest` e `TaskTransitionUiTest` OK. O criador gerencia as colunas no quadro; o responsável é um membro do workspace; o arraste cobre as colunas humanas e não entra em andamento, revisão ou concluída.

Documentação, 2026-10-29: `WikiDocumentationTest` criado. Tipo de conteúdo wiki, vocabulário wiki_category, 7 páginas seed, View /docs, padrão Pathauto e estilização no tema. Módulo `ab_documentation` instalável via drush.

Ajustes do quadro, 2026-10-28: `BoardTaskPanelUiTest`, `WorkspaceBoardsUiTest`, `TaskScreensUiTest` e `ScreenFlowUiTest` OK (4 testes, 342 asserções). O link do quadro abre `/boards/{uuid}/tasks`. A tarefa selecionada fica no quadro, com a discussão. Colunas continuam as cinco do fluxo; o CRUD delas é a US-38.

US-36, 2026-10-28: `ScreenFlowUiTest` OK (1 teste, 150 asserções). PHPStan sem erros. Suíte: 170 testes, 10090 asserções; `AgentRunnerTest` e `TaskKanbanMoveUiTest` falharam juntos e passaram sozinhos.

## Como registrar a próxima

Ao fechar uma história, troque a próxima, marque a história como feita nesta página e substitua a última evidência por uma linha: data, arquivos de teste, OK e contagem. Não reabra o arquivo histórico.
