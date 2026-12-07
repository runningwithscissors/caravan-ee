<?php

namespace BisonDigital\Caravan\Import;

/**
 * A WordPress entry's blocks (bundle 1.3, content.blocks) → a Mason document where the blocks
 * that are layouts or sets of things become bricks an editor can change field by field:
 *
 *   core/gallery     → caravan_gallery     (a Grid of images with captions; columns)
 *   core/columns     → caravan_columns     (a Grid of columns: width + rich text)
 *   core/cover       → caravan_cover       (background image, overlay colour and strength, rich text)
 *   core/media-text  → caravan_media_text  (image or video beside rich text; side and width)
 *   core/buttons     → caravan_buttons     (a Grid of links, filled or outline)
 *   core/file        → caravan_file        (a file to download, with its label)
 *
 * Groups, rows, stacks and synced patterns are unwrapped: their blocks take their place. Every
 * other block (text, headings, lists, images, embeds, third-party and dynamic blocks) goes
 * through MasonDoc as its HTML, exactly as a Phase 1 body does, consecutive ones together.
 *
 * Pure apart from the callables: $html prepares a block's HTML (media and links pointed at the
 * import, forms removed when the plan says so), $file maps a WordPress attachment ID to an EE
 * file reference ({file:ID:url}) or null, $brick is called once per brick handle used (so the
 * caller can create its definition).
 */
final class MasonBlocks
{
    public const GALLERY = 'caravan_gallery';
    public const COLUMNS = 'caravan_columns';
    public const COVER = 'caravan_cover';
    public const MEDIA_TEXT = 'caravan_media_text';
    public const BUTTONS = 'caravan_buttons';
    public const FILE = 'caravan_file';

    /** Containers whose blocks stand in for them. */
    private const UNWRAP = ['core/group', 'core/row', 'core/stack', 'core/block'];

    private MasonDoc $doc;
    /** @var callable(string): string */
    private $html;
    /** @var callable(int): ?string */
    private $file;
    /** @var callable(string): void */
    private $brick;
    private array $stats = [];

    public function __construct(MasonDoc $doc, callable $html, callable $file, callable $brick)
    {
        $this->doc = $doc;
        $this->html = $html;
        $this->file = $file;
        $this->brick = $brick;
    }

    /**
     * @param array[] $blocks content.blocks
     * @return array{doc: array, stats: array}
     */
    public function convert(array $blocks): array
    {
        $this->stats = ['embeds' => 0, 'image_links' => 0, 'files_missing' => 0, 'dropped' => [], 'unwrapped' => [], 'bricks' => [], 'media_missing' => 0, 'embeds_in_text' => 0];
        $content = [];
        $run = '';
        $flush = function () use (&$content, &$run) {
            if (trim($run) !== '') {
                array_push($content, ...$this->richNodes($run));
            }
            $run = '';
        };
        foreach ($this->flatten($blocks) as $block) {
            $brick = $this->brickFor($block);
            if ($brick === null) {
                $run .= ($this->html)((string) ($block['rendered'] ?? '')) . "\n";
                continue;
            }
            $flush();
            $content[] = $brick;
        }
        $flush();
        ksort($this->stats['dropped']);
        ksort($this->stats['unwrapped']);
        ksort($this->stats['bricks']);

        return ['doc' => ['type' => 'doc', 'schemaVersion' => MasonDoc::SCHEMA_VERSION, 'content' => $content], 'stats' => $this->stats];
    }

    /**
     * Top-level blocks with groups and synced patterns replaced by their blocks.
     *
     * @return array[]
     */
    private function flatten(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $b) {
            if (in_array($b['name'] ?? null, self::UNWRAP, true) && ! empty($b['inner'])) {
                array_push($out, ...$this->flatten((array) $b['inner']));
            } else {
                $out[] = $b;
            }
        }

