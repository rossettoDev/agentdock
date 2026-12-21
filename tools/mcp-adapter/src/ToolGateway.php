<?php

declare(strict_types=1);

namespace McpAdapter;

/**
 * Forwards one tool call to the agent API and forgets it.
 *
 * The process credential is the only actor. Arguments cannot choose an
 * agent, an author, or a workspace. This object does not keep an
 * execution, and it does not repeat a lease renewal.
 */
final class ToolGateway {

  /**
   * Argument names that would choose an identity.
   */
  private const REJECTED = [
    'agent_id',
    'author_id',
    'workspace_id',
    'authorization',
    'password',
    'secret',
    'token',
    'bearer',
  ];

  public function __construct(
    private readonly ApiClientInterface $client,
    private readonly string $workspace,
  ) {}

  /**
   * Calls one tool and returns an MCP tool result.
   *
   * @param string $name
   *   Tool name from the catalog.
   * @param array<string, mixed> $arguments
   *   Arguments supplied by the client.
   *
   * @return array<string, mixed>
   *   MCP tool result. An API rejection is isError, not a protocol error.
   */
  public function call(string $name, array $arguments): array {
    $this->rejectIdentity($arguments);
    return match ($name) {
      'list_boards' => $this->read('/boards', $this->pageQuery($arguments)),
      'list_columns' => $this->boardRead($arguments, '/columns'),
      'list_tasks' => $this->tasks($arguments),
      'list_ready_tasks' => $this->readyTasks($arguments),
      'get_board_snapshot' => $this->boardRead($arguments, '/snapshot'),
      'get_task' => $this->one($arguments, 'task_id', '/tasks/'),
      'create_task' => $this->createTask($arguments),
      'update_task' => $this->updateTask($arguments),
      'claim_task' => $this->claim($arguments),
      'renew_lease' => $this->leaseWrite($arguments, '/heartbeat', []),
      'report_progress' => $this->leaseWrite($arguments, '/progress', [
        'note' => $this->text($arguments, 'note', 500, TRUE),
      ]),
      'list_messages' => $this->messages($arguments),
      'post_message' => $this->message($arguments),
      'request_human_input' => $this->leaseWrite($arguments, '/request-input', [
        'body' => $this->text($arguments, 'body', 16384, TRUE),
      ]),
      'get_execution' => $this->one($arguments, 'execution_id', '/executions/'),
      'submit_result' => $this->leaseWrite($arguments, '/submit', $this->submitBody($arguments)),
      'fail_execution' => $this->leaseWrite($arguments, '/fail', $this->failBody($arguments)),
      'release_task' => $this->leaseWrite($arguments, '/release', []),
      'list_events' => $this->events($arguments),
      'get_agent_inbox' => $this->read('/agent-inbox', $this->pageQuery($arguments)),
      'search_memory' => $this->searchMemory($arguments),
      'get_memory' => $this->one($arguments, 'memory_id', '/memory/'),
      'list_memory_revisions' => $this->memoryRevisions($arguments),
      'publish_memory' => $this->publishMemory($arguments),
      'create_memory_draft' => $this->publishMemory($arguments),
      'revise_memory' => $this->reviseMemory($arguments),
      'list_documents' => $this->listDocuments($arguments),
      'get_document' => $this->one($arguments, 'document_id', '/documents/'),
      'publish_document' => $this->publishDocument($arguments),
      'revise_document' => $this->reviseDocument($arguments),
      'get_operating_guide' => $this->operatingGuide($arguments),
      default => throw new ProtocolException(-32602, 'Unknown tool.'),
    };
  }

