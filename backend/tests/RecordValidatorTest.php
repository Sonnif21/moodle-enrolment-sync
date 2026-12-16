<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Tests;

use MoodleEnrolmentSync\Import\CsvRecord;
use MoodleEnrolmentSync\Import\RecordValidator;
use PHPUnit\Framework\TestCase;

final class RecordValidatorTest extends TestCase
{
    public function testValidatesAndNormalizesAValidRecord(): void
    {
        $result = (new RecordValidator())->validate(new CsvRecord(1, $this->validFields([
            'email' => '  User@Example.com  ',
            'first_name' => '  Linh   Minh ',
            'last_name' => ' Nakamura  ',
        ])));

        self::assertNull($result->reason);
        self::assertSame('user@example.com', $result->fields['email']);
        self::assertSame('Linh Minh', $result->fields['first_name']);
        self::assertSame('Nakamura', $result->fields['last_name']);
        self::assertSame('2026-03-10T20:00:00.000000+00:00', $result->fields['starts_at']);
    }

    public function testReportsMissingRequiredField(): void
    {
        $fields = $this->validFields();
        $fields['first_name'] = '   ';

        $result = (new RecordValidator())->validate(new CsvRecord(1, $fields));

        self::assertSame('missing_field', $result->reason);
        self::assertNull($result->fields);
    }

    public function testReportsInvalidEmail(): void
    {
        $result = (new RecordValidator())->validate(new CsvRecord(
            1,
            $this->validFields(['email' => 'not-an-email']),
        ));

        self::assertSame('invalid_email', $result->reason);
    }

    public function testReportsUnsupportedRoleAndStatusAsMissingRequiredValues(): void
    {
        $validator = new RecordValidator();
        $invalidRole = $validator->validate(new CsvRecord(
            1,
            $this->validFields(['role' => 'observer']),
        ));
        $invalidStatus = $validator->validate(new CsvRecord(
            1,
            $this->validFields(['status' => 'deleted']),
        ));

        self::assertNull($invalidRole->fields);
        self::assertSame('missing_field', $invalidRole->reason);
        self::assertNull($invalidStatus->fields);
        self::assertSame('missing_field', $invalidStatus->reason);
    }

    public function testReportsInvalidOrAmbiguousLocalDateAsBadDate(): void
    {
        foreach (['2026-02-30T09:00:00', '2026-04-05T02:30:00', '2026-09-27T02:30:00'] as $startsAt) {
            $result = (new RecordValidator())->validate(new CsvRecord(
                1,
                $this->validFields(['starts_at' => $startsAt]),
            ));

            self::assertSame('bad_date', $result->reason);
        }
    }

    public function testReportsEndBeforeStart(): void
    {
        $result = (new RecordValidator())->validate(new CsvRecord(
            1,
            $this->validFields([
                'starts_at' => '2026-03-12T09:00:00',
                'ends_at' => '2026-03-11T17:00:00',
            ]),
        ));

        self::assertSame('ends_before_start', $result->reason);
    }

    /**
     * @param array<string, string|null> $overrides
     * @return array<string, string|null>
     */
    private function validFields(array $overrides = []): array
    {
        return array_merge([
            'email' => 'user@example.com',
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ], $overrides);
    }
}
