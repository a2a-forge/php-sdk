<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol;

use A2aForge\Client\Http\BoundedHttpClientInterface;
use A2aForge\Core\AgentCardData;
use A2aForge\Core\SkillData;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

use function array_values;
use function is_array;
use function is_string;
use function json_decode;
use function sprintf;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Agent Card discovery (spec 8.2 / 14.3): fetch the card over HTTP and
 * parse it into CORE's {@see AgentCardData}.
 *
 * Discovery is an explicit, separate step: the protocol client itself does
 * not auto-discover (the endpoint is configuration, discovery is
 * verification). Failures are loud — transport failure, non-success
 * status, malformed JSON, or a card missing `name`/`description` raise
 * {@see AgentCardDiscoveryException}; there is never a silent fallback
 * card. Optional fields that are mistyped are ignored (documented
 * leniency for fields a client can safely default).
 */
final readonly class AgentCardDiscovery
{
    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
    ) {
    }

    /**
     * @throws AgentCardDiscoveryException
     */
    public function fetch(ClientConfig $config): AgentCardData
    {
        $request = $this->requests
            ->createRequest('GET', $config->agentCardEndpoint())
            ->withHeader('Accept', 'application/a2a+json')
            ->withHeader('A2A-Version', $config->protocolVersion);

        try {
            $response = $this->http instanceof BoundedHttpClientInterface
                ? $this->http->sendBounded($request, $config->transportTimeoutSeconds)
                : $this->http->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            throw new AgentCardDiscoveryException(
                'Agent Card discovery request failed.',
                $e,
            );
        }

        $status = $response->getStatusCode();

        if ($status < 200 || $status >= 300) {
            throw new AgentCardDiscoveryException(sprintf(
                'Agent Card discovery failed with HTTP status %d.',
                $status,
            ));
        }

        $body = (string) $response->getBody();

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new AgentCardDiscoveryException('Agent Card discovery returned invalid JSON.');
        }

        if (! is_array($decoded)) {
            throw new AgentCardDiscoveryException('Agent Card discovery response is not a JSON object.');
        }

        /** @var array<array-key, mixed> $decoded */
        return self::parseArray($decoded);
    }

    /**
     * Parses a decoded card object. `name` and `description` are required
     * non-empty strings; everything else defaults when absent and is
     * ignored when mistyped.
     *
     * @param array<array-key, mixed> $card
     *
     * @throws AgentCardDiscoveryException When required fields are missing.
     */
    public static function parseArray(array $card): AgentCardData
    {
        $name = self::nonEmptyString($card['name'] ?? null);

        if ($name === null) {
            throw new AgentCardDiscoveryException('Agent Card is missing a valid "name" field.');
        }

        $description = self::nonEmptyString($card['description'] ?? null);

        if ($description === null) {
            throw new AgentCardDiscoveryException('Agent Card is missing a valid "description" field.');
        }

        return new AgentCardData(
            name: $name,
            description: $description,
            version: self::nonEmptyString($card['version'] ?? null) ?? '1.0.0',
            supportedInterfaces: self::supportedInterfaces($card['supportedInterfaces'] ?? null),
            capabilities: self::capabilities($card['capabilities'] ?? null),
            defaultInputModes: self::stringList($card['defaultInputModes'] ?? null, ['text/plain']),
            defaultOutputModes: self::stringList($card['defaultOutputModes'] ?? null, ['text/plain']),
            skills: self::skills($card['skills'] ?? null),
            provider: self::provider($card['provider'] ?? null),
            documentationUrl: self::nonEmptyString($card['documentationUrl'] ?? null),
            securitySchemes: is_array($card['securitySchemes'] ?? null) ? $card['securitySchemes'] : [],
            securityRequirements: self::arrayList($card['securityRequirements'] ?? null),
            extensions: self::arrayList($card['extensions'] ?? null),
        );
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function supportedInterfaces(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $interfaces = [];

        foreach ($value as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $url = self::nonEmptyString($entry['url'] ?? null);

            if ($url === null) {
                continue;
            }

            $interface = ['url' => $url];

            foreach (['protocolBinding', 'protocolVersion'] as $key) {
                $field = self::nonEmptyString($entry[$key] ?? null);

                if ($field !== null) {
                    $interface[$key] = $field;
                }
            }

            $interfaces[] = $interface;
        }

        return $interfaces;
    }

    /**
     * @return array<string, bool>
     */
    private static function capabilities(mixed $value): array
    {
        $defaults = ['streaming' => false, 'pushNotifications' => false, 'extendedAgentCard' => false];

        if (! is_array($value)) {
            return $defaults;
        }

        $capabilities = [];

        foreach ($value as $key => $flag) {
            if (is_string($key) && is_bool($flag)) {
                $capabilities[$key] = $flag;
            }
        }

        return $capabilities === [] ? $defaults : $capabilities;
    }

    /**
     * @return list<SkillData>
     */
    private static function skills(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $skills = [];

        foreach ($value as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $id   = self::nonEmptyString($entry['id'] ?? null);
            $name = self::nonEmptyString($entry['name'] ?? null);

            if ($id === null || $name === null) {
                continue;
            }

            $skills[] = new SkillData(
                id: $id,
                name: $name,
                description: is_string($entry['description'] ?? null) ? $entry['description'] : '',
                examples: self::stringList($entry['examples'] ?? null, []),
                tags: self::stringList($entry['tags'] ?? null, []),
                inputModes: self::stringList($entry['inputModes'] ?? null, []),
                outputModes: self::stringList($entry['outputModes'] ?? null, []),
            );
        }

        return $skills;
    }

    /**
     * @param list<string> $default
     *
     * @return list<string>
     */
    private static function stringList(mixed $value, array $default): array
    {
        if (! is_array($value)) {
            return $default;
        }

        $list = [];

        foreach ($value as $item) {
            if (is_string($item)) {
                $list[] = $item;
            }
        }

        return $list === [] ? $default : $list;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function provider(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $provider = [];

        foreach (['organization', 'url'] as $key) {
            $field = self::nonEmptyString($value[$key] ?? null);

            if ($field !== null) {
                $provider[$key] = $field;
            }
        }

        return $provider === [] ? null : $provider;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function arrayList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $list = [];

        foreach ($value as $item) {
            if (is_array($item)) {
                $list[] = $item;
            }
        }

        return array_values($list);
    }
}
