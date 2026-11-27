<?php

namespace BisonDigital\Caravan\Import;

/**
 * nginx and Apache equivalents of redirect rows, so a site can move them into its server
 * configuration and uninstall Caravan. Shared by the import report and the CP Redirects page.
 */
final class RedirectExport
{
    /** @param array[] $rows old_path, new_url, status */
    public static function nginx(array $rows, string $label): string
    {
        $out = "# {$label}. Include inside the server block.\n";
        foreach (self::byPath($rows) as $p => $variants) {
            $re = '^' . preg_quote($p, '#') . ($p === '/' ? '' : '/?') . '$';
            $out .= 'location ~ "' . str_replace('"', '\\"', $re) . "\" {\n";
            foreach ($variants as $q => $r) {
                if ($q !== '') {
                    $out .= '    if ($args = "' . str_replace('"', '\\"', $q) . '") { return ' . (int) $r['status'] . ' ' . $r['new_url'] . "; }\n";
                }
            }
            if (isset($variants[''])) {
                $out .= '    return ' . (int) $variants['']['status'] . ' ' . $variants['']['new_url'] . ";\n";
            }
            $out .= "}\n";
        }

        return $out;
    }

    /** @param array[] $rows old_path, new_url, status */
    public static function apache(array $rows, string $label): string
    {
        $out = "# {$label}. Place before ExpressionEngine's rules.\n<IfModule mod_rewrite.c>\nRewriteEngine On\n";
        foreach (self::byPath($rows) as $p => $variants) {
            $re = '^' . preg_quote(ltrim($p, '/'), '#') . ($p === '/' ? '' : '/?') . '$';
            foreach ($variants as $q => $r) {
                if ($q !== '') {
                    $out .= 'RewriteCond %{QUERY_STRING} ^' . preg_quote($q, '#') . "$\n";
                }
                $out .= 'RewriteRule "' . $re . '" "' . $r['new_url'] . (str_contains($r['new_url'], '?') ? '' : '?') . '" [R=' . (int) $r['status'] . ",L,NE]\n";
            }
        }

        return $out . "</IfModule>\n";
    }

    public static function csv(array $rows): string
    {
        $fh = fopen('php://temp', 'w+');
        fputcsv($fh, ['old_path', 'new_url', 'status', 'hits', 'source_site', 'entry_id'], ",", "\"", "");
        foreach ($rows as $r) {
            fputcsv($fh, [$r['old_path'], $r['new_url'], $r['status'], $r['hits'] ?? 0, $r['source_site'] ?? '', $r['entry_id'] ?? ''], ",", "\"", "");
        }
        rewind($fh);

        return (string) stream_get_contents($fh);
    }

    /** Group rows by path; query-string variants first, so they win over the plain path. */
    private static function byPath(array $rows): array
    {
        $by = [];
        foreach ($rows as $r) {
            [$p, $q] = array_pad(explode('?', $r['old_path'], 2), 2, '');
            $by[$p][$q] = $r;
        }
        foreach ($by as &$variants) {
            uksort($variants, fn ($a, $b) => ($a === '') <=> ($b === ''));
        }

        return $by;
    }
}
