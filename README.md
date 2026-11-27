# Corral

ExpressionEngine 7.5 add-on that imports **Caravan** bundles: WordPress sites exported by the
Caravan plugin (bundle format 1.0) become channels, fields, categories, members, files and
entries in ExpressionEngine.

The bundle is the only contract between the two. Caravan records facts; Corral makes every
mapping decision, and writes them into an editable **plan** first so a migration can be
reviewed before anything is imported. Bundle format: Caravan's `docs/FORMAT.md`.

Requires ExpressionEngine 7.5+, PHP 8.1+. No Composer dependencies.

## Usage

```sh
php system/ee/eecli.php corral:plan   bundle.zip                    # verify + write bundle.corral-plan.json
php system/ee/eecli.php corral:import bundle.zip --media-from=/path/to/wp-content/uploads
php system/ee/eecli.php corral:import bundle.zip --dry-run          # validate every record, write nothing
php system/ee/eecli.php corral:status [<job_id>]
php system/ee/eecli.php corral:resume <job_id>                      # continue an interrupted import
php system/ee/eecli.php corral:undo   [--source=<site>] [--force]   # remove everything Corral created
```

`corral:import` options: `--plan=<file>`, `--media-from=<dir>` (a copy of the WordPress uploads
folder readable from this server), `--batch-size=100`, `--only=structure|members|categories|media|entries`,
`--dry-run`, `--debug` (memory per batch, stack traces).

Each run writes `report.md`, `report.json` and `redirects.csv` (old URL → channel, URL title,
entry ID) to `system/user/cache/corral/jobs/<job_id>/`.

## What the default plan does

| WordPress | ExpressionEngine |
|---|---|
| Post type | Channel (same short name), with a `{channel}_wordpress` field group: body (`rte`, rendered HTML with media URLs rewritten), `wp_raw` (hidden textarea with the original block/shortcode source), excerpt, featured image, parent (hierarchical types) — each only when the bundle has data for it |
| Taxonomy | Category group (hierarchy kept) |
| ACF / SCF field group | Field group with the same title |
| ACF field types | see `Plan/FieldTypeMap.php`: groups and links flatten into fields, repeaters become Grid, flexible content becomes Fluid with one field group per layout, galleries become File Grid; anything EE cannot nest is kept as JSON and reported |
| Status | publish/future → `open`; draft, pending, private → statuses of the same name (created if missing) |
| Users | `match-or-assign` (default): match members by email, else assign to a fallback member. `match-or-create`: create members with an unusable random password and no email |
| Media | Copied from `--media-from` into a new upload destination, keeping year/month subfolders; sha256 verified |

Every default can be changed in the plan file before importing. SEO values, comments, menus,
page-builder conversion and redirects are not imported by this release (see `not_mapped` in the
plan and the report).

## How it works

- **Identity map** (`exp_corral_ids`): every object Corral creates or reuses is recorded against
  its WordPress ID. Imports are upserts, so re-running updates in place and never duplicates.
  Objects Corral only reused (matched members, existing statuses) are never deleted by undo.
- **Jobs** (`exp_corral_jobs`): phases run in batches from a committed NDJSON byte offset. Each
  record and its identity row are one DB transaction, so a killed import resumes cleanly.
- **Structure** cannot be transactional (field creation is DDL), so it is idempotent instead and
  adopts objects an interrupted run created. Shepherd's EE schema findings were the guide
  (`make()` with a full settings array, Grid columns via `Grid_lib`, table-cache flushes).
- **Entries** import in two passes: values first, then relationships and parents once every
  entry has an EE ID.
- **Lock**: a MySQL advisory lock (released when the connection closes, never stale).
- Media URLs in content become `{file:ID:url}` tags, which EE expands on output, so imported
  content survives moving between environments.

## Development

Fixtures and how to rebuild them: `tests/fixtures/README.md`.

```sh
bash system/user/addons/corral/tests/acceptance-ddev.sh     # ~2 minutes, PASS/FAIL with evidence
```

The acceptance run undoes any previous import, then covers the bundle gate, the plan,
structure, a full import with field-level spot checks, content rewriting, members, idempotency,
crash + resume (via `CORRAL_DEBUG_DIE_AFTER_RECORDS`, a constant or environment variable),
locking, the report, undo, memory (with `import-bundles/big-2000.zip` when present) and
install/uninstall (Corral's tables are saved first and restored, verified).

## Known issues

- **PHP 8.3.23 (aarch64) segfaults** while resuming an interrupted import of the fixture bundle
  (exit 139, inside the save of a very large rendered post). The same resume completes every time
  on PHP 8.2.28 and 8.4.10, and on 8.3.23 with an unlimited stack (`ulimit -s unlimited`), so it is
  an engine problem, not Corral's or ExpressionEngine's. The DDEV test site runs PHP 8.4. If a
  production server on 8.3 crashes the same way, update PHP or run the import with a larger stack.
