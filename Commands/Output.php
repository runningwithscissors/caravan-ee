<?php

namespace BisonDigital\Caravan\Commands;

use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Plan\Plan;
use ExpressionEngine\Cli\Cli;

/**
 * Shared console output.
 */
final class Output
{
    public static function bundleSummary(Cli $cli, BundleReader $bundle): void
    {
        $m = $bundle->manifest();
        $site = $m['site'] ?? [];
        $detected = $m['detected'] ?? [];

        $cli->info(sprintf('Bundle verified: %d files, all checksums match.', count($m['files'] ?? [])));
        $cli->write(sprintf('  Source:    %s (%s)', $site['name'] ?? '?', $bundle->sourceSite()));
        $cli->write(sprintf(
            '  Format:    %s %s, generated %s by %s %s',
            $m['format'] ?? '?',
            $m['format_version'] ?? '?',
            $m['generated_at'] ?? '?',
            $m['generator']['plugin'] ?? '?',
            $m['generator']['version'] ?? '?'
        ));
        $cli->write(sprintf('  WordPress: %s, timezone %s, language %s', $site['wp_version'] ?? '?', $site['timezone'] ?? '?', $site['language'] ?? '?'));
        $cli->write(sprintf(
            '  Detected:  fields %s, SEO %s%s',
            $detected['fields'] ?? 'none',
            $detected['seo'] ?? 'none',
            ! empty($detected['builders']) ? ', page builders ' . implode(', ', $detected['builders']) : ''
        ));
        if (! empty($m['options']['no_pii'])) {
            $cli->write('  Exported with --no-pii: member emails are absent, so members cannot be matched by email.');
        }

        $rows = [];
        foreach ($bundle->contentTypes() as $type) {
            $rows[] = ['content/' . $type, $bundle->count('content', $type)];
        }
        foreach (['terms', 'users', 'media'] as $what) {
            $rows[] = [$what, $bundle->count($what)];
        }
        $cli->table(['File', 'Records'], $rows);

        $unresolved = array_filter((array) ($m['counts']['unresolved_references'] ?? []));
        if ($unresolved) {
            $cli->write('  Unresolved references in the bundle (left empty on import): ' . implode(', ', array_map(fn ($k, $n) => "{$k} ({$n})", array_keys($unresolved), $unresolved)) . '.');
        }
    }

