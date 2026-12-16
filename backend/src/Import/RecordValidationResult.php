<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Import;

final readonly class RecordValidationResult
{
    /**
     * @param array<string, string|null>|null $fields
     */
    public function __construct(
        public ?array $fields,
        public ?string $reason,
    ) {
    }
}
