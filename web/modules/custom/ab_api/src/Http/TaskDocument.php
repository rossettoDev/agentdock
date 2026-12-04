<?php

declare(strict_types=1);

namespace Drupal\ab_api\Http;

use Drupal\ab_board\Entity\Board;
use Drupal\ab_board\Entity\Task;
use Drupal\ab_core\Entity\Workspace;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Shapes domain records into the public JSON contract.
 *
 * Internal numeric ids stay out of the document. The lease secret is
 * never selected. active_execution is only a live running/waiting
 * execution with a valid lease; last_execution carries history.
 */
final class TaskDocument {

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Builds a workspace document.
   *
   * @return array<string, mixed>
   *   The public workspace.
   */
  public function workspace(Workspace $workspace): array {
    return [
      'id' => (string) $workspace->uuid(),
      'name' => (string) $workspace->label(),
      'timezone' => (string) $workspace->get('timezone')->getString(),
    ];
  }

  /**
   * Builds a board document.
   *
   * @return array<string, mixed>
   *   The public board.
   */
  public function board(Board $board): array {
    $archived = (int) $board->get('archived')->getString() === 1;
    return [
      'id' => (string) $board->uuid(),
      'workspace_id' => $this->uuidOf('ab_workspace', (int) $board->get('workspace')->getString()),
      'name' => (string) $board->label(),
      'description' => (string) $board->get('description')->getString(),
      'archived' => $archived,
    ];
  }

  /**
   * Builds a task document.
   *
   * @return array<string, mixed>
   *   The public task.
   */
  public function task(Task $task): array {
    return $this->shape(
      (string) $task->uuid(),
      (int) $task->get('workspace')->getString(),
      (int) $task->get('board')->getString(),
      (string) $task->label(),
      (string) $task->get('description')->getString(),
      (string) $task->get('acceptance_criteria')->getString(),
      (string) $task->get('status')->getString(),
      (string) $task->get('priority')->getString(),
      (int) $task->get('human_owner')->getString(),
      (int) $task->get('assigned_agent')->getString(),
      $task->get('due_at')->getString(),
      (int) $task->get('position')->getString(),
      (int) $task->get('version')->getString(),
      (int) $task->get('active_execution')->getString(),
      (int) $task->id(),
    );
  }

  /**
   * Builds a task document from values already read with the cursor.
   *
   * @param array<string, mixed> $row
   *   Task columns captured in the snapshot statement.
   *
   * @return array<string, mixed>
   *   The public task.
   */
  public function captured(array $row): array {
    return $this->shape(
      (string) $row['uuid'],
      (int) $row['workspace'],
      (int) $row['board'],
      (string) ($row['title'] ?? ''),
      (string) ($row['description'] ?? ''),
      (string) ($row['acceptance_criteria'] ?? ''),
      (string) ($row['status'] ?? ''),
      (string) ($row['priority'] ?? ''),
      (int) ($row['human_owner'] ?? 0),
      (int) ($row['assigned_agent'] ?? 0),
      $row['due_at'] ?? NULL,
      (int) ($row['position'] ?? 0),
      (int) ($row['version'] ?? 0),
      (int) ($row['active_execution'] ?? 0),
      0,
      is_string($row['uuid'] ?? NULL) ? (string) $row['uuid'] : '',
    );
  }

  /**
   * Formats a UTC timestamp for the contract.
   */
  public function time(mixed $value): ?string {
    if ($value === NULL || $value === '' || $value === FALSE) {
      return NULL;
    }
    $stamp = (int) $value;
    if ($stamp <= 0) {
      return NULL;
    }
    return gmdate('Y-m-d\TH:i:s\Z', $stamp);
  }

