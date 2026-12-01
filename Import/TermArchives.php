<?php

namespace BisonDigital\Caravan\Import;

use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Plan\Plan;

/**
 * Category and tag archives (WordPress term archives) as starter templates, at the same URLs.
 *
 * Each imported taxonomy's base comes from its terms' WordPress links: /category/garden-tips/fall/
 * for "fall" under "garden-tips" gives the base "category". A hierarchical taxonomy has one
 * starter template per depth (archive_category, archive_category_2…), because an EE route
 * segment cannot hold a slash; each one shows the category named by its last segment. Paths are
 * built from the EE categories' URL titles, so links and the templates agree even when EE had
 * to change a slug.
 *
 * No redirects are needed: the paths are WordPress's own. With plain permalinks (/?cat=5) there is
 * no base in the links: the taxonomy's own is used (/category/…), and the old addresses redirect.
 */
final class TermArchives
{
    /** Deeper categories keep their WordPress link (reported). */
    public const MAX_DEPTH = 4;

    /** @var array<string, array> plan+bundle key → planned archives */
    private static array $cache = [];

    /**
     * The archives the plan gives a starter template for: taxonomies imported into a category
     * group, used by an imported channel, whose WordPress term links share one base.
     *
     * @return array<string, array{taxonomy: string, title: string, base: string, depth: int, channels: string[]}>
     */
    public static function planned(Plan $plan, BundleReader $bundle): array
    {
        $key = spl_object_id($plan) . '|' . spl_object_id($bundle);
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        // WordPress gives private taxonomies (a page builder's own) no archive: neither does Caravan.
        $plain = (string) ($bundle->manifest()['site']['permalink_structure'] ?? '') === '';
        $slugs = [];
        $private = [];
        foreach ((array) ($bundle->schema()['taxonomies'] ?? []) as $t) {
            $slugs[(string) $t['name']] = trim((string) ($t['rewrite_slug'] ?? ''), '/');
            if (isset($t['public']) && ! $t['public']) {
                $private[(string) $t['name']] = true;
            }
        }
        $groups = [];
        foreach ($plan->categoryGroups() as $g) {
            if (! isset($private[(string) $g['taxonomy']])) {
                $groups[(string) $g['taxonomy']] = (string) ($g['name'] ?? $g['taxonomy']);
            }
        }
        $channels = [];
        foreach ($plan->channels() as $c) {
            foreach ((array) ($c['category_groups'] ?? []) as $t) {
                if (isset($groups[$t])) {
                    $channels[$t][] = (string) $c['post_type'];
                }
            }
        }

        $terms = [];
        $cursor = $bundle->cursor('terms.ndjson');
        while (($t = $cursor->next()) !== null) {
            if (isset($channels[$t['taxonomy'] ?? ''])) {
                $terms[(string) $t['taxonomy']][(int) $t['id']] = $t;
            }
        }
        $cursor->close();

        $reserved = $plain ? self::firstSegments($plan, $bundle) : [];
        $out = [];
        foreach ($terms as $taxonomy => $list) {
            $bases = [];
            $depth = 0;
            foreach ($list as $t) {
                $chain = self::chain($list, (int) $t['id']);
                $base = self::base((string) ($t['link'] ?? ''), $chain);
                if ($base !== null) {
                    $bases[$base] = ($bases[$base] ?? 0) + 1;
                    $depth = max($depth, count($chain));
                }
            }
            if (! $bases && $plain && $taxonomy !== 'post_format') {
                $base = $slugs[$taxonomy] ?? '';
                if (preg_match('#^[a-z0-9_/-]+$#i', $base) && ! isset($reserved[strtolower(strtok($base, '/'))])) {
                    $bases[$base] = 1;
                    $depth = max(array_map(fn ($t) => count(self::chain($list, (int) $t['id'])), $list));
                }
            }
            if (! $bases) {
                continue;
            }
            arsort($bases);
            $out[$taxonomy] = [
                'taxonomy' => $taxonomy,
                'title'    => $groups[$taxonomy],
                'base'     => (string) array_key_first($bases),
                'depth'    => min($depth, self::MAX_DEPTH),
                'channels' => $channels[$taxonomy],
            ];
        }

        return self::$cache[$key] = $out;
    }

