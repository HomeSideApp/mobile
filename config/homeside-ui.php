<?php

// Consumer-side overrides for homeside/nativephp-ui (the package config is
// merged underneath by mergeConfigFrom; these values win).
return [
    'pilot' => [
        // Development pilot: render ListDetail with the HomeSide UI components
        // instead of the legacy Blade view. Keep the old view as the default
        // until the pilot passes its gates.
        'list_detail' => (bool) env('HOMESIDE_UI_PILOT_LIST_DETAIL', false),
    ],
];
