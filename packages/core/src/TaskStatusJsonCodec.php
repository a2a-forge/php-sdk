<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class TaskStatusJsonCodec
{
    public static function encode(TaskStatus $s): array
    {
        $out = ['state' => $s->state->value];
        if ($s->message !== null) {
            $out['message'] = MessageJsonCodec::encode($s->message);
        }
        if ($s->timestamp !== null) {
            $out['timestamp'] = $s->timestamp->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        }
        return $out;
    }

    public static function decode(array $data): TaskStatus
    {
        $state = TaskState::from((string)($data['state'] ?? 'TASK_STATE_UNSPECIFIED'));
        $message = isset($data['message']) && is_array($data['message']) ? MessageJsonCodec::decode($data['message']) : null;
        $timestamp = null;
        if (isset($data['timestamp']) && is_string($data['timestamp'])) {
            $timestamp = new \DateTimeImmutable($data['timestamp']);
        }
        return new TaskStatus($state, $message, $timestamp);
    }
}
