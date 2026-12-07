# Caravan CP tidy-up — development notes (Prompt 6)

## Phase 1 — audit

Source of truth: the code at `d8e7476` (v0.5.0). Code read: every view, every CP route, `Page.php`,
`Sidebar.php`, `caravan.js`, the language file, `Plan/Warnings.php`, `Import/ImportJob.php` (status
and phase handling), `Slice.php`, `UndoSlice.php`.

Browser walk (light and dark CP themes): pending (the user was not signed in during Phase 1). Done during Phase 2
verification; results recorded under "Browser checks" below.

### Environment
- Local stack detected: DDEV (`.ddev/config.yaml`, project `caravan-ee`,
  `https://caravan-ee.ddev.site`). `tests/acceptance-ddev.sh` applies as is.

### Findings by screen (from the code)

**All screens**
1. Seven screens, four different heading patterns: `title-bar` with actions (Imports, Report,
   Redirects, Plan), bare `<h3>` (New import, Run, Undo). Plan and Redirects put data in the title
   (site name; `(123)` count). → §3 page header partial.
2. Styles live in `views/_styles.php`, an inline `<style>` block included by Start and Plan only;
   off-scale values (6, 10, 18, 20px), a hard-coded colour fallback (`#6c6f8a`), and rules
   scoped to `.caravan-form`, not a single root. Run/Undo/Imports/Report/Redirects have no Caravan
   styles at all. → §2 `css/caravan.css` under `.caravan`.
3. Each view redefines `$e = fn …htmlspecialchars…`. → one helper in the partials.
4. Intro paragraphs on Imports, New import, Run, Redirects, Undo repeat the heading or the sidebar
   label. Two carry facts users need (Run: keep the page open; Imports: `caravan:resume`). → §3 Intros.
5. No workflow context anywhere: Plan, Run and Report don't say which job/bundle/site, except the
   plan title. → §3 workflow steps partial.
6. Status is plain text everywhere (`lang('caravan_status_*')`). → §3 status badge.

**Imports (`Index`)**
7. Job list is unpaginated and loads every job's state plus a member query per row
   (`ImportJob::all()` has no limit). This site has ~340 job folders from acceptance runs, so the
   page is long and slow. → Proposed: paginate with `CP/Pagination` (50 per page), same as Redirects.
   Display-only; no behaviour change. **Needs approval** (not in the prompt).
8. Phase column shows the raw phase key (`entries (120)`), not `Summary::label()`. → use the label.
9. Row actions: up to two buttons, primary/default chosen ad hoc; "Review plan" is default while
   "Run" is primary on the same planned row. → next sensible action primary, others secondary.
10. Source site column is plain text. → monospace.

**New import (`Start`)**
11. Upload vs server path are two radio buttons each followed by its input; nothing disables the
    unused input. Hint text is long. → clear grouping, one hint line each, "what happens next" line.
12. "Allowed roots" paths render as one comma-joined `<code>` run. → list, monospace.

**Review plan (`Plan`)**
13. One long form: summary line, media line, dry-run table, channels, fields, statuses, then nine
    fieldsets of options, then a second form for plan upload. No section navigation. → §4 two-pane.
14. **The header "Run" button is a plain link.** Unsaved edits on the form are lost if you click
    it. → in the redesign, the sticky bar's "Save and run" saves first; the bare Run link goes.
15. The form's buttons today are **Save plan** and **Save and dry run** (`action=save|dry_run`).
    The prompt's bar lists "Save plan / Save and run" and omits dry run. → Keep all three:
    Save plan, Save and dry run, Save and run. "Save and run" is a new `action=save_run` value
    that saves through the same path, then redirects to Run. The POST-key whitelist does not change
    (`action` is read separately). **Needs approval** (small addition, composed of existing steps).
16. Dry-run results exist only in the POST response that ran them (not stored). So on a normal
    GET the Summary section must be built from the plan alone (channels/fields/statuses counts,
    Structure/templates/snippets settings); dry-run lines appear in their sections only after
    "Save and dry run". → state this in the Summary ("Run a dry run to check every record").
