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

Redirects the WordPress site kept in the Redirection plugin (bundle 1.2) are imported too,
`redirects.plugin.import` (on by default, whatever `redirects.enabled` says, because they were
live on the old site): plain ones keep their own status code and point at the target's new
address; patterns and conditional rules are listed in the report.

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
| Post type | Channel (same short name), with a `{channel}_wordpress` field group: body (`rte`, rendered HTML with media URLs rewritten; `mason` when Mason is installed, see below), `wp_raw` (hidden textarea with the original block/shortcode source), excerpt, featured image, parent (hierarchical types) — each only when the bundle has data for it |
| Taxonomy | Category group (hierarchy kept). A term's image (bundle 1.2 from WordPress 0.6.0: WooCommerce product category thumbnails) becomes the category's own image, `{category_image}`; a term without one leaves an image set in EE as it is |
| ACF / SCF field group | Field group with the same title |
| ACF field types | see `Plan/FieldTypeMap.php`: groups and links flatten into fields, repeaters become Grid, flexible content becomes Fluid with one field group per layout (or Mason with a brick per layout), galleries become File Grid; anything EE cannot nest is kept as JSON and reported |
| Post types that are not content | Not public in WordPress (plugin data), or a page-builder template library (Elementor, Beaver Builder, Divi, Oxygen, Bricks, Brizy): channel switched off, with the reason in `import_note`; their taxonomies are skipped with them |
| Status | publish/future → `open`; draft, pending, private → statuses of the same name (created if missing) |
| Password-protected entries | `closed` (EE has no per-entry password); set `password_protected.status` to `open` to publish them |
| Page-builder content | `content.builder_html`: `clean` (default) turns it into plain HTML (see below); `keep` imports the builder's HTML as rendered. Either way the exported HTML is kept in a hidden `{channel}_builder_html` field |
| Links to the old site | `content.links`: `rewrite` (default) points links to imported entries at their new URLs (site-relative, query and fragment kept); the rest are listed in the report with the reason |
| Forms | Listed in the report ("Forms to rebuild"): a WordPress form cannot submit after the move. `content.forms`: `keep` (default) or `remove` |
| Comments (bundle 1.1) | EE's Comment module (when installed): approved → open, pending → pending, spam/trash skipped. EE comments are flat, so replies become comments on the same entry |
| Pages (bundle 1.1) | Into Structure (first-party in EE 7.5) when installed: see below. `structure.enabled: false` keeps the URL patterns |
| Menus (bundle 1.1) | The main menu shapes the Structure tree; every other menu becomes an EE snippet `{caravan_menu_<name>}` with the new URLs (`menus.snippets`). Every menu is listed in the report, and `menus.json` (Report screen) has every item |
| Templates (bundle 1.1) | Starter templates in a new template group (`templates`): see below |
| Attachment pages (bundle 1.1) | Links to them point at the file; with redirects on, the old attachment URLs redirect to the files |
| Plugin data (bundle 1.2) | WooCommerce's shop, cart, checkout and account pages are left out (`skip_entries`). Polylang/WPML language taxonomies make no category group. The Events Calendar's start, end, all-day, time zone, venue, organizers and cost become fields, shown in the event's own time zone; venues and organizers are channels of their own (with no page, as in WordPress); its list answers at WordPress's `/events`. Pods fields map like ACF fields. Any other post meta key can be imported by adding a field with `"source": {"meta": "key"}` |
| Image alt text | The EE file's title, which is what EE outputs as alt text |
| SEO without an SEO plugin value | `seo.fallbacks` (default: the sources present, e.g. `hostinger`): another plugin's per-entry title and description are used where the SEO plugin stored none for the entry. Never its robots/noindex settings |
| Users | `match-or-assign` (default): match members by email, else assign to a fallback member. `match-or-create`: create members with an unusable random password and no email |
| Media | Copied from `--media-from` into a new upload destination, keeping year/month subfolders; sha256 verified |

**Mason.** With Bison Digital's Mason add-on installed, the plan puts post bodies into Mason
fields (`content.body_editor: "mason"`; the plan screen can switch back to `rte`). Each body
becomes a Mason document that editors can change block by block: paragraphs, headings, lists,
quotes, code, tables, images and inline formatting and links. Embedded videos, audio and iframes
become an **Embed (from WordPress)** brick, which Caravan creates. Images point at the imported
files by URL (site-relative when the files are served from this site), because a Mason document
cannot hold EE file tags. Some things a Mason document cannot hold: forms, scripts and SVG are
left out, and links on images are dropped. The report counts each, and the HTML as exported is
still in the hidden `{channel}_wp_raw` / `{channel}_builder_html` fields. Templates output the
body with the same `{field}` tag.

