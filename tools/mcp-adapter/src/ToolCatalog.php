<?php

declare(strict_types=1);

namespace McpAdapter;

/**
 * Lists the architecture tools and the arguments each one accepts.
 *
 * The catalog does not decide eligibility, grants, or transitions.
 */
final class ToolCatalog {

  /**
   * Returns the tools in the architecture order.
   *
   * @return list<array<string, mixed>>
   *   MCP tool definitions.
   */
  public static function tools(): array {
    $cursor = [
      'type' => 'string',
      'maxLength' => 512,
      'description' => 'Opaque page cursor returned by the API.',
    ];
    $limit = [
      'type' => 'integer',
      'minimum' => 1,
      'maximum' => 100,
      'description' => 'Page size. The API default is 50.',
    ];
    $uuid = [
      'type' => 'string',
      'format' => 'uuid',
    ];
    $key = [
      'type' => 'string',
      'format' => 'uuid',
      'description' => 'Idempotency-Key forwarded to the API.',
    ];
    $lease = [
      'type' => 'string',
      'minLength' => 32,
      'maxLength' => 512,
      'description' => 'Lease token returned once by claim_task.',
    ];
    return [
      self::tool('list_boards', 'List boards the agent can read. Requires boards:read.', [
        'cursor' => $cursor,
        'limit' => $limit,
      ], []),
      self::tool('list_columns', 'List columns of one board. Requires tasks:read. Does not create or rename columns.', [
        'board_id' => $uuid + ['description' => 'Board UUID.'],
      ], ['board_id']),
      self::tool('list_tasks', 'List tasks on one board. Requires tasks:read. Omit status to include every column.', [
        'board_id' => $uuid + ['description' => 'Board UUID.'],
        'status' => [
          'type' => 'string',
          'enum' => ['backlog', 'ready', 'in_progress', 'in_review', 'done', 'cancelled'],
          'description' => 'Column filter. The API rejects any other value.',
        ],
        'priority' => [
          'type' => 'string',
          'enum' => ['low', 'normal', 'high', 'urgent'],
        ],
        'due_before' => [
          'type' => 'string',
          'maxLength' => 64,
          'description' => 'Upper bound forwarded as due_before.',
        ],
        'cursor' => $cursor,
        'limit' => $limit,
      ], ['board_id']),
      self::tool('list_ready_tasks', 'List ready tasks on one board. Requires tasks:read.', [
        'board_id' => $uuid + ['description' => 'Board UUID.'],
        'cursor' => $cursor,
        'limit' => $limit,
      ], ['board_id']),
      self::tool('get_board_snapshot', 'Read every task on one board and the event cursor. Requires tasks:read.', [
        'board_id' => $uuid + ['description' => 'Board UUID.'],
      ], ['board_id']),
      self::tool('get_task', 'Read one task, including thread_id when a conversation exists. Requires tasks:read.', [
        'task_id' => $uuid + ['description' => 'Task UUID.'],
      ], ['task_id']),
      self::tool('create_task', 'Create a task in backlog. Requires tasks:write. Status cannot be set; a human moves it to ready.', [
        'board_id' => $uuid + ['description' => 'Board UUID.'],
        'idempotency_key' => $key,
        'title' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 255,
        ],
        'description' => [
          'type' => 'string',
          'maxLength' => 65536,
        ],
        'acceptance_criteria' => [
          'type' => 'string',
          'maxLength' => 65536,
        ],
        'priority' => [
          'type' => 'string',
          'enum' => ['low', 'normal', 'high', 'urgent'],
        ],
        'human_owner' => $uuid + [
          'description' => 'User UUID. Null clears it on update only.',
        ],
        'due_at' => [
          'type' => 'string',
          'maxLength' => 64,
          'description' => 'Date-time forwarded to the API.',
        ],
      ], ['board_id', 'idempotency_key', 'title']),
      self::tool('update_task', 'Patch task fields. Requires tasks:write. Send the version from get_task. Status is rejected.', [
        'task_id' => $uuid + ['description' => 'Task UUID.'],
        'idempotency_key' => $key,
        'version' => [
          'type' => 'integer',
          'minimum' => 1,
          'description' => 'Task version. Sent as If-Match and in the body.',
        ],
        'title' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 255,
        ],
        'description' => [
          'type' => 'string',
          'maxLength' => 65536,
        ],
        'acceptance_criteria' => [
          'type' => 'string',
          'maxLength' => 65536,
        ],
        'priority' => [
          'type' => 'string',
          'enum' => ['low', 'normal', 'high', 'urgent'],
        ],
        'human_owner' => [
          'type' => ['string', 'null'],
          'description' => 'User UUID, or null to clear the owner.',
        ],
        'due_at' => [
          'type' => ['string', 'null'],
          'maxLength' => 64,
          'description' => 'Date-time, or null to clear the due date.',
        ],
        'document_ids' => [
          'type' => 'array',
          'maxItems' => 10,
          'description' => 'Replacement list of document UUIDs on the same board. Omit to leave the list unchanged. Empty clears it. Requires documents:read.',
          'items' => [
            'type' => 'string',
            'format' => 'uuid',
          ],
        ],
      ], ['task_id', 'idempotency_key', 'version']),
      self::tool('claim_task', 'Claim a ready task. Returns lease_token once, plus lease_expires_at, lease_ttl_seconds and heartbeat_interval_seconds. Call renew_lease about every heartbeat_interval_seconds; renew sets expiry to now + lease_ttl_seconds. lease_expired / lease_token_stale / execution_not_active mean re-claim.', [
        'task_id' => $uuid + ['description' => 'Task UUID.'],
        'idempotency_key' => $key,
      ], ['task_id', 'idempotency_key']),
      self::tool('renew_lease', 'Extend the lease: sets lease_expires_at to now + lease_ttl_seconds. Call again before expiry with a new idempotency key, about every heartbeat_interval_seconds. Requires executions:write. On lease_expired the card is already back to ready — re-claim. This process does not store the lease or repeat the call.', [
        'execution_id' => $uuid + ['description' => 'Execution UUID.'],
        'lease_token' => $lease,
        'idempotency_key' => $key,
      ], ['execution_id', 'lease_token', 'idempotency_key']),
      self::tool('report_progress', 'Record a progress note on an execution the caller already holds.', [
        'execution_id' => $uuid + ['description' => 'Execution UUID.'],
        'lease_token' => $lease,
        'idempotency_key' => $key,
        'note' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 500,
        ],
      ], ['execution_id', 'lease_token', 'idempotency_key', 'note']),
      self::tool('list_messages', 'Read one conversation page. Requires messages:read. Pass thread_id or task_id, not both. A task without a thread returns an empty page.', [
        'thread_id' => $uuid + ['description' => 'Thread UUID.'],
        'task_id' => $uuid + ['description' => 'Task UUID. Used when the thread is not known yet.'],
        'cursor' => $cursor,
        'limit' => $limit,
      ], []),
      self::tool('post_message', 'Append a message. Requires messages:write. Pass task_id to open the task thread, or thread_id when it already exists. Do not pass both.', [
        'thread_id' => $uuid + ['description' => 'Thread UUID.'],
        'task_id' => $uuid + ['description' => 'Task UUID. Creates the thread on the first message.'],
        'idempotency_key' => $key,
        'kind' => [
          'type' => 'string',
          'enum' => ['comment', 'progress', 'question', 'result'],
        ],
        'body' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 16384,
        ],
        'reply_to' => $uuid + ['description' => 'Message UUID this one replies to.'],
        'mentions' => [
          'type' => 'array',
          'maxItems' => 20,
          'items' => [
            'type' => 'object',
            'additionalProperties' => FALSE,
            'required' => ['type', 'id'],
            'properties' => [
              'type' => ['type' => 'string'],
              'id' => ['type' => 'string'],
            ],
          ],
        ],
      ], ['idempotency_key', 'kind', 'body']),
      self::tool('request_human_input', 'Ask a human a question through the execution API.', [
        'execution_id' => $uuid + ['description' => 'Execution UUID.'],
        'lease_token' => $lease,
        'idempotency_key' => $key,
        'body' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 16384,
        ],
      ], ['execution_id', 'lease_token', 'idempotency_key', 'body']),
      self::tool('get_execution', 'Read one execution. The response has no lease secret.', [
        'execution_id' => $uuid + ['description' => 'Execution UUID.'],
      ], ['execution_id']),
      self::tool('submit_result', 'Deliver a result through the execution API.', [
        'execution_id' => $uuid + ['description' => 'Execution UUID.'],
        'lease_token' => $lease,
        'idempotency_key' => $key,
        'summary' => [
          'type' => 'string',
          'maxLength' => 16384,
        ],
        'links' => [
          'type' => 'array',
          'items' => ['type' => 'string'],
        ],
      ], ['execution_id', 'lease_token', 'idempotency_key', 'summary']),
      self::tool('fail_execution', 'Record a failure through the execution API.', [
        'execution_id' => $uuid + ['description' => 'Execution UUID.'],
        'lease_token' => $lease,
        'idempotency_key' => $key,
        'code' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 64,
        ],
        'detail' => [
          'type' => 'string',
          'maxLength' => 16384,
        ],
      ], ['execution_id', 'lease_token', 'idempotency_key', 'code']),
      self::tool('release_task', 'Release the lease of one execution through the API.', [
        'execution_id' => $uuid + ['description' => 'Execution UUID.'],
        'lease_token' => $lease,
        'idempotency_key' => $key,
      ], ['execution_id', 'lease_token', 'idempotency_key']),
      self::tool('list_events', 'Read events after a numeric cursor. Requires events:read.', [
        'cursor' => [
          'type' => 'string',
          'maxLength' => 18,
          'description' => 'Last sequence already read. Digits only.',
        ],
        'limit' => $limit,
      ], []),
      self::tool('get_agent_inbox', 'Read mentions and signals for this agent. Requires events:read.', [
        'cursor' => $cursor,
        'limit' => $limit,
      ], []),
      self::tool('search_memory', 'Search published memory the agent can read.', [
        'q' => [
          'type' => 'string',
          'maxLength' => 256,
          'description' => 'Full-text query forwarded to the API.',
        ],
        'kind' => [
          'type' => 'string',
          'maxLength' => 32,
          'description' => 'Memory kind filter.',
        ],
        'status' => [
          'type' => 'string',
          'enum' => ['published', 'archived'],
          'description' => 'Status filter. The API defaults to published.',
        ],
        'board_id' => $uuid + ['description' => 'Board UUID filter.'],
        'cursor' => $cursor,
        'limit' => $limit,
      ], []),
      self::tool('get_memory', 'Read one memory entry the agent can see.', [
        'memory_id' => $uuid + ['description' => 'Memory UUID.'],
      ], ['memory_id']),
      self::tool('list_memory_revisions', 'List revisions of one memory entry.', [
        'memory_id' => $uuid + ['description' => 'Memory UUID.'],
        'cursor' => $cursor,
        'limit' => $limit,
      ], ['memory_id']),
      self::tool('publish_memory', 'Publish memory immediately. Authorship comes from the process credential. Requires memory:write. Visible to other agents with memory:read on the board. create_memory_draft is a backwards-compatible alias.', [
        'idempotency_key' => $key,
        'title' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 255,
        ],
        'content_markdown' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 65536,
        ],
        'kind' => [
          'type' => 'string',
          'maxLength' => 32,
        ],
        'board_id' => $uuid + ['description' => 'Board UUID. Required for agents.'],
        'task_id' => $uuid + ['description' => 'Optional task UUID.'],
        'tags' => [
          'type' => 'array',
          'maxItems' => 20,
          'items' => [
            'type' => 'string',
            'maxLength' => 48,
          ],
        ],
        'source_type' => [
          'type' => 'string',
          'maxLength' => 32,
        ],
        'source_id' => [
          'type' => 'string',
          'maxLength' => 64,
        ],
        'change_reason' => [
          'type' => 'string',
          'maxLength' => 500,
        ],
      ], ['idempotency_key', 'title', 'content_markdown', 'kind']),
      self::tool('create_memory_draft', 'Alias of publish_memory. Creates published memory immediately; no human approval. Prefer publish_memory.', [
        'idempotency_key' => $key,
        'title' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 255,
        ],
        'content_markdown' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 65536,
        ],
        'kind' => [
          'type' => 'string',
          'maxLength' => 32,
        ],
        'board_id' => $uuid + ['description' => 'Board UUID. Required for agents.'],
        'task_id' => $uuid + ['description' => 'Optional task UUID.'],
        'tags' => [
          'type' => 'array',
          'maxItems' => 20,
          'items' => [
            'type' => 'string',
            'maxLength' => 48,
          ],
        ],
        'source_type' => [
          'type' => 'string',
          'maxLength' => 32,
        ],
        'source_id' => [
          'type' => 'string',
          'maxLength' => 64,
        ],
        'change_reason' => [
          'type' => 'string',
          'maxLength' => 500,
        ],
      ], ['idempotency_key', 'title', 'content_markdown', 'kind']),
      self::tool('revise_memory', 'Revise a published memory entry. Requires memory:write. Creates a new immutable revision that stays published. Does not archive.', [
        'memory_id' => $uuid + ['description' => 'Memory UUID returned by publish_memory.'],
        'idempotency_key' => $key,
        'version' => [
          'type' => 'integer',
          'minimum' => 1,
          'description' => 'Entry version. Sent as If-Match and in the body.',
        ],
        'title' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 255,
        ],
        'content_markdown' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 65536,
        ],
        'tags' => [
          'type' => 'array',
          'maxItems' => 20,
          'items' => [
            'type' => 'string',
            'maxLength' => 48,
          ],
        ],
        'change_reason' => [
          'type' => 'string',
          'maxLength' => 500,
        ],
      ], ['memory_id', 'idempotency_key', 'version']),
      self::tool('list_documents', 'List architecture documents on one board. Requires documents:read. Archived documents stay out unless status is archived.', [
        'board_id' => $uuid + ['description' => 'Board UUID.'],
        'status' => [
          'type' => 'string',
          'enum' => ['published', 'archived'],
          'description' => 'Status filter. The API defaults to published.',
        ],
        'cursor' => $cursor,
        'limit' => $limit,
      ], ['board_id']),
      self::tool('get_document', 'Read one architecture document, including an archived one the caller can see. Requires documents:read.', [
        'document_id' => $uuid + ['description' => 'Document UUID.'],
      ], ['document_id']),
      self::tool('publish_document', 'Publish an architecture document on a board. Authorship comes from the process credential. Requires documents:write. There is no archive tool.', [
        'idempotency_key' => $key,
        'board_id' => $uuid + ['description' => 'Board UUID.'],
        'title' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 255,
        ],
        'content_markdown' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 262144,
          'description' => 'Markdown body, at most 256 KiB.',
        ],
        'slug' => [
          'type' => 'string',
          'maxLength' => 80,
          'description' => 'Optional slug, unique on the board. Omitted slugs are derived from the title.',
        ],
        'change_reason' => [
          'type' => 'string',
          'maxLength' => 500,
        ],
      ], ['idempotency_key', 'board_id', 'title', 'content_markdown']),
      self::tool('revise_document', 'Revise a published architecture document. Requires documents:write. Creates a new immutable revision. Does not archive.', [
        'document_id' => $uuid + ['description' => 'Document UUID.'],
        'idempotency_key' => $key,
        'version' => [
          'type' => 'integer',
          'minimum' => 1,
          'description' => 'Document version. Sent as If-Match and in the body.',
        ],
        'title' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 255,
        ],
        'content_markdown' => [
          'type' => 'string',
          'minLength' => 1,
          'maxLength' => 262144,
        ],
        'slug' => [
          'type' => 'string',
          'maxLength' => 80,
        ],
        'change_reason' => [
          'type' => 'string',
          'maxLength' => 500,
        ],
      ], ['document_id', 'idempotency_key', 'version']),
      self::tool('get_operating_guide', 'Read the current operating guide, adapter floor and missing token scopes. Call this before operating the board. Does not claim a task.', [], []),
    ];
  }

  /**
   * Builds one tool definition.
   *
   * @param string $name
   *   Tool name.
   * @param string $description
   *   What the tool asks the API to do.
   * @param array<string, mixed> $properties
   *   JSON Schema properties.
   * @param list<string> $required
   *   Required argument names.
   *
   * @return array<string, mixed>
   *   MCP tool definition.
   */
  private static function tool(string $name, string $description, array $properties, array $required): array {
    $schema = [
      'type' => 'object',
      'additionalProperties' => FALSE,
      'properties' => $properties,
    ];
    if ($required !== []) {
      $schema['required'] = $required;
    }
    return [
      'name' => $name,
      'description' => $description,
      'inputSchema' => $schema,
    ];
  }

}
