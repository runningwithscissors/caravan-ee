<?php

namespace BisonDigital\Caravan\Import;

/**
 * Entries, pass 2: links to the old WordPress site become links to the new one.
 *
 * Runs once every entry exists. For each href on the source host (http or https) or
 * site-relative, the path is looked up among every imported entry's final permalink and old
 * slug URLs (the same list redirects use). A match becomes the entry's new URL as a
 * site-relative path, keeping ?query and #fragment. The site root stays "/"; WordPress's query
 * addresses on it (/?p=12, /?cat=5) are looked up by ID or slug.
 *
 * Left unchanged, and listed in the report with the reason: links to entries that were not
 * imported or are not published, term archives without a starter archive template
 * (TermArchives), attachment pages (the 1.0 bundle has no
 * attachment-page URLs), feeds and wp-admin.
 *
 * Only top-level RTE fields are rewritten; the hidden *_wp_raw and *_builder_html fields keep
 * the source as exported.
 */
final class LinkRewriter
{
    private Context $ctx;
    private string $site;
    private string $host;
    private UrlBuilder $urls;
    /** @var array<string, string>|null WordPress content type archive path → its path here */
    private ?array $typeArchives = null;
    /** @var array<string, array{type: string, e: array}>|null old path → entry */
    private static ?array $byPath = null;
    private static string $builtFor = '';
    /** @var array<string, array{0: string, 1: int}> term archive path → [taxonomy, term ID] */
    private static array $terms = [];
    /** @var array<string, int> attachment page path → WordPress media ID */
    private static array $attachments = [];
    /** @var array<int, array{type: string, e: array}> WordPress entry ID → entry */
    private static array $byId = [];
    /** @var array<string, array<string, int>> taxonomy → slug → term ID */
    private static array $bySlug = [];

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
        $this->site = rtrim($ctx->bundle->sourceSite(), '/');
        $this->host = strtolower((string) parse_url($this->site, PHP_URL_HOST));
        $this->urls = new UrlBuilder($ctx);
    }

    public function enabled(): bool
    {
        return $this->ctx->plan->contentSetting('links') === 'rewrite';
    }

    /**
     * @return string the HTML with matching links replaced (unchanged when nothing matches)
     */
    public function rewrite(string $html): string
    {
        if ($html === '' || stripos($html, 'href') === false) {
            return $html;
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $replace = [];
        foreach ($doc->getElementsByTagName('a') as $a) {
            $href = trim($a->getAttribute('href'));
            if ($href === '' || isset($replace[$href])) {
                continue;
            }
            [$new, $reason] = $this->resolve($href);
            if ($new !== null && $new !== $href) {
                $replace[$href] = $new;
            } elseif ($new === null && $reason !== null) {
                $this->ctx->report->note('Links to the old site left unchanged', $this->absolute($href) . " ({$reason})");
            }
        }
        if (! $replace) {
            return $html;
        }

        foreach ($replace as $from => $to) {
            foreach (['"', "'"] as $q) {
                foreach (array_unique([$from, htmlspecialchars($from, ENT_QUOTES | ENT_HTML5, 'UTF-8', false), str_replace('&', '&amp;', $from), str_replace('&', '&#038;', $from)]) as $variant) {
                    $html = str_replace('href=' . $q . $variant . $q, 'href=' . $q . htmlspecialchars($to, ENT_QUOTES | ENT_HTML5, 'UTF-8', false) . $q, $html, $n);
                    if ($n) {
                        $this->ctx->report->count('content', str_starts_with($to, '{file:') ? 'attachment-page links pointed at their files' : 'links to the old site rewritten', $n);
                    }
                }
            }
        }

        return $html;
    }

    /**
     * The same rewrite for a Mason document: every link mark's href, resolved as rewrite()
     * resolves an <a>. A link that maps to a file ({file:ID:url}) gets the file's URL, since a
     * Mason document cannot hold EE tags. One link split across differently formatted text
     * counts once.
     *
     * @param callable(int): ?string $fileUrl
     */
    public function rewriteMason(array $doc, callable $fileUrl): array
    {
        $prev = null;
        $values = null;
        $walk = function (array $node) use (&$walk, &$prev, &$values, $fileUrl): array {
            foreach ($node['marks'] ?? [] as $i => $mark) {
                if (($mark['type'] ?? '') !== 'link' || trim((string) ($mark['attrs']['href'] ?? '')) === '') {
                    continue;
                }
                $href = trim((string) $mark['attrs']['href']);
                $first = $href !== $prev;
                $prev = $href;
                [$new, $reason] = $this->resolve($href);
                if ($new !== null && $new !== $href) {
                    $isFile = (bool) preg_match('/^\{file:(\d+):url\}$/', $new, $m);
                    $url = $isFile ? $fileUrl((int) $m[1]) : $new;
                    if ($url !== null) {
                        $node['marks'][$i]['attrs']['href'] = $url;
                        $prev = $url;
                        $first && $this->ctx->report->count('content', $isFile ? 'attachment-page links pointed at their files' : 'links to the old site rewritten');
                    }
                } elseif ($new === null && $reason !== null && $first) {
                    $this->ctx->report->note('Links to the old site left unchanged', $this->absolute($href) . " ({$reason})");
                }
            }
            if (! isset($node['marks']) && ($node['type'] ?? '') !== 'text') {
                $prev = null; // a new block: the next link is a new one
            }
            foreach ($node['content'] ?? [] as $k => $child) {
                $node['content'][$k] = $walk($child);
            }
            if (($node['type'] ?? '') === 'masonBrick' && is_array($node['attrs']['values'] ?? null)) {
                $node['attrs']['values'] = $values($node['attrs']['values']);
            }

            return $node;
        };
        // A brick's values (MasonBlocks): rich text documents and link values, in Grid rows too.
        $values = function (array $vals) use (&$values, $walk, $fileUrl): array {
            foreach ($vals as $k => $v) {
                if (! is_array($v)) {
                    continue;
                }
                if (($v['type'] ?? null) === 'doc') {
                    $vals[$k] = $walk($v);
                } elseif (array_key_exists('url', $v) && array_key_exists('text', $v) && is_string($v['url']) && trim($v['url']) !== '') {
                    // A link to an imported file (made a file tag in the conversion pass) gets its URL.
                    $new = preg_match('/^\{file:\d+:url\}$/', trim($v['url'])) ? trim($v['url']) : $this->resolve(trim($v['url']))[0];
                    if ($new !== null && $new !== $v['url']) {
                        $url = preg_match('/^\{file:(\d+):url\}$/', $new, $m) ? $fileUrl((int) $m[1]) : $new;
                        if ($url !== null) {
                            $vals[$k]['url'] = $url;
                            $this->ctx->report->count('content', 'links to the old site rewritten');
                        }
                    }
                } else {
                    $vals[$k] = $values($v);
                }
            }

            return $vals;
        };

        return $walk($doc);
    }

    /**
     * @return array{0: ?string, 1: ?string} [new href, null] when it maps; [null, reason] when
     *   it is a link to the old site that stays; [null, null] when it is not one.
     */
    public function resolve(string $href): array
    {
        $parts = parse_url($href);
        if ($parts === false || isset($parts['scheme']) && ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return [null, null]; // mailto:, tel:, javascript:…
        }
        if (isset($parts['host'])) {
            if (strtolower($parts['host']) !== $this->host) {
                return [null, null]; // another site
            }
        } elseif (! str_starts_with($href, '/') || str_starts_with($href, '//')) {
            return [null, null]; // #fragment, relative "page.html", protocol-relative
        }
        $path = '/' . trim(rawurldecode((string) ($parts['path'] ?? '/')), '/');
        $tail = (isset($parts['query']) ? '?' . $parts['query'] : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');

        if (($path === '/' || $path === '/index.php') && isset($parts['query'])) {
            $byQuery = $this->resolveQuery($parts['query'], isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
            if ($byQuery !== null) {
                return $byQuery;
            }
        }
        if ($path === '/') {
            return ['/' . $tail, null];
        }
        foreach (['/wp-admin', '/wp-login.php', '/wp-json', '/feed', '/wp-content', '/wp-includes'] as $wp) {
            if ($path === $wp || str_starts_with($path, $wp . '/')) {
                return [null, 'WordPress system URL'];
            }
        }

        $target = $this->map()[$path] ?? null;
        // An image's attachment page (bundle format 1.1): link to the file itself.
        if ($target === null && isset(self::$attachments[$path])) {
            $fileId = $this->ctx->map->eeId('media', (string) self::$attachments[$path]);

            return $fileId ? ['{file:' . $fileId . ':url}', null] : [null, 'attachment page of a file that was not imported'];
        }
        if ($target === null) {
            $this->typeArchives ??= TypeArchives::paths($this->ctx);
            if (isset($this->typeArchives[strtolower($path)])) {
                return [$this->typeArchives[strtolower($path)] . $tail, null];
            }
            if (isset(self::$terms[$path])) {
                [$taxonomy, $termId] = self::$terms[$path];
                [$archive, $why] = TermArchives::path($this->ctx, $taxonomy, $termId);

                return $archive !== null ? [$archive . $tail, null] : [null, "{$taxonomy} archive page: {$why}"];
            }
            // Attachment pages live under their parent's URL: /parent/image/ or /parent/attachment/image/.
            $parent = preg_replace('#(/attachment)?/[^/]+$#', '', $path);
            if ($parent !== '' && isset($this->map()[$parent])) {
                return [null, 'attachment page'];
            }
            if (preg_match('#^/(author|\d{4})(/|$)#', $path)) {
                return [null, 'archive page'];
            }

            // WordPress itself may answer such a URL by guessing (a 301 to a similar slug, often a
            // category archive), so it is not necessarily broken there.
            return [null, 'no exported page has this URL (WordPress may redirect it to a similar one, such as a category archive)'];
        }

        return $this->entryUrl($target, $tail);
    }

    /**
     * WordPress's own query addresses on the site root: ?p=12, ?page_id=12, ?attachment_id=12,
     * ?cat=5, ?tag=mulch, ?genre=jazz. Null when the query is not one (?utm_source=…).
     *
     * @return array{0: ?string, 1: ?string}|null as resolve()
     */
    private function resolveQuery(string $query, string $fragment): ?array
    {
        parse_str(str_replace('&amp;', '&', $query), $q);
        $q = array_filter($q, 'is_string');
        $this->map();
        $rest = function (array $used) use ($q, $fragment): string {
            $left = array_diff_key($q, array_flip($used));

            return ($left ? '?' . http_build_query($left) : '') . $fragment;
        };

        foreach (['p', 'page_id', 'attachment_id'] as $key) {
            $id = (int) ($q[$key] ?? 0);
            if (! $id) {
                continue;
            }
            if (isset(self::$byId[$id])) {
                return $this->entryUrl(self::$byId[$id], $rest([$key, 'post_type']));
            }
            $fileId = $this->ctx->map->eeId('media', (string) $id);

            return $fileId ? ['{file:' . $fileId . ':url}', null] : [null, 'no exported entry has this ID'];
        }
        $term = null;
        if (! empty($q['cat']) && (int) $q['cat'] > 0) {
            $term = ['category', (int) $q['cat'], 'cat'];
        } else {
            foreach ($q as $key => $slug) {
                $taxonomy = ['category_name' => 'category', 'tag' => 'post_tag'][$key] ?? $key;
                // ?category_name=parent/child names the child.
                $slug = rawurldecode(basename(trim($slug, '/')));
                if ($slug !== '' && isset(self::$bySlug[$taxonomy][$slug])) {
                    $term = [$taxonomy, self::$bySlug[$taxonomy][$slug], $key];
                    break;
                }
            }
        }
        if ($term) {
            [$archive, $why] = TermArchives::path($this->ctx, $term[0], $term[1]);

            return $archive !== null ? [$archive . $rest([$term[2]]), null] : [null, "{$term[0]} archive page: {$why}"];
        }
        $types = array_map(fn ($c) => (string) $c['post_type'], $this->ctx->plan->channels());
        foreach (array_keys($q) as $key) {
            if (in_array($key, ['post_type', 'author', 'author_name', 'm', 'year', 'monthnum', 'day', 'w', 'cat', 'tag', 'category_name', 'tag_id', 'name', 'pagename', 's', 'feed', 'paged'], true) || in_array($key, $types, true)) {
                return [null, 'WordPress query address'];
            }
        }

        return null;
    }

    /**
     * @param array{type: string, e: array} $target
     * @return array{0: ?string, 1: ?string} as resolve()
     */
    private function entryUrl(array $target, string $tail): array
    {
        $e = $target['e'];
        if (empty($e['permalink_is_final'])) {
            return [null, 'links to an entry that is not published in WordPress'];
        }
        $entryId = $this->ctx->map->eeId('entry', (string) $e['id']);
        $channel = $this->ctx->plan->channel($target['type']);
        if (! $entryId || ! $channel) {
            return [null, 'links to an entry that was not imported'];
        }
        $new = $this->urls->path($e, $channel, $entryId);
        if ($new === null) {
            return [null, 'the channel has no URL pattern'];
        }

        return [rtrim($new, '/') === '' ? '/' . $tail : $new . $tail, null];
    }

    /** Every imported entry's old URLs (permalink and old slugs), path → entry; built once per run. */
    private function map(): array
    {
        $key = $this->site . '|' . spl_object_id($this->ctx->bundle);
        if (self::$byPath !== null && self::$builtFor === $key) {
            return self::$byPath;
        }
        $map = [];
        self::$byId = [];
        foreach ($this->ctx->plan->channels() as $channel) {
            $cursor = $this->ctx->bundle->cursor('content/' . $channel['post_type'] . '.ndjson');
            while (($e = $cursor->next()) !== null) {
                if (empty($e['permalink'])) {
                    continue;
                }
                $keep = array_intersect_key($e, array_flip(['id', 'slug', 'parent', 'terms', 'permalink', 'permalink_is_final', 'status', 'date_gmt', 'old_slugs']));
                self::$byId[(int) $e['id']] = ['type' => $channel['post_type'], 'e' => $keep];
                foreach (RedirectImporter::oldUrls($e) as $url) {
                    $path = '/' . trim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/');
                    if ($path !== '/' && ! isset($map[$path])) {
                        $map[$path] = ['type' => $channel['post_type'], 'e' => $keep];
                    }
                }
            }
            $cursor->close();
        }
        self::$attachments = [];
        $cursor = $this->ctx->bundle->cursor('media.ndjson');
        while (($m = $cursor->next()) !== null) {
            if (! empty($m['attachment_page'])) {
                self::$attachments['/' . trim(rawurldecode((string) parse_url($m['attachment_page'], PHP_URL_PATH)), '/')] = (int) $m['id'];
            }
        }
        $cursor->close();
        self::$terms = [];
        self::$bySlug = [];
        $cursor = $this->ctx->bundle->cursor('terms.ndjson');
        while (($t = $cursor->next()) !== null) {
            self::$bySlug[(string) $t['taxonomy']][rawurldecode((string) $t['slug'])] = (int) $t['id'];
            if (! empty($t['link'])) {
                self::$terms['/' . trim(rawurldecode((string) parse_url($t['link'], PHP_URL_PATH)), '/')] = [(string) $t['taxonomy'], (int) $t['id']];
            }
        }
        $cursor->close();
        self::$builtFor = $key;

        return self::$byPath = $map;
    }

    private function absolute(string $href): string
    {
        return str_starts_with($href, '/') ? $this->site . $href : $href;
    }
}
