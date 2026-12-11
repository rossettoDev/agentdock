<?php

declare(strict_types=1);

namespace Drupal\ab_ui\Controller;

use Drupal\ab_core\Authorization\MembershipScope;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Authorization\WorkspacePermission;
use Drupal\ab_core\Entity\Workspace;
use Drupal\ab_ui\DashboardReader;
use Drupal\ab_ui\WorkspaceContext;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Shows workspace counts that already exist in the selected session.
 *
 * The screen does not invent cost, presence or a percentage.
 */
final class DashboardController implements ContainerInjectionInterface {

  use AutowireTrait;
  use StringTranslationTrait;

  /**
   * Colors for the six stored task statuses.
   *
   * The chart reads these same counts. It does not draw a rate.
   */
  private const STATUS_COLORS = [
    'backlog' => '#64748b',
    'ready' => '#38bdf8',
    'in_progress' => '#a78bfa',
    'in_review' => '#f8ca36',
    'done' => '#12c98a',
    'cancelled' => '#f04b64',
  ];

  public function __construct(
    private readonly DashboardReader $reader,
    private readonly WorkspaceContext $context,
    private readonly MembershipScope $scope,
    private readonly AccountInterface $currentUser,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Renders the dashboard for the workspace selected in the session.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function view(): array {
    $workspace = $this->context->workspace();
    if (!$workspace instanceof Workspace || !$this->canRead($workspace)) {
      return [
        '#theme' => 'ab_ui_dashboard',
        '#workspace_label' => NULL,
        '#cards' => [],
        '#statuses' => [],
        '#boards' => [],
        '#reviews' => [],
        '#overdue' => [],
        '#requests' => [],
        '#threads' => [],
        '#events' => [],
        '#empty' => (string) $this->t('Nenhum workspace selecionado.'),
        '#greeting' => '',
        '#today_label' => '',
        '#status_total' => 0,
        '#cache' => $this->cacheMeta(NULL),
      ];
    }
    try {
      $data = $this->reader->read($workspace, $this->currentUser);
    }
    catch (ScopedResourceNotFoundException) {
      return [
        '#theme' => 'ab_ui_dashboard',
        '#workspace_label' => NULL,
        '#cards' => [],
        '#statuses' => [],
        '#boards' => [],
        '#reviews' => [],
        '#overdue' => [],
        '#requests' => [],
        '#threads' => [],
        '#events' => [],
        '#empty' => (string) $this->t('Nenhum workspace selecionado.'),
        '#greeting' => '',
        '#today_label' => '',
        '#status_total' => 0,
        '#cache' => $this->cacheMeta(NULL),
      ];
    }
    return [
      '#theme' => 'ab_ui_dashboard',
      '#workspace_label' => (string) $workspace->label(),
      '#cards' => $this->cards($data),
      '#statuses' => $this->statuses($data['statuses']),
      '#boards' => $this->boardCards($data['boards']),
      '#reviews' => $this->reviewLinks($data['reviews']),
      '#overdue' => $this->reviewLinks($data['overdue_tasks']),
      '#requests' => $this->requestLinks($data['requests']),
      '#threads' => $this->threadLinks($data['threads'], $workspace),
      '#events' => $this->eventLines($data['events'], $workspace),
      '#empty' => '',
      '#greeting' => $this->greeting($workspace),
      '#today_label' => $this->todayLabel($workspace),
      '#status_total' => array_sum($data['statuses']),
      '#attached' => [
        'library' => ['ab_ui/dashboard'],
      ],
      '#cache' => $this->cacheMeta($workspace),
    ];
  }

  /**
   * Builds the summary cards and the filters they open.
   *
   * @param array<string, mixed> $data
   *   Counts from the reader.
   *
   * @return list<array<string, mixed>>
   *   Label, value, url, note and tone.
   */
  private function cards(array $data): array {
    $boards = $data['boards'];
    $only = count($boards) === 1 ? $boards[0] : NULL;
    $tasksUrl = is_array($only)
      ? Url::fromRoute('ab_ui.board_tasks', ['uuid' => $only['uuid']])->toString()
      : Url::fromRoute('ab_ui.boards')->toString();
    $todayUrl = is_array($only)
      ? Url::fromRoute('ab_ui.board_tasks', ['uuid' => $only['uuid']], [
        'query' => ['today' => '1'],
      ])->toString()
      : Url::fromRoute('ab_ui.boards')->toString();
    return [
      [
        'label' => (string) $this->t('Quadros'),
        'value' => (string) count($boards),
        'url' => Url::fromRoute('ab_ui.boards')->toString(),
        'note' => (string) $this->t('Quadros não arquivados.'),
        'tone' => 'boards',
      ],
      [
        'label' => (string) $this->t('Hoje'),
        'value' => (string) $data['today'],
        'url' => $todayUrl,
        'note' => (string) $this->t('Em andamento, ou prazo até o fim do dia.'),
        'tone' => 'today',
      ],
      [
        'label' => (string) $this->t('Atrasadas'),
        'value' => (string) $data['overdue'],
        'url' => $todayUrl,
        'note' => (string) $this->t('Prazo anterior a hoje, ainda não concluída.'),
        'tone' => 'overdue',
      ],
      [
        'label' => (string) $this->t('Em revisão'),
        'value' => (string) $data['review'],
        'url' => $tasksUrl,
        'note' => (string) $this->t('Aguardando aprovação humana.'),
        'tone' => 'review',
      ],
      [
        'label' => (string) $this->t('Em execução'),
        'value' => (string) $data['running_agents'],
        'url' => Url::fromRoute('ab_ui.agents', [], [
          'query' => ['work' => 'running'],
        ])->toString(),
        'note' => (string) $this->t('Agentes com execução em andamento.'),
        'tone' => 'running',
      ],
      [
        'label' => (string) $this->t('Aguardando informação'),
        'value' => (string) $data['waiting_agents'],
        'url' => Url::fromRoute('ab_ui.agents', [], [
          'query' => ['work' => 'waiting'],
        ])->toString(),
        'note' => (string) $this->t('Agentes parados em um pedido.'),
        'tone' => 'waiting',
      ],
      [
        'label' => (string) $this->t('Não lidas'),
        'value' => (string) $data['unread'],
        'url' => Url::fromRoute('ab_ui.notifications')->toString(),
        'note' => (string) $this->t('Notificações suas neste workspace.'),
        'tone' => 'unread',
      ],
    ];
  }

  /**
   * Lists stored task statuses and their counts.
   *
   * @param array<string, int> $counts
   *   Counts keyed by status.
   *
   * @return list<array{key: string, label: string, value: string, color: string}>
   *   Key, Portuguese label, count and chart color.
   */
  private function statuses(array $counts): array {
    $labels = [
      'backlog' => (string) $this->t('Backlog'),
      'ready' => (string) $this->t('Pronta'),
      'in_progress' => (string) $this->t('Em andamento'),
      'in_review' => (string) $this->t('Em revisão'),
      'done' => (string) $this->t('Concluída'),
      'cancelled' => (string) $this->t('Cancelada'),
    ];
    $items = [];
    foreach ($labels as $status => $label) {
      $items[] = [
        'key' => $status,
        'label' => $label,
        'value' => (string) ($counts[$status] ?? 0),
        'color' => self::STATUS_COLORS[$status],
      ];
    }
    return $items;
  }

  /**
   * Links each visible board to its kanban and Hoje filter.
   *
   * @param list<array<string, mixed>> $boards
   *   Board rows from the reader.
   *
   * @return list<array<string, mixed>>
   *   Name, counts and links.
   */
  private function boardCards(array $boards): array {
    $items = [];
    foreach ($boards as $board) {
      $tasks = Url::fromRoute('ab_ui.board_tasks', ['uuid' => $board['uuid']]);
      $items[] = [
        'name' => (string) $board['name'],
        'url' => $tasks->toString(),
        'today_url' => $tasks->setOption('query', ['today' => '1'])->toString(),
        'tasks' => (string) array_sum($board['statuses']),
        'today' => (string) $board['today'],
        'overdue' => (string) $board['overdue'],
        'review' => (string) $board['review'],
        'counts' => $this->statusVector(is_array($board['statuses']) ? $board['statuses'] : []),
      ];
    }
    return $items;
  }

  /**
   * Links review tasks to their detail.
   *
   * @param list<array{uuid: string, title: string}> $reviews
   *   Tasks in review.
   *
   * @return list<array{label: string, url: string}>
   *   Title and task link.
   */
  private function reviewLinks(array $reviews): array {
    $items = [];
    foreach ($reviews as $review) {
      $items[] = [
        'label' => $review['title'],
        'url' => Url::fromRoute('ab_ui.task_view', [
          'uuid' => $review['uuid'],
        ])->toString(),
      ];
    }
    return $items;
  }

  /**
   * Links open requests to the task conversation.
   *
   * @param list<array{uuid: string, title: string, excerpt: string}> $requests
   *   Open requests.
   *
   * @return list<array{label: string, excerpt: string, url: string}>
   *   Title, excerpt and conversation link.
   */
  private function requestLinks(array $requests): array {
    $items = [];
    foreach ($requests as $request) {
      $items[] = [
        'label' => $request['title'],
        'excerpt' => $request['excerpt'],
        'url' => Url::fromRoute('ab_ui.task_conversation', [
          'uuid' => $request['uuid'],
        ])->toString(),
      ];
    }
    return $items;
  }

  /**
   * Links recent threads to the conversation screen.
   *
   * @param list<array<string, mixed>> $threads
   *   Threads from the reader.
   * @param \Drupal\ab_core\Entity\Workspace $workspace
   *   Workspace used to format the time.
   *
   * @return list<array<string, string>>
   *   Label, kind, excerpt, time and url.
   */
  private function threadLinks(array $threads, Workspace $workspace): array {
    $items = [];
    foreach ($threads as $thread) {
      $items[] = [
        'label' => (string) $thread['label'],
        'kind' => $thread['kind'] === 'task'
          ? (string) $this->t('Tarefa')
          : (string) $this->t('Quadro'),
        'excerpt' => (string) $thread['excerpt'],
        'when' => $this->formatWhen($workspace, (int) $thread['created']),
        'url' => Url::fromRoute('ab_ui.conversation', [
          'uuid' => $thread['uuid'],
        ])->toString(),
      ];
    }
    return $items;
  }

  /**
   * Formats recent event types. The payload stays out.
   *
   * @param list<array{type: string, created: int}> $events
   *   Event type and timestamp.
   * @param \Drupal\ab_core\Entity\Workspace $workspace
   *   Workspace used to format the time.
   *
   * @return list<array{label: string, when: string}>
   *   Label and time.
   */
  private function eventLines(array $events, Workspace $workspace): array {
    $items = [];
    foreach ($events as $event) {
      $items[] = [
        'label' => $this->eventLabel($event['type']),
        'when' => $this->formatWhen($workspace, $event['created']),
      ];
    }
    return $items;
  }

  /**
   * Returns a short Portuguese label for a known event type.
   */
  private function eventLabel(string $type): string {
    return match ($type) {
      'task.created' => (string) $this->t('Tarefa criada'),
      'task.updated' => (string) $this->t('Tarefa atualizada'),
      'task.claimed' => (string) $this->t('Tarefa assumida'),
      'task.approved' => (string) $this->t('Tarefa aprovada'),
      'task.transitioned' => (string) $this->t('Tarefa movida'),
      'execution.submitted' => (string) $this->t('Execução enviada'),
      'board.created' => (string) $this->t('Quadro criado'),
      'board.archived' => (string) $this->t('Quadro arquivado'),
      'message.created' => (string) $this->t('Mensagem'),
      'message.mentioned' => (string) $this->t('Menção'),
      'input.requested' => (string) $this->t('Pedido de informação'),
      'input.answered' => (string) $this->t('Pedido respondido'),
      'execution.interrupted' => (string) $this->t('Execução interrompida'),
      'memory.created' => (string) $this->t('Memória criada'),
      'memory.revised' => (string) $this->t('Memória revisada'),
      'memory.archived' => (string) $this->t('Memória arquivada'),
      'memory.published' => (string) $this->t('Memória publicada'),
      'memory.linked' => (string) $this->t('Memória ligada'),
      default => $type,
    };
  }

  /**
   * Formats a UTC timestamp in the workspace timezone.
   */
  private function formatWhen(Workspace $workspace, int $timestamp): string {
    if ($timestamp <= 0) {
      return '';
    }
    return (new \DateTimeImmutable('@' . $timestamp))
      ->setTimezone($this->zone($workspace))
      ->format('d/m/Y H:i');
  }

  /**
   * Greets the signed-in person in the workspace timezone.
   */
  private function greeting(Workspace $workspace): string {
    $hour = (int) $this->moment($workspace)->format('G');
    $name = (string) $this->currentUser->getDisplayName();
    if ($hour < 12) {
      return (string) $this->t('Bom dia, @name', ['@name' => $name]);
    }
    if ($hour < 18) {
      return (string) $this->t('Boa tarde, @name', ['@name' => $name]);
    }
    return (string) $this->t('Boa noite, @name', ['@name' => $name]);
  }

  /**
   * Formats today's date in Portuguese, without a rate or a clock.
   */
  private function todayLabel(Workspace $workspace): string {
    $moment = $this->moment($workspace);
    if (!class_exists(\IntlDateFormatter::class)) {
      return $moment->format('d/m/Y');
    }
    try {
      $formatter = new \IntlDateFormatter(
        'pt_BR',
        \IntlDateFormatter::FULL,
        \IntlDateFormatter::NONE,
        $moment->getTimezone(),
        \IntlDateFormatter::GREGORIAN,
        "EEEE, d 'de' MMMM 'de' y",
      );
      $formatted = $formatter->format($moment);
    }
    catch (\Exception) {
      return $moment->format('d/m/Y');
    }
    if (!is_string($formatted) || $formatted === '') {
      return $moment->format('d/m/Y');
    }
    $first = mb_substr($formatted, 0, 1);
    return mb_strtoupper($first) . mb_substr($formatted, 1);
  }

  /**
   * Returns the request time in the workspace timezone.
   */
  private function moment(Workspace $workspace): \DateTimeImmutable {
    return (new \DateTimeImmutable('@' . $this->time->getRequestTime()))
      ->setTimezone($this->zone($workspace));
  }

  /**
   * Resolves the workspace timezone, falling back to São Paulo.
   */
  private function zone(Workspace $workspace): \DateTimeZone {
    $timezone = $workspace->get('timezone')->getString();
    try {
      return new \DateTimeZone($timezone === '' ? 'America/Sao_Paulo' : $timezone);
    }
    catch (\Exception) {
      return new \DateTimeZone('America/Sao_Paulo');
    }
  }

  /**
   * Fills every stored status, including the ones the query omitted.
   *
   * @param array<string, int|string> $counts
   *   Partial counts from one board.
   *
   * @return array<string, int>
   *   The six statuses.
   */
  private function statusVector(array $counts): array {
    $vector = [];
    foreach (array_keys(self::STATUS_COLORS) as $status) {
      $vector[$status] = (int) ($counts[$status] ?? 0);
    }
    return $vector;
  }

  /**
   * Reports whether the account can read the workspace.
   */
  private function canRead(Workspace $workspace): bool {
    return $this->scope->allows($this->currentUser, $workspace, WorkspacePermission::READ);
  }

  /**
   * Cache metadata for the dashboard.
   *
   * The greeting date is rebuilt within the hour. Stored counts still
   * drop as soon as their tags change.
   *
   * @return array<string, mixed>
   *   Render cache metadata.
   */
  private function cacheMeta(?Workspace $workspace): array {
    $tags = [
      'ab_membership_list:' . $this->currentUser->id(),
      'ab_notifications:' . $this->currentUser->id(),
    ];
    if ($workspace instanceof Workspace && $workspace->id() !== NULL) {
      $tags[] = 'ab_workspace_boards:' . $workspace->id();
      $tags[] = 'ab_workspace_messages:' . $workspace->id();
    }
    return [
      'contexts' => ['user', 'ab_memberships', 'ab_workspace'],
      'tags' => $tags,
      'max-age' => 3600,
    ];
  }

}
