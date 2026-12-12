(function () {
var C = window.editorialoscamp;
var ids = document.querySelector('[data-camp-ids]'), list = document.querySelector('[data-camp-list]'), empty = document.querySelector('[data-camp-empty]');
var q = document.querySelector('[data-camp-q]'), res = document.querySelector('[data-camp-res]');
if (!ids || !list) return;
var items = [];
var get = function (p) { return fetch(C.rest + p, { credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce } }).then(function (r) { return r.json(); }); };
function btn(label, fn) { var b = document.createElement('button'); b.type = 'button'; b.className = 'fna-btn fna-btn--sm'; b.textContent = label; b.addEventListener('click', fn); return b; }
function draw() {
ids.value = items.map(function (i) { return i.id; }).join(',');
list.innerHTML = '';
empty.hidden = items.length > 0;
items.forEach(function (it, n) {
var li = document.createElement('li'), s = document.createElement('span');
s.textContent = it.title + (n === 0 ? ' — lead story' : '');
li.appendChild(s);
if (C.editable) {
if (n > 0) li.appendChild(btn('↑', function () { items.splice(n - 1, 0, items.splice(n, 1)[0]); draw(); }));
if (n < items.length - 1) li.appendChild(btn('↓', function () { items.splice(n + 1, 0, items.splice(n, 1)[0]); draw(); }));
li.appendChild(btn('Remove', function () { items.splice(n, 1); draw(); }));
}
list.appendChild(li);
});
}
if (ids.value) { get('?ids=' + encodeURIComponent(ids.value)).then(function (d) { items = Array.isArray(d) ? d : []; draw(); }).catch(draw); } else { draw(); }
var t;
if (q && C.editable) q.addEventListener('input', function () {
clearTimeout(t);
var v = q.value.trim();
if (v.length < 2) { res.innerHTML = ''; return; }
t = setTimeout(function () {
get('?q=' + encodeURIComponent(v)).then(function (d) {
res.innerHTML = '';
(Array.isArray(d) ? d : []).forEach(function (s) {
var li = document.createElement('li'), b = document.createElement('button');
b.type = 'button'; b.textContent = s.title + ' · ' + s.date;
b.addEventListener('click', function () { if (!items.some(function (i) { return i.id === s.id; })) { items.push(s); draw(); } res.innerHTML = ''; q.value = ''; q.focus(); });
li.appendChild(b); res.appendChild(li);
});
if (!res.children.length) { var li = document.createElement('li'); li.className = 'fna-muted'; li.textContent = 'No published story matches.'; res.appendChild(li); }
});
}, 250);
});
if (q) q.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
})();
