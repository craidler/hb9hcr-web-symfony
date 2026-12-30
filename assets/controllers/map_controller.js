import { Controller } from '@hotwired/stimulus';
import L from 'leaflet';

export default class extends Controller {
    static values = {
        source: String
    }

    connect() {
        // 'this.element' is automatically your <figure class="map"> element
        const s = document.querySelector(this.sourceValue);
        if (!s) return;

        const STATUS_COLORS = {
            unplanned: '#555555',   // Vorschlag
            planned: '#1a5c95',     // "Planned" in der Legende
            inprogress: '#2a81cb',  // "Activated" in der Legende
            complete: '#66ee66',
        };
        
        const i = JSON.parse(s.dataset.init);
        const canvasEl = this.element.querySelector('.canvas');

        const m = {
            canvas: L.map(canvasEl, { preferCanvas: true })
                .setView([i.lat, i.lng], i.zoom)
                .addLayer(L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
                    maxZoom: 19,
            })),
            polylines: L.featureGroup(),
            objects: L.featureGroup(),
        };

        s.querySelectorAll('[data-object]').forEach((objEl) => {
            const d = JSON.parse(objEl.dataset.object);
            const l = [d.lat, d.lng];
            L.circle(l, {
                color: objEl.dataset.color ?? STATUS_COLORS[d.status] ?? '#66ee66',
                radius: d.radius ?? 10,
            }).addTo(m.objects);
        });

        s.querySelectorAll('[data-polyline]').forEach((objEl) => {
            const d = JSON.parse(objEl.dataset.polyline), pts = [];

            objEl.querySelectorAll('[data-point]').forEach(pt => {
                pt = JSON.parse(pt.dataset.point);
                pts.push([pt.lat, pt.lng]);
            });

            L.polyline(pts, {color: d.color, weight: 12, opacity: .4}).addTo(m.polylines);
            L.polyline(pts, {color: d.color, weight: d.weight}).addTo(m.polylines);
        });

        m.polylines.addTo(m.canvas);
        m.objects.addTo(m.canvas).bringToFront();

        if (Object.hasOwn(i, 'fit')) {
            m.canvas.fitBounds(m[i.fit].getBounds());
        }

        // Fix Leaflet rendering gray/incomplete tiles if container size settled late
        setTimeout(() => m.canvas.invalidateSize(), 0);
    }
}
