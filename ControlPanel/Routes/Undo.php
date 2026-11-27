<?php

namespace BisonDigital\Caravan\ControlPanel\Routes;

use BisonDigital\Caravan\ControlPanel\Page;
use BisonDigital\Caravan\Import\IdentityMap;
use BisonDigital\Caravan\Import\Undo as UndoService;

/**
 * Undo an import: what would be deleted, then a confirmation that requires typing the
 * source site's host. The deletion runs in slices (UndoSlice), as it can exceed one request.
 */
class Undo extends Page
{
    protected $route_path = 'undo';

    public function process($id = false)
    {
        $this->boot(lang('caravan_nav_undo'));
        $this->addBreadcrumb('undo', lang('caravan_nav_undo'));
        ee()->cp->load_package_js('caravan');

        $sources = array_column(ee()->db->distinct()->select('source_site')->get(CARAVAN_TABLE_PREFIX . 'ids')->result_array(), 'source_site');
        $source = (string) ee()->input->get('source');
        if ($source === '' && count($sources) === 1) {
            $source = $sources[0];
        }
        $summary = $source !== '' && in_array($source, $sources, true) ? (new UndoService(new IdentityMap($source)))->summary() : [];

        $table = ee('CP/Table', ['sortable' => false, 'autosort' => false]);
        $table->setColumns(['caravan_col_kind', 'caravan_col_delete', 'caravan_col_keep']);
        $rows = [];
        foreach ($summary as $kind => $n) {
            $rows[] = [$kind, $n['delete'], $n['keep']];
        }
        $table->setData($rows);
        $table->setNoResultsText('caravan_nothing_to_undo');

        $this->setBody('undo', [
            'sources'  => $sources,
            'source'   => $source,
            'host'     => (string) parse_url($source, PHP_URL_HOST),
            'table'    => $table->viewData(ee('CP/URL')->make('addons/settings/caravan/undo')),
            'hasItems' => (bool) $summary,
            'sliceUrl' => $this->link('undo_slice'),
            'pageUrl'  => $this->link('undo'),
            'strings'  => [
                'running' => lang('caravan_undoing'),
                'done'    => lang('caravan_undo_done'),
                'locked'  => lang('caravan_locked_elsewhere'),
                'mismatch'=> lang('caravan_undo_type_host'),
                'network' => lang('caravan_network_error'),
            ],
        ]);

        return $this;
    }
}
