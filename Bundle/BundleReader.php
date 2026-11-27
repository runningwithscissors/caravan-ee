<?php

namespace BisonDigital\Caravan\Bundle;

/**
 * Opens a Caravan bundle (.zip or extracted directory), verifies it, and hands out its
 * documents and NDJSON cursors.
 *
 * Verification is total and happens before anything else reads the bundle:
 * - manifest.json parses, `format` is "caravan" and the major version is 1 (any 1.x is
 *   accepted, per FORMAT.md §3: unknown keys are ignored, never rejected);
 * - every file in `manifest.files` exists and matches its sha256;
 * - no file is present that the manifest does not list.
 *
 * Zips are extracted under system/user/cache/caravan/bundles/{hash}/, keyed by the zip's own
 * sha256 so plan and import reuse one extraction. The bundle is read-only input: nothing
 * here ever writes into the extracted directory after extraction.
 */
class BundleReader
{
    public const FORMAT = 'caravan';
    public const SUPPORTED_MAJOR = 1;

    private string $source;
    private string $dir;
    private array $manifest = [];
    private ?array $schema = null;

    private function __construct(string $source, string $dir)
    {
        $this->source = $source;
        $this->dir = rtrim($dir, '/');
    }

    /**
     * Open and verify. Throws BundleInvalid listing every problem.
     */
    public static function open(string $path): self
    {
        $real = realpath($path);
        if ($real === false) {
            throw new BundleInvalid(["{$path} does not exist"]);
        }

        if (is_dir($real)) {
            $reader = new self($real, $real);
        } elseif (is_file($real) && strtolower(pathinfo($real, PATHINFO_EXTENSION)) === 'zip') {
            $reader = new self($real, self::extract($real));
        } else {
            throw new BundleInvalid(["{$path} is neither a .zip nor a directory"]);
        }

        $reader->verify();

        return $reader;
    }

    /** The path given (zip or directory). */
    public function source(): string
    {
        return $this->source;
    }

    /** The directory holding the bundle files. */
    public function dir(): string
    {
        return $this->dir;
    }

    public function manifest(): array
    {
        return $this->manifest;
    }

    /** The source site's identity for the identity map: manifest.site.home. */
    public function sourceSite(): string
    {
        return rtrim((string) ($this->manifest['site']['home'] ?? $this->manifest['site']['url'] ?? ''), '/');
    }

    public function schema(): array
    {
        if ($this->schema === null) {
            $this->schema = $this->readJson('schema.json');
        }

        return $this->schema;
    }

    /** Post types that have an entries file, in manifest order. */
    public function contentTypes(): array
    {
        return array_keys((array) ($this->manifest['counts']['content'] ?? []));
    }

    public function count(string $what, ?string $type = null): int
    {
        $counts = $this->manifest['counts'] ?? [];

        return (int) ($type === null ? ($counts[$what] ?? 0) : ($counts['content'][$type] ?? 0));
    }

    /**
     * A cursor over one NDJSON file, starting at a committed byte offset.
     */
    public function cursor(string $relative, int $offset = 0): NdjsonCursor
    {
        return new NdjsonCursor($this->dir . '/' . $relative, $offset);
    }

    public function hasFile(string $relative): bool
    {
        return is_file($this->dir . '/' . $relative);
    }

    private function readJson(string $relative): array
    {
        $raw = @file_get_contents($this->dir . '/' . $relative);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($data)) {
            throw new BundleInvalid(["{$relative} is missing or not valid JSON"]);
        }

