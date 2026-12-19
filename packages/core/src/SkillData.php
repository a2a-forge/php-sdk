<?php

declare(strict_types=1);

namespace A2aForge\Core;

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
}
