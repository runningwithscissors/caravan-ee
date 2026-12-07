<?php

namespace BisonDigital\Caravan\Import;

/**
 * A page builder's layout tree (bundle 1.3, content.layout: containers and widgets) → PageCraft
 * (ContentBox) sections that keep the page's shape: one section per top-level container, with
 * its background (colour, image) and padding, its content width, and rows of columns at the
 * widths the builder gave them. Widgets become the columns' content, as their own HTML.
 *
 * ContentBox rows hold columns side by side; a column holds content, not more rows. So:
 *   - a row container with two or more children becomes a row of columns;
 *   - a stacked container is looked through: its rows and widgets follow one another;
 *   - inside a column, nested rows are flattened into the column, in order.
 *
 * Markup is what PageCraft's editor saves (ee-pb pages): `is-section is-box is-section-auto` ›
 * `is-overlay` (background colour; an image in `is-overlay-bg`) › `is-container is-content-N v3`
 * › `row` › `column` (a set width as `width: N%; flex: 0 0 auto;`, as the editor's resizer writes).
 *
 * Pure apart from the callables: $html prepares a widget's HTML (cleaned, media and links pointed
 * at the import), $file maps a WordPress attachment ID to an EE file tag or null.
 */
final class PageCraftLayout
{
    /** ContentBox's content widths (is-content-N). */
    private const WIDTHS = [480, 640, 720, 760, 800, 900, 960, 980, 1050, 1100, 1200, 1300, 1400, 1440, 1540, 1600];
    private const DEFAULT_WIDTH = 1200;

    /** @var callable(string): string */
    private $html;
    /** @var callable(int): ?string */
    private $file;
    private array $stats = [];

    public function __construct(callable $html, callable $file)
    {
        $this->html = $html;
        $this->file = $file;
    }

    /**
     * @param array[] $nodes content.layout.nodes
     * @return array{html: string, sections: int, columns: int, backgrounds: int}
     */
    public function convert(array $nodes): array
    {
        $this->stats = ['columns' => 0, 'backgrounds' => 0];
        $sections = [];
        foreach ($nodes as $node) {
            $section = ($node['kind'] ?? '') === 'container' ? $this->section($node) : $this->plainSection($node);
            if ($section !== null) {
                $sections[] = $section;
            }
        }

        return ['html' => implode("\n", $sections), 'sections' => count($sections)] + $this->stats;
    }

    private function section(array $c): ?string
    {
        $rows = $this->rows($c);
        $rows = array_values(array_filter($rows, fn ($cols) => implode('', array_column($cols, 'html')) !== ''));
        if (! $rows) {
            return null;
        }
        $id = self::attrId($c['html_id'] ?? null) ?? self::firstId($c);
        $out = '<div class="is-section is-box is-section-auto"' . ($id !== null ? ' id="' . self::esc($id) . '"' : '') . ">\n";
        $out .= $this->overlay($c['background'] ?? null) . "\n";
        $pad = self::padding($c['padding'] ?? null);
        $out .= '<div class="is-container is-content-' . self::contentWidth($c) . ' v3"' . ($pad !== '' ? ' style="' . $pad . '"' : '') . ">\n";
        foreach ($rows as $cols) {
            $out .= $this->row($cols);
        }

        return $out . "</div>\n</div>";
    }

    /** A widget on its own at the top level: a one-column section. */
    private function plainSection(array $w): ?string
    {
        $html = $this->widget($w);
        if ($html === '') {
            return null;
        }

        return '<div class="is-section is-box is-section-auto">' . "\n<div class=\"is-overlay\"></div>\n"
            . '<div class="is-container is-content-' . self::DEFAULT_WIDTH . " v3\">\n" . $this->row([['width' => null, 'html' => $html]]) . "</div>\n</div>";
    }

    /**
     * A container's content as rows of columns.
     *
     * @return array<int, array<int, array{width: ?float, html: string}>>
     */
    private function rows(array $c): array
    {
        $children = (array) ($c['children'] ?? []);
        if (($c['direction'] ?? 'column') === 'row' && count($children) >= 2) {
            return [$this->columns($children)];
        }
        $rows = [];
        $pending = '';
        $flush = function () use (&$rows, &$pending) {
            if (trim($pending) !== '') {
                $rows[] = [['width' => null, 'html' => $pending]];
            }
            $pending = '';
        };
        foreach ($children as $child) {
            if (($child['kind'] ?? '') !== 'container') {
                $pending .= $this->widget($child);
                continue;
            }
            $flush();
            array_push($rows, ...$this->rows($child));
        }
        $flush();

        return $rows;
    }

    /**
     * Side-by-side children as columns: widths from the layout (shares of the row; missing ones
     * split what is left), content flattened.
     *
     * @return array<int, array{width: ?float, html: string}>
     */
    private function columns(array $children): array
    {
        $cols = [];
        foreach ($children as $child) {
            $cols[] = ['width' => self::percent($child['width'] ?? null), 'html' => $this->flat($child)];
        }
        $cols = array_values(array_filter($cols, fn ($col) => trim($col['html']) !== ''));
        $n = count($cols);
        if ($n < 2) {
            return $cols;
        }
        $known = array_sum(array_map(fn ($col) => $col['width'] ?? 0, $cols));
        $missing = count(array_filter($cols, fn ($col) => $col['width'] === null));
        if ($missing === $n) {
            return $cols; // equal shares: ContentBox's own default
        }
        $each = $missing ? max(0, 100 - $known) / $missing : 0;
        $total = 0;
        foreach ($cols as $i => $col) {
            $cols[$i]['width'] = $col['width'] ?? $each;
            $total += $cols[$i]['width'];
        }
        if ($total > 100.5 || $total < 50) {
            foreach ($cols as $i => $col) {
                $cols[$i]['width'] = $total > 0 ? $col['width'] * 100 / $total : 100 / $n;
            }
        }

        return $cols;
    }

