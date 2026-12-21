<?php

declare(strict_types=1);

/*
| The application's own Laraplate settings. They win over Core's defaults for every key set here.
| The id, path and guard of the panel are Core's: `admin`, `admin`, `admin`.
*/

return [
    'panel' => [
        'enabled' => true,
        'default' => true,
        'vite_theme' => 'resources/css/app.css',
    ],
];
