<?php

declare(strict_types=1);

use MoodleEnrolmentSync\Database\ConnectionFactory;
use MoodleEnrolmentSync\Database\EnrolmentRepository;

[$script, $autoloadPath, $startedPath, $acquiredPath, $errorPath, $applicationName] = $argv;
require $autoloadPath;

try {
    $connection = ConnectionFactory::fromEnvironment();
    $statement = $connection->prepare(
        "SELECT set_config('application_name', :application_name, false)",
    );
    $statement->execute(['application_name' => $applicationName]);
    file_put_contents($startedPath, "started\n", LOCK_EX);

    (new EnrolmentRepository($connection))->withImportLock(static function (): void {
    });
    file_put_contents($acquiredPath, "acquired\n", LOCK_EX);
} catch (\Throwable $error) {
    file_put_contents($errorPath, $error::class . ': ' . $error->getMessage(), LOCK_EX);
    exit(1);
}
