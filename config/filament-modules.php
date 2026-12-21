<?php

declare(strict_types=1);

// config for Coolsam/Modules
return [
    'mode' => Coolsam\Modules\Enums\ConfigMode::BOTH->value, // 'plugins' or 'panels', determines how the Filament Modules are registered
    'auto-register-plugins' => false, // off: Core registers the plugins of every enabled module (ModuleFilamentPlugins), wherever the module lives; Coolsam's glob only sees Modules/.
    'clusters' => [
        'enabled' => true, // whether to enable the clusters feature which allows you to group each module's filament resources and pages into a cluster
        'use-top-navigation' => false, // display the main cluster menu in the top navigation and the sub-navigation in the side menu, which improves the UI
    ],
    'panels' => [
        'group' => 'Panels', // the group name for the panels in the navigation
        'group-icon' => Filament\Support\Icons\Heroicon::OutlinedRectangleStack,
        'group-sort' => 0, // the sort order of the panels group in the navigation
        'open-in-new-tab' => false, // whether to open the panels in a new tab
        'launcher' => true, // the coolsam/filament-panel-launcher waffle owns panel switching, so module panel links leave the classic navigation group
    ],
];
