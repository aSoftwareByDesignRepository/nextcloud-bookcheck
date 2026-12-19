(function () {
	'use strict';
	var B = window.BKC; if (!B) return;
	var listEl = document.getElementById('bkc-all-annotations-list');
	if (!listEl) return;
	var state = { annotations: [], filter: '', kind: '', bookId: '', pendingDelete: null };

	function t(s) { return B.t(s); }
	function toast(kind, msg) { if (window.BKCToasts && window.BKCToasts[kind]) window.BKCToasts[kind](msg); }
	function fmtDate(ts) {
		try { return new Date(ts * 1000).toLocaleString(document.documentElement.lang || undefined, { dateStyle: 'medium' }); }
		catch (e) { return new Date(ts * 1000).toLocaleDateString(); }
	}

	async function load() {
		B.show('bkc-all-annotations-loading', true);
		B.show('bkc-all-annotations-empty', false);
		B.show('bkc-all-annotations-error', false);
		listEl.innerHTML = '';
		try {
			var data = await B.api('/api/v1/annotations');
			state.annotations = data.annotations || [];
			fillBooks();
			B.show('bkc-all-annotations-loading', false);
			render();
		} catch (e) {
			B.show('bkc-all-annotations-loading', false);
			B.setText('bkc-all-annotations-error-message', e.message || t('Something went wrong. Try again.'));
			B.show('bkc-all-annotations-error', true);
		}
	}

	function fillBooks() {
		var select = document.getElementById('bkc-annotations-book');
		if (!select) return;
		var seen = {};
		state.annotations.forEach(function (a) {
			if (a.bookTitle && !seen[a.bookId]) {
				seen[a.bookId] = true;
				select.appendChild(B.el('option', { value: String(a.bookId), text: a.bookTitle }));
			}
		});
	}

	function matches(a) {
		if (state.kind && a.kind !== state.kind) return false;
		if (state.bookId && String(a.bookId) !== state.bookId) return false;
		if (!state.filter) return true;
		var hay = [a.bookTitle || '', a.quote || '', a.note || '', a.kind || ''].join(' ').toLowerCase();
		return hay.indexOf(state.filter) !== -1;
	}

	function render() {
		listEl.innerHTML = '';
		var items = state.annotations.filter(matches);
		B.show('bkc-all-annotations-empty', items.length === 0);
		items.forEach(function (a) {
			var row = B.el('div', { className: 'bkc-list-item', role: 'listitem' }, [
				B.el('div', { className: 'bkc-media-row' }, [
					B.el('div', { className: 'bkc-media-row__main' }, [
						B.el('div', { className: 'bkc-row' }, [
							B.badge(t(a.kind || 'highlight'), 'info'),
							a.bookTitle ? B.el('a', { className: 'bkc-muted', href: OC.generateUrl('/apps/bookcheck/book/' + a.bookId), text: a.bookTitle }) : null,
							B.el('span', { className: 'bkc-muted', text: fmtDate(a.createdAt) })
						]),
						B.el('p', { className: 'bkc-annotation-text', text: a.quote || a.note || t('Bookmark') }),
						a.quote && a.note ? B.el('p', { className: 'bkc-muted bkc-mt-0', text: a.note }) : null
					]),
					B.el('div', { className: 'bkc-media-row__actions' }, [
						B.el('button', {
							type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Delete'),
							onClick: function () { state.pendingDelete = a.id; document.getElementById('bkc-delete-annotation-dialog').showModal(); }
						})
					])
				])
			]);
			listEl.appendChild(row);
		});
	}

	var filterForm = document.getElementById('bkc-annotations-filter-form');
	if (filterForm) {
		var applyFilter = function (values) { values = values || {}; state.filter = String(values.q || '').trim().toLowerCase(); state.kind = String(values.kind || ''); state.bookId = String(values.bookId || ''); render(); };
		if (window.CheckViewComponents && window.CheckViewComponents.bindListFilter) {
			window.CheckViewComponents.bindListFilter(filterForm, applyFilter);
		} else {
			filterForm.addEventListener('submit', function (ev) { ev.preventDefault(); applyFilter({ q: document.getElementById('bkc-annotations-filter').value, kind: document.getElementById('bkc-annotations-kind').value, bookId: document.getElementById('bkc-annotations-book').value }); });
			filterForm.addEventListener('reset', function () { setTimeout(function () { applyFilter({}); }, 0); });
		}
	}
	document.getElementById('bkc-all-annotations-retry')?.addEventListener('click', load);
	document.getElementById('bkc-delete-annotation-confirm')?.addEventListener('click', async function () {
		var id = state.pendingDelete;
		document.getElementById('bkc-delete-annotation-dialog').close();
		if (!id) return;
		try {
			await B.api('/api/v1/annotations/' + id, { method: 'DELETE' });
			toast('success', t('Note deleted.'));
			await load();
			var heading = document.querySelector('#bkc-all-annotations-list');
			if (heading && typeof heading.focus === 'function') { heading.focus(); }
		} catch (e) { toast('error', e.message || t('Could not delete the note.')); }
		state.pendingDelete = null;
	});

	/* ---------------- Kindle clippings import ---------------- */

	var clippings = { file: null, books: [], preview: null };

	function clippingFile() {
		var input = document.getElementById('bkc-clippings-file');
		return input && input.files && input.files.length ? input.files[0] : null;
	}

	function clippingsForm() {
		var file = clippingFile();
		if (!file) { return null; }
		var fd = new FormData();
		fd.append('file', file);
		return fd;
	}

	async function loadBooksForAssign() {
		if (clippings.books.length) { return; }
		try { var data = await B.api('/api/v1/books?limit=200'); clippings.books = data.books || []; } catch (e) { clippings.books = []; }
	}

	function assignmentSelect(groupKey, label) {
		var select = B.el('select', { className: 'bkc-input', 'aria-label': t('Match to book') + ': ' + label });
		select.appendChild(B.el('option', { value: '', text: t('Do not import this group') }));
		clippings.books.forEach(function (b) { select.appendChild(B.el('option', { value: String(b.id), text: b.title || t('Untitled') })); });
		select.setAttribute('data-group', groupKey);
		return select;
	}

	function renderClippingsPreview(data) {
		var host = document.getElementById('bkc-clippings-preview-result');
		host.innerHTML = '';
		var stats = data.stats || {};
		host.appendChild(B.el('p', { className: 'bkc-muted', text: t('Entries found:') + ' ' + (stats.entries || 0) }));
		(data.books || []).forEach(function (g) {
			host.appendChild(B.el('div', { className: 'bkc-list-item' }, [
				B.el('strong', { text: g.title || t('Untitled') }),
				B.el('div', { className: 'bkc-muted', text: (g.author || '') + ' · ' + B.plural('%n entry', '%n entries', g.entries || 0) + ' · ' + t('new:') + ' ' + (g.new || 0) + ', ' + t('duplicates:') + ' ' + (g.duplicates || 0) }),
				B.el('div', { className: 'bkc-muted', text: t('Notes attached:') + ' ' + (g.notesAttached || 0) })
			]));
		});
		(data.ambiguous || []).forEach(function (g) {
			host.appendChild(B.el('div', { className: 'bkc-list-item' }, [
				B.el('strong', { text: g.title || t('Untitled') }),
				B.el('div', { className: 'bkc-muted', text: t('Several books could match this title.') }),
				assignmentSelect(g.groupKey, g.title || '')
			]));
		});
		(data.unmatched || []).forEach(function (g) {
			host.appendChild(B.el('div', { className: 'bkc-list-item' }, [
				B.el('strong', { text: g.title || t('Untitled') }),
				B.el('div', { className: 'bkc-muted', text: t('No book in your library matches this title.') }),
				assignmentSelect(g.groupKey, g.title || '')
			]));
		});
	}

	document.getElementById('bkc-import-clippings')?.addEventListener('click', function () {
		clippings.file = null; clippings.preview = null;
		document.getElementById('bkc-clippings-form').reset();
		document.getElementById('bkc-clippings-preview-result').innerHTML = '';
		document.getElementById('bkc-clippings-status').textContent = '';
		document.getElementById('bkc-clippings-error').textContent = '';
		document.getElementById('bkc-clippings-commit').disabled = true;
		document.getElementById('bkc-clippings-dialog').showModal();
	});

	document.getElementById('bkc-clippings-preview')?.addEventListener('click', async function () {
		var fd = clippingsForm();
		var error = document.getElementById('bkc-clippings-error');
		error.textContent = '';
		if (!fd) { error.textContent = t('Choose a My Clippings.txt file first.'); return; }
		document.getElementById('bkc-clippings-status').textContent = t('Reading clippings…');
		try {
			await loadBooksForAssign();
			var data = await B.api('/api/v1/clippings/preview', { method: 'POST', body: fd });
			clippings.preview = data;
			renderClippingsPreview(data);
			document.getElementById('bkc-clippings-commit').disabled = false;
			document.getElementById('bkc-clippings-status').textContent = t('Preview ready. Check the matches, then import.');
		} catch (e) {
			document.getElementById('bkc-clippings-status').textContent = '';
			error.textContent = e.message || t('Could not read the clippings file.');
		}
	});

	document.getElementById('bkc-clippings-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var fd = clippingsForm();
		var error = document.getElementById('bkc-clippings-error');
		error.textContent = '';
		if (!fd) { error.textContent = t('Choose a My Clippings.txt file first.'); return; }
		var assignments = {};
		document.querySelectorAll('#bkc-clippings-preview-result select[data-group]').forEach(function (select) {
			if (select.value) { assignments[select.getAttribute('data-group')] = Number(select.value); }
		});
		fd.append('assignments', JSON.stringify(assignments));
		fd.append('reimportDeleted', document.getElementById('bkc-clippings-reimport').checked ? '1' : '0');
		document.getElementById('bkc-clippings-status').textContent = t('Importing…');
		try {
			var data = await B.api('/api/v1/clippings/commit', { method: 'POST', body: fd });
			var report = data.report || {};
			document.getElementById('bkc-clippings-status').textContent = t('Import finished:') + ' ' + (report.created || 0) + ' ' + t('imported,') + ' ' + ((report.duplicates || 0) + (report.tombstoned || 0)) + ' ' + t('skipped.');
			document.getElementById('bkc-clippings-commit').disabled = true;
			toast('success', t('Clippings imported.'));
			await load();
		} catch (e) {
			document.getElementById('bkc-clippings-status').textContent = '';
			error.textContent = e.message || t('Could not import the clippings.');
		}
	});
	document.querySelectorAll('[data-bkc-close]').forEach(function (btn) {
		btn.addEventListener('click', function () { var d = btn.closest('dialog'); if (d && d.open) d.close(); });
	});

	load();
})();
