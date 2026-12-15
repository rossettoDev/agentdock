<?php

declare(strict_types=1);

namespace Drupal\ab_memory;

use Drupal\ab_core\Authorization\ActorContext;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;

/**
 * Passes one summarized session to a single acceptor.
 *
 * A session has one open handoff. Accepting it ends that open handoff.
 * The record is not a task lease and stores no lease token.
 */
final class MemoryHandoff {

  public function __construct(
    private readonly Connection $database,
    private readonly UuidInterface $uuid,
    private readonly TimeInterface $time,
    private readonly MemoryService $memory,
    private readonly MemoryContentGuard $guard,
  ) {}

  /**
   * Opens the only handoff for a session.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Actor opening the handoff.
   * @param string $sessionId
   *   Session UUID. Not an execution or a lease.
   * @param string $summary
   *   Summarized state, without a lease token.
   * @param string[] $memoryIds
   *   Published memory UUIDs the owner can read.
   *
   * @return array<string, mixed>
   *   The open handoff.
   */
  public function open(ActorContext $actor, string $sessionId, string $summary, array $memoryIds): array {
    $this->assertUuid($sessionId, 'Session id');
    $summary = trim($summary);
    if ($summary === '' || strlen($summary) > 4000) {
      throw new \InvalidArgumentException('Handoff summary is invalid.');
    }
    $this->guard->assertSafe('Handoff', $summary);
    $ids = $this->visibleIds($actor, $memoryIds);
    $workspaceId = $this->workspaceId($actor);
    $transaction = $this->database->startTransaction();
    try {
      $open = $this->database->query(
        'SELECT id FROM {ab_memory_handoff}
          WHERE workspace = :workspace
          AND session_id = :session
          AND status = :status
          FOR UPDATE',
        [
          ':workspace' => $workspaceId,
          ':session' => $sessionId,
          ':status' => 'open',
        ],
      )->fetchField();
      if ($open !== FALSE) {
        throw new \InvalidArgumentException('A session already has an open handoff.');
      }
      $now = $this->time->getRequestTime();
      $id = $this->uuid->generate();
      $this->database->insert('ab_memory_handoff')
        ->fields([
          'uuid' => $id,
          'workspace' => $workspaceId,
          'session_id' => $sessionId,
          'status' => 'open',
          'summary' => $summary,
          'memory_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
          'owner_type' => $actor->actorType,
          'owner_id' => $actor->actorId,
          'created' => $now,
          'changed' => $now,
        ])
        ->execute();
      return [
        'id' => $id,
        'session_id' => $sessionId,
        'status' => 'open',
        'summary' => $summary,
        'memory_ids' => $ids,
      ];
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Accepts an open handoff once and returns only its summarized state.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Actor accepting the handoff.
   * @param string $handoffId
   *   Handoff UUID.
   *
   * @return array<string, mixed>
   *   Recovered state for the acceptor.
   */
  public function accept(ActorContext $actor, string $handoffId): array {
    $this->assertUuid($handoffId, 'Handoff id');
    $workspaceId = $this->workspaceId($actor);
    $transaction = $this->database->startTransaction();
    try {
      $row = $this->database->query(
        'SELECT uuid, session_id, status, summary, memory_ids,
          owner_type, owner_id
          FROM {ab_memory_handoff}
          WHERE uuid = :uuid AND workspace = :workspace
          FOR UPDATE',
        [
          ':uuid' => $handoffId,
          ':workspace' => $workspaceId,
        ],
      )->fetchAssoc();
      if ($row === FALSE) {
        throw new ScopedResourceNotFoundException();
      }
      if ((string) $row['status'] !== 'open') {
        throw new \InvalidArgumentException('The handoff was already accepted.');
      }
      if ((string) $row['owner_type'] === $actor->actorType
        && (string) $row['owner_id'] === $actor->actorId) {
        throw new \InvalidArgumentException('The owner cannot accept their own handoff.');
      }
      $stored = json_decode((string) $row['memory_ids'], TRUE);
      $ids = $this->visibleIds($actor, is_array($stored) ? $stored : []);
      $now = $this->time->getRequestTime();
      $this->database->update('ab_memory_handoff')
        ->fields([
          'status' => 'accepted',
          'accepted_type' => $actor->actorType,
          'accepted_id' => $actor->actorId,
          'changed' => $now,
        ])
        ->condition('uuid', $handoffId)
        ->condition('status', 'open')
        ->execute();
      return [
        'id' => (string) $row['uuid'],
        'session_id' => (string) $row['session_id'],
        'status' => 'accepted',
        'summary' => (string) $row['summary'],
        'memory_ids' => $ids,
      ];
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Keeps memory ids the actor can read.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Actor whose grants filter the list.
   * @param mixed $memoryIds
   *   Caller list.
   *
   * @return string[]
   *   Visible published ids.
   */
  private function visibleIds(ActorContext $actor, mixed $memoryIds): array {
    if (!is_array($memoryIds)) {
      throw new \InvalidArgumentException('Handoff memories are invalid.');
    }
    $ids = [];
    foreach ($memoryIds as $memoryId) {
      if (!is_string($memoryId)) {
        throw new \InvalidArgumentException('Handoff memory id is invalid.');
      }
      $this->assertUuid($memoryId, 'Memory id');
      try {
        $record = $this->memory->get($actor, $memoryId);
      }
      catch (ScopedResourceNotFoundException) {
        continue;
      }
      if ($record->status === 'published') {
        $ids[] = $record->uuid;
      }
    }
    return $ids;
  }

  /**
   * Resolves the actor workspace.
   */
  private function workspaceId(ActorContext $actor): int {
    $id = $this->database->select('ab_workspace', 'w')
      ->fields('w', ['id'])
      ->condition('uuid', $actor->workspaceId)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($id === FALSE) {
      throw new ScopedResourceNotFoundException();
    }
    return (int) $id;
  }

  /**
   * Rejects a value that is not a lowercase UUID.
   */
  private function assertUuid(string $value, string $label): void {
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) !== 1) {
      throw new \InvalidArgumentException($label . ' must be a lowercase UUID.');
    }
  }

}
