(function () {
	'use strict';
	var B = window.BKC; if (!B) return;
	var boot = B.boot || {};
	var bookId = parseInt(boot.bookId, 10) || 0;
	if (!bookId) return;

	var $ = function (id) { return document.getElementById(id); };
	function t(s) { return B.t(s); }
	function toast(kind, msg) { if (window.BKCToasts && window.BKCToasts[kind]) window.BKCToasts[kind](msg); }
	var state = { book: null, annotations: [], pendingDelete: null, progress: null };

	function setStatus(msg) { var n = $('bkc-book-status'); if (n) n.textContent = msg || ''; }
	function apiBase() { return '/api/v1/books/' + bookId; }
	function appUrl(path) { return OC.generateUrl('/apps/bookcheck' + path); }
	function streamUrl() { return appUrl(apiBase() + '/stream'); }

	function fmtDate(ts) {
		try { return new Date(ts * 1000).toLocaleString(document.documentElement.lang || undefined, { dateStyle: 'medium', timeStyle: 'short' }); }
		catch (e) { return new Date(ts * 1000).toLocaleString(); }
	}

	async function load() {
		B.show('bkc-book-loading', true);
		B.show('bkc-book-error', false);
		try {
			var data = await B.api(apiBase());
			var book = data.book;
			state.book = book;
			$('bkc-book-title').textContent = book.title || t('Untitled');
			$('bkc-book-authors').textContent = (book.authors || []).join(', ');
			$('bkc-book-authors').hidden = !(book.authors || []).length;
			$('bkc-book-read').href = OC.generateUrl('/apps/bookcheck/read/' + book.id);
			$('bkc-book-download').href = streamUrl();
			$('bkc-book-download').setAttribute('download', '');
			var cover = $('bkc-book-cover');
			cover.src = appUrl(apiBase() + '/cover');
			cover.onerror = function () {
				var wrap = cover.closest('.bkc-book-hero__cover');
				if (wrap) { wrap.hidden = true; } else { cover.hidden = true; }
			};
			var badges = $('bkc-book-badges');
			badges.innerHTML = '';
			if (book.format) badges.appendChild(B.badge(String(book.format).toUpperCase(), 'neutral'));
			badges.appendChild(B.statusBadge(book.status));
			var meta = $('bkc-book-meta');
			meta.innerHTML = '';
			if (book.size) meta.appendChild(B.el('div', { className: 'bkc-dl__row' }, [B.el('dt', { text: t('Size') }), B.el('dd', { text: humanSize(book.size) })]));
			if (book.mime) meta.appendChild(B.el('div', { className: 'bkc-dl__row' }, [B.el('dt', { text: t('Type') }), B.el('dd', { text: book.mime })]));
			if (book.series) meta.appendChild(B.el('div', { className: 'bkc-dl__row' }, [B.el('dt', { text: t('Series') }), B.el('dd', { text: book.series + (book.seriesIndex ? ' · ' + t('Volume') + ' ' + book.seriesIndex : '') })]));
			if (book.scanStatus) meta.appendChild(B.el('div', { className: 'bkc-dl__row' }, [B.el('dt', { text: t('Metadata') }), B.el('dd', { text: book.scanStatus })]));
			$('bkc-book-remove-cover').hidden = !book.customCover;
			B.show('bkc-book-detail', true);
			B.show('bkc-book-loading', false);
			await Promise.all([loadProgress(), loadAnnotations(), loadConversion()]);
		} catch (e) {
			B.show('bkc-book-loading', false);
			B.setText('bkc-book-error-message', e.message || t('The book may have been moved or you may no longer have access.'));
			B.show('bkc-book-error', true);
		}
	}

	function humanSize(bytes) {
		var n = Number(bytes) || 0;
		if (n >= 1073741824) return (n / 1073741824).toFixed(1) + ' GB';
		if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
		if (n >= 1024) return Math.round(n / 1024) + ' KB';
		return n + ' B';
	}

	async function loadProgress() {
		try {
			var data = await B.api(apiBase() + '/progress');
			var p = data.progress;
			state.progress = p;
			var line = $('bkc-book-progress');
			if (p && p.percent !== null && p.percent !== undefined) {
				line.textContent = t('Progress') + ': ' + Math.round(p.percent) + '%' + (p.status ? ' · ' + B.statusLabel(p.status) : '');
			} else {
				line.textContent = t('Not started yet.');
			}
			renderStatusSelect(p ? p.status : 'unread');
		} catch (e) { /* progress is optional */ }
	}

	function renderStatusSelect(current) {
		var select = $('bkc-book-status-select');
		if (!select) return;
		select.innerHTML = '';
		((B.boot && B.boot.readingStatuses) || []).forEach(function (status) {
			select.appendChild(B.el('option', { value: status, text: B.statusLabel(status), selected: status === current ? 'selected' : null }));
		});
		select.value = current;
	}

	$('bkc-book-status-select')?.addEventListener('change', async function (ev) {
		var select = ev.target;
		var next = select.value;
		var p = state.progress;
		var body = { status: next, client: 'web' };
		if (p) {
			body.locator = p.locator || {};
			body.percent = p.percent;
			body.baseVersion = p.version;
		}
		select.disabled = true;
		try {
			var data = await B.api(apiBase() + '/progress', { method: 'PUT', body: body });
			state.progress = data.progress;
			$('bkc-book-progress').textContent = data.progress.percent !== null && data.progress.percent !== undefined
				? t('Progress') + ': ' + Math.round(data.progress.percent) + '%' + ' · ' + B.statusLabel(data.progress.status)
				: B.statusLabel(data.progress.status);
			toast('success', t('Reading status saved.'));
		} catch (e) {
			renderStatusSelect(p ? p.status : 'unread');
			toast('error', e.status === 409 ? t('The reading state changed elsewhere. Reload the page to see the newest state.') : (e.message || t('Could not save.')));
		} finally {
			select.disabled = false;
		}
	});

	async function loadAnnotations() {
		var list = $('bkc-annotations-list');
		list.innerHTML = '';
		var data = await B.api(apiBase() + '/annotations');
		state.annotations = data.annotations || [];
		B.show('bkc-annotations-empty', state.annotations.length === 0);
		state.annotations.forEach(function (a) { list.appendChild(annotationRow(a)); });
	}

	function annotationRow(a) {
		var title = a.quote || a.note || t('Bookmark');
		var row = B.el('div', { className: 'bkc-list-item', role: 'listitem' }, [
			B.el('div', { className: 'bkc-row' }, [
				B.el('span', { className: 'bkc-badge bkc-badge--neutral', text: t(a.kind || 'highlight') }),
				B.el('span', { className: 'bkc-muted', text: fmtDate(a.createdAt) })
			]),
			B.el('p', { className: 'bkc-annotation-text', text: title }),
			a.note && a.quote ? B.el('p', { className: 'bkc-muted', text: a.note }) : null,
			B.el('div', { className: 'bkc-row' }, [
				B.el('button', {
					type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Delete'),
					onClick: function () { state.pendingDelete = a.id; $('bkc-delete-annotation-dialog').showModal(); }
				})
			])
		]);
		return row;
	}

	$('bkc-delete-annotation-confirm')?.addEventListener('click', async function () {
		var id = state.pendingDelete;
		$('bkc-delete-annotation-dialog').close();
		if (!id) return;
		try {
			await B.api('/api/v1/annotations/' + id, { method: 'DELETE' });
			toast('success', t('Note deleted.'));
			await loadAnnotations();
			// The row is gone; move focus to the surviving section heading.
			var heading = $('bkc-annotations-heading');
			if (heading) { heading.focus(); }
		} catch (e) { toast('error', e.message || t('Could not delete the note.')); }
		state.pendingDelete = null;
	});

	$('bkc-export-annotations')?.addEventListener('click', function () {
		var format = $('bkc-export-format').value;
		B.download(appUrl(apiBase() + '/annotations/export?format=' + encodeURIComponent(format)), 'annotations.' + format)
			.catch(function (e) { toast('error', e.message); });
	});

	/* ---------------- Collections ---------------- */

	$('bkc-book-add-collection')?.addEventListener('click', async function () {
		try {
			var data = await B.api('/api/v1/collections');
			var editable = (data.collections || []).filter(function (c) { return c.canEdit; });
			var select = $('bkc-collection-select');
			select.innerHTML = '';
			if (editable.length === 0) {
				select.appendChild(B.el('option', { value: '', text: t('No editable collections yet. Create one on the Collections page.') }));
			} else {
				editable.forEach(function (c) { select.appendChild(B.el('option', { value: String(c.id), text: c.name })); });
			}
			$('bkc-collection-dialog').showModal();
		} catch (e) { toast('error', e.message); }
	});

	$('bkc-collection-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var collectionId = $('bkc-collection-select').value;
		$('bkc-collection-dialog').close();
		if (!collectionId || !state.book) return;
		try {
			await B.api('/api/v1/collections/' + collectionId + '/items', { method: 'POST', body: { fileId: state.book.fileId } });
			toast('success', t('Added to collection.'));
		} catch (e) { toast('error', e.message || t('Could not add to collection.')); }
	});

	/* ---------------- Conversion ---------------- */

	async function loadConversion() {
		var card = $('bkc-conversion-card');
		if (!card) return;
		try {
			var data = await B.api('/api/v1/conversions/capability');
			var cap = data.capability || {};
			var targets = [];
			if (cap.builtinKepub) targets.push('kepub');
			(cap.targets || []).forEach(function (target) { if (targets.indexOf(target) === -1) targets.push(target); });
			if (!targets.length) { card.hidden = true; return; }
			card.hidden = false;
			var select = $('bkc-conversion-target');
			select.innerHTML = '';
			targets.forEach(function (target) { select.appendChild(B.el('option', { value: target, text: String(target).toUpperCase() })); });
			await loadConversionJobs();
		} catch (e) { card.hidden = true; }
	}

	async function loadConversionJobs() {
		var list = $('bkc-conversion-jobs');
		list.innerHTML = '';
		var data = await B.api(apiBase() + '/conversions');
		var statusLabels = { queued: t('Queued'), running: t('Running'), done: t('Done'), failed: t('Failed'), cancelled: t('Cancelled'), expired: t('Expired') };
		(data.jobs || []).forEach(function (job) {
			var row = B.el('div', { className: 'bkc-list-item', role: 'listitem' }, [
				B.el('div', { className: 'bkc-row' }, [
					B.badge(String(job.targetFormat || '').toUpperCase(), 'neutral'),
					B.badge(statusLabels[job.status] || t('Unknown'), job.status === 'done' ? 'success' : job.status === 'failed' ? 'danger' : job.status === 'running' ? 'info' : 'neutral'),
					job.errorCode ? B.el('span', { className: 'bkc-muted', text: B.errorText({ data: { error: job.errorCode } }) }) : null
				])
			]);
			if (job.status === 'done') {
				row.appendChild(B.el('div', { className: 'bkc-row' }, [
					B.el('button', {
						type: 'button', className: 'bkc-btn bkc-btn--secondary', text: t('Download'),
						onClick: function () {
							B.download(OC.generateUrl('/apps/bookcheck/api/v1/conversions/' + job.id + '/download'), 'converted-' + job.id)
								.catch(function (e) { toast('error', e.message); });
						}
					})
				]));
			}
			list.appendChild(row);
		});
	}

	$('bkc-conversion-start')?.addEventListener('click', async function () {
		var target = $('bkc-conversion-target').value;
		var status = $('bkc-conversion-status');
		if (!target) return;
		status.textContent = t('Starting conversion…');
		try {
			await B.api(apiBase() + '/conversions', { method: 'POST', body: { target: target, clientRequestId: 'web-' + Date.now() } });
			status.textContent = t('Conversion queued.');
			await loadConversionJobs();
		} catch (e) { status.textContent = e.message || t('Could not start the conversion.'); }
	});

	/* ---------------- Cover ---------------- */

	function refreshCover() {
		var cover = $('bkc-book-cover');
		var wrap = cover.closest('.bkc-book-hero__cover');
		if (wrap) wrap.hidden = false;
		cover.hidden = false;
		cover.src = appUrl(apiBase() + '/cover') + '?v=' + Date.now();
	}

	$('bkc-book-change-cover')?.addEventListener('click', async function () {
		if (!window.CheckFilesPicker) { toast('error', t('The file picker is not available. Reload the page and try again.')); return; }
		try {
			var picked = await window.CheckFilesPicker.pickFile({
				appId: 'bookcheck',
				title: t('Choose a cover image'),
				mimeTypes: ['image/jpeg', 'image/png', 'image/webp', 'image/gif']
			});
			if (!picked) return;
			await B.api(apiBase() + '/cover', { method: 'POST', body: { fileId: picked.fileId } });
			refreshCover();
			$('bkc-book-remove-cover').hidden = false;
			toast('success', t('Cover updated.'));
		} catch (e) { toast('error', e.message || t('Could not update the cover.')); }
	});

	$('bkc-book-remove-cover')?.addEventListener('click', async function () {
		try {
			await B.api(apiBase() + '/cover', { method: 'DELETE' });
			refreshCover();
			$('bkc-book-remove-cover').hidden = true;
			toast('success', t('Custom cover removed.'));
		} catch (e) { toast('error', e.message || t('Could not update the cover.')); }
	});

	/* ---------------- Edit / remove ---------------- */

	$('bkc-book-edit')?.addEventListener('click', function () {
		var book = state.book; if (!book) return;
		$('bkc-book-edit-title-input').value = book.title || '';
		$('bkc-book-edit-authors').value = (book.authors || []).join(', ');
		$('bkc-book-edit-error').textContent = '';
		$('bkc-book-edit-dialog').showModal();
	});

	$('bkc-book-edit-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var authors = $('bkc-book-edit-authors').value.split(',').map(function (a) { return a.trim(); }).filter(Boolean);
		try {
			var data = await B.api(apiBase(), { method: 'PUT', body: { title: $('bkc-book-edit-title-input').value.trim(), authors: authors } });
			state.book = data.book;
			$('bkc-book-title').textContent = data.book.title || t('Untitled');
			$('bkc-book-authors').textContent = (data.book.authors || []).join(', ');
			$('bkc-book-authors').hidden = !(data.book.authors || []).length;
			$('bkc-book-edit-dialog').close();
			toast('success', t('Details saved.'));
		} catch (e) { $('bkc-book-edit-error').textContent = e.message || t('Could not save.'); }
	});

	$('bkc-book-remove')?.addEventListener('click', function () { $('bkc-book-remove-dialog').showModal(); });
	$('bkc-book-remove-confirm')?.addEventListener('click', async function () {
		try {
			await B.api(apiBase(), { method: 'DELETE' });
			window.location.href = OC.generateUrl('/apps/bookcheck/');
		} catch (e) { toast('error', e.message); }
	});

	document.querySelectorAll('[data-bkc-close]').forEach(function (btn) {
		btn.addEventListener('click', function () { var d = btn.closest('dialog'); if (d && d.open) d.close(); });
	});

	load();
})();
