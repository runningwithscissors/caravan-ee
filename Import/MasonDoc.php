<?php

namespace BisonDigital\Caravan\Import;

/**
 * HTML → a Mason document (Bison Digital's Mason fieldtype: a TipTap / ProseMirror document
 * stored as JSON in the field).
 *
 * Mason's rich text holds paragraphs, headings (1–6), bullet and numbered lists, blockquotes,
 * code blocks, horizontal rules, line breaks, images and tables, with bold, italic, underline,
 * strike, code, sub/superscript, links and abbreviations. Its renderer (DocumentRenderer)
 * escapes every value, braces included, so EE tags cannot live inside the document: images and
 * file links carry real URLs (site-relative when the file is on this site), not {file:ID:url}.
 *
 * Embedded players (iframe, video, audio, embed, object) become `caravan_embed` bricks: Mason
 * never outputs raw HTML, so the brick's partial builds the player from its URL.
 *
 * Everything else that rich text cannot hold is unwrapped to its text (div, section, span…)
 * or dropped (script, style, forms, svg…) and counted, so the report can say so; the entry's
 * original HTML is kept in its hidden *_wp_raw field either way.
 *
 * Pure: no database or EE calls, apart from the file-URL resolver the caller passes in.
 */
final class MasonDoc
{
    public const SCHEMA_VERSION = 1;
    public const EMBED_BRICK = 'caravan_embed';

    private const HEADINGS = ['h1' => 1, 'h2' => 2, 'h3' => 3, 'h4' => 4, 'h5' => 5, 'h6' => 6];
    private const MARKS = [
        'strong' => 'bold', 'b' => 'bold',
        'em' => 'italic', 'i' => 'italic', 'cite' => 'italic', 'dfn' => 'italic', 'var' => 'italic',
        'u' => 'underline', 'ins' => 'underline',
        's' => 'strike', 'del' => 'strike', 'strike' => 'strike',
        'code' => 'code', 'kbd' => 'code', 'samp' => 'code', 'tt' => 'code',
        'sub' => 'subscript', 'sup' => 'superscript',
    ];
    private const EMBEDS = ['iframe', 'video', 'audio', 'embed', 'object'];
    /** Dropped with their contents: nothing in them is readable text. */
    private const DROP = ['script', 'style', 'noscript', 'template', 'svg', 'canvas', 'form', 'input', 'button', 'select', 'textarea', 'map', 'meta', 'link', 'head', 'title'];
    private const ALIGN = ['center', 'right', 'justify'];

    /** @var callable(int): ?string file id → URL */
    private $fileUrl;
    private array $stats = [];

    /**
     * @param callable(int): ?string $fileUrl The URL of an EE file by id, or null when it is gone.
     */
    public function __construct(callable $fileUrl)
    {
        $this->fileUrl = $fileUrl;
    }

