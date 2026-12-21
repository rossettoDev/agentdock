<?php

declare(strict_types=1);

namespace Drupal\ab_ui\Form;

use Drupal\ab_board\BoardRepository;
use Drupal\ab_board\Entity\Board;
use Drupal\ab_core\Authorization\HumanActorContextFactory;
use Drupal\ab_core\Authorization\ScopedOperationDeniedException;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Entity\Workspace;
use Drupal\ab_document\DocumentRejectedException;
use Drupal\ab_document\DocumentService;
use Drupal\ab_document\DocumentVersionConflictException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Cache\CacheableMetadata;

/**
 * Appends a revision to a published architecture document.
 */
final class DocumentEditForm extends FormBase {

  public function __construct(
    private readonly BoardRepository $boards,
    private readonly DocumentService $documents,
    private readonly HumanActorContextFactory $actors,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ab_ui_document_edit';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $uuid = '', string $document = '') {
    $board = $this->boards->loadAccessibleByUuid($uuid);
    if (!$board instanceof Board) {
      throw new CacheableNotFoundHttpException((new CacheableMetadata())->addCacheContexts(['user']));
    }
    $workspace = $this->entityTypeManager->getStorage('ab_workspace')->load($board->get('workspace')->getString());
    if (!$workspace instanceof Workspace) {
      throw new CacheableNotFoundHttpException((new CacheableMetadata())->addCacheContexts(['user']));
    }
    try {
      $record = $this->documents->get($this->actors->create($workspace), $document);
    }
    catch (ScopedResourceNotFoundException) {
      throw new CacheableNotFoundHttpException((new CacheableMetadata())->addCacheContexts(['user']));
    }
    if ($record->boardUuid !== (string) $board->uuid() || $record->status !== 'published') {
      throw new CacheableNotFoundHttpException((new CacheableMetadata())->addCacheContexts(['user']));
    }
    $form['board_uuid'] = [
      '#type' => 'hidden',
      '#value' => $uuid,
    ];
    $form['document_uuid'] = [
      '#type' => 'hidden',
      '#value' => $record->uuid,
    ];
    $form['version'] = [
      '#type' => 'hidden',
      '#value' => (string) $record->version,
    ];
    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Título'),
      '#required' => TRUE,
      '#maxlength' => 255,
      '#default_value' => $record->title,
    ];
    $form['slug'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Identificador'),
      '#required' => TRUE,
      '#maxlength' => 80,
      '#default_value' => $record->slug,
    ];
    $form['content_markdown'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Conteúdo'),
      '#required' => TRUE,
      '#rows' => 16,
      '#default_value' => $record->contentMarkdown,
    ];
    $form['change_reason'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Motivo'),
      '#required' => FALSE,
      '#maxlength' => 500,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Salvar revisão'),
      '#attributes' => ['class' => ['ab-button']],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $uuid = (string) $form_state->getValue('board_uuid');
    $board = $this->boards->loadAccessibleByUuid($uuid);
    if (!$board instanceof Board) {
      $this->messenger()->addError($this->t('O registro não foi encontrado.'));
      return;
    }
    $workspace = $this->entityTypeManager->getStorage('ab_workspace')->load($board->get('workspace')->getString());
    if (!$workspace instanceof Workspace) {
      $this->messenger()->addError($this->t('O registro não foi encontrado.'));
      return;
    }
    try {
      $revised = $this->documents->revise($this->actors->create($workspace), (string) $form_state->getValue('document_uuid'), [
        'title' => (string) $form_state->getValue('title'),
        'slug' => (string) $form_state->getValue('slug'),
        'content_markdown' => (string) $form_state->getValue('content_markdown'),
        'change_reason' => (string) $form_state->getValue('change_reason'),
      ], (int) $form_state->getValue('version'));
    }
    catch (DocumentVersionConflictException) {
      $this->messenger()->addError($this->t('O documento foi alterado. Recarregue e tente de novo.'));
      return;
    }
    catch (DocumentRejectedException) {
      $this->messenger()->addError($this->t('Não foi possível revisar o documento.'));
      return;
    }
    catch (ScopedResourceNotFoundException) {
      $this->messenger()->addError($this->t('O registro não foi encontrado.'));
      return;
    }
    catch (ScopedOperationDeniedException) {
      $this->messenger()->addError($this->t('Operação não permitida.'));
      return;
    }
    catch (\InvalidArgumentException) {
      $this->messenger()->addError($this->t('Revise o título, o identificador e o conteúdo.'));
      return;
    }
    $this->messenger()->addStatus($this->t('Revisão salva.'));
    $form_state->setRedirect('ab_ui.board_doc', [
      'uuid' => $board->uuid(),
      'document' => $revised->uuid,
    ]);
  }

}
