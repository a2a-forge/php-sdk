<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Stream;

use A2aForge\Mezzio\Stream\LazySseStream;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_map;
use function implode;
use function strlen;

/**
 * The lazy-stream read contract the stock emitters depend on:
 * one generator pull per read, no advance past an unreturned
 * chunk, and EOF known before an empty trailing read (which the
 * Swoole emitter would otherwise write as an empty chunk).
 */
final class LazySseStreamTest extends TestCase
{
    #[Test]
    public function readReturnsOneGeneratorChunkAtATimeWithoutAdvancingPastIt(): void
    {
        $advanced = [];
        $stream   = new LazySseStream((static function () use (&$advanced) {
            $advanced[] = 'start';
            yield 'a';
            $advanced[] = 'after-a';
            yield 'bb';
            $advanced[] = 'after-bb';
            yield 'ccc';
            $advanced[] = 'end';
        })());

        self::assertNull($stream->getSize());
        self::assertFalse($stream->isSeekable());
        self::assertSame('a', $stream->read(2_097_152));
        self::assertSame(['start'], $advanced, 'read must not advance past the chunk it returned');

        self::assertSame('b', $stream->read(1));
        self::assertSame(['start', 'after-a'], $advanced);
        self::assertSame('b', $stream->read(2_097_152));
        self::assertSame(['start', 'after-a'], $advanced, 'returning the buffered remainder must not pull again');

        self::assertSame('ccc', $stream->read(2_097_152));
        self::assertSame(['start', 'after-a', 'after-bb'], $advanced);
    }

    #[Test]
    public function emitterStyleLoopNeverReadsEmptyString(): void
    {
        $stream = new LazySseStream((static function () {
            yield "data: one\n\n";
            yield "data: two\n\n";
        })());

        $written = [];
        while (! $stream->eof()) {
            $chunk       = $stream->read(2_097_152);
            $written[]   = $chunk;
            self::assertNotSame('', $chunk, 'loop-style emitters must never receive an empty write');
        }

        self::assertSame(["data: one\n\n", "data: two\n\n"], $written);
        self::assertSame('', $stream->read(10), 'reads after EOF stay empty');
        self::assertTrue($stream->eof());
    }

    #[Test]
    public function getContentsDrainsInOrderAndTellTracksBytes(): void
    {
        $stream = new LazySseStream((static function () {
            yield 'ab';
            yield 'cde';
        })());

        self::assertSame('a', $stream->read(1));
        self::assertSame(1, $stream->tell());
        self::assertSame('bcde', $stream->getContents());
        self::assertSame(5, $stream->tell());
        self::assertTrue($stream->eof());
    }

    #[Test]
    public function emptyGeneratorIsImmediatelyAtEof(): void
    {
        $stream = new LazySseStream((static function () {
            yield from [];
        })());

        self::assertTrue($stream->eof());
        self::assertSame('', $stream->read(10));
        self::assertSame('', (string) $stream);
    }

    #[Test]
    public function seekRewindAndWriteAreRejected(): void
    {
        $stream = new LazySseStream((static function () {
            yield 'x';
        })());

        foreach (
            [
            static fn() => $stream->seek(0),
            static fn() => $stream->rewind(),
            static fn() => $stream->write('x'),
            ] as $call
        ) {
            try {
                $call();
                self::fail('expected RuntimeException');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
    }

    #[Test]
    public function closedStreamReadsEmpty(): void
    {
        $stream = new LazySseStream((static function () {
            yield 'x';
        })());

        $stream->close();

        self::assertTrue($stream->eof());
        self::assertSame('', $stream->read(10));
        self::assertSame('', $stream->getContents());
    }

    #[Test]
    public function chunkSizesSumToTotalContent(): void
    {
        $chunks = ["data: a\n\n", "data: bb\n\n", "data: ccc\n\n"];
        $stream = new LazySseStream((static function () use ($chunks) {
            yield from $chunks;
        })());

        $out = '';
        while (! $stream->eof()) {
            $out .= $stream->read(8192);
        }

        self::assertSame(implode('', $chunks), $out);
        self::assertSame(mb_strlen($out), strlen($out));
        self::assertSame($chunks, array_map(static fn (int $i): string => $chunks[$i], [0, 1, 2]));
    }
}
