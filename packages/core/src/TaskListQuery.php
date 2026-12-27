<?php

declare(strict_types=1);

namespace A2aForge\Core;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

use function array_key_exists;
use function base64_decode;
use function base64_encode;
use function intdiv;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_pad;
use function strtolower;
use function strcmp;
use function strlen;

use const JSON_THROW_ON_ERROR;
use const STR_PAD_RIGHT;

/**
 * Validated filter/pagination input for ListTasks.
 *
 * Accepts both the JSON-RPC snake_case names and the HTTP+JSON camelCase
 * names, plus the protobuf timestamp object form for statusTimestampAfter.
 */
final readonly class TaskListQuery
{
    public function __construct(
        public ?string $contextId = null,
        public ?TaskState $status = null,
        public int $pageSize = 50,
        public ?string $pageToken = null,
        public ?DateTimeImmutable $statusTimestampAfter = null,
        public bool $includeArtifacts = false,
    ) {
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function fromParams(array $params): self
    {
        return new self(
            contextId: self::optionalString($params['context_id'] ?? $params['contextId'] ?? null, 'contextId'),
            status: self::optionalStatus($params['status'] ?? null),
            pageSize: self::pageSize($params['page_size'] ?? $params['pageSize'] ?? null),
            pageToken: self::optionalString($params['page_token'] ?? $params['pageToken'] ?? null, 'pageToken'),
            statusTimestampAfter: self::optionalTimestamp($params['status_timestamp_after'] ?? $params['statusTimestampAfter'] ?? null),
            includeArtifacts: self::boolParam(
                $params['include_artifacts'] ?? $params['includeArtifacts'] ?? false,
                'includeArtifacts',
            ),
        );
    }

    public static function encodeCursor(string $updatedAt, string $taskId): string
    {
        $json = json_encode(
            ['u' => $updatedAt, 't' => $taskId],
            JSON_THROW_ON_ERROR,
        );

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function decodeCursor(string $token): array
    {
        $packed = strtr($token, '-_', '+/');
        $packed = str_pad($packed, strlen($packed) + (4 - strlen($packed) % 4) % 4, '=', STR_PAD_RIGHT);

        try {
            /** @var mixed $decoded */
            $binary = base64_decode($packed, true);

            if ($binary === false) {
                throw A2aError::invalidParams('Invalid page token.');
            }

            $decoded = json_decode($binary, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw A2aError::invalidParams('Invalid page token.');
        }

        if (
            ! is_array($decoded)
            || ! array_key_exists('u', $decoded)
            || ! array_key_exists('t', $decoded)
            || ! is_string($decoded['u'])
            || ! is_string($decoded['t'])
            || $decoded['u'] === ''
            || $decoded['t'] === ''
        ) {
            throw A2aError::invalidParams('Invalid page token.');
        }

        return [$decoded['u'], $decoded['t']];
    }

    public static function matches(self $query, TaskRecord $record): bool
    {
        if ($query->contextId !== null && $record->contextId !== $query->contextId) {
            return false;
        }

        if ($query->status !== null && $record->state !== $query->status) {
            return false;
        }

        if (
            $query->statusTimestampAfter !== null
            && new DateTimeImmutable($record->updatedAt) < $query->statusTimestampAfter
        ) {
            return false;
        }

        return true;
    }

    /**
     * @param array{0: string, 1: string} $cursor
     */
    public static function afterCursor(TaskRecord $record, array $cursor): bool
    {
        [$updatedAt, $taskId] = $cursor;

        $comparison = strcmp($record->updatedAt, $updatedAt);

        if ($comparison !== 0) {
            return $comparison < 0;
        }

        return strcmp($record->taskId, $taskId) < 0;
    }

    private static function optionalString(mixed $value, string $name): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw A2aError::invalidParams(sprintf('"%s" must be a string.', $name));
        }

        return $value === '' ? null : $value;
    }

    private static function optionalStatus(mixed $value): ?TaskState
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw A2aError::invalidParams('"status" must be a task state string.');
        }

        $name = strtoupper($value);

        $state = TaskState::tryFrom($name) ?? TaskState::tryFrom('TASK_STATE_' . $name);

        if ($state === null) {
            throw A2aError::invalidParams(sprintf('Unknown task state "%s".', $value));
        }

        return $state;
    }

    private static function pageSize(mixed $value): int
    {
        $size = self::intParam($value, 'pageSize', 50);

        if ($size < 1) {
            throw A2aError::invalidParams('"pageSize" must be at least 1.');
        }

        return $size > 100 ? 100 : $size;
    }

    private static function intParam(mixed $value, string $name, ?int $default): int
    {
        if ($value === null) {
            if ($default === null) {
                throw A2aError::invalidParams(sprintf('"%s" is required.', $name));
            }

            return $default;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw A2aError::invalidParams(sprintf('"%s" must be an integer.', $name));
    }

    private static function boolParam(mixed $value, string $name): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return match (strtolower($value)) {
                'true' => true,
                'false' => false,
                default => throw A2aError::invalidParams(sprintf('"%s" must be a boolean.', $name)),
            };
        }

        throw A2aError::invalidParams(sprintf('"%s" must be a boolean.', $name));
    }

    private static function optionalTimestamp(mixed $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            try {
                return new DateTimeImmutable($value);
            } catch (Throwable) {
                throw A2aError::invalidParams('"statusTimestampAfter" must be an ISO 8601 timestamp.');
            }
        }

        if (is_array($value)) {
            $seconds = $value['seconds'] ?? null;
            $nanos   = $value['nanos'] ?? null;

            if (! is_int($seconds) || ! is_int($nanos)) {
                throw A2aError::invalidParams('"statusTimestampAfter" must be an ISO 8601 timestamp or a protobuf timestamp object.');
            }

            try {
                $base  = (new DateTimeImmutable('@' . $seconds))->setTimezone(new DateTimeZone('UTC'));
                $micro = intdiv($nanos, 1000);

                return new DateTimeImmutable(
                    $base->format('Y-m-d\TH:i:s') . sprintf('.%06d', $micro) . 'Z',
                );
            } catch (Throwable) {
                throw A2aError::invalidParams('"statusTimestampAfter" is not a valid timestamp.');
            }
        }

        throw A2aError::invalidParams('"statusTimestampAfter" must be an ISO 8601 timestamp or a protobuf timestamp object.');
    }
}
