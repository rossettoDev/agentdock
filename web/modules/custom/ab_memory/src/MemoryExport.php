<?php

declare(strict_types=1);

namespace Drupal\ab_memory;

use Drupal\ab_core\Authorization\ActorContext;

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
