<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\AgentCardData;
use A2aForge\Core\A2aError;
use A2aForge\Core\SkillData;
use A2aForge\Core\StaticAgentCardProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AgentCardDataTest extends TestCase
{
    private function card(): AgentCardData
    {
        return new AgentCardData(
            name: 'Echo Agent',
            description: 'Echoes input back',
            supportedInterfaces: [[
                'url' => 'https://example.test/a2a',
                'protocolBinding' => 'JSONRPC',
            ]],
            skills: [new SkillData(id: 'echo', name: 'Echo')],
        );
    }

    #[Test]
    public function serializesToTheProtocolShape(): void
    {
        $array = $this->card()->toArray();

        self::assertSame('Echo Agent', $array['name']);
        self::assertSame('Echoes input back', $array['description']);
        self::assertSame('1.0.0', $array['version']);
        self::assertSame('https://example.test/a2a', $array['supportedInterfaces'][0]['url']);
        self::assertIsArray($array['capabilities']);
        self::assertIsArray($array['skills']);
    }

    #[Test]
    public function defaultCardDoesNotAdvertiseStreaming(): void
    {
        $array = $this->card()->toArray();

        self::assertFalse($array['capabilities']['streaming']);
        self::assertFalse($array['capabilities']['pushNotifications']);
        self::assertFalse($array['capabilities']['extendedAgentCard']);
    }

    #[Test]
    public function streamingCapabilityIsExplicitHostOptIn(): void
    {
        $card = new AgentCardData(
            name: 'Streaming Agent',
            description: 'Streams',
            capabilities: ['streaming' => true, 'pushNotifications' => false, 'extendedAgentCard' => false],
        );

        self::assertTrue($card->toArray()['capabilities']['streaming']);
    }

    #[Test]
    public function staticProviderServesItsCardForMatchingAndWildcardIds(): void
    {
        $card     = $this->card();
        $wildcard = new StaticAgentCardProvider($card);
        $named    = new StaticAgentCardProvider($card, 'echo-agent');

        self::assertSame($card, $wildcard->cardFor('anything'));
        self::assertSame($card, $named->cardFor('echo-agent'));
    }

    #[Test]
    public function fromArrayPreservesSkills(): void
    {
        $card = AgentCardData::fromArray([
            'name'        => 'Echo Agent',
            'description' => 'Echoes input back',
            'supportedInterfaces' => [[
                'url'             => 'https://example.test/a2a',
                'protocolBinding' => 'JSONRPC',
                'protocolVersion' => '1.0',
            ]],
            'skills' => [
                [
                    'id'          => 'echo',
                    'name'        => 'Echo',
                    'description' => 'Echoes input',
                    'examples'    => ['echo hello'],
                    'tags'        => ['utility'],
                    'inputModes'  => ['text/plain'],
                    'outputModes' => ['text/plain'],
                ],
            ],
        ]);

        self::assertCount(1, $card->skills);
        self::assertSame('echo', $card->skills[0]->id);
        self::assertSame('Echo', $card->skills[0]->name);
        self::assertSame('Echoes input', $card->skills[0]->description);
        self::assertSame(['echo hello'], $card->skills[0]->examples);
        self::assertSame(['utility'], $card->skills[0]->tags);
        self::assertSame(['text/plain'], $card->skills[0]->inputModes);
        self::assertSame(['text/plain'], $card->skills[0]->outputModes);
    }

    #[Test]
    public function fromArraySkipsInvalidSkillEntries(): void
    {
        $card = AgentCardData::fromArray([
            'name'        => 'Echo Agent',
            'description' => 'Echoes input back',
            'skills'      => [
                ['id' => 'echo', 'name' => 'Echo'],
                ['id' => '', 'name' => 'Invalid'],
                ['name' => 'MissingId'],
                'not-an-array',
            ],
        ]);

        self::assertCount(1, $card->skills);
        self::assertSame('echo', $card->skills[0]->id);
    }

    #[Test]
    public function fromArrayHandlesMissingSkills(): void
    {
        $card = AgentCardData::fromArray([
            'name'        => 'Echo Agent',
            'description' => 'Echoes input back',
        ]);

        self::assertSame([], $card->skills);
    }

    #[Test]
    public function fromArrayHandlesNonArraySkills(): void
    {
        $card = AgentCardData::fromArray([
            'name'        => 'Echo Agent',
            'description' => 'Echoes input back',
            'skills'      => 'not-an-array',
        ]);

        self::assertSame([], $card->skills);
    }
}
