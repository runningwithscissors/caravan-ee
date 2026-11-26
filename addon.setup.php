<?php

/**
 * Corral — imports Caravan bundles (WordPress exports) into ExpressionEngine.
 *
 * Names live here, once. EE requires the add-on folder, the `Corral_*` class names and
 * the language file name to be literal; everything else reads these constants.
 */
defined('CORRAL_NAME') || define('CORRAL_NAME', 'Corral');
defined('CORRAL_SLUG') || define('CORRAL_SLUG', 'corral');
defined('CORRAL_VERSION') || define('CORRAL_VERSION', '0.1.0');
defined('CORRAL_TABLE_PREFIX') || define('CORRAL_TABLE_PREFIX', 'corral_');

return [
    'author'      => 'Bison Digital',
    'author_url'  => 'https://gobison.digital',
    'name'        => CORRAL_NAME,
    'description' => 'Imports Caravan bundles (WordPress exports) into ExpressionEngine: channels, fields, categories, members, files and entries.',
    'version'     => CORRAL_VERSION,
    'namespace'   => 'BisonDigital\Corral',
    'settings_exist' => true,

    'requires' => [
        'php' => '8.1',
        'ee'  => '7.5.0',
    ],

    'commands' => [
        'corral:plan'   => 'BisonDigital\\Corral\\Commands\\CommandPlan',
        'corral:import' => 'BisonDigital\\Corral\\Commands\\CommandImport',
        'corral:resume' => 'BisonDigital\\Corral\\Commands\\CommandResume',
        'corral:status' => 'BisonDigital\\Corral\\Commands\\CommandStatus',
        'corral:undo'   => 'BisonDigital\\Corral\\Commands\\CommandUndo',
    ],
];
