<?php

namespace BisonDigital\Caravan\Import;

/**
 * Removes everything Caravan created for one source site, newest kinds first, using the
 * identity map. Objects Caravan only reused (created_by_caravan = 0: matched members,
 * existing statuses, a reused channel…) are never deleted.
 */
final class Undo
{
    /** Kinds in deletion order, with the EE model and primary key. */
    private const ORDER = [
        'redirect'    => [null, 'id'],
        'comment'     => ['Comment', 'comment_id'], // through the model: EE recounts the entries' comments
        'entry'       => ['ChannelEntry', 'entry_id'],
        'media'       => ['File', 'file_id'],
        'media_dir'   => ['Directory', 'file_id'],
        'term'        => ['Category', 'cat_id'],
        'user'        => ['Member', 'member_id'],
        'field'       => ['ChannelField', 'field_id'],
        'field_group' => ['ChannelFieldGroup', 'group_id'],
        'post_type'   => ['Channel', 'channel_id'],
        'taxonomy'    => ['CategoryGroup', 'group_id'],
        'status'      => ['Status', 'status_id'],
        'upload_dir'  => ['UploadDestination', 'id'],
    ];

    private IdentityMap $map;

    public function __construct(IdentityMap $map)
    {
        $this->map = $map;
    }

    /**
     * @return array<string, array{delete: int, keep: int}> per kind
     */
    public function summary(): array
    {
        $out = [];
        foreach ($this->map->rows() as $row) {
            $k = $row['kind'];
            $out[$k] = $out[$k] ?? ['delete' => 0, 'keep' => 0];
            $out[$k][$row['created_by_caravan'] ? 'delete' : 'keep']++;
        }

        return $out;
    }

    /**
     * @param callable(string): void $log
     * @return array<string, int> deleted per kind
     */
    /**
     * Delete everything Caravan created for the source, or as much as fits in $budget
     * seconds (control panel). Each chunk's identity rows are forgotten as soon as its
     * objects are deleted, so a later call simply continues with what remains.
     *
     * @param callable(string): void $log
     * @return bool Whether the undo is complete.
     */
    public function run(callable $log, ?float $budget = null): bool
    {
        Runtime::prepare();
        $started = microtime(true);
        $byKind = [];
        foreach ($this->map->rows() as $row) {
            $byKind[$row['kind']][] = $row;
        }

        $this->metacraftBefore($byKind, $log);

        // Starter templates and menu snippets nobody has edited.
        if (! empty($byKind['template']) || ! empty($byKind['template_group'])) {
            StarterTemplates::undo($byKind['template'] ?? [], $byKind['template_group'] ?? [], $log);
            ee()->db->where('source_site', $this->map->site())->where_in('kind', ['template', 'template_group'])->delete(CARAVAN_TABLE_PREFIX . 'ids');
        }
        if (! empty($byKind['snippet'])) {
            MenuSnippets::undo($byKind['snippet'], $log);
            ee()->db->where('source_site', $this->map->site())->where('kind', 'snippet')->delete(CARAVAN_TABLE_PREFIX . 'ids');
        }

        // Structure nodes and channel roles first, through Structure's own delete.
        $pages = array_map(fn ($r) => (int) $r['ee_id'], array_filter($byKind['structure_page'] ?? [], fn ($r) => $r['created_by_caravan']));
        if ($pages || ! empty($byKind['structure_channel'])) {
            StructureTree::undo($pages, $byKind['structure_channel'] ?? []);
            $roles = array_map(fn ($r) => (int) $r['ee_id'], $byKind['structure_channel'] ?? []);
            $pages && $this->forget('structure_page', $pages);
            $roles && $this->forget('structure_channel', $roles);
            $log(sprintf('Removed %d Structure pages', count($pages)));
        }

        foreach (self::ORDER as $kind => [$model, $pk]) {
            $ids = [];
            foreach ($byKind[$kind] ?? [] as $row) {
                if ($row['created_by_caravan'] && $row['ee_id'] > 0) {
                    $ids[] = $row['ee_id'];
                }
            }
            if ($kind === 'field') {
                // Fluid fields first: they reference the fields inside their layouts.
                usort($ids, fn ($a, $b) => (int) $this->isFluid($b) <=> (int) $this->isFluid($a));
            }
            $deleted = 0;
            foreach (array_chunk($ids, $model === null ? 500 : 100) as $chunk) {
                if ($model === null) {
                    ee()->db->where_in('id', $chunk)->delete(Redirects::table()); // Caravan's own table
                    $deleted += count($chunk);
                } else {
                    unset(ee()->db->data_cache['table_names']); // Field deletes are DDL (Shepherd, 5a).
                    $objects = ee('Model')->get($model, $chunk)->all();
                    if ($kind === 'media') {
                        foreach ($objects as $file) {
                            $this->deleteFileOnDisk($file);
                        }
                    }
                    foreach ($objects as $object) {
                        $object->delete();
                    }
                    if ($kind === 'entry') {
                        StructureTree::forgetUris(array_map('intval', $chunk));
                    }
                    if ($kind === 'field') {
                        foreach ($chunk as $fieldId) {
                            StructureApplier::forgetFieldColumns((int) $fieldId); // EE never drops it itself
                        }
                    }
                    if ($kind === 'post_type' && MetaCraft::installed()) {
                        // MetaCraft has no API to forget a deleted channel; its settings row would be orphaned.
                        ee()->db->where_in('channel_id', $chunk)->delete('metacraft_channel_settings');
                    }
                    unset(ee()->db->data_cache['table_names']);
                    $deleted += count($objects);
                }
                $this->forget($kind, $chunk);
                if ($budget !== null && microtime(true) - $started >= $budget) {
                    $log(sprintf('Deleted %d %s (continuing)', $deleted, $kind));

                    return false;
                }
            }
            if ($deleted) {
                $log(sprintf('Deleted %d %s', $deleted, $kind));
            }
            if ($kind === 'upload_dir') {
                foreach ($byKind[$kind] ?? [] as $row) {
                    if ($row['created_by_caravan'] && ! empty($row['meta']['path'])) {
                        $this->removeEmptyDirs($row['meta']['path']);
                    }
                }
            }
        }

        // Mason bricks last: the fields that offered them are gone. One another Mason field still
        // offers (a second source's import, or the site's own) is kept.
        if (! empty($byKind['mason_brick'])) {
            $n = Mason::undo($byKind['mason_brick'], []);
            $n && $log(sprintf('Deleted %d Mason brick', $n));
        }

        $this->map->forgetAll();
        ee()->db->where('source_site', $this->map->site())->delete(CARAVAN_TABLE_PREFIX . 'jobs');

        return true;
    }

