<?php

declare(strict_types=1);

namespace Drupal\ab_ui\Controller;

use Drupal\ab_board\BoardRepository;
use Drupal\ab_core\Authorization\ActorContext;
use Drupal\ab_core\Authorization\HumanActorContextFactory;
use Drupal\ab_core\Authorization\MembershipScope;
use Drupal\ab_core\Authorization\ScopedOperationDeniedException;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Authorization\WorkspacePermission;
use Drupal\ab_core\Entity\Workspace;
use Drupal\ab_memory\MemoryRecord;
use Drupal\ab_memory\MemoryService;
use Drupal\ab_ui\Form\MemoryStatusForm;
use Drupal\ab_ui\MemoryDiff;
use Drupal\ab_ui\TaskMarkdown;
use Drupal\ab_ui\WorkspaceContext;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Http\Exception\CacheableAccessDeniedHttpException;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lists and opens shared memory of the workspace selected in the session.
 *
 * Listing and detail attach ab_workspace_memory:{id} so mutations bust the
 * page cache. Discovery goes through MemoryService::listVisible / get.
 */
final class MemoryController implements ContainerInjectionInterface {

  use AutowireTrait;
  use StringTranslationTrait;

  public function __construct(
    private readonly MemoryService $memory,
    private readonly HumanActorContextFactory $actors,
    private readonly WorkspaceContext $context,
    private readonly MembershipScope $scope,
    private readonly TaskMarkdown $markdown,
    private readonly MemoryDiff $diff,
    private readonly FormBuilderInterface $formBuilder,
    private readonly AccountInterface $currentUser,
    private readonly Connection $database,
    private readonly BoardRepository $boards,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Lists memories the session actor may discover.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function listing(Request $request): array {
    $workspace = $this->context->workspace();
    if (!$workspace instanceof Workspace) {
      return [
        '#theme' => 'ab_ui_memory_list',
        '#workspace_label' => NULL,
        '#add_url' => '',
        '#items' => [],
        '#filters' => [],
        '#status' => '',
        '#kind' => '',
        '#q' => '',
        '#list_url' => Url::fromRoute('ab_ui.memory')->toString(),
        '#filter_empty' => FALSE,
        '#loading' => FALSE,
        '#error' => '',
        '#empty' => (string) $this->t('Nenhum workspace selecionado.'),
        '#cache' => $this->cacheMeta(NULL),
      ];
    }
    if (!$this->scope->allows($this->currentUser, $workspace, WorkspacePermission::READ)) {
      $cache = $this->cacheMeta($workspace);
      throw new CacheableAccessDeniedHttpException(
        CacheableMetadata::createFromRenderArray(['#cache' => $cache]),
        'Access denied.',
      );
    }
    $status = $this->statusQuery($request);
    $kind = $this->kindQuery($request);
    $q = $this->searchQuery($request);
    $actor = $this->actors->create($workspace);
    try {
      $records = $this->memory->listVisible($actor, [
        'status' => $status,
        'kind' => $kind,
        'q' => $q,
      ]);
      $total = $this->memory->countVisible($actor);
    }
    catch (ScopedOperationDeniedException) {
      return [
        '#theme' => 'ab_ui_memory_list',
        '#workspace_label' => (string) $workspace->label(),
        '#add_url' => '',
        '#items' => [],
        '#filters' => [],
        '#status' => $status,
        '#kind' => $kind,
        '#q' => $q,
        '#list_url' => Url::fromRoute('ab_ui.memory')->toString(),
        '#filter_empty' => FALSE,
        '#loading' => FALSE,
        '#error' => (string) $this->t('Não foi possível carregar a memória.'),
        '#empty' => '',
        '#cache' => $this->cacheMeta($workspace),
      ];
    }
    $counts = $this->statusCounts($workspace);
    $board_labels = $this->boardLabels($workspace);
    $authors = $this->authorNames($records);
    $items = [];
    foreach ($records as $record) {
      $items[] = $this->listItem($record, $workspace, $board_labels, $authors);
    }
    $can_write = $this->scope->allows($this->currentUser, $workspace, WorkspacePermission::WRITE);
    $cache = $this->cacheMeta($workspace);
    $cache['contexts'][] = 'url.query_args:status';
    $cache['contexts'][] = 'url.query_args:kind';
    $cache['contexts'][] = 'url.query_args:q';
    foreach (array_keys($authors) as $uid) {
      $cache['tags'][] = 'user:' . $uid;
    }
    return [
      '#theme' => 'ab_ui_memory_list',
      '#workspace_label' => (string) $workspace->label(),
      '#add_url' => $can_write ? Url::fromRoute('ab_ui.memory_add')->toString() : '',
      '#items' => $items,
      '#filters' => $this->filterLinks($status, $kind, $q),
      '#kinds' => $this->kindLinks($status, $kind, $q),
      '#status' => $status,
      '#kind' => $kind,
      '#q' => $q,
      '#list_url' => Url::fromRoute('ab_ui.memory')->toString(),
      '#filter_empty' => $total > 0 && $items === [],
      '#loading' => FALSE,
      '#error' => '',
      '#empty' => (string) $this->t('Nenhuma memória neste workspace.'),
      '#count' => $total,
      '#published_count' => $counts['published'],
      '#archived_count' => $counts['archived'],
      '#published_url' => $this->memoryUrl('published', $kind, $q),
      '#archived_url' => $this->memoryUrl('archived', $kind, $q),
      '#cache' => $cache,
    ];
  }

  /**
   * Opens one memory the session actor may read.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function view(string $uuid, Request $request): array {
    $workspace = $this->context->workspace();
    if (!$workspace instanceof Workspace) {
      throw new CacheableNotFoundHttpException($this->notFoundCache());
    }
    if (!$this->scope->allows($this->currentUser, $workspace, WorkspacePermission::READ)) {
      throw new CacheableAccessDeniedHttpException($this->notFoundCache(), 'Access denied.');
    }
    $actor = $this->actors->create($workspace);
    try {
      $record = $this->memory->get($actor, $uuid);
      $revisions = $this->memory->listRevisions($actor, $uuid);
    }
    catch (ScopedResourceNotFoundException) {
      throw new CacheableNotFoundHttpException($this->notFoundCache($workspace));
    }
    catch (ScopedOperationDeniedException) {
      throw new CacheableAccessDeniedHttpException($this->notFoundCache($workspace), 'Access denied.');
    }
    $from = $this->revisionQuery($request, 'from', $revisions);
    $to = $this->revisionQuery($request, 'to', $revisions);
    if ($from === 0 && $to === 0 && count($revisions) >= 2) {
      $to = (int) $revisions[0]['version'];
      $from = (int) $revisions[1]['version'];
    }
    $diff = [];
    $fromBody = $this->revisionBody($revisions, $from);
    $toBody = $this->revisionBody($revisions, $to);
    if ($fromBody !== NULL && $toBody !== NULL && $from !== $to) {
      $diff = $this->diff->table(
        $fromBody,
        $toBody,
        (string) $this->t('Revisão @n', ['@n' => $from]),
        (string) $this->t('Revisão @n', ['@n' => $to]),
      );
    }
    $body = $this->markdown->render($record->contentMarkdown);
    $can_write = $this->scope->allows($this->currentUser, $workspace, WorkspacePermission::WRITE);
    $cache = $this->cacheMeta($workspace);
    $cache['contexts'][] = 'url.query_args:from';
    $cache['contexts'][] = 'url.query_args:to';
    return [
      '#theme' => 'ab_ui_memory_view',
      '#title' => $record->title,
      '#status' => $this->statusLabel($record->status),
      '#kind' => $this->kindLabel($record->kind),
      '#source' => $this->sourceLabel($record->sourceType, $record->sourceId),
      '#revision' => (string) $this->t('Revisão @n', ['@n' => $record->revisionVersion]),
      '#version' => (string) $record->version,
      '#tags' => $record->tags,
      '#body' => $body !== '' ? ['#markup' => $body] : [],
      '#edit_url' => ($can_write && $record->status === 'published')
        ? Url::fromRoute('ab_ui.memory_edit', ['uuid' => $record->uuid])->toString()
        : '',
      '#status_form' => $this->formBuilder->getForm(MemoryStatusForm::class, $record->uuid),
      '#revisions' => $this->revisionItems($record->uuid, $revisions, $from, $to),
      '#diff' => $diff,
      '#diff_empty' => $from !== $to && $diff === [],
      '#back_url' => Url::fromRoute('ab_ui.memory')->toString(),
      '#cache' => $cache,
    ];
  }

  /**
   * Builds one list row.
   *
   * @param \Drupal\ab_memory\MemoryRecord $record
   *   Visible memory entry.
   * @param \Drupal\ab_core\Entity\Workspace $workspace
   *   Workspace selected in the session.
   * @param array<string, string> $boards
   *   Board labels keyed by UUID.
   * @param array<int, string> $authors
   *   Account names keyed by user id.
   *
   * @return array<string, mixed>
   *   Theme item.
   */
  private function listItem(MemoryRecord $record, Workspace $workspace, array $boards, array $authors): array {
    $board = '';
    if ($record->boardUuid !== NULL && isset($boards[$record->boardUuid])) {
      $board = $boards[$record->boardUuid];
    }
    $author = $this->authorLabel($record, $authors);
    $mark = mb_strtoupper(mb_substr($record->title, 0, 1));
    return [
      'title' => $record->title,
      'url' => Url::fromRoute('ab_ui.memory_view', [
        'uuid' => $record->uuid,
      ])->toString(),
      'status' => $this->statusLabel($record->status),
      'status_key' => $record->status,
      'kind' => $this->kindLabel($record->kind),
      'kind_key' => $record->kind,
      'source' => $this->sourceLabel($record->sourceType, NULL),
      'revision' => (string) $this->t('Revisão @n', ['@n' => $record->revisionVersion]),
      'board' => $board,
      'author' => $author,
      'excerpt' => $this->excerpt($record),
      'tags' => $record->tags,
      'when' => $this->formatWhen($workspace, $record->changed),
      'mark' => $mark,
    ];
  }

  /**
   * Counts published and archived entries in the selected workspace.
   *
   * @return array{published: int, archived: int}
   *   Totals for the two statuses the list can show.
   */
  private function statusCounts(Workspace $workspace): array {
    $counts = ['published' => 0, 'archived' => 0];
    if ($workspace->id() === NULL) {
      return $counts;
    }
    $query = $this->database->select('ab_memory_entry', 'e');
    $query->addField('e', 'status');
    $query->addExpression('COUNT(*)', 'n');
    $query->condition('workspace', (int) $workspace->id());
    $query->condition('status', ['published', 'archived'], 'IN');
    $query->groupBy('status');
    foreach ($query->execute() as $row) {
      if (!is_object($row) || !isset($counts[(string) $row->status])) {
        continue;
      }
      $counts[(string) $row->status] = (int) $row->n;
    }
    return $counts;
  }

  /**
   * Maps board UUIDs of this workspace to their labels.
   *
   * @return array<string, string>
   *   Labels keyed by board UUID.
   */
  private function boardLabels(Workspace $workspace): array {
    $labels = [];
    foreach ($this->boards->accessibleBoards($workspace) as $board) {
      $labels[(string) $board->uuid()] = (string) $board->label();
    }
    return $labels;
  }

  /**
   * Account name for a human author, or a type label for an agent.
   *
   * @param \Drupal\ab_memory\MemoryRecord $record
   *   Visible memory entry.
   * @param array<int, string> $authors
   *   Account names keyed by user id.
   */
  private function authorLabel(MemoryRecord $record, array $authors): string {
    if ($record->authorType === ActorContext::TYPE_AGENT) {
      return (string) $this->t('Agente');
    }
    if ($record->authorType !== ActorContext::TYPE_HUMAN) {
      return '';
    }
    if (!ctype_digit($record->authorId)) {
      return '';
    }
    return $authors[(int) $record->authorId] ?? '';
  }

  /**
   * Resolves human author ids to account names.
   *
   * @param list<\Drupal\ab_memory\MemoryRecord> $records
   *   Entries already visible to the actor.
   *
   * @return array<int, string>
   *   Display names keyed by user id.
   */
  private function authorNames(array $records): array {
    $ids = [];
    foreach ($records as $record) {
      $human = $record->authorType === ActorContext::TYPE_HUMAN;
      if (!$human || !ctype_digit($record->authorId)) {
        continue;
      }
      $ids[(int) $record->authorId] = (int) $record->authorId;
    }
    if ($ids === []) {
      return [];
    }
    $names = [];
    $users = $this->entityTypeManager->getStorage('user')->loadMultiple($ids);
    foreach ($users as $user) {
      if ($user instanceof UserInterface && $user->id() !== NULL) {
        $names[(int) $user->id()] = $user->getDisplayName();
      }
    }
    return $names;
  }

  /**
   * Plain snippet of the current revision, or of the search hit.
   */
  private function excerpt(MemoryRecord $record): string {
    $source = $record->searchExcerpt ?? $record->contentMarkdown;
    $plain = trim(preg_replace('/\s+/u', ' ', strip_tags($source)) ?? '');
    if (mb_strlen($plain) <= 180) {
      return $plain;
    }
    return rtrim(mb_substr($plain, 0, 177)) . '…';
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
    $date = (new \DateTimeImmutable('@' . $timestamp))
      ->setTimezone($zone)
      ->format('d/m/Y H:i');
    return (string) $this->t('Atualizado em @date', ['@date' => $date]);
  }

  /**
   * Builds revision navigation links.
   *
   * @param string $uuid
   *   Memory entry UUID.
   * @param list<array<string, mixed>> $revisions
   *   Revision rows newest first.
   * @param int $from
   *   Selected left revision number.
   * @param int $to
   *   Selected right revision number.
   *
   * @return list<array<string, mixed>>
   *   Theme items.
   */
  private function revisionItems(string $uuid, array $revisions, int $from, int $to): array {
    $items = [];
    foreach ($revisions as $row) {
      $version = (int) $row['version'];
      $items[] = [
        'label' => (string) $this->t('Revisão @n', ['@n' => $version]),
        'reason' => $row['change_reason'] !== NULL ? (string) $row['change_reason'] : '',
        'author' => (string) $row['author_type'] . ':' . (string) $row['author_id'],
        'url' => Url::fromRoute('ab_ui.memory_view', ['uuid' => $uuid], [
          'query' => [
            'from' => $from > 0 ? $from : max(1, $version - 1),
            'to' => $version,
          ],
        ])->toString(),
        'current' => $version === $to,
      ];
    }
    return $items;
  }

  /**
   * Reads a revision number query argument.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   Current request.
   * @param string $key
   *   Query key (from or to).
   * @param list<array<string, mixed>> $revisions
   *   Known revisions.
   */
  private function revisionQuery(Request $request, string $key, array $revisions): int {
    $value = $request->query->get($key, '');
    if (!is_string($value) && !is_int($value)) {
      return 0;
    }
    $version = (int) $value;
    if ($version < 1) {
      return 0;
    }
    foreach ($revisions as $row) {
      if ((int) $row['version'] === $version) {
        return $version;
      }
    }
    return 0;
  }

  /**
   * Finds markdown for one revision number.
   *
   * @param list<array<string, mixed>> $revisions
   *   Revision rows.
   * @param int $version
   *   Revision number.
   */
  private function revisionBody(array $revisions, int $version): ?string {
    if ($version < 1) {
      return NULL;
    }
    foreach ($revisions as $row) {
      if ((int) $row['version'] === $version) {
        return (string) $row['content_markdown'];
      }
    }
    return NULL;
  }

  /**
   * Status filter links with aria-current on the active one.
   *
   * @return list<array{label: string, url: string, current: bool}>
   *   Filter links.
   */
  private function filterLinks(string $status, string $kind, string $q): array {
    $options = [
      '' => (string) $this->t('Todas'),
      'published' => (string) $this->t('Publicada'),
      'archived' => (string) $this->t('Arquivada'),
    ];
    $links = [];
    foreach ($options as $value => $label) {
      $links[] = [
        'label' => $label,
        'url' => $this->memoryUrl($value, $kind, $q),
        'current' => $status === $value,
      ];
    }
    return $links;
  }

  /**
   * Kind filter links that keep the current status and search.
   *
   * @return list<array{label: string, url: string, current: bool}>
   *   Filter links.
   */
  private function kindLinks(string $status, string $kind, string $q): array {
    $options = ['' => (string) $this->t('Todos')];
    foreach (MemoryService::KINDS as $value) {
      $options[$value] = $this->kindLabel($value);
    }
    $links = [];
    foreach ($options as $value => $label) {
      $links[] = [
        'label' => $label,
        'url' => $this->memoryUrl($status, $value, $q),
        'current' => $kind === $value,
      ];
    }
    return $links;
  }

  /**
   * Builds a memory list URL with the active filters.
   */
  private function memoryUrl(string $status, string $kind, string $q): string {
    $query = [];
    if ($status !== '') {
      $query['status'] = $status;
    }
    if ($kind !== '') {
      $query['kind'] = $kind;
    }
    if ($q !== '') {
      $query['q'] = $q;
    }
    return Url::fromRoute('ab_ui.memory', [], ['query' => $query])->toString();
  }

  /**
   * Reads the status query argument.
   */
  private function statusQuery(Request $request): string {
    $value = $request->query->get('status', '');
    if (!is_string($value) || !in_array($value, ['', 'published', 'archived'], TRUE)) {
      return '';
    }
    return $value;
  }

  /**
   * Reads the kind query argument.
   */
  private function kindQuery(Request $request): string {
    $value = $request->query->get('kind', '');
    if (!is_string($value) || ($value !== '' && !in_array($value, MemoryService::KINDS, TRUE))) {
      return '';
    }
    return $value;
  }

  /**
   * Reads the search query argument.
   */
  private function searchQuery(Request $request): string {
    $value = $request->query->get('q', '');
    if (!is_string($value)) {
      return '';
    }
    $value = trim($value);
    return strlen($value) > 100 ? substr($value, 0, 100) : $value;
  }

  /**
   * Human label for a status.
   */
  private function statusLabel(string $status): string {
    return match ($status) {
      'published' => (string) $this->t('Publicada'),
      'archived' => (string) $this->t('Arquivada'),
      default => $status,
    };
  }

  /**
   * Human label for a kind.
   */
  private function kindLabel(string $kind): string {
    return match ($kind) {
      'decision' => (string) $this->t('Decisão'),
      'fact' => (string) $this->t('Fato'),
      'procedure' => (string) $this->t('Procedimento'),
      'lesson' => (string) $this->t('Lição'),
      'summary' => (string) $this->t('Resumo'),
      default => $kind,
    };
  }

  /**
   * Human label for the origin of the current revision.
   */
  private function sourceLabel(string $sourceType, ?string $sourceId): string {
    $type = match ($sourceType) {
      'manual' => (string) $this->t('Manual'),
      'task' => (string) $this->t('Tarefa'),
      'execution' => (string) $this->t('Execução'),
      'message' => (string) $this->t('Mensagem'),
      default => $sourceType,
    };
    if ($sourceId === NULL || $sourceId === '') {
      return $type;
    }
    return (string) $this->t('@type · @id', [
      '@type' => $type,
      '@id' => $sourceId,
    ]);
  }

  /**
   * Cache metadata including the memory tag when a workspace is selected.
   *
   * @return array<string, mixed>
   *   Render cache metadata.
   */
  private function cacheMeta(?Workspace $workspace): array {
    $tags = ['ab_membership_list:' . $this->currentUser->id()];
    if ($workspace instanceof Workspace && $workspace->id() !== NULL) {
      $tags[] = 'ab_workspace_memory:' . $workspace->id();
      $tags[] = 'ab_workspace_boards:' . $workspace->id();
    }
    return [
      'contexts' => ['user', 'ab_memberships', 'ab_workspace'],
      'tags' => $tags,
    ];
  }

  /**
   * Cache metadata for a 404/403 response.
   */
  private function notFoundCache(?Workspace $workspace = NULL): CacheableMetadata {
    return CacheableMetadata::createFromRenderArray([
      '#cache' => $this->cacheMeta($workspace),
    ]);
  }

}
