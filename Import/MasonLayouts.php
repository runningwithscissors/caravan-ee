<?php

namespace BisonDigital\Caravan\Import;

/**
 * ACF flexible content as a Mason field (content.flexible "mason"): each layout becomes a brick,
 * each row a brick in the field's document, in order. This class is pure: it turns a planned
 * layout (its fields as the planner mapped them for a Fluid layout group) into a brick
 * definition, Mason's field kinds, and a partial that lays the fields out plainly.
 *
 *   text, textarea, email_address, url, number, colorpicker, date → the same kind (slider → range)
 *   rte                       → rich_text (a document, as a Mason body)
 *   toggle, select, radio, multi_select, checkboxes, selectable_buttons → toggle / options kinds
 *   file                      → file (images only when the ACF field was an image)
 *   file_grid                 → repeater of files
 *   grid                      → repeater, its columns mapped the same way
 *   relationship              → relationship (entry ids)
 *   member                    → text (screen names)
 *   anything kept as JSON     → textarea
 */
final class MasonLayouts
{
    /** Brick handle for a layout: the name its Fluid field group would have had. */
    public static function handle(array $layout): string
    {
        return (string) $layout['group']['short_name'];
    }

    /**
     * @return array{name: string, icon: string, fields: array[], partial: string}
     */
    public static function brick(array $layout): array
    {
        $fields = [];
        $handles = self::handles($layout);
        foreach ($layout['fields'] as $inner) {
            if (isset($handles[$inner['key']]) && ($f = self::field($inner, false)) !== null) {
                $fields[] = ['handle' => $handles[$inner['key']]] + $f + ['tab' => ''];
            }
        }
        $handle = self::handle($layout);

        return [
            'name'    => mb_substr((string) $layout['group']['title'], 0, 100),
            'icon'    => 'layer-group',
            'fields'  => $fields,
            'partial' => '<div class="caravan-layout caravan-layout--' . $handle . "\">\n" . self::partialFields($fields, '') . '</div>',
        ];
    }

    /**
     * The brick's field handles, by planned field key: the ACF field's own name (a brick's fields
     * are local to it), made unique.
     *
     * @return array<string, string>
     */
    public static function handles(array $layout): array
    {
        $out = [];
        $taken = [];
        foreach ($layout['fields'] as $inner) {
            if (! \BisonDigital\Caravan\Plan\Plan::imports($inner) || self::kind($inner) === null) {
                continue;
            }
            $path = (array) ($inner['source']['path'] ?? []);
            $out[$inner['key']] = \BisonDigital\Caravan\Plan\FieldTypeMap::uniqueLocal(\BisonDigital\Caravan\Plan\FieldTypeMap::shortName((string) (end($path) ?: $inner['name'])), $taken);
        }

        return $out;
    }

    /** Mason field definition for a planned field (or Grid column), or null to leave it out. */
    public static function field(array $spec, bool $inRepeater): ?array
    {
        $settings = (array) ($spec['settings'] ?? []);
        $def = ['handle' => (string) $spec['name'], 'label' => (string) ($spec['label'] ?? $spec['name']), 'kind' => self::kind($spec), 'settings' => []];
        if ($def['kind'] === null) {
            return null;
        }
        switch ($def['kind']) {
            case 'select':
            case 'radio':
            case 'buttons':
            case 'multi_select':
            case 'checkboxes':
                $options = [];
                foreach ((array) ($settings['choices'] ?? []) as $value => $label) {
                    $options[] = ['value' => (string) $value, 'label' => (string) $label];
                }
                $def['settings'] = ['optionsMode' => 'pairs', 'options' => $options];
                break;
            case 'range':
                $def['settings'] = ['min' => $settings['min'] ?? 0, 'max' => $settings['max'] ?? 100, 'step' => $settings['step'] ?? 1];
                break;
            case 'number':
                $def['settings'] = array_filter(['min' => $settings['min'] ?? null, 'max' => $settings['max'] ?? null, 'step' => $settings['step'] ?? null], fn ($v) => $v !== null && $v !== '');
                break;
            case 'file':
                $def['settings'] = ['allowedTypes' => ($settings['content_type'] ?? 'all') === 'image' ? 'image' : 'all'];
                break;
            case 'relationship':
                $def['settings'] = array_filter(['max' => (int) ($settings['max'] ?? 0)]);
                break;
            case 'repeater':
                if ($inRepeater) {
                    return null; // Grids inside Grids are kept as JSON by the planner already
                }
                $columns = [];
                if ($spec['type'] === 'file_grid') {
                    $columns[] = ['handle' => 'file', 'label' => 'File', 'kind' => 'file', 'settings' => ['allowedTypes' => 'image']];
                } else {
                    foreach ($spec['columns'] ?? [] as $col) {
                        if (($c = self::field($col, true)) !== null) {
                            $columns[] = $c;
                        }
                    }
                }
                $def['settings'] = ['columns' => $columns];
                break;
        }

        return $def;
    }

