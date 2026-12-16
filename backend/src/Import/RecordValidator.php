<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Import;

use DateTimeImmutable;
use DateTimeZone;

final class RecordValidator
{
    private readonly DateTimeZone $utcTimezone;

    private readonly DateTimeZone $institutionTimezone;

    public function __construct()
    {
        $this->utcTimezone = new DateTimeZone('UTC');
        $this->institutionTimezone = new DateTimeZone('Pacific/Auckland');
    }

    public function validate(CsvRecord $record): RecordValidationResult
    {
        foreach (CsvSchema::REQUIRED_COLUMNS as $field) {
            $value = $record->fields[$field] ?? null;
            if ($value === null || trim($value) === '') {
                return new RecordValidationResult(null, 'missing_field');
            }
        }

        if (!in_array($record->fields['role'], ['student', 'teacher', 'assistant'], true)) {
            return new RecordValidationResult(null, 'missing_field');
        }

        if (!in_array($record->fields['status'], ['active', 'suspended'], true)) {
            return new RecordValidationResult(null, 'missing_field');
        }

        $fields = $record->fields;
        $fields['email'] = strtolower(trim($fields['email']));
        if (filter_var($fields['email'], FILTER_VALIDATE_EMAIL) === false) {
            return new RecordValidationResult(null, 'invalid_email');
        }

        $fields['first_name'] = $this->normalizeName($fields['first_name']);
        $fields['last_name'] = $this->normalizeName($fields['last_name']);

        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $field) {
            $utcDate = $this->parseLocalDate($fields[$field]);
            if ($utcDate === null) {
                return new RecordValidationResult(null, 'bad_date');
            }

            $fields[$field] = $utcDate->format('Y-m-d\TH:i:s.uP');
        }

        if (new DateTimeImmutable($fields['ends_at']) < new DateTimeImmutable($fields['starts_at'])) {
            return new RecordValidationResult(null, 'ends_before_start');
        }

        return new RecordValidationResult($fields, null);
    }

    private function normalizeName(string $name): string
    {
        $trimmed = trim($name);
        return preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;
    }

    private function parseLocalDate(string $value): ?DateTimeImmutable
    {
        if (preg_match('/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?\z/', $value, $matches) !== 1) {
            return null;
        }

        $localDate = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s',
            $matches[1],
            $this->utcTimezone,
        );
        $parseErrors = DateTimeImmutable::getLastErrors();
        if (
            $localDate === false
            || ($parseErrors !== false && ($parseErrors['warning_count'] > 0 || $parseErrors['error_count'] > 0))
            || $localDate->format('Y-m-d\TH:i:s') !== $matches[1]
        ) {
            return null;
        }

        $localTimestamp = $localDate->getTimestamp();
        $transitions = $this->institutionTimezone->getTransitions(
            $localTimestamp - 259200,
            $localTimestamp + 259200,
        );
        if ($transitions === false) {
            return null;
        }

        $offsets = array_unique(array_column($transitions, 'offset'));
        $possibleUtcTimes = [];
        foreach ($offsets as $offset) {
            $utcTimestamp = $localTimestamp - $offset;
            $candidate = new DateTimeImmutable('@' . $utcTimestamp);
            if (
                $candidate->setTimezone($this->institutionTimezone)->format('Y-m-d\TH:i:s')
                === $matches[1]
            ) {
                $possibleUtcTimes[] = $utcTimestamp;
            }
        }

        if (count($possibleUtcTimes) !== 1) {
            return null;
        }

        $fraction = str_pad($matches[2] ?? '', 6, '0');
        $utcDate = DateTimeImmutable::createFromFormat(
            'U.u',
            $possibleUtcTimes[0] . '.' . $fraction,
            $this->utcTimezone,
        );

        return $utcDate === false ? null : $utcDate->setTimezone($this->utcTimezone);
    }
}
