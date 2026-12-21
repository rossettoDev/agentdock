<?php

declare(strict_types=1);

namespace Drupal\Tests\ab_api\Unit;

require_once dirname(__DIR__, 7) . '/tools/mcp-adapter/src/ApiClientInterface.php';
require_once dirname(__DIR__, 7) . '/tools/mcp-adapter/src/ProtocolException.php';
require_once dirname(__DIR__, 7) . '/tools/mcp-adapter/src/AdapterVersion.php';
require_once dirname(__DIR__, 7) . '/tools/mcp-adapter/src/ToolCatalog.php';
require_once dirname(__DIR__, 7) . '/tools/mcp-adapter/src/ToolGateway.php';
require_once dirname(__DIR__, 7) . '/tools/mcp-adapter/src/StdioServer.php';

use Drupal\Tests\UnitTestCase;
use McpAdapter\ApiClientInterface;
use McpAdapter\ProtocolException;
use McpAdapter\StdioServer;
use McpAdapter\ToolCatalog;
use McpAdapter\ToolGateway;

/**
 * Proves each MCP tool is one API call and the session owns no lease.
 *
 * @group ab_api
 */
class McpAdapterTest extends UnitTestCase {

  /**
   * Workspace the adapter is configured to use.
   */
  private const WORKSPACE = '11111111-1111-4111-8111-111111111111';

