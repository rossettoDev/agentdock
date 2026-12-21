<?php

declare(strict_types=1);

namespace Drupal\ab_api\Http;

use Drupal\ab_agent\AgentAccessDeniedException;
use Drupal\ab_agent\AgentTokenScope;
use Drupal\ab_api\ApiException;
use Drupal\ab_api\IdempotencyKey;
use Drupal\ab_api\IdempotencyService;
use Drupal\ab_api\JsonPayload;
use Drupal\ab_api\PageQuery;
use Drupal\ab_api\ProblemDetails;
use Drupal\ab_api\StoredResponse;
use Drupal\ab_core\Authorization\ActorContext;
use Drupal\ab_core\Authorization\ScopedOperationDeniedException;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\ab_core\Authorization\WorkspacePermission;
use Drupal\ab_document\DocumentRecord;
use Drupal\ab_document\DocumentRejectedException;
use Drupal\ab_document\DocumentService;
use Drupal\ab_document\DocumentVersionConflictException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Serves document list, read and mutations through DocumentService.
 *
 * Authorization stays in the domain policy. This class maps CSRF, scopes,
 * If-Match, idempotency and Problem Details.
 */
final class DocumentCommands {

  private const CREATE_FIELDS = [
    'title',
    'content_markdown',
    'board_id',
    'slug',
    'change_reason',
  ];

  private const PATCH_FIELDS = [
    'title',
    'content_markdown',
    'slug',
    'change_reason',
    'version',
  ];

  public function __construct(
    private readonly ApiCaller $caller,
    private readonly IdempotencyService $idempotency,
    private readonly DocumentService $documents,
    private readonly DocumentProjection $projection,
  ) {}

  /**
   * Lists documents on one board. The default hides archived.
   *
   * @return array{data: list<array<string, mixed>>, page: array<string, mixed>}
   *   Document page.
   */
  public function listing(Request $request, string $workspaceUuid): array {
    $actor = $this->caller->actor($request, $workspaceUuid);
    $this->caller->assertScope($actor, AgentTokenScope::DOCUMENTS_READ);
    $board = $request->query->get('board', '');
    if (!is_string($board) || preg_match('/^[0-9a-f-]{36}$/', $board) !== 1) {
      throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
    }
    $status = $request->query->get('status', 'published');
    if (!is_string($status) || !in_array($status, ['published', 'archived'], TRUE)) {
      throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
    }
    $limit = $this->limit($request);
    $after = $this->uuidCursor($request->query->get('cursor'));
    $rows = $this->run(fn (): array => $this->documents->listBoard($actor, $board, $status));
    if ($after !== NULL) {
      $rows = $this->afterUuid($rows, $after);
    }
    $more = count($rows) > $limit;
    if ($more) {
      $rows = array_slice($rows, 0, $limit);
    }
    $data = [];
    foreach ($rows as $row) {
      $data[] = $this->projection->summary($row);
    }
    $next = NULL;
    if ($more && $rows !== []) {
      $next = $this->encodeCursor($rows[count($rows) - 1]['id']);
    }
    return [
      'data' => $data,
      'page' => [
        'limit' => $limit,
        'next_cursor' => $next,
      ],
    ];
  }

  /**
   * Reads one document.
   *
   * @return array{data: array<string, mixed>}
   *   Document envelope.
   */
  public function get(Request $request, string $workspaceUuid, string $documentUuid): array {
    $actor = $this->caller->actor($request, $workspaceUuid);
    $this->caller->assertScope($actor, AgentTokenScope::DOCUMENTS_READ);
    $record = $this->run(fn (): DocumentRecord => $this->documents->get($actor, $documentUuid));
    return ['data' => $this->projection->document($record)];
  }

