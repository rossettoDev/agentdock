<?php

declare(strict_types=1);

namespace Drupal\ab_agent;

use Drupal\ab_agent\Entity\Agent;
use Drupal\ab_core\Authorization\ActorContext;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

/**
 * Delivers webhook notifications to agents when they are mentioned.
 *
 * Payloads are signed with HMAC-SHA256 using the Stripe-style
 * `X-AgentDock-Signature: t=<timestamp>,v1=<hmac>` format.
 * Delivery is fire-and-forget: failures are logged but never
 * roll back the message transaction.
 */
final class WebhookDeliveryService {

  /**
   * HTTP timeout for webhook delivery, in seconds.
   */
  private const TIMEOUT = 5;

  /**
   * User agent for webhook requests.
   */
  private const USER_AGENT = 'AgentDock-Webhook/1.0';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly ClientInterface $httpClient,
    private readonly TimeInterface $time,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * Dispatches webhook notifications for mentioned agents.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   The actor who created the message.
   * @param int $workspaceId
   *   Workspace ID.
   * @param string $workspaceUuid
   *   Workspace UUID.
   * @param int $boardId
   *   Board ID.
   * @param string $boardUuid
   *   Board UUID.
   * @param string $boardTitle
   *   Board title.
   * @param int $taskId
   *   Task ID, or 0 for board-level messages.
   * @param string $taskUuid
   *   Task UUID, or empty string.
   * @param string|null $taskTitle
   *   Task title, or NULL.
   * @param string|null $taskStatus
   *   Task status, or NULL.
   * @param string $threadUuid
   *   Thread UUID.
   * @param string $messageUuid
   *   Message UUID.
   * @param string $messageKind
   *   Message kind.
   * @param string $messageBody
   *   Message body.
   * @param string|null $replyTo
   *   Reply-to message UUID, or NULL.
   * @param int $createdAt
   *   Message creation timestamp.
   * @param array<int, array{type: string, id: string}> $mentions
   *   Structured mentions array.
   */
  public function deliverMentions(
    ActorContext $actor,
    int $workspaceId,
    string $workspaceUuid,
    int $boardId,
    string $boardUuid,
    string $boardTitle,
    int $taskId,
    string $taskUuid,
    ?string $taskTitle,
    ?string $taskStatus,
    string $threadUuid,
    string $messageUuid,
    string $messageKind,
    string $messageBody,
    ?string $replyTo,
    int $createdAt,
    array $mentions,
  ): void {
    // Also parse text-based @mentions from the body.
    $textMentions = $this->parseTextMentions($messageBody, $workspaceId);
    $allMentions = $this->mergeAndDeduplicate($mentions, $textMentions);

    // Filter: only agents, not self-mentions, with board grants.
    $eligibleAgents = $this->filterEligibleAgents(
      $allMentions,
      $actor,
      $workspaceId,
      $boardId
    );

    if ($eligibleAgents === []) {
      return;
    }

    // Resolve author info.
    $authorInfo = $this->resolveAuthorInfo($actor, $workspaceId);

    // Build the payload once.
    $payload = $this->buildPayload(
      $actor,
      $authorInfo,
      $workspaceUuid,
      $boardUuid,
      $boardTitle,
      $taskUuid,
      $taskTitle,
      $taskStatus,
      $threadUuid,
      $messageUuid,
      $messageKind,
      $messageBody,
      $replyTo,
      $createdAt,
      $allMentions
    );
    $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    // Dispatch to each eligible agent.
    foreach ($eligibleAgents as $agentData) {
      $this->deliver(
        (int) $agentData['id'],
        (string) $agentData['name'],
        (string) $agentData['webhook_url'],
        (string) $agentData['webhook_secret'],
        $payloadJson,
        $createdAt
      );
    }
  }

  /**
   * Parses @mention patterns from message body.
   *
   * Matches @<handle>, @<name> case-insensitively against agent names
   * in the workspace.
   *
   * @param string $body
   *   Message body.
   * @param int $workspaceId
   *   Workspace ID.
   *
   * @return array<int, array{type: string, id: string}>
   *   Text-based mentions in normalized format.
   */
  private function parseTextMentions(string $body, int $workspaceId): array {
    // Match @word patterns.
    if (!preg_match_all('/@([a-zA-Z0-9_-]+)/', $body, $matches)) {
      return [];
    }

    $handles = array_unique($matches[1]);
    if ($handles === []) {
      return [];
    }

    // Fetch agents whose name matches any handle (case-insensitive).
    $query = $this->database->select('ab_agent', 'a')
      ->fields('a', ['uuid'])
      ->condition('a.workspace', $workspaceId)
      ->condition('a.enabled', 1);

    // Build a case-insensitive LIKE condition for each handle.
    $or = $query->orConditionGroup();
    foreach ($handles as $handle) {
      $or->condition('a.name', $this->database->escapeLike($handle), 'LIKE');
    }
    $query->condition($or);

    $agents = $query->execute()->fetchAllAssoc('uuid', \PDO::FETCH_ASSOC);

    // Map matched agents to normalized mention format.
    $result = [];
    foreach ($agents as $agent) {
      $result[] = [
        'type' => ActorContext::TYPE_AGENT,
        'id' => (string) $agent['uuid'],
      ];
    }

    return $result;
  }

