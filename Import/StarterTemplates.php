<?php

namespace BisonDigital\Caravan\Import;

use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Plan\Plan;

/**
 * Starter templates (plan.templates): a small template group, so a site that had no templates
 * shows its imported content straight away. Sources are in starter/, filled in from the plan's
 * channel and field names.
 *
 * - `_layout`  page shell: the main menu ({exp:structure:nav}) and the footer menu's snippet
 * - `page`     Structure pages, with the entries of a Structure listing under them
 * - `entry`    one entry found from the URL (entries of a Structure listing)
 * - `index`    the default group's index: entries at /{url_title} (only with Strict URLs off), and
 *   "page not found" for every address EE does not know
 * - three per channel at /{prefix}/{url_title}: `{prefix}` lists it at /{prefix},
 *   `{prefix}_pages` is the list's page 2 on (/{prefix}/P20) and `{prefix}_entry` shows each entry, through template routes, so they work whatever the
 *   Strict URLs setting
 * - `archive_{base}` (and `_2`, `_3`… per depth) category and tag archives at their WordPress
 *   URLs, /category/{parent}/{category} (see TermArchives)
 * - `list_{path}` (and `_pages`) a content type's archive at its WordPress URL, when the type has
 *   no list of its own above (see TypeArchives)
 *
 * Created through EE's models, never raw SQL (EE writes the files and caches). Each template's
 * hash is kept in the identity map: a template someone has edited since is never updated or
 * deleted again (re-import and undo report it instead).
 */
