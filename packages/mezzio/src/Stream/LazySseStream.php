<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Stream;

use Generator;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

use function strlen;
use function substr;

/**
 * Lazy, non-seekable PSR-7 stream over a frame generator.
 *
 * This is the body shape SSE-tail responses need on every emitter:
 * unknown size (`getSize() === null`) selects the incremental write
 * loop in mezzio-swoole's stock emitter instead of its single-shot
 * path, and the read semantics below keep that loop incremental
 * instead of re-buffering the whole stream inside the stream object:
 *
 * - `read()` pulls at most one generator chunk and returns it
 *   (sliced to the requested length). Returning fewer bytes than
 *   requested is permitted for PSR-7 streams; greedily filling a
 *   multi-megabyte emitter read would block until the terminal
 *   frame and defeat streaming.
 * - The generator is advanced only when a read finds the buffer
 *   empty — never past a chunk before that chunk has been returned
 *   to the emitter. Advancing runs the generator's poll/sleep code,
 *   so eager advancement would block *before* the current frame is
 *   written to the socket.
 * - `eof()` peeks (pulls one chunk) when the buffer is empty. That
 *   makes EOF known before the emitter's next write, so the stock
 *   Swoole emitter never issues its `write('')` at stream end
 *   (observed in the G1 proof when EOF was only discovered by a
 *   final empty read). The peek happens after the last chunk was
 *   already returned and written, so it cannot delay any frame.
 *
 * @implements \IteratorAggregate<int, string>
 */
final class LazySseStream implements StreamInterface
{
    private string $buffer = '';

    private bool $started = false;

    private bool $exhausted = false;

    private bool $closed = false;

    private int $position = 0;

    /**
     * @param Generator<int, string> $generator frame chunks in wire order
     */
    public function __construct(
        private readonly Generator $generator,
    ) {
    }

    public function __toString(): string
    {
        try {
            return $this->getContents();
        } catch (\Throwable) {
            return $this->buffer;
        }
    }

    public function close(): void
    {
        $this->closed    = true;
        $this->exhausted = true;
        $this->buffer    = '';
    }

    public function detach(): mixed
    {
        $this->close();

        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        if ($this->closed || ($this->buffer === '' && $this->exhausted)) {
            return true;
        }

        if ($this->buffer === '') {
            // Peek: pull exactly one chunk so EOF is known after the
            // final chunk has been handed out, preventing an empty
            // write by loop-style emitters at stream end.
            $this->pullNext();
        }

        return $this->buffer === '' && $this->exhausted;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('LazySseStream is not seekable.');
    }

    public function rewind(): void
    {
        throw new RuntimeException('LazySseStream is not seekable.');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('LazySseStream is read-only.');
    }

    public function isReadable(): bool
    {
        return ! $this->closed;
    }

    public function read(int $length): string
    {
        if ($length < 1 || $this->closed) {
            return '';
        }

        if ($this->buffer === '') {
            $this->pullNext();
        }

        $chunk            = substr($this->buffer, 0, $length);
        $this->buffer     = substr($this->buffer, strlen($chunk));
        $this->position  += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        if ($this->closed) {
            return '';
        }

        $out            = $this->buffer;
        $this->buffer   = '';
        $this->position += strlen($out);

        while ($this->pullNext()) {
            $out            .= $this->buffer;
            $this->position += strlen($this->buffer);
            $this->buffer    = '';
        }

        return $out;
    }

    public function getMetadata(?string $key = null): mixed
    {
        $metadata = [
            'stream_type' => 'lazy-sse',
            'seekable'    => false,
            'eof'         => $this->closed || ($this->buffer === '' && $this->exhausted),
            'size'        => null,
        ];

        if ($key === null) {
            return $metadata;
        }

        return $metadata[$key] ?? null;
    }

    /**
     * Pull exactly one chunk from the generator into the buffer. The
     * first pull starts the generator without advancing past its
     * first yield; later pulls advance exactly once. Advancing is
     * what runs the generator's waiting code, so it is deferred
     * until the previously buffered chunk has been consumed.
     */
    private function pullNext(): bool
    {
        if ($this->closed || $this->exhausted) {
            return false;
        }

        if (! $this->started) {
            $this->started = true;
            if (! $this->generator->valid()) {
                $this->exhausted = true;

                return false;
            }
        } else {
            $this->generator->next();
            if (! $this->generator->valid()) {
                $this->exhausted = true;

                return false;
            }
        }

        $this->buffer .= (string) $this->generator->current();

        return true;
    }
}
