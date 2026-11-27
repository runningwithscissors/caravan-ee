<?php

namespace BisonDigital\Corral\Import;

/**
 * Writes the run's report into the job directory:
 *
 *   report.json    everything, machine-readable
 *   report.md      the same for people: counts, fallbacks, unresolved references, media
 *                  problems, entries needing attention, unmapped data, links left in content
 *   redirects.csv  old_url,channel,url_title,entry_id: every entry permalink and every
 *                  old slug, for redirects and routing
 */
final class ReportWriter
{
    private const EXAMPLES = 20;

    private Context $ctx;

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
    }

    public function write(string $dir): void
    {
        $redirects = $this->redirects($dir . '/redirects.csv');
        $data = $this->ctx->report->toArray();
        $data['redirects'] = $redirects;
        $data['not_mapped'] = $this->ctx->plan->get('not_mapped', []);
        $data['source'] = $this->ctx->plan->get('source', []);

        file_put_contents($dir . '/report.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        file_put_contents($dir . '/report.md', $this->markdown($data));
    }

    private function markdown(array $data): string
    {
        $src = $data['source'];
        $md = '# ' . CORRAL_NAME . " import report\n\n";
        $md .= sprintf("Source: %s (%s), Caravan format %s, exported %s.\n\n", $src['name'] ?? '?', $src['site'] ?? '?', $src['format_version'] ?? '?', $src['generated_at'] ?? '?');

        $md .= "## Counts\n\n| Phase | Result | Count |\n|---|---|---:|\n";
        foreach ($data['counts'] as $phase => $counts) {
            foreach ($counts as $what => $n) {
                $md .= "| {$phase} | {$what} | {$n} |\n";
            }
        }
        $md .= sprintf("| redirects | rows in redirects.csv | %d |\n\n", $data['redirects']);

        $notes = $data['notes'];
        $sections = [
            'fallbacks'                                     => ['Fields imported with a fallback', 'These WordPress fields have no exact EE equivalent; values were kept in the form described.'],
            'unresolved references'                         => ['Unresolved references', 'IDs that point at something not in the bundle (or not imported). They were left empty, never guessed.'],
            'missing media'                                 => ['Media files not found', 'Not present under --media-from. References to them are empty.'],
            'media checksum mismatch (imported anyway)'     => ['Media files whose checksum differs from the bundle', 'Imported anyway; the copy under --media-from may be newer or damaged.'],
            'media URLs left unchanged (file not imported)' => ['Media URLs left in content', 'URLs under the WordPress uploads path whose file was not imported.'],
            'entries'                                       => ['Entries needing attention', null],
            'flexible content rows skipped (layout not in the plan)' => ['Flexible content rows skipped', null],
            'members'                                       => ['Members', null],
            'not imported'                                  => ['Not imported', null],
            'term meta not imported'                        => ['Term meta not imported (per taxonomy)', null],
            'unmapped meta keys'                            => ['Other post meta not mapped (entries per key)', 'Map a key to a field in the plan (meta_other) to import it.'],
            'WordPress links left in content'               => ['Links to WordPress pages left in content', 'These still point at the old site. Redirect them with redirects.csv, or rewrite them once the EE URLs are final.'],
        ];
        foreach ($sections as $topic => [$title, $intro]) {
            if (empty($notes[$topic])) {
                continue;
            }
            $md .= $this->section($title, $intro, $notes[$topic]);
            unset($notes[$topic]);
        }
        foreach ($notes as $topic => $items) {
            $md .= $this->section(ucfirst($topic), null, $items);
        }

        $md .= "## In the bundle but not imported by this release\n\n";
        $labels = [
            'seo'                => 'with SEO values (a later release imports them into MetaCraft)',
            'sticky'             => 'sticky',
            'comments_open'      => 'with comments open',
            'template'           => 'with a custom template',
            'password_protected' => 'password-protected',
            'builder_content'    => 'built with a page builder (imported as rendered HTML)',
            'render_errors'      => 'that WordPress could not render',
        ];
        foreach ($data['not_mapped'] as $type => $n) {
            $bits = [];
            foreach ($labels as $key => $label) {
                if (! empty($n[$key])) {
                    $bits[] = "{$n[$key]} {$label}";
                }
            }
            if ($bits) {
                $md .= "- **{$type}**: " . implode('; ', $bits) . "\n";
            }
        }

        return $md . "\n";
    }

    private function section(string $title, ?string $intro, array $items): string
    {
        arsort($items);
        $md = "## {$title}\n\n" . ($intro ? $intro . "\n\n" : '');
        $md .= sprintf("%d distinct, %d occurrences.\n\n", count($items), array_sum($items));
        foreach (array_slice($items, 0, self::EXAMPLES, true) as $item => $n) {
            $md .= "- {$item}" . ($n > 1 ? " ({$n})" : '') . "\n";
        }
        if (count($items) > self::EXAMPLES) {
            $md .= sprintf("- … and %d more (see report.json)\n", count($items) - self::EXAMPLES);
        }

        return $md . "\n";
    }

    /**
     * One row per final entry permalink and old slug: old_url, channel, url_title, entry_id,
     * new_url, status (redirect / unchanged / conflict / skipped-not-final / not-created).
     * When Corral holds redirects for this source, also writes redirects.nginx.conf and
     * redirects.htaccess from exp_corral_redirects, so they match what Corral serves.
     *
     * @return int rows written to redirects.csv
     */
    private function redirects(string $path): int
    {
        $fh = fopen($path, 'wb');
        fputcsv($fh, ['old_url', 'channel', 'url_title', 'entry_id', 'new_url', 'status']);
        $rows = 0;
        $urls = new UrlBuilder($this->ctx);
        $table = Redirects::available();
        foreach ($this->ctx->plan->channels() as $channel) {
            $cursor = $this->ctx->bundle->cursor('content/' . $channel['post_type'] . '.ndjson');
            while (($e = $cursor->next()) !== null) {
                $entryId = $this->ctx->map->eeId('entry', (string) $e['id']);
                if (! $entryId || empty($e['permalink'])) {
                    continue;
                }
                $urlTitle = (string) ee()->db->select('url_title')->where('entry_id', $entryId)->get('channel_titles')->row('url_title');
                $final = ! empty($e['permalink_is_final']);
                $new = $final ? $urls->path($e, $channel, $entryId) : null;
                foreach (RedirectImporter::oldUrls($e) as $url) {
                    $status = 'skipped-not-final';
                    if ($final) {
                        $old = Redirects::normalize($url);
                        $status = $new === null ? 'not-created' : ($old === $new ? 'unchanged' : 'not-created');
                        if ($table && $new !== null && $old !== $new) {
                            $row = ee()->db->select('id')->where('site_id', $this->ctx->siteId)->where('old_hash', Redirects::hash($this->ctx->siteId, $old))->get(Redirects::table())->row('id');
                            if ($row) {
                                $status = (int) $row === (int) $this->ctx->map->eeId('redirect', Redirects::hash($this->ctx->siteId, $old)) ? 'redirect' : 'conflict';
                            }
                        }
                    }
                    fputcsv($fh, [$url, $channel['name'], $urlTitle, $entryId, (string) $new, $status]);
                    $rows++;
                }
            }
            $cursor->close();
        }
        fclose($fh);

        if ($table) {
            $this->serverRules(dirname($path));
        }

        return $rows;
    }

    /**
     * nginx and Apache equivalents of the redirects Corral serves for this source, so a site
     * can move them into its server configuration and uninstall Corral.
     */
    private function serverRules(string $dir): void
    {
        $rows = ee()->db->select('old_path, new_url, status')
            ->where('site_id', $this->ctx->siteId)
            ->where('source_site', $this->ctx->bundle->sourceSite())
            ->order_by('old_path')
            ->get(Redirects::table())->result_array();
        if (! $rows) {
            @unlink($dir . '/redirects.nginx.conf');
            @unlink($dir . '/redirects.htaccess');

            return;
        }

        $byPath = [];
        foreach ($rows as $r) {
            [$p, $q] = array_pad(explode('?', $r['old_path'], 2), 2, '');
            $byPath[$p][$q] = $r;
        }

        $nginx = "# Redirects from " . $this->ctx->bundle->sourceSite() . " (" . CORRAL_NAME . "). Include inside the server block.\n";
        $apache = "# Redirects from " . $this->ctx->bundle->sourceSite() . " (" . CORRAL_NAME . "). Place before ExpressionEngine's rules.\n<IfModule mod_rewrite.c>\nRewriteEngine On\n";
        foreach ($byPath as $p => $variants) {
            uksort($variants, fn ($a, $b) => ($a === '') <=> ($b === '')); // query variants before the plain path
            $re = '^' . preg_quote($p === '/' ? '/' : $p, '#') . ($p === '/' ? '' : '/?') . '$';
            $nginx .= 'location ~ "' . str_replace('"', '\\"', $re) . "\" {\n";
            foreach ($variants as $q => $r) {
                if ($q !== '') {
                    $nginx .= '    if ($args = "' . str_replace('"', '\\"', $q) . '") { return ' . (int) $r['status'] . ' ' . $r['new_url'] . "; }\n";
                }
            }
            if (isset($variants[''])) {
                $nginx .= '    return ' . (int) $variants['']['status'] . ' ' . $variants['']['new_url'] . ";\n";
            }
            $nginx .= "}\n";

            $apacheRe = '^' . preg_quote(ltrim($p, '/'), '#') . ($p === '/' ? '' : '/?') . '$';
            foreach ($variants as $q => $r) {
                if ($q !== '') {
                    $apache .= 'RewriteCond %{QUERY_STRING} ^' . preg_quote($q, '#') . "$\n";
                }
                $apache .= 'RewriteRule "' . $apacheRe . '" "' . $r['new_url'] . (str_contains($r['new_url'], '?') ? '' : '?') . '" [R=' . (int) $r['status'] . ",L,NE]\n";
            }
        }
        $apache .= "</IfModule>\n";

        file_put_contents($dir . '/redirects.nginx.conf', $nginx);
        file_put_contents($dir . '/redirects.htaccess', $apache);
    }
}
