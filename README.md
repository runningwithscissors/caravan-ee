# Caravan for ExpressionEngine

The ExpressionEngine half of Caravan, a WordPress → ExpressionEngine migration tool. Caravan
for WordPress (a plugin) exports a site as a bundle; this ExpressionEngine 7.5 add-on imports
that bundle (format 1.0) as channels, fields, categories, members, files and entries.

The bundle is the only contract between the two halves. The WordPress plugin records facts;
this add-on makes every mapping decision, and writes them into an editable **plan** first so a
migration can be reviewed before anything is imported. Bundle format: `docs/FORMAT.md` in the
WordPress plugin.

Requires ExpressionEngine 7.5+, PHP 8.1+. No Composer dependencies.

## Control panel

**Add-ons → Caravan** (Super Admins): *Imports* (every job, with Resume / Report), *New import*
(upload a bundle or name one on the server, plus the WordPress uploads folder), *Plan review*
(tables, the common edits, plan JSON download/upload, dry run), *Run* (the browser drives the
import in 10-second slices with live progress; close the tab and the job pauses — resume it here
or with `caravan:resume`), *Report* (report and downloads), *Redirects* and *Undo*.

## Redirects

With redirects on in the plan, every final WordPress URL (and old slug) whose path changes gets a
301 to the entry's new URL. New URLs come from MetaCraft's channel URL pattern when MetaCraft has
one, otherwise from the plan's `url_pattern` (defaults reproduce the WordPress URLs, so a site
that keeps them needs no redirects). Caravan serves them itself (`ext.caravan.php`,
`core_template_route` at priority 5, before Structure); `$config['caravan_redirects'] = 'n'`
switches serving off. Every import also writes `redirects.nginx.conf` and `redirects.htaccess`,
and the Redirects screen downloads the site's full set, so they can move into the web server
config and Caravan can be uninstalled.

## SEO

With MetaCraft installed, per-entry Yoast / Rank Math values go into MetaCraft through its own
repository: resolved title (exact), description, robots, canonical (when it is not the entry's own
URL), Open Graph / Twitter text and the social image. `fill-empty` (default) never overwrites values
already in MetaCraft; `overwrite` replaces the ones Caravan manages.

## Usage

```sh
php system/ee/eecli.php caravan:plan   bundle.zip                    # verify + write bundle.caravan-plan.json
php system/ee/eecli.php caravan:import bundle.zip --media-from=/path/to/wp-content/uploads
php system/ee/eecli.php caravan:import bundle.zip --dry-run          # validate every record, write nothing
php system/ee/eecli.php caravan:status [<job_id>]
php system/ee/eecli.php caravan:resume <job_id> [--slice=<seconds>]  # continue an interrupted import
php system/ee/eecli.php caravan:undo   [--source=<site>] [--force]   # remove everything Caravan created
```

`caravan:import` options: `--plan=<file>`, `--media-from=<dir>` (a copy of the WordPress uploads
folder readable from this server), `--batch-size=100`, `--only=structure|members|categories|media|entries`,
`--dry-run`, `--debug` (memory per batch, stack traces).

Each run writes `report.md`, `report.json` and `redirects.csv` (old URL → channel, URL title,
entry ID) to `system/user/cache/caravan/jobs/<job_id>/`.

## What the default plan does

