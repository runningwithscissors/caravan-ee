<?php

namespace BisonDigital\Caravan\Import;

/**
 * Phase redirects:{type}: a 301 from every final WordPress URL of an imported entry (its
 * permalink, and each old slug) to the entry's new EE URL, stored in exp_caravan_redirects
 * and served by Caravan's route extension.
 *
 * - Not final (drafts, ?p= URLs) → skipped.
 * - Old path equal to the new path → skipped ("unchanged"): an EE site that mirrors the
 *   WordPress URLs needs no redirects.
 * - Old path equal to any imported entry's new path → refused: a redirect must never hide a
 *   live page.
 * - Old path already redirected by a row Caravan did not create from this source → left
 *   alone, reported as a conflict.
 */
final class RedirectImporter
{
    private Context $ctx;
    private string $type;
    private ?array $channel;
    private UrlBuilder $urls;
    private bool $archiveDone = false;
    /** @var array<string, true>|null every imported entry's new path */
    private static ?array $livePaths = null;

    public function __construct(Context $ctx, string $type)
    {
        $this->ctx = $ctx;
        $this->type = $type;
        $this->channel = $ctx->plan->channel($type);
        $this->urls = new UrlBuilder($ctx);
    }

    public function import(array $e): void
    {
        $entryId = $this->ctx->map->eeId('entry', (string) $e['id']);
        if (! $entryId || ! $this->channel || empty($e['permalink'])) {
            return;
        }
        if (empty($e['permalink_is_final'])) {
            $this->ctx->report->count('redirects', 'skipped (not a final WordPress URL)');

            return;
        }
        $new = $this->urls->path($e, $this->channel, $entryId);
        if ($new === null) {
            $this->ctx->report->count('redirects', 'skipped (no URL pattern for the channel)');

            return;
        }

        if (! $this->archiveDone) {
            $this->archiveDone = true;
            $this->archive();
        }
        foreach (self::oldUrls($e) as $oldUrl) {
            $old = Redirects::normalize($oldUrl);
            if ($old === $new) {
                $this->ctx->report->count('redirects', 'unchanged (no redirect needed)');
                continue;
            }
            if (isset($this->livePaths()[$old])) {
                $this->ctx->report->count('redirects', 'conflicts');
                $this->ctx->report->note('redirect conflicts', "{$old} is a live page's new URL; not redirected");
                continue;
            }
            $this->store($old, $new, $entryId);
        }
    }

    /** The content type's archive, when its list is at another address here (the plan moved the channel). */
    private function archive(): void
    {
        $a = StarterTemplates::enabled($this->ctx->plan) ? (StarterTemplates::layout($this->ctx->plan, $this->ctx->bundle)['type_archives'][$this->type] ?? null) : null;
        if ($a === null || $a['old'] === $a['new'] || ! StarterTemplates::templateId($this->ctx, $a['template']) || isset($this->livePaths()['/' . $a['old']])) {
            return;
        }
        $this->store(Redirects::normalize('/' . $a['old']), Redirects::normalize('/' . $a['new']), 0);
    }

    /**
     * The redirects_terms phase: a category archive's WordPress address → its address here, when
     * EE had to change the slug (letters EE does not allow in a URL: see Slug), or WordPress used
     * plain permalinks (/?cat=5). Others are the same.
     */
    public function term(array $t): void
    {
        if (empty($t['link'])) {
            return;
        }
        [$new] = TermArchives::path($this->ctx, (string) $t['taxonomy'], (int) $t['id']);
        $old = Redirects::normalize((string) $t['link']);
        if ($new === null || $old === Redirects::normalize($new)) {
            return;
        }
        if (isset($this->livePaths()[$old])) {
            $this->ctx->report->note('redirect conflicts', "{$old} is a live page's new URL; not redirected");

            return;
        }
        $this->store($old, Redirects::normalize($new), 0);
    }

    /**
     * The redirects_media phase (bundle format 1.1): an image's attachment page → the file.
     */
    public function attachment(array $m): void
    {
        if (empty($m['attachment_page'])) {
            return;
        }
        $fileId = (int) $this->ctx->map->eeId('media', (string) $m['id']);
        $file = $fileId ? ee('Model')->get('File', $fileId)->first() : null;
        if (! $file) {
            $this->ctx->report->count('redirects', 'attachment pages skipped (file not imported)');

            return;
        }
        $old = Redirects::normalize((string) $m['attachment_page']);
        if (isset($this->livePaths()[$old])) {
            $this->ctx->report->note('redirect conflicts', "{$old} is a live page's new URL; not redirected");

            return;
        }
        $this->store($old, (string) $file->getAbsoluteURL(), 0);
        $this->ctx->report->count('redirects', 'attachment pages redirected to their files');
    }

    /** Redirect codes a plugin's redirect keeps; anything else (a 404 or 410 rule) is not a redirect. */
    private const CODES = [301, 302, 303, 307, 308];

