<?php

declare(strict_types=1);

namespace A2aForge\Client\Http\Tests;

use A2aForge\Client\Http\SseEvent;
use A2aForge\Client\Http\SseFrameTooLargeException;
use A2aForge\Client\Http\SseParseException;
use A2aForge\Client\Http\SseParser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function str_repeat;
use function strlen;
use function str_split;

final class SseParserTest extends TestCase
{
    /**
     * @return list<SseEvent>
     */
    private static function feedBytewise(SseParser $parser, string $bytes): array
    {
        $events = [];
        foreach (str_split($bytes) as $byte) {
            $events = [...$events, ...$parser->feed($byte)];
        }

        return $events;
    }

    #[Test]
    public function parsesSimpleFrame(): void
    {
        $parser = new SseParser();
        $events = $parser->feed("data: hello\n\n");

        self::assertCount(1, $events);
        self::assertSame('hello', $events[0]->data);
        self::assertNull($events[0]->event);
        self::assertNull($events[0]->id);
        self::assertSame([], $parser->finish());
    }

    #[Test]
    public function arbitraryReadBoundariesProduceIdenticalEvents(): void
    {
        $wire  = "data: one\n\ndata: two\n\nid: 7\nevent: frame\ndata: three\n\n";
        $whole = (new SseParser())->feed($wire);

        $bytewiseParser = new SseParser();
        $bytewise       = self::feedBytewise($bytewiseParser, $wire);
        $bytewiseParser->finish();

        self::assertEquals($whole, $bytewise);
        self::assertSame(['one', 'two', 'three'], array_map(static fn (SseEvent $e): string => $e->data, $whole));
        self::assertSame('frame', $whole[2]->event);
        self::assertSame('7', $whole[2]->id);
    }

    #[Test]
    public function crlfAndLfEndingsBothWork(): void
    {
        $events = (new SseParser())->feed("data: a\r\n\r\ndata: b\n\n");

        self::assertSame(['a', 'b'], array_map(static fn (SseEvent $e): string => $e->data, $events));
    }

    #[Test]
    public function multiLineDataIsJoinedWithNewlines(): void
    {
        $events = (new SseParser())->feed("data: line1\ndata:line2\ndata:  spaced\n\n");

        self::assertSame("line1\nline2\n spaced", $events[0]->data);
    }

    #[Test]
    public function commentsAndUnknownFieldsAreIgnored(): void
    {
        $parser = new SseParser();
        $events = $parser->feed(": keep-alive\nretry: 1000\nfoo: bar\n\ndata: real\n\n: tail comment\n\n");

        self::assertCount(1, $events);
        self::assertSame('real', $events[0]->data);
        self::assertSame([], $parser->finish());
    }

    #[Test]
    public function utf8SplitAcrossFeedsSurvives(): void
    {
        $parser = new SseParser();
        $events = self::feedBytewise($parser, "data: héllo wörld ✓\n\n");
        $parser->finish();

        self::assertSame('héllo wörld ✓', $events[0]->data);
    }

    #[Test]
    public function incompleteFrameAtEofIsAnErrorNotSilentLoss(): void
    {
        $parser = new SseParser();
        $parser->feed("data: never-terminated\n");

        $this->expectException(SseParseException::class);
        $parser->finish();
    }

    #[Test]
    public function unterminatedPartialLineAtEofIsAnError(): void
    {
        $parser = new SseParser();
        $parser->feed("data: par");

        $this->expectException(SseParseException::class);
        $parser->finish();
    }

    #[Test]
    public function oversizedFrameIsRejected(): void
    {
        $parser = new SseParser(maxFrameBytes: 32);

        $this->expectException(SseFrameTooLargeException::class);
        $parser->feed('data: ' . str_repeat('x', 64) . "\n");
    }

    #[Test]
    public function frameExactlyAtBoundIsAccepted(): void
    {
        $parser = new SseParser(maxFrameBytes: 64);
        $events = $parser->feed("data: " . str_repeat('x', 40) . "\n\n");

        self::assertSame(str_repeat('x', 40), $events[0]->data);
        self::assertLessThanOrEqual(64, strlen($events[0]->data));
    }

    #[Test]
    public function feedingAfterFinishIsRejected(): void
    {
        $parser = new SseParser();
        $parser->finish();

        $this->expectException(SseParseException::class);
        $parser->feed("data: late\n\n");
    }
}
