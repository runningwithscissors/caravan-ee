<?php

namespace BisonDigital\Caravan\Import;

/**
 * Rewrites media URLs in imported HTML (rte fields: post bodies and ACF wysiwyg values).
 *
 * URLs become EE file tags, `{file:ID:url}`, which EE expands on output (Typography and the
 * RTE editor both call File_field::parse_string), so content keeps working when the site
 * moves from staging to production.
 *
 * Every URL under the source site's uploads path (src, href, poster, data-src…, and
 * url(…) inside style attributes, as Cover blocks use) that
 * belongs to an imported file is pointed at the EE file, including WordPress's generated
 * variants (`photo-300x200.jpg`, `photo-scaled.jpg`, `photo-rotated.jpg`), which map to the
 * original. srcset/sizes attributes that list WordPress-generated sizes are dropped: EE
 * has its own manipulations. Links to other WordPress permalinks are left alone and counted
 * for the report (redirects.csv covers them).
 *
 * Attributes are found with DOMDocument, not regular expressions; only the URLs that change
 * are replaced in the original string, so the rest of the markup is returned unchanged.
 */
final class ContentRewriter
{
    private const URL_ATTRIBUTES = ['src', 'href', 'poster', 'data-src', 'data-full-url', 'data-link'];

    private Context $ctx;
    private string $uploadsUrl;
    private string $site;
    /** @var array<string, string>|null relative path → {file:ID:url} */
    private ?array $byPath = null;
    /** @var array<string, string> the same, with the extension in lower case */
    private array $byLowerExt = [];

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
        $this->site = rtrim($ctx->bundle->sourceSite(), '/');
        $this->uploadsUrl = $this->site . '/wp-content/uploads/';
    }

    public function rewrite(string $html, string $field): string
    {
        $html = self::protectPre($html);
        if ($html === '' || (stripos($html, '/wp-content/uploads/') === false && stripos($html, (string) parse_url($this->site, PHP_URL_HOST)) === false)) {
            return $html;
        }

        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $replace = [];
        $dropSrcset = false;
        foreach ((new \DOMXPath($doc))->query('//*[@*]') as $node) {
            foreach (self::URL_ATTRIBUTES as $attr) {
                if (! $node->hasAttribute($attr)) {
                    continue;
                }
                $url = $node->getAttribute($attr);
                $new = $this->map($url);
                if ($new !== null) {
                    $replace[$url] = $new;
                    $this->ctx->report->count('content', 'media URLs rewritten');
                } elseif ($this->isUpload($url)) {
                    $this->ctx->report->note('media URLs left unchanged (file not imported)', $this->relative($url));
                } elseif ($attr === 'href' && $this->isPermalink($url) && $this->ctx->plan->contentSetting('links') === 'keep') {
                    // With content.links = rewrite, LinkRewriter (pass 2) reports the ones it leaves.
                    $this->ctx->report->note('WordPress links left in content', $this->absolute($url));
                }
            }
            // Cover blocks and builders put images in style="background-image:url(…)".
            if ($node->hasAttribute('style') && preg_match_all('/url\(\s*([\'"]?)(.*?)\1\s*\)/i', $node->getAttribute('style'), $m)) {
                foreach ($m[2] as $url) {
                    $new = $this->map($url);
                    if ($new !== null) {
                        $replace[$url] = $new;
                        $this->ctx->report->count('content', 'media URLs rewritten');
                    } elseif ($this->isUpload($url)) {
                        $this->ctx->report->note('media URLs left unchanged (file not imported)', $this->relative($url));
                    }
                }
            }
            if ($node->hasAttribute('srcset')) {
                $first = preg_split('/\s+/', trim($node->getAttribute('srcset')))[0] ?? '';
                if ($this->isUpload($first)) {
                    $dropSrcset = true;
                }
            }
        }

        // Longest first, so a URL that is a prefix of another is not replaced inside it.
        uksort($replace, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($replace as $from => $to) {
            $html = str_replace([$from, htmlspecialchars($from, ENT_QUOTES | ENT_HTML5, 'UTF-8', false)], $to, $html);
        }
        if ($dropSrcset) {
            $html = preg_replace('/\s(?:srcset|sizes)=("[^"]*"|\'[^\']*\')/i', '', $html, -1, $n);
            if ($n) {
                $this->ctx->report->count('content', 'srcset/sizes attributes removed');
            }
        }

        return $html;
    }

    /**
     * The EE URL for a WordPress upload URL, or null when it is not an upload or the file
     * was not imported.
     */
    private function map(string $url): ?string
    {
        if (! $this->isUpload($url)) {
            return null;
        }
        $this->load();
        $relative = $this->relative($url);
        $relative = rawurldecode(explode('?', explode('#', $relative)[0])[0]);

        $original = self::original($relative);
        foreach ([$relative, $original] as $candidate) {
            if (isset($this->byPath[$candidate])) {
                return $this->byPath[$candidate];
            }
        }

        // WordPress names the sizes of IMG_1.JPG in lower case: IMG_1-300x225.jpg.
        return $original !== $relative ? ($this->byLowerExt[self::lowerExt($original)] ?? null) : null;
    }

    private static function lowerExt(string $path): string
    {
        return (string) preg_replace_callback('/\.[a-z0-9]+$/i', fn ($m) => strtolower($m[0]), $path);
    }

    /**
     * EE's typography looks for `(<pre>)?<code>…</code>(</pre>)?` and drops the `</pre>` unless it
     * saw a bare `<pre>` right before the `<code>`. WordPress's code block is
     * `<pre class="wp-block-code"><code>`, so the rest of the page would end up inside it. A line
     * break before the `</pre>` (not shown by browsers) keeps the two apart.
     */
    public static function protectPre(string $html): string
    {
        $offset = 0;
        while (preg_match('#</code></pre>#i', $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $at = $m[0][1];
            $before = substr($html, 0, $at);
            $pre = strripos($before, '<pre');
            $code = strripos($before, '<code');
            // `<pre><code>…</code></pre>` is the form EE handles itself.
            $safe = $pre !== false && $code !== false && $code === $pre + 5 && substr($before, $pre, 5) === '<pre>';
            if (! $safe) {
                $html = substr_replace($html, "\n", $at + 7, 0);
            }
            $offset = $at + 7;
        }

        return $html;
    }

    /** WordPress size variants → the original file name. */
    public static function original(string $relative): string
    {
        return preg_replace('/-(?:\d+x\d+|scaled|rotated|e\d{10,})(?=\.[a-z0-9]+$)/i', '', $relative);
    }

    private function isUpload(string $url): bool
    {
        $abs = $this->absolute($url);

        return $abs !== null && stripos($abs, $this->uploadsUrl) === 0;
    }

    private function relative(string $url): string
    {
        return (string) substr((string) $this->absolute($url), strlen($this->uploadsUrl));
    }

    private function absolute(string $url): ?string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '' || str_starts_with($url, '#') || preg_match('#^(mailto|tel|javascript|data):#i', $url)) {
            return null;
        }
        $scheme = (string) parse_url($this->site, PHP_URL_SCHEME);
        if (str_starts_with($url, '//')) {
            $url = $scheme . ':' . $url;
        } elseif (str_starts_with($url, '/')) {
            $url = $this->site . $url;
        } elseif (! preg_match('#^https?://#i', $url)) {
            return null; // relative to the page: cannot know the base
        }

        // http and https of the same host are the same site.
        return preg_replace('#^https?://#i', $scheme . '://', $url);
    }

    private function isPermalink(string $url): bool
    {
        $abs = $this->absolute($url);

        return $abs !== null && stripos($abs, $this->site . '/') === 0
            && ! $this->isUpload($url) && ! str_contains($abs, '/wp-admin/') && ! str_contains($abs, '/wp-content/') && ! str_contains($abs, '/wp-includes/');
    }

    /**
     * relative path → EE URL for every imported file (built once per run).
     */
    private function load(): void
    {
        if ($this->byPath !== null) {
            return;
        }
        $this->byPath = [];
        foreach ($this->ctx->map->rows('media') as $row) {
            if ($row['ee_id'] > 0 && ! empty($row['meta']['path'])) {
                $path = (string) $row['meta']['path'];
                $this->byPath[$path] = '{file:' . $row['ee_id'] . ':url}';
                $this->byLowerExt[self::lowerExt($path)] ??= $this->byPath[$path];
            }
        }
    }
}
