<?php

namespace BisonDigital\Caravan\Import;

use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Plan\Plan;

/**
 * Content type archives (WordPress's has_archive: /event/ lists the events).
 *
 * A channel at /{prefix}/{url_title} already has its list at /{prefix} (StarterTemplates), so
 * that is its archive. Any other (hierarchical types live in Structure) gets a list of its own at
 * the WordPress address: has_archive when it is a name, else the type's rewrite slug, after the
 * permalink structure's front ("/blog/…") when the type's entries have it too.
 */
final class TypeArchives
{
    /**
     * @param array<string, array> $routed StarterTemplates' channels by prefix
     * @return array<string, array{type: string, old: string, new: string, template: string, own: bool}> by post type; paths without slashes at the ends
     */
    public static function planned(Plan $plan, BundleReader $bundle, array $routed): array
    {
        $prefixes = [];
        foreach ($routed as $prefix => $c) {
            $prefixes[$c['post_type']] = (string) $prefix;
        }
        $structure = (string) ($bundle->manifest()['site']['permalink_structure'] ?? '');
        $front = $structure === '' ? '' : trim((string) strtok($structure, '%'), '/');
        $out = [];
        $taken = array_map('strval', array_keys($routed));
        foreach ((array) ($bundle->schema()['post_types'] ?? []) as $pt) {
            $type = (string) $pt['name'];
            if (empty($pt['has_archive']) || (isset($pt['public']) && ! $pt['public']) || $plan->channel($type) === null) {
                continue;
            }
            $slug = trim((string) ($pt['rewrite_slug'] ?? ''), '/') ?: $type;
            $old = is_string($pt['has_archive']) ? trim($pt['has_archive'], '/') : $slug;
            $entryBase = $slug;
            if ($front !== '' && self::hasFront($bundle, $type, $front . '/' . $slug)) {
                $old = $front . '/' . $old;
                $entryBase = $front . '/' . $slug;
            }
            // Format 1.2: the address WordPress actually lists them at. A plugin can move it
            // (The Events Calendar lists /event/… entries at /events/).
            if (is_string($pt['archive_link'] ?? null) && ($path = self::sitePath($bundle, $pt['archive_link'])) !== null) {
                $old = $path;
            }
            $old = strtolower($old);
            $entryBase = strtolower($entryBase);
            if (! preg_match('#^[a-z0-9_-]+(/[a-z0-9_-]+)*$#', $old)) {
                continue;
            }
            // Its own list too when WordPress lists the entries away from their own prefix: the
            // channel's list at /event stays, and /events keeps working without a redirect.
            $own = ! isset($prefixes[$type]) || ($old !== $entryBase && $old !== $prefixes[$type]);
            if ($own) {
                if (in_array($old, $taken, true)) {
                    continue; // another channel's list is there
                }
                $taken[] = $old;
            }
            $out[$type] = [
                'type'     => $type,
                'old'      => $old,
                'new'      => $own ? $old : $prefixes[$type],
                'template' => $own ? 'list_' . trim(preg_replace('/[^a-z0-9_-]+/', '_', $old), '_') : StarterTemplates::routedName($prefixes[$type]),
                'own'      => $own,
            ];
        }

        return $out;
    }

    /** WordPress archive path → its path here, for the archives that have a template. @return array<string, string> */
    public static function paths(Context $ctx): array
    {
        if (! StarterTemplates::enabled($ctx->plan)) {
            return [];
        }
        $out = [];
        foreach (StarterTemplates::layout($ctx->plan, $ctx->bundle)['type_archives'] as $a) {
            if (StarterTemplates::templateId($ctx, $a['template'])) {
                $out['/' . $a['old']] = '/' . $a['new'];
            }
        }

        return $out;
    }

    /** A link on the WordPress site → its path without the site's own (subdirectory) path, or null. */
    private static function sitePath(BundleReader $bundle, string $link): ?string
    {
        $home = trim((string) parse_url((string) ($bundle->manifest()['site']['home'] ?? ''), PHP_URL_PATH), '/');
        $path = trim(rawurldecode((string) parse_url($link, PHP_URL_PATH)), '/');
        if ($home !== '') {
            if (! str_starts_with($path . '/', $home . '/')) {
                return null;
            }
            $path = trim(substr($path, strlen($home)), '/');
        }

        return $path !== '' ? $path : null;
    }

    /** Whether the type's published entries are under $prefix. */
    private static function hasFront(BundleReader $bundle, string $type, string $prefix): bool
    {
        $cursor = $bundle->cursor("content/{$type}.ndjson");
        $has = false;
        while (($e = $cursor->next()) !== null) {
            if (! empty($e['permalink_is_final'])) {
                $has = str_starts_with(trim((string) parse_url((string) $e['permalink'], PHP_URL_PATH), '/') . '/', $prefix . '/');
                break;
            }
        }
        $cursor->close();

        return $has;
    }
}
