<?php

namespace BisonDigital\Caravan\Import;

/**
 * comments.ndjson (bundle format 1.1) → ExpressionEngine's Comment module.
 *
 * One comment per record, through EE's Comment model so EE keeps each entry's comment_total,
 * recent_comment_date and the site stats itself. EE comments are flat: a WordPress reply keeps
 * its text and becomes a comment on the same entry, in date order (counted in the report).
 * Statuses map through plan.comments.statuses (approved → open, pending → pending); spam and
 * trash are never imported unless the plan maps them. Idempotent through the identity map.
 */
final class CommentImporter
{
    private Context $ctx;
    private array $plan;
    /** @var array<int, int> entry ID → channel ID */
    private array $channels = [];

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
        $this->plan = (array) ($ctx->plan->get('comments') ?? []);
    }

    /** Whether EE can take comments: the first-party Comment module is installed. */
    public static function available(): bool
    {
        $addon = ee('Addon')->get('comment');

        return $addon && $addon->isInstalled();
    }

    public function import(array $c): void
    {
        $status = $this->plan['statuses'][$c['status'] ?? ''] ?? null;
        if ($status === null) {
            $this->ctx->report->count('comments', "skipped ({$c['status']})");

            return;
        }
        if (! in_array($c['type'] ?? 'comment', (array) ($this->plan['types'] ?? ['comment', 'pingback', 'trackback']), true)) {
            $this->ctx->report->count('comments', "skipped ({$c['type']})");

            return;
        }
        $entryId = $this->ctx->map->eeId('entry', (string) $c['post']);
        if (! $entryId) {
            $this->ctx->report->count('comments', 'skipped (entry not imported)');

            return;
        }

        $text = trim((string) ($c['content'] ?? ''));
        if ($text === '') {
            $text = trim(html_entity_decode(strip_tags((string) ($c['content_rendered'] ?? '')), ENT_QUOTES, 'UTF-8'));
        }
        if ($text === '') {
            $this->ctx->report->count('comments', 'skipped (empty)');

            return;
        }

        $id = $this->ctx->map->eeId('comment', (string) $c['id']);
        $comment = $id ? ee('Model')->get('Comment', $id)->first() : null;
        $created = ! $comment;
        if ($created) {
            $comment = ee('Model')->make('Comment');
        }

        $ip = (string) ($c['author_ip'] ?? '');
        $author = ! empty($c['author']) ? (int) $this->ctx->map->eeId('user', (string) $c['author']) : 0;
        $date = ! empty($c['date_gmt']) ? (int) strtotime((string) $c['date_gmt']) : ee()->localize->now;
        $comment->set([
            'site_id'      => $this->ctx->siteId,
            'entry_id'     => $entryId,
            'channel_id'   => $this->channelOf($entryId),
            'author_id'    => $author,
            'status'       => $status,
            'name'         => mb_substr(trim((string) ($c['author_name'] ?? '')) ?: 'Anonymous', 0, 50),
            'email'        => mb_substr((string) ($c['author_email'] ?? ''), 0, 75),
            'url'          => mb_substr((string) ($c['author_url'] ?? ''), 0, 75),
            'location'     => '',
            'ip_address'   => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '',
            'comment_date' => $date,
            'edit_date'    => $date,
            'comment'      => $text,
        ]);
        $result = $comment->validate();
        if (! $result->isValid()) {
            $this->ctx->report->note('comments not imported', "comment {$c['id']}: " . implode('; ', array_map(fn ($e) => implode(' ', (array) $e), $result->getAllErrors())));

            return;
        }
        $comment->save();

        if ($created) {
            $this->ctx->map->record('comment', (string) $c['id'], 'comment', (int) $comment->comment_id);
            $this->ctx->report->count('comments', 'created');
        } else {
            $this->ctx->report->count('comments', 'updated');
        }
        if (! empty($c['parent'])) {
            $this->ctx->report->count('comments', 'replies flattened (EE comments do not nest)');
        }
        if (in_array($c['type'] ?? '', ['pingback', 'trackback'], true)) {
            $this->ctx->report->count('comments', "{$c['type']}s");
        }
    }

    private function channelOf(int $entryId): int
    {
        return $this->channels[$entryId] ??= (int) ee()->db->select('channel_id')->where('entry_id', $entryId)->get('channel_titles')->row('channel_id');
    }
}
