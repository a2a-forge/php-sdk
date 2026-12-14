<?php

declare(strict_types=1);

namespace A2aForge\Core;

use function array_map;

/**
 * Protocol-native Agent Card data (E1, D9).
 *
 * Spec fields only. Host-specific enrichment (e.g. Mona capability data)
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
