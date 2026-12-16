<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Import;

use RuntimeException;

final class CsvFormatException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $rowNumber = null,
    ) {
        parent::__construct($message);
    }
}
