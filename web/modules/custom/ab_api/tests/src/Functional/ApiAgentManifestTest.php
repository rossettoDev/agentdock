<?php

declare(strict_types=1);

namespace Drupal\Tests\ab_api\Functional;

use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\ab_agent\AgentManager;
use Drupal\ab_agent\AgentTokenManager;
use Drupal\ab_agent\AgentTokenScope;
use Drupal\ab_core\WorkspaceCreator;
use Drupal\Tests\BrowserTestBase;
use Symfony\Component\BrowserKit\Response;

/**
 * Proves the agent manifest reports the guide and missing scopes.
 *
 * @group ab_api
 */
class ApiAgentManifestTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ab_api'];

  /**
   * A narrow token sees the gap. The read does not grant a scope.
   */
  public function testManifestReportsGuideAndMissingScopes(): void {
    $owner = $this->drupalCreateUser();
    $this->container->get('current_user')->setAccount($owner);
    $workspace = $this->container->get(WorkspaceCreator::class)->create($owner, 'Casa guia', 'America/Sao_Paulo');
    $other = $this->container->get(WorkspaceCreator::class)->create($owner, 'Outro guia', 'America/Sao_Paulo');
    $agent = $this->container->get(AgentManager::class)->create($workspace, 'Guia', '', '', TRUE, 1);
    $narrow = $this->container->get(AgentTokenManager::class)->issue($agent, [
      AgentTokenScope::TASKS_READ,
    ]);
    $full = $this->container->get(AgentTokenManager::class)->issue($agent, AgentTokenScope::all());

    $prefix = '/api/agent-board/v1';
    $ws = (string) $workspace->uuid();
    $path = $prefix . '/workspaces/' . $ws . '/agent-manifest';

    $anonymous = $this->call('GET', $path);
    $this->assertProblem($anonymous, 401, 'invalid_credential');

    $foreign = $this->call('GET', $prefix . '/workspaces/' . $other->uuid() . '/agent-manifest', [
      'HTTP_AUTHORIZATION' => 'Bearer ' . $narrow->token,
    ]);
    $this->assertProblem($foreign, 404, 'not_found');

    $gap = $this->json('GET', $path, [
      'HTTP_AUTHORIZATION' => 'Bearer ' . $narrow->token,
    ]);
    $this->assertSame(200, $gap['status']);
    $this->assertSame('1.4.0', $gap['body']['api_version'] ?? NULL);
    $this->assertSame('1.1.0', $gap['body']['adapter_min_version'] ?? NULL);
    $this->assertSame(['tasks:read'], $gap['body']['token_scopes'] ?? NULL);
    $this->assertContains('documents:read', $gap['body']['missing_scopes'] ?? []);
    $this->assertContains('documents:write', $gap['body']['missing_scopes'] ?? []);
    $this->assertContains('memory:read', $gap['body']['missing_scopes'] ?? []);
    $guide = $gap['body']['guide_markdown'] ?? '';
    $this->assertIsString($guide);
    $this->assertStringContainsString('get_document', $guide);
    $this->assertStringContainsString('documents:read', $guide);
    $this->assertStringNotContainsString($narrow->token, json_encode($gap['body'], JSON_THROW_ON_ERROR));

    $ready = $this->json('GET', $path, [
      'HTTP_AUTHORIZATION' => 'Bearer ' . $full->token,
    ]);
    $this->assertSame(200, $ready['status']);
    $this->assertSame([], $ready['body']['missing_scopes'] ?? NULL);
    $this->assertSame(AgentTokenScope::all(), $ready['body']['required_scopes'] ?? NULL);

    $again = $this->container->get(AgentTokenManager::class)->load($narrow->publicId);
    $this->assertNotNull($again);
    $this->assertSame('tasks:read', $again->scopes);
  }

  /**
   * Sends one API request and decodes JSON.
   *
   * @param string $method
   *   HTTP method.
   * @param string $path
   *   Path under the site.
   * @param array<string, string> $server
   *   Server headers.
   *
   * @return array{status: int, body: array<string, mixed>}
   *   Status and decoded body.
   */
  private function json(string $method, string $path, array $server = []): array {
    $response = $this->call($method, $path, $server);
    $decoded = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($decoded);
    return [
      'status' => $response->getStatusCode(),
      'body' => $decoded,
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
   */
  private function call(string $method, string $path, array $server = []): Response {
    $server += [
      'HTTP_X_REQUEST_ID' => '11111111-1111-4111-8111-111111111111',
    ];
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $client = $driver->getClient();
    $client->request($method, $this->buildUrl($path), [], [], $server);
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
