<?php

namespace BisonDigital\Corral\Import;

/**
 * Keeps memory flat across thousands of records.
 */
final class Runtime
{
    public static function betweenBatches(Context $ctx): void
    {
        ee()->db->queries = [];
        if (isset(ee()->session) && method_exists(ee()->session, 'set_cache')) {
            ee()->session->cache = [];
        }
        gc_collect_cycles();
    }
}
