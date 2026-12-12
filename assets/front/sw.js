/* Sumcoders Newsroom service worker (served by WordPress at /fn-sw.js with its settings filled in).
   Pages: network first, falling back to the cached copy, then the offline page.
   Theme/plugin files: cache first (their URLs carry a version). Images: stale-while-revalidate, capped.
   Never stored: non-GET requests, wp-admin, wp-login, the REST API, previews, URLs with a query string,
   and any response marked "X-FN-NoCache" (WordPress adds it for logged-in readers). Saved stories live in "fn-saved". */
'use strict';
var CFG = __FN_SW_CONFIG__;
var V = CFG.version;
var SHELL = 'fn-shell-' + V, PAGES = 'fn-pages-' + V, STATIC = 'fn-static-' + V, IMG = 'fn-img', SAVED = 'fn-saved';
var LIMITS = {};
LIMITS[PAGES] = 40; LIMITS[STATIC] = 150; LIMITS[IMG] = 80;

self.addEventListener('install', function (e) {
	e.waitUntil(
		(CFG.cache ? caches.open(SHELL).then(function (c) {
			return fetch(CFG.offline, { credentials: 'omit', cache: 'reload' }).then(function (r) { if (r.ok) return c.put(CFG.offline, r); });
		}).catch(function () {}) : Promise.resolve()).then(function () { return self.skipWaiting(); })
	);
});

self.addEventListener('activate', function (e) {
	var keep = [SHELL, PAGES, STATIC, IMG, SAVED];
	e.waitUntil(caches.keys().then(function (keys) {
		return Promise.all(keys.filter(function (k) { return k.indexOf('fn-') === 0 && keep.indexOf(k) < 0; }).map(function (k) { return caches.delete(k); }));
	}).then(function () { return self.clients.claim(); }));
});

function trim(name) {
	var max = LIMITS[name];
	if (!max) return;
	caches.open(name).then(function (c) {
		c.keys().then(function (keys) { if (keys.length > max) Promise.all(keys.slice(0, keys.length - max).map(function (k) { return c.delete(k); })); });
	});
}

function storable(res) {
	return res && res.ok && res.type === 'basic' && !res.headers.get('X-FN-NoCache') && !/no-store/i.test(res.headers.get('Cache-Control') || '');
}

function skip(url, req) {
	if (req.method !== 'GET' || url.origin !== self.location.origin) return true;
	var p = url.pathname;
	return /\/wp-admin\/|\/wp-login\.php|\/wp-json\/|\/xmlrpc\.php|\/feed\/?$|fn-sw\.js$/.test(p) || url.searchParams.has('preview') || url.searchParams.has('rest_route');
}

self.addEventListener('fetch', function (e) {
	var req = e.request, url = new URL(req.url);
	if (!CFG.cache || skip(url, req)) return;

	if (req.mode === 'navigate') {
		e.respondWith(fetch(req).then(function (res) {
			if (storable(res) && !url.search) {
				var copy = res.clone();
				caches.open(PAGES).then(function (c) { c.put(req, copy).then(function () { trim(PAGES); }); });
			}
			return res;
		}).catch(function () {
			return caches.match(req, { ignoreSearch: true }).then(function (hit) {
				return hit || caches.match(CFG.offline) || new Response('<h1>Offline</h1>', { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
			});
		}));
		return;
	}

	var dest = req.destination;
	if (dest === 'image') {
		e.respondWith(caches.open(IMG).then(function (c) {
			return c.match(req).then(function (hit) {
				var net = fetch(req).then(function (res) {
					if (storable(res)) c.put(req, res.clone()).then(function () { trim(IMG); });
					return res;
				}).catch(function () { return hit || Response.error(); });
				return hit || net;
			});
		}));
		return;
	}

	if (/\/wp-(content|includes)\//.test(url.pathname) && /^(style|script|font)$/.test(dest)) {
		e.respondWith(caches.match(req).then(function (hit) {
			return hit || fetch(req).then(function (res) {
				if (storable(res)) { var copy = res.clone(); caches.open(STATIC).then(function (c) { c.put(req, copy).then(function () { trim(STATIC); }); }); }
				return res;
			});
		}));
	}
});

/* Push alerts */
self.addEventListener('push', function (e) {
	var d = {};
	try { d = e.data ? e.data.json() : {}; } catch (err) { d = { title: e.data ? e.data.text() : '' }; }
	e.waitUntil(self.registration.showNotification(d.title || 'News alert', {
		body: d.body || '',
		icon: d.icon || CFG.icon,
		badge: d.icon || CFG.icon,
		tag: d.tag || 'fn-alert',
		renotify: true,
		data: { url: d.url || CFG.scope }
	}));
});

self.addEventListener('notificationclick', function (e) {
	e.notification.close();
	var target = (e.notification.data && e.notification.data.url) || CFG.scope;
	e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
		for (var i = 0; i < list.length; i++) {
			if (list[i].url === target && 'focus' in list[i]) return list[i].focus();
		}
		return self.clients.openWindow ? self.clients.openWindow(target) : null;
	}));
});
