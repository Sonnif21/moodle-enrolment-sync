<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Tests;

use MoodleEnrolmentSync\Import\CsvFormatException;
use MoodleEnrolmentSync\Import\CsvReader;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    public function testMapsReorderedColumnsByHeaderAndNumbersRowsWithoutHeader(): void
    {
        $stream = $this->csvStream(
            "course_code,email,first_name,last_name,role,starts_at,ends_at,status,source_updated_at\n"
            . "PHY210,student@example.com,Linh,Nakamura,student,2026-03-11T09:00:00,"
            . "2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
            . "BIO150,other@example.com,Omar,Doe,assistant,2026-03-27T09:00:00,"
            . "2026-11-27T17:00:00,active,2026-02-27T08:00:00\n",
        );

        $records = iterator_to_array((new CsvReader())->records($stream));

        self::assertSame(1, $records[0]->rowNumber);
        self::assertSame('student@example.com', $records[0]->fields['email']);
        self::assertSame('PHY210', $records[0]->fields['course_code']);
        self::assertSame(2, $records[1]->rowNumber);
        self::assertSame('other@example.com', $records[1]->fields['email']);
        fclose($stream);
    }

    public function testReadsQuotedCommasAndEmbeddedNewlinesAsOneRecord(): void
    {
        $stream = $this->csvStream(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "student@example.com,\"Lin,\nMinh\",Nakamura,PHY210,student,2026-03-11T09:00:00,"
            . "2026-11-11T17:00:00,active,2026-02-11T08:00:00\n",
        );

        $records = iterator_to_array((new CsvReader())->records($stream));

        self::assertCount(1, $records);
        self::assertSame(1, $records[0]->rowNumber);
        self::assertSame("Lin,\nMinh", $records[0]->fields['first_name']);
        fclose($stream);
    }

    public function testReadsEscapedQuotes(): void
    {
        $stream = $this->csvStream(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "student@example.com,\"Linh said \"\"hello\"\"\",Nakamura,PHY210,student,"
            . "2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n",
        );

        $records = iterator_to_array((new CsvReader())->records($stream));

        self::assertSame('Linh said "hello"', $records[0]->fields['first_name']);
        fclose($stream);
    }

    public function testAcceptsCrLfSeparatorsAndPreservesCrLfInsideQuotedFields(): void
    {
        $csv = $this->requiredHeader() . "\r\n"
            . "student@example.com,\"Linh,\r\nMinh\",Nakamura,PHY210,student,"
            . "2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\r\n";
        $stream = $this->csvStream($csv);

        $records = iterator_to_array((new CsvReader())->records($stream));

        self::assertCount(1, $records);
        self::assertSame("Linh,\r\nMinh", $records[0]->fields['first_name']);
        fclose($stream);
    }

    public function testAcceptsTheStarterSampleWithOptionalNotesColumn(): void
    {
        $samplePath = dirname(__DIR__, 2) . '/enrolments_sample.csv';
        $stream = fopen($samplePath, 'rb');
        self::assertIsResource($stream);

        $recordCount = 0;
        $firstEmail = null;
        foreach ((new CsvReader())->records($stream) as $record) {
            $recordCount++;
            $firstEmail ??= $record->fields['email'];
        }

        fclose($stream);
        self::assertGreaterThan(0, $recordCount);
        self::assertSame('user1@example.com', $firstEmail);
    }

    public function testAcceptsUtf8BomBeforeTheFirstHeader(): void
    {
        $csv = "\xEF\xBB\xBF" . $this->requiredHeader() . "\n";
        $stream = $this->csvStream($csv);

        $records = iterator_to_array((new CsvReader())->records($stream));

        self::assertSame([], $records);
        fclose($stream);
    }

    public function testMapsDataRecordsAfterUtf8BomHeader(): void
    {
        $csv = "\xEF\xBB\xBF" . $this->requiredHeader() . "\n"
            . "student@example.com,Linh,Nakamura,PHY210,student,2026-03-11T09:00:00,"
            . "2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";
        $stream = $this->csvStream($csv);

        $records = iterator_to_array((new CsvReader())->records($stream));

        self::assertCount(1, $records);
        self::assertSame(1, $records[0]->rowNumber);
        self::assertSame('student@example.com', $records[0]->fields['email']);
        fclose($stream);
    }

    public function testRejectsInvalidUtf8Field(): void
    {
        $csv = $this->requiredHeader() . "\n"
            . "student@example.com,\"Linh\xC3(\",Nakamura,PHY210,student,2026-03-11T09:00:00,"
            . "2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";

        $this->assertCsvFormatError($csv, 1);
    }

    public function testRejectsNulByteInField(): void
    {
        $csv = $this->requiredHeader() . "\n"
            . "student@example.com,\"Lin\x00h\",Nakamura,PHY210,student,2026-03-11T09:00:00,"
            . "2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";

        $this->assertCsvFormatError($csv, 1);
    }

    public function testPreservesSubstantiallyLargeField(): void
    {
        $largeNotes = str_repeat('enrolment note ', 20_000);
        $csv = $this->requiredHeader() . ",notes\n"
            . "student@example.com,Linh,Nakamura,PHY210,student,2026-03-11T09:00:00,"
            . "2026-11-11T17:00:00,active,2026-02-11T08:00:00,\"{$largeNotes}\"\n";
        $stream = $this->csvStream($csv);

        $records = iterator_to_array((new CsvReader())->records($stream));

        self::assertSame($largeNotes, $records[0]->fields['notes']);
        fclose($stream);
    }

    public function testRejectsUnclosedQuotedDataFieldWithDataRowNumber(): void
    {
        $csv = $this->requiredHeader() . "\n"
            . 'student@example.com,"Linh,Nakamura,PHY210,student,2026-03-11T09:00:00,'
            . "2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";

        $this->assertCsvFormatError($csv, 1);
    }

    public function testRejectsQuoteInAnUnquotedField(): void
    {
        $csv = $this->requiredHeader() . "\n"
            . 'stu"dent@example.com,Linh,Nakamura,PHY210,student,2026-03-11T09:00:00,'
            . "2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";

        $this->assertCsvFormatError($csv, 1);
    }

    public function testRejectsCharactersAfterAClosingQuote(): void
    {
        $csv = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . 'student@example.com,"Linh"x,Nakamura,PHY210,student,2026-03-11T09:00:00,'
            . "2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";

        $this->assertCsvFormatError($csv, 1);
    }

    public function testRejectsRowsThatDoNotMatchTheHeaderColumnCount(): void
    {
        $csv = $this->requiredHeader() . "\nstudent@example.com,Linh\n";

        $this->assertCsvFormatError($csv, 1);
    }

    public function testRejectsEmptyFileAndInvalidHeaders(): void
    {
        $missingColumn = implode(',', array_slice(explode(',', $this->requiredHeader()), 0, -1));
        $unknownColumn = $this->requiredHeader() . ',unexpected';
        $duplicateColumn = 'email,email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
        $emptyColumn = ',first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

        $this->assertCsvFormatError('', null);
        $this->assertCsvFormatError($missingColumn . "\n", null);
        $this->assertCsvFormatError($unknownColumn . "\n", null);
        $this->assertCsvFormatError($duplicateColumn . "\n", null);
        $this->assertCsvFormatError($emptyColumn . "\n", null);
    }

    public function testRejectsUnclosedQuoteInHeader(): void
    {
        $csv = 'email,"first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

        $this->assertCsvFormatError($csv, null);
    }

    /** @return resource */
    private function csvStream(string $contents)
    {
        $stream = fopen('php://temp', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    private function requiredHeader(): string
    {
        return 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
    }

    private function assertCsvFormatError(string $contents, ?int $rowNumber): void
    {
        $stream = $this->csvStream($contents);

        try {
            iterator_to_array((new CsvReader())->records($stream));
            self::fail('Expected a CSV format exception.');
        } catch (CsvFormatException $error) {
            self::assertSame($rowNumber, $error->rowNumber);
        } finally {
            fclose($stream);
        }
    }
}