  /**
   * Merges structured and text mentions, removing duplicates.
   *
   * @param array<int, array{type: string, id: string}> $structured
   *   Structured mentions.
   * @param array<int, array{type: string, id: string}> $text
   *   Text-based mentions.
   *
   * @return array<int, array{type: string, id: string}>
   *   Merged and deduplicated mentions.
   */
  private function mergeAndDeduplicate(array $structured, array $text): array {
    $seen = [];
    $result = [];

    foreach (array_merge($structured, $text) as $mention) {
      $key = $mention['type'] . ':' . $mention['id'];
      if (!isset($seen[$key])) {
        $seen[$key] = TRUE;
        $result[] = $mention;
      }
    }

    return $result;
  }

  /**
   * Filters mentions to agents who should receive webhooks.
   *
   * Rules:
   * - Only agent mentions (not humans).
   * - Exclude the message author (loop prevention).
   * - Only agents with webhook_enabled=1, non-empty URL and secret.
   * - Only agents with read/write grant on the board.
   *
   * @param array<int, array{type: string, id: string}> $mentions
   *   All mentions.
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Message author.
   * @param int $workspaceId
   *   Workspace ID.
   * @param int $boardId
   *   Board ID.
   *
   * @return array<int, array<string, mixed>>
   *   Eligible agents with webhook config.
   */
  private function filterEligibleAgents(
    array $mentions,
    ActorContext $actor,
    int $workspaceId,
    int $boardId
  ): array {
    $agentUuids = [];
    foreach ($mentions as $mention) {
      if ($mention['type'] === ActorContext::TYPE_AGENT) {
        $uuid = (string) $mention['id'];
        // Loop prevention: skip the author.
        if ($actor->actorType === ActorContext::TYPE_AGENT && $actor->actorId === $uuid) {
          continue;
        }
        $agentUuids[] = $uuid;
      }
    }

    if ($agentUuids === []) {
      return [];
    }

    // Fetch agents with webhooks enabled and board grants.
    $query = $this->database->select('ab_agent', 'a')
      ->fields('a', ['id', 'name', 'webhook_url', 'webhook_secret'])
      ->condition('a.uuid', $agentUuids, 'IN')
      ->condition('a.workspace', $workspaceId)
      ->condition('a.enabled', 1)
      ->condition('a.webhook_enabled', 1)
      ->isNotNull('a.webhook_url')
      ->isNotNull('a.webhook_secret');

    // Join with grants to ensure board access.
    $query->innerJoin('ab_agent_board_grant', 'g', 'g.agent_id = a.id');
    $query->addField('g', 'permissions');
    $query->condition('g.board_id', $boardId);

    $agents = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);

    // Filter to grants that include 'write' permission (portable across databases).
    $agents = array_filter($agents, function (array $agent): bool {
      $permissions = explode(',', (string) $agent['permissions']);
      return in_array('write', $permissions, TRUE);
    });

