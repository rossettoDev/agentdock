<?php

declare(strict_types=1);

namespace McpAdapter;

/**
 * Version of this local adapter process.
 *
 * The server publishes the oldest version that may operate. A newer
 * guide does not rewrite files on the agent machine.
 */
final class AdapterVersion {

  public const CURRENT = '1.1.0';

  /**
   * Reports whether this process is older than the server floor.
   */
  public static function below(string $minimum): bool {
    return version_compare(self::CURRENT, $minimum, '<');
  }

}