final class StarterTemplates
{
    private Context $ctx;
    private array $plan;

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
        $this->plan = (array) ($ctx->plan->get('templates') ?? []);
    }

    public static function enabled(Plan $plan): bool
    {
        return ! empty(((array) $plan->get('templates', []))['create']);
    }

    /**
     * What the plan gives a template for, worked out from the plan alone (dry run and import agree).
     *
     * @return array{group: string, page: bool, entry: string[], root: string[], routed: array<string, array>, archives: array<string, array>, type_archives: array<string, array>, layout_footer: ?string, templates: string[], routes: array<string, string>, none: string[]}
     */
    public static function layout(Plan $plan, ?BundleReader $bundle = null): array
    {
        $structure = (array) $plan->get('structure', []);
        $structureOn = ! empty($structure['enabled']) && StructureTree::available();
        $pages = $structureOn ? (array) ($structure['page_channels'] ?? []) : [];
        $listed = $structureOn ? array_keys((array) ($structure['listings'] ?? [])) : [];
        $out = ['group' => (string) (((array) $plan->get('templates', []))['group'] ?? 'site'), 'page' => (bool) $pages, 'entry' => [], 'root' => [], 'routed' => [], 'archives' => [], 'type_archives' => [], 'layout_footer' => null, 'none' => [], 'pages' => $pages, 'listed' => $listed];
        foreach ($plan->channels() as $c) {
            if (in_array($c['post_type'], $pages, true)) {
                continue;
            }
            $pattern = (string) ($c['url_pattern'] ?? '');
            if (in_array($c['post_type'], $listed, true)) {
                $out['entry'][] = $c['post_type'];
            } elseif ($pattern === '/{url_title}') {
                $out['root'][] = $c['post_type'];
            } elseif (preg_match('#^/([a-z0-9][a-z0-9_-]*)/\{url_title\}$#i', $pattern, $m) && ! isset($out['routed'][strtolower($m[1])])) {
                $out['routed'][strtolower($m[1])] = $c;
            } else {
                $out['none'][] = $c['post_type'];
            }
        }
        if ($bundle) {
            $out['archives'] = TermArchives::planned($plan, $bundle);
            $out['type_archives'] = TypeArchives::planned($plan, $bundle, $out['routed']);
            foreach (MenuSnippets::planned($plan, $bundle) as $s) {
                if (in_array('footer', array_map('strtolower', (array) $s['locations']), true) || str_contains(strtolower((string) $s['menu']), 'footer')) {
                    $out['layout_footer'] = $s['name'];
                    break;
                }
            }
        }
        $names = ['_layout'];
        if ($out['page']) {
            $names[] = 'page';
        }
        if ($out['entry']) {
            $names[] = 'entry';
        }
        // Always, when the group is the site's default: with Strict URLs off EE sends every address
        // it does not know here, and without a template it answers with a blank page (status 200).
        if (! empty(((array) $plan->get('templates', []))['make_default'])) {
            $names[] = 'index';
        }
        $routes = [];
        foreach (array_keys($out['routed']) as $prefix) {
            $names[] = self::routedName($prefix);
            $names[] = self::routedName($prefix) . '_pages';
            $names[] = self::routedName($prefix) . '_entry';
            $routes[self::routedName($prefix)] = '/' . $prefix;
            $routes[self::routedName($prefix) . '_pages'] = '/' . $prefix . '/{page:pagination}';
            $routes[self::routedName($prefix) . '_entry'] = '/' . $prefix . '/{url_title}';
        }
        foreach ($out['archives'] as $a) {
            for ($d = 1; $d <= $a['depth']; $d++) {
                $names[] = $n = TermArchives::templateName($a['base'], $d);
                $routes[$n] = TermArchives::route($a['base'], $d);
            }
        }
        foreach ($out['type_archives'] as $type => $a) {
            if (! $a['own']) {
                continue;
            }
            if (in_array($a['template'], $names, true)) {
                unset($out['type_archives'][$type]);
                continue;
            }
            array_push($names, $a['template'], $a['template'] . '_pages');
            $routes[$a['template']] = '/' . $a['new'];
            $routes[$a['template'] . '_pages'] = '/' . $a['new'] . '/{page:pagination}';
        }
        $out['templates'] = $names;
        $out['routes'] = $routes;

        return $out;
    }

    /** Whether a post type's entries stay at /{url_title}: shown by the index template, not by a route or Structure. */
    public static function atRoot(Plan $plan, string $type): bool
    {
        return in_array($type, self::layout($plan)['root'], true);
    }

    /** The starter template's EE ID ('page', 'entry'…), or 0. */
    public static function templateId(Context $ctx, string $name): int
    {
        return (int) $ctx->map->eeId('template', $name);
    }

    /** The phase: create or update the group and its templates. */
    public function build(): void
    {
        if (empty($this->plan['create'])) {
            return;
        }
        $layout = self::layout($this->ctx->plan, $this->ctx->bundle);
        $group = $this->group($layout['group']);
        if (! $group) {
            return;
        }
        $sources = $this->sources($layout);
        foreach ($sources as $name => $src) {
            $this->write($group, $name, $src[0], $src[1], $src[2] ?? 0);
        }
        // Starter templates the plan no longer needs (re-import after a plan change).
        $stale = array_filter($this->ctx->map->rows('template'), fn ($r) => ! isset($sources[$r['source_id']]));
        if ($stale) {
            self::undo($stale, [], fn () => null);
            foreach ($stale as $r) {
                if (! ee('Model')->get('Template', $r['ee_id'])->count()) {
                    $this->ctx->map->forget('template', $r['source_id']);
                    $this->ctx->report->count('templates', 'starter templates no longer needed, removed');
                } else {
                    $this->ctx->report->note('starter templates', "{$group->group_name}/{$r['source_id']} is no longer needed by the plan but was edited: left as it is");
                }
            }
        }
        if ($layout['root'] && ! in_array('index', $layout['templates'], true)) {
            $this->ctx->report->note('starter templates', 'entries at /{url_title} (' . implode(', ', $layout['root']) . ') need the default template group\'s index template: this site\'s default group is not Caravan\'s');
        }
        if ($layout['none']) {
            $this->ctx->report->note('starter templates', 'channels without a starter template (their URL pattern needs one of your own): ' . implode(', ', $layout['none']));
        }
    }

    /**
     * Structure's nav lists the whole tree; the site's own top-level pages (ones this import did
     * not create) have their own templates or none, so the starter menu leaves them out.
     */
    private function navExclude(): string
    {
        $ours = [];
        foreach ($this->ctx->map->rows('entry') as $r) {
            $ours[$r['ee_id']] = true;
        }
        $ids = [];
        $rows = ee()->db->select('entry_id')->where('parent_id', 0)->where('entry_id >', 0)->where('site_id', $this->ctx->siteId)
            ->order_by('lft')->get('structure')->result_array();
        foreach ($rows as $r) {
            if (! isset($ours[(int) $r['entry_id']])) {
                $ids[] = (int) $r['entry_id'];
            }
        }

        return $ids ? ' exclude="' . implode('|', $ids) . '"' : '';
    }

    /** @return array<string, array{0: string, 1: ?string}> name → [template data, route] */
    private function sources(array $layout): array
    {
        $group = $layout['group'];
        $structureOn = ! empty($this->ctx->plan->get('structure')['enabled']) && StructureTree::available();
        $comments = $this->comments();
        $out = [];
        $out['_layout'] = [self::fill('_layout', [
            'MAIN_NAV'   => $structureOn ? '<nav>{exp:structure:nav max_depth="2" show_depth="2" current_class="here"' . $this->navExclude() . '}</nav>' : '',
            'FOOTER_NAV' => $layout['layout_footer'] ? '<nav>{' . $layout['layout_footer'] . '}</nav>' : '',
        ]), null];
        if ($layout['page']) {
            $types = (array) ($this->ctx->plan->get('structure')['page_channels'] ?? []);
            $out['page'] = [self::fill('page', ['GROUP' => $group, 'PAGE_FIELDS' => $this->branches($types, false), 'COMMENTS' => $comments]), null];
        }
        if ($layout['entry']) {
            $out['entry'] = [self::fill('entry', [
                'ENTRY_PURPOSE' => 'One entry found from the URL: Structure listing entries',
                'GROUP'         => $group,
                'ENTRY_PARAMS'  => 'dynamic="yes"',
                'ENTRY_BRANCHES' => $this->branches($layout['entry'], true),
                'COMMENTS'      => $comments,
            ]), null];
        }
        if (in_array('index', $layout['templates'], true) && ! $layout['root']) {
            $out['index'] = [self::fill('index', ['GROUP' => $group]), null];
        } elseif (in_array('index', $layout['templates'], true)) {
            $channels = array_values(array_filter(array_map(fn ($t) => $this->ctx->plan->channel($t)['name'] ?? null, $layout['root'])));
            $out['index'] = [self::fill('entry', [
                'ENTRY_PURPOSE' => 'The default group\'s index: with Strict URLs off, EE sends /{url_title} here',
                'GROUP'         => $group,
                'ENTRY_PARAMS'  => 'channel="' . implode('|', $channels) . '" url_title="{segment_1}" dynamic="no"',
                'ENTRY_BRANCHES' => $this->branches($layout['root'], true),
                'COMMENTS'      => $comments,
            ]), null];
        }
        foreach ($layout['routed'] as $prefix => $c) {
            $values = [
                'GROUP'         => $group,
                'CHANNEL'       => $c['name'],
                'CHANNEL_TITLE' => (string) ($c['title'] ?? $c['name']),
                'PREFIX'        => $prefix,
                'LIST_FIELDS'   => ($f = $this->field($c['post_type'], 'excerpt')) ? '{' . $f . '}' : '',
                'ENTRY_FIELDS'  => $this->fields($c['post_type'], true),
                'COMMENTS'      => $comments,
            ];
            // Three routes: EE's optional route segments still need the slash, so /project alone
            // would not match /project/{page:pagination}. The entry route comes last (order 1), or
            // it would take P20 for an entry.
            $out[self::routedName($prefix)] = [self::fill('channel-list', $values), '/' . $prefix];
            $out[self::routedName($prefix) . '_pages'] = [self::fill('channel-list', $values), '/' . $prefix . '/{page:pagination}'];
            $out[self::routedName($prefix) . '_entry'] = [self::fill('channel-entry', $values), '/' . $prefix . '/{url_title}', 1];
        }
        foreach ($layout['archives'] as $a) {
            $groupId = (int) $this->ctx->map->eeId('taxonomy', $a['taxonomy']);
            $names = array_values(array_filter(array_map(fn ($t) => $this->ctx->plan->channel($t)['name'] ?? null, $a['channels'])));
            if (! $groupId || ! $names) {
                continue;
            }
            for ($d = 1; $d <= $a['depth']; $d++) {
                $route = TermArchives::route($a['base'], $d);
                $out[TermArchives::templateName($a['base'], $d)] = [self::fill('term-archive', [
                    'TAX_TITLE' => $a['title'],
                    'ROUTE'     => $route,
                    'GROUP'     => $group,
                    'CHANNELS'  => implode('|', $names),
                    'CAT_GROUP' => $groupId,
                    'ITEM'      => $this->archiveItem($a['channels'], $layout),
                ]), $route];
            }
        }

        foreach ($layout['type_archives'] as $a) {
            if (! $a['own']) {
                continue;
            }
            $c = $this->ctx->plan->channel($a['type']);
            $src = self::fill('type-archive', [
                'GROUP'         => $group,
                'CHANNEL'       => $c['name'],
                'CHANNEL_TITLE' => (string) ($c['title'] ?? $c['name']),
                'PATH'          => $a['new'],
                'ITEM'          => $this->archiveItem([$a['type']], $layout),
            ]);
            $out[$a['template']] = [$src, '/' . $a['new']];
            $out[$a['template'] . '_pages'] = [$src, '/' . $a['new'] . '/{page:pagination}'];
        }

        return $out;
    }

    /**
     * An entry's comments, read-only, when this import brings comments into EE's Comment module.
     * The block sits inside the entry's {exp:channel:entries}, which parses first and fills in
     * {entry_id} and {comment_total}; the Comment module's own variables ({name}, {comment},
     * {comment_date}) are not channel variables, so they reach {exp:comment:entries} untouched.
     * EE comments are flat (replies were flattened on import), so they list oldest first. No
     * comment form: whether the site takes new comments is the developer's call.
     */
    private function comments(): string
    {
        if (empty($this->ctx->plan->get('comments')['import']) || ! CommentImporter::available()) {
            return '';
        }

        return <<<'EE'
            {if comment_total > 0}
            <section class="comments">
            <h2>Comments</h2>
            {exp:comment:entries entry_id="{entry_id}" dynamic="no" sort="asc" limit="500"}
            <article class="comment"><p class="meta">{name} · {comment_date format="%F %j, %Y"}</p>
            {comment}</article>
            {/exp:comment:entries}
            </section>
            {/if}
            EE;
    }

    /** One entry in an archive list: its title linked to wherever the starter templates show it. */
    private function archiveItem(array $types, array $layout): string
    {
        $item = function (string $type) use ($layout): string {
            $c = $this->ctx->plan->channel($type);
            $pattern = (string) ($c['url_pattern'] ?? '');
            $prefix = preg_match('#^/([a-z0-9][a-z0-9_-]*)/\{url_title\}$#i', $pattern, $m) ? strtolower($m[1]) : null;
            $href = match (true) {
                in_array($type, $layout['pages'], true), in_array($type, $layout['listed'], true) => '{page_url}',
                $prefix !== null && isset($layout['routed'][$prefix]) && $layout['routed'][$prefix]['post_type'] === $type => "{path='{$prefix}/{url_title}'}",
                in_array($type, $layout['root'], true) && in_array('index', $layout['templates'], true) => "{path='{url_title}'}",
                default => null,
            };
            $lines = [$href ? '<h2><a href="' . $href . '">{title}</a></h2>' : '<h2>{title}</h2>', '<p class="meta">{entry_date format="%F %j, %Y"}</p>'];
            if ($f = $this->field($type, 'excerpt')) {
                $lines[] = '{' . $f . '}';
            }

            return implode("\n", $lines);
        };
        if (count($types) === 1) {
            return $item($types[0]);
        }
        $out = [];
        foreach ($types as $type) {
            $name = $this->ctx->plan->channel($type)['name'] ?? $type;
            $out[] = '{if channel_short_name == "' . $name . '"}' . "\n" . $item($type) . "\n{/if}";
        }

        return implode("\n", $out);
    }

    public static function routedName(string $prefix): string
    {
        return in_array($prefix, ['_layout', 'page', 'entry', 'index'], true) ? $prefix . '_list' : $prefix;
    }

    /** One `{if channel_short_name == …}` branch per channel (one channel: just its fields). */
    private function branches(array $types, bool $dated): string
    {
        if (count($types) === 1) {
            return $this->fields($types[0], $dated);
        }
        $out = [];
        foreach ($types as $type) {
            $name = $this->ctx->plan->channel($type)['name'] ?? $type;
            $out[] = '{if channel_short_name == "' . $name . '"}' . "\n" . $this->fields($type, $dated) . "\n{/if}";
        }

        return implode("\n", $out);
    }

    /** Date, featured image and body for one channel's entry. */
    private function fields(string $type, bool $dated): string
    {
        $lines = [];
        $specs = $this->metaSpecs($type);
        $meta = array_map(fn ($spec) => (string) $spec['name'], $specs);
        $start = $meta['_EventStartDateUTC'] ?? null;
        if ($start !== null) {
            // An event: when it happens, not when it was published.
            $end = $meta['_EventEndDateUTC'] ?? null;
            $allDay = $meta['_EventAllDay'] ?? null;
            $line = function (string $tz) use ($start, $end, $allDay): string {
                $zone = $tz !== '' ? ' timezone="' . $tz . '"' : '';
                $when = fn (string $f) => $allDay !== null
                    ? '{if ' . $allDay . '}{' . $f . ' format="%F %j, %Y"' . $zone . '}{if:else}{' . $f . ' format="%F %j, %Y, %g:%i %a"' . $zone . '}{/if}'
                    : '{' . $f . ' format="%F %j, %Y, %g:%i %a"' . $zone . '}';

                return '<p class="meta">' . $when($start) . ($end !== null ? '{if ' . $end . '} – ' . $when($end) . '{/if}' : '') . '</p>';
            };
            // Each event in its own time zone, as WordPress shows it. EE templates show a date in the
            // site's zone unless the tag names one, and a tag parameter cannot come from a field,
            // so there is one branch per zone the events use.
            $zones = isset($meta['_EventTimezone']) ? $this->metaValues($type, '_EventTimezone', 10) : [];
            if ($zones) {
                $branches = [];
                foreach ($zones as $i => $tz) {
                    $branches[] = ($i === 0 ? '{if ' : '{if:elseif ') . $meta['_EventTimezone'] . ' == "' . $tz . '"}' . $line($tz);
                }
                $lines[] = implode("\n", $branches) . "\n{if:else}" . $line('') . '{/if}';
            } else {
                $lines[] = $line('');
            }
        } elseif ($dated) {
            $lines[] = '<p class="meta">{entry_date format="%F %j, %Y"}</p>';
        }
        // The other post meta fields (Planner::META_FIELDS): a venue, its address, a cost…
        foreach ($specs as $key => $spec) {
            if (in_array($key, ['_EventStartDateUTC', '_EventEndDateUTC', '_EventAllDay', '_EventTimezone'], true)) {
                continue;
            }
            $f = (string) $spec['name'];
            $label = htmlspecialchars((string) $spec['label'], ENT_QUOTES, 'UTF-8');
            switch ($spec['type']) {
                case 'relationship':
                    $lines[] = '{' . $f . '}<p>' . $label . ': ' . $this->related($spec) . '</p>{/' . $f . '}';
                    break;
                case 'url':
                    $lines[] = '{if ' . $f . '}<p>' . $label . ': <a href="{' . $f . '}">{' . $f . '}</a></p>{/if}';
                    break;
                case 'text':
                case 'email_address':
                    $lines[] = '{if ' . $f . '}<p>' . $label . ': {' . $f . '}</p>{/if}';
                    break;
            }
        }
        if ($f = $this->field($type, 'featured_media')) {
            $lines[] = '{' . $f . '}<p><img src="{url}" alt="{title}"></p>{/' . $f . '}';
        }
        if ($f = $this->field($type, 'content')) {
            // A page-builder entry's PageCraft layout, when it has one, in place of the body.
            $layout = $this->field($type, 'content_layout');
            $lines[] = $layout !== null ? '{if ' . $layout . '}{' . $layout . '}{if:else}{' . $f . '}{/if}' : '{' . $f . '}';
        }
        if (($list = $this->groupFields($type)) !== '') {
            $lines[] = $list;
        }

        return implode("\n", $lines);
    }

    /** A related entry's title, linked when its channel has a starter page at /{prefix}/{url_title}. */
    private function related(array $spec): string
    {
        $f = (string) $spec['name'];
        $target = $this->ctx->plan->channel((string) (($spec['settings']['post_types'] ?? [])[0] ?? ''));
        $prefix = preg_match('#^/([a-z0-9][a-z0-9_-]*)/\{url_title\}$#i', (string) ($target['url_pattern'] ?? ''), $m) ? strtolower($m[1]) : null;

        return $prefix !== null ? '<a href="{path=\'' . $prefix . '/{' . $f . ':url_title}\'}">{' . $f . ':title}</a>' : '{' . $f . ':title}';
    }

    /**
     * The entry's field-group fields (ACF, Pods, Meta Box, WooCommerce…) as a definition list, each
     * shown as its EE type reads best: choices by their labels, dates formatted, images as images,
     * other files and URLs as links, Grids as tables, relationships as links to the entries.
     * Empty fields and toggles that are off show nothing. Left out: hidden fields, values kept as
     * JSON (no EE equivalent), Fluid fields (a layout per row is the developer's call).
     */
    private function groupFields(string $type): string
    {
        $out = [];
        $after = [];
        foreach ((array) ($this->ctx->plan->channel($type)['field_groups'] ?? []) as $key) {
            $specs = (array) ($this->ctx->plan->fieldGroup($key)['fields'] ?? []);
            foreach ($specs as $spec) {
                if (! isset($spec['source']['path']) || ! Plan::imports($spec) || ! empty($spec['hidden']) || ! empty($spec['settings']['json'])) {
                    continue;
                }
                $part = $spec['source']['part'] ?? null;
                if ($part === 'title' || $part === 'target') {
                    continue; // shown with the link's URL
                }
                $f = (string) $spec['name'];
                $label = self::label($spec);
                $item = fn (string $value) => '<dt>' . $label . '</dt><dd>' . $value . '</dd>';
                switch ($spec['type']) {
                    case 'grid':
                        $out[] = $this->gridTable($spec);
                        break;
                    case 'file_grid':
                        $image = '<img src="{' . $f . ':file}" alt="">'; // ACF galleries (lists of other files are Grids)
                        $out[] = '{' . $f . '}{if ' . $f . ':count == 1}<dt>' . $label . '</dt><dd>{/if}' . $image . '{if ' . $f . ':count == ' . $f . ':total_rows}</dd>{/if}{/' . $f . '}';
                        break;
                    case 'relationship':
                        $out[] = '{' . $f . '}{if ' . $f . ':count == 1}<dt>' . $label . '</dt><dd>{/if}' . $this->related($spec)
                            . '{if ' . $f . ':count != ' . $f . ':total_results}, {/if}{if ' . $f . ':count == ' . $f . ':total_results}</dd>{/if}{/' . $f . '}';
                        break;
                    case 'member':
                        $out[] = '{' . $f . '}{if ' . $f . ':count == 1}<dt>' . $label . '</dt><dd>{/if}{' . $f . ':screen_name}'
                            . '{if ' . $f . ':count != ' . $f . ':total_results}, {/if}{if ' . $f . ':count == ' . $f . ':total_results}</dd>{/if}{/' . $f . '}';
                        break;
                    case 'file':
                        $out[] = '{if ' . $f . '}' . $item(self::file($spec, '{' . $f . '}', $f)) . '{/if}';
                        break;
                    case 'toggle':
                        $out[] = '{if ' . $f . '}' . $item('Yes') . '{/if}';
                        break;
                    case 'url':
                        $title = $part === 'url' ? self::sibling($specs, $spec, 'title') : null;
                        $text = $title !== null ? '{if ' . $title . '}{' . $title . '}{if:else}{' . $f . '}{/if}' : '{' . $f . '}';
                        $out[] = '{if ' . $f . '}' . $item('<a href="{' . $f . '}">' . $text . '</a>') . '{/if}';
                        break;
                    case 'fluid_field':
                        break;
                    case 'mason':
                        if (isset($spec['layouts'])) {
                            // Flexible content as bricks: shown as they are, after the list (an
                            // empty Mason field still holds an empty document, so {if} cannot hide a label).
                            $after[] = '<div class="caravan-flexible caravan-flexible--' . $f . '">{' . $f . '}</div>';
                            break;
                        }
                        $out[] = '{if ' . $f . '}' . $item(self::plain($spec, $f, $this->sourceZone())) . '{/if}';
                        break;
                    default:
                        $out[] = '{if ' . $f . '}' . $item(self::plain($spec, $f, $this->sourceZone())) . '{/if}';
                }
            }
        }

        return ($out ? "<dl class=\"fields\">\n" . implode("\n", $out) . "\n</dl>" : '') . ($after ? "\n" . implode("\n", $after) : '');
    }

    /** A Grid as a table: one row per Grid row, a header from the column labels. */
    private function gridTable(array $spec): string
    {
        $f = (string) $spec['name'];
        $head = [];
        $cells = [];
        foreach ((array) ($spec['columns'] ?? []) as $col) {
            if (! empty($col['settings']['json'])) {
                continue;
            }
            $v = $f . ':' . $col['name'];
            $head[] = '<th>' . self::label($col) . '</th>';
            switch ($col['type']) {
                case 'toggle':
                    $cell = '{if ' . $v . '}Yes{if:else}No{/if}';
                    break;
                case 'file':
                    $cell = '{if ' . $v . '}' . self::file($col, '{' . $v . '}', $v) . '{/if}';
                    break;
                case 'url':
                    $cell = '{if ' . $v . '}<a href="{' . $v . '}">{' . $v . '}</a>{/if}';
                    break;
                case 'date':
                    $cell = '{if ' . $v . '}' . self::plain($col, $v, $this->sourceZone()) . '{/if}';
                    break;
                default:
                    $cell = self::plain($col, $v, $this->sourceZone());
            }
            $cells[] = '<td>' . $cell . '</td>';
        }
        if (! $head) {
            return '';
        }

        return '{' . $f . '}{if ' . $f . ':count == 1}<dt>' . self::label($spec) . '</dt><dd><table><thead><tr>' . implode('', $head) . '</tr></thead><tbody>{/if}'
            . "\n<tr>" . implode('', $cells) . '</tr>'
            . "\n{if " . $f . ':count == ' . $f . ':total_rows}</tbody></table></dd>{/if}{/' . $f . '}';
    }

    /**
     * The WordPress site's time zone, for field dates: WordPress shows a date or date and time field
     * as the calendar date and clock time stored, so the template formats it in that zone, not
     * in this site's (a date stored as midnight in London would otherwise show the day before
     * in Chicago).
     */
    private function sourceZone(): string
    {
        return ValueConverter::timezoneName((string) ($this->ctx->plan->get('source')['timezone'] ?? 'UTC'));
    }

    /** A value as text: a choice by its label, a date formatted (with the time when it has one). */
    private static function plain(array $spec, string $var, string $zone): string
    {
        $choices = (array) ($spec['settings']['choices'] ?? []);
        if (in_array($spec['type'], ['select', 'radio', 'selectable_buttons'], true) && $choices && count($choices) <= 30) {
            $branches = [];
            foreach ($choices as $value => $text) {
                $branches[] = (empty($branches) ? '{if ' : '{if:elseif ') . $var . ' == "' . str_replace(['"', '{', '}'], '', (string) $value) . '"}'
                    . htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
            }

            return implode('', $branches) . '{if:else}{' . $var . '}{/if}';
        }
        if ($spec['type'] === 'date') {
            $format = ($spec['acf_type'] ?? '') === 'date_time_picker' ? '%F %j, %Y, %g:%i %a' : '%F %j, %Y';

            return '{' . $var . ' format="' . $format . '" timezone="' . $zone . '"}';
        }

        return '{' . $var . '}';
    }

    /** A file: an image field as an image, any other file as a link. */
    private static function file(array $spec, string $url, string $var): string
    {
        return ($spec['settings']['content_type'] ?? '') === 'image'
            ? '<img src="' . $url . '" alt="">'
            : '<a href="' . $url . '">{' . $var . ':title}</a>';
    }

    /** The EE field holding another part of the same link (its title), if imported. */
    private static function sibling(array $specs, array $spec, string $part): ?string
    {
        foreach ($specs as $other) {
            if (($other['source']['path'] ?? null) === $spec['source']['path'] && ($other['source']['part'] ?? null) === $part && Plan::imports($other)) {
                return (string) $other['name'];
            }
        }

        return null;
    }

    private static function label(array $spec): string
    {
        return htmlspecialchars((string) ($spec['label'] ?? $spec['name']), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Distinct values of a post meta key across a type's entries (valid time zone names only), or
     * [] when there are more than $max.
     *
     * @return string[]
     */
    private function metaValues(string $type, string $key, int $max): array
    {
        $out = [];
        $cursor = $this->ctx->bundle->cursor('content/' . $type . '.ndjson');
        while (($e = $cursor->next()) !== null) {
            $v = ValueConverter::meta(['meta' => $key], $e)['value'] ?? null;
            if (is_string($v) && in_array($v, \DateTimeZone::listIdentifiers(), true)) {
                $out[$v] = true;
            }
        }
        $cursor->close();
        ksort($out);

        return count($out) <= $max ? array_keys($out) : [];
    }

    /** @return array<string, array> post meta key → the spec of the EE field it went into (Planner::META_FIELDS) */
    private function metaSpecs(string $type): array
    {
        $out = [];
        foreach ((array) ($this->ctx->plan->channel($type)['field_groups'] ?? []) as $key) {
            foreach ((array) ($this->ctx->plan->fieldGroup($key)['fields'] ?? []) as $spec) {
                if (isset($spec['source']['meta']) && Plan::imports($spec) && empty($spec['hidden'])) {
                    $out[(string) $spec['source']['meta']] = $spec;
                }
            }
        }

        return $out;
    }

    /** The EE field a channel's core WordPress value (content, excerpt, featured_media) went into. */
    private function field(string $type, string $core): ?string
    {
        $channel = $this->ctx->plan->channel($type);
        foreach ((array) ($channel['field_groups'] ?? []) as $key) {
            foreach ((array) ($this->ctx->plan->fieldGroup($key)['fields'] ?? []) as $spec) {
                if (($spec['source']['core'] ?? null) === $core && Plan::imports($spec) && empty($spec['hidden'])) {
                    return (string) $spec['name'];
                }
            }
        }

        return null;
    }

    private static function fill(string $source, array $values): string
    {
        $text = (string) file_get_contents(dirname(__DIR__) . '/starter/' . $source . '.html');
        foreach ($values as $k => $v) {
            $text = str_replace('[[' . $k . ']]', (string) $v, $text);
        }

        return preg_replace("/\n{3,}/", "\n\n", preg_replace('/^[ \t]+$/m', '', $text));
    }

    /** The group Caravan made (re-import), or a new one; null when the name is taken by someone else. */
    private function group(string $name)
    {
        $id = (int) $this->ctx->map->eeId('template_group', 'starter');
        if ($id && ($g = ee('Model')->get('TemplateGroup', $id)->first())) {
            return $g;
        }
        if ($id) {
            $this->ctx->map->forget('template_group', 'starter'); // deleted since: start again
        }
        if (ee('Model')->get('TemplateGroup')->filter('site_id', $this->ctx->siteId)->filter('group_name', $name)->count()) {
            $this->ctx->report->note('starter templates', "template group \"{$name}\" already exists and is not Caravan's: no starter templates were created (choose another name in plan.templates.group)");

            return null;
        }
        $makeDefault = ! empty($this->plan['make_default'])
            && ! ee('Model')->get('TemplateGroup')->filter('site_id', $this->ctx->siteId)->filter('is_site_default', 'y')->count();
        $g = ee('Model')->make('TemplateGroup', [
            'site_id'         => $this->ctx->siteId,
            'group_name'      => $name,
            'is_site_default' => $makeDefault,
        ]);
        $result = $g->validate();
        if (! $result->isValid()) {
            $this->ctx->report->note('starter templates', "template group \"{$name}\" not created: " . self::errors($result));

            return null;
        }
        $g->save();
        $this->ctx->map->record('template_group', 'starter', 'template_group', (int) $g->group_id, true, ['default' => $makeDefault]);
        $this->ctx->report->count('templates', 'template group created');
        if ($makeDefault) {
            $this->ctx->report->count('templates', 'made the site\'s default template group');
        }

        return $g;
    }

    private function write($group, string $name, string $data, ?string $route, int $order = 0): void
    {
        $where = $group->group_name . '/' . $name;
        $id = (int) $this->ctx->map->eeId('template', $name);
        if ($id) {
            $t = ee('Model')->get('Template', $id)->first();
            if (! $t) {
                $this->ctx->report->note('starter templates', "{$where} was deleted after Caravan created it: not created again");

                return;
            }
            $hash = $this->hashFor('template', $name);
            if (! self::unchanged($t, $hash)) {
                $this->ctx->report->note('starter templates', "{$where} was edited after Caravan created it: left as it is");

                return;
            }
            $this->route($t, $route, $where, $order);
            if ($t->template_data === $data) {
                return;
            }
            $t->template_data = $data;
            $t->edit_date = ee()->localize->now;
            $t->save();
            $this->ctx->map->record('template', $name, 'template', $id, true, ['hash' => md5($data), 'group' => $group->group_name]);
            $this->ctx->report->count('templates', 'starter templates updated');

            return;
        }

        if (ee('Model')->get('Template')->filter('group_id', $group->group_id)->filter('template_name', $name)->count()) {
            $this->ctx->report->note('starter templates', "{$where} already exists and is not Caravan's: left as it is");

            return;
        }
        $t = ee('Model')->make('Template', [
            'site_id'        => $this->ctx->siteId,
            'group_id'       => $group->group_id,
            'template_name'  => $name,
            'template_type'  => 'webpage',
            'template_data'  => $data,
            'template_notes' => 'Starter template written by Caravan.',
            'edit_date'      => ee()->localize->now,
            'last_author_id' => 0,
        ]);
        $result = $t->validate();
        if (! $result->isValid()) {
            $this->ctx->report->note('starter templates', "{$where} not created: " . self::errors($result));

            return;
        }
        $t->save();
        $this->route($t, $route, $where, $order);
        $this->ctx->map->record('template', $name, 'template', (int) $t->template_id, true, ['hash' => md5($data), 'group' => $group->group_name]);
        $this->ctx->report->count('templates', 'starter templates created');
    }

    /** Give a starter template its route (or none), replacing a different one. */
    private function route($t, ?string $route, string $where, int $order): void
    {
        $r = ee('Model')->get('TemplateRoute')->filter('template_id', $t->template_id)->first();
        if ($r && $r->route === $route && ! $r->route_required && (int) $r->order === $order) {
            return;
        }
        if ($r) {
            $r->delete();
        }
        if ($route === null) {
            return;
        }
        $r = ee('Model')->make('TemplateRoute', ['template_id' => $t->template_id, 'route' => $route, 'route_required' => false, 'order' => $order]);
        $rv = $r->validate();
        if ($rv->isValid()) {
            $r->save();
        } else {
            $this->ctx->report->note('starter templates', "{$where}: route {$route} not set (" . self::errors($rv) . ')');
        }
    }

    private function hashFor(string $kind, string $sourceId): ?string
    {
        foreach ($this->ctx->map->rows($kind) as $row) {
            if ($row['source_id'] === $sourceId) {
                return $row['meta']['hash'] ?? null;
            }
        }

        return null;
    }

    /** Unchanged since Caravan wrote it: in the database and, when templates are saved as files, on disk. */
    public static function unchanged($template, ?string $hash): bool
    {
        if ($hash === null || md5((string) $template->template_data) !== $hash) {
            return false;
        }
        $path = $template->getFilePath();
        if ($path && is_file($path) && md5((string) file_get_contents($path)) !== $hash) {
            return false;
        }

        return true;
    }

    /**
     * Undo: delete the starter templates nobody has changed, then the group if nothing else is
     * in it. Edited templates (and so their group) stay; the log names them.
     *
     * @param array[] $templates identity rows of kind template
     * @param array[] $groups    identity rows of kind template_group
     */
    public static function undo(array $templates, array $groups, callable $log): void
    {
        $kept = [];
        $deleted = 0;
        foreach ($templates as $row) {
            if (! $row['created_by_caravan']) {
                continue;
            }
            $t = ee('Model')->get('Template', $row['ee_id'])->first();
            if (! $t) {
                continue;
            }
            if (! self::unchanged($t, $row['meta']['hash'] ?? null)) {
                $kept[] = ($row['meta']['group'] ?? '?') . '/' . $t->template_name;
                continue;
            }
            ee('Model')->get('TemplateRoute')->filter('template_id', $t->template_id)->delete();
            $path = $t->getFilePath();
            $t->delete();
            if ($path && is_file($path)) {
                @unlink($path);
            }
            $deleted++;
        }
        if ($deleted) {
            $log(sprintf('Deleted %d starter templates', $deleted));
        }
        foreach ($kept as $k) {
            $log("Kept starter template {$k}: it was edited after Caravan created it");
        }
        foreach ($groups as $row) {
            $g = $row['created_by_caravan'] ? ee('Model')->get('TemplateGroup', $row['ee_id'])->first() : null;
            if (! $g) {
                continue;
            }
            $left = ee('Model')->get('Template')->filter('group_id', $g->group_id)->count();
            $path = $g->getFolderPath();
            $files = $path && is_dir($path) ? array_diff(scandir($path), ['.', '..', '.DS_Store']) : [];
            if ($left || $files) {
                $log("Kept template group {$g->group_name}: it still holds templates or files");
                continue;
            }
            $g->delete();
            $log("Deleted template group {$g->group_name}");
        }
        ee()->functions->clear_caching('all');
    }

    private static function errors($result): string
    {
        $out = [];
        foreach ($result->getAllErrors() as $field => $errors) {
            $out[] = $field . ': ' . implode(' ', array_map('strip_tags', (array) $errors));
        }

        return implode('; ', $out);
    }
}
