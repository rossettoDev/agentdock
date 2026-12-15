<?php

declare(strict_types=1);

namespace Drupal\ab_memory;

/**
 * Outcome of turning an event or a delivery into memory.
 */
final class MemoryCaptureResult {

  public function __construct(
    public readonly MemoryRecord $record,
    public readonly bool $created,
  ) {}

}
