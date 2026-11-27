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

    protected function boot(string $heading): void
    {
        ee()->lang->loadfile('caravan');
        self::requireAdmin();
        $this->setHeading($heading);
        $this->addBreadcrumb('', CARAVAN_NAME);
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
