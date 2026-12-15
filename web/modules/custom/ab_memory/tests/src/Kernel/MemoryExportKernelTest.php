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
use Drupal\ab_core\Authorization\WorkspacePermission;
use Drupal\ab_core\Entity\Workspace;
use Drupal\ab_core\WorkspaceCreator;
use Drupal\ab_memory\MemoryExport;
use Drupal\ab_memory\MemoryService;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;

/**
 * Verifies the Markdown export matches the chosen manifest format.
 *
 * @group ab_memory
 */
class MemoryExportKernelTest extends KernelTestBase {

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
   * The agent receives only the published board memory, and the hash matches.
   */
  public function testExportMatchesManifestAndHidesOtherBoards(): void {
    [$ada, $workspace, $visible] = $this->fixture('Exporta');
    $human = $this->human($ada, $workspace);
    $hidden = $this->boards()->create($workspace, 'Outro quadro', '');
    $agent = $this->agents()->create($workspace, 'Runner', '', '', TRUE, 1);
    $this->grants()->grant($agent, $visible, [
      WorkspacePermission::READ,
      WorkspacePermission::WRITE,
    ]);
    $issued = $this->tokens()->issue($agent, [AgentTokenScope::MEMORY_READ]);
    $actor = new ActorContext(
      ActorContext::TYPE_AGENT,
      (string) $agent->uuid(),
      (string) $workspace->uuid(),
      [],
      $issued->publicId,
    );
    $kept = $this->memory()->createDraft($human, [
      'title' => 'Visível',
      'content_markdown' => 'Texto exportavel da memoria.',
      'kind' => 'fact',
      'board_id' => (string) $visible->uuid(),
    ]);
    $this->memory()->createDraft($human, [
      'title' => 'Oculta',
      'content_markdown' => 'Não entra no pacote do agente.',
      'kind' => 'fact',
      'board_id' => (string) $hidden->uuid(),
    ]);
    $archived = $this->memory()->createDraft($human, [
      'title' => 'Arquivada',
      'content_markdown' => 'Sai da exportação padrão.',
      'kind' => 'fact',
      'board_id' => (string) $visible->uuid(),
    ]);
    $this->memory()->archive($human, $archived->uuid, $archived->version);

    $bundle = $this->exporter()->export($actor);
    $this->exporter()->assertCompatible($bundle);
    $this->assertSame(MemoryExport::FORMAT, $bundle['format']);
    $this->assertSame((string) $workspace->uuid(), $bundle['workspace_id']);
    $this->assertCount(1, $bundle['entries']);
    $entry = $bundle['entries'][0];
    $this->assertSame($kept->uuid, $entry['id']);
    $this->assertSame('published', $entry['status']);
    $this->assertSame('Texto exportavel da memoria.', $bundle['files'][$entry['path']]);
    $encoded = json_encode($bundle, JSON_THROW_ON_ERROR);
    $this->assertStringNotContainsString('lease_token', $encoded);
    $this->assertStringNotContainsString('bearer', $encoded);

    $bundle['files'][$entry['path']] = 'alterado';
    try {
      $this->exporter()->assertCompatible($bundle);
      $this->fail('A tampered export was accepted.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame(MemoryExport::FORMAT, $bundle['format']);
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
