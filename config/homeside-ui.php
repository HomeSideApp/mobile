<?php

// Consumer-side overrides for homeside/nativephp-ui (the package config is
// merged underneath by mergeConfigFrom; these values win).
return [
    'pilot' => [
        // Development pilot: render screens with the HomeSide UI components
        // instead of the legacy Blade views. Keep the old views as the default
        // until the pilot passes its gates.
        //
        // HOMESIDE_UI_PILOT=true turns every pilot screen on at once (device
        // validation builds); HOMESIDE_UI_PILOT_SCREENS is a comma-separated
        // list of screen keys (lists, list_detail, recipes, recipe_detail,
        // recipe_cook, recipe_form, expenses, expense_form, households, house,
        // profile).
        'all' => (bool) env('HOMESIDE_UI_PILOT', false),
        'list_detail' => (bool) env('HOMESIDE_UI_PILOT_LIST_DETAIL', false),
        'screens' => array_values(array_filter(array_map('trim', explode(',', (string) env('HOMESIDE_UI_PILOT_SCREENS', ''))))),
    ],
];
