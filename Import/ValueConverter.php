<?php

namespace BisonDigital\Caravan\Import;

/**
 * Turns bundle values into the data each EE fieldtype expects when a ChannelEntry is saved.
 *
 * Formats confirmed in EE 7.5 source:
 *   file           "{file:ID:url}"                              (File_field::getFileModelForFieldData)
 *   relationship   ['data' => [entry ids]]                      (Relationship_ft::save/post_save)
 *   member         ['data' => [member ids]]                     (Member_ft extends Relationship_ft)
 *   grid/file_grid ['rows' => ['new_row_N' => ['col_id_X' => v]]]   (Grid_lib::save)
 *   fluid_field    ['fields' => ['new_field_N' => ['field_group_id_G' => ['field_id_F' => v]]]]
 *   date           Unix timestamp (+ field_dt_N timezone for fixed dates)
 *   checkboxes, multi_select   arrays of values
 *
 * References to other entries only resolve once every entry exists, so the converter has
 * two modes: pass 1 skips reference-bearing fields entirely, pass 2 converts only them.
 */
final class ValueConverter
{
    private Context $ctx;
    private ContentRewriter $rewriter;
    private ?MasonDoc $masonDoc = null;
    /** @var array<int, array<string, int>> field_id → col_name → col_id */
    private array $columns = [];
    private string $timezone;

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
        $this->rewriter = new ContentRewriter($ctx);
        $tz = (string) ($ctx->plan->get('source')['timezone'] ?? 'UTC');
        $this->timezone = self::timezoneName($tz);
    }

    /**
     * Does this spec (or anything inside it) hold references to other entries?
     */
    /** The page builder that made an entry ("elementor"…), from content.format "builder:…". */
    public static function builder(array $entry): ?string
    {
        $format = (string) ($entry['content']['format'] ?? '');

        return str_starts_with($format, 'builder:') ? substr($format, 8) : null;
    }

    private function cleanBuilder(string $html, string $builder): string
    {
        $r = BuilderHtml::clean($html, $builder);
        $s = $r['stats'];
        if ($s) {
            $this->ctx->report->count('content', 'page-builder entries cleaned');
            $this->ctx->report->count('content', 'page-builder bytes before cleaning', (int) $s['bytes_before']);
            $this->ctx->report->count('content', 'page-builder bytes after cleaning', (int) $s['bytes_after']);
            $this->ctx->report->count('content', 'page-builder wrappers unwrapped', (int) $s['unwrapped']);
        }

        return $r['html'];
    }

    /**
     * Body HTML → a Mason document (JSON), with media pointed at the imported files. Links to
     * other entries are rewritten in the references pass (LinkRewriter::rewriteMason), once
     * every entry has its address.
     */
    public function mason(string $html, string $field): string
    {
        $html = $this->rewriter->rewrite($html, $field);
        $this->masonDoc ??= new MasonDoc(Mason::fileUrls());

        return $this->masonValue($this->masonDoc->convert($html), $field);
    }

    /**
     * A body's blocks (bundle 1.3) → a Mason document with layout blocks as bricks (MasonBlocks):
     * each block's HTML prepared as a whole body is, bricks created on first use.
     */
    public function masonBlocks(array $blocks, string $field): string
    {
        $this->masonDoc ??= new MasonDoc(Mason::fileUrls());
        $removeForms = $this->ctx->plan->contentSetting('forms') === 'remove';
        $converter = new MasonBlocks(
            $this->masonDoc,
            function (string $html) use ($field, $removeForms): string {
                if ($removeForms) {
                    [$html, $removed] = Forms::remove($html);
                    $removed && $this->ctx->report->count('content', 'forms removed', $removed);
                }

                return $this->rewriter->rewrite($html, $field);
            },
            function (int $mediaId): ?string {
                $id = $mediaId > 0 ? $this->ctx->map->eeId('media', (string) $mediaId) : null;

                return $id ? '{file:' . $id . ':url}' : null;
            },
            fn (string $handle) => Mason::ensureBrick($this->ctx, $handle)
        );
        $r = $converter->convert($blocks);
        foreach ($r['stats']['bricks'] as $handle => $n) {
            $this->ctx->report->count('content', 'WordPress blocks as Mason bricks', $n);
            $this->ctx->report->count('Mason bricks', $handle, $n);
        }
        $r['stats']['media_missing'] && $this->ctx->report->note('unresolved references', 'media in ' . $field, $r['stats']['media_missing']);
        $r['stats']['embeds_in_text'] && $this->ctx->report->note('Mason', 'embeds inside columns or covers kept as links (rich text cannot hold a player)', $r['stats']['embeds_in_text']);

        return $this->masonValue($r, $field);
    }

    /**
     * Flexible content rows → a Mason document of bricks, one per row in order, each layout's
     * brick (MasonLayouts) holding the row's values in Mason's storage for each field kind.
     */
    private function masonLayouts(array $spec, array $rows, bool $refs): string
    {
        $layouts = [];
        foreach ($spec['layouts'] as $layout) {
            $layouts[$layout['name']] = $layout;
        }
        $content = [];
        foreach ($rows as $row) {
            $layout = $layouts[$row['layout'] ?? ''] ?? null;
            if (! $layout || ! empty($row['unrecognized'])) {
                $refs || $this->ctx->report->note('flexible content rows skipped (layout not in the plan)', $spec['name'] . ':' . ($row['layout'] ?? '?'));
                continue;
            }
            $values = [];
            foreach (MasonLayouts::handles($layout) as $key => $handle) {
                foreach ($layout['fields'] as $inner) {
                    if ($inner['key'] === $key) {
                        $values[$handle] = $this->masonFieldValue($inner, $this->fromFields($inner['source'], (array) ($row['fields'] ?? [])), $refs);
                    }
                }
            }
            $content[] = ['type' => 'masonBrick', 'attrs' => ['type' => MasonLayouts::handle($layout), 'v' => 1, 'values' => $values]];
        }
        if (! $content) {
            return '';
        }
        if (! $refs) {
            $this->ctx->report->count('content', 'flexible content rows as Mason bricks', count($content));
        }

        return json_encode(['type' => 'doc', 'schemaVersion' => MasonDoc::SCHEMA_VERSION, 'content' => $content], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** One brick field's value, as Mason stores its kind. */
    private function masonFieldValue(array $spec, $node, bool $refs)
    {
        $value = is_array($node) && array_key_exists('value', $node) ? $node['value'] : $node;
        switch (MasonLayouts::kind($spec)) {
            case 'rich_text':
                $html = is_string($value) ? $this->rewriter->rewrite($value, $spec['name']) : '';
                $this->masonDoc ??= new MasonDoc(Mason::fileUrls());
                $content = [];
                foreach (trim($html) !== '' ? $this->masonDoc->convert($html)['doc']['content'] : [] as $n) {
                    if (($n['type'] ?? '') === 'masonBrick') {
                        // Rich text inside a brick holds no bricks: an embedded player becomes its link.
                        $url = (string) ($n['attrs']['values']['url'] ?? '');
                        $url !== '' && $content[] = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $url, 'marks' => [['type' => 'link', 'attrs' => ['href' => $url]]]]]];
                        continue;
                    }
                    $content[] = $n;
                }

                return ['type' => 'doc', 'content' => $content ?: [['type' => 'paragraph']]];

            case 'toggle':
                return ! empty($value);

            case 'date':
                $ts = $this->date($value, ($spec['acf_type'] ?? '') === 'date_time_picker');

                return $ts ? date(($spec['acf_type'] ?? '') === 'date_time_picker' ? 'Y-m-d H:i' : 'Y-m-d', (int) $ts) : '';

            case 'relationship':
                return array_values(array_map('intval', (array) ($this->convert($spec, $node, $refs, 0)['data'] ?? [])));

            case 'repeater':
                $rows = [];
                if ($spec['type'] === 'file_grid') {
                    foreach ((array) $value as $mediaId) {
                        ($file = $this->file($mediaId, $spec['name'])) !== '' && $rows[] = ['file' => $file];
                    }

                    return $rows;
                }
                foreach (array_values((array) $value) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $cells = [];
                    foreach ($spec['columns'] ?? [] as $col) {
                        if (MasonLayouts::field($col, true) !== null) {
                            $cells[$col['name']] = $this->masonFieldValue($col, $this->fromFields($col['source'], $row), $refs);
                        }
                    }
                    $rows[] = $cells;
                }

                return $rows;
        }
        if (($spec['type'] ?? '') === 'member') {
            $names = [];
            foreach ((array) $value as $id) {
                $mid = $this->member((int) $id, $spec['name']);
                $mid && $names[] = (string) ee()->db->select('screen_name')->where('member_id', $mid)->get('members')->row('screen_name');
            }

            return implode(', ', array_filter($names));
        }
        $v = $this->convert($spec, $node, $refs, 0);

        return is_array($v) ? array_values($v) : $v;
    }

    /**
     * A builder entry's layout tree (bundle 1.3) → PageCraft sections with the page's columns,
     * backgrounds and spacing (PageCraftLayout). Each widget's HTML is cleaned as a whole page is.
     */
    private function pageCraftLayout(array $layout, string $builder, string $field): string
    {
        $removeForms = $this->ctx->plan->contentSetting('forms') === 'remove';
        $converter = new PageCraftLayout(
            function (string $html) use ($builder, $field, $removeForms): string {
                $html = BuilderHtml::clean($html, $builder)['html'];
                if ($removeForms) {
                    $html = Forms::remove($html)[0];
                }

                return $this->rewriter->rewrite($html, $field);
            },
            function (int $mediaId): ?string {
                $id = $mediaId > 0 ? $this->ctx->map->eeId('media', (string) $mediaId) : null;

                return $id ? '{file:' . $id . ':url}' : null;
            }
        );
        $r = $converter->convert((array) $layout['nodes']);
        if (! $r['sections']) {
            return '';
        }
        $this->ctx->report->count('content', 'page-builder layouts as PageCraft sections');
        $this->ctx->report->count('content', 'PageCraft sections', $r['sections']);
        $r['columns'] && $this->ctx->report->count('content', 'PageCraft columns', $r['columns']);
        $r['backgrounds'] && $this->ctx->report->count('content', 'PageCraft section backgrounds', $r['backgrounds']);

        return PageCraft::value($r['html']);
    }

    private function masonValue(array $r, string $field): string
    {
        $s = $r['stats'];
        $this->ctx->report->count('content', 'Mason bodies');
        $s['embeds'] && $this->ctx->report->count('content', 'embeds as Mason Embed bricks', $s['embeds']);
        $s['image_links'] && $this->ctx->report->note('Mason', 'image links not kept (Mason images cannot be links)', $s['image_links']);
        $s['files_missing'] && $this->ctx->report->note('unresolved references', 'media in ' . $field, $s['files_missing']);
        foreach ($s['dropped'] as $tag => $n) {
            $this->ctx->report->note('Mason', "<{$tag}> left out (kept in the hidden WordPress source field)", $n);
        }
        foreach ($s['unwrapped'] as $tag => $n) {
            $this->ctx->report->note('Mason', "<{$tag}> unwrapped to its text", $n);
        }
        if (! $r['doc']['content']) {
            return '';
        }

        return json_encode($r['doc'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function hasReferences(array $spec): bool
    {
        if (($spec['type'] ?? null) === 'relationship') {
            return true;
        }
        foreach ($spec['columns'] ?? [] as $col) {
            if (self::hasReferences($col)) {
                return true;
            }
        }
        foreach ($spec['layouts'] ?? [] as $layout) {
            foreach ($layout['fields'] as $inner) {
                if (self::hasReferences($inner)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Field data for one top-level spec, as [property => value] to set on the entry
     * (field_id_N, and field_dt_N for fixed dates). Empty array = nothing to set.
     */
    public function forEntry(array $spec, array $entry, bool $refs): array
    {
        if (! \BisonDigital\Caravan\Plan\Plan::imports($spec)) {
            return [];
        }
        $fieldId = $this->ctx->map->eeId('field', $spec['key']);
        if (! $fieldId) {
            return [];
        }
        $raw = $this->extract($spec['source'], $entry);
        $value = $this->convert($spec, $raw, $refs, $fieldId);

        $out = ['field_id_' . $fieldId => $value];
        if ($spec['type'] === 'date' && ($spec['acf_type'] ?? '') !== 'date_time_picker' && ! empty($value)) {
            $out['field_dt_' . $fieldId] = $this->timezone;
        } elseif ($spec['type'] === 'date' && ! empty($value) && isset($spec['source']['timezone'])) {
            // A moment shown in its own place's time (an event at 6pm in Chicago shows 6pm everywhere).
            $tz = (string) (self::meta(['meta' => $spec['source']['timezone']], $entry)['value'] ?? '');
            if (in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
                $out['field_dt_' . $fieldId] = $tz;
            }
        }

        return $out;
    }

    /**
     * The bundle value a spec reads: core properties, a post meta value ({meta: key}), or an ACF
     * value object found by path (groups flatten into paths; link parts read one key of the link object).
     *
     * @return mixed A value object ['type' => …, 'value' => …], a plain value, or null.
     */
    public function extract(array $source, array $context)
    {
        if (isset($source['core'])) {
            switch ($source['core']) {
                case 'content':
                    $field = ($source['content_source'] ?? 'rendered') === 'raw' ? 'raw' : 'rendered';
                    $html = $context['content'][$field] ?? null;
                    if ($html === null && $field === 'rendered') {
                        $html = $context['content']['raw'] ?? null; // rendering threw in WordPress
                    }

                    if ($field === 'rendered' && is_string($html) && ($builder = self::builder($context)) !== null
                        && $this->ctx->plan->contentSetting('builder_html') === 'clean') {
                        $html = $this->cleanBuilder($html, $builder);
                    }
                    if (is_string($html) && $this->ctx->plan->contentSetting('forms') === 'remove') {
                        [$html, $removed] = Forms::remove($html);
                        if ($removed) {
                            $this->ctx->report->count('content', 'forms removed', $removed);
                        }
                    }

                    // Bundle 1.3: the blocks it rendered from, for a Mason body (MasonBlocks).
                    $blocks = $field === 'rendered' && self::builder($context) === null && is_array($context['content']['blocks'] ?? null)
                        ? $context['content']['blocks'] : null;

                    return ['type' => 'wysiwyg', 'value' => $html, 'blocks' => $blocks];
                case 'content_layout':
                    // A builder entry's layout: its HTML cleaned (whatever builder_html does to the
                    // body), for PageCraftDoc. Entries not built with a page builder have none.
                    $builder = self::builder($context);
                    $html = $builder !== null ? ($context['content']['rendered'] ?? null) : null;
                    if (! is_string($html)) {
                        return null;
                    }
                    $html = BuilderHtml::clean($html, $builder)['html'];
                    if ($this->ctx->plan->contentSetting('forms') === 'remove') {
                        $html = Forms::remove($html)[0];
                    }
                    // Bundle 1.3: the builder's own layout tree, for PageCraftLayout.
                    $layout = is_array($context['content']['layout']['nodes'] ?? null) && $context['content']['layout']['nodes']
                        ? $context['content']['layout'] : null;

                    return ['type' => 'wysiwyg', 'value' => $html, 'layout' => $layout, 'builder' => $builder];
                case 'content_builder':
                    return ['type' => 'textarea', 'value' => self::builder($context) !== null ? ($context['content']['rendered'] ?? null) : null];
                case 'content_raw':
                    return ['type' => 'textarea', 'value' => $context['content']['raw'] ?? null];
                case 'excerpt':
                    return ['type' => 'textarea', 'value' => $context['excerpt'] ?? null];
                case 'featured_media':
                    return ['type' => 'image', 'value' => $context['featured_media'] ?? null];
                case 'parent':
                    return ['type' => 'post_object', 'value' => ! empty($context['parent']) ? (int) $context['parent'] : null];
            }

            return null;
        }

        if (isset($source['meta'])) {
            return self::meta($source, $context);
        }

        return $this->fromFields($source, (array) ($context['fields'] ?? []));
    }

    /**
     * A post meta value (the entry's meta_other: first stored row). {meta: key, utc: true} reads a
     * "Y-m-d H:i:s" UTC time (The Events Calendar's _EventStartDateUTC) as one; {meta: key, ids: true}
     * reads every row as an entry ID, for a relationship field.
     */
    public static function meta(array $source, array $entry): ?array
    {
        $rows = (array) (((array) ($entry['meta_other'] ?? []))[(string) $source['meta']] ?? []);
        if (! empty($source['ids'])) {
            // Every stored row, as entry IDs (an event's organizers); 0 means none.
            $ids = array_values(array_filter(array_map('intval', array_filter($rows, 'is_scalar')), fn ($id) => $id > 0));

            return $ids ? ['type' => 'meta', 'value' => $ids] : null;
        }
        $value = $rows[0] ?? null;
        if (! is_scalar($value) || $value === '') {
            return null;
        }
        $value = (string) $value;
        if (! empty($source['utc']) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
            $value = str_replace(' ', 'T', $value) . 'Z';
        }

        return ['type' => 'meta', 'value' => $value];
    }

    /**
     * Read a value by path from a fields object (an entry's `fields`, a repeater row, or a
     * flexible-content row's `fields`).
     */
    public function fromFields(array $source, array $fields)
    {
        $node = null;
        foreach ((array) $source['path'] as $i => $name) {
            $node = $i === 0 ? ($fields[$name] ?? null) : (is_array($node['value'] ?? null) ? ($node['value'][$name] ?? null) : null);
            if ($node === null) {
                return null;
            }
        }
        if (isset($source['part'])) {
            $link = $node['value'] ?? null;

            return ['type' => 'text', 'value' => is_array($link) ? ($link[$source['part']] ?? null) : null];
        }

        return $node;
    }

    /**
     * @param mixed $node Value object from extract()
     * @return mixed EE field data
     */
    private function convert(array $spec, $node, bool $refs, int $fieldId)
    {
        $value = is_array($node) && array_key_exists('value', $node) ? $node['value'] : $node;
        $settings = (array) ($spec['settings'] ?? []);

        if (! empty($settings['json'])) {
            return $value === null ? '' : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        switch ($spec['type']) {
            case 'text':
            case 'textarea':
            case 'email_address':
            case 'url':
            case 'colorpicker':
                if (($spec['acf_type'] ?? '') === 'taxonomy') {
                    return $this->categoryTitles((string) ($settings['taxonomy'] ?? ''), $value);
                }
                if (($spec['acf_type'] ?? '') === 'user') {
                    return implode('|', array_filter(array_map(fn ($id) => $this->member((int) $id, $spec['name']), (array) $value)));
                }

                return is_scalar($value) ? (string) $value : '';

            case 'rte':
                return is_string($value) ? $this->rewriter->rewrite($value, $spec['name']) : '';

            case 'mason':
                if (isset($spec['layouts'])) {
                    return $this->masonLayouts($spec, (array) $value, $refs);
                }
                if (is_array($node) && ! empty($node['blocks'])) {
                    return $this->masonBlocks($node['blocks'], $spec['name']);
                }

                return is_string($value) ? $this->mason($value, $spec['name']) : '';

            case 'page_craft':
                if (is_array($node) && ! empty($node['layout'])) {
                    return $this->pageCraftLayout($node['layout'], (string) $node['builder'], $spec['name']);
                }
                if (! is_string($value) || trim($value) === '') {
                    return '';
                }
                $r = PageCraftDoc::convert($this->rewriter->rewrite($value, $spec['name']));
                if ($r['sections']) {
                    $this->ctx->report->count('content', 'page-builder layouts as PageCraft sections');
                    $this->ctx->report->count('content', 'PageCraft sections', $r['sections']);
                }

                return PageCraft::value($r['html']);

            case 'number':
            case 'slider':
                return is_numeric($value) ? (string) $value : '';

            case 'toggle':
                return ! empty($value) ? 1 : 0;

            case 'select':
            case 'radio':
            case 'selectable_buttons':
                return is_array($value) ? (string) (reset($value) ?? '') : (string) ($value ?? '');

            case 'multi_select':
            case 'checkboxes':
                return array_values(array_map('strval', array_filter((array) $value, fn ($v) => $v !== null && $v !== '')));

            case 'date':
                return $this->date($value, ($spec['acf_type'] ?? '') === 'date_time_picker');

            case 'file':
                return $this->file($value, $spec['name']);

            case 'file_grid':
                $rows = [];
                $col = $this->columnId($fieldId, 'file');
                foreach ((array) $value as $i => $mediaId) {
                    $file = $this->file($mediaId, $spec['name']);
                    if ($file !== '' && $col) {
                        $rows['new_row_' . ($i + 1)] = ['col_id_' . $col => $file];
                    }
                }

                return ['rows' => $rows];

            case 'relationship':
                if (! $refs) {
                    return ['data' => []];
                }
                $ids = [];
                foreach ((array) $value as $target) {
                    if (is_int($target) || ctype_digit((string) $target)) {
                        $id = $this->ctx->map->eeId('entry', (string) $target);
                        if ($id) {
                            $ids[] = $id;
                        } else {
                            $this->ctx->report->note('unresolved references', "entry in {$spec['name']}");
                        }
                    } elseif ($target !== null && $target !== '') {
                        $this->ctx->report->note('unresolved references', "archive URL in {$spec['name']} (cannot be related)");
                    }
                }

                return ['data' => $ids];

            case 'member':
                return ['data' => array_values(array_filter(array_map(fn ($id) => $this->member((int) $id, $spec['name']), (array) $value)))];

            case 'grid':
                $rows = [];
                foreach (array_values((array) $value) as $i => $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $cells = [];
                    foreach ($spec['columns'] ?? [] as $col) {
                        $colId = $this->columnId($fieldId, $col['name']);
                        if (! $colId) {
                            continue;
                        }
                        $cells['col_id_' . $colId] = $this->convert($col, $this->fromFields($col['source'], $row), $refs, $fieldId);
                    }
                    $rows['new_row_' . ($i + 1)] = $cells;
                }

                return ['rows' => $rows];

            case 'fluid_field':
                return $this->fluid($spec, (array) $value, $refs);
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Flexible content rows → Fluid field data: one field-group instance per row, in order.
     */
    private function fluid(array $spec, array $rows, bool $refs): array
    {
        $layouts = [];
        foreach ($spec['layouts'] ?? [] as $layout) {
            $layouts[$layout['name']] = $layout;
        }

        $fields = [];
        $n = 0;
        foreach ($rows as $row) {
            $layout = $layouts[$row['layout'] ?? ''] ?? null;
            if (! $layout || ! empty($row['unrecognized'])) {
                $this->ctx->report->note('flexible content rows skipped (layout not in the plan)', $spec['name'] . ':' . ($row['layout'] ?? '?'));
                continue;
            }
            $groupId = $this->ctx->map->eeId('field_group', $spec['key'] . '/' . $layout['name']);
            if (! $groupId) {
                continue;
            }
            $values = [];
            foreach ($layout['fields'] as $inner) {
                if (! \BisonDigital\Caravan\Plan\Plan::imports($inner)) {
                    continue;
                }
                $innerId = $this->ctx->map->eeId('field', $inner['key']);
                if (! $innerId) {
                    continue;
                }
                $values['field_id_' . $innerId] = $this->convert($inner, $this->fromFields($inner['source'], (array) ($row['fields'] ?? [])), $refs, $innerId);
            }
            $fields['new_field_' . (++$n)] = ['field_group_id_' . $groupId => $values];
        }

        return ['fields' => $fields];
    }

    private function file($mediaId, string $field): string
    {
        if ($mediaId === null || $mediaId === '' || $mediaId === 0) {
            return '';
        }
        $id = $this->ctx->map->eeId('media', (string) (int) $mediaId);
        if (! $id) {
            $this->ctx->report->note('unresolved references', "media in {$field}");

            return '';
        }

        return '{file:' . $id . ':url}';
    }

    private function member(int $userId, string $field): ?int
    {
        if ($userId <= 0) {
            return null;
        }
        $id = $this->ctx->map->eeId('user', (string) $userId);
        if (! $id) {
            $this->ctx->report->note('unresolved references', "member in {$field}");
        }

        return $id;
    }

    private function categoryTitles(string $taxonomy, $value): string
    {
        $titles = [];
        foreach ((array) $value as $termId) {
            $catId = $this->ctx->map->eeId('term', CategoryImporter::key($taxonomy, (int) $termId));
            if ($catId) {
                $titles[] = (string) ee()->db->select('cat_url_title')->where('cat_id', $catId)->get('categories')->row('cat_url_title');
            }
        }

        return implode('|', $titles);
    }

    /**
     * date_picker "YYYY-MM-DD" → midnight in the source site's time zone (stored with that
     * zone, so EE shows the same calendar date). date_time_picker carries its offset.
     */
    private function date($value, bool $withTime)
    {
        if (! is_string($value) || $value === '') {
            // EE's date column defaults to 0, and a new entry ignores NULL (so gets 0) while an
            // update writes NULL. 0 on both paths keeps re-imports identical; EE renders 0 as
            // an empty date.
            return 0;
        }
        try {
            if ($withTime) {
                return (new \DateTimeImmutable($value))->getTimestamp();
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return (new \DateTimeImmutable($value . ' 00:00:00', new \DateTimeZone($this->timezone)))->getTimestamp();
            }
            $ts = strtotime($value);

            return $ts === false ? '' : $ts;
        } catch (\Exception $e) {
            return '';
        }
    }

    private function columnId(int $fieldId, string $name): ?int
    {
        if (! isset($this->columns[$fieldId])) {
            $this->columns[$fieldId] = [];
            foreach (ee()->db->select('col_id, col_name')->where('field_id', $fieldId)->where('content_type', 'channel')->get('grid_columns')->result_array() as $row) {
                $this->columns[$fieldId][$row['col_name']] = (int) $row['col_id'];
            }
        }

        return $this->columns[$fieldId][$name] ?? null;
    }

    /** "+00:00"-style offsets become an equivalent zone name EE understands. */
    public static function timezoneName(string $tz): string
    {
        if (preg_match('/^[+-]00:?00$/', $tz) || $tz === '') {
            return 'UTC';
        }
        if (preg_match('/^([+-])(\d{2}):?(\d{2})$/', $tz, $m)) {
            // Etc/GMT zones have inverted signs and whole hours only.
            if ($m[3] === '00') {
                return 'Etc/GMT' . ($m[1] === '+' ? '-' : '+') . (int) $m[2];
            }

            return 'UTC';
        }

        return in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
    }
}
