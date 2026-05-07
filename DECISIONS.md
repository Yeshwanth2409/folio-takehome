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

---

## D3 — Scheduled publishing: UTC storage, Chicago I/O, SQL-side visibility

**Decision.** New nullable column `documents.publish_at` (TEXT). NULL means
"visible immediately"; a non-NULL value is a UTC timestamp in
`YYYY-MM-DD HH:MM:SS` format, matching the schema's existing `datetime('now')`
convention. Visibility is decided in SQL via
`publish_at IS NULL OR publish_at <= datetime('now')` so all timestamp
comparisons happen in the same UTC namespace.

**Why UTC storage.** Per CLAUDE.md, the schema's `created_at` uses
`datetime('now')` (UTC); mixing `date('Y-m-d H:i:s')` (which respects PHP's
`America/Chicago` default) would produce stored values in two zones. UTC
keeps the database self-consistent regardless of where comparisons happen;
the Chicago wall-clock view is purely a presentation concern.

**Why Chicago wall-clock for I/O.** The HTML `<input type="datetime-local">`
returns a naked `YYYY-MM-DDTHH:MM` string with no timezone; users typing into
that field in Folio's product surface think in Central time (per
`bootstrap.php`'s default tz). Treating the string as Chicago wall-clock and
converting to UTC at the boundary matches the user's mental model without
storing anything ambiguous. `DateTime::createFromFormat('Y-m-d\TH:i', $val,
new DateTimeZone('America/Chicago'))` is used explicitly — `strtotime()` is
forbidden because its zone behavior depends on the PHP default and silently
produces wrong values when defaults change.

**Why SQL-side visibility.** Computing visibility in PHP would require a
second timezone conversion at request time and a third place where the
comparison rules live. SQL-side keeps the rule in one place, identical to
how `datetime('now')` is used elsewhere.

**Audit-log entry choice.** `publish_at` is folded into the existing
`audit_log('create', 'document', ...)` entry's `details` JSON when set —
it's a property of creation, not a separate event. The stored UTC string is
what's logged (not the Chicago display string), keeping the audit trail in
one timezone end-to-end. A standalone `schedule-change` audit entry would
be appropriate when document editing lands; that work is out of scope for
this build, and the README's "scheduling changes should be logged"
requirement is satisfied because scheduling only happens at creation time
today. Forward-pointing note: when edit lands, `schedule-change` should be
its own audit entry on the document, not folded into a generic `update`
event, because the recipient-visibility blast radius of a schedule change
is materially different from a body-text edit.

**Past-dated input.** Allowed and means "visible now." Validation only
catches empty (→ NULL) and unparseable input (→ form error). No "in the
future" check — backdating to satisfy a "this was intended to be live as
of …" record-keeping use case is reasonable.

**Recipient placeholder content.** Title and `recipient_email` are shown;
body is withheld. Specifically does NOT show *when* the document will
become available — exposing `publish_at` to anyone holding the token is a
small but unnecessary privacy leak. Recipient sees "isn't available yet,
please check back later" and nothing more.

---

## D4 — Title search: LIKE substring with escaped metacharacters

**Decision.** A `?q=` GET param on `admin.php` filters the documents list
by title using `LIKE '%' || ? || '%' ESCAPE '\'`, with
`addcslashes($q, '\\%_')` neutralizing LIKE metacharacters in the user
input. Empty/missing `q` builds no WHERE clause at all. Search is
**title only** — body content is not searched.

**Why title only.** Body search has fundamentally different UX
implications: long multi-paragraph content needs snippet generation and
hit highlighting to be useful, and `LIKE '%term%'` over body text would
surface documents without any indication of *where* the match lives. The
right tool for body search is SQLite FTS5, which has its own DDL and
ranking semantics — out of scope for a 3-hour exercise. Title-only matches
the "share by name" framing in the README.

**Why LIKE rather than FTS5.** SQLite FTS5 would be the right call for a
real product, but it requires a separate virtual table, sync triggers
from the canonical `documents` table, tokenizer choices (unicode61,
porter, trigram), and ranking strategy decisions. For a small admin
search box on a fixed table whose row count is bounded by staff
productivity (not user-generated content), `LIKE` is adequate and ships
in one query. If the product scales to body search or to thousands of
documents, FTS5 is the upgrade path.

**Why `addcslashes` for escaping.** It's the standard PHP idiom for LIKE
metacharacter escaping and handles backslash, `%`, and `_` uniformly.
Alternatives — `str_replace` chains or regex substitution — either miss
edge cases (forgetting one of the three chars) or introduce more failure
surface. The `ESCAPE '\'` clause tells SQLite to treat backslash as the
escape character, matching the PHP-side escape produced by `addcslashes`.

**Why no WHERE clause when q is empty.** `WHERE title LIKE '%%'` would
match everything anyway, but it's still a query the planner has to
evaluate and a parameter it has to bind. More importantly, it makes the
SQL noisier for no behavioral gain. Building the WHERE conditionally
keeps the empty-q query identical to the pre-Phase-4 listing query.

**Empty states.** Three branches:

1. q is set, no matches → `No documents match "<q>".`
2. q is empty AND no documents exist → existing `No documents yet.`
3. otherwise → render the table.

The distinction between (1) and (2) is important UX: "no matches" implies
the user should refine the query; "no documents yet" implies they should
create one. Conflating them under a generic "empty" message would be
unhelpful.

**No highlighting.** Match terms are not visually highlighted in the
results. Highlighting requires either client-side JS (out of step with
the rest of this app, which has no JS) or server-side `<mark>` injection
with careful HTML-escape interleaving. Out of scope.
