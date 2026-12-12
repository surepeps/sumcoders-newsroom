/* Sumcoders Newsroom push alerts: the bell in the masthead, topic choice, subscribe / unsubscribe.
   The service worker itself is registered by pwa.js (same /fn-sw.js). */
(function () {
	'use strict';
	var C = window.EditorialOSPush || { i18n: {} }, T = C.i18n || {}, d = document;
	var box = d.querySelector('[data-fn-push]');
	if (!box || !C.key || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) return;
	box.hidden = false;

	var toggle = box.querySelector('[data-fn-push-toggle]'), panel = box.querySelector('.fn-push__panel'),
		msg = box.querySelector('[data-fn-push-msg]'), on = box.querySelector('[data-fn-push-on]'),
		off = box.querySelector('[data-fn-push-off]'), dot = box.querySelector('[data-fn-push-dot]'),
		topics = Array.prototype.slice.call(box.querySelectorAll('[data-fn-push-topic]'));

	var saved = function () { try { return JSON.parse(localStorage.getItem('fn-push-topics') || 'null'); } catch (e) { return null; } };
	var keep = function (v) { try { v ? localStorage.setItem('fn-push-topics', JSON.stringify(v)) : localStorage.removeItem('fn-push-topics'); } catch (e) {} };
	var city = function () { try { var c = JSON.parse(localStorage.getItem('fn-city') || 'null'); return c ? (c.slug || c.id || c.name || '') : ''; } catch (e) { return ''; } };
	var key = function () {
		var s = C.key.replace(/-/g, '+').replace(/_/g, '/'); s += '===='.slice(0, (4 - s.length % 4) % 4);
		var raw = atob(s), out = new Uint8Array(raw.length);
		for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
		return out;
	};
	var chosen = function () { return topics.filter(function (t) { return t.checked; }).map(function (t) { return t.value; }); };
	var reg = function () { return navigator.serviceWorker.getRegistration(C.scope).then(function (r) { return r || navigator.serviceWorker.register(C.sw, { scope: C.scope }); }).then(function () { return navigator.serviceWorker.ready; }); };
	var post = function (path, body) { return fetch(C.rest + path, { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(function (r) { if (!r.ok) throw new Error('http'); return r.json(); }); };

	function render(state) {
		var active = state === 'on';
		dot.hidden = !active;
		off.hidden = !active;
		on.textContent = active ? T.save : T.turnOn;
		msg.textContent = state === 'blocked' ? T.blocked : (active ? T.on : T.off);
		on.disabled = state === 'blocked';
		toggle.setAttribute('aria-pressed', String(active));
	}

	var cur = saved();
	if (cur) topics.forEach(function (t) { t.checked = cur.indexOf(t.value) >= 0; });
	render(Notification.permission === 'denied' ? 'blocked' : (cur && Notification.permission === 'granted' ? 'on' : 'off'));

	function open(show) {
		panel.hidden = !show;
		toggle.setAttribute('aria-expanded', String(show));
		if (show) (topics[0] || on).focus();
	}
	toggle.addEventListener('click', function () { open(panel.hidden); });
	d.addEventListener('click', function (e) { if (!panel.hidden && !box.contains(e.target)) open(false); });
	d.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hidden) { open(false); toggle.focus(); } });

	on.addEventListener('click', function () {
		var t = chosen();
		if (!t.length) { topics[0].checked = true; t = chosen(); }
		on.disabled = true;
		Notification.requestPermission().then(function (perm) {
			if (perm !== 'granted') { render(perm === 'denied' ? 'blocked' : 'off'); throw null; }
			return reg();
		}).then(function (r) {
			return r.pushManager.getSubscription().then(function (s) { return s || r.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key() }); });
		}).then(function (sub) {
			var j = sub.toJSON();
			return post('subscribe', { endpoint: j.endpoint, keys: j.keys, topics: t, city: city() });
		}).then(function () {
			keep(t); render('on'); msg.textContent = T.saved + ' ' + T.on;
		}).catch(function (err) {
			if (err !== null) { msg.textContent = T.error; }
		}).then(function () { if (Notification.permission !== 'denied') on.disabled = false; });
	});

	off.addEventListener('click', function () {
		reg().then(function (r) { return r.pushManager.getSubscription(); }).then(function (sub) {
			if (!sub) return;
			var ep = sub.endpoint;
			return sub.unsubscribe().then(function () { return post('unsubscribe', { endpoint: ep }); });
		}).catch(function () {}).then(function () { keep(null); render('off'); });
	});
})();