    /**
     * @return array{doc: array, stats: array{embeds: int, image_links: int, files_missing: int, dropped: array<string, int>, unwrapped: array<string, int>}}
     */
    public function convert(string $html): array
    {
        $this->stats = ['embeds' => 0, 'image_links' => 0, 'files_missing' => 0, 'dropped' => [], 'unwrapped' => []];
        $html = $this->resolveFileTags($html);
        $content = [];
        if (trim($html) !== '') {
            $dom = new \DOMDocument();
            $prev = libxml_use_internal_errors(true);
            $dom->loadHTML('<?xml encoding="UTF-8"><div id="caravan-mason-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            $root = $dom->getElementById('caravan-mason-root') ?? $dom->documentElement;
            $content = $root ? $this->blocks($root) : [];
        }
        ksort($this->stats['dropped']);
        ksort($this->stats['unwrapped']);

        return ['doc' => ['type' => 'doc', 'schemaVersion' => self::SCHEMA_VERSION, 'content' => $content], 'stats' => $this->stats];
    }

    /** Plain text of a document (tests, reports): every text node, blocks separated by newlines. */
    public static function plainText(array $node): string
    {
        if (($node['type'] ?? '') === 'text') {
            return (string) ($node['text'] ?? '');
        }
        $parts = array_map([self::class, 'plainText'], (array) ($node['content'] ?? []));

        return implode(in_array($node['type'] ?? '', ['doc', 'blockquote', 'bulletList', 'orderedList', 'listItem', 'table', 'tableRow'], true) ? "\n" : '', $parts);
    }

    // ------------------------------------------------------------------ files

    /** {file:ID:url} → the file's URL; a file that is gone leaves an empty URL (its node is dropped). */
    private function resolveFileTags(string $html): string
    {
        return (string) preg_replace_callback('/\{file:(\d+):url\}/', function ($m) {
            $url = ($this->fileUrl)((int) $m[1]);
            if ($url === null) {
                $this->stats['files_missing']++;

                return '';
            }

            return $url;
        }, $html);
    }

    // ----------------------------------------------------------------- blocks

    /**
     * The block nodes for a container's children. Runs of text and inline elements become
     * paragraphs; block elements end the current run.
     *
     * @return array[]
     */
    private function blocks(\DOMNode $parent): array
    {
        $out = [];
        $run = [];
        $flush = function () use (&$out, &$run) {
            foreach ($this->paragraphs($run, []) as $p) {
                $out[] = $p;
            }
            $run = [];
        };
        foreach (iterator_to_array($parent->childNodes) as $child) {
            if ($child instanceof \DOMText) {
                $run[] = $child;
                continue;
            }
            if (! $child instanceof \DOMElement) {
                continue; // comments, processing instructions
            }
            $tag = strtolower($child->tagName);
            if ($this->isInline($child)) {
                $run[] = $child;
                continue;
            }
            $flush();
            foreach ($this->block($child, $tag) as $node) {
                $out[] = $node;
            }
        }
        $flush();

        return $out;
    }

    /** @return array[] */
    private function block(\DOMElement $el, string $tag): array
    {
        if (in_array($tag, self::DROP, true)) {
            $this->count('dropped', $tag);

            return [];
        }
        if (in_array($tag, self::EMBEDS, true)) {
            return array_filter([$this->embed($el, $tag)]);
        }
        switch ($tag) {
            case 'p':
                return $this->paragraphs(iterator_to_array($el->childNodes), $this->blockAttrs($el));

            case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
                $attrs = ['level' => self::HEADINGS[$tag]] + $this->blockAttrs($el);

                return $this->textBlocks('heading', $attrs, iterator_to_array($el->childNodes));

            case 'ul':
            case 'ol':
                $items = [];
                foreach ($el->childNodes as $li) {
                    if ($li instanceof \DOMElement && strtolower($li->tagName) === 'li') {
                        $items[] = $this->listItem($li);
                    } elseif ($li instanceof \DOMElement && in_array(strtolower($li->tagName), ['ul', 'ol'], true)) {
                        // A list directly in a list (invalid, but WordPress's navigation block writes it):
                        // nested under the item before it, or, with none, its items become this list's.
                        $inner = $this->block($li, strtolower($li->tagName));
                        if ($items) {
                            $items[count($items) - 1]['content'] = array_merge($items[count($items) - 1]['content'], $inner);
                        } else {
                            foreach ($inner as $list) {
                                $items = array_merge($items, $list['content'] ?? []);
                            }
                        }
                    } elseif ($li instanceof \DOMElement && ! in_array(strtolower($li->tagName), self::DROP, true)) {
                        // Anything else directly in a list: its own item.
                        $blocks = $this->block($li, strtolower($li->tagName));
                        if ($blocks) {
                            $items[] = ['type' => 'listItem', 'content' => ($blocks[0]['type'] ?? '') === 'paragraph' ? $blocks : array_merge([['type' => 'paragraph']], $blocks)];
                        }
                    }
                }
                if (! $items) {
                    return [];
                }
                $node = ['type' => $tag === 'ol' ? 'orderedList' : 'bulletList', 'content' => $items];
                if ($tag === 'ol') {
                    $start = (int) ($el->getAttribute('start') ?: 1);
                    $node['attrs'] = ['start' => $start];
                }

                return [$node];

            case 'li':
                return [['type' => 'bulletList', 'content' => [$this->listItem($el)]]];

            case 'blockquote':
                $inner = $this->blocks($el);

                return [['type' => 'blockquote', 'content' => $inner ?: [['type' => 'paragraph']]]];

            case 'pre':
                $text = rtrim(str_replace("\r\n", "\n", $el->textContent), "\n");
                $lang = '';
                $code = $el->getElementsByTagName('code')->item(0);
                foreach ([$code, $el] as $c) {
                    if ($c instanceof \DOMElement && preg_match('/(?:^|\s)lang(?:uage)?-([a-z0-9_+#-]+)/i', $c->getAttribute('class'), $m)) {
                        $lang = strtolower($m[1]);
                        break;
                    }
                }
                $node = ['type' => 'codeBlock', 'attrs' => ['language' => $lang !== '' ? $lang : null]];
                if ($text !== '') {
                    $node['content'] = [['type' => 'text', 'text' => $text]];
                }

                return [$node];

            case 'hr':
                return [['type' => 'horizontalRule']];

            case 'br':
                return [];

            case 'img':
                return array_filter([$this->image($el)]);

            case 'table':
                return $this->table($el);

            case 'figure':
                $out = [];
                foreach (iterator_to_array($el->childNodes) as $child) {
                    if ($child instanceof \DOMElement && strtolower($child->tagName) === 'figcaption') {
                        foreach ($this->paragraphs(iterator_to_array($child->childNodes), ['class' => 'figcaption']) as $p) {
                            $out[] = $p;
                        }
                    } elseif ($child instanceof \DOMElement && ! $this->isInline($child)) {
                        $out = array_merge($out, $this->block($child, strtolower($child->tagName)));
                    } else {
                        $out = array_merge($out, $this->paragraphs([$child], []));
                    }
                }

                return $out;

            case 'dt':
            case 'summary':
                // A term or a disclosure's label: a bold paragraph, so it still reads as one.
                return $this->paragraphs(iterator_to_array($el->childNodes), [], ['bold']);

            default:
                // div, section, article, header, footer, main, aside, nav, dl, dd, details, address,
                // center, hgroup and anything unknown: keep what is inside, lose the wrapper.
                if (! in_array($tag, ['div', 'section', 'article', 'main', 'span', 'dd', 'dl', 'details', 'figcaption'], true)) {
                    $this->count('unwrapped', $tag);
                }

                return $this->blocks($el);
        }
    }

    /** A list item: its blocks, starting with a paragraph as the editor's schema requires. */
    private function listItem(\DOMElement $li): array
    {
        $content = $this->blocks($li);
        if (! $content || ($content[0]['type'] ?? '') !== 'paragraph') {
            array_unshift($content, ['type' => 'paragraph']);
        }

        return ['type' => 'listItem', 'content' => $content];
    }

    /** Heading text; an image or player inside it comes after the heading. */
    private function textBlocks(string $type, array $attrs, array $nodes): array
    {
        $out = [];
        $text = [];
        $after = [];
        foreach ($this->inline($nodes, []) as $piece) {
            if (isset($piece['__block'])) {
                $after[] = $piece['__block'];
            } else {
                $text[] = $piece;
            }
        }
        $text = $this->tidy($text);
        if ($text) {
            $out[] = ['type' => $type, 'attrs' => $attrs, 'content' => $text];
        }

        return array_merge($out, $after);
    }

    /**
     * Inline nodes → paragraphs. An image or player among them (rich text holds images only
     * as blocks) ends the paragraph before it and starts a new one after it.
     *
     * @param \DOMNode[] $nodes
     * @param string[] $marks marks applied to all the text (a bold <dt>)
     * @return array[]
     */
    private function paragraphs(array $nodes, array $attrs, array $marks = []): array
    {
        $out = [];
        $text = [];
        $emit = function () use (&$out, &$text, $attrs) {
            $text = $this->tidy($text);
            if ($text) {
                $p = ['type' => 'paragraph', 'content' => $text];
                if ($attrs) {
                    $p['attrs'] = $attrs;
                }
                $out[] = $p;
            }
            $text = [];
        };
        $inline = [];
        foreach ($nodes as $n) {
            if ($n instanceof \DOMElement && ! $this->isInline($n)) {
                // A block inside a paragraph run (an image wrapped in a div inside a <p>…).
                foreach ($this->inline($inline, array_map(fn ($m) => ['type' => $m], $marks)) as $piece) {
                    if (isset($piece['__block'])) {
                        $emit();
                        $out[] = $piece['__block'];
                    } else {
                        $text[] = $piece;
                    }
                }
                $inline = [];
                $emit();
                foreach ($this->block($n, strtolower($n->tagName)) as $b) {
                    $out[] = $b;
                }
                continue;
            }
            $inline[] = $n;
        }
        foreach ($this->inline($inline, array_map(fn ($m) => ['type' => $m], $marks)) as $piece) {
            if (isset($piece['__block'])) {
                $emit();
                $out[] = $piece['__block'];
            } else {
                $text[] = $piece;
            }
        }
        $emit();

        return $out;
    }

    // ----------------------------------------------------------------- inline

    /**
     * Text and inline elements → text nodes with marks, hard breaks, and `__block` pieces for
     * images and players that must leave the paragraph.
     *
     * @param \DOMNode[] $nodes
     * @param array[] $marks
     * @return array[]
     */
    private function inline(array $nodes, array $marks): array
    {
        $out = [];
        foreach ($nodes as $n) {
            if ($n instanceof \DOMText) {
                $text = preg_replace('/[ \t\n\r\f]+/', ' ', $n->data);
                if ($text !== '') {
                    $out[] = $this->text($text, $marks);
                }
                continue;
            }
            if (! $n instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($n->tagName);
            if (in_array($tag, self::DROP, true)) {
                $this->count('dropped', $tag);
                continue;
            }
            if ($tag === 'br') {
                $out[] = ['type' => 'hardBreak'];
                continue;
            }
            if ($tag === 'img') {
                if ($img = $this->image($n)) {
                    $out[] = ['__block' => $img];
                    if ($this->linkMark($marks) !== null) {
                        $this->stats['image_links']++;
                    }
                }
                continue;
            }
            if (in_array($tag, self::EMBEDS, true)) {
                if ($embed = $this->embed($n, $tag)) {
                    $out[] = ['__block' => $embed];
                }
                continue;
            }
            if (! $this->isInline($n)) {
                // A block inside inline content (a <div> inside an <a>): its text, kept inline.
                foreach ($this->block($n, $tag) as $b) {
                    $out[] = ['__block' => $b];
                }
                continue;
            }
            $inner = $marks;
            if (isset(self::MARKS[$tag])) {
                $inner = $this->withMark($inner, ['type' => self::MARKS[$tag]]);
            } elseif ($tag === 'a') {
                $href = trim($n->getAttribute('href'));
                if ($href !== '') {
                    $attrs = ['href' => $href, 'target' => $n->getAttribute('target') === '_blank' ? '_blank' : null, 'rel' => null, 'class' => null];
                    $inner = $this->withMark($inner, ['type' => 'link', 'attrs' => $attrs]);
                }
            } elseif ($tag === 'abbr' || $tag === 'acronym') {
                $title = trim($n->getAttribute('title'));
                if ($title !== '') {
                    $inner = $this->withMark($inner, ['type' => 'abbr', 'attrs' => ['title' => $title]]);
                }
            } elseif ($tag === 'q') {
                $out[] = $this->text('“', $marks);
                $out = array_merge($out, $this->inline(iterator_to_array($n->childNodes), $marks));
                $out[] = $this->text('”', $marks);
                continue;
            }
            // span, small, mark, time, font, label… keep the text, lose the element.
            $out = array_merge($out, $this->inline(iterator_to_array($n->childNodes), $inner));
        }

        return $out;
    }

    private function text(string $text, array $marks): array
    {
        $node = ['type' => 'text', 'text' => $text];
        if ($marks) {
            $node['marks'] = array_values($marks);
        }

        return $node;
    }

    /** Add a mark. Code excludes every other mark in TipTap, so code text carries code alone. */
    private function withMark(array $marks, array $mark): array
    {
        foreach ($marks as $m) {
            if ($m['type'] === 'code') {
                return $marks;
            }
        }
        if ($mark['type'] === 'code') {
            return [$mark];
        }
        $out = array_values(array_filter($marks, fn ($m) => $m['type'] !== $mark['type']));
        $out[] = $mark;

        return $out;
    }

    private function linkMark(array $marks): ?array
    {
        foreach ($marks as $m) {
            if ($m['type'] === 'link') {
                return $m;
            }
        }

        return null;
    }

    /**
     * Trim the run's outer whitespace, drop empty text, merge neighbours with the same marks,
     * and drop a run that is only spaces, non-breaking spaces and breaks (WordPress's empty
     * paragraphs).
     */
    private function tidy(array $nodes): array
    {
        $merged = [];
        foreach ($nodes as $n) {
            $last = count($merged) - 1;
            if ($n['type'] === 'text' && $last >= 0 && $merged[$last]['type'] === 'text' && ($merged[$last]['marks'] ?? []) == ($n['marks'] ?? [])) {
                $merged[$last]['text'] .= $n['text'];
            } else {
                $merged[] = $n;
            }
        }
        // Collapse spaces across node boundaries and around breaks.
        $prevSpace = true;
        foreach ($merged as $i => $n) {
            if ($n['type'] === 'hardBreak') {
                $prevSpace = true;
                if ($i > 0 && $merged[$i - 1]['type'] === 'text') {
                    $merged[$i - 1]['text'] = rtrim($merged[$i - 1]['text'], ' ');
                }
                continue;
            }
            if ($prevSpace) {
                $merged[$i]['text'] = ltrim($n['text'], ' ');
            }
            $prevSpace = str_ends_with($merged[$i]['text'], ' ') || $merged[$i]['text'] === '' && $prevSpace;
        }
        for ($i = count($merged) - 1; $i >= 0; $i--) {
            if ($merged[$i]['type'] === 'hardBreak') {
                array_pop($merged); // a trailing break shows nothing
                continue;
            }
            $merged[$i]['text'] = rtrim($merged[$i]['text'], ' ');
            if ($merged[$i]['text'] === '') {
                array_pop($merged);
                continue;
            }
            break;
        }
        $merged = array_values(array_filter($merged, fn ($n) => $n['type'] !== 'text' || $n['text'] !== ''));
        $visible = false;
        foreach ($merged as $n) {
            if ($n['type'] === 'text' && trim(str_replace("\u{00A0}", ' ', $n['text'])) !== '') {
                $visible = true;
                break;
            }
        }

        return $visible ? $merged : [];
    }

    // ------------------------------------------------------------- elements

    private function image(\DOMElement $img): ?array
    {
        $src = trim($img->getAttribute('src'));
        if ($src === '' || str_starts_with($src, 'data:')) {
            $src = trim($img->getAttribute('data-src')); // lazy-loading plugins
        }
        if ($src === '' || str_starts_with($src, 'data:')) {
            return null;
        }
        $attrs = ['src' => $src, 'alt' => $img->getAttribute('alt'), 'title' => $img->getAttribute('title') !== '' ? $img->getAttribute('title') : null];

        return ['type' => 'image', 'attrs' => $attrs];
    }

    /** A player → a caravan_embed brick (url, kind, title). */
    private function embed(\DOMElement $el, string $tag): ?array
    {
        $src = trim($el->getAttribute($tag === 'object' ? 'data' : 'src'));
        if ($src === '' && in_array($tag, ['video', 'audio'], true)) {
            foreach ($el->getElementsByTagName('source') as $source) {
                if (($s = trim($source->getAttribute('src'))) !== '') {
                    $src = $s;
                    break;
                }
            }
        }
        if ($src === '') {
            $src = trim($el->getAttribute('data-src'));
        }
        if ($src === '') {
            $this->count('dropped', $tag);

            return null;
        }
        if (str_starts_with($src, '//')) {
            $src = 'https:' . $src;
        }
        $this->stats['embeds']++;

        return [
            'type'  => 'masonBrick',
            'attrs' => [
                'type'   => self::EMBED_BRICK,
                'v'      => 1,
                'values' => [
                    'url'   => $src,
                    'kind'  => in_array($tag, ['video', 'audio'], true) ? $tag : 'iframe',
                    'title' => $el->getAttribute('title'),
                ],
            ],
        ];
    }

    /** A table, after its caption as a paragraph (rich text tables have no caption). */
    private function table(\DOMElement $table): array
    {
        $out = [];
        foreach ($table->childNodes as $child) {
            if ($child instanceof \DOMElement && strtolower($child->tagName) === 'caption') {
                $out = array_merge($out, $this->paragraphs(iterator_to_array($child->childNodes), ['class' => 'caption']));
            }
        }
        $rows = [];
        foreach ($this->rows($table) as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if (! $cell instanceof \DOMElement || ! in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    continue;
                }
                $content = $this->blocks($cell);
                $cells[] = [
                    'type'    => strtolower($cell->tagName) === 'th' ? 'tableHeader' : 'tableCell',
                    'attrs'   => ['colspan' => max(1, (int) ($cell->getAttribute('colspan') ?: 1)), 'rowspan' => max(1, (int) ($cell->getAttribute('rowspan') ?: 1)), 'colwidth' => null],
                    'content' => $content ?: [['type' => 'paragraph']],
                ];
            }
            if ($cells) {
                $rows[] = ['type' => 'tableRow', 'content' => $cells];
            }
        }

        if ($rows) {
            $out[] = ['type' => 'table', 'content' => $rows];
        }

        return $out;
    }

    /** @return \DOMElement[] the table's own rows, in thead → tbody → tfoot order as written */
    private function rows(\DOMElement $table): array
    {
        $out = [];
        foreach ($table->childNodes as $child) {
            if (! $child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ($tag === 'tr') {
                $out[] = $child;
            } elseif (in_array($tag, ['thead', 'tbody', 'tfoot'], true)) {
                foreach ($child->childNodes as $tr) {
                    if ($tr instanceof \DOMElement && strtolower($tr->tagName) === 'tr') {
                        $out[] = $tr;
                    }
                }
            }
        }

        return $out;
    }

    /** Text alignment (WordPress: inline style, has-text-align-*, align*) as the editor stores it. */
    private function blockAttrs(\DOMElement $el): array
    {
        $style = strtolower($el->getAttribute('style'));
        $class = ' ' . strtolower($el->getAttribute('class')) . ' ';
        foreach (self::ALIGN as $a) {
            if (preg_match('/text-align\s*:\s*' . $a . '/', $style) || str_contains($class, ' has-text-align-' . $a . ' ') || str_contains($class, ' align' . $a . ' ')) {
                return ['textAlign' => $a];
            }
        }

        return [];
    }

    private function isInline(\DOMElement $el): bool
    {
        static $inline = ['a', 'abbr', 'acronym', 'b', 'bdi', 'bdo', 'big', 'br', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'font', 'i', 'img', 'ins', 'kbd', 'label', 'mark', 'q', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var', 'wbr'];

        $tag = strtolower($el->tagName);
        if (! in_array($tag, $inline, true)) {
            return false;
        }
        // An <a> or <span> wrapping blocks (a linked card) is a container, not text.
        foreach ($el->childNodes as $child) {
            if ($child instanceof \DOMElement && ! in_array(strtolower($child->tagName), $inline, true) && ! in_array(strtolower($child->tagName), self::EMBEDS, true) && ! in_array(strtolower($child->tagName), self::DROP, true)) {
                return false;
            }
        }

        return true;
    }

    private function count(string $what, string $tag): void
    {
        $this->stats[$what][$tag] = ($this->stats[$what][$tag] ?? 0) + 1;
    }

}
