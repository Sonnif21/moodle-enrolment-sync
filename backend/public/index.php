<?php

declare(strict_types=1);

use MoodleEnrolmentSync\Database\ConnectionFactory;
use MoodleEnrolmentSync\Database\EnrolmentRepository;
use MoodleEnrolmentSync\Http\ImportApi;
use MoodleEnrolmentSync\Import\CsvReader;
use MoodleEnrolmentSync\Import\InFileClassifier;
use MoodleEnrolmentSync\Import\ImportService;
use MoodleEnrolmentSync\Import\RecordValidator;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $repository = new EnrolmentRepository(ConnectionFactory::fromEnvironment());
    $service = new ImportService(
        new CsvReader(),
        new InFileClassifier(new RecordValidator()),
        $repository,
    );
    (new ImportApi($service))->handle(
        $_SERVER['REQUEST_METHOD'] ?? '',
        $_SERVER['REQUEST_URI'] ?? '/',
        $_SERVER,
        $_FILES,
    );
} catch (Throwable) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo '{"error":{"message":"Import service is unavailable."}}';
}
