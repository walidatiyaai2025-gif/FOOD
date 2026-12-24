<script>
window.FoodexMapTiles = Object.freeze({
    provider: @json((string) config('foodex_maps.provider', '')),
    url: @json((string) config('foodex_maps.tile_url', '')),
    attribution: @json((string) config('foodex_maps.attribution', '')),
    fallbackUrl: @json((string) config('foodex_maps.fallback_tile_url', '')),
    fallbackAttribution: @json((string) config('foodex_maps.fallback_attribution', '')),
    maxZoom: @json((int) config('foodex_maps.max_zoom', 19)),
    geocodeUrl: @json((string) config('foodex_maps.geocode_url', '')),
});
window.foodexAddMapTiles = window.foodexAddMapTiles || function(map, options = {}) {
    const tiles = window.FoodexMapTiles;
    const notify = (kind, code) => {
        if (typeof options?.[kind] === 'function') options[kind](code);
    };
    const isValidHttpsTile = (url, attr) => typeof url === 'string' &&
        /^https:\/\/[a-zA-Z0-9.-]+(?:\/[a-zA-Z0-9_{}.\/-]+)+$/.test(url) &&
        typeof attr === 'string' && !!attr.trim();

    let activeUrl = tiles?.url;
    let activeAttr = tiles?.attribution;
    if (!isValidHttpsTile(activeUrl, activeAttr)) {
        if (isValidHttpsTile(tiles?.fallbackUrl, tiles?.fallbackAttribution)) {
            activeUrl = tiles.fallbackUrl;
            activeAttr = tiles.fallbackAttribution;
        } else {
            notify('onUnavailable', 'tiles-unconfigured');
            return null;
        }
    }
    if (!map || !window.L) {
        notify('onUnavailable', 'tiles-unconfigured');
        return null;
    }

    const createLayer = (url, attr, isFallback) => {
        const layer = L.tileLayer(url, {
            maxZoom: Math.min(22, Math.max(1, Number(tiles.maxZoom) || 19)),
            attribution: attr,
            errorTileUrl: '',
        });
        let errorReported = false;
        if (typeof layer.on === 'function') {
            layer.on('tileerror', () => {
                if (errorReported) return;
                errorReported = true;
                if (!isFallback && isValidHttpsTile(tiles?.fallbackUrl, tiles?.fallbackAttribution) && url !== tiles.fallbackUrl) {
                    map.removeLayer?.(layer);
                    createLayer(tiles.fallbackUrl, tiles.fallbackAttribution, true).addTo(map);
                    return;
                }
                notify('onTileError', 'tiles-error');
            });
        }
        return layer;
    };

    return createLayer(activeUrl, activeAttr, activeUrl === tiles?.fallbackUrl).addTo(map);
};
</script>
