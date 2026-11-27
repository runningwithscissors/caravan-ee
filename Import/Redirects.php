<?php

namespace BisonDigital\Caravan\Import;

/**
 * Caravan's own redirects (exp_caravan_redirects): path normalization shared by the importer,
 * the route extension and the exports, so a stored path and a requested path always compare
 * the same way.
 */
final class Redirects
{
    public static function table(): string
    {
        return CARAVAN_TABLE_PREFIX . 'redirects';
    }

    /**
     * Normalized path (+ query): decoded, one leading slash, no trailing slash (except "/"),
     * no duplicate slashes, no fragment. Host and scheme are dropped. Case is kept.
     */
    public static function normalize(string $url): string
    {
        $parts = parse_url(trim($url));
        $path = rawurldecode((string) ($parts['path'] ?? '/'));
        $path = '/' . trim(preg_replace('#/+#', '/', $path), '/');
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';

        return $path . $query;
    }

    public static function hash(int $siteId, string $normalized): string
    {
        return sha1($siteId . '|' . $normalized);
    }

    /** Whether the table exists (sites upgraded from 0.1.0 before running the updater). */
    public static function available(): bool
    {
        return ee()->db->table_exists(self::table());
    }
}
