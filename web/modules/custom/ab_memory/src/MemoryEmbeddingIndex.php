<?php

declare(strict_types=1);

namespace Drupal\ab_memory;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Optional vector projection. The lexical index stays the fallback.
 *
 * Access filters run before ranking. A failed embedder does not roll back
 * the memory write and does not replace a lexical hit list.
 */
final class MemoryEmbeddingIndex {

  /**
   * Cosine below this returns the lexical ranking unchanged.
   *
   * A one-word query against a longer document dilutes the cosine, so the
   * floor stays low enough to keep a real stem overlap.
   */
  public const MIN_COSINE = 0.2;

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly MemoryEmbedderInterface $embedder,
    private readonly MemorySearchIndex $lexical,
  ) {}

  /**
   * Upserts the vector for one published or archived entry.
   *
   * Embedder failures are stored as state failed and are not rethrown.
   *
   * @param array<string, mixed> $entry
   *   Entry row.
   * @param array<string, mixed> $revision
   *   Current revision row.
   */
  public function sync(array $entry, array $revision): void {
    if (!$this->database->schema()->tableExists('ab_memory_embedding')) {
      return;
    }
    $status = (string) $entry['status'];
    if (!in_array($status, ['published', 'archived'], TRUE)) {
      $this->remove((int) $entry['id']);
      return;
    }
    $document = trim((string) $entry['title'] . "\n" . (string) $revision['content_markdown']);
    $vector = NULL;
    $state = 'failed';
    try {
      $encoded = json_encode($this->embedder->embed($document));
      if (is_string($encoded)) {
        $vector = $encoded;
        $state = 'ready';
      }
    }
    catch (\Throwable) {
      $vector = NULL;
      $state = 'failed';
    }
    $this->database->merge('ab_memory_embedding')
      ->keys(['entry_id' => (int) $entry['id']])
      ->fields([
        'entry_uuid' => (string) $entry['uuid'],
        'workspace' => (int) $entry['workspace'],
        'board_id' => isset($entry['board_id']) ? (int) $entry['board_id'] : NULL,
        'revision_id' => (int) $revision['id'],
        'status' => $status,
        'kind' => (string) $entry['kind'],
        'model' => $this->embedder->model(),
        'vector' => $vector,
        'state' => $state,
        'indexed_at' => $this->time->getRequestTime(),
      ])
      ->execute();
  }

  /**
   * Drops one entry from the projection.
   */
  public function remove(int $entryId): void {
    if (!$this->database->schema()->tableExists('ab_memory_embedding')) {
      return;
    }
    $this->database->delete('ab_memory_embedding')
      ->condition('entry_id', $entryId)
      ->execute();
  }

  /**
   * Rebuilds vectors from durable entries.
   *
   * @return int
   *   Rows written.
   */
  public function rebuild(?int $workspaceId = NULL): int {
    if (!$this->database->schema()->tableExists('ab_memory_embedding')) {
      return 0;
    }
    $delete = $this->database->delete('ab_memory_embedding');
    if ($workspaceId !== NULL) {
      $delete->condition('workspace', $workspaceId);
    }
    $delete->execute();
    $select = $this->database->select('ab_memory_entry', 'e');
    $select->fields('e');
    $select->condition('e.status', ['published', 'archived'], 'IN');
    if ($workspaceId !== NULL) {
      $select->condition('e.workspace', $workspaceId);
    }
    $count = 0;
    foreach ($select->execute() as $entry) {
      $row = (array) $entry;
      $revision = $this->database->select('ab_memory_revision', 'r')
        ->fields('r')
        ->condition('r.id', (int) $row['current_revision_id'])
        ->condition('r.entry_id', (int) $row['id'])
        ->execute()
        ->fetchAssoc();
      if ($revision === FALSE) {
        continue;
      }
      $this->sync($row, $revision);
      $count++;
    }
    return $count;
  }

  /**
   * Ranks by cosine, or returns the lexical hits when the embedder is down.
   *
   * @param int $workspaceId
   *   Internal workspace id.
   * @param int[]|null $boardIds
   *   Board filter. NULL means every board in the workspace.
   * @param string[] $statuses
   *   Status filter. Applied before ranking.
   * @param string $query
   *   Text to embed, or to match lexically when the embedder fails.
   * @param string|null $kind
   *   Optional kind filter.
   * @param int $limit
   *   Maximum hits.
   *
   * @return list<array{uuid: string, excerpt: string, revision_version: int, rank: float}>
   *   Ranked hits.
   */
  public function search(
    int $workspaceId,
    ?array $boardIds,
    array $statuses,
    string $query,
    ?string $kind,
    int $limit = 50,
  ): array {
    $lexical = $this->lexical->search($workspaceId, $boardIds, $statuses, $query, $kind, $limit);
    if (!$this->database->schema()->tableExists('ab_memory_embedding')) {
      return $lexical;
    }
    try {
      $probe = $this->embedder->embed($query);
    }
    catch (\Throwable) {
      return $lexical;
    }
    if ($this->norm($probe) <= 0.0) {
      return $lexical;
    }
    $select = $this->database->select('ab_memory_embedding', 'v');
    $select->join('ab_memory_search_index', 'i', 'i.entry_id = v.entry_id');
    $select->fields('v', ['entry_uuid', 'vector']);
    $select->fields('i', ['excerpt', 'revision_version']);
    $select->condition('v.workspace', $workspaceId);
    $select->condition('v.state', 'ready');
    $select->isNotNull('v.vector');
    if ($statuses === []) {
      return [];
    }
    $select->condition('v.status', $statuses, 'IN');
    if ($boardIds !== NULL) {
      if ($boardIds === []) {
        return [];
      }
      $select->condition('v.board_id', $boardIds, 'IN');
    }
    if ($kind !== NULL && $kind !== '') {
      $select->condition('v.kind', $kind);
    }
    $scored = [];
    foreach ($select->execute() as $row) {
      $stored = json_decode((string) $row->vector, TRUE);
      if (!is_array($stored)) {
        continue;
      }
      $cosine = $this->cosine($probe, $stored);
      if ($cosine < self::MIN_COSINE) {
        continue;
      }
      $scored[] = [
        'uuid' => (string) $row->entry_uuid,
        'excerpt' => (string) $row->excerpt,
        'revision_version' => (int) $row->revision_version,
        'rank' => $cosine,
      ];
    }
    if ($scored === []) {
      return $lexical;
    }
    usort($scored, static fn (array $left, array $right): int => $right['rank'] <=> $left['rank']);
    return array_slice($scored, 0, max(1, min(100, $limit)));
  }

  /**
   * Cosine of two equal-length vectors.
   *
   * @param list<float> $left
   *   Query vector.
   * @param array<mixed> $right
   *   Stored vector.
   */
  private function cosine(array $left, array $right): float {
    $dot = 0.0;
    $leftNorm = 0.0;
    $rightNorm = 0.0;
    $length = min(count($left), count($right));
    for ($index = 0; $index < $length; $index++) {
      $a = (float) $left[$index];
      $b = (float) $right[$index];
      $dot += $a * $b;
      $leftNorm += $a * $a;
      $rightNorm += $b * $b;
    }
    if ($leftNorm <= 0.0 || $rightNorm <= 0.0) {
      return 0.0;
    }
    return $dot / sqrt($leftNorm * $rightNorm);
  }

  /**
   * Euclidean length.
   *
   * @param list<float> $vector
   *   Vector.
   */
  private function norm(array $vector): float {
    $sum = 0.0;
    foreach ($vector as $value) {
      $sum += $value * $value;
    }
    return sqrt($sum);
  }

}
