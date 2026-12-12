/* Sumcoders Newsroom live coverage: refresh the scoreboard / tally and key events every 45 s while the tab is visible.
   New updates themselves are handled by the theme's main.js. */
(function () {
	'use strict';
	var C = window.EditorialOSLive, d = document;
	var board = d.querySelector('[data-fn-live-board]'), keys = d.querySelector('[data-fn-live-keys]');
	if (!C || !C.url || !window.fetch || (!board && !keys)) return;
	var timer, sep = C.url.indexOf('?') === -1 ? '?' : '&';
	var tick = function () {
		if (d.hidden) return;
		fetch(C.url + sep + 'board=1').then(function (r) { return r.ok ? r.json() : null; }).then(function (j) {
			if (!j) return;
			if (board && typeof j.board === 'string' && board.innerHTML !== j.board) board.innerHTML = j.board;
			if (keys && typeof j.keys === 'string' && keys.innerHTML !== j.keys) keys.innerHTML = j.keys;
			if (j.closed) clearInterval(timer);
		}).catch(function () {});
	};
	timer = setInterval(tick, 45000);
	d.addEventListener('visibilitychange', function () { if (!d.hidden) tick(); });
})();