  /**
   * Lists revisions of one document.
   *
   * @return array{data: list<array<string, mixed>>, page: array<string, mixed>}
   *   Revision page.
   */
  public function revisions(Request $request, string $workspaceUuid, string $documentUuid): array {
    $actor = $this->caller->actor($request, $workspaceUuid);
    $this->caller->assertScope($actor, AgentTokenScope::DOCUMENTS_READ);
    $limit = $this->limit($request);
    $after = $this->intCursor($request->query->get('cursor'));
    $rows = $this->run(fn (): array => $this->documents->listRevisions($actor, $documentUuid, 100));
    if ($after > 0) {
      $rows = array_values(array_filter(
        $rows,
        static fn (array $row): bool => (int) $row['version'] < $after,
      ));
    }
    $more = count($rows) > $limit;
    if ($more) {
      $rows = array_slice($rows, 0, $limit);
    }
    $data = [];
    foreach ($rows as $row) {
      $data[] = $this->projection->revision($row);
    }
    $next = NULL;
    if ($more && $rows !== []) {
      $next = (string) (int) $rows[count($rows) - 1]['version'];
    }
    return [
      'data' => $data,
      'page' => [
        'limit' => $limit,
        'next_cursor' => $next,
      ],
    ];
  }

  /**
   * Creates a published document.
   */
  public function create(Request $request, string $workspaceUuid): StoredResponse {
    $this->caller->assertCsrf($request);
    $actor = $this->caller->actor($request, $workspaceUuid);
    $this->caller->assertScope($actor, AgentTokenScope::DOCUMENTS_WRITE);
    $this->assertMayWrite($actor);
    $input = $this->createInput(JsonPayload::object($request->getContent()));
    return $this->idempotency->execute(
      $actor,
      'document.create',
      $workspaceUuid,
      IdempotencyKey::fromHeader($request->headers->get('Idempotency-Key')),
      $request->getContent(),
      function () use ($actor, $input): StoredResponse {
        $created = $this->run(fn (): DocumentRecord => $this->documents->create($actor, $input));
        return new StoredResponse(201, $this->encode($this->projection->document($created)));
      },
    );
  }

  /**
   * Appends a revision on a published document.
   */
  public function revise(Request $request, string $workspaceUuid, string $documentUuid): StoredResponse {
    $this->caller->assertCsrf($request);
    $actor = $this->caller->actor($request, $workspaceUuid);
    $this->caller->assertScope($actor, AgentTokenScope::DOCUMENTS_WRITE);
    $this->assertMayWrite($actor);
    $expected = $this->version($request);
    $input = $this->patchInput(JsonPayload::object($request->getContent()));
    return $this->idempotency->execute(
      $actor,
      'document.revise',
      $documentUuid,
      IdempotencyKey::fromHeader($request->headers->get('Idempotency-Key')),
      $request->getContent(),
      function () use ($actor, $documentUuid, $input, $expected): StoredResponse {
        $updated = $this->run(fn (): DocumentRecord => $this->documents->revise($actor, $documentUuid, $input, $expected));
        return new StoredResponse(200, $this->encode($this->projection->document($updated)));
      },
    );
  }

  /**
   * Archives a published document. Humans with write only.
   */
  public function archive(Request $request, string $workspaceUuid, string $documentUuid): StoredResponse {
    $this->caller->assertCsrf($request);
    $actor = $this->caller->actor($request, $workspaceUuid);
    $this->assertHumanWrite($actor);
    $expected = $this->version($request);
    $this->assertStatusBody($request);
    return $this->idempotency->execute(
      $actor,
      'document.archive',
      $documentUuid,
      IdempotencyKey::fromHeader($request->headers->get('Idempotency-Key')),
      $request->getContent(),
      function () use ($actor, $documentUuid, $expected): StoredResponse {
        $archived = $this->run(fn (): DocumentRecord => $this->documents->archive($actor, $documentUuid, $expected));
        return new StoredResponse(200, $this->encode($this->projection->document($archived)));
      },
    );
  }

  /**
   * Whitelists create body fields.
   *
   * @param array<string, mixed> $body
   *   JSON object.
   *
   * @return array<string, mixed>
   *   DocumentService input.
   */
  private function createInput(array $body): array {
    if (array_diff(array_keys($body), self::CREATE_FIELDS) !== []) {
      throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
    }
    foreach (['author_id', 'agent_id', 'workspace_id', 'status'] as $forbidden) {
      if (array_key_exists($forbidden, $body)) {
        throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
      }
    }
    return $body;
  }

  /**
   * Whitelists patch body fields without version.
   *
   * @param array<string, mixed> $body
   *   JSON object.
   *
   * @return array<string, mixed>
   *   DocumentService input.
   */
  private function patchInput(array $body): array {
    if (array_diff(array_keys($body), self::PATCH_FIELDS) !== []) {
      throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
    }
    unset($body['version']);
    if ($body === []) {
      throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
    }
    return $body;
  }

