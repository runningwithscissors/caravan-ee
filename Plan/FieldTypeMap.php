<?php

namespace BisonDigital\Caravan\Plan;

/**
 * Turns ACF field definitions (schema.json) into EE field specs for the plan.
 *
 * A spec is a plain array, so the plan file can be read and edited by hand:
 *
 *   name, label, type        EE short name, label, fieldtype
 *   source                   where the value comes from in an entry's `fields`:
 *                            {path: [names…]} and, for link parts, {part: url|title|target}
 *   acf_type, acf_key        what it was in WordPress
 *   settings                 type-specific (choices, multiple, post_types, max…)
 *   fallback                 null, or why a lossy mapping was used (reported)
 *   columns                  grid only: column specs (source paths relative to a row)
 *   layouts                  fluid only: [{name, label, group, fields: [specs]}]
 *
 * Containers EE cannot hold where they appear (a repeater inside a repeater, a
 * flexible-content field inside a Grid…) become a textarea holding JSON, with a fallback
 * reason, so no value is ever dropped silently.
 */
final class FieldTypeMap
{
    /** Contexts a field can appear in. */
    public const TOP = 'top';
    public const COLUMN = 'column';
    public const LAYOUT = 'layout';

    /** EE fieldtypes accepted as Grid columns. */
    private const GRID_COLUMN_TYPES = [
        'text', 'textarea', 'rte', 'file', 'relationship', 'date', 'toggle', 'select',
        'multi_select', 'checkboxes', 'radio', 'email_address', 'url', 'number', 'colorpicker',
    ];

    /** ACF types that hold no value. */
    private const VALUELESS = ['message', 'tab', 'accordion'];

    /** Scalar ACF type → EE type. */
    private const SIMPLE = [
        'text'             => 'text',
        'textarea'         => 'textarea',
        'wysiwyg'          => 'rte',
        'email'            => 'email_address',
        'url'              => 'url',
        'number'           => 'number',
        'range'            => 'slider',
        'true_false'       => 'toggle',
        'checkbox'         => 'checkboxes',
        'radio'            => 'radio',
        'button_group'     => 'selectable_buttons',
        'color_picker'     => 'colorpicker',
        'oembed'           => 'url',
        'date_picker'      => 'date',
        'date_time_picker' => 'date',
        'time_picker'      => 'text',
        'image'            => 'file',
        'file'             => 'file',
        'relationship'     => 'relationship',
        'post_object'      => 'relationship',
        'page_link'        => 'relationship',
        'user'             => 'member',
        'google_map'       => 'textarea',
    ];

    /** @var callable(string, string): string  Allocates a unique EE short name from a hint. */
    private $allocate;

    /**
     * @param callable(string, string): string $allocate (hint, context) → unique name
     */
    public function __construct(callable $allocate)
    {
        $this->allocate = $allocate;
    }

