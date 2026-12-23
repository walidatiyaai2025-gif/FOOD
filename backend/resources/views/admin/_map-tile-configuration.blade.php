<script>
window.FoodexMapTiles = Object.freeze({
    url: @json(config('foodex_maps.tile_url')),
    attribution: @json(config('foodex_maps.attribution')),
    maxZoom: @json(config('foodex_maps.max_zoom')),
});
window.foodexAddMapTiles = window.foodexAddMapTiles || function(map) {
    const tiles = window.FoodexMapTiles;
    if (!map || !window.L || !tiles || typeof tiles.url !== 'string' ||
        !/^https:\/\/[a-zA-Z0-9.-]+(?:\/[a-zA-Z0-9_{}./-]+)+$/.test(tiles.url) ||
        typeof tiles.attribution !== 'string' || !tiles.attribution.trim()) {
        // Keep operational markers and polygons visible even without tiles.
        return null;
    }
    return L.tileLayer(tiles.url, {
        maxZoom: Math.min(22, Math.max(1, Number(tiles.maxZoom) || 19)),
        attribution: tiles.attribution,
        errorTileUrl: '',
    }).addTo(map);
};
</script>
