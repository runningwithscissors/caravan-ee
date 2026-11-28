<?php

namespace BisonDigital\Caravan\Plan;

use BisonDigital\Caravan\Import\StructureTree;

/**
 * Problems the site would have after importing with this plan, worked out from the plan and the
 * site's current settings (so they follow edits to either): shown on the plan screen and in
 * the report. Caravan never changes the settings itself.
 */
final class Warnings
{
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

        return $out;
    }
}