        return $data;
    }

    private function verify(): void
    {
        $this->manifest = $this->readJson('manifest.json');
        $problems = [];

        $format = $this->manifest['format'] ?? null;
        $version = (string) ($this->manifest['format_version'] ?? '');
        if ($format !== self::FORMAT) {
            $problems[] = sprintf('manifest format is %s, expected "%s"', json_encode($format), self::FORMAT);
        }
        if (! preg_match('/^(\d+)\.(\d+)$/', $version, $m)) {
            $problems[] = sprintf('manifest format_version %s is not MAJOR.MINOR', json_encode($version));
        } elseif ((int) $m[1] !== self::SUPPORTED_MAJOR) {
            $problems[] = sprintf(
                'format_version %s is not supported: this version of %s reads %d.x bundles only',
                $version,
                CARAVAN_NAME,
                self::SUPPORTED_MAJOR
            );
        }
        if ($problems) {
            throw new BundleInvalid($problems); // Don't check files of a bundle we can't read anyway.
        }

        $listed = (array) ($this->manifest['files'] ?? []);
        if (! $listed) {
            $problems[] = 'manifest.files is empty';
        }
        foreach ($listed as $relative => $sum) {
            $path = $this->dir . '/' . $relative;
            if (str_contains($relative, '..') || ! is_file($path)) {
                $problems[] = "{$relative} is listed in the manifest but missing";
                continue;
            }
            if ('sha256:' . hash_file('sha256', $path) !== $sum) {
                $problems[] = "{$relative} does not match its checksum (changed or corrupted)";
            }
        }

        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            $relative = ltrim(substr($item->getPathname(), strlen($this->dir)), '/');
            if ($relative !== 'manifest.json' && ! array_key_exists($relative, $listed)) {
                $problems[] = "{$relative} is in the bundle but not listed in the manifest";
            }
        }

        foreach ($this->contentTypes() as $type) {
            if (! array_key_exists("content/{$type}.ndjson", $listed)) {
                $problems[] = "manifest counts post type {$type} but content/{$type}.ndjson is not listed";
            }
        }

        if ($problems) {
            throw new BundleInvalid($problems);
        }
    }

    /**
     * Extract a zip once, keyed by its checksum. A half-finished extraction (killed
     * process) is detected by the missing marker and redone.
     */
    private static function extract(string $zip): string
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new BundleInvalid(['the PHP zip extension is required to read a .zip bundle; extract it and pass the directory instead']);
        }

        $base = self::cacheDir() . '/bundles';
        $dir = $base . '/' . substr(hash_file('sha256', $zip), 0, 24);
        $marker = $dir . '.extracted';

        if (is_dir($dir) && is_file($marker)) {
            return $dir;
        }

        self::rmdir($dir);
        if (! is_dir($base) && ! mkdir($base, 0775, true) && ! is_dir($base)) {
            throw new BundleInvalid(["cannot create {$base}"]);
        }
        self::guard(self::cacheDir());
        self::guard($base);

        $archive = new \ZipArchive();
        if ($archive->open($zip) !== true) {
            throw new BundleInvalid(["{$zip} is not a readable zip"]);
        }
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $name = (string) $archive->getNameIndex($i);
            if (str_contains($name, '..') || str_starts_with($name, '/')) {
                $archive->close();
                throw new BundleInvalid(["refusing unsafe path in zip: {$name}"]);
            }
        }
        if (! $archive->extractTo($dir)) {
            $archive->close();
            throw new BundleInvalid(["could not extract {$zip}"]);
        }
        $archive->close();
        touch($marker);

        return $dir;
    }

    /** Caravan's working directory: system/user/cache/caravan (not web-served). */
    public static function cacheDir(): string
    {
        return rtrim(PATH_CACHE, '/') . '/' . CARAVAN_SLUG;
    }

    /**
     * Keep a Caravan directory out of web reach where the server honours it: an empty
     * index.html (no listing) and a deny-all .htaccess (Apache). nginx ignores .htaccess:
     * there, /system must be denied in the server config (ExpressionEngine's own advice),
     * and Caravan's job and bundle directory names are random so they cannot be guessed.
     */
    public static function guard(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        if (! file_exists($dir . '/index.html')) {
            file_put_contents($dir . '/index.html', '');
        }
        if (! file_exists($dir . '/.htaccess')) {
            file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n");
        }
    }

    public static function rmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
