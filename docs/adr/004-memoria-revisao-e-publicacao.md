# ADR 004: Revisão otimista e política de publicação da memória

**Status:** Supersedido em parte (publicação direta do agente, 2026-12-04)  
**Data:** 2026-11-05  
**Contexto:** F2-US-29/T02 — Políticas de memória (Fase 2)

> Atualização 2026-12-04: o estado `draft` e a publicação humana obrigatória
> saíram do piloto. `POST /memory` e MCP `publish_memory` (alias
> `create_memory_draft`) criam entry já `published`. Estados vivos:
> `published` | `archived`. Rodar `drush updb` (`ab_memory_update_11003`).
> Revisões imutáveis, autoria, If-Match, isolamento por workspace e escopos
> `memory:read`/`memory:write` permanecem.

## Contexto

A arquitetura da Fase 2 exige versionamento otimista, revisões imutáveis, autoria auditável e publicação controlada. Mutações de domínio da Fase 1 já usam versão/`If-Match`, `ActorContext` e `EventStore::record()` na mesma transação (ADR 002). A memória deve seguir o mesmo padrão, sem criar execução, alterar claim/lease ou autopublicar a partir de eventos.

## Decisão

### 1. Estados da entry

| Status | Significado |
| --- | --- |
| `published` | Visível conforme ADR 003; conteúdo da revisão corrente é o publicado |
| `archived` | Fora da busca padrão; histórico e revisões permanecem consultáveis por UUID a quem já podia ler |

O status `draft` foi removido do fluxo vivo (2026-12-04). Não há exclusão silenciosa por transição de status. Exclusão definitiva é política do ADR 005.

### 2. Revisões imutáveis

- Cada escrita de conteúdo cria uma linha em `ab_memory_revision` com `version` inteiro monotônico por entry.
- Unicidade `(entry_id, version)` no banco.
- Revisões **nunca** são atualizadas in-place após insert. Correção = nova revisão.
- `content_hash` (hash criptográfico do Markdown normalizado) grava-se na revisão para integridade e deduplicação de candidatos futuros; não substitui a versão otimista.
- `current_revision_id` na entry aponta para a revisão vigente do status atual.

### 3. Autoria

- `author_type` / `author_id` saem exclusivamente do `ActorContext` autenticado.
- Controllers, MCP e formulários recusam `author_id`, `agent_id` e `workspace_id` no corpo (mesmo padrão do `ToolGateway` e da API).
- `source_type` (`manual`, `task`, `execution`, `message`) e `source_id` são metadados opcionais validados no mesmo workspace; são ids opacos, não uma volta ao serviço de execução.

### 4. Concorrência

- Mutações humanas e de agente que alteram conteúdo ou status exigem `If-Match` com a versão otimista da entry (inteiro positivo), no mesmo espírito de `ApiCaller::ifMatch()`: ausente → 428; desatualizado → 412.
- Segundo escritor não sobrescreve: a primeira revisão confirmada vence; a segunda recebe conflito.
- Ordem de locks (ADR 002): bloquear a entry (e vínculos necessários) → gravar revisão/status → `EventStore::record()` por último. Rollback remove revisão, status e evento.

### 5. Quem publica

| Ação | Quem |
| --- | --- |
| Criar (já `published`) | Humano com `write`; agente com grant `write` + `memory:write` em entry de **board** |
| Revisar (nova revisão, status permanece `published`) | Mesmo conjunto, na entry visível |
| Arquivar (`published` → `archived`) | Somente humano com `write` |
| Reabrir arquivada para nova edição | Fora do piloto mínimo; se necessário depois, ADR aditivo |

Agente publica via API/`publish_memory` e **não** arquiva. Ferramentas MCP: `search_memory`, `get_memory`, `list_memory_revisions`, `publish_memory` (alias `create_memory_draft`), `revise_memory`.

### 6. Busca e status

- Busca padrão (agente e UI de consumo) retorna apenas `published`, no escopo autorizado (ADR 003).
- `archived` não aparece na busca padrão.
- Leitura por UUID de arquivada segue a matriz do ADR 003.

### 7. Eventos

Na mesma transação da mutação, tipos mínimos:

- `memory.created` — entry criada já publicada;
- `memory.revised` — nova revisão em entry publicada;
- `memory.archived` — arquivamento.
- (`memory.published` permanece no histórico de sites antigos; o fluxo vivo não emite mais.)

Payload: ids e metadados mínimos; **proibido** incluir o corpo Markdown ou qualquer chave listada como sensível no `EventDraft` (`token`, `secret`, `password`, `authorization`, `lease_token`).

## Consequências

### Positivas

- Histórico auditável sem last-write-wins.
- Publicação humana evita que um agente “promova” conhecimento não revisado.
- Compatível com outbox/eventos existentes.

### Negativas

- Agente depende de humano para tornar a memória pesquisável por outros agentes.
- `If-Match` obriga clientes (UI/MCP) a relerem a entry antes de mutar.

### Neutras

- Diff de UI e índice lexical ficam nas histórias F2-US-32 e F2-US-35; este ADR só fixa a regra de domínio.

## Referências

- `docs/architecture-phase2.md` §§4–5, 7–8
- `docs/adr/002-ordem-de-locks-de-eventos.md`
- `docs/adr/003-memoria-escopo-e-visibilidade.md`