  /**
   * Searches memory through the HTTP API.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function searchMemory(array $arguments): array {
    $this->only($arguments, ['q', 'kind', 'status', 'board_id', 'cursor', 'limit']);
    $query = $this->pageQuery($arguments, ['q', 'kind', 'status', 'board_id']);
    if (array_key_exists('q', $arguments)) {
      $query['q'] = $this->text($arguments, 'q', 256, TRUE);
    }
    if (array_key_exists('kind', $arguments)) {
      $query['kind'] = $this->text($arguments, 'kind', 32, TRUE);
    }
    if (array_key_exists('status', $arguments)) {
      $status = $this->text($arguments, 'status', 32, TRUE);
      if (!in_array($status, ['published', 'archived'], TRUE)) {
        throw new ProtocolException(-32602, 'Invalid arguments.');
      }
      $query['status'] = $status;
    }
    if (array_key_exists('board_id', $arguments)) {
      $query['board'] = $this->uuid($arguments, 'board_id');
    }
    return $this->read('/memory', $query);
  }

  /**
   * Lists revisions of one memory entry.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function memoryRevisions(array $arguments): array {
    $this->only($arguments, ['memory_id', 'cursor', 'limit']);
    return $this->read(
      '/memory/' . $this->uuid($arguments, 'memory_id') . '/revisions',
      $this->pageQuery($arguments, ['memory_id']),
    );
  }

  /**
   * Publishes memory immediately. Authorship stays on the process credential.
   *
   * The create_memory_draft tool is a backwards-compatible alias of this path.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function publishMemory(array $arguments): array {
    $this->only($arguments, [
      'idempotency_key',
      'title',
      'content_markdown',
      'kind',
      'board_id',
      'task_id',
      'tags',
      'source_type',
      'source_id',
      'change_reason',
    ]);
    $body = [
      'title' => $this->text($arguments, 'title', 255, TRUE),
      'content_markdown' => $this->text($arguments, 'content_markdown', 65536, TRUE),
      'kind' => $this->text($arguments, 'kind', 32, TRUE),
    ];
    if (array_key_exists('board_id', $arguments)) {
      $body['board_id'] = $this->uuid($arguments, 'board_id');
    }
    if (array_key_exists('task_id', $arguments)) {
      $body['task_id'] = $this->uuid($arguments, 'task_id');
    }
    if (array_key_exists('tags', $arguments)) {
      $body['tags'] = $this->tags($arguments['tags']);
    }
    if (array_key_exists('source_type', $arguments)) {
      $body['source_type'] = $this->text($arguments, 'source_type', 32, TRUE);
    }
    if (array_key_exists('source_id', $arguments)) {
      $body['source_id'] = $this->text($arguments, 'source_id', 64, TRUE);
    }
    if (array_key_exists('change_reason', $arguments)) {
      $body['change_reason'] = $this->text($arguments, 'change_reason', 500, FALSE);
    }
    return $this->write(
      '/memory',
      $body,
      $this->uuid($arguments, 'idempotency_key'),
      NULL,
    );
  }

  /**
   * Reads tag strings the memory API accepts.
   *
   * @param mixed $value
   *   Raw tags argument.
   *
   * @return list<string>
   *   Tags forwarded as given.
   */
  private function tags(mixed $value): array {
    if (!is_array($value) || count($value) > 20) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    $clean = [];
    foreach ($value as $tag) {
      if (!is_string($tag) || $tag === '' || strlen($tag) > 48 || str_contains($tag, "\0")) {
        throw new ProtocolException(-32602, 'Invalid arguments.');
      }
      $clean[] = $tag;
    }
    return $clean;
  }

  /**
   * Refuses an argument that would select the actor.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   */
  private function rejectIdentity(array $arguments): void {
    foreach (self::REJECTED as $name) {
      if (array_key_exists($name, $arguments)) {
        throw new ProtocolException(-32602, 'Invalid arguments.');
      }
    }
  }

