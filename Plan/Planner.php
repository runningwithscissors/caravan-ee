<?php

namespace BisonDigital\Caravan\Plan;

use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Import\IdentityMap;
use BisonDigital\Caravan\Import\MetaCraft;

/**
 * Builds the default plan for a bundle: every mapping decision, written down so it can be
 * reviewed and edited before anything is imported.
 *
 * Reads the EE database (existing names, Caravan's identity map) but never writes to it.
 * The same bundle on the same site always produces the same plan.
 */
final class Planner
{
    private const STATUS_DEFAULTS = [
        'publish' => 'open',
        'future'  => 'open',
        'draft'   => 'draft',
        'pending' => 'pending',
        'private' => 'private',
    ];

    /**
     * Page-builder template libraries. WordPress marks some public, but they are layouts and
     * builder settings, not site content, so their channels start switched off.
     */
    public const BUILDER_TEMPLATE_TYPES = [
        'elementor_library', 'e-floating-buttons', // Elementor
        'fl-builder-template', 'fl-theme-layout',   // Beaver Builder / Themer
        'et_pb_layout',                             // Divi
        'ct_template',                              // Oxygen
        'bricks_template',                          // Bricks
        'brizy_template',                           // Brizy
    ];

    /**
     * Multilingual plugins' bookkeeping (Polylang, WPML): which language an entry or term is in,
     * and which entries translate each other. Not categories an editor uses, so no group.
     */
    public const INTERNAL_TAXONOMIES = ['language', 'term_language', 'post_translations', 'term_translations', 'translation_priority'];

    /**
     * Post meta with a known meaning, per post type, imported into fields of their own:
     * [meta key, field name hint, label, EE type, extra source settings, field settings].
     */
    public const META_FIELDS = [
        'tribe_events' => [ // The Events Calendar
            ['_EventStartDateUTC', 'start', 'Start', 'date', ['utc' => true, 'timezone' => '_EventTimezone']],
            ['_EventEndDateUTC', 'end', 'End', 'date', ['utc' => true, 'timezone' => '_EventTimezone']],
            ['_EventAllDay', 'all_day', 'All day', 'toggle', []],
            ['_EventTimezone', 'timezone', 'Time zone', 'text', []],
            ['_EventVenueID', 'venue', 'Venue', 'relationship', ['ids' => true], ['post_types' => ['tribe_venue'], 'multiple' => false, 'max' => 1]],
            ['_EventOrganizerID', 'organizers', 'Organizers', 'relationship', ['ids' => true], ['post_types' => ['tribe_organizer'], 'multiple' => true]],
            ['_EventCost', 'cost', 'Cost', 'text', []],
            ['_EventURL', 'website', 'Event website', 'url', []],
        ],
        'tribe_venue' => [
            ['_VenueAddress', 'address', 'Address', 'text', []],
            ['_VenueCity', 'city', 'City', 'text', []],
            ['_VenueStateProvince', 'state_province', 'State or province', 'text', []],
            ['_VenueState', 'state', 'State', 'text', []],
            ['_VenueProvince', 'province', 'Province', 'text', []],
            ['_VenueZip', 'postal_code', 'Postal code', 'text', []],
            ['_VenueCountry', 'country', 'Country', 'text', []],
            ['_VenuePhone', 'phone', 'Phone', 'text', []],
            ['_VenueURL', 'website', 'Website', 'url', []],
        ],
        'tribe_organizer' => [
            ['_OrganizerPhone', 'phone', 'Phone', 'text', []],
            ['_OrganizerEmail', 'email', 'Email', 'email_address', []],
            ['_OrganizerWebsite', 'website', 'Website', 'url', []],
        ],
    ];

    /**
     * Types WordPress keeps private but shows as part of another type's entries: imported when
     * that type is (The Events Calendar's venues and organizers have pages of their own too).
     */
    public const LINKED_TYPES = ['tribe_venue' => 'tribe_events', 'tribe_organizer' => 'tribe_events'];

    /** WooCommerce's store screens: shop, cart, checkout, account (manifest site.woocommerce_pages, format 1.2). */
    private const WOOCOMMERCE_PAGES = ['shop' => 'shop', 'cart' => 'cart', 'checkout' => 'checkout', 'myaccount' => 'account'];

    private BundleReader $bundle;
    private string $existing;
    private int $siteId;

    /** @var array<string, true> EE field names in use by objects Caravan does not own. */
    private array $foreignFields = [];
    /** @var array<string, true> Names allocated in this plan. */
    private array $allocated = [];
    /** @var array<string, true> */
    private array $reserved = [];

    public function __construct(BundleReader $bundle, string $existing = 'reuse', int $siteId = 1)
    {
        $this->bundle = $bundle;
        $this->existing = $existing === 'fail' ? 'fail' : 'reuse';
        $this->siteId = $siteId;
    }

