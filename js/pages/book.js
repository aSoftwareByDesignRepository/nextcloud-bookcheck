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
			renderBook(book);
			B.show('bkc-book-detail', true);
			B.show('bkc-book-loading', false);
			await Promise.all([loadProgress(), loadAnnotations(), loadConversion()]);
		} catch (e) {
			B.show('bkc-book-loading', false);
			B.setText('bkc-book-error-message', e.message || t('The book may have been moved or you may no longer have access.'));
			B.show('bkc-book-error', true);
		}
	}

	function languageName(code) {
		try {
			var names = new Intl.DisplayNames([document.documentElement.lang || 'en'], { type: 'language' });
			return names.of(code) || String(code).toUpperCase();
		} catch (e) { return String(code).toUpperCase(); }
	}

	function renderBook(book) {
		$('bkc-book-title').textContent = book.title || t('Untitled');
		var authors = book.authors || [];
		$('bkc-book-authors').textContent = authors.join(', ');
		$('bkc-book-authors').hidden = authors.length === 0;

		var series = $('bkc-book-series');
		if (book.series) {
			series.hidden = false;
			series.textContent = book.series + (book.seriesIndex !== null && book.seriesIndex !== undefined ? ' · ' + t('Volume') + ' ' + book.seriesIndex : '');
		} else {
			series.hidden = true;
		}

		$('bkc-book-read').href = OC.generateUrl('/apps/bookcheck/read/' + book.id);
		$('bkc-book-download').href = streamUrl();
		$('bkc-book-download').setAttribute('download', '');
		$('bkc-book-open-files').href = OC.generateUrl('/f/' + book.fileId);

		var cover = $('bkc-book-cover');
		var fallback = $('bkc-book-cover-fallback');
		cover.hidden = false;
		fallback.hidden = true;
		cover.onerror = function () { cover.hidden = true; fallback.hidden = false; };
		cover.onload = function () {
			if (cover.naturalWidth < 16 || cover.naturalHeight < 16) { cover.onerror(); return; }
			fallback.hidden = true;
		};
		cover.src = appUrl(apiBase() + '/cover');

		var badges = $('bkc-book-badges');
		badges.innerHTML = '';
		if (book.format) badges.appendChild(B.badge(String(book.format).toUpperCase(), 'neutral'));
		if (book.language) badges.appendChild(B.badge(languageName(book.language), 'neutral'));
		if (book.publishedAt) badges.appendChild(B.badge(String(book.publishedAt), 'neutral'));
		if (book.pageCount) badges.appendChild(B.badge(B.plural('%n page', '%n pages', book.pageCount), 'neutral'));

		$('bkc-book-remove-cover').hidden = !book.customCover;

		var description = String(book.description || '').trim().replace(/\n{3,}/g, '\n\n');
		$('bkc-book-about-card').hidden = description === '';
		if (description !== '') {
			var descEl = $('bkc-book-description');
			var more = $('bkc-book-description-more');
			descEl.textContent = description;
			var long = description.length > 700;
			descEl.classList.toggle('is-clamped', long);
			more.hidden = !long;
			more.textContent = t('Show more');
			more.onclick = function () {
				var clamped = descEl.classList.toggle('is-clamped');
				more.textContent = clamped ? t('Show more') : t('Show less');
			};
		}

		renderDetails(book);
	}

	function renderDetails(book) {
		var dl = $('bkc-book-meta');
		dl.innerHTML = '';
		function row(label, value) {
			if (value === null || value === undefined || value === '' || value === 0) { return; }
			dl.appendChild(B.el('div', { className: 'bkc-dl__row' }, [
				B.el('dt', { text: label }),
				B.el('dd', { text: String(value) })
			]));
		}
		row(t('Series'), book.series ? book.series + (book.seriesIndex !== null && book.seriesIndex !== undefined ? ' · ' + t('Volume') + ' ' + book.seriesIndex : '') : null);
		row(t('Publisher'), book.publisher);
		row(t('Published'), book.publishedAt);
		row(t('Language'), book.language ? languageName(book.language) : null);
		row(t('Pages'), book.pageCount);
		row(t('Type'), book.mime);
		row(t('Size'), book.size ? humanSize(book.size) : null);
		row(t('Added'), book.createdAt ? fmtDate(book.createdAt) : null);
		row(t('Last change'), book.updatedAt ? fmtDate(book.updatedAt) : null);
		row(t('Metadata'), book.scanStatus === 'ok' ? t('ok') : (book.scanError || book.scanStatus));

		var identifiers = book.identifiers || [];
		$('bkc-book-identifiers').hidden = identifiers.length === 0;
		var idList = $('bkc-book-identifiers-list');
		idList.innerHTML = '';
		identifiers.forEach(function (identifier) {
			idList.appendChild(B.el('span', { className: 'bkc-book-identifier' }, [
				B.el('strong', { text: String(identifier.type || 'id').toUpperCase() }),
				B.el('span', { text: identifier.value }),
				identifier.verified ? B.badge(t('verified'), 'success') : null
			]));
		});

		var formats = book.formats || [];
		$('bkc-book-formats').hidden = formats.length === 0;
		var formatList = $('bkc-book-formats-list');
		formatList.innerHTML = '';
		formats.forEach(function (entry) {
			formatList.appendChild(B.el('span', { className: 'bkc-book-format' }, [
				B.el('strong', { text: String(entry.format || '').toUpperCase() }),
				entry.isPrimary ? B.badge(t('primary'), 'info') : null,
				entry.role && entry.role !== 'primary' ? B.el('span', { className: 'bkc-muted', text: String(entry.role) }) : null
			]));
		});

		$('bkc-book-details-card').hidden = dl.children.length === 0 && identifiers.length === 0 && formats.length === 0;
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
			var bar = $('bkc-book-progress-bar');
			if (p && p.percent !== null && p.percent !== undefined) {
				line.textContent = t('Progress') + ': ' + Math.round(p.percent) + '%' + (p.status ? ' · ' + B.statusLabel(p.status) : '');
				if (bar) { bar.value = Math.max(0, Math.min(100, Number(p.percent))); }
			} else {
				line.textContent = t('Not started yet.');
				if (bar) { bar.value = 0; }
			}
			renderStatusSelect(p ? p.status : 'unread');
			if (p) {
				addReadingDate('started', t('Started reading'), p.startedAt);
				addReadingDate('finished', t('Finished'), p.finishedAt);
			}
		} catch (e) { /* progress is optional */ }
	}

	function addReadingDate(key, label, timestamp) {
		if (!timestamp) { return; }
		var dl = $('bkc-book-meta');
		if (!dl || dl.querySelector('[data-reading="' + key + '"]')) { return; }
		var row = B.el('div', { className: 'bkc-dl__row', 'data-reading': key }, [
			B.el('dt', { text: label }),
			B.el('dd', { text: fmtDate(timestamp) })
		]);
		dl.appendChild(row);
		$('bkc-book-details-card').hidden = false;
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
		var body = { status: next, client: 'web', manual: '1' };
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
			B.el('div', { className: 'bkc-media-row' }, [
				B.el('div', { className: 'bkc-media-row__main' }, [
					B.el('div', { className: 'bkc-row' }, [
						B.el('span', { className: 'bkc-badge bkc-badge--neutral', text: t(a.kind || 'highlight') }),
						B.el('span', { className: 'bkc-muted', text: fmtDate(a.createdAt) })
					]),
					B.el('p', { className: 'bkc-annotation-text', text: title }),
					a.note && a.quote ? B.el('p', { className: 'bkc-muted bkc-mt-0', text: a.note }) : null
				]),
				B.el('div', { className: 'bkc-media-row__actions' }, [
					B.el('button', {
						type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Delete'),
						onClick: function () { state.pendingDelete = a.id; $('bkc-delete-annotation-dialog').showModal(); }
					})
				])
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
			var row = B.el('div', { className: 'bkc-list-item bkc-conversion-job', role: 'listitem' }, [
				B.el('div', { className: 'bkc-row' }, [
					B.badge(String(job.targetFormat || '').toUpperCase(), 'neutral'),
					B.badge(statusLabels[job.status] || t('Unknown'), job.status === 'done' ? 'success' : job.status === 'failed' ? 'danger' : job.status === 'running' ? 'info' : 'neutral'),
					job.errorCode ? B.el('span', { className: 'bkc-muted', text: B.errorText({ data: { error: job.errorCode } }) }) : null
				])
			]);
			if (job.status === 'done') {
				row.appendChild(B.el('button', {
					type: 'button', className: 'bkc-btn bkc-btn--secondary', text: t('Download'),
					onClick: function () {
						B.download(OC.generateUrl('/apps/bookcheck/api/v1/conversions/' + job.id + '/download'), 'converted-' + job.id)
							.catch(function (e) { toast('error', e.message); });
					}
				}));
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

	/* ---------------- send by email ---------------- */

	var sendRecipients = [];
	function updateSendHint() {
		var select = $('bkc-send-email-recipient');
		var hint = $('bkc-send-email-hint');
		if (!select || !hint) return;
		var recipient = sendRecipients.filter(function (r) { return String(r.id) === select.value; })[0];
		hint.textContent = recipient && recipient.deviceType === 'kindle'
			? t('Kindle: the subject is set to “convert” and only EPUB or PDF can be sent. Add the sender address to your Amazon approved sender list.')
			: t('One attachment, up to 50 MB.');
	}
	$('bkc-book-send-email')?.addEventListener('click', async function () {
		var select = $('bkc-send-email-recipient');
		select.innerHTML = '';
		$('bkc-send-email-status').textContent = '';
		try { sendRecipients = (await B.api('/api/v1/email/recipients')).recipients || []; } catch (e) { sendRecipients = []; }
		var empty = sendRecipients.length === 0;
		B.show('bkc-send-email-empty', empty);
		$('bkc-send-email-submit').disabled = empty;
		sendRecipients.forEach(function (r) { select.appendChild(B.el('option', { value: String(r.id), text: r.name + ' <' + r.email + '>' })); });
		updateSendHint();
		$('bkc-send-email-dialog').showModal();
	});
	$('bkc-send-email-recipient')?.addEventListener('change', updateSendHint);
	$('bkc-send-email-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var status = $('bkc-send-email-status');
		status.textContent = t('Sending…');
		try {
			var data = await B.api('/api/v1/email/send', { method: 'POST', body: {
				bookId: state.book ? state.book.id : bookId,
				recipientId: parseInt($('bkc-send-email-recipient').value, 10)
			} });
			var send = data.send || {};
			status.textContent = send.status === 'sent' ? t('Sent (mail server accepted)') : send.status === 'failed' ? t('Failed') + (send.errorCode ? ': ' + send.errorCode : '') : t('Pending');
		} catch (e) {
			status.textContent = (e.fields && e.fields.format) ? t('This format cannot be sent to that recipient.') : (e.message || t('Could not send.'));
		}
	});

	document.querySelectorAll('[data-bkc-close]').forEach(function (btn) {
		btn.addEventListener('click', function () { var d = btn.closest('dialog'); if (d && d.open) d.close(); });
	});

	load();
})();
