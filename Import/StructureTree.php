<?php

namespace BisonDigital\Caravan\Import;

/**
 * Pages into Structure (first-party in ExpressionEngine 7.5), so editors get a page tree and
 * `{exp:structure:nav}` reproduces the WordPress main menu.
 *
 * Order: the WordPress front page first (Structure's home, URI "/"), then the pages in the main
 * menu, nested and ordered as the menu has them (a menu item's nearest page ancestor becomes the
 * page's parent), then every other page under its WordPress parent, hidden from navigation when
 * plan.structure.hide_unlisted. A channel in plan.structure.listings becomes a Structure listing
 * under the given page (WordPress's posts page).
 *
 * Every write goes through Structure's own code (Structure::set_data(), which maintains its
 * nested set, site_pages and listings); only the channel roles (exp_structure_channels, a
 * settings table) are written directly, and the previous row is kept for undo.
 */
final class StructureTree
{
    private Context $ctx;
    private array $plan;
    private ?\Structure $structure = null;
    /** @var callable(array): bool Which bundle pages take part: imported ones, or all (preview). */
    private $present;
    /** @var array<int, array> bundle pages seen by order(): title, slug, parent, type */
    private array $pages = [];
    /** @var array<string, string>|null EE entry ID → Structure URI, for UrlBuilder */
    private static ?array $uris = null;

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
        $this->plan = (array) ($ctx->plan->get('structure') ?? []);
        $this->present = fn (array $e) => (bool) $this->ctx->map->eeId('entry', (string) $e['id']);
    }

    public static function available(): bool
    {
        $addon = ee('Addon')->get('structure');

        return $addon && $addon->isInstalled();
    }

    public function enabled(): bool
    {
        return ! empty($this->plan['enabled']) && self::available();
    }

    /**
     * The structure_tree phase: runs once all entries exist, before references (link rewriting
     * and redirects need the Structure URIs).
     */
    public function build(): void
    {
        if (! $this->enabled()) {
            return;
        }
        $this->load();

        $pageChannels = [];
        foreach ((array) ($this->plan['page_channels'] ?? []) as $type) {
            if ($id = $this->ctx->map->eeId('post_type', $type)) {
                $pageChannels[$type] = (int) $id;
                $this->role((int) $id, 'page', $this->template('template_id'), $type);
            }
        }
        $listingFor = [];
        foreach ((array) ($this->plan['listings'] ?? []) as $type => $wpPage) {
            $channelId = (int) $this->ctx->map->eeId('post_type', (string) $type);
            if ($channelId && $wpPage) {
                $this->role($channelId, 'listing', $this->template('listing_template_id'), (string) $type);
                $listingFor[(int) $wpPage] = $channelId;
            }
        }
        if (! $pageChannels) {
            return;
        }
        self::clearStructureCache();
        $this->structure = new \Structure();

        foreach ($this->order(array_keys($pageChannels)) as [$wpId, $wpParent, $hidden, $type]) {
            $this->place($wpId, $wpParent, $hidden, $pageChannels[$type], $listingFor[$wpId] ?? 0);
            if ($hidden === 'y') {
                $this->ctx->report->count('structure', 'pages not in the main menu (hidden from navigation)');
            }
        }

        ee()->cache->delete('/site_pages/', \Cache::GLOBAL_SCOPE);
        self::$uris = null;
    }

    /**
     * What build() would do, without writing (dry run): the home page, the top-level pages in
     * order, hidden pages, listings, URIs that clash with existing Structure pages, the template.
     *
     * @return string[]
     */
    public function preview(): array
    {
        if (! $this->enabled()) {
            return [];
        }
        $types = array_values(array_filter((array) ($this->plan['page_channels'] ?? []), fn ($t) => $this->ctx->plan->channel($t) !== null));
        if (! $types) {
            return [];
        }
        $this->present = fn (array $e) => ! $this->ctx->plan->skips($e);
        $order = $this->order($types);

        $site = (int) $this->ctx->siteId;
        $row = ee()->db->select('site_pages')->where('site_id', $site)->get('sites')->row('site_pages');
        $existing = (array) ((($row ? @unserialize(base64_decode($row)) : []) ?: [])[$site]['uris'] ?? []);
        $owned = [];
        foreach (array_keys($this->pages) as $wpId) {
            if ($ee = $this->ctx->map->eeId('entry', (string) $wpId)) {
                $owned[$wpId] = (int) $ee;
            }
        }
        $taken = array_flip(array_map('strval', array_diff_key($existing, array_flip($owned))));
        $reading = (array) ($this->ctx->bundle->manifest()['site']['reading'] ?? []);
        $front = ($reading['show_on_front'] ?? '') === 'page' ? (int) ($reading['page_on_front'] ?? 0) : 0;
        $uris = [];
        $clashes = [];
        $top = [];
        $hidden = 0;
        $home = null;
        foreach ($order as [$wpId, $parent, $hide, $type]) {
            $p = $this->pages[$wpId];
            if ($hide === 'y') {
                $hidden++;
            }
            if (isset($owned[$wpId], $existing[$owned[$wpId]])) {
                $uri = (string) $existing[$owned[$wpId]]; // already placed: re-import keeps it
            } elseif ($wpId === $front && ! isset($taken['/'])) {
                $uri = '/';
            } else {
                $want = rtrim($parent && isset($uris[$parent]) ? $uris[$parent] : '/', '/') . '/' . $p['slug'] . '/';
                $uri = $want;
                for ($i = 1; isset($taken[$uri]); $i++) {
                    $uri = rtrim($want, '/') . '-' . $i . '/';
                }
                if ($uri !== $want) {
                    $clashes[] = rtrim($want, '/') . ' → ' . rtrim($uri, '/');
                }
            }
            $uris[$wpId] = $uri;
            $taken[$uri] = true;
            if ($uri === '/') {
                $home = $p['title'];
            } elseif (! $parent && $hide === 'n') {
                $top[] = $p['title'];
            }
        }

        $lines = [];
        $lines[] = 'Home page: ' . ($home !== null ? "{$home} (/)" : 'none (the site keeps its own, or WordPress showed latest posts)');
        $lines[] = 'Top level, in menu order: ' . ($top ? implode(', ', $top) : 'none');
        if ($hidden) {
            $lines[] = sprintf('%d pages not in the main menu: hidden from navigation, still at their URLs', $hidden);
        }
        foreach ((array) ($this->plan['listings'] ?? []) as $type => $wpPage) {
            if (isset($uris[(int) $wpPage])) {
                $lines[] = sprintf('%s listed under %s (%s…)', $this->ctx->plan->channel((string) $type)['title'] ?? $type, $this->pages[(int) $wpPage]['title'], $uris[(int) $wpPage]);
            }
        }
        if ($clashes) {
            $lines[] = 'Addresses already used by other Structure pages (Structure adds a number): ' . implode(', ', array_slice($clashes, 0, 8)) . (count($clashes) > 8 ? sprintf(' and %d more', count($clashes) - 8) : '');
        }
        $tpl = $this->plan['template_id'] ?? 0;
        if ($tpl === 'starter') {
            $lines[] = 'Template: the starter template ' . ((array) $this->ctx->plan->get('templates', []))['group'] . '/page';
        } elseif ((int) $tpl > 0) {
            $t = ee()->db->select('g.group_name, t.template_name')->from('templates t')->join('template_groups g', 'g.group_id = t.group_id')->where('t.template_id', (int) $tpl)->get()->row_array();
            $lines[] = 'Template: ' . ($t ? $t['group_name'] . '/' . $t['template_name'] : "#{$tpl} (not found)");
        } else {
            $lines[] = 'Template: none, so pages show "page not found" until one is set in Structure';
        }

        return $lines;
    }

    /** A plan template setting as an ID: "starter" is the starter template Caravan created. */
    private function template(string $key): int
    {
        $v = $this->plan[$key] ?? 0;
        if ($v === 'starter') {
            return StarterTemplates::templateId($this->ctx, $key === 'template_id' ? 'page' : 'entry');
        }

        return (int) $v;
    }

    /**
     * Structure's URI for an entry Caravan placed, or null (UrlBuilder falls back to the plan's
     * URL pattern). Cached per run; rebuilt after build().
     */
    public static function uriFor(int $entryId): ?string
    {
        if (self::$uris === null) {
            self::$uris = [];
            if (self::available()) {
                $row = ee()->db->select('site_pages')->where('site_id', (int) ee()->config->item('site_id'))->get('sites')->row('site_pages');
                $pages = $row ? @unserialize(base64_decode($row)) : [];
                foreach ((array) ($pages[(int) ee()->config->item('site_id')]['uris'] ?? []) as $id => $uri) {
                    self::$uris[(string) $id] = (string) $uri;
                }
            }
        }

        return self::$uris[(string) $entryId] ?? null;
    }

    public static function forget(): void
    {
        self::$uris = null;
    }

    /**
     * Pages in insertion order: [wp ID, wp parent ID (0 = top level), hidden, post type].
     *
     * @param string[] $types Page post types.
     * @return array<int, array{0: int, 1: int, 2: string, 3: string}>
     */
    private function order(array $types): array
    {
        $pages = [];
        foreach ($types as $type) {
            $cursor = $this->ctx->bundle->cursor("content/{$type}.ndjson");
            while (($e = $cursor->next()) !== null) {
                if (($this->present)($e)) {
                    $pages[(int) $e['id']] = ['parent' => (int) ($e['parent'] ?? 0), 'order' => (int) ($e['menu_order'] ?? 0), 'title' => (string) ($e['title'] ?? ''), 'slug' => Slug::entry((string) ($e['slug'] ?? ''), $type, (int) $e['id']), 'type' => $type];
                }
            }
            $cursor->close();
        }

        $this->pages = $pages;
        $out = [];
        $placed = [];
        $add = function (int $id, int $parent, string $hidden) use (&$out, &$placed, $pages) {
            if (! isset($pages[$id]) || isset($placed[$id])) {
                if (isset($placed[$id])) {
                    $this->ctx->report->count('structure', 'pages linked twice in the main menu (placed once)');
                }

                return;
            }
            $placed[$id] = true;
            $out[] = [$id, $parent, $hidden, $pages[$id]['type']];
        };

        // 1. The front page: Structure's home.
        $reading = (array) ($this->ctx->bundle->manifest()['site']['reading'] ?? []);
        $front = ($reading['show_on_front'] ?? '') === 'page' ? (int) ($reading['page_on_front'] ?? 0) : 0;
        if ($front) {
            $add($front, 0, 'n');
        }

        // 2. The main menu, in order; an item's nearest page ancestor in the menu is its parent.
        $menu = $this->mainMenu();
        $itemPage = [];
        $itemParent = [];
        foreach ($menu['items'] ?? [] as $item) {
            $key = (string) $item['id'];
            $itemParent[$key] = (string) $item['parent'];
            $page = 0;
            if ($item['kind'] === 'entry' && in_array($item['object_type'], $types, true)) {
                $page = (int) $item['object_id'];
            } elseif ($item['kind'] === 'home' && $front) {
                $page = $front;
            }
            $itemPage[$key] = $page;
            if (! $page || $page === $front) {
                continue;
            }
            $parent = 0;
            for ($p = $itemParent[$key]; $p !== '' && $p !== '0'; $p = $itemParent[$p] ?? '') {
                if (! empty($itemPage[$p]) && $itemPage[$p] !== $front) {
                    $parent = $itemPage[$p];
                    break;
                }
            }
            $add($page, $parent, 'n');
        }

        // 3. Every other page, under its WordPress parent (menu_order, then title), parents first.
        $hide = ! array_key_exists('hide_unlisted', $this->plan) || ! empty($this->plan['hide_unlisted']) ? 'y' : 'n';
        $rest = array_diff_key($pages, $placed);
        uasort($rest, fn ($a, $b) => [$a['order'], $a['title']] <=> [$b['order'], $b['title']]);
        while ($rest) {
            $progress = false;
            foreach ($rest as $id => $p) {
                if ($p['parent'] === 0 || isset($placed[$p['parent']]) || ! isset($pages[$p['parent']])) {
                    $add($id, isset($placed[$p['parent']]) ? $p['parent'] : 0, $hide);
                    unset($rest[$id]);
                    $progress = true;
                }
            }
            if (! $progress) {
                break; // a parent loop: leave the rest out
            }
        }

        return $out;
    }

    /** The plan's main menu record from menus.ndjson, or []. */
    private function mainMenu(): array
    {
        $want = $this->plan['main_menu'] ?? null;
        if (! $want || ! $this->ctx->bundle->hasFile('menus.ndjson')) {
            return [];
        }
        $cursor = $this->ctx->bundle->cursor('menus.ndjson');
        while (($m = $cursor->next()) !== null) {
            if ((string) $m['id'] === (string) ($want['id'] ?? '') && $m['source'] === ($want['source'] ?? '')) {
                $cursor->close();

                return $m;
            }
        }
        $cursor->close();

        return [];
    }

    /** One page through Structure::set_data(), as Structure's own entry tab does it. */
    private function place(int $wpId, int $wpParent, string $hidden, int $channelId, int $listingChannel): void
    {
        $entryId = (int) $this->ctx->map->eeId('entry', (string) $wpId);
        $parentId = $wpParent ? (int) $this->ctx->map->eeId('entry', (string) $wpParent) : 0;
        $urlTitle = (string) ee()->db->select('url_title')->where('entry_id', $entryId)->get('channel_titles')->row('url_title');
        if (! $entryId || $urlTitle === '') {
            return;
        }

        $reading = (array) ($this->ctx->bundle->manifest()['site']['reading'] ?? []);
        $isFront = ($reading['show_on_front'] ?? '') === 'page' && (int) ($reading['page_on_front'] ?? 0) === $wpId;
        $sitePages = (new \Sql_structure())->get_site_pages(true, true);
        $parentUri = $parentId && isset($sitePages['uris'][$parentId]) ? $sitePages['uris'][$parentId] : '/';
        // The address uses the WordPress slug even where EE needed another URL title: EE wants those
        // unique in the channel, WordPress only under one parent (/contact and /about/contact).
        $slug = ($this->pages[$wpId]['slug'] ?? '') !== '' ? $this->pages[$wpId]['slug'] : $urlTitle;
        $uri = $isFront ? '/' : $this->structure->create_page_uri($parentUri, $slug);
        if ($isFront && ($taken = array_search('/', (array) ($sitePages['uris'] ?? []), true)) !== false && (int) $taken !== $entryId) {
            $uri = $this->structure->create_page_uri('/', $slug); // the site already has a home
            $this->ctx->report->note('structure', "the WordPress front page is at {$uri}: entry #{$taken} is already Structure's home");
        }
        $dupe = $uri === '/' ? false : (new \Sql_structure())->is_duplicate_page_uri($entryId, $uri);
        if ($dupe !== false) {
            $this->ctx->report->note('structure', "{$uri} was taken by another Structure page: Structure gave this page {$dupe}");
            $uri = $dupe;
        }

        $existed = (bool) ee()->db->where('entry_id', $entryId)->count_all_results('structure');
        $data = [
            'site_id'       => $this->ctx->siteId,
            'channel_id'    => $channelId,
            'entry_id'      => $entryId,
            'uri'           => $uri,
            'template_id'   => $this->template('template_id'),
            'hidden'        => $hidden,
            'listing_cid'   => $listingChannel,
            'structure_uri' => $isFront ? '' : $slug,
            'parent_id'     => $parentId,
        ];
        $this->structure->set_data($data, true);
        if (! $existed) {
            // A new node is inserted without its URL title and template; Structure writes those
            // only when it sees a change. Saving again now makes a first import end exactly where a
            // re-import does.
            $this->structure->set_data($data, true);
        }
        self::refreshConfig();
        if (! $existed) {
            $this->ctx->map->record('structure_page', (string) $wpId, 'structure_page', $entryId, true);
            $this->ctx->report->count('structure', 'pages placed in Structure');
        }
        if ($listingChannel) {
            $this->ctx->report->count('structure', 'listings under ' . ($uri === '/' ? 'the home page' : $uri));
        }
    }

    /**
     * Give a channel its Structure role (page or listing). The row it replaces is kept in the
     * identity map's meta, so undo can put it back.
     */
    private function role(int $channelId, string $type, int $templateId, string $postType): void
    {
        $site = $this->ctx->siteId;
        $row = ee()->db->where(['site_id' => $site, 'channel_id' => $channelId])->get('structure_channels')->row_array();
        if ($row && $row['type'] === $type && (int) $row['template_id'] === $templateId) {
            return;
        }
        if (! $this->ctx->map->eeId('structure_channel', $postType)) {
            $this->ctx->map->record('structure_channel', $postType, 'structure_channel', $channelId, true, ['previous' => $row ?: null]);
        }
        $data = ['site_id' => $site, 'channel_id' => $channelId, 'template_id' => $templateId, 'type' => $type, 'split_assets' => 'n', 'show_in_page_selector' => 'y'];
        if ($row) {
            ee()->db->where(['site_id' => $site, 'channel_id' => $channelId])->update('structure_channels', $data);
        } else {
            ee()->db->insert('structure_channels', $data);
        }
        $this->ctx->report->count('structure', "channels set as Structure {$type}s");
    }

    /** EE's in-memory site_pages, reloaded from the database. */
    private static function refreshConfig(): void
    {
        $row = ee()->db->select('site_pages')->where('site_id', (int) ee()->config->item('site_id'))->get('sites')->row('site_pages');
        $all = $row ? @unserialize(base64_decode($row)) : [];
        ee()->config->set_item('site_pages', is_array($all) ? $all : []);
        ee()->cache->delete('/site_pages/', \Cache::GLOBAL_SCOPE);
        // The RTE turns site-relative links to Structure pages into {page_N} tags from a list it
        // keeps for the whole request: forget it, or links rewritten in this run would be stored
        // as plain paths that a re-import then turns into tags.
        if (class_exists('\\ExpressionEngine\\Addons\\Rte\\RteHelper') && property_exists('\\ExpressionEngine\\Addons\\Rte\\RteHelper', '_pageTags')) {
            $tags = new \ReflectionProperty('\\ExpressionEngine\\Addons\\Rte\\RteHelper', '_pageTags');
            $tags->setAccessible(true);
            $tags->setValue(null, null);
        }
        self::clearStructureCache();
        self::$uris = null;
    }

    /** Structure caches its channel roles and queries for the request: clear after changing them. */
    private static function clearStructureCache(): void
    {
        if (class_exists('\\ExpressionEngine\\Structure\\Conduit\\StaticCache')) {
            \ExpressionEngine\Structure\Conduit\StaticCache::clear();
        }
    }

    /**
     * Undo: forget deleted entries' addresses. EE and Structure drop them when an entry goes only
     * if the entry's channel still has its Structure role, which undo may have given back already
     * (an import into channels that another import made).
     *
     * @param int[] $entryIds
     */
    public static function forgetUris(array $entryIds): void
    {
        if (! self::available() || ! $entryIds) {
            return;
        }
        $site = (int) ee()->config->item('site_id');
        $row = ee()->db->select('site_pages')->where('site_id', $site)->get('sites')->row('site_pages');
        $all = $row ? @unserialize(base64_decode($row)) : null;
        $changed = false;
        foreach ($entryIds as $id) {
            foreach (['uris', 'templates'] as $key) {
                if (isset($all[$site][$key][$id])) {
                    unset($all[$site][$key][$id]);
                    $changed = true;
                }
            }
        }
        if ($changed) {
            ee()->db->where('site_id', $site)->update('sites', ['site_pages' => base64_encode(serialize($all))]);
        }
        ee()->db->where_in('entry_id', $entryIds)->delete('structure_listings');
        self::refreshConfig();
    }

    private function load(): void
    {
        require_once PATH_ADDONS . 'structure/mod.structure.php';
    }

    /**
     * Undo: remove Structure nodes (and their listings) for entries Caravan placed, through
     * Structure's own delete, and give channels their previous Structure role back.
     *
     * @param int[]  $entryIds   Entries whose nodes Caravan created.
     * @param array[] $channelRows identity rows of kind structure_channel
     */
    public static function undo(array $entryIds, array $channelRows): void
    {
        if (! self::available()) {
            return;
        }
        require_once PATH_ADDONS . 'structure/mod.structure.php';
        self::clearStructureCache();
        $structure = new \Structure();
        $present = $entryIds ? array_map('intval', array_column(ee()->db->select('entry_id')->where_in('entry_id', $entryIds)->get('structure')->result_array(), 'entry_id')) : [];
        if ($present) {
            $structure->delete_data($present);
            // Structure works from the site_pages EE loaded at boot: refresh it, or the entry
            // deletes that follow would write the stale list (with these pages) back.
            self::refreshConfig();
        }
        // Structure's delete can leave a gap in the nested set; with no pages left, close it.
        if ($present && ee()->db->where('entry_id >', 0)->count_all_results('structure') === 0) {
            ee()->db->where('entry_id', 0)->update('structure', ['lft' => 1, 'rgt' => 2, 'updated' => ee()->db->select('updated')->where('entry_id', 0)->get('structure')->row('updated')]);
        }
        foreach ($channelRows as $row) {
            $previous = $row['meta']['previous'] ?? null;
            $where = ['site_id' => (int) ee()->config->item('site_id'), 'channel_id' => (int) $row['ee_id']];
            if ($previous) {
                ee()->db->where($where)->update('structure_channels', $previous);
            } else {
                ee()->db->where($where)->delete('structure_channels');
            }
        }
        ee()->cache->delete('/site_pages/', \Cache::GLOBAL_SCOPE);
        self::$uris = null;
    }
}
