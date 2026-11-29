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

    /** Identity-map kinds in the order people think of them, with their names. */
    private const ORDER = ['entry', 'comment', 'structure_page', 'structure_channel', 'post_type', 'field', 'field_group', 'status', 'taxonomy', 'term', 'media', 'media_dir', 'upload_dir', 'user', 'seo_channel', 'template', 'template_group', 'snippet'];

    private const KINDS = [
        'entry'             => ['entry', 'entries'],
        'comment'           => ['comment', 'comments'],
        'structure_page'    => ['Structure page', 'Structure pages'],
        'structure_channel' => ['Structure channel setting', 'Structure channel settings'],
        'post_type'         => ['channel', 'channels'],
        'field'             => ['field', 'fields'],
        'field_group'       => ['field group', 'field groups'],
        'status'            => ['status', 'statuses'],
        'taxonomy'          => ['category group', 'category groups'],
        'term'              => ['category', 'categories'],
        'media'             => ['file', 'files'],
        'media_dir'         => ['file folder', 'file folders'],
        'upload_dir'        => ['upload directory', 'upload directories'],
        'user'              => ['member', 'members'],
        'seo_channel'       => ['SEO channel setting', 'SEO channel settings'],
        'template'          => ['template', 'templates'],
        'template_group'    => ['template group', 'template groups'],
        'snippet'           => ['snippet', 'snippets'],
    ];

    /** A kind's name: capitalised plural for the table, or singular/plural to go with a count. */
    private static function kind(string $kind, ?int $n = null): string
    {
        [$one, $many] = self::KINDS[$kind] ?? [$kind, $kind];

        return $n === null ? ucfirst($many) : ($n === 1 ? $one : $many);
    }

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
        $deletes = [];
        $keeps = [];
        foreach (self::ORDER as $kind) {
            if (! isset($summary[$kind])) {
                continue;
            }
            $n = $summary[$kind];
            $rows[] = [self::kind($kind), $n['delete'], $n['keep']];
            if ($n['delete']) {
                $deletes[] = number_format($n['delete']) . ' ' . self::kind($kind, $n['delete']);
            }
            if ($n['keep']) {
                $keeps[] = number_format($n['keep']) . ' ' . self::kind($kind, $n['keep']);
            }
        }
        foreach (array_diff_key($summary, array_flip(self::ORDER)) as $kind => $n) { // kinds added later still show
            $rows[] = [$kind, $n['delete'], $n['keep']];
            $n['delete'] && $deletes[] = number_format($n['delete']) . ' ' . $kind;
            $n['keep'] && $keeps[] = number_format($n['keep']) . ' ' . $kind;
        }
        $table->setData($rows);
        $table->setNoResultsText('caravan_nothing_to_undo');

        $this->setBody('undo', [
            'sources'  => $sources,
            'source'   => $source,
            'host'     => (string) parse_url($source, PHP_URL_HOST),
            'table'    => $table->viewData(ee('CP/URL')->make('addons/settings/caravan/undo')),
            'hasItems' => (bool) $summary,
            'deletes'  => $deletes,
            'keeps'    => $keeps,
            'sliceUrl' => $this->link('undo_slice'),
            'pageUrl'  => $this->link('undo'),
            'strings'  => [
                'running' => lang('caravan_undoing'),
                'done'    => lang('caravan_undo_done'),
                'locked'  => lang('caravan_locked_elsewhere'),
                'mismatch'=> lang('caravan_undo_type_host'),
                'kept'    => lang('caravan_undo_kept'),
                'network' => lang('caravan_network_error'),
            ],
        ]);

        return $this;
    }
}
