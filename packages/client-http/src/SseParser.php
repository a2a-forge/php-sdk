<?php

declare(strict_types=1);

namespace A2aForge\Client\Http;

use InvalidArgumentException;

use function strlen;
use function str_starts_with;
use function substr;

/**
 * Incremental SSE parser: bytes in (arbitrary network boundaries),
 * complete events out. Byte-oriented, so split multi-byte UTF-8
 * sequences are safe (0x0A never occurs inside a UTF-8 multibyte
 * sequence).
 *
 * Line endings follow the SSE spec: LF, CRLF and bare CR all
 * terminate a line. A leading UTF-8 BOM at the start of the stream
 * is stripped and never delivered as data. Comment lines (`:`),
 * multi-line `data:` fields (joined with `\n`), `event:`/`id:`/`retry:`
 * and unknown fields are handled per the SSE spec; unknown fields are
 * ignored. Each frame is bounded by `$maxFrameBytes` (raw block
 * bytes); exceeding it throws {@see SseFrameTooLargeException}
 * instead of buffering unboundedly.
 *
 * {@see finish()} must be called at EOF. A pending frame is flushed:
 * buffered `data:` lines become an event, and a frame carrying only
 * `event:`/`id:` fields becomes an event with empty data. An empty
 * data buffer with no event or id yields no event. `finish()` never
 * throws for an incomplete final frame.
 */
final class SseParser
{
    public const BOM = "\xEF\xBB\xBF";

    public const DEFAULT_MAX_FRAME_BYTES = 1_048_576;

    private string $buffer = '';

    /** @var list<string> */
    private array $dataLines = [];

    private ?string $eventName = null;

    private ?string $eventId = null;

    private int $frameBytes = 0;

    private bool $finished = false;

    /** @var bool Whether the stream start (BOM position) has already passed. */
    private bool $atStreamStart = true;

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

        // Strip a leading UTF-8 BOM at the start of the stream so it is
        // never delivered as part of a data field. A BOM split across
        // feed boundaries is not reassembled (vanishingly rare over
        // real transports); the first feed carrying stream-start bytes
        // wins.
        if ($this->atStreamStart) {
            $this->atStreamStart = false;
            if (str_starts_with($bytes, self::BOM)) {
                $bytes = substr($bytes, 3);
            }
        }

        $this->buffer .= $bytes;
        $events = [];

        foreach ($this->extractCompleteLines() as $line) {
            $event = $this->consumeLine($line);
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
     * Signal EOF. The last partial line (if any) is terminated by EOF,
     * and any pending frame (data, or `event:`/`id:`-only) is
     * dispatched. Never throws for an incomplete final frame.
     *
     * @return list<SseEvent>
     */
    public function finish(): array
    {
        if ($this->finished) {
            return [];
        }
        $this->finished = true;

        $events = [];

        if ($this->buffer !== '') {
            $line = $this->buffer;
            $this->buffer = '';
            $event = $this->consumeLine($line);
            if ($event !== null) {
                $events[] = $event;
            }
        }

        $event = $this->dispatch();
        if ($event !== null) {
            $events[] = $event;
        }

        $this->frameBytes = 0;

        return $events;
    }

    /**
     * Extract every complete line (terminated by LF, CRLF or bare CR)
     * from the buffer, leaving an unterminated partial line behind.
     *
     * @return list<string>
     */
    private function extractCompleteLines(): array
    {
        $lines = [];
        $data  = $this->buffer;
        $len   = strlen($data);
        $i     = 0;
        $start = 0;

        while ($i < $len) {
            $c = $data[$i];

            if ($c === "\n") {
                $lines[] = substr($data, $start, $i - $start);
                $i++;
                $start = $i;
                continue;
            }

            if ($c === "\r") {
                if ($i + 1 < $len && $data[$i + 1] === "\n") {
                    $lines[] = substr($data, $start, $i - $start);
                    $i += 2;
                    $start = $i;
                    continue;
                }

                if ($i + 1 >= $len) {
                    // Trailing CR: it may be CRLF once the next feed
                    // arrives; do not terminate the line yet. Leave it
                    // (and everything from $start) in the buffer.
                    break;
                }

                // Bare CR also terminates a line (SSE spec).
                $lines[] = substr($data, $start, $i - $start);
                $i++;
                $start = $i;
                continue;
            }

            $i++;
        }

        $this->buffer = substr($data, $start);

        return $lines;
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
            return $this->dispatch();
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
        if ($this->dataLines === [] && $this->eventName === null && $this->eventId === null) {
            $this->eventName = null;
            $this->eventId   = null;

            return null;
        }

        // Per the SSE spec, an event may carry only `event:`/`id:`
        // fields and still be dispatched with empty data.
        $event               = new SseEvent(implode("\n", $this->dataLines), $this->eventName, $this->eventId);
        $this->dataLines     = [];
        $this->eventName     = null;
        $this->eventId       = null;

        return $event;
    }
}
