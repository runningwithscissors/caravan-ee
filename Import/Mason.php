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

    /** Every brick a Mason body imports into: created with a Mason body field, which offers them all. */
    public static function handles(): array
    {
        return array_keys(self::BRICKS);
    }

    /**
     * The brick embedded players become (MasonDoc::EMBED_BRICK).
     */
    public static function ensureEmbedBrick(Context $ctx): void
    {
        self::ensureBrick($ctx, MasonDoc::EMBED_BRICK);
    }

    /**
     * A brick Caravan imports into (the embed brick, one of MasonBlocks', or a flexible content
     * layout's, whose definition MasonLayouts builds and the caller passes): created when
     * missing and recorded so undo removes it. A brick of that handle the site already has is
     * used as it is, never changed.
     */
    public static function ensureBrick(Context $ctx, string $handle, ?array $brick = null): void
    {
        if ($ctx->map->eeId('mason_brick', $handle)) {
            return;
        }
        $brick ??= self::BRICKS[$handle] ?? null;
        if ($brick === null) {
            throw new \InvalidArgumentException("No Caravan brick {$handle}");
        }
        $existing = ee()->db->select('brick_id')->where('site_id', $ctx->siteId)->where('handle', $handle)->get('mason_bricks')->row('brick_id');
        if ($existing) {
            $ctx->map->record('mason_brick', $handle, 'mason_brick', (int) $existing, false);

            return;
        }
        ee()->db->insert('mason_bricks', [
            'site_id'    => $ctx->siteId,
            'handle'     => $handle,
            'name'       => $brick['name'],
            'icon'       => $brick['icon'],
            'definition' => json_encode(['bindable' => false, 'bar_color' => '', 'max_uses' => 0, 'tabs' => [], 'fields' => $brick['fields']], JSON_UNESCAPED_SLASHES),
            'sort'       => 0,
            'group_id'   => 0,
            'partial'    => "{!-- {$brick['name']}: imported from WordPress by Caravan. --}\n" . $brick['partial'],
        ]);
        $ctx->map->record('mason_brick', $handle, 'mason_brick', (int) ee()->db->insert_id(), true);
    }

    /**
     * Caravan's bricks: fields (Mason's definition format) and a partial whose inline styles
     * lay it out sensibly before a site styles the classes.
     */
    private const BRICKS = [
        MasonDoc::EMBED_BRICK => [
            'name'    => 'Embed (from WordPress)',
            'icon'    => 'play',
            'fields'  => [
                ['handle' => 'url', 'label' => 'Address', 'kind' => 'url', 'tab' => '', 'settings' => []],
                ['handle' => 'kind', 'label' => 'Player', 'kind' => 'select', 'tab' => '', 'settings' => [
                    'optionsMode' => 'pairs',
                    'options'     => [['value' => 'iframe', 'label' => 'Embedded page'], ['value' => 'video', 'label' => 'Video file'], ['value' => 'audio', 'label' => 'Audio file']],
                ]],
                ['handle' => 'title', 'label' => 'Title', 'kind' => 'text', 'tab' => '', 'settings' => []],
            ],
            'partial' => '{if kind == "video"}<video class="caravan-embed" src="{brick:url}" controls preload="metadata"></video>{if:elseif kind == "audio"}<audio class="caravan-embed" src="{brick:url}" controls preload="metadata"></audio>{if:else}<div class="caravan-embed"><iframe src="{brick:url}" title="{brick:title}" loading="lazy" allowfullscreen></iframe></div>{/if}',
        ],
        MasonBlocks::GALLERY => [
            'name'    => 'Gallery (from WordPress)',
            'icon'    => 'images',
            'fields'  => [
                ['handle' => 'images', 'label' => 'Images', 'kind' => 'repeater', 'tab' => '', 'settings' => ['columns' => [
                    ['handle' => 'image', 'label' => 'Image', 'kind' => 'file', 'settings' => ['allowedTypes' => 'image']],
                    ['handle' => 'caption', 'label' => 'Caption', 'kind' => 'text', 'settings' => []],
                ]]],
                ['handle' => 'columns', 'label' => 'Columns', 'kind' => 'number', 'tab' => '', 'settings' => ['min' => 1, 'max' => 8, 'step' => 1]],
            ],
            'partial' => '<div class="caravan-gallery" style="display:grid;grid-template-columns:repeat({brick:columns},minmax(0,1fr));gap:1rem">{brick:images}<figure class="caravan-gallery__item" style="margin:0"><img src="{brick:image}" alt="{brick:image:title}" loading="lazy" style="width:100%;height:auto">{if caption}<figcaption>{brick:caption}</figcaption>{/if}</figure>{/brick:images}</div>',
        ],
        MasonBlocks::COLUMNS => [
            'name'    => 'Columns (from WordPress)',
            'icon'    => 'columns',
            'fields'  => [
                ['handle' => 'columns', 'label' => 'Columns', 'kind' => 'repeater', 'tab' => '', 'settings' => ['columns' => [
                    ['handle' => 'width', 'label' => 'Width (e.g. 33.33% or 240px; empty = equal share)', 'kind' => 'text', 'settings' => []],
                    ['handle' => 'content', 'label' => 'Content', 'kind' => 'rich_text', 'settings' => []],
                ]]],
            ],
            'partial' => '<div class="caravan-columns" style="display:flex;flex-wrap:wrap;gap:2rem">{brick:columns}<div class="caravan-column" style="flex:{if width}0 1 {brick:width}{if:else}1 1 0{/if};min-width:0">{brick:content}</div>{/brick:columns}</div>',
        ],
        MasonBlocks::COVER => [
            'name'    => 'Cover (from WordPress)',
            'icon'    => 'image',
            'fields'  => [
                ['handle' => 'image', 'label' => 'Background image', 'kind' => 'file', 'tab' => '', 'settings' => ['allowedTypes' => 'image']],
                ['handle' => 'overlay', 'label' => 'Overlay colour', 'kind' => 'color', 'tab' => '', 'settings' => []],
                ['handle' => 'dim', 'label' => 'Overlay strength (0–100)', 'kind' => 'number', 'tab' => '', 'settings' => ['min' => 0, 'max' => 100, 'step' => 10]],
                ['handle' => 'min_height', 'label' => 'Minimum height (e.g. 430px)', 'kind' => 'text', 'tab' => '', 'settings' => []],
                ['handle' => 'content', 'label' => 'Content', 'kind' => 'rich_text', 'tab' => '', 'settings' => []],
            ],
            'partial' => '<div class="caravan-cover" style="position:relative;display:flex;align-items:center;justify-content:center;padding:3rem 2rem;{if min_height}min-height:{brick:min_height};{/if}{if image}background:url(\'{brick:image}\') center/cover no-repeat;{/if}"><span aria-hidden="true" style="position:absolute;inset:0;background-color:{if overlay}{brick:overlay}{if:else}#000{/if};opacity:calc({if dim}{brick:dim}{if:else}0{/if} / 100)"></span><div class="caravan-cover__content" style="position:relative;color:#fff">{brick:content}</div></div>',
        ],
        MasonBlocks::MEDIA_TEXT => [
            'name'    => 'Media and text (from WordPress)',
            'icon'    => 'layout',
            'fields'  => [
                ['handle' => 'media', 'label' => 'Image or video', 'kind' => 'file', 'tab' => '', 'settings' => ['allowedTypes' => 'all']],
                ['handle' => 'media_type', 'label' => 'Media', 'kind' => 'select', 'tab' => '', 'settings' => ['optionsMode' => 'pairs', 'options' => [['value' => 'image', 'label' => 'Image'], ['value' => 'video', 'label' => 'Video']]]],
                ['handle' => 'position', 'label' => 'Media side', 'kind' => 'select', 'tab' => '', 'settings' => ['optionsMode' => 'pairs', 'options' => [['value' => 'left', 'label' => 'Left'], ['value' => 'right', 'label' => 'Right']]]],
                ['handle' => 'width', 'label' => 'Media width (%)', 'kind' => 'number', 'tab' => '', 'settings' => ['min' => 15, 'max' => 85, 'step' => 1]],
                ['handle' => 'content', 'label' => 'Content', 'kind' => 'rich_text', 'tab' => '', 'settings' => []],
            ],
            'partial' => '<div class="caravan-media-text caravan-media-text--{brick:position}" style="display:flex;flex-wrap:wrap;align-items:center;gap:2rem;{if position == "right"}flex-direction:row-reverse;{/if}"><figure style="flex:0 1 {if width}{brick:width}{if:else}50{/if}%;margin:0">{if media_type == "video"}<video src="{brick:media}" controls preload="metadata" style="width:100%"></video>{if:else}<img src="{brick:media}" alt="{brick:media:title}" style="width:100%;height:auto">{/if}</figure><div class="caravan-media-text__content" style="flex:1 1 0;min-width:12rem">{brick:content}</div></div>',
        ],
        MasonBlocks::BUTTONS => [
            'name'    => 'Buttons (from WordPress)',
            'icon'    => 'mouse-pointer',
            'fields'  => [
                ['handle' => 'buttons', 'label' => 'Buttons', 'kind' => 'repeater', 'tab' => '', 'settings' => ['columns' => [
                    ['handle' => 'link', 'label' => 'Link', 'kind' => 'link', 'settings' => []],
                    ['handle' => 'style', 'label' => 'Style', 'kind' => 'select', 'settings' => ['optionsMode' => 'pairs', 'options' => [['value' => 'fill', 'label' => 'Filled'], ['value' => 'outline', 'label' => 'Outline']]]],
                ]]],
            ],
            'partial' => '<div class="caravan-buttons" style="display:flex;flex-wrap:wrap;gap:.75rem">{brick:buttons}<a class="caravan-button caravan-button--{brick:style}" href="{brick:link:url}" style="display:inline-block;padding:.6em 1.4em;border:2px solid currentColor;border-radius:4px;text-decoration:none">{brick:link:text}</a>{/brick:buttons}</div>',
        ],
        MasonBlocks::FILE => [
            'name'    => 'File download (from WordPress)',
            'icon'    => 'download',
            'fields'  => [
                ['handle' => 'file', 'label' => 'File', 'kind' => 'file', 'tab' => '', 'settings' => ['allowedTypes' => 'all']],
                ['handle' => 'label', 'label' => 'Label', 'kind' => 'text', 'tab' => '', 'settings' => []],
            ],
            'partial' => '<p class="caravan-file"><a href="{brick:file}" download>{if label}{brick:label}{if:else}{brick:file:title}{/if}</a></p>',
        ],
    ];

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
