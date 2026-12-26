<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class StreamResponseJsonCodec
{
    public static function encode(StreamResponse $s): array
    {
        if ($s->task !== null) {
            return ['task' => TaskJsonCodec::encode($s->task)];
        }
        if ($s->message !== null) {
            return ['message' => MessageJsonCodec::encode($s->message)];
        }
        if ($s->statusUpdate !== null) {
            return ['statusUpdate' => TaskStatusUpdateEventJsonCodec::encode($s->statusUpdate)];
        }
        if ($s->artifactUpdate !== null) {
            return ['artifactUpdate' => TaskArtifactUpdateEventJsonCodec::encode($s->artifactUpdate)];
        }
        throw new \InvalidArgumentException('Empty StreamResponse.');
    }

    public static function decode(array $data): StreamResponse
    {
        $count = 0;
        $task = null;
        $message = null;
        $status = null;
        $artifact = null;
        if (array_key_exists('task', $data) && is_array($data['task'])) {
            $count++;
            $task = TaskJsonCodec::decode($data['task']);
        }
        if (array_key_exists('message', $data) && is_array($data['message'])) {
            $count++;
            $message = MessageJsonCodec::decode($data['message']);
        }
        if (array_key_exists('statusUpdate', $data) && is_array($data['statusUpdate'])) {
            $count++;
            $status = TaskStatusUpdateEventJsonCodec::decode($data['statusUpdate']);
        }
        if (array_key_exists('artifactUpdate', $data) && is_array($data['artifactUpdate'])) {
            $count++;
            $artifact = TaskArtifactUpdateEventJsonCodec::decode($data['artifactUpdate']);
        }
        if ($count !== 1) {
            throw new \InvalidArgumentException('StreamResponse must contain exactly one variant.');
        }
        return new StreamResponse($task, $message, $status, $artifact);
    }
}
