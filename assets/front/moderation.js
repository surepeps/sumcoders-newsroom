/* Sumcoders Newsroom: "Report" links on comments. One report per comment per browser (the server also checks). */
(function () {
	'use strict';
	var C = window.EditorialOSMod || { rest: '/wp-json/editorialos/v1/', i18n: {} }, T = C.i18n;
	var done = function () { try { return JSON.parse(localStorage.getItem('fn-reported') || '[]'); } catch (e) { return []; } };
	var mark = function (id) { try { var l = done(); l.push(id); localStorage.setItem('fn-reported', JSON.stringify(l.slice(-200))); } catch (e) {} };
	document.querySelectorAll('[data-fn-report]').forEach(function (b) {
		if (done().indexOf(b.getAttribute('data-fn-report')) > -1) { b.disabled = true; b.textContent = T.done; }
	});
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-fn-report]');
		if (!b || b.disabled) return;
		if (!window.confirm(T.ask)) return;
		var id = b.getAttribute('data-fn-report');
		b.disabled = true;
		fetch(C.rest + 'comment/' + id + '/report', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: '{}' })
			.then(function (r) { if (!r.ok) throw r; mark(id); b.textContent = T.done; })
			.catch(function () { b.disabled = false; b.textContent = T.error; });
	});
})();
