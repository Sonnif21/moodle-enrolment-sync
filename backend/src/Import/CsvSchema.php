<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Import;

final class CsvSchema
{
    public const array REQUIRED_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    public const array OPTIONAL_COLUMNS = ['notes'];
}