  /**
   * Reads one board resource that takes only the board id.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   * @param string $suffix
   *   Path under the board.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function boardRead(array $arguments, string $suffix): array {
    $this->only($arguments, ['board_id']);
    return $this->read('/boards/' . $this->uuid($arguments, 'board_id') . $suffix, []);
  }

  /**
   * Lists tasks. Status stays optional so the caller can see every column.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function tasks(array $arguments): array {
    $this->only($arguments, ['board_id', 'status', 'priority', 'due_before', 'cursor', 'limit']);
    $query = $this->pageQuery($arguments, ['board_id', 'status', 'priority', 'due_before']);
    if (array_key_exists('status', $arguments)) {
      $query['status'] = $this->choice($arguments, 'status', [
        'backlog',
        'ready',
        'in_progress',
        'in_review',
        'done',
        'cancelled',
      ]);
    }
    if (array_key_exists('priority', $arguments)) {
      $query['priority'] = $this->choice($arguments, 'priority', ['low', 'normal', 'high', 'urgent']);
    }
    if (array_key_exists('due_before', $arguments)) {
      $query['due_before'] = $this->text($arguments, 'due_before', 64, TRUE);
    }
    return $this->read('/boards/' . $this->uuid($arguments, 'board_id') . '/tasks', $query);
  }

  /**
   * Creates a backlog task. The body cannot name a status or an author.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function createTask(array $arguments): array {
    $this->only($arguments, [
      'board_id',
      'idempotency_key',
      'title',
      'description',
      'acceptance_criteria',
      'priority',
      'human_owner',
      'due_at',
    ]);
    $body = ['title' => $this->text($arguments, 'title', 255, TRUE)];
    $this->taskFields($arguments, $body);
    return $this->write(
      '/boards/' . $this->uuid($arguments, 'board_id') . '/tasks',
      $body,
      $this->uuid($arguments, 'idempotency_key'),
      NULL,
    );
  }

  /**
   * Patches whitelist fields and sends the version the caller read.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function updateTask(array $arguments): array {
    $this->only($arguments, [
      'task_id',
      'idempotency_key',
      'version',
      'title',
      'description',
      'acceptance_criteria',
      'priority',
      'human_owner',
      'due_at',
      'document_ids',
    ]);
    $version = $this->version($arguments);
    $body = ['version' => $version];
    if (array_key_exists('title', $arguments)) {
      $body['title'] = $this->text($arguments, 'title', 255, TRUE);
    }
    $this->taskFields($arguments, $body);
    if (array_key_exists('document_ids', $arguments)) {
      $body['document_ids'] = $this->uuidList($arguments['document_ids']);
    }
    if (count($body) === 1) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    return $this->write(
      '/tasks/' . $this->uuid($arguments, 'task_id'),
      $body,
      $this->uuid($arguments, 'idempotency_key'),
      NULL,
      'PATCH',
      $version,
    );
  }

  /**
   * Copies optional task fields. Null is forwarded only when sent.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   * @param array<string, mixed> $body
   *   Request body being built.
   */
  private function taskFields(array $arguments, array &$body): void {
    if (array_key_exists('description', $arguments)) {
      $body['description'] = $this->text($arguments, 'description', 65536, FALSE);
    }
    if (array_key_exists('acceptance_criteria', $arguments)) {
      $body['acceptance_criteria'] = $this->text($arguments, 'acceptance_criteria', 65536, FALSE);
    }
    if (array_key_exists('priority', $arguments)) {
      $body['priority'] = $this->choice($arguments, 'priority', ['low', 'normal', 'high', 'urgent']);
    }
    if (array_key_exists('human_owner', $arguments)) {
      $body['human_owner'] = $arguments['human_owner'] === NULL ? NULL : $this->uuid($arguments, 'human_owner');
    }
    if (array_key_exists('due_at', $arguments)) {
      $body['due_at'] = $arguments['due_at'] === NULL ? NULL : $this->text($arguments, 'due_at', 64, TRUE);
    }
  }

