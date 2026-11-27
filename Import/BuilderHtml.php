<?php

namespace BisonDigital\Caravan\Import;

/**
 * Turns page-builder output into plain, editable HTML.
 *
 * A page builder renders every heading and paragraph inside several layers of wrapper elements
 * that only its own CSS and JavaScript understand (on a real Elementor page: 80 divs, 111 class
 * attributes, 69 data-id/data-element_type pairs, animation attributes, decorative SVG icons).
 * Without the builder those wrappers do nothing, and editors would have to work around them.
 *
 * What it does, in order:
 *   1. removes <script>, <style>, <noscript>, <link>, <template>;
 *   2. removes decorative icons (svg or i with aria-hidden="true");
 *   3. removes every data-* attribute;
 *   4. removes the builder's class tokens (BUILDER_PREFIXES, plus HOST_PREFIXES), keeping others;
 *   5. removes style attributes that only set CSS custom properties or wrapper layout;
 *   6. unwraps (replaces by their children) div, section, article and span elements left with
 *      no attributes at all: an id, class, style, role or aria-* attribute keeps an element;
 *   7. wraps inline content left directly in a container (buttons, a lone image) in <p>, as
 *      the RTE would on first edit, so the stored HTML is what editors will see;
 *   8. normalises whitespace: a newline between blocks, one space between inline content,
 *      none at the edges of inline elements.
 *
 * Text, headings, lists, tables, images, links and embeds are never changed, and nothing inside
 * a <form> is touched (forms are reported separately). Pure and deterministic: no EE calls, the
 * same input always gives the same output.
 */
final class BuilderHtml
{
    /**
     * Class token prefixes per builder. A prefix ending in "-" or "_" matches tokens starting
     * with it; otherwise it matches the token itself or the token followed by "-…".
     */
    public const BUILDER_PREFIXES = [
        // Elementor: wrappers (elementor, elementor-element-…, elementor-widget-…), flexbox
        // containers (e-con, e-con-inner, e-con-full, e-flex, e-child, e-parent), grid.
        'elementor' => ['elementor', 'e-con', 'e-flex', 'e-grid', 'e-child', 'e-parent', 'e-lazyloaded', 'animated'],
        // Divi
        'divi'      => ['et_pb_', 'et-', 'et_'],
        // WPBakery
        'wpbakery'  => ['vc_', 'wpb_', 'wpb-'],
        // Beaver Builder
        'beaver'    => ['fl-'],
        // Oxygen
        'oxygen'    => ['ct-', 'oxy-'],
        // Bricks
        'bricks'    => ['brxe-', 'brx-', 'bricks-'],
    ];

    /** Class prefixes hosts add to builder output (Hostinger's AI site builder: hostinger-elementor-aos, hostinger-ai-card…). */
    public const HOST_PREFIXES = ['hostinger-'];

    private const REMOVE = ['script', 'style', 'noscript', 'link', 'template'];
    private const UNWRAP = ['div', 'section', 'article', 'span'];
    private const BLOCK = [
        'address', 'article', 'aside', 'blockquote', 'details', 'dialog', 'dd', 'div', 'dl', 'dt', 'fieldset',
        'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'iframe',
        'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul', 'video', 'audio',
    ];
    /** Wrapper layout properties a builder sets inline; meaningless without its CSS. */
    private const LAYOUT_PROPS = [
        'display', 'flex', 'flex-direction', 'flex-wrap', 'flex-grow', 'flex-shrink', 'flex-basis', 'order',
        'grid', 'grid-template-columns', 'grid-template-rows', 'grid-column', 'grid-row', 'gap', 'row-gap', 'column-gap',
        'align-items', 'align-content', 'align-self', 'justify-content', 'justify-items', 'justify-self',
        'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height',
    ];

