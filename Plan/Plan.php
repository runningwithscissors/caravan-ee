<?php

namespace BisonDigital\Caravan\Plan;

/**
 * The plan file (caravan-plan.json): load, validate, save, hash, iterate.
 *
 * JSON, pretty-printed with stable key order, so it diffs cleanly and can be edited by
 * hand. (Not YAML: a YAML library vendored by two add-ons collides in EE, which has no
 * autoloader isolation.)
 */
final class Plan
{
    public const VERSION = 1;

    private array $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public static function defaultPath(string $bundlePath): string
    {
        $bundlePath = rtrim($bundlePath, '/');

        return preg_replace('/\.zip$/i', '', $bundlePath) . '.caravan-plan.json';
    }

    public static function load(string $path): self
    {
        $raw = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($data)) {
            throw new PlanConflict(["{$path} is not a readable JSON plan" . (json_last_error() ? ': ' . json_last_error_msg() : '')]);
        }
        $plan = new self($data);
        $plan->validate();

        return $plan;
    }

    public function save(string $path): void
    {
        if (file_put_contents($path, $this->json()) === false) {
            throw new \RuntimeException("Cannot write the plan to {$path}");
        }
    }

    public function json(): string
    {
        return json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** Identifies the decisions an import ran with. */
    public function hash(): string
    {
        return substr(hash('sha256', $this->json()), 0, 16);
    }

    public function data(): array
    {
        return $this->data;
    }

    public function sourceSite(): string
    {
        return (string) ($this->data['source']['site'] ?? '');
    }

    /** @return array[] channels to import */
    public function channels(): array
    {
        return array_values(array_filter($this->data['channels'] ?? [], fn ($c) => ! empty($c['import'])));
    }

    public function channel(string $postType): ?array
    {
        foreach ($this->channels() as $c) {
            if ($c['post_type'] === $postType) {
                return $c;
            }
        }

        return null;
    }

    /** @return array[] */
    public function categoryGroups(): array
    {
        return array_values(array_filter($this->data['category_groups'] ?? [], fn ($g) => ! empty($g['import'])));
    }

    /** @return array[] field groups used by at least one imported channel */
    public function fieldGroups(): array
    {
        $used = [];
        foreach ($this->channels() as $c) {
            foreach ($c['field_groups'] as $key) {
                $used[$key] = true;
            }
        }

        return array_values(array_filter($this->data['field_groups'] ?? [], fn ($g) => isset($used[$g['key']])));
    }

    public function fieldGroup(string $key): ?array
    {
        foreach ($this->data['field_groups'] ?? [] as $g) {
            if ($g['key'] === $key) {
                return $g;
            }
        }

        return null;
    }

    public function get(string $key, $default = null)
    {
        return $this->data[$key] ?? $default;
    }

    /**
     * Every field spec that becomes an EE channel field, including the fields inside
     * Fluid layouts, with the field group it belongs to.
     *
     * @return array<int, array{group: string, spec: array, layout_of: ?string}>
     */
    public function fieldSpecs(): array
    {
        $out = [];
        foreach ($this->fieldGroups() as $group) {
            foreach ($group['fields'] as $spec) {
                if (! self::imports($spec)) {
                    continue; // skipped (password, taxonomy that saves terms…)
                }
                foreach ($spec['layouts'] ?? [] as $layout) {
                    foreach ($layout['fields'] as $inner) {
                        if (self::imports($inner)) {
                            $out[] = ['group' => $layout['group']['short_name'], 'spec' => $inner, 'layout_of' => $spec['key']];
                        }
                    }
                }
                $out[] = ['group' => $group['key'], 'spec' => $spec, 'layout_of' => null];
            }
        }

        return $out;
    }

    /**
     * Whether a field spec becomes an EE field: it has a type (skipped types have none) and
     * was not switched off in the plan ("import": false).
     */
    public static function imports(array $spec): bool
    {
        return ! empty($spec['type']) && ($spec['import'] ?? true) !== false;
    }

    /**
     * Basic structural checks, so a hand-edit mistake fails before anything is written.
     */
    public function validate(): void
    {
        $problems = [];
        if ((int) ($this->data['caravan_plan'] ?? 0) !== self::VERSION) {
            $problems[] = 'caravan_plan must be ' . self::VERSION;
        }
        foreach (['source', 'statuses', 'members', 'upload_destination', 'category_groups', 'channels', 'field_groups'] as $key) {
            if (! isset($this->data[$key]) || ! is_array($this->data[$key])) {
                $problems[] = "\"{$key}\" is missing";
            }
        }
        if (! in_array($this->data['members']['strategy'] ?? '', ['match-or-assign', 'match-or-create'], true)) {
            $problems[] = 'members.strategy must be match-or-assign or match-or-create';
        }
        $names = [];
        foreach ($this->fieldSpecs() as $item) {
            $name = (string) ($item['spec']['name'] ?? '');
            if (! preg_match('/^[a-z0-9_]{1,32}$/', $name)) {
                $problems[] = "field {$item['spec']['key']}: short name \"{$name}\" must be 1–32 of a-z 0-9 _";
            }
            if (isset($names[$name]) && $names[$name] !== $item['spec']['key']) {
                $problems[] = "field short name \"{$name}\" is used twice";
            }
            $names[$name] = $item['spec']['key'];
        }
        foreach ($this->channels() as $c) {
            foreach ($c['field_groups'] as $key) {
                if ($this->fieldGroup($key) === null) {
                    $problems[] = "channel {$c['name']} uses unknown field group {$key}";
                }
            }
        }
        if ($problems) {
            throw new PlanConflict($problems);
        }
    }
}
