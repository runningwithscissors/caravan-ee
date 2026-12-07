# Changelog

## Unreleased

- Starter entry and page templates list each entry's field-group fields (ACF, Pods, Meta Box,
  WooCommerce): a product page shows its price, stock and variations. Dates show in the WordPress
  site's time zone, Grids as tables, galleries as images, relationships as links.
- The plan note and report no longer say WooCommerce products are not imported.
- Category images: a term's `image` (WooCommerce product category thumbnails, from Caravan for
  WordPress 0.6.0) becomes the category's own image, in a new step after files. EE records the
  file as used by the category, and the starter category archive shows the image. A term without
  an image leaves one set in EE alone; an image that is not in the bundle is reported.
- PageCraft: with Bison Digital's PageCraft installed, page-builder entries' layouts import into
  a PageCraft field (`{channel}_layout`; `content.builder_layout`, "Page-builder layouts" on the
  plan screen) as native PageCraft sections, one per builder section, with file tags and
  rewritten links. Starter templates show the layout in place of the body when there is one.
- Mason: with Bison Digital's Mason installed, post bodies import into Mason fields by default
  (`content.body_editor`, "Post bodies" on the plan screen; `rte` keeps the Rich Text Editor).
  Bodies become editable Mason blocks, with images at the imported files' URLs, links to imported
  entries rewritten, and embeds as an Embed brick that Caravan creates and undo removes. What a
  Mason document cannot hold (forms, scripts, linked images) is counted in the report.
- ACF flexible content as Mason bricks (`content.flexible: "mason"`, on the plan screen when Mason
  is installed): a brick per layout, a brick per row, every field type the planner gives a
  layout mapped to a Mason field kind. Fluid stays the default.
- PageCraft layouts from Elementor's layout data: with a format 1.3 bundle, Elementor pages keep
  their columns and widths, section backgrounds (colours, global colours, images as EE files),
  padding and content width as native PageCraft sections, rows and columns. Older bundles and
  other builders keep one section per builder section.
- Mason bricks from blocks: bundles from Caravan for WordPress 0.6.0 (format 1.3) carry each
  entry's blocks, and galleries, columns, covers, media and text, buttons and file downloads
  become bricks (Gallery, Columns, Cover, Media and text, Buttons, File download, "from
  WordPress"), with file tags as their files and rich text inside. Groups and synced patterns
  are unwrapped. Links inside bricks are rewritten. Mason fields offer all of Caravan's bricks,
  and the report counts the bricks by type.

## 0.6.0 (2026-12-02)

Reads bundles from Caravan for WordPress 0.5.0 (format 1.2) and earlier.

Control panel
- Redesigned screens: one stylesheet in EE's own colours, the workflow steps and a status badge
  on every screen, and an accessibility pass (labelled controls, visible focus).
- Plan review in two panes: sections with counts, the plan's summary, dry-run results where they
  apply, and Save plan, Save and dry run, and Save and run. Importing a site a second time asks
  first.
- Run and Undo are easier to read: phases as steps, a progress bar weighted by records, failures
  named with a Resume button. Undo says what it deletes and what it keeps, and asks for the
  site's host name before it runs.
- Imports, New import, Report and Redirects tidied; redirects can be deleted in bulk.

Addresses and links
- Category and tag archives get starter templates at their WordPress addresses, with page 2 and
  on; links and menu items to them are rewritten.
- Content types with a WordPress archive get a list at that address (The Events Calendar's
  `/events` as well as `/event`).
- Slugs EE cannot hold (Japanese, Greek…) become valid URL titles; old addresses redirect.
- Links such as `/?p=12` and `/?cat=5` are resolved, or listed in the report.
- With Strict URLs off, an unknown address is a 404 instead of a blank page.

WordPress plugins
- Pods, Meta Box and WooCommerce fields map like ACF fields (no importer changes were needed).
  WooCommerce's shop, cart, checkout and account pages are left out and listed in the report.
- The Events Calendar: start, end, all-day, time zone, cost, venue and organizers become fields;
  venues and organizers are channels of their own.
- The Redirection plugin's rules are imported.
- Polylang and WPML language taxonomies make no category group; a warning says translations
  share a channel.
- Any post meta key can be imported by adding a field with `"source": {"meta": "key"}`.

Fixes
- The starter menu no longer lists the site's own top-level Structure pages.
- A second WordPress site's pages no longer get the first site's page template.
- Number fields: EE refuses a step of "any", so the source's step or none is used.
- Starter templates show each entry's approved comments.
- Embeds WordPress had not cached arrive as plain links; the plan warns and the report lists
  them.

Earlier versions: see the git history.
