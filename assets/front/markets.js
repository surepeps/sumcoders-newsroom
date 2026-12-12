/* Sumcoders Newsroom markets: tabs, expandable charts with hover values, converter, live refresh, report filters. */
(function () {
	'use strict';
	var C = window.editorialosMarkets || {};
	function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }

	/* Tabs */
	$$('[data-fnm-tab]').forEach(function (t) {
		t.addEventListener('click', function () {
			var g = t.getAttribute('data-fnm-tab');
			$$('[data-fnm-tab]').forEach(function (x) { var on = x === t; x.classList.toggle('is-on', on); x.setAttribute('aria-selected', on ? 'true' : 'false'); });
			$$('[data-fnm-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-fnm-panel') !== g; });
		});
	});

	/* Rows open their chart */
	function toggle(row) {
		var next = row.nextElementSibling;
		if (!next || !next.classList.contains('fnm-chartrow')) return;
		var open = next.hidden;
		next.hidden = !open;
		row.setAttribute('aria-expanded', open ? 'true' : 'false');
		row.classList.toggle('is-open', open);
	}
	$$('[data-fnm-expand]').forEach(function (row) {
		row.addEventListener('click', function () { toggle(row); });
		row.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(row); } });
	});

	/* Chart tooltip */
	$$('[data-fnm-chart]').forEach(function (fig) {
		var data, geom;
		try { data = JSON.parse(fig.getAttribute('data-series')); geom = JSON.parse(fig.getAttribute('data-geom')); } catch (e) { return; }
		var svg = fig.querySelector('svg'), tip = fig.querySelector('.fnm-chart__tip'), cur = fig.querySelector('.fnm-chart__cursor');
		function move(e) {
			var r = svg.getBoundingClientRect(), x = (e.clientX - r.left) / r.width * geom[2];
			var k = Math.round((x - geom[0]) / geom[1] * (data.length - 1));
			k = Math.max(0, Math.min(data.length - 1, k));
			var cx = geom[0] + k / (data.length - 1) * geom[1];
			cur.setAttribute('x1', cx); cur.setAttribute('x2', cx); cur.style.opacity = 1;
			tip.hidden = false; tip.textContent = data[k][0] + ' · ' + data[k][1];
			tip.style.left = Math.min(r.width - 140, Math.max(0, cx / geom[2] * r.width - 60)) + 'px';
		}
		svg.addEventListener('pointermove', move);
		svg.addEventListener('pointerleave', function () { tip.hidden = true; cur.style.opacity = 0; });
	});

	/* Converter */
	$$('[data-fnm-conv]').forEach(function (f) {
		var amt = f.querySelector('[data-fnm-amount]'), rate = f.querySelector('[data-fnm-rate]'), dir = f.querySelector('[data-fnm-dir]'), out = f.querySelector('[data-fnm-out]');
		function calc() {
			var a = parseFloat(amt.value), r = parseFloat(rate.value);
			if (!(a >= 0) || !(r > 0)) { out.textContent = '—'; return; }
			var v = dir.value === 'div' ? a / r : a * r;
			out.textContent = v.toLocaleString(undefined, { maximumFractionDigits: v < 10 ? 4 : 2 });
		}
		[amt, rate, dir].forEach(function (x) { x.addEventListener('input', calc); x.addEventListener('change', calc); });
		calc();
	});

	/* Outlook filter (reports archive) */
	$$('[data-fnm-filter]').forEach(function (chip) {
		chip.addEventListener('click', function () {
			var f = chip.getAttribute('data-fnm-filter');
			$$('[data-fnm-filter]').forEach(function (c) { c.classList.toggle('is-on', c === chip); });
			$$('.fnm-rcard').forEach(function (c) { c.hidden = !!f && c.getAttribute('data-fnm-outlook') !== f; });
		});
	});

	/* Live refresh of values every 5 minutes while the tab is visible */
	if (C.api && document.querySelector('[data-fnm-key]') && window.fetch) {
		var live = document.querySelector('[data-fnm-live]');
		var slug = function (s) { return String(s).toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, ''); };
		var refresh = function () {
			if (document.hidden) return;
			fetch(C.api, { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.json() : null; }).then(function (d) {
				if (!d || !d.items) return;
				d.items.forEach(function (i) {
					$$('[data-fnm-key="' + slug(i.group + '-' + i.label) + '"] [data-fnm-value]').forEach(function (td) {
						if (td.textContent !== i.value) { td.textContent = i.value; td.classList.add('fnm-flash'); setTimeout(function () { td.classList.remove('fnm-flash'); }, 1500); }
					});
				});
				if (live) live.hidden = false;
			}).catch(function () {});
		};
		setInterval(refresh, 300000);
	}
})();
