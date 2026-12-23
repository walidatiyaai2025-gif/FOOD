<script>
window.FoodexMapTiles = Object.freeze({
    provider: @json((string) config('foodex_maps.provider', '')),
    url: @json((string) config('foodex_maps.tile_url', '')),
    attribution: @json((string) config('foodex_maps.attribution', '')),
    maxZoom: @json((int) config('foodex_maps.max_zoom', 19)),
    geocodeUrl: @json((string) config('foodex_maps.geocode_url', '')),
});
window.foodexAddMapTiles = window.foodexAddMapTiles || function(map, options = {}) {
    const tiles = window.FoodexMapTiles;
    const notify = (kind, code) => {
        if (typeof options?.[kind] === 'function') options[kind](code);
    };
    if (!map || !window.L || !tiles || typeof tiles.url !== 'string' ||
        !/^https:\/\/[a-zA-Z0-9.-]+(?:\/[a-zA-Z0-9_{}./-]+)+$/.test(tiles.url) ||
        typeof tiles.attribution !== 'string' || !tiles.attribution.trim()) {
        // Keep operational markers and polygons visible even without tiles.
        notify('onUnavailable', 'tiles-unconfigured');
        return null;
    }
    const layer = L.tileLayer(tiles.url, {
        maxZoom: Math.min(22, Math.max(1, Number(tiles.maxZoom) || 19)),
        attribution: tiles.attribution,
        errorTileUrl: '',
    });
    let errorReported = false;
    if (typeof layer.on === 'function') {
        layer.on('tileerror', () => {
            if (errorReported) return;
            errorReported = true;
            notify('onTileError', 'tiles-error');
        });
    }
    return layer.addTo(map);
};
</script>
