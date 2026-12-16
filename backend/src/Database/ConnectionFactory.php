<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Database;

use InvalidArgumentException;
use PDO;

final class ConnectionFactory
{
    public static function fromEnvironment(): PDO
    {
        $host = self::requiredEnvironmentValue('DB_HOST');
        $port = self::requiredEnvironmentValue('DB_PORT');
        $database = self::requiredEnvironmentValue('DB_NAME');
        $username = self::requiredEnvironmentValue('DB_USER');
        $password = self::requiredEnvironmentValue('DB_PASSWORD');

        return new PDO(
            "pgsql:host={$host};port={$port};dbname={$database}",
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );
    }

    private static function requiredEnvironmentValue(string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new InvalidArgumentException("{$name} is required.");
        }

        return $value;
    }
}
