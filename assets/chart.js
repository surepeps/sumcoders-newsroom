/* EditorialOSChart: a small, dependency-free canvas line/bar chart for the Sumcoders Newsroom admin.
   EditorialOSChart(canvas, {type:'line'|'bar', labels:[...], series:[{label, data:[...]}, ...]}) */
(function () {
	'use strict';
	var palette = ['--fa-accent', '--fa-c2', '--fa-c3', '--fa-c4'];
	function css(node, name, fallback) { var v = getComputedStyle(node).getPropertyValue(name).trim(); return v || fallback; }
	function nice(max) {
		if (max <= 0) return 1;
		var p = Math.pow(10, Math.floor(Math.log10(max))), n = max / p;
		return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10) * p;
	}
	function fmt(n) { return n >= 1e6 ? (n / 1e6).toFixed(1) + 'M' : n >= 1e4 ? Math.round(n / 1e3) + 'k' : n >= 1e3 ? (n / 1e3).toFixed(1) + 'k' : String(Math.round(n)); }

	window.EditorialOSChart = function (canvas, cfg) {
		var wrap = canvas.parentNode, dpr = window.devicePixelRatio || 1;
		var W = wrap.clientWidth || 600, H = parseInt(css(wrap, '--fa-chart-h', '240'), 10) || 240;
		canvas.width = W * dpr; canvas.height = H * dpr; canvas.style.width = W + 'px'; canvas.style.height = H + 'px';
		var ctx = canvas.getContext('2d');
		ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
		var ink = css(wrap, '--fa-muted', '#5f6670'), line = css(wrap, '--fa-line', '#e3e5e8');
		var colors = cfg.series.map(function (s, i) { return css(wrap, palette[i % palette.length], ['#c8102e', '#2271b1', '#127a46', '#9a6200'][i % 4]); });
		var L = cfg.labels, n = L.length, padL = 44, padR = 12, padT = 12, padB = 26;
		var max = 0;
		cfg.series.forEach(function (s) { s.data.forEach(function (v) { if (v > max) max = v; }); });
		var top = nice(max), plotW = W - padL - padR, plotH = H - padT - padB;
		var x = function (i) { return cfg.type === 'bar' ? padL + (i + 0.5) * plotW / n : padL + (n < 2 ? plotW / 2 : i * plotW / (n - 1)); };
		var y = function (v) { return padT + plotH - (v / top) * plotH; };
		ctx.clearRect(0, 0, W, H);
		ctx.font = '11px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif';
		ctx.fillStyle = ink; ctx.strokeStyle = line; ctx.lineWidth = 1;
		ctx.textAlign = 'right'; ctx.textBaseline = 'middle';
		for (var g = 0; g <= 4; g++) {
			var gv = top * g / 4, gy = Math.round(y(gv)) + 0.5;
			ctx.beginPath(); ctx.moveTo(padL, gy); ctx.lineTo(W - padR, gy); ctx.stroke();
			ctx.fillText(fmt(gv), padL - 8, gy);
		}
		ctx.textAlign = 'center'; ctx.textBaseline = 'top';
		var step = Math.max(1, Math.ceil(n / Math.max(1, Math.floor(plotW / 64))));
		for (var i = 0; i < n; i += step) ctx.fillText(L[i], x(i), H - padB + 8);
		cfg.series.forEach(function (s, si) {
			ctx.fillStyle = colors[si]; ctx.strokeStyle = colors[si];
			if (cfg.type === 'bar') {
				var bw = Math.max(2, plotW / n / cfg.series.length * 0.7);
				s.data.forEach(function (v, i) {
					var bx = x(i) - (bw * cfg.series.length) / 2 + si * bw;
					ctx.fillRect(bx, y(v), bw - 1, padT + plotH - y(v));
				});
			} else {
				ctx.lineWidth = 2; ctx.lineJoin = 'round'; ctx.beginPath();
				s.data.forEach(function (v, i) { if (i) ctx.lineTo(x(i), y(v)); else ctx.moveTo(x(i), y(v)); });
				ctx.stroke();
				ctx.globalAlpha = 0.08; ctx.lineTo(x(n - 1), y(0)); ctx.lineTo(x(0), y(0)); ctx.closePath(); ctx.fill(); ctx.globalAlpha = 1;
			}
		});
		// Tooltip
		var tip = wrap.querySelector('.fna-chart-tip');
		if (!tip) { tip = document.createElement('div'); tip.className = 'fna-chart-tip'; tip.hidden = true; wrap.appendChild(tip); }
		canvas.onmousemove = function (e) {
			var r = canvas.getBoundingClientRect(), mx = e.clientX - r.left, best = 0, bd = 1e9;
			for (var i = 0; i < n; i++) { var d = Math.abs(x(i) - mx); if (d < bd) { bd = d; best = i; } }
			tip.textContent = '';
			var h = document.createElement('strong'); h.textContent = L[best]; tip.appendChild(h);
			cfg.series.forEach(function (s) { var row = document.createElement('span'); row.textContent = s.label + ': ' + Number(s.data[best]).toLocaleString(); tip.appendChild(row); });
			tip.hidden = false;
			tip.style.left = Math.min(W - 140, Math.max(0, x(best) - 60)) + 'px';
			tip.style.top = Math.max(0, y(Math.max.apply(null, cfg.series.map(function (s) { return s.data[best]; }))) - 52) + 'px';
		};
		canvas.onmouseleave = function () { tip.hidden = true; };
	};
})();
