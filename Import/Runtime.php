<?php

namespace BisonDigital\Caravan\Import;

/**
 * Keeps memory flat across thousands of records.
 */
final class Runtime
{
    public static function betweenBatches(Context $ctx): void
    {
        if (isset(ee()->session) && method_exists(ee()->session, 'set_cache')) {
            ee()->session->cache = [];
        }
        gc_collect_cycles();
    }
}
