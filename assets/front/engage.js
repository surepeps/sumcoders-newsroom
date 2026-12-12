/* Sumcoders Newsroom polls, quizzes and reactions. Draws everything from the REST API, so it works on cached pages.
   The browser remembers what this reader already did (localStorage); the server also refuses duplicates. */
(function () {
	'use strict';
	var C = window.EditorialOSEngage || { rest: '/wp-json/editorialos/v1/', i18n: {} }, T = C.i18n, d = document;
	var store = {
		get: function (k) { try { return JSON.parse(localStorage.getItem('fn-engage-' + k) || 'null'); } catch (e) { return null; } },
		set: function (k, v) { try { localStorage.setItem('fn-engage-' + k, JSON.stringify(v)); } catch (e) {} }
	};
	function api(path, body) {
		return fetch(C.rest + path, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body), credentials: 'same-origin' } : { credentials: 'same-origin' })
			.then(function (r) { return r.json().then(function (j) { if (!r.ok) throw j; return j; }); });
	}
	function el(tag, cls, text) { var e = d.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
	function fmt(s) { var a = arguments; return String(s).replace(/%(\d)\$s/g, function (m, i) { return a[+i]; }); }

	/* ---------------- polls ---------------- */
	function bars(q, counts, mine) {
		var total = counts.reduce(function (a, b) { return a + b; }, 0), ul = el('ul', 'fn-engage-bars');
		q.options.forEach(function (o, i) {
			var pct = total ? Math.round(100 * counts[i] / total) : 0, li = el('li', i === mine ? 'is-mine' : '');
			var head = el('div', 'fn-engage-bars__head'); head.appendChild(el('span', '', o)); head.appendChild(el('strong', '', pct + '%'));
			var bar = el('div', 'fn-engage-bars__bar'), fill = el('span'); fill.style.width = pct + '%'; bar.appendChild(fill);
			li.appendChild(head); li.appendChild(bar); ul.appendChild(li);
		});
		var wrap = el('div'); wrap.appendChild(ul); wrap.appendChild(el('p', 'fn-engage-muted', total + ' ' + T.votes)); return wrap;
	}

	function poll(box, data) {
		var body = box.querySelector('[data-fn-poll-body]'), mine = store.get('poll-' + data.id) || {};
		body.textContent = '';
		if (data.intro) body.appendChild(el('p', 'fn-engage-intro', data.intro));
		if (data.state === 'scheduled') { body.appendChild(el('p', 'fn-engage-muted', T.soon)); return; }
		data.questions.forEach(function (q, qi) {
			var block = el('div', 'fn-engage-q');
			if (data.questions.length > 1 || q.q !== data.title) block.appendChild(el('p', 'fn-engage-q__text', q.q));
			var voted = mine[qi] != null;
			if (voted || data.state === 'closed') {
				if (q.counts) block.appendChild(bars(q, q.counts, mine[qi]));
				else block.appendChild(el('p', 'fn-engage-muted', voted ? T.thanks + ' ' + T.hidden : T.closed));
				if (data.state === 'closed' && q.counts) block.appendChild(el('p', 'fn-engage-muted', T.closed));
			} else {
				var list = el('div', 'fn-engage-opts');
				q.options.forEach(function (o, oi) {
					var b = el('button', 'fn-engage-opt', o); b.type = 'button';
					b.addEventListener('click', function () {
						list.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
						api('poll/' + data.id + '/vote', { question: qi, option: oi }).then(function (r) {
							mine[qi] = oi; store.set('poll-' + data.id, mine);
							var after = el('div');
							if (r.counts) { q.counts = r.counts; after.appendChild(bars(q, r.counts, oi)); }
							after.appendChild(el('p', 'fn-engage-muted', r.counted ? T.thanks : T.already));
							if (!r.counts && data.state !== 'closed') after.appendChild(el('p', 'fn-engage-muted', T.hidden));
							list.replaceWith(after);
						}).catch(function (e) {
							list.querySelectorAll('button').forEach(function (x) { x.disabled = false; });
							block.appendChild(el('p', 'fn-engage-err', (e && e.message) || T.error));
						});
					});
					list.appendChild(b);
				});
				block.appendChild(list);
			}
			body.appendChild(block);
		});
	}

	/* ---------------- quizzes ---------------- */
	function quiz(box, data) {
		var body = box.querySelector('[data-fn-poll-body]'), done = store.get('quiz-' + data.id);
		function finish(score) {
			body.textContent = '';
			var n = data.questions.length;
			body.appendChild(el('p', 'fn-engage-score', fmt(T.score, score, n)));
			var txt = fmt(T.shareTxt, score, n, data.title) + ' ' + location.href.split('#')[0];
			var row = el('div', 'fn-engage-share');
			var wa = el('a', 'fn-btn fn-btn--accent', T.share); wa.href = 'https://wa.me/?text=' + encodeURIComponent(txt); wa.target = '_blank'; wa.rel = 'noopener';
			if (navigator.share) { wa.addEventListener('click', function (e) { e.preventDefault(); navigator.share({ text: txt }).catch(function () {}); }); }
			var again = el('button', 'fn-btn', T.again); again.type = 'button';
			again.addEventListener('click', function () { store.set('quiz-' + data.id, null); start(); });
			row.appendChild(wa); row.appendChild(again); body.appendChild(row);
		}
		function start() {
			var i = 0, score = 0;
			if (data.state === 'scheduled') { body.textContent = ''; body.appendChild(el('p', 'fn-engage-muted', T.soon)); return; }
			function show() {
				body.textContent = '';
				if (i === 0 && data.intro) body.appendChild(el('p', 'fn-engage-intro', data.intro));
				var q = data.questions[i];
				body.appendChild(el('p', 'fn-engage-step', T.question + ' ' + (i + 1) + ' / ' + data.questions.length));
				body.appendChild(el('p', 'fn-engage-q__text', q.q));
				var list = el('div', 'fn-engage-opts'), btns = [];
				q.options.forEach(function (o, oi) {
					var b = el('button', 'fn-engage-opt', o); b.type = 'button'; btns.push(b);
					b.addEventListener('click', function () {
						btns.forEach(function (x) { x.disabled = true; });
						var answer = function (correct, explain) {
							if (correct != null) { btns[correct] && btns[correct].classList.add('is-right'); if (oi !== correct) b.classList.add('is-wrong'); else score++; }
							var fb = el('div', 'fn-engage-feedback ' + (oi === correct ? 'is-right' : 'is-wrong'));
							fb.appendChild(el('strong', '', oi === correct ? T.right : T.wrong));
							if (explain) fb.appendChild(el('p', '', explain));
							var nx = el('button', 'fn-btn fn-btn--accent', i + 1 < data.questions.length ? T.next : T.finish); nx.type = 'button';
							nx.addEventListener('click', function () { i++; if (i < data.questions.length) show(); else { store.set('quiz-' + data.id, { score: score }); finish(score); } });
							fb.appendChild(nx); body.appendChild(fb); nx.focus();
						};
						if (data.state === 'closed') { answer(null, ''); return; }
						api('poll/' + data.id + '/vote', { question: i, option: oi }).then(function (r) { answer(r.correct, r.explain); })
							.catch(function (e) { btns.forEach(function (x) { x.disabled = false; }); body.appendChild(el('p', 'fn-engage-err', (e && e.message) || T.error)); });
					});
					list.appendChild(b);
				});
				body.appendChild(list);
			}
			show();
		}
		if (done && typeof done.score === 'number') finish(done.score); else if (data.state === 'closed') { body.textContent = ''; body.appendChild(el('p', 'fn-engage-muted', T.closed)); } else start();
	}

	d.querySelectorAll('[data-fn-poll]').forEach(function (box) {
		var id = box.getAttribute('data-fn-poll'), voted = store.get('poll-' + id);
		api('poll/' + id + (voted ? '?voted=1' : '')).then(function (data) { (data.type === 'quiz' ? quiz : poll)(box, data); })
			.catch(function () { var b = box.querySelector('[data-fn-poll-body]'); b.textContent = T.error; });
	});

	/* ---------------- reactions ---------------- */
	d.querySelectorAll('[data-fn-react]').forEach(function (box) {
		var id = box.getAttribute('data-fn-react'), mine = store.get('react-' + id);
		function paint(counts) {
			box.querySelectorAll('[data-reaction]').forEach(function (b) {
				var k = b.getAttribute('data-reaction'), n = counts && counts[k] != null ? counts[k] : 0;
				b.querySelector('[data-n]').textContent = n;
				b.setAttribute('aria-pressed', String(mine === k));
				b.classList.toggle('is-mine', mine === k);
			});
		}
		api('react/' + id).then(function (r) { paint(r.counts); }).catch(function () {});
		box.addEventListener('click', function (e) {
			var b = e.target.closest('[data-reaction]');
			if (!b || mine) return;
			mine = b.getAttribute('data-reaction'); store.set('react-' + id, mine);
			var n = b.querySelector('[data-n]'); n.textContent = (+n.textContent || 0) + 1;
			b.setAttribute('aria-pressed', 'true'); b.classList.add('is-mine');
			api('react/' + id, { reaction: mine }).then(function (r) { paint(r.counts); }).catch(function () {});
		});
	});
})();
