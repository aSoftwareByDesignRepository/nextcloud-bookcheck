(function () {
	'use strict';
	var B = window.BKC; if (!B) return;
	var boot = B.boot || {};
	var bookId = parseInt(boot.bookId, 10) || 0;
	if (!bookId) return;

	var $ = function (id) { return document.getElementById(id); };
	function t(s) { return B.t(s); }
	function toast(kind, msg) { if (window.BKCToasts && window.BKCToasts[kind]) window.BKCToasts[kind](msg); }
	var frame = $('bkc-reader-frame');
	var titleEl = $('bkc-reader-title');
	var statusEl = $('bkc-reader-status');
	var tocEl = $('bkc-reader-toc');
	var tocList = $('bkc-reader-toc-list');
	var tocToggle = $('bkc-reader-toc-toggle');
	var prevBtn = $('bkc-reader-prev');
	var nextBtn = $('bkc-reader-next');
	var conflictEl = $('bkc-reader-conflict');
	var epubControls = $('bkc-reader-epub-controls');
	var themeSelect = $('bkc-reader-theme');

	var prefs = readPrefs();
	var state = {
		mode: null, toc: [], href: null, chapter: null, progress: null, pendingConflict: null,
		comic: { pages: [], index: 0, objectUrls: [] }
	};

	function readPrefs() {
		var defaults = { theme: 'light', fontSize: 18 };
		try {
			var raw = window.localStorage.getItem('bkc-reader-prefs');
			return raw ? Object.assign(defaults, JSON.parse(raw)) : defaults;
		} catch (e) { return defaults; }
	}
	function savePrefs() {
		try { window.localStorage.setItem('bkc-reader-prefs', JSON.stringify(prefs)); } catch (e) {}
		// Server value is the source of truth (web + companion); local copy is instant paint only.
		B.api('/api/v1/preferences/reader', { method: 'PUT', body: prefs }).catch(function () {
			status(t('Your appearance change is kept on this device but could not be saved to your account.'));
		});
	}

	async function loadServerPrefs() {
		try {
			var data = await B.api('/api/v1/preferences/reader');
			if (data && data.preferences) { prefs = Object.assign(prefs, data.preferences); }
		} catch (e) { /* keep local prefs */ }
	}
	function status(msg) { if (statusEl) statusEl.textContent = msg || ''; }
	function streamUrl() { return OC.generateUrl('/apps/bookcheck/api/v1/books/' + bookId + '/stream'); }

	async function load() {
		status(t('Loading book…'));
		B.show('bkc-reader-error', false);
		B.show('bkc-reader-loading', true);
		try {
			var data = await B.api('/api/v1/books/' + bookId);
			var book = data.book;
			titleEl.textContent = book.title || t('Book');
			$('bkc-reader-back').href = OC.generateUrl('/apps/bookcheck/book/' + book.id);
			$('bkc-reader-download').href = streamUrl();
			$('bkc-reader-download').setAttribute('download', '');
			$('bkc-reader-fallback-download').href = streamUrl();
			$('bkc-reader-fallback-download').setAttribute('download', '');
			try {
				var p = await B.api('/api/v1/books/' + bookId + '/progress');
				state.progress = p.progress || null;
			} catch (e) { state.progress = null; }

			var format = (book.format || '').toLowerCase();
			state.format = format;
			// Format roster comes from the server (ReaderFormat::MODES).
			var modes = (B.boot && B.boot.readerFormats) || {};
			var mode = modes[format] || 'fallback';
			state.locatorKind = format === 'fb2' ? 'fb2' : (format === 'mobi' || format === 'azw') ? 'mobi' : 'epub';
			if (mode === 'reflowable') {
				state.mode = 'reflowable';
				await loadReflowable();
			} else if (mode === 'pdf') {
				state.mode = 'pdf';
				openPdf();
			} else if (mode === 'comic') {
				state.mode = 'comic';
				await loadComic();
			} else {
				state.mode = 'fallback';
				showReaderParts(false);
				B.show('bkc-reader-fallback', true);
				B.show('bkc-reader-loading', false);
				if (format === 'azw3') {
					B.setText('bkc-reader-fallback-text', t('AZW3/KF8 books are not supported by the web reader yet. Download the file and open it in your e-reader.'));
				} else if (format === 'cbr' || format === 'cb7') {
					B.setText('bkc-reader-fallback-text', t('Comic archives in RAR/7z format need an external decoder that is not available here. Download the file and open it in your comic reader.'));
				} else if (format === 'djvu') {
					B.setText('bkc-reader-fallback-text', t('The DjVu decoder is not available on this server. Download the file and open it in your e-reader.'));
				}
				status('');
			}
		} catch (e) {
			B.setText('bkc-reader-error-message', e.message || t('Could not open this book.'));
			B.show('bkc-reader-error', true);
			B.show('bkc-reader-loading', false);
			status('');
		}
	}

	function showReaderParts(on) {
		frame.hidden = !on;
		if (!on) { frame.srcdoc = ''; }
	}

	/* ---------------- Reflowable chapters (EPUB/KEPUB/FB2/MOBI/AZW) ---------------- */

	async function loadReflowable() {
		epubControls.hidden = false;
		var hint = $('bkc-reader-hint');
		if (hint) { hint.hidden = false; }
		await loadServerPrefs();
		themeSelect.value = prefs.theme;
		var toc = await B.api('/api/v1/books/' + bookId + '/reader/toc');
		state.toc = (toc.toc || []).filter(function (e) { return e.spineIndex >= 0; });
		renderToc();
		if (state.toc.length === 0) { throw new Error(t('This book has no readable chapters.')); }
		var start = state.toc[0].href;
		if (state.progress && state.progress.locator && state.progress.locator.href) {
			var saved = state.progress.locator.href;
			if (state.toc.some(function (e) { return e.href === saved; })) { start = saved; }
		}
		await loadChapter(start);
	}

	function renderToc() {
		tocList.innerHTML = '';
		state.toc.forEach(function (entry) {
			var li = document.createElement('li');
			li.className = 'bkc-reader-toc-item bkc-reader-toc-level-' + Math.min(3, entry.level || 0);
			var btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'bkc-reader-toc-link';
			btn.textContent = entry.label;
			btn.setAttribute('data-href', entry.href);
			btn.addEventListener('click', function () { toggleToc(false); loadChapter(entry.href); });
			li.appendChild(btn);
			tocList.appendChild(li);
		});
	}

	function toggleToc(force) {
		var on = typeof force === 'boolean' ? force : tocEl.hidden;
		tocEl.hidden = !on;
		tocToggle.setAttribute('aria-expanded', on ? 'true' : 'false');
	}

	async function loadChapter(href) {
		status(t('Loading chapter…'));
		B.show('bkc-reader-loading', true);
		var url = '/api/v1/books/' + bookId + '/reader/chapter?href=' + encodeURIComponent(href)
			+ '&theme=' + encodeURIComponent(prefs.theme) + '&fontSize=' + encodeURIComponent(prefs.fontSize)
			+ '&lineHeight=' + encodeURIComponent(prefs.lineHeight || 1.6)
			+ '&fontFamily=' + encodeURIComponent(prefs.fontFamily || 'serif')
			+ '&justify=' + (prefs.justify ? '1' : '0');
		var data = await B.api(url);
		var chapter = data.chapter;
		state.href = chapter.href;
		state.chapter = chapter;
		showReaderParts(true);
		frame.hidden = false;
		frame.srcdoc = chapter.html;
		B.show('bkc-reader-loading', false);
		prevBtn.disabled = !chapter.prevHref;
		nextBtn.disabled = !chapter.nextHref;
		var label = (state.toc.find(function (e) { return e.href === chapter.href; }) || {}).label;
		if (label) { titleEl.textContent = label; }
		tocList.querySelectorAll('button[data-href]').forEach(function (btn) {
			if (btn.getAttribute('data-href') === chapter.href) { btn.setAttribute('aria-current', 'location'); }
			else { btn.removeAttribute('aria-current'); }
		});
		status('');
		await saveProgress({ kind: state.locatorKind || 'epub', href: chapter.href, progression: chapter.progression }, Math.round((chapter.progression || 0) * 100));
	}

	/* ---------------- PDF ---------------- */

	function openPdf() {
		epubControls.hidden = true;
		frame.setAttribute('sandbox', 'allow-same-origin');
		frame.src = streamUrl();
		frame.hidden = false;
		B.show('bkc-reader-loading', false);
		status(t('PDF opened in the browser viewer. Page-level position is not tracked yet.'));
		saveProgress({ kind: 'pdf', page: (state.progress && state.progress.locator && state.progress.locator.page) || 1 }, state.progress ? state.progress.percent : null);
	}

	/* ---------------- Comic (CBZ) ---------------- */

	async function loadComic() {
		epubControls.hidden = true;
		B.show('bkc-comic', true);
		B.show('bkc-reader-loading', true);
		var data = await B.api('/api/v1/books/' + bookId + '/comic/pages');
		state.comic.pages = data.pages || [];
		$('bkc-comic-total').textContent = String(state.comic.pages.length);
		$('bkc-comic-page').max = String(state.comic.pages.length);
		if (state.comic.pages.length === 0) {
			B.show('bkc-comic', false);
			B.show('bkc-reader-fallback', true);
			B.setText('bkc-reader-fallback-title', t('No readable pages'));
			B.setText('bkc-reader-fallback-text', (state.format === 'cbr' || state.format === 'cb7')
				? t('This server cannot unpack RAR/7z comics, or the archive has no readable image pages. Download the file and open it in your comic reader.')
				: t('This comic has no image pages BookCheck can read. Download it and open it in your comic reader.'));
			B.show('bkc-reader-loading', false);
			return;
		}
		var savedPage = state.progress && state.progress.locator && state.progress.locator.page ? parseInt(state.progress.locator.page, 10) : 1;
		state.comic.index = Math.max(0, Math.min(state.comic.pages.length - 1, (savedPage || 1) - 1));
		await renderComicPage();
		B.show('bkc-reader-loading', false);
	}

	async function renderComicPage() {
		var pagesEl = $('bkc-comic-pages');
		state.comic.objectUrls.forEach(function (u) { URL.revokeObjectURL(u); });
		state.comic.objectUrls = [];
		pagesEl.innerHTML = '';
		pagesEl.className = 'bkc-comic-pages bkc-comic-fit-' + $('bkc-comic-fit').value + ($('bkc-comic-rtl').checked ? ' bkc-comic-rtl' : '');
		var indices = [state.comic.index];
		if ($('bkc-comic-spread').checked && state.comic.index + 1 < state.comic.pages.length) {
			indices.push(state.comic.index + 1);
		}
		for (var i = 0; i < indices.length; i++) {
			try {
				var blob = await fetchBlob(OC.generateUrl('/apps/bookcheck/api/v1/books/' + bookId + '/comic/page/' + indices[i]));
				var url = URL.createObjectURL(blob);
				state.comic.objectUrls.push(url);
				var img = document.createElement('img');
				img.className = 'bkc-comic-page';
				img.alt = t('Page') + ' ' + (indices[i] + 1);
				img.src = url;
				pagesEl.appendChild(img);
			} catch (e) { status(t('Could not load page') + ' ' + (indices[i] + 1) + '. ' + t('Try again.')); }
		}
		$('bkc-comic-page').value = String(state.comic.index + 1);
		status('');
		var percent = state.comic.pages.length > 1 ? Math.round(state.comic.index / (state.comic.pages.length - 1) * 100) : 100;
		await saveProgress({ kind: 'comic', page: state.comic.index + 1, progression: percent / 100 }, percent);
	}

	function comicStep(delta) {
		var next = state.comic.index + delta * ($('bkc-comic-spread').checked ? 2 : 1);
		next = Math.max(0, Math.min(state.comic.pages.length - 1, next));
		if (next === state.comic.index) { return; }
		state.comic.index = next;
		renderComicPage();
	}

	async function fetchBlob(url) {
		var res = await fetch(url, {
			headers: { 'OCS-APIRequest': 'true', 'requesttoken': (window.OC && OC.requestToken) || '' },
			credentials: 'same-origin'
		});
		if (!res.ok) { throw new Error(t('Could not load the page.')); }
		return await res.blob();
	}

	/* ---------------- Progress (CAS + explicit conflict) ---------------- */

	async function saveProgress(locator, percent, baseOverride) {
		var base = baseOverride;
		if (base === undefined) { base = state.progress ? state.progress.version : null; }
		var body = { locator: locator, percent: percent, status: 'reading', client: 'web' };
		if (base !== null && base !== undefined) { body.baseVersion = base; }
		try {
			var data = await B.api('/api/v1/books/' + bookId + '/progress', { method: 'PUT', body: body });
			state.progress = data.progress;
			conflictEl.hidden = true;
			state.pendingConflict = null;
		} catch (e) {
			if (e.status === 409 && e.data && e.data.conflict) {
				state.pendingConflict = e.data.conflict;
				conflictEl.hidden = false;
				status(t('Position not saved: a newer position exists on the server.'));
				return;
			}
			status(t('Could not save progress. Your place on this page is kept; try again.'));
		}
	}

	$('bkc-reader-use-server').addEventListener('click', function () {
		var server = state.pendingConflict && state.pendingConflict.server;
		if (!server) { return; }
		state.progress = server;
		conflictEl.hidden = true;
		var loc = server.locator || {};
		if (state.mode === 'reflowable' && loc.href) { loadChapter(loc.href); }
		if (state.mode === 'comic' && loc.page) { state.comic.index = Math.max(0, parseInt(loc.page, 10) - 1); renderComicPage(); }
	});
	$('bkc-reader-keep-device').addEventListener('click', function () {
		var server = state.pendingConflict && state.pendingConflict.server;
		if (!server) { return; }
		conflictEl.hidden = true;
		if (state.mode === 'reflowable' && state.chapter) { saveProgress({ kind: state.locatorKind || 'epub', href: state.chapter.href, progression: state.chapter.progression }, Math.round((state.chapter.progression || 0) * 100), server.version); }
		if (state.mode === 'comic') { saveProgress({ kind: 'comic', page: state.comic.index + 1 }, null, server.version); }
	});

	/* ---------------- Notes ---------------- */

	$('bkc-reader-add-note').addEventListener('click', function () {
		$('bkc-reader-note-form').reset();
		$('bkc-reader-note-error').textContent = '';
		$('bkc-reader-note-dialog').showModal();
	});

	$('bkc-reader-note-form').addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var quote = $('bkc-reader-note-quote').value.trim();
		var note = $('bkc-reader-note-text').value.trim();
		if (!quote && !note) { $('bkc-reader-note-error').textContent = t('Add a note or the selected text first.'); return; }
		var locator = { kind: state.mode === 'comic' ? 'comic' : state.mode === 'pdf' ? 'pdf' : (state.locatorKind || 'epub') };
		if (state.href) { locator.href = state.href; }
		if (state.mode === 'comic') { locator.page = state.comic.index + 1; }
		try {
			await B.api('/api/v1/books/' + bookId + '/annotations', { method: 'POST', body: {
				kind: quote ? 'highlight' : 'note',
				quote: quote || null,
				note: note || null,
				color: $('bkc-reader-note-color').value,
				locator: locator,
				source: 'web'
			} });
			$('bkc-reader-note-dialog').close();
			toast('success', t('Note saved.'));
		} catch (e) { $('bkc-reader-note-error').textContent = e.message || t('Could not save the note.'); }
	});

	/* ---------------- Wiring ---------------- */

	prevBtn.addEventListener('click', function () { if (state.chapter && state.chapter.prevHref) { loadChapter(state.chapter.prevHref); } });
	nextBtn.addEventListener('click', function () { if (state.chapter && state.chapter.nextHref) { loadChapter(state.chapter.nextHref); } });
	tocToggle.addEventListener('click', function () { toggleToc(); });
	$('bkc-reader-retry').addEventListener('click', load);
	$('bkc-reader-font-smaller').addEventListener('click', function () { prefs.fontSize = Math.max(14, prefs.fontSize - 1); savePrefs(); if (state.href) { loadChapter(state.href); } });
	$('bkc-reader-font-larger').addEventListener('click', function () { prefs.fontSize = Math.min(28, prefs.fontSize + 1); savePrefs(); if (state.href) { loadChapter(state.href); } });
	themeSelect.value = prefs.theme;
	themeSelect.addEventListener('change', function () { prefs.theme = themeSelect.value; savePrefs(); if (state.href) { loadChapter(state.href); } });

	$('bkc-comic-prev').addEventListener('click', function () { comicStep($('bkc-comic-rtl').checked ? 1 : -1); });
	$('bkc-comic-next').addEventListener('click', function () { comicStep($('bkc-comic-rtl').checked ? -1 : 1); });
	$('bkc-comic-page').addEventListener('change', function (ev) {
		var page = parseInt(ev.target.value, 10) || 1;
		state.comic.index = Math.max(0, Math.min(state.comic.pages.length - 1, page - 1));
		renderComicPage();
	});
	['bkc-comic-rtl', 'bkc-comic-spread', 'bkc-comic-fit'].forEach(function (id) {
		$(id).addEventListener('change', function () { if (state.mode === 'comic') { renderComicPage(); } });
	});

	document.querySelectorAll('[data-bkc-close]').forEach(function (btn) {
		btn.addEventListener('click', function () { var d = btn.closest('dialog'); if (d && d.open) d.close(); });
	});

	document.addEventListener('keydown', function (ev) {
		if (ev.target && (ev.target.tagName === 'INPUT' || ev.target.tagName === 'SELECT' || ev.target.tagName === 'TEXTAREA')) { return; }
		if (ev.key === 'Escape') { toggleToc(false); conflictEl.hidden = true; return; }
		if (state.mode === 'comic') {
			if (ev.key === 'ArrowRight' || ev.key === 'PageDown') { ev.preventDefault(); comicStep($('bkc-comic-rtl').checked ? -1 : 1); }
			if (ev.key === 'ArrowLeft' || ev.key === 'PageUp') { ev.preventDefault(); comicStep($('bkc-comic-rtl').checked ? 1 : -1); }
			return;
		}
		if (state.mode === 'reflowable') {
			if (ev.key === 'ArrowRight' || ev.key === 'PageDown') { if (state.chapter && state.chapter.nextHref) { ev.preventDefault(); loadChapter(state.chapter.nextHref); } }
			if (ev.key === 'ArrowLeft' || ev.key === 'PageUp') { if (state.chapter && state.chapter.prevHref) { ev.preventDefault(); loadChapter(state.chapter.prevHref); } }
			if (ev.key === 't' || ev.key === 'T') { toggleToc(); }
		}
	});

	load();
})();