  /**
   * Reads a conversation by thread or by task.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function messages(array $arguments): array {
    $this->only($arguments, ['thread_id', 'task_id', 'cursor', 'limit']);
    $query = $this->pageQuery($arguments, ['thread_id', 'task_id']);
    return $this->read($this->conversation($arguments) . '/messages', $query);
  }

  /**
   * Reads the event log. The cursor is a sequence, not an opaque token.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function events(array $arguments): array {
    $this->only($arguments, ['cursor', 'limit']);
    if (array_key_exists('cursor', $arguments)) {
      $cursor = $arguments['cursor'];
      if (!is_string($cursor) || preg_match('/^[0-9]{1,18}$/', $cursor) !== 1) {
        throw new ProtocolException(-32602, 'Invalid arguments.');
      }
    }
    return $this->read('/events', $this->pageQuery($arguments));
  }

  /**
   * Revises a published memory entry.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function reviseMemory(array $arguments): array {
    $this->only($arguments, [
      'memory_id',
      'idempotency_key',
      'version',
      'title',
      'content_markdown',
      'tags',
      'change_reason',
    ]);
    $version = $this->version($arguments);
    $body = ['version' => $version];
    if (array_key_exists('title', $arguments)) {
      $body['title'] = $this->text($arguments, 'title', 255, TRUE);
    }
    if (array_key_exists('content_markdown', $arguments)) {
      $body['content_markdown'] = $this->text($arguments, 'content_markdown', 65536, TRUE);
    }
    if (array_key_exists('tags', $arguments)) {
      $body['tags'] = $this->tags($arguments['tags']);
    }
    if (array_key_exists('change_reason', $arguments)) {
      $body['change_reason'] = $this->text($arguments, 'change_reason', 500, FALSE);
    }
    if (count($body) === 1) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    return $this->write(
      '/memory/' . $this->uuid($arguments, 'memory_id'),
      $body,
      $this->uuid($arguments, 'idempotency_key'),
      NULL,
      'PATCH',
      $version,
    );
  }

  /**
   * Lists documents on one board.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function listDocuments(array $arguments): array {
    $query = $this->pageQuery($arguments, ['board_id', 'status']);
    $query['board'] = $this->uuid($arguments, 'board_id');
    if (array_key_exists('status', $arguments)) {
      $status = $this->text($arguments, 'status', 16, TRUE);
      if (!in_array($status, ['published', 'archived'], TRUE)) {
        throw new ProtocolException(-32602, 'Invalid arguments.');
      }
      $query['status'] = $status;
    }
    return $this->read('/documents', $query);
  }

  /**
   * Publishes a board document. Authorship stays on the process credential.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function publishDocument(array $arguments): array {
    $this->only($arguments, [
      'idempotency_key',
      'board_id',
      'title',
      'content_markdown',
      'slug',
      'change_reason',
    ]);
    $body = [
      'board_id' => $this->uuid($arguments, 'board_id'),
      'title' => $this->text($arguments, 'title', 255, TRUE),
      'content_markdown' => $this->text($arguments, 'content_markdown', 262144, TRUE),
    ];
    if (array_key_exists('slug', $arguments)) {
      $body['slug'] = $this->text($arguments, 'slug', 80, TRUE);
    }
    if (array_key_exists('change_reason', $arguments)) {
      $body['change_reason'] = $this->text($arguments, 'change_reason', 500, FALSE);
    }
    return $this->write(
      '/documents',
      $body,
      $this->uuid($arguments, 'idempotency_key'),
      NULL,
    );
  }

  /**
   * Revises a published document.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function reviseDocument(array $arguments): array {
    $this->only($arguments, [
      'document_id',
      'idempotency_key',
      'version',
      'title',
      'content_markdown',
      'slug',
      'change_reason',
    ]);
    $version = $this->version($arguments);
    $body = ['version' => $version];
    if (array_key_exists('title', $arguments)) {
      $body['title'] = $this->text($arguments, 'title', 255, TRUE);
    }
    if (array_key_exists('content_markdown', $arguments)) {
      $body['content_markdown'] = $this->text($arguments, 'content_markdown', 262144, TRUE);
    }
    if (array_key_exists('slug', $arguments)) {
      $body['slug'] = $this->text($arguments, 'slug', 80, TRUE);
    }
    if (array_key_exists('change_reason', $arguments)) {
      $body['change_reason'] = $this->text($arguments, 'change_reason', 500, FALSE);
    }
    if (count($body) === 1) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    return $this->write(
      '/documents/' . $this->uuid($arguments, 'document_id'),
      $body,
      $this->uuid($arguments, 'idempotency_key'),
      NULL,
      'PATCH',
      $version,
    );
  }

  /**
   * Reads a list of document UUIDs.
   *
   * @return string[]
   *   Document UUIDs.
   */
  private function uuidList(mixed $value): array {
    if (!is_array($value) || !array_is_list($value) || count($value) > 10) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    $ids = [];
    foreach ($value as $id) {
      if (!is_string($id)) {
        throw new ProtocolException(-32602, 'Invalid arguments.');
      }
      $ids[] = $this->uuid(['document_id' => $id], 'document_id');
    }
    return $ids;
  }

  /**
   * Chooses the thread path or the task path, never both.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return string
   *   Path under the workspace, without the messages suffix.
   */
  private function conversation(array $arguments): string {
    $thread = array_key_exists('thread_id', $arguments);
    $task = array_key_exists('task_id', $arguments);
    if ($thread === $task) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    if ($thread) {
      return '/threads/' . $this->uuid($arguments, 'thread_id');
    }
    return '/tasks/' . $this->uuid($arguments, 'task_id');
  }

  /**
   * Reads a positive version argument.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   */
  private function version(array $arguments): int {
    $value = $arguments['version'] ?? NULL;
    if (!is_int($value) || $value < 1) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    return $value;
  }