  /**
   * The catalog names match the architecture and each call is one request.
   */
  public function testToolsMapOntoTheApi(): void {
    $names = array_column(ToolCatalog::tools(), 'name');
    $this->assertSame([
      'list_boards',
      'list_columns',
      'list_tasks',
      'list_ready_tasks',
      'get_board_snapshot',
      'get_task',
      'create_task',
      'update_task',
      'claim_task',
      'renew_lease',
      'report_progress',
      'list_messages',
      'post_message',
      'request_human_input',
      'get_execution',
      'submit_result',
      'fail_execution',
      'release_task',
      'list_events',
      'get_agent_inbox',
      'search_memory',
      'get_memory',
      'list_memory_revisions',
      'publish_memory',
      'create_memory_draft',
      'revise_memory',
      'list_documents',
      'get_document',
      'publish_document',
      'revise_document',
      'get_operating_guide',
    ], $names);

    $client = new RecordingClient();
    $gateway = new ToolGateway($client, self::WORKSPACE);
    $task = '33333333-3333-4333-8333-333333333333';
    $board = '22222222-2222-4222-8222-222222222222';
    $execution = '44444444-4444-4444-8444-444444444444';
    $key = '55555555-5555-4555-8555-555555555555';
    $thread = '66666666-6666-4666-8666-666666666666';
    $memory = '77777777-7777-4777-8777-777777777777';
    $lease = 'ab_lease_' . str_repeat('ab', 16) . '.' . str_repeat('cd', 32);
    $prefix = '/workspaces/' . self::WORKSPACE;

    $gateway->call('list_boards', ['limit' => 50]);
    $gateway->call('list_columns', ['board_id' => $board]);
    $gateway->call('list_tasks', ['board_id' => $board, 'status' => 'backlog']);
    $gateway->call('list_ready_tasks', ['board_id' => $board]);
    $gateway->call('get_board_snapshot', ['board_id' => $board]);
    $gateway->call('get_task', ['task_id' => $task]);
    $gateway->call('create_task', [
      'board_id' => $board,
      'idempotency_key' => $key,
      'title' => 'Nova tarefa',
    ]);
    $gateway->call('update_task', [
      'task_id' => $task,
      'idempotency_key' => $key,
      'version' => 2,
      'title' => 'Tarefa revista',
    ]);
    $client->response = ['status' => 201, 'json' => ['data' => [
      'execution_id' => $execution,
      'lease_token' => $lease,
    ]]];
    $claimed = $gateway->call('claim_task', [
      'task_id' => $task,
      'idempotency_key' => $key,
    ]);
    $gateway->call('renew_lease', [
      'execution_id' => $execution,
      'lease_token' => $lease,
      'idempotency_key' => $key,
    ]);
    $gateway->call('report_progress', [
      'execution_id' => $execution,
      'lease_token' => $lease,
      'idempotency_key' => $key,
      'note' => 'Andamento',
    ]);
    $gateway->call('list_messages', ['thread_id' => $thread]);
    $gateway->call('post_message', [
      'thread_id' => $thread,
      'idempotency_key' => $key,
      'kind' => 'comment',
      'body' => 'Texto',
    ]);
    $gateway->call('request_human_input', [
      'execution_id' => $execution,
      'lease_token' => $lease,
      'idempotency_key' => $key,
      'body' => 'Pergunta',
    ]);
    $gateway->call('get_execution', ['execution_id' => $execution]);
    $gateway->call('submit_result', [
      'execution_id' => $execution,
      'lease_token' => $lease,
      'idempotency_key' => $key,
      'summary' => 'Entrega',
    ]);
    $gateway->call('fail_execution', [
      'execution_id' => $execution,
      'lease_token' => $lease,
      'idempotency_key' => $key,
      'code' => 'blocked',
    ]);
    $gateway->call('release_task', [
      'execution_id' => $execution,
      'lease_token' => $lease,
      'idempotency_key' => $key,
    ]);
    $gateway->call('list_events', ['cursor' => '4']);
    $gateway->call('get_agent_inbox', []);
    $gateway->call('search_memory', [
      'q' => 'heartbeat',
      'board_id' => $board,
      'limit' => 20,
    ]);
    $gateway->call('get_memory', ['memory_id' => $memory]);
    $gateway->call('list_memory_revisions', ['memory_id' => $memory]);
    $client->response = ['status' => 201, 'json' => ['data' => [
      'id' => $memory,
      'status' => 'published',
    ]]];
    $drafted = $gateway->call('publish_memory', [
      'idempotency_key' => $key,
      'title' => 'Lição',
      'content_markdown' => 'Heartbeat a cada 30s.',
      'kind' => 'lesson',
      'board_id' => $board,
    ]);
    $gateway->call('revise_memory', [
      'memory_id' => $memory,
      'idempotency_key' => $key,
      'version' => 1,
      'content_markdown' => 'Texto revisto.',
    ]);

    $paths = array_column($client->calls, 'path');
    $this->assertSame([
      $prefix . '/boards?limit=50',
      $prefix . '/boards/' . $board . '/columns',
      $prefix . '/boards/' . $board . '/tasks?status=backlog',
      $prefix . '/boards/' . $board . '/tasks?status=ready',
      $prefix . '/boards/' . $board . '/snapshot',
      $prefix . '/tasks/' . $task,
      $prefix . '/boards/' . $board . '/tasks',
      $prefix . '/tasks/' . $task,
      $prefix . '/tasks/' . $task . '/claim',
      $prefix . '/executions/' . $execution . '/heartbeat',
      $prefix . '/executions/' . $execution . '/progress',
      $prefix . '/threads/' . $thread . '/messages',
      $prefix . '/threads/' . $thread . '/messages',
      $prefix . '/executions/' . $execution . '/request-input',
      $prefix . '/executions/' . $execution,
      $prefix . '/executions/' . $execution . '/submit',
      $prefix . '/executions/' . $execution . '/fail',
      $prefix . '/executions/' . $execution . '/release',
      $prefix . '/events?cursor=4',
      $prefix . '/agent-inbox',
      $prefix . '/memory?limit=20&q=heartbeat&board=' . $board,
      $prefix . '/memory/' . $memory,
      $prefix . '/memory/' . $memory . '/revisions',
      $prefix . '/memory',
      $prefix . '/memory/' . $memory,
    ], $paths);
    $this->assertFalse($drafted['isError']);
    $this->assertSame('POST', $client->calls[23]['method']);
    $this->assertSame($key, $client->calls[23]['headers']['Idempotency-Key']);
    $this->assertStringContainsString('"board_id":"' . $board . '"', (string) $client->calls[23]['body']);
    $this->assertStringNotContainsString('author_id', (string) $client->calls[23]['body']);
    $this->assertSame('POST', $client->calls[6]['method']);
    $this->assertStringNotContainsString('status', (string) $client->calls[6]['body']);
    $this->assertSame('PATCH', $client->calls[7]['method']);
    $this->assertSame('2', $client->calls[7]['headers']['If-Match']);
    $this->assertSame('{}', $client->calls[8]['body']);
    $this->assertSame($key, $client->calls[8]['headers']['Idempotency-Key']);
    $this->assertArrayNotHasKey('Authorization', $client->calls[8]['headers']);
    $this->assertSame($lease, $client->calls[9]['headers']['X-Execution-Lease']);
    $this->assertSame('{}', $client->calls[9]['body']);
    $this->assertSame($lease, $client->calls[10]['headers']['X-Execution-Lease']);
    $this->assertSame('{"note":"Andamento"}', $client->calls[10]['body']);
    $this->assertSame('PATCH', $client->calls[24]['method']);
    $this->assertSame('1', $client->calls[24]['headers']['If-Match']);
    $this->assertStringNotContainsString('status', (string) $client->calls[24]['body']);
    $this->assertFalse($claimed['isError']);
    $this->assertSame($lease, $claimed['structuredContent']['data']['lease_token']);
    $names = [];
    foreach ((new \ReflectionClass(ToolGateway::class))->getProperties() as $property) {
      $names[] = $property->getName();
    }
    $this->assertSame(['client', 'workspace'], $names);

    $client->calls = [];
    $client->response = ['status' => 409, 'json' => [
      'code' => 'conflict',
      'detail' => 'The operation conflicts.',
      'lease_token' => $lease,
    ]];
    $rejected = $gateway->call('report_progress', [
      'execution_id' => $execution,
      'lease_token' => $lease,
      'idempotency_key' => $key,
      'note' => 'De novo',
    ]);
    $this->assertTrue($rejected['isError']);
    $this->assertSame(['status', 'code', 'detail'], array_keys($rejected['structuredContent']));
    $this->assertStringNotContainsString($lease, $rejected['content'][0]['text']);

    try {
      $gateway->call('claim_task', [
        'task_id' => $task,
        'idempotency_key' => $key,
        'agent_id' => $execution,
      ]);
      $this->fail('An agent id was accepted.');
    }
    catch (ProtocolException $exception) {
      $this->assertSame(-32602, $exception->rpcCode);
    }
    try {
      $gateway->call('create_memory_draft', [
        'idempotency_key' => $key,
        'title' => 'x',
        'content_markdown' => 'y',
        'kind' => 'fact',
        'board_id' => $board,
        'author_id' => 'forged',
      ]);
      $this->fail('A forged author_id was accepted.');
    }
    catch (ProtocolException $exception) {
      $this->assertSame(-32602, $exception->rpcCode);
    }
    $this->assertCount(1, $client->calls);
  }

