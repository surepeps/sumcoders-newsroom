/* Sumcoders Newsroom app: registers the service worker, "Install app" button on phones, "Save for offline" on stories,
   and the saved-stories list on the offline page. Saved pages are kept in the "fn-saved" cache; their titles
   in localStorage "fn-saved". */
(function () {
	'use strict';
	var C = window.EditorialOSApp || { i18n: {} }, T = C.i18n || {}, d = document;
	if (!('serviceWorker' in navigator)) return;

	navigator.serviceWorker.register(C.sw, { scope: C.scope }).catch(function () {});

	var store = {
		get: function () { try { return JSON.parse(localStorage.getItem('fn-saved') || '[]') || []; } catch (e) { return []; } },
		set: function (v) { try { localStorage.setItem('fn-saved', JSON.stringify(v.slice(0, 100))); } catch (e) {} }
	};
	var canCache = C.pwa && 'caches' in window;

	// Save for offline
	var btn = d.querySelector('[data-fn-save-offline]');
	if (btn && canCache) {
		var label = btn.querySelector('[data-fn-save-label]'), url = location.href.split('#')[0];
		var isSaved = function () { return store.get().some(function (s) { return s.url === url; }); };
		var sync = function () { var on = isSaved(); btn.classList.toggle('is-saved', on); btn.setAttribute('aria-pressed', String(on)); label.textContent = on ? T.saved : T.save; };
		btn.hidden = false;
		sync();
		btn.addEventListener('click', function () {
			if (isSaved()) {
				caches.open('fn-saved').then(function (c) { return c.delete(url); });
				store.set(store.get().filter(function (s) { return s.url !== url; }));
				sync();
				return;
			}
			label.textContent = T.saving;
			caches.open('fn-saved').then(function (c) {
				return fetch(url, { credentials: 'omit' }).then(function (r) { if (!r.ok) throw new Error('http'); return c.put(url, r); });
			}).then(function () {
				var list = store.get().filter(function (s) { return s.url !== url; });
				list.unshift({ url: url, title: btn.getAttribute('data-title') || d.title, ts: Date.now() });
				store.set(list);
				sync();
			}).catch(function () { label.textContent = T.failed; setTimeout(sync, 2500); });
		});
	}

	// Offline page: list saved stories, retry button
	var list = d.querySelector('[data-fn-saved-list]');
	if (list) {
		var draw = function () {
			var items = store.get();
			list.textContent = '';
			if (!items.length) {
				var li = d.createElement('li'); li.className = 'fn-pwa-empty'; li.textContent = T.noSaved; list.appendChild(li); return;
			}
			items.forEach(function (s) {
				var li = d.createElement('li'), a = d.createElement('a'), meta = d.createElement('span'), rm = d.createElement('button');
				a.href = s.url; a.textContent = s.title || s.url;
				meta.className = 'fn-pwa-when';
				meta.textContent = T.savedOn + ' ' + new Date(s.ts).toLocaleDateString();
				rm.type = 'button'; rm.className = 'fn-pwa-rm'; rm.textContent = T.remove;
				rm.addEventListener('click', function () {
					if (canCache) caches.open('fn-saved').then(function (c) { return c.delete(s.url); });
					store.set(store.get().filter(function (x) { return x.url !== s.url; }));
					draw();
				});
				li.appendChild(a); li.appendChild(meta); li.appendChild(rm);
				list.appendChild(li);
			});
		};
		draw();
		var retry = d.querySelector('[data-fn-retry]');
		if (retry) retry.addEventListener('click', function () { if (history.length > 1) history.back(); else location.href = C.scope; });
	}

	// Install button (Chrome/Edge/Samsung on phones fire beforeinstallprompt)
	var KEY = 'fn-install-dismissed';
	var dismissed = function () { try { return +localStorage.getItem(KEY) > Date.now() - 30 * 864e5; } catch (e) { return false; } };
	window.addEventListener('beforeinstallprompt', function (ev) {
		if (!C.pwa) return;
		ev.preventDefault();
		// Share the prompt with in-page "Install" buttons (e.g. the homepage app band, [data-fn-install]).
		window.fnInstallPrompt = ev;
		try { d.dispatchEvent(new CustomEvent('fn-installable')); } catch (e) {}
		if (!C.install || dismissed() || !matchMedia('(max-width: 760px)').matches) return;
		var bar = d.createElement('div'), go = d.createElement('button'), no = d.createElement('button');
		bar.className = 'fn-pwa-install'; bar.setAttribute('role', 'region'); bar.setAttribute('aria-label', T.install);
		go.type = 'button'; go.className = 'fn-btn fn-btn--accent'; go.textContent = T.install;
		no.type = 'button'; no.className = 'fn-pwa-install__x'; no.textContent = T.dismiss;
		bar.appendChild(go); bar.appendChild(no);
		d.body.appendChild(bar);
		var close = function () { bar.remove(); };
		go.addEventListener('click', function () { ev.prompt(); ev.userChoice.finally ? ev.userChoice.finally(close) : close(); });
		no.addEventListener('click', function () { try { localStorage.setItem(KEY, String(Date.now())); } catch (e) {} close(); });
	});
	window.addEventListener('appinstalled', function () { var b = d.querySelector('.fn-pwa-install'); if (b) b.remove(); });
})();