17. Dry run is one table mixing counts, previews and checks. → split into the sections (§4).
18. Warnings render as one EE alert each, titled "Warning", above everything — good, keep; move
    under Summary.
19. Fields table: skipped fields use `colspan`, so columns jump; type column mixes ACF type and EE
    type in one code string (`repeater → grid`). → aligned columns, "WordPress → EE" visually split.
20. No "already exists in EE" marker on channel/field/status rows, although the planner reuses
    existing channels and category groups. → mark from plan data where the planner already records
    reuse; if it doesn't record it, look it up read-only by short name.
21. Plan locked (job not `planned`): every control is `disabled`, with one bold line. → info alert
    at top, sticky bar hidden.
22. Nested `<b>`/`<br>`/`<p>` inside `.field-control` give uneven spacing (the root of "too tight").

**Run (`Run` + `Slice`)**
23. Phase list is an `<ol>` with a "✓" appended as text; progress bar measures phases, not records.
    Summary sentences print into a `<pre>` joined by newlines. → §5 step list + list of sentences.
24. Slice JSON has `done` but no `total`. `JobRunner`'s progress callback already receives
    `?int $total`. → add `total` (§5).
25. A failure only changes the live line ("Failed …error"); the phase isn't marked and nothing says
    Resume continues from there. → danger alert naming the phase.
26. "locked" (another import/undo running) retries every 5 s with only a text line. → keep; show as
    info alert.

**Report**
27. Download buttons are raw file names in the title bar (`report.json`, `redirects.nginx.conf`…).
    → one labelled secondary group.
28. Rendered markdown has no width limit or table styling inside `.typography`. → §6.

**Redirects**
29. Download labels (`CSV`, `nginx`, `.htaccess`) are hard-coded in the route, not language strings.
30. "Not serving" state is a bold sentence glued to the intro. → info alert.
31. Bulk delete: see destructive actions.

**Undo**
32. Several sources: shown as a row of small buttons inside a sentence. → select or list.
33. The undo log prints into a `<pre>`; when it finishes the page just says done, with no next step
    or refreshed counts. → grouped summary before, kept items after, link back to Imports.

### Destructive actions and their guards today