  /**
   * Document tools call the document routes and never choose an author.
   */
  public function testDocumentToolsMapOntoTheApi(): void {
    $client = new RecordingClient();
    $gateway = new ToolGateway($client, self::WORKSPACE);
    $board = '22222222-2222-4222-8222-222222222222';
    $task = '33333333-3333-4333-8333-333333333333';
    $document = '88888888-8888-4888-8888-888888888888';
    $key = '55555555-5555-4555-8555-555555555555';
    $prefix = '/workspaces/' . self::WORKSPACE;

    $gateway->call('list_documents', ['board_id' => $board]);
    $gateway->call('get_document', ['document_id' => $document]);
    $gateway->call('publish_document', [
      'idempotency_key' => $key,
      'board_id' => $board,
      'title' => 'Arquitetura',
      'content_markdown' => 'O quadro é a fronteira.',
    ]);
    $gateway->call('revise_document', [
      'document_id' => $document,
      'idempotency_key' => $key,
      'version' => 1,
      'content_markdown' => 'Texto revisto.',
    ]);
    $gateway->call('update_task', [
      'task_id' => $task,
      'idempotency_key' => $key,
      'version' => 3,
      'document_ids' => [$document],
    ]);

    $paths = array_column($client->calls, 'path');
    $this->assertSame([
      $prefix . '/documents?board=' . $board,
      $prefix . '/documents/' . $document,
      $prefix . '/documents',
      $prefix . '/documents/' . $document,
      $prefix . '/tasks/' . $task,
    ], $paths);
    $this->assertSame('POST', $client->calls[2]['method']);
    $this->assertStringNotContainsString('author_id', (string) $client->calls[2]['body']);
    $this->assertStringContainsString('"board_id":"' . $board . '"', (string) $client->calls[2]['body']);
    $this->assertSame('PATCH', $client->calls[3]['method']);
    $this->assertSame('1', $client->calls[3]['headers']['If-Match']);
    $this->assertSame('PATCH', $client->calls[4]['method']);
    $this->assertStringContainsString('"document_ids":["' . $document . '"]', (string) $client->calls[4]['body']);

    $client->calls = [];
    $gateway->call('get_operating_guide', []);
    $this->assertSame('GET', $client->calls[0]['method']);
    $this->assertSame($prefix . '/agent-manifest', $client->calls[0]['path']);
  }

