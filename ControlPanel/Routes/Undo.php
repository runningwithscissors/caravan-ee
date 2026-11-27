<?php

namespace BisonDigital\Corral\ControlPanel\Routes;

use BisonDigital\Corral\ControlPanel\Page;
use BisonDigital\Corral\Import\IdentityMap;
use BisonDigital\Corral\Import\Undo as UndoService;

/**
 * Undo an import: what would be deleted, then a confirmation that requires typing the
 * source site's host. The deletion runs in slices (UndoSlice), as it can exceed one request.
 */
class Undo extends Page
{
    protected $route_path = 'undo';

    public function process($id = false)
    {
        $this->boot(lang('corral_nav_undo'));
        $this->addBreadcrumb('undo', lang('corral_nav_undo'));
        ee()->cp->load_package_js('corral');

        $sources = array_column(ee()->db->distinct()->select('source_site')->get(CORRAL_TABLE_PREFIX . 'ids')->result_array(), 'source_site');
        $source = (string) ee()->input->get('source');
        if ($source === '' && count($sources) === 1) {
            $source = $sources[0];
        }
        $summary = $source !== '' && in_array($source, $sources, true) ? (new UndoService(new IdentityMap($source)))->summary() : [];

        $table = ee('CP/Table', ['sortable' => false, 'autosort' => false]);
        $table->setColumns(['corral_col_kind', 'corral_col_delete', 'corral_col_keep']);
        $rows = [];
        foreach ($summary as $kind => $n) {
            $rows[] = [$kind, $n['delete'], $n['keep']];
        }
        $table->setData($rows);
        $table->setNoResultsText('corral_nothing_to_undo');

        $this->setBody('undo', [
            'sources'  => $sources,
            'source'   => $source,
            'host'     => (string) parse_url($source, PHP_URL_HOST),
            'table'    => $table->viewData(ee('CP/URL')->make('addons/settings/corral/undo')),
            'hasItems' => (bool) $summary,
            'sliceUrl' => $this->link('undo_slice'),
            'pageUrl'  => $this->link('undo'),
            'strings'  => [
                'running' => lang('corral_undoing'),
                'done'    => lang('corral_undo_done'),
                'locked'  => lang('corral_locked_elsewhere'),
                'mismatch'=> lang('corral_undo_type_host'),
                'network' => lang('corral_network_error'),
            ],
        ]);

        return $this;
    }
}
