<?php

declare(strict_types=1);

namespace Drupal\ab_memory;

use Drupal\ab_board\Entity\Board;
use Drupal\ab_board\Entity\Task;
use Drupal\ab_core\Authorization\ActorContext;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Entity\Workspace;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Turns one event or one submitted delivery into published memory.
 *
 * Deduplication runs before the insert. The same text, or the same origin,
 * returns the entry already stored. createDraft publishes immediately.
 */
final class MemoryCapture {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly MemoryRepository $repository,
    private readonly MemoryAccessPolicy $access,
    private readonly MemoryService $memory,
  ) {}

  /**
   * Publishes a submitted delivery, or returns the entry already stored.
   *
   * @throws \Drupal\ab_core\Authorization\ScopedResourceNotFoundException
   * @throws \InvalidArgumentException
   *   The execution is not a submitted delivery with a summary.
   */
  public function captureExecution(ActorContext $actor, string $executionUuid): MemoryCaptureResult {
    $this->assertUuid($executionUuid);
    $workspace = $this->repository->workspace($actor->workspaceId);
    $row = $this->execution($workspace, $executionUuid);
    if ((string) $row['status'] !== 'submitted') {
      throw new \InvalidArgumentException('Only a submitted delivery can be captured.');
    }
    $summary = $this->normalize((string) $row['result_summary']);
    $title = $this->title((string) $row['task_title']);
    $board = $this->board($workspace, (string) $row['board_uuid']);
    $this->access->assertCanCreate($actor, $board);
    return $this->store(
      $actor,
      $workspace,
      $board,
      $title,
      $summary,
      (string) $row['task_uuid'],
      'execution',
      $executionUuid,
    );
  }

  /**
   * Publishes one workspace event, or returns the entry already stored.
   *
   * @throws \Drupal\ab_core\Authorization\ScopedResourceNotFoundException
   */
  public function captureEvent(ActorContext $actor, string $eventUuid): MemoryCaptureResult {
    $this->assertUuid($eventUuid);
    $workspace = $this->repository->workspace($actor->workspaceId);
    $event = $this->event($workspace, $eventUuid);
    $task = $this->task($workspace, (string) $event['resource_id']);
    $board = NULL;
    $taskUuid = NULL;
    $sourceType = 'manual';
    $sourceId = NULL;
    if ($task instanceof Task) {
      $loaded = $task->get('board')->entity;
      $board = $loaded instanceof Board ? $loaded : NULL;
      $taskUuid = (string) $task->uuid();
      $sourceType = 'task';
      $sourceId = $taskUuid;
      $title = $this->title((string) $task->get('title')->value);
    }
    else {
      $title = $this->title('Evento ' . (string) $event['type']);
    }
    $this->access->assertCanCreate($actor, $board);
    return $this->store(
      $actor,
      $workspace,
      $board,
      $title,
      $this->eventMarkdown($event, $task),
      $taskUuid,
      $sourceType,
      $sourceId,
    );
  }

  /**
   * Inserts the candidate or returns the duplicate already in the workspace.
   */
  private function store(
    ActorContext $actor,
    Workspace $workspace,
    ?Board $board,
    string $title,
    string $markdown,
    ?string $taskUuid,
    string $sourceType,
    ?string $sourceId,
  ): MemoryCaptureResult {
    $existing = $this->duplicate($workspace, $board, $markdown, $sourceType, $sourceId);
    if ($existing !== NULL) {
      return new MemoryCaptureResult($this->memory->get($actor, $existing), FALSE);
    }
    $input = [
      'title' => $title,
      'content_markdown' => $markdown,
      'kind' => 'lesson',
      'source_type' => $sourceType,
    ];
    if ($board instanceof Board) {
      $input['board_id'] = (string) $board->uuid();
    }
    if ($taskUuid !== NULL) {
      $input['task_id'] = $taskUuid;
    }
    if ($sourceId !== NULL) {
      $input['source_id'] = $sourceId;
    }
    return new MemoryCaptureResult($this->memory->createDraft($actor, $input), TRUE);
  }

  /**
   * Finds an entry with the same origin or the same normalized text.
   */
  private function duplicate(
    Workspace $workspace,
    ?Board $board,
    string $markdown,
    string $sourceType,
    ?string $sourceId,
  ): ?string {
    $bySource = $this->bySource($workspace, $board, $sourceType, $sourceId);
    if ($bySource !== NULL) {
      return $bySource;
    }
    $query = $this->database->select('ab_memory_entry', 'e');
    $query->join('ab_memory_revision', 'r', 'r.id = e.current_revision_id');
    $query->fields('e', ['uuid']);
    $query->condition('e.workspace', (int) $workspace->id());
    $query->condition('r.content_hash', hash('sha256', $markdown));
    $this->sameBoard($query, $board);
    $query->orderBy('e.id');
    $query->range(0, 1);
    $uuid = $query->execute()->fetchField();
    return $uuid === FALSE ? NULL : (string) $uuid;
  }

  /**
   * Finds an entry already captured from this origin.
   */
  private function bySource(
    Workspace $workspace,
    ?Board $board,
    string $sourceType,
    ?string $sourceId,
  ): ?string {
    if ($sourceId === NULL) {
      return NULL;
    }
    $query = $this->database->select('ab_memory_source', 's');
    $query->join('ab_memory_entry', 'e', 'e.id = s.entry_id');
    $query->fields('e', ['uuid']);
    $query->condition('e.workspace', (int) $workspace->id());
    $query->condition('s.source_type', $sourceType);
    $query->condition('s.source_id', $sourceId);
    $this->sameBoard($query, $board);
    $query->orderBy('e.id');
    $query->range(0, 1);
    $uuid = $query->execute()->fetchField();
    return $uuid === FALSE ? NULL : (string) $uuid;
  }

  /**
   * Limits a duplicate lookup to the board of the candidate.
   */
  private function sameBoard(SelectInterface $query, ?Board $board): void {
    if ($board instanceof Board) {
      $query->condition('e.board_id', (int) $board->id());
      return;
    }
    $query->isNull('e.board_id');
  }

  /**
   * Loads a submitted or other execution inside the workspace.
   *
   * @return array<string, string>
   *   Execution, task and board identifiers.
   */
  private function execution(Workspace $workspace, string $executionUuid): array {
    $query = $this->database->select('ab_execution', 'e');
    $query->join('ab_task', 't', 't.id = e.task');
    $query->join('ab_board', 'b', 'b.id = t.board');
    $query->join('ab_workspace', 'w', 'w.id = e.workspace');
    $query->fields('e', ['status', 'result_summary']);
    $query->addField('t', 'uuid', 'task_uuid');
    $query->addField('t', 'title', 'task_title');
    $query->addField('b', 'uuid', 'board_uuid');
    $query->condition('e.uuid', $executionUuid);
    $query->condition('w.uuid', (string) $workspace->uuid());
    $query->range(0, 1);
    $row = $query->execute()->fetchAssoc();
    if ($row === FALSE) {
      throw new ScopedResourceNotFoundException();
    }
    return $row;
  }

  /**
   * Loads one event inside the workspace.
   *
   * @return array<string, mixed>
   *   Event row.
   */
  private function event(Workspace $workspace, string $eventUuid): array {
    $row = $this->database->select('ab_event', 'e')
      ->fields('e', ['event_id', 'type', 'resource_id', 'payload'])
      ->condition('event_id', $eventUuid)
      ->condition('workspace_id', (string) $workspace->uuid())
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if ($row === FALSE) {
      throw new ScopedResourceNotFoundException();
    }
    return $row;
  }

  /**
   * Builds the markdown stored for one event.
   *
   * @param array<string, mixed> $event
   *   Event row.
   * @param \Drupal\ab_board\Entity\Task|null $task
   *   Task when the event resource is one.
   */
  private function eventMarkdown(array $event, ?Task $task): string {
    $lines = [
      'evento: ' . (string) $event['event_id'],
      'tipo: ' . (string) $event['type'],
      'recurso: ' . (string) $event['resource_id'],
    ];
    if ($task instanceof Task) {
      $lines[] = 'tarefa: ' . trim((string) $task->get('title')->value);
    }
    $payload = json_decode((string) $event['payload'], TRUE);
    if (is_array($payload)) {
      ksort($payload);
      foreach ($payload as $key => $value) {
        if (!is_string($key) || $this->sensitive($key)) {
          continue;
        }
        $lines[] = $key . ': ' . $this->scalar($value);
      }
    }
    return $this->normalize(implode("\n", $lines));
  }

  /**
   * Renders a payload value as one line.
   */
  private function scalar(mixed $value): string {
    if (is_string($value) || is_int($value) || is_float($value)) {
      return (string) $value;
    }
    if (is_bool($value)) {
      return $value ? 'true' : 'false';
    }
    if ($value === NULL) {
      return '';
    }
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
  }

  /**
   * Skips payload keys that must not become memory text.
   */
  private function sensitive(string $key): bool {
    return in_array(strtolower($key), [
      'authorization',
      'lease_token',
      'password',
      'secret',
      'token',
    ], TRUE);
  }

  /**
   * Loads a task in the workspace when the event resource is one.
   */
  private function task(Workspace $workspace, string $uuid): ?Task {
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid) !== 1) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('ab_task');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uuid', $uuid)
      ->condition('workspace', (int) $workspace->id())
      ->range(0, 1)
      ->execute();
    $task = $ids === [] ? NULL : $storage->load(reset($ids));
    return $task instanceof Task ? $task : NULL;
  }

  /**
   * Loads a board in the workspace.
   */
  private function board(Workspace $workspace, string $uuid): Board {
    $storage = $this->entityTypeManager->getStorage('ab_board');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uuid', $uuid)
      ->range(0, 1)
      ->execute();
    $board = $ids === [] ? NULL : $storage->load(reset($ids));
    if (!$board instanceof Board || (string) $board->get('workspace')->getString() !== (string) $workspace->id()) {
      throw new ScopedResourceNotFoundException();
    }
    return $board;
  }

  /**
   * Normalizes markdown the same way the revision hash does.
   */
  private function normalize(string $value): string {
    $markdown = trim(str_replace(["\r\n", "\r"], "\n", $value));
    if ($markdown === '' || strlen($markdown) > MemoryService::CONTENT_MAX) {
      throw new \InvalidArgumentException('Memory content is invalid.');
    }
    return $markdown;
  }

  /**
   * Normalizes a title.
   */
  private function title(string $value): string {
    $title = trim(str_replace(["\r\n", "\r"], "\n", $value));
    if ($title === '' || strlen($title) > MemoryService::TITLE_MAX) {
      throw new \InvalidArgumentException('Memory title is invalid.');
    }
    return $title;
  }

  /**
   * Rejects a value that is not a lowercase UUID.
   */
  private function assertUuid(string $value): void {
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) !== 1) {
      throw new \InvalidArgumentException('Origin id must be a lowercase UUID.');
    }
  }

}