    /**
     * Specs for one ACF field definition (zero, one or several: groups and links flatten).
     *
     * @param array    $def     ACF field definition from schema.json
     * @param string[] $path    Value path of the parent (names), [] at the top
     * @param string   $prefix  Name prefix from flattened parents ('' at the top)
     * @param string   $context TOP, COLUMN or LAYOUT
     * @return array[]
     */
    public function specs(array $def, array $path, string $prefix, string $context): array
    {
        $type = (string) ($def['type'] ?? '');
        $name = (string) ($def['name'] ?? '');
        $config = (array) ($def['config'] ?? []);
        $here = array_merge($path, [$name]);
        $hint = $prefix === '' ? $name : $prefix . '_' . $name;

        if ($name === '' || in_array($type, self::VALUELESS, true)) {
            return [];
        }

        $base = [
            'label'    => (string) ($def['label'] ?? $name),
            'acf_type' => $type,
            'acf_key'  => (string) ($def['key'] ?? ''),
            'source'   => ['path' => $here],
            'required' => ! empty($def['required']),
            'instructions' => (string) ($def['instructions'] ?? ''),
            'fallback' => null,
        ];

        switch ($type) {
            case 'password':
                return [$base + ['name' => null, 'type' => null, 'skip' => 'password values are never exported']];

            case 'taxonomy':
                if (! empty($config['save_terms'])) {
                    return [$base + ['name' => null, 'type' => null, 'skip' => 'saves terms: already imported as the entry\'s categories']];
                }

                return [$this->spec($base, $hint, 'text', $context, ['taxonomy' => $config['taxonomy'] ?? null], 'ACF taxonomy field without "save terms": stored as pipe-separated category URL titles')];

            case 'group':
            case 'clone':
                // A seamless clone never appears here (the WordPress export flattens it); a clone with
                // display "group" behaves like a group.
                $out = [];
                foreach ((array) ($def['sub_fields'] ?? []) as $sub) {
                    $out = array_merge($out, $this->specs($sub, $here, $hint, $context));
                }

                return $out;

            case 'link':
                $out = [];
                foreach (['url' => 'URL', 'title' => 'Title', 'target' => 'Target'] as $part => $label) {
                    $spec = $this->spec($base, $hint . '_' . $part, $part === 'url' ? 'url' : 'text', $context, [], null);
                    $spec['label'] = $base['label'] . ' ' . $label;
                    $spec['source']['part'] = $part;
                    $out[] = $spec;
                }

                return $out;

            case 'select':
                return [$this->spec($base, $hint, ! empty($config['multiple']) ? 'multi_select' : 'select', $context, ['choices' => (array) ($config['choices'] ?? [])], null)];

            case 'checkbox':
            case 'radio':
            case 'button_group':
                return [$this->spec($base, $hint, self::SIMPLE[$type], $context, ['choices' => (array) ($config['choices'] ?? [])], null)];

            case 'gallery':
                if ($context === self::COLUMN) {
                    return [$this->json($base, $hint, $context, 'gallery inside a repeater: a Grid column holds one file')];
                }

                return [$this->spec($base, $hint, 'file_grid', $context, ['max' => (int) ($config['max'] ?? 0)], null)];

            case 'image':
            case 'file':
                return [$this->spec($base, $hint, 'file', $context, ['content_type' => $type === 'image' ? 'image' : 'all'], null)];

            case 'relationship':
            case 'post_object':
            case 'page_link':
                $multiple = $type === 'relationship' || ! empty($config['multiple']);
                $settings = [
                    'post_types' => array_values(array_filter((array) ($config['post_type'] ?? []))),
                    'multiple'   => $multiple,
                    'max'        => $multiple ? (int) ($config['max'] ?? 0) : 1,
                ];
                $fallback = $type === 'page_link' ? 'page links to archive URLs cannot be related and are reported' : null;

                return [$this->spec($base, $hint, 'relationship', $context, $settings, $fallback)];

            case 'user':
                if ($context === self::COLUMN) {
                    return [$this->spec($base, $hint, 'text', $context, [], 'user inside a repeater: member IDs stored as text')];
                }

                return [$this->spec($base, $hint, 'member', $context, ['multiple' => ! empty($config['multiple'])], null)];

            case 'number':
                return [$this->spec($base, $hint, 'number', $context, ['min' => $config['min'] ?? null, 'max' => $config['max'] ?? null, 'step' => $config['step'] ?? null], null)];

            case 'range':
                if ($context === self::COLUMN) {
                    return [$this->spec($base, $hint, 'number', $context, ['min' => $config['min'] ?? null, 'max' => $config['max'] ?? null], null)];
                }

                return [$this->spec($base, $hint, 'slider', $context, ['min' => $config['min'] ?? 0, 'max' => $config['max'] ?? 100, 'step' => $config['step'] ?? 1], null)];

            case 'google_map':
                return [$this->json($base, $hint, $context, 'EE has no map field: the stored location object is kept as JSON')];

            case 'repeater':
                if ($context === self::COLUMN) {
                    return [$this->json($base, $hint, $context, 'repeater inside a repeater: Grid cannot nest')];
                }
                $columns = [];
                $taken = [];
                foreach ((array) ($def['sub_fields'] ?? []) as $sub) {
                    foreach ($this->columnSpecs($sub, [], '') as $col) {
                        $col['name'] = self::uniqueLocal($col['name'], $taken);
                        $columns[] = $col;
                    }
                }
                $spec = $this->spec($base, $hint, 'grid', $context, ['min_rows' => (int) ($config['min'] ?? 0), 'max_rows' => (int) ($config['max'] ?? 0)], null);
                $spec['columns'] = $columns;

                return [$spec];

            case 'flexible_content':
                if ($context !== self::TOP) {
                    return [$this->json($base, $hint, $context, 'flexible content nested in another container: EE Fluid fields cannot nest')];
                }
                $spec = $this->spec($base, $hint, 'fluid_field', $context, [], null);
                $spec['layouts'] = [];
                foreach ((array) ($def['layouts'] ?? []) as $layout) {
                    $lname = (string) ($layout['name'] ?? '');
                    $fields = [];
                    foreach ((array) ($layout['sub_fields'] ?? []) as $sub) {
                        $fields = array_merge($fields, $this->specs($sub, [], $spec['name'] . '_' . $lname, self::LAYOUT));
                    }
                    $spec['layouts'][] = [
                        'name'   => $lname,
                        'label'  => (string) ($layout['label'] ?? $lname),
                        'group'  => ['short_name' => $spec['name'] . '_' . $lname, 'title' => $base['label'] . ': ' . ($layout['label'] ?? $lname)],
                        'fields' => $fields,
                    ];
                }

                return [$spec];
        }

        if (isset(self::SIMPLE[$type])) {
            return [$this->spec($base, $hint, self::SIMPLE[$type], $context, [], null)];
        }

        return [$this->json($base, $hint, $context, "unknown ACF field type \"{$type}\": the stored value is kept as JSON")];
    }

