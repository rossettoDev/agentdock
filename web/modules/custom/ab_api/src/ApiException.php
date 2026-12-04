<?php

declare(strict_types=1);

namespace Drupal\ab_api;

/**
 * A safe API failure with a fixed status and code.
 *
 * The detail is written by this module. It is not an exception from
 * the domain and it never carries a stack frame to the client.
 * effectCommitted means a domain side effect already landed and the
 * idempotency wrapper must commit that write while still failing.
 */
final class ApiException extends \RuntimeException {

  public function __construct(
    public readonly int $status,
    public readonly string $errorCode,
    string $detail,
    public readonly bool $effectCommitted = FALSE,
  ) {
    parent::__construct($detail);
  }

}
