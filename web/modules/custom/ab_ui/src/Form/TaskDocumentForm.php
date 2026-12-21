<?php

declare(strict_types=1);

namespace Drupal\ab_ui\Form;

use Drupal\ab_board\Entity\Board;
use Drupal\ab_board\Entity\Task;
use Drupal\ab_board\TaskRepository;
use Drupal\ab_board\TaskVersionConflictException;
use Drupal\ab_core\Authorization\HumanActorContextFactory;
use Drupal\ab_core\Authorization\ScopedOperationDeniedException;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Entity\Workspace;
use Drupal\ab_document\DocumentRejectedException;
use Drupal\ab_document\DocumentService;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Adds and removes architecture documents linked to a task.
 */
final class TaskDocumentForm extends FormBase {

  public function __construct(
    private readonly TaskRepository $tasks,
    private readonly DocumentService $documents,
    private readonly HumanActorContextFactory $actors,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ab_ui_task_document';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $task_uuid = '') {
    $task = $this->tasks->loadAccessibleByUuid($task_uuid);
    if (!$task instanceof Task) {
      $form['#access'] = FALSE;
      return $form;
    }
    $workspace = $this->workspaceOf($task);
    $board = $this->boardOf($task);
    if (!$workspace instanceof Workspace || !$board instanceof Board) {
      $form['#access'] = FALSE;
      return $form;
    }
    try {
      $actor = $this->actors->create($workspace);
      $linked = $this->documents->summariesForTask($actor, (string) $task->uuid());
      $published = $this->documents->listBoard($actor, (string) $board->uuid());
    }
    catch (ScopedResourceNotFoundException | ScopedOperationDeniedException) {
      $form['#access'] = FALSE;
      return $form;
    }
    $form['task_uuid'] = [
      '#type' => 'hidden',
      '#value' => $task_uuid,
    ];
    $form['version'] = [
      '#type' => 'hidden',
      '#default_value' => $task->get('version')->getString(),
    ];
    $linkedIds = array_column($linked, 'id');
    $options = [];
    foreach ($published as $row) {
      if (!in_array($row['id'], $linkedIds, TRUE)) {
        $options[$row['id']] = $row['title'];
      }
    }
    if ($options !== []) {
      $form['document'] = [
        '#type' => 'select',
        '#title' => $this->t('Documento'),
        '#options' => $options,
        '#empty_option' => $this->t('- Selecione -'),
      ];
      $form['add'] = [
        '#type' => 'submit',
        '#value' => $this->t('Adicionar documento'),
        '#name' => 'add_document',
        '#attributes' => ['class' => ['ab-button']],
      ];
    }
    foreach ($linked as $item) {
      $form['remove_' . $item['id']] = [
        '#type' => 'submit',
        '#value' => $this->t('Remover @title', ['@title' => $item['title']]),
        '#name' => 'remove_' . $item['id'],
        '#document_uuid' => $item['id'],
        '#limit_validation_errors' => [
          ['task_uuid'],
          ['version'],
        ],
        '#attributes' => ['class' => ['ab-button', 'ab-button--secondary']],
      ];
    }
    if ($options === [] && $linked === []) {
      $form['empty'] = [
        '#markup' => '<p>' . $this->t('Nenhum documento neste quadro.') . '</p>',
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $trigger = $form_state->getTriggeringElement();
    if (is_array($trigger) && isset($trigger['#document_uuid'])) {
      return;
    }
    if ((string) $form_state->getValue('document') === '') {
      $form_state->setErrorByName('document', $this->t('Escolha um documento.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $task = $this->tasks->loadAccessibleByUuid((string) $form_state->getValue('task_uuid'));
    if (!$task instanceof Task) {
      $this->messenger()->addError($this->t('O registro não foi encontrado.'));
      return;
    }
    $workspace = $this->workspaceOf($task);
    if (!$workspace instanceof Workspace) {
      $this->messenger()->addError($this->t('O registro não foi encontrado.'));
      return;
    }
    $actor = $this->actors->create($workspace);
    try {
      $current = $this->documents->summariesForTask($actor, (string) $task->uuid());
    }
    catch (ScopedResourceNotFoundException | ScopedOperationDeniedException) {
      $this->messenger()->addError($this->t('Operação não permitida.'));
      return;
    }
    $ids = array_column($current, 'id');
    $trigger = $form_state->getTriggeringElement();
    $removing = is_array($trigger) && isset($trigger['#document_uuid']);
    if ($removing) {
      $remove = (string) $trigger['#document_uuid'];
      $ids = array_values(array_filter($ids, static fn (string $id): bool => $id !== $remove));
    }
    else {
      $ids[] = (string) $form_state->getValue('document');
    }
    try {
      $this->documents->replaceTaskDocuments($actor, $task, $ids, (int) $form_state->getValue('version'));
    }
    catch (TaskVersionConflictException) {
      $this->messenger()->addError($this->t('A tarefa foi alterada. Recarregue e tente de novo.'));
      return;
    }
    catch (DocumentRejectedException | \InvalidArgumentException) {
      $this->messenger()->addError($this->t('Não foi possível atualizar os documentos da tarefa.'));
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
    $this->messenger()->addStatus($removing
      ? $this->t('Documento removido da tarefa.')
      : $this->t('Documento adicionado à tarefa.'));
    $form_state->setRedirect('ab_ui.task_view', ['uuid' => $task->uuid()]);
  }

  /**
   * Loads the workspace stored on a task.
   */
  private function workspaceOf(Task $task): ?Workspace {
    $workspace = $this->entityTypeManager->getStorage('ab_workspace')->load($task->get('workspace')->getString());
    return $workspace instanceof Workspace ? $workspace : NULL;
  }

  /**
   * Loads the board stored on a task.
   */
  private function boardOf(Task $task): ?Board {
    $board = $this->entityTypeManager->getStorage('ab_board')->load($task->get('board')->getString());
    return $board instanceof Board ? $board : NULL;
  }

}
