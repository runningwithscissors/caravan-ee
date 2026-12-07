<?php

namespace BisonDigital\Caravan\Import;

/**
 * Builds the values for `ee('Model')->make('ChannelField', …)` (and Grid column settings)
 * from a plan spec.
 *
 * Settings are passed as one flat array through make() (Shepherd, Decisions 14/14a):
 * property assignment would persist field_settings as NULL, and each fieldtype's
 * save_settings() backfills only what is absent. Grid columns and the Fluid field's
 * field-group list are written after the field exists (see StructureApplier).
 */
final class FieldSettings
{
    /**
     * @param array    $spec     Plan field spec
     * @param int      $siteId
     * @param int      $order    field_order
     * @param callable $resolve  (kind, sourceId) → ?int  for channels and the upload dir
     */
    public static function channelField(array $spec, int $siteId, int $order, callable $resolve): array
    {
        $values = [
            'site_id'            => $siteId,
            'field_name'         => $spec['name'],
            'field_label'        => mb_substr((string) $spec['label'], 0, 50),
            'field_type'         => $spec['type'],
            'field_order'        => $order,
            'field_instructions' => (string) ($spec['instructions'] ?? ''),
            'field_required'     => 'n', // Imported content must load even where WordPress allowed blanks.
            'field_search'       => in_array($spec['type'], ['text', 'textarea', 'rte', 'mason'], true) ? 'y' : 'n',
            'field_is_hidden'    => ! empty($spec['settings']['hidden']) ? 'y' : 'n',
            'field_is_conditional' => 'n',
            'enable_frontedit'   => 'n',
            'legacy_field_data'  => 'n',
        ];

        return array_merge($values, self::typeSettings($spec, $resolve));
    }

    /**
     * Grid column definition for Grid_lib::apply_settings().
     */
    public static function gridColumn(array $spec, callable $resolve): array
    {
        return [
            'col_type'         => $spec['type'],
            'col_label'        => mb_substr((string) $spec['label'], 0, 50),
            'col_name'         => $spec['name'],
            'col_instructions' => (string) ($spec['instructions'] ?? ''),
            'col_required'     => 'n',
            'col_search'       => in_array($spec['type'], ['text', 'textarea', 'rte'], true) ? 'y' : 'n',
            'col_width'        => '',
            'col_settings'     => self::typeSettings($spec, $resolve),
        ];
    }

