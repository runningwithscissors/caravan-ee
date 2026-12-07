<?php

namespace BisonDigital\Caravan\ControlPanel;

use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Plan\Plan;
use BisonDigital\Caravan\Plan\PlanConflict;

/**
 * The editable subset of a plan for the control panel: channels (import, short name, title,
 * URL pattern), fields (import, short name, label), status mapping, members, upload
 * destination, SEO and redirects. Everything else stays editable through the plan JSON.
 *
 * apply() returns a new Plan validated by the same Plan::validate() as the CLI.
 */
final class PlanForm
{
    /**
     * @param array $post ee()->input->post() data
     * @throws PlanConflict
     */
    public static function apply(Plan $plan, array $post, ?BundleReader $bundle = null): Plan
    {
        $data = $plan->data();

        foreach ($data['channels'] as $i => &$channel) {
            $in = $post['channels'][$i] ?? null;
            if (! is_array($in)) {
                continue;
            }
            $channel['import'] = ! empty($in['import']);
            $channel['name'] = self::shortName($in['name'] ?? $channel['name']);
            $channel['title'] = trim((string) ($in['title'] ?? $channel['title'])) ?: $channel['title'];
            $channel['url_pattern'] = trim((string) ($in['url_pattern'] ?? $channel['url_pattern'] ?? ''));
        }
        unset($channel);

        $fields = (array) ($post['fields'] ?? []);
        foreach ($data['field_groups'] as &$group) {
            foreach ($group['fields'] as &$spec) {
                self::applyField($spec, $fields);
                foreach ($spec['layouts'] ?? [] as &$layout) {
                    foreach ($layout['fields'] as &$inner) {
                        self::applyField($inner, $fields);
                    }
                    unset($inner);
                }
                unset($layout);
            }
            unset($spec);
        }
        unset($group);

        foreach ((array) ($post['statuses'] ?? []) as $wp => $ee) {
            if (isset($data['statuses'][$wp]) && preg_match('/^[a-z0-9_ -]{1,50}$/i', (string) $ee)) {
                $data['statuses'][$wp] = (string) $ee;
            }
        }

        if (isset($post['members']) && is_array($post['members'])) {
            $m = $post['members'];
            if (in_array($m['strategy'] ?? '', ['match-or-assign', 'match-or-create'], true)) {
                $data['members']['strategy'] = $m['strategy'];
            }
            if (! empty($m['fallback_member_id'])) {
                $data['members']['fallback_member_id'] = (int) $m['fallback_member_id'];
            }
            if (! empty($m['role_id'])) {
                $data['members']['role_id'] = (int) $m['role_id'];
            }
        }

        if (isset($post['upload_destination'])) {
            $id = (int) $post['upload_destination'];
            $data['upload_destination']['reuse_existing_id'] = $id > 0 ? $id : null;
        }

        if (isset($data['seo'])) {
            $data['seo']['enabled'] = ! empty($post['seo_enabled']) && ! empty($data['seo']['target']);
            if (in_array($post['seo_mode'] ?? '', ['fill-empty', 'overwrite'], true)) {
                $data['seo']['mode'] = $post['seo_mode'];
            }
        }
        if (isset($data['redirects'])) {
            $data['redirects']['enabled'] = ! empty($post['redirects_enabled']);
        }
        if (isset($data['seo']) && ! empty($post['seo_fallback_present'])) {
            $data['seo']['fallbacks'] = ! empty($post['seo_fallback']) ? array_keys((array) ($data['seo']['fallback_entries'] ?? [])) : [];
        }
        if (isset($data['comments']) && ! empty($post['comments_present'])) {
            $data['comments']['import'] = ! empty($post['comments_import']);
            $data['comments']['statuses']['pending'] = ! empty($post['comments_pending']) ? 'p' : null;
        }
        if (isset($data['structure']) && ! empty($post['structure_present'])) {
            $data['structure']['enabled'] = ! empty($post['structure_enabled']);
            $data['structure']['hide_unlisted'] = ! empty($post['structure_hide_unlisted']);
            $tpl = (string) ($post['structure_template_id'] ?? '0');
            $data['structure']['template_id'] = $tpl === 'starter' ? 'starter' : (int) $tpl;
            $menu = (string) ($post['structure_main_menu'] ?? '');
            if ($menu === '') {
                $data['structure']['main_menu'] = null;
            } elseif (preg_match('/^(classic|block):(\d+)$/', $menu, $m)
                && ! (($data['structure']['main_menu']['source'] ?? '') === $m[1] && (int) ($data['structure']['main_menu']['id'] ?? 0) === (int) $m[2])) {
                $data['structure']['main_menu'] = ['id' => (int) $m[2], 'source' => $m[1], 'name' => self::menuName($bundle, $m[1], (int) $m[2]), 'why' => 'chosen in the control panel'];
            }
            $listing = (int) ($post['structure_listing_post'] ?? 0);
            $listings = (array) ($data['structure']['listings'] ?? []);
            if ($listing > 0) {
                $listings['post'] = $listing;
            } else {
                unset($listings['post']);
            }
            $data['structure']['listings'] = (object) $listings;
        }
        if (isset($data['templates']) && ! empty($post['templates_present'])) {
            $data['templates']['create'] = ! empty($post['templates_create']);
            $data['menus']['snippets'] = ! empty($post['menus_snippets']);
            if (! $data['templates']['create'] && isset($data['structure'])) {
                // Without starter templates, "starter" has nothing to point at.
                foreach (['template_id', 'listing_template_id'] as $k) {
                    if (($data['structure'][$k] ?? 0) === 'starter') {
                        $data['structure'][$k] = 0;
                    }
                }
            }
        }
        $choices = ['builder_html' => ['clean', 'keep'], 'links' => ['rewrite', 'keep'], 'forms' => ['keep', 'remove'], 'body_editor' => ['mason', 'rte'], 'builder_layout' => ['pagecraft', 'none'], 'flexible' => ['fluid', 'mason']];
        foreach ($choices as $key => $allowed) {
            if (in_array($post['content_' . $key] ?? null, $allowed, true)) {
                $data['content'][$key] = $post['content_' . $key];
            }
        }

        $new = new Plan($data);
        $problems = [];
        foreach ($new->channels() as $c) {
            if ($c['url_pattern'] !== '' && ! str_contains($c['url_pattern'], '{url_title}') && ! str_contains($c['url_pattern'], '{entry_id}')) {
                $problems[] = sprintf(lang('caravan_pattern_needs_token'), $c['name']);
            }
        }
        if ($problems) {
            throw new PlanConflict($problems);
        }
        $new->validate();

        return $new;
    }

