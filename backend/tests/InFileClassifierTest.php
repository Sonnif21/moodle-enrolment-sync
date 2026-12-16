<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Tests;

use MoodleEnrolmentSync\Import\CsvRecord;
use MoodleEnrolmentSync\Import\InFileClassifier;
use MoodleEnrolmentSync\Import\RecordValidator;
use PHPUnit\Framework\TestCase;

final class InFileClassifierTest extends TestCase
{
    public function testKeepsTheFirstSameRoleRecordAndMarksLaterRecordAsDuplicate(): void
    {
        $decisions = $this->classify([
            $this->record(1, ' User@example.com ', 'student', '2026-02-11T08:00:00'),
            $this->record(2, 'user@example.com', 'student', '2026-02-12T08:00:00'),
        ]);

        self::assertNull($decisions[0]->action);
        self::assertSame('ok', $decisions[0]->reason);
        self::assertSame('skip', $decisions[1]->action);
        self::assertSame('duplicate_in_file', $decisions[1]->reason);
    }

    public function testIdenticalTimestampsAreDuplicates(): void
    {
        $timestamp = '2026-02-11T08:00:00';
        $decisions = $this->classify([
            $this->record(1, 'user@example.com', 'student', $timestamp),
            $this->record(2, 'user@example.com', 'student', $timestamp),
        ]);

        self::assertSame('ok', $decisions[0]->reason);
        self::assertSame('skip', $decisions[1]->action);
        self::assertSame('duplicate_in_file', $decisions[1]->reason);
    }

    public function testMarksAnOlderLaterRecordAsStale(): void
    {
        $decisions = $this->classify([
            $this->record(1, 'user@example.com', 'student', '2026-02-11T08:00:00'),
            $this->record(2, 'user@example.com', 'student', '2026-02-10T08:00:00'),
        ]);

        self::assertSame('skip', $decisions[1]->action);
        self::assertSame('stale_source', $decisions[1]->reason);
    }

    public function testComparesStalenessWithAnEarlierDuplicateThatHasNewerSourceData(): void
    {
        $decisions = $this->classify([
            $this->record(1, 'user@example.com', 'student', '2026-02-09T08:00:00'),
            $this->record(2, 'user@example.com', 'student', '2026-02-11T08:00:00'),
            $this->record(3, 'user@example.com', 'student', '2026-02-10T08:00:00'),
        ]);

        self::assertSame('duplicate_in_file', $decisions[1]->reason);
        self::assertSame('stale_source', $decisions[2]->reason);
    }

    public function testMarksEveryValidRoleVariantAsConflict(): void
    {
        $decisions = $this->classify([
            $this->record(1, 'user@example.com', 'student', '2026-02-11T08:00:00'),
            $this->record(2, 'user@example.com', 'teacher', '2026-02-10T08:00:00'),
        ]);

        foreach ($decisions as $decision) {
            self::assertSame('conflict', $decision->action);
            self::assertSame('role_conflict_in_file', $decision->reason);
        }
    }

    public function testThreeDifferentRolesConflictBeforeDuplicateOrStaleClassification(): void
    {
        $decisions = $this->classify([
            $this->record(1, 'user@example.com', 'student', '2026-02-11T08:00:00'),
            $this->record(2, 'user@example.com', 'teacher', '2026-02-12T08:00:00'),
            $this->record(3, 'user@example.com', 'assistant', '2026-02-10T08:00:00'),
        ]);

        self::assertCount(3, $decisions);
        foreach ($decisions as $decision) {
            self::assertSame('conflict', $decision->action);
            self::assertSame('role_conflict_in_file', $decision->reason);
        }
    }

    public function testInvalidEnumRowsDoNotParticipateInFileLevelClassification(): void
    {
        $invalidRole = $this->record(1, 'user@example.com', 'observer', '2026-02-11T08:00:00');
        $invalidStatus = $this->record(2, 'user@example.com', 'teacher', '2026-02-10T08:00:00');
        $invalidStatusFields = $invalidStatus->fields;
        $invalidStatusFields['status'] = 'deleted';
        $invalidStatus = new CsvRecord(2, $invalidStatusFields);
        $validRole = $this->record(3, 'user@example.com', 'student', '2026-02-09T08:00:00');

        $decisions = $this->classify([$invalidRole, $invalidStatus, $validRole]);

        self::assertSame('skip', $decisions[0]->action);
        self::assertSame('missing_field', $decisions[0]->reason);
        self::assertSame('skip', $decisions[1]->action);
        self::assertSame('missing_field', $decisions[1]->reason);
        self::assertNull($decisions[2]->action);
        self::assertSame('ok', $decisions[2]->reason);
    }

    public function testInvalidRowBetweenValidRowsDoesNotAffectDuplicateOrStaleClassification(): void
    {
        $invalid = $this->record(2, 'user@example.com', 'teacher', '2026-02-13T08:00:00');
        $invalidFields = $invalid->fields;
        $invalidFields['status'] = 'deleted';
        $invalid = new CsvRecord(2, $invalidFields);

        $decisions = $this->classify([
            $this->record(1, 'user@example.com', 'student', '2026-02-11T08:00:00'),
            $invalid,
            $this->record(3, 'user@example.com', 'student', '2026-02-11T08:00:00'),
            $this->record(4, 'user@example.com', 'student', '2026-02-10T08:00:00'),
        ]);

        self::assertSame('ok', $decisions[0]->reason);
        self::assertSame('skip', $decisions[1]->action);
        self::assertSame('missing_field', $decisions[1]->reason);
        self::assertSame('duplicate_in_file', $decisions[2]->reason);
        self::assertSame('stale_source', $decisions[3]->reason);
    }

    /**
     * @param list<CsvRecord> $records
     * @return list<\MoodleEnrolmentSync\Import\InFileDecision>
     */
    private function classify(array $records): array
    {
        $recordSource = static fn (): array => $records;

        return iterator_to_array(
            (new InFileClassifier(new RecordValidator()))->classify($recordSource),
            false,
        );
    }

    private function record(int $rowNumber, string $email, string $role, string $sourceUpdatedAt): CsvRecord
    {
        return new CsvRecord($rowNumber, [
            'email' => $email,
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => $role,
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => $sourceUpdatedAt,
        ]);
    }
}
