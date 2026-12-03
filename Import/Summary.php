<?php

namespace BisonDigital\Caravan\Import;

/**
 * Phase counts (Report::counts) as sentences for people: the run screen, the CLI and the dry
 * run all use this, so they read the same. A count this class does not know still appears
 * ("{n} {what}"), so nothing is ever dropped.
 */
final class Summary
{
    private const LABELS = [
        'structure'  => 'Set-up',
        'members'    => 'Members',
        'categories' => 'Categories',
        'media'      => 'Files',
        'entries'    => 'Entries',
        'content'    => 'Content',
        'templates'  => 'Templates',
        'references' => 'References',
        'comments'   => 'Comments',
        'menus'      => 'Menus',
        'seo'        => 'SEO',
        'redirects'  => 'Redirects',
    ];

    /** @return string[] one "Label: sentence." per phase */
    public static function lines(array $counts): array
    {
        $out = [];
        foreach ($counts as $phase => $c) {
            if ($c) {
                $out[] = self::label((string) $phase) . ': ' . self::sentence((array) $c) . '.';
            }
        }

        return $out;
    }

    public static function label(string $phase): string
    {
        return self::LABELS[$phase] ?? ucfirst(str_replace('_', ' ', $phase));
    }

    private const PHASES = [
        'structure'         => 'Set-up: channels, fields and statuses',
        'category_parents'  => 'Category parents',
        'category_images'   => 'Category images',
        'starter_templates' => 'Starter templates',
        'structure_tree'    => 'Structure page tree',
        'menu_snippets'     => 'Menu snippets',
        'redirects_terms'   => 'Category archive redirects',
        'redirects_media'   => 'Attachment page redirects',
        'redirects_plugin'  => 'Redirects from the old site',
        'references'        => 'Links and relationships',
        'report'            => 'Report',
    ];

    /** A job phase for people: "entries:post" → "Entries · post". */
    public static function phaseLabel(string $phase): string
    {
        [$base, $type] = array_pad(explode(':', $phase, 2), 2, null);
        $label = self::PHASES[$base] ?? self::label($base);

        return $type !== null && $type !== '' ? $label . ' · ' . $type : $label;
    }

    /** One phase's counts as a sentence (without the label or the full stop). */
    public static function sentence(array $counts): string
    {
        $parts = [];
        $byVerb = [];
        // "created page" / "updated post" / "would import project": "17 pages and 3 projects created".
        foreach ($counts as $what => $n) {
            if (preg_match('/^(created|updated|skipped|would import|entries resolved) ([a-z][a-z0-9_-]*)$/', (string) $what, $m)) {
                $byVerb[$m[1]][] = self::plural((int) $n, $m[2]);
                unset($counts[$what]);
            }
        }
        foreach ($byVerb as $verb => $items) {
            $list = self::join($items);
            $parts[] = match ($verb) {
                'would import'     => 'would import ' . $list,
                'entries resolved' => 'links and relationships resolved in ' . $list,
                default            => $list . ' ' . $verb,
            };
        }
        // Page-builder sizes read better next to the entries count.
        if (isset($counts['page-builder entries cleaned'])) {
            $extra = [];
            if (isset($counts['page-builder bytes before cleaning'], $counts['page-builder bytes after cleaning'])) {
                $extra[] = self::kb((int) $counts['page-builder bytes before cleaning']) . ' → ' . self::kb((int) $counts['page-builder bytes after cleaning']);
            }
            if (isset($counts['page-builder wrappers unwrapped'])) {
                $extra[] = number_format((int) $counts['page-builder wrappers unwrapped']) . ' wrappers removed';
            }
            $parts[] = number_format((int) $counts['page-builder entries cleaned']) . ' page-builder entries cleaned' . ($extra ? ' (' . implode(', ', $extra) . ')' : '');
            unset($counts['page-builder entries cleaned'], $counts['page-builder bytes before cleaning'], $counts['page-builder bytes after cleaning'], $counts['page-builder wrappers unwrapped']);
        }
        foreach ($counts as $what => $n) {
            $what = (string) $what;
            $parts[] = str_starts_with($what, 'would ') ? $what . ' ' . number_format((int) $n) : number_format((int) $n) . ' ' . ((int) $n === 1 ? self::singular($what) : $what);
        }

        return self::join($parts);
    }

    private static function plural(int $n, string $noun): string
    {
        $noun = str_replace(['_', '-'], ' ', $noun);
        if ($n !== 1 && ! str_ends_with($noun, 's')) {
            $noun = preg_match('/[^aeiou]y$/', $noun) ? substr($noun, 0, -1) . 'ies' : $noun . 's';
        }

        return number_format($n) . ' ' . $noun;
    }

    /** "1 statuses created" → "1 status created": the first plural among the first two words. */
    private static function singular(string $what): string
    {
        $words = explode(' ', $what);
        foreach (array_slice($words, 0, 2, true) as $i => $w) {
            if (preg_match('/^[a-z]{3,}s$/', $w) && ! str_ends_with($w, 'ss')) {
                $words[$i] = preg_match('/ies$/', $w) ? substr($w, 0, -3) . 'y' : (preg_match('/(ss|us)es$/', $w) ? substr($w, 0, -2) : substr($w, 0, -1));
                break;
            }
        }

        return implode(' ', $words);
    }

    private static function join(array $items): string
    {
        if (count($items) < 2) {
            return (string) ($items[0] ?? '');
        }
        $last = array_pop($items);

        return implode(', ', $items) . ' and ' . $last;
    }

    private static function kb(int $bytes): string
    {
        return number_format($bytes / 1024, 1) . ' KB';
    }

    /** Report notes for one line each: "unresolved references: author (3), featured image (2)". */
    public static function notes(array $notes, int $examples = 4): array
    {
        $out = [];
        foreach ($notes as $topic => $items) {
            arsort($items);
            $shown = [];
            foreach (array_slice($items, 0, $examples, true) as $k => $n) {
                $shown[] = $k . ($n > 1 ? " ({$n})" : '');
            }
            $out[] = ucfirst((string) $topic) . ': ' . implode('; ', $shown) . (count($items) > $examples ? sprintf('; and %d more', count($items) - $examples) : '') . '.';
        }

        return $out;
    }
}