    /**
     * @return array{html: string, stats: array<string, int>}
     */
    public static function clean(string $html, string $builder): array
    {
        $prefixes = array_merge(self::BUILDER_PREFIXES[strtolower($builder)] ?? [], self::HOST_PREFIXES);

        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // The XML declaration makes libxml read UTF-8; the wrapper gives a single root to walk.
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="caravan-builder-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->getElementById('caravan-builder-root') ?? self::firstElement($doc);
        if (! $root) {
            return ['html' => $html, 'stats' => []];
        }

        $stats = ['bytes_before' => strlen($html)] + self::count($root, 'before');
        $stats['removed'] = 0;
        $stats['unwrapped'] = 0;

        // 1. Elements that are never content.
        foreach (self::elements($root) as $el) {
            if (in_array($el->nodeName, self::REMOVE, true) && ! self::inForm($el)) {
                $el->parentNode->removeChild($el);
                $stats['removed']++;
            }
        }

        // 2–5. Decorative icons and builder attributes.
        foreach (self::elements($root) as $el) {
            if (! $el->parentNode || self::inForm($el) || $el->nodeName === 'form') {
                continue;
            }
            if (in_array($el->nodeName, ['svg', 'i'], true) && strtolower($el->getAttribute('aria-hidden')) === 'true') {
                $el->parentNode->removeChild($el);
                $stats['removed']++;
                continue;
            }
            if (self::inSvg($el)) {
                continue; // a visible inline SVG keeps its drawing attributes
            }
            foreach (iterator_to_array($el->attributes) as $attr) {
                $name = strtolower($attr->nodeName);
                if (str_starts_with($name, 'data-')) {
                    $el->removeAttribute($attr->nodeName);
                } elseif ($name === 'class') {
                    $keep = array_values(array_filter(preg_split('/\s+/', trim($attr->nodeValue)) ?: [], fn ($t) => $t !== '' && ! self::isBuilderClass($t, $prefixes)));
                    $keep ? $el->setAttribute('class', implode(' ', $keep)) : $el->removeAttribute('class');
                } elseif ($name === 'style' && self::isBuilderStyle($attr->nodeValue)) {
                    $el->removeAttribute('style');
                }
            }
        }

        // 6. Unwrap attribute-less wrappers, deepest first.
        foreach (array_reverse(self::elements($root)) as $el) {
            if ($el !== $root && $el->parentNode && in_array($el->nodeName, self::UNWRAP, true) && ! $el->hasAttributes() && ! self::inForm($el)) {
                while ($el->firstChild) {
                    $el->parentNode->insertBefore($el->firstChild, $el);
                }
                $el->parentNode->removeChild($el);
                $stats['unwrapped']++;
            }
        }

        // 7–8. Paragraphs for loose inline content; whitespace.
        self::mergeText($root);
        self::paragraphs($root);
        self::mergeText($root);
        self::whitespace($root);
        self::blockLines($root);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }
        $out = trim(preg_replace("/\n{2,}/", "\n", $out)) . "\n";

        $check = new \DOMDocument();
        libxml_use_internal_errors(true);
        $check->loadHTML('<?xml encoding="UTF-8"><div id="r">' . $out . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $stats += self::count($check->getElementById('r') ?? $check, 'after');
        $stats['bytes_after'] = strlen($out);

        return ['html' => $out, 'stats' => $stats];
    }