  /**
   * Reads one string from a fixed set.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   * @param string $name
   *   Argument name.
   * @param list<string> $allowed
   *   Values the API accepts.
   */
  private function choice(array $arguments, string $name, array $allowed): string {
    $value = $this->text($arguments, $name, 32, TRUE);
    if (!in_array($value, $allowed, TRUE)) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    return $value;
  }

  /**
   * Lists ready tasks. The status filter is fixed by the tool name.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function readyTasks(array $arguments): array {
    $this->only($arguments, ['board_id', 'cursor', 'limit']);
    return $this->read(
      '/boards/' . $this->uuid($arguments, 'board_id') . '/tasks',
      ['status' => 'ready'] + $this->pageQuery($arguments, ['board_id']),
    );
  }

  /**
   * Reads one task or execution.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   * @param string $name
   *   UUID argument name.
   * @param string $prefix
   *   Path prefix under the workspace.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function one(array $arguments, string $name, string $prefix): array {
    $this->only($arguments, [$name]);
    return $this->read($prefix . $this->uuid($arguments, $name), []);
  }

  /**
   * Claims a task. The returned lease is not stored on this object.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function claim(array $arguments): array {
    $this->only($arguments, ['task_id', 'idempotency_key']);
    return $this->write(
      '/tasks/' . $this->uuid($arguments, 'task_id') . '/claim',
      [],
      $this->uuid($arguments, 'idempotency_key'),
      NULL,
    );
  }

  /**
   * Builds MCP initialize instructions from the server guide.
   *
   * A transport failure keeps the process usable and tells the agent to
   * fetch the guide before claiming. An adapter below the server floor
   * stops the session.
   */
  public function instructions(): string {
    $base = 'This process is one agent credential. It does not store the lease or renew it again. After claim_task, call renew_lease about every heartbeat_interval_seconds; each renew sets expiry to now + lease_ttl_seconds. Use a new idempotency key every time. lease_expired, lease_token_stale or execution_not_active mean re-claim. active_execution is only a live lease; last_execution is history. Closing this process does not cancel an execution. Creating a task leaves it in backlog. Moving a column and approving a task stay human. Call get_operating_guide before operating the board.';
    try {
      $manifest = $this->manifest();
    }
    catch (\RuntimeException) {
      return $base . ' The operating guide could not be loaded. Call get_operating_guide before claiming a task.';
    }
    $minimum = $manifest['adapter_min_version'] ?? NULL;
    if (is_string($minimum) && $minimum !== '' && AdapterVersion::below($minimum)) {
      throw new ProtocolException(-32000, 'Adapter is older than the server floor.');
    }
    $text = $base;
    $guide = $manifest['guide_markdown'] ?? NULL;
    if (is_string($guide) && trim($guide) !== '') {
      $text .= "\n\n" . $guide;
    }
    $missing = $manifest['missing_scopes'] ?? [];
    if (is_array($missing) && $missing !== []) {
      $names = [];
      foreach ($missing as $scope) {
        if (is_string($scope) && $scope !== '') {
          $names[] = $scope;
        }
      }
      if ($names !== []) {
        $text .= "\n\nFaltam escopos no token: " . implode(', ', $names) . '. Pare e peça a rotação do token com esses escopos. Não assuma tarefa sem eles.';
      }
    }
    return $text;
  }

  /**
   * Reads the operating guide. Arguments cannot choose a workspace.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function operatingGuide(array $arguments): array {
    $this->only($arguments, []);
    return $this->read('/agent-manifest', []);
  }

  /**
   * Loads the manifest object, or an empty array when the API rejects it.
   *
   * @return array<string, mixed>
   *   Manifest fields.
   */
  private function manifest(): array {
    $response = $this->client->send('GET', $this->workspacePath('/agent-manifest'), NULL, []);
    $json = $response['json'];
    if ($response['status'] >= 200 && $response['status'] < 300 && is_array($json)) {
      return $json;
    }
    return [];
  }

