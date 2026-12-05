<?php

namespace Laalaalaee\DatabaseTools\Exceptions;

use RuntimeException;

/**
 * A failure whose message is safe to show to the server owner.
 *
 * Any other exception may contain database host details (admin user, address),
 * so the panel shows a generic message for those and writes the details to the log.
 */
class DatabaseToolsException extends RuntimeException {}
