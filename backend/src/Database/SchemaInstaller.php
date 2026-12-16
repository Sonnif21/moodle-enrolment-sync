<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Database;

use PDO;
use RuntimeException;

final class SchemaInstaller
{
    public function __construct(
        private readonly PDO $connection,
        private readonly string $migrationsDirectory,
    ) {
    }

    public function install(): void
    {
        $migrations = glob($this->migrationsDirectory . '/*.sql');
        if ($migrations === false || $migrations === []) {
            throw new RuntimeException('No SQL migrations were found.');
        }

        sort($migrations, SORT_STRING);
        $this->connection->beginTransaction();

        try {
            foreach ($migrations as $migration) {
                $sql = file_get_contents($migration);
                if ($sql === false) {
                    throw new RuntimeException('A SQL migration could not be read.');
                }

                $this->connection->exec($sql);
            }

            $this->connection->commit();
        } catch (\Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            throw $error;
        }
    }
}
