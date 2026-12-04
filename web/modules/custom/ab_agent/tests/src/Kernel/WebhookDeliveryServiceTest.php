<?php

declare(strict_types=1);

namespace Drupal\Tests\ab_agent\Kernel;

use Drupal\ab_agent\Entity\Agent;
use Drupal\ab_agent\WebhookDeliveryService;
use Drupal\ab_board\Entity\Board;
use Drupal\ab_board\Entity\Task;
use Drupal\ab_core\Authorization\ActorContext;
use Drupal\ab_core\Entity\Workspace;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests WebhookDeliveryService mention detection and delivery.
 *
 * @group ab_agent
 */
class WebhookDeliveryServiceTest extends KernelTestBase {

  use ProphecyTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'datetime',
    'options',
    'ab_core',
    'ab_board',
    'ab_agent',
    'ab_event',
    'ab_communication',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('ab_workspace');
    $this->installEntitySchema('ab_board');
    $this->installEntitySchema('ab_task');
    $this->installEntitySchema('ab_agent');
    $this->installSchema('ab_agent', [
      'ab_agent_board_grant',
      'ab_agent_token',
      'ab_execution_lease',
    ]);
    $this->installSchema('ab_event', ['ab_event']);
  }

  /**
   * Tests text mention parsing detects @handle in message body.
   */
  public function testTextMentionParsing(): void {
    $owner = $this->owner();
    $workspace = Workspace::create([
      'name' => 'Test Workspace',
      'timezone' => 'America/Sao_Paulo',
      'owner' => $owner->id(),
    ]);
    $workspace->save();

    $agent = Agent::create([
      'workspace' => $workspace->id(),
      'name' => 'TestBot',
      'enabled' => TRUE,
      'concurrency_limit' => 1,
      'webhook_url' => 'https://example.com/webhook',
      'webhook_secret' => 'test-secret-' . bin2hex(random_bytes(16)),
      'webhook_enabled' => TRUE,
    ]);
    $agent->save();

    $board = Board::create([
      'workspace' => $workspace->id(),
      'name' => 'Test Board',
    ]);
    $board->save();

    // Grant write permission to the agent.
    $this->container->get('database')->insert('ab_agent_board_grant')
      ->fields([
        'workspace' => $workspace->id(),
        'agent_id' => $agent->id(),
        'board_id' => $board->id(),
        'permissions' => 'write',
      ])
      ->execute();

    $mock = new MockHandler([new Response(200)]);
    $handlerStack = HandlerStack::create($mock);
    $httpClient = new Client(['handler' => $handlerStack]);

    // Replace the HTTP client with the mock.
    $this->container->set('http_client', $httpClient);

    $service = $this->container->get(WebhookDeliveryService::class);

    $actor = new ActorContext(
      ActorContext::TYPE_HUMAN,
      (string) $owner->id(),
      (string) $workspace->uuid(),
      []
    );

    // Test message with @TestBot mention.
    $service->deliverMentions(
      $actor,
      (int) $workspace->id(),
      (string) $workspace->uuid(),
      (int) $board->id(),
      (string) $board->uuid(),
      $board->label(),
      0,
      '',
      NULL,
      NULL,
      'thread-uuid-123',
      'message-uuid-456',
      'comment',
      'Hey @TestBot, can you help with this?',
      NULL,
      time(),
      []
    );

    // The mock should have been called once.
    $this->assertCount(0, $mock);
  }

  /**
   * Tests loop prevention: agent doesn't get webhook for own message.
   */
  public function testLoopPrevention(): void {
    $owner = $this->owner();
    $workspace = Workspace::create([
      'name' => 'Test Workspace',
      'timezone' => 'America/Sao_Paulo',
      'owner' => $owner->id(),
    ]);
    $workspace->save();

    $agent = Agent::create([
      'workspace' => $workspace->id(),
      'name' => 'SelfMentioner',
      'enabled' => TRUE,
      'concurrency_limit' => 1,
      'webhook_url' => 'https://example.com/webhook',
      'webhook_secret' => 'test-secret-' . bin2hex(random_bytes(16)),
      'webhook_enabled' => TRUE,
    ]);
    $agent->save();

    $board = Board::create([
      'workspace' => $workspace->id(),
      'name' => 'Test Board',
    ]);
    $board->save();

    $this->container->get('database')->insert('ab_agent_board_grant')
      ->fields([
        'workspace' => $workspace->id(),
        'agent_id' => $agent->id(),
        'board_id' => $board->id(),
        'permissions' => 'write',
      ])
      ->execute();

    $mock = new MockHandler([new Response(200)]);
    $handlerStack = HandlerStack::create($mock);
    $httpClient = new Client(['handler' => $handlerStack]);
    $this->container->set('http_client', $httpClient);

    $service = $this->container->get(WebhookDeliveryService::class);

    // Actor is the agent itself.
    $actor = new ActorContext(
      ActorContext::TYPE_AGENT,
      (string) $agent->uuid(),
      (string) $workspace->uuid(),
      []
    );

    // Message mentions the agent via structured mention.
    $service->deliverMentions(
      $actor,
      (int) $workspace->id(),
      (string) $workspace->uuid(),
      (int) $board->id(),
      (string) $board->uuid(),
      $board->label(),
      0,
      '',
      NULL,
      NULL,
      'thread-uuid-123',
      'message-uuid-456',
      'comment',
      'I am mentioning @SelfMentioner',
      NULL,
      time(),
      [
        [
          'type' => ActorContext::TYPE_AGENT,
          'id' => (string) $agent->id(),
        ],
      ]
    );

    // The mock should NOT have been called (loop prevention).
    $this->assertCount(1, $mock);
  }

  /**
   * Tests webhook not delivered when agent has no board grant.
   */
  public function testNoDeliveryWithoutGrant(): void {
    $owner = $this->owner();
    $workspace = Workspace::create([
      'name' => 'Test Workspace',
      'timezone' => 'America/Sao_Paulo',
      'owner' => $owner->id(),
    ]);
    $workspace->save();

    $agent = Agent::create([
      'workspace' => $workspace->id(),
      'name' => 'NoGrantBot',
      'enabled' => TRUE,
      'concurrency_limit' => 1,
      'webhook_url' => 'https://example.com/webhook',
      'webhook_secret' => 'test-secret-' . bin2hex(random_bytes(16)),
      'webhook_enabled' => TRUE,
    ]);
    $agent->save();

    $board = Board::create([
      'workspace' => $workspace->id(),
      'name' => 'Test Board',
    ]);
    $board->save();

    // No grant added!

    $mock = new MockHandler([new Response(200)]);
    $handlerStack = HandlerStack::create($mock);
    $httpClient = new Client(['handler' => $handlerStack]);
    $this->container->set('http_client', $httpClient);

    $service = $this->container->get(WebhookDeliveryService::class);

    $actor = new ActorContext(
      ActorContext::TYPE_HUMAN,
      (string) $owner->id(),
      (string) $workspace->uuid(),
      []
    );

    $service->deliverMentions(
      $actor,
      (int) $workspace->id(),
      (string) $workspace->uuid(),
      (int) $board->id(),
      (string) $board->uuid(),
      $board->label(),
      0,
      '',
      NULL,
      NULL,
      'thread-uuid-123',
      'message-uuid-456',
      'comment',
      '@NoGrantBot please help',
      NULL,
      time(),
      []
    );

    // No delivery should happen.
    $this->assertCount(1, $mock);
  }

  /**
   * Tests UUID-only mentions without numeric ID duplication.
   */
  public function testMentionsUseUuidsOnly(): void {
    $owner = $this->owner();
    $workspace = Workspace::create([
      'name' => 'Test Workspace',
      'timezone' => 'America/Sao_Paulo',
      'owner' => $owner->id(),
    ]);
    $workspace->save();

    $agent = Agent::create([
      'workspace' => $workspace->id(),
      'name' => 'UuidBot',
      'enabled' => TRUE,
      'concurrency_limit' => 1,
      'webhook_url' => 'https://example.com/webhook',
      'webhook_secret' => 'test-secret-' . bin2hex(random_bytes(16)),
      'webhook_enabled' => TRUE,
    ]);
    $agent->save();

    $board = Board::create([
      'workspace' => $workspace->id(),
      'name' => 'Test Board',
    ]);
    $board->save();

    $this->container->get('database')->insert('ab_agent_board_grant')
      ->fields([
        'workspace' => $workspace->id(),
        'agent_id' => $agent->id(),
        'board_id' => $board->id(),
        'permissions' => 'write',
      ])
      ->execute();

    $capturedBody = '';
    $mock = new MockHandler([
      function ($request) use (&$capturedBody) {
        $capturedBody = (string) $request->getBody();
        return new Response(200);
      },
    ]);
    $handlerStack = HandlerStack::create($mock);
    $httpClient = new Client(['handler' => $handlerStack]);
    $this->container->set('http_client', $httpClient);

    $service = $this->container->get(WebhookDeliveryService::class);

    $actor = new ActorContext(
      ActorContext::TYPE_HUMAN,
      (string) $owner->id(),
      (string) $workspace->uuid(),
      []
    );

    $service->deliverMentions(
      $actor,
      (int) $workspace->id(),
      (string) $workspace->uuid(),
      (int) $board->id(),
      (string) $board->uuid(),
      $board->label(),
      0,
      '',
      NULL,
      NULL,
      'thread-uuid-123',
      'message-uuid-456',
      'comment',
      'Hey @UuidBot, can you help?',
      NULL,
      time(),
      []
    );

    $payload = json_decode($capturedBody, TRUE);
    $this->assertIsArray($payload);
    $this->assertArrayHasKey('mentions', $payload);

    $mentions = $payload['mentions'];
    $this->assertCount(1, $mentions, 'Should have exactly one mention (no duplicates)');

    $mention = $mentions[0];
    $this->assertSame(ActorContext::TYPE_AGENT, $mention['type']);
    $this->assertSame((string) $agent->uuid(), $mention['id'], 'Mention should use UUID, not numeric ID');

    $agentUuid = (string) $agent->uuid();
    $this->assertMatchesRegularExpression(
      '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
      $mention['id'],
      'Mention ID should be a valid UUID'
    );
  }

  /**
   * Tests self-mention loop prevention via text @handle.
   */
  public function testTextMentionLoopPrevention(): void {
    $owner = $this->owner();
    $workspace = Workspace::create([
      'name' => 'Test Workspace',
      'timezone' => 'America/Sao_Paulo',
      'owner' => $owner->id(),
    ]);
    $workspace->save();

    $agent = Agent::create([
      'workspace' => $workspace->id(),
      'name' => 'LoopBot',
      'enabled' => TRUE,
      'concurrency_limit' => 1,
      'webhook_url' => 'https://example.com/webhook',
      'webhook_secret' => 'test-secret-' . bin2hex(random_bytes(16)),
      'webhook_enabled' => TRUE,
    ]);
    $agent->save();

    $board = Board::create([
      'workspace' => $workspace->id(),
      'name' => 'Test Board',
    ]);
    $board->save();

    $this->container->get('database')->insert('ab_agent_board_grant')
      ->fields([
        'workspace' => $workspace->id(),
        'agent_id' => $agent->id(),
        'board_id' => $board->id(),
        'permissions' => 'write',
      ])
      ->execute();

    $mock = new MockHandler([new Response(200)]);
    $handlerStack = HandlerStack::create($mock);
    $httpClient = new Client(['handler' => $handlerStack]);
    $this->container->set('http_client', $httpClient);

    $service = $this->container->get(WebhookDeliveryService::class);

    $actor = new ActorContext(
      ActorContext::TYPE_AGENT,
      (string) $agent->uuid(),
      (string) $workspace->uuid(),
      []
    );

    $service->deliverMentions(
      $actor,
      (int) $workspace->id(),
      (string) $workspace->uuid(),
      (int) $board->id(),
      (string) $board->uuid(),
      $board->label(),
      0,
      '',
      NULL,
      NULL,
      'thread-uuid-123',
      'message-uuid-456',
      'comment',
      'I am @LoopBot replying to myself',
      NULL,
      time(),
      []
    );

    $this->assertCount(1, $mock, 'Self-mention via text @handle should not deliver webhook');
  }

  /**
   * Tests webhook payload includes author metadata.
   */
  public function testWebhookPayloadIncludesAuthor(): void {
    $owner = $this->owner();
    $workspace = Workspace::create([
      'name' => 'Test Workspace',
      'timezone' => 'America/Sao_Paulo',
      'owner' => $owner->id(),
    ]);
    $workspace->save();

    $agent = Agent::create([
      'workspace' => $workspace->id(),
      'name' => 'RecipientBot',
      'enabled' => TRUE,
      'concurrency_limit' => 1,
      'webhook_url' => 'https://example.com/webhook',
      'webhook_secret' => 'test-secret-' . bin2hex(random_bytes(16)),
      'webhook_enabled' => TRUE,
    ]);
    $agent->save();

    $board = Board::create([
      'workspace' => $workspace->id(),
      'name' => 'Test Board',
    ]);
    $board->save();

    $this->container->get('database')->insert('ab_agent_board_grant')
      ->fields([
        'workspace' => $workspace->id(),
        'agent_id' => $agent->id(),
        'board_id' => $board->id(),
        'permissions' => 'write',
      ])
      ->execute();

    $capturedBody = '';
    $mock = new MockHandler([
      function ($request) use (&$capturedBody) {
        $capturedBody = (string) $request->getBody();
        return new Response(200);
      },
    ]);
    $handlerStack = HandlerStack::create($mock);
    $httpClient = new Client(['handler' => $handlerStack]);
    $this->container->set('http_client', $httpClient);

    $service = $this->container->get(WebhookDeliveryService::class);

    $user = $this->container->get('entity_type.manager')
      ->getStorage('user')
      ->create([
        'name' => 'test_human',
        'mail' => 'test@example.com',
        'status' => 1,
      ]);
    $user->save();

    $actor = new ActorContext(
      ActorContext::TYPE_HUMAN,
      (string) $user->id(),
      (string) $workspace->uuid(),
      []
    );

    $service->deliverMentions(
      $actor,
      (int) $workspace->id(),
      (string) $workspace->uuid(),
      (int) $board->id(),
      (string) $board->uuid(),
      $board->label(),
      0,
      '',
      NULL,
      NULL,
      'thread-uuid-123',
      'message-uuid-456',
      'comment',
      '@RecipientBot please help',
      NULL,
      time(),
      []
    );

    $payload = json_decode($capturedBody, TRUE);
    $this->assertIsArray($payload);
    $this->assertArrayHasKey('message', $payload);
    $this->assertArrayHasKey('author', $payload['message']);

    $author = $payload['message']['author'];
    $this->assertSame(ActorContext::TYPE_HUMAN, $author['type']);
    $this->assertSame((string) $user->uuid(), $author['id']);
    $this->assertSame('test_human', $author['name']);
  }

  /**
   * Tests HMAC signature format is correct (Stripe-style).
   */
  public function testHmacSignatureFormat(): void {
    $owner = $this->owner();
    $workspace = Workspace::create([
      'name' => 'Test Workspace',
      'timezone' => 'America/Sao_Paulo',
      'owner' => $owner->id(),
    ]);
    $workspace->save();

    $secret = 'test-secret-' . bin2hex(random_bytes(16));
    $agent = Agent::create([
      'workspace' => $workspace->id(),
      'name' => 'SigBot',
      'enabled' => TRUE,
      'concurrency_limit' => 1,
      'webhook_url' => 'https://example.com/webhook',
      'webhook_secret' => $secret,
      'webhook_enabled' => TRUE,
    ]);
    $agent->save();

    $board = Board::create([
      'workspace' => $workspace->id(),
      'name' => 'Test Board',
    ]);
    $board->save();

    $this->container->get('database')->insert('ab_agent_board_grant')
      ->fields([
        'workspace' => $workspace->id(),
        'agent_id' => $agent->id(),
        'board_id' => $board->id(),
        'permissions' => 'write',
      ])
      ->execute();

    $capturedHeaders = [];
    $capturedBody = '';
    $mock = new MockHandler([
      function ($request) use (&$capturedHeaders, &$capturedBody) {
        $capturedHeaders = $request->getHeaders();
        $capturedBody = (string) $request->getBody();
        return new Response(200);
      },
    ]);
    $handlerStack = HandlerStack::create($mock);
    $httpClient = new Client(['handler' => $handlerStack]);
    $this->container->set('http_client', $httpClient);

    $service = $this->container->get(WebhookDeliveryService::class);

    $actor = new ActorContext(
      ActorContext::TYPE_HUMAN,
      (string) $owner->id(),
      (string) $workspace->uuid(),
      []
    );

    $timestamp = time();
    $service->deliverMentions(
      $actor,
      (int) $workspace->id(),
      (string) $workspace->uuid(),
      (int) $board->id(),
      (string) $board->uuid(),
      $board->label(),
      0,
      '',
      NULL,
      NULL,
      'thread-uuid-123',
      'message-uuid-456',
      'comment',
      '@SigBot test',
      NULL,
      $timestamp,
      []
    );

    // Verify signature header format: t=<timestamp>,v1=<hmac>.
    $this->assertArrayHasKey('X-AgentDock-Signature', $capturedHeaders);
    $signature = $capturedHeaders['X-AgentDock-Signature'][0];
    $this->assertMatchesRegularExpression('/^t=\d+,v1=[a-f0-9]{64}$/', $signature);

    // Verify HMAC is correct.
    [$tPart, $v1Part] = explode(',', $signature);
    [, $t] = explode('=', $tPart);
    [, $hmac] = explode('=', $v1Part);

    $expectedHmac = hash_hmac('sha256', $t . '.' . $capturedBody, $secret);
    $this->assertEquals($expectedHmac, $hmac);
  }


  /**
   * Creates and returns an active owner account.
   */
  private function owner(): User {
    $user = User::create([
      'name' => 'webhook_owner_' . uniqid(),
      'mail' => uniqid() . '@example.com',
      'status' => 1,
    ]);
    $user->save();
    return $user;
  }

}
