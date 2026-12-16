<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Tests;

use DateTimeImmutable;
use MoodleEnrolmentSync\Database\ConnectionFactory;
use MoodleEnrolmentSync\Database\EnrolmentRepository;
use MoodleEnrolmentSync\Database\SchemaInstaller;
use MoodleEnrolmentSync\Import\CsvReader;
use MoodleEnrolmentSync\Import\CsvFormatException;
use MoodleEnrolmentSync\Import\CsvSchema;
use MoodleEnrolmentSync\Import\InFileClassifier;
use MoodleEnrolmentSync\Import\ImportService;
use MoodleEnrolmentSync\Import\ImportSource;
use MoodleEnrolmentSync\Import\RecordValidator;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ImportServiceTest extends TestCase
{
    private PDO $connection;

    private EnrolmentRepository $repository;

    private ImportService $service;

    private string $csvPath;

    private string $emailPrefix;

    /** @var list<string> */
    private array $emails = [];

    protected function setUp(): void
    {
        self::assertSame('enrolment_sync_test', getenv('DB_NAME'));

        $this->connection = ConnectionFactory::fromEnvironment();
        (new SchemaInstaller($this->connection, dirname(__DIR__, 2) . '/database/migrations'))
            ->install();
        $this->repository = new EnrolmentRepository($this->connection);
        $this->service = new ImportService(
            new CsvReader(),
            new InFileClassifier(new RecordValidator()),
            $this->repository,
        );
        $this->csvPath = tempnam(sys_get_temp_dir(), 'enrolment-sync-import-');
        $this->emailPrefix = 'import-' . bin2hex(random_bytes(8)) . '-';
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->emails !== []) {
            $statement = $this->connection->prepare('DELETE FROM enrolments WHERE email = :email');
            foreach ($this->emails as $email) {
                $statement->execute(['email' => $email]);
            }
        }

        if (isset($this->csvPath) && is_file($this->csvPath)) {
            unlink($this->csvPath);
        }
    }

    public function testCreatesMissingEnrolment(): void
    {
        $email = $this->email('create');
        $this->writeCsv([$this->row($email)]);

        $decisions = $this->decisions();

        self::assertSame('create', $decisions[0]->action);
        self::assertSame('ok', $decisions[0]->reason);
        self::assertSame(1, $decisions[0]->rowNumber);
        self::assertNotNull($this->repository->find($email, 'PHY210'));
    }

    public function testUpdatesExistingEnrolment(): void
    {
        $email = $this->email('update');
        $this->repository->insert($this->storedEnrolment($email));
        $this->writeCsv([$this->row($email, [
            'first_name' => 'Mina',
            'source_updated_at' => '2026-02-12T08:00:00',
        ])]);

        $decision = $this->decisions()[0];

        self::assertSame('update', $decision->action);
        self::assertSame('ok', $decision->reason);
        self::assertSame('Mina', $this->repository->find($email, 'PHY210')['first_name']);
        self::assertSame('existing notes', $this->repository->find($email, 'PHY210')['notes']);
    }

    public function testReturnsUnchangedForEqualTimestampAndIdenticalFields(): void
    {
        $email = $this->email('unchanged');
        $this->repository->insert($this->storedEnrolment($email));
        $this->writeCsv([$this->row($email)]);

        $decision = $this->decisions()[0];

        self::assertSame('unchanged', $decision->action);
        self::assertSame('ok', $decision->reason);
    }

    public function testSkipsCandidateOlderThanStoredEnrolment(): void
    {
        $email = $this->email('stale');
        $this->repository->insert($this->storedEnrolment(
            $email,
            ['source_updated_at' => '2026-02-11T19:00:00+00:00'],
        ));
        $this->writeCsv([$this->row($email)]);

        $decision = $this->decisions()[0];

        self::assertSame('skip', $decision->action);
        self::assertSame('stale_source', $decision->reason);
        self::assertNull($decision->fields);
    }

    public function testEqualTimestampWithDifferentFieldsUpdatesExistingEnrolment(): void
    {
        $email = $this->email('equal-update');
        $this->repository->insert($this->storedEnrolment($email));
        $this->writeCsv([$this->row($email, ['first_name' => 'Mina'])]);

        $decision = $this->decisions()[0];

        self::assertSame('update', $decision->action);
        self::assertSame('ok', $decision->reason);
        self::assertSame('Mina', $this->repository->find($email, 'PHY210')['first_name']);
    }

    public function testNewerTimestampWithIdenticalFieldsAdvancesSourceTimestamp(): void
    {
        $email = $this->email('newer-identical');
        $this->repository->insert($this->storedEnrolment($email));
        $this->writeCsv([$this->row($email, [
            'source_updated_at' => '2026-02-12T08:00:00',
        ])]);

        $decision = $this->decisions()[0];
        $stored = $this->repository->find($email, 'PHY210');

        self::assertSame('update', $decision->action);
        self::assertSame('ok', $decision->reason);
        self::assertEquals(
            new DateTimeImmutable('2026-02-11T19:00:00+00:00'),
            new DateTimeImmutable($stored['source_updated_at']),
        );
    }

    public function testValidRoleChangeUsesTimestampRule(): void
    {
        $email = $this->email('role-change');
        $this->repository->insert($this->storedEnrolment($email));
        $this->writeCsv([$this->row($email, ['role' => 'teacher'])]);

        $decision = $this->decisions()[0];

        self::assertSame('update', $decision->action);
        self::assertSame('ok', $decision->reason);
        self::assertSame('teacher', $this->repository->find($email, 'PHY210')['role']);
    }

    public function testPreservesInvalidRowSkipDecision(): void
    {
        $email = $this->email('invalid');
        $this->writeCsv([$this->row($email, ['email' => 'not-an-email'])]);

        $decision = $this->decisions()[0];

        self::assertSame('skip', $decision->action);
        self::assertSame('invalid_email', $decision->reason);
        self::assertNull($this->repository->find($email, 'PHY210'));
    }

    public function testPreservesInFileDuplicateDecision(): void
    {
        $email = $this->email('duplicate');
        $row = $this->row($email);
        $this->writeCsv([$row, $row]);

        $decisions = $this->decisions();

        self::assertSame('create', $decisions[0]->action);
        self::assertSame('skip', $decisions[1]->action);
        self::assertSame('duplicate_in_file', $decisions[1]->reason);
        self::assertSame(2, $decisions[1]->rowNumber);
    }

    public function testPreservesInFileRoleConflictDecisions(): void
    {
        $email = $this->email('role-conflict');
        $this->writeCsv([
            $this->row($email, ['role' => 'student']),
            $this->row($email, ['role' => 'teacher']),
        ]);

        $decisions = $this->decisions();

        foreach ($decisions as $decision) {
            self::assertSame('conflict', $decision->action);
            self::assertSame('role_conflict_in_file', $decision->reason);
        }
        self::assertNull($this->repository->find($email, 'PHY210'));
    }

    public function testBothClassifierPassesReadTheSameSnapshot(): void
    {
        $email = $this->email('snapshot-role-conflict');
        $this->writeCsv([
            $this->row($email, ['role' => 'student']),
            $this->row($email, ['role' => 'teacher']),
        ]);
        $source = ImportSource::create($this->csvPath);
        self::assertNotFalse(file_put_contents($this->csvPath, "not,a,valid,csv\n"));

        try {
            $decisions = [];
            $this->service->apply($source, static function ($decision) use (&$decisions): void {
                $decisions[] = $decision;
            });

            self::assertCount(2, $decisions);
            foreach ($decisions as $decision) {
                self::assertSame('conflict', $decision->action);
                self::assertSame('role_conflict_in_file', $decision->reason);
            }
            self::assertFileExists($source->snapshotPath);
        } finally {
            $source->cleanup();
        }
    }

    public function testPreviewReportsOutcomesWithoutChangingEnrolments(): void
    {
        $createEmail = $this->email('preview-create');
        $updateEmail = $this->email('preview-update');
        $unchangedEmail = $this->email('preview-unchanged');
        $staleEmail = $this->email('preview-stale');
        $this->repository->insert($this->storedEnrolment($updateEmail));
        $this->repository->insert($this->storedEnrolment($unchangedEmail));
        $this->repository->insert($this->storedEnrolment(
            $staleEmail,
            ['source_updated_at' => '2026-02-12T19:00:00+00:00'],
        ));
        $this->writeCsv([
            $this->row($createEmail),
            $this->row($updateEmail, ['first_name' => 'Mina']),
            $this->row($unchangedEmail),
            $this->row($staleEmail),
        ]);

        $decisions = $this->previewDecisions();

        self::assertSame(
            ['create', 'update', 'unchanged', 'skip'],
            array_map(static fn ($decision) => $decision->action, $decisions),
        );
        self::assertSame('stale_source', $decisions[3]->reason);
        self::assertNull($this->repository->find($createEmail, 'PHY210'));
        self::assertSame('Linh', $this->repository->find($updateEmail, 'PHY210')['first_name']);
    }

    public function testApplyReevaluatesDatabaseAfterPreview(): void
    {
        $email = $this->email('preview-then-apply');
        $this->writeCsv([$this->row($email)]);
        $source = ImportSource::create($this->csvPath);

        try {
            self::assertSame('create', $this->previewWithSource($source)[0]->action);
            $this->repository->insert($this->storedEnrolment(
                $email,
                ['source_updated_at' => '2026-02-12T19:00:00+00:00'],
            ));

            $decisions = $this->applyWithSource($source);

            self::assertSame('skip', $decisions[0]->action);
            self::assertSame('stale_source', $decisions[0]->reason);
        } finally {
            $source->cleanup();
        }
    }

    public function testRepeatedApplyIsIdempotent(): void
    {
        $email = $this->email('idempotent');
        $this->writeCsv([$this->row($email)]);
        $source = ImportSource::create($this->csvPath);

        try {
            self::assertSame('create', $this->applyWithSource($source)[0]->action);
            self::assertSame('unchanged', $this->applyWithSource($source)[0]->action);
        } finally {
            $source->cleanup();
        }
    }

    public function testMalformedCsvAbortsApplyWithoutDatabaseChanges(): void
    {
        $email = $this->email('malformed-csv');
        $this->writeCsv([$this->row($email)]);
        $contents = file_get_contents($this->csvPath);
        self::assertNotFalse($contents);
        self::assertNotFalse(file_put_contents($this->csvPath, $contents . '"unterminated'));
        $source = ImportSource::create($this->csvPath);

        try {
            $caughtMalformedCsv = false;
            $emittedDecisions = 0;
            try {
                $this->service->apply($source, static function () use (&$emittedDecisions): void {
                    $emittedDecisions++;
                });
            } catch (CsvFormatException) {
                $caughtMalformedCsv = true;
            }

            self::assertTrue($caughtMalformedCsv, 'Malformed CSV must abort Apply.');
            self::assertSame(0, $emittedDecisions);
            self::assertNull($this->repository->find($email, 'PHY210'));
        } finally {
            $source->cleanup();
        }
    }

    public function testApplySinkFailureRollsBackEarlierWrites(): void
    {
        $email = $this->email('sink-failure');
        $this->writeCsv([$this->row($email)]);
        $source = ImportSource::create($this->csvPath);

        try {
            try {
                $this->service->apply($source, static function (): void {
                    throw new RuntimeException('Result sink failed.');
                });
                self::fail('A failed sink must abort Apply.');
            } catch (RuntimeException $error) {
                self::assertSame('Result sink failed.', $error->getMessage());
            }

            self::assertNull($this->repository->find($email, 'PHY210'));
        } finally {
            $source->cleanup();
        }
    }

    public function testSnapshotDigestMismatchRollsBackEarlierWrites(): void
    {
        $email = $this->email('digest-mismatch');
        $this->writeCsv([$this->row($email)]);
        $source = ImportSource::create($this->csvPath);

        try {
            try {
                $this->service->apply($source, static function () use ($source): void {
                    self::assertTrue(chmod($source->snapshotPath, 0600));
                    self::assertNotFalse(file_put_contents($source->snapshotPath, 'tampered'));
                });
                self::fail('A changed snapshot must abort Apply.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('digest', $error->getMessage());
            }

            self::assertNull($this->repository->find($email, 'PHY210'));
        } finally {
            $source->cleanup();
        }
    }

    public function testDatabaseFailureRollsBackEarlierWrites(): void
    {
        $firstEmail = $this->email('database-failure-first');
        $failingEmail = $this->email('database-failure-second');
        $this->writeCsv([
            $this->row($firstEmail),
            $this->row($failingEmail, ['first_name' => 'DATABASE_FAILURE']),
        ]);
        $source = ImportSource::create($this->csvPath);

        try {
            $this->connection->exec('DROP TRIGGER IF EXISTS fail_import_test_insert ON enrolments');
            $this->connection->exec(<<<'SQL'
                CREATE OR REPLACE FUNCTION fail_import_test_insert() RETURNS trigger AS $$
                BEGIN
                    IF NEW.first_name = 'DATABASE_FAILURE' THEN
                        INSERT INTO enrolments (
                            email, course_code, first_name, last_name, role, starts_at,
                            ends_at, status, source_updated_at, notes
                        ) VALUES (
                            NEW.email, NEW.course_code, 'DATABASE_FAILURE_SEED', NEW.last_name,
                            NEW.role, NEW.starts_at, NEW.ends_at, NEW.status,
                            NEW.source_updated_at, NEW.notes
                        );
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql
                SQL);
            $this->connection->exec(
                'CREATE TRIGGER fail_import_test_insert BEFORE INSERT ON enrolments '
                . 'FOR EACH ROW EXECUTE FUNCTION fail_import_test_insert()',
            );

            try {
                $this->service->apply($source, static function (): void {
                });
                self::fail('A database error must abort Apply.');
            } catch (\PDOException $error) {
                self::assertSame('23505', $error->getCode());
                self::assertNull($this->repository->find($firstEmail, 'PHY210'));
                self::assertNull($this->repository->find($failingEmail, 'PHY210'));
            }
        } finally {
            $this->connection->exec('DROP TRIGGER IF EXISTS fail_import_test_insert ON enrolments');
            $this->connection->exec('DROP FUNCTION IF EXISTS fail_import_test_insert()');
            $source->cleanup();
        }
    }

    public function testEveryDecisionUsesAllowedActionAndReasonCodes(): void
    {
        $invalidEmail = $this->email('allowed-invalid');
        $createdEmail = $this->email('allowed-create');
        $duplicateEmail = $this->email('allowed-duplicate');
        $conflictEmail = $this->email('allowed-conflict');
        $this->writeCsv([
            $this->row($invalidEmail, ['email' => 'invalid']),
            $this->row($createdEmail),
            $this->row($duplicateEmail),
            $this->row($duplicateEmail),
            $this->row($conflictEmail, ['role' => 'student']),
            $this->row($conflictEmail, ['role' => 'teacher']),
        ]);

        $allowedOutcomes = [
            'create/ok' => true,
            'update/ok' => true,
            'unchanged/ok' => true,
            'skip/invalid_email' => true,
            'skip/missing_field' => true,
            'skip/bad_date' => true,
            'skip/ends_before_start' => true,
            'skip/stale_source' => true,
            'skip/duplicate_in_file' => true,
            'conflict/role_conflict_in_file' => true,
        ];

        foreach ($this->decisions() as $decision) {
            self::assertArrayHasKey(
                $decision->action . '/' . $decision->reason,
                $allowedOutcomes,
            );
        }
    }

    /** @param list<array<string, string|null>> $rows */
    private function writeCsv(array $rows): void
    {
        $stream = fopen($this->csvPath, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Could not open the import test CSV.');
        }

        try {
            fputcsv($stream, CsvSchema::REQUIRED_COLUMNS, ',', '"', '');
            foreach ($rows as $row) {
                $columns = [];
                foreach (CsvSchema::REQUIRED_COLUMNS as $header) {
                    $columns[] = $row[$header] ?? '';
                }
                fputcsv($stream, $columns, ',', '"', '');
            }
        } finally {
            fclose($stream);
        }
    }

    /** @return list<\MoodleEnrolmentSync\Import\InFileDecision> */
    private function decisions(): array
    {
        $source = ImportSource::create($this->csvPath);

        try {
            return $this->applyWithSource($source);
        } finally {
            $source->cleanup();
        }
    }

    /** @return list<\MoodleEnrolmentSync\Import\InFileDecision> */
    private function previewDecisions(): array
    {
        $source = ImportSource::create($this->csvPath);

        try {
            return $this->previewWithSource($source);
        } finally {
            $source->cleanup();
        }
    }

    /** @return list<\MoodleEnrolmentSync\Import\InFileDecision> */
    private function previewWithSource(ImportSource $source): array
    {
        $decisions = [];
        $this->service->preview($source, static function ($decision) use (&$decisions): void {
            $decisions[] = $decision;
        });

        return $decisions;
    }

    /** @return list<\MoodleEnrolmentSync\Import\InFileDecision> */
    private function applyWithSource(ImportSource $source): array
    {
        $decisions = [];
        $this->service->apply($source, static function ($decision) use (&$decisions): void {
            $decisions[] = $decision;
        });

        return $decisions;
    }

    private function email(string $suffix): string
    {
        $email = $this->emailPrefix . $suffix . '@example.com';
        $this->emails[] = $email;
        return $email;
    }

    /** @param array<string, string|null> $overrides
     * @return array<string, string|null>
     */
    private function row(string $email, array $overrides = []): array
    {
        return array_replace([
            'email' => $email,
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ], $overrides);
    }

    /** @param array<string, string|null> $overrides
     * @return array{email: string, course_code: string, first_name: string, last_name: string, role: string, starts_at: string, ends_at: string, status: string, source_updated_at: string, notes: string|null}
     */
    private function storedEnrolment(string $email, array $overrides = []): array
    {
        $this->emails[] = $email;

        return array_replace([
            'email' => $email,
            'course_code' => 'PHY210',
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'role' => 'student',
            'starts_at' => '2026-03-10T20:00:00+00:00',
            'ends_at' => '2026-11-11T04:00:00+00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-10T19:00:00+00:00',
            'notes' => 'existing notes',
        ], $overrides);
    }
}
