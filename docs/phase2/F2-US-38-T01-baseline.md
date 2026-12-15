# F2-US-38/T01 — Baseline da busca lexical

Medido em 2026-12-15 no PostgreSQL 16, dicionário `simple`, `plainto_tsquery`. O corpus é sintético, no teste `MemorySearchKernelTest::testLexicalBaselineDataset`. Não usa texto de quadro de cliente.

Cinco memórias publicadas: renovação de lease, arquivamento, cor da marca, publicação direta, índice lexical. Dezessete consultas. Quando havia memória alvo, 11 de 16 vieram em primeiro lugar.

| Consulta | Alvo | Resultado |
|---|---|---|
| lease heartbeat | lease | acerto |
| renovar | lease | acerto |
| renovação | lease | acerto |
| renovacao | lease | falha |
| arquivar | arquivo | acerto |
| arquivada | arquivo | falha |
| azul | marca | acerto |
| rascunho | direta | acerto |
| aprovação humana | direta | acerto |
| publicada | direta | acerto |
| publicação | direta | acerto |
| publicado | direta | falha |
| tsvector | índice | acerto |
| dicionário | índice | acerto |
| dicionario | índice | falha |
| pulsação | lease | falha |
| semântica | nenhum | vazio certo |

As cinco falhas são o buraco da busca atual: acento (`renovacao`, `dicionario`) e flexão (`arquivada`, `publicado`, `pulsação`). Palavra igual, no título ou no corpo, acerta.

## Custo

Não há provedor. Cada consulta é um SQL no índice que já existe. O custo desta medição é zero.

## Privacidade

A consulta e o texto ficam no Postgres do workspace. O filtro de workspace, quadro e status entra antes do rank. Esta medição não envia texto para fora. A prova de embeddings (T02) usa serviço local, com o mesmo corpus, e volta para esta busca se o serviço não responder. O texto de memória não sai do workspace.