    /** Drop identity rows for objects just deleted. */
    private function forget(string $kind, array $eeIds): void
    {
        ee()->db->where('source_site', $this->map->site())->where('kind', $kind)->where('created_by_caravan', 1)->where_in('ee_id', $eeIds)->delete(CARAVAN_TABLE_PREFIX . 'ids');
    }

    /**
     * MetaCraft keeps per-entry SEO rows that its entry-delete hook does not remove, and
     * channel settings that nothing removes when a channel is deleted. Remove both for what
     * Caravan created, through MetaCraft's own services where it has them.
     */
    private function metacraftBefore(array $byKind, callable $log): void
    {
        if (! MetaCraft::installed()) {
            return;
        }
        $entryIds = [];
        foreach ($byKind['entry'] ?? [] as $row) {
            if ($row['created_by_caravan'] && $row['ee_id'] > 0) {
                $entryIds[] = $row['ee_id'];
            }
        }
        if ($entryIds) {
            ee('metacraft:MetadataRepository')->delete($entryIds);
            $log(sprintf('Deleted MetaCraft SEO values of %d entries', count($entryIds)));
        }
        $siteId = (int) (ee()->config->item('site_id') ?: 1);
        foreach ($byKind['seo_channel'] ?? [] as $row) {
            if ($row['created_by_caravan'] && $row['ee_id'] > 0) {
                $settings = ee('metacraft:SettingsRepository')->channel($row['ee_id'], $siteId);
                $settings['enabled'] = false;
                $settings['show_tab'] = false;
                ee('metacraft:SettingsRepository')->saveChannel($siteId, $row['ee_id'], $settings);
                ee('metacraft:LayoutManager')->removeTab($row['ee_id']);
                $this->forget('seo_channel', [$row['ee_id']]);
                $log('Disabled MetaCraft on channel #' . $row['ee_id']);
            }
        }
    }

    private function isFluid(int $fieldId): bool
    {
        return ee()->db->where('field_id', $fieldId)->where('field_type', 'fluid_field')->count_all_results('channel_fields') > 0;
    }

    private function deleteFileOnDisk($file): void
    {
        try {
            $path = $file->getAbsolutePath();
            if (is_string($path) && is_file($path)) {
                @unlink($path);
            }
        } catch (\Throwable $e) {
            // The model delete below still removes the record.
        }
    }

    /** Remove the import directory tree if only empty folders (and EE thumbnails) remain. */
    private function removeEmptyDirs(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } elseif (str_contains($item->getPathname(), '/_thumbs/') || $item->getFilename() === 'index.html') {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
