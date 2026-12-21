<?php

declare(strict_types=1);

namespace Drupal\ab_document;

/**
 * Rejects the same secret patterns MemoryContentGuard rejects.
 */
final class DocumentContentGuard {

  /**
   * Ensures title, slug, markdown and the change reason carry no secret.
   *
   * @throws \Drupal\ab_document\DocumentRejectedException
   *   A sensitive pattern was detected.
   */
  public function assertSafe(string $title, string $slug, string $markdown, ?string $changeReason = NULL): void {
    $parts = [$title, $slug, $markdown];
    if ($changeReason !== NULL && $changeReason !== '') {
      $parts[] = $changeReason;
    }
    $haystack = implode("\n", $parts);
    if ($this->looksSensitive($haystack)) {
      throw new DocumentRejectedException('Document content looks sensitive.');
    }
  }

  /**
   * Reports whether the text matches the memory pilot heuristic.
   */
  private function looksSensitive(string $text): bool {
    if (preg_match('/Authorization\s*:\s*Bearer/i', $text) === 1) {
      return TRUE;
    }
    if (preg_match('/BEGIN (?:RSA )?PRIVATE KEY/', $text) === 1) {
      return TRUE;
    }
    if (preg_match('/\bab_[0-9a-f]{16,}\.[0-9a-f]{32,}\b/i', $text) === 1) {
      return TRUE;
    }
    if (preg_match('/(?im)^[ \t]*(?:api_key|password|secret|lease_token)[ \t]*=[ \t]*\S+/', $text) === 1) {
      return TRUE;
    }
    return FALSE;
  }

}
