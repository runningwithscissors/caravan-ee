<?php

namespace BisonDigital\Caravan\Plan;

use BisonDigital\Caravan\Import\IdentityMap;
use BisonDigital\Caravan\Import\StructureTree;

/**
 * Problems the site would have after importing with this plan, worked out from the plan and the
 * site's current settings (so they follow edits to either): shown on the plan screen and in
 * the report. Caravan never changes the settings itself.
 */
final class Warnings
{
    /**
     * Entries already in a channel this plan reuses move with it when the plan lists the channel
     * under another page: a second WordPress site imported into the same channel.
     *
     * @return string[]
     */
    private static function movedListings(Plan $plan, array $structure, array $listed): array
    {
        $out = [];
        $map = new IdentityMap((string) ($plan->get('source')['site'] ?? ''));
        foreach ($listed as $type) {
            $c = $plan->channel((string) $type);
            $id = (int) ($c['reuse_existing_id'] ?? 0);
            if (! $id) {
                continue;
            }
            $page = (int) ee()->db->select('entry_id')->where('listing_cid', $id)->where('entry_id >', 0)->get('structure')->row('entry_id');
            $target = (int) $map->eeId('entry', (string) (((array) ($structure['listings'] ?? []))[$type] ?? ''));
            if (! $page || $page === $target) {
                continue;
            }
            $ours = array_map(fn ($r) => (int) $r['ee_id'], $map->rows('entry'));
            if ($ours) {
                ee()->db->where_not_in('entry_id', $ours);
            }
            $n = ee()->db->where('channel_id', $id)->count_all_results('channel_titles');
            if ($n) {
                $out[] = sprintf(
                    'The channel "%s" already has %d entries, listed under %s in Structure. This plan lists the channel under another page, so those entries move there and their addresses change. Give this import a channel of its own (a new name in the plan) to leave them where they are.',
                    $c['title'] ?? $c['name'],
                    $n,
                    StructureTree::uriFor($page) ?? 'another page'
                );
            }
        }

        return $out;
    }

    /** @return string[] */
    public static function for(Plan $plan): array
    {
        $out = [];
        $structure = (array) $plan->get('structure', []);
        $listed = ! empty($structure['enabled']) && StructureTree::available() ? array_keys((array) ($structure['listings'] ?? [])) : [];
        $root = [];
        foreach ($plan->channels() as $c) {
            if (($c['url_pattern'] ?? '') === '/{url_title}' && ! in_array($c['post_type'], $listed, true) && ($c['entries'] ?? 0) > 0) {
                $root[] = $c['title'] ?? $c['name'];
            }
        }
        if ($root && ee()->config->item('strict_urls') === 'y') {
            $out[] = sprintf(
                '%s will keep WordPress addresses like /post-name, but this site has Strict URLs on, so EE will show "page not found" for them. Either list them under a page in Structure (Structure → List posts under this page), or turn Strict URLs off in Settings → Template Settings.',
                implode(', ', $root)
            );
        }

        $languages = (string) ($plan->get('source')['multilingual'] ?? '');
        if ($languages !== '') {
            $out[] = sprintf(
                'The WordPress site is multilingual (%s). Each translation imports as an entry of its own, in the same channel as the original and with nothing linking the two, and its language is not recorded. Addresses with a language prefix (/fr/…) work only with redirects on, which send them to the entry\'s address here.',
                $languages === 'wpml' ? 'WPML' : ucfirst($languages)
            );
        }

        $embeds = 0;
        foreach ((array) $plan->get('not_mapped', []) as $type => $n) {
            $embeds += $plan->channel((string) $type) !== null ? (int) ($n['embeds_as_links'] ?? 0) : 0;
        }
        if ($embeds > 0) {
            $out[] = sprintf(
                '%d embedded %s (videos, posts from other sites) will import as plain links: WordPress had not cached %s when the bundle was made, and the export never fetches one. To keep them, view those entries once on the WordPress site (WordPress caches each embed then) and export again. The report lists them.',
                $embeds,
                $embeds === 1 ? 'item' : 'items',
                $embeds === 1 ? 'it' : 'them'
            );
        }

        array_push($out, ...self::movedListings($plan, $structure, $listed));

        return $out;
    }
}
