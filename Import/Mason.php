<?php

namespace BisonDigital\Caravan\Import;

/**
 * Bison Digital's Mason fieldtype, when it is installed: post bodies can go into a Mason field
 * (content.body_editor "mason") instead of the Rich Text Editor. Mason is optional, as MetaCraft
 * and Structure are; nothing here runs without it.
 *
 * Caravan writes Mason's documented storage directly (a TipTap / ProseMirror document as JSON
 * in the field; bricks in exp_mason_bricks), the same way Mason's docs show for seeding by
 * script. It never calls Mason's code.
 */
final class Mason
{
    private static ?bool $installed = null;

    public static function installed(): bool
    {
        if (self::$installed === null) {
            self::$installed = ee()->db->where('module_name', 'Mason')->count_all_results('modules') > 0
                && ee()->db->table_exists('mason_bricks')
                && ee()->db->where('name', 'mason')->count_all_results('fieldtypes') > 0;
        }

        return self::$installed;
    }

    /**
     * The brick embedded players become (MasonDoc::EMBED_BRICK): created when missing and
     * recorded so undo removes it. A brick of that name the site already has is used as it is.
     */
    public static function ensureEmbedBrick(Context $ctx): void
    {
        $handle = MasonDoc::EMBED_BRICK;
        $existing = ee()->db->select('brick_id')->where('site_id', $ctx->siteId)->where('handle', $handle)->get('mason_bricks')->row('brick_id');
        if ($existing) {
            if (! $ctx->map->eeId('mason_brick', $handle)) {
                $ctx->map->record('mason_brick', $handle, 'mason_brick', (int) $existing, false);
            }

            return;
        }
        $definition = [
            'bindable'  => false,
            'bar_color' => '',
            'max_uses'  => 0,
            'tabs'      => [],
            'fields'    => [
                ['handle' => 'url', 'label' => 'Address', 'kind' => 'url', 'tab' => '', 'settings' => []],
                ['handle' => 'kind', 'label' => 'Player', 'kind' => 'select', 'tab' => '', 'settings' => [
                    'optionsMode' => 'pairs',
                    'options'     => [['value' => 'iframe', 'label' => 'Embedded page'], ['value' => 'video', 'label' => 'Video file'], ['value' => 'audio', 'label' => 'Audio file']],
                ]],
                ['handle' => 'title', 'label' => 'Title', 'kind' => 'text', 'tab' => '', 'settings' => []],
            ],
        ];
        $partial = <<<'HTML'
{!-- Embedded content imported from WordPress by Caravan. --}
{if kind == "video"}<video class="caravan-embed" src="{brick:url}" controls preload="metadata"></video>{if:elseif kind == "audio"}<audio class="caravan-embed" src="{brick:url}" controls preload="metadata"></audio>{if:else}<div class="caravan-embed"><iframe src="{brick:url}" title="{brick:title}" loading="lazy" allowfullscreen></iframe></div>{/if}
HTML;
        ee()->db->insert('mason_bricks', [
            'site_id'    => $ctx->siteId,
            'handle'     => $handle,
            'name'       => 'Embed (from WordPress)',
            'icon'       => 'play',
            'definition' => json_encode($definition, JSON_UNESCAPED_SLASHES),
            'sort'       => 0,
            'group_id'   => 0,
            'partial'    => $partial,
        ]);
        $ctx->map->record('mason_brick', $handle, 'mason_brick', (int) ee()->db->insert_id(), true);
    }

    /**
     * A file's URL for a Mason document: site-relative when the file is served from this site,
     * so the content survives a move from staging to production; absolute otherwise (a CDN).
     *
     * @return callable(int): ?string
     */
    public static function fileUrls(): callable
    {
        $cache = [];
        $host = strtolower((string) parse_url((string) ee()->config->item('site_url'), PHP_URL_HOST));

        return function (int $id) use (&$cache, $host): ?string {
            if (! array_key_exists($id, $cache)) {
                $file = ee('Model')->get('File', $id)->first();
                $url = $file ? (string) $file->getAbsoluteURL() : '';
                if ($url !== '' && $host !== '' && strtolower((string) parse_url($url, PHP_URL_HOST)) === $host) {
                    $url = (string) preg_replace('#^[a-z][a-z0-9+.-]*://[^/]+#i', '', $url);
                }
                $cache[$id] = $url !== '' ? $url : null;
            }

            return $cache[$id];
        };
    }

    /**
     * Undo: delete the bricks Caravan created, unless a Mason field Caravan did not create
     * still offers one (deleting it would orphan that field's content).
     *
     * @param array[] $rows identity rows of kind mason_brick
     * @return int bricks deleted
     */
    public static function undo(array $rows, array $caravanFieldIds): int
    {
        $ids = array_map(fn ($r) => (int) $r['ee_id'], array_filter($rows, fn ($r) => $r['created_by_caravan'] && $r['ee_id'] > 0));
        if (! $ids || ! ee()->db->table_exists('mason_bricks')) {
            return 0;
        }
        $deleted = 0;
        foreach (ee()->db->where_in('brick_id', $ids)->get('mason_bricks')->result_array() as $brick) {
            if (self::offeredElsewhere((string) $brick['handle'], $caravanFieldIds)) {
                continue;
            }
            ee()->db->where('brick_id', $brick['brick_id'])->delete('mason_bricks');
            $deleted++;
        }

        return $deleted;
    }

    private static function offeredElsewhere(string $handle, array $caravanFieldIds): bool
    {
        ee()->db->select('field_id, field_settings')->where('field_type', 'mason');
        if ($caravanFieldIds) {
            ee()->db->where_not_in('field_id', $caravanFieldIds);
        }
        foreach (ee()->db->get('channel_fields')->result_array() as $f) {
            $settings = @unserialize(base64_decode((string) $f['field_settings'])) ?: json_decode((string) $f['field_settings'], true);
            if (in_array($handle, (array) ($settings['mason_bricks'] ?? []), true)) {
                return true;
            }
        }

        return false;
    }
}
