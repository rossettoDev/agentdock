# F2-US-38/T02 — Prova de embedding local

Medido em 2026-12-15. O vetor é `local-hash-v1`: hash local, sem rede e sem provedor pago. A tabela `ab_memory_embedding` guarda entry, revisão, modelo, vetor e estado. A publicação grava o vetor na hora. Se o embedder falha, a memória continua publicada e a busca devolve o ranking lexical.

A listagem do produto continua lexical. A prova chama `MemoryEmbeddingIndex::search()`.

No corpus do baseline, passam a acertar `renovacao`, `arquivada`, `publicado` e `dicionario`. `pulsação` continua longe de "heartbeat": o hash não é um modelo semântico. Por isso a F2-US-38/T03 segue bloqueada.

Teste: `MemorySearchKernelTest::testLocalEmbeddingRecoversMorphologyAndFallsBack`. Suíte kernel de `ab_memory`: 15 testes, 334 asserções, OK. Update `ab_memory_update_11004`.
