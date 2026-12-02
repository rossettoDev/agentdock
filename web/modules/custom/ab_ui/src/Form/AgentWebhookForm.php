<?php

declare(strict_types=1);

namespace Drupal\ab_ui\Form;

use Drupal\ab_agent\AgentRepository;
use Drupal\ab_agent\Entity\Agent;
use Drupal\ab_core\Authorization\MembershipScope;
use Drupal\ab_core\Authorization\ScopedOperationDeniedException;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Authorization\WorkspacePermission;
use Drupal\ab_core\Entity\Workspace;
use Drupal\ab_ui\WorkspaceContext;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configures webhook notifications for one agent.
 *
 * The webhook secret is generated or provided by the user, then stored
 * in the database. After saving, it is never shown in full again (like
 * API tokens). URL and enabled flag can be updated independently.
 */
final class AgentWebhookForm extends FormBase {

  public function __construct(
    private readonly AgentRepository $repository,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly WorkspaceContext $context,
    private readonly MembershipScope $scope,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ab_ui_agent_webhook';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $agent_uuid = '') {
    $agent = $this->repository->loadAccessibleByUuid($agent_uuid);
    if (!$agent instanceof Agent) {
      return $form;
    }
    $workspace = $this->entityTypeManager->getStorage('ab_workspace')->load($agent->get('workspace')->getString());
    if (!$workspace instanceof Workspace) {
      return $form;
    }
    $this->assertManage($workspace);

    $form['#id'] = 'ab-ui-agent-webhook-' . $agent_uuid;
    $form['agent_uuid'] = [
      '#type' => 'hidden',
      '#value' => $agent_uuid,
    ];

    $webhookUrl = $agent->get('webhook_url')->getString();
    $webhookSecret = $agent->get('webhook_secret')->getString();
    $webhookEnabled = (int) $agent->get('webhook_enabled')->getString() === 1;

    $hasWebhook = $webhookUrl !== '' && $webhookSecret !== '';

    if ($hasWebhook) {
      $form['status'] = [
        '#type' => 'item',
        '#markup' => '<p><strong>' . $this->t('Status:') . '</strong> ' .
          ($webhookEnabled ? $this->t('Habilitado') : $this->t('Desabilitado')) . '</p>' .
          '<p><strong>' . $this->t('URL:') . '</strong> ' . htmlspecialchars($webhookUrl, ENT_QUOTES, 'UTF-8') . '</p>' .
          '<p><strong>' . $this->t('Segredo:') . '</strong> ' . $this->maskSecret($webhookSecret) . '</p>',
      ];

      $form['webhook_enabled'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Webhook habilitado'),
        '#description' => $this->t('Quando habilitado, o agente recebe notificações HTTP quando mencionado em mensagens.'),
        '#default_value' => $webhookEnabled,
      ];

      $form['webhook_url'] = [
        '#type' => 'url',
        '#title' => $this->t('URL do webhook (HTTPS)'),
        '#description' => $this->t('URL de destino para notificações. Deve começar com https://.'),
        '#maxlength' => 2048,
        '#required' => FALSE,
        '#default_value' => $webhookUrl,
      ];

      $form['regenerate'] = [
        '#type' => 'details',
        '#title' => $this->t('Regenerar segredo'),
        '#open' => FALSE,
      ];

      $form['regenerate']['regenerate_secret'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Gerar novo segredo'),
        '#description' => $this->t('Marque esta opção para gerar um novo segredo. Isso invalidará o segredo anterior.'),
        '#default_value' => FALSE,
      ];

      $form['regenerate']['new_secret'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Ou forneça um novo segredo'),
        '#description' => $this->t('Deixe em branco para gerar automaticamente. Mínimo 32 caracteres.'),
        '#maxlength' => 255,
        '#states' => [
          'visible' => [
            ':input[name="regenerate_secret"]' => ['checked' => TRUE],
          ],
        ],
      ];

      $form['actions'] = ['#type' => 'actions'];
      $form['actions']['submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Salvar'),
      ];
      $form['actions']['disable'] = [
        '#type' => 'submit',
        '#value' => $this->t('Remover webhook'),
        '#submit' => ['::removeWebhook'],
        '#button_type' => 'danger',
      ];
    }
    else {
      $form['intro'] = [
        '#markup' => '<p>' . $this->t('Configure um webhook para receber notificações HTTP quando este agente for mencionado em mensagens.') . '</p>',
      ];

      $form['webhook_url'] = [
        '#type' => 'url',
        '#title' => $this->t('URL do webhook (HTTPS)'),
        '#description' => $this->t('URL de destino para notificações. Deve começar com https://.'),
        '#maxlength' => 2048,
        '#required' => TRUE,
      ];

      $form['webhook_secret'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Segredo do webhook'),
        '#description' => $this->t('Deixe em branco para gerar automaticamente. Mínimo 32 caracteres se fornecido.'),
        '#maxlength' => 255,
      ];

      $form['webhook_enabled'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Habilitar webhook imediatamente'),
        '#default_value' => TRUE,
      ];

      $form['actions'] = ['#type' => 'actions'];
      $form['actions']['submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Criar webhook'),
      ];
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $url = trim((string) $form_state->getValue('webhook_url'));
    if ($url !== '' && !str_starts_with($url, 'https://')) {
      $form_state->setErrorByName('webhook_url', $this->t('A URL do webhook deve começar com https://.'));
    }

