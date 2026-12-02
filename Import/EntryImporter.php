<?php

namespace BisonDigital\Caravan\Import;

/**
 * Entries, pass 1: one WordPress entry → one EE channel entry (created or updated).
 *
 * Writes core properties, categories, and every field that does not reference another
 * entry. Relationship fields (and Grids/Fluid fields containing them) and parents are
 * filled in pass 2 by ReferenceResolver, once every entry has an EE ID.
 */
final class EntryImporter
{
    private Context $ctx;
    private string $type;
    private ?array $channelPlan;
    private ?object $channel = null;
    private ValueConverter $values;
    /** @var array[] top-level specs for this channel */
    private array $specs = [];
    /** @var array<string, int> */
    private array $statusIds = [];

    public function __construct(Context $ctx, string $type)
    {
        $this->ctx = $ctx;
        $this->type = $type;
        $this->channelPlan = $ctx->plan->channel($type);
        $this->values = new ValueConverter($ctx);
        foreach ($this->channelPlan['field_groups'] ?? [] as $key) {
            foreach ($ctx->plan->fieldGroup($key)['fields'] ?? [] as $spec) {
                if (\BisonDigital\Caravan\Plan\Plan::imports($spec)) {
                    $this->specs[] = $spec;
                }
            }
        }
    }

    public function import(array $e): void
    {
        if (! $this->channelPlan) {
            return;
        }
        if ($this->ctx->plan->skips($e)) {
            $this->ctx->report->note('entries left out (skip_entries in the plan)', "{$this->type}/{$e['slug']}: " . $this->ctx->plan->skipReason($e));

            return;
        }
        $channel = $this->channel();
        $id = (string) $e['id'];
        $entryId = $this->ctx->map->eeId('entry', $id);
        $entry = $entryId ? ee('Model')->get('ChannelEntry', $entryId)->first() : null;
        $created = $entry === null;

        if ($created) {
            $entry = ee('Model')->make('ChannelEntry');
            // Set the key, not the relation: assigning one shared Channel object makes it
            // collect every new entry on its side of the relationship, so memory and time
            // grew with each record (150 MB per 100 entries). The entry loads its own
            // Channel from channel_id when it needs the field layout.
            $entry->channel_id = $channel->channel_id;
            $entry->site_id = $this->ctx->siteId;
            $entry->ip_address = '127.0.0.1';
            $entry->versioning_enabled = false;
        }

        $this->core($entry, $e, $created ? null : (int) $entry->entry_id);

        foreach ($this->specs as $spec) {
            if (ValueConverter::hasReferences($spec)) {
                continue; // pass 2
            }
            foreach ($this->values->forEntry($spec, $e, false) as $property => $value) {
                $entry->$property = $value;
            }
        }

        $entry->save();

        $this->ctx->map->record('entry', $id, 'entry', (int) $entry->entry_id, true, ['type' => $this->type]);
        $this->ctx->report->count('entries', ($created ? 'created ' : 'updated ') . $this->type);
        $this->notes($e);
    }

