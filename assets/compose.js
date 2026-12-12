/* Sumcoders Newsroom story studio: autosave, outline, readiness checklist, inserts, featured image upload,
   live search/social previews, device previews, publish checks, focus mode and shortcuts. */
(function () {
	'use strict';
	var form = document.getElementById('fnc');
	if (!form) return;
	var cfg = JSON.parse(document.getElementById('fns-config').textContent);
	var A = window.EditorialOSAdmin || {};
	var root = A.rest ? A.rest.replace(/editorialos\/v1\/$/, '') : '/wp-json/';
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
		(kids || []).forEach(function (c) { if (c != null) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
		return n;
	}
	var esc = function (s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
	var api = function (path, opts) {
		opts = opts || {};
		return fetch(root + path, { method: opts.method || 'GET', credentials: 'same-origin', headers: Object.assign({ 'X-WP-Nonce': A.nonce }, opts.json ? { 'Content-Type': 'application/json' } : {}), body: opts.json ? JSON.stringify(opts.json) : opts.body })
			.then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d && d.message ? d.message : 'HTTP ' + r.status); return d; }); });
	};
	var toast = function (type, msg) {
		var box = $('.fna-toasts'); if (!box) return;
		var t = el('div', { 'class': 'fna-toast fna-toast--' + type, role: 'status' }, [el('span', { text: msg })]);
		box.appendChild(t); setTimeout(function () { t.classList.add('is-out'); setTimeout(function () { t.remove(); }, 300); }, 4500);
	};

	/* ---------------- Fields ---------------- */
	var title = $('[data-fns-title]'), stand = $('[data-fns-stand]'), kicker = $('[data-fns-kicker]');
	var excerptH = $('[data-fns-excerpt]'), realKicker = $('#editorialos_kicker'), realStand = $('#editorialos_subtitle');
	// The story box's own kicker and standfirst stay in the form (they are what is saved) but are edited on the canvas.
	[realKicker, realStand].forEach(function (f) { if (f) { var p = f.closest('p') || f.parentNode; p.hidden = true; } });
	var sync = function () {
		if (realKicker) realKicker.value = kicker.value;
		if (realStand) realStand.value = stand.value;
		excerptH.value = stand.value;
		$('[data-fns-doctitle]').textContent = title.value.trim() || 'Untitled story';
	};
	var grow = function (t) { t.style.height = 'auto'; t.style.height = t.scrollHeight + 'px'; };
	[title, stand].forEach(function (t) { grow(t); t.addEventListener('input', function () { grow(t); }); });
	title.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); stand.focus(); } });
	kicker.addEventListener('input', function () { kicker.value = kicker.value.toUpperCase(); });

	var editor = function () { var ed = window.tinymce && tinymce.get('fnc_content'); return ed && !ed.isHidden() ? ed : null; };
	var bodyHtml = function () { var ed = editor(); return ed ? ed.getContent() : ($('#fnc_content') || {}).value || ''; };
	var insertHtml = function (html) {
		var ed = editor();
		if (ed) { ed.focus(); ed.insertContent(html); return; }
		var ta = $('#fnc_content'); if (!ta) return;
		var s = ta.selectionStart || ta.value.length; ta.value = ta.value.slice(0, s) + html + ta.value.slice(ta.selectionEnd || s); ta.dispatchEvent(new Event('input', { bubbles: true }));
	};

	var goalIn = $('[data-fns-goal]'), drop = $('[data-fns-drop]'), authorSel = $('[data-fns-author]');

	/* ---------------- Dirty state, autosave, lock ---------------- */
	var dirty = false, submitting = false, saving = false, lastSaved = cfg.savedAt ? cfg.savedAt * 1000 : 0, timer = null;
	var saveBox = $('[data-fns-save]'), saveText = $('[data-fns-save-text]');
	var setSave = function (state, text) { saveBox.className = 'fns-save is-' + state; saveText.textContent = text; };
	var ago = function () { if (!lastSaved) return 'Not saved yet'; var s = Math.round((Date.now() - lastSaved) / 1000); return 'Saved ' + (s < 10 ? 'just now' : s < 60 ? s + ' s ago' : Math.round(s / 60) + ' min ago'); };
	setInterval(function () { if (!dirty && !saving) setSave('ok', ago()); }, 15000);
	if (!lastSaved) setSave('new', 'Not saved yet'); else setSave('ok', ago());
	var touch = function () { sync(); refresh(); if (!dirty) { dirty = true; setSave('dirty', 'Unsaved changes'); } clearTimeout(timer); timer = setTimeout(autosave, 20000); };
	var autosave = function () {
		if (!dirty || saving || submitting || cfg.locked) return Promise.resolve();
		if (!title.value.trim() && !bodyHtml().trim()) return Promise.resolve();
		saving = true; setSave('saving', 'Saving…');
		if (window.tinymce) tinymce.triggerSave();
		return api('editorialos/v1/compose/' + cfg.id + '/autosave', { method: 'POST', json: { title: title.value, content: bodyHtml(), excerpt: stand.value, kicker: kicker.value, subtitle: stand.value } })
			.then(function (d) {
				dirty = false; lastSaved = Date.now(); cfg.preview = d.preview || cfg.preview;
				setSave('ok', cfg.live ? 'Changes kept (not live until Update) · ' + d.time : 'Draft saved · ' + d.time);
				try { localStorage.removeItem(bkey); } catch (e) {}
			})
			.catch(function (e) { setSave('error', 'Autosave failed — ' + e.message); })
			.then(function () { saving = false; });
	};
	setInterval(function () { api('editorialos/v1/compose/' + cfg.id + '/lock', { method: 'POST' }).then(function (d) { if (d.locked && !cfg.locked) { cfg.locked = d.by; toast('warn', d.by + ' has opened this story. Coordinate before saving.'); } }).catch(function () {}); }, 60000);
	form.addEventListener('input', touch);
	form.addEventListener('change', touch);
	window.addEventListener('beforeunload', function (e) { if (dirty && !submitting) { e.preventDefault(); e.returnValue = ''; } });

	// Local backup (survives a crash or a lost connection).
	var bkey = 'fnc-backup-' + cfg.id;
	setInterval(function () { if (dirty) { try { localStorage.setItem(bkey, JSON.stringify({ t: Date.now(), title: title.value, stand: stand.value, kicker: kicker.value, body: bodyHtml() })); } catch (e) {} } }, 10000);
	try {
		var b = JSON.parse(localStorage.getItem(bkey) || 'null');
		if (b && b.t > lastSaved + 5000 && (b.title !== title.value || b.body.length > 20)) {
			var bar = el('div', { 'class': 'fna-notice fna-notice--warn fns-restore' }, [el('span', { text: 'A newer unsaved copy of this story from ' + new Date(b.t).toLocaleString() + ' is on this device.' }), el('button', { type: 'button', 'class': 'fna-btn fna-btn--sm', text: 'Restore it', on: { click: function () { title.value = b.title; stand.value = b.stand; kicker.value = b.kicker || ''; var ed = editor(); if (ed) ed.setContent(b.body); else $('#fnc_content').value = b.body; grow(title); grow(stand); touch(); bar.remove(); } } }), el('button', { type: 'button', 'class': 'fna-link', text: 'Discard', on: { click: function () { try { localStorage.removeItem(bkey); } catch (e) {} bar.remove(); } } })]);
			form.insertBefore(bar, $('.fns-body'));
		}
	} catch (e) {}

	/* ---------------- Editor hooks: outline, stats, checklist ---------------- */
	// Dark mode reaches inside the editor's own frame too.
	var paintEditor = function () {
		var ed = editor(); if (!ed || !ed.getBody()) return;
		var dark = document.getElementById('fna').classList.contains('fna-dark'), b = ed.getBody();
		b.style.background = dark ? '#191d23' : ''; b.style.color = dark ? '#e7e9ec' : '';
		ed.getDoc().documentElement.style.colorScheme = dark ? 'dark' : 'light';
	};
	document.addEventListener('fna:theme', paintEditor);
	var hooked = false;
	var hook = function () {
		var ed = editor(); if (!ed || hooked) return !!ed;
		hooked = true;
		paintEditor();
		ed.on('input change keyup undo redo SetContent', function (e) { if (e.type !== 'SetContent' || e.set) touch(); else refresh(); });
		refresh();
		return true;
	};
	if (!hook()) { var tries = 0, ht = setInterval(function () { if (hook() || ++tries > 60) clearInterval(ht); }, 250); }
	var ta = $('#fnc_content'); if (ta) ta.addEventListener('input', refreshSoon);
	var rt; function refreshSoon() { clearTimeout(rt); rt = setTimeout(refresh, 250); }

	try { goalIn.value = localStorage.getItem('fns-goal') || ''; } catch (e) {}
	goalIn.addEventListener('input', function () { try { localStorage.setItem('fns-goal', goalIn.value); } catch (e) {} refresh(); });

	function textOf(html) { var d = document.createElement('div'); d.innerHTML = html; return d; }
	function refresh() {
		var html = bodyHtml(), doc = textOf(html), text = doc.textContent || '', words = (text.match(/\S+/g) || []).length;
		var paras = doc.querySelectorAll('p').length, heads = doc.querySelectorAll('h2,h3');
		var mins = Math.max(1, Math.ceil(words / 230)), goal = +goalIn.value || 0;
		$('[data-fns-words]').textContent = words.toLocaleString() + ' words';
		$('[data-fns-chars]').textContent = text.length.toLocaleString() + ' characters';
		$('[data-fns-paras]').textContent = paras + ' paragraph' + (paras === 1 ? '' : 's');
		$('[data-fns-readtime]').textContent = mins + ' min read';
		$('[data-fns-goalbar]').style.width = goal ? Math.min(100, Math.round(words / goal * 100)) + '%' : '0';
		// headline hint
		var n = title.value.trim().length, hint = $('[data-fns-titlehint]');
		hint.textContent = n ? n + ' characters' + (n > 70 ? ' — search results cut headlines at about 70' : n < 30 ? ' — short; a few more words help readers and search' : '') : '';
		hint.className = 'fns-hint' + (n > 70 ? ' is-warn' : '');
		// outline
		var ol = $('[data-fns-outline]'); ol.innerHTML = '';
		if (!heads.length) ol.appendChild(el('li', { 'class': 'fna-muted', text: 'Add Subhead (Heading 2) and Small subhead (Heading 3) lines; they appear here.' }));
		Array.prototype.forEach.call(heads, function (h, i) {
			ol.appendChild(el('li', { 'class': 'is-' + h.tagName.toLowerCase() }, [el('button', { type: 'button', text: h.textContent.trim() || '(empty heading)', on: { click: function () { var ed = editor(); if (!ed) return; var node = ed.getBody().querySelectorAll('h2,h3')[i]; if (node) { ed.selection.select(node); ed.selection.collapse(true); node.scrollIntoView({ behavior: 'smooth', block: 'center' }); ed.focus(); } } } })]));
		});
		checklist(words, doc, heads.length);
		previews();
	}

	/* ---------------- Readiness checklist ---------------- */
	var lastChecks = [];
	function checklist(words, doc, heads) {
		var host = location.host, internal = Array.prototype.some.call(doc.querySelectorAll('a[href]'), function (a) { try { return new URL(a.href, location.href).host === host; } catch (e) { return false; } });
		var cats = $$('input[name="post_category[]"]:checked').length, img = +$('[data-fns-thumb]').value, alt = $('[data-fns-alt]').value.trim();
		var seoDesc = ($('#editorialos_seo_desc') || {}).value || '', tl = title.value.trim().length;
		lastChecks = [
			{ ok: tl >= 30 && tl <= 90, text: 'Headline of 30–90 characters', must: tl > 0, fix: 'title' },
			{ ok: stand.value.trim().length >= 60, text: 'A standfirst of a sentence or two', fix: 'stand' },
			{ ok: !!img, text: 'A featured image', fix: 'image' },
			{ ok: !img || !!alt, text: 'Alt text on the featured image', fix: 'alt' },
			{ ok: cats > 0, text: 'At least one desk', fix: 'organize' },
			{ ok: words >= 250, text: 'At least 250 words (' + words + ' now)' },
			{ ok: words < 600 || heads > 0, text: 'Subheads in a story over 600 words' },
			{ ok: internal, text: 'A link to related coverage on this site', fix: 'related' },
			{ ok: seoDesc.trim().length >= 70 || stand.value.trim().length >= 70, text: 'A search description (or a long enough standfirst)', fix: 'seo' }
		];
		var done = lastChecks.filter(function (c) { return c.ok; }).length, pct = Math.round(done / lastChecks.length * 100);
		$('[data-fns-score]').textContent = pct + '%';
		$('[data-fns-score]').className = 'fns-score ' + (pct >= 80 ? 'is-ok' : pct >= 50 ? 'is-warn' : 'is-bad');
		$('[data-fns-ringtext]').textContent = pct + '%';
		$('[data-fns-ringfg]').setAttribute('stroke-dasharray', pct + ' 100');
		$('[data-fns-ring]').className = 'fns-ring ' + (pct >= 80 ? 'is-ok' : pct >= 50 ? 'is-warn' : 'is-bad');
		var ul = $('[data-fns-checks]'); ul.innerHTML = '';
		lastChecks.forEach(function (c) {
			ul.appendChild(el('li', { 'class': c.ok ? 'is-ok' : 'is-todo' }, [el('span', { 'class': 'dashicons dashicons-' + (c.ok ? 'yes-alt' : 'marker'), 'aria-hidden': 'true' }), el('span', { text: c.text }), !c.ok && c.fix ? el('button', { type: 'button', 'class': 'fna-link', text: 'Fix', on: { click: function () { fix(c.fix); } } }) : null]));
		});
	}
	function fix(what) {
		if (what === 'title') title.focus();
		else if (what === 'stand') stand.focus();
		else if (what === 'image') $('[data-fns-drop]').focus();
		else if (what === 'alt') $('[data-fns-alt]').focus();
		else if (what === 'related') openDlg('related');
		else inspector(what);
	}

	/* ---------------- Left rail tabs and inspector tabs ---------------- */
	$$('[data-fns-tab]').forEach(function (t) {
		t.addEventListener('click', function () {
			$$('[data-fns-tab]').forEach(function (x) { x.setAttribute('aria-selected', x === t ? 'true' : 'false'); });
			$$('[data-fns-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-fns-pane') !== t.getAttribute('data-fns-tab'); });
		});
	});
	function inspector(k) {
		$$('[data-fns-itab]').forEach(function (x) { x.setAttribute('aria-selected', x.getAttribute('data-fns-itab') === k ? 'true' : 'false'); });
		$$('[data-fns-ipane]').forEach(function (p) { p.hidden = p.getAttribute('data-fns-ipane') !== k; });
		try { sessionStorage.setItem('fns-itab', k); } catch (e) {}
	}
	$$('[data-fns-itab]').forEach(function (t) { t.addEventListener('click', function () { inspector(t.getAttribute('data-fns-itab')); }); });
	try { var it = sessionStorage.getItem('fns-itab'); if (it && $('[data-fns-ipane="' + it + '"]')) inspector(it); } catch (e) {}

	/* ---------------- Featured image: drop, upload, library, alt & caption ---------------- */
	var hero = $('[data-fns-hero]'), thumbIn = $('[data-fns-thumb]'), busy = $('.fns-hero__busy', hero);
	var setImage = function (id, url) {
		thumbIn.value = id || 0;
		$$('img', drop).forEach(function (i) { i.remove(); });
		if (id && url) drop.insertBefore(el('img', { src: url, alt: '' }), drop.firstChild);
		hero.classList.toggle('has-img', !!id);
		touch();
	};
	var upload = function (file) {
		if (!file || !/^image\//.test(file.type)) { toast('error', 'That is not an image.'); return; }
		var fd = new FormData(); fd.append('file', file, file.name);
		busy.hidden = false;
		api('wp/v2/media', { method: 'POST', body: fd })
			.then(function (m) { setImage(m.id, (m.media_details && m.media_details.sizes && m.media_details.sizes.large ? m.media_details.sizes.large.source_url : m.source_url)); toast('success', 'Image uploaded. Add a caption and alt text below it.'); $('[data-fns-alt]').focus(); })
			.catch(function (e) { toast('error', 'Upload failed: ' + e.message); })
			.then(function () { busy.hidden = true; });
	};
	['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
	['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
	drop.addEventListener('drop', function (e) { if (e.dataTransfer.files[0]) upload(e.dataTransfer.files[0]); });
	$('[data-fns-file]').addEventListener('change', function (e) { if (e.target.files[0]) upload(e.target.files[0]); });
	var frame;
	var pick = function () {
		if (!window.wp || !wp.media) return;
		frame = frame || wp.media({ title: 'Featured image', library: { type: 'image' }, multiple: false, button: { text: 'Use this image' } });
		frame.off('select').on('select', function () {
			var a = frame.state().get('selection').first().toJSON();
			setImage(a.id, a.sizes && a.sizes.large ? a.sizes.large.url : a.url);
			$('[data-fns-alt]').value = a.alt || ''; $('[data-fns-caption]').value = a.caption || '';
		});
		frame.open();
	};
	$$('[data-fns-pick]').forEach(function (b) { b.addEventListener('click', function (e) { e.stopPropagation(); pick(); }); });
	drop.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); } });
	$('[data-fns-unset]').addEventListener('click', function (e) { e.stopPropagation(); setImage(0); });
	['[data-fns-alt]', '[data-fns-caption]'].forEach(function (sel) {
		$(sel).addEventListener('change', function () {
			var id = +thumbIn.value; if (!id) return;
			api('wp/v2/media/' + id, { method: 'POST', json: { alt_text: $('[data-fns-alt]').value, caption: $('[data-fns-caption]').value } })
				.then(function () { toast('success', 'Image details saved to the media library.'); }).catch(function (e) { toast('error', 'Could not save the image details: ' + e.message); });
		});
	});

	/* ---------------- Inserts ---------------- */
	var dialogs = {};
	$$('[data-fns-dlg]').forEach(function (d) { dialogs[d.getAttribute('data-fns-dlg')] = d; $$('[data-fns-close]', d).forEach(function (b) { b.addEventListener('click', function () { d.close(); }); }); });
	function openDlg(k) { var d = dialogs[k]; if (d && d.showModal) { d.showModal(); var f = $('input', d); if (f) f.focus(); } }
	var selText = function () { var ed = editor(); return ed ? ed.selection.getContent({ format: 'text' }) : ''; };
	var inserts = {
		pull: function () { var t = selText() || 'Type the quote here'; insertHtml('<blockquote class="fn-pullquote"><p>' + esc(t) + '</p><cite>Name, role</cite></blockquote><p></p>'); },
		facts: function () { insertHtml('<div class="fn-factbox"><h4>Key facts</h4><ul><li>First fact</li><li>Second fact</li><li>Third fact</li></ul></div><p></p>'); },
		note: function () { insertHtml('<p class="fn-editors-note"><strong>Editor’s note:</strong> ' + esc(selText() || 'Write the note here.') + '</p>'); },
		divider: function () { insertHtml('<hr class="fn-divider"><p></p>'); },
		related: function () { openDlg('related'); },
		embed: function () { openDlg('embed'); },
		snippet: function () { openDlg('snippets'); loadSnippets(''); },
		savesnippet: function () {
			var ed = editor(), sel = ed ? ed.selection.getContent() : '';
			var has = sel && sel.replace(/<[^>]*>/g, '').trim();
			snipHtml = has ? sel : bodyHtml();
			$('[data-fns-snipsrc]').textContent = has ? 'The selected text will be saved.' : 'Nothing is selected, so the whole story text will be saved.';
			$('[data-fns-snipname]').value = '';
			openDlg('savesnippet');
		}
	};
	/* Snippets (reusable article blocks): REST editorialos/v1/snippets */
	var snipHtml = '', snipPick = null, snipT;
	var snipList = $('[data-fns-sniplist]'), snipPrev = $('[data-fns-snipprev]'), snipGo = $('[data-fns-snipgo]');
	function loadSnippets(q) {
		if (!snipList) return;
		snipPick = null; snipGo.disabled = true; snipPrev.hidden = true;
		api('editorialos/v1/snippets' + (q ? '?q=' + encodeURIComponent(q) : '')).then(function (rows) {
			snipList.innerHTML = '';
			if (!rows.length) { snipList.appendChild(el('li', { 'class': 'fna-muted', text: q ? 'No snippet matches.' : 'No snippets yet. Select part of a story and choose “Save as snippet”.' })); return; }
			rows.forEach(function (r) {
				var pickBtn = el('button', { type: 'button' }, [el('span', {}, [el('strong', { text: r.title }), el('small', { text: [r.mine ? 'Yours' : r.author, r.shared ? 'shared' : 'private', r.date].filter(Boolean).join(' · ') })])]);
				pickBtn.addEventListener('click', function () {
					snipPick = r; snipGo.disabled = false;
					$$('button.is-picked', snipList).forEach(function (b) { b.classList.remove('is-picked'); });
					pickBtn.classList.add('is-picked');
					snipPrev.innerHTML = r.html; // filtered by the server when it was saved
					snipPrev.hidden = false;
				});
				var kids = [pickBtn];
				if (r.mine) {
					kids.push(el('button', { type: 'button', 'class': 'fna-link', text: 'Remove', on: { click: function (e) {
						e.stopPropagation();
						if (!window.confirm('Remove the snippet “' + r.title + '”?')) return;
						api('editorialos/v1/snippets/' + r.id, { method: 'DELETE' })
							.then(function () { toast('success', 'Snippet removed.'); loadSnippets(($('[data-fns-snipq]') || {}).value || ''); })
							.catch(function (er) { toast('error', er.message); });
					} } }));
				}
				snipList.appendChild(el('li', {}, kids));
			});
		}).catch(function (e) { snipList.innerHTML = ''; snipList.appendChild(el('li', { 'class': 'fna-muted', text: 'Could not load snippets: ' + e.message })); });
	}
	if (snipList) {
		$('[data-fns-snipq]').addEventListener('input', function () { var v = this.value.trim(); clearTimeout(snipT); snipT = setTimeout(function () { loadSnippets(v); }, 220); });
		snipGo.addEventListener('click', function () { if (!snipPick) return; insertHtml(snipPick.html + '<p></p>'); dialogs.snippets.close(); touch(); });
		$('[data-fns-snipsave]').addEventListener('click', function () {
			var name = $('[data-fns-snipname]').value.trim(), btn = this;
			if (!name) { toast('error', 'Give the snippet a name.'); $('[data-fns-snipname]').focus(); return; }
			btn.disabled = true;
			api('editorialos/v1/snippets', { method: 'POST', json: { title: name, html: snipHtml, shared: $('[data-fns-snipshare]').checked } })
				.then(function () { toast('success', 'Snippet “' + name + '” saved. Insert it with the Snippet button.'); dialogs.savesnippet.close(); })
				.catch(function (e) { toast('error', e.message); })
				.then(function () { btn.disabled = false; });
		});
	}

	$$('[data-fns-ins]').forEach(function (b) { b.addEventListener('click', function () { inserts[b.getAttribute('data-fns-ins')](); }); });
	var relQ = $('[data-fns-relq]'), relRes = $('[data-fns-relres]'), rq;
	relQ.addEventListener('input', function () {
		clearTimeout(rq);
		var q = relQ.value.trim(); if (q.length < 2) { relRes.innerHTML = ''; return; }
		rq = setTimeout(function () {
			api('editorialos/v1/suggest?q=' + encodeURIComponent(q)).then(function (d) {
				relRes.innerHTML = '';
				if (!d.stories.length) relRes.appendChild(el('li', { 'class': 'fna-muted', text: 'No published story matches.' }));
				d.stories.forEach(function (s) {
					relRes.appendChild(el('li', {}, [el('button', { type: 'button', on: { click: function () { insertHtml('<p class="fn-related"><span>Read more</span> <a href="' + esc(s.url) + '">' + esc(s.title) + '</a></p>'); dialogs.related.close(); touch(); } } }, [s.thumb ? el('img', { src: s.thumb, alt: '' }) : null, el('span', {}, [el('strong', { text: s.title }), el('small', { text: [s.kicker, s.date].filter(Boolean).join(' · ') })])])]));
				});
			}).catch(function () {});
		}, 220);
	});
	$('[data-fns-embedgo]').addEventListener('click', function () {
		var u = $('[data-fns-embedurl]').value.trim();
		if (!/^https?:\/\//.test(u)) { toast('error', 'Paste a full link starting with https://'); return; }
		insertHtml('<p>' + esc(u) + '</p><p></p>'); dialogs.embed.close(); $('[data-fns-embedurl]').value = '';
	});

	/* ---------------- Tags as chips ---------------- */
	var tagBox = $('[data-fns-tags]');
	if (tagBox) {
		var tagVal = $('[data-fns-tagsval]', tagBox), tagList = $('[data-fns-taglist]', tagBox), tagIn = $('[data-fns-taginput]', tagBox);
		var tags = tagVal.value.split(',').map(function (t) { return t.trim(); }).filter(Boolean);
		var drawTags = function () {
			tagList.innerHTML = '';
			tags.forEach(function (t, i) { tagList.appendChild(el('span', { 'class': 'fns-tag' }, [t, el('button', { type: 'button', 'aria-label': 'Remove tag ' + t, text: '×', on: { click: function () { tags.splice(i, 1); drawTags(); touch(); } } })])); });
			tagVal.value = tags.join(', ');
		};
		tagIn.addEventListener('keydown', function (e) {
			if ((e.key === 'Enter' || e.key === ',') && tagIn.value.trim()) { e.preventDefault(); tagIn.value.split(',').forEach(function (t) { t = t.trim(); if (t && tags.indexOf(t) < 0) tags.push(t); }); tagIn.value = ''; drawTags(); touch(); }
			else if (e.key === 'Backspace' && !tagIn.value && tags.length) { tags.pop(); drawTags(); touch(); }
		});
		drawTags();
	}
	$$('[data-fnc-filter]').forEach(function (inp) {
		var box = inp.nextElementSibling;
		inp.addEventListener('input', function () { var q = inp.value.toLowerCase(); $$('label', box).forEach(function (l) { l.hidden = q && l.textContent.toLowerCase().indexOf(q) < 0; }); });
	});

	/* ---------------- Co-authors ---------------- */
	var people = $('[data-fns-people]');
	if (people) {
		var plist = $('[data-fns-peoplelist]', people), add = $('[data-fns-addperson]', people);
		var bindX = function (chip) { $('button', chip).addEventListener('click', function () { chip.remove(); touch(); bylineNames(); }); };
		$$('.fns-person', plist).forEach(bindX);
		add.addEventListener('change', function () {
			var v = add.value, o = add.options[add.selectedIndex];
			add.value = '';
			if (!v || $('input[value="' + v + '"]', plist)) return;
			if (authorSel && authorSel.value === v) { toast('info', 'That person already has the main byline.'); return; }
			var chip = el('span', { 'class': 'fns-person' }, [el('img', { src: o.getAttribute('data-avatar'), alt: '', width: 20, height: 20 }), o.text, el('input', { type: 'hidden', name: 'coauthors[]', value: v }), el('button', { type: 'button', 'aria-label': 'Remove ' + o.text, text: '×' })]);
			plist.appendChild(chip); bindX(chip); touch(); bylineNames();
		});
	}
	function bylineNames() {
		var names = [authorSel ? authorSel.options[authorSel.selectedIndex].text : $('[data-fns-byline]').textContent.split(',')[0]].concat($$('.fns-person', people || document).map(function (c) { return c.textContent.replace('×', '').trim(); }));
		$('[data-fns-byline]').textContent = names.length > 1 ? names.slice(0, -1).join(', ') + ' and ' + names[names.length - 1] : names[0];
	}

	/* ---------------- Search and social previews ---------------- */
	function previews() {
		var host = location.host, seoT = ($('#editorialos_seo_title') || {}).value || '', seoD = ($('#editorialos_seo_desc') || {}).value || '';
		var socT = ($('#editorialos_social_title') || {}).value || '', t = title.value.trim() || 'Your headline', d = stand.value.trim();
		var serp = $('[data-fns-serp]');
		$('.fns-serp__url', serp).textContent = host + ' › ' + (cfg.live ? 'story' : 'draft');
		$('.fns-serp__title', serp).textContent = (seoT || t).slice(0, 70) + ((seoT || t).length > 70 ? '…' : '');
		$('.fns-serp__desc', serp).textContent = (seoD || d || 'Add a search description or standfirst.').slice(0, 160);
		var soc = $('[data-fns-social]'), img = $('img', drop);
		$('.fns-social__img', soc).style.backgroundImage = img ? 'url("' + img.src + '")' : '';
		$('.fns-social__host', soc).textContent = host.toUpperCase();
		$('.fns-social__title', soc).textContent = socT || t;
		$('.fns-social__desc', soc).textContent = (seoD || d).slice(0, 120);
	}

	/* ---------------- Views: write / device previews ---------------- */
	var paper = $('[data-fns-paper]'), pv = $('[data-fns-preview]'), dev = $('[data-fns-device]'), frameEl = $('[data-fns-frame]');
	var view = function (v) {
		$$('[data-fns-view]').forEach(function (b) { b.classList.toggle('is-on', b.getAttribute('data-fns-view') === v); });
		if (v === 'write') { pv.hidden = true; paper.hidden = false; return; }
		var go = function () { paper.hidden = true; pv.hidden = false; dev.className = 'fns-device fns-device--' + v; frameEl.src = cfg.preview + (cfg.preview.indexOf('?') < 0 ? '?' : '&') + 'fns=' + Date.now(); };
		if (dirty) autosave().then(go); else go();
	};
	$$('[data-fns-view]').forEach(function (b) { b.addEventListener('click', function () { view(b.getAttribute('data-fns-view')); }); });

	/* ---------------- Focus mode and rail ---------------- */
	var app = document.getElementById('fna');
	// More room to write: fold the WordPress menu to icons on this screen only (not saved as the user's setting).
	if (window.innerWidth > 960) document.body.classList.add('folded');
	var toggle = function (what) {
		if (what === 'focus') { form.classList.toggle('is-focus'); document.body.classList.toggle('fns-focus', form.classList.contains('is-focus')); }
		if (what === 'rail') { if (window.innerWidth <= 1200) form.classList.toggle('show-rail'); else form.classList.toggle('no-rail'); }
	};
	$$('[data-fns-toggle]').forEach(function (b) { b.addEventListener('click', function () { toggle(b.getAttribute('data-fns-toggle')); b.classList.toggle('is-on'); }); });
	$('[data-fns-help]').addEventListener('click', function () { openDlg('help'); });

	/* ---------------- Publishing: menu, schedule shortcuts, checks ---------------- */
	var menuBtn = $('[data-fns-menu]'), menu = menuBtn ? menuBtn.parentNode.querySelector('.fns-menu') : null;
	if (menuBtn) {
		menuBtn.addEventListener('click', function (e) { e.stopPropagation(); menu.hidden = !menu.hidden; menuBtn.setAttribute('aria-expanded', menu.hidden ? 'false' : 'true'); });
		document.addEventListener('click', function () { menu.hidden = true; menuBtn.setAttribute('aria-expanded', 'false'); });
	}
	var dateIn = $('[data-fns-date]'), pubDlg = dialogs.publish;
	var pad = function (n) { return ('0' + n).slice(-2); };
	var local = function (d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes()); };
	$$('[data-fns-quick] button').forEach(function (b) {
		b.addEventListener('click', function () {
			if (!dateIn) return;
			if (b.hasAttribute('data-clear')) dateIn.value = '';
			else if (b.getAttribute('data-in')) dateIn.value = local(new Date(Date.now() + b.getAttribute('data-in') * 60000));
			else { var t = b.getAttribute('data-at').split(':'), d = new Date(); d.setDate(d.getDate() + 1); d.setHours(+t[0], +t[1], 0, 0); dateIn.value = local(d); }
			touch(); toast('info', dateIn.value ? 'Publishing time set — click Publish to schedule.' : 'Publishes immediately.');
		});
	});
	var openPublish = function (schedule) {
		if (!pubDlg) return;
		refresh();
		var todo = lastChecks.filter(function (c) { return !c.ok; });
		var box = $('[data-fns-pubcheck]', pubDlg); box.innerHTML = '';
		if (!title.value.trim()) { toast('error', 'Write a headline first.'); title.focus(); return; }
		box.appendChild(todo.length ? el('div', {}, [el('p', { text: 'Before it goes out, ' + todo.length + ' thing' + (todo.length > 1 ? 's are' : ' is') + ' still missing:' }), el('ul', { 'class': 'fns-checks' }, todo.map(function (c) { return el('li', { 'class': 'is-todo' }, [el('span', { 'class': 'dashicons dashicons-marker', 'aria-hidden': 'true' }), el('span', { text: c.text })]); }))]) : el('p', { 'class': 'fns-allgood', text: 'Everything on the checklist is done.' }));
		var when = $('[data-fns-pubwhen]', pubDlg), pd = $('[data-fns-pubdate]', pubDlg), go = $('[data-fns-confirm]', pubDlg);
		when.hidden = !schedule;
		pd.value = dateIn ? dateIn.value : '';
		if (schedule && !pd.value) { var d = new Date(Date.now() + 3600000); d.setMinutes(0); pd.value = local(d); }
		var label = function () { var future = pd.value && new Date(pd.value) > new Date(); go.textContent = (todo.length ? (future ? 'Schedule anyway' : 'Publish anyway') : (future ? 'Schedule' : 'Publish now')); $('[data-fns-pubtitle]', pubDlg).textContent = future ? 'Schedule this story?' : 'Publish this story?'; };
		pd.oninput = function () { if (dateIn) dateIn.value = pd.value; label(); };
		if (dateIn && schedule) dateIn.value = pd.value;
		label();
		pubDlg.showModal();
	};
	$$('[data-fns-publish]').forEach(function (b) { b.addEventListener('click', function () { openPublish(false); }); });
	$$('[data-fns-schedule]').forEach(function (b) { b.addEventListener('click', function () { openPublish(true); }); });

	form.addEventListener('submit', function (e) {
		sync();
		if (window.tinymce) tinymce.triggerSave();
		var intent = e.submitter && e.submitter.value;
		if ((intent === 'publish' || intent === 'pending' || intent === 'update') && !title.value.trim()) { e.preventDefault(); toast('error', 'Write a headline first.'); title.focus(); return; }
		submitting = true;
		clearTimeout(timer);
		try { localStorage.removeItem(bkey); } catch (er) {}
		setSave('saving', intent === 'publish' ? 'Publishing…' : 'Saving…');
	});

	/* ---------------- Keyboard ---------------- */
	document.addEventListener('keydown', function (e) {
		var mod = e.ctrlKey || e.metaKey, k = e.key.toLowerCase();
		var typing = /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName) || e.target.isContentEditable;
		if (mod && k === 's') { e.preventDefault(); var b = $('[data-fns-draft]') || $('button[value="update"]'); if (b) form.requestSubmit(b); else autosave(); }
		else if (mod && k === 'enter') { e.preventDefault(); var p = $('[data-fns-primary]'); if (p) p.click(); }
		else if (mod && e.shiftKey && k === 'p') { e.preventDefault(); view('desktop'); }
		else if (mod && e.shiftKey && k === 'o') { e.preventDefault(); toggle('rail'); }
		else if (mod && k === '.') { e.preventDefault(); toggle('focus'); }
		else if (e.key === 'Escape' && !pv.hidden) view('write');
		else if (e.key === '?' && !typing) { e.preventDefault(); openDlg('help'); }
	});
	// TinyMCE swallows keys inside its iframe: pass the studio shortcuts through.
	var passKeys = function () { var ed = editor(); if (!ed) return; ed.on('keydown', function (e) { var mod = e.ctrlKey || e.metaKey, k = (e.key || '').toLowerCase(); if (mod && (k === 's' || k === 'enter' || k === '.' || (e.shiftKey && (k === 'p' || k === 'o')))) { e.preventDefault(); document.dispatchEvent(new KeyboardEvent('keydown', { key: e.key, ctrlKey: e.ctrlKey, metaKey: e.metaKey, shiftKey: e.shiftKey })); } }); };
	var pk = setInterval(function () { if (editor()) { passKeys(); clearInterval(pk); } }, 300);
	setTimeout(function () { clearInterval(pk); }, 15000);

	$$('input[name="post_category[]"]').forEach(function (c) { c.addEventListener('change', refresh); });
	if (authorSel) authorSel.addEventListener('change', bylineNames);
	sync();
	refresh();
	if (!title.value.trim()) title.focus();
})();
