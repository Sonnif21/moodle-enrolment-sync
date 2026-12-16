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

final class EnrolmentConcurrencyTest extends TestCase
{
    private PDO $connection;
    private PDO $secondConnection;
    private string $email;
    private string $csvPath;
    private ImportSource $source;
    /** @var list<string> */
    private array $temporaryPaths = [];
    /** @var resource|false */
    private mixed $worker = false;
    /** @var array<int, resource> */
    private array $workerPipes = [];

    protected function setUp(): void
    {
        self::assertSame('enrolment_sync_test', getenv('DB_NAME'));
        $this->connection = ConnectionFactory::fromEnvironment();
        $this->secondConnection = ConnectionFactory::fromEnvironment();
        (new SchemaInstaller($this->connection, dirname(__DIR__, 2) . '/database/migrations'))
            ->install();

        $token = bin2hex(random_bytes(8));
        $this->email = 'lock-' . $token . '@example.test';
        $this->csvPath = $this->temporaryPath('enrolment-sync-lock-csv-');
        $this->writeCsv();
        $this->source = ImportSource::create($this->csvPath);
    }

    protected function tearDown(): void
    {
        try {
            if (is_resource($this->worker)) {
                proc_terminate($this->worker);
                proc_close($this->worker);
            }
            foreach ($this->workerPipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            if (isset($this->connection, $this->email)) {
                $statement = $this->connection->prepare('DELETE FROM enrolments WHERE email = :email');
                $statement->execute(['email' => $this->email]);
            }
        } finally {
            try {
                if (isset($this->source)) {
                    $this->source->cleanup();
                }
            } finally {
                foreach ($this->temporaryPaths as $path) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }
        }
    }

    public function testApplyHoldsTheRepositoryAdvisoryLockUntilCommit(): void
    {
        $service = new ImportService(
            new CsvReader(),
            new InFileClassifier(new RecordValidator()),
            new EnrolmentRepository($this->connection),
        );
        $startedPath = $this->temporaryPath('enrolment-sync-lock-started-', false);
        $acquiredPath = $this->temporaryPath('enrolment-sync-lock-acquired-', false);
        $errorPath = $this->temporaryPath('enrolment-sync-lock-error-', false);
        $applicationName = 'moodle-lock-' . bin2hex(random_bytes(8));
        $callbackCount = 0;

        $service->apply($this->source, function (InFileDecision $decision) use (
            &$callbackCount,
            $startedPath,
            $acquiredPath,
            $errorPath,
            $applicationName,
        ): void {
            $callbackCount++;
            self::assertSame('create', $decision->action);
            self::assertSame('ok', $decision->reason);
            $this->startLockWorker(
                $startedPath,
                $acquiredPath,
                $errorPath,
                $applicationName,
            );
            $this->assertWorkerWaitsForAdvisoryLock(
                $startedPath,
                $acquiredPath,
                $errorPath,
                $applicationName,
            );
        });

        self::assertSame(1, $callbackCount);
        $this->waitForFile($acquiredPath, $errorPath);
        self::assertFileExists($acquiredPath);
        self::assertFileDoesNotExist($errorPath);
        self::assertSame(0, proc_close($this->worker));
        $this->worker = false;
    }

    public function testApplyReleasesAdvisoryLockAfterRollback(): void
    {
        $firstRepository = new EnrolmentRepository($this->connection);
        $secondRepository = new EnrolmentRepository($this->secondConnection);
        $service = new ImportService(
            new CsvReader(),
            new InFileClassifier(new RecordValidator()),
            $firstRepository,
        );

        try {
            $service->apply($this->source, static function (): void {
                throw new RuntimeException('force rollback');
            });
            self::fail('The import operation should propagate its exception.');
        } catch (RuntimeException $error) {
            self::assertSame('force rollback', $error->getMessage());
        }

        $statement = $this->connection->prepare(
            'SELECT COUNT(*) FROM enrolments WHERE email = :email',
        );
        $statement->execute(['email' => $this->email]);
        self::assertSame(0, (int) $statement->fetchColumn());

        $this->secondConnection->exec("SET statement_timeout = '3s'");
        $acquired = false;
        $secondRepository->withImportLock(static function () use (&$acquired): void {
            $acquired = true;
        });

        self::assertTrue($acquired);
    }

    private function startLockWorker(
        string $startedPath,
        string $acquiredPath,
        string $errorPath,
        string $applicationName,
    ): void {
        $workerScript = __DIR__ . '/support/advisory_lock_worker.php';
        $autoloadPath = dirname(__DIR__) . '/vendor/autoload.php';
        $this->worker = proc_open(
            [PHP_BINARY, $workerScript, $autoloadPath, $startedPath, $acquiredPath, $errorPath, $applicationName],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->workerPipes,
            dirname(__DIR__),
        );
        self::assertIsResource($this->worker);
        fclose($this->workerPipes[0]);
        stream_set_blocking($this->workerPipes[1], false);
        stream_set_blocking($this->workerPipes[2], false);
    }

    private function assertWorkerWaitsForAdvisoryLock(
        string $startedPath,
        string $acquiredPath,
        string $errorPath,
        string $applicationName,
    ): void {
        $deadline = hrtime(true) + 15_000_000_000;
        while (hrtime(true) < $deadline) {
            clearstatcache(true, $startedPath);
            clearstatcache(true, $acquiredPath);
            clearstatcache(true, $errorPath);
            if (is_file($errorPath)) {
                throw new RuntimeException('Advisory-lock worker failed: ' . file_get_contents($errorPath));
            }
            if (is_file($acquiredPath)) {
                self::fail('The second connection acquired the lock before the first Apply committed.');
            }

            if (is_file($startedPath)) {
                $statement = $this->connection->prepare(
                    'SELECT wait_event_type, wait_event FROM pg_stat_activity '
                    . 'WHERE application_name = :application_name',
                );
                $statement->execute(['application_name' => $applicationName]);
                $activity = $statement->fetch(PDO::FETCH_ASSOC);
                if (
                    $activity !== false
                    && $activity['wait_event_type'] === 'Lock'
                    && $activity['wait_event'] === 'advisory'
                ) {
                    self::assertFileDoesNotExist($acquiredPath);
                    return;
                }
            }

            usleep(10_000);
        }

        self::fail('The second connection did not enter PostgreSQL advisory-lock wait state.');
    }

    private function waitForFile(string $path, string $errorPath): void
    {
        $deadline = hrtime(true) + 15_000_000_000;
        while (hrtime(true) < $deadline) {
            clearstatcache(true, $path);
            clearstatcache(true, $errorPath);
            if (is_file($errorPath)) {
                self::fail('Advisory-lock worker failed: ' . file_get_contents($errorPath));
            }
            if (is_file($path)) {
                return;
            }
            usleep(10_000);
        }

        self::fail('The second connection did not acquire the lock after Apply committed.');
    }

    private function writeCsv(): void
    {
        $stream = fopen($this->csvPath, 'wb');
        self::assertNotFalse($stream);
        try {
            fputcsv($stream, CsvSchema::REQUIRED_COLUMNS, ',', '"', '');
            fputcsv($stream, [
                $this->email,
                'Mina',
                'Tanaka',
                'PHY210',
                'student',
                '2026-03-11T09:00:00',
                '2026-11-11T17:00:00',
                'active',
                '2026-02-11T08:00:00',
            ], ',', '"', '');
        } finally {
            fclose($stream);
        }
    }

    private function temporaryPath(string $prefix, bool $createFile = true): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        self::assertNotFalse($path);
        if (!$createFile) {
            unlink($path);
        }
        $this->temporaryPaths[] = $path;
        return $path;
    }
}
