# Agent instructions

- Treat the Moodle Enrolment Sync challenge PDF as the source of truth for requirements. Do not invent, remove, simplify, or expand requirements.
- Follow `CONVENTIONS.md`.
- Apply Anti-Slop Engineering principles: prefer the smallest clear solution that satisfies the requirements.
- Inspect existing code and relevant project files before editing.
- Avoid unnecessary abstractions and dependencies.
- Keep import business logic in one authoritative shared core used by the CLI, HTTP API, and UI.
- Preserve the challenge's strict CLI JSON output contract.
- Write behavior-focused tests for observable requirements.
- Never weaken or remove tests to hide implementation defects.
- Never claim tests passed unless they were executed; report actual verification results and unresolved risks.
- Respect internal conventions that must not appear in documentation. Do not disclose them in generated documentation or user-facing project documentation.
- Keep commits small and focused, with one logical change per commit.