    /**
     * @return array The plan.
     * @throws PlanConflict When --existing=fail and a planned object already exists.
     */
    public function build(): array
    {
        $this->loadExisting();
        $schema = $this->bundle->schema();
        $manifest = $this->bundle->manifest();
        $stats = $this->scanEntries();
        $conflicts = [];

        $types = [];
        foreach ((array) ($schema['post_types'] ?? []) as $pt) {
            if (in_array($pt['name'], $this->bundle->contentTypes(), true)) {
                $types[$pt['name']] = $pt;
            }
        }

        // ------------------------------------------------------------ category groups
        $imports = [];
        foreach ($types as $type => $pt) {
            $imports[$type] = self::defaultImport($pt);
        }
        foreach (self::LINKED_TYPES as $type => $parent) {
            if (isset($imports[$type], $imports[$parent]) && ! $imports[$type]['import'] && $imports[$parent]['import']) {
                $imports[$type] = ['import' => true, 'why' => null];
            }
        }

        // ------------------------------------------------------------ category groups
        // EE needs unique group names, WordPress labels need not be ("Categories" is the
        // label of category and of most custom hierarchical taxonomies): a label already
        // taken falls back to the taxonomy's name ("Project Category"). An existing EE group
        // with the chosen name is reused (once); a group an earlier import created keeps its name.
        $taxonomies = [];
        $catGroups = $this->column("SELECT group_id, group_name FROM {pre}category_groups WHERE site_id = {$this->siteId}", 'group_id', 'group_name');
        $ownedCats = array_flip(array_map('intval', array_column($this->identityRows('taxonomy'), 'ee_id')));
        $usedCat = [];
        $claimed = [];
        $termCounts = $this->termCounts();
        foreach ((array) ($schema['taxonomies'] ?? []) as $tax) {
            $usedBy = array_values(array_intersect((array) $tax['object_types'], array_keys($types)));
            if (! $usedBy || in_array($tax['name'], self::INTERNAL_TAXONOMIES, true)) {
                continue;
            }
            $reuse = null;
            $owned = $this->ownedId('taxonomy', $tax['name']);
            if ($owned !== null && isset($catGroups[$owned])) {
                $name = (string) $catGroups[$owned];
            } else {
                $name = null;
                foreach (self::candidates((string) $tax['label'], (string) $tax['name'], 50) as $candidate) {
                    if (isset($usedCat[mb_strtolower($candidate)])) {
                        continue;
                    }
                    $existingId = self::find($catGroups, $candidate);
                    if ($existingId !== null) {
                        if (isset($claimed[$existingId]) || isset($ownedCats[$existingId])) {
                            continue; // already reused for another taxonomy, or Caravan's own
                        }
                        $reuse = $existingId;
                        $claimed[$existingId] = true;
                    }
                    $name = $candidate;
                    break;
                }
                $name ??= self::numbered((string) $tax['label'], $usedCat, $catGroups, 50);
            }
            $usedCat[mb_strtolower($name)] = true;
            if ($reuse !== null && $this->existing === 'fail') {
                $conflicts[] = "category group \"{$name}\" already exists";
            }
            $taxonomies[] = [
                'taxonomy'          => $tax['name'],
                'name'              => $name,
                'hierarchical'      => (bool) $tax['hierarchical'],
                'terms'             => $termCounts[$tax['name']] ?? 0,
                'reuse_existing_id' => $reuse,
                // Off when every post type using it starts off (its channels would not exist).
                'import'            => (bool) array_filter($usedBy, fn ($t) => $imports[$t]['import']),
            ];
        }

        // ------------------------------------------------------------ field groups (ACF)
        $fieldGroups = [];
        $unassigned = [];
        $acfGroupsByType = [];
        $groupsByKey = [];
        foreach ((array) ($schema['field_groups'] ?? []) as $group) {
            $groupsByKey[$group['key']] = $group;
        }

        foreach ($types as $type => $pt) {
            $assigned = [];
            foreach ($groupsByKey as $key => $group) {
                if (in_array($type, (array) $group['applies_to'], true)) {
                    $assigned[$key] = 'location rule: post type';
                }
            }
            // Fields seen on entries but not covered by those groups: ACF matched another
            // group through a non-post-type rule (template, taxonomy…).
            $covered = [];
            foreach (array_keys($assigned) as $key) {
                foreach ($groupsByKey[$key]['fields'] as $f) {
                    $covered[$f['name']] = true;
                }
            }
            foreach (array_keys($stats[$type]['field_names']) as $fieldName) {
                if (isset($covered[$fieldName])) {
                    continue;
                }
                foreach ($groupsByKey as $key => $group) {
                    if (in_array($fieldName, array_column($group['fields'], 'name'), true)) {
                        $assigned[$key] = 'matched on entries (non-post-type location rule)';
                        foreach ($group['fields'] as $f) {
                            $covered[$f['name']] = true;
                        }
                        break;
                    }
                }
            }
            $acfGroupsByType[$type] = $assigned;
        }

        $map = new FieldTypeMap(fn (string $hint, string $context) => $this->allocate($hint));
        foreach ($groupsByKey as $key => $group) {
            $users = array_keys(array_filter($acfGroupsByType, fn ($a) => isset($a[$key])));
            if (! $users) {
                $unassigned[] = [
                    'key'    => $key,
                    'title'  => $group['title'],
                    'reason' => 'no exported post type uses it (applies to: ' . (implode(', ', $group['applies_to']) ?: 'other rules') . ')',
                ];
                continue;
            }
            $fields = [];
            foreach ($group['fields'] as $def) {
                foreach ($map->specs($def, [], '', FieldTypeMap::TOP) as $spec) {
                    $fields[] = $this->keyed($spec, $key);
                }
            }
            $fieldGroups[] = [
                'key'        => $key,
                'origin'     => 'acf',
                'title'      => (string) $group['title'],
                'short_name' => $this->groupShortName(preg_replace('/^group_/', '', $key)),
                'active'     => (bool) ($group['active'] ?? true),
                'fields'     => $fields,
            ];
        }

        // ------------------------------------------------------------ channels
        $channels = [];
        $existingChannels = $this->column("SELECT channel_id, channel_name FROM {pre}channels WHERE site_id = {$this->siteId}", 'channel_name', 'channel_id');
        $channelTitles = $this->column("SELECT channel_id, channel_title FROM {pre}channels WHERE site_id = {$this->siteId}", 'channel_id', 'channel_title');
        $usedTitles = [];
        foreach ($types as $type => $pt) {
            $name = FieldTypeMap::shortName($type);
            $owned = $this->ownedId('post_type', $type);
            $reuse = $owned === null && isset($existingChannels[$name]) ? (int) $existingChannels[$name] : null;
            if ($reuse !== null && $this->existing === 'fail') {
                $conflicts[] = "channel \"{$name}\" already exists";
            }
            // Channel titles are unique in EE too (a custom post type labelled "Posts" is real).
            $keep = $owned !== null && isset($channelTitles[$owned]) ? $owned : $reuse;
            if ($keep !== null && isset($channelTitles[$keep])) {
                $title = (string) $channelTitles[$keep];
            } else {
                $title = null;
                foreach (self::candidates((string) $pt['label'], $type, 100) as $candidate) {
                    if (! isset($usedTitles[mb_strtolower($candidate)]) && self::find($channelTitles, $candidate) === null) {
                        $title = $candidate;
                        break;
                    }
                }
                $title ??= self::numbered((string) $pt['label'], $usedTitles, $channelTitles, 100);
            }
            $usedTitles[mb_strtolower($title)] = true;
            $s = $stats[$type];
            $coreKey = 'core:' . $type;
            $core = [];
            $label = $title;
            if ($s['body']) {
                $core[] = $this->coreSpec($coreKey, $name . '_body', $label . ' body', $this->bodyEditor(), ['core' => 'content', 'content_source' => 'rendered']);
                $core[] = $this->coreSpec($coreKey, $name . '_wp_raw', $label . ' WordPress source', 'textarea', ['core' => 'content_raw'], ['hidden' => true]);
            }
            if ($s['builder']) {
                // The page builder's HTML exactly as exported, whatever content.builder_html does to the body.
                $core[] = $this->coreSpec($coreKey, $name . '_builder_html', $label . ' page-builder HTML', 'textarea', ['core' => 'content_builder'], ['hidden' => true]);
                if (\BisonDigital\Caravan\Import\PageCraft::installed()) {
                    // Builder entries' layout as PageCraft sections; other entries leave it empty.
                    $core[] = $this->coreSpec($coreKey, $name . '_layout', $label . ' layout', 'page_craft', ['core' => 'content_layout']);
                }
            }
            if ($s['excerpt']) {
                $core[] = $this->coreSpec($coreKey, $name . '_excerpt', 'Excerpt', 'textarea', ['core' => 'excerpt']);
            }
            if ($s['featured']) {
                $core[] = $this->coreSpec($coreKey, $name . '_featured_image', 'Featured image', 'file', ['core' => 'featured_media'], ['content_type' => 'image']);
            }
            if (! empty($pt['hierarchical']) && $s['parent']) {
                $core[] = $this->coreSpec($coreKey, $name . '_parent', 'Parent', 'relationship', ['core' => 'parent'], ['post_types' => [$type], 'multiple' => false, 'max' => 1]);
            }
            $groupKeys = [];
            if ($core) {
                $fieldGroups[] = [
                    'key'        => $coreKey,
                    'origin'     => 'core',
                    'title'      => $label . ' (WordPress)',
                    'short_name' => $this->groupShortName($name . '_wordpress'),
                    'active'     => true,
                    'fields'     => $core,
                ];
                $groupKeys[] = $coreKey;
            }
            $metaFields = [];
            foreach (self::META_FIELDS[$type] ?? [] as $def) {
                [$metaKey, $hint, $fieldLabel, $eeType, $extra, $settings] = $def + [5 => []];
                if (isset($s['meta_other'][$metaKey])) {
                    $spec = $this->coreSpec('meta:' . $type, $name . '_' . $hint, $fieldLabel, $eeType, ['meta' => $metaKey] + $extra, $settings);
                    if ($eeType === 'date') {
                        $spec['acf_type'] = 'date_time_picker'; // a moment, shown in each visitor's time zone
                    }
                    $metaFields[] = $spec;
                }
            }
            if ($metaFields) {
                $fieldGroups[] = [
                    'key'        => 'meta:' . $type,
                    'origin'     => 'meta',
                    'title'      => $label . ' details',
                    'short_name' => $this->groupShortName($name . '_details'),
                    'active'     => true,
                    'fields'     => $metaFields,
                ];
                $groupKeys[] = 'meta:' . $type;
            }
            foreach ($acfGroupsByType[$type] as $key => $why) {
                $groupKeys[] = $key;
            }

            $channels[] = [
                'post_type'         => $type,
                'name'              => $name,
                'title'             => $label,
                // A linked type WordPress keeps private has no page of its own there (free The
                // Events Calendar sends /venue/… to the home page): none here either.
                'url_pattern'       => isset(self::LINKED_TYPES[$type]) && empty($pt['public']) ? '' : self::defaultPattern($pt, $name, (string) ($manifest['site']['permalink_structure'] ?? '')),
                'entries'           => $this->bundle->count('content', $type),
                'statuses'          => $s['statuses'],
                'reuse_existing_id' => $reuse,
                'import'            => $imports[$type]['import'],
            ] + ($imports[$type]['why'] ? ['import_note' => $imports[$type]['why']] : []) + [
                'category_groups'   => array_values(array_map(fn ($t) => $t['taxonomy'], array_filter($taxonomies, fn ($t) => in_array($type, $this->taxTypes($schema, $t['taxonomy']), true)))),
                'field_groups'      => $groupKeys,
                'field_group_reasons' => $acfGroupsByType[$type],
            ];
        }

        // ------------------------------------------------------------ statuses, members, files
        $usedStatuses = [];
        foreach ($stats as $s) {
            foreach ($s['statuses'] as $status => $n) {
                $usedStatuses[$status] = true;
            }
        }
        $statuses = [];
        foreach (array_keys($usedStatuses) as $status) {
            $statuses[$status] = self::STATUS_DEFAULTS[$status] ?? 'closed';
        }
        ksort($statuses);

        $uploadName = 'WordPress uploads';
        $existingUploads = $this->column("SELECT id, name FROM {pre}upload_prefs WHERE site_id = {$this->siteId}", 'name', 'id');
        $uploadReuse = $this->ownedId('upload_dir', 'uploads') === null && isset($existingUploads[$uploadName]) ? (int) $existingUploads[$uploadName] : null;

        if ($conflicts) {
            throw new PlanConflict($conflicts);
        }

        $notMapped = [];
        foreach ($stats as $type => $s) {
            $notMapped[$type] = [
                'comments_open'      => $s['comments_open'],
                'template'           => $s['template'],
                'password_protected' => $s['password'],
                'seo'                => $s['seo'],
                'builder_content'    => $s['builder'],
                'render_errors'      => $s['render_errors'],
                'embeds_as_links'    => $s['embeds'],
                'meta_other'         => array_diff_key($s['meta_other'], array_flip(array_column(self::META_FIELDS[$type] ?? [], 0))),
            ];
        }

        $seoEntries = array_sum(array_column($stats, 'seo'));
        $fallbackEntries = [];
        foreach ($stats as $st) {
            foreach ($st['seo_fallback'] as $source => $n) {
                $fallbackEntries[$source] = ($fallbackEntries[$source] ?? 0) + $n;
            }
        }
        $any = $seoEntries > 0 || $fallbackEntries;
        $metacraft = MetaCraft::installed();
        $seo = [
            'enabled'   => $any && $metacraft,
            'target'    => $metacraft ? 'metacraft' : null,
            'mode'      => 'fill-empty',
            'entries'   => $seoEntries,
            'fallbacks' => array_keys($fallbackEntries),
            'fallback_entries' => $fallbackEntries,
            'note'      => ! $any ? 'The bundle has no SEO values.'
                : ($metacraft ? 'Per-entry SEO values go into MetaCraft (fill-empty: existing MetaCraft values are kept).'
                    . ($fallbackEntries ? ' fallbacks: where the SEO plugin stored no title or description for an entry, the one ' . implode('/', array_keys($fallbackEntries)) . ' kept is used (never its robots/noindex setting). Set fallbacks to [] to skip.' : '')
                    : 'MetaCraft is not installed, so SEO values are not imported.'),
        ];

        $fieldGroups = $this->uniqueFieldGroupTitles($fieldGroups);

        $plan = [
            'caravan_plan' => 1,
            'source'      => [
                'site'           => $this->bundle->sourceSite(),
                'name'           => (string) ($manifest['site']['name'] ?? ''),
                'format_version' => (string) ($manifest['format_version'] ?? ''),
                'generated_at'   => (string) ($manifest['generated_at'] ?? ''),
                'timezone'       => (string) ($manifest['site']['timezone'] ?? '+00:00'),
                'no_pii'         => ! empty($manifest['options']['no_pii']),
                'multilingual'   => is_string($manifest['detected']['multilingual'] ?? null) ? $manifest['detected']['multilingual'] : null,
            ],
            'options' => [
                'existing' => $this->existing,
            ],
            'statuses' => $statuses,
            'members'  => [
                'strategy'           => 'match-or-assign',
                'fallback_member_id' => $this->firstSuperAdmin(),
                'role_id'            => 5,
            ],
            'upload_destination' => [
                'name'              => $uploadName,
                'server_path'       => '{base_path}uploads/wp/',
                'url'               => '{base_url}uploads/wp/',
                'reuse_existing_id' => $uploadReuse,
            ],
            'category_groups'         => $taxonomies,
            'channels'                => $channels,
            'field_groups'            => $fieldGroups,
            'unassigned_field_groups' => $unassigned,
            'seo'                     => $seo,
            'redirects'               => [
                'enabled' => false,
                'status'  => 301,
                'note'    => 'Off by default. Patterns mirror the WordPress URLs, so a site built to match them needs no redirects; turn this on after setting the EE URL patterns.',
            ] + $this->pluginRedirects(),
            'content'                 => [
                'builder_html'    => 'clean',
                'links'           => 'rewrite',
                'forms'           => 'keep',
                'body_editor'     => $this->bodyEditor(),
                'flexible'        => 'fluid',
                'builder_layout'  => \BisonDigital\Caravan\Import\PageCraft::installed() && array_sum(array_column($stats, 'builder')) ? 'pagecraft' : 'none',
                'builder_entries' => array_sum(array_column($stats, 'builder')),
                'form_entries'    => array_sum(array_column($stats, 'forms')),
                'note'            => 'builder_html: "clean" turns page-builder output into plain HTML (headings, text, images, links; the original is kept in the hidden {channel}_builder_html field) or "keep". links: "rewrite" points links to imported entries at their new URLs (site-relative) or "keep". forms: "keep" leaves WordPress forms in the content (they cannot submit after the move; the report lists them) or "remove". body_editor: "mason" puts bodies in a Mason field (when the Mason add-on is installed: text, headings, lists, tables, images and links stay editable; embedded players become Embed bricks; from bundle format 1.3, galleries, columns, covers, media and text, buttons and files become bricks) or "rte" in a Rich Text Editor field. builder_layout: "pagecraft" also puts page-builder entries\' layout into a PageCraft field ({channel}_layout: one PageCraft section per builder section, text, images and links editable; when the PageCraft add-on is installed) or "none". flexible: "fluid" makes each ACF flexible content field a Fluid field (a field group per layout) or "mason" a Mason field (a brick per layout, when the Mason add-on is installed).',
            ],
        ] + $this->commentsPlan() + $this->structurePlan($types, $channels) + $this->templatesPlan($channels) + $this->attachmentPages() + [
            'skip_entries'            => [
                'entries' => $this->skippedEntries($stats),
                'note'    => 'Entries left out of the import: WooCommerce\'s shop, cart, checkout and account pages are its own store screens, which EE has no equivalent for (products, when the bundle has them, import as a channel of their own). Remove one to import it anyway.',
            ],
            'password_protected'      => [
                'status' => 'closed',
                'note'   => 'Entries password-protected in WordPress. EE has no per-entry password: "closed" keeps them off the site, "open" publishes them. Private and draft entries keep their own status.',
            ],
            'not_mapped'              => $notMapped,
        ];

        return $plan;
    }

