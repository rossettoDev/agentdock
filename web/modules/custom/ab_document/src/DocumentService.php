<?php

declare(strict_types=1);

namespace Drupal\ab_document;

use Drupal\ab_agent\AgentAccessDeniedException;
use Drupal\ab_board\Entity\Board;
use Drupal\ab_board\Entity\Task;
use Drupal\ab_board\TaskVersionConflictException;
use Drupal\ab_core\Authorization\ActorContext;
use Drupal\ab_core\Authorization\ScopedOperationDeniedException;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Authorization\WorkspacePermission;
use Drupal\ab_core\Entity\Workspace;
use Drupal\ab_event\EventDraft;
use Drupal\ab_event\EventStoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Creates and revises board documents with immutable revisions.
 *
 * Authorship comes from ActorContext. The task link list is explicit:
 * omitting it leaves the links alone, sending it replaces them.
 */
class DocumentService {

  public const TITLE_MAX = 255;

  public const SLUG_MAX = 80;

  public const CONTENT_MAX = 262144;

  public const CHANGE_REASON_MAX = 500;

  public const LINKS_MAX = 10;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EventStoreInterface $events,
    private readonly DocumentAccessPolicy $access,
    private readonly DocumentContentGuard $guard,
    private readonly TransliterationInterface $transliteration,
    private readonly UuidInterface $uuid,
    private readonly TimeInterface $time,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Creates a published document and its first revision.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Authenticated actor. The revision author comes from here.
   * @param array<string, mixed> $input
   *   Whitelisted fields. author_id and agent_id are refused.
   */
  public function create(ActorContext $actor, array $input): DocumentRecord {
    $this->refuseForgedIdentity($input);
    $title = $this->title($input['title'] ?? NULL);
    $markdown = $this->markdown($input['content_markdown'] ?? NULL);
    $changeReason = $this->changeReason($input['change_reason'] ?? NULL);
    $workspace = $this->workspaceOfActor($actor);
    $board = $this->requireBoard($workspace, $input['board_id'] ?? NULL);
    $explicit = array_key_exists('slug', $input) && $input['slug'] !== NULL && $input['slug'] !== '';
    $slug = $explicit ? $this->explicitSlug($input['slug']) : $this->slugFromTitle($title);
    $this->guard->assertSafe($title, $slug, $markdown, $changeReason);
    $this->access->assertCanCreate($actor, $board);

    $transaction = $this->database->startTransaction();
    try {
      $this->lockBoard((int) $board->id());
      if ($explicit && $this->slugExists((int) $board->id(), $slug, NULL)) {
        throw new DocumentRejectedException('Document slug is already used.');
      }
      if (!$explicit) {
        $slug = $this->uniqueSlug((int) $board->id(), $slug);
      }
      $now = $this->time->getRequestTime();
      $documentUuid = $this->uuid->generate();
      try {
        $documentId = (int) $this->database->insert('ab_document')
          ->fields([
            'uuid' => $documentUuid,
            'workspace' => (int) $workspace->id(),
            'board_id' => (int) $board->id(),
            'slug' => $slug,
            'title' => $title,
            'status' => 'published',
            'current_revision_id' => NULL,
            'version' => 1,
            'created' => $now,
            'changed' => $now,
          ])
          ->execute();
      }
      catch (IntegrityConstraintViolationException $exception) {
        throw new DocumentRejectedException('Document slug is already used.', 0, $exception);
      }
      $revisionId = $this->insertRevision($documentId, 1, $markdown, $actor, $changeReason, $now);
      $this->database->update('ab_document')
        ->fields(['current_revision_id' => $revisionId])
        ->condition('id', $documentId)
        ->execute();
      $this->recordEvent($actor, $workspace, $documentUuid, 'document.created', [
        'revision' => 1,
        'status' => 'published',
        'slug' => $slug,
      ], $board);
      $this->invalidate($workspace);
      return $this->present($workspace, $documentUuid);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Appends an immutable revision while the document stays published.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Authenticated actor.
   * @param string $documentUuid
   *   Document to revise.
   * @param array<string, mixed> $input
   *   Whitelisted fields.
   * @param int $expectedVersion
   *   Version the caller read.
   */
  public function revise(ActorContext $actor, string $documentUuid, array $input, int $expectedVersion): DocumentRecord {
    $this->refuseForgedIdentity($input);
    if ($expectedVersion < 1) {
      throw new \InvalidArgumentException('Expected version must be positive.');
    }
    if (!array_intersect(['title', 'slug', 'content_markdown', 'change_reason'], array_keys($input))) {
      throw new \InvalidArgumentException('Document revision needs a change.');
    }
    $transaction = $this->database->startTransaction();
    try {
      $entry = $this->lockByUuid($actor->workspaceId, $documentUuid);
      $board = $this->requireBoardRow($entry);
      $this->access->assertCanRevise($actor, $entry, $board);
      if ((int) $entry['version'] !== $expectedVersion) {
        throw new DocumentVersionConflictException('The document version is stale.');
      }
      $this->lockBoard((int) $board->id());
      $current = $this->currentRevision($entry);
      $title = array_key_exists('title', $input) ? $this->title($input['title']) : (string) $entry['title'];
      $markdown = array_key_exists('content_markdown', $input)
        ? $this->markdown($input['content_markdown'])
        : (string) $current['content_markdown'];
      $slug = array_key_exists('slug', $input) ? $this->explicitSlug($input['slug']) : (string) $entry['slug'];
      $changeReason = $this->changeReason($input['change_reason'] ?? NULL);
      $this->guard->assertSafe($title, $slug, $markdown, $changeReason);
      if ($slug !== (string) $entry['slug'] && $this->slugExists((int) $board->id(), $slug, (int) $entry['id'])) {
        throw new DocumentRejectedException('Document slug is already used.');
      }
      $now = $this->time->getRequestTime();
      $revisionVersion = (int) $current['version'] + 1;
      $revisionId = $this->insertRevision((int) $entry['id'], $revisionVersion, $markdown, $actor, $changeReason, $now);
      $updated = $this->database->update('ab_document')
        ->fields([
          'title' => $title,
          'slug' => $slug,
          'current_revision_id' => $revisionId,
          'version' => $expectedVersion + 1,
          'changed' => $now,
        ])
        ->condition('id', (int) $entry['id'])
        ->condition('version', $expectedVersion)
        ->execute();
      if ((int) $updated !== 1) {
        throw new DocumentVersionConflictException('The document version is stale.');
      }
      $workspace = $this->workspaceOfActor($actor);
      $this->recordEvent($actor, $workspace, $documentUuid, 'document.revised', [
        'revision' => $revisionVersion,
        'status' => 'published',
        'slug' => $slug,
      ], $board);
      $this->invalidate($workspace);
      return $this->present($workspace, $documentUuid);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Archives a published document. Humans with write only.
   */
  public function archive(ActorContext $actor, string $documentUuid, int $expectedVersion): DocumentRecord {
    if ($expectedVersion < 1) {
      throw new \InvalidArgumentException('Expected version must be positive.');
    }
    $transaction = $this->database->startTransaction();
    try {
      $entry = $this->lockByUuid($actor->workspaceId, $documentUuid);
      $board = $this->requireBoardRow($entry);
      $this->access->assertCanArchive($actor, $entry, $board);
      if ((int) $entry['version'] !== $expectedVersion) {
        throw new DocumentVersionConflictException('The document version is stale.');
      }
      $now = $this->time->getRequestTime();
      $updated = $this->database->update('ab_document')
        ->fields([
          'status' => 'archived',
          'version' => $expectedVersion + 1,
          'changed' => $now,
        ])
        ->condition('id', (int) $entry['id'])
        ->condition('version', $expectedVersion)
        ->execute();
      if ((int) $updated !== 1) {
        throw new DocumentVersionConflictException('The document version is stale.');
      }
      $workspace = $this->workspaceOfActor($actor);
      $this->recordEvent($actor, $workspace, $documentUuid, 'document.archived', [
        'revision' => (int) $this->currentRevision($entry)['version'],
        'status' => 'archived',
        'slug' => (string) $entry['slug'],
      ], $board);
      $this->invalidate($workspace);
      return $this->present($workspace, $documentUuid);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Loads one document the actor may read, including archived.
   */
  public function get(ActorContext $actor, string $documentUuid): DocumentRecord {
    return $this->loadRecord($actor, $documentUuid);
  }

  /**
   * Lists documents on one board. The default status hides archived.
   *
   * @return list<array{id: string, board_id: string, title: string, slug: string, status: string, version: int, updated_at: int}>
   *   Summaries without markdown.
   */
  public function listBoard(ActorContext $actor, string $boardUuid, string $status = 'published'): array {
    if (!in_array($status, ['published', 'archived'], TRUE)) {
      throw new \InvalidArgumentException('Document status is invalid.');
    }
    $workspace = $this->workspaceOfActor($actor);
    $board = $this->requireBoard($workspace, $boardUuid);
    $this->access->assertCanList($actor, $board);
    $rows = $this->database->select('ab_document', 'd')
      ->fields('d', ['uuid', 'title', 'slug', 'status', 'version', 'changed'])
      ->condition('workspace', (int) $workspace->id())
      ->condition('board_id', (int) $board->id())
      ->condition('status', $status)
      ->orderBy('title')
      ->orderBy('uuid')
      ->execute()
      ->fetchAllAssoc('uuid');
    $items = [];
    foreach ($rows as $row) {
      $items[] = [
        'id' => (string) $row->uuid,
        'board_id' => (string) $board->uuid(),
        'title' => (string) $row->title,
        'slug' => (string) $row->slug,
        'status' => (string) $row->status,
        'version' => (int) $row->version,
        'updated_at' => (int) $row->changed,
      ];
    }
    return $items;
  }

  /**
   * Lists revisions after the document passes the access policy.
   *
   * @return list<array<string, mixed>>
   *   Revision rows newest first.
   */
  public function listRevisions(ActorContext $actor, string $documentUuid, int $limit = 50): array {
    $entry = $this->entryByUuid($actor->workspaceId, $documentUuid);
    $board = $this->requireBoardRow($entry);
    $this->access->assertCanRead($actor, $entry, $board);
    $query = $this->database->select('ab_document_revision', 'r')
      ->fields('r')
      ->condition('document_id', (int) $entry['id'])
      ->orderBy('version', 'DESC')
      ->range(0, max(1, $limit));
    $rows = [];
    foreach ($query->execute() as $row) {
      $rows[] = (array) $row;
    }
    return $rows;
  }

  /**
   * Replaces the task document list when the caller sent one.
   *
   * An unchanged set does not bump the task version. A different set does.
   * Archived documents and documents from another board are refused.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Authenticated actor.
   * @param \Drupal\ab_board\Entity\Task $task
   *   Task whose list is replaced.
   * @param string[] $documentUuids
   *   Replacement list. Empty clears the links.
   * @param int $expectedVersion
   *   Task version the caller read.
   */
  public function replaceTaskDocuments(ActorContext $actor, Task $task, array $documentUuids, int $expectedVersion): Task {
    if ($expectedVersion < 1) {
      throw new \InvalidArgumentException('Expected version must be positive.');
    }
    if (count($documentUuids) > self::LINKS_MAX) {
      throw new DocumentRejectedException('A task can reference at most 10 documents.');
    }
    if (count($documentUuids) !== count(array_unique($documentUuids))) {
      throw new \InvalidArgumentException('Document ids must be unique.');
    }
    $workspace = $this->workspaceOfActor($actor);
    if ((string) $task->get('workspace')->getString() !== (string) $workspace->id()) {
      throw new ScopedResourceNotFoundException();
    }
    $taskBoard = $this->access->boardById((int) $task->get('board')->getString());
    if (!$taskBoard instanceof Board) {
      throw new ScopedResourceNotFoundException();
    }
    $this->assertCanReplaceLinks($actor, $taskBoard);
    $resolved = [];
    foreach ($documentUuids as $documentUuid) {
      $resolved[] = $this->linkable($actor, $workspace, $taskBoard, $documentUuid);
    }

    $transaction = $this->database->startTransaction();
    try {
      $this->lockTask((int) $task->id());
      $current = $this->reloadTask($task);
      $version = (int) $current->get('version')->getString();
      if ($version !== $expectedVersion) {
        throw new TaskVersionConflictException('The task version is stale.');
      }
      $existing = $this->linkedIds((int) $current->id());
      $next = array_map(static fn (array $row): int => $row['id'], $resolved);
      sort($existing);
      $compare = $next;
      sort($compare);
      if ($existing === $compare) {
        return $current;
      }
      $this->database->delete('ab_task_document')
        ->condition('task_id', (int) $current->id())
        ->execute();
      $now = $this->time->getRequestTime();
      foreach ($resolved as $row) {
        $this->database->insert('ab_task_document')
          ->fields([
            'task_id' => (int) $current->id(),
            'document_id' => $row['id'],
            'created' => $now,
          ])
          ->execute();
      }
      $current->set('version', $version + 1);
      $current->save();
      $this->events->record(new EventDraft(
        (string) $workspace->uuid(),
        'task.documents_replaced',
        (string) $current->uuid(),
        $actor->actorType,
        $actor->actorId,
        [
          'board_id' => (string) $taskBoard->uuid(),
          'document_ids' => array_map(static fn (array $row): string => $row['uuid'], $resolved),
        ],
      ));
      $this->invalidate($workspace);
      return $current;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Returns the task document list, or NULL when the actor cannot read it.
   *
   * @return list<array{id: string, title: string, slug: string, status: string}>|null
   *   Summaries, or NULL when the field must be omitted.
   */
  public function taskDocumentsOrNull(ActorContext $actor, string $taskUuid): ?array {
    try {
      return $this->summariesForTask($actor, $taskUuid);
    }
    catch (AgentAccessDeniedException | ScopedOperationDeniedException | ScopedResourceNotFoundException) {
      return NULL;
    }
  }

  /**
   * Lists documents linked to a task the actor can read.
   *
   * @return list<array{id: string, title: string, slug: string, status: string}>
   *   Summaries, including archived links.
   */
  public function summariesForTask(ActorContext $actor, string $taskUuid): array {
    $workspace = $this->workspaceOfActor($actor);
    $task = $this->taskByUuid($workspace, $taskUuid);
    $board = $this->access->boardById((int) $task->get('board')->getString());
    if (!$board instanceof Board) {
      throw new ScopedResourceNotFoundException();
    }
    $this->access->assertCanList($actor, $board);
    $query = $this->database->select('ab_task_document', 'l');
    $query->join('ab_document', 'd', 'd.id = l.document_id');
    $query->fields('d', ['uuid', 'title', 'slug', 'status']);
    $query->condition('l.task_id', (int) $task->id());
    $query->orderBy('d.title');
    $query->orderBy('d.uuid');
    $items = [];
    foreach ($query->execute() as $row) {
      $items[] = [
        'id' => (string) $row->uuid,
        'title' => (string) $row->title,
        'slug' => (string) $row->slug,
        'status' => (string) $row->status,
      ];
    }
    return $items;
  }

  /**
   * Loads a document the actor may read.
   */
  private function loadRecord(ActorContext $actor, string $documentUuid): DocumentRecord {
    $entry = $this->entryByUuid($actor->workspaceId, $documentUuid);
    $board = $this->requireBoardRow($entry);
    $this->access->assertCanRead($actor, $entry, $board);
    return $this->present($this->workspaceOfActor($actor), $documentUuid);
  }

  /**
   * Builds a record after a mutation that already authorized the actor.
   */
  private function present(Workspace $workspace, string $documentUuid): DocumentRecord {
    $entry = $this->entryByUuid((string) $workspace->uuid(), $documentUuid);
    $board = $this->requireBoardRow($entry);
    $revision = $this->currentRevision($entry);
    return new DocumentRecord(
      (string) $entry['uuid'],
      (string) $workspace->uuid(),
      (string) $board->uuid(),
      (string) $entry['title'],
      (string) $entry['slug'],
      (string) $entry['status'],
      (int) $entry['version'],
      (int) $revision['version'],
      (string) $revision['content_markdown'],
      (string) $revision['content_hash'],
      (string) $revision['author_type'],
      (string) $revision['author_id'],
      $revision['change_reason'] !== NULL ? (string) $revision['change_reason'] : NULL,
      (int) $entry['created'],
      (int) $entry['changed'],
    );
  }

  /**
   * Resolves one published document on the task board.
   *
   * A document the actor cannot see is 404. A visible document on another
   * board, or an archived one, is rejected.
   *
   * @return array{id: int, uuid: string}
   *   Internal id and public id.
   */
  private function linkable(ActorContext $actor, Workspace $workspace, Board $taskBoard, mixed $documentUuid): array {
    if (!is_string($documentUuid)) {
      throw new \InvalidArgumentException('Document id must be a UUID.');
    }
    try {
      $entry = $this->entryByUuid((string) $workspace->uuid(), $documentUuid);
    }
    catch (ScopedResourceNotFoundException) {
      throw new ScopedResourceNotFoundException();
    }
    $board = $this->access->boardById((int) $entry['board_id']);
    if (!$board instanceof Board) {
      throw new ScopedResourceNotFoundException();
    }
    try {
      $this->access->assertCanRead($actor, $entry, $board);
    }
    catch (AgentAccessDeniedException | ScopedOperationDeniedException) {
      throw new ScopedResourceNotFoundException();
    }
    if ((int) $board->id() !== (int) $taskBoard->id()) {
      throw new DocumentRejectedException('Document belongs to another board.');
    }
    if ((string) $entry['status'] !== 'published') {
      throw new DocumentRejectedException('An archived document cannot be linked.');
    }
    return [
      'id' => (int) $entry['id'],
      'uuid' => (string) $entry['uuid'],
    ];
  }

  /**
   * Humans need write. Agents need to read documents on the task board.
   */
  private function assertCanReplaceLinks(ActorContext $actor, Board $board): void {
    if ($actor->actorType === ActorContext::TYPE_AGENT) {
      $this->access->assertCanList($actor, $board);
      return;
    }
    if ($actor->actorType !== ActorContext::TYPE_HUMAN || !$actor->allows(WorkspacePermission::WRITE)) {
      throw new ScopedOperationDeniedException();
    }
  }

  /**
   * Loads the document ids already linked to a task.
   *
   * @return int[]
   *   Linked document ids.
   */
  private function linkedIds(int $taskId): array {
    $ids = $this->database->select('ab_task_document', 'l')
      ->fields('l', ['document_id'])
      ->condition('task_id', $taskId)
      ->execute()
      ->fetchCol();
    return array_map('intval', $ids);
  }

  /**
   * Loads the revision pointed at by the document row.
   *
   * @param array<string, mixed> $entry
   *   Locked document row.
   *
   * @return array<string, mixed>
   *   Current revision row.
   */
  private function currentRevision(array $entry): array {
    $revisionId = (int) ($entry['current_revision_id'] ?? 0);
    $row = $this->database->select('ab_document_revision', 'r')
      ->fields('r')
      ->condition('id', $revisionId)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      throw new ScopedResourceNotFoundException();
    }
    return $row;
  }

  /**
   * Loads one document row in the workspace.
   *
   * @return array<string, mixed>
   *   Document row.
   */
  private function entryByUuid(string $workspaceUuid, string $documentUuid): array {
    $workspace = $this->workspaceByUuid($workspaceUuid);
    $row = $this->database->select('ab_document', 'd')
      ->fields('d')
      ->condition('workspace', (int) $workspace->id())
      ->condition('uuid', $documentUuid)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      throw new ScopedResourceNotFoundException();
    }
    return $row;
  }

  /**
   * Locks one document row for the rest of the transaction.
   *
   * @return array<string, mixed>
   *   Locked document row.
   */
  private function lockByUuid(string $workspaceUuid, string $documentUuid): array {
    $workspace = $this->workspaceByUuid($workspaceUuid);
    $row = $this->database->query(
      'SELECT * FROM {ab_document} WHERE workspace = :workspace AND uuid = :uuid FOR UPDATE',
      [
        ':workspace' => (int) $workspace->id(),
        ':uuid' => $documentUuid,
      ],
    )->fetchAssoc();
    if (!is_array($row)) {
      throw new ScopedResourceNotFoundException();
    }
    return $row;
  }

  /**
   * Inserts one immutable revision.
   */
  private function insertRevision(
    int $documentId,
    int $version,
    string $markdown,
    ActorContext $actor,
    ?string $changeReason,
    int $now,
  ): int {
    return (int) $this->database->insert('ab_document_revision')
      ->fields([
        'document_id' => $documentId,
        'version' => $version,
        'content_markdown' => $markdown,
        'content_hash' => hash('sha256', $markdown),
        'author_type' => $actor->actorType,
        'author_id' => $actor->actorId,
        'change_reason' => $changeReason,
        'created' => $now,
      ])
      ->execute();
  }

  /**
   * Resolves the board stored on the document row.
   *
   * @param array<string, mixed> $entry
   *   Document row.
   */
  private function requireBoardRow(array $entry): Board {
    $board = $this->access->boardById((int) $entry['board_id']);
    if (!$board instanceof Board) {
      throw new ScopedResourceNotFoundException();
    }
    return $board;
  }

  /**
   * Records a document event without the markdown body.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Authenticated actor recorded as the event author.
   * @param \Drupal\ab_core\Entity\Workspace $workspace
   *   Workspace that owns the document.
   * @param string $documentUuid
   *   Document the event refers to.
   * @param string $type
   *   Dotted event type.
   * @param array<string, mixed> $payload
   *   Minimal metadata.
   * @param \Drupal\ab_board\Entity\Board $board
   *   Board that owns the document.
   */
  private function recordEvent(
    ActorContext $actor,
    Workspace $workspace,
    string $documentUuid,
    string $type,
    array $payload,
    Board $board,
  ): void {
    $payload['board_id'] = (string) $board->uuid();
    $this->events->record(new EventDraft(
      (string) $workspace->uuid(),
      $type,
      $documentUuid,
      $actor->actorType,
      $actor->actorId,
      $payload,
    ));
  }

  /**
   * Rejects identity fields the caller must not set.
   *
   * @param array<string, mixed> $input
   *   Caller input.
   */
  private function refuseForgedIdentity(array $input): void {
    foreach (['author_id', 'agent_id', 'workspace_id', 'status'] as $forbidden) {
      if (array_key_exists($forbidden, $input)) {
        throw new \InvalidArgumentException(sprintf('%s cannot be set on document input.', $forbidden));
      }
    }
  }

  /**
   * Validates the title.
   */
  private function title(mixed $value): string {
    if (!is_string($value)) {
      throw new \InvalidArgumentException('Document title is required.');
    }
    $title = trim(str_replace(["\r\n", "\r"], "\n", $value));
    if ($title === '' || strlen($title) > self::TITLE_MAX) {
      throw new \InvalidArgumentException('Document title is invalid.');
    }
    return $title;
  }

  /**
   * Validates the markdown body.
   */
  private function markdown(mixed $value): string {
    if (!is_string($value)) {
      throw new \InvalidArgumentException('Document content is required.');
    }
    $markdown = trim(str_replace(["\r\n", "\r"], "\n", $value));
    if ($markdown === '' || strlen($markdown) > self::CONTENT_MAX) {
      throw new \InvalidArgumentException('Document content is invalid.');
    }
    return $markdown;
  }

  /**
   * Validates an explicit slug.
   */
  private function explicitSlug(mixed $value): string {
    if (!is_string($value)) {
      throw new \InvalidArgumentException('Document slug is invalid.');
    }
    $slug = strtolower(trim($value));
    if (strlen($slug) > self::SLUG_MAX || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
      throw new \InvalidArgumentException('Document slug is invalid.');
    }
    return $slug;
  }

  /**
   * Builds a slug from a title.
   */
  private function slugFromTitle(string $title): string {
    $ascii = strtolower($this->transliteration->transliterate($title, 'pt-br'));
    $ascii = preg_replace('/[^a-z0-9]+/', '-', $ascii) ?? '';
    $ascii = trim($ascii, '-');
    if (strlen($ascii) > self::SLUG_MAX) {
      $ascii = trim(substr($ascii, 0, self::SLUG_MAX), '-');
    }
    return $ascii !== '' ? $ascii : 'documento';
  }

  /**
   * Appends a numeric suffix until the slug is free on the board.
   */
  private function uniqueSlug(int $boardId, string $base): string {
    $slug = $base;
    $n = 2;
    while ($this->slugExists($boardId, $slug, NULL)) {
      $suffix = '-' . $n;
      $trimmed = substr($base, 0, self::SLUG_MAX - strlen($suffix));
      $slug = trim($trimmed, '-') . $suffix;
      $n++;
      if ($n > 100) {
        throw new DocumentRejectedException('Document slug is already used.');
      }
    }
    return $slug;
  }

  /**
   * Reports whether another document on the board already uses the slug.
   */
  private function slugExists(int $boardId, string $slug, ?int $exceptId): bool {
    $query = $this->database->select('ab_document', 'd')
      ->condition('board_id', $boardId)
      ->condition('slug', $slug);
    if ($exceptId !== NULL) {
      $query->condition('id', $exceptId, '<>');
    }
    $query->addExpression('1');
    return $query->range(0, 1)->execute()->fetchField() !== FALSE;
  }

  /**
   * Validates an optional change reason.
   */
  private function changeReason(mixed $value): ?string {
    if ($value === NULL || $value === '') {
      return NULL;
    }
    if (!is_string($value)) {
      throw new \InvalidArgumentException('Document change reason is invalid.');
    }
    $reason = trim($value);
    if (strlen($reason) > self::CHANGE_REASON_MAX) {
      throw new \InvalidArgumentException('Document change reason is invalid.');
    }
    return $reason === '' ? NULL : $reason;
  }

  /**
   * Loads the workspace the actor already belongs to.
   */
  private function workspaceOfActor(ActorContext $actor): Workspace {
    return $this->workspaceByUuid($actor->workspaceId);
  }

  /**
   * Loads a workspace by public id.
   */
  private function workspaceByUuid(string $uuid): Workspace {
    $storage = $this->entityTypeManager->getStorage('ab_workspace');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uuid', $uuid)
      ->range(0, 1)
      ->execute();
    $workspace = $ids === [] ? NULL : $storage->load(reset($ids));
    if (!$workspace instanceof Workspace) {
      throw new ScopedResourceNotFoundException();
    }
    return $workspace;
  }

  /**
   * Loads a board in the actor workspace.
   */
  private function requireBoard(Workspace $workspace, mixed $boardUuid): Board {
    if (!is_string($boardUuid) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $boardUuid) !== 1) {
      throw new \InvalidArgumentException('board_id must be a UUID.');
    }
    $storage = $this->entityTypeManager->getStorage('ab_board');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uuid', $boardUuid)
      ->range(0, 1)
      ->execute();
    $board = $ids === [] ? NULL : $storage->load(reset($ids));
    if (!$board instanceof Board) {
      throw new ScopedResourceNotFoundException();
    }
    if ((string) $board->get('workspace')->getString() !== (string) $workspace->id()) {
      throw new ScopedResourceNotFoundException();
    }
    return $board;
  }

  /**
   * Loads a task in the actor workspace.
   */
  private function taskByUuid(Workspace $workspace, string $taskUuid): Task {
    $storage = $this->entityTypeManager->getStorage('ab_task');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uuid', $taskUuid)
      ->range(0, 1)
      ->execute();
    $task = $ids === [] ? NULL : $storage->load(reset($ids));
    if (!$task instanceof Task) {
      throw new ScopedResourceNotFoundException();
    }
    if ((string) $task->get('workspace')->getString() !== (string) $workspace->id()) {
      throw new ScopedResourceNotFoundException();
    }
    return $task;
  }

  /**
   * Reloads a task after the row lock.
   */
  private function reloadTask(Task $task): Task {
    $storage = $this->entityTypeManager->getStorage('ab_task');
    $storage->resetCache([(int) $task->id()]);
    $reloaded = $storage->load((int) $task->id());
    if (!$reloaded instanceof Task) {
      throw new ScopedResourceNotFoundException();
    }
    return $reloaded;
  }

  /**
   * Locks a board row for update.
   */
  private function lockBoard(int $boardId): void {
    $this->database->query('SELECT id FROM {ab_board} WHERE id = :id FOR UPDATE', [
      ':id' => $boardId,
    ])->fetchField();
  }

  /**
   * Locks a task row for update.
   */
  private function lockTask(int $taskId): void {
    $this->database->query('SELECT id FROM {ab_task} WHERE id = :id FOR UPDATE', [
      ':id' => $taskId,
    ])->fetchField();
  }

  /**
   * Drops cached document pages for the workspace.
   */
  private function invalidate(Workspace $workspace): void {
    if ($workspace->id() === NULL) {
      return;
    }
    $this->cacheTagsInvalidator->invalidateTags([
      'ab_workspace_documents:' . $workspace->id(),
    ]);
  }

}
