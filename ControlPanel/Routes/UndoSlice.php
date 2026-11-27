<?php

namespace BisonDigital\Caravan\ControlPanel\Routes;

use BisonDigital\Caravan\ControlPanel\Page;
use BisonDigital\Caravan\Import\IdentityMap;
use BisonDigital\Caravan\Import\Lock;
use BisonDigital\Caravan\Import\Undo as UndoService;

/**
 * AJAX (POST, CSRF-checked by EE, Super Admin): one 10-second slice of an undo. The typed
 * host must match the source on every call.
 */
class UndoSlice extends Page
{
    protected $route_path = 'undo_slice';

    public function process($id = false)
    {
        ob_start(); // A notice printed by any code below must not corrupt the JSON (json() discards it).
        ee()->lang->loadfile('caravan');
        self::requireAdmin();
        if (! ee('Request')->isPost()) {
            self::json(['status' => 'error', 'message' => 'POST required'], 405);
        }
        $source = (string) ee()->input->post('source');
        $typed = trim((string) ee()->input->post('confirm'));
        $host = (string) parse_url($source, PHP_URL_HOST);
        if ($host === '' || ! hash_equals(strtolower($host), strtolower($typed))) {
            self::json(['status' => 'error', 'message' => lang('caravan_undo_type_host')], 400);
        }

        \BisonDigital\Caravan\Import\Context::bootCli();
        $lock = new Lock();
        if (! $lock->acquire()) {
            self::json(['status' => 'locked']);
        }
        $log = [];
        try {
            $done = (new UndoService(new IdentityMap($source)))->run(function (string $m) use (&$log) {
                $log[] = $m;
            }, 10.0);
        } catch (\Throwable $e) {
            $lock->release();
            self::json(['status' => 'error', 'message' => mb_substr($e->getMessage(), 0, 500)], 500);
        }
        $lock->release();
        self::json(['status' => $done ? 'done' : 'continuing', 'log' => $log]);
    }
}
