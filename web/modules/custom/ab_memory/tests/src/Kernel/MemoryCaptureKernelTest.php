<?php

declare(strict_types=1);

namespace Drupal\Tests\ab_memory\Kernel;

use Drupal\ab_agent\AgentGrantManager;
use Drupal\ab_agent\AgentManager;
use Drupal\ab_agent\AgentTokenManager;
use Drupal\ab_agent\AgentTokenScope;
use Drupal\ab_agent\Entity\Agent;
use Drupal\ab_agent\Entity\Execution;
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
use Drupal\ab_memory\MemoryCapture;
use Drupal\ab_memory\MemoryRejectedException;
use Drupal\ab_memory\MemoryService;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;

/**
 * Verifies assisted capture publishes once and skips duplicates.
 *
 * @group ab_memory
 */
class MemoryCaptureKernelTest extends KernelTestBase {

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
    'ab_memory',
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
    $this->installSchema('ab_memory', [
      'ab_memory_entry',
      'ab_memory_revision',
      'ab_memory_source',
      'ab_memory_link',
      'ab_memory_search_index',
      'ab_memory_embedding',
    ]);
  }

  /**
   * A delivery and an event are published once; a copy does not create another.
   */
  public function testCapturePublishesOnceAndSkipsDuplicates(): void {
    [$ada, $workspace, $board] = $this->fixture('Captura');
    $human = $this->human($ada, $workspace);
    $agent = $this->agents()->create($workspace, 'Runner', '', '', TRUE, 1);
    $this->grants()->grant($agent, $board, [
      WorkspacePermission::READ,
      WorkspacePermission::WRITE,
    ]);
    $issued = $this->tokens()->issue($agent, [
      AgentTokenScope::MEMORY_READ,
      AgentTokenScope::MEMORY_WRITE,
    ]);
    $actor = new ActorContext(
      ActorContext::TYPE_AGENT,
      (string) $agent->uuid(),
      (string) $workspace->uuid(),
      [],
      $issued->publicId,
    );
    $task = $this->tasks()->create($board, ['title' => 'Registrar a origem']);
    $execution = $this->execution($workspace, $task, $agent, 'submitted', 'A entrega registra capturaentrega no quadro.');

    $first = $this->capture()->captureExecution($actor, (string) $execution->uuid());
    $this->assertTrue($first->created);
    $this->assertSame('published', $first->record->status);
    $this->assertSame('lesson', $first->record->kind);
    $this->assertSame('agent', $first->record->authorType);
    $this->assertSame((string) $agent->uuid(), $first->record->authorId);
    $this->assertSame('execution', $first->record->sourceType);
    $this->assertSame((string) $execution->uuid(), $first->record->sourceId);
    $this->assertSame(1, $this->entryCount());

    $again = $this->capture()->captureExecution($actor, (string) $execution->uuid());
    $this->assertFalse($again->created);
    $this->assertSame($first->record->uuid, $again->record->uuid);
    $this->assertSame('published', $again->record->status);
    $this->assertSame(1, $this->entryCount());

    $copy = $this->execution($workspace, $task, $agent, 'submitted', 'A entrega registra capturaentrega no quadro.');
    $duplicate = $this->capture()->captureExecution($actor, (string) $copy->uuid());
    $this->assertFalse($duplicate->created);
    $this->assertSame($first->record->uuid, $duplicate->record->uuid);
    $this->assertSame(1, $this->entryCount());

    $hits = $this->memory()->listVisible($actor, ['q' => 'capturaentrega']);
    $this->assertCount(1, $hits);
    $this->assertSame($first->record->uuid, $hits[0]->uuid);

    $running = $this->execution($workspace, $task, $agent, 'running', 'Ainda sem entrega.');
    try {
      $this->capture()->captureExecution($actor, (string) $running->uuid());
      $this->fail('A running execution was captured.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame(1, $this->entryCount());
    }

    try {
      $this->capture()->captureExecution($actor, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
      $this->fail('A missing execution was captured.');
    }
    catch (ScopedResourceNotFoundException) {
      $this->assertSame(1, $this->entryCount());
    }

    $eventId = (string) $this->container->get('database')->select('ab_event', 'e')
      ->fields('e', ['event_id'])
      ->condition('type', 'task.created')
      ->condition('resource_id', (string) $task->uuid())
      ->execute()
      ->fetchField();
    $this->assertNotSame('', $eventId);
    $fromEvent = $this->capture()->captureEvent($actor, $eventId);
    $this->assertTrue($fromEvent->created);
    $this->assertSame('published', $fromEvent->record->status);
    $this->assertSame('task', $fromEvent->record->sourceType);
    $this->assertSame(2, $this->entryCount());
    $eventAgain = $this->capture()->captureEvent($actor, $eventId);
    $this->assertFalse($eventAgain->created);
    $this->assertSame($fromEvent->record->uuid, $eventAgain->record->uuid);
    $this->assertSame(2, $this->entryCount());
    $eventHits = $this->memory()->listVisible($human, ['q' => 'tarefa']);
    $this->assertCount(1, $eventHits);
    $this->assertSame($fromEvent->record->uuid, $eventHits[0]->uuid);

    $secret = $this->execution($workspace, $task, $agent, 'submitted', "password=hunter2\n");
    try {
      $this->capture()->captureExecution($actor, (string) $secret->uuid());
      $this->fail('A secret delivery was stored.');
    }
    catch (MemoryRejectedException) {
      $this->assertSame(2, $this->entryCount());
    }
  }

  /**
   * Archiving a capture drops it from search and keeps the revision.
   */
  public function testArchiveDropsSearchAndLeavesNoDraft(): void {
    [$ada, $workspace, $board] = $this->fixture('Retirada');
    $human = $this->human($ada, $workspace);
    $agent = $this->agents()->create($workspace, 'Runner', '', '', TRUE, 1);
    $this->grants()->grant($agent, $board, [
      WorkspacePermission::READ,
      WorkspacePermission::WRITE,
    ]);
    $issued = $this->tokens()->issue($agent, [
      AgentTokenScope::MEMORY_READ,
      AgentTokenScope::MEMORY_WRITE,
    ]);
    $actor = new ActorContext(
      ActorContext::TYPE_AGENT,
      (string) $agent->uuid(),
      (string) $workspace->uuid(),
      [],
      $issued->publicId,
    );
    $task = $this->tasks()->create($board, ['title' => 'Retirar da busca']);
    $execution = $this->execution($workspace, $task, $agent, 'submitted', 'A entrega registra retiradabusca no quadro.');
    $captured = $this->capture()->captureExecution($actor, (string) $execution->uuid());
    $this->assertTrue($captured->created);
    $this->assertSame('published', $captured->record->status);
    $this->assertSame(1, $this->revisionCount($captured->record->uuid));
    $hits = $this->memory()->listVisible($human, ['q' => 'retiradabusca']);
    $this->assertCount(1, $hits);

    try {
      $this->memory()->archive($actor, $captured->record->uuid, $captured->record->version);
      $this->fail('An agent archived memory.');
    }
    catch (ScopedOperationDeniedException) {
      $this->assertSame('published', $this->memory()->get($human, $captured->record->uuid)->status);
    }

    $archived = $this->memory()->archive($human, $captured->record->uuid, $captured->record->version);
    $this->assertSame('archived', $archived->status);
    $this->assertSame($captured->record->contentMarkdown, $archived->contentMarkdown);
    $this->assertSame(1, $this->revisionCount($archived->uuid));
    $this->assertSame(0, $this->draftCount());
    $this->assertSame(1, $this->entryCount());
    $this->assertSame([], $this->memory()->listVisible($human, ['q' => 'retiradabusca']));
    $kept = $this->memory()->get($human, $archived->uuid);
    $this->assertSame('archived', $kept->status);
    $this->assertSame($captured->record->contentMarkdown, $kept->contentMarkdown);

    $again = $this->capture()->captureExecution($actor, (string) $execution->uuid());
    $this->assertFalse($again->created);
    $this->assertSame($archived->uuid, $again->record->uuid);
    $this->assertSame('archived', $again->record->status);
    $this->assertSame(1, $this->entryCount());
    $this->assertSame(0, $this->draftCount());
    $this->assertSame([], $this->memory()->listVisible($human, ['q' => 'retiradabusca']));
  }

  /**
   * Creates owner, workspace and board fixtures.
   *
   * @return array{0: \Drupal\user\Entity\User, 1: \Drupal\ab_core\Entity\Workspace, 2: \Drupal\ab_board\Entity\Board}
   *   Owner, workspace and board.
   */
  private function fixture(string $name): array {
    $ada = User::create([
      'name' => strtolower($name),
      'mail' => strtolower($name) . '@example.com',
      'status' => 1,
    ]);
    $ada->save();
    $workspace = $this->creator()->create($ada, $name, 'America/Sao_Paulo');
    $this->container->get('current_user')->setAccount($ada);
    $board = $this->boards()->create($workspace, 'Quadro ' . $name, '');
    return [$ada, $workspace, $board];
  }

  /**
   * Builds a human ActorContext for the workspace.
   */
  private function human(UserInterface $user, Workspace $workspace): ActorContext {
    $this->container->get('current_user')->setAccount($user);
    $factory = $this->container->get(HumanActorContextFactory::class);
    $this->assertInstanceOf(HumanActorContextFactory::class, $factory);
    return $factory->create($workspace);
  }

  /**
   * Stores one execution row for a task.
   */
  private function execution(Workspace $workspace, Task $task, Agent $agent, string $status, string $summary): Execution {
    $execution = Execution::create([
      'workspace' => $workspace->id(),
      'task' => $task->id(),
      'agent' => $agent->id(),
      'status' => $status,
      'lease_expires_at' => 1800000000,
      'started_at' => 1800000000,
      'attempt' => 1,
      'result_summary' => $summary,
      'failure_code' => '',
      'version' => 1,
    ]);
    $execution->save();
    $this->assertInstanceOf(Execution::class, $execution);
    return $execution;
  }

  /**
   * Loads the capture service.
   */
  private function capture(): MemoryCapture {
    $capture = $this->container->get(MemoryCapture::class);
    $this->assertInstanceOf(MemoryCapture::class, $capture);
    return $capture;
  }

  /**
   * Loads the memory service.
   */
  private function memory(): MemoryService {
    $service = $this->container->get(MemoryService::class);
    $this->assertInstanceOf(MemoryService::class, $service);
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
   * Counts revisions of one memory entry.
   */
  private function revisionCount(string $memoryUuid): int {
    $entryId = (int) $this->container->get('database')->select('ab_memory_entry', 'e')
      ->fields('e', ['id'])
      ->condition('uuid', $memoryUuid)
      ->execute()
      ->fetchField();
    return (int) $this->container->get('database')->select('ab_memory_revision', 'r')
      ->condition('entry_id', $entryId)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Counts entries left in draft.
   */
  private function draftCount(): int {
    return (int) $this->container->get('database')->select('ab_memory_entry', 'e')
      ->condition('status', 'draft')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Counts memory entries.
   */
  private function entryCount(): int {
    return (int) $this->container->get('database')->select('ab_memory_entry', 'e')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

}