  /**
   * Closing stdin and a cancelled notification do not call the API.
   */
  public function testSessionEndDoesNotTouchAnExecution(): void {
    $client = new RecordingClient();
    $input = fopen('php://memory', 'r+');
    $output = fopen('php://memory', 'r+');
    $this->assertIsResource($input);
    $this->assertIsResource($output);
    $lease = 'ab_lease_' . str_repeat('ab', 16) . '.' . str_repeat('cd', 32);
    $lines = [
      $this->request(1, 'initialize', [
        'protocolVersion' => '2025-06-18',
        'capabilities' => new \stdClass(),
        'clientInfo' => ['name' => 'test', 'version' => '0'],
      ]),
      ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
      $this->request(2, 'tools/list', new \stdClass()),
      $this->request(3, 'tools/call', [
        'name' => 'list_boards',
        'arguments' => new \stdClass(),
      ]),
      [
        'jsonrpc' => '2.0',
        'method' => 'notifications/cancelled',
        'params' => ['requestId' => 3, 'reason' => $lease],
      ],
    ];
    fwrite($input, json_encode($lines[0]) . "\n");
    foreach (array_slice($lines, 1) as $line) {
      fwrite($input, json_encode($line) . "\n");
    }
    rewind($input);
    $server = new StdioServer(new ToolGateway($client, self::WORKSPACE), $input, $output);
    $this->assertSame(0, $server->serve());
    $this->assertCount(2, $client->calls);
    $this->assertSame('GET', $client->calls[0]['method']);
    $this->assertSame('/workspaces/' . self::WORKSPACE . '/agent-manifest', $client->calls[0]['path']);
    $this->assertSame('GET', $client->calls[1]['method']);
    $this->assertSame('/workspaces/' . self::WORKSPACE . '/boards', $client->calls[1]['path']);
    rewind($output);
    $raw = stream_get_contents($output);
    $this->assertIsString($raw);
    $this->assertStringNotContainsString($lease, $raw);
    $decoded = [];
    foreach (explode("\n", trim($raw)) as $row) {
      $decoded[] = json_decode($row, TRUE);
    }
    $this->assertSame('2025-06-18', $decoded[0]['result']['protocolVersion']);
    $instructions = $decoded[0]['result']['instructions'];
    $this->assertIsString($instructions);
    $this->assertStringContainsString('heartbeat_interval_seconds', $instructions);
    $this->assertStringContainsString('lease_ttl_seconds', $instructions);
    $this->assertStringContainsString('new idempotency key', $instructions);
    $this->assertStringContainsString('lease_expired', $instructions);
    $this->assertStringContainsString('get_operating_guide', $instructions);
    $this->assertSame('1.1.0', $decoded[0]['result']['serverInfo']['version']);
    $renew = NULL;
    foreach ($decoded[1]['result']['tools'] as $tool) {
      if (($tool['name'] ?? NULL) === 'renew_lease') {
        $renew = $tool['description'] ?? NULL;
      }
    }
    $this->assertIsString($renew);
    $this->assertStringContainsString('now + lease_ttl_seconds', $renew);
    $this->assertStringContainsString('new idempotency key', $renew);
    $this->assertSame('list_boards', $decoded[1]['result']['tools'][0]['name']);
    $this->assertFalse($decoded[2]['result']['isError']);

    $throwing = new ThrowingClient('secret-token-value');
    $failedIn = fopen('php://memory', 'r+');
    $failedOut = fopen('php://memory', 'r+');
    $this->assertIsResource($failedIn);
    $this->assertIsResource($failedOut);
    fwrite($failedIn, json_encode($lines[0]) . "\n");
    fwrite($failedOut, '');
    $call = $this->request(4, 'tools/call', [
      'name' => 'get_task',
      'arguments' => ['task_id' => '33333333-3333-4333-8333-333333333333'],
    ]);
    fwrite($failedIn, json_encode($call) . "\n");
    rewind($failedIn);
    $again = new StdioServer(new ToolGateway($throwing, self::WORKSPACE), $failedIn, $failedOut);
    $this->assertSame(0, $again->serve());
    rewind($failedOut);
    $failedRaw = stream_get_contents($failedOut);
    $this->assertIsString($failedRaw);
    $this->assertStringNotContainsString('secret-token-value', $failedRaw);
    $this->assertStringContainsString('The HTTP call failed.', $failedRaw);
  }

