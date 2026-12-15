<?php

declare(strict_types=1);

namespace Drupal\ab_memory;

use Drupal\ab_core\Authorization\ActorContext;
use Drupal\ab_core\Authorization\ScopedResourceNotFoundException;
use Drupal\Core\Database\Connection;

/**
 * Exports published memory as Markdown plus a JSON manifest.
 *
 * The open format is agentdock-memory-markdown-v1: one manifest and one
 * Markdown file per entry. OKF is not assumed. Archived entries stay out.
 * The bundle never carries a lease token or a bearer.
 */
final class MemoryExport {

  public const FORMAT = 'agentdock-memory-markdown-v1';

  public const LIMIT = 100;

  private const FORBIDDEN = [
    'authorization',
    'bearer',
    'idempotency_key',
    'lease_token',
    'password',
    'secret',
    'token',
  ];

  public function __construct(
    private readonly MemoryService $memory,
    private readonly Connection $database,
  ) {}

  /**
   * Builds the manifest and the Markdown files the actor may read.
   *
   * @return array<string, mixed>
   *   Format, workspace, entries and files.
   */
  public function export(ActorContext $actor): array {
    $records = $this->memory->listVisible($actor, ['status' => 'published'], self::LIMIT);
    $entries = [];
    $files = [];
    foreach ($records as $record) {
      if ($record->status !== 'published') {
        continue;
      }
      $path = 'entries/' . $record->uuid . '.md';
      $files[$path] = $record->contentMarkdown;
      $entries[] = [
        'id' => $record->uuid,
        'revision' => $record->revisionVersion,
        'title' => $record->title,
        'kind' => $record->kind,
        'status' => 'published',
        'board_id' => $record->boardUuid,
        'task_id' => $record->taskUuid,
        'source_type' => $record->sourceType,
        'source_id' => $record->sourceId,
        'content_sha256' => $record->contentHash,
        'path' => $path,
      ];
    }
    return [
      'format' => self::FORMAT,
      'workspace_id' => $actor->workspaceId,
      'entries' => $entries,
      'files' => $files,
    ];
  }

  /**
   * Restores a compatible bundle without duplicating an existing hash.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Actor restoring the bundle.
   * @param array<string, mixed> $bundle
   *   Manifest plus Markdown files.
   *
   * @return array{created: int, kept: int}
   *   How many entries were written and how many already existed.
   */
  public function restore(ActorContext $actor, array $bundle): array {
    $this->assertCompatible($bundle);
    if (($bundle['workspace_id'] ?? NULL) !== $actor->workspaceId) {
      throw new ScopedResourceNotFoundException();
    }
    $created = 0;
    $kept = 0;
    foreach ($bundle['entries'] as $entry) {
      if (!is_array($entry)) {
        throw new \InvalidArgumentException('Memory export entry is invalid.');
      }
      if ($this->alreadyStored($actor, $entry)) {
        $kept++;
        continue;
      }
      $path = (string) $entry['path'];
      $input = [
        'uuid' => (string) $entry['id'],
        'title' => (string) $entry['title'],
        'content_markdown' => (string) $bundle['files'][$path],
        'kind' => (string) $entry['kind'],
        'source_type' => (string) $entry['source_type'],
      ];
      if (is_string($entry['board_id'] ?? NULL) && $entry['board_id'] !== '') {
        $input['board_id'] = $entry['board_id'];
      }
      if (is_string($entry['task_id'] ?? NULL) && $entry['task_id'] !== '') {
        $input['task_id'] = $entry['task_id'];
      }
      if (is_string($entry['source_id'] ?? NULL) && $entry['source_id'] !== '') {
        $input['source_id'] = $entry['source_id'];
      }
      $this->memory->createDraft($actor, $input);
      $created++;
    }
    return ['created' => $created, 'kept' => $kept];
  }

  /**
   * True when this workspace already has the same text on the same board.
   *
   * @param \Drupal\ab_core\Authorization\ActorContext $actor
   *   Actor whose workspace is searched.
   * @param array<string, mixed> $entry
   *   Manifest entry.
   */
  private function alreadyStored(ActorContext $actor, array $entry): bool {
    $query = $this->database->select('ab_memory_entry', 'e');
    $query->join('ab_memory_revision', 'r', 'r.id = e.current_revision_id');
    $query->join('ab_workspace', 'w', 'w.id = e.workspace');
    $query->leftJoin('ab_board', 'b', 'b.id = e.board_id');
    $query->fields('e', ['uuid']);
    $query->condition('w.uuid', $actor->workspaceId);
    $query->condition('r.content_hash', (string) $entry['content_sha256']);
    $board = $entry['board_id'] ?? NULL;
    if (is_string($board) && $board !== '') {
      $query->condition('b.uuid', $board);
    }
    else {
      $query->isNull('e.board_id');
    }
    $query->range(0, 1);
    return $query->execute()->fetchField() !== FALSE;
  }

  /**
   * Rejects a bundle that is not the chosen format or whose file was altered.
   *
   * @param array<string, mixed> $bundle
   *   Manifest plus Markdown files.
   */
  public function assertCompatible(array $bundle): void {
    $this->assertKeys($bundle);
    if (($bundle['format'] ?? NULL) !== self::FORMAT) {
      throw new \InvalidArgumentException('Memory export format is not supported.');
    }
    if (!is_string($bundle['workspace_id'] ?? NULL) || $bundle['workspace_id'] === '') {
      throw new \InvalidArgumentException('Memory export workspace is invalid.');
    }
    $entries = $bundle['entries'] ?? NULL;
    $files = $bundle['files'] ?? NULL;
    if (!is_array($entries) || !is_array($files)) {
      throw new \InvalidArgumentException('Memory export entries are invalid.');
    }
    foreach ($entries as $entry) {
      if (!is_array($entry)) {
        throw new \InvalidArgumentException('Memory export entry is invalid.');
      }
      $this->assertKeys($entry);
      $path = $entry['path'] ?? NULL;
      $hash = $entry['content_sha256'] ?? NULL;
      if (!is_string($path) || !isset($files[$path]) || !is_string($files[$path])) {
        throw new \InvalidArgumentException('Memory export file is missing.');
      }
      if (!is_string($hash) || !hash_equals($hash, hash('sha256', $files[$path]))) {
        throw new \InvalidArgumentException('Memory export file does not match the manifest.');
      }
      if (($entry['status'] ?? NULL) !== 'published') {
        throw new \InvalidArgumentException('Memory export includes a non-published entry.');
      }
    }
  }

  /**
   * Rejects secret-bearing keys anywhere in the bundle.
   *
   * @param array<mixed> $value
   *   Manifest fragment.
   */
  private function assertKeys(array $value): void {
    foreach ($value as $key => $item) {
      if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN, TRUE)) {
        throw new \InvalidArgumentException('Memory export carries a forbidden field.');
      }
      if (is_array($item)) {
        $this->assertKeys($item);
      }
    }
  }

}
