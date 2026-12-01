<?php

namespace BisonDigital\Caravan\Import;

/**
 * Every WordPress menu, resolved to the new site: for the report's Menus section and for
 * menus.json in the job directory, from which a developer can build footer or utility
 * navigation in templates.
 *
 * Structure's nav reproduces the main menu's pages; this flags what it will not: custom links,
 * items of other menus, labels that differ from the entry's title, entries hidden from
 * navigation, and items whose entry was not imported.
 */
final class MenuReport
{
    private Context $ctx;
    private UrlBuilder $urls;
    private LinkRewriter $links;

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
        $this->urls = new UrlBuilder($ctx);
        $this->links = new LinkRewriter($ctx);
    }

    /**
     * @return array<int, array<string, mixed>> menus with resolved items; [] for 1.0 bundles
     */
    public function build(): array
    {
        if (! $this->ctx->bundle->hasFile('menus.ndjson')) {
            return [];
        }
        $main = (array) ($this->ctx->plan->get('structure')['main_menu'] ?? []);
        $structureOn = ! empty($this->ctx->plan->get('structure')['enabled']) && StructureTree::available();
        $entries = $this->entries();

        $snippets = [];
        foreach (MenuSnippets::planned($this->ctx->plan, $this->ctx->bundle) as $sn) {
            $snippets[$sn['key']] = $sn['name'];
        }
        $out = [];
        $cursor = $this->ctx->bundle->cursor('menus.ndjson');
        while (($m = $cursor->next()) !== null) {
            $isMain = $main && (string) $main['id'] === (string) $m['id'] && ($main['source'] ?? '') === $m['source'];
            $items = [];
            $depth = [];
            foreach ($m['items'] as $item) {
                $parent = (string) $item['parent'];
                $depth[(string) $item['id']] = ($parent === '' || $parent === '0') ? 0 : ($depth[$parent] ?? 0) + 1;
                $items[] = ['depth' => $depth[(string) $item['id']]] + $this->item($item, $isMain, $structureOn, $entries);
            }
            $out[] = [
                'id'        => $m['id'],
                'source'    => $m['source'],
                'name'      => $m['name'],
                'locations' => $m['locations'],
                'main'      => $isMain,
                'snippet'   => $snippets[$m['source'] . ':' . $m['id']] ?? null,
                'items'     => $items,
            ];
        }
        $cursor->close();

        return $out;
    }

    /** Markdown for report.md. */
    public static function markdown(array $menus): string
    {
        if (! $menus) {
            return '';
        }
        $md = "## Menus\n\n";
        $md .= "Structure's navigation follows the main menu's pages. Other menus become EE snippets (below) when plan.menus.snippets is on; `menus.json` (Report screen downloads) has every item with its new URL.\n\n";
        foreach ($menus as $m) {
            $md .= sprintf("### %s (%s%s)%s\n\n", $m['name'], $m['source'], $m['locations'] ? ', ' . implode(', ', $m['locations']) : '', $m['main'] ? ' — main menu, in Structure' : '');
            if (! empty($m['snippet'])) {
                $md .= "In templates: `{" . $m['snippet'] . "}` (an EE snippet with these items and their new URLs).\n\n";
            }
            if (! $m['items']) {
                $md .= "No items.\n\n";
                continue;
            }
            $md .= "| Item | WordPress | New URL | Note |\n|---|---|---|---|\n";
            foreach ($m['items'] as $i) {
                $md .= sprintf("| %s%s | %s | %s | %s |\n", str_repeat('— ', (int) ($i['depth'] ?? 0)), self::cell($i['label']), self::cell((string) $i['wp_url']), self::cell((string) ($i['new_url'] ?? '—')), self::cell(implode('; ', $i['flags'])));
            }
            $md .= "\n";
        }

        return $md;
    }

    private function item(array $i, bool $isMain, bool $structureOn, array $entries): array
    {
        $flags = [];
        $new = null;
        switch ($i['kind']) {
            case 'entry':
                $e = $entries[(int) $i['object_id']] ?? null;
                $entryId = $e ? $this->ctx->map->eeId('entry', (string) $i['object_id']) : null;
                $channel = $e ? $this->ctx->plan->channel($e['type']) : null;
                if (! $entryId || ! $channel) {
                    $flags[] = 'entry not imported';
                    break;
                }
                $new = $this->urls->path($e, $channel, (int) $entryId);
                $title = (string) ee()->db->select('title')->where('entry_id', $entryId)->get('channel_titles')->row('title');
                if ($title !== '' && trim($i['label']) !== '' && mb_strtolower(trim($i['label'])) !== mb_strtolower($title)) {
                    $flags[] = "label differs from the entry title \"{$title}\"";
                }
                if ($structureOn && ee()->db->where(['entry_id' => (int) $entryId, 'hidden' => 'y'])->count_all_results('structure')) {
                    $flags[] = 'hidden from Structure navigation';
                }
                break;
            case 'home':
                $new = '/';
                break;
            case 'term':
                // The starter archive template's URL (TermArchives), as for links in content.
                [$new, $why] = $i['url'] ? $this->links->resolve((string) $i['url']) : [null, 'no URL'];
                if ($new === null) {
                    $flags[] = 'category archive: ' . ($why ?? 'needs a template');
                }
                break;
            case 'archive':
                [$new] = $i['url'] ? $this->links->resolve((string) $i['url']) : [null];
                if ($new === null) {
                    $flags[] = 'post type archive: needs a template';
                }
                break;
            default:
                $new = $i['url'];
                $flags[] = 'custom link';
                // A custom link to the old site: the same resolution as links in content.
                [$mapped, $why] = $i['url'] ? $this->links->resolve((string) $i['url']) : [null, null];
                if ($mapped !== null) {
                    $new = $mapped;
                } elseif ($why !== null) {
                    $flags[] = "points at the old site ({$why})";
                }
        }
        if (! $isMain && in_array($i['kind'], ['entry', 'home'], true)) {
            $flags[] = 'not in the main menu: build in templates';
        }

        return [
            'id'      => $i['id'],
            'parent'  => $i['parent'],
            'label'   => $i['label'],
            'kind'    => $i['kind'],
            'wp_url'  => $i['url'],
            'new_url' => $new,
            'target'  => $i['target'],
            'flags'   => $flags,
        ];
    }

    /** WordPress entry ID → the bundle record fields UrlBuilder needs (and its type). */
    private function entries(): array
    {
        $out = [];
        foreach ($this->ctx->plan->channels() as $c) {
            $cursor = $this->ctx->bundle->cursor('content/' . $c['post_type'] . '.ndjson');
            while (($e = $cursor->next()) !== null) {
                $out[(int) $e['id']] = array_intersect_key($e, array_flip(['id', 'type', 'slug', 'parent', 'terms', 'permalink', 'date_gmt']));
            }
            $cursor->close();
        }

        return $out;
    }

    private static function cell(string $s): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $s);
    }
}
