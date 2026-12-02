<?php

namespace BisonDigital\Caravan\Import;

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

        $menus = (new MenuReport($this->ctx))->build();
        if ($menus) {
            file_put_contents($dir . '/menus.json', json_encode($menus, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }

        file_put_contents($dir . '/report.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        file_put_contents($dir . '/report.md', $this->markdown($data) . MenuReport::markdown($menus));
    }

    private function markdown(array $data): string
    {
        $src = $data['source'];
        $md = '# ' . CARAVAN_NAME . " import report\n\n";
        $md .= sprintf("Source: %s (%s), Caravan format %s, exported %s.\n\n", html_entity_decode((string) ($src['name'] ?? '?'), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $src['site'] ?? '?', $src['format_version'] ?? '?', $src['generated_at'] ?? '?');

        $md .= "## Counts\n\n| Phase | Result | Count |\n|---|---|---:|\n";
        foreach ($data['counts'] as $phase => $counts) {
            foreach ($counts as $what => $n) {
                $md .= "| {$phase} | {$what} | {$n} |\n";
            }
        }
        $md .= sprintf("| redirects | rows in redirects.csv | %d |\n\n", $data['redirects']);

        $warnings = \BisonDigital\Caravan\Plan\Warnings::for($this->ctx->plan);
        if ($warnings) {
            $md .= "## Warnings\n\n" . implode('', array_map(fn ($w) => "- {$w}\n", $warnings)) . "\n";
        }
        $md .= $this->starterTemplates();

        $content = $data['counts']['content'] ?? [];
        if (! empty($content['page-builder entries cleaned'])) {
            $md .= "## Page-builder content\n\n";
            $md .= sprintf("%d entries cleaned to plain HTML: %s KB → %s KB, %d wrapper elements removed. ", $content['page-builder entries cleaned'], number_format(($content['page-builder bytes before cleaning'] ?? 0) / 1024, 1), number_format(($content['page-builder bytes after cleaning'] ?? 0) / 1024, 1), $content['page-builder wrappers unwrapped'] ?? 0);
            $md .= "The HTML exactly as exported is kept in each channel's hidden `{channel}_builder_html` field; set `content.builder_html` to `keep` in the plan to import it unchanged.\n\n";
        }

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
            'unmapped meta keys'                            => ['Other post meta not mapped (entries per key)', 'To import one, add a field to one of the plan\'s field groups with "source": {"meta": "the_key"}.'],
            'entries left out (skip_entries in the plan)'   => ['Entries left out', 'Listed under skip_entries in the plan: WooCommerce\'s shop, cart, checkout and account pages are its own store screens, which EE has no equivalent for (products, when the bundle has them, import as a channel of their own). Remove an entry from the list to import it.'],
            'redirect plugin rules not imported'            => ['Redirects from the old site not imported', 'Rules a WordPress redirect plugin kept that EE cannot match the same way. Recreate the ones still needed by hand.'],
            'WordPress links left in content'               => ['Links to WordPress pages left in content', 'These still point at the old site. Redirect them with redirects.csv, or rewrite them once the EE URLs are final.'],
            'embeds left as links'                          => ['Embeds imported as plain links', 'WordPress had not cached these embeds when the bundle was made, and the export never fetches one. View each entry once on the WordPress site, export again and re-import; or paste the embed code into the entry here. (Some services, such as Facebook and Instagram, never embed without an access token.)'],
            'forms to rebuild'                              => ['Forms to rebuild', 'WordPress forms post to WordPress, so they cannot submit once the site moves. Rebuild each one in ExpressionEngine (content.forms = remove takes them out of the content).'],
            'seo settings not imported'                     => ['SEO settings not imported', 'Indexing settings another plugin kept for the source site. A migration does not copy them: on the trial site they would have hidden the whole blog from search engines. Set robots per entry in MetaCraft where wanted.'],
            'starter templates'                             => ['Starter templates left alone', 'Caravan never changes or deletes a starter template once someone has edited it.'],
            'menu snippets'                                 => ['Menu snippets left alone', 'Caravan never changes or deletes a menu snippet once someone has edited it.'],
            'Links to the old site left unchanged'          => ['Links to the old site left unchanged', 'Links to imported entries were rewritten to their new URLs (see "links to the old site rewritten" above). These were not, for the reason given; redirects.csv covers the old entry URLs.'],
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
            'seo'                => 'with SEO values (not imported: MetaCraft is not installed, or SEO is off in the plan)',
            'comments_open'      => 'with comments open',
            'template'           => 'with a custom template',
            'password_protected' => 'password-protected (EE has no per-entry password: status set by password_protected in the plan)',
            'builder_content'    => 'built with a page builder (' . ($this->ctx->plan->contentSetting('builder_html') === 'clean' ? 'cleaned to plain HTML; the original is in the hidden *_builder_html field' : 'imported as rendered HTML') . ')',
            'render_errors'      => 'that WordPress could not render',
            'embeds_as_links'    => 'embeds imported as plain links (not in WordPress\'s oEmbed cache at export)',
        ];
        if (! empty($this->ctx->plan->get('seo', [])['enabled'])) {
            unset($labels['seo']); // imported into MetaCraft: counted under "seo" above
        }
        foreach ($data['not_mapped'] as $type => $n) {
            if ($this->ctx->plan->channel($type) === null) {
                continue; // channel switched off in the plan: none of it was imported
            }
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

    /** The starter template group and its templates (with their routes), from the identity map. */
    private function starterTemplates(): string
    {
        $rows = $this->ctx->map->rows('template');
        if (! $rows) {
            return '';
        }
        $groupId = (int) $this->ctx->map->eeId('template_group', 'starter');
        $group = $groupId ? ee('Model')->get('TemplateGroup', $groupId)->first() : null;
        $list = [];
        foreach (array_reverse($rows) as $r) {
            $t = ee('Model')->get('Template', $r['ee_id'])->first();
            if ($t) {
                $route = ee('Model')->get('TemplateRoute')->filter('template_id', $t->template_id)->first();
                $list[] = '`' . $t->template_name . '`' . ($route ? ' (' . $route->route . ')' : '');
            }
        }
        $md = "## Starter templates\n\n";
        $md .= sprintf("Template group `%s`%s: %s.\n\n", $group ? $group->group_name : '?', $group && $group->is_site_default ? ' (the site\'s default group)' : '', implode(', ', $list));
        $md .= "A plain starting point so the imported content displays: replace or edit them freely. Caravan updates them on re-import and removes them on undo only while nobody has edited them.\n\n";

        return $md;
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
     * When Caravan holds redirects for this source, also writes redirects.nginx.conf and
     * redirects.htaccess from exp_caravan_redirects, so they match what Caravan serves.
     *
     * @return int rows written to redirects.csv
     */
    private function redirects(string $path): int
    {
        $fh = fopen($path, 'wb');
        fputcsv($fh, ['old_url', 'channel', 'url_title', 'entry_id', 'new_url', 'status'], ",", "\"", "");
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
                    fputcsv($fh, [$url, $channel['name'], $urlTitle, $entryId, (string) $new, $status], ",", "\"", "");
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
     * nginx and Apache equivalents of the redirects Caravan serves for this source, so a site
     * can move them into its server configuration and uninstall Caravan.
     */
    private function serverRules(string $dir): void
    {
        $rows = ee()->db->select('old_path, new_url, status')
            ->where('site_id', $this->ctx->siteId)
            ->where('source_site', $this->ctx->bundle->sourceSite())
            ->order_by('old_path')
            ->get(Redirects::table())->result_array();
        if (! $rows) {
            // EE's error handler reports even suppressed warnings: only delete what is there.
            foreach (['redirects.nginx.conf', 'redirects.htaccess'] as $f) {
                if (is_file($dir . '/' . $f)) {
                    unlink($dir . '/' . $f);
                }
            }

            return;
        }

        $label = 'Redirects from ' . $this->ctx->bundle->sourceSite() . ' (' . CARAVAN_NAME . ')';
        $nginx = RedirectExport::nginx($rows, $label);
        $apache = RedirectExport::apache($rows, $label);
        file_put_contents($dir . '/redirects.nginx.conf', $nginx);
        file_put_contents($dir . '/redirects.htaccess', $apache);
    }
}
