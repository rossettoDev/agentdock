<?php

declare(strict_types=1);

namespace Drupal\ab_document;

/**
 * Raised when a write targets a document version that is no longer current.
 *
 * The HTTP API maps a missing If-Match header to 428 and this exception to
 * 412.
 */
final class DocumentVersionConflictException extends \RuntimeException {
}