From bundle format 1.3 (Caravan for WordPress 0.6.0), which carries each entry's blocks, blocks
that are layouts or sets of things become bricks an editor can change field by field:

| WordPress block | Brick (created by Caravan) | Fields |
|---|---|---|
| Gallery | Gallery (from WordPress) | Images (Grid: image, caption), columns |
| Columns | Columns (from WordPress) | Columns (Grid: width, rich text) |
| Cover | Cover (from WordPress) | Background image, overlay colour and strength, minimum height, rich text |
| Media & Text | Media and text (from WordPress) | Image or video, side, width, rich text |
| Buttons | Buttons (from WordPress) | Buttons (Grid: link, filled or outline) |
| File | File download (from WordPress) | File, label |

Their images and files are EE file tags (a brick's file field resolves them), so they follow
the files. Groups, rows, stacks and synced patterns are unwrapped: their blocks take their place.
Everything else becomes rich text as above. Each brick's partial lays it out with inline styles
until the site styles its `caravan-*` classes. Caravan creates all seven bricks with the Mason
fields, which offer them, so editors can use them in new posts too. Undo deletes them, unless a
Mason field Caravan did not create still offers one.

ACF flexible content can go into Mason too (`content.flexible: "mason"`; the plan screen offers
it when Mason is installed and the site has flexible content, `fluid` is the default). The field
becomes a Mason field that offers one brick per layout (named after the layout, e.g.
*Sections: Text block*), and each row becomes a brick in order, its values in the brick's fields:
text, rich text, images and files (EE file tags), links, numbers, dates, choices, toggles, colours,
repeaters (as Mason Grids) and relationships (as related entries). Each brick gets a plain
partial (`caravan-layout__{field}` classes, headings as `h2`) to restyle or replace. No Fluid
field groups are made. Undo deletes the bricks with the field.

**PageCraft.** With Bison Digital's PageCraft add-on installed, a channel with page-builder
entries (Elementor, Divi, Beaver Builder…) also gets a **layout** field (`{channel}_layout`, a
PageCraft field; `content.builder_layout: "pagecraft"`, or `"none"` on the plan screen). Each
builder entry's layout goes into it as native PageCraft sections, one per section of the builder
page (its id kept, so in-page links still land); content outside any section is split at its
`h1` / `h2` headings. Text, headings, images, links and lists are editable in PageCraft. Images
keep EE file tags, and links to imported entries are rewritten. From bundle format 1.3 (Caravan
for WordPress 0.6.0), an Elementor page's layout comes from Elementor's own layout data instead:
each top-level section or container becomes a section with its background (colour, including
the site's global colours, and image, as an EE file), padding and content width, and its
columns keep their widths (`width: N%` on ContentBox columns, as PageCraft's resizer writes).
Containers stacked inside a section become rows one after another; rows nested inside a column
are flattened into it. Each widget's own HTML is cleaned as a page-builder page is. Other
builders, and older bundles, keep the sections-only import. The body is still imported, for search and listings. The starter
templates show the layout when an entry has one and the body otherwise
(`{if page_layout}{page_layout}{if:else}{page_body}{/if}`). Undo removes the field with the
others.

**Structure.** With a 1.1 bundle and Structure installed, pages go into Structure's tree through
Structure's own code: the WordPress front page becomes Structure's home (`/`), then the main
menu's pages in its order and nesting (an item's nearest page ancestor in the menu is its parent),
then every other page under its WordPress parent, hidden from navigation (`hide_unlisted`). The
main menu is the one in the theme's primary location or header, else WordPress's fallback, else
one named like a main menu (the plan says which and why; the plan screen can change it). Posts
become a Structure listing under WordPress's posts page when the site has one, which changes their
URLs to `/{posts page}/{url_title}` (turn redirects on). Structure gives each page its URL; where
a URL is already taken by another Structure page, Structure picks another and the report says so.
Pages need a template to render: the starter template (`structure.template_id: "starter"`, the
default when Structure has no template of its own), another template, or one chosen later in
Structure's channel settings. Undo removes the pages from Structure and restores the channels'
Structure roles. Posts listed under a page can be chosen on the plan screen even when WordPress
had no posts page.

**Starter templates.** So imported content displays straight away, Caravan creates a plain
template group (`templates.group`, `site` or the next free name; never an existing group) through
EE's models, from `starter/`:

| Template | Shows |
|---|---|
| `_layout` | The page shell: the Structure nav from the main menu, and the footer menu's snippet |
| `page` | Structure pages, with the entries of a Structure listing under them |
| `entry` | Entries of a Structure listing (posts under the blog page) |
| `index` | The site's default group index (only when the site had no default group): entries at `/{url_title}`, and "page not found" for addresses EE does not know, which would otherwise be a blank page while Strict URLs is off |
| `{prefix}`, `{prefix}_pages`, `{prefix}_entry` | A channel at `/{prefix}/{url_title}`: its list at `/{prefix}`, the list's further pages (`/{prefix}/P20`) and each entry, through template routes, so they work with Strict URLs on |
| `archive_{base}`, `archive_{base}_2`… | Category and tag archives at their WordPress URLs (`/category/garden-tips/fall/`, `/tag/mulch/`): one template per level of nesting, up to 4, through template routes. Each shows the category's image, if it has one, and lists the category's entries, linked to where the starter templates show them. Only for public taxonomies imported into a category group; the base comes from the terms' WordPress links |
| `list_{path}`, `list_{path}_pages` | A content type's archive (`/handbook/`) at its WordPress URL, when the type has no list above: hierarchical types, whose entries are Structure pages |

Links in content and menu items that point at a term or content type archive are rewritten to its new URL, which
is WordPress's own path, so archives need no redirects (see **Non-Latin addresses** for the exception).
A site with plain permalinks (`/?cat=5`) gets its archives at the taxonomy's own base (`/category/…`), and with
redirects on the old addresses lead there.

Under the body, `page`, `entry`, `index` and `{prefix}_entry` list the entry's field-group
fields (ACF, Pods, Meta Box, WooCommerce…) by their labels: choices by their labels, dates in the
WordPress site's time zone (as WordPress shows them), images as images, other files and URLs as
links (a link field with its title), Grids as tables, relationships as links to the related
entries. Empty fields, toggles that are off, values kept as JSON and Fluid fields are left out;
flexible content imported into Mason follows the list as its bricks.

When the import brings in comments, `page`, `entry`, `index` and `{prefix}_entry` list each
entry's approved comments under it, oldest first (EE comments are flat). There is no comment form:
whether the new site takes comments is up to you.

They are a starting point to edit or replace. Caravan keeps a hash of each: re-import updates
a starter template (and removes ones the plan no longer needs) and undo deletes it only while
nobody has changed it. An edited template stays, and the report or undo log says so. Menu
snippets follow the same rule.

**Non-Latin addresses.** EE's routes, category rules and Structure allow only `a-z`, `0-9`, `_` and
`-` in an address. Accented letters are spelled out (`été` → `ete`); a slug in another script
(Greek, Cyrillic, Japanese…) becomes its post type or taxonomy and WordPress ID (`post-8642`). The
report lists each one. Turn redirects on so the old addresses, category archives included, lead
to the new ones. Entries at `/{url_title}` keep their slug, so their address still works, but EE asks
for a valid URL title the next time someone saves one.

**Strict URLs.** EE's Strict URLs setting (on by default) shows "page not found" for an address
like `/post-name` that is not a template group. When a channel keeps such addresses and is not a
Structure listing, the plan screen and the report warn before import: list the channel under a
page in Structure, or turn Strict URLs off (Settings → Template Settings). Caravan never changes
the setting.

**Dry run.** "Save and dry run" (or `--dry-run`) checks every record and previews what the
import would do, without writing: comments by status, the Structure tree (home page, top level in
menu order, hidden pages, listings, addresses that clash with existing Structure pages, the
template), the starter templates and the menu snippets.

**Embeds.** WordPress turns a video or post URL on a line of its own into the provider's embed
code, and caches it after the first view. The export never fetches one, so an embed WordPress had
not cached arrives as a plain link. The plan warns how many, and the report lists each with its
entry: view those entries once on the WordPress site, then export and import again.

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

Every default can be changed in the plan file before importing.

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
install/uninstall (Caravan's tables are saved first and restored, verified), and the control
panel's styles. To also check that every Caravan CP screen loads while signed in, pass a CP
session's cookies (copied from a signed-in browser):

```sh
CARAVAN_CP_COOKIE='exp_sessionid=…; exp_csrf_token=…' bash system/user/addons/caravan/tests/acceptance-ddev.sh
```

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
