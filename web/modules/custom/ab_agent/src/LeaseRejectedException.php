<?php

declare(strict_types=1);

namespace Drupal\ab_agent;

/**
 * The presented lease cannot mutate the execution.
 *
 * The message is a stable human phrase and never includes the lease
 * secret. errorCode() is the machine code agents should branch on.
 * effectCommitted means the domain write already landed and must not
 * be rolled back by an outer idempotency transaction.
 */
final class LeaseRejectedException extends \RuntimeException {

  public const EXPIRED = 'The lease is expired.';

  public const TOKEN = 'The lease token does not match.';

  public const GENERATION = 'The lease generation does not match.';

  public const STATE = 'The execution is not active.';

  public const CODE_EXPIRED = 'lease_expired';

  public const CODE_TOKEN = 'lease_token_stale';

  public const CODE_STATE = 'execution_not_active';

  public function __construct(
    string $message,
    public readonly bool $effectCommitted = FALSE,
  ) {
    parent::__construct($message);
  }

  /**
   * Returns the stable API / MCP error code for this rejection.
   */
  public function errorCode(): string {
    return match ($this->getMessage()) {
      self::EXPIRED => self::CODE_EXPIRED,
      self::TOKEN, self::GENERATION => self::CODE_TOKEN,
      self::STATE => self::CODE_STATE,
      default => 'conflict',
    };
  }

  /**
   * Returns a short actionable detail for problem+json.
   */
  public function detail(): string {
    return match ($this->getMessage()) {
      self::EXPIRED => 'The lease expired. Re-claim the task.',
      self::TOKEN, self::GENERATION => 'The lease token is stale. Re-claim the task.',
      self::STATE => 'The execution is not active. Re-claim the task.',
      default => 'The request conflicts with the current state.',
    };
  }

}
