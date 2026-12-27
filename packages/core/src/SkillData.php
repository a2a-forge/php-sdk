<?php

declare(strict_types=1);

namespace A2aForge\Core;

use InvalidArgumentException;

/**
 * One Agent Skill in native card data (E1, D9; spec Skill).
 */
final readonly class SkillData
{
    /**
     * @param list<string> $examples
     * @param list<string> $tags
     * @param list<string> $inputModes
     * @param list<string> $outputModes
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $description = '',
        public array $examples = [],
        public array $tags = [],
        public array $inputModes = [],
        public array $outputModes = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws InvalidArgumentException When required fields are invalid.
     */
    public static function fromArray(array $data): self
    {
        $id = self::nonEmptyString($data['id'] ?? null);

        if ($id === null) {
            throw new InvalidArgumentException('Skill field "id" must be a non-empty string.');
        }

        $name = self::nonEmptyString($data['name'] ?? null);

        if ($name === null) {
            throw new InvalidArgumentException('Skill field "name" must be a non-empty string.');
        }

        $description = is_string($data['description'] ?? null) ? $data['description'] : '';

        return new self(
            id:          $id,
            name:        $name,
            description: $description,
            examples:    self::stringList($data['examples'] ?? null, []),
            tags:        self::stringList($data['tags'] ?? null, []),
            inputModes:  self::stringList($data['inputModes'] ?? null, []),
            outputModes: self::stringList($data['outputModes'] ?? null, []),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $skill = [
            'id'          => $this->id,
            'name'        => $this->name,
            'description' => $this->description,
        ];

        if ($this->examples !== []) {
            $skill['examples'] = $this->examples;
        }

        if ($this->tags !== []) {
            $skill['tags'] = $this->tags;
        }

        if ($this->inputModes !== []) {
            $skill['inputModes'] = $this->inputModes;
        }

        if ($this->outputModes !== []) {
            $skill['outputModes'] = $this->outputModes;
        }

        return $skill;
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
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
}
