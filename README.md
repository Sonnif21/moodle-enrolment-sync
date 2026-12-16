# Moodle Enrolment Sync

Enrolment sync application using PHP 8.4, PostgreSQL 16, and React with TypeScript and Vite. CSV parsing, row validation and normalization, in-file classification, database reconciliation, Preview/Apply, schema creation, the CLI, HTTP API, and Web UI are implemented.

## Setup

Set `DB_USER`, `DB_PASSWORD`, and `DB_NAME` in the environment or in a local `.env` file, then start the services:

```sh
docker compose up --build
```

The web development server is available at `http://localhost:5173`. PostgreSQL and the PHP service are available only on the Compose network.

For local frontend development, run a PHP API at `http://localhost:8000`, then:

```sh
cd web
npm ci
npm run dev
```

## HTTP API

Both endpoints accept a multipart form upload with the CSV in the `file` field. Successful requests return `200` with one decision per data row:

```json
{"rows":[{"line":1,"action":"create","reason":"ok"}]}
```

Rows with action `skip` or `conflict` also include `source`, an object of original CSV field values. The UI uses those fields to create `rejects.csv` with the original columns followed by `line`, `action`, and `reason`.

- `POST /api/import/preview` previews the uploaded CSV without changing the database.
- `POST /api/import/apply` applies the uploaded CSV and returns its report after the transaction commits.

Errors return JSON in the shape `{"error":{"message":"..."}}`. Missing or invalid uploads return `400`, oversized uploads return `413`, malformed CSV returns `422`, unknown routes return `404`, unsupported methods return `405`, and internal failures return `500`.

## Commands

Frontend build:

```sh
cd web
npm run build
```

Frontend tests:

```sh
cd web
npm test
```

Vite proxies `/api` to the PHP service. Compose configures the proxy target as `http://api:8000`; local frontend development defaults to `http://localhost:8000`.

PHPUnit covers CSV reading, record validation, in-file classification, database reconciliation, CLI behavior, HTTP API behavior, schema creation, and a 200,000-row `ImportService::apply()` run with a 128 MB PHP memory limit and PostgreSQL. The advisory-lock integration test uses two independent PostgreSQL connections and an Apply operation. Use the dedicated `enrolment_sync_test` database for integration tests.

PHP dependencies and tests:

```sh
docker compose run --rm api composer install
docker compose run --rm -e DB_NAME=enrolment_sync_test api php -d memory_limit=128M vendor/bin/phpunit -c phpunit.xml
docker compose run --rm -e DB_NAME=enrolment_sync_test api php -d memory_limit=128M vendor/bin/phpunit -c phpunit.xml tests/ImportMemoryTest.php
docker compose run --rm -e DB_NAME=enrolment_sync_test api php -d memory_limit=128M vendor/bin/phpunit -c phpunit.xml tests/ImportEngineMemoryTest.php
docker compose run --rm -e DB_NAME=enrolment_sync_test api php -d memory_limit=128M vendor/bin/phpunit -c phpunit.xml tests/EnrolmentConcurrencyTest.php
```

Run CLI commands from `backend/`:

```sh
php bin/sync create-schema
php bin/sync import --file <csv> [--dry-run] [--format=json|text]
```

Import output defaults to text. JSON output contains one action and reason for each data row. `--dry-run` previews changes without modifying enrolments.

## Configuration

Compose requires `DB_USER`, `DB_PASSWORD`, and `DB_NAME`; no database credentials are committed. The API uses `DB_HOST` and `DB_PORT` when set, defaulting to the Compose database service and PostgreSQL's default port.
