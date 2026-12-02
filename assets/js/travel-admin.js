/* Admin bike map: live moving marker, growing route, route replay, and live "on the road" map. */
(function () {
    'use strict';
    var C = window.TRADMIN || {};
    if (!window.L) return;
    var $ = function (id) { return document.getElementById(id); };
    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function tiles(m) { L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(m); }
    function hav(a, b) {
        var R = 6371000, r = Math.PI / 180, dLat = (b[0] - a[0]) * r, dLng = (b[1] - a[1]) * r;
        var x = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(a[0] * r) * Math.cos(b[0] * r) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
        return 2 * R * Math.asin(Math.min(1, Math.sqrt(x)));
    }
    function bearing(a, b) {
        var r = Math.PI / 180, y = Math.sin((b[1] - a[1]) * r) * Math.cos(b[0] * r);
        var x = Math.cos(a[0] * r) * Math.sin(b[0] * r) - Math.sin(a[0] * r) * Math.cos(b[0] * r) * Math.cos((b[1] - a[1]) * r);
        return (Math.atan2(y, x) / r + 360) % 360;
    }
    function ago(ts) {
        var s = Math.max(0, Math.round(Date.now() / 1000 - ts));
        return s < 60 ? s + ' sec ago' : s < 3600 ? Math.floor(s / 60) + ' min ago' : Math.floor(s / 3600) + ' h ' + Math.floor((s % 3600) / 60) + ' min ago';
    }
    function fmtTime(ts) { var d = new Date(ts * 1000); return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }); }
    function bikeIcon(cls) {
        return L.divIcon({ className: 'tr-bike ' + (cls || ''), html: '<div class="tr-bike-pulse"></div><div class="tr-bike-body">🏍</div>', iconSize: [44, 44], iconAnchor: [22, 22] });
    }
    var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* smooth glide of a marker along a list of points (ms total) */
    function glide(marker, path, ms, onStep, done) {
        if (!path.length) { if (done) done(); return; }
        if (reduce || ms <= 0) { marker.setLatLng(path[path.length - 1]); if (onStep) onStep(path.length - 1, 1); if (done) done(); return; }
        var start = marker.getLatLng(), pts = [[start.lat, start.lng]].concat(path), seg = [], tot = 0, i;
        for (i = 1; i < pts.length; i++) { var d = hav(pts[i - 1], pts[i]); seg.push(d); tot += d; }
        if (tot < 1) { marker.setLatLng(path[path.length - 1]); if (done) done(); return; }
        var t0 = performance.now();
        (function frame(now) {
            var f = Math.min(1, (now - t0) / ms), want = f * tot, acc = 0, k = 0;
            while (k < seg.length - 1 && acc + seg[k] < want) { acc += seg[k]; k++; }
            var p = seg[k] ? (want - acc) / seg[k] : 1, a = pts[k], b = pts[k + 1];
            marker.setLatLng([a[0] + (b[0] - a[0]) * p, a[1] + (b[1] - a[1]) * p]);
            if (onStep) onStep(k, f);
            if (f < 1) requestAnimationFrame(frame); else if (done) done();
        })(t0);
    }

    /* ================= trip detail ================= */
    var el = $('trAdminMap');
    if (el && C.trip) {
        var trip = C.trip, route = (C.route || []).slice(), map = L.map(el), live = trip.status === 'active';
        tiles(map);
        var done = L.polyline([], { color: '#2563eb', weight: 5, opacity: .9 }).addTo(map);
        var ghost = L.polyline([], { color: '#94a3b8', weight: 4, opacity: .5, dashArray: '6 8' }).addTo(map);
        var startDot = null, endDot = null, bike = null, lastId = 0, lastTs = 0, busy = false;
        function ll(p) { return [p[0], p[1]]; }
        function drawAll() {
            done.setLatLngs(route.map(ll));
            if (route.length) {
                lastId = route[route.length - 1][3]; lastTs = route[route.length - 1][2];
                if (!startDot) startDot = L.circleMarker(ll(route[0]), { radius: 8, color: '#16a34a', fillColor: '#16a34a', fillOpacity: 1 }).addTo(map).bindTooltip('Start ' + fmtTime(route[0][2]), { permanent: true, direction: 'left' });
                if (!live && !endDot) endDot = L.circleMarker(ll(route[route.length - 1]), { radius: 8, color: '#dc2626', fillColor: '#dc2626', fillOpacity: 1 }).addTo(map).bindTooltip('End ' + fmtTime(route[route.length - 1][2]), { permanent: true, direction: 'right' });
                bike = L.marker(ll(route[route.length - 1]), { icon: bikeIcon(live ? 'live' : ''), zIndexOffset: 1000 }).addTo(map).bindTooltip(esc(trip.name), { direction: 'top', offset: [0, -18] });
                map.fitBounds(done.getBounds().pad(0.15), { maxZoom: 17 });
            } else {
                map.setView([22.24, 68.97], 13);
                el.insertAdjacentHTML('afterend', '<div class="small text-muted mb-2" id="trNoGps">No GPS points yet — the map will move as soon as the phone sends its location.</div>');
            }
        }
        drawAll();
        window.__trDebug = { bikeLatLng: function () { return bike ? bike.getLatLng() : null; }, routeLen: function () { return done.getLatLngs().length; } };

        /* ---- live updates (running trip) ---- */
        function seen() { var s = $('trSeen'); if (s) s.textContent = lastTs ? 'last GPS ' + ago(lastTs) + ' · ' + fmtTime(lastTs) : 'waiting for GPS…'; }
        function poll() {
            if (busy || !live || document.visibilityState !== 'visible' || playing) return;
            busy = true;
            fetch(C.api + '?action=trip&id=' + trip.id + '&after=' + lastId, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
                busy = false; if (!j.ok) return;
                if ($('trKmLive')) $('trKmLive').textContent = (+j.km).toFixed(2);
                if ($('trAmtLive')) $('trAmtLive').textContent = '₹' + (+j.amount).toFixed(2);
                var nw = j.points || [];
                if (nw.length) {
                    var ng = $('trNoGps'); if (ng) ng.remove();
                    route = route.concat(nw); lastId = nw[nw.length - 1][3]; lastTs = nw[nw.length - 1][2];
                    if (!bike) { drawAll(); } else {
                        var path = nw.map(ll), prev = bike.getLatLng(), last = path[path.length - 1];
                        rotate(bearing([prev.lat, prev.lng], last));
                        glide(bike, path, 2500, null, function () { done.setLatLngs(route.map(ll)); });
                        if ($('trFollow') && $('trFollow').checked) map.panTo(last, { animate: true, duration: 1.5 });
                    }
                }
                if (j.status !== 'active') { live = false; var bar = $('trLiveBar'); if (bar) bar.innerHTML = '<b>Trip ended</b> — reloading…'; setTimeout(function () { location.reload(); }, 1500); }
                seen();
            }).catch(function () { busy = false; });
        }
        function rotate(deg) { var b = bike && bike.getElement && bike.getElement(); if (b) { var body = b.querySelector('.tr-bike-body'); if (body) body.style.transform = 'scaleX(' + (deg > 180 ? -1 : 1) + ')'; } }
        if (live) { seen(); setInterval(poll, 8000); setInterval(seen, 5000); setTimeout(poll, 1500); }

        /* ---- replay ---- */
        var playing = false, speed = 5, pos = route.length, raf = null, kmAt = [0];
        (function () { for (var i = 1; i < route.length; i++) kmAt[i] = kmAt[i - 1] + hav(route[i - 1], route[i]) / 1000; })();
        var playBtn = $('trPlay'), seek = $('trSeek'), clock = $('trClock');
        function showAt(i, frac) {
            i = Math.max(0, Math.min(route.length - 1, i));
            done.setLatLngs(route.slice(0, i + 1).map(ll));
            ghost.setLatLngs(route.slice(i).map(ll));
            var p = route[i], q = route[Math.min(route.length - 1, i + 1)], f = frac || 0;
            if (bike) bike.setLatLng([p[0] + (q[0] - p[0]) * f, p[1] + (q[1] - p[1]) * f]);
            if (clock) clock.textContent = fmtTime(p[2]) + ' · ' + (kmAt[i] || 0).toFixed(2) + ' km';
            if (seek) seek.value = route.length > 1 ? Math.round(i / (route.length - 1) * 1000) : 1000;
        }
        function stop() {
            playing = false; if (raf) cancelAnimationFrame(raf);
            if (playBtn) playBtn.innerHTML = '<i class="bi bi-play-fill"></i> Play route';
        }
        function play() {
            if (route.length < 2) { if (clock) clock.textContent = 'Not enough GPS points to replay'; return; }
            if (pos >= route.length - 1) pos = 0;
            playing = true; if (playBtn) playBtn.innerHTML = '<i class="bi bi-pause-fill"></i> Pause';
            var realStart = route[pos][2], t0 = performance.now(), idx = pos;
            // whole trip plays in 60 s at 1×, 12 s at 5×, 3 s at 20× (short or long trip alike)
            var tripLen = Math.max(1, route[route.length - 1][2] - route[0][2]), rate = tripLen / (60 / speed);
            map.fitBounds(L.polyline(route.map(ll)).getBounds().pad(0.15), { maxZoom: 17 });
            (function frame(now) {
                if (!playing) return;
                var tripT = realStart + (now - t0) / 1000 * rate;
                while (idx < route.length - 1 && route[idx + 1][2] <= tripT) idx++;
                var a = route[idx], b = route[Math.min(route.length - 1, idx + 1)], span = Math.max(1, b[2] - a[2]);
                showAt(idx, Math.min(1, Math.max(0, (tripT - a[2]) / span)));
                pos = idx;
                if (idx >= route.length - 1) { showAt(route.length - 1, 0); stop(); return; }
                raf = requestAnimationFrame(frame);
            })(t0);
        }
        if (playBtn) playBtn.addEventListener('click', function () { playing ? stop() : play(); });
        document.querySelectorAll('#trReplay [data-speed]').forEach(function (b) {
            b.addEventListener('click', function () {
                speed = +b.getAttribute('data-speed');
                document.querySelectorAll('#trReplay [data-speed]').forEach(function (x) { x.classList.toggle('active', x === b); });
                if (playing) { stop(); play(); }
            });
        });
        if (seek) seek.addEventListener('input', function () { stop(); pos = Math.round(seek.value / 1000 * (route.length - 1)); showAt(pos, 0); });
        if (route.length) showAt(route.length - 1, 0); else if ($('trReplay')) $('trReplay').style.display = 'none';
    }

    /* ================= everyone on the road (overview) ================= */
    var lm = $('trLiveMap');
    if (lm && C.overview) {
        var mm = null, marks = {}, known = (C.liveIds || []).slice().sort().join(',');
        function popup(p) { return '<b>' + esc(p.name) + '</b><br>→ ' + esc(p.to) + '<br>' + (+p.km).toFixed(2) + ' km · ' + (p.ts ? 'GPS ' + ago(p.ts) : 'no GPS yet') + '<br><a href="?trip=' + p.id + '">Open trip / replay</a>'; }
        function place(p, first) {
            if (p.lat == null) return;
            if (!mm) { lm.style.display = ''; mm = L.map(lm); tiles(mm); }
            var m = marks[p.id];
            if (!m) { m = marks[p.id] = L.marker([p.lat, p.lng], { icon: bikeIcon('live') }).addTo(mm).bindTooltip(esc(p.name), { permanent: true, direction: 'top', offset: [0, -20] }).bindPopup(popup(p)); }
            else { glide(m, [[p.lat, p.lng]], 2500); m.setPopupContent(popup(p)); }
            var kmEl = document.querySelector('[data-live-km="' + p.id + '"]'); if (kmEl) kmEl.textContent = (+p.km).toFixed(2);
        }
        var pins = C.pins || [];
        if (!pins.length) lm.style.display = 'none';
        pins.forEach(function (p) { place(p, true); });
        if (mm && pins.length) mm.fitBounds(pins.map(function (p) { return [p.lat, p.lng]; }), { padding: [50, 50], maxZoom: 15 });
        setInterval(function () {
            if (document.visibilityState !== 'visible') return;
            fetch(C.api + '?action=live', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
                if (!j.ok) return;
                var ids = j.trips.map(function (t) { return t.id; }).sort().join(',');
                if (ids !== known) { location.reload(); return; } // a trip started or ended
                j.trips.forEach(function (t) { place(t, false); });
            }).catch(function () {});
        }, 15000);
    }
})();
