<?php

namespace BisonDigital\Caravan\Import;

/**
 * Page-builder HTML, already cleaned (BuilderHtml), → PageCraft (ContentBox) sections.
 *
 * Sections come from the page's own structure where the cleaner kept it: each top-level wrapper
 * (a builder section that had an id, class or role) becomes one section, keeping its id so
 * in-page links still land. A single wrapper around everything is looked inside. Content
 * outside any wrapper is split at its h1 / h2 headings, the way PageCraft's Template Ingest
 * splits a page. Each section is PageCraft's native shape, as its editor saves it:
 *
 *   <div class="is-section is-box is-section-auto">
 *     <div class="is-overlay"></div>
 *     <div class="is-container is-content-1200 v3"><div class="row"><div class="column">…</div></div></div>
 *   </div>
 *
 * Columns, backgrounds and spacing are not carried over (they need the builder's layout, which
 * the bundle does not have yet); text, headings, images, links and lists are.
 */
final class PageCraftDoc
{
    private const WRAPPERS = ['div', 'section', 'article', 'header', 'footer', 'aside', 'main'];
    private const SPLIT_AT = ['h1', 'h2'];

    /**
     * @return array{html: string, sections: int}
     */
    public static function convert(string $html): array
    {
        if (trim($html) === '') {
            return ['html' => '', 'sections' => 0];
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="caravan-pagecraft-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->getElementById('caravan-pagecraft-root') ?? $doc->documentElement;

        // One wrapper around everything (and nothing else): its children are the page.
        while (($only = self::onlyWrapper($root)) !== null) {
            $root = $only;
        }

        $sections = [];
        $loose = [];
        $flush = function () use (&$loose, &$sections, $doc) {
            foreach (self::splitAtHeadings($loose) as $part) {
                $inner = self::html($doc, $part);
                if (trim(strip_tags($inner, '<img><iframe><video><audio><hr>')) !== '') {
                    $sections[] = self::section($inner, null);
                }
            }
            $loose = [];
        };
        foreach (iterator_to_array($root->childNodes) as $node) {
            if ($node instanceof \DOMElement && in_array(strtolower($node->tagName), self::WRAPPERS, true)) {
                $flush();
                $inner = self::html($doc, iterator_to_array($node->childNodes));
                if (trim(strip_tags($inner, '<img><iframe><video><audio><hr>')) !== '') {
                    $sections[] = self::section($inner, $node->getAttribute('id') ?: null);
                }
            } else {
                $loose[] = $node;
            }
        }
        $flush();

        return ['html' => implode("\n", $sections), 'sections' => count($sections)];
    }

    private static function section(string $inner, ?string $id): string
    {
        $idAttr = $id !== null && preg_match('/^[A-Za-z][\w:.-]*$/', $id) ? ' id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '"' : '';

        return '<div class="is-section is-box is-section-auto"' . $idAttr . '>' . "\n"
            . '<div class="is-overlay"></div>' . "\n"
            . '<div class="is-container is-content-1200 v3">' . "\n"
            . '<div class="row">' . "\n"
            . '<div class="column">' . "\n" . trim($inner) . "\n" . '</div>' . "\n"
            . '</div>' . "\n"
            . '</div>' . "\n"
            . '</div>';
    }

    /** @param \DOMNode[] $nodes @return \DOMNode[][] */
    private static function splitAtHeadings(array $nodes): array
    {
        $parts = [[]];
        foreach ($nodes as $n) {
            $isHeading = $n instanceof \DOMElement && in_array(strtolower($n->tagName), self::SPLIT_AT, true);
            $current = $parts[count($parts) - 1];
            if ($isHeading && self::hasContent($current)) {
                $parts[] = [];
            }
            $parts[count($parts) - 1][] = $n;
        }

        return $parts;
    }

    /** @param \DOMNode[] $nodes */
    private static function hasContent(array $nodes): bool
    {
        foreach ($nodes as $n) {
            if ($n instanceof \DOMElement || trim((string) $n->textContent) !== '') {
                return true;
            }
        }

        return false;
    }

    private static function onlyWrapper(\DOMElement $el): ?\DOMElement
    {
        $only = null;
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMText && trim($c->data) === '' || $c instanceof \DOMComment) {
                continue;
            }
            if ($only !== null || ! $c instanceof \DOMElement || ! in_array(strtolower($c->tagName), self::WRAPPERS, true)) {
                return null;
            }
            $only = $c;
        }

        return $only;
    }

    private static function wrappers(\DOMElement $el): int
    {
        $n = 0;
        foreach ($el->childNodes as $c) {
            $n += $c instanceof \DOMElement && in_array(strtolower($c->tagName), self::WRAPPERS, true) ? 1 : 0;
        }

        return $n;
    }

    /** @param \DOMNode[] $nodes */
    private static function html(\DOMDocument $doc, array $nodes): string
    {
        $out = '';
        foreach ($nodes as $n) {
            $out .= $doc->saveHTML($n);
        }

        // libxml percent-encodes braces in src/href; EE's file tags must stay as written.
        return (string) preg_replace('/%7B(file:\d+:\w+|filedir_\d+)%7D/i', '{$1}', $out);
    }
}
