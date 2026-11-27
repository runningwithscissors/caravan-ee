<?php

namespace BisonDigital\Caravan\Import;

/**
 * New EE URLs for imported entries.
 *
 * When MetaCraft is installed and has a URL pattern for the channel, MetaCraft builds the
 * URL with its own ChannelUrlProvider, so redirects and MetaCraft's canonical URLs can never
 * disagree. Otherwise the plan's per-channel url_pattern is used, with these tokens:
 *
 *   {url_title} {entry_id} {channel} {year} {month} {day}
 *   {parent_path}  the parent entries' URL titles, "a/b/" (hierarchical channels), or ""
 *   {category}     the entry's lowest-ID category in the "category" taxonomy, with its
 *                  parents ("news/local"), as WordPress's %category% does
 */
final class UrlBuilder
{
    private Context $ctx;
    /** @var array<int, ?string> channel_id → MetaCraft pattern or null */
    private array $metacraft = [];

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
    }

    /** Which source builds a channel's URLs: 'metacraft' or 'plan'. */
    public function source(int $channelId): string
    {
        return $this->metacraftPattern($channelId) !== null ? 'metacraft' : 'plan';
    }

    /**
     * @param array $e        Bundle entry
     * @param array $channel  Plan channel
     */
    public function path(array $e, array $channel, int $entryId): ?string
    {
        $row = ee()->db->select('entry_id, channel_id, url_title, entry_date')->where('entry_id', $entryId)->get('channel_titles')->row_array();
        if (! $row) {
            return null;
        }
        $channelId = (int) $row['channel_id'];

        // Pages Caravan placed in Structure: Structure decides their URI.
        if (! empty($this->ctx->plan->get('structure')['enabled']) && ($uri = StructureTree::uriFor($entryId)) !== null) {
            return Redirects::normalize($uri);
        }

        if ($this->metacraftPattern($channelId) !== null) {
            $uri = ee('metacraft:ChannelUrlProvider')->uriFor($row, $this->ctx->siteId);
            if ($uri !== null && $uri !== '') {
                return Redirects::normalize($uri);
            }
        }

        $pattern = (string) ($channel['url_pattern'] ?? '');
        if ($pattern === '') {
            return null;
        }
        $date = (int) $row['entry_date'];
        $tokens = [
            '{url_title}'   => $row['url_title'],
            '{entry_id}'    => (string) $entryId,
            '{channel}'     => $channel['name'],
            '{year}'        => gmdate('Y', $date),
            '{month}'       => gmdate('m', $date),
            '{day}'         => gmdate('d', $date),
            '{parent_path}' => str_contains($pattern, '{parent_path}') ? $this->parentPath($e) : '',
            '{category}'    => str_contains($pattern, '{category}') ? $this->categoryPath($e) : '',
        ];

        return Redirects::normalize(strtr($pattern, $tokens));
    }

    private function metacraftPattern(int $channelId): ?string
    {
        if (! array_key_exists($channelId, $this->metacraft)) {
            $pattern = null;
            if (MetaCraft::installed()) {
                $settings = ee('metacraft:SettingsRepository')->channel($channelId, $this->ctx->siteId);
                $pattern = trim((string) ($settings['url_pattern'] ?? '')) ?: null;
            }
            $this->metacraft[$channelId] = $pattern;
        }

        return $this->metacraft[$channelId];
    }

    /** "grandparent/parent/" from the WordPress parent chain, using EE URL titles. */
    private function parentPath(array $e): string
    {
        $titles = [];
        $parent = (int) ($e['parent'] ?? 0);
        $guard = 0;
        while ($parent > 0 && $guard++ < 20) {
            $id = $this->ctx->map->eeId('entry', (string) $parent);
            if (! $id) {
                break;
            }
            array_unshift($titles, (string) ee()->db->select('url_title')->where('entry_id', $id)->get('channel_titles')->row('url_title'));
            $parent = $this->parentOf($parent);
        }

        return $titles ? implode('/', $titles) . '/' : '';
    }

    /** @var array<int, int>|null WordPress entry ID → parent ID */
    private ?array $parents = null;

    private function parentOf(int $wpId): int
    {
        if ($this->parents === null) {
            $this->parents = [];
            foreach ($this->ctx->plan->channels() as $c) {
                $cursor = $this->ctx->bundle->cursor('content/' . $c['post_type'] . '.ndjson');
                while (($rec = $cursor->next()) !== null) {
                    if (! empty($rec['parent'])) {
                        $this->parents[(int) $rec['id']] = (int) $rec['parent'];
                    }
                }
            }
        }

        return $this->parents[$wpId] ?? 0;
    }

    private function categoryPath(array $e): string
    {
        $ids = (array) ($e['terms']['category'] ?? []);
        if (! $ids) {
            return '';
        }
        sort($ids);
        $catId = $this->ctx->map->eeId('term', CategoryImporter::key('category', (int) $ids[0]));
        $titles = [];
        $guard = 0;
        while ($catId && $guard++ < 20) {
            $row = ee()->db->select('cat_url_title, parent_id')->where('cat_id', $catId)->get('categories')->row_array();
            if (! $row) {
                break;
            }
            array_unshift($titles, $row['cat_url_title']);
            $catId = (int) $row['parent_id'];
        }

        return implode('/', $titles);
    }
}
