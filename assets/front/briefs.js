/* Sumcoders Newsroom 60-second briefs: filters, swipe mode, listen-aloud, share, "new since last visit". */
(function () {
	'use strict';
	var T = window.editorialosBriefs || {};
	var KEY = 'fnb_seen';
	var synth = window.speechSynthesis;

	function $(s, r) { return (r || document).querySelector(s); }
	function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
	function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }

	function data(root) {
		var j = $('[data-fnb-data]', root);
		try { return j ? JSON.parse(j.textContent) : []; } catch (e) { return []; }
	}
	function speakText(c) {
		var t = c.title + '. ';
		if (c.parts && c.parts.length) { c.parts.forEach(function (p) { t += p[0] + '. ' + p[1] + ' '; }); } else { t += c.excerpt || ''; }
		return t;
	}

	/* ---- Listen ---- */
	var speaking = null;
	function stop() { if (synth) synth.cancel(); if (speaking) speaking.textContent = T.listen || 'Listen'; speaking = null; }
	function say(text, btn, done) {
		if (!synth) return;
		stop();
		var u = new SpeechSynthesisUtterance(text);
		u.lang = T.lang || document.documentElement.lang || 'en';
		u.rate = 1.02;
		u.onend = function () { if (btn) btn.textContent = T.listen || 'Listen'; speaking = null; if (done) done(); };
		if (btn) { btn.textContent = T.stop || 'Stop'; speaking = btn; }
		synth.speak(u);
	}

	/* ---- New since last visit ---- */
	function seen() { try { return JSON.parse(localStorage.getItem(KEY) || '{}'); } catch (e) { return {}; } }
	function markNew(root, cards) {
		var s = seen(), first = !s.t, n = 0;
		cards.forEach(function (c) {
			var card = $('[data-fnb-id="' + c.id + '"]', root);
			if (!card) return;
			if (!first && c.time > s.t) { card.classList.add('is-new'); n++; }
		});
		var badge = $('[data-fnb-newcount]');
		if (badge && n) { badge.textContent = (T.newSince || '%d new').replace('%d', n); badge.hidden = false; }
		var newest = cards.reduce(function (m, c) { return Math.max(m, c.time); }, 0);
		try { localStorage.setItem(KEY, JSON.stringify({ t: Math.max(newest, s.t || 0) })); } catch (e) { /* private mode */ }
	}

	/* ---- Share ---- */
	function share(btn) {
		var url = btn.getAttribute('data-url'), title = btn.getAttribute('data-title') || document.title;
		if (navigator.share) { navigator.share({ title: title, url: url }).catch(function () {}); return; }
		if (navigator.clipboard) {
			navigator.clipboard.writeText(url).then(function () { var o = btn.textContent; btn.textContent = T.copied || 'Copied'; setTimeout(function () { btn.textContent = o; }, 1600); });
		} else { window.open('https://wa.me/?text=' + encodeURIComponent(title + ' ' + url), '_blank', 'noopener'); }
	}

	/* ---- Swipe mode ---- */
	function swipe(cards, start) {
		if (!cards.length) return;
		var i = start || 0, timer = null, DUR = 9000, t0 = 0, paused = false, left = DUR;
		var box = el('div', 'fnb-swipe'); box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true');
		var bars = el('div', 'fnb-swipe__bars');
		cards.forEach(function () { var b = el('span'); b.appendChild(el('i')); bars.appendChild(b); });
		var close = el('button', 'fnb-swipe__close', '×'); close.setAttribute('aria-label', T.close || 'Close');
		var stage = el('div', 'fnb-swipe__stage');
		var prev = el('button', 'fnb-swipe__nav fnb-swipe__nav--prev'); prev.setAttribute('aria-label', T.prev || 'Previous');
		var next = el('button', 'fnb-swipe__nav fnb-swipe__nav--next'); next.setAttribute('aria-label', T.next || 'Next');
		box.appendChild(bars); box.appendChild(close); box.appendChild(stage); box.appendChild(prev); box.appendChild(next);
		document.body.appendChild(box); document.documentElement.classList.add('fnb-lock');
		var last = document.activeElement;

		function draw() {
			stage.innerHTML = '';
			var c = cards[i];
			if (c.image) { var im = el('img', 'fnb-swipe__img'); im.src = c.image; im.alt = ''; stage.appendChild(im); }
			var inner = el('div', 'fnb-swipe__inner');
			var meta = el('p', 'fnb-swipe__meta', [c.cat, c.dateline, new Date(c.time * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })].filter(Boolean).join(' · '));
			inner.appendChild(meta);
			inner.appendChild(el('h2', 'fnb-swipe__title', c.title));
			if (c.parts && c.parts.length) {
				var dl = el('dl', 'fnb-parts');
				c.parts.forEach(function (p) { var d = el('div'); d.appendChild(el('dt', '', p[0])); d.appendChild(el('dd', '', p[1])); dl.appendChild(d); });
				inner.appendChild(dl);
			} else if (c.excerpt) { inner.appendChild(el('p', 'fnb-swipe__text', c.excerpt)); }
			var tools = el('div', 'fnb-swipe__tools');
			var lb = el('button', 'fnb-btn', T.listen || 'Listen');
			lb.addEventListener('click', function (e) { e.stopPropagation(); if (speaking === lb) { stop(); resume(); } else { pause(); say(speakText(c), lb, function () { go(1); }); } });
			tools.appendChild(lb);
			var a = el('a', 'fnb-btn fnb-btn--accent', c.story ? (T.full || 'Full story') + ' →' : '↗'); a.href = c.story ? c.story.url : c.url;
			tools.appendChild(a);
			inner.appendChild(tools);
			stage.appendChild(inner);
			$$('span', bars).forEach(function (b, k) { b.className = k < i ? 'done' : (k === i ? 'on' : ''); b.firstChild.style.transitionDuration = '0ms'; b.firstChild.style.width = k < i ? '100%' : '0%'; });
			left = DUR; resume();
		}
		function tick() { var b = $$('span', bars)[i].firstChild; b.style.transitionDuration = left + 'ms'; void b.offsetWidth; b.style.width = '100%'; }
		function pause() { paused = true; clearTimeout(timer); left = Math.max(0, left - (Date.now() - t0)); var b = $$('span', bars)[i].firstChild; var w = getComputedStyle(b).width; b.style.transitionDuration = '0ms'; b.style.width = w; }
		function resume() { paused = false; clearTimeout(timer); t0 = Date.now(); requestAnimationFrame(tick); timer = setTimeout(function () { go(1); }, left); }
		function go(d) { stop(); i += d; if (i < 0) i = 0; if (i >= cards.length) { end(); return; } draw(); }
		function end() { stop(); clearTimeout(timer); box.remove(); document.documentElement.classList.remove('fnb-lock'); document.removeEventListener('keydown', key); if (last && last.focus) last.focus(); }
		function key(e) { if (e.key === 'Escape') end(); else if (e.key === 'ArrowRight') go(1); else if (e.key === 'ArrowLeft') go(-1); else if (e.key === ' ') { e.preventDefault(); paused ? resume() : pause(); } }
		close.addEventListener('click', end); next.addEventListener('click', function () { go(1); }); prev.addEventListener('click', function () { go(-1); });
		document.addEventListener('keydown', key);
		var x0 = null, y0 = null;
		stage.addEventListener('pointerdown', function (e) { x0 = e.clientX; y0 = e.clientY; pause(); });
		stage.addEventListener('pointerup', function (e) {
			if (x0 === null) return;
			var dx = e.clientX - x0, dy = e.clientY - y0; x0 = null;
			if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy)) { go(dx < 0 ? 1 : -1); } else if (dy > 90) { end(); } else if (!speaking) { resume(); }
		});
		draw(); close.focus();
	}

	/* ---- Wire up ---- */
	$$('[data-fnb]').forEach(function (root) {
		var cards = data(root);
		if (!cards.length) { var h = root.closest('.fnb-page'); cards = h ? data(h) : []; }
		markNew(root, cards);
		var scope = root.closest('.fnb-page') || root;
		$$('[data-fnb-swipe]', scope).forEach(function (b) {
			b.addEventListener('click', function () {
				var on = $('.fnb-chip.is-on', root), f = on ? on.getAttribute('data-fnb-filter') : '';
				swipe(f ? cards.filter(function (c) { return c.cat_slug === f; }) : cards, 0);
			});
		});
		$$('[data-fnb-playall]', scope).forEach(function (b) {
			if (!synth) { b.hidden = true; return; }
			b.addEventListener('click', function () {
				if (speaking === b) { stop(); return; }
				var k = 0;
				(function nextOne() { if (k >= cards.length) { stop(); return; } var c = cards[k++]; say(speakText(c), b, nextOne); })();
			});
		});
		$$('[data-fnb-filter]', root).forEach(function (chip) {
			chip.addEventListener('click', function () {
				var f = chip.getAttribute('data-fnb-filter');
				$$('[data-fnb-filter]', root).forEach(function (c) { c.classList.toggle('is-on', c === chip); });
				$$('.fnb-card', root).forEach(function (c) { c.hidden = !!f && c.getAttribute('data-fnb-cat') !== f; });
				$$('.fnb-day', root).forEach(function (d) { d.hidden = !$$('.fnb-card', d).some(function (c) { return !c.hidden; }); });
			});
		});
		root.addEventListener('click', function (e) {
			var b = e.target.closest('[data-fnb-listen]');
			if (b) {
				if (!synth) return;
				if (speaking === b) { stop(); return; }
				var card = b.closest('[data-fnb-id]'), id = card ? +card.getAttribute('data-fnb-id') : 0;
				var c = cards.filter(function (x) { return x.id === id; })[0];
				if (c) say(speakText(c), b);
				return;
			}
			var s = e.target.closest('[data-fnb-share]');
			if (s) share(s);
		});
		if (!synth) $$('[data-fnb-listen]', root).forEach(function (b) { b.hidden = true; });
	});
	window.addEventListener('pagehide', stop);
})();