| Action | Where | Guard today | Proposed |
|---|---|---|---|
| Undo an import | Undo | Type the host; checked in JS on click **and** server-side on every slice (`hash_equals`). The button is enabled before the host is typed. | Button disabled until it matches; danger style; label names the host; server check unchanged. |
| Delete redirects (bulk) | Redirects | **None.** Choose "Delete" in the select, click Apply: rows are deleted immediately. Rows carry `data-confirm` but no modal is wired. | `ee('CP/Modal')` confirm naming the count (the standard EE bulk-remove modal). |
| Run / re-run over an earlier import | Plan header Run link, Run screen, Imports row | **None.** Starting a new import of a site that was already imported updates every entry it created; edits made in EE since then are replaced. | §4 re-import warning (counts from `exp_caravan_ids` by source) + Modal confirm on Save and run / Run. Resuming does not ask again. |
| Replace the plan by upload | Plan | Validated and source-checked, no confirm. Replaces every edit made on the form. | Keep (it's validated and the user picked a file); note in the hint that it replaces the current plan. |
| Delete via CLI (`caravan:undo --force`) | CLI | `--force` flag | Out of scope. |

### Decisions (approved by the user, 2026-11-29)
1. **Imports pagination:** yes, 50 per page with `CP/Pagination`. Load only the current page's jobs
   and the screen names for that page in one query (no per-row member query). Display-only.
2. **Plan buttons:** Save plan · Save and dry run · **Save and run** (primary). Save and run posts
   `action=save_run`, saves through the same path as Save plan, then redirects to Run; it carries
   the re-import confirmation. The bare Run link in the header is removed (it lost unsaved edits).
3. **Summary before a dry run:** built from the plan, with one quiet line "Not checked yet: Save and
   dry run checks every record." After a dry run, that line is replaced by the dry-run lines and
   the time it ran. Dry-run results are not stored.
4. **Status badge:** the five real statuses (planned, running, paused, failed, finished). No
   "undone": undo is per source site and does not change job rows.

### Plan for phases 2–6 (unchanged from the prompt except the decisions above)
2. `css/caravan.css`, `.caravan` root on every view, partials (header, steps, badge, summary list,
   progress/log, confirm), `_styles.php` removed, intros trimmed.
3. Plan workspace: section nav (container query), Summary, re-import guard, aligned mapping tables,
   dry run in sections, sticky bar.
4. Run step list + Slice `total`; Undo grouped summary, disabled-until-match button.
5. Imports (badge, actions, pagination if approved), New import, Report, Redirects (Modal confirm).
6. Accessibility pass; acceptance script: `CARAVAN_CP_COOKIE` smoke checks.

## Browser checks

### Phase 2 (2026-11-29, Chrome, 1351px wide)
- Imports, New import, Report, Redirects, Undo, Run (finished job), Review plan (locked, finished
  job): all render with the `.caravan` root, the header partial and (where they belong) the
  workflow steps. Light theme, and dark by setting `body[data-theme=dark]` (EE's own dark-theme
  selector) on Imports and Review plan: colours follow EE's variables.
- Found and fixed: embedded views inherit the parent view's variables, so the header partial's
  `$context` collided with the job context array ("Array to string conversion" on Report).
  Header variables are now prefixed `header_*`.
- Found and fixed: `CP/Table` renders a bare `<table>` (no `.table` class), so table rules target
  `.caravan table`.
- Browsers cache EE's add-on CSS URL hard; after editing `css/caravan.css`, force-reload it.
- Not yet checked: a planned job's editable plan, a running/failed run, undo in progress, a
  redirects list with rows (this site has none at the moment). Those screens change in phases 3–5
  and are checked there.


### Phase 3 (2026-11-29, Chrome, 1351px wide, landscaping bundle, three new planned jobs)
- Plan workspace: section list on the left with counts (Warnings 1, Channels 3 of 8, Fields 24…),
  scroll-spy marks the current section, sticky bottom bar (Save plan · Save and dry run · Save
  and run). Summary lines, then "Not checked yet"; after Save and dry run the dry-run block shows
  in Summary and the Structure / Templates / Menu snippets previews show in their own sections.
- Re-import guard: the landscaping site was imported before, so the first warning reads
  "Re-importing from landscaping-test.ddev.site: updates 46 entries, 23 fields, 22 categories,
  24 files already imported…", and Save and run opens the EE dialog (checked: opens, Cancel
  closes it; not confirmed, so no import was run).
- "Exists in EE" marks page/post/project channels and existing fields.
- **Save with no changes leaves the plan JSON identical** — after one fix: `PlanForm::applyField`
  wrote `"import": true` into every field on every save (pre-existing). It now writes the key
  only when it changes something (`Plan::imports()` treats a missing key as true). Checked on a
  fresh job: download → Save plan → download, byte-identical (32,940 bytes).