    /**
     * First URL segments the import's own entries use: a base WordPress never had must not cover them.
     *
     * @return array<string, true>
     */
    private static function firstSegments(Plan $plan, BundleReader $bundle): array
    {
        $out = [];
        foreach ($plan->channels() as $c) {
            $first = explode('/', trim((string) ($c['url_pattern'] ?? ''), '/'))[0];
            if ($first !== '' && ! str_contains($first, '{')) {
                $out[strtolower($first)] = true;
                continue;
            }
            $cursor = $bundle->cursor('content/' . $c['post_type'] . '.ndjson');
            while (($e = $cursor->next()) !== null) {
                if (empty($e['parent'])) {
                    $out[strtolower((string) ($e['slug'] ?? ''))] = true;
                }
            }
            $cursor->close();
        }

        return $out;
    }

    /** Starter template name for a base and depth: archive_category, archive_category_2… */
    public static function templateName(string $base, int $depth): string
    {
        $name = 'archive_' . trim(preg_replace('/[^a-z0-9_-]+/', '_', strtolower($base)), '_');

        return $depth > 1 ? $name . '_' . $depth : $name;
    }

    /**
     * The template route for one depth: /category/{p1}/{cat}/{page:pagination}. Optional segments
     * (route_required off) make only the page number optional. They also make the slash between
     * {p1} and {cat} optional, so depth 1 must match first: EE orders equal routes by template
     * name, and archive_category sorts before archive_category_2.
     */
    public static function route(string $base, int $depth): string
    {
        $segments = [];
        for ($i = 1; $i < $depth; $i++) {
            $segments[] = '{p' . $i . '}';
        }
        $segments[] = '{cat}';
        $segments[] = '{page:pagination}';

        return '/' . $base . '/' . implode('/', $segments);
    }

    /**
     * A term's archive URL on the new site (site-relative), or [null, reason] when there is none.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function path(Context $ctx, string $taxonomy, int $termId): array
    {
        if (! StarterTemplates::enabled($ctx->plan)) {
            return [null, 'no starter templates, so no archive template'];
        }
        $a = self::planned($ctx->plan, $ctx->bundle)[$taxonomy] ?? null;
        if ($a === null) {
            return [null, 'no archive template for this taxonomy'];
        }
        $catId = (int) $ctx->map->eeId('term', CategoryImporter::key($taxonomy, $termId));
        if (! $catId) {
            return [null, 'the category was not imported'];
        }
        $titles = [];
        for ($guard = 0; $catId && $guard < 50; $guard++) {
            $row = ee()->db->select('cat_url_title, parent_id')->where('cat_id', $catId)->get('categories')->row_array();
            if (! $row) {
                break;
            }
            array_unshift($titles, (string) $row['cat_url_title']);
            $catId = (int) $row['parent_id'];
        }
        if (! $titles) {
            return [null, 'the category was not imported'];
        }
        if (count($titles) > $a['depth']) {
            return [null, sprintf('category archive deeper than %d levels', $a['depth'])];
        }
        if (! StarterTemplates::templateId($ctx, self::templateName($a['base'], count($titles)))) {
            return [null, 'the archive template was not created'];
        }

        return ['/' . $a['base'] . '/' . implode('/', $titles), null];
    }

    /** @return string[] slugs from the top ancestor down to the term */
    private static function chain(array $list, int $id): array
    {
        $slugs = [];
        $seen = [];
        while ($id && isset($list[$id]) && ! isset($seen[$id])) {
            $seen[$id] = true;
            array_unshift($slugs, rawurldecode((string) $list[$id]['slug'])); // as base() compares it
            $id = (int) ($list[$id]['parent'] ?? 0);
        }

        return $slugs;
    }

    /** "/category/garden-tips/fall/" with chain [garden-tips, fall] → "category"; null when it does not fit. */
    private static function base(string $link, array $chain): ?string
    {
        $path = trim(rawurldecode((string) parse_url($link, PHP_URL_PATH)), '/');
        $tail = implode('/', $chain);
        if ($path === '' || $tail === '' || ! str_ends_with('/' . $path, '/' . $tail)) {
            return null; // ?cat=5 links (plain permalinks), or a plugin's own term URLs
        }
        $base = trim(substr($path, 0, -strlen($tail)), '/');

        return $base !== '' && preg_match('#^[a-z0-9_/-]+$#i', $base) ? $base : null;
    }
}