    private function core($entry, array $e, ?int $selfId): void
    {
        $title = trim(strip_tags(html_entity_decode((string) $e['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), '<b><cite><code><del><em><i><ins><mark><span><strong><sub><sup><br><wbr>'));
        if ($title === '') {
            $title = $e['slug'] !== '' ? (string) $e['slug'] : 'Untitled ' . $e['id'];
            $this->ctx->report->note('entries', 'untitled entries given a placeholder title');
        }
        if (mb_strlen($title) > 200) {
            $title = mb_substr($title, 0, 200);
            $this->ctx->report->note('entries', 'titles truncated to 200 characters');
        }
        $entry->title = $title;
        $entry->url_title = $this->urlTitle((string) $e['slug'], $title, (int) $e['id'], $selfId);

        $statusName = $this->ctx->plan->statusFor($e);
        $entry->status = $statusName;
        $entry->status_id = $this->statusId($statusName);

        $author = $this->ctx->map->eeId('user', (string) $e['author']);
        if (! $author) {
            $author = (int) ($this->ctx->plan->get('members')['fallback_member_id'] ?? 1);
            $this->ctx->report->note('unresolved references', 'author (assigned to the fallback member)');
        }
        $entry->author_id = $author;

        $date = $e['date_gmt'] ?? $e['modified_gmt'] ?? null;
        // WordPress drafts can have no date: such an entry gets the import time once, and keeps
        // it on re-import (re-importing must change nothing).
        $entry->entry_date = $date ? (int) strtotime($date) : ((int) $entry->entry_date ?: ee()->localize->now);
        $entry->edit_date = ! empty($e['modified_gmt']) ? (int) strtotime($e['modified_gmt']) : ee()->localize->now;
        $entry->sticky = ! empty($e['sticky']);
        $entry->allow_comments = ($e['comment_status'] ?? '') === 'open';

        $catIds = [];
        foreach ((array) ($e['terms'] ?? []) as $taxonomy => $ids) {
            foreach ((array) $ids as $termId) {
                $cat = $this->ctx->map->eeId('term', CategoryImporter::key((string) $taxonomy, (int) $termId));
                if ($cat) {
                    $catIds[] = $cat;
                } elseif ($this->ctx->map->eeId('taxonomy', (string) $taxonomy)) {
                    $this->ctx->report->note('unresolved references', "category ({$taxonomy})");
                }
            }
        }
        $entry->Categories = ee('Model')->get('Category', $catIds ?: [0])->all();
    }

    /**
     * WordPress slugs (percent-decoded) are unique per post type; EE URL titles must be
     * unique per channel and use letters, digits, - _ . (and emoji). Drafts have no slug.
     */
    private function urlTitle(string $slug, string $title, int $wpId, ?int $selfId): string
    {
        $base = $slug === '' ? '' : Slug::entry($slug, $this->type, $wpId, StarterTemplates::atRoot($this->ctx->plan, $this->type));
        if ($base === '') {
            $base = (string) ee('Format')->make('Text', strip_tags($title))->urlSlug();
        }
        $base = preg_replace('/[^\p{L}\p{N}\p{So}_.-]+/u', '-', $base);
        $base = trim(mb_substr($base, 0, 190), '-');
        if ($base === '') {
            $base = 'entry-' . $wpId;
        }

        $candidate = $base;
        for ($i = 2; ; $i++) {
            ee()->db->where('channel_id', $this->channel()->channel_id)->where('url_title', $candidate);
            if ($selfId) {
                ee()->db->where('entry_id !=', $selfId);
            }
            if (ee()->db->count_all_results('channel_titles') === 0) {
                break;
            }
            $candidate = $base . '-' . $i;
        }
        if ($slug !== '' && $candidate !== rawurldecode($slug)) {
            $this->ctx->report->note('entries', 'URL titles changed to be unique or valid');
            if (preg_match('/[^\x00-\x7F]/', rawurldecode($slug))) {
                $this->ctx->report->note('entries', sprintf('%s: the slug %s is now %s (EE URLs allow only a-z, 0-9, _ and -)', $this->type, rawurldecode($slug), $candidate));
            }
        }

        return $candidate;
    }

    private function statusId(string $name): int
    {
        if (! isset($this->statusIds[$name])) {
            $status = ee('Model')->get('Status')->filter('status', $name)->first();
            $this->statusIds[$name] = $status ? (int) $status->status_id : 1;
        }

        return $this->statusIds[$name];
    }

    private function channel()
    {
        if ($this->channel === null) {
            $id = $this->ctx->map->eeId('post_type', $this->type);
            $this->channel = $id ? ee('Model')->get('Channel', $id)->first() : null;
            if (! $this->channel) {
                throw new \RuntimeException("The channel for post type {$this->type} does not exist: run the structure phase first.");
            }
        }

        return $this->channel;
    }

    private function notes(array $e): void
    {
        $format = (string) ($e['content']['format'] ?? '');
        if (str_starts_with($format, 'builder:')) {
            $this->ctx->report->note('entries', $this->ctx->plan->contentSetting('builder_html') === 'clean'
                ? "page-builder content cleaned to plain HTML ({$format}; original in the hidden *_builder_html field)"
                : "page-builder content imported as rendered HTML ({$format})");
        }
        $remove = $this->ctx->plan->contentSetting('forms') === 'remove';
        foreach (Forms::find((string) ($e['content']['rendered'] ?? ''), (array) ($e['content']['shortcodes_used'] ?? [])) as $form) {
            $this->ctx->report->note('forms to rebuild', "{$e['type']}/{$e['slug']}: {$form['plugin']}, submits to {$form['action']}" . ($remove ? ' (removed)' : ''));
        }
        if (! empty($e['password_protected'])) {
            $status = $this->ctx->plan->statusFor($e);
            $this->ctx->report->note('entries', "password-protected in WordPress: imported with status {$status} (EE has no per-entry password; see password_protected in the plan)");
        }
        if (! empty($e['content']['render_error'])) {
            $this->ctx->report->note('entries', 'WordPress could not render the content: raw content used');
        }
        foreach (\BisonDigital\Caravan\Plan\Planner::unresolvedEmbeds($e) as $url) {
            $this->ctx->report->note('embeds left as links', "{$e['type']}/{$e['slug']}: {$url}");
        }
        $mapped = [];
        foreach ($this->specs as $spec) {
            if (isset($spec['source']['meta'])) {
                $mapped[$spec['source']['meta']] = true;
            }
        }
        foreach (array_keys((array) ($e['meta_other'] ?? [])) as $key) {
            if (! isset($mapped[$key])) {
                $this->ctx->report->note('unmapped meta keys', $key);
            }
        }
    }
}
