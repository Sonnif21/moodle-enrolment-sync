<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Import;

final readonly class InFileDecision
{
    /**
     * @param array<string, string|null>|null $fields
     */
    public function __construct(
        public int $rowNumber,
        public ?array $fields,
        public ?string $action,
        public string $reason,
    ) {
    }
}
