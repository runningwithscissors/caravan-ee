<?php

/**
 * Placeholder control panel page. The full screen (upload, plan review, background run)
 * comes in a later release; until then Corral runs from the EE command line.
 */
class Corral_mcp
{
    public function index()
    {
        ee()->lang->loadfile('corral');

        return [
            'heading' => CORRAL_NAME,
            'body'    => ee('View')->make('corral:index')->render([
                'commands' => [
                    'php system/ee/eecli.php corral:plan <bundle.zip>',
                    'php system/ee/eecli.php corral:import <bundle.zip> --media-from=<wp-uploads-dir>',
                    'php system/ee/eecli.php corral:status',
                    'php system/ee/eecli.php corral:undo --force',
                ],
            ]),
        ];
    }
}