    // Filter out agents with empty webhook_url or webhook_secret.
    return array_filter($agents, function (array $agent): bool {
      return trim($agent['webhook_url']) !== '' && trim($agent['webhook_secret']) !== '';
    });
  }

  /**
   * Resolves author information from the actor context.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   The actor who created the message.
   * @param int $workspaceId
   *   Workspace ID.
   *
   * @return array{type: string, id: string, name: string|null}
   *   Author information.
   */
  private function resolveAuthorInfo(ActorContext $actor, int $workspaceId): array {
    if ($actor->actorType === ActorContext::TYPE_AGENT) {
      $agentName = $this->database->query(
        'SELECT name FROM {ab_agent} WHERE uuid = :uuid AND workspace = :workspace',
        [':uuid' => $actor->actorId, ':workspace' => $workspaceId]
      )->fetchField();
      return [
        'type' => ActorContext::TYPE_AGENT,
        'id' => $actor->actorId,
        'name' => is_string($agentName) ? $agentName : NULL,
      ];
    }

    if ($actor->actorType === ActorContext::TYPE_HUMAN) {
      $userData = $this->database->query(
        'SELECT u.uuid, ufd.name FROM {users} u INNER JOIN {users_field_data} ufd ON u.uid = ufd.uid WHERE u.uid = :uid AND ufd.default_langcode = 1',
        [':uid' => (int) $actor->actorId]
      )->fetchAssoc();
      if (is_array($userData)) {
        return [
          'type' => ActorContext::TYPE_HUMAN,
          'id' => (string) $userData['uuid'],
          'name' => (string) $userData['name'],
        ];
      }
    }

    return [
      'type' => $actor->actorType,
      'id' => $actor->actorId,
      'name' => NULL,
    ];
  }

  /**
   * Builds the webhook payload.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   The actor who created the message.
   * @param array{type: string, id: string, name: string|null} $authorInfo
   *   Author information.
   * @param string $workspaceUuid
   *   Workspace UUID.
   * @param string $boardUuid
   *   Board UUID.
   * @param string $boardTitle
   *   Board title.
   * @param string $taskUuid
   *   Task UUID, or empty.
   * @param string|null $taskTitle
   *   Task title, or NULL.
   * @param string|null $taskStatus
   *   Task status, or NULL.
   * @param string $threadUuid
   *   Thread UUID.
   * @param string $messageUuid
   *   Message UUID.
   * @param string $messageKind
   *   Message kind.
   * @param string $messageBody
   *   Message body.
   * @param string|null $replyTo
   *   Reply-to message UUID, or NULL.
   * @param int $createdAt
   *   Message creation timestamp.
   * @param array<int, array{type: string, id: string}> $mentions
   *   All mentions.
   *
   * @return array<string, mixed>
   *   Webhook payload.
   */
  private function buildPayload(
    ActorContext $actor,
    array $authorInfo,
    string $workspaceUuid,
    string $boardUuid,
    string $boardTitle,
    string $taskUuid,
    ?string $taskTitle,
    ?string $taskStatus,
    string $threadUuid,
    string $messageUuid,
    string $messageKind,
    string $messageBody,
    ?string $replyTo,
    int $createdAt,
    array $mentions
  ): array {
    $payload = [
      'event' => 'message.mentioned',
      'event_id' => $messageUuid,
      'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', $createdAt),
      'workspace' => [
        'id' => $workspaceUuid,
      ],
      'board' => [
        'id' => $boardUuid,
        'title' => $boardTitle,
      ],
      'thread_id' => $threadUuid,
      'message' => [
        'id' => $messageUuid,
        'kind' => $messageKind,
        'body' => $messageBody,
        'author' => $authorInfo,
        'reply_to' => $replyTo,
        'created_at' => gmdate('Y-m-d\TH:i:s\Z', $createdAt),
      ],
      'mentions' => $mentions,
    ];

    if ($taskUuid !== '') {
      $payload['task'] = [
        'id' => $taskUuid,
        'title' => $taskTitle,
        'status' => $taskStatus,
      ];
    }

    return $payload;
  }

  /**
   * Delivers a webhook to one agent.
   *
   * Delivery is fire-and-forget: failures are logged but not propagated.
   *
   * @param int $agentId
   *   Agent ID.
   * @param string $agentName
   *   Agent name.
   * @param string $url
   *   Webhook URL.
   * @param string $secret
   *   Webhook secret for HMAC signing.
   * @param string $payloadJson
   *   JSON-encoded payload.
   * @param int $timestamp
   *   Message timestamp (used as signing timestamp).
   */
  private function deliver(
    int $agentId,
    string $agentName,
    string $url,
    string $secret,
    string $payloadJson,
    int $timestamp
  ): void {
    // Validate URL is HTTPS.
    if (!str_starts_with($url, 'https://')) {
      $this->loggerFactory->get('ab_agent')->warning(
        'Webhook URL for agent @agent (@id) is not HTTPS, skipping delivery.',
        ['@agent' => $agentName, '@id' => $agentId]
      );
      return;
    }

    // Build HMAC signature: Stripe-style t=<timestamp>,v1=<hex>.
    $signedString = $timestamp . '.' . $payloadJson;
    $hmac = hash_hmac('sha256', $signedString, $secret);
    $signature = "t={$timestamp},v1={$hmac}";

    // Deliver via HTTP POST.
    try {
      $this->httpClient->post($url, [
        'headers' => [
          'Content-Type' => 'application/json',
          'User-Agent' => self::USER_AGENT,
          'X-AgentDock-Signature' => $signature,
        ],
        'body' => $payloadJson,
        'timeout' => self::TIMEOUT,
        'connect_timeout' => self::TIMEOUT,
        'http_errors' => FALSE,
      ]);

      $this->loggerFactory->get('ab_agent')->info(
        'Webhook delivered to agent @agent (@id) at @url',
        ['@agent' => $agentName, '@id' => $agentId, '@url' => $url]
      );
    }
    catch (RequestException $e) {
      $this->loggerFactory->get('ab_agent')->warning(
        'Webhook delivery failed for agent @agent (@id) at @url: @error',
        [
          '@agent' => $agentName,
          '@id' => $agentId,
          '@url' => $url,
          '@error' => $e->getMessage(),
        ]
      );
    }
    catch (GuzzleException $e) {
      $this->loggerFactory->get('ab_agent')->warning(
        'Webhook delivery failed for agent @agent (@id) at @url: @error',
        [
          '@agent' => $agentName,
          '@id' => $agentId,
          '@url' => $url,
          '@error' => $e->getMessage(),
        ]
      );
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('ab_agent')->error(
        'Unexpected error during webhook delivery for agent @agent (@id) at @url: @error',
        [
          '@agent' => $agentName,
          '@id' => $agentId,
          '@url' => $url,
          '@error' => $e->getMessage(),
        ]
      );
    }
  }

}
