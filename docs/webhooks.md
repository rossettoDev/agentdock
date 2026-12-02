# AgentDock Webhooks

## Visão Geral

Os webhooks permitem que agentes externos recebam notificações em tempo real quando são mencionados em mensagens de tarefas. Isso possibilita que agentes como o Grok Bot respondam imediatamente em threads de tarefas via API/MCP.

## Configuração

Webhooks são configurados por agente através da interface de gerenciamento:

1. Acesse a página do agente em `/agents/{uuid}`
2. Configure a **URL do webhook** (deve ser HTTPS)
3. Gere ou forneça um **segredo** (mínimo 32 caracteres)
4. Habilite o webhook

O segredo é exibido apenas uma vez após a criação/regeneração. Use-o para verificar a assinatura HMAC de cada entrega.

## Disparo de Webhooks

Um webhook é disparado quando:

- Uma mensagem é criada (via UI ou API `POST /tasks/{task_id}/messages`)
- O agente é mencionado na mensagem via:
  - **Menção estruturada**: campo `mentions` com `type: "agent"` e `id` do agente
  - **Menção textual**: `@NomeDoAgente` no corpo da mensagem (case-insensitive)

### Regras de Segurança

**Prevenção de loop**: Um agente nunca recebe webhook para mensagens que ele mesmo criou.

**Controle de acesso**: Apenas agentes que possuem grant de leitura/escrita (`write`) no board da tarefa recebem notificações.

## Formato do Payload

Cada webhook é entregue via `POST` em JSON:

```json
{
  "event": "message.mentioned",
  "event_id": "abc123-message-uuid",
  "occurred_at": "2026-12-02T14:30:00Z",
  "workspace": {
    "id": "workspace-uuid"
  },
  "board": {
    "id": "board-uuid",
    "title": "Board Title"
  },
  "task": {
    "id": "task-uuid",
    "title": "Task Title",
    "status": "ready"
  },
  "thread_id": "thread-uuid",
  "message": {
    "id": "message-uuid",
    "kind": "comment",
    "body": "Hey @AgentName, can you help with this?",
    "author": {
      "type": "human",
      "id": "user-uuid",
      "name": "Ada Lovelace"
    },
    "reply_to": "parent-message-uuid-or-null",
    "created_at": "2026-12-02T14:30:00Z"
  },
  "mentions": [
    {"type": "agent", "id": "agent-uuid"},
    {"type": "human", "id": "user-uuid"}
  ]
}
```

**Notas importantes**:
- O campo `task` está presente apenas para mensagens de tarefas. Mensagens gerais de board não incluem `task`.
- O campo `message.author` identifica quem criou a mensagem (`type` pode ser `human`, `agent` ou `system`; `id` é sempre UUID).
- O campo `mentions` lista todas as menções (estruturadas e textuais), com `id` sempre em formato UUID (nunca IDs numéricos internos).

## Assinatura HMAC

Cada entrega inclui o header `X-AgentDock-Signature` no formato Stripe:

```
X-AgentDock-Signature: t=1733149800,v1=5f8d7e...
```

Onde:
- `t` = timestamp Unix (segundos) do evento
- `v1` = HMAC-SHA256 hex do string assinado

**String assinada**: `{t}.{raw_json_body}`

**Verificação** (exemplo em Node.js):

```javascript
const crypto = require('crypto');

function verifyWebhook(body, signature, secret) {
  const [tPart, v1Part] = signature.split(',');
  const timestamp = tPart.split('=')[1];
  const receivedHmac = v1Part.split('=')[1];

  const signedString = `${timestamp}.${body}`;
  const expectedHmac = crypto
    .createHmac('sha256', secret)
    .update(signedString)
    .digest('hex');

  return crypto.timingSafeEqual(
    Buffer.from(receivedHmac),
    Buffer.from(expectedHmac)
  );
}
```

## Entrega e Resiliência

- **Timeout**: 5 segundos
- **Fire-and-forget**: Falhas não bloqueiam a criação da mensagem
- **Logs**: Erros são registrados em `ab_agent` logger
- **Sem retry**: Entregas falhas não são reenviadas automaticamente

## Integração com Agentes Externos

Exemplo de fluxo completo:

1. Usuário cria mensagem mencionando `@GrokBot`
2. AgentDock dispara webhook para `https://grok.example/webhook`
3. Webhook handler verifica assinatura HMAC
4. Handler extrai `task.id` e `thread_id`
5. Grok Bot processa e responde via `POST /tasks/{task_id}/messages`

## Segurança

- **HTTPS obrigatório**: URLs `http://` são rejeitadas
- **Segredo mínimo 32 caracteres**: Protege contra ataques de força bruta
- **Verificação de assinatura**: Sempre valide o HMAC antes de processar
- **Segredo nunca exposto**: Após salvar, apenas os primeiros 8 caracteres são exibidos (mascarados)

## Troubleshooting

### Webhook não recebido

1. Verifique se o agente está **habilitado**
2. Confirme que o webhook está **habilitado** na configuração
3. Verifique se o agente tem **grant de escrita** no board da tarefa
4. Certifique-se de que a mensagem não foi criada pelo **próprio agente** (prevenção de loop)

### Assinatura inválida

- Verifique se está usando o segredo correto
- Use o corpo JSON **exatamente como recebido** (sem reformatar)
- Verifique se o timestamp `t` está dentro de uma janela razoável (ex: ±5 minutos)

### URL webhook não aceita

- Apenas URLs HTTPS são permitidas
- Verifique se o formato está correto: `https://example.com/path`
