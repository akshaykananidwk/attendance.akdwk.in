/* Cookie consent (GDPR / DPDP style). Essential cookies (login session, remember-me, security) are always on.
 * Analytics (Google Analytics 4) loads ONLY after the visitor clicks "Accept all". Choice kept 12 months. */
(function () {
    var me = document.currentScript, GA = me && me.getAttribute('data-ga'), PRIV = (me && me.getAttribute('data-privacy')) || 'privacy.php';
    var KEY = 'akdwk_consent';
    function get() { try { var v = JSON.parse(localStorage.getItem(KEY) || 'null'); if (v && v.t > Date.now() - 365 * 864e5) return v; } catch (e) {} var m = document.cookie.match(/(?:^|; )akdwk_consent=([^;]+)/); return m ? { a: m[1] === 'all', t: Date.now() } : null; }
    function save(all) { var v = { a: !!all, t: Date.now() }; try { localStorage.setItem(KEY, JSON.stringify(v)); } catch (e) {}
        document.cookie = 'akdwk_consent=' + (all ? 'all' : 'essential') + '; max-age=31536000; path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : ''); return v; }
    function loadGA() {
        if (!GA || window.__gaLoaded) return; window.__gaLoaded = true;
        window.dataLayer = window.dataLayer || []; window.gtag = function () { dataLayer.push(arguments); };
        gtag('consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'granted' });
        gtag('js', new Date()); gtag('config', GA, { anonymize_ip: true });
        var s = document.createElement('script'); s.async = true; s.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(GA); document.head.appendChild(s);
    }
    function css() {
        if (document.getElementById('ckCss')) return; var st = document.createElement('style'); st.id = 'ckCss';
        st.textContent = '.ck-bar{position:fixed;left:12px;right:12px;bottom:calc(12px + env(safe-area-inset-bottom));z-index:2100;max-width:560px;margin:0 auto;background:#0f1b3d;color:#e5ecff;border:1px solid #2a3b6b;border-radius:16px;box-shadow:0 18px 50px rgba(2,8,23,.45);padding:14px 16px;font:14px/1.45 Inter,"Segoe UI",system-ui,sans-serif}'
            + 'body:has(.ui-bottom-nav) .ck-bar{bottom:calc(78px + env(safe-area-inset-bottom))}'
            + '@media(min-width:900px){.ck-bar,body:has(.ui-bottom-nav) .ck-bar{left:20px;right:auto;bottom:20px;max-width:340px;padding:12px 14px;font-size:13px}.ck-btns button{min-width:0;padding:8px 10px;font-size:13px}}'
            + 'html.ck-open body{padding-bottom:var(--ck-h,0px)!important}'
            + '.ck-bar b{color:#fff}.ck-bar a{color:#93c5fd}.ck-btns{display:flex;gap:8px;margin-top:10px;flex-wrap:wrap}.ck-btns button{flex:1;min-width:130px;border:0;border-radius:11px;padding:10px 12px;font-weight:700;cursor:pointer;font-size:14px}'
            + '.ck-all{background:linear-gradient(90deg,#1a5bd6,#2563eb);color:#fff}.ck-ess{background:#1f2a44;color:#e5ecff;border:1px solid #33456f!important}.ck-btns button:focus-visible{outline:3px solid #93c5fd;outline-offset:2px}';
        document.head.appendChild(st);
    }
    function open() {
        if (document.getElementById('ckBar')) return; css();
        var T = window.__t || function (x) { return x; };
        var d = document.createElement('div'); d.className = 'ck-bar'; d.id = 'ckBar'; d.setAttribute('role', 'dialog'); d.setAttribute('aria-live', 'polite'); d.setAttribute('aria-label', 'Cookie consent');
        d.innerHTML = '<div>🍪 <b>' + T('We use cookies.') + '</b> ' + T('Essential cookies keep you signed in and protect the site.') + ' ' + (GA ? T('With your permission we also use analytics cookies to improve the app.') + ' ' : '') + '<a href="' + PRIV + '#cookies">' + T('Privacy & Cookie Policy').replace('&', '&amp;') + '</a></div>'
            + '<div class="ck-btns"><button type="button" class="ck-ess" data-c="ess">' + T('Only necessary') + '</button><button type="button" class="ck-all" data-c="all">' + T('Accept all') + '</button></div>';
        d.addEventListener('click', function (e) { var c = e.target.getAttribute('data-c'); if (!c) return; var v = save(c === 'all'); d.remove(); document.documentElement.classList.remove('ck-open'); window.removeEventListener('resize', fit); if (v.a) loadGA(); });
        document.body.appendChild(d);
        /* reserve room under the page so the banner never hides a button (e.g. Login) — the page can scroll it into view */
        function fit() { var r = d.getBoundingClientRect(); document.documentElement.style.setProperty('--ck-h', (innerWidth >= 900 ? 0 : Math.ceil(innerHeight - r.top + 8)) + 'px'); }
        document.documentElement.classList.add('ck-open'); fit(); window.addEventListener('resize', fit);
    }
    window.akdwkConsent = { open: open, get: get };
    function start() { var v = get(); if (!v) { setTimeout(open, 600); } else if (v.a) { loadGA(); } }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
