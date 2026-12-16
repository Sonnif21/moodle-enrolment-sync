<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Tests;

use Generator;
use MoodleEnrolmentSync\Import\CsvReader;
use MoodleEnrolmentSync\Import\CsvSchema;
use MoodleEnrolmentSync\Import\InFileClassifier;
use MoodleEnrolmentSync\Import\RecordValidator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ImportMemoryTest extends TestCase
{
    public function testClassifiesTwoHundredThousandRowsWithin128Megabytes(): void
    {
        $previousLimit = ini_get('memory_limit');
        self::assertNotFalse(ini_set('memory_limit', '128M'));
        self::assertSame('128M', ini_get('memory_limit'));

        $path = tempnam(sys_get_temp_dir(), 'enrolment-sync-200k-');
        self::assertNotFalse($path);
        $stream = fopen($path, 'wb');
        self::assertIsResource($stream);

        try {
            fputcsv($stream, [...CsvSchema::REQUIRED_COLUMNS], ',', '"', '');
            for ($row = 0; $row < 200_000; $row++) {
                fputcsv($stream, [
                    'u' . $row . '@example.com',
                    'Linh',
                    'Nakamura',
                    'PHY210',
                    'student',
                    '2026-03-11T09:00:00',
                    '2026-11-11T17:00:00',
                    'active',
                    '2026-02-11T08:00:00',
                ], ',', '"', '');
            }
        } finally {
            fclose($stream);
        }

        try {
            memory_reset_peak_usage();
            $reader = new CsvReader();
            $classifier = new InFileClassifier(new RecordValidator());
            $recordSource = static function () use ($path, $reader): Generator {
                $input = fopen($path, 'rb');
                if ($input === false) {
                    throw new RuntimeException('Could not reopen the memory test CSV.');
                }

                try {
                    yield from $reader->records($input);
                } finally {
                    fclose($input);
                }
            };

            $decisionCount = 0;
            $unexpectedDecisionCount = 0;
            foreach ($classifier->classify($recordSource) as $decision) {
                $decisionCount++;
                if ($decision->reason !== 'ok' || $decision->action !== null) {
                    $unexpectedDecisionCount++;
                }
            }

            $peakBytes = memory_get_peak_usage(true);
            fwrite(STDOUT, sprintf(
                "200,000-row CSV reader + validator + classifier peak allocated memory: %d bytes\n",
                $peakBytes,
            ));
            self::assertSame(200_000, $decisionCount);
            self::assertSame(0, $unexpectedDecisionCount);
            self::assertLessThan(128 * 1024 * 1024, $peakBytes);
        } finally {
            unlink($path);
            if ($previousLimit !== false) {
                ini_set('memory_limit', $previousLimit);
            }
        }
    }
}
