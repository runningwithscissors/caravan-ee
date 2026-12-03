<?php

namespace BisonDigital\Caravan\Import;

use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Plan\Plan;

/**
 * One import run, driven batch by batch, resumable.
 *
 * Phases: structure → members → categories → category_parents → media → category_images →
 * entries:{type}… → starter_templates → structure_tree → references:{type}… → comments →
 * menu_snippets → seo:{type}… → redirects… → report.
 *
 * Record phases read an NDJSON file from a committed byte offset. Each record is written
 * in its own DB transaction together with its identity-map row, so a killed process leaves
 * either both or neither. The offset is saved after each batch; a batch that was
 * interrupted is simply re-run from the saved offset, and because every write is an upsert
 * keyed by the identity map, re-running records already written updates them instead of
 * duplicating them.
 *
 * State lives in exp_caravan_jobs; the plan the job runs with is copied into the job
 * directory (system/user/cache/caravan/jobs/{id}/) so a resume uses exactly the same plan.
 */
final class ImportJob
{
    public const PHASE_FILES = [
        'members'          => 'users.ndjson',
        'categories'       => 'terms.ndjson',
        'category_parents' => 'terms.ndjson',
        'category_images'  => 'terms.ndjson',
        'media'            => 'media.ndjson',
        'comments'         => 'comments.ndjson',
        'redirects_terms'  => 'terms.ndjson',
        'redirects_media'  => 'media.ndjson',
        'redirects_plugin' => 'redirects.ndjson',
    ];

    /** Records written by this PHP process (dev crash hook). */
    private static int $recordsThisProcess = 0;

    private string $id;
    private array $state;
    private ?Context $ctx = null;

    private function __construct(string $id, array $state)
    {
        $this->id = $id;
        $this->state = $state;
    }

    /**
     * @param array $options batch_size, media_from, only, dry_run
     */
    public static function create(BundleReader $bundle, Plan $plan, array $options): self
    {
        $id = bin2hex(random_bytes(16));
        $dir = self::dirFor($id);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Cannot create job directory {$dir}");
        }
        BundleReader::guard(BundleReader::cacheDir());
        BundleReader::guard(dirname($dir));
        $plan->save($dir . '/plan.json');

        $phases = self::phases($plan, $options['only'] ?? null, ! empty($options['media_from']));
        $job = new self($id, [
            'bundle'      => $bundle->source(),
            'source_site' => $bundle->sourceSite(),
            'plan_hash'   => $plan->hash(),
            'options'     => $options,
            'phases'      => $phases,
            'counts'      => (array) ($bundle->manifest()['counts'] ?? []), // for the progress bar's weights
            'phase_index' => 0,
            'offset'      => 0,
            'report'      => [],
            'status'      => $options['status'] ?? 'running',
            'error'       => null,
        ]);
        ee()->db->insert(CARAVAN_TABLE_PREFIX . 'jobs', [
            'job_id'      => $id,
            'source_site' => $bundle->sourceSite(),
            'bundle_path' => $bundle->source(),
            'status'      => $options['status'] ?? 'running',
            'phase'       => $phases[0] ?? '',
            'state'       => json_encode($job->state),
            'created_at'  => time(),
            'updated_at'  => time(),
        ]);