    /**
     * The redirects_plugin phase (bundle format 1.2): a redirect the WordPress site kept in a
     * redirect plugin (Redirection). Only plain ones move: one address to another, always.
     * Patterns (regular expressions) and conditional ones (by login, referrer, browser…) are
     * reported, because EE cannot match them the same way.
     */
    public function plugin(array $r): void
    {
        $from = (string) ($r['url'] ?? '');
        $why = match (true) {
            empty($r['enabled']) => 'turned off in WordPress',
            ! empty($r['regex']) => 'a pattern (regular expression)',
            ($r['match_type'] ?? 'url') !== 'url' => 'conditional (' . ($r['match_type'] ?? '?') . ')',
            ($r['action_type'] ?? 'url') !== 'url' || ! in_array((int) ($r['code'] ?? 0), self::CODES, true) => 'not a redirect (' . ($r['action_type'] ?? '?') . ' ' . ($r['code'] ?? '') . ')',
            $from === '' || ! str_starts_with($from, '/') || (string) ($r['target'] ?? '') === '' => 'no source or target address',
            default => null,
        };
        if ($why !== null) {
            $this->ctx->report->count('redirects', 'from the redirect plugin: not imported');
            $this->ctx->report->note('redirect plugin rules not imported', "{$from} ({$why})");

            return;
        }
        $old = Redirects::normalize($from);
        $target = (string) $r['target'];
        // A target on the old site points where that page is now.
        [$mapped] = (new LinkRewriter($this->ctx))->resolve($target);
        if ($mapped !== null && ! str_starts_with($mapped, '{')) {
            $target = $mapped;
        } elseif (str_starts_with($target, '/')) {
            $target = Redirects::normalize($target);
        }
        if (isset($this->livePaths()[$old])) {
            $this->ctx->report->note('redirect conflicts', "{$old} is a live page's new URL; not redirected");

            return;
        }
        if ($old === $target) {
            return;
        }
        $this->store($old, $target, 0, (int) $r['code']);
        $this->ctx->report->count('redirects', 'from the redirect plugin');
    }

    /** @return string[] the permalink and its old-slug variants */
    public static function oldUrls(array $e): array
    {
        $urls = [$e['permalink']];
        $slug = (string) ($e['slug'] ?? '');
        foreach ((array) ($e['old_slugs'] ?? []) as $old) {
            if ($slug !== '' && preg_match('#/' . preg_quote($slug, '#') . '/?$#', $e['permalink'])) {
                $urls[] = preg_replace('#/' . preg_quote($slug, '#') . '(/?)$#', '/' . $old . '$1', $e['permalink']);
            }
        }

        return array_values(array_unique($urls));
    }

    private function store(string $old, string $new, int $entryId, ?int $status = null): void
    {
        $site = $this->ctx->siteId;
        $hash = Redirects::hash($site, $old);
        $table = Redirects::table();
        $row = ee()->db->where('site_id', $site)->where('old_hash', $hash)->get($table)->row_array();
        $mine = $this->ctx->map->eeId('redirect', $hash);

        if ($row && (int) $row['id'] !== (int) $mine) {
            $this->ctx->report->count('redirects', 'conflicts');
            $this->ctx->report->note('redirect conflicts', "{$old} already redirects to {$row['new_url']} (not created by this import)");

            return;
        }
        $status ??= (int) ($this->ctx->plan->get('redirects')['status'] ?? 301);
        if ($row) {
            if ($row['new_url'] !== $new || (int) $row['status'] !== $status) {
                ee()->db->where('id', $row['id'])->update($table, ['new_url' => $new, 'status' => $status, 'entry_id' => $entryId]);
                $this->ctx->report->count('redirects', 'updated');
            } else {
                $this->ctx->report->count('redirects', 'already in place');
            }

            return;
        }
        ee()->db->insert($table, [
            'site_id'     => $site,
            'old_path'    => mb_substr($old, 0, 2000),
            'old_hash'    => $hash,
            'new_url'     => mb_substr($new, 0, 2000),
            'status'      => $status,
            'source_site' => $this->ctx->bundle->sourceSite(),
            'entry_id'    => $entryId,
            'hits'        => 0,
            'last_hit'    => null,
            'created_at'  => time(),
        ]);
        $this->ctx->map->record('redirect', $hash, 'redirect', (int) ee()->db->insert_id(), true, ['old' => $old]);
        $this->ctx->report->count('redirects', 'created');
    }

    /** New paths of every imported entry (built once per run). */
    private function livePaths(): array
    {
        if (self::$livePaths === null) {
            self::$livePaths = [];
            foreach ($this->ctx->plan->channels() as $channel) {
                $cursor = $this->ctx->bundle->cursor('content/' . $channel['post_type'] . '.ndjson');
                while (($rec = $cursor->next()) !== null) {
                    $id = $this->ctx->map->eeId('entry', (string) $rec['id']);
                    if ($id && ($path = $this->urls->path($rec, $channel, $id)) !== null) {
                        self::$livePaths[$path] = true;
                    }
                }
            }
        }

        return self::$livePaths;
    }
}
