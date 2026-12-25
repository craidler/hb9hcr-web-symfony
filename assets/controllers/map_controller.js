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

        const i = JSON.parse(s.dataset.init);
        const canvasEl = this.element.querySelector('.canvas');

        const m = {
            canvas: L.map(canvasEl, { preferCanvas: true })
                .setView([i.lat, i.lng], i.zoom)
                .addLayer(L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 })),
            objects: L.featureGroup(),
        };

        s.querySelectorAll('[data-object]').forEach((objEl) => {
            const d = JSON.parse(objEl.dataset.object);
            const l = [d.lat, d.lng];
            L.circle(l, {
                color: objEl.dataset.color ?? (d.type == 'WW2' ? '#b14137' : '#fedc00'),
                radius: d.radius ?? 10,
            }).addTo(m.objects);
        });

        m.objects.addTo(m.canvas).bringToFront();

        if (Object.hasOwn(i, 'fit')) {
            m.canvas.fitBounds(m[i.fit].getBounds());
        }

        // Fix Leaflet rendering gray/incomplete tiles if container size settled late
        setTimeout(() => m.canvas.invalidateSize(), 0);
    }
}
