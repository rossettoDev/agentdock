---
name: agentdock-deploy
description: >-
  Fecha o trabalho do AgentDock num ciclo só: branch rossettodev a partir
  da main, commit em português focado no porquê, pull request, merge na
  main do GitHub e atualização da main local. Use quando o usuário pedir
  o processo completo de deploy, fechar e subir para a main, ou branch,
  commit, PR, merge e pull juntos.
---

# Deploy do AgentDock

Rode este ciclo só quando o usuário pedir o processo completo. Um pedido só de commit, branch ou pull request para aqui, no passo correspondente. Não altere a configuração do git. Não use `--no-verify`, `--force` nem `--admin`. Não imprima bearer, lease, token nem chave de idempotência.

Não versione `.cursor/agentdock.env`, `.cursor/agentdock.board`, `web/sites/simpletest/` nem `settings.local.php`.

## Ciclo

1. Em paralelo: `git status`, `git diff` (staged e unstaged), `git log -8 --oneline` e `git branch -vv`. Confirme `gh auth status` na conta `rossettoDev`, repositório `rossettoDev/agentdock`. Sem login, pare e peça o login. Não repita o token.
2. Se a árvore não tiver a alteração deste trabalho, pare.
3. Atualize a base: `git fetch origin main`. Crie a branch a partir de `origin/main` com `git checkout -b rossettodev/<slug> origin/main`. O slug é curto, em minúsculas e com hífens, pelo motivo da mudança. Se já existir uma branch `rossettodev/` com esse trabalho, continue nela.
4. Inclua só os arquivos deste trabalho e commite. Mensagem em português, pelo heredoc, uma linha no assunto e o porquê no corpo:

```bash
git commit -m "$(cat <<'EOF'
feat(escopo): porquê numa linha

Limite que ficou de fora, se precisar de uma segunda frase.

EOF
)"
```

O escopo é o da mudança (`memoria`, `m9`, `mcp`). Use `feat` para capacidade nova, `fix` para correção e `chore` para ferramenta. Não repita a lista de arquivos.
5. `git push -u origin HEAD`.
6. Abra o pull request com `gh pr create`. Título igual ao assunto do commit. O corpo tem o resumo do porquê e como foi verificado.
7. `gh pr merge NUMERO --merge`. Confirme com `gh pr view NUMERO --json state,mergedAt,url`. Sem `MERGED`, pare e informe. Não faça checkout.
8. `git checkout main` e `git pull origin main`. Confirme `git status -sb` limpo e alinhado com `origin/main`.
9. Responda com a URL do pull request e que a main local está pronta. Pare. Não comece a próxima história.