    /**
     * Column specs for one repeater sub-field. Groups and links flatten into columns;
     * anything a Grid column cannot be becomes JSON text.
     */
    private function columnSpecs(array $def, array $path, string $prefix): array
    {
        $type = (string) ($def['type'] ?? '');
        $name = (string) ($def['name'] ?? '');
        $hint = $prefix === '' ? $name : $prefix . '_' . $name;

        if ($type === 'group' || $type === 'clone') {
            $out = [];
            foreach ((array) ($def['sub_fields'] ?? []) as $sub) {
                $out = array_merge($out, $this->columnSpecs($sub, array_merge($path, [$name]), $hint));
            }

            return $out;
        }

        // Column names are local to the Grid: allocate them without touching the global
        // field-name pool, then let specs() build the rest with a pass-through allocator.
        $local = new self(static fn (string $h, string $c) => self::shortName($h));
        $specs = $local->specs($def, $path, $prefix, self::COLUMN);
        foreach ($specs as &$spec) {
            if (($spec['type'] ?? null) !== null && ! in_array($spec['type'], self::GRID_COLUMN_TYPES, true)) {
                $spec = $local->json($spec, $spec['name'] ?? $hint, self::COLUMN, "{$spec['type']} is not available as a Grid column");
            }
        }

        return $specs;
    }

    private function spec(array $base, string $hint, string $type, string $context, array $settings, ?string $fallback): array
    {
        return array_merge($base, [
            'name'     => ($this->allocate)($hint, $context),
            'type'     => $type,
            'settings' => $settings,
            'fallback' => $fallback ?? $base['fallback'],
        ]);
    }

    private function json(array $base, string $hint, string $context, string $why): array
    {
        $spec = $this->spec($base, $hint, 'textarea', $context, ['json' => true], $why);
        unset($spec['columns'], $spec['layouts'], $spec['skip']);

        return $spec;
    }

    /**
     * Normalize a hint to an EE short name: lowercase a-z0-9_, at most 32 characters
     * (long names keep a short hash so they stay unique and stable).
     */
    public static function shortName(string $hint): string
    {
        $name = strtolower(preg_replace('/[^A-Za-z0-9_]+/', '_', $hint));
        $name = trim(preg_replace('/_+/', '_', $name), '_');
        if ($name === '' || ctype_digit($name[0])) {
            $name = 'f_' . $name;
        }
        if (strlen($name) > 32) {
            $name = rtrim(substr($name, 0, 25), '_') . '_' . substr(md5($name), 0, 6);
        }

        return $name;
    }

    /**
     * @param array<string, true> $taken
     */
    private static function uniqueLocal(string $name, array &$taken): string
    {
        $candidate = $name;
        for ($i = 2; isset($taken[$candidate]); $i++) {
            $candidate = self::shortName($name . '_' . $i);
        }
        $taken[$candidate] = true;

        return $candidate;
    }
}
