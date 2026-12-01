<?php

namespace BisonDigital\Caravan\Import;

/**
 * WordPress slugs as EE URL titles.
 *
 * WordPress allows any letters in a slug (/日本語/, /επίπεδο-2/). EE does not: its template routes
 * match only A-Z, a-z, 0-9, _ and -, its category and entry rules refuse anything else, and
 * Structure strips it from a page's URL (so a Japanese slug becomes nothing, and the entry takes
 * its parent's address). Accented letters are spelled out with EE's own table (été → ete); a slug
 * in a script the table lacks (Greek, Cyrillic, Japanese…) becomes "{what}-{WordPress ID}".
 *
 * Plain ASCII slugs, nearly all of them, come back unchanged.
 */
final class Slug
{
    /** @param string $fallback Used when nothing readable is left: "post-123". */
    public static function ascii(string $slug, string $fallback): string
    {
        $slug = rawurldecode($slug);
        if (! preg_match('/[^\x00-\x7F]/', $slug)) {
            return $slug;
        }
        // urlSlug() spells out accents but keeps emoji, which Structure would strip.
        $ascii = (string) ee('Format')->make('Text', $slug)->urlSlug(['separator' => '-']);
        $ascii = trim(preg_replace(['/[^a-z0-9_-]+/i', '/-{2,}/'], ['', '-'], $ascii), '-_');

        // Letters that are gone must not leave a bare number ("日本-2024" → "2024"): EE reads a
        // number as an entry ID or page offset.
        return preg_match('/[a-z]/i', $ascii) ? $ascii : $fallback;
    }

    /**
     * An entry's URL title. Channels at /{url_title} keep the slug as it is, so the WordPress
     * address still works: EE shows those through the index template, not a route or Structure.
     */
    public static function entry(string $slug, string $type, int $wpId, bool $keep = false): string
    {
        return $keep ? rawurldecode($slug) : self::ascii($slug, preg_replace('/[^a-z0-9_-]+/', '-', strtolower($type)) . '-' . $wpId);
    }
}