- Not yet checked: the narrow layout (section list above the content) below the 960px container
  width, and the Strict URLs warning (this plan lists posts under Structure, so it doesn't apply).

### Phase 4 (2026-11-29, Chrome, 1316px wide, landscaping bundle)
- Run: phases as a two-column step list (icon + label + screen-reader state text: done, in
  progress, not started, failed), readable phase names (`Summary::phaseLabel`: "Entries · post",
  "Structure page tree"), the summary sentences as a list, View report as the primary button
  when finished. The status badge in the job line follows the run live (shared map
  `Page::BADGES`), and the keep-open hint goes once the import finishes.
- Slice JSON gains `total` (records in the current phase, from the runner's progress callback);
  the current step shows "120 of 2,059" and the bar moves within a phase. Existing keys kept.
- Failure (induced by inserting a phase whose bundle file does not exist): the failed step is
  marked with a cross and "failed", an issue alert names the step and the error with "Fix the
  cause, then press Resume: it continues from this step." on its own line, the button becomes
  Resume, and the same view renders after a reload. Resume continued from the failed step and
  finished. Found and fixed: a failure before the job could mark itself (bundle can't be
  opened) reported the job's old status, so the page looped; Slice now reports `failed`.
- Locked (another run or undo): an EE tip alert instead of a text line; still retries every 5 s.
- Undo: "This deletes" sentence with counts by type in plain words (entries, Structure pages,
  category groups…), what is kept because Caravan reused it ("2 statuses, 3 members"), the
  per-type table behind "Counts by type". The button is disabled until the host is typed
  exactly (checked: one character short stays disabled), reads "Undo import of <host>", and the
  server check is unchanged. Ran it with `site/page` edited by hand: "Undo complete.", then
  **Kept: starter template site/page (edited), template group site (still holds templates)**,
  the log behind "Show details"; summary and confirmation hide when done.
- Dark theme (body[data-theme=dark]) on Run: colours follow EE.
- Not checked: the in-progress counts on a long run (the landscaping bundle finishes in a few
  seconds); the locked state in the browser.

### Phase 5 (2026-11-29, Chrome, 1316px wide)
- Imports: source as its host in monospace (full URL on hover), phase column uses
  `Summary::phaseLabel`, counts formatted. Pagination and the badge were done in phase 2.
- New import: each input sits indented under its own radio button and the one not chosen is
  disabled (the route never loaded caravan.js before: it does now). Submitted with a server
  path and the media folder: bundle verified, plan drafted, Review plan opened.
- Report: contents list from the report's `##` sections (only when there are 4 or more), sticky
  beside the text when the panel is wide (container query on a wrapper: a container can't style
  itself), stacked above it when narrow. Wide tables scroll inside the report.
- Redirects: old and new paths in monospace, source as its host, bulk delete through EE's own
  bulk-action bar and `modal_confirm_delete` dialog listing the selected paths. Checked with 26
  real rows (landscaping re-imported with redirects on): selected 2, Delete, Submit → "Are You
  Sure?" with both paths → Confirm and Delete → "2 redirects deleted." (was "redirect(s)").

### Phase 6 (2026-11-29)
- Accessibility sweep in the browser of all seven screens, plus an editable plan (147 controls):
  no unlabelled inputs, selects or textareas; no buttons or links without a name; no skipped
  heading levels. Keyboard focus shows EE's focus colour as a 2px ring (checked on the plan's
  section list). Run and Undo keep `aria-live` status lines; state is never colour alone (icons
  plus text, screen-reader text on run steps); `prefers-reduced-motion` turns off transitions.
- Acceptance section 20: a static check that runs every time (no `<style>` blocks or inline
  styles in views except the computed progress width; every selector in css/caravan.css under
  `.caravan`; no hard-coded colours), and a signed-in check of all seven screens (200, `.caravan`
  root, caravan.css linked once) that runs when `CARAVAN_CP_COOKIE` holds a CP session's cookies
  and reports INFO otherwise. The static check was tested against a file with an unscoped
  selector and hard-coded colours: it reports them.

## Term archives (2026-11-29)
- Landscaping crawl: of 7 links to the old site left unchanged, 6 (`/garden-tips/fall/`…) are
  broken in WordPress too (WordPress 301s them to a post with a similar slug; they stay listed in
  the report) and 1 is a real category archive (`/category/company-news/team-community/`).
- `Import/TermArchives.php`: per public, imported taxonomy, the archive base from its terms'
  links and the deepest nesting (capped at 4). Starter templates `archive_{base}[_N]`, routes
  `/{base}/{p1}/…/{cat}/{page:pagination}` (an EE route segment can't hold a slash; the first
  version had no page segment, so page 2 was a 404),
  `{exp:channel:category_heading category_url_title="{segment:cat}"}` around the entries, 404 for
  an unknown category. The middle segments are not checked against the category's parents:
  WordPress doesn't check them either (checked 2026-12-01: `/category/nope/team-community/` is a 200
  on both sides, `/category/company-news/nope/` a 404 on both).
