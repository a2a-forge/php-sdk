<?php

declare(strict_types=1);

namespace A2aForge\Core;

use InvalidArgumentException;

use function array_is_list;
use function array_map;
use function filter_var;
use function is_array;
use function is_bool;
use function is_string;
use function trim;

/**
 * Protocol-native Agent Card data (E1, D9).
 *
 * Spec fields only. Host-specific enrichment (e.g. capability data)
 * stays in adapters and must not leak into this model through undocumented
 * extension shapes.
 */
final readonly class AgentCardData
{
    /**
     * @param list<array<string, mixed>> $supportedInterfaces url + protocolBinding + protocolVersion entries
     * @param array<string, bool>        $capabilities        streaming / pushNotifications / extendedAgentCard
     * @param list<SkillData>            $skills
     * @param list<string>               $defaultInputModes
     * @param list<string>               $defaultOutputModes
     * @param array<string, mixed>|null  $provider            {organization, url} when present
     * @param array<string, mixed>       $securitySchemes
     * @param list<array<string, mixed>> $securityRequirements
     * @param list<array<string, mixed>> $extensions          spec-shaped extensions only (see D9 quarantine)
     */
    public function __construct(
        public string $name,
        public string $description,
        public string $version = '1.0.0',
        public array $supportedInterfaces = [],
        public array $capabilities = ['streaming' => false, 'pushNotifications' => false, 'extendedAgentCard' => false],
        public array $defaultInputModes = ['text/plain'],
        public array $defaultOutputModes = ['text/plain'],
        public array $skills = [],
        public ?array $provider = null,
        public ?string $documentationUrl = null,
        public array $securitySchemes = [],
        public array $securityRequirements = [],
        public array $extensions = [],
    ) {
    }

    /**
     * Creates an Agent Card from its array representation.
     *
     * @param array<string, mixed> $data
     *
     * @throws InvalidArgumentException When the data is invalid.
     */
    public static function fromArray(array $data): self
    {
        if (
            ! isset($data['name'])
            || ! is_string($data['name'])
            || trim($data['name']) === ''
        ) {
            throw new InvalidArgumentException(
                'Agent Card field "name" must be a non-empty string.',
            );
        }

        if (
            ! isset($data['description'])
            || ! is_string($data['description'])
            || trim($data['description']) === ''
        ) {
            throw new InvalidArgumentException(
                'Agent Card field "description" must be a non-empty string.',
            );
        }

        $name = $data['name'];
        $description = $data['description'];

        $version = $data['version'] ?? '1.0.0';

        if (! is_string($version) || trim($version) === '') {
            throw new InvalidArgumentException(
                'Agent Card field "version" must be a non-empty string.',
            );
        }

        $supportedInterfaces = $data['supportedInterfaces'] ?? [];

        if (! is_array($supportedInterfaces) || ! array_is_list($supportedInterfaces)) {
            throw new InvalidArgumentException(
                'Agent Card field "supportedInterfaces" must be a list.',
            );
        }

        foreach ($supportedInterfaces as $index => $interface) {
            if (! is_array($interface)) {
                throw new InvalidArgumentException(sprintf(
                    'Agent Card supportedInterfaces[%d] must be an array.',
                    $index,
                ));
            }

            foreach (['url', 'protocolBinding', 'protocolVersion'] as $field) {
                if (
                    ! isset($interface[$field])
                    || ! is_string($interface[$field])
                    || trim($interface[$field]) === ''
                ) {
                    throw new InvalidArgumentException(sprintf(
                        'Agent Card supportedInterfaces[%d].%s must be a non-empty string.',
                        $index,
                        $field,
                    ));
                }
            }

            /** @var string $url */
            $url = $interface['url'];

            if (filter_var($url, FILTER_VALIDATE_URL) === false) {
                throw new InvalidArgumentException(sprintf(
                    'Agent Card supportedInterfaces[%d].url must be a valid URL.',
                    $index,
                ));
            }
        }

        $capabilities = $data['capabilities'] ?? [
            'streaming' => false,
            'pushNotifications' => false,
            'extendedAgentCard' => false,
        ];

        if (! is_array($capabilities)) {
            throw new InvalidArgumentException(
                'Agent Card field "capabilities" must be an array.',
            );
        }

        foreach (['streaming', 'pushNotifications', 'extendedAgentCard'] as $field) {
            if (! isset($capabilities[$field]) || ! is_bool($capabilities[$field])) {
                throw new InvalidArgumentException(sprintf(
                    'Agent Card capabilities.%s must be a boolean.',
                    $field,
                ));
            }
        }

        $skillsRaw = $data['skills'] ?? [];

        if (! is_array($skillsRaw)) {
            $skillsRaw = [];
        }

        $skills = [];

        foreach ($skillsRaw as $index => $skillRaw) {
            if (! is_array($skillRaw)) {
                continue;
            }

            try {
                $skills[] = SkillData::fromArray($skillRaw);
            } catch (InvalidArgumentException) {
                // Invalid skill entries are ignored, consistent with the
                // lenient handling of other optional fields.
                continue;
            }
        }

        return new self(
            name: $name,
            description: $description,
            version: $version,
            supportedInterfaces: $supportedInterfaces,
            capabilities: $capabilities,
            skills: $skills,
        );
    }

    /**
     * Wire shape (spec 4.4): base fields always emitted in legacy-factory
     * key order; optional fields emitted only when present (SkillData
     * pattern). Byte-comparable with the legacy AgentCardFactory output
     * for definition-only agents (E2 §5 acceptance).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $card = [
            'name'                => $this->name,
            'description'         => $this->description,
            'supportedInterfaces' => $this->supportedInterfaces,
            'version'             => $this->version,
            'capabilities'        => $this->capabilities,
            'defaultInputModes'   => $this->defaultInputModes,
            'defaultOutputModes'  => $this->defaultOutputModes,
            'skills'              => array_map(
                static fn (SkillData $skill): array => $skill->toArray(),
                $this->skills,
            ),
        ];

        if ($this->provider !== null) {
            $card['provider'] = $this->provider;
        }

        if ($this->documentationUrl !== null) {
            $card['documentationUrl'] = $this->documentationUrl;
        }

        if ($this->securitySchemes !== []) {
            $card['securitySchemes'] = $this->securitySchemes;
        }

        if ($this->securityRequirements !== []) {
            $card['securityRequirements'] = $this->securityRequirements;
        }

        if ($this->extensions !== []) {
            $card['extensions'] = $this->extensions;
        }

        return $card;
    }
}
