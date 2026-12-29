<?php

declare(strict_types=1);

namespace Selfoss\helpers;

use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

/**
 * Thrown by {@see SsrfGuard} when an outgoing request would reach a
 * non-public address or use a disallowed URL scheme.
 *
 * Implements PSR-18 ClientExceptionInterface so that HTTP consumers such as
 * SimplePie and Graby treat a blocked request as an ordinary fetch failure
 * instead of crashing.
 */
final class SsrfException extends RuntimeException implements ClientExceptionInterface {
}
