<?php

return [
    // Primary map tile provider; falls back to permitted configurable provider when unconfigured or failing.
    'provider' => env('FOODEX_MAP_PROVIDER', ''),
    'tile_url' => env('FOODEX_MAP_TILE_URL', ''),
    'attribution' => env('FOODEX_MAP_ATTRIBUTION', ''),
    'fallback_tile_url' => env('FOODEX_MAP_FALLBACK_TILE_URL', 'https://basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png'),
    'fallback_attribution' => env('FOODEX_MAP_FALLBACK_ATTRIBUTION', '© OpenStreetMap contributors © CARTO'),
    'max_zoom' => (int) env('FOODEX_MAP_MAX_ZOOM', 19),
    'geocode_url' => env('FOODEX_MAP_GEOCODE_URL', ''),
];