- Landscaping's `/project_category/…` is a 404 in WordPress only because its saved rewrite rules are
  out of date (checked 2026-12-01: after a flush it is a 200); the archive is right to exist.
- LinkRewriter and MenuReport send term links to `TermArchives::path()`, built from the EE
  categories' URL titles (so a slug EE had to change still matches the route).
- Acceptance section 19: `/category/block/`, `/category/parent/child-1/child-2/`, `/tag/content-2/`
  render with entries, an unknown category 404s, and no archive link is left in the report.


## Progress bar weighted by records (2026-11-30)
- Watched the 2,000-post bundle in the CP: the in-step count works ("600 of 2,059"), but the bar
  gave every step the same share, so it sat near 40% while posts imported and jumped to 100%.
- Jobs now keep the bundle's manifest counts (`state.counts`); `ImportJob::weights()` gives each
  phase records × a rough per-record cost (entries 1, references 0.1, SEO 0.06…; timed on that
  run), and record-less phases about 2% each. Jobs from before fall back to equal steps.
- Same run afterwards: 24%, 43%, 65%, 89%, 100% at 19, 31, 41, 51, 53 seconds.

## Channel lists, page 2 (2026-11-30)
- `/{prefix}/P20` went to the entry template and was a 404. The list's pages now have their own
  template and route, `{prefix}_pages` at `/{prefix}/{page:pagination}`, and the entry route has
  order 1 so it is tried after. (One route for both, `/{prefix}{page:regex[…]}`, does not work:
  EE drops the rule's `?` and makes the whole route optional.)
- `index.php` in `{path=}` links is EE's `site_index` setting, not the templates.

## Second trial (2026-12-01)
- EE routes, category and entry rules and Structure allow only ASCII slugs: `Slug` makes valid ones.
  Structure strips the rest silently, so a Japanese post got its listing page's own URI.
- With Strict URLs off and no index template in the default group, EE answers unknown addresses
  with a blank 200: the starter group always has `index` now.
- Content type archives (`TypeArchives`): `list_{path}` for types without a list of their own.
- The suite's undo check compared nothing on macOS: its grep pattern ended in an empty
  alternative, which is an error there. Repaired; undo passes it.

## Third trial, core WordPress (2026-12-01)
- EE's `Typography::_clean_code_blocks()` drops `</pre>` after `<pre class="…"><code>`, WordPress's
  own code block. `ContentRewriter::protectPre()` puts a line break before the `</pre>`.
- WordPress names the sizes of `IMG.JPG` in lower case (`IMG-300x225.jpg`): matched now.
- Plain permalinks: `TermArchives` uses the taxonomy's rewrite slug unless the import's own
  addresses start with it; `/?cat=5` redirects.
- A page keeps its WordPress slug in Structure's address even when its EE URL title needs a `-2`.
- Two imports into the same channels: undo gives the Structure roles back before the entries go,
  so nothing dropped their addresses (`StructureTree::forgetUris()` does). `Warnings` says so
  before the first one's entries are moved (plan screen, `caravan:plan`, `caravan:import`).
- Structure's delete leaves a gap in an empty tree's numbering; undo closes it.
- Known: on a site with pretty permalinks `/?cat=5` is not redirected (WordPress does).

## Third trial, plugins (2026-12-02)
Ten plugins on a WordPress site; fixed with Caravan for WordPress 0.4.0 (bundle format 1.2):
- Rank Math titles came out without `%sep% %sitename%`: its variables register on the front end's
  `wp` action only. The exporter calls `rank_math()->variables->setup()`; resolved titles are
  plain text now ("Harbour & Finch", not `&amp;`).
- Beaver Builder renders only inside the main loop, so the export had its fallback text. The
  exporter calls `FLBuilder::render_content_by_id()`, which writes no layout CSS/JS files.
- Polylang's `language` and `post_translations` (WPML's too) make no category group
  (`Planner::INTERNAL_TAXONOMIES`); a plan warning says languages share a channel.
- WooCommerce's shop, cart, checkout and account pages are left out (`skip_entries`), found by
  the manifest's `site.woocommerce_pages` or, in older bundles, by their blocks and shortcodes.
