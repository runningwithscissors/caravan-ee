<?php

namespace BisonDigital\Caravan\ControlPanel;

use BisonDigital\Caravan\Import\ImportJob;
use ExpressionEngine\Service\Addon\Controllers\Mcp\AbstractRoute;

/**
 * Base for Caravan's control-panel routes: Super Admins only, checked on every request
 * (GET, POST and AJAX). An import creates channels, fields and members, and undo deletes
 * them. EE validates the CSRF token on every CP POST.
 */
abstract class Page extends AbstractRoute
{
    protected $addon_name = 'caravan';

    /** Job status → [badge tone, Font Awesome icon] (views/_partials/badge.php, and the run screen's script). */
    public const BADGES = [
        'planned'  => ['neutral', 'fa-clipboard-list'],
        'running'  => ['updated', 'fa-sync'],
        'paused'   => ['warning', 'fa-pause-circle'],
        'failed'   => ['removed', 'fa-exclamation-circle'],
        'finished' => ['created', 'fa-check-circle'],
    ];

    protected function boot(string $heading): void
    {
        ee()->lang->loadfile('caravan');
        self::requireAdmin();
        $this->setHeading($heading);
        $this->addBreadcrumb('', CARAVAN_NAME);
        ee()->cp->load_package_css('caravan'); // css/caravan.css, once per Caravan page
        \BisonDigital\Caravan\Import\Context::bootCli(); // session/cp/auth: present in the CP already; harmless
    }

    public static function requireAdmin(): void
    {
        if (! ee('Permission')->isSuperAdmin()) {
            if (ee('Request')->isAjax()) {
                self::json(['status' => 'error', 'message' => lang('unauthorized_access')], 403);
            }
            show_error(lang('unauthorized_access'), 403);
        }
    }

    /** Send JSON and stop. */
    public static function json(array $data, int $status = 200): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    protected function job($id): ImportJob
    {
        $job = ImportJob::load((string) $id);
        if (! $job) {
            show_error(lang('caravan_job_not_found'), 404);
        }

        return $job;
    }

    /**
     * Which job a screen is about, for the workflow-steps partial: source site, bundle file,
     * created date and status.
     *
     * @return array{site: string, bundle: string, created: string, status: string}
     */
    protected function jobContext(ImportJob $job): array
    {
        $row = ee()->db->select('source_site, bundle_path, created_at')->where('job_id', $job->id())->get(CARAVAN_TABLE_PREFIX . 'jobs')->row_array() ?: [];

        return [
            'site'    => (string) (parse_url((string) ($row['source_site'] ?? ''), PHP_URL_HOST) ?: ($row['source_site'] ?? '')),
            'bundle'  => basename((string) ($row['bundle_path'] ?? $job->bundlePath())),
            'created' => ! empty($row['created_at']) ? ee()->localize->human_time((int) $row['created_at']) : '',
            'status'  => $job->displayStatus(),
        ];
    }

    protected function alert(string $type, string $title, string $body = ''): void
    {
        $alert = ee('CP/Alert')->makeInline('caravan')->withTitle($title)->addToBody($body);
        $type === 'error' ? $alert->asIssue() : ($type === 'warning' ? $alert->asWarning() : $alert->asSuccess());
        $alert->now();
    }

    protected function deferAlert(string $type, string $title, string $body = ''): void
    {
        $alert = ee('CP/Alert')->makeInline('caravan')->withTitle($title)->addToBody($body);
        $type === 'error' ? $alert->asIssue() : ($type === 'warning' ? $alert->asWarning() : $alert->asSuccess());
        $alert->defer();
    }

    protected function link(string $path, array $query = []): string
    {
        return $this->url($path, true, $query);
    }
}