    private static function typeSettings(array $spec, callable $resolve): array
    {
        $s = (array) ($spec['settings'] ?? []);
        $uploadDir = (int) $resolve('upload_dir', 'uploads');

        switch ($spec['type']) {
            case 'text':
                return ['field_maxl' => 1000, 'field_fmt' => 'none', 'field_content_type' => 'all', 'field_text_direction' => 'ltr', 'field_show_fmt' => 'n'];

            case 'textarea':
                return ['field_ta_rows' => ! empty($s['json']) ? 8 : 6, 'field_fmt' => 'none', 'field_text_direction' => 'ltr', 'field_show_fmt' => 'n'];

            case 'rte':
                return ['field_text_direction' => 'ltr', 'field_fmt' => 'none'];

            case 'page_craft':
                // PageCraft's own defaults; images added in the editor go to the imported files' directory.
                return ['upload_directory_id' => (int) $resolve('upload_dir', 'uploads'), 'editor_height' => 700, 'allowed_packs' => '', 'allowed_categories' => '', 'framework' => '', 'field_fmt' => 'none'];

            case 'mason':
                // Rich text and bricks, the full toolbar, and Caravan's bricks (embeds, galleries, columns…).
                if (isset($spec['layouts'])) {
                    // Flexible content: only its layouts' bricks, as a Fluid field offers only its layouts.
                    return ['mason_mode' => 'blocks_only', 'mason_toolbar' => 'full', 'mason_tools' => [], 'mason_bricks' => array_map([MasonLayouts::class, 'handle'], $spec['layouts']), 'mason_min_height' => 200, 'field_fmt' => 'none'];
                }

                return ['mason_mode' => 'rt_blocks', 'mason_toolbar' => 'full', 'mason_tools' => [], 'mason_bricks' => Mason::handles(), 'mason_min_height' => 300, 'field_fmt' => 'none'];

            case 'url':
                return ['allowed_url_schemes' => ['http://', 'https://', '//', 'mailto:', 'tel:', '/'], 'url_scheme_placeholder' => '//'];

            case 'email_address':
                return [];

            case 'number':
                return [
                    'field_min_value' => isset($s['min']) && $s['min'] !== '' ? (string) $s['min'] : '',
                    'field_max_value' => isset($s['max']) && $s['max'] !== '' ? (string) $s['max'] : '',
                    'field_step'      => isset($s['step']) && $s['step'] !== '' ? (string) $s['step'] : '',
                    'datalist_items'  => '',
                ];

            case 'slider':
                return [
                    'field_min_value' => (string) ($s['min'] ?? 0),
                    'field_max_value' => (string) ($s['max'] ?? 100),
                    'field_step'      => (string) ($s['step'] ?? 1),
                    'field_suffix'    => '',
                    'field_prefix'    => '',
                ];

            case 'toggle':
                return ['field_default_value' => 0];

            case 'select':
            case 'multi_select':
            case 'checkboxes':
            case 'radio':
            case 'selectable_buttons':
                $pairs = [];
                foreach ((array) ($s['choices'] ?? []) as $value => $label) {
                    $pairs[(string) $value] = (string) $label;
                }

                // 'v' makes OptionFieldtype::save_settings() keep value_label_pairs (WordPress
                // choices have distinct values and labels). EE reads the pairs first at runtime.
                return ['field_pre_populate' => 'v', 'value_label_pairs' => $pairs, 'field_fmt' => 'none'];

            case 'colorpicker':
                return ['allowed_colors' => 'any', 'value_swatches' => [], 'field_default_value' => ''];

            case 'date':
                // date_picker values have no time zone: keep the calendar date fixed.
                // A time with a place of its own (an event's time zone) is fixed to that place too.
                $withTime = ($spec['acf_type'] ?? '') === 'date_time_picker';
                $fixed = ! $withTime || isset($spec['source']['timezone']);

                return ['localization' => $fixed ? 'fixed' : 'localized', 'show_time' => $withTime];

            case 'file':
                return [
                    'field_content_type'  => ($s['content_type'] ?? 'all') === 'image' ? 'image' : 'all',
                    'allowed_directories' => (string) $uploadDir,
                    'show_existing'       => 'y',
                    'num_existing'        => 50,
                    'field_fmt'           => 'none',
                ];

            case 'file_grid':
                return [
                    'field_content_type'  => 'image',
                    'allowed_directories' => (string) $uploadDir,
                    'grid_min_rows'       => 0,
                    'grid_max_rows'       => (int) ($s['max'] ?? 0) ?: '',
                    'allow_reorder'       => 'y',
                    'vertical_layout'     => 'n',
                    'row_counter'         => 'n',
                ];

            case 'grid':
                return [
                    'grid_min_rows'   => (int) ($s['min_rows'] ?? 0),
                    'grid_max_rows'   => (int) ($s['max_rows'] ?? 0) ?: '',
                    'allow_reorder'   => 'y',
                    'vertical_layout' => 'n',
                ];

            case 'relationship':
                $channels = [];
                foreach ((array) ($s['post_types'] ?? []) as $type) {
                    $id = $resolve('post_type', (string) $type);
                    if ($id) {
                        $channels[] = $id;
                    }
                }

                return [
                    'channels'         => $channels ?: [],
                    'expired'          => 1,
                    'future'           => 1,
                    'categories'       => [],
                    'authors'          => [],
                    'statuses'         => [],
                    'limit'            => 100,
                    'order_field'      => 'title',
                    'order_dir'        => 'asc',
                    'allow_multiple'   => ! empty($s['multiple']) ? 'y' : 'n',
                    'display_entry_id' => 'n',
                    'display_status'   => 'n',
                    'deferred_loading' => 'n',
                    'rel_min'          => 0,
                    'rel_max'          => ! empty($s['multiple']) && ! empty($s['max']) ? (int) $s['max'] : '',
                ];

            case 'member':
                return [
                    'roles'             => [],
                    'limit'             => 100,
                    'order_field'       => 'screen_name',
                    'order_dir'         => 'asc',
                    'allow_multiple'    => ! empty($s['multiple']) ? 'y' : 'n',
                    'rel_min'           => 0,
                    'rel_max'           => '',
                    'display_member_id' => 'n',
                    'deferred_loading'  => 'n',
                ];

            case 'fluid_field':
                return ['field_channel_fields' => [], 'field_channel_field_groups' => []];
        }

        return [];
    }
}
