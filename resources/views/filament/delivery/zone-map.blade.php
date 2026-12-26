<x-filament-panels::page>
    @php($candidate = \App\Support\Delivery\CandidateDeliveryZoneGeometry::all()[$record->code] ?? null)
    @php($hasSuppliedCorridor = $record->code === 'shahkot-road' && $record->draft_geometry !== null && \Illuminate\Support\Facades\DB::table('delivery_zone_candidate_imports')->where('delivery_zone_id', $record->id)->where('review_state', 'user_supplied_corridor')->exists())
    @if ($hasSuppliedCorridor)
        <div role="status" class="rounded-lg border border-amber-500 bg-amber-50 p-4 text-amber-950 dark:bg-amber-950 dark:text-amber-50">
            <strong>User-supplied 1 km corridor — review before activation.</strong>
            <p>The source describes straight segments between waypoints rather than a verified road trace. A 1 km corridor may not cover whole villages, and the previously reported route start lies outside this polygon.</p>
        </div>
    @endif
    @if ($candidate)
        <div role="status" class="rounded-lg border border-amber-500 bg-amber-50 p-4 text-amber-950 dark:bg-amber-950 dark:text-amber-50">
            <strong>Research is incomplete. Review the full route before activation.</strong>
            <p>{{ $candidate['geometry'] ? 'The researched outline covers only some settlement footprints.' : 'The settlement research does not include a boundary for this zone.' }} Map markers are candidate settlements; their locations and boundaries require review.</p>
            @if ($candidate['endpoint'])
                <p>Candidate endpoint: {{ $candidate['endpoint']['label'] }}. {{ $candidate['endpoint']['note'] }}</p>
            @endif
            <ul class="list-disc pl-5">
                @foreach ($candidate['limitations'] as $limitation)
                    <li>{{ $limitation }}</li>
                @endforeach
            </ul>
            <p>Source: <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">© OpenStreetMap contributors</a>. Research retrieved {{ $candidate['sources'][0]['retrieved_at'] ?? 'on the source date' }}.</p>
        </div>
    @endif
    <div class="space-y-4" x-data="deliveryZoneMap(@js($record->geometry), @js($record->draft_geometry), @js($candidate['settlements'] ?? []), @js(($candidate['geometry'] ?? null) !== null))" x-init="init()" wire:ignore>
        <p>Draw and edit the delivery boundary. Blue shows the saved active boundary. Orange shapes are the draft. Save the draft before activating it.</p>
        <div x-show="error" x-text="error" role="alert" class="text-danger-600"></div>
        <div x-ref="map" style="height: 560px; width: 100%; z-index: 0" aria-label="Delivery boundary map"></div>
        <div class="flex flex-wrap gap-3">
            <x-filament::button type="button" color="gray" x-show="candidateAvailable && !hasSavedDraft" x-bind:disabled="dirty" x-on:click="loadCandidate()">Load partial researched draft</x-filament::button>
            <x-filament::button type="button" x-on:click="save()">Save draft</x-filament::button>
            <x-filament::button type="button" color="success" x-bind:disabled="dirty || !hasSavedDraft" x-on:click="activate()">Activate saved draft</x-filament::button>
            <x-filament::button type="button" color="danger" x-on:click="archive()">Archive zone</x-filament::button>
        </div>
        <p class="text-sm text-gray-600">Purple points show candidate settlements, not village boundaries. Use the drawing controls to add polygons, edit their points or remove shapes. Draw disconnected polygons for separate villages. Map tiles are provided by OpenStreetMap.</p>
    </div>
    @once
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
        <link rel="stylesheet" href="https://unpkg.com/leaflet-draw@1.0.4/dist/leaflet.draw.css">
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
        <script src="https://unpkg.com/leaflet-draw@1.0.4/dist/leaflet.draw.js"></script>
        <script>
            function deliveryZoneMap(active, draft, settlements, candidateAvailable) {
                return {
                    map: null, editable: null, candidateMarkers: null, activeLayer: null, dirty: false,
                    hasSavedDraft: !!draft, candidateAvailable, error: '',
                    init() {
                        if (!window.L || !L.Control.Draw) { this.error = 'The map could not load. Check your connection and reload the page.'; return; }
                        this.map = L.map(this.$refs.map).setView([31.45, 73.71], 10);
                        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {maxZoom: 19, attribution: '&copy; OpenStreetMap contributors'}).addTo(this.map);
                        this.editable = new L.FeatureGroup().addTo(this.map);
                        this.candidateMarkers = new L.FeatureGroup().addTo(this.map);
                        this.drawActive(active);
                        this.loadDraft(draft ?? active);
                        settlements.forEach(settlement => {
                            const description = document.createElement('div');
                            description.textContent = `${settlement.name} — ${settlement.proximity.replaceAll('_', ' ')}. Candidate point, boundary not confirmed.`;
                            L.circleMarker([settlement.point.lat, settlement.point.lon], {radius: 4, color: '#7c3aed', fillOpacity: 0.8}).bindPopup(description).addTo(this.candidateMarkers);
                        });
                        this.map.addControl(new L.Control.Draw({draw: {polyline: false, rectangle: false, circle: false, circlemarker: false, marker: false, polygon: {allowIntersection: false}}, edit: {featureGroup: this.editable}}));
                        this.map.on(L.Draw.Event.CREATED, event => { this.editable.addLayer(event.layer); this.dirty = true; });
                        this.map.on(L.Draw.Event.EDITED, () => { this.dirty = true; });
                        this.map.on(L.Draw.Event.DELETED, () => { this.dirty = true; });
                        this.$wire.on('delivery-zone-saved', event => { this.hasSavedDraft = true; this.dirty = false; });
                        this.$wire.on('delivery-zone-candidate-loaded', event => {
                            this.editable.clearLayers(); this.loadDraft(event.geometry);
                            this.hasSavedDraft = true; this.dirty = false;
                            this.fitRoute();
                        });
                        this.$wire.on('delivery-zone-activated', event => { this.drawActive(event.geometry); this.hasSavedDraft = false; this.dirty = false; });
                        this.fitRoute();
                    },
                    fitRoute() {
                        const bounds = L.latLngBounds([]);
                        if (this.editable.getBounds().isValid()) bounds.extend(this.editable.getBounds());
                        if (this.candidateMarkers.getBounds().isValid()) bounds.extend(this.candidateMarkers.getBounds());
                        if (bounds.isValid()) this.map.fitBounds(bounds.pad(0.1));
                    },
                    drawActive(geometry) {
                        if (this.activeLayer) this.map.removeLayer(this.activeLayer);
                        if (geometry) this.activeLayer = L.geoJSON(geometry, {style: {color: '#2563eb', fillOpacity: 0.05, interactive: false}}).addTo(this.map);
                    },
                    loadDraft(geometry) {
                        if (!geometry) return;
                        geometry.coordinates.forEach(coordinates => {
                            L.geoJSON({type: 'Polygon', coordinates}, {style: {color: '#d97706'}})
                                .eachLayer(layer => this.editable.addLayer(layer));
                        });
                    },
                    async save() {
                        if (!this.map) return;
                        const polygons = [];
                        this.editable.eachLayer(layer => {
                            const geometry = layer.toGeoJSON().geometry;
                            if (geometry.type === 'Polygon') polygons.push(geometry.coordinates);
                            if (geometry.type === 'MultiPolygon') polygons.push(...geometry.coordinates);
                        });
                        await this.$wire.saveDraft(JSON.stringify({type: 'MultiPolygon', coordinates: polygons}), this.$wire.draftVersion);
                    },
                    async loadCandidate() {
                        if (!this.map || this.dirty || this.hasSavedDraft) return;
                        await this.$wire.loadCandidate(this.$wire.draftVersion);
                    },
                    async activate() {
                        if (!this.dirty && this.hasSavedDraft && confirm('Have you checked the entire route and all served settlements? The research outlines may be incomplete. Activate this saved boundary?')) await this.$wire.activate(this.$wire.draftVersion);
                    },
                    async archive() {
                        if (confirm('Archive this zone and remove it from active delivery coverage?')) await this.$wire.archive(this.$wire.activeVersion);
                    }
                };
            }
        </script>
    @endonce
</x-filament-panels::page>
