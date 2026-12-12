/* Sumcoders Newsroom headline tests: each reader sees one headline per story (kept in localStorage), and the
   browser reports impressions (card at least half visible, once per page view) and clicks. */
(function () {
	'use strict';
	var C = window.EditorialOSAB;
	if (!C || !C.url) return;
	var links = Array.prototype.slice.call(document.querySelectorAll('a[data-fn-ab][data-fn-ab-v]'));
	if (!links.length) return;
	var KEY = 'fn-ab', store = {};
	try { store = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { store = {}; }
	var queue = [], seen = {}, timer = null;

	function send(useBeacon) {
		if (!queue.length) return;
		var body = JSON.stringify({ e: queue.splice(0, 60) });
		var ok = false;
		if (useBeacon && navigator.sendBeacon) {
			try { ok = navigator.sendBeacon(C.url, new Blob([body], { type: 'application/json' })); } catch (e) { ok = false; }
		}
		if (!ok && window.fetch) {
			fetch(C.url, { method: 'POST', credentials: 'omit', keepalive: true, headers: { 'Content-Type': 'application/json' }, body: body }).catch(function () {});
		}
		if (queue.length) send(useBeacon);
	}
	function push(ev) { queue.push(ev); clearTimeout(timer); timer = setTimeout(function () { send(false); }, 4000); }

	var changed = false;
	links.forEach(function (a) {
		var id = a.getAttribute('data-fn-ab'), list;
		try { list = JSON.parse(a.getAttribute('data-fn-ab-v')); } catch (e) { return; }
		if (!list || list.length < 2) return;
		var v = store[id];
		if (typeof v !== 'number' || v < 0 || v >= list.length) { v = Math.floor(Math.random() * list.length); store[id] = v; changed = true; }
		if (v > 0 && list[v]) a.textContent = list[v];
		a.setAttribute('data-fn-ab-on', String(v));
		a.addEventListener('click', function () { queue.push({ p: +id, v: v, t: 'c' }); send(true); });
	});
	if (changed) { try { localStorage.setItem(KEY, JSON.stringify(store)); } catch (e) {} }

	var on = links.filter(function (a) { return a.hasAttribute('data-fn-ab-on'); });
	var mark = function (a) {
		var id = a.getAttribute('data-fn-ab');
		if (seen[id]) return; // once per story per page view, even if the story appears in several sections
		seen[id] = true;
		push({ p: +id, v: +a.getAttribute('data-fn-ab-on'), t: 'i' });
	};
	if ('IntersectionObserver' in window) {
		var io = new IntersectionObserver(function (entries) {
			entries.forEach(function (en) {
				if (en.isIntersecting && en.intersectionRatio >= 0.5) {
					var card = en.target;
					io.unobserve(card);
					mark(card.__fnAb);
				}
			});
		}, { threshold: [0.5] });
		on.forEach(function (a) { var card = a.closest('.fn-card') || a; card.__fnAb = a; io.observe(card); });
	} else {
		on.forEach(mark);
	}
	addEventListener('pagehide', function () { send(true); });
	document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') send(true); });
})();
