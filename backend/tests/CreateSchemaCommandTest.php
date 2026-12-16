<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Tests;

use PDO;
use PHPUnit\Framework\TestCase;

final class CreateSchemaCommandTest extends TestCase
{
    private PDO $connection;

    protected function setUp(): void
    {
        $databaseName = getenv('DB_NAME');
        self::assertSame('enrolment_sync_test', $databaseName);

        $host = getenv('DB_HOST');
        $port = getenv('DB_PORT');
        $user = getenv('DB_USER');
        $password = getenv('DB_PASSWORD');
        self::assertNotFalse($host);
        self::assertNotFalse($port);
        self::assertNotFalse($user);
        self::assertNotFalse($password);

        $this->connection = new PDO(
            "pgsql:host={$host};port={$port};dbname={$databaseName}",
            $user,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    public function testCreateSchemaBuildsEnrolmentsTableAndCanRunAgain(): void
    {
        $this->connection->exec('DROP TABLE IF EXISTS enrolments');

        $backendDirectory = dirname(__DIR__);
        $command = [$this->phpBinary(), $backendDirectory . '/bin/sync', 'create-schema'];
        $environment = array_merge(getenv(), [
            'DB_HOST' => (string) getenv('DB_HOST'),
            'DB_PORT' => (string) getenv('DB_PORT'),
            'DB_NAME' => (string) getenv('DB_NAME'),
            'DB_USER' => (string) getenv('DB_USER'),
            'DB_PASSWORD' => (string) getenv('DB_PASSWORD'),
        ]);

        for ($run = 0; $run < 2; $run++) {
            $process = proc_open(
                $command,
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $backendDirectory,
                $environment,
            );

            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            self::assertSame(0, proc_close($process), $output . $error);
        }

        $columns = $this->connection->query(
            "SELECT column_name FROM information_schema.columns "
            . "WHERE table_schema = current_schema() AND table_name = 'enrolments' "
            . 'ORDER BY column_name',
        )->fetchAll(PDO::FETCH_COLUMN);

        self::assertContains('email', $columns);
        self::assertContains('course_code', $columns);
        self::assertContains('source_updated_at', $columns);
    }

    private function phpBinary(): string
    {
        return PHP_BINARY;
    }
}
