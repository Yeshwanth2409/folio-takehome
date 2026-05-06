# Design Decisions

Running log of design calls made during this build. Each entry records the
decision, the alternatives considered, and the reasoning. The goal is to make
non-obvious tradeoffs reviewable — if a choice could reasonably have gone the
other way, the *why* lives here, not buried in commit messages.

New entries get appended at the bottom, numbered `D<n>`.

---

## D1 — Migration system: ordered SQL files, no rollback

**Decision.** Plain SQL files in `migrations/` named `NNNN_<slug>.sql`, applied
in lexical order, tracked in `schema_migrations(version TEXT PRIMARY KEY,
applied_at TEXT)`. No down-migrations.

**Alternatives considered.**

- A PHP-based runner with up/down callbacks (Laravel-style).
- A library like Phinx or Doctrine Migrations.

**Why.** The "no Composer dependencies" non-goal rules out libraries.
Up/down migrations are over-engineered for a 3-hour exercise where the dev DB
resets on every container start anyway. A small runner that reads `*.sql`
files and inserts version rows is sufficient.

---

## D2 — Readable IDs: kebab slugs on documents, tokens unchanged on shares

**Decision.** Each document gets a unique `slug` column (lowercase
kebab-case, charset `[a-z0-9-]`). Slugs identify documents in admin and
share-creation URLs (`/share.php?doc=welcome-packet`). Recipient share
links (`/view.php?token=<hex>`) are **unchanged** — they still use the
opaque hex token, not the slug.

**Format.** `slugify($title)`: lowercase the title, replace any run of
non-`[a-z0-9]` characters with a single hyphen, trim leading/trailing
hyphens. The single regex `[^a-z0-9]+` collapses spaces, underscores,
punctuation, diacritics, and pre-existing hyphens uniformly.

**Collisions.** First attempt is the bare slug; subsequent attempts
append `-2`, `-3`, …, `-100`. After 100 collisions, append a 6-char
hex suffix from `random_token(3)`.

**Empty / non-ASCII fallback.** If `slugify` returns `''` (e.g. an
emoji- or CJK-only title), use a 6-char hex suffix as the slug base.
A document never lands without a slug.

**Slug-vs-token boundary.** The README explicitly leaves open whether
slugs replace tokens or complement them. Replacing tokens with slugs
would make recipient links guessable — anyone could enumerate
`/view.php?slug=welcome-packet` regardless of intended recipient.
Keeping tokens on the recipient surface preserves the existing
unguessability; slugs are an *internal* identifier (admin and
share-creation URLs only). Trade-off: bookmarked recipient URLs stay
in the hex form, which is a wash for end users.

**Slug immutability.** Once a doc has a slug, that slug never changes.
Title editing isn't a feature in this build; this rule is forward-looking
so future title-edit work doesn't accidentally break existing admin URLs.

**Concurrency on insert.** `unique_slug()` does a SELECT-then-INSERT,
so two concurrent inserts can pick the same `-N` candidate. `admin.php`
guards the INSERT with a single retry on `PDOException` where SQLSTATE
`'23000'` AND the message contains `'documents.slug'`. This is a rare
race; SQLSTATE-plus-substring is the standard PHP guard for SQLite
UNIQUE violations. On a second failure or a SQLite message format
change, the original `PDOException` bubbles — louder failure beats
silent miss.

**Schema nullability.** `slug` is nullable in the schema because
SQLite's `ALTER TABLE ADD COLUMN NOT NULL` requires a sensible DEFAULT
and we don't have one. In practice no row lands with NULL slug:
`seed.php` populates the slug for the only seeded row, and `admin.php`
is the only insert path. The unique index permits multiple NULLs
anyway, so even a stray NULL row wouldn't violate.

**Backfill.** None needed. `seed.php` drops and recreates `db.sqlite`
on every container start, so the slug-aware INSERT in `seed.php` *is*
the backfill. If we ever moved to a persistent dev DB, a one-line
`UPDATE documents SET slug = ... WHERE slug IS NULL` follow-up
migration would suffice — but we're not there.
