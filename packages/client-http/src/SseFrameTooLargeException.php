<?php

declare(strict_types=1);

namespace A2aForge\Client\Http;

/**
 * A single SSE frame exceeded the parser's byte bound. The bound
 * exists so a hostile or broken peer cannot force unbounded
 * in-memory buffering; exceeding it is a hard protocol failure.
 */
final class SseFrameTooLargeException extends SseParseException
{
}