  /**
   * Requires If-Match and a matching body version.
   */
  private function version(Request $request): int {
    $expected = $this->caller->ifMatch($request);
    $body = JsonPayload::object($request->getContent());
    $stated = $body['version'] ?? NULL;
    if (!is_int($stated) && !(is_string($stated) && preg_match('/^[1-9][0-9]*$/', $stated) === 1)) {
      throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
    }
    if ((int) $stated !== $expected) {
      throw new ApiException(412, 'stale_version', ProblemDetails::fixedDetail(412));
    }
    return $expected;
  }

  /**
   * Requires an archive body with only version.
   */
  private function assertStatusBody(Request $request): void {
    $body = JsonPayload::object($request->getContent());
    if (array_diff(array_keys($body), ['version']) !== []) {
      throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
    }
  }

  /**
   * Humans need write. Agents rely on the document scope and the board gate.
   */
  private function assertMayWrite(ActorContext $actor): void {
    if ($actor->actorType === ActorContext::TYPE_AGENT) {
      return;
    }
    if (!$actor->allows(WorkspacePermission::WRITE)) {
      throw new ScopedOperationDeniedException();
    }
  }

  /**
   * Archive stays a human write.
   */
  private function assertHumanWrite(ActorContext $actor): void {
    if ($actor->actorType === ActorContext::TYPE_AGENT) {
      throw new ScopedOperationDeniedException();
    }
    if (!$actor->allows(WorkspacePermission::WRITE)) {
      throw new ScopedOperationDeniedException();
    }
  }

  /**
   * Runs a domain call and maps failures without leaking secrets.
   */
  private function run(callable $call): mixed {
    try {
      return $call();
    }
    catch (DocumentVersionConflictException) {
      throw new ApiException(412, 'stale_version', ProblemDetails::fixedDetail(412));
    }
    catch (DocumentRejectedException) {
      throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
    }
    catch (\InvalidArgumentException) {
      throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
    }
    catch (AgentAccessDeniedException | ScopedResourceNotFoundException | ScopedOperationDeniedException $exception) {
      throw $exception;
    }
  }

  /**
   * Drops rows until after the cursor id.
   *
   * @param list<array{id: string, board_id: string, title: string, slug: string, status: string, version: int, updated_at: int}> $rows
   *   Ordered summaries.
   * @param string $after
   *   Cursor id already returned.
   *
   * @return list<array{id: string, board_id: string, title: string, slug: string, status: string, version: int, updated_at: int}>
   *   Remaining summaries.
   */
  private function afterUuid(array $rows, string $after): array {
    $seen = FALSE;
    $kept = [];
    foreach ($rows as $row) {
      if ($seen) {
        $kept[] = $row;
        continue;
      }
      if ($row['id'] === $after) {
        $seen = TRUE;
      }
    }
    return $kept;
  }

  /**
   * Reads the shared page limit.
   */
  private function limit(Request $request): int {
    $raw = $request->query->get('limit');
    return PageQuery::limit(is_string($raw) ? $raw : NULL);
  }

  /**
   * Decodes an opaque UUID cursor.
   */
  private function uuidCursor(mixed $cursor): ?string {
    if ($cursor === NULL || $cursor === '') {
      return NULL;
    }
    if (!is_string($cursor)) {
      throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
    }
    $raw = base64_decode($cursor, TRUE);
    if (!is_string($raw) || preg_match('/^[0-9a-f-]{36}$/', $raw) !== 1) {
      throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
    }
    return $raw;
  }

  /**
   * Encodes a UUID cursor.
   */
  private function encodeCursor(string $uuid): string {
    return base64_encode($uuid);
  }

  /**
   * Decodes a numeric revision cursor.
   */
  private function intCursor(mixed $cursor): int {
    if ($cursor === NULL || $cursor === '') {
      return 0;
    }
    if (!is_string($cursor) || preg_match('/^[1-9][0-9]*$/', $cursor) !== 1) {
      throw new ApiException(422, 'invalid', ProblemDetails::fixedDetail(422));
    }
    return (int) $cursor;
  }

  /**
   * Encodes a data envelope.
   *
   * @param array<string, mixed> $data
   *   Public document.
   */
  private function encode(array $data): string {
    return json_encode(['data' => $data], JSON_THROW_ON_ERROR);
  }

}