    if ($form_state->getValue('regenerate_secret')) {
      $newSecret = trim((string) $form_state->getValue('new_secret'));
      if ($newSecret !== '' && strlen($newSecret) < 32) {
        $form_state->setErrorByName('new_secret', $this->t('O segredo deve ter no mínimo 32 caracteres.'));
      }
    }
    else {
      $secret = trim((string) $form_state->getValue('webhook_secret'));
      if ($secret !== '' && strlen($secret) < 32) {
        $form_state->setErrorByName('webhook_secret', $this->t('O segredo deve ter no mínimo 32 caracteres.'));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $agent = $this->repository->loadAccessibleByUuid((string) $form_state->getValue('agent_uuid'));
    if (!$agent instanceof Agent) {
      $this->messenger()->addError($this->t('O registro não foi encontrado.'));
      return;
    }

    $workspace = $this->entityTypeManager->getStorage('ab_workspace')->load($agent->get('workspace')->getString());
    if (!$workspace instanceof Workspace) {
      $this->messenger()->addError($this->t('O registro não foi encontrado.'));
      return;
    }

    try {
      $this->assertManage($workspace);
    }
    catch (ScopedResourceNotFoundException | ScopedOperationDeniedException) {
      $this->messenger()->addError($this->t('Operação não permitida.'));
      return;
    }

    $url = trim((string) $form_state->getValue('webhook_url'));
    $enabled = (int) $form_state->getValue('webhook_enabled') === 1;

    $existingSecret = $agent->get('webhook_secret')->getString();
    $regenerate = (int) $form_state->getValue('regenerate_secret') === 1;

    if ($regenerate || $existingSecret === '') {
      $newSecret = trim((string) $form_state->getValue('new_secret'));
      if ($newSecret === '') {
        $newSecret = Crypt::randomBytesBase64(32);
      }
      $secret = $newSecret;
      $secretRegenerated = TRUE;
    }
    else {
      $providedSecret = trim((string) $form_state->getValue('webhook_secret'));
      if ($providedSecret !== '') {
        $secret = $providedSecret;
        $secretRegenerated = TRUE;
      }
      else {
        $secret = $existingSecret;
        $secretRegenerated = FALSE;
      }
    }

    $transaction = $this->database->startTransaction();
    try {
      $agent->set('webhook_url', $url);
      $agent->set('webhook_secret', $secret);
      $agent->set('webhook_enabled', $enabled);
      $agent->save();

      if ($secretRegenerated) {
        $this->messenger()->addStatus($this->t('Webhook configurado. Novo segredo: @secret', ['@secret' => $secret]));
        $this->messenger()->addWarning($this->t('Copie o segredo agora. Ele não será exibido novamente.'));
      }
      else {
        $this->messenger()->addStatus($this->t('Webhook atualizado.'));
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      $this->messenger()->addError($this->t('Erro ao salvar: @error', ['@error' => $exception->getMessage()]));
      return;
    }

    $form_state->setRedirect('ab_ui.agent_view', ['uuid' => $agent->uuid()]);
  }

  /**
   * Removes webhook configuration.
   */
  public function removeWebhook(array &$form, FormStateInterface $form_state) {
    $agent = $this->repository->loadAccessibleByUuid((string) $form_state->getValue('agent_uuid'));
    if (!$agent instanceof Agent) {
      $this->messenger()->addError($this->t('O registro não foi encontrado.'));
      return;
    }

    $workspace = $this->entityTypeManager->getStorage('ab_workspace')->load($agent->get('workspace')->getString());
    if (!$workspace instanceof Workspace) {
      $this->messenger()->addError($this->t('O registro não foi encontrado.'));
      return;
    }

    try {
      $this->assertManage($workspace);
    }
    catch (ScopedResourceNotFoundException | ScopedOperationDeniedException) {
      $this->messenger()->addError($this->t('Operação não permitida.'));
      return;
    }

    $transaction = $this->database->startTransaction();
    try {
      $agent->set('webhook_url', '');
      $agent->set('webhook_secret', '');
      $agent->set('webhook_enabled', FALSE);
      $agent->save();

      $this->messenger()->addStatus($this->t('Webhook removido.'));
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      $this->messenger()->addError($this->t('Erro ao remover: @error', ['@error' => $exception->getMessage()]));
      return;
    }

    $form_state->setRedirect('ab_ui.agent_view', ['uuid' => $agent->uuid()]);
  }

  /**
   * Masks a secret for display, showing only the first 8 characters.
   */
  private function maskSecret(string $secret): string {
    if (strlen($secret) <= 8) {
      return str_repeat('*', strlen($secret));
    }
    return substr($secret, 0, 8) . str_repeat('*', strlen($secret) - 8);
  }

  /**
   * Requires permission to manage agents in the workspace.
   */
  private function assertManage(Workspace $workspace): void {
    $allowed = $this->scope->allows(
      $this->currentUser(),
      $workspace,
      WorkspacePermission::MANAGE_AGENTS,
    );
    if (!$allowed) {
      throw new ScopedOperationDeniedException('The agent cannot be changed.');
    }
  }

}