    /** The Mason kind for a planned EE field type. */
    public static function kind(array $spec): ?string
    {
        if (! empty($spec['settings']['json'])) {
            return 'textarea';
        }

        return [
            'text'               => 'text',
            'textarea'           => 'textarea',
            'email_address'      => 'email',
            'url'                => 'url',
            'number'             => 'number',
            'slider'             => 'range',
            'colorpicker'        => 'color',
            'date'               => 'date',
            'rte'                => 'rich_text',
            'mason'              => 'rich_text',
            'toggle'             => 'toggle',
            'select'             => 'select',
            'radio'              => 'radio',
            'selectable_buttons' => 'buttons',
            'multi_select'       => 'multi_select',
            'checkboxes'         => 'checkboxes',
            'file'               => 'file',
            'file_grid'          => 'repeater',
            'grid'               => 'repeater',
            'relationship'       => 'relationship',
            'member'             => 'text',
        ][$spec['type'] ?? ''] ?? null;
    }

    /**
     * A plain partial for a list of fields: each shown when it has a value, in order. Inside a
     * repeater's loop, $loop names it (row values are referenced by their column handles).
     */
    private static function partialFields(array $fields, string $loop): string
    {
        $out = '';
        foreach ($fields as $f) {
            $h = $f['handle'];
            $cls = 'caravan-layout__' . $h;
            switch ($f['kind']) {
                case 'toggle':
                case 'color':
                    break; // settings for a site's own template, not content to show
                case 'rich_text':
                    $out .= "{if {$h}}<div class=\"{$cls}\">{brick:{$h}}</div>{/if}\n";
                    break;
                case 'url':
                    $out .= "{if {$h}}<p class=\"{$cls}\"><a href=\"{brick:{$h}}\">{brick:{$h}}</a></p>{/if}\n";
                    break;
                case 'file':
                    $out .= ($f['settings']['allowedTypes'] ?? 'all') === 'image'
                        ? "{if {$h}}<img class=\"{$cls}\" src=\"{brick:{$h}}\" alt=\"{brick:{$h}:title}\" loading=\"lazy\" style=\"max-width:100%;height:auto\">{/if}\n"
                        : "{if {$h}}<p class=\"{$cls}\"><a href=\"{brick:{$h}}\">{brick:{$h}:title}</a></p>{/if}\n";
                    break;
                case 'repeater':
                    $out .= "<div class=\"{$cls}\">{brick:{$h}}<div class=\"{$cls}-row\">\n" . self::partialFields($f['settings']['columns'], $h) . "</div>{/brick:{$h}}</div>\n";
                    break;
                case 'relationship':
                    $out .= "<ul class=\"{$cls}\">{brick:{$h}}<li><a href=\"{brick:url}\">{brick:title}</a></li>{/brick:{$h}}</ul>\n";
                    break;
                default:
                    $tag = $loop === '' && preg_match('/(^|_)(heading|title|headline)$/', $h) ? 'h2' : 'div';
                    $out .= "{if {$h}}<{$tag} class=\"{$cls}\">{brick:{$h}}</{$tag}>{/if}\n";
            }
        }

        return $out;
    }
}
