<?php

namespace BisonDigital\Caravan\Import;

use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Plan\Plan;

/**
 * `caravan:import --dry-run`: validates every record against the plan and writes nothing
 * (no job, no identity rows, no files). It can run before the structure exists, so it
 * checks the bundle's own consistency rather than EE IDs:
 *
 * - media files exist under --media-from and match their sha256;
 * - references (media, entries, users, terms) point at IDs present in the bundle;
 * - option values are among the planned choices; dates parse;
 * - everything the plan creates, and how many records each phase would import.
 */
final class DryRun
{
    private BundleReader $bundle;
    private Plan $plan;
    private ?string $mediaFrom;
    private Report $report;
    /** @var array<string, array<string, true>> */
    private array $ids = [];

    public function __construct(BundleReader $bundle, Plan $plan, ?string $mediaFrom)
    {
        $this->bundle = $bundle;
        $this->plan = $plan;
        $this->mediaFrom = $mediaFrom;
        $this->report = new Report();
    }

    public function run(): Report
    {
        $r = $this->report;
        $r->count('structure', 'channels', count($this->plan->channels()));
        $r->count('structure', 'category groups', count($this->plan->categoryGroups()));
        $r->count('structure', 'fields', count($this->plan->fieldSpecs()));

        foreach (['users.ndjson' => 'user', 'media.ndjson' => 'media', 'terms.ndjson' => 'term'] as $file => $kind) {
            $c = $this->bundle->cursor($file);
            while (($rec = $c->next()) !== null) {
                $this->ids[$kind][$kind === 'term' ? $rec['taxonomy'] . ':' . $rec['id'] : (string) $rec['id']] = true;
                if ($kind === 'media') {
                    $this->media($rec);
                }
            }
        }
        foreach ($this->plan->channels() as $c) {
            $cursor = $this->bundle->cursor('content/' . $c['post_type'] . '.ndjson');
            while (($e = $cursor->next()) !== null) {
                $this->ids['entry'][(string) $e['id']] = true;
            }
        }
        $r->count('members', 'would map', count($this->ids['user'] ?? []));
        $r->count('categories', 'would import', count($this->ids['term'] ?? []));

        foreach ($this->plan->channels() as $c) {
            $specs = [];
            foreach ($c['field_groups'] as $key) {
                foreach ($this->plan->fieldGroup($key)['fields'] ?? [] as $spec) {
                    if (Plan::imports($spec)) {
                        $specs[] = $spec;
                    }
                }
            }
            $cursor = $this->bundle->cursor('content/' . $c['post_type'] . '.ndjson');
            while (($e = $cursor->next()) !== null) {
                $r->count('entries', 'would import ' . $c['post_type']);
                if (! empty($e['author']) && ! isset($this->ids['user'][(string) $e['author']])) {
                    $r->note('unresolved references', 'author');
                }
                foreach ((array) ($e['terms'] ?? []) as $tax => $termIds) {
                    foreach ((array) $termIds as $t) {
                        if (! isset($this->ids['term'][$tax . ':' . $t])) {
                            $r->note('unresolved references', "category ({$tax})");
                        }
                    }
                }
                if (! empty($e['featured_media']) && ! isset($this->ids['media'][(string) $e['featured_media']])) {
                    $r->note('unresolved references', 'featured image');
                }
                foreach ($specs as $spec) {
                    $this->check($spec, $this->value($spec['source'], $e));
                }
            }
        }

        return $r;
    }

    private function media(array $m): void
    {
        if ($this->mediaFrom === null) {
            return;
        }
        $path = rtrim($this->mediaFrom, '/') . '/' . ltrim((string) $m['relative_path'], '/');
        if (! is_file($path)) {
            $this->report->note('missing media', (string) $m['relative_path']);
        } elseif (! empty($m['sha256']) && hash_file('sha256', $path) !== $m['sha256']) {
            $this->report->note('media checksum mismatch (imported anyway)', (string) $m['relative_path']);
        } else {
            $this->report->count('media', 'found and verified');
        }
    }

    private function value(array $source, array $entry)
    {
        if (isset($source['core'])) {
            return null; // core values are plain WordPress properties: nothing to validate
        }
        return isset($source['part']) ? null : self::walk((array) ($entry['fields'] ?? []), (array) $source['path']);
    }

    /** Value object at a path: the first name in $fields, then through each group's value. */
    private static function walk(array $fields, array $path)
    {
        $node = null;
        foreach ($path as $i => $name) {
            $node = $i === 0 ? ($fields[$name] ?? null) : (is_array($node['value'] ?? null) ? ($node['value'][$name] ?? null) : null);
            if ($node === null) {
                return null;
            }
        }

        return $node;
    }

    private function check(array $spec, $node): void
    {
        if (! is_array($node) || ! array_key_exists('value', $node) || $node['value'] === null) {
            return;
        }
        $value = $node['value'];
        $name = $spec['name'];
        if (! empty($node['unrecognized'])) {
            $this->report->note('fallbacks', "{$name}: unrecognized value kept as JSON");
        }

        switch ($spec['type']) {
            case 'select':
            case 'radio':
            case 'selectable_buttons':
            case 'multi_select':
            case 'checkboxes':
                $choices = array_map('strval', array_keys((array) ($spec['settings']['choices'] ?? [])));
                foreach ((array) $value as $v) {
                    if ($choices && ! in_array((string) $v, $choices, true)) {
                        $this->report->note('values not among the field\'s choices', "{$name}: {$v}");
                    }
                }
                break;
            case 'date':
                if (is_string($value) && $value !== '' && strtotime($value) === false) {
                    $this->report->note('dates that do not parse', "{$name}: {$value}");
                }
                break;
            case 'file':
            case 'file_grid':
                foreach ((array) $value as $id) {
                    if ($id && ! isset($this->ids['media'][(string) $id])) {
                        $this->report->note('unresolved references', "media in {$name}");
                    }
                }
                break;
            case 'relationship':
                foreach ((array) $value as $id) {
                    if (is_int($id) && ! isset($this->ids['entry'][(string) $id])) {
                        $this->report->note('unresolved references', "entry in {$name}");
                    }
                }
                break;
            case 'grid':
                foreach ((array) $value as $row) {
                    foreach ($spec['columns'] ?? [] as $col) {
                        if (! isset($col['source']['part'])) {
                            $this->check($col, self::walk((array) $row, (array) $col['source']['path']));
                        }
                    }
                }
                break;
            case 'fluid_field':
                $layouts = array_column($spec['layouts'] ?? [], 'name');
                foreach ((array) $value as $row) {
                    if (! in_array($row['layout'] ?? '', $layouts, true)) {
                        $this->report->note('flexible content rows skipped (layout not in the plan)', $name . ':' . ($row['layout'] ?? '?'));
                    }
                }
                break;
        }
    }
}
