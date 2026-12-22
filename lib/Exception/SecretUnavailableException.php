<?php

declare(strict_types=1);

namespace OCA\BookCheck\Exception;

/**
 * FM-15 / INV-3: a stored integration secret cannot be read (missing or
 * rotated Nextcloud secret). The UI must ask an admin to re-enter it; code
 * must never fall back to plaintext or an empty password.
 */
class SecretUnavailableException extends \RuntimeException
{
}
