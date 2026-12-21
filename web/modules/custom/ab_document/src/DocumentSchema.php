<?php

declare(strict_types=1);

namespace Drupal\ab_document;

/**
 * Installs document tables on new and existing sites.
 */
final class DocumentSchema {

  /**
   * Schema for one board document.
   *
   * @return array<string, mixed>
   *   A hook_schema table definition.
   */
  public static function entryTable(): array {
    return [
      'description' => 'Architecture document scoped to one board.',
      'fields' => [
        'id' => [
          'description' => 'Primary identifier.',
          'type' => 'serial',
          'unsigned' => TRUE,
          'not null' => TRUE,
          'size' => 'big',
        ],
        'uuid' => [
          'description' => 'Public identifier.',
          'type' => 'varchar',
          'length' => 128,
          'not null' => TRUE,
        ],
        'workspace' => [
          'description' => 'Workspace that owns the document.',
          'type' => 'int',
          'size' => 'big',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
        'board_id' => [
          'description' => 'Board that owns the document.',
          'type' => 'int',
          'size' => 'big',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
        'slug' => [
          'description' => 'Stable slug, unique on the board.',
          'type' => 'varchar',
          'length' => 80,
          'not null' => TRUE,
        ],
        'title' => [
          'description' => 'Short title.',
          'type' => 'varchar',
          'length' => 255,
          'not null' => TRUE,
        ],
        'status' => [
          'description' => 'published or archived.',
          'type' => 'varchar',
          'length' => 16,
          'not null' => TRUE,
        ],
        'current_revision_id' => [
          'description' => 'Current revision row id.',
          'type' => 'int',
          'size' => 'big',
          'unsigned' => TRUE,
          'not null' => FALSE,
        ],
        'version' => [
          'description' => 'Optimistic concurrency version.',
          'type' => 'int',
          'size' => 'big',
          'unsigned' => TRUE,
          'not null' => TRUE,
          'default' => 1,
        ],
        'created' => [
          'description' => 'UTC timestamp when the document was created.',
          'type' => 'int',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
        'changed' => [
          'description' => 'UTC timestamp of the last mutation.',
          'type' => 'int',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
      ],
      'primary key' => ['id'],
      'unique keys' => [
        'uuid' => ['uuid'],
        'board_slug' => ['board_id', 'slug'],
      ],
      'indexes' => [
        'workspace_board_status' => ['workspace', 'board_id', 'status'],
      ],
    ];
  }

  /**
   * Schema for an immutable revision.
   *
   * @return array<string, mixed>
   *   A hook_schema table definition.
   */
  public static function revisionTable(): array {
    return [
      'description' => 'Immutable content revisions of a board document.',
      'fields' => [
        'id' => [
          'description' => 'Primary identifier.',
          'type' => 'serial',
          'unsigned' => TRUE,
          'not null' => TRUE,
          'size' => 'big',
        ],
        'document_id' => [
          'description' => 'Document this revision belongs to.',
          'type' => 'int',
          'size' => 'big',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
        'version' => [
          'description' => 'Monotonic revision number.',
          'type' => 'int',
          'size' => 'big',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
        'content_markdown' => [
          'description' => 'Markdown body, at most 256 KiB.',
          'type' => 'text',
          'size' => 'big',
          'not null' => TRUE,
        ],
        'content_hash' => [
          'description' => 'SHA-256 of the normalized markdown.',
          'type' => 'varchar',
          'length' => 64,
          'not null' => TRUE,
        ],
        'author_type' => [
          'description' => 'human, agent or system.',
          'type' => 'varchar',
          'length' => 16,
          'not null' => TRUE,
        ],
        'author_id' => [
          'description' => 'Author taken from ActorContext.',
          'type' => 'varchar',
          'length' => 128,
          'not null' => TRUE,
        ],
        'change_reason' => [
          'description' => 'Optional reason for the revision.',
          'type' => 'varchar',
          'length' => 500,
          'not null' => FALSE,
        ],
        'created' => [
          'description' => 'UTC timestamp when the revision was written.',
          'type' => 'int',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
      ],
      'primary key' => ['id'],
      'unique keys' => [
        'document_version' => ['document_id', 'version'],
      ],
      'indexes' => [
        'document_id' => ['document_id'],
      ],
    ];
  }

  /**
   * Schema for the task-to-document list.
   *
   * @return array<string, mixed>
   *   A hook_schema table definition.
   */
  public static function taskLinkTable(): array {
    return [
      'description' => 'Documents explicitly referenced by a task.',
      'fields' => [
        'id' => [
          'description' => 'Primary identifier.',
          'type' => 'serial',
          'unsigned' => TRUE,
          'not null' => TRUE,
          'size' => 'big',
        ],
        'task_id' => [
          'description' => 'Task that cites the document.',
          'type' => 'int',
          'size' => 'big',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
        'document_id' => [
          'description' => 'Document cited by the task.',
          'type' => 'int',
          'size' => 'big',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
        'created' => [
          'description' => 'UTC timestamp when the link was written.',
          'type' => 'int',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
      ],
      'primary key' => ['id'],
      'unique keys' => [
        'task_document' => ['task_id', 'document_id'],
      ],
      'indexes' => [
        'document_id' => ['document_id'],
      ],
    ];
  }

  /**
   * Creates any missing document tables.
   */
  public static function install(): string {
    $schema = \Drupal::database()->schema();
    $messages = [];
    $tables = [
      'ab_document' => self::entryTable(),
      'ab_document_revision' => self::revisionTable(),
      'ab_task_document' => self::taskLinkTable(),
    ];
    foreach ($tables as $name => $definition) {
      if (!$schema->tableExists($name)) {
        $schema->createTable($name, $definition);
        $messages[] = sprintf('Created the %s table.', $name);
      }
    }
    if ($messages === []) {
      return 'Document schema already present.';
    }
    return implode(' ', $messages);
  }

}
