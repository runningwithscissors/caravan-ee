<?php

/**
 * Caravan for ExpressionEngine — imports bundles exported by Caravan for WordPress.
 *
 * Names live here, once. EE requires the add-on folder, the `Caravan_*` class names and
 * the language file name to be literal; everything else reads these constants.
 */
defined('CARAVAN_NAME') || define('CARAVAN_NAME', 'Caravan');
defined('CARAVAN_SLUG') || define('CARAVAN_SLUG', 'caravan');
defined('CARAVAN_VERSION') || define('CARAVAN_VERSION', '0.4.0');
defined('CARAVAN_TABLE_PREFIX') || define('CARAVAN_TABLE_PREFIX', 'caravan_');

return [
    'author'      => 'Bison Digital',
    'author_url'  => 'https://gobison.digital',
    'name'        => CARAVAN_NAME,
    'description' => 'Imports WordPress sites exported by Caravan for WordPress: channels, fields, categories, members, files and entries.',
    'version'     => CARAVAN_VERSION,
    'namespace'   => 'BisonDigital\Caravan',
    'settings_exist' => true,

    'requires' => [
        'php' => '8.1',
        'ee'  => '7.5.0',
    ],

    'commands' => [
        'caravan:plan'   => 'BisonDigital\\Caravan\\Commands\\CommandPlan',
        'caravan:import' => 'BisonDigital\\Caravan\\Commands\\CommandImport',
        'caravan:resume' => 'BisonDigital\\Caravan\\Commands\\CommandResume',
        'caravan:status' => 'BisonDigital\\Caravan\\Commands\\CommandStatus',
        'caravan:undo'   => 'BisonDigital\\Caravan\\Commands\\CommandUndo',
    ],
];
