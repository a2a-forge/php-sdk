<?php

declare(strict_types=1);

namespace A2aForge\Client\Http;

use InvalidArgumentException;

use function explode;
use function strlen;
use function substr;

/**
 * Incremental SSE parser: bytes in (arbitrary network boundaries),
 * complete events out. Byte-oriented, so split multi-byte UTF-8
 * sequences are safe (0x0A never occurs inside a UTF-8 multibyte
 * sequence).
 *
 * Handles LF and CRLF line endings, comment lines (`:`), multi-line
 * `data:` fields (joined with `\n`), `event:`/`id:` fields, and
 * empty-line dispatch. `retry:` and unknown fields are ignored per
 * the SSE spec. Each frame is bounded by `$maxFrameBytes` (raw
 * block bytes); exceeding it throws
 * {@see SseFrameTooLargeException} instead of buffering unboundedly.
 *
 * {@see finish()} must be called at EOF: a pending unterminated
 * frame with data is a parse error, never silently delivered or
 * dropped.
 */
final class SseParser
{
    public const DEFAULT_MAX_FRAME_BYTES = 1_048_576;

    private string $buffer = '';

    /** @var list<string> */
    private array $dataLines = [];

    private ?string $eventName = null;

    private ?string $eventId = null;

    private int $frameBytes = 0;

    private bool $finished = false;

    public function __construct(
        private readonly int $maxFrameBytes = self::DEFAULT_MAX_FRAME_BYTES,
    ) {
        if ($this->maxFrameBytes < 1) {
            throw new InvalidArgumentException('Maximum SSE frame size must be a positive number of bytes.');
        }
    }

    /**
     * Feed raw bytes; returns every event completed by them.
     *
     * @return list<SseEvent>
     */
    public function feed(string $bytes): array
    {
        if ($this->finished) {
            throw new SseParseException('SSE parser fed after finish().');
        }

        $this->buffer .= $bytes;
        $events        = [];

        while (($end = strpos($this->buffer, "\n")) !== false) {
            $line         = substr($this->buffer, 0, $end + 1);
            $this->buffer = substr($this->buffer, $end + 1);
            $event        = $this->consumeLine(rtrim($line, "\r\n"));
            if ($event !== null) {
                $events[] = $event;
            }
        }

        if (strlen($this->buffer) + $this->frameBytes > $this->maxFrameBytes) {
            throw new SseFrameTooLargeException(
                'SSE frame exceeded the maximum of ' . $this->maxFrameBytes . ' bytes.',
            );
        }

        return $events;
    }

    /**
     * Signal EOF. Returns any final event only when the stream
     * ended exactly on an event boundary; an unterminated frame
     * carrying data is an error.
     *
     * @return list<SseEvent>
     */
    public function finish(): array
    {
        if ($this->finished) {
            return [];
        }
        $this->finished = true;

        $pending = trim($this->buffer) !== '' || $this->dataLines !== [] || $this->eventName !== null || $this->eventId !== null;
        $this->buffer = '';

        if ($pending) {
            throw new SseParseException('Incomplete SSE frame at end of stream.');
        }

        return [];
    }

    private function consumeLine(string $line): ?SseEvent
    {
        $this->frameBytes += strlen($line) + 1;
        if ($this->frameBytes > $this->maxFrameBytes) {
            throw new SseFrameTooLargeException(
                'SSE frame exceeded the maximum of ' . $this->maxFrameBytes . ' bytes.',
            );
        }

        if ($line === '') {
            $event              = $this->dispatch();
            $this->frameBytes   = 0;

            return $event;
        }

        if ($line[0] === ':') {
            return null;
        }

        $colon = strpos($line, ':');
        if ($colon === false) {
            $field = $line;
            $value = '';
        } else {
            $field = substr($line, 0, $colon);
            $value = substr($line, $colon + 1);
            if (str_starts_with($value, ' ')) {
                $value = substr($value, 1);
            }
        }

        match ($field) {
            'data'  => $this->dataLines[] = $value,
            'event' => $this->eventName = $value,
            'id'    => $this->eventId = $value,
            default => null,
        };

        return null;
    }

    private function dispatch(): ?SseEvent
    {
        if ($this->dataLines === []) {
            $this->eventName = null;
            $this->eventId   = null;

            return null;
        }

        $event               = new SseEvent(implode("\n", $this->dataLines), $this->eventName, $this->eventId);
        $this->dataLines     = [];
        $this->eventName     = null;
        $this->eventId       = null;

        return $event;
    }
}
