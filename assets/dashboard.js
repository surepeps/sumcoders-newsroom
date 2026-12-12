/* Sumcoders Newsroom dashboard: renders widgets from /editorialos/v1/dashboard, refreshes them live,
   switches period without reloading, and lets each user hide, resize and reorder widgets. */
(function () {
	'use strict';
	var root = document.getElementById('fnd');
	var seed = document.getElementById('fnd-data');
	if (!root || !seed) return;
	var A = window.EditorialOSAdmin || {};
	var data = JSON.parse(seed.textContent);
	var grid = root.querySelector('[data-fnd-grid]');
	var REFRESH = 60000, timer = null, paused = false, lastActivity = 0, prevKpis = {};

	var $ = function (s, r) { return (r || document).querySelector(s); };
	var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
	function el(tag, attrs, kids) {
		var n = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') n.textContent = attrs[k];
			else if (k === 'on') Object.keys(attrs.on).forEach(function (e) { n.addEventListener(e, attrs.on[e]); });
			else if (attrs[k] === true) n.setAttribute(k, '');
			else if (attrs[k] !== false && attrs[k] != null) n.setAttribute(k, attrs[k]);
		});
		(kids || []).forEach(function (c) { if (c != null && c !== false) n.appendChild(typeof c === 'string' || typeof c === 'number' ? document.createTextNode(String(c)) : c); });
		return n;
	}
	var fmt = function (n) { return Number(n || 0).toLocaleString(); };
	var icon = function (name) { return el('span', { 'class': 'dashicons dashicons-' + name, 'aria-hidden': 'true' }); };
	var empty = function (msg) { return el('p', { 'class': 'fna-empty', text: msg }); };
	var api = function (path, method, body) {
		return fetch(A.rest + path, { method: method || 'GET', credentials: 'same-origin', headers: { 'X-WP-Nonce': A.nonce, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined })
			.then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); });
	};

	/* ------------------------------------------------------------ Small charts */
	function spark(values, live) {
		var w = 120, h = 34, n = values.length, max = Math.max.apply(null, values.concat([1]));
		var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
		svg.setAttribute('viewBox', '0 0 ' + w + ' ' + h); svg.setAttribute('class', 'fnd-spark' + (live ? ' is-live' : '')); svg.setAttribute('aria-hidden', 'true');
		if (n < 2) return svg;
		var pts = values.map(function (v, i) { return (i * w / (n - 1)).toFixed(1) + ',' + (h - 2 - (v / max) * (h - 6)).toFixed(1); });
		var area = document.createElementNS(svg.namespaceURI, 'polygon');
		area.setAttribute('points', '0,' + h + ' ' + pts.join(' ') + ' ' + w + ',' + h); area.setAttribute('class', 'fnd-spark-area');
		var line = document.createElementNS(svg.namespaceURI, 'polyline');
		line.setAttribute('points', pts.join(' ')); line.setAttribute('class', 'fnd-spark-line');
		svg.appendChild(area); svg.appendChild(line);
		return svg;
	}
	function bars(rows, total) {
		if (!rows || !rows.length) return empty('Nothing recorded yet.');
		var max = Math.max.apply(null, rows.map(function (r) { return r.n; }).concat([1]));
		var sum = total || rows.reduce(function (a, r) { return a + r.n; }, 0) || 1;
		return el('ul', { 'class': 'fna-hbars' }, rows.map(function (r) {
			return el('li', {}, [el('span', { 'class': 'fna-hbar-label', text: r.name }), el('span', { 'class': 'fna-hbar' }, [el('i', { style: 'width:' + Math.round(r.n / max * 100) + '%' })]), el('span', { 'class': 'fna-hbar-n', text: fmt(r.n) + ' · ' + Math.round(r.n / sum * 100) + '%' })]);
		}));
	}
	function chart(id, type, labels, series, label) {
		var wrap = el('div', { 'class': 'fna-chart' }, [el('canvas', { id: id, role: 'img', 'aria-label': label })]);
		setTimeout(function () { if (window.EditorialOSChart && document.getElementById(id)) window.EditorialOSChart(document.getElementById(id), { type: type, labels: labels, series: series }); }, 0);
		return wrap;
	}
	function delta(cur, prev) {
		if (prev == null) return null;
		if (!prev) return cur ? el('span', { 'class': 'fnd-delta is-up', text: 'new' }) : null;
		var p = Math.round((cur - prev) / prev * 100);
		return el('span', { 'class': 'fnd-delta ' + (p > 0 ? 'is-up' : p < 0 ? 'is-down' : ''), title: 'Previous ' + data.days + ' days: ' + fmt(prev) }, [(p > 0 ? '▲ ' : p < 0 ? '▼ ' : '') + Math.abs(p) + '%']);
	}
	function countUp(node, to) {
		var from = parseInt(node.getAttribute('data-v') || '0', 10);
		node.setAttribute('data-v', to);
		if (from === to || window.matchMedia('(prefers-reduced-motion: reduce)').matches) { node.textContent = fmt(to); return; }
		var t0 = null;
		var step = function (t) { t0 = t0 || t; var k = Math.min(1, (t - t0) / 600); node.textContent = fmt(Math.round(from + (to - from) * k)); if (k < 1) requestAnimationFrame(step); };
		requestAnimationFrame(step);
	}
	var list = function (items, render, msg) { return items && items.length ? el('ul', { 'class': 'fnd-list' }, items.map(render)) : empty(msg); };
	var dot = function (tone) { return el('span', { 'class': 'fna-dot fna-dot--' + (tone || 'off') }); };

	/* ------------------------------------------------------------ Widgets */
	var W = {
		kpis: function (k) {
			return el('div', { 'class': 'fnd-kpis' }, k.map(function (t) {
				var v = el('strong', { 'class': 'fnd-kpi-v', 'data-v': prevKpis[t.label] || 0 });
				countUp(v, t.value); prevKpis[t.label] = t.value;
				return el('a', { 'class': 'fnd-kpi' + (t.tone ? ' is-' + t.tone : ''), href: t.url || '#' }, [
					el('span', { 'class': 'fnd-kpi-l' }, [t.live ? el('span', { 'class': 'fnd-pulse', 'aria-hidden': 'true' }) : null, t.label]),
					el('div', { 'class': 'fnd-kpi-row' }, [v, delta(t.value, t.prev)]),
					t.sub ? el('small', { text: t.sub }) : null,
					t.spark ? spark(t.spark, t.live) : null
				]);
			}));
		},
		realtime: function (r) {
			return el('div', {}, [
				el('div', { 'class': 'fnd-rt' }, [el('div', {}, [el('strong', { 'class': 'fnd-big', text: fmt(r.last30) }), el('span', { text: 'views in the last 30 minutes' })]), el('div', {}, [el('strong', { text: fmt(r.hour) }), el('span', { text: 'in the last hour' })])]),
				chart('fnd-rt-chart', 'bar', r.labels, [{ label: 'Views', data: r.series }], 'Views per 5 minutes, last hour'),
				el('h3', { 'class': 'fnd-sub', text: 'Being read now' }),
				list(r.top, function (t) { return el('li', {}, [el('a', { href: t.url, target: '_blank', rel: 'noopener', text: t.title }), el('span', { 'class': 'fnd-n', text: fmt(t.n) })]); }, 'Nobody has opened a story in the last hour.')
			]);
		},
		readership: function (r) {
			var sum = function (a) { return a.reduce(function (x, y) { return x + y; }, 0); };
			if (!sum(r.cur) && !sum(r.prev)) return empty('No views recorded yet. Views are counted when readers open a story.');
			return el('div', {}, [
				el('p', { 'class': 'fna-muted' }, ['This period ', el('strong', { text: fmt(sum(r.cur)) }), ' · previous ' + data.days + ' days ' + fmt(sum(r.prev))]),
				chart('fnd-read-chart', 'line', r.labels, [{ label: 'This period', data: r.cur }, { label: 'Previous period', data: r.prev }], 'Daily views compared with the previous period')
			]);
		},
		pipeline: function (p) {
			var max = Math.max.apply(null, p.map(function (s) { return s.n; }).concat([1]));
			return el('div', { 'class': 'fnd-pipe' }, p.map(function (s) {
				return el('a', { 'class': 'fnd-stage fnd-stage--' + s.key, href: s.url }, [el('span', { text: s.label }), el('span', { 'class': 'fnd-stage-bar' }, [el('i', { style: 'width:' + Math.max(s.n ? 4 : 0, Math.round(s.n / max * 100)) + '%' })]), el('strong', { text: fmt(s.n) })]);
			}));
		},
		attention: function (a) {
			return list(a, function (i) { return el('li', {}, [dot(i.tone), el('div', {}, [el('a', { href: i.url, text: i.title }), el('small', { text: i.meta })])]); }, 'Nothing is overdue or waiting on you. 👍');
		},
		assigned: function (a) {
			return list(a, function (i) { return el('li', {}, [el('div', {}, [el('a', { href: i.url, text: i.title }), el('small', { 'class': i.late ? 'fna-late' : '', text: i.state + (i.deadline ? ' · due ' + i.deadline : '') })])]); }, 'Nothing is assigned to you.');
		},
		live: function (l) {
			var kids = [];
			if (l.flash) kids.push(el('div', { 'class': 'fnd-flash' }, [icon('warning'), el('span', { text: l.flash })]));
			kids.push(el('h3', { 'class': 'fnd-sub', text: 'In the breaking ticker' }));
			kids.push(list(l.breaking, function (b) { return el('li', {}, [el('span', { 'class': 'fna-badge fna-badge--' + (b.priority === 'urgent' ? 'live' : b.priority === 'high' ? 'warn' : 'off'), text: b.priority }), el('a', { href: b.url, target: '_blank', rel: 'noopener', text: b.title })]); }, 'Nothing is breaking.'));
			kids.push(el('h3', { 'class': 'fnd-sub', text: 'Live coverage' }));
			kids.push(list(l.live, function (s) { return el('li', {}, [dot('live'), el('div', {}, [el('a', { href: s.url, text: s.title }), el('small', { text: s.updates + ' updates' + (s.last ? ' · last ' + s.last : '') })])]); }, 'No live coverage running.'));
			if (l.canBreak) kids.push(el('p', {}, [el('a', { 'class': 'fna-btn fna-btn--sm', href: 'admin.php?page=editorialos-breaking' }, ['Manage breaking news'])]));
			return el('div', {}, kids);
		},
		top: function (t) {
			return t.length ? el('ol', { 'class': 'fna-rank' }, t.map(function (s) { return el('li', {}, [el('a', { href: s.url, target: '_blank', rel: 'noopener', text: s.title }), el('span', { text: fmt(s.n) })]); })) : empty('No views in this period.');
		},
		sources: function (s) {
			return el('div', { 'class': 'fnd-cols' }, [el('div', {}, [el('h3', { 'class': 'fnd-sub', text: 'Channels' }), bars(s.source)]), el('div', {}, [el('h3', { 'class': 'fnd-sub', text: 'Devices' }), bars(s.device), el('h3', { 'class': 'fnd-sub', text: 'Top referrers' }), bars(s.ref)])]);
		},
		desks: function (d) { return bars(d); },
		ads: function (a) {
			return el('div', {}, [
				el('p', {}, [el('strong', { text: a.running }), ' ad' + (a.running === 1 ? '' : 's') + ' running now']),
				a.top.length ? el('table', { 'class': 'fna-table' }, [el('thead', {}, [el('tr', {}, [el('th', { text: 'Ad' }), el('th', { 'class': 'fna-right', text: 'Impr.' }), el('th', { 'class': 'fna-right', text: 'Clicks' })])]), el('tbody', {}, a.top.map(function (x) { return el('tr', {}, [el('td', {}, [el('a', { href: x.url, text: x.name })]), el('td', { 'class': 'fna-right', text: fmt(x.i) }), el('td', { 'class': 'fna-right', text: x.c == null ? 'n/a' : fmt(x.c) })]); }))]) : empty('No impressions in this period.')
			]);
		},
		subscribers: function (s) {
			return el('div', {}, [
				el('div', { 'class': 'fnd-rt' }, [el('div', {}, [el('strong', { 'class': 'fnd-big', text: fmt(s.total) }), el('span', { text: 'subscribed' })]), el('div', {}, [el('strong', { text: fmt(s.pending) }), el('span', { text: 'awaiting confirmation' })]), el('div', {}, [el('strong', { text: fmt(s.unsub) }), el('span', { text: 'unsubscribed' })])]),
				chart('fnd-nl-chart', 'bar', s.series.map(function (_, i) { return i === s.series.length - 1 ? 'today' : (s.series.length - 1 - i) + 'd'; }), [{ label: 'Sign-ups', data: s.series }], 'Newsletter sign-ups per day'),
				el('p', { 'class': 'fna-muted', text: s.esp === 'none' ? 'Not synced to a mail service — set one up under Integrations.' : 'Synced to ' + (s.esp === 'brevo' ? 'Brevo' : 'Mailchimp') + '.' })
			]);
		},
		activity: function (a) {
			var ul = list(a, function (r) {
				return el('li', { 'class': r.id > lastActivity && lastActivity ? 'is-new' : '' }, [dot(r.tone), el('div', {}, [el('strong', { text: r.who }), ' ' + r.action + ' ', el('a', { href: r.url, text: r.title }), r.note ? el('em', { text: ' — ' + r.note }) : null, el('small', { text: r.ago })])]);
			}, 'Submissions, approvals, publishing and live updates will appear here.');
			if (a.length) lastActivity = Math.max(lastActivity, a[0].id);
			return ul;
		},
		quick: function (q) {
			return el('div', { 'class': 'fnd-quick' }, q.map(function (x) { return el('a', { href: x.url, target: x.ext ? '_blank' : null, rel: x.ext ? 'noopener' : null }, [icon(x.icon), el('span', { text: x.label })]); }));
		}
	};

	/* ------------------------------------------------------------ Render */
	function render() {
		var scroll = window.scrollY;
		grid.innerHTML = '';
		data.layout.forEach(function (w) {
			if (!w.on || !W[w.key] || data.w[w.key] === undefined) return;
			var body;
			try { body = W[w.key](data.w[w.key]); } catch (e) { body = empty('This widget could not be drawn.'); }
			var head = w.key === 'kpis' ? null : el('div', { 'class': 'fnd-card-head' }, [el('h2', { text: w.title })]);
			grid.appendChild(el('section', { 'class': 'fnd-card fnd-w-' + w.key + ' fnd-size-' + w.size, 'data-key': w.key }, [head, body]));
		});
		if (!grid.children.length) grid.appendChild(el('div', { 'class': 'fna-card' }, [empty('Every widget is hidden. Use “Customise” to bring some back.')]));
		window.scrollTo(0, scroll);
		stamp();
	}
	var updated = $('[data-fnd-updated]', root);
	function stamp() {
		var s = Math.round(Date.now() / 1000 - data.generated);
		updated.textContent = paused ? 'Live updates paused' : (s < 10 ? 'Updated just now' : 'Updated ' + (s < 60 ? s + ' s' : Math.round(s / 60) + ' min') + ' ago');
	}
	setInterval(stamp, 10000);

	function load(days) {
		root.classList.add('is-loading');
		return api('dashboard?days=' + (days || data.days)).then(function (d) {
			data = d; render();
			var u = new URL(window.location.href); u.searchParams.set('days', d.days); history.replaceState(null, '', u);
		}).catch(function () { updated.textContent = 'Could not refresh — retrying'; }).then(function () { root.classList.remove('is-loading'); });
	}
	function schedule() {
		clearTimeout(timer);
		if (!paused) timer = setTimeout(function () { if (!document.hidden && !root.classList.contains('is-customizing')) load(); schedule(); }, REFRESH);
	}
	document.addEventListener('visibilitychange', function () { if (!document.hidden && !paused && Date.now() / 1000 - data.generated > 50) load(); });
	document.addEventListener('fna:theme', render);
	var rz; var lastW = window.innerWidth;
	window.addEventListener('resize', function () { clearTimeout(rz); rz = setTimeout(function () { if (Math.abs(window.innerWidth - lastW) > 40) { lastW = window.innerWidth; render(); } }, 200); });

	$$('[data-fnd-days]', root).forEach(function (b) {
		b.addEventListener('click', function () {
			$$('[data-fnd-days]', root).forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
			prevKpis = {};
			load(parseInt(b.getAttribute('data-fnd-days'), 10));
		});
	});
	$('[data-fnd-refresh]', root).addEventListener('click', function () { load(); schedule(); });
	var pauseBtn = $('[data-fnd-pause]', root);
	pauseBtn.addEventListener('click', function () {
		paused = !paused;
		pauseBtn.setAttribute('aria-pressed', paused ? 'true' : 'false');
		$('.dashicons', pauseBtn).className = 'dashicons dashicons-controls-' + (paused ? 'play' : 'pause');
		pauseBtn.title = paused ? 'Resume live updates' : 'Pause live updates';
		root.classList.toggle('is-paused', paused);
		stamp(); schedule();
	});

	/* ------------------------------------------------------------ Customise */
	var panel = $('[data-fnd-panel]', root), plist = $('[data-fnd-list]', root), custBtn = $('[data-fnd-customize]', root);
	var dragKey = null;
	function drawPanel() {
		plist.innerHTML = '';
		data.layout.forEach(function (w, i) {
			var size = el('select', { 'aria-label': 'Width of ' + w.title, on: { change: function (e) { w.size = parseInt(e.target.value, 10); render(); } } }, [['1', '¼ width'], ['2', '½ width'], ['3', '¾ width'], ['4', 'Full width']].map(function (o) { var op = el('option', { value: o[0], text: o[1] }); if (String(w.size) === o[0]) op.selected = true; return op; }));
			var li = el('li', { draggable: 'true', 'class': w.on ? '' : 'is-off' }, [
				el('span', { 'class': 'fna-handle', 'aria-hidden': 'true', text: '⠿' }),
				el('label', { 'class': 'fna-check' }, [el('input', { type: 'checkbox', checked: w.on, on: { change: function (e) { w.on = e.target.checked; li.classList.toggle('is-off', !w.on); render(); } } }), w.title]),
				w.key === 'kpis' ? el('span') : size,
				el('span', { 'class': 'fnd-move' }, [
					el('button', { type: 'button', 'class': 'fna-icon', 'aria-label': 'Move ' + w.title + ' up', disabled: i === 0, text: '↑', on: { click: function () { move(i, i - 1); } } }),
					el('button', { type: 'button', 'class': 'fna-icon', 'aria-label': 'Move ' + w.title + ' down', disabled: i === data.layout.length - 1, text: '↓', on: { click: function () { move(i, i + 1); } } })
				])
			]);
			li.addEventListener('dragstart', function (e) { dragKey = i; e.dataTransfer.effectAllowed = 'move'; li.classList.add('is-drag'); });
			li.addEventListener('dragend', function () { li.classList.remove('is-drag'); });
			li.addEventListener('dragover', function (e) { e.preventDefault(); });
			li.addEventListener('drop', function (e) { e.preventDefault(); if (dragKey !== null && dragKey !== i) move(dragKey, i); dragKey = null; });
			plist.appendChild(li);
		});
	}
	function move(from, to) { data.layout.splice(to, 0, data.layout.splice(from, 1)[0]); drawPanel(); render(); }
	function toast(type, msg) {
		var box = $('.fna-toasts'); if (!box) return;
		var t = el('div', { 'class': 'fna-toast fna-toast--' + type, role: 'status' }, [el('span', { text: msg })]);
		box.appendChild(t); setTimeout(function () { t.classList.add('is-out'); setTimeout(function () { t.remove(); }, 300); }, 4000);
	}
	custBtn.addEventListener('click', function () {
		var open = panel.hidden;
		panel.hidden = !open; custBtn.setAttribute('aria-pressed', open ? 'true' : 'false');
		root.classList.toggle('is-customizing', open);
		if (open) drawPanel();
	});
	$('[data-fnd-save]', root).addEventListener('click', function () {
		api('dashboard/layout', 'POST', { layout: data.layout.map(function (w) { return { key: w.key, on: w.on, size: w.size }; }) })
			.then(function () { panel.hidden = true; custBtn.setAttribute('aria-pressed', 'false'); root.classList.remove('is-customizing'); toast('success', 'Dashboard layout saved.'); })
			.catch(function () { toast('error', 'The layout could not be saved.'); });
	});
	$('[data-fnd-reset]', root).addEventListener('click', function () {
		api('dashboard/layout', 'POST', { reset: true }).then(function () { return load(); }).then(function () { drawPanel(); toast('success', 'Dashboard reset to the default layout.'); })
			.catch(function () { toast('error', 'The layout could not be reset.'); });
	});

	render();
	schedule();
})();
