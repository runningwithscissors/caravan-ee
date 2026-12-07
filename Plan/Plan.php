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

    /** @var array<string, string>|null "post_type:id" → why, from skip_entries */
    private ?array $skipped = null;

    public function __construct(array $data)
    {
        $this->data = self::applyFlexible(self::applyBuilderLayout(self::applyBodyEditor($data)));
    }

    /**
     * content.flexible ("fluid" or "mason") decides what every flexible content field becomes: a
     * Fluid field (a field group per layout) or a Mason field (a brick per layout). The spec keeps
     * its layouts either way, so switching back and forth is lossless.
     */
    private static function applyFlexible(array $data): array
    {
        $choice = $data['content']['flexible'] ?? null;
        if (! in_array($choice, ['fluid', 'mason'], true)) {
            return $data;
        }
        foreach ($data['field_groups'] ?? [] as $g => $group) {
            foreach ($group['fields'] ?? [] as $f => $spec) {
                if (isset($spec['layouts']) && in_array($spec['type'] ?? null, ['fluid_field', 'mason'], true)) {
                    $data['field_groups'][$g]['fields'][$f]['type'] = $choice === 'mason' ? 'mason' : 'fluid_field';
                }
            }
        }

        return $data;
    }

    /**
     * content.body_editor ("rte" or "mason") decides the type of every body field (a spec whose
     * source is the post's content), so the plan has one place to choose it. Other fields keep
     * their own type.
     */
    /**
     * content.builder_layout ("pagecraft" or "none") switches the page-builder layout fields
     * (source core content_layout) on or off together.
     */
    private static function applyBuilderLayout(array $data): array
    {
        $layout = $data['content']['builder_layout'] ?? null;
        if (! in_array($layout, ['pagecraft', 'none'], true)) {
            return $data;
        }
        foreach ($data['field_groups'] ?? [] as $g => $group) {
            foreach ($group['fields'] ?? [] as $f => $spec) {
                if (($spec['source']['core'] ?? null) === 'content_layout') {
                    $data['field_groups'][$g]['fields'][$f]['import'] = $layout === 'pagecraft';
                }
            }
        }

        return $data;
    }

    private static function applyBodyEditor(array $data): array
    {
        $editor = $data['content']['body_editor'] ?? null;
        if (! in_array($editor, ['rte', 'mason'], true)) {
            return $data;
        }
        foreach ($data['field_groups'] ?? [] as $g => $group) {
            foreach ($group['fields'] ?? [] as $f => $spec) {
                if (($spec['source']['core'] ?? null) === 'content' && in_array($spec['type'] ?? null, ['rte', 'mason'], true)) {
                    $data['field_groups'][$g]['fields'][$f]['type'] = $editor;
                }
            }
        }

        return $data;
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
    /**
     * Category groups to create or reuse: switched on, and used by at least one imported
     * channel (a group whose channels are all off would be an orphan).
     */
    public function categoryGroups(): array
    {
        $used = [];
        foreach ($this->channels() as $c) {
            foreach ((array) ($c['category_groups'] ?? []) as $taxonomy) {
                $used[$taxonomy] = true;
            }
        }

        return array_values(array_filter($this->data['category_groups'] ?? [], fn ($g) => ! empty($g['import']) && isset($used[$g['taxonomy']])));
    }

    /**
     * The EE status for an entry's WordPress status. A password-protected entry that would be
     * open becomes password_protected.status ("closed" unless the plan says otherwise).
     */
    public function statusFor(array $entry): string
    {
        $status = $this->data['statuses'][$entry['status'] ?? ''] ?? 'closed';
        if (! empty($entry['password_protected']) && $status === 'open') {
            $status = (string) ($this->data['password_protected']['status'] ?? 'closed');
        }

        return $status;
    }

    /** Whether the plan leaves this entry out (skip_entries: WooCommerce's shop pages). */
    public function skips(array $entry): bool
    {
        if ($this->skipped === null) {
            $this->skipped = [];
            foreach ((array) ($this->data['skip_entries']['entries'] ?? []) as $s) {
                $this->skipped[(string) ($s['post_type'] ?? '') . ':' . (int) ($s['id'] ?? 0)] = (string) ($s['why'] ?? 'skip_entries in the plan');
            }
        }

        return isset($this->skipped[($entry['type'] ?? '') . ':' . (int) ($entry['id'] ?? 0)]);
    }

    /** Why the plan leaves this entry out. */
    public function skipReason(array $entry): string
    {
        return $this->skips($entry) ? $this->skipped[($entry['type'] ?? '') . ':' . (int) $entry['id']] : '';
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
                foreach ($spec['type'] === 'fluid_field' ? $spec['layouts'] ?? [] : [] as $layout) {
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
    /** Names of every EE field group the plan creates: field groups and Fluid layout groups. */
    private function fieldGroupNames(): array
    {
        $out = array_map(fn ($g) => mb_substr((string) $g['title'], 0, 50), $this->fieldGroups());
        foreach ($this->fieldSpecs() as $item) {
            foreach ($item['spec']['type'] === 'fluid_field' ? $item['spec']['layouts'] : [] as $layout) {
                $out[] = mb_substr((string) ($layout['group']['title'] ?? ''), 0, 50);
            }
        }

        return $out;
    }

    /** A content.* setting, with the default a plan written before it existed gets. */
    public function contentSetting(string $key): string
    {
        $defaults = ['builder_html' => 'clean', 'links' => 'rewrite', 'forms' => 'keep', 'body_editor' => 'rte', 'builder_layout' => 'none', 'flexible' => 'fluid'];

        return (string) ($this->data['content'][$key] ?? $defaults[$key] ?? '');
    }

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
        // EE requires these names to be unique (compared case-insensitively). Catch clashes
        // here, all at once, rather than one failed save at a time halfway through an import.
        $unique = [
            'channel title'       => array_map(fn ($c) => (string) $c['title'], array_filter($this->channels(), fn ($c) => empty($c['reuse_existing_id']))),
            'channel short name'  => array_map(fn ($c) => (string) $c['name'], $this->channels()),
            'category group name' => array_map(fn ($g) => (string) $g['name'], array_filter($this->categoryGroups(), fn ($g) => empty($g['reuse_existing_id']))),
            'field group name'    => $this->fieldGroupNames(),
        ];
        foreach ($unique as $what => $list) {
            $seen = [];
            foreach ($list as $name) {
                $k = mb_strtolower(trim($name));
                if ($k === '') {
                    $problems[] = "a {$what} is empty";
                } elseif (isset($seen[$k])) {
                    $problems[] = "{$what} \"{$name}\" is used twice: rename one in the plan";
                }
                $seen[$k] = true;
            }
        }
        $content = (array) ($this->data['content'] ?? []);
        if (! in_array($content['builder_html'] ?? 'clean', ['clean', 'keep'], true)) {
            $problems[] = 'content.builder_html must be clean or keep';
        }
        if (! in_array($content['links'] ?? 'rewrite', ['rewrite', 'keep'], true)) {
            $problems[] = 'content.links must be rewrite or keep';
        }
        if (! in_array($content['forms'] ?? 'keep', ['keep', 'remove'], true)) {
            $problems[] = 'content.forms must be keep or remove';
        }
        if (! in_array($content['body_editor'] ?? 'rte', ['rte', 'mason'], true)) {
            $problems[] = 'content.body_editor must be rte or mason';
        } elseif (($content['body_editor'] ?? 'rte') === 'mason' && ! \BisonDigital\Caravan\Import\Mason::installed()) {
            $problems[] = 'content.body_editor is mason, but the Mason add-on is not installed: install it or choose rte';
        }
        if (! in_array($content['flexible'] ?? 'fluid', ['fluid', 'mason'], true)) {
            $problems[] = 'content.flexible must be fluid or mason';
        } elseif (($content['flexible'] ?? 'fluid') === 'mason' && ! \BisonDigital\Caravan\Import\Mason::installed()) {
            $problems[] = 'content.flexible is mason, but the Mason add-on is not installed: install it or choose fluid';
        }
        if (! in_array($content['builder_layout'] ?? 'none', ['pagecraft', 'none'], true)) {
            $problems[] = 'content.builder_layout must be pagecraft or none';
        } elseif (($content['builder_layout'] ?? 'none') === 'pagecraft' && ! \BisonDigital\Caravan\Import\PageCraft::installed()) {
            $problems[] = 'content.builder_layout is pagecraft, but the PageCraft add-on is not installed: install it or choose none';
        }
        foreach ((array) ($this->data['seo']['fallbacks'] ?? []) as $source) {
            if (! isset(\BisonDigital\Caravan\Import\SeoImporter::FALLBACKS[$source])) {
                $problems[] = "seo.fallbacks: unknown source \"{$source}\" (known: " . implode(', ', array_keys(\BisonDigital\Caravan\Import\SeoImporter::FALLBACKS)) . ')';
            }
        }
        if (isset($this->data['comments'])) {
            foreach ((array) ($this->data['comments']['statuses'] ?? []) as $wp => $ee) {
                if ($ee !== null && ! in_array($ee, ['o', 'p', 'c', 's'], true)) {
                    $problems[] = "comments.statuses.{$wp} must be o, p, c, s or null (skip)";
                }
            }
        }
        if (! empty($this->data['structure']['enabled'])) {
            $types = array_column($this->channels(), 'post_type');
            foreach ((array) ($this->data['structure']['page_channels'] ?? []) as $t) {
                if (! in_array($t, $types, true)) {
                    $problems[] = "structure.page_channels: {$t} is not an imported channel";
                }
            }
            foreach ((array) ($this->data['structure']['listings'] ?? []) as $t => $page) {
                if (! in_array($t, $types, true) || ! is_numeric($page)) {
                    $problems[] = "structure.listings: {$t} must be an imported channel listed under a WordPress page ID";
                }
            }
        }
        foreach (['template_id', 'listing_template_id'] as $k) {
            $v = $this->data['structure'][$k] ?? 0;
            if ($v === 'starter') {
                if (empty($this->data['templates']['create'])) {
                    $problems[] = "structure.{$k} is \"starter\" but templates.create is off";
                }
            } elseif (! is_int($v) && ! ctype_digit((string) $v)) {
                $problems[] = "structure.{$k} must be a template ID, \"starter\" or 0";
            }
        }
        if (! empty($this->data['templates']['create']) && ! preg_match('/^[a-z0-9_-]{1,50}$/i', (string) ($this->data['templates']['group'] ?? ''))) {
            $problems[] = 'templates.group must be a template group name (letters, numbers, - and _)';
        }
        $pp = (string) ($this->data['password_protected']['status'] ?? 'closed');
        if (! in_array($pp, array_merge(['open', 'closed'], array_values((array) ($this->data['statuses'] ?? []))), true)) {
            $problems[] = "password_protected.status \"{$pp}\" must be open, closed or a status the plan maps to";
        }
        if ($problems) {
            throw new PlanConflict($problems);
        }
    }
}
