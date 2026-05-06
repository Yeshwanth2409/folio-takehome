# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project context

Folio is a take-home exercise: a small PHP/SQLite document-sharing app that needs to be extended with three customer-requested features described in `README.md`:

1. **Scheduled publishing** — staff schedule a document to become visible at a future time; share links before that time show "not yet available".
2. **Human-readable document IDs** — replace/complement opaque integer IDs and hex share tokens with short readable IDs (e.g. `welcome-2026`, `FOLIO-7QX4`). URL structure is the implementer's call.
3. **Share by name** — search documents by title from the admin page. The flavor of search (exact / prefix / fuzzy) is the implementer's call.

The spec is intentionally fuzzy. When something is unspecified (URL shape, whether readable IDs replace tokens, how features interact), surface the tradeoffs rather than picking silently.

## Common commands

```bash
# Start the app (rebuilds db.sqlite from seed.php every run, serves on :8000)
docker compose up

# Run the test suite (re-seeds the DB first — see tests/test.php)
docker compose exec app php tests/test.php

# Re-seed the DB without restarting the container
docker compose exec app php seed.php
```

There is no lint/format step and no package manager — pure PHP 8.3 with `pdo_sqlite`. The container mounts the repo, so host edits are picked up on browser refresh.

## Architecture

Three flat PHP entry points under `public/`, served by `php -S` with `public/` as the doc root:

- `admin.php` — staff page: list documents and create new ones (POST). Acts as the home page (`index.php` redirects here).
- `share.php?doc=<id>` — generate a share link for a document; POST creates a row in `shares` with a fresh `random_token()`.
- `view.php?token=<hex>` — recipient page; resolves the share token to a document and renders body. 404s on unknown tokens.

Shared helpers in `lib/`:

- `lib/bootstrap.php` — singleton `db()` PDO (`PRAGMA foreign_keys = ON`, exception mode, assoc fetch); `current_staff()` (hardcoded to staff id 1 — there is no auth); `audit_log($action, $entity_type, $entity_id, $details)`; `random_token()`; `h()` for HTML escaping. Default timezone is `America/Chicago` and matters for any datetime work.
- `lib/layout.php` — `render_header()`/`render_footer()` only; no templating engine.

Schema lives in `schema.sql` (tables: `staff`, `documents`, `shares`, `audit_log`). It is applied once by `seed.php`, which **deletes and recreates `db.sqlite` on every run** (and on every `docker compose up`). Anything you want persisted across runs goes in seed data, not the live DB.

## Conventions specific to this exercise

- **Schema changes go in migration files you add to the repo, not by editing `schema.sql` directly.** There is no migration system yet — designing one (file naming, ordering, how `seed.php` runs them) is part of the exercise. Explain the choice in code/commits.
- **Audit-log every state change.** `audit_log()` is the canonical pattern; document creation, scheduling changes, and share generation must all log. Existing examples are in `admin.php` (`create / document`) and `share.php` (`create / share`).
- **Each new feature needs at least one test.** Tests live in `tests/test.php` using the in-file `test()` / `assert_true()` helpers; they re-seed the DB at the top of the run, so they share state with development. New tests append to that file.
- **`docker compose up` from a fresh clone must keep working** — don't introduce setup steps that aren't captured in the Dockerfile/compose file/seed script.
- HTML output goes through `h()` for escaping; SQL through prepared statements (see existing call sites). Don't introduce a framework or ORM — match the existing flat style.

## Things to know before changing code

- `current_staff()` always returns staff id 1. There is no login. Any new "who did this" logic should use the same function rather than inventing auth.
- `db.sqlite` is in `.gitignore` and is destroyed on every container start; do not rely on it for fixtures.
- The seeded sample share URL is printed by `seed.php` on every run — useful for manual testing of `view.php`.
- The README explicitly calls out tradeoffs that should be discussed (link permanence vs guessability for readable IDs, how the three features interact). When implementing, leave breadcrumbs (commit messages, code comments where the *why* is non-obvious) that a reviewer can follow.

## Design rules from initial code review

These came out of reading the existing code before starting to build:

- **Timezone consistency:** every timestamp the app writes or compares uses the same convention. The schema's existing `DEFAULT (datetime('now'))` writes UTC; `bootstrap.php` sets PHP's default to `America/Chicago`. Don't mix. New columns and comparisons use UTC at storage and convert at the input/display boundary if needed. Don't introduce `date('Y-m-d H:i:s')` for storage — use SQL's `datetime('now')` or a UTC `DateTime` conversion.
- **Audit-log details priority:** `staff_id` is meaningless because `current_staff()` is hardcoded to id 1. The `details` JSON blob is the only field doing real work in the audit trail. New audit entries should pack actionable context into `details` (slug chosen, `publish_at` set, search query, etc.), not just minimal `{"title": "..."}`.
- **Cosmetic-vs-real claims:** the existing `share.php` template advertises a "one-time link" but `view.php` has no token consumption. Don't add similar mismatches in new features. If the UI promises something, the code must do it.
- **Audit coverage gap:** `view.php` doesn't audit-log share access, despite the README's "share actions should be logged" requirement. The new features don't fix this gap (out of scope) but I'm aware of it.

## How to talk to me

- Default to writing the smallest change that ships the feature. Iterate.
- Before writing code for a multi-file change, give me a 6–10 line plan: files to touch, function signatures, key decisions to flag. Wait for "go" before coding.
- When you make a design call I haven't locked (URL shape, error message wording, defaults), record it in `DECISIONS.md` with alternatives considered.
- Before claiming a feature done, run `/test` and confirm it passes.
- If a request would conflict with conventions in this file, push back. I'd rather hear pushback than ship a contradiction.

## Non-goals

- Not adding Composer or any PHP dependencies. Vanilla PHP only.
- Not adding a JavaScript build step or framework.
- Not changing the auth model. `current_staff()` stays hardcoded.
- Not adding email sending, password protection on shares, or share expiration.
- Not building admin UI for editing or deleting existing documents.
- Not refactoring existing code beyond what new features require.
