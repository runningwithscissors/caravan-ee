<?php

namespace BisonDigital\Caravan\Import;

/**
 * Keeps memory flat across thousands of records.
 */
final class Runtime
{
    /**
     * Before an import or undo run. PCRE2's JIT (10.42, the library in current PHP builds)
     * crashes on 64-bit ARM: PHP segfaulted (exit 139) partway through imports on Apple
     * Silicon (DDEV), inside JIT-compiled regex code, depending only on memory layout (adding
     * an unrelated environment variable was enough). Without the JIT every run completed.
     * Regexes are a small part of an import, so the interpreter's speed is fine. Patterns
     * compile on first use, so this covers everything the run itself compiles.
     */
    public static function prepare(): void
    {
        if (function_exists('ini_set') && in_array(strtolower(php_uname('m')), ['aarch64', 'arm64'], true)) {
            ini_set('pcre.jit', '0');
        }
    }

    public static function betweenBatches(Context $ctx): void
    {
        if (isset(ee()->session) && method_exists(ee()->session, 'set_cache')) {
            ee()->session->cache = [];
        }
        gc_collect_cycles();
    }
}
