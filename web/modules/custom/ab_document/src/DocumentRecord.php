<?php

declare(strict_types=1);

namespace Drupal\ab_document;

/**
 * Public projection of a board document and its current revision.
 */
final class DocumentRecord {

  public function __construct(
    public readonly string $uuid,
    public readonly string $workspaceUuid,
    public readonly string $boardUuid,
    public readonly string $title,
    public readonly string $slug,
    public readonly string $status,
    public readonly int $version,
    public readonly int $revisionVersion,
    public readonly string $contentMarkdown,
    public readonly string $contentHash,
    public readonly string $authorType,
    public readonly string $authorId,
    public readonly ?string $changeReason,
    public readonly int $created,
    public readonly int $changed,
  ) {}

  /**
   * Compact row for lists and task links.
   *
   * @return array{id: string, title: string, slug: string, status: string}
   *   Public summary without the markdown body.
   */
  public function summary(): array {
    return [
      'id' => $this->uuid,
      'title' => $this->title,
      'slug' => $this->slug,
      'status' => $this->status,
    ];
  }

}
