<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\A2aError;
use A2aForge\Core\TaskListQuery;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TaskListQueryTest extends TestCase
{
    #[Test]
    public function fromParamsReadsJsonRpcSnakeCase(): void
    {
        $query = TaskListQuery::fromParams([
            'context_id'                => 'ctx-1',
            'page_size'                 => 2,
            'page_token'                => 'cursor',
            'status'                    => 'TASK_STATE_COMPLETED',
            'status_timestamp_after'    => '2026-01-01T00:00:00Z',
            'include_artifacts'         => true,
        ]);

        self::assertSame('ctx-1', $query->contextId);
        self::assertSame(2, $query->pageSize);
        self::assertSame('cursor', $query->pageToken);
        self::assertSame('TASK_STATE_COMPLETED', $query->status?->value);
        self::assertTrue($query->includeArtifacts);
        self::assertNotNull($query->statusTimestampAfter);
    }

    #[Test]
    public function fromParamsReadsHttpJsonCamelCaseAndProtobufTimestamp(): void
    {
        $query = TaskListQuery::fromParams([
            'contextId'              => 'ctx-2',
            'pageSize'               => '3',
            'status'                 => 'completed',
            'includeArtifacts'       => 'false',
            'statusTimestampAfter'   => ['seconds' => 1767225600, 'nanos' => 0],
        ]);

        self::assertSame('ctx-2', $query->contextId);
        self::assertSame(3, $query->pageSize);
        self::assertSame('TASK_STATE_COMPLETED', $query->status?->value);
        self::assertFalse($query->includeArtifacts);
        self::assertNotNull($query->statusTimestampAfter);
        self::assertSame(
            (new DateTimeImmutable('2026-01-01T00:00:00Z'))->getTimestamp(),
            $query->statusTimestampAfter?->getTimestamp(),
        );
    }

    #[Test]
    public function defaultsAreTheSpecificationValues(): void
    {
        $query = TaskListQuery::fromParams([]);

        self::assertNull($query->contextId);
        self::assertNull($query->status);
        self::assertSame(50, $query->pageSize);
        self::assertNull($query->pageToken);
        self::assertNull($query->statusTimestampAfter);
        self::assertFalse($query->includeArtifacts);
    }

    #[Test]
    public function pageSizeIsClampedToTheProtocolMaximum(): void
    {
        self::assertSame(100, TaskListQuery::fromParams(['page_size' => 500])->pageSize);
    }

    #[Test]
    public function rejectsAUnknownStatus(): void
    {
        $this->expectException(A2aError::class);

        TaskListQuery::fromParams(['status' => 'TASK_STATE_BOGUS']);
    }

    #[Test]
    public function rejectsANonIntegerPageSize(): void
    {
        $this->expectException(A2aError::class);

        TaskListQuery::fromParams(['page_size' => 'many']);
    }

    #[Test]
    public function rejectsANonBooleanIncludeArtifacts(): void
    {
        $this->expectException(A2aError::class);

        TaskListQuery::fromParams(['include_artifacts' => 1]);
    }

    #[Test]
    public function rejectsANonStringContextId(): void
    {
        $this->expectException(A2aError::class);

        TaskListQuery::fromParams(['context_id' => 7]);
    }

    #[Test]
    public function cursorRoundTrips(): void
    {
        $cursor = TaskListQuery::encodeCursor('2026-01-01T00:00:00.000000+00:00', 'task-1');

        self::assertSame(['2026-01-01T00:00:00.000000+00:00', 'task-1'], TaskListQuery::decodeCursor($cursor));
    }

    #[Test]
    public function rejectsGarbageCursors(): void
    {
        $this->expectException(A2aError::class);

        TaskListQuery::decodeCursor('not a cursor');
    }
}
