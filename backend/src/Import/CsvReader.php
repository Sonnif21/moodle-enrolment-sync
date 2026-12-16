<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Import;

use Generator;
use InvalidArgumentException;

final class CsvReader
{
    /**
     * @param resource $stream
     * @return Generator<int, CsvRecord>
     */
    public function records(mixed $stream): Generator
    {
        if (!is_resource($stream)) {
            throw new InvalidArgumentException('CSV input must be a stream.');
        }

        $headers = null;
        $dataRowNumber = 0;
        foreach ($this->parsedRows($stream) as $recordNumber => $columns) {
            if ($headers === null) {
                if (isset($columns[0]) && str_starts_with($columns[0], "\xEF\xBB\xBF")) {
                    $columns[0] = substr($columns[0], 3);
                }
                $this->validateHeaders($columns);
                $headers = $columns;
                continue;
            }

            $dataRowNumber++;
            if (count($columns) !== count($headers)) {
                throw new CsvFormatException(
                    'CSV row does not match the header column count.',
                    $dataRowNumber,
                );
            }

            /** @var array<string, string> $mappedFields */
            $mappedFields = array_combine($headers, $columns);
            yield new CsvRecord($dataRowNumber, $mappedFields);
        }

        if ($headers === null) {
            throw new CsvFormatException('CSV header is missing.');
        }
    }

    /** @param list<string> $headers */
    private function validateHeaders(array $headers): void
    {
        $seen = [];
        $allowed = [...CsvSchema::REQUIRED_COLUMNS, ...CsvSchema::OPTIONAL_COLUMNS];
        foreach ($headers as $header) {
            if ($header === '' || isset($seen[$header])) {
                throw new CsvFormatException('CSV header contains an empty or duplicate column.');
            }

            if (!in_array($header, $allowed, true)) {
                throw new CsvFormatException('CSV header contains an unsupported column.');
            }

            $seen[$header] = true;
        }

        if (array_diff(CsvSchema::REQUIRED_COLUMNS, $headers) !== []) {
            throw new CsvFormatException('CSV header is missing required columns.');
        }
    }

    /**
     * @param resource $stream
     * @return Generator<int, list<string>>
     */
    private function parsedRows(mixed $stream): Generator
    {
        $pending = null;
        $columns = [];
        $field = '';
        $state = 'field_start';
        $recordStarted = false;
        $recordNumber = 1;

        while (($character = $this->nextCharacter($stream, $pending)) !== false) {
            if ($state === 'field_start') {
                if ($character === '"') {
                    $state = 'quoted';
                    $recordStarted = true;
                } elseif ($character === ',') {
                    $this->appendField($columns, '', $recordNumber);
                    $recordStarted = true;
                } elseif ($character === "\r" || $character === "\n") {
                    $this->appendField($columns, '', $recordNumber);
                    $this->consumeRecordEnding($stream, $character, $pending);
                    yield $recordNumber++ => $columns;
                    $columns = [];
                    $field = '';
                    $state = 'field_start';
                    $recordStarted = false;
                } else {
                    $field = $character;
                    $state = 'unquoted';
                    $recordStarted = true;
                }
                continue;
            }

            if ($state === 'unquoted') {
                if ($character === ',') {
                    $this->appendField($columns, $field, $recordNumber);
                    $field = '';
                    $state = 'field_start';
                } elseif ($character === "\r" || $character === "\n") {
                    $this->appendField($columns, $field, $recordNumber);
                    $this->consumeRecordEnding($stream, $character, $pending);
                    yield $recordNumber++ => $columns;
                    $columns = [];
                    $field = '';
                    $state = 'field_start';
                    $recordStarted = false;
                } elseif ($character === '"') {
                    throw $this->malformedRecord(
                        'CSV quote appears inside an unquoted field.',
                        $recordNumber,
                    );
                } else {
                    $field .= $character;
                }
                continue;
            }

            if ($state === 'quoted') {
                if ($character === '"') {
                    $state = 'after_quote';
                } else {
                    $field .= $character;
                }
                continue;
            }

            if ($character === '"') {
                $field .= '"';
                $state = 'quoted';
            } elseif ($character === ',') {
                $this->appendField($columns, $field, $recordNumber);
                $field = '';
                $state = 'field_start';
            } elseif ($character === "\r" || $character === "\n") {
                $this->appendField($columns, $field, $recordNumber);
                $this->consumeRecordEnding($stream, $character, $pending);
                yield $recordNumber++ => $columns;
                $columns = [];
                $field = '';
                $state = 'field_start';
                $recordStarted = false;
            } else {
                throw $this->malformedRecord(
                    'CSV contains characters after a closing quote.',
                    $recordNumber,
                );
            }
        }

        if ($state === 'quoted') {
            throw $this->malformedRecord('CSV contains an unclosed quoted field.', $recordNumber);
        }

        if ($recordStarted) {
            $this->appendField($columns, $field, $recordNumber);
            yield $recordNumber => $columns;
        }
    }

    /** @param list<string> $columns */
    private function appendField(array &$columns, string $field, int $recordNumber): void
    {
        if (str_contains($field, "\0")) {
            throw $this->malformedRecord('CSV field contains a NUL byte.', $recordNumber);
        }

        if (preg_match('//u', $field) !== 1) {
            throw $this->malformedRecord('CSV field is not valid UTF-8.', $recordNumber);
        }

        $columns[] = $field;
    }

    /** @param resource $stream */
    private function nextCharacter(mixed $stream, ?string &$pending): string|false
    {
        if ($pending !== null) {
            $character = $pending;
            $pending = null;
            return $character;
        }

        return fgetc($stream);
    }

    /** @param resource $stream */
    private function consumeRecordEnding(mixed $stream, string $character, ?string &$pending): void
    {
        if ($character !== "\r") {
            return;
        }

        $next = fgetc($stream);
        if ($next !== "\n" && $next !== false) {
            $pending = $next;
        }
    }

    private function malformedRecord(string $message, int $recordNumber): CsvFormatException
    {
        $rowNumber = $recordNumber === 1 ? null : $recordNumber - 1;
        return new CsvFormatException($message, $rowNumber);
    }
}