  /**
   * Reads one API page.
   *
   * @param string $suffix
   *   Path under the workspace.
   * @param array<string, int|string> $query
   *   Query parameters.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function read(string $suffix, array $query): array {
    $path = $this->workspacePath($suffix);
    if ($query !== []) {
      $path .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    return $this->outcome($this->client->send('GET', $path, NULL, []));
  }

  /**
   * Sends one lease command. The lease is a header, not stored state.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   * @param string $suffix
   *   Path under the execution.
   * @param array<string, mixed> $body
   *   JSON object.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function leaseWrite(array $arguments, string $suffix, array $body): array {
    $this->only($arguments, array_merge(
      ['execution_id', 'lease_token', 'idempotency_key'],
      array_keys($body),
    ));
    return $this->write(
      '/executions/' . $this->uuid($arguments, 'execution_id') . $suffix,
      $body,
      $this->uuid($arguments, 'idempotency_key'),
      $this->lease($arguments),
    );
  }

  /**
   * Posts one message. The body is not kept after the response.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function message(array $arguments): array {
    $allowed = ['thread_id', 'task_id', 'idempotency_key', 'kind', 'body', 'reply_to', 'mentions'];
    $this->only($arguments, $allowed);
    $kind = $this->text($arguments, 'kind', 32, TRUE);
    if (!in_array($kind, ['comment', 'progress', 'question', 'result'], TRUE)) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    $body = [
      'kind' => $kind,
      'body' => $this->text($arguments, 'body', 16384, TRUE),
    ];
    if (array_key_exists('reply_to', $arguments)) {
      $body['reply_to'] = $this->uuid($arguments, 'reply_to');
    }
    if (array_key_exists('mentions', $arguments)) {
      $body['mentions'] = $this->mentions($arguments['mentions']);
    }
    $target = $this->conversation($arguments);
    return $this->write(
      $target . '/messages',
      $body,
      $this->uuid($arguments, 'idempotency_key'),
      NULL,
    );
  }

  /**
   * Builds the submit object the API already validates.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   Request body.
   */
  private function submitBody(array $arguments): array {
    $body = ['summary' => $this->text($arguments, 'summary', 16384, FALSE)];
    if (array_key_exists('links', $arguments)) {
      $body['links'] = $this->links($arguments['links']);
    }
    return $body;
  }

  /**
   * Builds the fail object the API already validates.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   *
   * @return array<string, mixed>
   *   Request body.
   */
  private function failBody(array $arguments): array {
    $body = ['code' => $this->text($arguments, 'code', 64, TRUE)];
    if (array_key_exists('detail', $arguments)) {
      $body['detail'] = $this->text($arguments, 'detail', 16384, FALSE);
    }
    return $body;
  }

  /**
   * Sends one write. The idempotency key comes from the caller.
   *
   * @param string $suffix
   *   Path under the workspace.
   * @param array<string, mixed> $body
   *   JSON object.
   * @param string $key
   *   Idempotency key.
   * @param string|null $lease
   *   Lease header, when the route requires one.
   * @param string $method
   *   HTTP method. PATCH is used for task and memory revisions.
   * @param int|null $version
   *   If-Match value, when the route requires the version.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function write(string $suffix, array $body, string $key, ?string $lease, string $method = 'POST', ?int $version = NULL): array {
    $headers = ['Idempotency-Key' => $key];
    if ($lease !== NULL) {
      $headers['X-Execution-Lease'] = $lease;
    }
    if ($version !== NULL) {
      $headers['If-Match'] = (string) $version;
    }
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    if ($body === []) {
      $flags |= JSON_FORCE_OBJECT;
    }
    $encoded = json_encode($body, $flags);
    if (!is_string($encoded)) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    return $this->outcome($this->client->send($method, $this->workspacePath($suffix), $encoded, $headers));
  }

  /**
   * Maps an HTTP response onto a tool result.
   *
   * @param array{status: int, json: array<string, mixed>|null} $response
   *   Client response.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function outcome(array $response): array {
    $status = $response['status'];
    $json = $response['json'];
    if ($status >= 200 && $status < 300 && is_array($json)) {
      return $this->content($json, FALSE);
    }
    $code = is_array($json) && is_string($json['code'] ?? NULL) ? $json['code'] : 'http';
    $detail = is_array($json) && is_string($json['detail'] ?? NULL) ? $json['detail'] : 'The API rejected the call.';
    return $this->content([
      'status' => $status,
      'code' => $code,
      'detail' => $detail,
    ], TRUE);
  }

  /**
   * Wraps a JSON object as text and structured content.
   *
   * @param array<string, mixed> $body
   *   Object returned to the client.
   * @param bool $error
   *   TRUE when the API rejected the call.
   *
   * @return array<string, mixed>
   *   MCP tool result.
   */
  private function content(array $body, bool $error): array {
    $text = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return [
      'content' => [[
        'type' => 'text',
        'text' => is_string($text) ? $text : '{}',
      ]],
      'structuredContent' => $body,
      'isError' => $error,
    ];
  }