    /**
     * Rows for the field table: every field spec, including Fluid layout fields.
     *
     * @return array<int, array{key: string, group: string, spec: array, layout: ?string}>
     */
    public static function fieldRows(Plan $plan): array
    {
        $rows = [];
        foreach ($plan->data()['field_groups'] as $group) {
            foreach ($group['fields'] as $spec) {
                $rows[] = ['key' => $spec['key'], 'group' => $group['title'], 'spec' => $spec, 'layout' => null];
                foreach ($spec['layouts'] ?? [] as $layout) {
                    foreach ($layout['fields'] as $inner) {
                        $rows[] = ['key' => $inner['key'], 'group' => $group['title'], 'spec' => $inner, 'layout' => $layout['label']];
                    }
                }
            }
        }

        return $rows;
    }

    /** An example new URL for a channel's pattern, from the first entry in the bundle. */
    public static function example(array $channel, ?array $entry): string
    {
        $pattern = (string) ($channel['url_pattern'] ?? '');
        if ($pattern === '') {
            return '—';
        }
        $slug = $entry ? rawurldecode((string) $entry['slug']) : 'example';
        $ts = $entry && ! empty($entry['date_gmt']) ? strtotime($entry['date_gmt']) : time();

        return '/' . trim(strtr($pattern, [
            '{url_title}' => $slug ?: 'example',
            '{entry_id}' => '123',
            '{channel}' => $channel['name'],
            '{year}' => gmdate('Y', $ts),
            '{month}' => gmdate('m', $ts),
            '{day}' => gmdate('d', $ts),
            '{parent_path}' => '',
            '{category}' => 'category',
        ]), '/');
    }

    private static function applyField(array &$spec, array $fields): void
    {
        $in = $fields[md5($spec['key'])] ?? null;
        if (! is_array($in) || empty($spec['type'])) {
            return;
        }
        // A field imports unless the plan says otherwise (Plan::imports): only write the
        // key when it changes something, so saving an untouched plan leaves its JSON identical.
        $import = ! empty($in['import']);
        if (! $import || array_key_exists('import', $spec)) {
            $spec['import'] = $import;
        }
        $spec['name'] = self::shortName($in['name'] ?? $spec['name']);
        $label = trim((string) ($in['label'] ?? ''));
        if ($label !== '') {
            $spec['label'] = mb_substr($label, 0, 50);
        }
    }

    private static function shortName($value): string
    {
        return strtolower(trim(preg_replace('/[^A-Za-z0-9_]+/', '_', (string) $value), '_'));
    }

    /** The bundle's name for a menu, so the plan and the report can show it. */
    private static function menuName(?BundleReader $bundle, string $source, int $id): string
    {
        if (! $bundle || ! $bundle->hasFile('menus.ndjson')) {
            return '';
        }
        $cursor = $bundle->cursor('menus.ndjson');
        $name = '';
        while (($m = $cursor->next()) !== null) {
            if ($m['source'] === $source && (int) $m['id'] === $id) {
                $name = (string) $m['name'];
                break;
            }
        }
        $cursor->close();

        return $name;
    }
}
