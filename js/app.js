(function () {
	'use strict';
	var boot = {};
	try {
		boot = (window.OCP && OCP.InitialState && OCP.InitialState.loadState)
			? OCP.InitialState.loadState('bookcheck', 'boot') : {};
	} catch (e) { boot = {}; }

	function t(s) {
		return (window.t && window.t('bookcheck', s)) || s;
	}

	function esc(s) { return (s === null || s === undefined) ? '' : String(s); }

	/*
	 * Stable API error code -> human text. Raw codes never reach the screen
	 * (NFR-17 / AC-24-11): unknown codes collapse to the generic sentence.
	 */
	var ERROR_TEXT = {
		not_found: 'This item no longer exists, or you no longer have access to it.',
		validation_error: 'Please check the highlighted fields and try again.',
		request_forbidden: 'You do not have permission to do that.',
		conflict: 'Someone else changed this first. Reload the page and try again.',
		server_error: 'Something went wrong on the server. Please try again.',
		collection_forbidden: 'You do not have permission to do that.',
		agent_scope_denied: 'This connection is not allowed to do that.',
		agent_confirm_required: 'This action needs confirmation before it can run.',
		agent_dryrun_unsupported: 'This action cannot be previewed.',
		agent_rate_limited: 'Too many requests. Wait a moment and try again.',
		conversion_unavailable: 'Conversion is not available on this server.',
		conversion_format_unsupported: 'This format cannot be converted to the target format.',
		conversion_source_unavailable: 'The original file is no longer available.',
		conversion_source_too_large: 'This file is too large to convert.',
		conversion_drm_blocked: 'This book is protected by DRM and cannot be converted.',
		conversion_encrypted: 'This book is encrypted and cannot be converted.',
		conversion_timeout: 'The conversion took too long. Try again or choose another format.',
		conversion_failed: 'The conversion failed. The original file is unchanged.',
		conversion_output_invalid: 'The converted file could not be read. The original file is unchanged.',
		conversion_cancelled: 'The conversion was cancelled.',
		conversion_source_changed: 'The original file changed during conversion. Start it again.',
		conversion_queue_full: 'Too many conversions are waiting. Try again in a few minutes.',
		conversion_destination_not_writable: 'The destination folder is not writable.',
		conversion_calibre_folder_blocked: 'This folder belongs to a Calibre library and cannot be used as a destination.'
	};

	function errorText(err) {
		var data = err && err.data ? err.data : null;
		var code = data && typeof data.error === 'string' ? data.error : '';
		var message = data && typeof data.message === 'string' ? data.message.trim() : '';
		// A specific human sentence from the server beats the generic code text.
		if (message !== '' && /[ .]/.test(message) && message.length > 8) { return t(message); }
		if (code && ERROR_TEXT[code]) { return t(ERROR_TEXT[code]); }
		if (err && err.status === 429) { return t('Too many requests. Wait a moment and try again.'); }
		if (err && err.status === 401) { return t('Your session has expired. Reload the page and sign in again.'); }
		if (err && err.status === 403) { return t('You do not have permission to do that.'); }
		return t('Something went wrong. Please try again.');
	}

	/*
	 * Server field maps carry short machine codes ("invalid", "missing"), not
	 * sentences. Never print those raw: known codes become a human sentence,
	 * anything sentence-like passes through, everything else is generic.
	 */
	var FIELD_CODE_TEXT = {
		invalid: 'Please check this field.',
		missing: 'This field is required.',
		required: 'This field is required.',
		too_large: 'This value is too large.',
		too_large_for_kind: 'This value is too large.',
		forbidden: 'You cannot change this field.',
		not_found: 'This value no longer exists.'
	};

	function humanFields(fields) {
		var out = {};
		Object.keys(fields || {}).forEach(function (key) {
			var raw = String(fields[key] == null ? '' : fields[key]);
			if (FIELD_CODE_TEXT[raw]) { out[key] = t(FIELD_CODE_TEXT[raw]); return; }
			out[key] = (/[ .]/.test(raw) && raw.length > 12) ? raw : t('Please check this field.');
		});
		return out;
	}

	async function api(path, opts) {
		opts = opts || {};
		var headers = Object.assign({ 'OCS-APIREQUEST': 'true', 'Accept': 'application/json', 'requesttoken': (window.OC && OC.requestToken) || '' }, opts.headers || {});
		var body = opts.body;
		if (body && typeof body === 'object' && !(body instanceof FormData)) {
			headers['Content-Type'] = 'application/json';
			body = JSON.stringify(body);
		}
		var res;
		try {
			res = await fetch(OC.generateUrl('/apps/bookcheck' + path), { method: opts.method || 'GET', headers: headers, body: body, credentials: 'same-origin' });
		} catch (netErr) {
			var offline = new Error(t('Could not reach the server. Check your connection and try again.'));
			offline.status = 0; offline.data = null; throw offline;
		}
		var data = null;
		var ct = res.headers.get('content-type') || '';
		if (ct.indexOf('application/json') !== -1) { data = await res.json(); }
		if (!res.ok) {
			if (data && data.fields && window.CheckFieldErrors && typeof window.CheckFieldErrors.markValidationFields === 'function') {
				try { window.CheckFieldErrors.markValidationFields(humanFields(data.fields)); } catch (e) {}
			}
			var err = new Error('');
			err.status = res.status; err.data = data;
			err.message = errorText(err);
			throw err;
		}
		return data;
	}

	function el(tag, attrs, children) {
		var n = document.createElement(tag);
		attrs = attrs || {};
		Object.keys(attrs).forEach(function (k) {
			if (k === 'className') n.className = attrs[k];
			else if (k === 'text') n.textContent = attrs[k];
			else if (k.indexOf('on') === 0 && typeof attrs[k] === 'function') n.addEventListener(k.slice(2).toLowerCase(), attrs[k]);
			else if (attrs[k] !== false && attrs[k] !== null && attrs[k] !== undefined) n.setAttribute(k, attrs[k]);
		});
		(children || []).forEach(function (c) { if (c == null) return; n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
		return n;
	}

	function show(id, on) { var n = document.getElementById(id); if (n) n.hidden = !on; }
	function setText(id, text) { var n = document.getElementById(id); if (n) n.textContent = text; }
	var STATUS_LABEL_TEXT = {
		unread: 'Unread', want_to_read: 'Want to read', reading: 'Reading',
		rereading: 'Rereading', on_hold: 'On hold', read: 'Finished',
		abandoned: 'Abandoned', skimmed: 'Skimmed'
	};
	function statusLabel(status) {
		// The roster comes from the server (ReadingStatus::ALL); labels here.
		var roster = (boot && boot.readingStatuses) || Object.keys(STATUS_LABEL_TEXT);
		var key = roster.indexOf(status) === -1 ? 'unread' : status;
		return t(STATUS_LABEL_TEXT[key] || 'Unread');
	}
	var STATUS_VARIANT = {
		read: 'success', reading: 'info', rereading: 'info',
		on_hold: 'warning', abandoned: 'danger', skimmed: 'neutral',
		want_to_read: 'neutral', unread: 'neutral'
	};
	function badge(text, variant) {
		var node = el('span', { className: 'bkc-badge bkc-badge--' + (variant || 'neutral') });
		node.appendChild(el('span', { className: 'bkc-badge__dot', 'aria-hidden': 'true' }));
		node.appendChild(el('span', { text: text }));
		return node;
	}
	function statusBadge(status) {
		return badge(statusLabel(status), STATUS_VARIANT[status] || 'neutral');
	}
	function plural(singular, pluralForm, count) {		if (typeof window.n === 'function') {
			try { return window.n('bookcheck', singular, pluralForm, count); } catch (e) {}
		}
		return (count === 1 ? singular : pluralForm).replace('%n', String(count));
	}

	/**
	 * A cover that failed or is a degenerate pixel (1x1 "covers" exist in the
	 * wild and stretch into giant colour blocks) is treated as missing.
	 */
	function bindCover(img, placeholder) {
		function fail() {
			img.hidden = true;
			if (placeholder) { placeholder.hidden = false; }
		}
		img.addEventListener('error', fail);
		img.addEventListener('load', function () {
			if (img.naturalWidth < 16 || img.naturalHeight < 16) { fail(); }
		});
	}

	async function download(url, fallbackName) {
		var res = await fetch(url, {
			credentials: 'same-origin',
			headers: { requesttoken: (window.OC && OC.requestToken) || '', 'OCS-APIREQUEST': 'true' }
		});
		if (!res.ok) { throw new Error(t('Could not download the file.')); }
		var blob = await res.blob();
		var name = fallbackName || 'download';
		var disposition = res.headers.get('content-disposition') || '';
		var star = disposition.match(/filename\*=UTF-8''([^;]+)/i);
		var plain = disposition.match(/filename="?([^";]+)"?/i);
		try { if (star) name = decodeURIComponent(star[1]); else if (plain) name = plain[1]; } catch (e) {}
		var href = URL.createObjectURL(blob);
		var a = document.createElement('a');
		a.href = href; a.download = name;
		document.body.appendChild(a); a.click(); a.remove();
		setTimeout(function () { URL.revokeObjectURL(href); }, 4000);
	}

	// Native <dialog> Escape close is swallowed by a global page handler in the
	// Nextcloud shell; close the top-most open dialog explicitly.
	document.addEventListener('keydown', function (ev) {
		if (ev.key !== 'Escape') { return; }
		// A popover/menu inside the dialog owns Escape first (kebab menus,
		// listboxes). Closing the dialog under it would strand the user.
		var target = ev.target;
		if (target && target.closest && target.closest('[role="menu"], [role="listbox"], .bkc-kebab-menu')) {
			return;
		}
		var openDialogs = document.querySelectorAll('dialog[open]');
		if (!openDialogs.length) { return; }
		ev.preventDefault();
		openDialogs[openDialogs.length - 1].close();
	}, true);

	// Click on the backdrop closes any dialog (one behaviour everywhere).
	document.addEventListener('click', function (ev) {
		var target = ev.target;
		if (target && target.tagName === 'DIALOG' && target.open) { target.close(); }
	});

	// Settings sub-navigation: a 16-item flat list becomes one disclosure.
	// Progressive: without JS every entry stays visible.
	function enhanceSettingsNav() {
		var heading = document.getElementById('bkc-nav-settings');
		var group = heading && heading.closest ? heading.closest('.bkc-nav__group') : null;
		var list = group ? group.querySelector('.bkc-nav__list') : null;
		if (!heading || !group || !list) { return; }
		if (!list.id) { list.id = 'bkc-nav-settings-list'; }
		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'bkc-nav__disclosure';
		button.setAttribute('aria-controls', list.id);
		var label = document.createElement('span');
		label.className = 'bkc-nav__disclosure-label';
		label.textContent = heading.textContent;
		var chevron = document.createElement('span');
		chevron.className = 'bkc-nav__disclosure-chevron';
		chevron.setAttribute('aria-hidden', 'true');
		button.appendChild(label);
		button.appendChild(chevron);
		heading.classList.add('bkc-sr-only');
		heading.parentNode.insertBefore(button, heading.nextSibling);
		function setOpen(open) {
			list.hidden = !open;
			button.setAttribute('aria-expanded', open ? 'true' : 'false');
		}
		button.addEventListener('click', function () { setOpen(list.hidden); });
		// Open when the current page is one of the settings pages.
		setOpen(!!list.querySelector('a[aria-current="page"]'));
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', enhanceSettingsNav);
	} else {
		enhanceSettingsNav();
	}

	// Shared packs: field-level validation + rebuild focus rescue.
	if (window.CheckFieldErrors && typeof window.CheckFieldErrors.install === 'function') {
		try { window.CheckFieldErrors.install({ prefix: 'bkc' }); } catch (e) {}
	}
	if (window.CheckFocusPreservation && typeof window.CheckFocusPreservation.install === 'function') {
		try { window.CheckFocusPreservation.install(); } catch (e) {}
	}

	window.BKC = { boot: boot, api: api, el: el, t: t, esc: esc, show: show, setText: setText, plural: plural, download: download, statusLabel: statusLabel, statusBadge: statusBadge, badge: badge, errorText: errorText, bindCover: bindCover };
})();
