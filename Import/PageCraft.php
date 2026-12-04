<?php

namespace BisonDigital\Caravan\Import;

/**
 * Bison Digital's PageCraft fieldtype, when it is installed: WordPress page-builder entries
 * (Elementor, Divi, Beaver Builder…) get their layout in a PageCraft field ({channel}_layout,
 * content.builder_layout "pagecraft"), as native PageCraft sections an editor can change in the
 * page builder. Optional, as Mason, MetaCraft and Structure are; nothing here runs without it.
 *
 * Caravan writes PageCraft's documented storage directly (JSON {html, mainCss, sectionCss}),
 * which PageCraft accepts from code ("a programmatic write" in its save()). It never calls
 * PageCraft's code.
 */
final class PageCraft
{
    private static ?bool $installed = null;

    public static function installed(): bool
    {
        if (self::$installed === null) {
            self::$installed = ee()->db->where('module_name', 'Page_craft')->count_all_results('modules') > 0
                && ee()->db->where('name', 'page_craft')->count_all_results('fieldtypes') > 0;
        }

        return self::$installed;
    }

    /** The stored field value for section HTML. */
    public static function value(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        return json_encode(['html' => $html, 'mainCss' => '', 'sectionCss' => ''], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Apply $fn to the HTML in a stored value (links in the references pass).
     *
     * @param callable(string): string $fn
     */
    public static function mapHtml(string $stored, callable $fn): string
    {
        $data = $stored !== '' ? json_decode($stored, true) : null;
        if (! is_array($data) || ! is_string($data['html'] ?? null)) {
            return $stored;
        }
        $html = $fn($data['html']);
        if ($html === $data['html']) {
            return $stored;
        }
        $data['html'] = $html;

        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