        return $job;
    }

    public static function load(string $id): ?self
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $id)) {
            return null;
        }
        $row = ee()->db->where('job_id', $id)->get(CARAVAN_TABLE_PREFIX . 'jobs')->row_array();
        if (! $row) {
            return null;
        }
        $state = json_decode((string) $row['state'], true) ?: [];
        $state['status'] = $row['status'];
        $state['error'] = $row['error'];

        return new self($id, $state);
    }

    /** @return array[] all jobs, newest first */
    public static function all(): array
    {
        return ee()->db->order_by('created_at', 'desc')->get(CARAVAN_TABLE_PREFIX . 'jobs')->result_array();
    }

    public static function dirFor(string $id): string
    {
        return BundleReader::cacheDir() . '/jobs/' . $id;
    }

    /**
     * @return string[]
     */
    public static function phases(Plan $plan, ?string $only, bool $withMedia): array
    {
        $entries = [];
        $refs = [];
        $seo = [];
        $redirects = [];
        $seoOn = ! empty($plan->get('seo')['enabled']) && MetaCraft::installed();
        $redirectsOn = ! empty($plan->get('redirects')['enabled']) && Redirects::available();
        foreach ($plan->channels() as $c) {
            $entries[] = 'entries:' . $c['post_type'];
            $refs[] = 'references:' . $c['post_type'];
            if ($seoOn) {
                $seo[] = 'seo:' . $c['post_type'];
            }
            if ($redirectsOn) {
                $redirects[] = 'redirects:' . $c['post_type'];
            }
        }
        $groups = [
            'structure'  => ['structure'],
            'members'    => ['members'],
            'categories' => ['categories', 'category_parents'],
            // Category images resolve through the identity map, so they also find media imported by an earlier run.
            'media'      => array_merge($withMedia ? ['media'] : [], ['category_images']),
            'entries'    => array_merge($entries, StarterTemplates::enabled($plan) ? ['starter_templates'] : [], ! empty($plan->get('structure')['enabled']) && StructureTree::available() ? ['structure_tree'] : [], $refs),
            'comments'   => ! empty($plan->get('comments')['import']) && CommentImporter::available() ? ['comments'] : [],
            'menus'      => MenuSnippets::enabled($plan) ? ['menu_snippets'] : [],
            'seo'        => $seo,
            'redirects'  => array_merge(
                $redirects,
                $redirectsOn && StarterTemplates::enabled($plan) ? ['redirects_terms'] : [],
                $redirectsOn && ! empty($plan->get('attachment_pages')) ? ['redirects_media'] : [],
                // The old site's own redirects: needed whatever the URL patterns, so not tied to redirects.enabled.
                ! empty($plan->get('redirects')['plugin']['import']) && Redirects::available() ? ['redirects_plugin'] : []
            ),
        ];
        if ($only !== null && $only !== '') {
            if (! isset($groups[$only])) {
                throw new \InvalidArgumentException("--only must be one of: " . implode(', ', array_keys($groups)));
            }

            return array_merge($groups[$only], ['report']);
        }

        return array_merge(array_merge(...array_values($groups)), ['report']);
    }

    /** Rough cost of one record, per phase kind, relative to saving an entry (timed on 2,000 posts). */
    private const RECORD_COST = [
        'entries' => 1.0, 'media' => 1.0, 'members' => 0.3, 'comments' => 0.3, 'categories' => 0.2,
        'category_parents' => 0.05, 'category_images' => 0.05, 'references' => 0.1, 'seo' => 0.06, 'redirects' => 0.05, 'redirects_terms' => 0.05, 'redirects_media' => 0.05, 'redirects_plugin' => 0.05,
    ];

    /**
     * Each phase's share of the work, so the progress bar moves with the records rather than the
     * number of steps. Phases without records (set-up, templates, the report) get a small fixed
     * share. Without the bundle's counts (a job created before they were kept), every phase weighs the same.
     *
     * @return float[] one weight per phase, summing to 1
     */
    public static function weights(array $phases, array $counts): array
    {
        if (! $phases) {
            return [];
        }
        if (! $counts) {
            return array_fill(0, count($phases), 1 / count($phases));
        }
        $records = [];
        $sum = 0.0;
        foreach ($phases as $i => $phase) {
            [$kind, $type] = array_pad(explode(':', (string) $phase, 2), 2, null);
            $n = match ($kind) {
                'entries', 'references', 'seo', 'redirects' => (int) ($counts['content'][$type] ?? 0),
                'members' => (int) ($counts['users'] ?? 0),
                'categories', 'category_parents', 'category_images', 'redirects_terms' => (int) ($counts['terms'] ?? 0),
                'media', 'redirects_media' => (int) ($counts['media'] ?? 0),
                'redirects_plugin' => (int) ($counts['redirects'] ?? 0),
                'comments' => (int) ($counts['comments'] ?? 0),
                default => null,
            };
            $records[$i] = $n === null ? null : $n * (self::RECORD_COST[$kind] ?? 0.1);
            $sum += (float) $records[$i];
        }
        $fixed = max(1.0, $sum * 0.02); // set-up, templates, menus, report: about 2% each
        $w = array_map(fn ($r) => $r === null ? ($fixed) : max($r, $fixed / 10), $records);
        $total = array_sum($w);

        return array_map(fn ($x) => round($x / $total, 5), $w);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function state(): array
    {
        return $this->state;
    }

    public function dir(): string
    {
        return self::dirFor($this->id);
    }

    public function planPath(): string
    {
        return $this->dir() . '/plan.json';
    }

    public function bundlePath(): string
    {
        return (string) $this->state['bundle'];
    }

    public function options(): array
    {
        return (array) ($this->state['options'] ?? []);
    }

    public function finished(): bool
    {
        return ($this->state['status'] ?? '') === 'finished';
    }

    public function attach(Context $ctx): void
    {
        $this->ctx = $ctx;
        $ctx->report = new Report((array) ($this->state['report'] ?? []));
    }

    /**
     * Run every remaining phase (CLI), or until $budget seconds are spent (one slice: the
     * control panel, `--slice`). A slice stops only between batches, saves its state and
     * leaves the job `paused`.
     *
     * @param callable(string $phase, int $done, ?int $total): void $progress
     * @return bool Whether the job finished.
     */
    public function run(callable $progress, ?float $budget = null): bool
    {
        $started = microtime(true);
        $ctx = $this->ctx;
        // Neither query log may grow for the life of a long import.
        ee()->db->save_queries = false;
        ee('Database')->getLog()->saveQueries(false);
        $this->state['status'] = 'running';
        $this->state['error'] = null;
        $this->save();

        $handlers = new Handlers($ctx);
        $batch = max(1, (int) ($this->options()['batch_size'] ?? 100));

        try {
            while ($this->state['phase_index'] < count($this->state['phases'])) {
                $phase = $this->state['phases'][$this->state['phase_index']];

                if ($phase === 'structure') {
                    (new StructureApplier($ctx))->apply();
                    $progress($phase, 1, 1);
                    $this->advance();
                    continue;
                }
                if ($phase === 'starter_templates') {
                    (new StarterTemplates($ctx))->build();
                    $progress($phase, 1, 1);
                    $this->advance();
                    continue;
                }
                if ($phase === 'menu_snippets') {
                    (new MenuSnippets($ctx))->build();
                    $progress($phase, 1, 1);
                    $this->advance();
                    continue;
                }
                if ($phase === 'structure_tree') {
                    (new StructureTree($ctx))->build();
                    $progress($phase, 1, 1);
                    $this->advance();
                    continue;
                }
                if ($phase === 'report') {
                    $handlers->finish($this);
                    $progress($phase, 1, 1);
                    $this->advance();
                    continue;
                }

                [$file, $total] = $this->fileFor($phase);
                $handler = $handlers->for($phase);
                $cursor = $ctx->bundle->cursor($file, (int) $this->state['offset']);
                $n = 0;
                $exhausted = false;
                while ($n < $batch) {
                    $record = $cursor->next();
                    if ($record === null) {
                        $exhausted = true;
                        break;
                    }
                    $this->inTransaction(fn () => $handler($record));
                    // Saving an EE entry leaves ~1 MB of cyclic garbage (model graphs): collecting
                    // per record keeps peak memory flat (8 MB over 2,059 posts, was 17 MB). The
                    // segfaults this was first blamed for were PCRE's JIT on ARM64 (Runtime::prepare).
                    gc_collect_cycles();
                    $n++;
                    $this->maybeCrash();
                }
                $this->state['offset'] = $cursor->offset();
                $this->state['done'] = (int) ($this->state['done'] ?? 0) + $n;
                $cursor->close();
                $progress($phase, (int) $this->state['done'], $total);

                if ($exhausted) {
                    $this->advance();
                } else {
                    $this->save();
                }
                Runtime::betweenBatches($ctx);

                if ($budget !== null && microtime(true) - $started >= $budget && $this->state['phase_index'] < count($this->state['phases'])) {
                    $this->state['status'] = 'paused';
                    $this->save();

                    return false;
                }
            }
        } catch (\Throwable $e) {
            $this->state['status'] = 'failed';
            // Database errors embed the whole statement (with content): keep the message readable.
            $this->state['error'] = mb_substr(strip_tags(html_entity_decode($e->getMessage(), ENT_QUOTES)), 0, 1000);
            $this->save();
            throw $e;
        }

        $this->state['status'] = 'finished';
        $this->save();

        return true;
    }

    /**
     * Run one slice of at most $seconds (whole batches). Convenience for run().
     */
    public function runFor(float $seconds, callable $progress): bool
    {
        return $this->run($progress, $seconds);
    }

    /**
     * Status for people: a job left `running` whose lock nobody holds (its process ended
     * or was killed) is `paused`, ready to resume.
     */
    public function displayStatus(): string
    {
        $status = (string) ($this->state['status'] ?? '');
        if ($status === 'running' && (new Lock())->holder() === null) {
            return 'paused';
        }

        return $status;
    }

    public function startedBy(): int
    {
        return (int) ($this->state['options']['started_by'] ?? 0);
    }

    /** Progress of the current phase: [phase, done, total]. */
    public function progress(): array
    {
        $phase = $this->currentPhase();
        $total = null;
        if (! in_array($phase, ['structure', 'structure_tree', 'starter_templates', 'menu_snippets', 'report', 'finished'], true) && $this->ctx) {
            $total = $this->fileFor($phase)[1];
        }

        return [$phase, (int) ($this->state['done'] ?? 0), $total];
    }

    /**
     * Replace the plan of a job that has not started (control panel plan review). The
     * phases follow the plan (SEO and redirects phases appear or disappear with it).
     */
    public function replacePlan(Plan $plan): void
    {
        if (($this->state['status'] ?? '') !== 'planned') {
            throw new \RuntimeException('The plan of a job that has started cannot be changed.');
        }
        $plan->validate();
        $plan->save($this->planPath());
        $this->state['plan_hash'] = $plan->hash();
        $this->state['phases'] = self::phases($plan, $this->state['options']['only'] ?? null, ! empty($this->state['options']['media_from']));
        $this->save();
    }

    public function currentPhase(): string
    {
        return (string) ($this->state['phases'][$this->state['phase_index']] ?? 'finished');
    }

    /**
     * @return array{0: string, 1: ?int} NDJSON file and record count for a phase
     */
    private function fileFor(string $phase): array
    {
        if (isset(self::PHASE_FILES[$phase])) {
            $what = ['members' => 'users', 'categories' => 'terms', 'category_parents' => 'terms', 'category_images' => 'terms', 'media' => 'media', 'comments' => 'comments', 'redirects_terms' => 'terms', 'redirects_media' => 'media', 'redirects_plugin' => 'redirects'][$phase];

            return [self::PHASE_FILES[$phase], $this->ctx->bundle->count($what)];
        }
        [$kind, $type] = explode(':', $phase, 2);

        return ["content/{$type}.ndjson", $this->ctx->bundle->count('content', $type)];
    }

    private function advance(): void
    {
        $this->state['phase_index']++;
        $this->state['offset'] = 0;
        $this->state['done'] = 0;
        $this->save();
    }

    private function save(): void
    {
        if ($this->ctx) {
            $this->state['report'] = $this->ctx->report->toArray();
        }
        ee()->db->where('job_id', $this->id)->update(CARAVAN_TABLE_PREFIX . 'jobs', [
            'status'     => $this->state['status'],
            'phase'      => $this->currentPhase(),
            'state'      => json_encode($this->state),
            'error'      => $this->state['error'],
            'updated_at' => time(),
        ]);
    }

    /**
     * One record = one transaction (its EE rows and its identity-map row).
     */
    private function inTransaction(callable $write): void
    {
        ee()->db->trans_begin();
        try {
            $write();
        } catch (\Throwable $e) {
            ee()->db->trans_rollback();
            throw $e;
        }
        if (ee()->db->trans_status() === false) {
            ee()->db->trans_rollback();
            throw new \RuntimeException('A database write failed; the record was rolled back.');
        }
        ee()->db->trans_commit();
    }

    /**
     * Dev-only: CARAVAN_DEBUG_DIE_AFTER_RECORDS makes the process exit after that many
     * records, after a write and before the batch offset is committed — the worst moment.
     */
    private function maybeCrash(): void
    {
        self::$recordsThisProcess++;
        // A constant, or the same name as an environment variable (the CLI cannot define constants).
        $limit = defined('CARAVAN_DEBUG_DIE_AFTER_RECORDS') ? (int) constant('CARAVAN_DEBUG_DIE_AFTER_RECORDS') : (int) getenv('CARAVAN_DEBUG_DIE_AFTER_RECORDS');
        if ($limit > 0 && self::$recordsThisProcess >= $limit) {
            fwrite(STDERR, 'CARAVAN_DEBUG_DIE_AFTER_RECORDS reached: exiting mid-batch' . PHP_EOL);
            exit(3);
        }
    }
}
