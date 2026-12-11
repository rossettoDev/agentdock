<?php

declare(strict_types=1);

namespace Drupal\ab_ui\Controller;

use Drupal\ab_board\BoardRepository;
use Drupal\ab_board\Entity\Board;
use Drupal\ab_core\Authorization\MembershipScope;
use Drupal\ab_core\Authorization\WorkspacePermission;
use Drupal\ab_core\Entity\Workspace;
use Drupal\ab_ui\WorkspaceContext;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableRedirectResponse;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Lists and opens boards of the workspace selected in the session.
 */
final class BoardController implements ContainerInjectionInterface {

  use AutowireTrait;
  use StringTranslationTrait;

  public function __construct(
    private readonly BoardRepository $boards,
    private readonly WorkspaceContext $context,
    private readonly MembershipScope $scope,
    private readonly AccountInterface $currentUser,
    private readonly Connection $database,
  ) {}

  /**
   * Lists boards of the selected workspace.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function listing(): array {
    $workspace = $this->context->workspace();
    if (!$workspace instanceof Workspace) {
      return [
        '#theme' => 'ab_ui_board_list',
        '#workspace_label' => NULL,
        '#add_url' => '',
        '#items' => [],
        '#active_count' => 0,
        '#archived_count' => 0,
        '#cache' => $this->cacheMeta(NULL),
      ];
    }
    $can_manage = $this->scope->allows(
      $this->currentUser,
      $workspace,
      WorkspacePermission::MANAGE_BOARDS,
    );
    $boards = $this->boards->accessibleBoards($workspace);
    $ids = [];
    foreach ($boards as $board) {
      if ($board->id() !== NULL) {
        $ids[] = (int) $board->id();
      }
    }
    $tasks = $this->taskCounts($workspace, $ids);
    $items = [];
    $active = 0;
    $archived = 0;
    foreach ($boards as $board) {
      $is_archived = (int) $board->get('archived')->getString() === 1;
      if ($is_archived) {
        $archived++;
      }
      else {
        $active++;
      }
      $count = $tasks[(int) $board->id()] ?? 0;
      $name = (string) $board->label();
      $description = trim($board->get('description')->getString());
      $same_name = $description !== ''
        && mb_strtolower($description) === mb_strtolower($name);
      $changed_at = (int) $board->get('changed')->getString();
      $changed = $this->formatWhen($workspace, $changed_at);
      $items[] = [
        'label' => $name,
        'description' => $description,
        'show_description' => $description !== '' && !$same_name,
        'url' => Url::fromRoute('ab_ui.board_tasks', [
          'uuid' => $board->uuid(),
        ])->toString(),
        'archived' => $is_archived,
        'mark' => mb_strtoupper(mb_substr($name, 0, 1)),
        'tone' => count($items) % 6,
        'tasks' => (string) $count,
        'tasks_label' => (string) $this->formatPlural($count, '1 tarefa', '@count tarefas'),
        'changed' => $changed_at,
        'updated_label' => $changed === ''
          ? ''
          : (string) $this->t('Atualizado em @date', ['@date' => $changed]),
      ];
    }
    return [
      '#theme' => 'ab_ui_board_list',
      '#workspace_label' => (string) $workspace->label(),
      '#add_url' => $can_manage ? Url::fromRoute('ab_ui.board_add')->toString() : '',
      '#items' => $items,
      '#active_count' => $active,
      '#archived_count' => $archived,
      '#attached' => [
        'library' => ['ab_ui/board_list'],
      ],
      '#cache' => $this->cacheMeta($workspace),
    ];
  }

  /**
   * Sends a readable board to its task page.
   *
   * A board outside the selected workspace stays 404. The name,
   * description and archive action are on the task page.
   */
  public function view(string $uuid): CacheableRedirectResponse {
    $board = $this->loadVisible($uuid);
    $response = new CacheableRedirectResponse(Url::fromRoute('ab_ui.board_tasks', [
      'uuid' => $board->uuid(),
    ])->toString());
    $cache = (new CacheableMetadata())
      ->addCacheContexts(['user', 'ab_memberships', 'ab_workspace']);
    $response->addCacheableDependency($cache);
    return $response;
  }

  /**
   * Loads a readable board or answers 404.
   */
  private function loadVisible(string $uuid): Board {
    $board = $this->boards->loadAccessibleByUuid($uuid);
    if ($board instanceof Board) {
      return $board;
    }
    $cache = (new CacheableMetadata())
      ->addCacheContexts(['user', 'ab_memberships', 'ab_workspace'])
      ->addCacheTags(['ab_membership_list:' . $this->currentUser->id()]);
    throw new CacheableNotFoundHttpException($cache);
  }

  /**
   * Counts stored tasks per board, including cancelled ones.
   *
   * @param \Drupal\ab_core\Entity\Workspace $workspace
   *   Workspace selected in the session.
   * @param list<int> $ids
   *   Board ids in the selected workspace.
   *
   * @return array<int, int>
   *   Task totals keyed by board id.
   */
  private function taskCounts(Workspace $workspace, array $ids): array {
    if ($ids === [] || $workspace->id() === NULL) {
      return [];
    }
    $query = $this->database->select('ab_task', 't');
    $query->addField('t', 'board');
    $query->addExpression('COUNT(*)', 'n');
    $query->condition('workspace', (int) $workspace->id());
    $query->condition('board', $ids, 'IN');
    $query->groupBy('board');
    $counts = [];
    foreach ($query->execute() as $row) {
      if (!is_object($row)) {
        continue;
      }
      $counts[(int) $row->board] = (int) $row->n;
    }
    return $counts;
  }

  /**
   * Formats a timestamp in the workspace timezone.
   */
  private function formatWhen(Workspace $workspace, int $timestamp): string {
    if ($timestamp <= 0) {
      return '';
    }
    $timezone = $workspace->get('timezone')->getString();
    try {
      $zone = new \DateTimeZone($timezone === '' ? 'America/Sao_Paulo' : $timezone);
    }
    catch (\Exception) {
      $zone = new \DateTimeZone('America/Sao_Paulo');
    }
    return (new \DateTimeImmutable('@' . $timestamp))
      ->setTimezone($zone)
      ->format('d/m/Y');
  }

  /**
   * Cache metadata for one workspace list.
   *
   * @return array<string, mixed>
   *   Render cache metadata.
   */
  private function cacheMeta(?Workspace $workspace): array {
    $tags = ['ab_membership_list:' . $this->currentUser->id()];
    if ($workspace instanceof Workspace && $workspace->id() !== NULL) {
      $tags[] = 'ab_workspace_boards:' . $workspace->id();
      $tags[] = 'ab_workspace_tasks:' . $workspace->id();
    }
    return [
      'contexts' => ['user', 'ab_memberships', 'ab_workspace'],
      'tags' => $tags,
    ];
  }

}
