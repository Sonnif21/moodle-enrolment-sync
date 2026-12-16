<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Database;

use PDO;
use LogicException;
use RuntimeException;
use Throwable;

final class EnrolmentRepository
{
    private const int IMPORT_ADVISORY_LOCK_KEY = 0x454E524F4C;

    public function __construct(private readonly PDO $connection)
    {
    }

    /** @param callable(): mixed $operation */
    public function withReadOnlySnapshot(callable $operation): mixed
    {
        return $this->withTransaction(
            $operation,
            'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY',
        );
    }

    /**
     * Cooperating import calls must use this same transaction-scoped lock.
     *
     * @param callable(): mixed $operation
     */
    public function withImportLock(callable $operation): mixed
    {
        return $this->withTransaction($operation, null, true);
    }

    /** @return array<string, mixed>|null */
    public function find(string $email, string $courseCode): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT email, course_code, first_name, last_name, role, starts_at, ends_at, '
            . 'status, source_updated_at, notes '
            . 'FROM enrolments WHERE email = :email AND course_code = :course_code',
        );
        $statement->execute([
            'email' => $email,
            'course_code' => $courseCode,
        ]);

        $enrolment = $statement->fetch();
        return $enrolment === false ? null : $enrolment;
    }

    /** @param array{email: string, course_code: string, first_name: string, last_name: string, role: string, starts_at: string, ends_at: string, status: string, source_updated_at: string, notes?: string|null} $enrolment */
    public function insert(array $enrolment): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO enrolments '
            . '(email, course_code, first_name, last_name, role, starts_at, ends_at, status, '
            . 'source_updated_at, notes) '
            . 'VALUES (:email, :course_code, :first_name, :last_name, :role, :starts_at, '
            . ':ends_at, :status, :source_updated_at, :notes)',
        );
        $statement->execute($this->parameters($enrolment));
    }

    /**
     * @param array{email: string, course_code: string, first_name: string, last_name: string, role: string, starts_at: string, ends_at: string, status: string, source_updated_at: string, notes?: string|null} $enrolment
     */
    public function updateIfNotOlder(array $enrolment): bool
    {
        $updates = [
            'first_name = :first_name',
            'last_name = :last_name',
            'role = :role',
            'starts_at = :starts_at',
            'ends_at = :ends_at',
            'status = :status',
            'source_updated_at = :source_updated_at',
        ];
        $parameters = $this->parameters($enrolment);
        $parameters['incoming_source_updated_at'] = $enrolment['source_updated_at'];

        if (array_key_exists('notes', $enrolment)) {
            $updates[] = 'notes = :notes';
        } else {
            unset($parameters['notes']);
        }

        $statement = $this->connection->prepare(
            'UPDATE enrolments SET ' . implode(', ', $updates) . ' '
            . 'WHERE email = :email AND course_code = :course_code '
            . 'AND source_updated_at <= :incoming_source_updated_at',
        );
        $statement->execute($parameters);

        return $statement->rowCount() === 1;
    }

    /** @param array{email: string, course_code: string, first_name: string, last_name: string, role: string, starts_at: string, ends_at: string, status: string, source_updated_at: string, notes?: string|null} $enrolment
     * @return array<string, string|null>
     */
    private function parameters(array $enrolment): array
    {
        return [
            'email' => $enrolment['email'],
            'course_code' => $enrolment['course_code'],
            'first_name' => $enrolment['first_name'],
            'last_name' => $enrolment['last_name'],
            'role' => $enrolment['role'],
            'starts_at' => $enrolment['starts_at'],
            'ends_at' => $enrolment['ends_at'],
            'status' => $enrolment['status'],
            'source_updated_at' => $enrolment['source_updated_at'],
            'notes' => isset($enrolment['notes']) && $enrolment['notes'] !== ''
                ? $enrolment['notes']
                : null,
        ];
    }

    /** @param callable(): mixed $operation */
    private function withTransaction(
        callable $operation,
        ?string $transactionMode,
        bool $acquireImportLock = false,
    ): mixed {
        if ($this->connection->inTransaction()) {
            throw new LogicException('Import transactions cannot be nested.');
        }

        $this->connection->beginTransaction();
        try {
            if ($transactionMode !== null) {
                $this->connection->exec($transactionMode);
            }

            if ($acquireImportLock) {
                $statement = $this->connection->prepare(
                    'SELECT pg_advisory_xact_lock(CAST(:lock_key AS BIGINT))',
                );
                $statement->execute(['lock_key' => self::IMPORT_ADVISORY_LOCK_KEY]);
            }

            $result = $operation();
            if (!$this->connection->commit()) {
                throw new RuntimeException('Import transaction could not be committed.');
            }

            return $result;
        } catch (Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            throw $error;
        }
    }
}
