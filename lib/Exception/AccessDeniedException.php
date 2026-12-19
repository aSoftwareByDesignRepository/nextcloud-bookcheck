<?php

declare(strict_types=1);

namespace OCA\BookCheck\Exception;

/**
 * Thrown by access-door middleware; mapped to uniform 404 (no oracle).
 */
class AccessDeniedException extends \RuntimeException {
}
