<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Tests;

use MoodleEnrolmentSync\Database\ConnectionFactory;
use MoodleEnrolmentSync\Database\SchemaInstaller;
use PHPUnit\Framework\TestCase;
use PDO;

final class ImportApiTest extends TestCase
{
    private PDO $connection;
    private string $email;
    private string $baseUrl;
    /** @var resource */
    private $server;

    protected function setUp(): void
    {
        self::assertSame('enrolment_sync_test', getenv('DB_NAME'));
        $this->connection = ConnectionFactory::fromEnvironment();
        (new SchemaInstaller($this->connection, dirname(__DIR__, 2) . '/database/migrations'))
            ->install();
        $this->email = 'api-' . bin2hex(random_bytes(8)) . '@example.com';

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertNotFalse($socket, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertNotFalse($address);
        $this->baseUrl = 'http://' . $address;

        $this->server = proc_open(
            [PHP_BINARY, '-d', 'post_max_size=4K', '-d', 'upload_max_filesize=1K', '-S', $address, '-t', dirname(__DIR__) . '/public'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
        );
        self::assertIsResource($this->server);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $ready = false;
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $probe = @stream_socket_client('tcp://' . $address, $code, $message, 0.1);
            if (is_resource($probe)) {
                fclose($probe);
                $ready = true;
                break;
            }
            usleep(20_000);
        }
        self::assertTrue($ready, 'PHP development server did not start.');
    }

    protected function tearDown(): void
    {
        if (isset($this->server) && is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if (isset($this->connection, $this->email)) {
            $statement = $this->connection->prepare('DELETE FROM enrolments WHERE email = :email');
            $statement->execute(['email' => $this->email]);
        }
    }

    public function testPreviewReturnsValidJsonWithoutChangingDatabaseAndCleansSnapshot(): void
    {
        $before = glob(sys_get_temp_dir() . '/moodle-enrolment-*') ?: [];
        [$status, $body] = $this->request('/api/import/preview', $this->csv());

        self::assertSame(200, $status);
        self::assertSame([
            'rows' => [['line' => 1, 'action' => 'create', 'reason' => 'ok']],
        ], json_decode($body, true, flags: JSON_THROW_ON_ERROR));
        self::assertNull($this->find());
        self::assertSame($before, glob(sys_get_temp_dir() . '/moodle-enrolment-*') ?: []);
    }

    public function testApplyPersistsRowsAndReturnsJsonAfterCommit(): void
    {
        [$status, $body] = $this->request('/api/import/apply', $this->csv());

        self::assertSame(200, $status);
        self::assertSame('create', json_decode($body, true, flags: JSON_THROW_ON_ERROR)['rows'][0]['action']);
        self::assertSame($this->email, $this->find()['email']);
    }

    public function testRejectedPreviewRowIncludesOriginalCsvFields(): void
    {
        $csv = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "invalid-email,\"Original,\nName\",Last,PHY210,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";
        [$status, $body] = $this->request('/api/import/preview', $csv);

        self::assertSame(200, $status);
        $row = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['rows'][0];
        self::assertSame('skip', $row['action']);
        self::assertSame('invalid_email', $row['reason']);
        self::assertSame('invalid-email', $row['source']['email']);
        self::assertSame("Original,\nName", $row['source']['first_name']);
    }

    public function testMissingUploadAndMalformedCsvReturnSafeJsonErrors(): void
    {
        [$missingStatus, $missingBody] = $this->request('/api/import/preview', null);
        self::assertSame(400, $missingStatus);
        self::assertArrayHasKey('error', json_decode($missingBody, true, flags: JSON_THROW_ON_ERROR));

        [$badStatus, $badBody] = $this->request('/api/import/apply', "not,a,valid,header\n");
        self::assertSame(422, $badStatus);
        self::assertStringNotContainsString('Stack trace', $badBody);
        self::assertNull($this->find());
    }

    public function testMalformedCsvAfterAValidRowRollsBackAndDoesNotPublishPartialReport(): void
    {
        $before = glob(sys_get_temp_dir() . '/moodle-enrolment-*') ?: [];
        $csv = $this->csv() . 'wrong,column,count\n';
        [$status, $body] = $this->request('/api/import/apply', $csv);

        self::assertSame(422, $status);
        self::assertArrayHasKey('error', json_decode($body, true, flags: JSON_THROW_ON_ERROR));
        self::assertNull($this->find());
        self::assertSame($before, glob(sys_get_temp_dir() . '/moodle-enrolment-*') ?: []);
    }

    public function testInvalidUploadRequestReturnsJsonWithoutStackTrace(): void
    {
        [$status, $body] = $this->request('/api/import/preview', "\x00\x01");
        self::assertSame(422, $status);
        self::assertStringNotContainsString('PDOException', $body);
        self::assertStringNotContainsString('Stack trace', $body);
    }

    public function testOversizedUploadIsRejectedWithoutCreatingASnapshot(): void
    {
        $before = glob(sys_get_temp_dir() . '/moodle-enrolment-*') ?: [];
        [$status, $body] = $this->request('/api/import/preview', str_repeat('x', 2048));

        self::assertSame(413, $status, $body);
        self::assertArrayHasKey('error', json_decode($body, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($before, glob(sys_get_temp_dir() . '/moodle-enrolment-*') ?: []);
    }

    /** @return array{int, string} */
    private function request(string $path, ?string $csv): array
    {
        $boundary = 'codex-' . bin2hex(random_bytes(12));
        $body = '';
        if ($csv !== null) {
            $body = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"file\"; filename=\"enrolments.csv\"\r\n"
                . "Content-Type: text/csv\r\n\r\n{$csv}\r\n";
        }
        $body .= "--{$boundary}--\r\n";
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: multipart/form-data; boundary={$boundary}\r\n",
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 15,
        ]]);
        $response = file_get_contents($this->baseUrl . $path, false, $context);
        self::assertNotFalse($response);
        $statusLine = $http_response_header[0] ?? '';
        self::assertMatchesRegularExpression('/\s(\d{3})\s/', $statusLine);
        preg_match('/\s(\d{3})\s/', $statusLine, $matches);
        return [(int) $matches[1], $response];
    }

    private function csv(): string
    {
        return "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "{$this->email},Mina,Tanaka,PHY210,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";
    }

    /** @return array<string, mixed>|null */
    private function find(): ?array
    {
        $statement = $this->connection->prepare('SELECT * FROM enrolments WHERE email = :email');
        $statement->execute(['email' => $this->email]);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }
}
