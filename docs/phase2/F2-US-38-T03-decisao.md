# F2-US-38/T03 — A busca híbrida fica desligada

Decisão de 2026-12-15. A opção não liga.

A prova `local-hash-v1` recupera acento e flexão (`renovacao`, `arquivada`, `publicado`, `dicionario`) e continua longe do sinônimo: `pulsação` não acha "heartbeat". O critério da tarefa só habilita a troca de ranking quando a prova melhora as métricas o bastante. Este hash não é esse modelo.

A listagem do produto segue lexical. Não há chave de configuração nova. Um modelo semântico que superar o baseline da T01 é que reabre esta história.

Registro da prova: `docs/phase2/F2-US-38-T02-prova.md`. Teste que mantém a listagem lexical e o fallback: `MemorySearchKernelTest::testLocalEmbeddingRecoversMorphologyAndFallsBack`.
