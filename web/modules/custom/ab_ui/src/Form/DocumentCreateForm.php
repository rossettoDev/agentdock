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
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Cache\CacheableMetadata;

/**
 * Publishes an architecture document on a board.
 */
final class DocumentCreateForm extends FormBase {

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
    return 'ab_ui_document_create';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $uuid = '') {
    $board = $this->boards->loadAccessibleByUuid($uuid);
    if (!$board instanceof Board) {
      throw new CacheableNotFoundHttpException((new CacheableMetadata())->addCacheContexts(['user']));
    }
    $form['board_uuid'] = [
      '#type' => 'hidden',
      '#value' => $uuid,
    ];
    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Título'),
      '#required' => TRUE,
      '#maxlength' => 255,
    ];
    $form['slug'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Identificador'),
      '#description' => $this->t('Opcional. Se ficar vazio, nasce do título.'),
      '#required' => FALSE,
      '#maxlength' => 80,
    ];
    $form['content_markdown'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Conteúdo'),
      '#required' => TRUE,
      '#rows' => 16,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Publicar'),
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
    $slug = trim((string) $form_state->getValue('slug'));
    $input = [
      'title' => (string) $form_state->getValue('title'),
      'content_markdown' => (string) $form_state->getValue('content_markdown'),
      'board_id' => (string) $board->uuid(),
    ];
    if ($slug !== '') {
      $input['slug'] = $slug;
    }
    try {
      $created = $this->documents->create($this->actors->create($workspace), $input);
    }
    catch (DocumentRejectedException) {
      $this->messenger()->addError($this->t('Não foi possível publicar o documento.'));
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
    $this->messenger()->addStatus($this->t('Documento publicado.'));
    $form_state->setRedirect('ab_ui.board_doc', [
      'uuid' => $board->uuid(),
      'document' => $created->uuid,
    ]);
  }

}
