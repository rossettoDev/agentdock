<?php

declare(strict_types=1);

namespace Drupal\Tests\ab_api\Functional;

use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\ab_agent\AgentGrantManager;
use Drupal\ab_agent\AgentManager;
use Drupal\ab_agent\AgentTokenManager;
use Drupal\ab_agent\AgentTokenScope;
use Drupal\ab_board\BoardManager;
use Drupal\ab_board\TaskManager;
use Drupal\ab_core\WorkspaceCreator;
use Drupal\Tests\BrowserTestBase;
use Symfony\Component\BrowserKit\Response;

/**
 * Proves document HTTP routes and the explicit task list.
 *
 * @group ab_api
 */
class ApiDocumentTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ab_document', 'ab_api'];

  /**
   * Agents publish and link documents. Archive stays forbidden.
   */
  public function testDocumentApiAndTaskLinks(): void {
    $owner = $this->drupalCreateUser();
    $this->container->get('current_user')->setAccount($owner);
    $workspace = $this->container->get(WorkspaceCreator::class)->create($owner, 'Casa Docs', 'America/Sao_Paulo');
    $visible = $this->container->get(BoardManager::class)->create($workspace, 'Quadro docs');
    $hidden = $this->container->get(BoardManager::class)->create($workspace, 'Quadro oculto');
    $task = $this->container->get(TaskManager::class)->create($visible, ['title' => 'Ler a arquitetura']);
    $agent = $this->container->get(AgentManager::class)->create($workspace, 'DocReader', '', '', TRUE, 1);
    $this->container->get(AgentGrantManager::class)->grant($agent, $visible, ['read', 'write']);
    $writeToken = $this->container->get(AgentTokenManager::class)->issue($agent, [
      AgentTokenScope::DOCUMENTS_READ,
      AgentTokenScope::DOCUMENTS_WRITE,
      AgentTokenScope::TASKS_READ,
      AgentTokenScope::TASKS_WRITE,
    ]);
    $narrow = $this->container->get(AgentTokenManager::class)->issue($agent, [
      AgentTokenScope::TASKS_READ,
    ]);

    $prefix = '/api/agent-board/v1';
    $ws = (string) $workspace->uuid();
    $write = ['HTTP_AUTHORIZATION' => 'Bearer ' . $writeToken->token];
    $tasksOnly = ['HTTP_AUTHORIZATION' => 'Bearer ' . $narrow->token];

    $anonymous = $this->call('GET', $prefix . '/workspaces/' . $ws . '/documents', [], '', [
      'board' => (string) $visible->uuid(),
    ]);
    $this->assertProblem($anonymous, 401, 'invalid_credential');

    $denied = $this->call('GET', $prefix . '/workspaces/' . $ws . '/documents', $tasksOnly, '', [
      'board' => (string) $visible->uuid(),
    ]);
    $this->assertProblem($denied, 403, 'forbidden');

    $key = '11111111-1111-4111-8111-111111111301';
    $created = $this->json('POST', $prefix . '/workspaces/' . $ws . '/documents', $write + [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_IDEMPOTENCY_KEY' => $key,
    ], json_encode([
      'title' => 'Arquitetura',
      'content_markdown' => 'O quadro é a fronteira.',
      'board_id' => (string) $visible->uuid(),
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(201, $created['status']);
    $this->assertSame('published', $created['body']['data']['status']);
    $this->assertSame('arquitetura', $created['body']['data']['slug']);
    $documentId = $created['body']['data']['id'];
    $this->assertSame('"1"', $created['etag']);

    $hiddenCreate = $this->call('POST', $prefix . '/workspaces/' . $ws . '/documents', $write + [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_IDEMPOTENCY_KEY' => '22222222-2222-4222-8222-222222222301',
    ], json_encode([
      'title' => 'Oculto',
      'content_markdown' => 'Sem grant.',
      'board_id' => (string) $hidden->uuid(),
    ], JSON_THROW_ON_ERROR));
    $this->assertProblem($hiddenCreate, 404, 'not_found');

    $list = $this->json('GET', $prefix . '/workspaces/' . $ws . '/documents', $write, '', [
      'board' => (string) $visible->uuid(),
    ]);
    $this->assertSame(200, $list['status']);
    $this->assertSame([$documentId], array_column($list['body']['data'], 'id'));
    $this->assertArrayNotHasKey('content_markdown', $list['body']['data'][0]);

    $archive = $this->call('POST', $prefix . '/workspaces/' . $ws . '/documents/' . $documentId . '/archive', $write + [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_IDEMPOTENCY_KEY' => '33333333-3333-4333-8333-333333333301',
      'HTTP_IF_MATCH' => '"1"',
    ], json_encode(['version' => 1], JSON_THROW_ON_ERROR));
    $this->assertProblem($archive, 403, 'forbidden');

    $linked = $this->json('PATCH', $prefix . '/workspaces/' . $ws . '/tasks/' . $task->uuid(), $write + [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_IDEMPOTENCY_KEY' => '44444444-4444-4444-8444-444444444301',
      'HTTP_IF_MATCH' => '"1"',
    ], json_encode([
      'version' => 1,
      'document_ids' => [$documentId],
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(200, $linked['status']);
    $this->assertSame([$documentId], array_column($linked['body']['data']['documents'], 'id'));

    $kept = $this->json('PATCH', $prefix . '/workspaces/' . $ws . '/tasks/' . $task->uuid(), $write + [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_IDEMPOTENCY_KEY' => '55555555-5555-4555-8555-555555555301',
      'HTTP_IF_MATCH' => '"' . $linked['body']['data']['version'] . '"',
    ], json_encode([
      'version' => $linked['body']['data']['version'],
      'title' => 'Ler a arquitetura ainda',
    ], JSON_THROW_ON_ERROR));
    $this->assertSame([$documentId], array_column($kept['body']['data']['documents'], 'id'));

    $withoutScope = $this->json('GET', $prefix . '/workspaces/' . $ws . '/tasks/' . $task->uuid(), $tasksOnly);
    $this->assertSame(200, $withoutScope['status']);
    $this->assertArrayNotHasKey('documents', $withoutScope['body']['data']);

    $cleared = $this->json('PATCH', $prefix . '/workspaces/' . $ws . '/tasks/' . $task->uuid(), $write + [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_IDEMPOTENCY_KEY' => '66666666-6666-4666-8666-666666666301',
      'HTTP_IF_MATCH' => '"' . $kept['body']['data']['version'] . '"',
    ], json_encode([
      'version' => $kept['body']['data']['version'],
      'document_ids' => [],
    ], JSON_THROW_ON_ERROR));
    $this->assertSame([], $cleared['body']['data']['documents']);
  }

  /**
   * Sends one API request and decodes the JSON body.
   *
   * @param string $method
   *   HTTP method.
   * @param string $path
   *   Path under the site.
   * @param array<string, string> $server
   *   Server headers.
   * @param string $body
   *   Raw request body.
   * @param array<string, string> $query
   *   Query parameters.
   *
   * @return array{status: int, body: array<string, mixed>, etag: string}
   *   Status, decoded body and ETag.
   */
  private function json(string $method, string $path, array $server = [], string $body = '', array $query = []): array {
    $response = $this->call($method, $path, $server, $body, $query);
    $decoded = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($decoded);
    return [
      'status' => $response->getStatusCode(),
      'body' => $decoded,
      'etag' => (string) $response->getHeader('ETag'),
    ];
  }

  /**
   * Sends one API request through the HTTP kernel.
   *
   * @param string $method
   *   HTTP method.
   * @param string $path
   *   Path under the site.
   * @param array<string, string> $server
   *   Server headers.
   * @param string $body
   *   Raw request body.
   * @param array<string, string> $query
   *   Query parameters.
   */
  private function call(string $method, string $path, array $server = [], string $body = '', array $query = []): Response {
    $server += [
      'HTTP_X_REQUEST_ID' => '11111111-1111-4111-8111-111111111111',
    ];
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $client = $driver->getClient();
    $url = $this->buildUrl($path);
    if ($query !== []) {
      $url .= '?' . http_build_query($query);
    }
    $client->request($method, $url, [], [], $server, $body);
    $response = $client->getResponse();
    $this->assertInstanceOf(Response::class, $response);
    return $response;
  }

  /**
   * Asserts a problem response.
   */
  private function assertProblem(Response $response, int $status, string $code): void {
    $this->assertSame($status, $response->getStatusCode());
    $decoded = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($decoded);
    $this->assertSame($code, $decoded['code'] ?? NULL, (string) $response->getContent());
  }

}