| WordPress | ExpressionEngine |
|---|---|
| Post type | Channel (same short name), with a `{channel}_wordpress` field group: body (`rte`, rendered HTML with media URLs rewritten), `wp_raw` (hidden textarea with the original block/shortcode source), excerpt, featured image, parent (hierarchical types) — each only when the bundle has data for it |
| Taxonomy | Category group (hierarchy kept) |
| ACF / SCF field group | Field group with the same title |
| ACF field types | see `Plan/FieldTypeMap.php`: groups and links flatten into fields, repeaters become Grid, flexible content becomes Fluid with one field group per layout, galleries become File Grid; anything EE cannot nest is kept as JSON and reported |
| Post types that are not content | Not public in WordPress (plugin data), or a page-builder template library (Elementor, Beaver Builder, Divi, Oxygen, Bricks, Brizy): channel switched off, with the reason in `import_note`; their taxonomies are skipped with them |
| Status | publish/future → `open`; draft, pending, private → statuses of the same name (created if missing) |
| Password-protected entries | `closed` (EE has no per-entry password); set `password_protected.status` to `open` to publish them |
| Page-builder content | `content.builder_html`: `clean` (default) turns it into plain HTML (see below); `keep` imports the builder's HTML as rendered. Either way the exported HTML is kept in a hidden `{channel}_builder_html` field |
| Links to the old site | `content.links`: `rewrite` (default) points links to imported entries at their new URLs (site-relative, query and fragment kept); the rest are listed in the report with the reason |
| Forms | Listed in the report ("Forms to rebuild"): a WordPress form cannot submit after the move. `content.forms`: `keep` (default) or `remove` |
| SEO without an SEO plugin value | `seo.fallbacks` (default: the sources present, e.g. `hostinger`): another plugin's per-entry title and description are used where the SEO plugin stored none for the entry. Never its robots/noindex settings |
| Users | `match-or-assign` (default): match members by email, else assign to a fallback member. `match-or-create`: create members with an unusable random password and no email |
| Media | Copied from `--media-from` into a new upload destination, keeping year/month subfolders; sha256 verified |

**Page-builder content.** Builders wrap every heading and paragraph in layers of elements only
their own CSS and JavaScript understand (on a real Elementor page: 80 divs, 425 attributes for
1,100 characters of text). `Import/BuilderHtml.php` removes `data-*` attributes, the builder's
class names, decorative icons, scripts and layout-only inline styles, unwraps wrappers left with no
attributes (anything with an `id`, `class`, `role` or `aria-*` stays), and wraps loose inline
content in paragraphs. Text, headings, lists, tables, images, links, embeds and forms are never
changed (the acceptance suite checks this on real pages). That Elementor page becomes 4 divs and
17 attributes. The import report shows the before/after size.

**Names.** EE requires channel titles, category group names and field group names to be unique;
WordPress labels need not be ("Categories" is the label of most hierarchical taxonomies, and a
custom post type can be labelled "Posts"). A label that is taken falls back to the slug made
readable ("Project Category"), then a number. An existing EE category group or channel with the
chosen name is reused (each only once); objects an earlier import created keep their names, so
planning again is stable. The plan is checked for clashes, and the site too, before anything is
written.

Every default can be changed in the plan file before importing. Comments, menus, attachment
pages and image alt text are not imported by this release (see `not_mapped` in the plan and the
report).

## How it works

- **Identity map** (`exp_caravan_ids`): every object Caravan creates or reuses is recorded against
  its WordPress ID. Imports are upserts, so re-running updates in place and never duplicates.
  Objects Caravan only reused (matched members, existing statuses) are never deleted by undo.
- **Jobs** (`exp_caravan_jobs`): phases run in batches from a committed NDJSON byte offset. Each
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
bash system/user/addons/caravan/tests/acceptance-ddev.sh     # ~2 minutes, PASS/FAIL with evidence
```

The acceptance run undoes any previous import, then covers the bundle gate, the plan,
structure, a full import with field-level spot checks, content rewriting, members, idempotency,
crash + resume (via `CARAVAN_DEBUG_DIE_AFTER_RECORDS`, a constant or environment variable),
locking, the report, undo, memory (with `import-bundles/big-2000.zip` when present) and
install/uninstall (Caravan's tables are saved first and restored, verified).

## Security notes

- The control panel is for Super Admins only; every page and AJAX action checks it, and EE
  validates the CSRF token on every POST.
- Server paths (bundles, the WordPress uploads copy) must resolve inside an allowed root: the
  site root and Caravan's cache folder by default, or `$config['caravan_import_paths']`.
- Caravan keeps job files (plans, reports, redirect exports) and extracted bundles under
  `system/user/cache/caravan/`, with deny-all `.htaccess` files and random directory names.
  **On nginx, deny `/system` in the server config** (ExpressionEngine's own recommendation):
  nginx ignores `.htaccess`, and an extracted bundle exported without `--no-pii` contains user
  emails.

  ```nginx
  location ^~ /system/ { return 404; }
  ```

  On DDEV, put it in `.ddev/nginx/block-system.conf` and run `ddev restart`.
