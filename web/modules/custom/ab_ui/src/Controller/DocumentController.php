<?php

declare(strict_types=1);

namespace Drupal\ab_ui\Controller;

use Drupal\ab_board\BoardRepository;
use Drupal\ab_board\Entity\Board;
use Drupal\ab_core\Authorization\HumanActorContextFactory;
use Drupal\ab_core\Authorization\MembershipScope;
use Drupal\ab_core\Authorization\ScopedOperationDeniedException;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Authorization\WorkspacePermission;
use Drupal\ab_core\Entity\Workspace;
use Drupal\ab_document\DocumentService;
use Drupal\ab_ui\Form\DocumentArchiveForm;
use Drupal\ab_ui\TaskMarkdown;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Http\Exception\CacheableAccessDeniedHttpException;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lists and opens architecture documents of one board.
 */
final class DocumentController implements ContainerInjectionInterface {

  use AutowireTrait;
  use StringTranslationTrait;

  public function __construct(
    private readonly BoardRepository $boards,
    private readonly DocumentService $documents,
    private readonly HumanActorContextFactory $actors,
    private readonly MembershipScope $scope,
    private readonly TaskMarkdown $markdown,
    private readonly FormBuilderInterface $formBuilder,
    private readonly AccountInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Lists documents of one board.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function listing(string $uuid, Request $request): array {
    $board = $this->visibleBoard($uuid);
    $workspace = $this->workspaceOf($board);
    $actor = $this->actors->create($workspace);
    $status = $request->query->get('status') === 'archived' ? 'archived' : 'published';
    try {
      $rows = $this->documents->listBoard($actor, (string) $board->uuid(), $status);
    }
    catch (ScopedResourceNotFoundException) {
      throw new CacheableNotFoundHttpException($this->notFoundCache());
    }
    catch (ScopedOperationDeniedException) {
      throw new CacheableAccessDeniedHttpException($this->notFoundCache());
    }
    $canWrite = $this->scope->allows($this->currentUser, $workspace, WorkspacePermission::WRITE);
    $items = [];
    foreach ($rows as $row) {
      $items[] = [
        'title' => $row['title'],
        'slug' => $row['slug'],
        'status' => $row['status'] === 'archived' ? (string) $this->t('Arquivado') : (string) $this->t('Publicado'),
        'url' => Url::fromRoute('ab_ui.board_doc', [
          'uuid' => $board->uuid(),
          'document' => $row['id'],
        ])->toString(),
      ];
    }
    $cache = $this->cacheMeta($workspace);
    $cache['contexts'][] = 'url.query_args:status';
    return [
      '#theme' => 'ab_ui_document_list',
      '#board_label' => (string) $board->label(),
      '#items' => $items,
      '#empty' => $items === [],
      '#archived' => $status === 'archived',
      '#add_url' => $canWrite ? Url::fromRoute('ab_ui.board_docs_add', [
        'uuid' => $board->uuid(),
      ])->toString() : '',
      '#published_url' => Url::fromRoute('ab_ui.board_docs', [
        'uuid' => $board->uuid(),
      ])->toString(),
      '#archived_url' => Url::fromRoute('ab_ui.board_docs', [
        'uuid' => $board->uuid(),
      ], ['query' => ['status' => 'archived']])->toString(),
      '#back_url' => Url::fromRoute('ab_ui.board_tasks', [
        'uuid' => $board->uuid(),
      ])->toString(),
      '#cache' => $cache,
    ];
  }

  /**
   * Opens one document.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function view(string $uuid, string $document): array {
    $board = $this->visibleBoard($uuid);
    $workspace = $this->workspaceOf($board);
    $actor = $this->actors->create($workspace);
    try {
      $record = $this->documents->get($actor, $document);
    }
    catch (ScopedResourceNotFoundException) {
      throw new CacheableNotFoundHttpException($this->notFoundCache());
    }
    catch (ScopedOperationDeniedException) {
      throw new CacheableAccessDeniedHttpException($this->notFoundCache());
    }
    if ($record->boardUuid !== (string) $board->uuid()) {
      throw new CacheableNotFoundHttpException($this->notFoundCache());
    }
    $canWrite = $this->scope->allows($this->currentUser, $workspace, WorkspacePermission::WRITE);
    $html = $this->markdown->render($record->contentMarkdown);
    return [
      '#theme' => 'ab_ui_document_view',
      '#title' => $record->title,
      '#slug' => $record->slug,
      '#status' => $record->status === 'archived' ? (string) $this->t('Arquivado') : (string) $this->t('Publicado'),
      '#body' => $html === '' ? [] : ['#markup' => $html],
      '#edit_url' => $canWrite && $record->status === 'published' ? Url::fromRoute('ab_ui.board_doc_edit', [
        'uuid' => $board->uuid(),
        'document' => $record->uuid,
      ])->toString() : '',
      '#archive_form' => $canWrite && $record->status === 'published'
        ? $this->formBuilder->getForm(DocumentArchiveForm::class, (string) $board->uuid(), $record->uuid)
        : NULL,
      '#back_url' => Url::fromRoute('ab_ui.board_docs', [
        'uuid' => $board->uuid(),
      ])->toString(),
      '#cache' => $this->cacheMeta($workspace),
    ];
  }

  /**
   * Loads a readable board or answers 404.
   */
  private function visibleBoard(string $uuid): Board {
    $board = $this->boards->loadAccessibleByUuid($uuid);
    if ($board instanceof Board) {
      return $board;
    }
    throw new CacheableNotFoundHttpException($this->notFoundCache());
  }

  /**
   * Loads the workspace that owns a board.
   */
  private function workspaceOf(Board $board): Workspace {
    $workspace = $this->entityTypeManager->getStorage('ab_workspace')->load($board->get('workspace')->getString());
    if (!$workspace instanceof Workspace) {
      throw new CacheableNotFoundHttpException($this->notFoundCache());
    }
    return $workspace;
  }

  /**
   * Cache metadata for document pages.
   *
   * @return array<string, mixed>
   *   Render cache metadata.
   */
  private function cacheMeta(Workspace $workspace): array {
    $meta = [
      'contexts' => ['user', 'ab_memberships', 'ab_workspace'],
      'tags' => ['ab_membership_list:' . $this->currentUser->id()],
    ];
    if ($workspace->id() !== NULL) {
      $meta['tags'][] = 'ab_workspace_documents:' . $workspace->id();
    }
    return $meta;
  }

  /**
   * Cache metadata for a not-found response.
   */
  private function notFoundCache(): CacheableMetadata {
    return (new CacheableMetadata())
      ->addCacheContexts(['user', 'ab_memberships', 'ab_workspace'])
      ->addCacheTags(['ab_membership_list:' . $this->currentUser->id()]);
  }

}
