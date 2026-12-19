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
		libsEl.innerHTML = '';
		if (libs.length === 0) {
			libsEl.appendChild(B.el('p', { className: 'bkc-muted', text: t('No library folders yet.') }));
			return libs;
		}
		libs.forEach(function (lib) {
			libsEl.appendChild(B.el('div', { className: 'bkc-list-item', role: 'listitem' }, [
				B.el('strong', { text: lib.name || t('Library') }),
				B.el('div', { className: 'bkc-row' }, [
					B.el('button', { className: 'bkc-btn bkc-btn--secondary', type: 'button', text: t('Scan now'), onClick: function () { scanLibrary(lib.id); } }),
					B.el('button', { className: 'bkc-btn bkc-btn--danger', type: 'button', text: t('Remove'), onClick: function () { askRemove(lib); } })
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
		var rows = (group.books || []).map(function (book) {
			return B.el('div', { className: 'bkc-item-row' }, [
				B.el('div', {}, [
					B.el('strong', { text: book.title || t('Untitled') }),
					B.el('div', { className: 'bkc-muted', text: (book.authors || []).join(', ') }),
					B.el('div', { className: 'bkc-row' }, [B.badge((book.format || '').toUpperCase(), 'neutral'), B.statusBadge(book.status)])
				]),
				B.el('div', { className: 'bkc-row' }, [
					B.el('a', { className: 'bkc-btn bkc-btn--secondary', href: OC.generateUrl('/apps/bookcheck/book/' + book.id), text: t('Open') }),
					B.el('button', {
						type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Remove'),
						onClick: async function () {
							try {
								await B.api('/api/v1/books/' + book.id, { method: 'DELETE' });
								document.getElementById('bkc-duplicates-status').textContent = t('Removed from BookCheck.');
								await loadDuplicates();
								await loadBooks(true);
							} catch (e) { document.getElementById('bkc-duplicates-status').textContent = e.message; }
						}
					})
				])
			]);
		});
		return B.el('div', { className: 'bkc-list-item' }, [
			B.el('h3', { className: 'bkc-card-title', text: group.title }),
			B.el('div', { className: 'bkc-list' }, rows)
		]);
	}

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

	loadLibraries().then(function () { return Promise.all([loadBooks(true), loadFacets(), loadScopes()]); }).catch(function (e) {
		B.show('bkc-books-loading', false);
		B.setText('bkc-books-error-message', e.message);
		B.show('bkc-books-error', true);
	});
})();