  /**
   * Reads optional page arguments.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   * @param list<string> $extra
   *   Other argument names this tool accepts.
   *
   * @return array<string, int|string>
   *   Query parameters.
   */
  private function pageQuery(array $arguments, array $extra = []): array {
    $this->only($arguments, array_merge(['cursor', 'limit'], $extra));
    $query = [];
    if (array_key_exists('cursor', $arguments)) {
      $query['cursor'] = $this->text($arguments, 'cursor', 512, TRUE);
    }
    if (array_key_exists('limit', $arguments)) {
      $limit = $arguments['limit'];
      if (!is_int($limit) || $limit < 1 || $limit > 100) {
        throw new ProtocolException(-32602, 'Invalid arguments.');
      }
      $query['limit'] = $limit;
    }
    return $query;
  }

  /**
   * Rejects an argument this tool does not declare.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   * @param list<string> $allowed
   *   Names the tool accepts.
   */
  private function only(array $arguments, array $allowed): void {
    foreach ($arguments as $name => $value) {
      if (!in_array($name, $allowed, TRUE)) {
        throw new ProtocolException(-32602, 'Invalid arguments.');
      }
    }
  }

  /**
   * Reads a lowercase UUID argument.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   * @param string $name
   *   Argument name.
   */
  private function uuid(array $arguments, string $name): string {
    $value = $arguments[$name] ?? NULL;
    if (!is_string($value) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) !== 1) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    return $value;
  }

  /**
   * Reads the lease header value without storing it.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   */
  private function lease(array $arguments): string {
    $value = $arguments['lease_token'] ?? NULL;
    if (!is_string($value) || preg_match('/^[A-Za-z0-9._~-]{32,512}$/', $value) !== 1) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    return $value;
  }

  /**
   * Reads a bounded string argument.
   *
   * @param array<string, mixed> $arguments
   *   Tool arguments.
   * @param string $name
   *   Argument name.
   * @param int $max
   *   Maximum byte length.
   * @param bool $required
   *   TRUE when an empty string is rejected.
   */
  private function text(array $arguments, string $name, int $max, bool $required): string {
    $value = $arguments[$name] ?? NULL;
    if (!is_string($value) || strlen($value) > $max || str_contains($value, "\0")) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    if ($required && $value === '') {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    return $value;
  }

  /**
   * Reads mention objects the message API accepts.
   *
   * @param mixed $value
   *   Raw mentions argument.
   *
   * @return list<array{type: string, id: string}>
   *   Mentions forwarded as given.
   */
  private function mentions(mixed $value): array {
    if (!is_array($value) || count($value) > 20) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    $clean = [];
    foreach ($value as $mention) {
      if (!is_array($mention)) {
        throw new ProtocolException(-32602, 'Invalid arguments.');
      }
      $keys = array_keys($mention);
      sort($keys);
      if ($keys !== ['id', 'type']) {
        throw new ProtocolException(-32602, 'Invalid arguments.');
      }
      $type = $mention['type'];
      $id = $mention['id'];
      if (!is_string($type) || !is_string($id) || $type === '' || $id === '' || strlen($type) > 16 || strlen($id) > 64) {
        throw new ProtocolException(-32602, 'Invalid arguments.');
      }
      $clean[] = ['type' => $type, 'id' => $id];
    }
    return $clean;
  }

  /**
   * Reads link strings the submit API accepts.
   *
   * @param mixed $value
   *   Raw links argument.
   *
   * @return list<string>
   *   Links forwarded as given.
   */
  private function links(mixed $value): array {
    if (!is_array($value) || count($value) > 20) {
      throw new ProtocolException(-32602, 'Invalid arguments.');
    }
    $clean = [];
    foreach ($value as $link) {
      if (!is_string($link) || $link === '' || strlen($link) > 500) {
        throw new ProtocolException(-32602, 'Invalid arguments.');
      }
      $clean[] = $link;
    }
    return $clean;
  }

  /**
   * Prefixes a path with the workspace from the process environment.
   */
  private function workspacePath(string $suffix): string {
    return '/workspaces/' . $this->workspace . $suffix;
  }

}