    /**
     * The URL pattern that reproduces WordPress's own URLs for a post type, so the default
     * is "no redirects needed".
     */
    public static function defaultPattern(array $pt, string $channel, string $permalinkStructure): string
    {
        $slug = trim((string) ($pt['rewrite_slug'] ?? ''), '/');
        if ($pt['name'] === 'post' && $permalinkStructure !== '') {
            $map = ['%year%' => '{year}', '%monthnum%' => '{month}', '%day%' => '{day}', '%postname%' => '{url_title}', '%post_id%' => '{entry_id}', '%category%' => '{category}'];
            $pattern = strtr($permalinkStructure, $map);
            if (! preg_match('/%[a-z_]+%/', $pattern) && (str_contains($pattern, '{url_title}') || str_contains($pattern, '{entry_id}'))) {
                return '/' . trim($pattern, '/');
            }
        }
        if (! empty($pt['hierarchical'])) {
            return '/' . ($slug !== '' ? $slug . '/' : '') . '{parent_path}{url_title}';
        }

        return '/' . ($slug !== '' ? $slug : $channel) . '/{url_title}';
    }

    // ---------------------------------------------------------------- scanning

    /**
     * One streaming pass over every entry file.
     *
     * @return array<string, array>
     */
    /**
     * Embeds WordPress had not cached when the bundle was made: the export never fetches one, so
     * `rendered` has the plain link (bundle `content.embeds[].resolved` null).
     *
     * @return string[] their URLs
     */
    public static function unresolvedEmbeds(array $e): array
    {
        $out = [];
        foreach ((array) ($e['content']['embeds'] ?? []) as $m) {
            if (($m['resolved'] ?? null) === null && ! empty($m['url'])) {
                $out[] = (string) $m['url'];
            }
        }

        return $out;
    }

