/* Sumcoders Newsroom admin: app shell (sidebar, light/dark, notifications, toasts, confirm dialog), bulk bars,
   charts, homepage builder, market table, media picker. No dependencies besides the bundled chart.js. */
(function () {
	'use strict';
	var $ = function (s, r) { return (r || document).querySelector(s); };
	var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
	var store = { get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } }, set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} } };
	function el(tag, attrs, kids) {
		var n = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') n.textContent = attrs[k];
			else if (k === 'on') Object.keys(attrs.on).forEach(function (e) { n.addEventListener(e, attrs.on[e]); });
			else if (attrs[k] === true) n.setAttribute(k, '');
			else if (attrs[k] !== false && attrs[k] != null) n.setAttribute(k, attrs[k]);
		});
		(kids || []).forEach(function (c) { if (c) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
		return n;
	}
	var app = $('#fna'), cfgA = window.EditorialOSAdmin || {};

	// ---------------------------------------------------------------- Toasts
	function toast(type, msg) {
		var box = $('.fna-toasts');
		if (!box) return;
		var t = el('div', { 'class': 'fna-toast fna-toast--' + type, role: 'status' }, [el('span', { text: msg }), el('button', { type: 'button', 'class': 'fna-toast-x', 'aria-label': 'Dismiss', text: '×' })]);
		box.appendChild(t);
		arm(t);
	}
	function arm(t) {
		var close = function () { t.classList.add('is-out'); setTimeout(function () { t.remove(); }, 250); };
		$('.fna-toast-x', t).addEventListener('click', close);
		if (!t.classList.contains('fna-toast--error')) setTimeout(close, 6000);
	}
	$$('.fna-toast').forEach(arm);

	// WordPress's own menu stays put on Sumcoders Newsroom screens; it gets its own scroll only when it is taller than the window.
	var wpMenu = document.getElementById('adminmenuwrap');
	if (app && wpMenu) {
		var fitMenu = function () { document.body.classList.toggle('fna-menu-scroll', wpMenu.scrollHeight > window.innerHeight - 32); };
		fitMenu();
		window.addEventListener('resize', fitMenu);
		document.addEventListener('click', function (e) { if (e.target.closest('#collapse-button')) setTimeout(fitMenu, 50); });
	}

	if (app) {
		// ------------------------------------------------------------ Sidebar collapse
		var setCollapsed = function (on, keep) {
			app.classList.toggle('is-collapsed', on);
			$$('[data-fna-collapse]').forEach(function (b) { b.setAttribute('aria-expanded', on ? 'false' : 'true'); });
			if (keep !== false) store.set('fna-collapsed', on ? '1' : '0');
		};
		$$('[data-fna-collapse]').forEach(function (b) {
			b.addEventListener('click', function () {
				if (window.matchMedia('(max-width: 960px)').matches) { app.classList.toggle('is-open'); return; }
				setCollapsed(!app.classList.contains('is-collapsed'));
			});
		});
		setCollapsed(app.classList.contains('is-collapsed'), false); // reflect the start state without saving it (the story editor starts collapsed)
		var scrim = $('[data-fna-scrim]');
		if (scrim) scrim.addEventListener('click', function () { app.classList.remove('is-open'); });

		// ------------------------------------------------------------ Sidebar groups: open/closed per user, active group always open
		var closed = {};
		try { closed = JSON.parse(store.get('fna-groups') || '{}') || {}; } catch (e) {}
		$$('.fna-nav-group').forEach(function (g) {
			var key = g.getAttribute('data-group'), head = $('.fna-nav-head', g);
			var set = function (shut) { g.classList.toggle('is-closed', shut); head.setAttribute('aria-expanded', shut ? 'false' : 'true'); };
			set(!!closed[key] && !g.classList.contains('has-active'));
			head.addEventListener('click', function () { var shut = !g.classList.contains('is-closed'); set(shut); closed[key] = shut; store.set('fna-groups', JSON.stringify(closed)); });
		});

		// ------------------------------------------------------------ Jump to: filter the sidebar, Enter opens the first match
		var navSearch = $('[data-fna-navsearch]'), navLinks = $$('.fna-nav a'), empty = $('.fna-nav-empty');
		if (navSearch) {
			navSearch.addEventListener('input', function () {
				var q = navSearch.value.trim().toLowerCase(), any = false;
				$$('.fna-nav-group').forEach(function (g) {
					var hit = false;
					$$('a', g).forEach(function (a) { var on = !q || a.getAttribute('data-label').indexOf(q) >= 0; a.hidden = !on; a.classList.toggle('is-hit', !!q && on); hit = hit || on; });
					g.hidden = !hit; if (q && hit) g.classList.remove('is-closed'); any = any || hit;
				});
				if (empty) empty.hidden = any;
			});
			navSearch.addEventListener('keydown', function (e) {
				if (e.key === 'Enter') { var first = navLinks.filter(function (a) { return !a.hidden && !a.closest('[hidden]'); })[0]; if (first) window.location.href = first.href; }
				if (e.key === 'Escape') { navSearch.value = ''; navSearch.dispatchEvent(new Event('input')); navSearch.blur(); }
			});
		}
		// Keyboard: "/" jumps to the sidebar search, "n" starts a new story (not while typing).
		document.addEventListener('keydown', function (e) {
			var t = e.target, typing = t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName));
			if (typing || e.ctrlKey || e.metaKey || e.altKey) return;
			if (e.key === '/' && navSearch) { e.preventDefault(); if (app.classList.contains('is-collapsed')) setCollapsed(false); navSearch.focus(); }
			if ((e.key === 'n' || e.key === 'N') && $('.fna-side-new')) { window.location.href = $('.fna-side-new').href; }
		});

		// ------------------------------------------------------------ Tooltips when the sidebar is collapsed
		var tip = null;
		$$('.fna-side [data-tip]').forEach(function (n) {
			n.addEventListener('mouseenter', function () {
				if (!app.classList.contains('is-collapsed')) return;
				var r = n.getBoundingClientRect();
				tip = tip || document.body.appendChild(el('div', { 'class': 'fna-tip', role: 'tooltip' }));
				tip.textContent = n.getAttribute('data-tip'); tip.hidden = false;
				tip.style.left = (r.right + 10) + 'px'; tip.style.top = (r.top + r.height / 2) + 'px';
			});
			n.addEventListener('mouseleave', function () { if (tip) tip.hidden = true; });
		});
		// Keep the active item in view inside the sidebar (without moving the page).
		var act = $('.fna-nav a.is-active'), navBox = $('[data-fna-nav]');
		if (act && navBox && act.offsetTop > navBox.clientHeight - 60) navBox.scrollTop = act.offsetTop - navBox.clientHeight / 2;

		// ------------------------------------------------------------ Light / dark
		var themeBtn = $('[data-fna-theme]');
		var paint = function () { if (themeBtn) themeBtn.setAttribute('aria-pressed', app.classList.contains('fna-dark') ? 'true' : 'false'); document.dispatchEvent(new CustomEvent('fna:theme')); };
		if (themeBtn) themeBtn.addEventListener('click', function () {
			var dark = !app.classList.contains('fna-dark');
			app.classList.toggle('fna-dark', dark);
			store.set('fna-theme', dark ? 'dark' : 'light');
			paint();
		});
		if (window.matchMedia) {
			var mq = matchMedia('(prefers-color-scheme: dark)');
			var follow = function (e) { if (!store.get('fna-theme')) { app.classList.toggle('fna-dark', e.matches); paint(); } };
			if (mq.addEventListener) mq.addEventListener('change', follow);
		}
		paint();

		// ------------------------------------------------------------ Pop-overs (notifications, user menu)
		var closeAll = function (except) {
			$$('.fna-pop').forEach(function (p) {
				if (p === except) return;
				$('.fna-pop-panel', p).hidden = true;
				$('button', p).setAttribute('aria-expanded', 'false');
			});
		};
		$$('.fna-pop').forEach(function (p) {
			var btn = $('button', p), panel = $('.fna-pop-panel', p);
			btn.addEventListener('click', function (e) {
				e.stopPropagation();
				var open = panel.hidden;
				closeAll(p);
				panel.hidden = !open;
				btn.setAttribute('aria-expanded', open ? 'true' : 'false');
				if (open && p.hasAttribute('data-fna-notify')) loadNotes();
			});
			panel.addEventListener('click', function (e) { e.stopPropagation(); });
		});
		document.addEventListener('click', function () { closeAll(); });
		document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeAll(); });

		// ------------------------------------------------------------ Notifications
		var notify = $('[data-fna-notify]');
		var api = function (method, body) {
			return fetch(cfgA.rest + 'notifications', { method: method, credentials: 'same-origin', headers: { 'X-WP-Nonce': cfgA.nonce, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined })
				.then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); });
		};
		var setCount = function (n) {
			var b = $('.fna-dot-count', notify);
			if (b) { b.textContent = n; b.hidden = !n; }
			$$('.fna-count').forEach(function (c) { c.textContent = n; c.hidden = !n; });
		};
		var loadNotes = function () {
			var ul = $('.fna-pop-list', notify);
			api('GET').then(function (d) {
				setCount(d.unread);
				ul.innerHTML = '';
				if (!d.items.length) { ul.appendChild(el('li', { 'class': 'fna-muted', text: 'No notifications yet.' })); return; }
				d.items.forEach(function (it) {
					var a = el('a', { href: it.url || cfgA.all, 'class': it.read ? '' : 'is-unread' }, [el('strong', { text: it.title }), el('small', { text: it.ago + ' ago' })]);
					a.addEventListener('click', function () { if (!it.read) api('POST', { ids: [it.id] }); });
					ul.appendChild(el('li', {}, [a]));
				});
			}).catch(function () { ul.innerHTML = ''; ul.appendChild(el('li', { 'class': 'fna-muted', text: 'Could not load notifications.' })); });
		};
		var readAll = $('[data-fna-readall]');
		if (readAll) readAll.addEventListener('click', function () {
			api('POST', { all: true }).then(function (d) { setCount(d.unread); $$('.fna-pop-list .is-unread', notify).forEach(function (a) { a.classList.remove('is-unread'); }); toast('success', 'All notifications marked as read.'); })
				.catch(function () { toast('error', 'Could not update notifications.'); });
		});
		// refresh the unread count every 2 minutes while the tab is visible
		setInterval(function () { if (!document.hidden && notify) api('GET').then(function (d) { setCount(d.unread); }).catch(function () {}); }, 120000);
	}

	// ---------------------------------------------------------------- Confirm dialog
	var dlg = $('#fna-confirm');
	var ask = function (msg, then) {
		if (!dlg || typeof dlg.showModal !== 'function') { if (window.confirm(msg)) then(); return; }
		$('[data-msg]', dlg).textContent = msg;
		dlg.returnValue = '';
		dlg.showModal();
		$('[data-ok]', dlg).focus();
		dlg.addEventListener('close', function once() { dlg.removeEventListener('close', once); if (dlg.returnValue === 'ok') then(); });
	};
	document.addEventListener('submit', function (e) {
		var f = e.target, btn = e.submitter;
		if (e.defaultPrevented || f.method === 'dialog') return;
		var msg = (btn && btn.getAttribute('data-confirm')) || f.getAttribute('data-confirm');
		var onlyIf = btn && btn.getAttribute('data-confirm-if');
		if (onlyIf) { var sel = $('[data-bulk-action]', f); if (!sel || onlyIf.split(' ').indexOf(sel.value) < 0) msg = null; }
		if (msg && !f.__fnaOk) {
			e.preventDefault();
			ask(msg, function () {
				f.__fnaOk = true;
				if (typeof f.requestSubmit === 'function') { f.requestSubmit(btn && btn.form === f ? btn : undefined); return; } // fires submit again, now confirmed
				if (btn && btn.name) f.appendChild(el('input', { type: 'hidden', name: btn.name, value: btn.value }));
				if (btn && btn.hasAttribute('data-busy')) { btn.textContent = btn.getAttribute('data-busy'); btn.disabled = true; }
				f.submit();
			});
			return;
		}
		if (btn && btn.hasAttribute('data-busy')) { btn.textContent = btn.getAttribute('data-busy'); setTimeout(function () { btn.disabled = true; }, 0); }
	});
	document.addEventListener('click', function (e) {
		var a = e.target.closest('a[data-confirm]');
		if (!a) return;
		e.preventDefault();
		ask(a.getAttribute('data-confirm'), function () { window.location.href = a.href; });
	});

	// ---------------------------------------------------------------- Selection, bulk bars, auto-submit
	$$('[data-check-all]').forEach(function (box) {
		var form = box.closest('form');
		var count = function () { var n = $$('input[name="ids[]"]:checked', form).length; $$('[data-selected-count]', form).forEach(function (c) { c.textContent = n + ' selected'; }); };
		box.addEventListener('change', function () { $$('input[name="ids[]"]:not(:disabled)', form).forEach(function (c) { c.checked = box.checked; }); count(); });
		form.addEventListener('change', function (e) { if (e.target.name === 'ids[]') count(); });
	});
	$$('[data-bulk-action]').forEach(function (sel) {
		var form = sel.closest('form');
		var sync = function () { $$('[data-bulk-for]', form).forEach(function (l) { l.hidden = l.getAttribute('data-bulk-for').split(' ').indexOf(sel.value) < 0; }); };
		sel.addEventListener('change', sync);
		sync();
		form.addEventListener('submit', function (e) {
			if (!sel.value) { e.preventDefault(); toast('error', 'Choose a bulk action first.'); return; }
			if (!$$('input[name="ids[]"]:checked', form).length) { e.preventDefault(); toast('error', 'Tick at least one story.'); }
		}, true);
	});
	$$('select[data-autosubmit]').forEach(function (s) { s.addEventListener('change', function () { s.form.submit(); }); });

	// ---------------------------------------------------------------- Charts
	var drawCharts = function () {
		if (!window.EditorialOSChart) return;
		$$('script[data-fna-chart]').forEach(function (n) {
			var c = document.getElementById(n.getAttribute('data-fna-chart'));
			if (c) window.EditorialOSChart(c, JSON.parse(n.textContent));
		});
	};
	drawCharts();
	document.addEventListener('fna:theme', drawCharts);
	var rt;
	window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(drawCharts, 150); });

	// ---------------------------------------------------------------- Demo import with progress
	$$('form[data-demo-import]').forEach(function (form) {
		form.addEventListener('submit', function (e) {
			if (e.defaultPrevented || !form.__fnaOk || !window.fetch || !cfgA.rest) return; // runs after the confirm dialog; without fetch the form posts normally
			e.preventDefault();
			var box = $('#fna-demo-progress'), bar = $('[data-bar]', box), list = $('[data-steps]', box), note = $('[data-note]', box);
			var post = function (path, body) {
				return fetch(cfgA.rest + path, { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': cfgA.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
					.then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.message || ('HTTP ' + r.status)); return d; }); });
			};
			var parts = $$('input[name="parts[]"]:checked', form).map(function (c) { return c.value; });
			var profile = $('input[name="profile"]', form).value;
			list.innerHTML = ''; bar.style.width = '0%'; note.textContent = 'Keep this page open.';
			if (box.showModal) box.showModal();
			post('demo/begin', { profile: profile, parts: parts }).then(function (d) {
				var steps = d.steps, i = 0;
				steps.forEach(function (s) { list.appendChild(el('li', { 'data-step': s.key, text: s.label })); });
				var next = function () {
					if (i >= steps.length) { bar.style.width = '100%'; note.textContent = 'Done — reloading…'; window.location.href = window.location.href.split('#')[0]; return; }
					var li = $('[data-step="' + steps[i].key + '"]', list); li.className = 'is-running';
					return post('demo/step', { step: steps[i].key }).then(function () { li.className = 'is-done'; i++; bar.style.width = Math.round(i / steps.length * 100) + '%'; return next(); });
				};
				return next();
			}).catch(function (err) {
				note.textContent = 'The import stopped: ' + err.message + '. Whatever was created so far can be removed from this page.';
				note.className = 'fna-late';
				setTimeout(function () { window.location.reload(); }, 6000);
			});
		});
	});

	// ---------------------------------------------------------------- Setup wizard: one step at a time
	var wiz = $('[data-wizard]');
	if (wiz) {
		var steps = $$('[data-wiz-step]', wiz), dots = $$('[data-wiz-dot]', wiz), cur = 0;
		var back = $('[data-wiz-back]', wiz), nextB = $('[data-wiz-next]', wiz), save = $('[data-wiz-save]', wiz);
		var go = function (i) {
			cur = Math.max(0, Math.min(steps.length - 1, i));
			steps.forEach(function (s, j) { s.hidden = j !== cur; });
			dots.forEach(function (d, j) { d.className = j < cur ? 'is-done' : j === cur ? 'is-current' : ''; if (j === cur) d.setAttribute('aria-current', 'step'); else d.removeAttribute('aria-current'); });
			back.hidden = cur === 0; nextB.hidden = cur === steps.length - 1; save.hidden = cur !== steps.length - 1;
			var f = $('input:not([type=hidden]),select,textarea', steps[cur]); if (f && i !== 0) f.focus();
		};
		back.addEventListener('click', function () { go(cur - 1); });
		nextB.addEventListener('click', function () { go(cur + 1); });
		dots.forEach(function (d, j) { d.addEventListener('click', function () { go(j); }); d.style.cursor = 'pointer'; });
		go(0);
	}

	// ---------------------------------------------------------------- Ads: instant run/pause switches in the list
	$$('[data-ad-toggle]').forEach(function (box) {
		box.addEventListener('change', function () {
			var id = box.getAttribute('data-ad-toggle'), row = box.closest('tr'), badge = row && $('[data-ad-status]', row);
			box.disabled = true;
			fetch(cfgA.rest + 'ads/' + id + '/toggle', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': cfgA.nonce } })
				.then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
				.then(function (d) {
					box.checked = d.active;
					if (badge) { badge.textContent = d.status || 'Showing'; badge.className = 'fna-badge fna-badge--' + (!d.status ? 'ok' : d.status === 'Scheduled' ? 'info' : 'off'); }
					toast('success', d.active ? 'Ad is running.' : 'Ad paused.');
				})
				.catch(function () { box.checked = !box.checked; toast('error', 'The ad could not be changed.'); })
				.then(function () { box.disabled = false; });
		});
	});

	// ---------------------------------------------------------------- Ads overview: live KPIs, chart, page map, top ads, goals
	var ov = $('[data-ads-overview]'), ovSeed = $('#fna-ads-data');
	if (ov && ovSeed) {
		var od = JSON.parse(ovSeed.textContent), fmtN = function (n) { return Number(n || 0).toLocaleString(); };
		var kpi = function (label, value, sub) { return el('div', { 'class': 'fna-stat' }, [el('span', { text: label }), el('strong', { text: value }), sub ? el('small', { text: sub }) : null]); };
		var drawOv = function () {
			var k = od.kpi, box = $('[data-ov-kpi]', ov), ch = k.prev_i ? Math.round((k.week_i - k.prev_i) / k.prev_i * 100) : null;
			box.innerHTML = '';
			[kpi('Impressions today', fmtN(k.today_i), fmtN(k.today_c) + ' clicks'), kpi('Impressions, 7 days', fmtN(k.week_i), ch === null ? '' : (ch >= 0 ? '▲ ' : '▼ ') + Math.abs(ch) + '% on the week before'), kpi('Clicks, 7 days', fmtN(k.week_c), 'CTR ' + k.ctr), kpi('Showing now', k.running + ' of ' + k.total, 'ads')].forEach(function (n) { box.appendChild(n); });
			var c = $('[data-ov-chart]', ov); c.innerHTML = '';
			var cv = el('canvas', { id: 'fna-ov-ads', role: 'img', 'aria-label': 'Ad impressions and clicks per day' }); c.appendChild(el('div', { 'class': 'fna-chart' }, [cv]));
			if (window.EditorialOSChart) window.EditorialOSChart(cv, { type: 'line', labels: od.labels, series: [{ label: 'Impressions', data: od.imp }, { label: 'Clicks', data: od.clk }] });
			var map = $('[data-ov-map]', ov); map.innerHTML = '';
			var order = ['header', 'home_mid', 'home_2', 'home_3', 'archive', 'article_top', 'in_article', 'article_end', 'sidebar', 'footer', 'anchor'];
			order.forEach(function (slot) {
				if (!od.slots[slot]) return;
				var f = od.fill[slot] || [0, false], state = f[0] ? 'ads' : f[1] ? 'code' : 'empty';
				map.appendChild(el('a', { 'class': 'fna-adsmap-slot fna-adsmap-' + slot + ' is-' + state, href: '?page=editorialos-ads&view=list&slot=' + slot, title: od.slots[slot] }, [el('strong', { text: od.slots[slot] }), el('small', { text: f[0] ? f[0] + ' ad' + (f[0] > 1 ? 's rotating' : ' running') : f[1] ? 'Fallback code' : 'Empty' })]));
			});
			var top = $('[data-ov-top]', ov); top.innerHTML = '';
			var best = od.ads.filter(function (a) { return a.i; }).sort(function (a, b) { return b.i - a.i; }).slice(0, 6);
			if (!best.length) top.appendChild(el('p', { 'class': 'fna-empty', text: 'No impressions this week.' }));
			else {
				var mx = best[0].i;
				top.appendChild(el('ul', { 'class': 'fna-hbars' }, best.map(function (a) { return el('li', {}, [el('a', { 'class': 'fna-hbar-label', href: a.url, text: a.name }), el('span', { 'class': 'fna-hbar' }, [el('i', { style: 'width:' + Math.round(a.i / mx * 100) + '%' })]), el('span', { 'class': 'fna-hbar-n', text: fmtN(a.i) + (a.kind === 'html' ? '' : ' · ' + (a.i ? (a.c / a.i * 100).toFixed(2) : 0) + '%') })]); })));
			}
			var g = $('[data-ov-goals]', ov); g.innerHTML = '';
			var items = [];
			od.ads.forEach(function (a) {
				if (a.goal) {
					var pct = Math.min(100, Math.round(a.goal[0] / a.goal[1] * 100));
					items.push(el('li', {}, [el('a', { href: a.url, text: a.name }), el('div', { 'class': 'fna-goal' }, [el('i', { style: 'width:' + pct + '%' })]), el('small', { text: fmtN(a.goal[0]) + ' of ' + fmtN(a.goal[1]) + ' ' + a.goal[2] + ' (' + pct + '%)' + (a.status === 'Goal reached' ? ' — paused' : '') })]));
				}
			});
			var soon = od.ads.filter(function (a) { return a.end && a.active && a.status !== 'Ended'; }).sort(function (a, b) { return a.end < b.end ? -1 : 1; }).slice(0, 4);
			soon.forEach(function (a) { items.push(el('li', {}, [el('a', { href: a.url, text: a.name }), el('small', { text: 'Ends ' + a.end })])); });
			g.appendChild(items.length ? el('ul', { 'class': 'fna-goals' }, items) : el('p', { 'class': 'fna-empty', text: 'No ad has a goal or an end date. Set them in an ad’s schedule.' }));
			var u = $('[data-ov-updated]', ov); if (u) u.textContent = 'Updated ' + new Date(od.generated * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
		};
		drawOv();
		document.addEventListener('fna:theme', drawOv);
		setInterval(function () {
			if (document.hidden) return;
			fetch(cfgA.rest + 'ads/overview', { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfgA.nonce } }).then(function (r) { return r.json(); }).then(function (d) { if (d && d.kpi) { od = d; drawOv(); } }).catch(function () {});
		}, 60000);
	}

	// ---------------------------------------------------------------- Ad editor: live preview
	var pv = $('[data-ad-preview]');
	if (pv) {
		var form = $('form', pv.parentNode), sizes = JSON.parse(pv.getAttribute('data-sizes')), slots = JSON.parse(pv.getAttribute('data-slots'));
		var drawPv = function () {
			var get = function (n) { var f = form.elements[n]; if (!f) return ''; if (f.length && !f.tagName) { var c = Array.prototype.filter.call(f, function (x) { return x.checked; })[0]; return c ? c.value : ''; } return f.value; };
			var slot = get('placement'), kind = get('kind'), frame = $('[data-pv-slot]', pv), size = (sizes[slot] || '300×250').split('×');
			$('[data-pv-where]', pv).textContent = (slots[slot] || slot) + ' · about ' + sizes[slot] + ' px';
			$('[data-pv-adv]', pv).textContent = get('advertiser') ? '· ' + get('advertiser') : '';
			frame.style.aspectRatio = size[0] + ' / ' + size[1];
			frame.innerHTML = '';
			var img = form.elements.image;
			if (kind === 'image' && img && img.getAttribute('data-url')) frame.appendChild(el('img', { src: img.getAttribute('data-url'), alt: '' }));
			else if (kind === 'image' && pv.__img) frame.appendChild(el('img', { src: pv.__img, alt: '' }));
			else frame.appendChild(el('span', { 'class': 'fna-pv-empty', text: kind === 'html' ? 'Network code' : 'Choose a banner image' }));
			$('[data-pv-note]', pv).hidden = kind !== 'html';
			var facts = $('[data-pv-facts]', pv), days = $$('input[name="days[]"]:checked', form).map(function (c) { return c.parentNode.textContent.trim(); });
			var cats = $$('input[name="cats[]"]:checked', form).map(function (c) { return c.parentNode.textContent.trim(); });
			facts.innerHTML = '';
			[['Devices', form.elements.devices.options[form.elements.devices.selectedIndex].text], ['Where', cats.length ? cats.join(', ') : 'Whole site'], ['Days', days.length ? days.join(' ') : 'Every day'], ['Hours', get('hour_from') !== '' && get('hour_to') !== '' ? ('0' + get('hour_from')).slice(-2) + ':00–' + ('0' + get('hour_to')).slice(-2) + ':00' : 'All day'], ['Goal', +get('goal_imp') ? fmtNum(get('goal_imp')) + ' impressions' : +get('goal_clk') ? fmtNum(get('goal_clk')) + ' clicks' : 'None'], ['Status', form.elements.active.checked ? 'Running' : 'Paused']].forEach(function (f) { facts.appendChild(el('li', {}, [el('span', { text: f[0] }), el('strong', { text: f[1] })])); });
		};
		var fmtNum = function (n) { return Number(n || 0).toLocaleString(); };
		var first = $('[data-pv-slot] img', pv); if (first) pv.__img = first.src;
		var posBox = $('[data-ad-posfields]', form);
		var syncPos = function () { if (posBox) posBox.hidden = ['in_article', 'archive'].indexOf(form.elements.placement.value) < 0; };
		form.elements.placement.addEventListener('change', syncPos); syncPos();
		form.addEventListener('input', drawPv); form.addEventListener('change', drawPv);
		drawPv();
	}

	// ---------------------------------------------------------------- Connected sites: copy the code, count down its life
	var codeBtn = $('[data-fna-copy]');
	if (codeBtn) codeBtn.addEventListener('click', function () {
		var t = $('[data-fna-code]').textContent;
		(navigator.clipboard ? navigator.clipboard.writeText(t) : Promise.reject()).then(function () { toast('success', 'Code copied. Paste it on the other site.'); }).catch(function () { var r = document.createRange(); r.selectNodeContents($('[data-fna-code]')); var s = getSelection(); s.removeAllRanges(); s.addRange(r); toast('info', 'Code selected — press Ctrl+C to copy.'); });
	});
	var cd = $('[data-fna-countdown]');
	if (cd) { var left = +cd.getAttribute('data-fna-countdown'); var ct = setInterval(function () { left--; if (left <= 0) { clearInterval(ct); cd.textContent = 'expired'; cd.closest('section').classList.add('is-off'); return; } cd.textContent = Math.floor(left / 60) + ':' + ('0' + left % 60).slice(-2); }, 1000); }

	// ---------------------------------------------------------------- Ad editor: banner vs code
	var kinds = $$('[data-kind]');
	if (kinds.length) {
		var syncKind = function () { var v = (kinds.filter(function (k) { return k.checked; })[0] || kinds[0]).value; $$('[data-kind-for]').forEach(function (b) { b.hidden = b.getAttribute('data-kind-for') !== v; }); };
		kinds.forEach(function (k) { k.addEventListener('change', syncKind); });
		syncKind();
	}

	// ---------------------------------------------------------------- Media picker
	$$('[data-media]').forEach(function (wrap) {
		var input = $('input[type=hidden]', wrap), prev = $('.fna-media-preview', wrap), clear = $('[data-media-clear]', wrap), frame;
		$('[data-media-pick]', wrap).addEventListener('click', function () {
			if (!window.wp || !wp.media) return;
			frame = frame || wp.media({ title: 'Choose an image', library: { type: 'image' }, multiple: false });
			frame.off('select').on('select', function () {
				var a = frame.state().get('selection').first().toJSON();
				input.value = a.id;
				input.setAttribute('data-url', a.sizes && a.sizes.large ? a.sizes.large.url : a.url);
				input.dispatchEvent(new Event('change', { bubbles: true }));
				prev.innerHTML = '';
				prev.appendChild(el('img', { src: (a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url), alt: '' }));
				clear.hidden = false;
			});
			frame.open();
		});
		clear.addEventListener('click', function () { input.value = '0'; input.removeAttribute('data-url'); input.dispatchEvent(new Event('change', { bubbles: true })); prev.textContent = 'No image'; clear.hidden = true; });
	});

	// ---------------------------------------------------------------- Homepage builder
	var cfgNode = $('#fna-home-config');
	if (cfgNode) {
		var cfg = JSON.parse(cfgNode.textContent), list = $('#fna-sections'), sections = cfg.sections;
		var uid = function () { return Math.random().toString(36).slice(2, 10); };
		var valueOptions = function (s) {
			if (s.source === 'category' || s.source === 'post_tag' || s.source.indexOf('fn_') === 0) return (cfg.terms[s.source] || []).map(function (t) { return [t[0], t[1]]; });
			if (s.source === 'format') return Object.keys(cfg.formats).map(function (k) { return [k, cfg.formats[k]]; });
			if (s.source === 'flag') return Object.keys(cfg.flags).map(function (k) { return [k, cfg.flags[k]]; });
			if (s.source === 'post_type') return Object.keys(cfg.postTypes).map(function (k) { return [k, cfg.postTypes[k]]; });
			return null;
		};
		var select = function (opts, val, on, label) {
			var sel = el('select', { 'aria-label': label, on: { change: on } });
			opts.forEach(function (o) { var op = el('option', { value: o[0], text: o[1] }); if (String(o[0]) === String(val)) op.selected = true; sel.appendChild(op); });
			return sel;
		};
		var dragFrom = null;
		var render = function () {
			list.innerHTML = '';
			if (!sections.length) list.appendChild(el('li', { 'class': 'fna-empty', text: 'No sections. Add one below.' }));
			sections.forEach(function (s, i) {
				var t = cfg.types[s.type] || { label: s.type, source: false };
				var fields = el('div', { 'class': 'fna-sec-fields' });
				fields.appendChild(el('div', { 'class': 'fna-sec-type' }, [t.label, el('small', { text: t.desc })]));
				fields.appendChild(el('label', { 'class': 'fna-field' }, [el('span', { text: 'Heading' }), el('input', { type: 'text', value: s.title, maxlength: 80, placeholder: '(none)', on: { input: function (e) { s.title = e.target.value; } } })]));
				if (t.source) {
					fields.appendChild(el('label', { 'class': 'fna-field' }, [el('span', { text: 'Stories from' }), select(Object.keys(cfg.sources).map(function (k) { return [k, cfg.sources[k]]; }), s.source, function (e) { s.source = e.target.value; var o = valueOptions(s); s.value = o && o.length ? String(o[0][0]) : ''; render(); }, 'Stories from')]));
					var opts = valueOptions(s);
					if (s.source === 'manual') {
						var picked = String(s.value || '').split(',').filter(Boolean);
						var ms = el('select', { multiple: true, size: 5, 'aria-label': 'Stories to show', on: { change: function (e) { s.value = $$('option', e.target).filter(function (o) { return o.selected; }).map(function (o) { return o.value; }).join(','); } } });
						(cfg.posts || []).forEach(function (p) { var o = el('option', { value: p[0], text: p[1] }); if (picked.indexOf(String(p[0])) >= 0) o.selected = true; ms.appendChild(o); });
						fields.appendChild(el('label', { 'class': 'fna-field' }, [el('span', { text: 'Pick stories (Ctrl/⌘-click)' }), ms]));
					} else if (opts) {
						fields.appendChild(el('label', { 'class': 'fna-field' }, [el('span', { text: 'Which' }), opts.length ? select(opts, s.value, function (e) { s.value = e.target.value; }, 'Which') : el('em', { 'class': 'fna-muted', text: 'None exist yet' })]));
						if (opts.length && !opts.some(function (o) { return String(o[0]) === String(s.value); })) s.value = String(opts[0][0]);
					} else fields.appendChild(el('span'));
				} else if (s.type === 'ad' && cfg.adSlots) {
					if (!s.value || !cfg.adSlots[s.value]) s.value = 'home_mid';
					fields.appendChild(el('label', { 'class': 'fna-field' }, [el('span', { text: 'Ad position' }), select(Object.keys(cfg.adSlots).map(function (k) { return [k, cfg.adSlots[k]]; }), s.value, function (e) { s.value = e.target.value; }, 'Ad position')]));
					fields.appendChild(el('span', { 'class': 'fna-muted', text: 'Fill it under Advertisements.' }));
				} else { fields.appendChild(el('span')); fields.appendChild(el('span')); }
				if (s.type === 'grid') fields.appendChild(el('label', { 'class': 'fna-field' }, [el('span', { text: 'Columns' }), select([['0', 'Auto'], ['2', '2'], ['3', '3'], ['4', '4']], s.columns || 0, function (e) { s.columns = parseInt(e.target.value, 10) || 0; }, 'Columns')]));
				if (t.count) fields.appendChild(el('label', { 'class': 'fna-field' }, [el('span', { text: 'Stories' }), el('input', { type: 'number', min: 1, max: 24, value: s.count, on: { input: function (e) { s.count = parseInt(e.target.value, 10) || 1; } } })]));
				var tools = el('div', { 'class': 'fna-sec-tools' }, [
					el('label', { 'class': 'fna-switch', title: 'Show on the homepage' }, [el('input', { type: 'checkbox', 'aria-label': 'Show ' + t.label, checked: s.enabled !== false, on: { change: function (e) { s.enabled = e.target.checked; li.classList.toggle('is-off', !s.enabled); } } }), el('span')]),
					el('button', { type: 'button', 'class': 'fna-icon', title: 'Move up', 'aria-label': 'Move up', disabled: i === 0, text: '↑', on: { click: function () { sections.splice(i - 1, 0, sections.splice(i, 1)[0]); render(); } } }),
					el('button', { type: 'button', 'class': 'fna-icon', title: 'Move down', 'aria-label': 'Move down', disabled: i === sections.length - 1, text: '↓', on: { click: function () { sections.splice(i + 1, 0, sections.splice(i, 1)[0]); render(); } } }),
					el('button', { type: 'button', 'class': 'fna-icon', title: 'Remove', 'aria-label': 'Remove section', text: '✕', on: { click: function () { sections.splice(i, 1); render(); } } })
				]);
				if (t.source && 'more' in s) tools.insertBefore(el('label', { 'class': 'fna-check', title: 'Show a “More” link to the source' }, [el('input', { type: 'checkbox', checked: !!s.more, on: { change: function (e) { s.more = e.target.checked; } } }), 'More link']), tools.firstChild);
				var li = el('li', { 'class': 'fna-sec' + (s.enabled === false ? ' is-off' : ''), draggable: 'true' }, [el('span', { 'class': 'fna-handle', 'aria-hidden': 'true', text: '⠿' }), fields, tools]);
				li.addEventListener('dragstart', function (e) { if (e.target.closest('input,select')) return; dragFrom = i; li.classList.add('is-drag'); e.dataTransfer.effectAllowed = 'move'; });
				li.addEventListener('dragend', function () { li.classList.remove('is-drag'); });
				li.addEventListener('dragover', function (e) { e.preventDefault(); li.classList.add('is-over'); });
				li.addEventListener('dragleave', function () { li.classList.remove('is-over'); });
				li.addEventListener('drop', function (e) { e.preventDefault(); if (dragFrom === null || dragFrom === i) return; sections.splice(i, 0, sections.splice(dragFrom, 1)[0]); dragFrom = null; render(); });
				list.appendChild(li);
			});
		};
		$('#fna-add-btn').addEventListener('click', function () {
			var type = $('#fna-add-type').value, t = cfg.types[type];
			sections.push({ id: uid(), type: type, title: t.label, source: 'latest', value: '', count: t.count, enabled: true, more: false, columns: 0 });
			render();
			list.lastChild.scrollIntoView({ behavior: 'smooth', block: 'center' });
		});
		$('#fna-home-form').addEventListener('submit', function () { $('#fna-sections-json').value = JSON.stringify(sections); });
		render();
	}

	// ---------------------------------------------------------------- Market data table
	var mNode = $('#fna-market-config');
	if (mNode) {
		var m = JSON.parse(mNode.textContent), body = $('#fna-market-rows'), items = m.items;
		var dirs = [['', 'Auto'], ['up', '▲ Up'], ['down', '▼ Down'], ['flat', '■ Flat']];
		var draw = function () {
			body.innerHTML = '';
			if (!items.length) body.appendChild(el('tr', {}, [el('td', { colspan: 9, 'class': 'fna-empty', text: 'No rows yet. Add your first figure, e.g. USD/NGN.' })]));
			items.forEach(function (it, i) {
				var inp = function (k, ph, w) { return el('input', { type: 'text', value: it[k] || '', placeholder: ph, 'aria-label': ph, style: w ? 'min-width:' + w + 'px' : null, on: { input: function (e) { it[k] = e.target.value; } } }); };
				var dir = el('select', { 'aria-label': 'Direction', on: { change: function (e) { it.dir = e.target.value; } } });
				dirs.forEach(function (d) { var o = el('option', { value: d[0], text: d[1] }); if ((it.dir || '') === d[0]) o.selected = true; dir.appendChild(o); });
				var grp = el('select', { 'aria-label': 'Group', on: { change: function (e) { it.group = e.target.value; } } });
				Object.keys(m.groups).forEach(function (k) { var o = el('option', { value: k, text: m.groups[k] }); if (it.group === k) o.selected = true; grp.appendChild(o); });
				body.appendChild(el('tr', {}, [
					el('td', {}, [el('button', { type: 'button', 'class': 'fna-icon', 'aria-label': 'Move up', title: 'Move up', disabled: i === 0, text: '↑', on: { click: function () { items.splice(i - 1, 0, items.splice(i, 1)[0]); draw(); } } })]),
					el('td', {}, [inp('label', 'Label', 150)]), el('td', {}, [inp('value', 'Value')]), el('td', {}, [inp('change', '+0.4%')]),
					el('td', {}, [dir]), el('td', {}, [inp('note', 'Note')]), el('td', {}, [grp]),
					el('td', {}, [el('input', { type: 'checkbox', 'aria-label': 'Show in ticker', checked: it.ticker !== false, on: { change: function (e) { it.ticker = e.target.checked; } } })]),
					el('td', {}, [el('button', { type: 'button', 'class': 'fna-link fna-link--danger', text: 'Remove', on: { click: function () { items.splice(i, 1); draw(); } } })])
				]));
			});
		};
		$('#fna-market-add').addEventListener('click', function () { items.push({ label: '', value: '', change: '', dir: '', note: '', group: 'fx', ticker: true }); draw(); $('input', body.lastChild.children[1]).focus(); });
		$('#fna-market-form').addEventListener('submit', function () { $('#fna-market-json').value = JSON.stringify(items.filter(function (x) { return (x.label || '').trim(); })); });
		draw();
	}
})();
