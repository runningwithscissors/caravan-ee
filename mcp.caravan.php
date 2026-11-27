<?php

use ExpressionEngine\Service\Addon\Mcp;

/**
 * Control panel: routes live in ControlPanel/Routes (Imports, New import, Plan, Run,
 * Report, Redirects, Undo). Super Admins only (ControlPanel\Page).
 */
class Caravan_mcp extends Mcp
{
    protected $addon_name = 'caravan';
}
