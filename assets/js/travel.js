/* Bike trip tracking (staff). GPS points are buffered on the phone and sent in batches,
 * so a weak network never loses the route. The server calculates the final km. */
(function () {
    'use strict';
    var T = window.TRAVEL || {}, trip = T.trip, rate = +T.rate || 0;
    var $ = function (id) { return document.getElementById(id); };
    var tr = window.__t || function (x) { return x; }; // translate (T = window.TRAVEL, L = Leaflet map library)
    var watchId = null, buf = [], lastKept = null, lastPos = null, localKm = 0, serverKm = trip ? +trip.km || 0 : 0;
    var map = null, line = null, me = null, timer = null, flushTimer = null, wake = null, sending = false;
    var BKEY = function () { return 'akdwk_trip_buf_' + (trip ? trip.id : 0); };

    function msg(text, type) {
        var m = $('trMsg'); if (!m) return;
        m.innerHTML = text ? '<div class="alert alert-' + (type || 'info') + ' fw-semibold">' + text + '</div>' : '';
    }
    function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

    function api(action, data) {
        data = data || {}; data.action = action;
        return fetch('travel_api.php', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': T.csrf },
            body: JSON.stringify(data)
        }).then(function (r) {
            return r.json().catch(function () { return { ok: false, error: 'Server error (' + r.status + ')' }; });
        });
    }

    /* ---------- distance (same filters as the server, for the live number only) ---------- */
    function hav(a, b) {
        var R = 6371000, toR = Math.PI / 180, dLat = (b[0] - a[0]) * toR, dLng = (b[1] - a[1]) * toR;
        var x = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(a[0] * toR) * Math.cos(b[0] * toR) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
        return 2 * R * Math.asin(Math.min(1, Math.sqrt(x)));
    }

    /* ---------- map ---------- */
    function initMap() {
        if (map || !window.L || !$('trMap')) return;
        map = L.map('trMap', { zoomControl: true, attributionControl: true });
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
        var pts = (T.route || []).slice();
        line = L.polyline(pts, { color: '#2563eb', weight: 5 }).addTo(map);
        if (pts.length) {
            L.circleMarker(pts[0], { radius: 7, color: '#16a34a', fillOpacity: 1 }).addTo(map).bindTooltip('Start');
            map.fitBounds(line.getBounds(), { padding: [30, 30], maxZoom: 16 });
            lastKept = { lat: pts[pts.length - 1][0], lng: pts[pts.length - 1][1], acc: 20, t: Date.now() };
        } else map.setView([22.3, 70.8], 7); // Saurashtra until the first fix
        setTimeout(function () { map.invalidateSize(); }, 200);
    }

    /* ---------- GPS ---------- */
    function onPos(p) {
        var c = p.coords, pt = { lat: +c.latitude.toFixed(7), lng: +c.longitude.toFixed(7), acc: Math.round(c.accuracy), t: p.timestamp || Date.now() };
        lastPos = { lat: pt.lat, lng: pt.lng, acc: pt.acc, at: Date.now() };
        var g = $('trGps');
        if (g) g.innerHTML = (pt.acc <= 30 ? '<span class="text-success">●</span> GPS good' : pt.acc <= 80 ? '<span class="text-warning">●</span> GPS ok' : '<span class="text-danger">●</span> GPS weak — go in open sky')
            + ' (±' + pt.acc + ' m)' + (buf.length ? ' · ' + buf.length + ' ' + tr('point(s) waiting to send') : '');
        if (me) me.setLatLng([pt.lat, pt.lng]); else if (map) me = L.circleMarker([pt.lat, pt.lng], { radius: 8, color: '#fff', weight: 3, fillColor: '#2563eb', fillOpacity: 1 }).addTo(map);
        if (pt.acc > 80) return;
        if (lastKept) {
            var d = hav([lastKept.lat, lastKept.lng], [pt.lat, pt.lng]), dt = Math.max(1, (pt.t - lastKept.t) / 1000);
            if (d < Math.max(15, Math.min(60, Math.max(lastKept.acc, pt.acc))) && dt < 60) return; // standing still
            if ((d / dt) * 3.6 > 140) return; // GPS jump
            if (d >= Math.max(15, Math.min(60, Math.max(lastKept.acc, pt.acc)))) localKm += d / 1000;
        }
        lastKept = pt; buf.push(pt); save();
        if (line) { line.addLatLng([pt.lat, pt.lng]); if (map && !map.getBounds().contains([pt.lat, pt.lng])) map.panTo([pt.lat, pt.lng]); }
        showKm();
        if (buf.length >= 15) flush();
    }
    function onErr(e) {
        var g = $('trGps'); if (!g) return;
        g.innerHTML = '<span class="text-danger fw-bold">' + (e.code === 1 ? tr('Location is blocked. Allow location for this site in phone settings, then reload.') : tr('Searching GPS… go in open sky.')) + '</span>';
    }
    function startWatch() {
        if (!('geolocation' in navigator)) { msg(tr('This phone/browser does not give GPS location.'), 'danger'); return; }
        if (watchId !== null) return;
        watchId = navigator.geolocation.watchPosition(onPos, onErr, { enableHighAccuracy: true, maximumAge: 3000, timeout: 30000 });
        flushTimer = setInterval(flush, 20000);
        timer = setInterval(showTime, 1000); showTime();
        keepAwake();
    }
    function stopWatch() {
        if (watchId !== null) navigator.geolocation.clearWatch(watchId);
        watchId = null; clearInterval(flushTimer); clearInterval(timer);
        if (wake) { try { wake.release(); } catch (e) {} wake = null; }
    }
    /* one location fix; uses the tracker's last position when it is fresh so End is instant */
    function oneFix(waitMs) {
        if (lastPos && Date.now() - lastPos.at < 60000) return Promise.resolve(lastPos);
        return new Promise(function (res) {
            if (!('geolocation' in navigator)) return res(null);
            var done = false, fin = function (v) { if (!done) { done = true; res(v); } };
            setTimeout(function () { fin(null); }, waitMs + 500); // never keep the user waiting longer
            navigator.geolocation.getCurrentPosition(function (p) { fin({ lat: p.coords.latitude, lng: p.coords.longitude, acc: Math.round(p.coords.accuracy) }); },
                function (e) { fin(e && e.code === 1 ? { denied: true } : null); }, { enableHighAccuracy: true, timeout: waitMs, maximumAge: 15000 });
        });
    }

    /* ---------- keep the screen on while riding ---------- */
    function keepAwake() {
        if (!('wakeLock' in navigator) || document.visibilityState !== 'visible') return;
        navigator.wakeLock.request('screen').then(function (w) { wake = w; }).catch(function () {});
    }
    document.addEventListener('visibilitychange', function () {
        if (!trip) return;
        if (document.visibilityState === 'visible') { keepAwake(); flush(); } else flush(true);
    });
    window.addEventListener('online', function () { flush(); });
    window.addEventListener('pagehide', function () { flush(true); });

    /* ---------- buffer / sync ---------- */
    function save() { try { localStorage.setItem(BKEY(), JSON.stringify(buf)); } catch (e) {} }
    function load() { try { buf = JSON.parse(localStorage.getItem(BKEY()) || '[]') || []; } catch (e) { buf = []; } }
    function flush(beacon) {
        if (!trip || !buf.length || sending) return;
        var batch = buf.slice(0, 500), body = { action: 'points', trip_id: trip.id, points: batch, csrf: T.csrf };
        if (beacon && navigator.sendBeacon) {
            // page is closing: hand the batch to the browser (kept locally too until confirmed next time)
            try { navigator.sendBeacon('travel_api.php', new Blob([JSON.stringify(body)], { type: 'application/json' })); } catch (e) {}
            return;
        }
        sending = true;
        api('points', { trip_id: trip.id, points: batch }).then(function (r) {
            sending = false;
            if (r.ok) {
                buf = buf.slice(batch.length); save();
                if (r.trip) { serverKm = +r.trip.km || 0; localKm = 0; showKm(); }
            } else if (r.ended) { msg(tr('This trip was ended on the server.'), 'warning'); finishUi(); }
            else if (r.login) location.href = 'login.php';
        }).catch(function () { sending = false; /* offline: keep buffer, try later */ });
    }

    /* ---------- numbers ---------- */
    function km() { return serverKm + localKm; }
    function showKm() {
        if ($('trKm')) $('trKm').textContent = km().toFixed(2);
        if ($('trAmt')) $('trAmt').textContent = '₹' + Math.round(km() * rate);
    }
    function showTime() {
        if (!trip || !$('trTime')) return;
        var s = Math.max(0, Math.floor((Date.now() - trip.started_ts) / 1000)), h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60);
        $('trTime').textContent = h + ':' + (m < 10 ? '0' : '') + m;
    }

    /* ---------- UI flow ---------- */
    function liveUi() {
        $('trStartCard').classList.add('d-none'); $('trLiveCard').classList.remove('d-none');
        $('trLiveDest').textContent = trip.destination;
        initMap(); showKm(); startWatch();
    }
    function finishUi() {
        stopWatch(); try { localStorage.removeItem(BKEY()); } catch (e) {}
        trip = null; setTimeout(function () { location.reload(); }, 1800);
    }

    var startBtn = $('trStartBtn');
    if (startBtn) startBtn.addEventListener('click', function () {
        var dest = ($('trDest').value || '').trim();
        if (dest.length < 2) { msg(tr('Please say or type where you are going.'), 'warning'); $('trDest').focus(); return; }
        startBtn.disabled = true; startBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> ' + tr('Getting location…');
        oneFix(10000).then(function (fix) {
            if (fix && fix.denied) { throw new Error(tr('Location is blocked. Allow location for this site in phone settings, then try again.')); }
            var d = { destination: dest, odometer: $('trOdoStart').value || null };
            if (fix) { d.lat = fix.lat; d.lng = fix.lng; d.acc = fix.acc; }
            return api('start', d);
        }).then(function (r) {
            if (!r.ok) throw new Error(r.error || tr('Could not start.'));
            trip = { id: r.trip.id, started_ts: r.trip.started_ts, km: 0, destination: r.trip.destination };
            serverKm = 0; localKm = 0; buf = []; lastKept = null; T.route = [];
            msg(tr('Trip started. Have a safe ride! 🏍'), 'success'); liveUi();
        }).catch(function (e) {
            msg(esc(e.message || tr('Network problem. Try again.')), 'danger');
        }).then(function () { startBtn.disabled = false; startBtn.innerHTML = '<i class="bi bi-play-circle-fill"></i> ' + tr('Start trip'); });
    });

    var endBtn = $('trEndBtn');
    if (endBtn) endBtn.addEventListener('click', function () {
        if (!trip || !confirm(tr('End this trip now?'))) return;
        endBtn.disabled = true; endBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> ' + tr('Saving…');
        oneFix(6000).then(function (fix) {
            var d = { trip_id: trip.id, points: buf.slice(0, 600), odometer: $('trOdoEnd').value || null, note: $('trNote').value || '' };
            if (fix && !fix.denied) { d.lat = fix.lat; d.lng = fix.lng; d.acc = fix.acc; }
            return api('end', d);
        }).then(function (r) {
            if (r.ok || r.ended) {
                var t = r.trip || {};
                msg('✅ ' + tr('Trip saved:') + ' <b>' + (+t.km || 0).toFixed(2) + ' km</b> = <b>₹' + (+t.amount || 0).toFixed(2) + '</b> ' + tr('added to this month.'), 'success');
                finishUi();
            } else throw new Error(r.error || tr('Could not end the trip.'));
        }).catch(function (e) {
            msg(esc(e.message || tr('No network. Your route is saved on the phone — press End again when you have signal.')), 'danger');
            endBtn.disabled = false; endBtn.innerHTML = '<i class="bi bi-stop-circle-fill"></i> ' + tr('End trip — reached');
        });
    });

    var cancelBtn = $('trCancelBtn');
    if (cancelBtn) cancelBtn.addEventListener('click', function () {
        if (!trip || !confirm(tr('Cancel this trip? No km will be counted.'))) return;
        api('cancel', { trip_id: trip.id }).then(function () { msg(tr('Trip cancelled.'), 'secondary'); finishUi(); });
    });

    /* ---------- voice: say the destination ---------- */
    var mic = $('trMic'), SR = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (mic) {
        if (!SR) { mic.addEventListener('click', function () { $('trMicMsg').textContent = tr('Voice is not supported on this browser — please type. (Use Chrome.)'); }); }
        else {
            var rec = null, on = false;
            mic.addEventListener('click', function () {
                if (on && rec) { rec.stop(); return; }
                rec = new SR(); rec.lang = $('trLang').value; rec.interimResults = true; rec.maxAlternatives = 1;
                rec.onstart = function () { on = true; mic.classList.add('btn-danger'); mic.classList.remove('btn-outline-primary'); $('trMicMsg').textContent = '🎙 ' + tr('Listening… say the place'); };
                rec.onresult = function (ev) { var s = ''; for (var i = 0; i < ev.results.length; i++) s += ev.results[i][0].transcript; $('trDest').value = s.trim(); };
                rec.onerror = function (ev) { $('trMicMsg').textContent = ev.error === 'not-allowed' ? tr('Microphone is blocked — allow it or type.') : tr('Could not hear clearly — try again or type.'); };
                rec.onend = function () { on = false; mic.classList.remove('btn-danger'); mic.classList.add('btn-outline-primary'); if ($('trDest').value) $('trMicMsg').textContent = '✔ ' + tr('Check the text, then press Start'); };
                try { rec.start(); } catch (e) {}
            });
        }
    }
    try { var L0 = localStorage.getItem('akdwk_trip_lang'); if (L0 && $('trLang')) $('trLang').value = L0; } catch (e) {}
    if ($('trLang')) $('trLang').addEventListener('change', function () { try { localStorage.setItem('akdwk_trip_lang', this.value); } catch (e) {} });

    /* ---------- resume a running trip after reload ---------- */
    if (trip) { load(); liveUi(); flush(); }
})();
