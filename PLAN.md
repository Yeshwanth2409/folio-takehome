# Build Plan

Checklist for this exercise. Phases are sequential; each ends in a commit.

---

## Phase 0 — Setup (mostly done)

- `CLAUDE.md`, `.claude/settings.json`, `.claude/commands/test.md`, `DECISIONS.md`, `PLAN.md`
- Verify `docker compose up` still works
- **Commit:** `chore: agent setup and project conventions`

---

## Phase 1 — Migration runner

- `lib/migrate.php` exporting `run_migrations(PDO): array`
- Update `seed.php` to apply migrations after schema load, before demo inserts
- Empty `migrations/` directory ready for actual migrations
- **Test:** `schema_migrations` table exists after seeding
- **Commit:** `feat: add SQL migration runner`

---

## Phase 2 — Readable IDs

- Migration `0001_add_document_slug.sql`: `slug TEXT` + unique index
- `lib/slug.php`: `slugify()` (pure) and `unique_slug()` (DB-aware, collision suffix)
- `admin.php` generates slug, renders it in the table, shows it in the create banner
- `share.php` accepts slug or legacy integer id; `view.php` unchanged (still token-based)
- **Tests:** slugify cases, collision handling, slug-or-int lookup
- **Commit:** `feat: human-readable document slugs`

---

## Phase 3 — Scheduled publishing

- Migration `0002_add_document_publish_at.sql`: `publish_at TEXT NULL`
- `admin.php`: optional `datetime-local` input, Chicago→UTC conversion at the boundary
- `view.php`: SQL-side visibility check via computed column; placeholder page shows title only, not body
- Audit log entry includes `publish_at` when set
- **Tests:** future / past / `NULL` `publish_at` all behave correctly
- **Commit:** `feat: scheduled publishing`

---

## Phase 4 — Search by title (optional)

- `admin.php`: `?q=` GET param, `LIKE ? ESCAPE '\'` with `addcslashes` on user input
- Search box at top of Documents card, distinct empty states for "no results" vs "no docs yet"
- **Tests:** substring match, no matches, literal `%` handling
- **Commit:** `feat: search documents by title`

---

## Final verification

- Run `/test`, confirm cold restart (`docker compose down -v && docker compose up`) still works
- Skim commit log for clarity
- Update `DECISIONS.md` with anything missed during the build
- **Commit (only if there are doc updates):** `docs: finalize design decisions`

---

## Cut order if running short

1. **Drop Phase 4 (search) entirely** — it's the most independent feature and the lowest user impact.
2. **Trim Phase 3** to the visibility check only; skip the schedule-change audit details.
3. **Phases 1 and 2 are non-negotiable** — Phase 1 is foundation, Phase 2 is the highest-impact and most-ambiguous feature, which is what the README is grading hardest.
