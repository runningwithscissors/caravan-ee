<?php

namespace BisonDigital\Caravan\Import;

/**
 * Whether MetaCraft (Bison Digital's SEO add-on) is installed, so SEO values and entry URLs
 * can go through it. Caravan only ever uses MetaCraft's own services.
 */
final class MetaCraft
{
    private static ?bool $installed = null;

    public static function installed(): bool
    {
        if (self::$installed === null) {
            self::$installed = ee()->db->where('module_name', 'Metacraft')->or_where('module_name', 'MetaCraft')->count_all_results('modules') > 0
                && ee()->db->table_exists('metacraft_entries');
        }

        return self::$installed;
    }
}
