<?php

declare(strict_types=1);

namespace Drupal\Tests\ab_document\Kernel;

use Drupal\ab_agent\AgentAccessDeniedException;
use Drupal\ab_agent\AgentGrantManager;
use Drupal\ab_agent\AgentManager;
use Drupal\ab_agent\AgentTokenManager;
use Drupal\ab_agent\AgentTokenScope;
use Drupal\ab_board\BoardManager;
use Drupal\ab_board\Entity\Task;
use Drupal\ab_board\TaskManager;
use Drupal\ab_core\Authorization\ActorContext;
use Drupal\ab_core\Authorization\HumanActorContextFactory;
use Drupal\ab_core\Authorization\ScopedOperationDeniedException;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Authorization\WorkspacePermission;
use Drupal\ab_core\Entity\Workspace;
use Drupal\ab_core\WorkspaceCreator;
use Drupal\ab_document\DocumentRejectedException;
use Drupal\ab_document\DocumentService;
use Drupal\ab_document\DocumentVersionConflictException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;

/**
 * Verifies board documents, revisions, archive and task links.
 *
 * @group ab_document
 */
class DocumentServiceKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'ab_core',
    'ab_event',
    'ab_board',
    'ab_agent',
    'ab_document',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('ab_workspace');
    $this->installEntitySchema('ab_membership');
    $this->installEntitySchema('ab_board');
    $this->installEntitySchema('ab_task');
    $this->installEntitySchema('ab_agent');
    $this->installEntitySchema('ab_execution');
    $this->installSchema('ab_event', [
      'ab_workspace_sequence',
      'ab_event',
      'ab_outbox',
    ]);
    $this->installSchema('ab_board', ['ab_task_dependency']);
    $this->installSchema('ab_agent', [
      'ab_agent_board_grant',
      'ab_agent_token',
      'ab_execution_lease',
    ]);
    $this->installSchema('ab_document', [
      'ab_document',
      'ab_document_revision',
      'ab_task_document',
    ]);
  }

  /**
   * A revision stays immutable, archive is human, and secrets are refused.
   */
  public function testReviseArchiveAndSecret(): void {
    [$ada, $workspace, $board] = $this->fixture('Revisao');
    $human = $this->human($ada, $workspace);
    $created = $this->documents()->create($human, [
      'title' => 'Arquitetura do quadro',
      'content_markdown' => 'O claim é atômico.',
      'board_id' => (string) $board->uuid(),
    ]);
    $this->assertSame('published', $created->status);
    $this->assertSame('arquitetura-do-quadro', $created->slug);
    $this->assertSame(1, $created->version);
    $this->assertSame('human', $created->authorType);
    $this->assertSame((string) $ada->id(), $created->authorId);

    $revised = $this->documents()->revise($human, $created->uuid, [
      'content_markdown' => 'O claim continua atômico.',
      'change_reason' => 'Precisão',
    ], 1);
    $this->assertSame(2, $revised->version);
    $this->assertSame(2, $revised->revisionVersion);
    $revisions = $this->documents()->listRevisions($human, $created->uuid);
    $this->assertCount(2, $revisions);
    $this->assertSame('O claim é atômico.', $revisions[1]['content_markdown']);

    try {
      $this->documents()->revise($human, $created->uuid, [
        'content_markdown' => 'Tarde demais.',
      ], 1);
      $this->fail('A stale document version was accepted.');
    }
    catch (DocumentVersionConflictException) {
      $this->assertSame(2, $this->documents()->get($human, $created->uuid)->version);
    }

    $this->setCurrentUser($ada);
    $agent = $this->agents()->create($workspace, 'Escritor', '', '', TRUE, 1);
    $this->grants()->grant($agent, $board, [WorkspacePermission::READ, WorkspacePermission::WRITE]);
    $issued = $this->tokens()->issue($agent, [
      AgentTokenScope::DOCUMENTS_READ,
      AgentTokenScope::DOCUMENTS_WRITE,
    ]);
    $actor = new ActorContext(
      ActorContext::TYPE_AGENT,
      (string) $agent->uuid(),
      (string) $workspace->uuid(),
      [],
      $issued->publicId,
    );
    try {
      $this->documents()->archive($actor, $revised->uuid, $revised->version);
      $this->fail('An agent archived a visible document.');
    }
    catch (ScopedOperationDeniedException) {
      $this->assertSame('published', $this->documents()->get($actor, $revised->uuid)->status);
    }

    $archived = $this->documents()->archive($human, $revised->uuid, $revised->version);
    $this->assertSame('archived', $archived->status);
    $this->assertSame('archived', $this->documents()->get($actor, $archived->uuid)->status);
    $listed = $this->documents()->listBoard($actor, (string) $board->uuid());
    $this->assertSame([], $listed);
    $archivedList = $this->documents()->listBoard($human, (string) $board->uuid(), 'archived');
    $this->assertSame($archived->uuid, $archivedList[0]['id']);

    try {
      $this->documents()->create($human, [
        'title' => 'Segredo',
        'content_markdown' => "password = hunter2",
        'board_id' => (string) $board->uuid(),
      ]);
      $this->fail('A secret was stored in a document.');
    }
    catch (DocumentRejectedException) {
      $this->assertSame([], $this->documents()->listBoard($human, (string) $board->uuid()));
    }
  }

  /**
   * A missing grant is 404. A missing scope is 403. Another board stays out.
   */
  public function testAgentIsolation(): void {
    [$ada, $workspace, $board] = $this->fixture('Isolado');
    $human = $this->human($ada, $workspace);
    $hiddenBoard = $this->boards()->create($workspace, 'Sem grant', '');
    $visible = $this->documents()->create($human, [
      'title' => 'Visível',
      'content_markdown' => 'Com grant.',
      'board_id' => (string) $board->uuid(),
    ]);
    $hidden = $this->documents()->create($human, [
      'title' => 'Oculto',
      'content_markdown' => 'Sem grant.',
      'board_id' => (string) $hiddenBoard->uuid(),
    ]);
    $this->setCurrentUser($ada);
    $agent = $this->agents()->create($workspace, 'Leitor', '', '', TRUE, 1);
    $this->grants()->grant($agent, $board, [WorkspacePermission::READ, WorkspacePermission::WRITE]);
    $narrow = $this->tokens()->issue($agent, [AgentTokenScope::TASKS_READ]);
    $withoutScope = new ActorContext(
      ActorContext::TYPE_AGENT,
      (string) $agent->uuid(),
      (string) $workspace->uuid(),
      [],
      $narrow->publicId,
    );
    try {
      $this->documents()->get($withoutScope, $visible->uuid);
      $this->fail('An agent without documents:read loaded a document.');
    }
    catch (AgentAccessDeniedException) {
      $this->assertSame('published', $visible->status);
    }

    $issued = $this->tokens()->issue($agent, [AgentTokenScope::DOCUMENTS_READ]);
    $actor = new ActorContext(
      ActorContext::TYPE_AGENT,
      (string) $agent->uuid(),
      (string) $workspace->uuid(),
      [],
      $issued->publicId,
    );
    $this->assertSame($visible->uuid, $this->documents()->get($actor, $visible->uuid)->uuid);
    try {
      $this->documents()->get($actor, $hidden->uuid);
      $this->fail('An agent read a document without a board grant.');
    }
    catch (ScopedResourceNotFoundException) {
      $this->assertSame('Oculto', $hidden->title);
    }
    try {
      $this->documents()->listBoard($actor, (string) $hiddenBoard->uuid());
      $this->fail('An agent listed a board without a grant.');
    }
    catch (ScopedResourceNotFoundException) {
      $this->assertCount(1, $this->documents()->listBoard($actor, (string) $board->uuid()));
    }
  }

  /**
   * A task keeps an explicit list of documents from the same board.
   */
  public function testTaskLinksStayOnTheBoard(): void {
    [$ada, $workspace, $board] = $this->fixture('Vinculo');
    $human = $this->human($ada, $workspace);
    $other = $this->boards()->create($workspace, 'Outro quadro', '');
    $task = $this->tasks()->create($board, ['title' => 'Implementar o fluxo']);
    $first = $this->documents()->create($human, [
      'title' => 'Fluxo',
      'content_markdown' => 'Passos do claim.',
      'board_id' => (string) $board->uuid(),
    ]);
    $second = $this->documents()->create($human, [
      'title' => 'Limites',
      'content_markdown' => 'No máximo dez.',
      'board_id' => (string) $board->uuid(),
    ]);
    $foreign = $this->documents()->create($human, [
      'title' => 'Outro',
      'content_markdown' => 'Não entra.',
      'board_id' => (string) $other->uuid(),
    ]);

    $linked = $this->documents()->replaceTaskDocuments($human, $task, [$first->uuid, $second->uuid], 1);
    $this->assertSame(2, (int) $linked->get('version')->getString());
    $summaries = $this->documents()->summariesForTask($human, (string) $task->uuid());
    $this->assertSame([$first->uuid, $second->uuid], array_column($summaries, 'id'));

    $unchanged = $this->documents()->replaceTaskDocuments($human, $linked, [$second->uuid, $first->uuid], 2);
    $this->assertSame(2, (int) $unchanged->get('version')->getString());

    $cleared = $this->documents()->replaceTaskDocuments($human, $unchanged, [], 2);
    $this->assertSame(3, (int) $cleared->get('version')->getString());
    $this->assertSame([], $this->documents()->summariesForTask($human, (string) $task->uuid()));

    $again = $this->documents()->replaceTaskDocuments($human, $cleared, [$first->uuid], 3);
    try {
      $this->documents()->replaceTaskDocuments($human, $again, [$foreign->uuid], 4);
      $this->fail('A document from another board was linked.');
    }
    catch (DocumentRejectedException) {
      $this->assertSame([$first->uuid], array_column($this->documents()->summariesForTask($human, (string) $task->uuid()), 'id'));
    }

    $archived = $this->documents()->archive($human, $second->uuid, $second->version);
    try {
      $this->documents()->replaceTaskDocuments($human, $again, [$archived->uuid], 4);
      $this->fail('An archived document was linked.');
    }
    catch (DocumentRejectedException) {
      $this->assertSame('archived', $archived->status);
    }

    $this->setCurrentUser($ada);
    $agent = $this->agents()->create($workspace, 'Sem outro', '', '', TRUE, 1);
    $this->grants()->grant($agent, $board, [WorkspacePermission::READ, WorkspacePermission::WRITE]);
    $issued = $this->tokens()->issue($agent, [AgentTokenScope::DOCUMENTS_READ]);
    $actor = new ActorContext(
      ActorContext::TYPE_AGENT,
      (string) $agent->uuid(),
      (string) $workspace->uuid(),
      [],
      $issued->publicId,
    );
    try {
      $this->documents()->replaceTaskDocuments($actor, $again, [$foreign->uuid], 4);
      $this->fail('An invisible document was linked.');
    }
    catch (ScopedResourceNotFoundException) {
      $this->assertInstanceOf(Task::class, $again);
    }
  }

  /**
   * Creates owner, workspace and board fixtures.
   *
   * @return array{0: \Drupal\user\Entity\User, 1: \Drupal\ab_core\Entity\Workspace, 2: \Drupal\ab_board\Entity\Board}
   *   Owner, workspace and board.
   */
  private function fixture(string $name): array {
    $ada = $this->createUserAccount(strtolower($name), strtolower($name) . '@example.com');
    $workspace = $this->creator()->create($ada, $name, 'America/Sao_Paulo');
    $this->setCurrentUser($ada);
    $board = $this->boards()->create($workspace, 'Quadro ' . $name, '');
    return [$ada, $workspace, $board];
  }

  /**
   * Builds a human ActorContext for the workspace.
   */
  private function human(UserInterface $user, Workspace $workspace): ActorContext {
    $this->setCurrentUser($user);
    $factory = $this->container->get(HumanActorContextFactory::class);
    $this->assertInstanceOf(HumanActorContextFactory::class, $factory);
    return $factory->create($workspace);
  }

  /**
   * Loads the document service.
   */
  private function documents(): DocumentService {
    $service = $this->container->get(DocumentService::class);
    $this->assertInstanceOf(DocumentService::class, $service);
    return $service;
  }

  /**
   * Loads the workspace creator.
   */
  private function creator(): WorkspaceCreator {
    $creator = $this->container->get(WorkspaceCreator::class);
    $this->assertInstanceOf(WorkspaceCreator::class, $creator);
    return $creator;
  }

  /**
   * Loads the board manager.
   */
  private function boards(): BoardManager {
    $manager = $this->container->get(BoardManager::class);
    $this->assertInstanceOf(BoardManager::class, $manager);
    return $manager;
  }

  /**
   * Loads the task manager.
   */
  private function tasks(): TaskManager {
    $manager = $this->container->get(TaskManager::class);
    $this->assertInstanceOf(TaskManager::class, $manager);
    return $manager;
  }

  /**
   * Loads the agent manager.
   */
  private function agents(): AgentManager {
    $manager = $this->container->get(AgentManager::class);
    $this->assertInstanceOf(AgentManager::class, $manager);
    return $manager;
  }

  /**
   * Loads the grant manager.
   */
  private function grants(): AgentGrantManager {
    $manager = $this->container->get(AgentGrantManager::class);
    $this->assertInstanceOf(AgentGrantManager::class, $manager);
    return $manager;
  }

  /**
   * Loads the token manager.
   */
  private function tokens(): AgentTokenManager {
    $manager = $this->container->get(AgentTokenManager::class);
    $this->assertInstanceOf(AgentTokenManager::class, $manager);
    return $manager;
  }

  /**
   * Creates an active user account.
   */
  private function createUserAccount(string $name, string $mail): User {
    $user = User::create([
      'name' => $name,
      'mail' => $mail,
      'status' => 1,
    ]);
    $user->save();
    return $user;
  }

  /**
   * Authenticates the account in the kernel.
   */
  private function setCurrentUser(UserInterface $user): void {
    $this->container->get('current_user')->setAccount($user);
  }

}