  /**
   * An adapter below the server floor refuses initialize.
   */
  public function testOldAdapterStopsAtInitialize(): void {
    $client = new RecordingClient();
    $client->response = ['status' => 200, 'json' => [
      'adapter_min_version' => '9.0.0',
      'guide_markdown' => 'Guia novo.',
      'missing_scopes' => [],
    ]];
    $input = fopen('php://memory', 'r+');
    $output = fopen('php://memory', 'r+');
    $this->assertIsResource($input);
    $this->assertIsResource($output);
    fwrite($input, json_encode($this->request(1, 'initialize', [
      'protocolVersion' => '2025-06-18',
      'capabilities' => new \stdClass(),
      'clientInfo' => ['name' => 'test', 'version' => '0'],
    ])) . "\n");
    rewind($input);
    $server = new StdioServer(new ToolGateway($client, self::WORKSPACE), $input, $output);
    $this->assertSame(0, $server->serve());
    rewind($output);
    $raw = stream_get_contents($output);
    $this->assertIsString($raw);
    $decoded = json_decode(trim($raw), TRUE);
    $this->assertIsArray($decoded);
    $this->assertSame(-32000, $decoded['error']['code'] ?? NULL);
    $this->assertSame('Adapter is older than the server floor.', $decoded['error']['message'] ?? NULL);
  }

  /**
   * The adapter source does not open storage or renew a lease.
   */
  public function testAdapterDoesNotOpenStorage(): void {
    $root = dirname(__DIR__, 7) . '/tools/mcp-adapter';
    $source = '';
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
    foreach ($iterator as $file) {
      if ($file->getExtension() === 'php') {
        $source .= (string) file_get_contents($file->getPathname());
      }
    }
    foreach (['pgsql', 'PDO', 'mysqli', 'ab_task', 'ab_execution', '/approve', '/reject', 'Drupal\\'] as $needle) {
      $this->assertStringNotContainsString($needle, $source);
    }
  }

  /**
   * Builds one JSON-RPC request.
   *
   * @param int $id
   *   Request id.
   * @param string $method
   *   JSON-RPC method.
   * @param array<string, mixed>|\stdClass $params
   *   Request parameters.
   *
   * @return array<string, mixed>
   *   JSON-RPC request.
   */
  private function request(int $id, string $method, array|\stdClass $params): array {
    return [
      'jsonrpc' => '2.0',
      'id' => $id,
      'method' => $method,
      'params' => $params,
    ];
  }

}

/**
 * Records API calls and returns a fixed response.
 */
class RecordingClient implements ApiClientInterface {

  /**
   * Calls the gateway made.
   *
   * @var list<array{method: string, path: string, body: string|null, headers: array<string, string>}>
   */
  public array $calls = [];

  /**
   * Response returned for every call.
   *
   * @var array{status: int, json: array<string, mixed>|null}
   */
  public array $response = ['status' => 200, 'json' => ['data' => []]];

  /**
   * {@inheritdoc}
   */
  public function send(string $method, string $path, ?string $body, array $headers): array {
    $this->calls[] = [
      'method' => $method,
      'path' => $path,
      'body' => $body,
      'headers' => $headers,
    ];
    return $this->response;
  }

}

/**
 * Fails the HTTP call with a message that must not reach the client.
 */
class ThrowingClient implements ApiClientInterface {

  public function __construct(
    private readonly string $secret,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function send(string $method, string $path, ?string $body, array $headers): array {
    throw new \RuntimeException('transport ' . $this->secret);
  }

}
