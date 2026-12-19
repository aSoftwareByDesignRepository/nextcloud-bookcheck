(function () {
	'use strict';
	var B = window.BKC; if (!B) return;
	var listEl = document.getElementById('bkc-requests-list');
	if (!listEl) return;

	var boot = B.boot || {};
	var isAdmin = !!boot.isAppAdmin;

	function t(s) { return B.t(s); }
	function $(id) { return document.getElementById(id); }
	function toast(kind, msg) { if (window.BKCToasts && window.BKCToasts[kind]) window.BKCToasts[kind](msg); }
	function openDialog(id) { var d = $(id); if (d && d.showModal) d.showModal(); }
	function closeDialog(id) { var d = $(id); if (d && d.open) d.close(); }
	function setStatus(msg) { var n = $('bkc-requests-status'); if (n) n.textContent = msg || ''; }
	function focusStatus() { var n = $('bkc-requests-status'); if (n && typeof n.focus === 'function') n.focus(); }

	var state = { items: [], state: '', scope: 'mine', pending: null, fulfillId: null };

	var STATE_LABEL = {
		pending: 'Pending review',
		approved: 'Approved',
		searching: 'Searching',
		grabbed: 'Grabbed',
		downloading: 'Downloading',
		importing: 'Importing',
		needs_review: 'Needs review',
		available: 'Available',
		rejected: 'Rejected',
		cancelled: 'Cancelled',
		failed: 'Failed'
	};
	var STATE_VARIANT = {
		available: 'success', rejected: 'danger', cancelled: 'neutral', failed: 'danger',
		needs_review: 'warning', pending: 'info'
	};
	function stateLabel(s) {
		if (STATE_LABEL[s]) { return t(STATE_LABEL[s]); }
		return String(s || '').replace(/_/g, ' ');
	}
	function settled(s) { return s === 'available' || s === 'rejected' || s === 'cancelled'; }

	/* ---------------- load ---------------- */

	async function load() {
		B.show('bkc-requests-loading', true);
		B.show('bkc-requests-empty', false);
		B.show('bkc-requests-error', false);
		listEl.innerHTML = '';
		try {
			var params = '?scope=' + encodeURIComponent(state.scope) + (state.state ? '&state=' + encodeURIComponent(state.state) : '');
			var data = await B.api('/api/v1/requests' + params);
			state.items = data.requests || [];
			B.show('bkc-requests-loading', false);
			B.show('bkc-requests-empty', state.items.length === 0);
			state.items.forEach(function (r) { listEl.appendChild(requestCard(r)); });
		} catch (e) {
			B.show('bkc-requests-loading', false);
			B.setText('bkc-requests-error-message', e.message || t('Something went wrong. Try again.'));
			B.show('bkc-requests-error', true);
		}
	}

	function requestCard(r) {
		var badges = B.el('div', { className: 'bkc-row' }, [
			B.badge(stateLabel(r.state), STATE_VARIANT[r.state] || 'neutral'),
			B.badge(r.medium === 'audiobook' ? t('Audiobook') : t('E-book'), 'neutral'),
			B.badge(t('Followers:') + ' ' + (r.watcherCount || 0), 'neutral')
		]);
		var actions = B.el('div', { className: 'bkc-row' });
		function action(label, variant, onClick, confirmText) {
			actions.appendChild(B.el('button', {
				type: 'button', className: 'bkc-btn bkc-btn--' + variant, text: t(label),
				onClick: function () {
					if (confirmText) { askConfirm(r, onClick, confirmText, variant === 'danger'); } else { onClick(); }
				}
			}));
		}
		if (!settled(r.state)) {
			if (r.watching && !r.isRequester) { action('Leave', 'secondary', function () { act(r, 'leave'); }); }
			if (!r.watching) { action('Join', 'secondary', function () { act(r, 'join'); }); }
			if (r.isRequester) { action('Cancel request', 'danger', function () { act(r, 'cancel'); }, 'Cancel this request? It stops being followed and cannot be reopened.'); }
		}
		if (isAdmin) {
			if (r.state === 'pending') {
				action('Approve', 'primary', function () { act(r, 'approve'); });
				action('Reject', 'danger', function () { act(r, 'reject'); }, 'Reject this request? The requester is told it was declined.');
			}
			if (['approved', 'importing', 'needs_review'].indexOf(r.state) !== -1) {
				action('Fulfill', 'primary', function () { openFulfill(r); });
			}
			if (settled(r.state)) {
				action('Delete', 'danger', function () { act(r, 'destroy'); }, 'Delete this settled request for everyone? This cannot be undone.');
			}
		}

		var info = B.el('div', { className: 'bkc-media-row__main' }, [
			B.el('div', { className: 'bkc-row' }, [
				B.el('strong', { text: r.title }),
				r.author ? B.el('span', { className: 'bkc-muted', text: '· ' + r.author }) : null
			]),
			badges,
			r.note ? B.el('p', { className: 'bkc-muted bkc-mt-0', text: r.note }) : null,
			r.moderatorNote ? B.el('p', { className: 'bkc-muted bkc-mt-0', text: t('Moderator note:') + ' ' + r.moderatorNote }) : null,
			r.bookId ? B.el('a', { href: OC.generateUrl('/apps/bookcheck/book/' + r.bookId), text: t('Open the book') }) : null
		]);
		return B.el('div', { className: 'bkc-list-item', role: 'listitem' }, [
			B.el('div', { className: 'bkc-media-row' }, [info, actions])
		]);
	}

	async function act(r, action, extra) {
		setStatus(t('Working…'));
		try {
			var path = '/api/v1/requests/' + r.id + (action === 'destroy' ? '' : '/' + action);
			var method = action === 'destroy' ? 'DELETE' : 'POST';
			await B.api(path, { method: method, body: extra || {} });
			var done = { join: 'You now follow this request.', leave: 'You no longer follow this request.', cancel: 'Request cancelled.', approve: 'Request approved.', reject: 'Request rejected.', destroy: 'Request deleted.' };
			setStatus(t(done[action] || 'Done.'));
			toast('success', t(done[action] || 'Done.'));
			await load();
		} catch (e) {
			setStatus(e.message || t('Something went wrong.'));
			toast('error', e.message || t('Something went wrong.'));
		}
		focusStatus();
	}

	/* ---------------- confirm dialog ---------------- */

	function askConfirm(r, run, text, danger) {
		state.pending = run;
		$('bkc-request-confirm-text').textContent = t(text);
		$('bkc-request-confirm-error').textContent = '';
		var ok = $('bkc-request-confirm-ok');
		ok.className = 'bkc-btn bkc-btn--' + (danger ? 'danger' : 'primary');
		openDialog('bkc-request-confirm-dialog');
	}

	$('bkc-request-confirm-ok')?.addEventListener('click', function () {
		var run = state.pending;
		closeDialog('bkc-request-confirm-dialog');
		state.pending = null;
		if (run) { run(); }
	});

	/* ---------------- fulfill dialog ---------------- */

	async function openFulfill(r) {
		state.fulfillId = r.id;
		var select = $('bkc-request-fulfill-book');
		select.innerHTML = '';
		$('bkc-request-fulfill-error').textContent = '';
		select.appendChild(B.el('option', { value: '', text: t('Loading…') }));
		openDialog('bkc-request-fulfill-dialog');
		try {
			var data = await B.api('/api/v1/books?limit=200');
			select.innerHTML = '';
			var books = data.books || [];
			if (!books.length) { select.appendChild(B.el('option', { value: '', text: t('Add a book to your library first.') })); return; }
			books.forEach(function (b) { select.appendChild(B.el('option', { value: String(b.id), text: b.title || t('Untitled') })); });
		} catch (e) {
			$('bkc-request-fulfill-error').textContent = e.message || t('Could not load books.');
		}
	}

	$('bkc-request-fulfill-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var bookId = $('bkc-request-fulfill-book').value;
		if (!bookId) { $('bkc-request-fulfill-error').textContent = t('Choose a book.'); return; }
		var id = state.fulfillId;
		closeDialog('bkc-request-fulfill-dialog');
		var r = state.items.filter(function (x) { return x.id === id; })[0] || { id: id };
		await act(r, 'close', { bookId: Number(bookId) });
	});

	/* ---------------- create ---------------- */

	function openCreate() {
		$('bkc-request-create-form').reset();
		$('bkc-request-language').value = document.documentElement.lang || 'en';
		$('bkc-request-title-error').textContent = '';
		$('bkc-request-create-error').textContent = '';
		openDialog('bkc-request-create-dialog');
	}
	$('bkc-new-request')?.addEventListener('click', openCreate);
	$('bkc-new-request-empty')?.addEventListener('click', openCreate);

	$('bkc-request-create-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var title = $('bkc-request-title').value.trim();
		if (!title) {
			$('bkc-request-title-error').textContent = t('Enter the title of the book you are looking for.');
			$('bkc-request-title').focus();
			return;
		}
		$('bkc-request-title-error').textContent = '';
		try {
			await B.api('/api/v1/requests', { method: 'POST', body: {
				title: title,
				author: $('bkc-request-author').value.trim(),
				isbn: $('bkc-request-isbn').value.trim(),
				medium: $('bkc-request-medium').value,
				language: $('bkc-request-language').value.trim() || 'en',
				note: $('bkc-request-note').value.trim()
			} });
			closeDialog('bkc-request-create-dialog');
			toast('success', t('Request sent.'));
			await load();
			focusStatus();
		} catch (e) { $('bkc-request-create-error').textContent = e.message || t('Could not send the request.'); }
	});

	/* ---------------- filters ---------------- */

	var stateSelect = $('bkc-requests-state');
	if (stateSelect) {
		((B.boot && B.boot.requestStates) || Object.keys(STATE_LABEL)).forEach(function (key) {
			stateSelect.appendChild(B.el('option', { value: key, text: stateLabel(key) }));
		});
	}
	var filterForm = $('bkc-requests-filter');
	if (filterForm) {
		filterForm.addEventListener('submit', function (ev) {
			ev.preventDefault();
			state.state = stateSelect ? stateSelect.value : '';
			var scope = $('bkc-requests-scope');
			state.scope = scope ? scope.value : 'mine';
			load();
		});
		filterForm.addEventListener('reset', function () {
			setTimeout(function () { state.state = ''; state.scope = 'mine'; load(); }, 0);
		});
		[stateSelect, $('bkc-requests-scope')].forEach(function (el) {
			if (el) { el.addEventListener('change', function () { filterForm.requestSubmit ? filterForm.requestSubmit() : filterForm.dispatchEvent(new Event('submit', { cancelable: true })); }); }
		});
	}

	$('bkc-requests-retry')?.addEventListener('click', load);
	document.querySelectorAll('[data-bkc-close]').forEach(function (btn) {
		btn.addEventListener('click', function () { var d = btn.closest('dialog'); if (d && d.open) d.close(); });
	});
	load();
})();
