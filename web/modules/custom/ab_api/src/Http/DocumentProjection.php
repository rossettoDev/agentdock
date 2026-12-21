<?php

declare(strict_types=1);

namespace Drupal\ab_api\Http;

use Drupal\ab_document\DocumentRecord;

/**
 * Maps document rows to the public JSON contract.
 */
final class DocumentProjection {

  /**
   * Full document envelope data.
   *
   * @return array<string, mixed>
   *   Public Document object.
   */
  public function document(DocumentRecord $record): array {
    return [
      'id' => $record->uuid,
      'workspace_id' => $record->workspaceUuid,
      'board_id' => $record->boardUuid,
      'title' => $record->title,
      'slug' => $record->slug,
      'status' => $record->status,
      'version' => $record->version,
      'revision' => [
        'version' => $record->revisionVersion,
        'content_markdown' => $record->contentMarkdown,
        'content_hash' => $record->contentHash,
        'author_type' => $record->authorType,
        'author_id' => $record->authorId,
        'change_reason' => $record->changeReason,
        'created_at' => $this->iso($record->changed),
      ],
      'created_at' => $this->iso($record->created),
      'updated_at' => $this->iso($record->changed),
    ];
  }

  /**
   * Compact list row without the markdown body.
   *
   * @param array{id: string, board_id: string, title: string, slug: string, status: string, version: int, updated_at: int} $row
   *   Summary from DocumentService::listBoard.
   *
   * @return array<string, mixed>
   *   Public DocumentSummary object.
   */
  public function summary(array $row): array {
    return [
      'id' => $row['id'],
      'board_id' => $row['board_id'],
      'title' => $row['title'],
      'slug' => $row['slug'],
      'status' => $row['status'],
      'version' => $row['version'],
      'updated_at' => $this->iso($row['updated_at']),
    ];
  }

  /**
   * Task link row. No markdown.
   *
   * @param array{id: string, title: string, slug: string, status: string} $row
   *   Summary from the task link list.
   *
   * @return array<string, mixed>
   *   Public TaskDocument object.
   */
  public function taskLink(array $row): array {
    return [
      'id' => $row['id'],
      'title' => $row['title'],
      'slug' => $row['slug'],
      'status' => $row['status'],
    ];
  }

  /**
   * One revision row.
   *
   * @param array<string, mixed> $row
   *   Stored revision row.
   *
   * @return array<string, mixed>
   *   Public DocumentRevision object.
   */
  public function revision(array $row): array {
    return [
      'version' => (int) $row['version'],
      'content_markdown' => (string) $row['content_markdown'],
      'content_hash' => (string) $row['content_hash'],
      'author_type' => (string) $row['author_type'],
      'author_id' => (string) $row['author_id'],
      'change_reason' => $row['change_reason'] !== NULL ? (string) $row['change_reason'] : NULL,
      'created_at' => $this->iso((int) $row['created']),
    ];
  }

  /**
   * Formats a UTC unix timestamp as ISO-8601.
   */
  private function iso(int $stamp): string {
    return gmdate('Y-m-d\TH:i:s\Z', $stamp);
  }

}