    /** Whether a token is one of the builder's own class names. */
    public static function isBuilderClass(string $token, array $prefixes): bool
    {
        foreach ($prefixes as $p) {
            $loose = str_ends_with($p, '-') || str_ends_with($p, '_');
            if ($loose ? str_starts_with($token, $p) : ($token === $p || str_starts_with($token, $p . '-'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when every declaration only uses CSS custom properties (var(--…), --x: …) or sets
     * wrapper layout: none of that works without the builder's or the theme's stylesheet.
     */
    public static function isBuilderStyle(string $style): bool
    {
        $decls = array_filter(array_map('trim', explode(';', $style)), fn ($d) => $d !== '');
        if (! $decls) {
            return true;
        }
        foreach ($decls as $d) {
            [$prop, $value] = array_map('trim', explode(':', $d, 2) + [1 => '']);
            $prop = strtolower($prop);
            if (str_starts_with($prop, '--') || str_contains($value, 'var(--') || in_array($prop, self::LAYOUT_PROPS, true)) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Whitespace-only text between blocks becomes a newline; between inline content, one space.
     * Untouched inside pre and textarea.
     */
    private static function whitespace(\DOMElement $root): void
    {
        $xpath = new \DOMXPath($root->ownerDocument);
        $texts = array_filter(iterator_to_array($xpath->query('.//text()', $root)), fn ($t) => ! self::inside($t, ['pre', 'textarea', 'script', 'style']));

        // Runs of whitespace render as one space: store them that way (no-break spaces stay).
        foreach ($texts as $text) {
            $text->nodeValue = preg_replace('/[ \t\n\r\f]+/', ' ', $text->nodeValue);
        }

        // Whitespace-only text: a newline beside a block, a space between inline content.
        foreach ($texts as $text) {
            if ($text->nodeValue !== ' ') {
                continue;
            }
            $before = self::sibling($text, 'previousSibling');
            $after = self::sibling($text, 'nextSibling');
            $parentBlock = $text->parentNode === $root || in_array($text->parentNode->nodeName, self::BLOCK, true);
            $isBlock = fn ($n) => $n instanceof \DOMElement && in_array($n->nodeName, self::BLOCK, true);
            if ($isBlock($before) || $isBlock($after) || (($before === null || $after === null) && $parentBlock && ($isBlock($before) || $isBlock($after) || $before === $after))) {
                $text->nodeValue = "\n";
            } elseif ($before === null || $after === null) {
                $text->nodeValue = ''; // at an edge: trimmed below
            }
        }

        // Edges: <p> Text </p> → <p>Text</p>; <a> Text </a> → <a>Text</a>, keeping one space
        // outside an inline element when the trimmed space separated it from a word.
        foreach (array_reverse(self::elements($root)) as $el) {
            if (in_array($el->nodeName, ['pre', 'textarea', 'script', 'style'], true) || self::inside($el, ['pre', 'textarea'])) {
                continue;
            }
            $inline = ! in_array($el->nodeName, self::BLOCK, true);
            $first = $el->firstChild;
            if ($first instanceof \DOMText && $first->nodeValue !== ltrim($first->nodeValue, ' ')) {
                $first->nodeValue = ltrim($first->nodeValue, ' ');
                $prev = $el->previousSibling;
                if ($inline && $prev instanceof \DOMText && $prev->nodeValue !== '' && ! preg_match('/\s$/', $prev->nodeValue)) {
                    $prev->nodeValue .= ' ';
                }
            }
            $last = $el->lastChild;
            if ($last instanceof \DOMText && $last->nodeValue !== rtrim($last->nodeValue, ' ')) {
                $last->nodeValue = rtrim($last->nodeValue, ' ');
                $next = $el->nextSibling;
                if ($inline && $next instanceof \DOMText && $next->nodeValue !== '' && ! preg_match('/^\s/', $next->nodeValue)) {
                    $next->nodeValue = ' ' . $next->nodeValue;
                }
            }
        }
    }

    /** One block per line in the stored HTML: a newline between adjacent blocks and before a container's end. */
    private static function blockLines(\DOMElement $root): void
    {
        $isBlock = fn ($n) => $n instanceof \DOMElement && in_array($n->nodeName, self::BLOCK, true);
        foreach (self::elements($root) as $el) {
            if (! $isBlock($el) || self::inside($el, ['pre', 'textarea', 'form', 'table'])) {
                continue;
            }
            if ($isBlock($el->previousSibling)) {
                $el->parentNode->insertBefore($el->ownerDocument->createTextNode("\n"), $el);
            }
            if ($el->nextSibling === null && $el->parentNode !== $root && $isBlock($el->parentNode)) {
                $el->parentNode->appendChild($el->ownerDocument->createTextNode("\n"));
            }
            if ($el->firstChild && $isBlock($el->firstChild)) {
                $el->insertBefore($el->ownerDocument->createTextNode("\n"), $el->firstChild);
            }
        }
    }

    /**
     * Join adjacent text nodes (DOMNode::normalize() would also drop empty attribute values,
     * turning alt="" into a bare alt).
     */
    private static function mergeText(\DOMNode $node): void
    {
        $child = $node->firstChild;
        while ($child) {
            $next = $child->nextSibling;
            if ($child instanceof \DOMText && ! ($child instanceof \DOMCdataSection) && $next instanceof \DOMText && ! ($next instanceof \DOMCdataSection)) {
                $child->nodeValue .= $next->nodeValue;
                $node->removeChild($next);
                continue;
            }
            if ($child->hasChildNodes()) {
                self::mergeText($child);
            }
            $child = $next;
        }
    }

    /**
     * In the root and in container elements (div, section, article…), runs of inline content
     * that sit next to blocks become a paragraph. Containers holding only inline content
     * (a <p>, <li>, <td>, a heading) are left alone.
     */
    private static function paragraphs(\DOMElement $root): void
    {
        $containers = array_merge([$root], array_filter(self::elements($root), fn ($el) => in_array($el->nodeName, ['div', 'section', 'article', 'main', 'header', 'footer', 'aside'], true) && ! self::inForm($el)));
        foreach ($containers as $box) {
            $hasBlock = false;
            foreach ($box->childNodes as $n) {
                $hasBlock = $hasBlock || ($n instanceof \DOMElement && in_array($n->nodeName, self::BLOCK, true));
            }
            if (! $hasBlock && $box !== $root) {
                continue;
            }
            $run = [];
            $flush = function () use (&$run, $box) {
                $meaningful = array_filter($run, fn ($n) => ! ($n instanceof \DOMText && trim($n->nodeValue) === '') && ! ($n instanceof \DOMComment));
                if ($meaningful) {
                    $p = $box->ownerDocument->createElement('p');
                    $box->insertBefore($p, $run[0]);
                    foreach ($run as $n) {
                        $p->appendChild($n);
                    }
                }
                $run = [];
            };
            foreach (iterator_to_array($box->childNodes) as $n) {
                if ($n instanceof \DOMElement && in_array($n->nodeName, self::BLOCK, true)) {
                    $flush();
                } else {
                    $run[] = $n;
                }
            }
            $flush();
        }
    }

    private static function sibling(\DOMNode $node, string $dir): ?\DOMNode
    {
        $n = $node->{$dir};
        while ($n && $n instanceof \DOMText && trim($n->nodeValue) === '') {
            $n = $n->{$dir};
        }

        return $n;
    }

    /** @return \DOMElement[] every element under $root, document order (a snapshot). */
    private static function elements(\DOMElement $root): array
    {
        return iterator_to_array($root->getElementsByTagName('*'), false);
    }

    private static function inForm(\DOMNode $node): bool
    {
        return self::inside($node, ['form']);
    }

    private static function inSvg(\DOMNode $node): bool
    {
        return $node->nodeName !== 'svg' && self::inside($node, ['svg']);
    }

    private static function inside(\DOMNode $node, array $names): bool
    {
        for ($p = $node->parentNode; $p; $p = $p->parentNode) {
            if (in_array($p->nodeName, $names, true)) {
                return true;
            }
        }

        return false;
    }

    private static function firstElement(\DOMDocument $doc): ?\DOMElement
    {
        foreach ($doc->childNodes as $n) {
            if ($n instanceof \DOMElement) {
                return $n;
            }
        }

        return null;
    }

    /** @return array<string, int> */
    private static function count(\DOMNode $root, string $when): array
    {
        $elements = 0;
        $attributes = 0;
        $divs = 0;
        foreach ($root->getElementsByTagName('*') as $el) {
            $elements++;
            $attributes += $el->attributes->length;
            $divs += $el->nodeName === 'div' ? 1 : 0;
        }

        return ["elements_{$when}" => $elements, "attributes_{$when}" => $attributes, "divs_{$when}" => $divs];
    }
}
