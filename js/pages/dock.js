/**
 * FM-03 Library Dock page: review queue, file/apply/retry/discard and
 * duplicate resolution. Server state is the only truth; every action reloads.
 */
(function () {
	'use strict';
	var B = window.BKC;
	if (!B || !document.getElementById('bkc-dock-items')) return;

	var $ = function (id) { return document.getElementById(id); };
	var t = B.t;
	var state = { docks: [], dockId: 0, status: 'all', query: '', items: [], resolveId: 0, manager: false };

	function status(text) { B.setText('bkc-dock-status', text || ''); }
	function show(id, on) { B.show(id, on); }

	function reasonLabel(reason) {
		var labels = {
			low_match: t('Low match score'),
			already_in_library: t('Already in your library'),
			format_not_allowed: t('Format not allowed'),
			layout_mismatch: t('Does not fit this library'),
			path_taken: t('A file with this name already exists'),
			no_destination: t('No destination folder'),
			folder_removed: t('The dock folder is gone'),
			waiting_for_manager: t('Waiting for a library manager'),
			parser_error: t('Could not read this file')
		};
		return labels[reason] || reason || '';
	}

	function statusLabel(s) {
		var labels = { hold: t('On hold'), ready: t('Ready'), working: t('Working'), error: t('Error'), filed: t('Filed'), discarded: t('Discarded') };
		return labels[s] || s;
	}

	async function loadDocks() {
		try {
			var data = await B.api('/api/v1/docks');
			state.docks = data.docks || [];
		} catch (e) {
			state.docks = [];
		}
		var select = $('bkc-dock-select');
		select.innerHTML = '';
		state.docks.forEach(function (dock) {
			select.appendChild(B.el('option', { value: String(dock.id), text: dock.name }));
		});
		if (state.docks.length) {
			state.dockId = state.docks.some(function (d) { return d.id === state.dockId; }) ? state.dockId : state.docks[0].id;
			select.value = String(state.dockId);
		}
		select.hidden = state.docks.length < 2;
	}

	async function loadItems() {
		show('bkc-dock-error', false);
		if (!state.dockId) {
			show('bkc-dock-empty', true);
			$('bkc-dock-empty-title').textContent = t('No dock yet');
			$('bkc-dock-empty-text').textContent = t('Create a dock in the settings, then drop files into its folder.');
			$('bkc-dock-items').innerHTML = '';
			return;
		}
		try {
			var path = state.manager
				? '/api/v1/docks/manager/items?status=' + encodeURIComponent(state.status)
				: '/api/v1/docks/' + state.dockId + '/items?status=' + encodeURIComponent(state.status) + '&q=' + encodeURIComponent(state.query);
			var data = await B.api(path);
			state.items = data.items || [];
			renderItems();
		} catch (e) {
			show('bkc-dock-error', true);
			$('bkc-dock-error-message').textContent = e.message || t('Something went wrong. Try again.');
		}
	}

	function itemTitle(item) {
		var selected = item.selected || {};
		var merged = (item.metadata || {}).merged || {};
		return selected.title || merged.title || item.name;
	}

	function renderItems() {
		var list = $('bkc-dock-items');
		list.innerHTML = '';
		show('bkc-dock-empty', state.items.length === 0);
		if (!state.items.length) {
			$('bkc-dock-empty-title').textContent = t('Nothing in the dock');
			$('bkc-dock-empty-text').textContent = t('Drop book files into the dock folder and scan.');
			return;
		}
		state.items.forEach(function (item) {
			var actions = [];
			if (state.manager) {
				actions.push(button(t('File for this user'), 'bkc-btn--primary', function () { actManager(item.id); }));
			} else if (item.status !== 'filed' && item.status !== 'discarded') {
				actions.push(button(t('File'), 'bkc-btn--primary', function () { act(item.id, 'file'); }));
				actions.push(button(t('Apply metadata'), 'bkc-btn--secondary', function () { act(item.id, 'apply'); }));
				if (item.matchBookId) {
					actions.push(button(t('Resolve duplicate'), 'bkc-btn--secondary', function () { openResolve(item); }));
				}
				actions.push(button(t('Retry'), 'bkc-btn--secondary', function () { act(item.id, 'retry'); }));
				actions.push(button(t('Discard'), 'bkc-btn--danger', function () { act(item.id, 'discard'); }));
			}
			var details = [];
			if (state.manager && item.ownerId) details.push(t('Owner') + ': ' + item.ownerId + ' · ' + (item.dockName || t('Dock')));
			if (item.matchScore !== null) details.push(t('Match') + ' ' + item.matchScore + '%');
			if (item.holdReason) details.push(reasonLabel(item.holdReason));
			if (item.matchBook && item.matchBook.title) details.push(t('Matches') + ': ' + item.matchBook.title);
			if (item.error) details.push(item.error);
			list.appendChild(B.el('div', { className: 'bkc-item-row', role: 'listitem' }, [
				B.el('div', { className: 'bkc-item-row__main' }, [
					B.el('strong', { text: itemTitle(item) }),
					B.el('div', { className: 'bkc-muted', text: [item.format, statusLabel(item.status)].concat(details).join(' · ') }),
					B.el('div', { className: 'bkc-muted', text: item.name })
				]),
				B.el('div', { className: 'bkc-item-row__actions' }, actions)
			]));
		});
	}

	function button(label, variant, onClick) {
		return B.el('button', { type: 'button', className: 'bkc-btn ' + variant, text: label, onClick: onClick });
	}

	async function act(itemId, action) {
		status(t('Working…'));
		try {
			await B.api('/api/v1/dock-items/' + itemId + '/' + action, { method: 'POST' });
			status(t('Saved.'));
			await loadItems();
		} catch (e) {
			status(e.message || t('The dock action failed.'));
		}
	}

	async function actManager(itemId) {
		status(t('Working…'));
		try {
			var result = await B.api('/api/v1/dock-items/' + itemId + '/manager-file', { method: 'POST' });
			status(result.fileId ? t('Filed.') : t('A file with this name already exists'));
			await loadItems();
		} catch (e) {
			status(e.message || t('The dock action failed.'));
		}
	}

	function openResolve(item) {
		state.resolveId = item.id;
		$('bkc-resolve-book').textContent = item.matchBook && item.matchBook.title
			? t('Matched book:') + ' ' + item.matchBook.title
			: t('Matched book:') + ' #' + item.matchBookId;
		$('bkc-resolve-error').textContent = '';
		$('bkc-resolve-dialog').showModal();
	}

	$('bkc-resolve-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var chosen = document.querySelector('input[name="bkc-resolution"]:checked');
		var resolution = chosen ? chosen.value : 'add_format';
		if (resolution === 'open') {
			var item = state.items.filter(function (i) { return i.id === state.resolveId; })[0];
			if (item && item.matchBookId) window.location.href = OC.generateUrl('/apps/bookcheck/book/' + item.matchBookId);
			return;
		}
		try {
			await B.api('/api/v1/dock-items/' + state.resolveId + '/resolve', { method: 'POST', body: { resolution: resolution } });
			$('bkc-resolve-dialog').close();
			status(t('Saved.'));
			await loadItems();
		} catch (e) {
			$('bkc-resolve-error').textContent = e.message || t('Could not resolve the duplicate.');
		}
	});

	document.querySelectorAll('[data-bkc-close]').forEach(function (el) {
		el.addEventListener('click', function () { el.closest('dialog')?.close(); });
	});

	$('bkc-dock-select')?.addEventListener('change', function (ev) {
		state.dockId = parseInt(ev.target.value, 10) || 0;
		loadItems();
	});
	$('bkc-dock-tabs')?.addEventListener('click', function (ev) {
		var chip = ev.target.closest('[data-status]');
		if (!chip) return;
		state.status = chip.getAttribute('data-status');
		document.querySelectorAll('#bkc-dock-tabs [data-status]').forEach(function (c) {
			var active = c === chip;
			c.classList.toggle('is-active', active);
			c.setAttribute('aria-selected', active ? 'true' : 'false');
		});
		loadItems();
	});
	var searchTimer = null;
	$('bkc-dock-search')?.addEventListener('input', function (ev) {
		state.query = ev.target.value;
		clearTimeout(searchTimer);
		searchTimer = setTimeout(loadItems, 250);
	});
	$('bkc-dock-scan')?.addEventListener('click', async function () {
		if (!state.dockId) return;
		status(t('Scanning…'));
		try {
			var data = await B.api('/api/v1/docks/' + state.dockId + '/scan', { method: 'POST' });
			var s = data.scan || {};
			status(t('Scanned') + ' ' + s.scanned + ' · ' + t('added') + ' ' + s.added + ' · ' + t('filed') + ' ' + s.filed);
			await loadItems();
		} catch (e) {
			status(e.message || t('The scan failed.'));
		}
	});
	$('bkc-dock-retry')?.addEventListener('click', loadItems);
	$('bkc-dock-manager-toggle')?.addEventListener('click', function (ev) {
		state.manager = !state.manager;
		ev.currentTarget.setAttribute('aria-pressed', state.manager ? 'true' : 'false');
		ev.currentTarget.classList.toggle('bkc-btn--primary', state.manager);
		loadItems();
	});

	(async function () {
		await loadDocks();
		await loadItems();
	})();
})();