    private function scanEntries(): array
    {
        $out = [];
        foreach ($this->bundle->contentTypes() as $type) {
            $s = [
                'statuses' => [], 'body' => 0, 'excerpt' => 0, 'featured' => 0, 'parent' => 0,
                'sticky' => 0, 'comments_open' => 0, 'template' => 0, 'password' => 0, 'seo' => 0,
                'builder' => 0, 'render_errors' => 0, 'embeds' => 0, 'meta_other' => [], 'field_names' => [], 'seo_fallback' => [], 'forms' => 0, 'shop' => [],
            ];
            $shopPages = array_flip(array_filter(array_map('intval', (array) ($this->bundle->manifest()['site']['woocommerce_pages'] ?? []))));
            $cursor = $this->bundle->cursor("content/{$type}.ndjson");
            while (($e = $cursor->next()) !== null) {
                $s['statuses'][$e['status']] = ($s['statuses'][$e['status']] ?? 0) + 1;
                // Builder pages have no raw content (it lives in the builder's own data), only rendered HTML.
                $s['body'] += (($e['content']['raw'] ?? '') !== '' || ($e['content']['rendered'] ?? '') !== '') ? 1 : 0;
                $s['excerpt'] += ($e['excerpt'] ?? '') !== '' ? 1 : 0;
                $s['featured'] += ! empty($e['featured_media']) ? 1 : 0;
                $s['parent'] += ! empty($e['parent']) ? 1 : 0;
                $s['sticky'] += ! empty($e['sticky']) ? 1 : 0;
                $s['comments_open'] += ($e['comment_status'] ?? '') === 'open' ? 1 : 0;
                $s['template'] += ! in_array($e['template'] ?? null, [null, '', 'default'], true) ? 1 : 0;
                $s['password'] += ! empty($e['password_protected']) ? 1 : 0;
                $s['seo'] += ! empty($e['seo']) ? 1 : 0;
                $s['forms'] += \BisonDigital\Caravan\Import\Forms::find((string) ($e['content']['rendered'] ?? ''), (array) ($e['content']['shortcodes_used'] ?? [])) ? 1 : 0;
                foreach (\BisonDigital\Caravan\Import\SeoImporter::FALLBACKS as $source => $keys) {
                    if (array_intersect(array_merge($keys['title'], $keys['description']), array_keys((array) ($e['meta_other'] ?? [])))) {
                        $s['seo_fallback'][$source] = ($s['seo_fallback'][$source] ?? 0) + 1;
                    }
                }
                $s['builder'] += str_starts_with((string) ($e['content']['format'] ?? ''), 'builder:') ? 1 : 0;
                $s['render_errors'] += ! empty($e['content']['render_error']) ? 1 : 0;
                $s['embeds'] += count(self::unresolvedEmbeds($e));
                if (($shop = self::shopPage($e, $shopPages)) !== null) {
                    $s['shop'][] = ['id' => (int) $e['id'], 'post_type' => $type, 'title' => (string) ($e['title'] ?? ''), 'why' => "WooCommerce {$shop} page"];
                }
                foreach (array_keys((array) ($e['meta_other'] ?? [])) as $key) {
                    $s['meta_other'][$key] = ($s['meta_other'][$key] ?? 0) + 1;
                }
                foreach ((array) ($e['fields'] ?? []) as $name => $v) {
                    if (($v['value'] ?? null) !== null) {
                        $s['field_names'][$name] = true;
                    }
                }
            }
            ksort($s['statuses']);
            ksort($s['meta_other']);
            $out[$type] = $s;
        }

        return $out;
    }

