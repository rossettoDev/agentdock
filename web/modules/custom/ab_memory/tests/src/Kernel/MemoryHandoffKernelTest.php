<?php

declare(strict_types=1);

namespace Drupal\Tests\ab_memory\Kernel;

use Drupal\ab_agent\AgentGrantManager;
use Drupal\ab_agent\AgentManager;
use Drupal\ab_agent\AgentTokenManager;
use Drupal\ab_agent\AgentTokenScope;
use Drupal\ab_board\BoardManager;
use Drupal\ab_core\Authorization\ActorContext;
use Drupal\ab_core\Authorization\HumanActorContextFactory;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Authorization\WorkspacePermission;
use Drupal\ab_core\Entity\Workspace;
use Drupal\ab_core\WorkspaceCreator;
use Drupal\ab_memory\MemoryExport;
use Drupal\ab_memory\MemoryHandoff;
use Drupal\ab_memory\MemoryRejectedException;
use Drupal\ab_memory\MemoryService;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;

/**
 * Covers handoff recovery, personal isolation and export restore.
 *
 * @group ab_memory
 */
class MemoryHandoffKernelTest extends KernelTestBase {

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
      'ab_memory_handoff',
    ]);
  }

  /**
   * One session recovers only its own summary, and the export can be restored.
   */
  public function testHandoffIsolationAndExportRestore(): void {
    [$ada, $workspace, $visible] = $this->fixture('Handoff');
    $human = $this->human($ada, $workspace);
    $hidden = $this->boards()->create($workspace, 'Quadro oculto', '');
    $agent = $this->agents()->create($workspace, 'Receptor', '', '', TRUE, 1);
    $this->grants()->grant($agent, $visible, [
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
    try {
      $this->handoff()->open($human, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', "password=hunter2\n", []);
      $this->fail('A secret summary was stored.');
    }
    catch (MemoryRejectedException) {
      $this->assertSame(0, $this->handoffCount());
    }

    $kept = $this->memory()->createDraft($human, [
      'title' => 'Visível',
      'content_markdown' => 'Texto que volta na restauracao.',
      'kind' => 'fact',
      'board_id' => (string) $visible->uuid(),
    ]);
    $private = $this->memory()->createDraft($human, [
      'title' => 'Oculta',
      'content_markdown' => 'Nota pessoal de outro quadro.',
      'kind' => 'fact',
      'board_id' => (string) $hidden->uuid(),
    ]);
    $first = $this->handoff()->open($human, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'nota da sessao A', [
      $kept->uuid,
      $private->uuid,
    ]);
    $second = $this->handoff()->open($human, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'nota da sessao B', []);
    try {
      $this->handoff()->open($human, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'outra nota', []);
      $this->fail('A second open handoff was stored.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame(2, $this->handoffCount());
    }
    try {
      $this->handoff()->accept($human, $first['id']);
      $this->fail('The owner accepted the handoff.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame('open', $first['status']);
    }

    $recovered = $this->handoff()->accept($actor, $first['id']);
    $this->assertSame('accepted', $recovered['status']);
    $this->assertSame('nota da sessao A', $recovered['summary']);
    $this->assertSame([$kept->uuid], $recovered['memory_ids']);
    $this->assertNotContains($private->uuid, $recovered['memory_ids']);
    $this->assertStringNotContainsString('nota da sessao B', (string) json_encode($recovered));
    $this->assertStringNotContainsString('lease_token', (string) json_encode($recovered));
    $this->assertSame('nota da sessao B', $second['summary']);
    try {
      $this->handoff()->accept($actor, $first['id']);
      $this->fail('A second acceptor received the handoff.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame('accepted', $recovered['status']);
    }

    $bundle = $this->exporter()->export($actor);
    $this->removeMemory($kept->uuid);
    $restored = $this->exporter()->restore($actor, $bundle);
    $this->assertSame(1, $restored['created']);
    $this->assertSame(0, $restored['kept']);
    $again = $this->memory()->get($actor, $kept->uuid);
    $this->assertSame('published', $again->status);
    $this->assertSame('Texto que volta na restauracao.', $again->contentMarkdown);
    $repeat = $this->exporter()->restore($actor, $bundle);
    $this->assertSame(0, $repeat['created']);
    $this->assertSame(1, $repeat['kept']);

    $hiddenBundle = $this->exporter()->export($human);
    $onlyHidden = $hiddenBundle;
    $onlyHidden['entries'] = array_values(array_filter(
      $hiddenBundle['entries'],
      static fn (array $entry): bool => $entry['id'] === $private->uuid,
    ));
    $this->removeMemory($private->uuid);
    $before = $this->entryCount();
    try {
      $this->exporter()->restore($actor, $onlyHidden);
      $this->fail('An agent restored a board they cannot read.');
    }
    catch (ScopedResourceNotFoundException) {
      $this->assertSame($before, $this->entryCount());
    }
    try {
      $this->memory()->get($actor, $private->uuid);
      $this->fail('The hidden memory was readable after restore.');
    }
    catch (ScopedResourceNotFoundException) {
      $this->assertSame($before, $this->entryCount());
    }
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
   * Deletes one memory so the export can be restored.
   */
  private function removeMemory(string $uuid): void {
    $database = $this->container->get('database');
    $entryId = (int) $database->select('ab_memory_entry', 'e')
      ->fields('e', ['id'])
      ->condition('uuid', $uuid)
      ->execute()
      ->fetchField();
    foreach (['ab_memory_embedding', 'ab_memory_search_index', 'ab_memory_source', 'ab_memory_revision'] as $table) {
      $database->delete($table)->condition('entry_id', $entryId)->execute();
    }
    $database->delete('ab_memory_entry')->condition('id', $entryId)->execute();
  }

  /**
   * Counts handoff rows.
   */
  private function handoffCount(): int {
    return (int) $this->container->get('database')->select('ab_memory_handoff', 'h')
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

  /**
   * Loads the handoff service.
   */
  private function handoff(): MemoryHandoff {
    $handoff = $this->container->get(MemoryHandoff::class);
    $this->assertInstanceOf(MemoryHandoff::class, $handoff);
    return $handoff;
  }

  /**
   * Loads the export service.
   */
  private function exporter(): MemoryExport {
    $export = $this->container->get(MemoryExport::class);
    $this->assertInstanceOf(MemoryExport::class, $export);
    return $export;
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

}
