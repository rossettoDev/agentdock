# F2-US-39/T01 — Handoff de sessão

Especificação de 2026-12-15. Não cria tabela, rota nem ferramenta. A exportação é a T02. O teste de isolamento e restauração é a T03.

## Sessão

A sessão é o fio contínuo de um executor dentro de um workspace. Não é a tarefa, a execução, a lease nem a sessão Drupal do humano. O dono é a credencial que abre o handoff. Outra credencial só vê o handoff depois do aceite.

## Um handoff aberto por sessão

Cada sessão tem no máximo um handoff aberto. O aceite é exclusivo: a segunda credencial que aceita o mesmo handoff não recebe o estado. O aceite encerra o aberto. Não há fila de handoffs abertos da mesma sessão.

## Distinto da lease

A lease continua sendo a única reserva da tarefa. Ela guarda token, prazo e heartbeat, e só existe enquanto a execução daquela tarefa está viva. O handoff não faz nada disso.

| | Lease | Handoff |
| --- | --- | --- |
| Unidade | uma tarefa | uma sessão |
| Efeito | coluna da tarefa e execução | estado resumido para outro executor |
| Segredo | token da lease, uma vez | nenhum |
| Memória | não assume nem renova lease | aponta para memória já publicada |

Encerrar a lease não abre handoff. Aceitar handoff não reivindica tarefa, não move coluna e não devolve token.

## O que pode ir no estado

O dono publica um resumo. Pode citar memória já publicada pelo UUID e pela revisão, e a tarefa em curso pelo UUID, quando o receptor tiver grant de leitura no quadro. Fora do workspace a resposta é 404. Sem grant no quadro, a referência não entra no pacote visível.

## O que não vai

Não viaja bearer, token de lease, chave de idempotência, arquivo privado do executor, nem conteúdo de outro workspace. Memória arquivada não entra no pacote padrão. O receptor não herda a identidade de quem abriu o handoff.

Handoff automático, sem o dono pedir, continua fora.