- The Events Calendar: start, end, all-day, time zone and cost go into fields of their own
  (`Planner::META_FIELDS`, source `{meta: key}`, usable by hand for any other meta key). EE
  templates show dates in the site's zone and ignore a date's stored zone (`field_dt`), and a
  date tag's `timezone=` cannot come from a field: the starter template has one branch per zone
  the events use. The list answers at `/events` (schema `archive_link`), as WordPress's does.
- Redirection's rules are exported (`redirects.ndjson`); plain ones import with their own status
  even with `redirects.enabled` off (they were live on the old site), the rest are reported.
- `Warnings::movedListings()` crashed on a freshly built plan (listings is an object there).
- Then (same day): Pods fields arrive as ACF-shaped field groups (`source: pods`), so they map
  with no importer changes. The Events Calendar's venues and organizers import as channels
  without addresses (`Planner::LINKED_TYPES`: free TEC sends /venue/… to the home page), linked
  from each event by relationship fields (meta source `{meta: key, ids: true}`). A second
  WordPress site no longer gets the first one's starter page template in Structure. Number
  fields: EE refuses `field_step` "any"; empty (or the source's step) now.
- Not done: translation links (EE has no languages without a multilingual add-on).

## Fourth trial, WordPress's Theme Unit Test data at volume (2026-12-02)
The third trial's site plus WordPress's official Theme Unit Test data (39 posts, 18 pages, 37
images), WooCommerce's sample products and 3,000 generated posts with 300 images, 40 categories
and 200 tags. Export: 12 s for 3,108 posts. Import: 86 s, then 4 min for a re-import that changes
nothing. Every post, page and event address answered as on WordPress; the 502s in the first crawl
were the local server under six parallel requests.
- Imported comments were invisible: the starter templates did not show them. They do now
  (`StarterTemplates::comments()`): the block sits inside the entry's `{exp:channel:entries}`,
  which parses first; the Comment module's variables are not channel variables.
- Embeds WordPress had not cached became bare links with no word anywhere. The plan now warns
  (`not_mapped.embeds_as_links`) and the report lists each. With the cache warm (the crawl viewed
  the posts), a re-export brought YouTube and Twitter embeds through.
- As designed, not bugs: WooCommerce products stay in WordPress; a post split with
  `<!--nextpage-->` shows all its pages at once; a post with no title gets its URL title as title
  (EE requires one); a published page under a draft page answers in EE (WordPress 404s it).
- The trial ran beside landscaping in one EE site, so its category and tag archives could not
  take /category/ and /tag/ (landscaping's routes); the report said so under "Starter templates
  left alone".
- Restoring the test site after the suite: move the suite's leftover template and snippet files
  aside *before* any request to the site. EE turns a snippet file with no database row into a
  snippet on the next request, and Caravan then leaves it alone as someone else's, so the next
  suite run fails "edited starter template" (6 snippets left after undo). From a clean start the
  suite passes 46/46.

## Fifth trial: a real import of plugin data (2026-12-02)

caravan-trial3 exported with Caravan for WordPress 0.5.0 (Pods, Meta Box, WooCommerce fixtures)
and imported for real beside the fixture site (EE snapshot before-trial-5, files in
caravan-ee-backups/before-trial-5-files.tgz). 3,180 entries in about 5 minutes, no errors.

- Products: 24 entries; every field type landed as exported (select, number, toggle, date, text,
  url, textarea), variations and attributes as Grid rows (a disabled variation keeps `enabled`
  off), the gallery as a File Grid, upsells and cross-sells as relationships, downloads as rows.
- EE number columns are `float DEFAULT 0`, so an empty price is stored as 0, as when an editor
  leaves a number field blank. `{if product_regular_price}` still reads it as empty; only a
  product that really costs 0 is indistinguishable.
- Fixed: the plan note and report said WooCommerce's pages were left out because products are not
  imported; they are now (format 1.2 from WordPress 0.5.0).
- Then built: starter templates list field-group fields under the body
  (StarterTemplates::groupFields). Field dates use `timezone=` with the WordPress site's zone: a
  date-only value stored as midnight UTC showed the day before on a Chicago site.
- Then built: product category thumbnails. The WordPress side exports a term's `image` through
  the WooCommerce extension (TermImages); the importer sets `cat_image` to `{file:ID:url}` in a
  category_images phase after media, through the Category model so exp_file_usage gets its row
  (undo removes both). EE's `{category_image}` in category_heading prints the URL.

## Mason bodies (2026-12-04)

- Mason stores a TipTap / ProseMirror document as JSON in the field. `Import/MasonDoc.php` turns
  body HTML into one with DOMDocument; it never calls Mason's code. Node and mark names were
  checked against Mason 1.19.1's editor bundle (`themes/user/mason/js/mason.js`); images there
  are block nodes, bricks are atoms in the block group.
- Mason's `DocumentRenderer` escapes everything, braces included, so `{file:ID:url}` cannot go in
  a document: images get the File model's URL, made site-relative when it is on this site's
  host. If Mason ever resolves file tags in image `src`, switch to the tag (it survives moving
  the upload directory). A possible Mason enhancement.
- Mason has no raw-HTML node. Embeds go to a brick Caravan creates (`caravan_embed`, its partial
  stored in `exp_mason_bricks.partial`); forms, scripts, SVG are dropped and counted.
- Links are rewritten in the references pass by walking the stored document's link marks
  (`LinkRewriter::rewriteMason`), not by rebuilding the document; a link to a file gets the
  file's URL.
- Round trip on the fixture (`.t5/mason-try.php`, scratch, not committed): convert, render with
  Mason's renderer, compare text. 83 bodies; the 5 differences are expected: `<q>` gains curly
  quotes, the audio fallback link is replaced by the player, an archive dropdown's options are
  dropped. Images 400 in, 400 out.
- WordPress's navigation block writes a `<ul>` directly inside a `<ul>` with no `<li>` before it;
  its items are taken into the outer list. Table captions become a paragraph before the table.

## Mason Phase 3: ACF flexible content as bricks (2026-12-07)

- `content.flexible` ("fluid" default, or "mason"), applied at plan load like body_editor: a spec
  with `layouts` flips between fluid_field and mason and keeps its layouts, so switching is
  lossless. Plan::fieldSpecs() lists layout fields only for fluid_field, so no EE fields or field
  groups are made for a Mason one.
- `Import/MasonLayouts.php` (pure): brick handle = the layout's would-be field group short name;
  field handles = the ACF field names (local to the brick); EE type → Mason kind (Grid →
  repeater, file_grid → repeater of `file`, rte → rich_text, member → text of screen names, JSON
  → textarea). The partial shows each field when set (toggles and colours not shown).
- Values (ValueConverter::masonFieldValue): rich_text via MasonDoc (an embed brick inside becomes
  its link), dates as Y-m-d(+ H:i), relationships as EE entry ids (filled in the references
  pass: hasReferences already looks into layouts), files `{file:ID:url}`.
- The field is `blocks_only` and offers only its layouts' bricks. Preflight refuses a layout
  whose brick handle a brick Caravan did not create already has.
- Mason stores an empty field as an empty document, which `{if field}` treats as set: starter
  templates put these fields after the `<dl>` without a label.
- checks.php `mason-layout-kinds` runs a layout with every type through Mason's
  BrickLibrary::normalize. Suite 8g imports the 1.3 fixture with `flexible: mason`.

## PageCraft Level 2: layouts from the layout tree (2026-12-07)

- Bundle 1.3 `content.layout` (Elementor only so far): containers with direction, widths, gap,
  padding, background, and widgets with their own HTML (exporter `ElementorLayout`, reading
  `_elementor_data`; widget HTML taken from `rendered` by `data-id`).
- `Import/PageCraftLayout.php`, pure: top-level container → section; a row container with two or
  more children → a ContentBox row of columns; stacked containers are looked through; nested rows
  inside a column are flattened (ContentBox columns hold content, not rows).
- Markup checked against PageCraft pages saved by its editor on ee-pb: background colour as
  `style` on `is-overlay`; an image in `is-overlay-bg` (`background-image: url(&quot;…&quot;)`);
  column widths `style="width: N%; flex: 0 0 auto;"` (the resizer's output); content width the
  nearest `is-content-N`; padding inline on `is-container`.
- Widths: `%` as given, a `calc(50% - 30px)` by its percentage, missing ones share what is left;
  a total over 100 (or under 50) is scaled. Background images are `{file:ID:url}` (PageCraft's
  render resolves them), an outside image keeps its URL.
- Each widget goes through `BuilderHtml::clean` (and form removal) and the content rewriter on its
  own, then `LinkRewriter` in the references pass as for Level 1.
- Suite 8f imports `variant-layout` (the exporter's synthetic Elementor page, fixtures/builder/
  elementor-layout.{json,html}, generated by Caravan for WordPress's `ElementorLayout`).
- Real trial: landscaping-test exported with 12acfe4 (6 layouts), staged at caravan-ee/.t6 (not
  committed: it holds the user's own contact details).

## Mason bricks from blocks (2026-12-07)

- Bundle 1.3 `content.blocks` (Caravan for WordPress 12acfe4) gives each block's name, stored
  attributes and rendered HTML. `Import/MasonBlocks.php` maps six core blocks to bricks and sends
  every other block's HTML through MasonDoc, consecutive ones together (so list merging and
  paragraph runs behave as in Phase 1). Pure: callables prepare HTML, map media IDs, create bricks.
- Brick values follow Mason's kinds (`BrickRegistry::registerKindResolvers`): a Grid is kind
  `repeater` with `settings.columns`; `file` stores `{file:ID:url}` and resolves it at render (so
  brick files, unlike rich-text images, keep file tags); `rich_text` is a ProseMirror doc
  (`{type: doc, content}`); `link` is `{url, text, target}`. Rich text inside a brick holds no
  bricks, so an embed there becomes a link paragraph (counted).
- All seven Caravan bricks are created before the Mason fields (StructureApplier) and listed in
  the field's `mason_bricks`, since the editor offers only the listed bricks.
- Partials: Mason conditionals use bare handles (`{if caption}`), loops `{brick:h}…{/brick:h}`,
  sub-values `{brick:image:title}`. Inline styles so a brick looks right on an unstyled site;
  `opacity:calc(N / 100)` turns the 0–100 overlay strength into CSS.
- `LinkRewriter::rewriteMason` also walks brick values: rich text documents and link values,
  in Grid rows too; a `{file:ID:url}` link (made in the conversion pass) gets the file's URL.
- Suite 8e imports `fixtures/caravan-fixture-1.3.zip` (wordpress-test at 12acfe4, `--no-pii`)
  through the `variant-blocks` checker, which gives three pages the blocks of the Gallery, Column
  Blocks and Common Blocks posts: posts have no address on the test site.

## PageCraft layouts (2026-12-04)

- PageCraft stores `{html, mainCss, sectionCss}` JSON and accepts it written by code (its save()
  names "a programmatic write"); on output EE's `file_field->parse_string` resolves
  `{file:ID:url}`, so layouts keep file tags (unlike Mason).
- Section markup copied from what PageCraft's editor saves (ee-pb entries): `is-section is-box
  is-section-auto` › `is-overlay` › `is-container is-content-1200 v3` › `row` › `column`.
- Boundaries: BuilderHtml keeps a wrapper only when it has an id/class/role, and builder
  sections usually do, so top-level wrappers are the sections; otherwise h1/h2 splits.
- libxml percent-encodes `{` `}` in src/href on saveHTML; PageCraftDoc puts file tags back.
- Level 2 (columns, backgrounds, spacing): see "PageCraft Level 2" above. The suite's builder
  variant uses fixtures/builder's Elementor pages.
- Installed on caravan-ee from ee-pb's dist/PageCraft-2.6.1 (snapshot before-pagecraft). The
  CP editor opens imported layouts cleanly (checked 2026-12-07, signed in by the user).
