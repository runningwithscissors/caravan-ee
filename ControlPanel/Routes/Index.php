<?php

namespace BisonDigital\Caravan\ControlPanel\Routes;

use BisonDigital\Caravan\ControlPanel\Page;
use BisonDigital\Caravan\Import\ImportJob;
use BisonDigital\Caravan\Import\Summary;

/** Imports: every job, newest first, 50 per page, with its status and next action. */
class Index extends Page
{
    protected $route_path = 'index';

    private const PER_PAGE = 50;

    public function process($id = false)
    {
        $this->boot(lang('caravan_nav_imports'));

        $table = ee('CP/Table', ['sortable' => false, 'autosort' => false]);
        $table->setColumns([
            'caravan_col_started',
            'caravan_col_by',
            'caravan_col_source' => ['encode' => false],
            'caravan_col_status' => ['encode' => false],
            'caravan_col_phase',
            'caravan_col_actions' => ['encode' => false],
        ]);
        $table->setNoResultsText('caravan_no_imports', 'caravan_nav_new', $this->link('start'));

        // Only this page's jobs, and their members' names in one query.
        $total = (int) ee()->db->count_all(CARAVAN_TABLE_PREFIX . 'jobs');
        $page = max(1, (int) ee()->input->get('page'));
        $rows = ee()->db->select('job_id, source_site, created_at')->order_by('created_at', 'desc')
            ->limit(self::PER_PAGE, ($page - 1) * self::PER_PAGE)->get(CARAVAN_TABLE_PREFIX . 'jobs')->result_array();
        $jobs = [];
        foreach ($rows as $row) {
            if ($job = ImportJob::load($row['job_id'])) {
                $jobs[] = [$row, $job];
            }
        }
        $memberIds = array_values(array_unique(array_filter(array_map(fn ($j) => $j[1]->startedBy(), $jobs))));
        $members = $memberIds ? ee('Model')->get('Member', $memberIds)->fields('member_id', 'screen_name')->all()->getDictionary('member_id', 'screen_name') : [];

        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $data = [];
        foreach ($jobs as [$row, $job]) {
            $status = $job->displayStatus();
            $by = $job->startedBy();
            $data[] = [
                ee()->localize->human_time((int) $row['created_at']),
                $by ? ($members[$by] ?? '#' . $by) : lang('caravan_cli'),
                '<span class="cv-mono" title="' . $e($row['source_site']) . '">' . $e(parse_url((string) $row['source_site'], PHP_URL_HOST) ?: $row['source_site']) . '</span>',
                ee('View')->make('caravan:_partials/badge')->render(['status' => $status]),
                $status === 'finished' ? '—' : Summary::phaseLabel($job->currentPhase()) . (! empty($job->state()['done']) ? ' (' . number_format((int) $job->state()['done']) . ')' : ''),
                $this->actions($job, $status),
            ];
        }
        $table->setData($data);

        $base = ee('CP/URL')->make('addons/settings/caravan');
        $this->setBody('index', [
            'table'      => $table->viewData($base),
            'pagination' => $total > self::PER_PAGE ? ee('CP/Pagination', $total)->perPage(self::PER_PAGE)->currentPage($page)->render($base) : '',
            'newUrl'     => $this->link('start'),
        ]);

        return $this;
    }

    /** The next sensible action as the primary button, the others secondary. */
    private function actions(ImportJob $job, string $status): string
    {
        $id = $job->id();
        $links = match ($status) {
            'planned'          => [['plan/' . $id, 'caravan_review_plan', true], ['run/' . $id, 'caravan_run', false]],
            'paused', 'failed' => [['run/' . $id, 'caravan_resume', true]],
            'running'          => [['run/' . $id, 'caravan_watch', true]],
            'finished'         => [['report/' . $id, 'caravan_report', true]],
            default            => [],
        };
        $out = [];
        foreach ($links as [$path, $label, $primary]) {
            $out[] = '<a class="button button--small button--' . ($primary ? 'primary' : 'default') . '" href="' . $this->link($path) . '">' . lang($label) . '</a>';
        }

        return implode(' ', $out);
    }
}
