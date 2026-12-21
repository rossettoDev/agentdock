<?php

declare(strict_types=1);

namespace Drupal\ab_document;

/**
 * Raised when a document mutation breaks a domain rule.
 *
 * The HTTP API maps this to 422 without echoing the offending body.
 */
final class DocumentRejectedException extends \RuntimeException {
}
