<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Tests;

use MoodleEnrolmentSync\Database\ConnectionFactory;
use MoodleEnrolmentSync\Database\EnrolmentRepository;
use MoodleEnrolmentSync\Database\SchemaInstaller;
use MoodleEnrolmentSync\Import\CsvReader;
use MoodleEnrolmentSync\Import\CsvSchema;
use MoodleEnrolmentSync\Import\ImportService;
use MoodleEnrolmentSync\Import\ImportSource;
use MoodleEnrolmentSync\Import\InFileDecision;
use MoodleEnrolmentSync\Import\InFileClassifier;
use MoodleEnrolmentSync\Import\RecordValidator;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ImportEngineMemoryTest extends TestCase
{
    private const int ROW_COUNT = 200_000;

    private PDO $connection;
    private string $fixturePath;
    private string $emailPattern;
    private ?ImportSource $source = null;

    protected function setUp(): void
    {
        self::assertSame('enrolment_sync_test', getenv('DB_NAME'));
        self::assertSame('128M', ini_get('memory_limit'));

        $this->connection = ConnectionFactory::fromEnvironment();
        (new SchemaInstaller($this->connection, dirname(__DIR__, 2) . '/database/migrations'))
            ->install();
        $fixturePath = tempnam(sys_get_temp_dir(), 'enrolment-sync-engine-200k-');
        self::assertNotFalse($fixturePath);
        $this->fixturePath = $fixturePath;
        $this->emailPattern = 'engine-' . bin2hex(random_bytes(8)) . '-%@example.test';
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->connection, $this->emailPattern)) {
                $statement = $this->connection->prepare('DELETE FROM enrolments WHERE email LIKE :pattern');
                $statement->execute(['pattern' => $this->emailPattern]);
            }
        } finally {
            try {
                if ($this->source instanceof ImportSource) {
                    $this->source->cleanup();
                }
            } finally {
                if (isset($this->fixturePath) && is_file($this->fixturePath)) {
                    unlink($this->fixturePath);
                }
            }
        }
    }

    public function testFullApplyProcessesTwoHundredThousandRowsWithin128Megabytes(): void
    {
        $this->writeFixture();
        $repository = new EnrolmentRepository($this->connection);
        $service = new ImportService(
            new CsvReader(),
            new InFileClassifier(new RecordValidator()),
            $repository,
        );
        $decisionCount = 0;
        $unexpectedOutcomes = 0;
        $resultSink = static function (InFileDecision $decision) use (
            &$decisionCount,
            &$unexpectedOutcomes,
        ): void {
            $decisionCount++;
            if ($decision->action !== 'create' || $decision->reason !== 'ok') {
                $unexpectedOutcomes++;
            }
        };

        memory_reset_peak_usage();
        $startedAt = hrtime(true);
        $this->source = ImportSource::create($this->fixturePath);
        $service->apply($this->source, $resultSink);
        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;
        $peakAllocatedBytes = memory_get_peak_usage(true);
        $peakUsedBytes = memory_get_peak_usage(false);

        $statement = $this->connection->prepare(
            'SELECT COUNT(*) FROM enrolments WHERE email LIKE :pattern',
        );
        $statement->execute(['pattern' => $this->emailPattern]);
        $storedRowCount = (int) $statement->fetchColumn();

        fwrite(STDOUT, sprintf(
            "Full ImportService Apply for 200,000 rows: %.2f seconds, peak allocated %d bytes, peak used %d bytes\n",
            $elapsedSeconds,
            $peakAllocatedBytes,
            $peakUsedBytes,
        ));

        self::assertSame(self::ROW_COUNT, $decisionCount);
        self::assertSame(0, $unexpectedOutcomes);
        self::assertSame(self::ROW_COUNT, $storedRowCount);
        self::assertLessThanOrEqual(128 * 1024 * 1024, $peakAllocatedBytes);
        self::assertLessThan(128 * 1024 * 1024, $peakUsedBytes);
    }

    private function writeFixture(): void
    {
        $stream = fopen($this->fixturePath, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Could not open the full-engine fixture for writing.');
        }

        try {
            $this->writeCsvRow($stream, CsvSchema::REQUIRED_COLUMNS);
            $prefix = substr($this->emailPattern, 0, strpos($this->emailPattern, '%'));
            for ($row = 0; $row < self::ROW_COUNT; $row++) {
                $this->writeCsvRow($stream, [
                    $prefix . $row . '@example.test',
                    'Linh',
                    'Nakamura',
                    'PHY210',
                    'student',
                    '2026-03-11T09:00:00',
                    '2026-11-11T17:00:00',
                    'active',
                    '2026-02-11T08:00:00',
                ]);
            }
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $stream
     * @param list<string> $fields
     */
    private function writeCsvRow(mixed $stream, array $fields): void
    {
        if (fputcsv($stream, $fields, ',', '"', '') === false) {
            throw new RuntimeException('Could not write a full-engine CSV fixture row.');
        }
    }
}
