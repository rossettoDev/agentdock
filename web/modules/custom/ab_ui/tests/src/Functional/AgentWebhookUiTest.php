<?php

declare(strict_types=1);

namespace Drupal\Tests\ab_ui\Functional;

use Drupal\ab_agent\Entity\Agent;
use Drupal\ab_core\Entity\Workspace;
use Drupal\Tests\BrowserTestBase;

/**
 * Verifies the webhook configuration screen and secret handling.
 *
 * @group ab_ui
 */
class AgentWebhookUiTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ab_core',
    'ab_event',
    'ab_board',
    'ab_agent',
    'ab_communication',
    'ab_ui',
  ];

  /**
   * Tests webhook configuration workflow.
   */
  public function testWebhookConfiguration(): void {
    $ada = $this->drupalCreateUser();
    $this->drupalLogin($ada);

    // Create workspace and agent.
    $this->drupalGet('workspaces/add');
    $this->submitForm([
      'name' => 'Test Workspace',
      'timezone' => 'America/Sao_Paulo',
    ], 'Criar workspace');

    $workspace = $this->workspaceByName('Test Workspace');
    $this->assertInstanceOf(Workspace::class, $workspace);

    $this->drupalGet('agents/add');
    $this->submitForm([
      'name' => 'WebhookBot',
      'concurrency_limit' => '1',
      'enabled' => TRUE,
    ], 'Criar agente');

    $agent = $this->agentByName('WebhookBot');
    $this->assertInstanceOf(Agent::class, $agent);

    // Initially, webhook should not be configured.
    $this->drupalGet('agents/' . $agent->uuid());
    $this->assertSession()->pageTextContains('WebhookBot');
    
    // Verify other forms are present to ensure page loads correctly.
    $this->assertSession()->fieldExists('name'); // Edit form should be present.
    
    // Webhook form should show configuration prompt.
    // The intro text is inside a paragraph tag in the form.
    $this->assertSession()->pageTextMatches('/Configure um webhook/');

    // Configure webhook with auto-generated secret.
    $this->submitForm([
      'webhook_url' => 'https://example.com/webhook',
      'webhook_enabled' => TRUE,
    ], 'Criar webhook');

    $this->assertSession()->pageTextContains('Webhook configurado. Novo segredo:');
    $this->assertSession()->pageTextContains('Copie o segredo agora. Ele não será exibido novamente.');

    // Extract the secret from the page.
    $secret = $this->extractSecret();
    $this->assertNotEmpty($secret);
    $this->assertGreaterThanOrEqual(32, strlen($secret));

    // Reload page - secret should be masked.
    $this->drupalGet('agents/' . $agent->uuid());
    $this->assertSession()->pageTextContains('https://example.com/webhook');
    $this->assertSession()->pageTextNotContains($secret);
    $this->assertSession()->pageTextContains('Status:');
    $this->assertSession()->pageTextContains('Habilitado');

    // Verify secret is masked with first 8 chars visible.
    $maskedSecret = substr($secret, 0, 8) . str_repeat('*', strlen($secret) - 8);
    $this->assertSession()->pageTextContains($maskedSecret);

    // Disable webhook.
    $this->submitForm([
      'webhook_enabled' => FALSE,
    ], 'Salvar');
    $this->assertSession()->pageTextContains('Webhook atualizado.');

    $this->drupalGet('agents/' . $agent->uuid());
    $this->assertSession()->pageTextContains('Status:');
    $this->assertSession()->pageTextContains('Desabilitado');

    // Update URL.
    $this->submitForm([
      'webhook_url' => 'https://new-example.com/webhook',
      'webhook_enabled' => TRUE,
    ], 'Salvar');
    $this->assertSession()->pageTextContains('Webhook atualizado.');

    $this->drupalGet('agents/' . $agent->uuid());
    $this->assertSession()->pageTextContains('https://new-example.com/webhook');

    // Remove webhook.
    $this->submitForm([], 'Remover webhook');
    $this->assertSession()->pageTextContains('Webhook removido.');

    $this->drupalGet('agents/' . $agent->uuid());
    $this->assertSession()->pageTextContains('Configure um webhook para receber notificações');
    $this->assertSession()->pageTextNotContains('https://new-example.com/webhook');
  }

  /**
   * Tests webhook URL validation requires HTTPS.
   */
  public function testWebhookUrlValidation(): void {
    $ada = $this->drupalCreateUser();
    $this->drupalLogin($ada);

    $this->drupalGet('workspaces/add');
    $this->submitForm([
      'name' => 'Test Workspace',
      'timezone' => 'America/Sao_Paulo',
    ], 'Criar workspace');

    $this->drupalGet('agents/add');
    $this->submitForm([
      'name' => 'ValidationBot',
      'concurrency_limit' => '1',
      'enabled' => TRUE,
    ], 'Criar agente');

    $agent = $this->agentByName('ValidationBot');

    $this->drupalGet('agents/' . $agent->uuid());

    // Try to create webhook with HTTP (not HTTPS).
    $this->submitForm([
      'webhook_url' => 'http://example.com/webhook',
      'webhook_enabled' => TRUE,
    ], 'Criar webhook');

    $this->assertSession()->pageTextContains('A URL do webhook deve começar com https://');
  }

  /**
   * Tests custom webhook secret must be at least 32 characters.
   */
  public function testWebhookSecretValidation(): void {
    $ada = $this->drupalCreateUser();
    $this->drupalLogin($ada);

    $this->drupalGet('workspaces/add');
    $this->submitForm([
      'name' => 'Test Workspace',
      'timezone' => 'America/Sao_Paulo',
    ], 'Criar workspace');

    $this->drupalGet('agents/add');
    $this->submitForm([
      'name' => 'SecretBot',
      'concurrency_limit' => '1',
      'enabled' => TRUE,
    ], 'Criar agente');

    $agent = $this->agentByName('SecretBot');

    $this->drupalGet('agents/' . $agent->uuid());

    // Try to create webhook with short secret.
    $this->submitForm([
      'webhook_url' => 'https://example.com/webhook',
      'webhook_secret' => 'short',
      'webhook_enabled' => TRUE,
    ], 'Criar webhook');

    $this->assertSession()->pageTextContains('O segredo deve ter no mínimo 32 caracteres.');
  }

  /**
   * Tests webhook secret regeneration.
   */
  public function testWebhookSecretRegeneration(): void {
    $ada = $this->drupalCreateUser();
    $this->drupalLogin($ada);

    $this->drupalGet('workspaces/add');
    $this->submitForm([
      'name' => 'Test Workspace',
      'timezone' => 'America/Sao_Paulo',
    ], 'Criar workspace');

    $this->drupalGet('agents/add');
    $this->submitForm([
      'name' => 'RegenBot',
      'concurrency_limit' => '1',
      'enabled' => TRUE,
    ], 'Criar agente');

    $agent = $this->agentByName('RegenBot');

    // Create webhook.
    $this->drupalGet('agents/' . $agent->uuid());
    $this->submitForm([
      'webhook_url' => 'https://example.com/webhook',
      'webhook_enabled' => TRUE,
    ], 'Criar webhook');

    $firstSecret = $this->extractSecret();

    // Regenerate secret.
    $this->drupalGet('agents/' . $agent->uuid());
    $this->submitForm([
      'regenerate_secret' => TRUE,
    ], 'Salvar');

    $this->assertSession()->pageTextContains('Webhook configurado. Novo segredo:');
    $secondSecret = $this->extractSecret();

    // Secrets should be different.
    $this->assertNotEquals($firstSecret, $secondSecret);
  }

  /**
   * Extracts the webhook secret from the status message.
   */
  private function extractSecret(): string {
    $content = $this->getSession()->getPage()->getContent();
    // Match base64-like strings after "Novo segredo: ".
    $matched = preg_match('/Novo segredo: ([A-Za-z0-9+\/=_-]{32,})/', $content, $found);
    $this->assertSame(1, $matched, 'Secret not found in page content');
    return $found[1];
  }

  /**
   * Loads the workspace stored with the given name.
   */
  private function workspaceByName(string $name): ?Workspace {
    $storage = $this->container->get('entity_type.manager')->getStorage('ab_workspace');
    $loaded = $storage->loadByProperties(['name' => $name]);
    if ($loaded === []) {
      return NULL;
    }
    $workspace = reset($loaded);
    return $workspace instanceof Workspace ? $workspace : NULL;
  }

  /**
   * Loads the agent stored with the given name.
   */
  private function agentByName(string $name): ?Agent {
    $storage = $this->container->get('entity_type.manager')->getStorage('ab_agent');
    $loaded = $storage->loadByProperties(['name' => $name]);
    if ($loaded === []) {
      return NULL;
    }
    $agent = reset($loaded);
    return $agent instanceof Agent ? $agent : NULL;
  }

}
