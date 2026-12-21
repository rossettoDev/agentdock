<?php

declare(strict_types=1);

namespace Drupal\ab_document;

use Drupal\ab_agent\AgentOperationGate;
use Drupal\ab_agent\AgentTokenScope;
use Drupal\ab_board\Entity\Board;
use Drupal\ab_core\Authorization\ActorContext;
use Drupal\ab_core\Authorization\ScopedOperationDeniedException;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Authorization\WorkspacePermission;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Applies document visibility and mutation rules.
 *
 * Agents follow the memory gate: a missing board read grant is 404 before
 * AgentOperationGate, which alone would be 403 and confirm the resource.
 * Agents create and revise. They never archive.
 */
final class DocumentAccessPolicy {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AgentOperationGate $gate,
    private readonly Connection $database,
  ) {}

  /**
   * Allows creating a published document on a board.
   *
   * @throws \Drupal\ab_core\Authorization\ScopedResourceNotFoundException
   * @throws \Drupal\ab_core\Authorization\ScopedOperationDeniedException
   * @throws \Drupal\ab_agent\AgentAccessDeniedException
   */
  public function assertCanCreate(ActorContext $actor, Board $board): void {
    if ($actor->actorType === ActorContext::TYPE_AGENT) {
      $visible = $this->requireVisibleBoard($actor, $board);
      $this->gate->assert($actor, $visible, AgentTokenScope::DOCUMENTS_WRITE);
      return;
    }
    if ($actor->actorType !== ActorContext::TYPE_HUMAN || !$actor->allows(WorkspacePermission::WRITE)) {
      throw new ScopedOperationDeniedException();
    }
  }

  /**
   * Allows reading a document the caller already resolved.
   *
   * Published and archived documents stay readable by id.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Authenticated actor.
   * @param array<string, mixed> $entry
   *   Document row.
   * @param \Drupal\ab_board\Entity\Board $board
   *   Board that owns the document.
   *
   * @throws \Drupal\ab_core\Authorization\ScopedResourceNotFoundException
   * @throws \Drupal\ab_core\Authorization\ScopedOperationDeniedException
   * @throws \Drupal\ab_agent\AgentAccessDeniedException
   */
  public function assertCanRead(ActorContext $actor, array $entry, Board $board): void {
    $status = (string) $entry['status'];
    if (!in_array($status, ['published', 'archived'], TRUE)) {
      throw new ScopedResourceNotFoundException();
    }
    $this->assertCanList($actor, $board);
  }

  /**
   * Allows listing a board the caller can read.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Authenticated actor.
   * @param \Drupal\ab_board\Entity\Board $board
   *   Board to list.
   *
   * @throws \Drupal\ab_core\Authorization\ScopedResourceNotFoundException
   * @throws \Drupal\ab_core\Authorization\ScopedOperationDeniedException
   * @throws \Drupal\ab_agent\AgentAccessDeniedException
   */
  public function assertCanList(ActorContext $actor, Board $board): void {
    if ($actor->actorType === ActorContext::TYPE_AGENT) {
      $visible = $this->requireVisibleBoard($actor, $board);
      $this->gate->assert($actor, $visible, AgentTokenScope::DOCUMENTS_READ);
      return;
    }
    if ($actor->actorType !== ActorContext::TYPE_HUMAN || !$actor->allows(WorkspacePermission::READ)) {
      throw new ScopedOperationDeniedException();
    }
  }

  /**
   * Allows appending a revision on a published document.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Authenticated actor.
   * @param array<string, mixed> $entry
   *   Document row.
   * @param \Drupal\ab_board\Entity\Board $board
   *   Board that owns the document.
   *
   * @throws \Drupal\ab_core\Authorization\ScopedResourceNotFoundException
   * @throws \Drupal\ab_core\Authorization\ScopedOperationDeniedException
   * @throws \Drupal\ab_agent\AgentAccessDeniedException
   * @throws \Drupal\ab_document\DocumentRejectedException
   */
  public function assertCanRevise(ActorContext $actor, array $entry, Board $board): void {
    if ($actor->actorType === ActorContext::TYPE_AGENT) {
      $visible = $this->requireVisibleBoard($actor, $board);
      $this->gate->assert($actor, $visible, AgentTokenScope::DOCUMENTS_WRITE);
    }
    elseif ($actor->actorType !== ActorContext::TYPE_HUMAN || !$actor->allows(WorkspacePermission::WRITE)) {
      throw new ScopedOperationDeniedException();
    }
    if ((string) $entry['status'] !== 'published') {
      throw new DocumentRejectedException('Only a published document can be revised.');
    }
  }

  /**
   * Allows archiving. Humans with write only.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Authenticated actor.
   * @param array<string, mixed> $entry
   *   Document row.
   * @param \Drupal\ab_board\Entity\Board $board
   *   Board that owns the document.
   *
   * @throws \Drupal\ab_core\Authorization\ScopedResourceNotFoundException
   * @throws \Drupal\ab_core\Authorization\ScopedOperationDeniedException
   * @throws \Drupal\ab_document\DocumentRejectedException
   */
  public function assertCanArchive(ActorContext $actor, array $entry, Board $board): void {
    $this->assertAgentCannotArchive($actor, $board);
    if ($actor->actorType !== ActorContext::TYPE_HUMAN || !$actor->allows(WorkspacePermission::WRITE)) {
      throw new ScopedOperationDeniedException();
    }
    if ((string) $entry['status'] !== 'published') {
      throw new DocumentRejectedException('Only a published document can be archived.');
    }
  }

  /**
   * Loads a board entity by internal id.
   */
  public function boardById(int $boardId): ?Board {
    if ($boardId <= 0) {
      return NULL;
    }
    $board = $this->entityTypeManager->getStorage('ab_board')->load($boardId);
    return $board instanceof Board ? $board : NULL;
  }

  /**
   * Agents never archive. An invisible board stays 404.
   *
   * @throws \Drupal\ab_core\Authorization\ScopedResourceNotFoundException
   * @throws \Drupal\ab_core\Authorization\ScopedOperationDeniedException
   */
  private function assertAgentCannotArchive(ActorContext $actor, Board $board): void {
    if ($actor->actorType !== ActorContext::TYPE_AGENT) {
      return;
    }
    $this->requireVisibleBoard($actor, $board);
    throw new ScopedOperationDeniedException();
  }

  /**
   * Requires a board the agent can read before consulting the gate.
   *
   * @throws \Drupal\ab_core\Authorization\ScopedResourceNotFoundException
   */
  private function requireVisibleBoard(ActorContext $actor, Board $board): Board {
    $permissions = $this->grantPermissions($actor->actorId, (int) $board->id());
    if ($permissions === NULL || !in_array('read', $permissions, TRUE)) {
      throw new ScopedResourceNotFoundException();
    }
    return $board;
  }

  /**
   * Loads stored grant permissions for one agent and board.
   *
   * @return string[]|null
   *   Grant permissions, or NULL when no grant exists.
   */
  private function grantPermissions(string $agentUuid, int $boardId): ?array {
    $stored = $this->database->query(
      'SELECT g.permissions FROM {ab_agent_board_grant} g INNER JOIN {ab_agent} a ON a.id = g.agent_id WHERE a.uuid = :agent AND g.board_id = :board',
      [
        ':agent' => $agentUuid,
        ':board' => $boardId,
      ],
    )->fetchField();
    if ($stored === FALSE) {
      return NULL;
    }
    return explode(',', (string) $stored);
  }

}
