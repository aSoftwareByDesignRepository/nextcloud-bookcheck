(function () {
	'use strict';
	var B = window.BKC; if (!B) return;
	var listEl = document.getElementById('bkc-collections-list');
	if (!listEl) return;

	function t(s) { return B.t(s); }
	function toast(kind, msg) { if (window.BKCToasts && window.BKCToasts[kind]) window.BKCToasts[kind](msg); }
	function $(id) { return document.getElementById(id); }
	function openDialog(id) { var d = $(id); if (d && d.showModal) d.showModal(); }
	function closeDialog(id) { var d = $(id); if (d && d.open) d.close(); }
	function setStatus(msg) { var n = $('bkc-collections-status'); if (n) n.textContent = msg || ''; }

	var state = {
		collections: [],
		current: null,
		grantPrincipal: null,
		transferPrincipal: null
	};
	var initialCollectionId = parseInt((B.boot && B.boot.collectionId) || 0, 10)
		|| parseInt(new URLSearchParams(window.location.search).get('collection') || 0, 10)
		|| 0;
	var preselected = false;

	function collectionsUrl(id) {
		return OC.generateUrl('/apps/bookcheck/collections' + (id ? '/' + id : ''));
	}

	document.querySelectorAll('[data-bkc-close]').forEach(function (btn) {
		btn.addEventListener('click', function () { var d = btn.closest('dialog'); if (d && d.open) d.close(); });
	});

	/* ---------------- list ---------------- */

	async function loadList() {
		B.show('bkc-collections-loading', true);
		B.show('bkc-collections-empty', false);
		B.show('bkc-collections-error', false);
		listEl.innerHTML = '';
		try {
			var data = await B.api('/api/v1/collections');
			state.collections = data.collections || [];
			B.show('bkc-collections-loading', false);
			B.show('bkc-collections-empty', state.collections.length === 0);
			state.collections.forEach(function (c) { listEl.appendChild(collectionCard(c)); });
			if (initialCollectionId && !preselected) { preselected = true; openCollection(initialCollectionId); }
		} catch (e) {
			B.show('bkc-collections-loading', false);
			B.setText('bkc-collections-error-message', e.message || t('Something went wrong. Try again.'));
			B.show('bkc-collections-error', true);
		}
	}

	function collectionCard(c) {
		return B.el('article', { className: 'bkc-collection-card' }, [
			B.el('h3', { className: 'bkc-card__title', text: c.name }),
			c.description ? B.el('p', { className: 'bkc-muted', text: c.description }) : null,
			B.el('div', { className: 'bkc-row' }, [
				B.badge(roleLabel(c.role), c.role === 'owner' ? 'neutral' : 'info'),
				B.el('span', { className: 'bkc-muted', text: B.plural('%n book', '%n books', c.visibleItemCount || 0) })
			]),
			B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--secondary', text: t('Open'), onClick: function () { openCollection(c.id); } })
		]);
	}

	function roleLabel(role) {
		return role === 'owner' ? t('Owner') : role === 'curator' ? t('Curator') : role === 'viewer' ? t('Viewer') : t('No access');
	}

	/* ---------------- detail ---------------- */

	async function openCollection(id) {
		if (!id) return;
		try {
			var data = await B.api('/api/v1/collections/' + id);
			state.current = data.collection;
			history.replaceState(null, '', collectionsUrl(id));
			renderDetail();
			$('bkc-collection-detail').hidden = false;
			$('bkc-collection-detail').scrollIntoView({ block: 'nearest', behavior: 'smooth' });
			// Keyboard users land on the detail they just opened, not back at the list top.
			var heading = $('bkc-collection-name');
			if (heading && typeof heading.focus === 'function') { heading.focus(); }
		} catch (e) {
			toast('error', e.message);
			closeDetail();
		}
	}

	function closeDetail() {
		state.current = null;
		$('bkc-collection-detail').hidden = true;
		history.replaceState(null, '', collectionsUrl(0));
		var opener = listEl.querySelector('.bkc-collection-card .bkc-btn') || document.getElementById('bkc-new-collection');
		if (opener && typeof opener.focus === 'function') { opener.focus(); }
	}

	function renderDetail() {
		var c = state.current;
		if (!c) return;
		var isOwner = c.role === 'owner';
		$('bkc-collection-name').textContent = c.name;
		$('bkc-collection-description').textContent = c.description || '';
		$('bkc-collection-description').hidden = !c.description;
		var badges = $('bkc-collection-badges');
		badges.innerHTML = '';
		badges.appendChild(B.badge(roleLabel(c.role), c.role === 'owner' ? 'neutral' : 'info'));
		badges.appendChild(B.badge(c.visibility === 'shared' ? t('Shared') : t('Private'), c.visibility === 'shared' ? 'info' : 'neutral'));
		badges.appendChild(B.badge(B.plural('%n book', '%n books', (c.items || []).length), 'neutral'));

		$('bkc-collection-edit').hidden = !c.canEdit;
		$('bkc-collection-visibility').hidden = !isOwner;
		$('bkc-collection-visibility').textContent = c.visibility === 'shared' ? t('Make private') : t('Share');
		$('bkc-collection-kobo').hidden = !isOwner;
		$('bkc-collection-kobo').textContent = c.syncKobo ? t('Stop syncing to Kobo') : t('Sync to Kobo');
		$('bkc-collection-kobo').setAttribute('aria-pressed', c.syncKobo ? 'true' : 'false');
		$('bkc-collection-transfer').hidden = !isOwner;
		$('bkc-collection-delete').hidden = !isOwner;
		$('bkc-collection-leave').hidden = isOwner;
		$('bkc-collection-grants-section').hidden = !isOwner;

		var itemsEl = $('bkc-collection-items');
		itemsEl.innerHTML = '';
		var items = c.items || [];
		$('bkc-collection-items-empty').hidden = items.length > 0;
		items.forEach(function (item) {
			var row = B.el('div', { className: 'bkc-item-row' }, [
				B.el('div', {}, [
					B.el('a', { href: OC.generateUrl('/apps/bookcheck/book/' + item.bookId), text: item.title }),
					B.el('div', { className: 'bkc-muted', text: (item.authors || []).join(', ') || (item.format || '').toUpperCase() })
				])
			]);
			if (c.canEdit) {
				row.appendChild(B.el('button', {
					type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Remove'),
					onClick: async function () {
						try {
							var data = await B.api('/api/v1/collections/' + c.id + '/items/' + item.fileId, { method: 'DELETE' });
							state.current = data.collection;
							renderDetail();
							await loadList();
							toast('success', t('Removed from collection.'));
						} catch (e) { toast('error', e.message); }
					}
				}));
			}
			itemsEl.appendChild(row);
		});

		var grantsEl = $('bkc-collection-grants');
		grantsEl.innerHTML = '';
		$('bkc-collection-grants-disabled').hidden = !!c.sharingEnabled;
		$('bkc-collection-add-grant').disabled = !c.sharingEnabled || !c.canShare;
		(c.grants || []).forEach(function (g) {
			grantsEl.appendChild(B.el('div', { className: 'bkc-item-row' }, [
				B.el('div', {}, [
					B.el('strong', { text: g.principalId }),
					B.el('div', { className: 'bkc-muted', text: principalLabel(g.principalType) })
				]),
				B.el('div', { className: 'bkc-row' }, [
					B.badge(roleLabel(g.role), 'info'),
					B.el('button', {
						type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Remove'),
						onClick: async function () {
							try {
								var data = await B.api('/api/v1/collections/' + c.id + '/grants/' + g.id, { method: 'DELETE' });
								state.current = data.collection;
								renderDetail();
								toast('success', t('Access removed.'));
							} catch (e) { toast('error', e.message); }
						}
					})
				])
			]));
		});
		if (!(c.grants || []).length) {
			grantsEl.appendChild(B.el('p', { className: 'bkc-muted', text: t('Only you can see this collection.') }));
		}
	}

	function principalLabel(type) {
		return type === 'group' ? t('Group') : type === 'circle' ? t('Circle') : t('Person');
	}

	/* ---------------- create / edit ---------------- */

	$('bkc-collection-kobo')?.addEventListener('click', async function () {
		var c = state.current;
		if (!c) return;
		try {
			var data = await B.api('/api/v1/collections/' + c.id, { method: 'PUT', body: { syncKobo: !c.syncKobo } });
			state.current = data.collection;
			renderDetail();
			await loadList();
			toast('success', data.collection.syncKobo ? t('This collection syncs to Kobo.') : t('This collection no longer syncs to Kobo.'));
		} catch (e) { toast('error', e.message); }
	});

	$('bkc-new-collection')?.addEventListener('click', function () { $('bkc-collection-create-form').reset(); $('bkc-collection-create-error').textContent = ''; openDialog('bkc-collection-create-dialog'); });
	$('bkc-new-collection-empty')?.addEventListener('click', function () { $('bkc-collection-create-form').reset(); $('bkc-collection-create-error').textContent = ''; openDialog('bkc-collection-create-dialog'); });
	$('bkc-collections-retry')?.addEventListener('click', loadList);

	$('bkc-collection-create-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var name = $('bkc-collection-new-name').value.trim();
		var description = $('bkc-collection-new-description').value.trim();
		try {
			var data = await B.api('/api/v1/collections', { method: 'POST', body: { name: name, description: description || null } });
			closeDialog('bkc-collection-create-dialog');
			toast('success', t('Collection created.'));
			await loadList();
			openCollection(data.collection.id);
		} catch (e) { $('bkc-collection-create-error').textContent = e.message || t('Could not create the collection.'); }
	});

	$('bkc-collection-edit')?.addEventListener('click', function () {
		var c = state.current; if (!c) return;
		$('bkc-collection-edit-name').value = c.name;
		$('bkc-collection-edit-description').value = c.description || '';
		$('bkc-collection-edit-error').textContent = '';
		openDialog('bkc-collection-edit-dialog');
	});

	$('bkc-collection-edit-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var c = state.current; if (!c) return;
		try {
			var data = await B.api('/api/v1/collections/' + c.id, { method: 'PUT', body: {
				name: $('bkc-collection-edit-name').value.trim(),
				description: $('bkc-collection-edit-description').value.trim() || null
			} });
			state.current = data.collection;
			closeDialog('bkc-collection-edit-dialog');
			renderDetail();
			await loadList();
			toast('success', t('Collection saved.'));
		} catch (e) { $('bkc-collection-edit-error').textContent = e.message || t('Could not save the collection.'); }
	});

	/* ---------------- visibility / delete / leave ---------------- */

	$('bkc-collection-visibility')?.addEventListener('click', async function () {
		var c = state.current; if (!c) return;
		var next = c.visibility === 'shared' ? 'private' : 'shared';
		try {
			var data = await B.api('/api/v1/collections/' + c.id, { method: 'PUT', body: { visibility: next } });
			state.current = data.collection;
			renderDetail();
			await loadList();
			toast('success', next === 'shared' ? t('Collection is shared.') : t('Collection is private.'));
		} catch (e) { toast('error', e.message); }
	});

	$('bkc-collection-delete')?.addEventListener('click', function () { openDialog('bkc-collection-delete-dialog'); });
	$('bkc-collection-delete-confirm')?.addEventListener('click', async function () {
		var c = state.current; if (!c) return;
		closeDialog('bkc-collection-delete-dialog');
		try {
			await B.api('/api/v1/collections/' + c.id, { method: 'DELETE' });
			closeDetail();
			await loadList();
			toast('success', t('Collection deleted.'));
		} catch (e) { toast('error', e.message); }
	});

	$('bkc-collection-leave')?.addEventListener('click', async function () {
		var c = state.current; if (!c) return;
		try {
			await B.api('/api/v1/collections/' + c.id + '/leave', { method: 'POST' });
			closeDetail();
			await loadList();
			toast('success', t('You left the collection.'));
		} catch (e) { toast('error', e.message); }
	});

	$('bkc-collection-close')?.addEventListener('click', closeDetail);

	/* ---------------- add books ---------------- */

	$('bkc-collection-add-books')?.addEventListener('click', async function () {
		var c = state.current; if (!c) return;
		var host = $('bkc-collection-add-books-list');
		$('bkc-collection-add-books-error').textContent = '';
		host.innerHTML = '';
		host.appendChild(B.el('p', { className: 'bkc-muted', text: t('Loading books…') }));
		openDialog('bkc-collection-add-books-dialog');
		try {
			var data = await B.api('/api/v1/books?limit=200');
			var existing = {};
			(c.items || []).forEach(function (item) { existing[String(item.fileId)] = true; });
			var books = (data.books || []).filter(function (b) { return !existing[String(b.fileId)]; });
			host.innerHTML = '';
			if (!books.length) {
				host.appendChild(B.el('p', { className: 'bkc-muted', text: t('Every book you can access is already in this collection.') }));
				return;
			}
			books.forEach(function (b) {
				host.appendChild(B.el('label', { className: 'bkc-check bkc-list-item', role: 'listitem' }, [
					B.el('input', { type: 'checkbox', name: 'fileId', value: String(b.fileId) }),
					B.el('span', {}, [
						B.el('span', { text: b.title || t('Untitled') }),
						B.el('span', { className: 'bkc-muted', text: ' · ' + ((b.authors || []).join(', ') || String(b.format || '').toUpperCase()) })
					])
				]));
			});
		} catch (e) {
			host.innerHTML = '';
			$('bkc-collection-add-books-error').textContent = e.message || t('Could not load books.');
		}
	});

	$('bkc-collection-add-books-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var c = state.current; if (!c) return;
		var ids = Array.prototype.slice.call(document.querySelectorAll('#bkc-collection-add-books-list input[name="fileId"]:checked'))
			.map(function (input) { return Number(input.value); });
		if (!ids.length) { $('bkc-collection-add-books-error').textContent = t('Select at least one book.'); return; }
		var button = $('bkc-collection-add-books-submit');
		button.disabled = true;
		var ok = 0; var failed = 0;
		for (var i = 0; i < ids.length; i++) {
			try { await B.api('/api/v1/collections/' + c.id + '/items', { method: 'POST', body: { fileId: ids[i] } }); ok++; }
			catch (e) { failed++; }
		}
		button.disabled = false;
		closeDialog('bkc-collection-add-books-dialog');
		toast(ok ? 'success' : 'error', t('Added:') + ' ' + ok + (failed ? ' · ' + t('Failed:') + ' ' + failed : ''));
		await openCollection(c.id);
		await loadList();
	});

	/* ---------------- principal combobox ---------------- */

	function bindPrincipalSearch(opts) {
		var input = $(opts.inputId);
		var results = $(opts.resultsId);
		var selectedEl = $(opts.selectedId);
		var seq = 0;
		var timer = null;
		var items = [];
		var active = -1;

		function close() { results.innerHTML = ''; results.hidden = true; input.setAttribute('aria-expanded', 'false'); active = -1; }
		function row(text, cls) { return B.el('div', { className: 'bkc-picker__result ' + (cls || ''), role: 'option', text: text }); }
		// Display names are not unique in a Nextcloud directory; disambiguate
		// only the colliding ones with their id so the list stays calm.
		function labelOf(item) {
			var dup = items.filter(function (x) { return x.label === item.label; }).length > 1;
			return item.label + ' · ' + principalLabel(item.type) + (dup ? ' (' + item.id + ')' : '');
		}
		function render() {
			results.innerHTML = '';
			results.hidden = false;
			input.setAttribute('aria-expanded', 'true');
			if (!items.length) { results.appendChild(row(t('No matching people or groups found.'), 'bkc-picker__empty')); return; }
			items.forEach(function (item, i) {
				var r = row(labelOf(item), i === active ? 'is-active' : '');
				r.setAttribute('aria-selected', i === active ? 'true' : 'false');
				r.addEventListener('mousedown', function (ev) { ev.preventDefault(); choose(item); });
				results.appendChild(r);
			});
		}
		function choose(item) {
			var text = labelOf(item);
			opts.onSelect(item);
			selectedEl.textContent = text;
			input.value = '';
			items = [];
			close();
		}
		async function search(q) {
			var my = ++seq;
			results.innerHTML = '';
			results.hidden = false;
			input.setAttribute('aria-expanded', 'true');
			results.appendChild(row(t('Searching…'), 'bkc-picker__empty'));
			try {
				var data = await B.api('/api/v1/collections/principals?search=' + encodeURIComponent(q));
				if (my !== seq) return; // stale response never repopulates
				items = (data.principals || []).filter(function (p) { return !opts.types || opts.types.indexOf(p.type) !== -1; });
				active = items.length ? 0 : -1;
				render();
			} catch (e) {
				if (my !== seq) return;
				items = [];
				results.innerHTML = '';
				results.hidden = false;
				results.appendChild(row(t('Could not search. Check your connection and try again.'), 'bkc-picker__empty'));
			}
		}
		input.addEventListener('input', function () {
			var q = input.value.trim();
			clearTimeout(timer);
			if (!q) { seq++; items = []; close(); return; }
			timer = setTimeout(function () { search(q); }, 250);
		});
		input.addEventListener('keydown', function (ev) {
			if (ev.key === 'Escape') { close(); return; }
			if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
				if (!items.length) return;
				ev.preventDefault();
				active = (active + (ev.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
				render();
				return;
			}
			if (ev.key === 'Enter') {
				ev.preventDefault();
				if (items.length) choose(items[Math.max(0, active)]);
			}
		});
		input.addEventListener('blur', function () { setTimeout(close, 120); });
		opts.onReset = function () { selectedEl.textContent = ''; input.value = ''; items = []; close(); };
		return opts;
	}

	var grantSearch = bindPrincipalSearch({ inputId: 'bkc-grant-search', resultsId: 'bkc-grant-results', selectedId: 'bkc-grant-selected', onSelect: function (item) { state.grantPrincipal = item; } });
	var transferSearch = bindPrincipalSearch({ inputId: 'bkc-transfer-search', resultsId: 'bkc-transfer-results', selectedId: 'bkc-transfer-selected', types: ['user'], onSelect: function (item) { state.transferPrincipal = item; } });

	/* ---------------- grants ---------------- */

	$('bkc-collection-add-grant')?.addEventListener('click', function () {
		state.grantPrincipal = null;
		grantSearch.onReset();
		$('bkc-grant-error').textContent = '';
		openDialog('bkc-collection-grant-dialog');
	});

	$('bkc-collection-grant-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var c = state.current; if (!c) return;
		if (!state.grantPrincipal) { $('bkc-grant-error').textContent = t('Choose a person or group first.'); return; }
		try {
			var data = await B.api('/api/v1/collections/' + c.id + '/grants', { method: 'POST', body: {
				principalType: state.grantPrincipal.type,
				principalId: state.grantPrincipal.id,
				role: $('bkc-grant-role').value
			} });
			state.current = data.collection;
			closeDialog('bkc-collection-grant-dialog');
			renderDetail();
			toast('success', t('Collection shared.'));
		} catch (e) { $('bkc-grant-error').textContent = e.message || t('Could not share the collection.'); }
	});

	/* ---------------- transfer ---------------- */

	$('bkc-collection-transfer')?.addEventListener('click', function () {
		state.transferPrincipal = null;
		transferSearch.onReset();
		$('bkc-transfer-error').textContent = '';
		openDialog('bkc-collection-transfer-dialog');
	});

	$('bkc-collection-transfer-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var c = state.current; if (!c) return;
		if (!state.transferPrincipal) { $('bkc-transfer-error').textContent = t('Choose a person first.'); return; }
		try {
			await B.api('/api/v1/collections/' + c.id + '/transfer', { method: 'POST', body: { targetUserId: state.transferPrincipal.id } });
			closeDialog('bkc-collection-transfer-dialog');
			closeDetail();
			await loadList();
			toast('success', t('Ownership transferred.'));
		} catch (e) { $('bkc-transfer-error').textContent = e.message || t('Could not transfer the collection.'); }
	});

	loadList();
})();