  /**
   * Assembles the public task fields with live vs historical execution.
   *
   * @return array<string, mixed>
   *   The public task.
   */
  private function shape(
    string $uuid,
    int $workspaceId,
    int $boardId,
    string $title,
    string $description,
    string $acceptance,
    string $status,
    string $priority,
    int $owner,
    int $agent,
    mixed $dueAt,
    int $position,
    int $version,
    int $executionId,
    int $taskId = 0,
    string $taskUuid = '',
  ): array {
    $live = $this->isLiveExecution($executionId);
    $lastId = $executionId > 0 ? $executionId : $this->latestExecutionId($taskId, $taskUuid !== '' ? $taskUuid : $uuid);
    return [
      'id' => $uuid,
      'workspace_id' => $this->uuidOf('ab_workspace', $workspaceId),
      'board_id' => $this->uuidOf('ab_board', $boardId),
      'title' => $title,
      'description' => $description,
      'acceptance_criteria' => $acceptance,
      'status' => $status,
      'priority' => $priority,
      'human_owner' => $owner > 0 ? $this->uuidOf('users', $owner, 'uid') : NULL,
      'assigned_agent' => $live && $agent > 0 ? $this->uuidOf('ab_agent', $agent) : NULL,
      'due_at' => $this->time($dueAt),
      'position' => $position,
      'version' => $version,
      'active_execution' => $live ? $this->uuidOf('ab_execution', $executionId) : NULL,
      'last_execution' => $lastId > 0 ? $this->uuidOf('ab_execution', $lastId) : NULL,
      'thread_id' => $taskId > 0 ? $this->threadUuid($taskId) : $this->threadUuidFor($uuid),
    ];
  }

  /**
   * Whether the stored pointer is a live execution with a valid lease.
   */
  private function isLiveExecution(int $executionId): bool {
    if ($executionId <= 0) {
      return FALSE;
    }
    $now = $this->time->getRequestTime();
    $row = $this->database->query(
      "SELECT e.status, l.expires_at FROM {ab_execution} e LEFT JOIN {ab_execution_lease} l ON l.execution_id = e.id AND l.task_id = e.task WHERE e.id = :id",
      [':id' => $executionId],
    )->fetchAssoc();
    if (!is_array($row)) {
      return FALSE;
    }
    if (!in_array((string) $row['status'], ['running', 'waiting_input'], TRUE)) {
      return FALSE;
    }
    if ($row['expires_at'] === NULL || $row['expires_at'] === '') {
      return FALSE;
    }
    return (int) $row['expires_at'] > $now;
  }

  /**
   * Finds the newest execution for a task when the pointer is empty.
   */
  private function latestExecutionId(int $taskId, string $taskUuid): int {
    if ($taskId > 0) {
      $id = $this->database->query(
        'SELECT id FROM {ab_execution} WHERE task = :task ORDER BY id DESC',
        [':task' => $taskId],
      )->fetchField();
      return $id === FALSE ? 0 : (int) $id;
    }
    if (preg_match('/^[0-9a-f-]{36}$/', $taskUuid) !== 1) {
      return 0;
    }
    $id = $this->database->query(
      'SELECT e.id FROM {ab_execution} e INNER JOIN {ab_task} t ON t.id = e.task WHERE t.uuid = :task ORDER BY e.id DESC',
      [':task' => $taskUuid],
    )->fetchField();
    return $id === FALSE ? 0 : (int) $id;
  }

  /**
   * Returns the task thread, or NULL before the first message.
   */
  private function threadUuid(int $taskId): ?string {
    if ($taskId <= 0) {
      return NULL;
    }
    $uuid = $this->database->query(
      'SELECT uuid FROM {ab_thread} WHERE task_id = :task',
      [':task' => $taskId],
    )->fetchField();
    return is_string($uuid) && $uuid !== '' ? $uuid : NULL;
  }

  /**
   * Returns the thread of a task identified by its public UUID.
   */
  private function threadUuidFor(string $taskUuid): ?string {
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $taskUuid) !== 1) {
      return NULL;
    }
    $uuid = $this->database->query(
      'SELECT thread.uuid FROM {ab_thread} thread INNER JOIN {ab_task} task ON task.id = thread.task_id WHERE task.uuid = :task',
      [':task' => $taskUuid],
    )->fetchField();
    return is_string($uuid) && $uuid !== '' ? $uuid : NULL;
  }

  /**
   * Resolves a public UUID from an internal id.
   */
  private function uuidOf(string $table, int $id, string $key = 'id'): ?string {
    $tables = ['ab_workspace', 'ab_board', 'ab_agent', 'ab_execution', 'users'];
    if ($id <= 0 || !in_array($table, $tables, TRUE) || !in_array($key, ['id', 'uid'], TRUE)) {
      return NULL;
    }
    $uuid = $this->database->query(
      'SELECT uuid FROM {' . $table . '} WHERE ' . $key . ' = :id',
      [':id' => $id],
    )->fetchField();
    return is_string($uuid) && $uuid !== '' ? $uuid : NULL;
  }

}
