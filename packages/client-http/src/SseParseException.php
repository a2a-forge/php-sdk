<?php

declare(strict_types=1);

namespace A2aForge\Client\Http;

use RuntimeException;

/**
 * Malformed SSE input: an unterminated frame at EOF or an
 * oversized frame (see {@see SseFrameTooLargeException}).
 * Protocol clients must surface this, never silently drop the
 * affected frame.
 */
class SseParseException extends RuntimeException
{
}
