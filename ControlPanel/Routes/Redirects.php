<?php

namespace BisonDigital\Caravan\ControlPanel\Routes;

use BisonDigital\Caravan\ControlPanel\Page;
use BisonDigital\Caravan\Import\Redirects as RedirectTable;

/** The redirects Caravan serves: list, search, bulk delete, and server-rule downloads. */
class Redirects extends Page
{
    protected $route_path = 'redirects';

    public function process($id = false)
    {
        $this->boot(lang('caravan_nav_redirects'));
        $this->addBreadcrumb('redirects', lang('caravan_nav_redirects'));
        $siteId = (int) ee()->config->item('site_id');
        $table = RedirectTable::table();

        if (ee('Request')->isPost() && ee()->input->post('bulk_action') === 'remove') {
            $ids = array_values(array_filter(array_map('intval', (array) ee()->input->post('selection'))));
            if ($ids) {
                ee()->db->where('site_id', $siteId)->where_in('id', $ids)->delete($table);
                ee()->db->where('kind', 'redirect')->where_in('ee_id', $ids)->delete(CARAVAN_TABLE_PREFIX . 'ids');
                $this->deferAlert('success', count($ids) === 1 ? lang('caravan_redirect_deleted') : sprintf(lang('caravan_redirects_deleted'), count($ids)));
            }
            ee()->functions->redirect($this->link('redirects'));
        }

        $search = trim((string) ee()->input->get('search'));
        $page = max(1, (int) ee()->input->get('page'));
        $perPage = 50;
        $query = function () use ($siteId, $search, $table) {
            ee()->db->from($table)->where('site_id', $siteId);
            if ($search !== '') {
                ee()->db->group_start()->like('old_path', $search)->or_like('new_url', $search)->group_end();
            }
        };
        $query();
        $total = ee()->db->count_all_results();
        $query();
        $rows = ee()->db->order_by('old_path')->limit($perPage, ($page - 1) * $perPage)->get()->result_array();

        $cpTable = ee('CP/Table', ['sortable' => false, 'autosort' => false]);
        $cpTable->setColumns(['caravan_col_old' => ['encode' => false], 'caravan_col_new' => ['encode' => false], 'caravan_col_status', 'caravan_col_hits', 'caravan_col_last_hit', 'caravan_col_source', ['type' => \ExpressionEngine\Library\CP\Table::COL_CHECKBOX]]);
        $cpTable->setNoResultsText('caravan_no_redirects');
        $data = [];
        foreach ($rows as $r) {
            $data[] = [
                '<span class="cv-mono">' . htmlspecialchars($r['old_path']) . '</span>',
                '<span class="cv-mono">' . htmlspecialchars($r['new_url']) . '</span>',
                (int) $r['status'],
                (int) $r['hits'],
                $r['last_hit'] ? ee()->localize->human_time((int) $r['last_hit']) : '—',
                (string) (parse_url($r['source_site'], PHP_URL_HOST) ?: $r['source_site']),
                ['name' => 'selection[]', 'value' => (int) $r['id'], 'data' => ['confirm' => htmlspecialchars($r['old_path'])]],
            ];
        }
        $cpTable->setData($data);

        ee()->javascript->set_global('lang.remove_confirm', lang('caravan_redirect') . ': <b>### ' . lang('caravan_nav_redirects') . '</b>');
        ee()->cp->add_js_script(['file' => ['cp/confirm_remove']]);

        $base = ee('CP/URL')->make('addons/settings/caravan/redirects', $search !== '' ? ['search' => $search] : []);
        $pagination = ee('CP/Pagination', $total)->perPage($perPage)->currentPage($page)->render($base);

        $this->setBody('redirects', [
            'table'      => $cpTable->viewData(ee('CP/URL')->make('addons/settings/caravan/redirects')),
            'pagination' => $pagination,
            'total'      => $total,
            'search'     => $search,
            'action'     => $this->link('redirects'),
            'downloads'  => [
                lang('caravan_download_csv')      => $this->link('download/site', ['file' => 'csv']),
                lang('caravan_download_nginx')    => $this->link('download/site', ['file' => 'nginx']),
                lang('caravan_download_htaccess') => $this->link('download/site', ['file' => 'htaccess']),
            ],
            'serving'    => ee()->config->item('caravan_redirects') !== 'n',
        ]);

        return $this;
    }
}
