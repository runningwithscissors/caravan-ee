<?php

namespace BisonDigital\Corral\ControlPanel;

use ExpressionEngine\Service\Addon\Controllers\Mcp\AbstractSidebar;

class Sidebar extends AbstractSidebar
{
    public $automatic = false;

    private const ITEMS = [
        'corral_nav_imports'   => ['', 'index', 'plan', 'run', 'report'],
        'corral_nav_new'       => ['start'],
        'corral_nav_redirects' => ['redirects'],
        'corral_nav_undo'      => ['undo'],
    ];

    private const TARGETS = [
        'corral_nav_imports'   => '',
        'corral_nav_new'       => 'start',
        'corral_nav_redirects' => 'redirects',
        'corral_nav_undo'      => 'undo',
    ];

    public function process()
    {
        ee()->lang->loadfile('corral');
        $sidebar = $this->getSidebar();
        $segments = explode('/', trim((string) ee()->uri->uri_string, '/'));
        $i = array_search('corral', $segments, true);
        $current = $i === false ? '' : ($segments[$i + 1] ?? '');

        foreach (self::TARGETS as $label => $path) {
            $item = $sidebar->addItem(lang($label), ee('CP/URL')->make('addons/settings/corral' . ($path !== '' ? '/' . $path : '')));
            if (in_array($current, self::ITEMS[$label], true)) {
                $item->isActive();
            }
        }
    }
}
