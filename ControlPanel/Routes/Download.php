<?php

namespace BisonDigital\Caravan\ControlPanel\Routes;

use BisonDigital\Caravan\ControlPanel\Page;
use BisonDigital\Caravan\Import\ImportJob;
use BisonDigital\Caravan\Import\RedirectExport;
use BisonDigital\Caravan\Import\Redirects;

/**
 * Downloads, only through the authenticated CP: a job's files (report, redirects, plan) or,
 * with id "site", the site's redirects as CSV, nginx or Apache rules. The job directory is
 * under system/user/cache and is never reachable by URL.
 */
class Download extends Page
{
    protected $route_path = 'download';

    private const JOB_FILES = [
        'report.json'          => 'application/json',
        'report.md'            => 'text/markdown',
        'redirects.csv'        => 'text/csv',
        'redirects.nginx.conf' => 'text/plain',
        'redirects.htaccess'   => 'text/plain',
        'plan.json'            => 'application/json',
        'menus.json'           => 'application/json',
    ];

    public function process($id = false)
    {
        ee()->lang->loadfile('caravan');
        self::requireAdmin();
        $file = (string) ee()->input->get('file');

        if ($id === 'site') {
            $rows = Redirects::available() ? ee()->db->where('site_id', (int) ee()->config->item('site_id'))->order_by('old_path')->get(Redirects::table())->result_array() : [];
            $label = 'Redirects managed by ' . CARAVAN_NAME;
            switch ($file) {
                case 'nginx':
                    $this->send('caravan-redirects.nginx.conf', 'text/plain', RedirectExport::nginx($rows, $label));
                    // no break: send() exits
                case 'htaccess':
                    $this->send('caravan-redirects.htaccess', 'text/plain', RedirectExport::apache($rows, $label));
                    // no break
                default:
                    $this->send('caravan-redirects.csv', 'text/csv', RedirectExport::csv($rows));
            }
        }

        $job = ImportJob::load((string) $id);
        if (! $job || ! isset(self::JOB_FILES[$file]) || ! is_file($job->dir() . '/' . $file)) {
            show_404();
        }
        $this->send($file, self::JOB_FILES[$file], (string) file_get_contents($job->dir() . '/' . $file));
    }

    private function send(string $name, string $type, string $body): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $type . '; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($body));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo $body;
        exit;
    }
}
