<?php

namespace BisonDigital\Caravan\Import;

use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Plan\Plan;

/**
 * One EE snippet per WordPress menu other than the main one (plan.menus.snippets): a `<ul>` of
 * the menu's items with their new URLs, nesting kept, as `{caravan_menu_<menu name>}`. The main
 * menu needs none: Structure's nav is built from it.
 *
 * Items whose entry was not imported, or that have no URL, are left out (the report lists them).
 * Same rule as the starter templates: a snippet someone has edited is never updated or deleted.
 */
final class MenuSnippets
{
    private Context $ctx;

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
    }

    public static function enabled(Plan $plan): bool
    {
        return ! empty(((array) $plan->get('menus', []))['snippets']);
    }

    /**
     * Snippets the plan would create.
     *
     * @return array<int, array{key: string, menu: string, locations: string[], name: string}>
     */
    public static function planned(Plan $plan, BundleReader $bundle): array
    {
        if (! self::enabled($plan) || ! $bundle->hasFile('menus.ndjson')) {
            return [];
        }
        $main = (array) ($plan->get('structure')['main_menu'] ?? []);
        $mainOn = ! empty($plan->get('structure')['enabled']) && StructureTree::available();
        $out = [];
        $used = [];
        $cursor = $bundle->cursor('menus.ndjson');
        while (($m = $cursor->next()) !== null) {
            if (! $m['items'] || ($mainOn && $main && (string) $main['id'] === (string) $m['id'] && ($main['source'] ?? '') === $m['source'])) {
                continue;
            }
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $m['name'])), '_') ?: 'menu';
            $name = mb_substr('caravan_menu_' . $slug, 0, 44);
            if (isset($used[$name])) {
                $name .= '_' . $m['id'];
            }
            $used[$name] = true;
            $out[] = ['key' => $m['source'] . ':' . $m['id'], 'menu' => (string) $m['name'], 'locations' => (array) $m['locations'], 'name' => $name];
        }
        $cursor->close();

        return $out;
    }

    /** The phase. */
    public function build(): void
    {
        $planned = self::planned($this->ctx->plan, $this->ctx->bundle);
        if (! $planned) {
            return;
        }
        $menus = [];
        foreach ((new MenuReport($this->ctx))->build() as $m) {
            $menus[$m['source'] . ':' . $m['id']] = $m;
        }
        foreach ($planned as $p) {
            if (isset($menus[$p['key']])) {
                $this->write($p['key'], $p['name'], self::html($menus[$p['key']]['items']));
            }
        }
    }

    /** Nested `<ul>` from MenuReport items (each with depth, label, new_url, target, flags). */
    public static function html(array $items): string
    {
        $out = '';
        $depth = -1;
        foreach ($items as $i) {
            if (($i['new_url'] ?? null) === null || $i['new_url'] === '') {
                continue;
            }
            $d = min((int) ($i['depth'] ?? 0), $depth + 1);
            if ($d > $depth) {
                $out .= str_repeat('  ', $d) . "<ul>\n";
            } else {
                $out .= str_repeat('  ', $d + 1) . "</li>\n";
                for ($x = $depth; $x > $d; $x--) {
                    $out .= str_repeat('  ', $x) . "</ul>\n" . str_repeat('  ', $x) . "</li>\n";
                }
            }
            $target = ! empty($i['target']) ? ' target="' . htmlspecialchars((string) $i['target'], ENT_QUOTES) . '"' : '';
            $out .= str_repeat('  ', $d + 1) . '<li><a href="' . htmlspecialchars((string) $i['new_url'], ENT_QUOTES) . '"' . $target . '>' . htmlspecialchars(trim((string) $i['label']), ENT_QUOTES) . '</a>';
            $out .= "\n";
            $depth = $d;
        }
        if ($depth < 0) {
            return '';
        }
        for ($x = $depth; $x >= 0; $x--) {
            $out .= str_repeat('  ', $x + 1) . "</li>\n" . str_repeat('  ', $x) . "</ul>\n";
        }

        return $out;
    }

    private function write(string $key, string $name, string $html): void
    {
        $data = "{!-- WordPress menu, written by Caravan. Edit freely: once changed, Caravan leaves it alone. --}\n" . $html;
        $id = (int) $this->ctx->map->eeId('snippet', $key);
        if ($id) {
            $s = ee('Model')->get('Snippet', $id)->first();
            if (! $s) {
                $this->ctx->report->note('menu snippets', "{{$name}} was deleted after Caravan created it: not created again");

                return;
            }
            if (! self::unchanged($s, $this->hash($key))) {
                $this->ctx->report->note('menu snippets', "{{$name}} was edited after Caravan created it: left as it is");

                return;
            }
            if ($s->snippet_contents === $data) {
                return;
            }
            $s->snippet_contents = $data;
            $s->edit_date = ee()->localize->now;
            $s->save();
            $this->ctx->map->record('snippet', $key, 'snippet', $id, true, ['hash' => md5($data), 'name' => $name]);
            $this->ctx->report->count('menus', 'menu snippets updated');

            return;
        }
        if (ee('Model')->get('Snippet')->filter('snippet_name', $name)->filter('site_id', 'IN', [0, $this->ctx->siteId])->count()) {
            $this->ctx->report->note('menu snippets', "a snippet {{$name}} already exists and is not Caravan's: left as it is");

            return;
        }
        $s = ee('Model')->make('Snippet', ['site_id' => $this->ctx->siteId, 'snippet_name' => $name, 'snippet_contents' => $data, 'edit_date' => ee()->localize->now]);
        $result = $s->validate();
        if (! $result->isValid()) {
            $this->ctx->report->note('menu snippets', "{{$name}} not created: " . implode('; ', array_map(fn ($e) => implode(' ', (array) $e), $result->getAllErrors())));

            return;
        }
        $s->save();
        $this->ctx->map->record('snippet', $key, 'snippet', (int) $s->snippet_id, true, ['hash' => md5($data), 'name' => $name]);
        $this->ctx->report->count('menus', 'menu snippets created');
    }

    private function hash(string $key): ?string
    {
        foreach ($this->ctx->map->rows('snippet') as $row) {
            if ($row['source_id'] === $key) {
                return $row['meta']['hash'] ?? null;
            }
        }

        return null;
    }

    public static function unchanged($snippet, ?string $hash): bool
    {
        if ($hash === null || md5((string) $snippet->snippet_contents) !== $hash) {
            return false;
        }
        $path = $snippet->getFilePath();

        return ! ($path && is_file($path) && md5((string) file_get_contents($path)) !== $hash);
    }

    /** @param array[] $rows identity rows of kind snippet */
    public static function undo(array $rows, callable $log): void
    {
        $deleted = 0;
        foreach ($rows as $row) {
            $s = $row['created_by_caravan'] ? ee('Model')->get('Snippet', $row['ee_id'])->first() : null;
            if (! $s) {
                continue;
            }
            if (! self::unchanged($s, $row['meta']['hash'] ?? null)) {
                $log("Kept snippet {{$s->snippet_name}}: it was edited after Caravan created it");
                continue;
            }
            $s->delete();
            $deleted++;
        }
        if ($deleted) {
            $log(sprintf('Deleted %d menu snippets', $deleted));
        }
    }
}
