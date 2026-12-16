<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Tests;

use DateTimeImmutable;
use MoodleEnrolmentSync\Database\ConnectionFactory;
use MoodleEnrolmentSync\Database\EnrolmentRepository;
use MoodleEnrolmentSync\Database\SchemaInstaller;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class EnrolmentRepositoryTest extends TestCase
{
    private PDO $connection;

    private EnrolmentRepository $repository;

    private string $email;

    protected function setUp(): void
    {
        self::assertSame('enrolment_sync_test', getenv('DB_NAME'));

        $this->connection = ConnectionFactory::fromEnvironment();
        (new SchemaInstaller($this->connection, dirname(__DIR__, 2) . '/database/migrations'))
            ->install();
        $this->repository = new EnrolmentRepository($this->connection);
        $this->email = 'repository-' . bin2hex(random_bytes(8)) . '@example.com';
    }

    protected function tearDown(): void
    {
        if (isset($this->connection, $this->email)) {
            $statement = $this->connection->prepare('DELETE FROM enrolments WHERE email = :email');
            $statement->execute(['email' => $this->email]);
        }
    }

    public function testFindReturnsAnEnrolmentByEmailAndCourseCode(): void
    {
        $enrolment = $this->enrolment();
        $this->repository->insert($enrolment);

        $stored = $this->repository->find($this->email, 'PHY210');

        self::assertNotNull($stored);
        self::assertSame($this->email, $stored['email']);
        self::assertSame('PHY210', $stored['course_code']);
        self::assertSame('Linh', $stored['first_name']);
        self::assertSame('Nakamura', $stored['last_name']);
        self::assertSame('student', $stored['role']);
        self::assertEquals(
            new DateTimeImmutable('2026-03-11T09:00:00+00:00'),
            new DateTimeImmutable($stored['starts_at']),
        );
        self::assertEquals(
            new DateTimeImmutable('2026-11-11T17:00:00+00:00'),
            new DateTimeImmutable($stored['ends_at']),
        );
        self::assertSame('active', $stored['status']);
        self::assertSame('orientation notes', $stored['notes']);
        self::assertInstanceOf(DateTimeImmutable::class, new DateTimeImmutable($stored['source_updated_at']));
    }

    public function testFindReturnsNullWhenThePairDoesNotExist(): void
    {
        self::assertNull($this->repository->find($this->email, 'PHY210'));
    }

    public function testInsertStoresANewEnrolment(): void
    {
        $this->repository->insert($this->enrolment());

        self::assertNotNull($this->repository->find($this->email, 'PHY210'));
    }

    public function testInsertWithoutNotesStoresNull(): void
    {
        $enrolment = $this->enrolment();
        unset($enrolment['notes']);

        $this->repository->insert($enrolment);

        self::assertNull($this->repository->find($this->email, 'PHY210')['notes']);
    }

    public function testUpdateReplacesExistingEnrolmentData(): void
    {
        $this->repository->insert($this->enrolment());
        $updated = $this->enrolment([
            'first_name' => 'Mina',
            'last_name' => 'Tanaka',
            'source_updated_at' => '2026-02-12T08:00:00+00:00',
        ]);

        self::assertTrue($this->repository->updateIfNotOlder($updated));
        self::assertSame('Mina', $this->repository->find($this->email, 'PHY210')['first_name']);
    }

    public function testUpdateWithoutNotesPreservesExistingNotes(): void
    {
        $this->repository->insert($this->enrolment());
        $updated = $this->enrolment([
            'first_name' => 'Mina',
            'source_updated_at' => '2026-02-12T08:00:00+00:00',
        ]);
        unset($updated['notes']);

        self::assertTrue($this->repository->updateIfNotOlder($updated));
        self::assertSame(
            'orientation notes',
            $this->repository->find($this->email, 'PHY210')['notes'],
        );
    }

    public function testUpdateWithNotesTextReplacesExistingNotes(): void
    {
        $this->repository->insert($this->enrolment());
        $updated = $this->enrolment([
            'notes' => 'Updated note',
            'source_updated_at' => '2026-02-12T08:00:00+00:00',
        ]);

        self::assertTrue($this->repository->updateIfNotOlder($updated));
        self::assertSame('Updated note', $this->repository->find($this->email, 'PHY210')['notes']);
    }

    public function testUpdateWithEmptyNotesClearsExistingNotes(): void
    {
        $this->repository->insert($this->enrolment());
        $updated = $this->enrolment([
            'notes' => '',
            'source_updated_at' => '2026-02-12T08:00:00+00:00',
        ]);

        self::assertTrue($this->repository->updateIfNotOlder($updated));
        self::assertNull($this->repository->find($this->email, 'PHY210')['notes']);
    }

    public function testOlderTimestampCannotOverwriteStoredData(): void
    {
        $this->repository->insert($this->enrolment([
            'source_updated_at' => '2026-02-12T08:00:00+00:00',
        ]));
        $older = $this->enrolment([
            'first_name' => 'Older value',
            'source_updated_at' => '2026-02-11T08:00:00+00:00',
        ]);

        self::assertFalse($this->repository->updateIfNotOlder($older));
        self::assertSame('Linh', $this->repository->find($this->email, 'PHY210')['first_name']);
    }

    public function testNewerTimestampUpdatesStoredData(): void
    {
        $this->repository->insert($this->enrolment());
        $newer = $this->enrolment([
            'first_name' => 'Mina',
            'source_updated_at' => '2026-02-12T08:00:00+00:00',
        ]);

        self::assertTrue($this->repository->updateIfNotOlder($newer));
        $stored = $this->repository->find($this->email, 'PHY210');

        self::assertSame('Mina', $stored['first_name']);
        self::assertEquals(
            new DateTimeImmutable('2026-02-12T08:00:00+00:00'),
            new DateTimeImmutable($stored['source_updated_at']),
        );
    }

    public function testNewerTimestampAdvancesTheStoredSourceTimestamp(): void
    {
        $this->repository->insert($this->enrolment());
        $newer = $this->enrolment([
            'source_updated_at' => '2026-02-12T08:00:00+00:00',
        ]);

        self::assertTrue($this->repository->updateIfNotOlder($newer));
        $stored = $this->repository->find($this->email, 'PHY210');

        self::assertSame('Linh', $stored['first_name']);
        self::assertEquals(
            new DateTimeImmutable('2026-02-12T08:00:00+00:00'),
            new DateTimeImmutable($stored['source_updated_at']),
        );
    }

    public function testEqualTimestampAllowsTheDocumentedIncomingDataUpdate(): void
    {
        $this->repository->insert($this->enrolment());
        $sameTimestamp = $this->enrolment([
            'first_name' => 'Mina',
        ]);

        self::assertTrue($this->repository->updateIfNotOlder($sameTimestamp));
        self::assertSame('Mina', $this->repository->find($this->email, 'PHY210')['first_name']);
    }

    public function testRoleChangesFollowTheTimestampCondition(): void
    {
        $this->repository->insert($this->enrolment());

        self::assertTrue($this->repository->updateIfNotOlder($this->enrolment([
            'role' => 'teacher',
            'source_updated_at' => '2026-02-11T08:00:00+00:00',
        ])));
        self::assertFalse($this->repository->updateIfNotOlder($this->enrolment([
            'role' => 'assistant',
            'source_updated_at' => '2026-02-10T08:00:00+00:00',
        ])));

        self::assertSame('teacher', $this->repository->find($this->email, 'PHY210')['role']);
    }

    public function testLookupTreatsSqlLikeInputAsAValue(): void
    {
        $this->repository->insert($this->enrolment());

        self::assertNull($this->repository->find("' OR 1=1 --", 'PHY210'));
    }

    public function testDatabaseConstraintRejectsDuplicateEmailAndCoursePair(): void
    {
        $this->repository->insert($this->enrolment());
        $statement = $this->connection->prepare(
            'INSERT INTO enrolments '
            . '(email, course_code, first_name, last_name, role, starts_at, ends_at, status, '
            . 'source_updated_at, notes) VALUES '
            . '(:email, :course_code, :first_name, :last_name, :role, :starts_at, :ends_at, '
            . ':status, :source_updated_at, :notes)',
        );

        try {
            $statement->execute($this->enrolment());
            self::fail('The composite primary key must reject a duplicate pair.');
        } catch (PDOException $error) {
            self::assertSame('23505', $error->getCode());
        }
    }

    /** @return array{email: string, course_code: string, first_name: string, last_name: string, role: string, starts_at: string, ends_at: string, status: string, source_updated_at: string, notes: string|null} */
    private function enrolment(array $overrides = []): array
    {
        return array_replace([
            'email' => $this->email,
            'course_code' => 'PHY210',
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00+00:00',
            'ends_at' => '2026-11-11T17:00:00+00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00+00:00',
            'notes' => 'orientation notes',
        ], $overrides);
    }
}
