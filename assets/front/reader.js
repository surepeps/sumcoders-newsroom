/* Sumcoders Newsroom reader tools: listen (Web Speech API) and text size. */
(function () {
	'use strict';
	var C = window.EditorialOSReader || { i18n: {} }, T = C.i18n || {}, d = document;

	// Text size: steps -2..+4 of 8%, remembered per browser.
	var prose = Array.prototype.slice.call(d.querySelectorAll('.fn-prose'));
	var step = 0;
	try { step = Math.max(-2, Math.min(4, parseInt(localStorage.getItem('fn-text-size') || '0', 10) || 0)); } catch (e) {}
	var applySize = function () { prose.forEach(function (p) { p.style.fontSize = step ? (100 + step * 8) + '%' : ''; }); };
	applySize();
	Array.prototype.forEach.call(d.querySelectorAll('[data-fn-size]'), function (b) {
		b.addEventListener('click', function () {
			step = Math.max(-2, Math.min(4, step + +b.getAttribute('data-fn-size')));
			try { localStorage.setItem('fn-text-size', String(step)); } catch (e) {}
			applySize();
		});
	});

	// Listen
	var box = d.querySelector('[data-fn-listen]'), synth = window.speechSynthesis;
	if (!box || !synth || !window.SpeechSynthesisUtterance) return;
	box.hidden = false;
	var play = box.querySelector('[data-fn-listen-play]'), label = box.querySelector('[data-fn-listen-label]'),
		stopBtn = box.querySelector('[data-fn-listen-stop]'), rateSel = box.querySelector('[data-fn-listen-rate]');
	var chunks = [], idx = 0, state = 'idle', voice = null, gen = 0;

	function pickVoice() {
		var vs = synth.getVoices(), lang = (C.lang || 'en-NG').toLowerCase(), base = lang.split('-')[0];
		var pref = [lang, 'en-ng', 'en-gb', 'en-us'];
		for (var i = 0; i < pref.length; i++) {
			for (var j = 0; j < vs.length; j++) if (vs[j].lang && vs[j].lang.toLowerCase().replace('_', '-') === pref[i]) return vs[j];
		}
		for (var k = 0; k < vs.length; k++) if (vs[k].lang && vs[k].lang.toLowerCase().indexOf(base) === 0) return vs[k];
		return null;
	}
	if (synth.onvoiceschanged !== undefined) synth.onvoiceschanged = function () { voice = pickVoice(); };
	voice = pickVoice();

	function collect() {
		var parts = [], h = d.querySelector('.fn-article__title'), dek = d.querySelector('.fn-article__dek');
		if (h) parts.push(h.textContent);
		if (dek) parts.push(dek.textContent);
		prose.forEach(function (p) {
			Array.prototype.forEach.call(p.querySelectorAll('p, h2, h3, h4, li, blockquote'), function (el) {
				if (el.closest('.fn-ad, figure, .fn-reader-wa, script, style, [aria-hidden="true"]')) return;
				if (el.tagName === 'LI' && el.querySelector('p')) return;
				if (el.tagName === 'P' && el.closest('blockquote, li')) return;
				var t = el.textContent.replace(/\s+/g, ' ').trim();
				if (t) parts.push(t);
			});
		});
		// Short utterances: Chrome stops long ones after ~15 seconds.
		var out = [];
		parts.forEach(function (t) {
			(t.match(/[^.!?…]+[.!?…]*["”’)]*\s*/g) || [t]).forEach(function (s) {
				s = s.trim();
				if (!s) return;
				if (out.length && (out[out.length - 1].length + s.length) < 180 && out[out.length - 1].slice(-1) !== '\n') out[out.length - 1] += ' ' + s;
				else out.push(s);
			});
			if (out.length) out[out.length - 1] += '\n';
		});
		return out.map(function (s) { return s.trim(); });
	}

	function speak() {
		if (idx >= chunks.length) { reset(); return; }
		var my = gen, u = new SpeechSynthesisUtterance(chunks[idx]);
		if (voice) { u.voice = voice; u.lang = voice.lang; } else { u.lang = C.lang || 'en-GB'; }
		u.rate = parseFloat(rateSel.value) || 1;
		u.onend = function () { if (my === gen && state === 'playing') { idx++; speak(); } };
		u.onerror = function (e) { if (my === gen && e.error !== 'interrupted' && e.error !== 'canceled') reset(); };
		synth.speak(u);
	}

	function setUi() {
		play.setAttribute('aria-pressed', String(state === 'playing'));
		label.textContent = state === 'playing' ? T.pause : (state === 'paused' ? T.resume : T.listen);
		stopBtn.hidden = state === 'idle';
		box.classList.toggle('is-playing', state === 'playing');
	}

	function reset() { gen++; state = 'idle'; idx = 0; synth.cancel(); setUi(); }

	play.addEventListener('click', function () {
		if (state === 'playing') { state = 'paused'; synth.pause(); }
		else if (state === 'paused') { state = 'playing'; synth.resume(); if (!synth.speaking) speak(); }
		else { chunks = collect(); idx = 0; state = 'playing'; gen++; synth.cancel(); speak(); }
		setUi();
	});
	stopBtn.addEventListener('click', reset);
	rateSel.addEventListener('change', function () {
		if (state === 'playing') { gen++; synth.cancel(); speak(); }
	});
	window.addEventListener('pagehide', function () { synth.cancel(); });
})();
