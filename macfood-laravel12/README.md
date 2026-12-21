# MacFood (Laravel 12)

MacFood is a portal of historical recipes: modern legacy recipes (`recipes`)
and transcribed historical sources (`archive_recipes`). Laravel 12, PHP 8.3,
Blade, Tailwind 4, Vite 7; MariaDB 10.11 in production, SQLite for tests.

Nothing is public by default. A record is shown, listed, searched, put in the
sitemap or given structured data only when the publication gate
(`App\Support\Publication\PublicationGate`) allows it for that channel. The
gate fails closed: any missing piece of data or any failed check refuses.

## Publication rules (summary)

A record is visible in a channel only if **all** of these hold:

1. it is not a demonstration record (archive records: see *Demo block*);
2. its editorial status is `published`;
3. its integrity status is `ok`;
4. it has a cleared bibliographic source and current rights assessments
   (US and EU) made by a person;
5. a person granted a publication permission that covers that channel
   (`web_page`, `listing`, `search`, `sitemap`, `structured_data`).

`rights_group` and other import values never grant anything. The gate is
written twice — `evaluate()` in PHP and `applyVisibility()` in SQL — and the
tests check both give the same answer.

### Demo block

The 196 demonstration archive records must never be published. They are
listed in a blocklist file (`database/data/publication_blocklist.json`,
format `macfood-publication-blocklist/v1`) whose SHA-256 is pinned in
`config/macfood.php`. Until an approved list is pinned, the blocklist is
*unavailable* and **every** archive record is refused
(`demo_blocklist_unavailable`). A missing list is never read as permission.

### Editorial chain

Every step is a person's decision, given with `--by` and `--reason`, asked to
confirm (or `--yes`), and can be tried with `--dry-run`:

```text
rights:assess  →  publication:grant  →  integrity:check --write  →  editorial:publish
```

- Saving a model never stores `published`: a save of a published record (or
  of any status other than `draft`, `in_review`, `withdrawn`) stores `draft`.
  Only `editorial:publish` sets `published`, and only if the gate would then
  allow the record; it records `published_at` and a row in the append-only
  `editorial_decisions` journal. `editorial:withdraw` takes it back down.
- Saving a model never stores integrity `ok`; changing a content field resets
  it to `unchecked`. Only `integrity:check --write` marks records `ok` or
  `failed`, by comparing them field by field with the audited source
  (the pilot archive ZIP with its pinned SHA-256, or the legacy SQL dump with
  the SHA-256 given on the command line). Without `--write` it only reports.
- No command publishes real recipes automatically.

## Production minimum

- Custom 404, 500 and 503 pages (`noindex`, no error details).
- Security headers and a Content-Security-Policy on every response
  (`App\Http\Middleware\SecurityHeaders`); no third-party scripts. Ads stay
  off (`macfood.adsense_allowed = false`) until separately approved.
- No CDN: styles and scripts come from the Vite build only.
- Contact messages are pruned 90 days after receipt
  (`model:prune`, scheduled daily; needs the scheduler to run in production).
- Empty categories and cuisines are `noindex` and left out of the sitemap.
- `/sitemap.xml` is an index of `/sitemap-pages.xml`,
  `/sitemap-recipes-{n}.xml` and `/sitemap-archive-{n}.xml`; only records the
  gate allows in the `sitemap` channel are listed. `lastmod` is the record's
  last change; `datePublished` in structured data is the editorial
  publication date (`published_at`), never the import date.

## Development

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Configure your own database in `.env` before running any migration.

`composer setup` installs the dependencies, copies `.env.example` to `.env`
if `.env` is missing, and writes a new `APP_KEY` only when `.env` has exactly
one `APP_KEY` line and it is empty; an existing key is never overwritten. It
does **not** run database migrations. After `composer setup`, check
`DB_CONNECTION` and `DB_DATABASE` in `.env` and run the migrations yourself:

```bash
php artisan migrate
```

## Tests

```bash
composer test
```

This runs `vendor/bin/phpunit --do-not-cache-result`. By default
(`phpunit.xml`) the suite uses an in-memory SQLite database, an array cache
and session, a null log channel, and its own empty temporary folder for each
run (`tests/bootstrap.php`); every test fails if it leaves a file in that
folder. One test is skipped on SQLite: the exact-word FULLTEXT search, which
needs MariaDB.

To run on MariaDB, point the suite at a **separate, disposable** test database
through environment variables (never at a working database: the tests wipe
it) and forbid skips. The run refuses to start when a database chosen this way
does not contain `test` in its name, and it never reads a cached
configuration (`config:cache`), so `.env` cannot redirect it:

```bash
DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_DATABASE=<test-db> DB_USERNAME=<user> DB_PASSWORD=<password> vendor/bin/phpunit --do-not-cache-result --fail-on-skipped
```

Continuous integration (`.github/workflows/macfood-tests.yml` at the
repository root) runs both: SQLite, and MariaDB 10.11 in a throwaway service
container with migrations up, down and up again and `--fail-on-skipped`.

Code style: `vendor/bin/pint --test <files>`.
