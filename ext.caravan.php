<?php

use BisonDigital\Caravan\Import\Redirects;

/**
 * Serves the redirects Caravan's imports create (exp_caravan_redirects).
 *
 * Modelled on the ByElenor site add-on's coming-soon gate:
 * - core_template_route only runs for front-end template requests, never for the control
 *   panel or ?ACT= actions, so the lookup costs nothing there;
 * - it runs at priority 5, before Structure's route hook (10), so an old WordPress URL is
 *   redirected before Structure tries to resolve it (import refuses any old path that is a
 *   live page's new URL, so a redirect never hides a page);
 * - $config['caravan_redirects'] = 'n' switches serving off without uninstalling.
 *
 * A hit sends the status and Location headers and ends the request at once: EE's output
 * class would reset a status set through ee()->output (ByElenor's note).
 */
class Caravan_ext
{
    public $version;
    public $settings = [];

    public function __construct($settings = [])
    {
        $this->settings = $settings;
        $this->version = defined('CARAVAN_VERSION') ? CARAVAN_VERSION : ee('Addon')->get('caravan')->getVersion();
    }

    // The hooks are registered by upd.caravan.php ($methods). These satisfy EE's extension updater.
    public function activate_extension()
    {
        return true;
    }

    public function update_extension($current = '')
    {
        return true;
    }

    public function disable_extension()
    {
        return true;
    }

    public function core_template_route($uri)
    {
        $route = ee()->extensions->last_call;

        if (ee()->config->item('caravan_redirects') === 'n' || ! Redirects::available()) {
            return $route;
        }

        $siteId = (int) ee()->config->item('site_id');
        $path = Redirects::normalize('/' . ltrim((string) $uri, '/'));
        $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
        $hashes = [Redirects::hash($siteId, $path)];
        if ($query !== '') {
            array_unshift($hashes, Redirects::hash($siteId, $path . '?' . $query));
        }

        $row = ee()->db->select('id, new_url, status, old_hash')
            ->where('site_id', $siteId)
            ->where_in('old_hash', $hashes)
            ->get(Redirects::table())
            ->result_array();
        if (! $row) {
            return $route;
        }
        // Prefer the exact path+query match.
        usort($row, fn ($a, $b) => array_search($a['old_hash'], $hashes, true) <=> array_search($b['old_hash'], $hashes, true));
        $hit = $row[0];

        ee()->db->query(
            'UPDATE ' . ee()->db->dbprefix . Redirects::table() . ' SET hits = hits + 1, last_hit = ? WHERE id = ?',
            [time(), (int) $hit['id']]
        );

        $status = in_array((int) $hit['status'], [301, 302, 307, 308], true) ? (int) $hit['status'] : 301;
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Cache-Control: no-cache');
        header('Location: ' . $hit['new_url'], true, $status);
        exit;
    }
}
