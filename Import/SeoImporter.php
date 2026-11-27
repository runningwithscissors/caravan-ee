<?php

namespace BisonDigital\Caravan\Import;

/**
 * Phase seo:{type}: WordPress SEO values (Yoast / Rank Math, FORMAT.md §6.5) → MetaCraft
 * per-entry overrides, through MetaCraft's own MetadataRepository so its normalization
 * applies.
 *
 * Titles: WordPress's resolved title already contains the site name and separator, so it
 * is written with title_exact = 1 (MetaCraft must not append its own). Values that still
 * contain template variables (%%sep%%, %sitename%) are never written.
 *
 * Merge: plan seo.mode `fill-empty` (default) writes only columns that are empty in
 * MetaCraft, like MetaCraft's own SEO Lite importer, so editors' changes survive a
 * re-import; `overwrite` replaces the columns Caravan manages.
 *
 * Channels that receive values get MetaCraft enabled with its tab, as SeoLiteImporter does;
 * the identity map remembers which ones Caravan enabled, so undo can switch them off again.
 */
final class SeoImporter
{
    /** MetaCraft columns Caravan writes. */
    public const MANAGED = ['title', 'title_exact', 'description', 'canonical_url', 'robots_index', 'og_title', 'og_description', 'og_image_file_id', 'twitter_title', 'twitter_description'];

    /** bundle raw key → MetaCraft column, per source plugin. */
    private const RAW = [
        'yoast'    => ['opengraph-title' => 'og_title', 'opengraph-description' => 'og_description', 'twitter-title' => 'twitter_title', 'twitter-description' => 'twitter_description'],
        'rankmath' => ['facebook_title' => 'og_title', 'facebook_description' => 'og_description', 'twitter_title' => 'twitter_title', 'twitter_description' => 'twitter_description'],
    ];

    /**
     * SEO values other plugins keep in their own post meta (exported under meta_other), used
     * when the SEO plugin stored no value for the entry. Title and description only: their
     * robots settings describe the source site's indexing (Hostinger's AI marked 25 of 26 posts
     * noindex on the trial site), which a migration must not copy.
     */
    public const FALLBACKS = [
        'hostinger' => [
            'title'       => ['hostinger_ai_assistant_seo_title', 'hostinger_ai_post_meta_title'],
            'description' => ['hostinger_ai_assistant_seo_description', 'hostinger_ai_post_meta_description'],
            'robots'      => ['hostinger_ai_assistant_seo_robots'],
        ],
    ];

    private Context $ctx;
    private string $type;
    private ?int $channelId = null;
    private bool $channelChecked = false;

    public function __construct(Context $ctx, string $type)
    {
        $this->ctx = $ctx;
        $this->type = $type;
    }

    public function import(array $e): void
    {
        $seo = $e['seo'] ?? null;
        $entryId = $this->ctx->map->eeId('entry', (string) $e['id']);
        if (! $entryId) {
            return;
        }
        $values = is_array($seo) ? self::values($seo, (string) ($e['permalink'] ?? ''), fn ($mediaId) => $this->media($mediaId), $this->ctx->report) : [];
        if ($values) {
            $this->ctx->report->count('seo', 'entries with values from ' . ($seo['source'] ?? 'the SEO plugin'));
        }
        $values = self::fallbacks($values, is_array($seo) ? $seo : [], (array) ($e['meta_other'] ?? []), (array) ($this->ctx->plan->get('seo')['fallbacks'] ?? []), $this->ctx->report);
        if (! $values) {
            return;
        }

        $repo = ee('metacraft:MetadataRepository');
        $current = $repo->rows([$entryId])[$entryId] ?? [];
        $current = array_intersect_key($current, array_flip(\BisonDigital\MetaCraft\Service\MetadataRepository::OVERRIDE_COLUMNS));
        $overwrite = ($this->ctx->plan->get('seo')['mode'] ?? 'fill-empty') === 'overwrite';

        $write = [];
        foreach ($values as $column => $value) {
            $empty = ! array_key_exists($column, $current) || $current[$column] === null || $current[$column] === '';
            if ($overwrite || $empty) {
                if (! array_key_exists($column, $current) || (string) $current[$column] !== (string) $value) {
                    $write[$column] = $value;
                }
            }
        }
        if (! $write) {
            $this->ctx->report->count('seo', 'entries already up to date');

            return;
        }

        $repo->save($entryId, $this->ctx->siteId, $this->channel(), array_merge($current, $write));
        $this->ctx->report->count('seo', 'entries written');
        $this->ctx->report->count('seo', 'values written', count($write));
    }

