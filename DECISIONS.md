# Decisions

## Foundation

- Use native PHP 8.4 with Composer PSR-4 autoloading. The challenge needs one shared import core and a small API; it does not require a full-stack PHP framework.
- Use the official Vite React TypeScript scaffold. Keep the frontend in `web/` and call the PHP application over HTTP once the API exists.
- Use PHPUnit 13.5 for PHP behavior tests and Vitest for frontend tests. Add behavior tests alongside each implemented behavior.
- Keep PostgreSQL 16 as the Compose database. Require connection credentials from environment variables and expose only the web development port to the host.
- Store each enrolment row in one table keyed by email and course code. The input is row-oriented, includes no separate person or course attributes, and file-level role conflicts make one role per email-course pair the useful persisted shape.
- Keep names and `source_updated_at` on the enrolment row while stale-source semantics are row-scoped. `notes` is nullable because the PDF's required input list omits it even though the sample has a notes column.
- Keep the initial SQL migration idempotent and apply migrations in filename order inside a transaction. No migration-history table is needed for the single initial migration.
- Store timestamps as PostgreSQL `TIMESTAMPTZ`; role/status and start/end order constraints protect persisted rows.

## Requirements needing a decision during implementation

- Whether records absent from a later file are removed, retained, or otherwise reconciled.
- How file-level outcomes interact with stored records and later database actions.
- HTTP routes, payloads, response/error formats, and authentication expectations.
- CLI text output, exit codes, and JSON behavior for files that cannot be fully parsed.
- `rejects.csv` columns and whether conflicts or skipped rows are included.
- Which preview filters the UI must provide.
- Ordering and serialization behavior when different imports run concurrently.
- How the source-of-truth rule interacts with preserving newer stored values.
- Whether future non-idempotent migrations need a migration-history table and incremental apply behavior.

## Record validation

- Normalize email by trimming surrounding whitespace and lowercasing before validation.
- Normalize each display name by trimming and collapsing repeated whitespace while preserving case.
- Parse local timestamps in `Pacific/Auckland`, reject ambiguous and nonexistent daylight-saving times as `bad_date`, then store the resulting instant in UTC. Accept optional fractional seconds up to microsecond precision.
- As instructed by the recruiter, a required `role` or `status` containing an unsupported value is treated as not providing a valid required field value and receives `missing_field`. This is an interpretation because the brief lists allowed values but no dedicated reason code.
- For issues covered by the brief's reason list, report the first according to this order: `missing_field`, `invalid_email`, `bad_date`, then `ends_before_start`.

## In-file classification

- Only records that pass row validation participate in file-level classification.
- Group by normalized email and exact `course_code`. If a valid group contains more than one role, mark every valid row in that group as `role_conflict_in_file`, taking precedence over stale and duplicate outcomes.
- For a group with one role, the first valid row is the candidate. A later row older than any preceding row with a newer `source_updated_at` is `stale_source`; otherwise it is `duplicate_in_file`. The first row remains the candidate.
- Read a repeatable record source twice so the classifier can identify all roles in a group without retaining full row data in memory. The source must remain unchanged between passes.

## CSV reader behavior

- Required headers are exact and may appear in any order. `notes` is optional because it appears in the sample but not in the brief's required input list; unknown headers are rejected.
- The reader rejects empty or duplicate headers, invalid quote placement, unclosed quoted fields, and rows whose field count differs from the header. The row number counts CSV data records after the header, with a quoted multiline record counted once. A UTF-8 BOM is accepted only before the first header.
- Interpret CSV input as UTF-8 text. Invalid UTF-8 and NUL bytes are rejected by the reader as file-format errors; they do not receive row-level reason codes because the challenge's reason list describes row validation outcomes.
