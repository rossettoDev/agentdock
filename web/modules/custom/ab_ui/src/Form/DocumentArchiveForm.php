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

/**
 * Archives a published document. Agents never see this form.
 */
final class DocumentArchiveForm extends FormBase {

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
    return 'ab_ui_document_archive';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $board_uuid = '', string $document_uuid = '') {
    $board = $this->boards->loadAccessibleByUuid($board_uuid);
    if (!$board instanceof Board) {
      $form['#access'] = FALSE;
      return $form;
    }
    $workspace = $this->entityTypeManager->getStorage('ab_workspace')->load($board->get('workspace')->getString());
    if (!$workspace instanceof Workspace) {
      $form['#access'] = FALSE;
      return $form;
    }
    try {
      $record = $this->documents->get($this->actors->create($workspace), $document_uuid);
    }
    catch (ScopedResourceNotFoundException | ScopedOperationDeniedException) {
      $form['#access'] = FALSE;
      return $form;
    }
    if ($record->status !== 'published' || $record->boardUuid !== (string) $board->uuid()) {
      $form['#access'] = FALSE;
      return $form;
    }
    $form['board_uuid'] = [
      '#type' => 'hidden',
      '#value' => $board_uuid,
    ];
    $form['document_uuid'] = [
      '#type' => 'hidden',
      '#value' => $record->uuid,
    ];
    $form['version'] = [
      '#type' => 'hidden',
      '#value' => (string) $record->version,
    ];
    $form['archive'] = [
      '#type' => 'submit',
      '#value' => $this->t('Arquivar'),
      '#attributes' => ['class' => ['ab-button', 'ab-button--secondary']],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $board = $this->boards->loadAccessibleByUuid((string) $form_state->getValue('board_uuid'));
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
      $archived = $this->documents->archive(
        $this->actors->create($workspace),
        (string) $form_state->getValue('document_uuid'),
        (int) $form_state->getValue('version'),
      );
    }
    catch (DocumentVersionConflictException) {
      $this->messenger()->addError($this->t('O documento foi alterado. Recarregue e tente de novo.'));
      return;
    }
    catch (DocumentRejectedException | \InvalidArgumentException) {
      $this->messenger()->addError($this->t('Não foi possível arquivar o documento.'));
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
    $this->messenger()->addStatus($this->t('Documento arquivado.'));
    $form_state->setRedirect('ab_ui.board_doc', [
      'uuid' => $board->uuid(),
      'document' => $archived->uuid,
    ]);
  }

}