    /**
     * Which WooCommerce page an entry is, or null: by the manifest's page IDs (format 1.2), else
     * by the block or shortcode that makes it one (older bundles; the shop page has neither).
     *
     * @param array<int, string> $shopPages entry ID → role (flipped manifest site.woocommerce_pages)
     */
    private static function shopPage(array $e, array $shopPages): ?string
    {
        if (isset($shopPages[(int) $e['id']])) {
            return self::WOOCOMMERCE_PAGES[$shopPages[(int) $e['id']]] ?? (string) $shopPages[(int) $e['id']];
        }
        $blocks = (array) ($e['content']['blocks_used'] ?? []);
        $codes = (array) ($e['content']['shortcodes_used'] ?? []);
        foreach (['cart' => 'cart', 'checkout' => 'checkout', 'my_account' => 'account'] as $k => $role) {
            if (in_array('woocommerce/' . str_replace('_', '-', $k), $blocks, true) || in_array('woocommerce_' . $k, $codes, true)) {
                return $role;
            }
        }

        return null;
    }

    /**
     * The WordPress site's own redirects (bundle format 1.2: redirects.ndjson, from Redirection).
     * On by default and apart from redirects.enabled: they were live on the old site whatever
     * the URL patterns are here.
     */
    private function pluginRedirects(): array
    {
        $n = $this->bundle->hasFile('redirects.ndjson') ? $this->bundle->count('redirects') : 0;

        return $n ? ['plugin' => [
            'import' => true,
            'count'  => $n,
            'note'   => 'Redirects kept by a WordPress redirect plugin (Redirection). Plain ones are imported, each with its own status code, even with redirects.enabled off; patterns and conditional ones are listed in the report.',
        ]] : [];
    }

