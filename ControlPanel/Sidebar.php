<?php

namespace BisonDigital\Caravan\ControlPanel;

use ExpressionEngine\Service\Addon\Controllers\Mcp\AbstractSidebar;

class Sidebar extends AbstractSidebar
{
    public $automatic = false;

    private const ITEMS = [
        'caravan_nav_imports'   => ['', 'index', 'plan', 'run', 'report'],
        'caravan_nav_new'       => ['start'],
        'caravan_nav_redirects' => ['redirects'],
        'caravan_nav_undo'      => ['undo'],
    ];

    private const TARGETS = [
        'caravan_nav_imports'   => '',
        'caravan_nav_new'       => 'start',
        'caravan_nav_redirects' => 'redirects',
        'caravan_nav_undo'      => 'undo',
    ];

    public function process()
    {
        ee()->lang->loadfile('caravan');
        $sidebar = $this->getSidebar();
        $segments = explode('/', trim((string) ee()->uri->uri_string, '/'));
        $i = array_search('caravan', $segments, true);
        $current = $i === false ? '' : ($segments[$i + 1] ?? '');

        // A count only where it means something: redirects being served.
        $counts = ['caravan_nav_redirects' => \BisonDigital\Caravan\Import\Redirects::available()
            ? (int) ee()->db->where('site_id', (int) ee()->config->item('site_id'))->count_all_results(\BisonDigital\Caravan\Import\Redirects::table())
            : 0];

        foreach (self::TARGETS as $label => $path) {
            $text = lang($label) . (! empty($counts[$label]) ? ' (' . number_format($counts[$label]) . ')' : '');
            $item = $sidebar->addItem($text, ee('CP/URL')->make('addons/settings/caravan' . ($path !== '' ? '/' . $path : '')));
            if (in_array($current, self::ITEMS[$label], true)) {
                $item->isActive();
            }
        }
    }
}
