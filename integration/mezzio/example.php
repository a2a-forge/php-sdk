<?php

declare(strict_types=1);

use A2aForge\Client\Http\GuzzleBoundedHttpClient;
use A2aForge\Client\Http\GuzzleStreamingHttpTransport;
use A2aForge\Client\Protocol\AgentCardDiscovery;
use A2aForge\Client\Protocol\ClientConfig;
use A2aForge\Client\Protocol\StreamingJsonRpcA2aClient;
use A2aForge\Core\Message;
use A2aForge\Core\TaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionRequest;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;

require __DIR__ . '/vendor/autoload.php';

$endpoint = getenv('A2A_ENDPOINT')
    ?: 'http://127.0.0.1:8098/a2a';

$messageText = trim(implode(' ', array_slice($argv, 1)));

if ($messageText === '') {
    $messageText = 'Hello agent! Can you introduce yourself?';
}

// -----------------------------------------------------------------------------
// Configuration
// -----------------------------------------------------------------------------

$config = ClientConfig::fromArray([
    'endpoint' => $endpoint,
    'protocol_version' => '1.0',
    'transport_timeout_seconds' => 30,
]);

$guzzle = new GuzzleClient();

$http = GuzzleBoundedHttpClient::wrap($guzzle);

if ($http === null) {
    throw new RuntimeException('Could not initialize HTTP transport.');
}

$streamTransport = GuzzleStreamingHttpTransport::wrap($guzzle);

if ($streamTransport === null) {
    throw new RuntimeException('Could not initialize streaming transport.');
}

$factory = new HttpFactory();

// -----------------------------------------------------------------------------
// Agent discovery
// -----------------------------------------------------------------------------

echo "Discovering agent...\n";

$card = (new AgentCardDiscovery($http, $factory))->fetch($config);

printf("Agent: %s\n", $card->name);

if (($card->capabilities['streaming'] ?? false) !== true) {
    throw new RuntimeException('The remote agent does not advertise streaming.');
}

echo "Streaming capability: enabled\n\n";

// -----------------------------------------------------------------------------
// Streaming client
// -----------------------------------------------------------------------------

$client = new StreamingJsonRpcA2aClient(
    $config,
    $streamTransport,
    $factory,
    $factory,
);

// -----------------------------------------------------------------------------
// Event sink: print incoming artifact chunks immediately
// -----------------------------------------------------------------------------

$events = new class implements ExecutionEventSink {
    public function onEvent(ExecutionEvent $event): void
    {
        if ($event->type === ExecutionEventType::StateChanged) {
            fwrite(
                STDERR,
                sprintf(
                    "[Task state changed: %s]\n",
                    $event->state->value,
                ),
            );

            return;
        }

        if ($event->type === ExecutionEventType::ArtifactUpdate) {
            $artifact = $event->artifact;
            $parts = is_array($artifact) ? ($artifact['parts'] ?? []) : ($artifact?->parts ?? []);

            foreach ($parts as $part) {
                $text = null;
                if (is_array($part)) {
                    $text = $part['text'] ?? null;
                } elseif ($part instanceof \A2aForge\Core\TextPart) {
                    $text = $part->text;
                }

                if (is_string($text)) {
                    fwrite(STDOUT, $text);
                    fflush(STDOUT);
                }
            }

            return;
        }

        if ($event->type === ExecutionEventType::Message) {
            // Final messages are already delivered incrementally via
            // ArtifactUpdate events; do not re-print them here.
            return;
        }

        // Explicitly ignore any other event type without silently discarding.
        fwrite(
            STDERR,
            sprintf("[Unhandled event type: %s]\n", $event->type->value),
        );
    }

    public function isCancelRequested(): bool
    {
        return false;
    }
};

// -----------------------------------------------------------------------------
// Send streaming request
// -----------------------------------------------------------------------------

$contextId = Message::newId();

$message = Message::text(
    $messageText,
    $contextId,
);

echo "You: {$messageText}\n\n";
echo "Agent: ";

$result = $client->streamMessage(
    new ExecutionRequest($message),
    $events,
);

echo "\n\n";

// -----------------------------------------------------------------------------
// Result
// -----------------------------------------------------------------------------

printf("Task ID: %s\n", $result->taskId);
printf("State: %s\n", $result->state->value);
printf("Terminal: %s\n", $result->isTerminal() ? 'yes' : 'no');

printf(
    "Error: %s\n",
    $result->error !== null
        ? var_export($result->error, true)
        : '(no error supplied)',
);

printf(
    "Metadata: %s\n",
    json_encode(
        $result->metadata,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
    ) ?: '(empty)',
);

if ($result->error !== null) {
    printf("Error: %s\n", $result->error->getMessage());
}

if (($result->metadata['a2a.still_running'] ?? false) === true) {
    echo "The stream ended while the remote task was still running.\n";
    exit(1);
}

if ($result->state !== TaskState::Completed) {
    exit(1);
}

echo "\nStreaming completed successfully.\n";