    /** @return array[] the plan's skip_entries.entries */
    private function skippedEntries(array $stats): array
    {
        $out = [];
        foreach ($stats as $st) {
            array_push($out, ...$st['shop']);
        }

        return $out;
    }

    private function termCounts(): array
    {
        $counts = [];
        $cursor = $this->bundle->cursor('terms.ndjson');
        while (($t = $cursor->next()) !== null) {
            $counts[$t['taxonomy']] = ($counts[$t['taxonomy']] ?? 0) + 1;
        }

        return $counts;
    }

    private function taxTypes(array $schema, string $taxonomy): array
    {
        foreach ((array) $schema['taxonomies'] as $t) {
            if ($t['name'] === $taxonomy) {
                return (array) $t['object_types'];
            }
        }

        return [];
    }

    /**
     * Number of images with an attachment page (bundle format 1.1): their links in content
     * point at the files, and with redirects on the old pages redirect to them. Absent for 1.0.
     */
    private function attachmentPages(): array
    {
        if (($this->bundle->manifest()['format_version'] ?? '1.0') === '1.0') {
            return [];
        }
        $n = 0;
        $cursor = $this->bundle->cursor('media.ndjson');
        while (($m = $cursor->next()) !== null) {
            $n += ! empty($m['attachment_page']) ? 1 : 0;
        }
        $cursor->close();

        return ['attachment_pages' => $n];
    }

    /**
     * plan.comments, only for bundles that carry comments (format 1.1): a 1.0 bundle's plan
     * stays exactly as it was.
     */
    private function commentsPlan(): array
    {
        if (! $this->bundle->hasFile('comments.ndjson')) {
            return [];
        }
        $n = $this->bundle->count('comments');
        $available = \BisonDigital\Caravan\Import\CommentImporter::available();

        return ['comments' => [
            'import'   => $n > 0 && $available,
            'entries'  => $n,
            'statuses' => ['approved' => 'o', 'pending' => 'p', 'spam' => null, 'trash' => null],
            'types'    => ['comment', 'pingback', 'trackback'],
            'note'     => ! $available ? 'The Comment module is not installed, so comments are not imported.'
                : 'Comments go into EE\'s Comment module: statuses map WordPress → EE (o open, p pending, c closed, s spam; null skips). EE comments are flat: replies become comments on the same entry.',
        ]];
    }

    /**
     * plan.structure, only for bundles with menus (format 1.1), so a 1.0 bundle's plan is
     * unchanged. On when Structure is installed and a hierarchical post type has entries.
     *
     * @param array<string, array> $types    Post types in the bundle.
     * @param array[]              $channels Planned channels.
     */
    private function structurePlan(array $types, array $channels): array
    {
        if (! $this->bundle->hasFile('menus.ndjson')) {
            return [];
        }
        $available = \BisonDigital\Caravan\Import\StructureTree::available();
        $imported = array_column(array_filter($channels, fn ($c) => ! empty($c['import']) && $c['entries'] > 0), 'post_type');
        $pageTypes = array_values(array_filter($imported, fn ($t) => ! empty($types[$t]['hierarchical'])));

        // The listing parent for posts: WordPress's posts page, else a page at the posts' permalink base.
        $reading = (array) ($this->bundle->manifest()['site']['reading'] ?? []);
        $listings = [];
        if (in_array('post', $imported, true) && in_array('page', $pageTypes, true)) {
            $postsPage = (int) ($reading['page_for_posts'] ?? 0);
            if (! $postsPage) {
                $base = trim((string) preg_replace('#%[a-z_]+%.*$#', '', (string) ($this->bundle->manifest()['site']['permalink_structure'] ?? '')), '/');
                if ($base !== '') {
                    $cursor = $this->bundle->cursor('content/page.ndjson');
                    while (($e = $cursor->next()) !== null) {
                        if (trim((string) parse_url((string) ($e['permalink'] ?? ''), PHP_URL_PATH), '/') === $base) {
                            $postsPage = (int) $e['id'];
                        }
                    }
                    $cursor->close();
                }
            }
            if ($postsPage) {
                $listings['post'] = $postsPage;
            }
        }

        // Templates: what the site already uses for Structure pages and listings (one that still
        // exists), else the starter templates when Caravan will create them.
        $pre = ee()->db->dbprefix;
        $starter = ! empty($this->templatesPlan($channels)['templates']['create']);
        // Not a starter template Caravan wrote for another WordPress site: it shows that site's
        // fields, so this site's pages would render empty. Its own starter templates instead.
        $tpl = function (string $role) use ($pre, $starter) {
            $id = (int) ee()->db->query("SELECT sc.template_id FROM {$pre}structure_channels sc JOIN {$pre}templates t ON t.template_id = sc.template_id WHERE sc.site_id = ? AND sc.type = ? LIMIT 1", [$this->siteId, $role])->row('template_id');
            $foreign = $id && ee()->db->where('kind', 'template')->where('ee_id', $id)->where('created_by_caravan', 1)
                ->where('source_site !=', $this->bundle->sourceSite())->count_all_results(CARAVAN_TABLE_PREFIX . 'ids');

            return $foreign && $starter ? 0 : $id;
        };
        $main = $this->mainMenu();

        return ['structure' => [
            'enabled'             => $available && $pageTypes !== [],
            'page_channels'       => $pageTypes,
            'listings'            => (object) $listings,
            'main_menu'           => $main,
            'template_id'         => $tpl('page') ?: ($starter ? 'starter' : 0),
            'listing_template_id' => $tpl('listing') ?: ($starter ? 'starter' : 0),
            'hide_unlisted'       => true,
            'note'                => ! $available ? 'Structure is not installed: pages keep the plan\'s URL patterns.'
                : 'Pages go into Structure: the front page as home (/), then the main menu\'s pages in its order and nesting, then the rest under their WordPress parents' . ' (hidden from navigation when hide_unlisted). listings: post type → WordPress page ID it is listed under. template_id / listing_template_id: a template ID, "starter" (the starter templates) or 0 (none: pages 404 until one is set in Structure).',
        ]];
    }

