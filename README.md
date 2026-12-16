# Moodle Enrolment Sync

Enrolment sync challenge scaffold using PHP 8.4, PostgreSQL 16, and React with TypeScript and Vite. CSV parsing, row validation and normalization, in-file classification, and schema creation are implemented. The complete import workflow, import CLI command, HTTP API endpoints, and application screens are not implemented.

## Setup

Set `DB_USER`, `DB_PASSWORD`, and `DB_NAME` in the environment or in a local `.env` file, then start the services:

```sh
docker compose up --build
```

The web development server is available at `http://localhost:5173`. PostgreSQL and the PHP service are available only on the Compose network.

For local frontend development:

```sh
cd web
npm ci
npm run dev
```

## Commands

Frontend build:

```sh
cd web
npm run build
```

Vitest is configured, but frontend behavior tests have not been added.

PHPUnit covers CSV reading, record validation, in-file classification, schema creation, and a 200,000-row run of the CSV reader, validator, and classifier with a 128 MB PHP memory limit. The memory measurement does not cover the complete application workflow. The schema integration test has been run against PostgreSQL 16.

PHP dependencies and tests:

```sh
docker compose run --rm api composer install
docker compose run --rm -e DB_NAME=enrolment_sync_test api php -d memory_limit=128M vendor/bin/phpunit -c phpunit.xml
docker compose run --rm -e DB_NAME=enrolment_sync_test api php -d memory_limit=128M vendor/bin/phpunit -c phpunit.xml tests/ImportMemoryTest.php
```

The only CLI command currently available is `php bin/sync create-schema` from `backend/`.

## Configuration

Compose requires `DB_USER`, `DB_PASSWORD`, and `DB_NAME`; no database credentials are committed. The API uses `DB_HOST` and `DB_PORT` when set, defaulting to the Compose database service and PostgreSQL's default port.
