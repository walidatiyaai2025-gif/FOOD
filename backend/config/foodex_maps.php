<?php

return [
    // Tiles require an explicitly provisioned, licensed provider. Never silently
    // fall back to the public OpenStreetMap servers (which may return 403).
    'provider' => env('FOODEX_MAP_PROVIDER', ''),
    'tile_url' => env('FOODEX_MAP_TILE_URL', ''),
    'attribution' => env('FOODEX_MAP_ATTRIBUTION', ''),
    'max_zoom' => (int) env('FOODEX_MAP_MAX_ZOOM', 19),
    'geocode_url' => env('FOODEX_MAP_GEOCODE_URL', ''),
];