    /**
     * MetaCraft column values for one entry's bundle `seo` object. Pure (testable).
     *
     * @param callable(int): ?int $media WordPress attachment ID → EE file ID
     */
    public static function values(array $seo, string $permalink, callable $media, ?Report $report = null): array
    {
        $out = [];
        $clean = static fn ($v) => is_string($v) && trim($v) !== '' && ! preg_match('/%%[a-z_]+%%|%[a-z_]+%/i', $v) ? trim($v) : null;

        $title = $clean($seo['resolved_title'] ?? null) ?? $clean($seo['title'] ?? null);
        if ($title !== null) {
            $out['title'] = $title;
            $out['title_exact'] = 1;
        }
        $description = $clean($seo['resolved_description'] ?? null) ?? $clean($seo['description'] ?? null);
        if ($description !== null) {
            $out['description'] = $description;
        }

        $canonical = $clean($seo['canonical'] ?? null);
        if ($canonical !== null && rtrim($canonical, '/') !== rtrim($permalink, '/')) {
            $out['canonical_url'] = $canonical;
            $report?->note('seo canonical URLs kept (they point at the old site)', $canonical);
        }

        if (($seo['noindex'] ?? null) === true) {
            $out['robots_index'] = 0;
        } elseif (($seo['noindex'] ?? null) === false) {
            $out['robots_index'] = 1;
        }

        $raw = (array) ($seo['raw'] ?? []);
        foreach (self::RAW[$seo['source'] ?? ''] ?? [] as $key => $column) {
            $value = $clean($raw[$key] ?? null);
            if ($value !== null) {
                $out[$column] = $value;
            } elseif (is_string($raw[$key] ?? null) && trim($raw[$key]) !== '') {
                $report?->note('seo values skipped (WordPress template variables)', $key);
            }
        }

        if (! empty($seo['og_image'])) {
            $file = $media((int) $seo['og_image']);
            if ($file) {
                $out['og_image_file_id'] = $file;
            } else {
                $report?->note('unresolved references', 'SEO social image');
            }
        }

        if (! empty($seo['focus_keyword'])) {
            $report?->note('not imported', 'SEO focus keyword (MetaCraft has no equivalent)');
        }

        return $out;
    }

    /**
     * Fill title and description from a fallback source when the SEO plugin stored none for
     * this entry. A value the SEO plugin resolved from its site-wide template (seo.title null,
     * seo.resolved_title set) gives way to a value written for the entry itself.
     */
    public static function fallbacks(array $values, array $seo, array $meta, array $sources, ?Report $report = null): array
    {
        $first = static function (array $keys) use ($meta): ?string {
            foreach ($keys as $key) {
                $v = $meta[$key][0] ?? null;
                if (is_string($v) && trim($v) !== '') {
                    return trim($v);
                }
            }

            return null;
        };
        foreach ($sources as $source) {
            $map = self::FALLBACKS[$source] ?? null;
            if (! $map) {
                continue;
            }
            $used = false;
            $title = $first($map['title']);
            if ($title !== null && (! isset($values['title']) || ! self::stored($seo, 'title'))) {
                $values['title'] = $title;
                $values['title_exact'] = 1;
                $used = true;
            }
            $description = $first($map['description']);
            if ($description !== null && (! isset($values['description']) || ! self::stored($seo, 'description'))) {
                $values['description'] = $description;
                $used = true;
            }
            if ($used) {
                $report?->count('seo', "entries with values from {$source}");
            }
            foreach ($map['robots'] as $key) {
                $robots = $meta[$key][0] ?? null;
                if (is_array($robots) && ($robots['noindex'] ?? null) === true) {
                    $report?->note('seo settings not imported', "{$source} noindex (the source site's indexing setting; set robots in MetaCraft if wanted)");
                }
            }
        }

        return $values;
    }

    /** Whether the SEO plugin stored a value for the entry itself (not a template default). */
    private static function stored(array $seo, string $key): bool
    {
        return is_string($seo[$key] ?? null) && trim($seo[$key]) !== '';
    }

    private function media(int $mediaId): ?int
    {
        $id = $this->ctx->map->eeId('media', (string) $mediaId);

        return $id ?: null;
    }

    /** The channel ID, enabling MetaCraft on it (once per run) if it is not enabled yet. */
    private function channel(): int
    {
        if ($this->channelId === null) {
            $this->channelId = (int) $this->ctx->map->eeId('post_type', $this->type);
        }
        if (! $this->channelChecked) {
            $this->channelChecked = true;
            $settingsRepo = ee('metacraft:SettingsRepository');
            $settings = $settingsRepo->channel($this->channelId, $this->ctx->siteId);
            if (empty($settings['enabled'])) {
                $settings['enabled'] = true;
                $settings['show_tab'] = true;
                $settingsRepo->saveChannel($this->ctx->siteId, $this->channelId, $settings);
                ee('metacraft:LayoutManager')->ensureTab($this->channelId);
                $this->ctx->map->record('seo_channel', $this->type, 'metacraft_channel', $this->channelId, true);
                $this->ctx->report->count('seo', 'channels enabled in MetaCraft');
            }
        }

        return $this->channelId;
    }
}