    /**
     * plan.templates and plan.menus (format 1.1 bundles only, so a 1.0 bundle's plan is unchanged):
     * starter templates in a new group, when there is something to show and the name is free;
     * a snippet for each menu other than the main one.
     *
     * @param array[] $channels Planned channels.
     */
    private function templatesPlan(array $channels): array
    {
        if (! $this->bundle->hasFile('menus.ndjson')) {
            return [];
        }
        $groups = $this->column("SELECT group_id, group_name FROM {pre}template_groups WHERE site_id = {$this->siteId}", 'group_id', 'group_name');
        $owned = $this->ownedId('template_group', 'starter');
        if ($owned !== null && isset($groups[$owned])) {
            $name = (string) $groups[$owned];
        } else {
            $taken = array_map('strtolower', array_values($groups));
            $name = 'site';
            for ($n = 2; in_array($name, $taken, true); $n++) {
                $name = 'site_' . $n;
            }
        }
        $hasDefault = (int) ee()->db->where(['site_id' => $this->siteId, 'is_site_default' => 'y'])->count_all_results('template_groups') > 0;
        $ownDefault = $owned !== null && (int) ee()->db->where(['group_id' => $owned, 'is_site_default' => 'y'])->count_all_results('template_groups') > 0;
        $any = (bool) array_filter($channels, fn ($c) => ! empty($c['import']) && $c['entries'] > 0);

        return [
            'templates' => [
                'create'       => $any,
                'group'        => $name,
                'make_default' => ! $hasDefault || $ownDefault,
                'note'         => 'Starter templates: a plain template group so imported pages, posts and other entries display straight away. Caravan updates them on re-import and removes them on undo only while nobody has edited them. make_default: the group becomes the site default (only when the site has none), so entries at /{url_title} can be shown.',
            ],
            'menus' => [
                'snippets' => true,
                'note'     => 'snippets: each WordPress menu other than the main one becomes an EE snippet {caravan_menu_<name>} with the new URLs.',
            ],
        ];
    }

    /**
     * The menu WordPress shows as the main one: assigned to a primary/header location, else the
     * header area of a block theme, else WordPress's fallback, else named like a main menu, else
     * the one with the most entry links.
     *
     * @return array{id: int, source: string, name: string, why: string}|null
     */
    private function mainMenu(): ?array
    {
        $menus = [];
        $cursor = $this->bundle->cursor('menus.ndjson');
        while (($m = $cursor->next()) !== null) {
            $menus[] = $m;
        }
        $cursor->close();
        $rules = [
            'assigned to the primary location' => fn ($m) => (bool) array_intersect(array_map('strtolower', $m['locations']), ['primary', 'main', 'main-menu', 'primary-menu', 'menu-1', 'top', 'header-menu']),
            'shown in the header'              => fn ($m) => in_array('header', $m['locations'], true),
            'WordPress\'s fallback navigation' => fn ($m) => in_array('fallback', $m['locations'], true),
            'named like a main menu'           => fn ($m) => (bool) preg_match('/\b(main|primary|header|top)\b/i', (string) $m['name']),
        ];
        foreach ($rules as $why => $test) {
            foreach ($menus as $m) {
                if ($m['items'] && $test($m)) {
                    return ['id' => $m['id'], 'source' => $m['source'], 'name' => $m['name'], 'why' => $why];
                }
            }
        }
        usort($menus, fn ($a, $b) => count(array_filter($b['items'], fn ($i) => $i['kind'] === 'entry')) <=> count(array_filter($a['items'], fn ($i) => $i['kind'] === 'entry')));

        return $menus && $menus[0]['items'] ? ['id' => $menus[0]['id'], 'source' => $menus[0]['source'], 'name' => $menus[0]['name'], 'why' => 'the most links to entries'] : null;
    }

    // ---------------------------------------------------------------- names

    /**
     * Whether a post type's channel starts switched on, and why not when it doesn't.
     *
     * @return array{import: bool, why: ?string}
     */
    public static function defaultImport(array $pt): array
    {
        if (in_array($pt['name'], self::BUILDER_TEMPLATE_TYPES, true)) {
            return ['import' => false, 'why' => 'page-builder templates, not site content'];
        }
        if (empty($pt['public'])) {
            return ['import' => false, 'why' => 'not public in WordPress (plugin data)'];
        }

        return ['import' => true, 'why' => null];
    }

    /** Names to try, in order: the WordPress label, then its slug made readable. */
    private static function candidates(string $label, string $slug, int $max): array
    {
        $readable = ucwords(trim(preg_replace('/[_-]+/', ' ', $slug)));
        $out = [];
        foreach ([$label, $readable] as $c) {
            $c = mb_substr(trim($c), 0, $max);
            if ($c !== '' && ! in_array(mb_strtolower($c), array_map('mb_strtolower', $out), true)) {
                $out[] = $c;
            }
        }

        return $out ?: ['Untitled'];
    }

    /** "Label 2", "Label 3"… the first not used in this plan and not an existing name. */
    private static function numbered(string $label, array $used, array $existing, int $max): string
    {
        for ($i = 2; ; $i++) {
            $c = mb_substr(trim($label) ?: 'Untitled', 0, $max - strlen(" {$i}")) . " {$i}";
            if (! isset($used[mb_strtolower($c)]) && self::find($existing, $c) === null) {
                return $c;
            }
        }
    }

