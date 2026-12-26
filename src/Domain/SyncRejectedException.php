<?php

declare(strict_types=1);

namespace Pam\Native\LaravelSync\Domain;

use RuntimeException;

/**
 * Rejects an operation with a message that is safe to show to the client.
 *
 * Any other exception thrown by a collection handler is reported to the
 * application's exception handler and answered with a fixed message.
 */
final class SyncRejectedException extends RuntimeException {}
