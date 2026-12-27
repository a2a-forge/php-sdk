<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\SkillData;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SkillDataTest extends TestCase
{
    #[Test]
    public function fromArrayDeserializesCompleteSkill(): void
    {
        $skill = SkillData::fromArray([
            'id'          => 'research',
            'name'        => 'Research',
            'description' => 'Looks things up',
            'examples'    => ['what is fragmentation?'],
            'tags'        => ['search'],
            'inputModes'  => ['text/plain'],
            'outputModes' => ['text/plain'],
        ]);

        self::assertSame('research', $skill->id);
        self::assertSame('Research', $skill->name);
        self::assertSame('Looks things up', $skill->description);
        self::assertSame(['what is fragmentation?'], $skill->examples);
        self::assertSame(['search'], $skill->tags);
        self::assertSame(['text/plain'], $skill->inputModes);
        self::assertSame(['text/plain'], $skill->outputModes);
    }

    #[Test]
    public function fromArrayAppliesDefaultsForMissingOptionalFields(): void
    {
        $skill = SkillData::fromArray([
            'id'   => 'echo',
            'name' => 'Echo',
        ]);

        self::assertSame('echo', $skill->id);
        self::assertSame('Echo', $skill->name);
        self::assertSame('', $skill->description);
        self::assertSame([], $skill->examples);
        self::assertSame([], $skill->tags);
        self::assertSame([], $skill->inputModes);
        self::assertSame([], $skill->outputModes);
    }

    #[Test]
    public function fromArrayRoundTripsWithToArray(): void
    {
        $original = new SkillData(
            id: 'translate',
            name: 'Translate',
            description: 'Translates text',
            examples: ['translate hello to French'],
            tags: ['nlp', 'translation'],
            inputModes: ['text/plain'],
            outputModes: ['text/plain'],
        );

        $roundTrip = SkillData::fromArray($original->toArray());

        self::assertSame($original->id, $roundTrip->id);
        self::assertSame($original->name, $roundTrip->name);
        self::assertSame($original->description, $roundTrip->description);
        self::assertSame($original->examples, $roundTrip->examples);
        self::assertSame($original->tags, $roundTrip->tags);
        self::assertSame($original->inputModes, $roundTrip->inputModes);
        self::assertSame($original->outputModes, $roundTrip->outputModes);
        self::assertSame($original->toArray(), $roundTrip->toArray());
    }

    #[Test]
    public function fromArrayThrowsForMissingId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SkillData::fromArray(['name' => 'Echo']);
    }

    #[Test]
    public function fromArrayThrowsForEmptyId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SkillData::fromArray(['id' => '', 'name' => 'Echo']);
    }

    #[Test]
    public function fromArrayThrowsForMissingName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SkillData::fromArray(['id' => 'echo']);
    }

    #[Test]
    public function fromArrayThrowsForEmptyName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SkillData::fromArray(['id' => 'echo', 'name' => '']);
    }

    #[Test]
    public function fromArrayThrowsForNonStringId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SkillData::fromArray(['id' => 123, 'name' => 'Echo']);
    }

    #[Test]
    public function fromArrayThrowsForNonStringName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SkillData::fromArray(['id' => 'echo', 'name' => 456]);
    }

    #[Test]
    public function fromArrayIgnoresMalformedOptionalArrayFields(): void
    {
        $skill = SkillData::fromArray([
            'id'          => 'echo',
            'name'        => 'Echo',
            'examples'    => 'not-an-array',
            'tags'        => [1, 2, 3],
            'inputModes'  => ['text/plain', 42],
            'outputModes' => null,
        ]);

        self::assertSame('echo', $skill->id);
        self::assertSame('Echo', $skill->name);
        self::assertSame([], $skill->examples);
        self::assertSame([], $skill->tags);
        self::assertSame(['text/plain'], $skill->inputModes);
        self::assertSame([], $skill->outputModes);
    }

    #[Test]
    public function fromArrayIgnoresNonStringDescription(): void
    {
        $skill = SkillData::fromArray([
            'id'          => 'echo',
            'name'        => 'Echo',
            'description' => 42,
        ]);

        self::assertSame('', $skill->description);
    }

    #[Test]
    public function toArrayOmitsEmptyOptionalFields(): void
    {
        $skill = new SkillData(id: 'echo', name: 'Echo');

        $array = $skill->toArray();

        self::assertSame(['id' => 'echo', 'name' => 'Echo', 'description' => ''], $array);
        self::assertArrayNotHasKey('examples', $array);
        self::assertArrayNotHasKey('tags', $array);
        self::assertArrayNotHasKey('inputModes', $array);
        self::assertArrayNotHasKey('outputModes', $array);
    }
}
