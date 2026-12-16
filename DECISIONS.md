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

- CLI text output, exit codes, and JSON behavior for files that cannot be fully parsed.
- Ordering and serialization behavior when different imports run concurrently.
- Whether future non-idempotent migrations need a migration-history table and incremental apply behavior.

## HTTP API

- Use `POST /api/import/preview` and `POST /api/import/apply`, each accepting one multipart CSV field named `file`. No authentication contract is specified by the challenge; deployment-level access control is outside this small local API.
- Return `200 {"rows":[{"line":1,"action":"create","reason":"ok"}]}` for successful operations. Return `{"error":{"message":"..."}}` for errors, with `400` for missing/invalid upload, `413` for oversized upload, `422` for malformed CSV, `404` for unknown paths, `405` for other methods, and `500` for internal/database failures. Error messages are generic where details may expose internals.
- Cap accepted uploads at 128 MiB. Copy the PHP-managed upload into an immutable `ImportSource` snapshot, then stream decisions into a temporary response file. Publish response bytes only after Preview/Apply returns and Apply commits; discard the buffered report on any failure.
- The PHP upload temporary file remains owned by PHP. The API only removes its own `ImportSource` snapshot and report temporary file.
- The API includes a `source` object containing the original parsed CSV fields on `skip` and `conflict` rows only. This additive field lets the UI export accurate `rejects.csv` rows without implementing a second CSV parser or echoing source data for successful rows. Existing `line`, `action`, and `reason` fields remain unchanged.
- `rejects.csv` retains the input header order, then adds `line`, `action`, and `reason`. It contains `skip` and `conflict` results from the latest Preview or successful Apply.

## Web UI

- Use the Moodle orange from the challenge brief for the primary action, with warm neutral surfaces to keep attention on the row decisions. Use system fonts and no remote visual assets so the screen works without third-party asset requests.
- Show up to 100 result rows per page. Summary counts and filters use the complete API response while keeping the DOM bounded for large imports.
- Write rejects one CSV record at a time through the browser file picker where supported. Use a Blob download fallback for browsers without the File System Access API.
- Vite proxies `/api` to `http://localhost:8000` for local development. Docker Compose sets the target to the `api` service name on the Compose network.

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

## Import action and reason mapping

- **Explicit challenge requirements:** Every row has an action and a reason. `ok` means a valid row is created. `role_conflict_in_file` is reserved for different roles among rows with the same email and course in one file. Use only the actions and reason codes listed in the challenge.
- **Recruiter guidance:** Where no reason code precisely fits, choose the closest listed code and document the interpretation. Do not add reason codes.
- **Candidate interpretation:** Use `ok` for valid database updates and unchanged rows as the nearest available reason. This extends the literal create-only definition of `ok`; it is an interpretation, not an explicit challenge definition.
- Map database outcomes as follows: `create / ok`, `update / ok`, `unchanged / ok`, and older incoming data as `skip / stale_source`. Map invalid rows to `skip` with their applicable listed validation reason. In-file duplicates remain `skip / duplicate_in_file`; differing roles within one file remain `conflict / role_conflict_in_file`.
- Compare incoming `source_updated_at` with the stored row's timestamp. If incoming is older, skip it as `stale_source`. If timestamps are equal and persisted enrolment fields match, return `unchanged / ok`. If timestamps are equal and fields differ, apply the incoming values as `update / ok`. If incoming is newer, apply it as `update / ok`, including when enrolment fields are otherwise identical, so the stored `source_updated_at` advances. A valid role change is an update whenever incoming `source_updated_at` is not older than the stored timestamp.
- For timestamp comparisons, persisted enrolment fields are the stored enrolment values other than `source_updated_at`; the email/course pair identifies the row. The timestamp is compared separately as the source version.
- Never use `role_conflict_in_file` for database comparisons or role changes against an existing stored row. That code applies only to conflicts within one input file.
- Treat each file as authoritative for rows it contains, subject to the stale-source rule above. Retain stored enrolments absent from a later file; do not infer deletion or reconciliation from absence without an explicit challenge requirement.
- **Candidate assumption for optional `notes`:** If the CSV has no `notes` column, preserve notes on an existing enrolment and store `NULL` for a new enrolment. If the column is present with text, store that text; if present but empty, store `NULL` to clear existing notes. The challenge does not specify how omitted optional notes affect an existing row.

## CSV reader behavior

- Required headers are exact and may appear in any order. `notes` is optional because it appears in the sample but not in the brief's required input list; unknown headers are rejected.
- The reader rejects empty or duplicate headers, invalid quote placement, unclosed quoted fields, and rows whose field count differs from the header. The row number counts CSV data records after the header, with a quoted multiline record counted once. A UTF-8 BOM is accepted only before the first header.
- Interpret CSV input as UTF-8 text. Invalid UTF-8 and NUL bytes are rejected by the reader as file-format errors; they do not receive row-level reason codes because the challenge's reason list describes row validation outcomes.
