<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Import;

final readonly class CsvRecord
{
    /**
     * @param array<string, string|null> $fields
     */
    public function __construct(
        public int $rowNumber,
        public array $fields,
    ) {
    }
}