    /** Everything inside a node as one column's HTML, in order. */
    private function flat(array $node): string
    {
        if (($node['kind'] ?? '') !== 'container') {
            return $this->widget($node);
        }
        $html = '';
        foreach ((array) ($node['children'] ?? []) as $child) {
            $html .= $this->flat($child);
        }

        return $html;
    }

    private function widget(array $w): string
    {
        $rendered = $w['rendered'] ?? null;
        if (! is_string($rendered) || trim($rendered) === '') {
            return '';
        }
        $html = trim(($this->html)($rendered));

        return $html !== '' ? $html . "\n" : '';
    }

    /** @param array<int, array{width: ?float, html: string}> $cols */
    private function row(array $cols): string
    {
        $out = "<div class=\"row\">\n";
        foreach ($cols as $col) {
            $this->stats['columns'] += count($cols) > 1 ? 1 : 0;
            $style = $col['width'] !== null && count($cols) > 1 ? ' style="width: ' . round($col['width'], 4) . '%; flex: 0 0 auto;"' : '';
            $out .= '<div class="column"' . $style . ">\n" . trim($col['html']) . "\n</div>\n";
        }

        return $out . "</div>\n";
    }

    private function overlay(?array $bg): string
    {
        if (! $bg) {
            return '<div class="is-overlay"></div>';
        }
        $color = isset($bg['color']) && self::cssColor((string) $bg['color']) ? (string) $bg['color'] : null;
        $url = null;
        if (! empty($bg['image'])) {
            $url = ($this->file)((int) $bg['image']);
        }
        if ($url === null && ! empty($bg['image_url']) && preg_match('#^https?://#i', (string) $bg['image_url'])) {
            $url = (string) $bg['image_url'];
        }
        if ($color === null && $url === null) {
            return '<div class="is-overlay"></div>';
        }
        $this->stats['backgrounds']++;
        $out = '<div class="is-overlay"' . ($color !== null ? ' style="background-color: ' . $color . ';"' : '') . '>';
        if ($url !== null) {
            $style = 'background-image: url(&quot;' . self::esc($url) . '&quot;);';
            foreach (['position' => 'background-position', 'size' => 'background-size'] as $k => $prop) {
                if (! empty($bg[$k]) && preg_match('/^[a-z0-9 %.\-]+$/i', (string) $bg[$k])) {
                    $style .= ' ' . $prop . ': ' . $bg[$k] . ';';
                }
            }
            $out .= '<div class="is-overlay-bg" style="' . $style . '"></div>';
        }

        return $out . '</div>';
    }

    /**
     * The section's content width: the first boxed container on the way in (a full-width
     * section usually holds a boxed one), at the nearest ContentBox width.
     */
    private static function contentWidth(array $c): int
    {
        for ($node = $c; is_array($node); $node = self::onlyContainer($node)) {
            if (($node['boxed'] ?? null) === true) {
                $w = $node['max_width'] ?? null;
                $px = is_array($w) && ($w['unit'] ?? '') === 'px' && is_numeric($w['size'] ?? null) ? (float) $w['size'] : (float) self::DEFAULT_WIDTH;
                $best = self::DEFAULT_WIDTH;
                foreach (self::WIDTHS as $cand) {
                    if (abs($cand - $px) < abs($best - $px)) {
                        $best = $cand;
                    }
                }

                return $best;
            }
        }

        return self::DEFAULT_WIDTH;
    }

    private static function onlyContainer(array $node): ?array
    {
        $children = (array) ($node['children'] ?? []);

        return count($children) === 1 && ($children[0]['kind'] ?? '') === 'container' ? $children[0] : null;
    }

    /** An id for the section: the container's own, else one set on a wrapper inside it. */
    private static function firstId(array $c): ?string
    {
        for ($node = self::onlyContainer($c); $node !== null; $node = self::onlyContainer($node)) {
            if (($id = self::attrId($node['html_id'] ?? null)) !== null) {
                return $id;
            }
        }

        return null;
    }

    /** A column width as a share of its row (%), from `%` or a `calc()` that starts with one. */
    private static function percent($w): ?float
    {
        if (! is_array($w)) {
            return null;
        }
        $size = $w['size'] ?? null;
        if (($w['unit'] ?? '') === '%' && is_numeric($size)) {
            return max(1.0, min(100.0, (float) $size));
        }
        if (is_string($size) && preg_match('/(\d+(?:\.\d+)?)%/', $size, $m)) {
            return max(1.0, min(100.0, (float) $m[1]));
        }

        return null;
    }

    private static function padding(?array $p): string
    {
        if (! $p || ! preg_match('/^(px|em|rem|%|vh|vw)$/', (string) ($p['unit'] ?? ''))) {
            return '';
        }
        $v = [];
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $n = (float) ($p[$side] ?? 0);
            $v[] = ($n == 0 ? '0' : rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.') . $p['unit']);
        }

        return 'padding: ' . implode(' ', $v) . ';';
    }

    private static function cssColor(string $c): bool
    {
        return (bool) preg_match('/^(#[0-9a-f]{3,8}|rgba?\([\d\s.,%]+\)|hsla?\([\d\s.,%deg]+\))$/i', trim($c));
    }

    private static function attrId($id): ?string
    {
        return is_string($id) && preg_match('/^[A-Za-z][\w:.-]*$/', $id) ? $id : null;
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
