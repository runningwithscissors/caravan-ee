<?php

namespace BisonDigital\Caravan\ControlPanel;

use BisonDigital\Caravan\Bundle\BundleReader;

/**
 * Where the control panel may read bundles and media from. Server paths must resolve
 * (realpath) under an allowed root, so the import screen can never become a way to read
 * arbitrary files, even for Super Admins.
 *
 * Default roots: the EE site root (base_path) and Caravan's cache directory. Override in
 * config.php: $config['caravan_import_paths'] = ['/srv/imports', '/var/www/html'];
 */
final class Sources
{
    /** @return string[] */
    public static function roots(): array
    {
        $configured = ee()->config->item('caravan_import_paths');
        $roots = is_array($configured) && $configured ? $configured : [ee()->config->item('base_path') ?: FCPATH, BundleReader::cacheDir()];
        $out = [];
        foreach ($roots as $root) {
            $real = realpath((string) $root);
            if ($real !== false) {
                $out[] = rtrim($real, '/');
            }
        }

        return array_values(array_unique($out));
    }

    /** The resolved path when it exists and sits under an allowed root, else null. */
    public static function allowed(string $path): ?string
    {
        $real = realpath(trim($path));
        if ($real === false) {
            return null;
        }
        foreach (self::roots() as $root) {
            if ($real === $root || str_starts_with($real, $root . '/')) {
                return $real;
            }
        }

        return null;
    }

    /**
     * Store an uploaded bundle (.zip) under the cache directory and return its path.
     *
     * @throws \RuntimeException
     */
    public static function storeUpload(array $file): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ! is_uploaded_file((string) $file['tmp_name'])) {
            throw new \RuntimeException(lang('caravan_upload_failed') . ' (' . (int) ($file['error'] ?? -1) . ')');
        }
        if (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'zip') {
            throw new \RuntimeException(lang('caravan_upload_not_zip'));
        }
        $dir = BundleReader::cacheDir() . '/uploads/' . bin2hex(random_bytes(8));
        if (! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Cannot create {$dir}");
        }
        BundleReader::guard(BundleReader::cacheDir() . '/uploads');
        BundleReader::guard($dir);
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', basename((string) $file['name']));
        $target = $dir . '/' . $name;
        if (! move_uploaded_file((string) $file['tmp_name'], $target)) {
            throw new \RuntimeException(lang('caravan_upload_failed'));
        }

        return $target;
    }

    /** The smaller of upload_max_filesize and post_max_size, for the form. */
    public static function uploadLimit(): string
    {
        $bytes = static function (string $v): int {
            $n = (int) $v;
            $u = strtolower(substr(trim($v), -1));

            return $n * ($u === 'g' ? 1 << 30 : ($u === 'm' ? 1 << 20 : ($u === 'k' ? 1 << 10 : 1)));
        };
        $limit = min($bytes((string) ini_get('upload_max_filesize')), $bytes((string) ini_get('post_max_size')));

        return round($limit / 1048576) . ' MB';
    }
}
