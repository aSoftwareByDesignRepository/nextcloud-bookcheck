(function () {
	'use strict';
	var B = window.BKC; if (!B) return;
	var listEl = document.getElementById('bkc-books-list');
	if (!listEl) return; // not on this page

	var libsEl = document.getElementById('bkc-libraries-list');
	var statusEl = document.getElementById('bkc-library-status');
	var filterForm = document.getElementById('bkc-books-filter');
	var countEl = document.getElementById('bkc-books-count');
	var query = '';
	var showHidden = false;
	var needsAttention = false;
	var facets = { author: '', format: '', status: '', series: '' };
	var scopeId = 0;
	var scopeTotal = 0;
	var addDialog = document.getElementById('bkc-add-library-dialog');
	var removeDialog = document.getElementById('bkc-remove-library-dialog');
	var form = document.getElementById('bkc-add-library-form');
	var pathErrorEl = document.getElementById('bkc-library-path-error');
	var pickedFolderEl = document.getElementById('bkc-picked-folder');
	var pickedFolder = null;
	var pendingRemove = null;
	var selected = new Set();
	var renderedIds = [];
	var offset = 0;
	var PAGE = 100;
	var listSeq = 0;
	var libraries = [];

	function t(s) { return B.t(s); }
	function setStatus(msg) { if (statusEl) statusEl.textContent = msg || ''; }
	function openDialog(d) { if (d && d.showModal) d.showModal(); }
	function closeDialog(d) { if (d && d.open) d.close(); }

	document.querySelectorAll('[data-bkc-close]').forEach(function (btn) {
		btn.addEventListener('click', function () { closeDialog(btn.closest('dialog')); });
	});

	function bookCard(book) {
		var coverWrap = B.el('div', { className: 'bkc-book-card-cover-wrap' });
		var cover = B.el('img', {
			className: 'bkc-book-card-cover',
			alt: '',
			src: OC.generateUrl('/apps/bookcheck/api/v1/books/' + book.id + '/cover'),
			loading: 'lazy',
			onError: function () {
				// Keep the grid rhythm and say what the gap is, instead of a
				// collapsed broken image or blank space.
				cover.hidden = true;
				placeholder.hidden = false;
			}
		});
		var placeholder = B.el('div', {
			className: 'bkc-book-card-cover-placeholder',
			'aria-hidden': 'true',
			text: String(book.format || 'book').toUpperCase().slice(0, 5)
		});
		placeholder.hidden = true;
		coverWrap.appendChild(cover);
		coverWrap.appendChild(placeholder);
		B.bindCover(cover, placeholder);
		var key = String(book.id);
		var check = B.el('input', {
			type: 'checkbox',
			className: 'bkc-book-select',
			'aria-label': t('Select') + ' ' + (book.title || t('Untitled')),
			onChange: function (ev) {
				if (ev.target.checked) { selected.add(key); } else { selected.delete(key); }
				updateBulkBar();
			}
		});
		check.checked = selected.has(key);
		var meta = (book.authors && book.authors.length ? book.authors.join(', ') : '') || (book.format || '').toUpperCase();
		var actions = book.hidden
			? B.el('div', { className: 'bkc-row' }, [
				B.el('span', { className: 'bkc-badge bkc-badge--warning', text: t('Removed') }),
				B.el('button', {
					type: 'button', className: 'bkc-btn bkc-btn--secondary', text: t('Restore'),
					onClick: function () { selected.clear(); selected.add(key); runBulk('restore'); }
				})
			])
			: B.el('div', { className: 'bkc-row' }, [
				B.el('a', { className: 'bkc-btn bkc-btn--primary', href: OC.generateUrl('/apps/bookcheck/read/' + book.id), text: t('Read') }),
				B.el('a', { className: 'bkc-btn bkc-btn--secondary', href: OC.generateUrl('/apps/bookcheck/book/' + book.id), text: t('Details') })
			]);
		return B.el('article', { className: 'bkc-book-card', role: 'listitem' }, [
			B.el('label', { className: 'bkc-book-select-wrap' }, [check]),
			coverWrap,
			B.el('h3', { className: 'bkc-book-card-title', text: book.title || t('Untitled') }),
			B.el('div', { className: 'bkc-book-card-meta', text: meta }),
			book.series ? B.el('div', { className: 'bkc-book-card-meta', text: book.series + (book.seriesIndex ? ' · ' + t('Volume') + ' ' + book.seriesIndex : '') }) : null,
			B.el('div', { className: 'bkc-row' }, [
				B.badge((book.format || '').toUpperCase(), 'neutral'),
				B.statusBadge(book.status),
				book.scanStatus && book.scanStatus !== 'ok' ? B.badge(t('Metadata issue'), 'warning') : null
			]),
			actions
		]);
	}



	async function loadLibraries() {
		var data = await B.api('/api/v1/libraries');
		var libs = (data && data.libraries) || [];
		libraries = libs;
		libsEl.innerHTML = '';
		// role="list" is only valid while every child is a listitem. The
		// empty state is prose, so the list role must be absent then
		// (axe: aria-required-children).
		if (libs.length === 0) {
			libsEl.removeAttribute('role');
			libsEl.appendChild(B.el('p', { className: 'bkc-muted', text: t('No library folders yet.') }));
			return libs;
		}
		libsEl.setAttribute('role', 'list');
		libs.forEach(function (lib) {
			libsEl.appendChild(B.el('div', { className: 'bkc-list-item', role: 'listitem' }, [
				B.el('div', { className: 'bkc-media-row' }, [
					B.el('div', { className: 'bkc-media-row__main' }, [
						B.el('strong', { text: lib.name || t('Library') })
					]),
					B.el('div', { className: 'bkc-media-row__actions' }, [
						B.el('button', { className: 'bkc-btn bkc-btn--secondary', type: 'button', text: t('Scan now'), onClick: function () { scanLibrary(lib.id); } }),
						B.el('button', { className: 'bkc-btn bkc-btn--danger', type: 'button', text: t('Remove'), onClick: function () { askRemove(lib); } })
					])
				])
			]));
		});
		return libs;
	}

	async function loadBooks(reset) {
		var my = ++listSeq;
		if (reset !== false) {
			offset = 0;
			renderedIds = [];
			listEl.innerHTML = '';
			B.show('bkc-books-loading', true);
		}
		B.show('bkc-books-empty', false);
		B.show('bkc-books-error', false);
		try {
			var data = await B.api('/api/v1/books?limit=' + PAGE + '&offset=' + offset + '&q=' + encodeURIComponent(query) + (showHidden ? '&showHidden=1' : '') + (needsAttention ? '&attention=1' : '') + (facets.author ? '&author=' + encodeURIComponent(facets.author) : '') + (facets.format ? '&format=' + encodeURIComponent(facets.format) : '') + (facets.status ? '&status=' + encodeURIComponent(facets.status) : '') + (facets.series ? '&series=' + encodeURIComponent(facets.series) : ''));
			if (my !== listSeq) { return; }
			var books = (data && data.books) || [];
			B.show('bkc-books-loading', false);
			offset += books.length;
			renderedIds = renderedIds.concat(books.map(function (b) { return String(b.id); }));
			selected.forEach(function (id) { if (renderedIds.indexOf(id) === -1) selected.delete(id); });
			if (countEl) countEl.textContent = String(renderedIds.length);
			var more = document.getElementById('bkc-books-more');
			if (more) more.hidden = books.length < PAGE;
			if (renderedIds.length === 0) { B.show('bkc-books-empty', true); updateBulkBar(); return; }
			books.forEach(function (book) { listEl.appendChild(bookCard(book)); });
			updateBulkBar();
		} catch (e) {
			B.show('bkc-books-loading', false);
			B.setText('bkc-books-error-message', e.message || t('Something went wrong.'));
			B.show('bkc-books-error', true);
		}
	}

	async function scanLibrary(id) {
		setStatus(t('Scanning…'));
		try {
			var data = await B.api('/api/v1/libraries/' + id + '/scan', { method: 'POST' });
			var s = (data && data.scan) || {};
			setStatus(t('Scan finished.') + ' ' + t('Scanned:') + ' ' + (s.scanned || 0) + ', ' + t('Errors:') + ' ' + (s.errors || 0) + '.');
			await loadBooks(true);
			await loadFacets();
		} catch (e) { setStatus(t('Scan failed:') + ' ' + e.message); }
	}

	function updateBulkBar() {
		var bar = document.getElementById('bkc-bulk-bar');
		var count = document.getElementById('bkc-bulk-count');
		if (bar) bar.hidden = selected.size === 0;
		if (count) count.textContent = B.plural('%n book selected', '%n books selected', selected.size);
		var all = document.getElementById('bkc-select-all');
		if (all) {
			var every = renderedIds.length > 0 && renderedIds.every(function (id) { return selected.has(id); });
			var some = renderedIds.some(function (id) { return selected.has(id); });
			all.checked = every;
			all.indeterminate = !every && some;
		}
	}

	async function runBulk(action, extra) {
		var ids = Array.from(selected).map(Number);
		if (!ids.length) { return; }
		setStatus(t('Working…'));
		try {
			var body = Object.assign({ action: action, bookIds: ids }, extra || {});
			var data = await B.api('/api/v1/books/bulk', { method: 'POST', body: body });
			var summary = data.summary || {};
			setStatus(t('Done:') + ' ' + (summary.ok || 0) + ' · ' + t('Failed:') + ' ' + (summary.failed || 0));
			selected.clear();
			await loadBooks(true);
			await loadFacets();
			if (action === 'rescan') { await loadLibraries(); }
		} catch (e) {
			setStatus(e.message || t('Something went wrong.'));
		}
		// The bulk bar unmounts with the selection; keep keyboard users somewhere real.
		if (statusEl && typeof statusEl.focus === 'function') { statusEl.focus(); }
	}

	async function loadFacets() {
		try {
			var data = await B.api('/api/v1/library/facets');
			var f = data.facets || {};
			fillSelect('bkc-filter-author', t('All authors'), (f.authors || []).map(function (x) { return { value: x.value, label: x.value + ' (' + x.count + ')' }; }));
			fillSelect('bkc-filter-format', t('All formats'), (f.formats || []).map(function (x) { return { value: x.value, label: x.value.toUpperCase() + ' (' + x.count + ')' }; }));
			fillSelect('bkc-filter-status', t('All statuses'), (f.statuses || []).map(function (x) { return { value: x.value, label: B.statusLabel(x.value) + ' (' + x.count + ')' }; }));
			fillSelect('bkc-filter-series', t('All series'), (f.series || []).map(function (x) { return { value: x.value, label: x.value + ' (' + x.count + ')' }; }));
		} catch (e) { /* facets are an enhancement; the list still works */ }
	}

	function fillSelect(id, allLabel, rows) {
		var select = document.getElementById(id);
		if (!select) return;
		var current = select.value;
		select.innerHTML = '';
		select.appendChild(B.el('option', { value: '', text: allLabel }));
		rows.forEach(function (row) { select.appendChild(B.el('option', { value: row.value, text: row.label })); });
		if (current) select.value = current;
	}

	async function loadScopes(preferredId) {
		try {
			var data = await B.api('/api/v1/scopes');
			var scopes = data.scopes || [];
			var select = document.getElementById('bkc-filter-saved');
			select.innerHTML = '';
			select.appendChild(B.el('option', { value: '', text: t('No saved filter') }));
			scopes.forEach(function (scope) { select.appendChild(B.el('option', { value: String(scope.id), text: scope.name })); });
			if (preferredId) select.value = String(preferredId);
			document.getElementById('bkc-delete-filter').hidden = !select.value;
		} catch (e) { /* saved filters are optional */ }
	}

	async function loadScope(reset) {
		if (!scopeId) return;
		var my = ++listSeq;
		if (reset !== false) {
			offset = 0;
			renderedIds = [];
			listEl.innerHTML = '';
			B.show('bkc-books-loading', true);
		}
		B.show('bkc-books-empty', false);
		B.show('bkc-books-error', false);
		try {
			var data = await B.api('/api/v1/scopes/' + scopeId + '/results?limit=' + PAGE + '&offset=' + offset);
			if (my !== listSeq) { return; }
			var books = (data && data.books) || [];
			scopeTotal = (data && data.total) || 0;
			B.show('bkc-books-loading', false);
			offset += books.length;
			renderedIds = renderedIds.concat(books.map(function (b) { return String(b.id); }));
			if (countEl) countEl.textContent = String(renderedIds.length) + ' / ' + scopeTotal;
			var more = document.getElementById('bkc-books-more');
			if (more) more.hidden = renderedIds.length >= scopeTotal;
			if (renderedIds.length === 0) { B.show('bkc-books-empty', true); updateBulkBar(); return; }
			books.forEach(function (book) { listEl.appendChild(bookCard(book)); });
			updateBulkBar();
		} catch (e) {
			B.show('bkc-books-loading', false);
			B.setText('bkc-books-error-message', e.message || t('Something went wrong.'));
			B.show('bkc-books-error', true);
		}
	}

	function askRemove(lib) {
		pendingRemove = lib;
		var text = document.getElementById('bkc-remove-library-text');
		if (text) {
			text.textContent = t('BookCheck stops indexing this folder. Your files in Nextcloud are not deleted.');
			if (lib && (lib.name || lib.rootFileId)) {
				text.textContent = (lib.name || ('#' + lib.rootFileId)) + ' · ' + text.textContent;
			}
		}
		openDialog(removeDialog);
	}

	document.getElementById('bkc-remove-library-confirm')?.addEventListener('click', async function () {
		if (!pendingRemove) return;
		var id = pendingRemove.id;
		closeDialog(removeDialog);
		try {
			await B.api('/api/v1/libraries/' + id, { method: 'DELETE' });
			setStatus(t('Library removed.'));
			await loadLibraries();
			await loadBooks(true);
		} catch (e) {
			setStatus(t('Could not remove library:') + ' ' + e.message);
		}
		pendingRemove = null;
	});

	async function pickFolder() {
		pathErrorEl.textContent = '';
		if (!window.CheckFilesPicker) {
			pathErrorEl.textContent = t('The folder picker is not available. Reload the page and try again.');
			return;
		}
		try {
			var picked = await window.CheckFilesPicker.pickFile({
				appId: 'bookcheck',
				title: t('Choose a folder'),
				mimeTypes: ['httpd/unix-directory']
			});
			if (!picked) return; // cancelled
			pickedFolder = picked;
			pickedFolderEl.textContent = picked.path || picked.name || ('#' + picked.fileId);
		} catch (e) {
			pathErrorEl.textContent = t('Could not open the folder picker. Try again.');
		}
	}

	async function addLibrary(ev) {
		ev.preventDefault();
		var name = document.getElementById('bkc-library-name').value.trim();
		if (!pickedFolder) {
			pathErrorEl.textContent = t('Choose a folder first.');
			return;
		}
		pathErrorEl.textContent = '';
		setStatus(t('Adding library…'));
		try {
			var data = await B.api('/api/v1/libraries', { method: 'POST', body: { rootFileId: pickedFolder.fileId, name: name } });
			closeDialog(addDialog);
			form.reset();
			pickedFolder = null;
			pickedFolderEl.textContent = t('No folder chosen yet.');
			setStatus(t('Library added.') + ' ' + t('Scanned:') + ' ' + (((data || {}).scan || {}).scanned || 0) + '.');
			await loadLibraries();
			await loadBooks(true);
		} catch (e) {
			setStatus(t('Could not add library:') + ' ' + e.message);
		}
	}

	document.getElementById('bkc-add-library')?.addEventListener('click', function () { openDialog(addDialog); });
	document.getElementById('bkc-add-library-cancel')?.addEventListener('click', function () { closeDialog(addDialog); });
	document.getElementById('bkc-add-library-close')?.addEventListener('click', function () { closeDialog(addDialog); });
	document.getElementById('bkc-pick-folder')?.addEventListener('click', pickFolder);
	document.getElementById('bkc-books-retry')?.addEventListener('click', function () { loadBooks(true); });
	document.getElementById('bkc-books-more')?.addEventListener('click', function () { if (scopeId) { loadScope(false); } else { loadBooks(false); } });
	document.getElementById('bkc-scan-library')?.addEventListener('click', async function (ev) {
		var btn = ev.currentTarget;
		btn.disabled = true;
		try {
			var libs = await B.api('/api/v1/libraries');
			var all = libs.libraries || [];
			if (!all.length) { setStatus(t('Add a library first.')); return; }
			var scanned = 0;
			var errors = 0;
			for (var i = 0; i < all.length; i++) {
				setStatus(t('Scanning…') + ' ' + (i + 1) + ' / ' + all.length);
				try {
					var data = await B.api('/api/v1/libraries/' + all[i].id + '/scan', { method: 'POST' });
					var s = (data && data.scan) || {};
					scanned += Number(s.scanned) || 0;
					errors += Number(s.errors) || 0;
				} catch (e) { errors++; }
			}
			setStatus(t('Scan finished.') + ' ' + t('Scanned:') + ' ' + scanned + ', ' + t('Errors:') + ' ' + errors + '.');
			await loadBooks(true);
		} finally {
			btn.disabled = false;
		}
	});
	if (form) form.addEventListener('submit', addLibrary);
	document.getElementById('bkc-select-all')?.addEventListener('change', function (ev) {
		if (ev.target.checked) { renderedIds.forEach(function (id) { selected.add(id); }); } else { selected.clear(); }
		listEl.querySelectorAll('.bkc-book-select').forEach(function (box) { box.checked = ev.target.checked; });
		updateBulkBar();
	});
	document.getElementById('bkc-bulk-clear')?.addEventListener('click', function () {
		selected.clear();
		listEl.querySelectorAll('.bkc-book-select').forEach(function (box) { box.checked = false; });
		updateBulkBar();
	});
	document.getElementById('bkc-bulk-rescan')?.addEventListener('click', function () { runBulk('rescan'); });
	document.getElementById('bkc-find-duplicates')?.addEventListener('click', async function () {
		openDialog(document.getElementById('bkc-duplicates-dialog'));
		await loadDuplicates();
	});

	async function loadDuplicates() {
		B.show('bkc-duplicates-loading', true);
		B.show('bkc-duplicates-empty', false);
		var list = document.getElementById('bkc-duplicates-list');
		list.innerHTML = '';
		try {
			var data = await B.api('/api/v1/books/duplicates');
			var groups = data.groups || [];
			B.show('bkc-duplicates-loading', false);
			B.show('bkc-duplicates-empty', groups.length === 0);
			groups.forEach(function (group) { list.appendChild(duplicateGroup(group)); });
		} catch (e) {
			B.show('bkc-duplicates-loading', false);
			document.getElementById('bkc-duplicates-status').textContent = e.message || t('Something went wrong.');
		}
	}

	function duplicateGroup(group) {
		var reasonLabels = {
			fingerprint: t('Same file'),
			identifier: t('Same identifier'),
			title_author: t('Same title and author'),
			fuzzy_title: t('Similar title')
		};
		var evidence = '';
		if (group.reason === 'fingerprint') {
			evidence = t('The same file is indexed twice.');
		} else if (group.reason === 'identifier' && group.evidence) {
			var split = String(group.evidence).split(':');
			evidence = (split.length > 1 ? split[0].toUpperCase() + ' ' + split.slice(1).join(':') : String(group.evidence));
		} else if (group.reason === 'fuzzy_title' && group.evidence) {
			evidence = group.evidence + ' ' + t('similarity');
		}
		var rows = (group.books || []).map(function (book) {
			var actions = B.el('div', { className: 'bkc-row' }, [
				B.el('a', { className: 'bkc-btn bkc-btn--secondary', href: OC.generateUrl('/apps/bookcheck/book/' + book.id), text: t('Open') })
			]);
			var remove = async function () {
				try {
					await B.api('/api/v1/books/' + book.id, { method: 'DELETE' });
					document.getElementById('bkc-duplicates-status').textContent = t('Removed from BookCheck.');
					await loadDuplicates();
					await loadBooks(true);
				} catch (e) { document.getElementById('bkc-duplicates-status').textContent = e.message; }
			};
			if (window.CheckViewComponents && window.CheckViewComponents.kebabMenu) {
				actions.appendChild(window.CheckViewComponents.kebabMenu({
					className: 'bkc-kebab',
					label: t('More actions'),
					items: [{ id: 'remove', label: t('Remove from BookCheck'), danger: true, onPick: remove }]
				}).el);
			} else {
				actions.appendChild(B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Remove'), onClick: remove }));
			}
			return B.el('div', { className: 'bkc-item-row' }, [
				B.el('div', { className: 'bkc-dupes-book' }, [
					B.el('strong', { text: book.title || t('Untitled') }),
					B.el('div', { className: 'bkc-muted', text: (book.authors || []).join(', ') }),
					B.el('div', { className: 'bkc-row' }, [B.badge((book.format || '').toUpperCase(), 'neutral'), B.statusBadge(book.status)])
				]),
				actions
			]);
		});
		return B.el('div', { className: 'bkc-list-item bkc-dupes-group' }, [
			B.el('div', { className: 'bkc-dupes-group__head' }, [
				B.el('div', { className: 'bkc-dupes-group__head-main' }, [
					B.el('h3', { className: 'bkc-dupes-group__title', text: group.title }),
					B.badge(reasonLabels[group.reason] || t('Possible duplicate'), group.reason === 'fingerprint' ? 'danger' : group.reason === 'identifier' ? 'warning' : 'info')
				]),
				B.el('button', {
					type: 'button', className: 'bkc-btn bkc-btn--secondary', text: t('Merge…'),
					onClick: function () { openMergeDialog(group); }
				})
			]),
			evidence ? B.el('p', { className: 'bkc-muted bkc-dupes-group__evidence', text: evidence }) : null,
			B.el('div', { className: 'bkc-list bkc-dupes-group__list' }, rows)
		]);
	}

	/* ---------------- merge duplicates (one-way door, preview + typed confirm) ---------------- */

	var mergeState = { group: null, keepId: 0 };

	function openMergeDialog(group) {
		mergeState.group = group;
		mergeState.keepId = group.books && group.books[0] ? group.books[0].id : 0;
		document.getElementById('bkc-merge-confirm').value = '';
		document.getElementById('bkc-merge-error').textContent = '';
		renderMergeChoices();
		loadMergePreview();
		openDialog(document.getElementById('bkc-merge-dialog'));
	}

	function renderMergeChoices() {
		var host = document.getElementById('bkc-merge-choices');
		host.innerHTML = '';
		(mergeState.group.books || []).forEach(function (book) {
			var inputId = 'bkc-merge-keep-' + book.id;
			var radio = B.el('input', {
				type: 'radio', name: 'keepBookId', id: inputId, value: String(book.id),
				onChange: function () { mergeState.keepId = book.id; loadMergePreview(); }
			});
			radio.checked = book.id === mergeState.keepId;
			host.appendChild(B.el('label', { className: 'bkc-merge-choice', for: inputId }, [
				radio,
				B.el('span', {}, [
					B.el('strong', { text: book.title || t('Untitled') }),
					B.el('span', { className: 'bkc-muted', text: ' · ' + ((book.authors || []).join(', ') || String(book.format || '').toUpperCase()) })
				])
			]));
		});
	}

	function dropIdsForMerge() {
		return (mergeState.group.books || []).filter(function (b) { return b.id !== mergeState.keepId; }).map(function (b) { return b.id; });
	}

	async function loadMergePreview() {
		var host = document.getElementById('bkc-merge-preview');
		if (!host) return;
		var drops = dropIdsForMerge();
		if (!drops.length) { host.textContent = t('Nothing to merge.'); return; }
		host.textContent = t('Checking what will move…');
		try {
			var data = await B.api('/api/v1/books/' + mergeState.keepId + '/merge/preview?dropBookIds=' + drops.join(','));
			renderMergePreview(data);
		} catch (e) { host.textContent = e.message || t('Could not check the merge.'); }
	}

	function renderMergePreview(data) {
		var host = document.getElementById('bkc-merge-preview');
		host.innerHTML = '';
		var m = data.totals || {};
		var list = B.el('ul', { className: 'bkc-merge-preview__list' });
		host.appendChild(list);
		function add(text) { list.appendChild(B.el('li', { text: text })); }
		add(t('Keeping:') + ' ' + (data.keep ? data.keep.title : ''));
		if ((m.newFormats || []).length) { add(t('New formats:') + ' ' + m.newFormats.join(', ')); }
		add(t('Notes moved:') + ' ' + (m.annotationsMoved || 0));
		if (m.duplicateAnnotations) { add(t('Identical notes skipped:') + ' ' + m.duplicateAnnotations); }
		if (m.duplicateFiles) { add(t('Identical files skipped:') + ' ' + m.duplicateFiles); }
		add(t('Sessions moved:') + ' ' + (m.sessionsMoved || 0));
		if (m.conversionJobsMoved) { add(t('Conversion jobs moved:') + ' ' + m.conversionJobsMoved); }
		if (m.requestsMoved) { add(t('Requests updated:') + ' ' + m.requestsMoved); }
		add(t('Collection entries moved:') + ' ' + (m.collectionItemsMoved || 0));
		if (m.collectionCollisions) { add(t('Collection entries already on the kept record are dropped:') + ' ' + m.collectionCollisions); }
		(data.records || []).forEach(function (record) {
			if (!record.progress) { return; }
			if (record.progress.action === 'merge') {
				add(t('Reading progress:') + ' ' + (record.progress.keepPercent === null ? '–' : record.progress.keepPercent + '%') + ' + ' + (record.progress.dropPercent === null ? '–' : record.progress.dropPercent + '%') + ' → ' + (record.progress.resultPercent === null ? '–' : record.progress.resultPercent + '%') + ' (' + B.statusLabel(record.progress.resultStatus) + ')');
			} else {
				add(t('Reading progress moves:') + ' ' + (record.progress.resultPercent === null ? '–' : record.progress.resultPercent + '%') + ' (' + B.statusLabel(record.progress.resultStatus) + ')');
			}
		});
	}

	document.getElementById('bkc-merge-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var input = document.getElementById('bkc-merge-confirm');
		var errorEl = document.getElementById('bkc-merge-error');
		if (input.value.trim() !== 'MERGE') {
			errorEl.textContent = t('Type MERGE exactly to confirm.');
			input.focus();
			return;
		}
		var submit = document.getElementById('bkc-merge-submit');
		submit.disabled = true;
		try {
			await B.api('/api/v1/books/' + mergeState.keepId + '/merge', { method: 'POST', body: { dropBookIds: dropIdsForMerge(), confirm: 'MERGE' } });
			closeDialog(document.getElementById('bkc-merge-dialog'));
			toast('success', t('Records merged.'));
			await loadDuplicates();
			await loadBooks(true);
		} catch (e) {
			errorEl.textContent = e.message || t('Could not merge the records. Nothing was changed.');
		} finally {
			submit.disabled = false;
		}
	});

	document.getElementById('bkc-bulk-edit-metadata')?.addEventListener('click', function () {
		var form = document.getElementById('bkc-bulk-edit-form');
		form.reset();
		document.getElementById('bkc-bulk-edit-error').textContent = '';
		var select = document.getElementById('bkc-edit-status');
		if (select.options.length <= 1) {
			(B.boot.readingStatuses || []).forEach(function (status) {
				select.appendChild(B.el('option', { value: status, text: B.statusLabel(status) }));
			});
		}
		openDialog(document.getElementById('bkc-bulk-edit-dialog'));
	});
	document.getElementById('bkc-bulk-edit-form')?.addEventListener('submit', function (ev) {
		ev.preventDefault();
		var extra = {};
		var status = document.getElementById('bkc-edit-status').value;
		var addAuthor = document.getElementById('bkc-edit-add-author').value.trim();
		var authorFrom = document.getElementById('bkc-edit-author-from').value.trim();
		var authorTo = document.getElementById('bkc-edit-author-to').value.trim();
		var titleFind = document.getElementById('bkc-edit-title-find').value.trim();
		var titleReplace = document.getElementById('bkc-edit-title-replace').value;
		if (status) extra.status = status;
		if (addAuthor) extra.addAuthor = addAuthor;
		if (authorFrom) { extra.replaceAuthorFrom = authorFrom; extra.replaceAuthorTo = authorTo; }
		if (titleFind) { extra.titleFind = titleFind; if (titleReplace) extra.titleReplace = titleReplace; }
		if (Object.keys(extra).length === 0) { document.getElementById('bkc-bulk-edit-error').textContent = t('Choose at least one change.'); return; }
		closeDialog(document.getElementById('bkc-bulk-edit-dialog'));
		runBulk('edit-metadata', extra);
	});
	document.getElementById('bkc-bulk-restore')?.addEventListener('click', function () { runBulk('restore'); });
	document.getElementById('bkc-bulk-hide')?.addEventListener('click', function () { openDialog(document.getElementById('bkc-bulk-hide-dialog')); });
	document.getElementById('bkc-bulk-hide-confirm')?.addEventListener('click', function () {
		closeDialog(document.getElementById('bkc-bulk-hide-dialog'));
		runBulk('hide');
	});
	document.getElementById('bkc-bulk-add-collection')?.addEventListener('click', async function () {
		try {
			var data = await B.api('/api/v1/collections');
			var editable = (data.collections || []).filter(function (c) { return c.canEdit; });
			var select = document.getElementById('bkc-bulk-collection-select');
			select.innerHTML = '';
			if (!editable.length) {
				select.appendChild(B.el('option', { value: '', text: t('No editable collections yet. Create one on the Collections page.') }));
			} else {
				editable.forEach(function (c) { select.appendChild(B.el('option', { value: String(c.id), text: c.name })); });
			}
			openDialog(document.getElementById('bkc-bulk-collection-dialog'));
		} catch (e) { setStatus(e.message); }
	});
	document.getElementById('bkc-bulk-collection-form')?.addEventListener('submit', function (ev) {
		ev.preventDefault();
		var collectionId = document.getElementById('bkc-bulk-collection-select').value;
		closeDialog(document.getElementById('bkc-bulk-collection-dialog'));
		if (collectionId) { runBulk('add-to-collection', { collectionId: Number(collectionId) }); }
	});
	function formValues() {
		return {
			q: document.getElementById('bkc-book-search').value.trim(),
			author: document.getElementById('bkc-filter-author').value,
			format: document.getElementById('bkc-filter-format').value,
			status: document.getElementById('bkc-filter-status').value,
			series: document.getElementById('bkc-filter-series').value,
			savedFilter: document.getElementById('bkc-filter-saved').value,
			showHidden: document.getElementById('bkc-show-hidden').checked ? '1' : '',
			attention: document.getElementById('bkc-attention').checked ? '1' : ''
		};
	}

	function applyFilters(values) {
		values = values || formValues();
		query = String(values.q || '').trim();
		facets = { author: String(values.author || ''), format: String(values.format || ''), status: String(values.status || ''), series: String(values.series || '') };
		showHidden = String(values.showHidden || '') === '1';
		needsAttention = String(values.attention || '') === '1';
		scopeId = parseInt(values.savedFilter, 10) || 0;
		document.getElementById('bkc-delete-filter').hidden = !scopeId;
		if (scopeId) {
			setStatus(t('Showing saved filter.'));
			loadScope(true);
		} else {
			setStatus('');
			loadBooks(true);
		}
	}

	if (filterForm) {
		if (window.CheckViewComponents && window.CheckViewComponents.bindListFilter) {
			window.CheckViewComponents.bindListFilter(filterForm, applyFilters);
		} else {
			filterForm.addEventListener('submit', function (ev) { ev.preventDefault(); applyFilters(); });
			filterForm.addEventListener('reset', function () { setTimeout(function () { applyFilters({}); }, 0); });
		}
	}

	document.getElementById('bkc-save-filter')?.addEventListener('click', function () {
		var values = formValues();
		var rules = [];
		if (values.q) rules.push({ field: 'title', op: 'contains', value: values.q });
		if (values.author) rules.push({ field: 'author', op: 'is', value: values.author });
		if (values.format) rules.push({ field: 'format', op: 'is', value: values.format });
		if (values.status) rules.push({ field: 'status', op: 'is', value: values.status });
		if (values.series) rules.push({ field: 'series', op: 'is', value: values.series });
		if (!rules.length) { setStatus(t('Set at least one filter before saving.')); return; }
		document.getElementById('bkc-save-filter-form').dataset.rules = JSON.stringify({ match: 'all', groups: [{ match: 'all', rules: rules }] });
		document.getElementById('bkc-save-filter-error').textContent = '';
		document.getElementById('bkc-save-filter-form').reset();
		openDialog(document.getElementById('bkc-save-filter-dialog'));
	});

	document.getElementById('bkc-save-filter-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var name = document.getElementById('bkc-save-filter-name').value.trim();
		var rules = document.getElementById('bkc-save-filter-form').dataset.rules;
		try {
			var data = await B.api('/api/v1/scopes', { method: 'POST', body: { name: name, rules: JSON.parse(rules) } });
			closeDialog(document.getElementById('bkc-save-filter-dialog'));
			setStatus(t('Filter saved.'));
			await loadScopes(data.scope && data.scope.id);
			document.getElementById('bkc-filter-saved').value = String((data.scope || {}).id || '');
			applyFilters();
		} catch (e) {
			document.getElementById('bkc-save-filter-error').textContent = e.message || t('Could not save the filter.');
		}
	});

	document.getElementById('bkc-delete-filter')?.addEventListener('click', async function () {
		var id = parseInt(document.getElementById('bkc-filter-saved').value, 10);
		if (!id) return;
		try {
			await B.api('/api/v1/scopes/' + id, { method: 'DELETE' });
			setStatus(t('Saved filter deleted.'));
			scopeId = 0;
			await loadScopes();
			document.getElementById('bkc-filter-saved').value = '';
			await loadBooks(true);
		} catch (e) { setStatus(e.message); }
	});

	/* ---------------- upload from this device ---------------- */

	function setUploadStatus(msg) {
		var el = document.getElementById('bkc-upload-status');
		if (el) { el.textContent = msg || ''; }
	}

	var uploadDocks = [];
	function reviewKey() {
		var lib = libraries[0];
		return 'bkc-upload-review-' + (lib ? lib.id : 'x');
	}
	async function loadUploadDocks() {
		try { uploadDocks = (await B.api('/api/v1/docks')).docks || []; } catch (e) { uploadDocks = []; }
		var select = document.getElementById('bkc-upload-dock');
		var review = document.getElementById('bkc-upload-review');
		var field = document.getElementById('bkc-upload-dock-field');
		if (!select || !review || !field) return;
		select.innerHTML = '';
		uploadDocks.forEach(function (dock) { select.appendChild(B.el('option', { value: String(dock.id), text: dock.name })); });
		review.disabled = uploadDocks.length === 0;
		var remembered = false;
		try { remembered = localStorage.getItem(reviewKey()) === '1'; } catch (e) { remembered = false; }
		review.checked = uploadDocks.length > 0 && remembered;
		field.hidden = !review.checked;
	}
	document.getElementById('bkc-upload-review')?.addEventListener('change', function (ev) {
		var field = document.getElementById('bkc-upload-dock-field');
		if (field) field.hidden = !ev.target.checked;
		try { localStorage.setItem(reviewKey(), ev.target.checked ? '1' : '0'); } catch (e) { /* private mode */ }
	});

	function uploadRow(kind, text) {
		var host = document.getElementById('bkc-upload-results');
		if (!host) return;
		host.appendChild(B.el('div', { className: 'bkc-item-row' }, [
			B.el('span', { text: text }),
			B.badge(kind === 'ok' ? t('Uploaded') : t('Failed'), kind === 'ok' ? 'success' : 'danger')
		]));
	}

	async function uploadFiles(fileList) {
		var files = Array.prototype.slice.call(fileList || []);
		if (!files.length) return;
		if (!libraries.length) { setUploadStatus(t('Add a library folder first.')); return; }
		var destination = libraries[0];
		var review = document.getElementById('bkc-upload-review');
		var dockSelect = document.getElementById('bkc-upload-dock');
		var useDock = !!(review && review.checked && dockSelect && dockSelect.value);
		var host = document.getElementById('bkc-upload-results');
		if (host) host.innerHTML = '';
		var ok = 0; var failed = 0; var stopped = false;
		for (var i = 0; i < files.length; i++) {
			var file = files[i];
			setUploadStatus(t('Uploading') + ' ' + (i + 1) + ' / ' + files.length + ' · ' + file.name);
			var fd = new FormData();
			fd.append('file', file, file.name);
			if (useDock) {
				fd.append('dockId', dockSelect.value);
			} else {
				fd.append('destinationFileId', String(destination.rootFileId));
			}
			var relative = file.webkitRelativePath || '';
			var dir = relative.indexOf('/') !== -1 ? relative.slice(0, relative.lastIndexOf('/')) : '';
			if (dir) fd.append('relativePath', dir);
			try {
				await B.api('/api/v1/books/upload', { method: 'POST', body: fd });
				ok++;
				uploadRow('ok', file.name);
			} catch (e) {
				failed++;
				uploadRow('fail', file.name + ' · ' + (e.message || t('Could not upload the file.')));
				if (e.status === 429) { stopped = true; break; }
			}
		}
		setUploadStatus((stopped
			? t('Upload limit reached. Uploaded so far:') + ' ' + ok + '. ' + t('Try the rest in a minute.')
			: t('Upload finished:') + ' ' + ok + ' ' + t('uploaded,') + ' ' + failed + ' ' + t('failed.'))
			+ ' ' + t('Destination:') + ' ' + (destination.name || t('Library')));
		if (useDock) {
			if (ok) { setUploadStatus(t('Uploaded to the dock for review.')); }
		} else if (ok) {
			setUploadStatus(t('Indexing uploaded books…'));
			try { await B.api('/api/v1/libraries/' + destination.id + '/scan', { method: 'POST' }); } catch (e) { /* the library can be scanned later */ }
			await loadBooks(true);
		}
		var input = document.getElementById('bkc-upload-input');
		var folderInput = document.getElementById('bkc-upload-folder-input');
		if (input) input.value = '';
		if (folderInput) folderInput.value = '';
	}

	document.getElementById('bkc-upload-files')?.addEventListener('click', function () {
		if (!libraries.length) { setUploadStatus(t('Add a library folder first.')); return; }
		document.getElementById('bkc-upload-input').click();
	});
	document.getElementById('bkc-upload-folder')?.addEventListener('click', function () {
		if (!libraries.length) { setUploadStatus(t('Add a library folder first.')); return; }
		document.getElementById('bkc-upload-folder-input').click();
	});
	document.getElementById('bkc-upload-input')?.addEventListener('change', function (ev) { uploadFiles(ev.target.files); });
	document.getElementById('bkc-upload-folder-input')?.addEventListener('change', function (ev) { uploadFiles(ev.target.files); });

	/* ---------------- Calibre library import ---------------- */

	var calibre = { folder: null, runId: 0 };
	function calibreStatus(msg) { B.setText('bkc-calibre-status', msg || ''); }
	function calibreReport(lines) {
		var host = document.getElementById('bkc-calibre-report');
		if (!host) return;
		host.innerHTML = '';
		(lines || []).forEach(function (line) {
			host.appendChild(B.el('div', { className: 'bkc-item-row' }, [B.el('span', { text: line })]));
		});
	}
	function calibrePayload() {
		return {
			sourceFolderId: calibre.folder ? calibre.folder.fileId : 0,
			libraryId: parseInt(document.getElementById('bkc-calibre-library').value, 10) || 0
		};
	}
	document.getElementById('bkc-calibre-open')?.addEventListener('click', function () {
		var select = document.getElementById('bkc-calibre-library');
		select.innerHTML = '';
		libraries.forEach(function (lib) { select.appendChild(B.el('option', { value: String(lib.id), text: lib.name })); });
		document.getElementById('bkc-calibre-dialog').showModal();
	});
	document.getElementById('bkc-calibre-pick')?.addEventListener('click', async function () {
		if (!window.CheckFilesPicker) { calibreStatus(t('The folder picker is not available. Reload the page and try again.')); return; }
		try {
			var picked = await window.CheckFilesPicker.pickFile({ appId: 'bookcheck', title: t('Choose a folder'), mimeTypes: ['httpd/unix-directory'] });
			if (!picked) return;
			calibre.folder = picked;
			document.getElementById('bkc-calibre-folder').textContent = picked.path || picked.name || ('#' + picked.fileId);
		} catch (e) { calibreStatus(t('Could not open the folder picker. Try again.')); }
	});
	document.getElementById('bkc-calibre-preview')?.addEventListener('click', async function () {
		if (!calibre.folder) { calibreStatus(t('Choose a folder first.')); return; }
		calibreStatus(t('Reading the Calibre library…'));
		try {
			var data = await B.api('/api/v1/calibre/preview', { method: 'POST', body: calibrePayload() });
			var c = data.counts || {};
			var lines = [t('Books found:') + ' ' + (c.total || 0) + ' · ' + t('Ready:') + ' ' + (c.ready || 0) + ' · ' + t('Skipped:') + ' ' + (c.skipped || 0)];
			Object.keys(data.reasons || {}).forEach(function (r) { lines.push(t('Skipped') + ': ' + r + ' (' + data.reasons[r] + ')'); });
			if (data.sqlite && !data.sqlite.used) {
				lines.push(t('metadata.db was not used') + ': ' + (data.sqlite.reason || '') + ' · ' + t('reading metadata.opf instead'));
			}
			if (data.customColumns && (data.customColumns.skipped || []).length) {
				lines.push(t('Custom columns left unchanged:') + ' ' + data.customColumns.skipped.join(', '));
			}
			lines.push(t('Source checksum') + ': ' + (data.checksumStable ? t('unchanged') : t('CHANGED')));
			calibreReport(lines);
			document.getElementById('bkc-calibre-start').disabled = (c.ready || 0) === 0;
			calibreStatus(t('Preview ready.'));
		} catch (e) { calibreStatus(e.message || t('The preview failed.')); }
	});
	async function calibreApplyLoop() {
		for (;;) {
			var data = await B.api('/api/v1/calibre/runs/' + calibre.runId + '/apply', { method: 'POST' });
			var run = data.run || {};
			calibreStatus(t('Importing…') + ' ' + (run.cursor || 0));
			if (!run.hasMore) {
				var c = run.counts || {};
				calibreReport([
					t('Imported:') + ' ' + (c.imported || 0) + ' · ' + t('Updated:') + ' ' + (c.updated || 0) + ' · ' + t('Skipped:') + ' ' + (c.skipped || 0) + ' · ' + t('Errors:') + ' ' + (c.errors || 0),
					t('Source checksum') + ': ' + ((run.config && run.config.checksumStable) ? t('unchanged') : t('CHANGED'))
				]);
				calibreStatus(t('Import finished.'));
				document.getElementById('bkc-calibre-continue').hidden = true;
				document.getElementById('bkc-calibre-cancel').hidden = true;
				document.getElementById('bkc-calibre-start').disabled = false;
				return;
			}
			document.getElementById('bkc-calibre-continue').hidden = false;
			document.getElementById('bkc-calibre-cancel').hidden = false;
			return;
		}
	}
	document.getElementById('bkc-calibre-start')?.addEventListener('click', async function () {
		calibreStatus(t('Starting…'));
		try {
			var data = await B.api('/api/v1/calibre/runs', { method: 'POST', body: calibrePayload() });
			calibre.runId = data.run.id;
			document.getElementById('bkc-calibre-start').disabled = true;
			await calibreApplyLoop();
		} catch (e) { calibreStatus(e.message || t('The import failed.')); }
	});
	document.getElementById('bkc-calibre-continue')?.addEventListener('click', function () {
		calibreApplyLoop().catch(function (e) { calibreStatus(e.message || t('The import failed.')); });
	});
	document.getElementById('bkc-calibre-cancel')?.addEventListener('click', async function () {
		if (!calibre.runId) return;
		try {
			await B.api('/api/v1/calibre/runs/' + calibre.runId + '/cancel', { method: 'POST' });
			calibreStatus(t('Import cancelled.'));
		} catch (e) { calibreStatus(e.message || t('Could not cancel.')); }
		document.getElementById('bkc-calibre-continue').hidden = true;
		document.getElementById('bkc-calibre-cancel').hidden = true;
	});

	loadLibraries().then(function () { loadUploadDocks(); return Promise.all([loadBooks(true), loadFacets(), loadScopes()]); }).catch(function (e) {
		B.show('bkc-books-loading', false);
		B.setText('bkc-books-error-message', e.message);
		B.show('bkc-books-error', true);
	});
})();