    public static function planSummary(Cli $cli, Plan $plan): void
    {
        $data = $plan->data();

        $rows = [];
        foreach ($plan->channels() as $c) {
            $fields = 0;
            foreach ($c['field_groups'] as $key) {
                $fields += count(array_filter($plan->fieldGroup($key)['fields'] ?? [], fn ($f) => Plan::imports($f)));
            }
            $rows[] = [
                $c['post_type'],
                $c['name'] . ' "' . $c['title'] . '"' . ($c['reuse_existing_id'] ? ' (existing #' . $c['reuse_existing_id'] . ')' : ''),
                $c['entries'],
                implode(', ', $c['category_groups']) ?: '—',
                count($c['field_groups']) . ' groups, ' . $fields . ' fields',
            ];
        }
        $cli->write('Channels');
        $cli->table(['Post type', 'Channel', 'Entries', 'Category groups', 'Fields'], $rows);
        $off = array_filter($data['channels'] ?? [], fn ($c) => empty($c['import']));
        if ($off) {
            $cli->write('Not imported (set "import": true in the plan to include):');
            foreach ($off as $c) {
                $cli->write("  - {$c['post_type']}: {$c['entries']} entries" . (! empty($c['import_note']) ? " ({$c['import_note']})" : ''));
            }
        }

        $rows = [];
        foreach ($plan->fieldGroups() as $g) {
            foreach ($g['fields'] as $f) {
                $rows[] = [$g['short_name'], $f['name'] ?? '—', ($f['acf_type'] ?? 'core') . ' → ' . ($f['type'] ?? 'skipped'), self::note($f)];
                foreach ($f['layouts'] ?? [] as $layout) {
                    foreach ($layout['fields'] as $inner) {
                        $rows[] = ['  ' . $layout['group']['short_name'], $inner['name'] ?? '—', ($inner['acf_type'] ?? '') . ' → ' . ($inner['type'] ?? 'skipped'), self::note($inner)];
                    }
                }
            }
        }
        $cli->write('Fields');
        $cli->table(['Field group', 'EE field', 'Type', 'Notes'], $rows);

        foreach ($data['unassigned_field_groups'] ?? [] as $g) {
            $cli->write(sprintf('Not created: field group %s ("%s"): %s.', $g['key'], $g['title'], $g['reason']));
        }

        $map = [];
        foreach ($data['statuses'] as $wp => $ee) {
            $map[] = "{$wp}→{$ee}";
        }
        $cli->write('Statuses:  ' . implode(', ', $map));
        $m = $data['members'];
        $cli->write(sprintf('Members:   %s (unmatched authors → member #%d)', $m['strategy'], $m['fallback_member_id']));
        $u = $data['upload_destination'];
        $cli->write('Files:     ' . ($u['reuse_existing_id'] ? 'existing upload destination #' . $u['reuse_existing_id'] : sprintf('new upload destination "%s" at %s', $u['name'], $u['server_path'])));

        if (isset($data['redirects'])) {
            $cli->write('Redirects: ' . ($data['redirects']['enabled'] ? 'on (' . $data['redirects']['status'] . ')' : 'off') . ' — patterns: ' . implode(', ', array_map(fn ($c) => $c['name'] . ' ' . ($c['url_pattern'] ?? '—'), $plan->channels())));
        }
        $bits = ['links ' . $plan->contentSetting('links')];
        if (! empty($data['content']['builder_entries'])) {
            array_unshift($bits, 'page-builder HTML ' . $plan->contentSetting('builder_html') . " ({$data['content']['builder_entries']} entries; originals kept in hidden *_builder_html fields)");
        }
        if (! empty($data['content']['form_entries'])) {
            $bits[] = 'forms ' . $plan->contentSetting('forms') . " ({$data['content']['form_entries']} entries; listed in the report)";
        }
        $cli->write('Content:   ' . implode('; ', $bits));
        if (isset($data['comments'])) {
            $cli->write('Comments:  ' . (! empty($data['comments']['import']) ? 'on' : 'off') . " ({$data['comments']['entries']} in the bundle) — " . $data['comments']['note']);
        }
        if (isset($data['structure'])) {
            $st = $data['structure'];
            $cli->write('Structure: ' . (! empty($st['enabled']) ? 'on' : 'off') . ' — pages: ' . implode(', ', (array) $st['page_channels'])
                . '; main menu: ' . (! empty($st['main_menu']) ? $st['main_menu']['name'] . ' (' . $st['main_menu']['why'] . ')' : 'none')
                . '; listings: ' . (((array) $st['listings']) ? implode(', ', array_map(fn ($t, $p) => "{$t} under page {$p}", array_keys((array) $st['listings']), (array) $st['listings'])) : 'none')
                . '; template: ' . ($st['template_id'] === 'starter' ? 'starter templates' : ((int) $st['template_id'] ?: 'none')));
        }
        if (isset($data['seo'])) {
            $cli->write('SEO:       ' . ($data['seo']['enabled'] ? 'on, ' . $data['seo']['mode'] . ' — ' : 'off — ') . $data['seo']['note']);
        }

        $notes = [];
        $keys = ['comments_open', 'template', 'password_protected', 'builder_content', 'render_errors', 'embeds_as_links'];
        if (empty($data['seo']['enabled'])) {
            $keys[] = 'seo';
        }
        foreach ($data['not_mapped'] as $type => $n) {
            if ($plan->channel($type) === null) {
                continue;
            }
            foreach ($keys as $k) {
                if (! empty($n[$k])) {
                    $notes[] = "{$type}: {$n[$k]} {$k}";
                }
            }
            if (! empty($n['meta_other'])) {
                $notes[] = "{$type}: " . count($n['meta_other']) . ' other meta keys (' . implode(', ', array_slice(array_keys($n['meta_other']), 0, 5)) . (count($n['meta_other']) > 5 ? ', …' : '') . ')';
            }
        }
        if ($notes) {
            $cli->write('Not mapped (listed in the plan under not_mapped):');
            foreach ($notes as $note) {
                $cli->write('  - ' . $note);
            }
        }
    }

    private static function note(array $spec): string
    {
        if (! empty($spec['skip'])) {
            return 'skipped: ' . $spec['skip'];
        }
        if (! empty($spec['fallback'])) {
            return 'fallback: ' . $spec['fallback'];
        }
        if (! empty($spec['columns'])) {
            return count($spec['columns']) . ' columns: ' . implode(', ', array_map(fn ($c) => $c['name'] . ' (' . $c['type'] . ')', $spec['columns']));
        }
        if (! empty($spec['layouts'])) {
            return count($spec['layouts']) . ' layouts: ' . implode(', ', array_column($spec['layouts'], 'name'));
        }

        return '';
    }
}
