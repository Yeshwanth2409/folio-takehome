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
