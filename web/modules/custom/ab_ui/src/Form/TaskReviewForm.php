<?php

declare(strict_types=1);

namespace Drupal\ab_ui\Form;

use Drupal\ab_agent\TaskReview;
use Drupal\ab_agent\TaskReviewRejectedException;
use Drupal\ab_board\Entity\Board;
use Drupal\ab_board\Entity\Task;
use Drupal\ab_board\TaskRepository;
use Drupal\ab_board\TaskVersionConflictException;
use Drupal\ab_core\Authorization\MembershipScope;
use Drupal\ab_core\Authorization\ScopedOperationDeniedException;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Authorization\WorkspacePermission;
use Drupal\ab_core\Entity\Workspace;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\BaseFormIdInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Human approval, rejection and cancellation for one delivery.
 *
 * The version is the one rendered for this editor. The agent does not
 * get these buttons. Attachments and checklists stay out. The board
 * only offers approval: dropping a card on Concluída submits that
 * button, and rejection still needs a reason on the task page.
 *
 * Each card gets its own form id. Drupal rebuilds a POST against every
 * form that shares an id, and one shared id would approve whichever
 * card was built first.
 */
final class TaskReviewForm extends FormBase implements BaseFormIdInterface {

  /**
   * Task this instance edits. Empty until the board binds a card.
   */
  private string $taskUuid = '';

  public function __construct(
    private readonly TaskReview $reviews,
    private readonly TaskRepository $repository,
    private readonly MembershipScope $scope,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Binds this instance to one task before the form id is chosen.
   */
  public function setTaskUuid(string $uuid): void {
    $this->taskUuid = $uuid;
  }

  /**
   * {@inheritdoc}
   */
  public function getBaseFormId() {
    return 'ab_ui_task_review';
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    if ($this->taskUuid === '') {
      return 'ab_ui_task_review';
    }
    return 'ab_ui_task_review_' . str_replace('-', '', $this->taskUuid);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $task_uuid = '', string $return_to = '') {
    $task = $this->repository->loadAccessibleByUuid($task_uuid);
    if (!$task instanceof Task) {
      return $form;
    }
    $status = $task->get('status')->getString();
    $workspace = $this->workspaceOf($task);
    $can_review = $workspace instanceof Workspace && $this->scope->allows(
      $this->currentUser(),
      $workspace,
      WorkspacePermission::REVIEW,
    );
    $can_write = $workspace instanceof Workspace && $this->scope->allows(
      $this->currentUser(),
      $workspace,
      WorkspacePermission::WRITE,
    );
    $on_board = $return_to === 'board';
    $form['#id'] = 'ab-ui-task-review-' . $task_uuid;
    $form['task_uuid'] = [
      '#type' => 'hidden',
      '#value' => $task_uuid,
    ];
    if ($on_board) {
      $form['return_to'] = [
        '#type' => 'hidden',
        '#value' => 'board',
      ];
    }
    $form['version'] = [
      '#type' => 'hidden',
      '#default_value' => $task->get('version')->getString(),
    ];
    $form['actions'] = ['#type' => 'actions'];
    if ($status === 'in_review' && $can_review) {
      $form['actions']['approve'] = [
        '#type' => 'submit',
        '#value' => $this->t('Aprovar'),
        '#name' => 'review_approve',
        '#review_op' => 'approve',
        '#attributes' => ['class' => ['ab-button']],
      ];
      if (!$on_board) {
        $form['reason'] = [
          '#type' => 'textfield',
          '#title' => $this->t('Motivo'),
          '#maxlength' => 500,
        ];
        $form['actions']['reject'] = [
          '#type' => 'submit',
          '#value' => $this->t('Rejeitar'),
          '#name' => 'review_reject',
          '#review_op' => 'reject',
          '#attributes' => ['class' => ['ab-button']],
        ];
      }
    }
    $can_cancel = in_array($status, ['in_progress', 'in_review'], TRUE) && $can_write;
    if (!$on_board && $can_cancel) {
      $form['actions']['cancel'] = [
        '#type' => 'submit',
        '#value' => $this->t('Cancelar execução'),
        '#name' => 'review_cancel',
        '#review_op' => 'cancel',
        '#attributes' => ['class' => ['ab-button']],
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    if ($this->operation($form_state) !== 'reject') {
      return;
    }
    $reason = trim((string) $form_state->getValue('reason'));
    if ($reason === '') {
      $form_state->setErrorByName('reason', $this->t('Informe o motivo.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $uuid = (string) $form_state->getValue('task_uuid');
    $version = (int) $form_state->getValue('version');
    $operation = $this->operation($form_state);
    try {
      if ($operation === 'approve') {
        $this->reviews->approve($uuid, $version);
        $this->messenger()->addStatus($this->t('Tarefa aprovada.'));
      }
      elseif ($operation === 'reject') {
        $this->reviews->reject($uuid, $version, (string) $form_state->getValue('reason'));
        $this->messenger()->addStatus($this->t('Tarefa rejeitada.'));
      }
      elseif ($operation === 'cancel') {
        $this->reviews->cancel($uuid, $version);
        $this->messenger()->addStatus($this->t('Execução cancelada.'));
      }
    }
    catch (TaskVersionConflictException) {
      $this->messenger()->addError($this->t('A tarefa foi alterada. Recarregue e tente de novo.'));
      return;
    }
    catch (TaskReviewRejectedException) {
      $this->messenger()->addError($this->t('Essa revisão não está disponível.'));
      return;
    }
    catch (\InvalidArgumentException) {
      $this->messenger()->addError($this->t('Informe o motivo.'));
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
    if ($form_state->getValue('return_to') === 'board') {
      $this->redirectToBoard($form_state, $uuid);
      return;
    }
    $form_state->setRedirect('ab_ui.task_view', ['uuid' => $uuid], [
      'query' => ['tab' => 'atividade'],
    ]);
  }

  /**
   * Sends the reviewer back to the board that owns the task.
   */
  private function redirectToBoard(FormStateInterface $form_state, string $uuid): void {
    $task = $this->repository->loadAccessibleByUuid($uuid);
    $board = NULL;
    if ($task instanceof Task) {
      $loaded = $this->entityTypeManager->getStorage('ab_board')->load($task->get('board')->getString());
      $board = $loaded instanceof Board ? $loaded : NULL;
    }
    if (!$board instanceof Board) {
      $form_state->setRedirect('ab_ui.task_view', ['uuid' => $uuid]);
      return;
    }
    $form_state->setRedirect('ab_ui.board_tasks', ['uuid' => $board->uuid()]);
  }

  /**
   * Returns the review operation chosen by the pressed button.
   */
  private function operation(FormStateInterface $form_state): string {
    $trigger = $form_state->getTriggeringElement();
    if (is_array($trigger) && isset($trigger['#review_op'])) {
      return (string) $trigger['#review_op'];
    }
    return '';
  }

  /**
   * Loads the workspace stored on the task.
   */
  private function workspaceOf(Task $task): ?Workspace {
    $workspace = $this->entityTypeManager->getStorage('ab_workspace')->load($task->get('workspace')->getString());
    return $workspace instanceof Workspace ? $workspace : NULL;
  }

}
