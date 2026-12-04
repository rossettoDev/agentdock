<?php

declare(strict_types=1);

namespace Drupal\ab_agent;

/**
 * Shared lease TTL and heartbeat guidance for agents.
 *
 * Renew sets expiry to now + TTL. Heartbeats should land about every
 * HEARTBEAT_INTERVAL seconds, well before the TTL elapses.
 */
final class LeasePolicy {

  /**
   * Default seconds a claim holds the task before the next renew.
   */
  public const TTL_DEFAULT = 120;

  /**
   * Lowest accepted per-agent TTL.
   */
  public const TTL_MIN = 60;

  /**
   * Highest accepted per-agent TTL (long reads).
   */
  public const TTL_MAX = 900;

  /**
   * Suggested seconds between renew_lease / heartbeat calls.
   */
  public const HEARTBEAT_INTERVAL = 30;

  /**
   * Clamps a configured TTL into the accepted bounds.
   */
  public static function clampTtl(int $ttl): int {
    if ($ttl < self::TTL_MIN) {
      return self::TTL_MIN;
    }
    if ($ttl > self::TTL_MAX) {
      return self::TTL_MAX;
    }
    return $ttl;
  }

}
