<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Tests;

use MoodleEnrolmentSync\Database\ConnectionFactory;
use MoodleEnrolmentSync\Database\SchemaInstaller;
use MoodleEnrolmentSync\Import\CsvSchema;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SyncCliTest extends TestCase
{
    private PDO $connection;

    private string $csvPath;

    private string $email;

    protected function setUp(): void
    {
        self::assertSame('enrolment_sync_test', getenv('DB_NAME'));
        $this->connection = ConnectionFactory::fromEnvironment();
        (new SchemaInstaller($this->connection, dirname(__DIR__, 2) . '/database/migrations'))
            ->install();
        $this->csvPath = tempnam(sys_get_temp_dir(), 'enrolment-sync-cli-');
        $this->email = 'cli-' . bin2hex(random_bytes(8)) . '@example.com';
    }

    protected function tearDown(): void
    {
        if (isset($this->connection, $this->email)) {
            $statement = $this->connection->prepare('DELETE FROM enrolments WHERE email = :email');
            $statement->execute(['email' => $this->email]);
        }

        if (isset($this->csvPath) && is_file($this->csvPath)) {
            unlink($this->csvPath);
        }
    }

    public function testDryRunJsonUsesExactContractAndDoesNotPersist(): void
    {
        $this->writeCsv();

        [$exitCode, $stdout, $stderr] = $this->runCli([
            'import',
            '--file',
            $this->csvPath,
            '--dry-run',
            '--format=json',
        ]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame(
            '{"rows":[{"line":1,"action":"create","reason":"ok"}]}',
            $stdout,
        );
        self::assertSame('', $stderr);
        self::assertNull($this->findEnrolment());
    }

    public function testApplyJsonIsEmittedAfterTheEnrolmentIsCommitted(): void
    {
        $this->writeCsv();

        [$exitCode, $stdout, $stderr] = $this->runCli([
            'import',
            '--file',
            $this->csvPath,
            '--format=json',
        ]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame(
            '{"rows":[{"line":1,"action":"create","reason":"ok"}]}',
            $stdout,
        );
        self::assertSame('', $stderr);
        self::assertNotNull($this->findEnrolment());
    }

    public function testTextIsTheDefaultAndFileIsRequired(): void
    {
        $this->writeCsv();
        [$exitCode, $stdout, $stderr] = $this->runCli([
            'import',
            '--file',
            $this->csvPath,
            '--dry-run',
        ]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame("1: create (ok)\n", $stdout);
        self::assertSame('', $stderr);

        [$exitCode, $stdout, $stderr] = $this->runCli(['import']);

        self::assertSame(2, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('--file <csv>', $stderr);

        [$exitCode, $stdout, $stderr] = $this->runCli([
            'import',
            '--file',
            $this->csvPath,
            '--format=xml',
        ]);

        self::assertSame(2, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('--format must be json or text.', $stderr);
        self::assertStringNotContainsString('Stack trace', $stderr);
    }

    /** @return array{int, string, string} */
    private function runCli(array $arguments): array
    {
        $backendDirectory = dirname(__DIR__);
        $command = [PHP_BINARY, $backendDirectory . '/bin/sync', ...$arguments];
        $environment = getenv();
        self::assertIsArray($environment);

        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $backendDirectory,
            $environment,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the sync CLI test process.');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertIsString($stdout);
        self::assertIsString($stderr);
        return [$exitCode, $stdout, $stderr];
    }

    private function writeCsv(): void
    {
        $stream = fopen($this->csvPath, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Could not open the CLI test CSV.');
        }

        try {
            fputcsv($stream, CsvSchema::REQUIRED_COLUMNS, ',', '"', '');
            fputcsv($stream, [
                $this->email,
                'Linh',
                'Nakamura',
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

    /** @return array<string, mixed>|null */
    private function findEnrolment(): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT * FROM enrolments WHERE email = :email AND course_code = :course_code',
        );
        $statement->execute(['email' => $this->email, 'course_code' => 'PHY210']);
        $enrolment = $statement->fetch();

        return $enrolment === false ? null : $enrolment;
    }
}