        return $out;
    }

    /** A brick node for a block, or null when it goes in as rich text. */
    private function brickFor(array $b): ?array
    {
        $a = (array) ($b['attrs'] ?? []);
        switch ($b['name'] ?? null) {
            case 'core/gallery':
                $rows = [];
                foreach ($this->galleryImages($b) as [$id, $caption]) {
                    $ref = ($this->file)($id);
                    if ($ref === null) {
                        $this->stats['media_missing']++;
                        continue;
                    }
                    $rows[] = ['image' => $ref, 'caption' => $caption];
                }
                if (! $rows) {
                    return null; // nothing imported: its HTML says what it could
                }

                return $this->node(self::GALLERY, ['images' => $rows, 'columns' => (int) ($a['columns'] ?? min(3, count($rows)))]);

            case 'core/columns':
                $cols = array_values(array_filter((array) ($b['inner'] ?? []), fn ($c) => ($c['name'] ?? '') === 'core/column'));
                if (! $cols) {
                    return null;
                }
                $rows = [];
                foreach ($cols as $c) {
                    $rows[] = ['width' => self::width($c['attrs']['width'] ?? null), 'content' => $this->richDoc((array) ($c['inner'] ?? []))];
                }

                return $this->node(self::COLUMNS, ['columns' => $rows]);

            case 'core/cover':
                $image = isset($a['id']) ? ($this->file)((int) $a['id']) : null;
                if (isset($a['id']) && $image === null) {
                    $this->stats['media_missing']++;
                }
                $min = isset($a['minHeight']) && is_numeric($a['minHeight']) ? ($a['minHeight'] + 0) . ($a['minHeightUnit'] ?? 'px') : '';

                return $this->node(self::COVER, [
                    'image'      => $image ?? '',
                    'overlay'    => self::hex($a['customOverlayColor'] ?? null) ?? self::overlayFromHtml((string) ($b['rendered'] ?? '')) ?? '',
                    'dim'        => (int) ($a['dimRatio'] ?? ($image !== null ? 50 : 100)),
                    'min_height' => $min,
                    'content'    => $this->richDoc((array) ($b['inner'] ?? [])),
                ]);

            case 'core/media-text':
                $media = isset($a['mediaId']) ? ($this->file)((int) $a['mediaId']) : null;
                if ($media === null) {
                    if (isset($a['mediaId'])) {
                        $this->stats['media_missing']++;
                    }

                    return null;
                }

                return $this->node(self::MEDIA_TEXT, [
                    'media'      => $media,
                    'media_type' => ($a['mediaType'] ?? 'image') === 'video' ? 'video' : 'image',
                    'position'   => ($a['mediaPosition'] ?? 'left') === 'right' ? 'right' : 'left',
                    'width'      => (int) ($a['mediaWidth'] ?? 50),
                    'content'    => $this->richDoc((array) ($b['inner'] ?? [])),
                ]);

            case 'core/buttons':
                $rows = [];
                foreach ((array) ($b['inner'] ?? []) as $btn) {
                    [$url, $text] = self::firstLink(($this->html)((string) ($btn['rendered'] ?? '')));
                    if ($text === '') {
                        continue;
                    }
                    $outline = str_contains(' ' . ($btn['attrs']['className'] ?? '') . ' ', ' is-style-outline ');
                    $rows[] = ['link' => ['url' => $url, 'text' => $text, 'target' => ($btn['attrs']['linkTarget'] ?? '') === '_blank' ? '_blank' : ''], 'style' => $outline ? 'outline' : 'fill'];
                }

                return $rows ? $this->node(self::BUTTONS, ['buttons' => $rows]) : null;

            case 'core/file':
                $ref = isset($a['id']) ? ($this->file)((int) $a['id']) : null;
                if ($ref === null) {
                    return null; // an outside file stays a link in rich text
                }
                [, $label] = self::firstLink((string) ($b['rendered'] ?? ''));

                return $this->node(self::FILE, ['file' => $ref, 'label' => $label]);
        }

        return null;
    }

    private function node(string $handle, array $values): array
    {
        ($this->brick)($handle);
        $this->stats['bricks'][$handle] = ($this->stats['bricks'][$handle] ?? 0) + 1;

        return ['type' => 'masonBrick', 'attrs' => ['type' => $handle, 'v' => 1, 'values' => $values]];
    }

    /** The rich text document for blocks inside a brick (unwrapped the same way). */
    private function richDoc(array $blocks): array
    {
        $html = '';
        foreach ($this->flatten($blocks) as $b) {
            $html .= ($this->html)((string) ($b['rendered'] ?? '')) . "\n";
        }
        $content = [];
        foreach (trim($html) !== '' ? $this->richNodes($html) : [] as $node) {
            if (($node['type'] ?? '') === 'masonBrick') {
                // Rich text inside a brick holds no bricks: an embedded player becomes its link.
                $url = (string) ($node['attrs']['values']['url'] ?? '');
                if ($url !== '') {
                    $this->stats['embeds']--;
                    $this->stats['embeds_in_text']++;
                    $content[] = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $url, 'marks' => [['type' => 'link', 'attrs' => ['href' => $url]]]]]];
                }
                continue;
            }
            $content[] = $node;
        }

        return ['type' => 'doc', 'content' => $content ?: [['type' => 'paragraph']]];
    }

    /** MasonDoc on a piece of HTML, with its counts added to this entry's. */
    private function richNodes(string $html): array
    {
        $r = $this->doc->convert($html);
        foreach (['embeds', 'image_links', 'files_missing'] as $k) {
            $this->stats[$k] += $r['stats'][$k];
        }
        foreach (['dropped', 'unwrapped'] as $k) {
            foreach ($r['stats'][$k] as $tag => $n) {
                $this->stats[$k][$tag] = ($this->stats[$k][$tag] ?? 0) + $n;
            }
        }

        return $r['doc']['content'];
    }

    /**
     * A gallery's images as [attachment ID, caption]: its image blocks (WordPress 5.9+), or the
     * older gallery's `ids` attribute.
     *
     * @return array<int, array{0: int, 1: string}>
     */
    private function galleryImages(array $b): array
    {
        $out = [];
        foreach ((array) ($b['inner'] ?? []) as $img) {
            if (($img['name'] ?? '') === 'core/image' && ! empty($img['attrs']['id'])) {
                $out[] = [(int) $img['attrs']['id'], self::caption((string) ($img['rendered'] ?? ''))];
            }
        }
        if (! $out) {
            foreach ((array) ($b['attrs']['ids'] ?? []) as $id) {
                $out[] = [(int) $id, ''];
            }
        }

        return $out;
    }

    private static function caption(string $html): string
    {
        return preg_match('#<figcaption[^>]*>(.*?)</figcaption>#is', $html, $m) ? self::text($m[1]) : '';
    }

    /** @return array{0: string, 1: string} href and text of the first link (or button) */
    private static function firstLink(string $html): array
    {
        if (preg_match('#<a\b([^>]*)>(.*?)</a>#is', $html, $m)) {
            $href = preg_match('#\bhref\s*=\s*(["\'])(.*?)\1#is', $m[1], $h) ? html_entity_decode($h[2], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';

            return [$href, self::text($m[2])];
        }

        return preg_match('#<button\b[^>]*>(.*?)</button>#is', $html, $m) ? ['', self::text($m[1])] : ['', ''];
    }

    private static function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** A column's width as CSS ("33.33%", "240px"), or "" for an equal share. */
    private static function width($w): string
    {
        if (is_numeric($w)) {
            return ($w + 0) . '%'; // block attributes before WordPress 5.4 were plain percentages
        }
        $w = trim((string) $w);

        return preg_match('/^\d+(\.\d+)?(%|px|em|rem|vw)$/', $w) ? $w : '';
    }

    private static function hex($v): ?string
    {
        $v = trim((string) $v);

        return preg_match('/^#[0-9a-f]{3,8}$/i', $v) ? $v : null;
    }

    /** The overlay colour a cover rendered with (a palette colour is only in its HTML). */
    private static function overlayFromHtml(string $html): ?string
    {
        if (preg_match('~<span[^>]*wp-block-cover__background[^>]*style="[^"]*background-color:\s*(#[0-9a-f]{3,8})~i', $html, $m)) {
            return $m[1];
        }

        return null;
    }
}