    /** ID of the existing object with this name (EE compares names case-insensitively). */
    private static function find(array $idToName, string $name): ?int
    {
        foreach ($idToName as $id => $existing) {
            if (mb_strtolower((string) $existing) === mb_strtolower($name)) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * EE field group names are unique per site. A group an earlier import created (or the
     * existing group the import will adopt by short name) keeps its name; others get a free one.
     */
    private function uniqueFieldGroupTitles(array $fieldGroups): array
    {
        $names = $this->column("SELECT group_id, group_name FROM {pre}field_groups WHERE site_id IN (0, {$this->siteId})", 'group_id', 'group_name');
        $byShort = $this->column("SELECT group_id, short_name FROM {pre}field_groups WHERE site_id IN (0, {$this->siteId})", 'short_name', 'group_id');
        $used = [];
        $pick = function (string $key, string $short, string $title) use ($names, $byShort, &$used): string {
            $owned = $this->ownedId('field_group', $key) ?? (isset($byShort[$short]) ? (int) $byShort[$short] : null);
            if ($owned !== null && isset($names[$owned])) {
                $title = (string) $names[$owned];
            } else {
                $free = null;
                foreach ([mb_substr($title, 0, 50), mb_substr($title . ' – ' . $short, 0, 50)] as $candidate) {
                    if (! isset($used[mb_strtolower($candidate)]) && self::find($names, $candidate) === null) {
                        $free = $candidate;
                        break;
                    }
                }
                $title = $free ?? self::numbered($title, $used, $names, 50);
            }
            $used[mb_strtolower($title)] = true;

            return $title;
        };
        foreach ($fieldGroups as &$g) {
            $g['title'] = $pick($g['key'], (string) $g['short_name'], (string) $g['title']);
            // Fluid fields create one EE field group per layout: those names must be free too.
            foreach ($g['fields'] as &$spec) {
                foreach ($spec['layouts'] ?? [] as $i => $layout) {
                    if (isset($layout['group']['title'])) {
                        $spec['layouts'][$i]['group']['title'] = $pick($spec['key'] . '/' . $layout['name'], (string) $layout['group']['short_name'], (string) $layout['group']['title']);
                    }
                }
            }
            unset($spec);
        }
        unset($g);

        return $fieldGroups;
    }

    private function loadExisting(): void
    {
        $owned = [];
        foreach ($this->identityRows('field') as $row) {
            $owned[(int) $row['ee_id']] = true;
        }
        $rows = ee()->db->select('field_id, field_name')->where('site_id', $this->siteId)->or_where('site_id', 0)->get('channel_fields')->result_array();
        foreach ($rows as $row) {
            if (! isset($owned[(int) $row['field_id']])) {
                $this->foreignFields[$row['field_name']] = true;
            }
        }
        foreach ((array) ee()->config->loadFile('reserved_field_names') as $word) {
            $this->reserved[strtolower((string) $word)] = true;
        }
    }

    /**
     * A unique EE field short name for a hint: not used by a field Caravan doesn't own, not
     * reserved, not allocated earlier in this plan.
     */
    private function allocate(string $hint): string
    {
        $base = FieldTypeMap::shortName($hint);
        $candidate = $base;
        for ($i = 2; isset($this->foreignFields[$candidate]) || isset($this->reserved[$candidate]) || isset($this->allocated[$candidate]); $i++) {
            $candidate = FieldTypeMap::shortName($base . '_' . $i);
        }
        $this->allocated[$candidate] = true;

        return $candidate;
    }

    private function groupShortName(string $hint): string
    {
        return FieldTypeMap::shortName($hint);
    }

    /** Bodies go into Mason when it is installed, else the Rich Text Editor. */
    private function bodyEditor(): string
    {
        return \BisonDigital\Caravan\Import\Mason::installed() ? 'mason' : 'rte';
    }

    private function coreSpec(string $groupKey, string $hint, string $label, string $type, array $source, array $settings = []): array
    {
        $spec = [
            'name'     => $this->allocate($hint),
            'label'    => $label,
            'type'     => $type,
            'acf_type' => null,
            'acf_key'  => null,
            'source'   => $source,
            'required' => false,
            'instructions' => '',
            'settings' => $settings,
            'fallback' => null,
        ];

        return $this->keyed($spec, $groupKey);
    }

    /**
     * Give a spec (and its layouts' fields) the stable key the identity map uses.
     */
    private function keyed(array $spec, string $groupKey): array
    {
        $src = $spec['source'];
        $spec = ['key' => $groupKey . '/' . (isset($src['core']) ? $src['core'] : (isset($src['meta']) ? 'meta.' . $src['meta'] : implode('.', $src['path']) . (isset($src['part']) ? '#' . $src['part'] : '')))] + $spec;
        foreach ($spec['layouts'] ?? [] as $i => $layout) {
            foreach ($layout['fields'] as $j => $field) {
                $spec['layouts'][$i]['fields'][$j] = $this->keyed($field, $spec['key'] . '/' . $layout['name']);
            }
        }

        return $spec;
    }

    // ---------------------------------------------------------------- db helpers

    private function ownedId(string $kind, string $sourceId): ?int
    {
        return (new IdentityMap($this->bundle->sourceSite()))->eeId($kind, $sourceId);
    }

    private function identityRows(string $kind): array
    {
        return ee()->db->where('source_site', $this->bundle->sourceSite())->where('kind', $kind)->get(CARAVAN_TABLE_PREFIX . 'ids')->result_array();
    }

    private function column(string $sql, string $key, string $value): array
    {
        $out = [];
        foreach (ee()->db->query(str_replace('{pre}', ee()->db->dbprefix, $sql))->result_array() as $row) {
            $out[$row[$key]] = $row[$value];
        }

        return $out;
    }

    private function firstSuperAdmin(): int
    {
        $row = ee()->db->select('member_id')->where('role_id', 1)->order_by('member_id')->limit(1)->get('members')->row();

        return $row ? (int) $row->member_id : 1;
    }
}
