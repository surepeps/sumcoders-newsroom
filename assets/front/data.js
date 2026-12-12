/* Sumcoders Newsroom data widgets: refresh election results boards every 60 s while the tab is visible. */
(function () {
	'use strict';
	var d = document, boards = Array.prototype.slice.call(d.querySelectorAll('[data-fn-election]'));
	if (!boards.length || !window.fetch) return;
	var tick = function () {
		if (d.hidden) return;
		boards.forEach(function (b) {
			var url = b.getAttribute('data-fn-election');
			if (!url) return;
			fetch(url).then(function (r) { return r.ok ? r.json() : null; }).then(function (j) {
				if (!j || typeof j.html !== 'string') return;
				if (b.innerHTML !== j.html) b.innerHTML = j.html;
				if (j.final) b.removeAttribute('data-fn-election');
			}).catch(function () {});
		});
	};
	setInterval(tick, 60000);
	d.addEventListener('visibilitychange', function () { if (!d.hidden) tick(); });
})();
