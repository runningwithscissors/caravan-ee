<?php

namespace BisonDigital\Corral\Commands;

use BisonDigital\Corral\Bundle\BundleReader;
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
            $cli->write('  Unresolved references in the bundle (left empty on import): ' . json_encode($unresolved));
        }
    }
}
